<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** PHP-only orchestration of local PDF and OCR tools. Literal candidate evidence only. */
final class NativeUnifiedPdfPipeline
{
    public const ENGINE='php_poppler_tesseract';
    public const VERSION='PI_NATIVE_UNIFIED_V2';
    private const MAX_OUTPUT=24*1024*1024;

    private function pin(string $source,string $sha):void
    {
        clearstatcache(true,$source);
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!is_file($source)||is_link($source)||!is_readable($source)
            ||filesize($source)>80*1024*1024||file_get_contents($source,false,null,0,5)!=='%PDF-'
            ||strtoupper(hash_file('sha256',$source))!==$sha)throw new RuntimeException('PI_UNIFIED_SOURCE_PIN_HOLD');
    }

    private function exe(string $name):string
    {
        $x=getenv('PI_VISUAL_'.strtoupper($name));
        if($x===false)$x=(new ExecutableFinder)->find($name);
        if(!is_string($x)||!is_file($x)||is_link($x)||!is_readable($x)
            ||!preg_match('~\A(?:[A-Za-z]:[\\\\/]|/)~',$x)
            ||preg_match('~[\\\\/]Microsoft[\\\\/]WindowsApps[\\\\/]~i',$x))throw new RuntimeException('PI_UNIFIED_EXECUTABLE_HOLD:'.$name);
        return $x;
    }

    private function run(array $argv,int $limit,int $timeout=30):string
    {
        $p=new Process($argv);$p->setTimeout($timeout);$out='';$err=0;
        try{
            $p->run(static function($type,$chunk)use($p,$limit,&$out,&$err){
                if($type===Process::OUT){$out.=$chunk;$p->clearOutput();if(strlen($out)>$limit)throw new RuntimeException('PI_UNIFIED_OUTPUT_SIZE');}
                else{$err+=strlen($chunk);$p->clearErrorOutput();if($err>65536)throw new RuntimeException('PI_UNIFIED_STDERR_HOLD');}
            });
            if(!$p->isSuccessful())throw new RuntimeException('PI_UNIFIED_PROCESS_HOLD');
            return $out;
        }finally{if($p->isRunning())$p->stop(.5);}
    }

    private function toolVersion(string $name):string
    {
        $p=new Process([$this->exe($name),'-v']);$p->setTimeout(10);$out='';
        try{
            $p->run(static function($type,$chunk)use($p,&$out){
                $out.=$chunk;
                if(strlen($out)>65536)throw new RuntimeException('PI_UNIFIED_ENGINE_VERSION_HOLD');
                if($type===Process::OUT)$p->clearOutput();else $p->clearErrorOutput();
            });
            if(!$p->isSuccessful()||!preg_match('/\bversion\s+([0-9][0-9A-Za-z.+-]{0,63})/i',$out,$m))
                throw new RuntimeException('PI_UNIFIED_ENGINE_VERSION_HOLD:'.$name);
            return $m[1];
        }finally{if($p->isRunning())$p->stop(.5);}
    }

    private function coordinate(string $source,string $sha,int $page,int $pages):array
    {
        $xml=$this->run([$this->exe('pdftotext'),'-f',(string)$page,'-l',(string)$page,'-bbox-layout','-enc','UTF-8',$source,'-'],12000000);
        return (new PdfCoordinateEvidence)->parse($xml,$sha,1,$page,$pages)['pages'][0];
    }

    private function imageCount(string $source,string $sha,int $page):?int
    {
        $d=(new VisualDocumentEvidence)->probePdfImages($source,$sha,$page,$page);
        return ($d['state']??null)==='OBJECT_INVENTORY_CANDIDATE'?$d['pages'][0]['image_objects']:null;
    }

    /** Conservative adaptive policy: up to four native pages, one image/complex page.
     * Overlap remains exactly the prior physical page. No PyMuPDF complexity estimates. */
    public function window(string $source,string $sha,int $pages,int $start):array
    {
        $this->pin($source,$sha);
        if($start<1||$start>$pages||$pages>10000||(new VisualDocumentEvidence)->pdfPageCount($source)!==$pages)
            throw new RuntimeException('PI_PDF_WINDOW_SCOPE');
        $end=$start;
        for($i=$start;$i<=min($pages,$start+3);$i++){
            $p=$this->coordinate($source,$sha,$i,$pages);$images=$this->imageCount($source,$sha,$i);
            $large=count($p['words'])>1000||$images!==0||!$p['words'];
            if($large&&$i>$start)break;
            $end=$i;
            if($large)break;
        }
        $this->pin($source,$sha);
        return ['schema'=>'PI_PDF_WINDOW_V1','physical_pages'=>$pages,'pages'=>range(max(1,$start-1),$end)];
    }

    private static function bbox(array $words):array
    {
        $boxes=array_column($words,'box');
        return [min(array_column($boxes,0)),min(array_column($boxes,1)),max(array_column($boxes,2)),max(array_column($boxes,3))];
    }
    private static function textBlock(array $words,string $space,string $kind,array $extra=[]):array
    {
        return ['kind'=>$kind,'text'=>implode(' ',array_column($words,'text')),'bbox'=>self::bbox($words),
            'coordinate_space'=>$space,'word_evidence'=>$words]+$extra;
    }
    private static function cell(int $r,int $c,int $rs,int $cs,array $box,array $words):array
    {
        return ['r'=>$r,'c'=>$c,'rs'=>$rs,'cs'=>$cs,'text'=>implode(' ',array_column($words,'text')),
            'bbox'=>$box,'word_evidence'=>$words,'empty_cell_semantics'=>'NOT_ASSESSED'];
    }
    private static function overlap(array $a,array $b):bool
    {return min($a[2],$b[2])>max($a[0],$b[0])&&min($a[3],$b[3])>max($a[1],$b[1]);}

    private function nativeBlocks(string $source,string $sha,int $page,int $pages,array $p,array &$review):array
    {
        $blocks=[];$used=[];$wordMap=array_column($p['words'],null,'evidence_id');
        $grid=null;
        if($p['state']!=='GEOMETRY_CANDIDATE')$review[]='NATIVE_WORD_GEOMETRY_REVIEW:'.$p['state'];
        else try{$grid=(new NativePdfGridCandidate)->observe($source,$sha,$page,$pages);}
        catch(RuntimeException $e){
            if(!str_starts_with($e->getMessage(),'PI_NATIVE_GRID_')||str_contains($e->getMessage(),'SOURCE_PIN')||str_contains($e->getMessage(),'ENGINE_UNAVAILABLE'))throw $e;
            $review[]='NATIVE_GRID_HOLD:'.$e->getMessage();
        }
        if(!$grid||!$grid['tables'])$review[]='NATIVE_TABLE_COVERAGE_NOT_ESTABLISHED';
        $tables=$grid['tables']??[];
        foreach($tables as $t){
            if($t['warnings']||!$t['assigned_words']){$review[]='NATIVE_TABLE_WORD_ASSIGNMENT_HOLD';continue;}
            foreach($tables as $other)if($other['locator']!==$t['locator']&&self::overlap($t['bbox'],$other['bbox'])){
                $review[]='NATIVE_TABLE_OVERLAP_HOLD';continue 2;
            }
            // A word intersecting this table but not exclusively assigned to it is held.
            $seen=[];$cells=[];
            foreach($t['cells'] as $c){
                $words=[];
                foreach($c['words'] as $w){
                    $id=$w['native_evidence_id'];$actual=$wordMap[$id]??null;
                    if(!$actual||isset($seen[$id])||isset($used[$id])||!$w['fully_contained']||$actual['text']!==$w['text']||$actual['box']!==$w['bbox']
                        ||$actual['text_sha256']!==$w['text_sha256'])throw new RuntimeException('PI_UNIFIED_GRID_WORD_PIN_HOLD');
                    $seen[$id]=true;$words[]=$actual;
                }
                $cells[]=self::cell($c['r'],$c['c'],$c['rs'],$c['cs'],$c['bbox'],$words);
            }
            foreach($p['words'] as $w)if(!isset($seen[$w['evidence_id']])&&self::overlap($w['box'],$t['bbox'])){
                $review[]='NATIVE_TABLE_BOUNDARY_HOLD';continue 2;
            }
            $used+=$seen;
            $blocks[]=['kind'=>'table','bbox'=>$t['bbox'],'coordinate_space'=>NativePdfGridCandidate::SPACE,'continues_prev'=>false,
                'cells'=>$cells,'structure_state'=>'NATIVE_CLOSED_GRID_CANDIDATE_REVIEW_REQUIRED',
                'geometry_evidence'=>['locator'=>$t['locator'],'word_geometry_sha256'=>$grid['word_geometry_sha256'],'vector_svg_sha256'=>$grid['vector_svg_sha256'],
                    'grid_engine_version'=>$grid['engine_version'],'junction_policy'=>$grid['junction_policy'],
                    'continuation_profile'=>self::continuationProfile($cells,$p['width'],$p['height'])]];
        }
        foreach($p['lines'] as $line){
            $words=[];
            foreach($line['word_ids'] as $id)if(!isset($used[$id])){$words[]=$wordMap[$id];$used[$id]=true;}
            if($words)$blocks[]=self::textBlock($words,'POPPLER_REPORTED_PAGE_POINTS','text');
        }
        if(count($used)!==count($p['words']))throw new RuntimeException('PI_UNIFIED_NATIVE_WORD_DENOMINATOR_HOLD');
        return $blocks;
    }

    /** An intrinsic profile is identical when a page is reread as overlap.
     * Only an explicit repeated complete header and strictly sequential No/No.
     * column establish a candidate (not an authoritative semantic join). */
    private static function continuationProfile(array $cells,float $width,float $height):?array
    {
        $header=[];$seq=[];$last=-1;
        foreach($cells as $c){
            $last=max($last,$c['r']+$c['rs']-1);
            if($c['r']===0){
                if($c['rs']!==1||$c['cs']!==1||trim($c['text'])==='')return null;
                $header[$c['c']]=['text'=>preg_replace('/\s+/u',' ',trim($c['text'])),'x'=>[$c['bbox'][0],$c['bbox'][2]],
                    'word_ids'=>array_column($c['word_evidence'],'evidence_id')];
            }elseif($c['c']===0){
                if($c['rs']!==1||$c['cs']!==1||!preg_match('/\A[1-9][0-9]{0,5}\z/D',trim($c['text'])))return null;
                $seq[$c['r']]=['n'=>(int)$c['text'],'word_ids'=>array_column($c['word_evidence'],'evidence_id')];
            }
        }
        ksort($header);ksort($seq);
        if(count($header)<3||array_keys($header)!==range(0,count($header)-1)||!in_array(mb_strtolower($header[0]['text']),['no','no.','nomor'],true)
            ||$last<1||array_keys($seq)!==range(1,$last))return null;
        $numbers=array_column($seq,'n');
        if($numbers!==range($numbers[0],$numbers[0]+count($numbers)-1))return null;
        return ['state'=>'EXPLICIT_REPEATED_HEADER_SEQUENCE_CANDIDATE','frame'=>[$width,$height],
            'columns'=>array_values($header),'first'=>$seq[1],'last'=>$seq[$last]];
    }
    private static function linkAdjacent(array $previous,array &$next):void
    {
        if($previous['page']+1!==$next['page'])return;
        $a=array_values(array_filter($previous['blocks'],static fn($b)=>$b['kind']==='table'));
        $ids=array_keys(array_filter($next['blocks'],static fn($b)=>$b['kind']==='table'));
        if(count($a)!==1||count($ids)!==1)return;
        $left=$a[0];$right=$next['blocks'][$ids[0]];
        $p=$left['geometry_evidence']['continuation_profile']??null;$q=$right['geometry_evidence']['continuation_profile']??null;
        if(!$p||!$q||$p['frame']!==$q['frame']||$p['last']['n']+1!==$q['first']['n']
            ||$left['bbox'][3]<$p['frame'][1]*.75||$right['bbox'][1]>$q['frame'][1]*.25
            ||count($p['columns'])!==count($q['columns']))return;
        foreach($p['columns'] as $i=>$col){$other=$q['columns'][$i];if($col['text']!==$other['text']||
            abs($col['x'][0]-$other['x'][0])>.5||abs($col['x'][1]-$other['x'][1])>.5)return;}
        // Existing catalogue/worker verifies physical adjacency and overlap
        // equality; no row, value or repeated header is deleted.
        $next['blocks'][$ids[0]]['continues_prev']=true;
    }

    private function ocrBlocks(string $source,string $sha,int $page,int $pages,bool $mixed,array &$review,?string &$version):array
    {
        $visual=new VisualDocumentEvidence;
        // On mixed pages keep OCR as an alternate literal view, never an extra inferred table.
        $inv=$visual->read($source,$sha,$page,$pages,false,!$mixed,false);
        $version=$inv['engine_version'];
        $words=[];$blocks=[];$used=[];
        foreach($inv['fragments'] as $f){
            $id=strtoupper(hash('sha256',$sha."\0".$f['locator']));
            $words[$id]=['evidence_id'=>$id,'locator'=>$f['locator'],'text'=>$f['text'],'text_sha256'=>$f['text_sha256'],
                'box'=>$f['metadata']['box'],'ocr_confidence_raw'=>$f['metadata']['ocr_confidence_raw'],'tsv_row_sha256'=>$f['metadata']['tsv_row_sha256']];
        }
        $evidence=['raster_sha256'=>$inv['raster_sha256'],'ocr_input_raster_sha256'=>$inv['ocr_input_raster_sha256'],'raster_size'=>[$inv['width'],$inv['height']],
            'engine_version'=>$version,'language'=>$inv['language'],'ocr_accuracy'=>'NOT_ASSESSED'];
        if(!$mixed){
            try{
                $t=$visual->reconstructGrid($inv);
                if($t['state']==='POSITION_CANDIDATE'){
                    $cs=[];$seen=[];$grid=$t['grid'];$xs=$grid['x_edges'];$ys=$grid['y_edges'];$box=[$xs[0],$ys[0],end($xs),end($ys)];
                    foreach($t['cells'] as $c){
                        $cw=[];
                        foreach($c['word_ids'] as $id){if(!isset($words[$id])||isset($seen[$id]))throw new RuntimeException('PI_UNIFIED_OCR_WORD_PIN_HOLD');$cw[]=$words[$id];$seen[$id]=true;}
                        $cs[]=self::cell($c['row']-1,$c['column']-1,$c['row_end']-$c['row']+1,$c['column_end']-$c['column']+1,$c['box'],$cw);
                    }
                    $cross=false;foreach($words as $id=>$w)if(!isset($seen[$id])&&self::overlap($w['box'],$box))$cross=true;
                    if(!$cross){
                        $used=$seen;$blocks[]=['kind'=>'table','bbox'=>$box,'coordinate_space'=>'RASTER_PIXELS','continues_prev'=>false,
                            'cells'=>$cs,'structure_state'=>'OCR_CLOSED_GRID_CANDIDATE_REVIEW_REQUIRED','geometry_evidence'=>$evidence];
                    }else $review[]='OCR_TABLE_BOUNDARY_HOLD';
                }else $review[]='OCR_TABLE_COVERAGE_NOT_ESTABLISHED';
            }catch(RuntimeException $e){if($e->getMessage()==='PI_UNIFIED_OCR_WORD_PIN_HOLD')throw $e;$review[]='OCR_TABLE_GEOMETRY_HOLD';}
        }else $review[]='MIXED_PAGE_OCR_ALTERNATE_REVIEW_REQUIRED';
        $remaining=array_values(array_diff_key($words,$used));
        foreach(array_chunk($remaining,50) as $group){
            // Keep TSV order, not invented narrative or paragraph boundaries.
            $blocks[]=self::textBlock($group,'RASTER_PIXELS',$mixed?'ocr_alternate':'ocr_text',['geometry_evidence'=>$evidence]);
        }
        if(!$words)$review[]='OCR_NO_WORDS_REVIEW_REQUIRED';
        if(count($remaining)+count($used)!==count($words))throw new RuntimeException('PI_UNIFIED_OCR_WORD_DENOMINATOR_HOLD');
        return $blocks;
    }

    public function observe(string $source,string $sha,int $pages,array $selected=[],?callable $progress=null,?int $ram=null):array
    {
        $this->pin($source,$sha);
        if($pages<1||$pages>10000||(new VisualDocumentEvidence)->pdfPageCount($source)!==$pages)throw new RuntimeException('PI_UNIFIED_OUTPUT_SCOPE');
        $selected=$selected?:range(1,$pages);$prev=0;
        if(!array_is_list($selected))throw new RuntimeException('PI_UNIFIED_OUTPUT_SCOPE');
        foreach($selected as $page){if(!is_int($page)||$page<=$prev||$page>$pages)throw new RuntimeException('PI_UNIFIED_OUTPUT_SCOPE');$prev=$page;}
        $result=['schema'=>'PI_UNIFIED_PDF_V1','source_sha256'=>$sha,'physical_pages'=>$pages,'selected_pages'=>$selected,
            'engines'=>[self::ENGINE=>self::VERSION,'poppler_pdftotext'=>$this->toolVersion('pdftotext'),'poppler_pdftocairo'=>$this->toolVersion('pdftocairo'),'poppler_pdftoppm'=>$this->toolVersion('pdftoppm'),'poppler_pdfimages'=>$this->toolVersion('pdfimages')],'pages'=>[],'resource_advisories'=>[]];
        $bytes=0;$deadline=microtime(true)+1800;
        foreach($selected as $page){
            if(microtime(true)>$deadline)throw new RuntimeException('PI_UNIFIED_TIMEOUT_HOLD');
            $started=hrtime(true);$review=[];
            if($progress)$progress('PI_PDF_GROUP_START',['engine'=>self::ENGINE,'pages'=>[$page],'available_ram_bytes'=>$ram]);
            $p=$this->coordinate($source,$sha,$page,$pages);
            $images=$this->imageCount($source,$sha,$page);
            $blocks=$p['words']?$this->nativeBlocks($source,$sha,$page,$pages,$p,$review):[];
            if($images===null)$review[]='IMAGE_INVENTORY_HOLD';
            if(!$p['words']||$images!==0){
                $v=null;$ocr=$this->ocrBlocks($source,$sha,$page,$pages,(bool)$p['words'],$review,$v);
                array_push($blocks,...$ocr);
                if(isset($result['engines']['tesseract'])&&$result['engines']['tesseract']!==$v)throw new RuntimeException('PI_PDF_JOB_ENGINE_VERSION_CHANGED');
                $result['engines']['tesseract']=$v;
            }
            // A candidate may link only with independently observed repeated header and next serial.
            $review[]='CROSS_PAGE_CONTINUATION_REVIEW_REQUIRED';
            $entry=['page'=>$page,'engine'=>self::ENGINE,'blocks'=>$blocks,'review'=>array_values(array_unique($review)),
                'coverage'=>'OBSERVED_CANDIDATES_ONLY','native_word_count'=>count($p['words']),'image_objects'=>$images];
            if($result['pages'])self::linkAdjacent($result['pages'][count($result['pages'])-1],$entry);
            $bytes+=strlen(json_encode($entry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            if($bytes>self::MAX_OUTPUT-65536)throw new RuntimeException('PI_UNIFIED_OUTPUT_SIZE');
            $result['pages'][]=$entry;
            if($progress)$progress('PI_PDF_GROUP_DONE',['engine'=>self::ENGINE,'pages'=>[$page],'seconds'=>(hrtime(true)-$started)/1e9,'blocks'=>count($blocks)]);
        }
        $this->pin($source,$sha);
        if($ram!==null&&$ram<4*1024**3)$result['resource_advisories'][]='LOW_AVAILABLE_RAM_ADVISORY_ONLY';
        if(strlen(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))>self::MAX_OUTPUT)throw new RuntimeException('PI_UNIFIED_OUTPUT_SIZE');
        return $result;
    }
}
