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

    public function read(string $path,string $sha,?int $page=null,?int $documentPages=null,bool $autoOrientation=false):array
    {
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
        $finder=new ExecutableFinder;
        $tess=$finder->find('tesseract');
        if($tess===null){throw new RuntimeException('PI_VISUAL_TESSERACT_UNAVAILABLE_HOLD');}
        $renderer=$ext==='pdf'?$finder->find('pdftoppm'):null;
        if($ext==='pdf'&&$renderer===null){throw new RuntimeException('PI_VISUAL_POPPLER_UNAVAILABLE_HOLD');}
        $work=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'pi-visual-'.bin2hex(random_bytes(16));
        if(!mkdir($work,0700)){throw new RuntimeException('PI_VISUAL_TEMP_HOLD');}
        $raster=$source;$rendered=$work.DIRECTORY_SEPARATOR.'page.png';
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
            $psm=$autoOrientation?1:3;
            $tsv=$this->run([$tess,$raster,'stdout','-l','ind+eng','--psm',(string)$psm,'tsv'],75,self::MAX_TSV_BYTES);
            if(!hash_equals($sha,strtoupper((string)hash_file('sha256',$source)))
                ||!hash_equals($rasterSha,strtoupper((string)hash_file('sha256',$raster)))){
                throw new RuntimeException('PI_VISUAL_SOURCE_DRIFT_HOLD');
            }
            return $this->parse($tsv,$sha,$rasterSha,$page,$documentPages,$width,$height,$ext==='pdf'?'pdf':'image')
                +['engine_version'=>$match[0],'language'=>'ind+eng','page_segmentation_mode'=>$psm,'rotation_correction'=>$autoOrientation?'ENGINE_OSD_ENABLED_UNVERIFIED':'NOT_PERFORMED',
                    'language_model_pin'=>'NOT_VERIFIED','render_scale_max_pixels'=>$ext==='pdf'?3200:null];
        }finally{
            if(is_file($rendered)){unlink($rendered);}
            rmdir($work);
        }
    }


    /** Image-object presence is a routing signal only, not image coverage or text detection. */
    public function probePdfImages(string $path,string $sha,int $first,int $last):array
    {
        if($first<1||$last<$first||$last-$first+1>20||!is_file($path)||is_link($path)
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||strtoupper((string)hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_VISUAL_IMAGE_PROBE_SOURCE_HOLD');
        $exe=(new ExecutableFinder)->find('pdfimages');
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
    public function parse(string $tsv,string $sha,string $rasterSha,int $page,int $documentPages,int $width,int $height,string $format):array
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$rasterSha)
            ||!in_array($format,['pdf','image'],true)||$page<1||$documentPages<1||$documentPages>10000||$page>$documentPages
            ||($format==='image'&&($page!==1||$documentPages!==1))||$width<1||$height<1
            ||$width>8000||$height>8000||$width*$height>20_000_000
            ||strlen($tsv)>self::MAX_TSV_BYTES||!preg_match('//u',$tsv)){
            throw new RuntimeException('PI_VISUAL_TSV_CONTRACT_HOLD');
        }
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
            $fragments[]=['locator'=>$format.'#page='.$page.'/ocr-word='.$number,'kind'=>'ocr_word_candidate',
                'text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),'metadata'=>[
                    'page'=>$page,'word'=>$number,'box'=>[$x,$y,$x+$w,$y+$h],
                    'coordinate_space'=>'RASTER_PIXELS','raster_sha256'=>$rasterSha,'ocr_confidence_raw'=>$conf,
                    'tsv_row'=>$index+2,'tsv_row_sha256'=>strtoupper(hash('sha256',$raw))]];
        }
        if($pageRows!==1){throw new RuntimeException('PI_VISUAL_TSV_PAGE_HOLD');}
        return ['schema'=>'PI_VISUAL_EVIDENCE_INVENTORY_V1','format'=>$format,'source_sha256'=>$sha,
            'raster_sha256'=>$rasterSha,'page'=>$page,'document_physical_pages'=>$documentPages,'width'=>$width,'height'=>$height,
            'fragment_count'=>count($fragments),'nonword_rows'=>$nonwords,'fragments'=>$fragments,
            'state'=>$fragments?'OCR_CANDIDATE_ONLY':'OCR_NO_WORDS_REVIEW_REQUIRED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
