<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Opt-in local OCR, one physical page or one image. No network, shell, document writes or numeric admission. */
final class VisualDocumentEvidence
{
    private const MAX_IMAGE_BYTES=32*1024*1024;
    private const MAX_TSV_BYTES=8*1024*1024;

    /** Explicit deployment bindings take precedence over PATH. No persistent configuration writes. */
    public function __construct(private readonly array $engineBindings=[]) {}

    private function executable(string $name):?string
    {
        $key='PI_VISUAL_'.strtoupper($name);
        $configured=$this->engineBindings[$name]??getenv($key);
        if($configured!==false&&$configured!==null){
            if(!is_string($configured)||$configured===''||str_contains($configured,"\0")
                ||!preg_match('~\A(?:[A-Za-z]:[\\\\/]|/)~',$configured)
                ||is_link($configured)||!is_file($configured)
                ||(DIRECTORY_SEPARATOR!=='\\'&&(!is_readable($configured)||!is_executable($configured))))
                throw new RuntimeException('PI_VISUAL_ENGINE_BINDING_HOLD:'.$name);
            $real=realpath($configured);
            if($real===false||preg_match('~[\\\\/]Microsoft[\\\\/]WindowsApps[\\\\/]~i',$real))
                throw new RuntimeException('PI_VISUAL_ENGINE_BINDING_HOLD:'.$name);
            return $real;
        }
        $finder=new ExecutableFinder;
        foreach([$name] as $command){
            $found=$finder->find($command);
            // App Execution Aliases are launchers, not a qualified interpreter.
            if($found!==null&&!preg_match('~[\\\\/]Microsoft[\\\\/]WindowsApps[\\\\/]~i',$found))return $found;
        }
        return null;
    }

    /** Read technical metadata from the existing local Poppler installation. */
    public function pdfPageCount(string $path):int
    {
        $source=realpath($path);
        if($source===false||!is_file($source)||is_link($path)||!is_readable($source))
            throw new RuntimeException('PI_PDF_METADATA_INVALID');
        $info=$this->executable('pdfinfo');
        if(!$info&&DIRECTORY_SEPARATOR==='\\'){
            foreach((new NativePdfAnnexIntelligence)->extractorCommands($source) as $candidate){
                $exe=$candidate['argv'][0];
                if(!preg_match('~\A[A-Za-z]:[\\\\/]~',$exe))continue;
                $sibling=dirname($exe).DIRECTORY_SEPARATOR.'pdfinfo.exe';
                if(is_file($sibling)&&!is_link($sibling)){$info=realpath($sibling);break;}
            }
        }
        if(!$info)throw new RuntimeException('PI_PDF_METADATA_ENGINE_UNAVAILABLE');
        try{$text=$this->run([$info,$source],20,65536);}
        catch(RuntimeException){throw new RuntimeException('PI_PDF_METADATA_INVALID');}
        if(preg_match_all('/^Pages:[ \t]+([1-9][0-9]{0,4})[ \t]*\r?$/m',$text,$matches)!==1
            ||(int)$matches[1][0]>10000)throw new RuntimeException('PI_PDF_METADATA_INVALID');
        return (int)$matches[1][0];
    }

    /**
     * Native-text table route. Call only from an explicitly selected page in
     * an approved isolated worker. Uses the existing renderer and grid adapter;
     * no Tesseract dependency or OCR substitution for native text.
     */
    public function readNativeGrid(string $path,string $sha,int $pages,array $native):array
    {
        $p=$native['pages'][0]??null;$page=$p['page']??null;
        if(!is_int($page)||$page<1||$page>$pages||$pages>10000
            ||($native['schema']??null)!=='PI_PDF_COORDINATE_V1'||($native['source_sha256']??null)!==$sha
            ||($native['document_physical_pages']??null)!==$pages||count($native['pages']??[])!==1
            ||($native['state']??null)!=='CANDIDATE_ONLY'||($p['state']??null)!=='GEOMETRY_CANDIDATE'
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!is_file($path)||is_link($path)
            ||strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='pdf'||filesize($path)>80*1024*1024
            ||strtoupper(hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_NATIVE_GRID_SOURCE_HOLD');
        $hold=static fn($reason)=>['state'=>'HOLD','reason'=>$reason,'source_sha256'=>$sha,'page'=>$page,
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $source=realpath($path);
        $renderer=$this->executable('pdftoppm');$info=$this->executable('pdfinfo');
        if(!$source||!$renderer||!$info)
            return $hold('GRID_ENGINE_UNAVAILABLE');
        $work=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'pi-native-grid-'.bin2hex(random_bytes(16));
        if(!mkdir($work,0700))throw new RuntimeException('PI_NATIVE_GRID_TEMP_HOLD');
        $raster=$work.DIRECTORY_SEPARATOR.'page.png';$cleaned=$work.DIRECTORY_SEPARATOR.'grid-cleaned.png';
        try{
            $boxInfo=$this->run([$info,'-f',(string)$page,'-l',(string)$page,'-box',$source],20,65536);
            if(!self::nativeFrameMatches($boxInfo,$page,$pages,(float)$p['width'],(float)$p['height']))
                return $hold('NATIVE_MEDIA_CROP_ROTATION_HOLD');
            // No output path inside the restricted PDF worker; binary stdout only.
            $raw=$this->run([$renderer,'-f',(string)$page,'-l',(string)$page,'-scale-to','1600','-singlefile','-png',$source],45,self::MAX_IMAGE_BYTES);
            if(file_put_contents($raster,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('PI_NATIVE_GRID_WRITE_HOLD');
            unset($raw);
            [$width,$height]=$this->imageDimensions($raster,'png');
            $rasterSha=strtoupper(hash_file('sha256',$raster));
            if(abs($width/$height-$p['width']/$p['height'])>0.015)return $hold('NATIVE_RENDER_FRAME_HOLD');
            try{$grid=NativeVisualRasterAdapter::grid($raster,$rasterSha,$cleaned);}
            catch(RuntimeException){return $hold('GRID_ENGINE_EXECUTION_HOLD');}
            if(!is_array($grid)||($grid['state']??null)!=='CLOSED_RECTANGULAR_GRID_CANDIDATE')return $hold('GRID_STRUCTURE_HOLD');
            if(($grid['raster_sha256']??null)!==$rasterSha||($grid['width']??null)!==$width||($grid['height']??null)!==$height
                ||$this->imageDimensions($cleaned,'png')!==[$width,$height]
                ||($grid['ocr_input_raster_sha256']??null)!==strtoupper(hash_file('sha256',$cleaned))
                ||strtoupper(hash_file('sha256',$raster))!==$rasterSha)
                throw new RuntimeException('PI_NATIVE_GRID_DERIVATIVE_PIN_HOLD');
            $frame=['source_sha256'=>$sha,'raster_sha256'=>$rasterSha,'page'=>$page,'rotation'=>0,'origin'=>[0,0],
                'media_crop_equal'=>true,'size'=>[$width,$height],'native_size'=>[$p['width'],$p['height']],
                'target_unit_profile'=>'LITERAL_TARGET_UNITS_V2'];
            $result=(new NativeRasterPlanningEvidence)->reconstruct($native,$grid,$frame);
            return ['state'=>$result['state'],'reason'=>$result['semantic']['reason'],'source_sha256'=>$sha,'page'=>$page,
                'grid'=>$grid,'frame'=>$frame,'result'=>$result,'native'=>$native,
                'box_info_sha256'=>strtoupper(hash('sha256',$boxInfo)),
                'ocr_used'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        }catch(RuntimeException $e){
            if(in_array($e->getMessage(),['PI_VISUAL_PROCESS_EXIT_HOLD','PI_VISUAL_PROCESS_TIMEOUT_HOLD','PI_VISUAL_OUTPUT_LIMIT_HOLD','PI_VISUAL_STDERR_LIMIT_HOLD'],true))
                return $hold('GRID_ENGINE_EXECUTION_HOLD');
            throw $e;
        }finally{
            foreach([$raster,$cleaned] as $f)if(is_file($f)&&!is_link($f))unlink($f);
            rmdir($work);
            if(!is_file($source)||strtoupper(hash_file('sha256',$source))!==$sha)
                throw new RuntimeException('PI_NATIVE_GRID_SOURCE_DRIFT_HOLD');
        }
    }

    /** Only unrotated, origin-zero, equal media/crop boxes; no guessed transform. */
    public static function nativeFrameMatches(string $raw,int $page,int $pages,float $width,float $height):bool
    {
        $raw=str_replace("\r\n","\n",$raw);
        if(strlen($raw)>65536||$page<1||$page>$pages||!is_finite($width)||!is_finite($height)||$width<=0||$height<=0
            ||preg_match_all('/^Pages:\h+(\d+)\h*$/m',$raw,$a)!==1||(int)$a[1][0]!==$pages
            ||preg_match_all('/^Page\h+'.preg_quote((string)$page,'/').'\h+rot:\h+(-?\d+)\h*$/m',$raw,$a)!==1||(int)$a[1][0]!==0)return false;
        foreach(['MediaBox','CropBox'] as $box){
            if(preg_match_all('/^Page\h+'.preg_quote((string)$page,'/').'\h+'. $box.':\h+(-?\d+(?:\.\d+)?)\h+(-?\d+(?:\.\d+)?)\h+(-?\d+(?:\.\d+)?)\h+(-?\d+(?:\.\d+)?)\h*$/m',$raw,$a)!==1)return false;
            if((float)$a[1][0]!==0.0||(float)$a[2][0]!==0.0||abs((float)$a[3][0]-$width)>0.011||abs((float)$a[4][0]-$height)>0.011)return false;
        }
        return true;
    }

    public function read(string $path,string $sha,?int $page=null,?int $documentPages=null,bool $autoOrientation=false,bool $detectGrid=false,bool $cellView=false,string $cellProfile='GRID_CLEANED_DEFAULT'):array
    {
        if(!in_array($cellProfile,['GRID_CLEANED_DEFAULT','ORIGINAL_GRAYSCALE'],true)||($cellProfile!=='GRID_CLEANED_DEFAULT'&&!$cellView)||($cellView&&!$detectGrid))
            throw new RuntimeException('PI_CELL_VIEW_SCOPE_HOLD');
        if($detectGrid&&$autoOrientation)throw new RuntimeException('PI_RASTER_GRID_ORIENTATION_HOLD');
        $sha=strtoupper($sha);$ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        if(!in_array($ext,['pdf','png','jpg','jpeg'],true)||!is_file($path)||is_link($path)||!is_readable($path)
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||filesize($path)>80*1024*1024
            ||!hash_equals($sha,strtoupper((string)hash_file('sha256',$path)))){
            throw new RuntimeException('PI_VISUAL_SOURCE_PIN_HOLD');
        }
        $source=realpath($path);
        if($source===false){throw new RuntimeException('PI_VISUAL_SOURCE_PIN_HOLD');}
        if($ext==='pdf'){
            if($page===null||$documentPages===null||$page<1||$documentPages<1||$documentPages>10000||$page>$documentPages){
                throw new RuntimeException('PI_VISUAL_PAGE_SCOPE_HOLD');
            }
            if(file_get_contents($source,false,null,0,5)!=='%PDF-'){
                throw new RuntimeException('PI_VISUAL_FILE_TYPE_HOLD');
            }
        }else{
            if($page!==null||$documentPages!==null){throw new RuntimeException('PI_VISUAL_PAGE_SCOPE_HOLD');}
            $page=1;$documentPages=1;
        }
        $tess=$this->executable('tesseract');
        if($tess===null){throw new RuntimeException('PI_VISUAL_TESSERACT_UNAVAILABLE_HOLD');}
        $renderer=$ext==='pdf'?$this->executable('pdftoppm'):null;
        if($ext==='pdf'&&$renderer===null){throw new RuntimeException('PI_VISUAL_POPPLER_UNAVAILABLE_HOLD');}
        $work=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'pi-visual-'.bin2hex(random_bytes(16));
        if(!mkdir($work,0700)){throw new RuntimeException('PI_VISUAL_TEMP_HOLD');}
        $raster=$source;$rendered=$work.DIRECTORY_SEPARATOR.'page.png';$cleaned=$work.DIRECTORY_SEPARATOR.'grid-cleaned.png';
        try{
            if($ext==='pdf'){
                // No shell and no output beside the owner document.
                $this->run([$renderer,'-f',(string)$page,'-l',(string)$page,'-scale-to','3200',
                    '-singlefile','-png',$source,$work.DIRECTORY_SEPARATOR.'page'],45,65536);
                $raster=$rendered;
            }
            [$width,$height]=$this->imageDimensions($raster,$ext==='pdf'?'png':$ext);
            $rasterSha=strtoupper((string)hash_file('sha256',$raster));
            $version=trim($this->run([$tess,'--version'],10,65536));
            if(!preg_match('/\Atesseract[ \t]+[^\r\n]+/i',$version,$match)){
                throw new RuntimeException('PI_VISUAL_ENGINE_VERSION_HOLD');
            }
            // Check actual installed language list. Tesseract otherwise may silently fall back.
            $languages=preg_split('/\R/',trim($this->run([$tess,'--list-langs'],10,65536)));
            foreach($autoOrientation?['ind','eng','osd']:['ind','eng'] as $lang)
                if(!in_array($lang,$languages,true))throw new RuntimeException('PI_VISUAL_LANGUAGE_UNAVAILABLE_HOLD');
            $psm=$detectGrid?11:($autoOrientation?1:3);
            $grid=null;$ocrRaster=$raster;$ocrSha=$rasterSha;
            $jpegDecoder=in_array($ext,['jpg','jpeg'],true)?fn($pdf)=>$this->decodeJpegPgm($pdf,$work):null;
            if($detectGrid){
                try{$grid=NativeVisualRasterAdapter::grid($raster,$rasterSha,$cleaned,$jpegDecoder);}
                catch(RuntimeException $e){$grid=['state'=>'GRID_ENGINE_EXECUTION_HOLD','reason'=>$e->getMessage()];}
                if(($grid['state']??null)==='CLOSED_RECTANGULAR_GRID_CANDIDATE'){
                    if($this->imageDimensions($cleaned,'png')!==[$width,$height]
                        ||($grid['raster_sha256']??null)!==$rasterSha)
                        throw new RuntimeException('PI_RASTER_GRID_DERIVATIVE_SCOPE_HOLD');
                    $ocrSha=strtoupper((string)hash_file('sha256',$cleaned));
                    if(($grid['ocr_input_raster_sha256']??null)!==$ocrSha)
                        throw new RuntimeException('PI_RASTER_GRID_DERIVATIVE_PIN_HOLD');
                    $ocrRaster=$cleaned;
                    // Lossy raster noise may defeat sparse segmentation. JPEG tables
                    // use block segmentation first; the original pixels remain pinned.
                    if(in_array($ext,['jpg','jpeg'],true))$psm=6;
                }
            }
            // The derivative retains original coordinates. It removes detected rule pixels,
            // not words by inference. Touching text can still be lost: no completeness claim.
            $tsv=$this->run([$tess,$ocrRaster,'stdout','-l','ind+eng','--psm',(string)$psm,'-c','tessedit_create_tsv=1'],75,self::MAX_TSV_BYTES);
            $inventory=$this->parse($tsv,$sha,$rasterSha,$page,$documentPages,$width,$height,$ext==='pdf'?'pdf':'image',$detectGrid,$ocrSha);
            $attempts=[['psm'=>$psm,'fragment_count'=>$inventory['fragment_count']]];
            // An independently closed grid with no uniquely mapped page words remains HOLD.
            // Try one alternative segmentation on the same pinned pixels, not cell/text substitution.
            if(($grid['state']??null)==='CLOSED_RECTANGULAR_GRID_CANDIDATE'){
                $initial=$this->reconstructGrid($inventory+['grid_observation'=>$grid]);
                $attempts[0]['mapped_words']=$initial['mapped_words'];
                if($initial['state']==='HOLD'&&$initial['reason']==='NO_MAPPED_WORDS'){
                    $retryMode=$psm===11?6:11;
                    try{
                        $retryTsv=$this->run([$tess,$ocrRaster,'stdout','-l','ind+eng','--psm',(string)$retryMode,'-c','tessedit_create_tsv=1'],75,self::MAX_TSV_BYTES);
                        $retry=$this->parse($retryTsv,$sha,$rasterSha,$page,$documentPages,$width,$height,$ext==='pdf'?'pdf':'image',$detectGrid,$ocrSha);
                        $retryTable=$this->reconstructGrid($retry+['grid_observation'=>$grid]);
                        $attempts[]=['psm'=>$retryMode,'fragment_count'=>$retry['fragment_count'],'mapped_words'=>$retryTable['mapped_words']];
                        if($retryTable['state']==='POSITION_CANDIDATE'){$inventory=$retry;$psm=$retryMode;}
                    }catch(RuntimeException $e){$attempts[]=['psm'=>$retryMode,'state'=>'HOLD','reason'=>$e->getMessage()];}
                }
            }
            if(!hash_equals($sha,strtoupper((string)hash_file('sha256',$source)))
                ||!hash_equals($rasterSha,strtoupper((string)hash_file('sha256',$raster)))
                ||!hash_equals($ocrSha,strtoupper((string)hash_file('sha256',$ocrRaster)))){
                throw new RuntimeException('PI_VISUAL_SOURCE_DRIFT_HOLD');
            }
            $alternate=null;
            if($cellView&&($grid['state']??null)==='CLOSED_RECTANGULAR_GRID_CANDIDATE'){
                try{
                    $original=$cellProfile==='ORIGINAL_GRAYSCALE';
                    $alternate=NativeVisualRasterAdapter::cells($original?$raster:$ocrRaster,$original?$rasterSha:$ocrSha,
                        $grid,$cellProfile,$work,fn($f,$mode,$timeout,$limit)=>$this->run([$tess,$f,'stdout','-l','ind+eng','--psm',$mode,'-c','tessedit_create_tsv=1'],$timeout,$limit),$jpegDecoder);
                }catch(RuntimeException $e){$alternate=['state'=>'CELL_ADAPTER_HOLD','reason'=>$e->getMessage()];}
                if($ocrSha!==strtoupper((string)hash_file('sha256',$ocrRaster))||$rasterSha!==strtoupper((string)hash_file('sha256',$raster))
                    ||$sha!==strtoupper((string)hash_file('sha256',$source)))throw new RuntimeException('PI_CELL_INPUT_DRIFT_HOLD');
            }
            return $inventory
                +['engine_version'=>$match[0],'language'=>'ind+eng','page_segmentation_mode'=>$psm,'page_segmentation_attempts'=>$attempts,'rotation_correction'=>$autoOrientation?'ENGINE_OSD_ENABLED_UNVERIFIED':'NOT_PERFORMED',
                    'grid_observation'=>$grid,'cell_ocr_observation'=>$alternate,'language_model_pin'=>'NOT_VERIFIED','render_scale_max_pixels'=>$ext==='pdf'?3200:null]
                +($cellProfile==='ORIGINAL_GRAYSCALE'?['cell_ocr_profile'=>$cellProfile]:[]);
        }finally{
            if(is_file($rendered)){unlink($rendered);}
            if(is_file($cleaned)){unlink($cleaned);}
            rmdir($work);
        }
    }



    /** Map OCR words to one independently detected closed rectangular grid.
     * No nearest-cell guesses; every OCR word is allocated once or explicitly held.
     */
    public function reconstructGrid(array $inventory):array
    {
        $c=(new DocumentEvidenceCatalogue)->fromInventory('RASTER-TABLE',$inventory);
        if(($inventory['schema']??null)!=='PI_VISUAL_EVIDENCE_INVENTORY_V1'||($inventory['ocr_view']??null)!=='RASTER_GRID')throw new RuntimeException('PI_RASTER_TABLE_CONTRACT_HOLD');
        $grid=$inventory['grid_observation']??[];
        $words=$c['records'];$count=count($words);
        $base=['schema'=>'PI_RASTER_TABLE_V1','source_sha256'=>$c['source_sha256'],'raster_sha256'=>$inventory['raster_sha256'],
            'page'=>$inventory['page'],'ocr_input_raster_sha256'=>$inventory['ocr_input_raster_sha256']??$inventory['raster_sha256'],'word_count'=>$count,'numeric_admission'=>0,'production_admission'=>'DENIED',
            'semantic_accuracy'=>'NOT_ASSESSED','ocr_accuracy'=>'NOT_ASSESSED'];
        if(($grid['state']??null)!=='CLOSED_RECTANGULAR_GRID_CANDIDATE')
            return $base+['state'=>'HOLD','reason'=>$grid['state']??'GRID_NOT_REQUESTED','cells'=>[],
                'mapped_words'=>0,'held_words'=>$count,'held_word_ids'=>array_column($words,'evidence_id')];
        if(!in_array($grid['coverage']??'FULL_CONNECTED_COMPONENT',['FULL_CONNECTED_COMPONENT','OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD'],true))
            throw new RuntimeException('PI_RASTER_GRID_COVERAGE_HOLD');
        if(($grid['coverage']??null)==='OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD')
            $base+=['grid_coverage'=>$grid['coverage'],'outside_subframe'=>'UNQUALIFIED_REMAINDER'];
        if(($grid['raster_sha256']??null)!==$inventory['raster_sha256']||($grid['width']??null)!==$inventory['width']
            ||($grid['height']??null)!==$inventory['height']
            ||(isset($grid['ocr_input_raster_sha256'])&&$grid['ocr_input_raster_sha256']!==($inventory['ocr_input_raster_sha256']??null)))throw new RuntimeException('PI_RASTER_GRID_PIN_HOLD');
        $xs=$grid['x_edges']??null;$ys=$grid['y_edges']??null;
        foreach([[$xs,$inventory['width']],[$ys,$inventory['height']]] as [$edges,$limit]){
            if(!is_array($edges)||!array_is_list($edges)||count($edges)<3||count($edges)>101)
                throw new RuntimeException('PI_RASTER_GRID_EDGES_HOLD');
            $prev=-20;
            foreach($edges as $e){
                if(!is_int($e)||$e<0||$e>=$limit||$e-$prev<12)throw new RuntimeException('PI_RASTER_GRID_EDGES_HOLD');
                $prev=$e;
            }
        }
        $nr=count($ys)-1;$nc=count($xs)-1;
        if($nr*$nc>1000||$count>5000)throw new RuntimeException('PI_RASTER_GRID_LIMIT_HOLD');
        $cells=[];$held=[];$mapped=0;
        $rects=$grid['cell_rectangles']??null;
        if($rects===null){
            $rects=[];
            for($r=1;$r<=$nr;$r++)for($k=1;$k<=$nc;$k++)$rects[]=['row'=>$r,'row_end'=>$r,'column'=>$k,'column_end'=>$k];
        }
        if(!is_array($rects)||!array_is_list($rects)||count($rects)>$nr*$nc)
            throw new RuntimeException('PI_RASTER_GRID_PARTITION_HOLD');
        $covered=[];
        foreach($rects as $z){
            foreach(['row','row_end','column','column_end'] as $k)if(!is_int($z[$k]??null))throw new RuntimeException('PI_RASTER_GRID_PARTITION_HOLD');
            [$r,$re,$k,$ke]=[$z['row'],$z['row_end'],$z['column'],$z['column_end']];
            if($r<1||$re<$r||$re>$nr||$k<1||$ke<$k||$ke>$nc)throw new RuntimeException('PI_RASTER_GRID_PARTITION_HOLD');
            for($y=$r;$y<=$re;$y++)for($x=$k;$x<=$ke;$x++){
                $key=($y-1)*$nc+$x-1;
                if(isset($covered[$key]))throw new RuntimeException('PI_RASTER_GRID_PARTITION_HOLD');
                $covered[$key]=true;
            }
            $cells[($r-1)*$nc+$k-1]=['row'=>$r,'row_end'=>$re,'column'=>$k,'column_end'=>$ke,
                'box'=>[$xs[$k-1],$ys[$r-1],$xs[$ke],$ys[$re]],'words'=>[]];
        }
        if(count($covered)!==$nr*$nc)throw new RuntimeException('PI_RASTER_GRID_PARTITION_HOLD');
        ksort($cells,SORT_NUMERIC);
        foreach($words as $w){
            $b=$w['metadata']['box'];$hits=[];
            foreach($cells as $i=>$cell){
                $a=$cell['box'];
                if($b[0]>$a[0]&&$b[1]>$a[1]&&$b[2]<$a[2]&&$b[3]<$a[3])$hits[]=$i;
            }
            if(count($hits)!==1){$held[]=$w['evidence_id'];continue;}
            $cells[$hits[0]]['words'][]=$w;$mapped++;
        }
        foreach($cells as &$cell){
            // Stable physical line order; retain individual word evidence.
            usort($cell['words'],static fn($a,$b)=>$a['metadata']['tsv_row']<=>$b['metadata']['tsv_row']);
            $cell['text']=implode(' ',array_column($cell['words'],'text'));
            $cell['word_ids']=array_column($cell['words'],'evidence_id');
            $cell['state']=$cell['words']?'OCR_CELL_POSITION_CANDIDATE':'NO_OCR_WORDS_UNVERIFIED';
            unset($cell['words']);
        }unset($cell);
        if($mapped+count($held)!==$count)throw new RuntimeException('PI_RASTER_GRID_DENOMINATOR_HOLD');
        return $base+['state'=>$mapped?'POSITION_CANDIDATE':'HOLD','reason'=>$mapped?'CLOSED_GRID_CONTAINMENT':'NO_MAPPED_WORDS',
            'grid'=>$grid,'rows'=>$nr,'columns'=>$nc,'cells'=>array_values($cells),'mapped_words'=>$mapped,
            'held_words'=>count($held),'held_word_ids'=>$held,'empty_cell_semantics'=>'NOT_ASSESSED',
            'grid_scope'=>'SINGLE_CLOSED_RECTANGULAR_PARTITION_ONLY'];
    }

    /** Image-object presence is a routing signal only, not image coverage or text detection. */
    public function probePdfImages(string $path,string $sha,int $first,int $last):array
    {
        if($first<1||$last<$first||$last-$first+1>20||!is_file($path)||is_link($path)
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||strtoupper((string)hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_VISUAL_IMAGE_PROBE_SOURCE_HOLD');
        $exe=$this->executable('pdfimages');
        if($exe===null)return ['state'=>'PROBE_UNAVAILABLE_HOLD','pages'=>[]];
        try{$raw=$this->run([$exe,'-f',(string)$first,'-l',(string)$last,'-list',realpath($path)],20,1048576);}
        catch(RuntimeException $e){
            if(!in_array($e->getMessage(),['PI_VISUAL_PROCESS_EXIT_HOLD','PI_VISUAL_PROCESS_TIMEOUT_HOLD',
                'PI_VISUAL_OUTPUT_LIMIT_HOLD','PI_VISUAL_STDERR_LIMIT_HOLD'],true))throw $e;
            return ['state'=>'PROBE_EXECUTION_HOLD','pages'=>[]];
        }
        if(strtoupper((string)hash_file('sha256',$path))!==$sha)throw new RuntimeException('PI_VISUAL_SOURCE_DRIFT_HOLD');
        return $this->parseImageList($raw,$first,$last);
    }

    public function parseImageList(string $raw,int $first,int $last):array
    {
        if($first<1||$last<$first||$last-$first+1>20||strlen($raw)>1048576)
            throw new RuntimeException('PI_VISUAL_IMAGE_PROBE_SCOPE_HOLD');
        $lines=preg_split('/\R/',trim($raw));
        if(count($lines)<2||!preg_match('/\Apage\s+num\s+type\s+width\s+height\s+/i',$lines[0])
            ||!preg_match('/\A-+\z/D',trim($lines[1])))return ['state'=>'PROBE_FORMAT_HOLD','pages'=>[]];
        $pages=[];for($p=$first;$p<=$last;$p++)$pages[$p]=['page'=>$p,'image_objects'=>0,'substantial_image_objects'=>0];
        $seen=[];
        foreach(array_slice($lines,2) as $line){
            if(!preg_match('/\A\s*(\d{1,5})\s+(\d{1,6})\s+(image|mask|smask|stencil)\s+(\d{1,8})\s+(\d{1,8})\s+/i',$line,$m))
                return ['state'=>'PROBE_FORMAT_HOLD','pages'=>[]];
            $p=(int)$m[1];$key=$p.':'.$m[2];$w=(int)$m[4];$h=(int)$m[5];
            if(!isset($pages[$p])||isset($seen[$key])||$w<1||$h<1||count($seen)>=10000)
                return ['state'=>'PROBE_SCOPE_HOLD','pages'=>[]];
            $seen[$key]=true;
            if(strtolower($m[3])==='image'){
                $pages[$p]['image_objects']++;
                // Deliberately not interpreted as physical page area.
                if($w>=300&&$h>=300&&$w*$h>=250000)$pages[$p]['substantial_image_objects']++;
            }
        }
        return ['state'=>'OBJECT_INVENTORY_CANDIDATE','pages'=>array_values($pages),
            'spatial_coverage'=>'NOT_ASSESSED','text_presence'=>'NOT_ASSESSED'];
    }

    /** Decode JPEG via the existing Poppler executable, using a private inert wrapper. */
    private function decodeJpegPgm(string $pdf,string $work):string
    {
        $renderer=$this->executable('pdftoppm');
        if($renderer===null)throw new RuntimeException('PI_NATIVE_JPEG_POPPLER_UNAVAILABLE_HOLD');
        $prefix=$work.DIRECTORY_SEPARATOR.'jpeg-'.bin2hex(random_bytes(8));
        $wrapper=$prefix.'.pdf';$pgm=$prefix.'.pgm';
        try{
            if(file_put_contents($wrapper,$pdf,LOCK_EX)!==strlen($pdf))throw new RuntimeException('PI_NATIVE_JPEG_WRAPPER_WRITE_HOLD');
            $pin=strtoupper(hash('sha256',$pdf));
            $this->run([$renderer,'-f','1','-l','1','-r','72','-gray','-singlefile',$wrapper,$prefix],45,65536);
            if(strtoupper(hash_file('sha256',$wrapper))!==$pin)throw new RuntimeException('PI_NATIVE_JPEG_WRAPPER_PIN_HOLD');
            if(!is_file($pgm)||is_link($pgm)||filesize($pgm)>12001024)throw new RuntimeException('PI_NATIVE_JPEG_PGM_HOLD');
            $raw=file_get_contents($pgm);
            if($raw===false)throw new RuntimeException('PI_NATIVE_JPEG_PGM_HOLD');
            return $raw;
        }finally{foreach([$wrapper,$pgm] as $f)if(is_file($f))unlink($f);}
    }

    private function imageDimensions(string $path,string $ext):array
    {
        if(!is_file($path)||is_link($path)||!is_readable($path)||filesize($path)<16||filesize($path)>self::MAX_IMAGE_BYTES){
            throw new RuntimeException('PI_VISUAL_IMAGE_SIZE_HOLD');
        }
        $info=@getimagesize($path);
        $kind=$ext==='png'?IMAGETYPE_PNG:IMAGETYPE_JPEG;
        if(!is_array($info)||$info[2]!==$kind||$info[0]<1||$info[1]<1||$info[0]>8000||$info[1]>8000
            ||$info[0]*$info[1]>20_000_000){
            throw new RuntimeException('PI_VISUAL_IMAGE_TYPE_OR_DIMENSION_HOLD');
        }
        return [$info[0],$info[1]];
    }

    private function run(array $argv,int $timeout,int $limit):string
    {
        $p=new Process($argv);$p->setTimeout($timeout);$out='';$stderr=0;
        try{
            $p->run(static function(string $type,string $chunk)use(&$out,&$stderr,$limit,$p):void{
                if($type===Process::OUT){
                    if(strlen($out)+strlen($chunk)>$limit){throw new RuntimeException('PI_VISUAL_OUTPUT_LIMIT_HOLD');}
                    $out.=$chunk;$p->clearOutput();
                }else{
                    $stderr+=strlen($chunk);$p->clearErrorOutput();
                    if($stderr>65536){throw new RuntimeException('PI_VISUAL_STDERR_LIMIT_HOLD');}
                }
            });
            if(!$p->isSuccessful()){throw new RuntimeException('PI_VISUAL_PROCESS_EXIT_HOLD');}
            return $out;
        }catch(\Symfony\Component\Process\Exception\ProcessTimedOutException){
            throw new RuntimeException('PI_VISUAL_PROCESS_TIMEOUT_HOLD');
        }finally{if($p->isRunning()){$p->stop(0.5);}}
    }

    /** Candidate TSV evidence from a single raster. OCR confidence is not legal or semantic confidence. */
    public function parse(string $tsv,string $sha,string $rasterSha,int $page,int $documentPages,int $width,int $height,string $format,bool $gridView=false,?string $ocrSha=null):array
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$rasterSha)
            ||!in_array($format,['pdf','image'],true)||$page<1||$documentPages<1||$documentPages>10000||$page>$documentPages
            ||($format==='image'&&($page!==1||$documentPages!==1))||$width<1||$height<1
            ||$width>8000||$height>8000||$width*$height>20_000_000
            ||strlen($tsv)>self::MAX_TSV_BYTES||!preg_match('//u',$tsv)){
            throw new RuntimeException('PI_VISUAL_TSV_CONTRACT_HOLD');
        }
        $ocrSha??=$rasterSha;
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$ocrSha)||(!$gridView&&$ocrSha!==$rasterSha))
            throw new RuntimeException('PI_VISUAL_OCR_INPUT_PIN_HOLD');
        $rows=preg_split('/\r\n|\n/',$tsv);
        if(end($rows)===''){array_pop($rows);}
        if(array_shift($rows)!=="level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext"){
            throw new RuntimeException('PI_VISUAL_TSV_HEADER_HOLD');
        }
        $fragments=[];$seen=[];$pageRows=0;$nonwords=0;
        foreach($rows as $index=>$raw){
            $v=explode("\t",$raw,12);
            if(count($v)!==12||!preg_match('/\A[1-5]\z/D',$v[0])||$v[1]!=='1'){
                throw new RuntimeException('PI_VISUAL_TSV_ROW_HOLD');
            }
            for($i=2;$i<=9;$i++){
                if(!preg_match('/\A\d{1,8}\z/D',$v[$i])){throw new RuntimeException('PI_VISUAL_TSV_ROW_HOLD');}
            }
            if($v[0]==='1'){
                if(++$pageRows!==1||$index!==0||$v[6]!=='0'||$v[7]!=='0'||(int)$v[8]!==$width||(int)$v[9]!==$height){
                    throw new RuntimeException('PI_VISUAL_TSV_PAGE_HOLD');
                }
            }elseif(!$pageRows){throw new RuntimeException('PI_VISUAL_TSV_PAGE_HOLD');}
            if($v[0]!=='5'){
                if($v[11]!==''){throw new RuntimeException('PI_VISUAL_TSV_NONWORD_HOLD');}
                $nonwords++;continue;
            }
            $x=(int)$v[6];$y=(int)$v[7];$w=(int)$v[8];$h=(int)$v[9];$conf=$v[10];$text=$v[11];
            if($w<1||$h<1||$x+$w>$width||$y+$h>$height||$text===''||strlen($text)>65536
                ||str_contains($text,"\0")||!preg_match('/\A(?:\d{1,3})(?:\.\d{1,12})?\z/D',$conf)
                ||(float)$conf>100||count($fragments)>=25000){
                throw new RuntimeException('PI_VISUAL_TSV_WORD_HOLD');
            }
            $key=implode(':',array_slice($v,2,4));
            if(isset($seen[$key])){throw new RuntimeException('PI_VISUAL_TSV_DUPLICATE_WORD_HOLD');}
            $seen[$key]=true;$number=count($fragments)+1;
            $fragments[]=['locator'=>$format.'#page='.$page.($gridView?'/ocr-grid-word=':'/ocr-word=').$number,'kind'=>'ocr_word_candidate',
                'text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),'metadata'=>[
                    'page'=>$page,'word'=>$number,'box'=>[$x,$y,$x+$w,$y+$h],
                    'coordinate_space'=>'RASTER_PIXELS','raster_sha256'=>$rasterSha,'ocr_input_raster_sha256'=>$ocrSha,'ocr_confidence_raw'=>$conf,
                    'tsv_row'=>$index+2,'tsv_row_sha256'=>strtoupper(hash('sha256',$raw))]];
        }
        if($pageRows!==1){throw new RuntimeException('PI_VISUAL_TSV_PAGE_HOLD');}
        return ['schema'=>'PI_VISUAL_EVIDENCE_INVENTORY_V1','format'=>$format,'source_sha256'=>$sha,
            'raster_sha256'=>$rasterSha,'page'=>$page,'document_physical_pages'=>$documentPages,'width'=>$width,'height'=>$height,
            'ocr_input_raster_sha256'=>$ocrSha,'ocr_view'=>$gridView?'RASTER_GRID':'STANDARD','fragment_count'=>count($fragments),'nonword_rows'=>$nonwords,'fragments'=>$fragments,
            'state'=>$fragments?'OCR_CANDIDATE_ONLY':'OCR_NO_WORDS_REVIEW_REQUIRED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Alternate per-cell OCR evidence, validated against the existing partition.
     * Keep both observations even if they disagree; no automatic overwrite. */
    public function cellOcrView(array $inventory,array $table):array
    {
        if($table!==$this->reconstructGrid($inventory)||$table['state']!=='POSITION_CANDIDATE')
            throw new RuntimeException('PI_CELL_VIEW_TABLE_HOLD');
        $a=$inventory['cell_ocr_observation']??[];
        if(($a['schema']??null)!=='PI_CELL_OCR_VIEW_V1')return ['state'=>'CELL_ADAPTER_HOLD','cells'=>[]];
        $profile=$inventory['cell_ocr_profile']??'GRID_CLEANED_DEFAULT';
        if(!in_array($profile,['GRID_CLEANED_DEFAULT','ORIGINAL_GRAYSCALE'],true)||($a['profile']??'GRID_CLEANED_DEFAULT')!==$profile)
            throw new RuntimeException('PI_CELL_VIEW_PROFILE_HOLD');
        $original=$profile==='ORIGINAL_GRAYSCALE';
        if(($a['input_sha256']??null)!==($original?$table['raster_sha256']:$table['ocr_input_raster_sha256'])||!is_array($a['cells']??null)
            ||count($a['cells'])!==count($table['cells']))throw new RuntimeException('PI_CELL_VIEW_PIN_HOLD');
        $out=[];$seen=[];$den=0;
        foreach($table['cells'] as $k=>$base){
            $z=$a['cells'][$k];
            foreach(['row','row_end','column','column_end','box'] as $key)
                if(($z[$key]??null)!==$base[$key])throw new RuntimeException('PI_CELL_VIEW_COORDINATE_HOLD');
            $hash=$z['crop_sha256']??null;$width=$z['crop_width']??null;$height=$z['crop_height']??null;
            if(!is_string($hash)||!preg_match('/\A[A-F0-9]{64}\z/D',$hash)||!is_int($width)||!is_int($height))
                throw new RuntimeException('PI_CELL_VIEW_CROP_HOLD');
            [$x0,$y0,$x1,$y1]=$base['box'];$margin=min($original?4:8,intdiv($x1-$x0,8),intdiv($y1-$y0,8));$scale=$z['scale']??null;
            if(!in_array($scale,$original?[1,2,3]:[1,2],true)||($z['padding']??null)!==12||!in_array($z['psm']??null,['6','7'],true)
                ||$width!==($x1-$x0-2*$margin)*$scale+24||$height!==($y1-$y0-2*$margin)*$scale+24
                ||($z['origin']??null)!==[$x0+$margin,$y0+$margin])
                throw new RuntimeException('PI_CELL_VIEW_CROP_HOLD');
            $rec=$base;$rec['whole_page_text']=$base['text'];$rec['whole_page_word_ids']=$base['word_ids'];
            $rec['crop_sha256']=$hash;$rec['crop_origin']=$z['origin'];$rec['crop_scale']=$scale;$rec['crop_padding']=12;$rec['crop_psm']=$z['psm'];$rec['crop_words']=[];$rec['crop_state']=$z['state'];
            $rec['text']='';$rec['word_ids']=[];
            if($z['state']==='TSV_CANDIDATE'){
                $parsed=$this->parse($z['tsv'],$hash,$hash,1,1,$width,$height,'image');
                foreach($parsed['fragments'] as $f){
                    $m=$f['metadata'];$b=$m['box'];$o=$z['origin'];
                    $box=[$o[0]+($b[0]-12)/$scale,$o[1]+($b[1]-12)/$scale,$o[0]+($b[2]-12)/$scale,$o[1]+($b[3]-12)/$scale];
                    $loc='pdf-or-image#page='.$table['page'].'/cell='.$base['row'].':'.$base['column'].($original?'/profile=ORIGINAL_GRAYSCALE':'').'/crop='.$hash.'/word='.$m['word'];
                    $eid=strtoupper(hash('sha256',$table['source_sha256']."\0".$loc));
                    if(isset($seen[$eid]))throw new RuntimeException('PI_CELL_VIEW_DUPLICATE_HOLD');
                    $seen[$eid]=true;$den++;
                    $rec['crop_words'][]=['evidence_id'=>$eid,'locator'=>$loc,'text'=>$f['text'],'text_sha256'=>$f['text_sha256'],
                        'box'=>$box,'crop_box'=>$b,'ocr_confidence_raw'=>$m['ocr_confidence_raw'],'tsv_row_sha256'=>$m['tsv_row_sha256']];
                    $rec['word_ids'][]=$eid;
                }
                $rec['text']=implode(' ',array_column($rec['crop_words'],'text'));
                $rec['crop_state']=$rec['word_ids']?'OCR_CANDIDATE_ONLY':'NO_OCR_WORDS_UNVERIFIED';
            }elseif(!in_array($z['state'],['BUDGET_HOLD','OCR_EXECUTION_HOLD'],true))throw new RuntimeException('PI_CELL_VIEW_STATE_HOLD');
            $rec['agreement']=$rec['text']===$base['text']&&$rec['word_ids']?'EXACT_TEXT_AGREEMENT':'DISTINCT_OR_UNRESOLVED_VIEW';
            $out[]=$rec;
        }
        return ['state'=>'ALTERNATE_CANDIDATES_ONLY','cells'=>$out,'word_count'=>$den,'input_sha256'=>$a['input_sha256'],
            'source_sha256'=>$table['source_sha256'],'page'=>$table['page'],'numeric_admission'=>0,'production_admission'=>'DENIED']
            +($original?['profile'=>$profile]:[]);
    }

}
