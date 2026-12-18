<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Conservative Cairo rectangle extraction. Unsupported paths are not guessed. */
final class PdfVectorGridEvidence
{
    public function readPage(string $file,string $sha,array $page):array
    {
        if(!is_file($file)||is_link($file)||strtoupper(hash_file('sha256',$file))!==$sha)
            throw new RuntimeException('PI_VECTOR_SOURCE_HOLD');
        $attempts=[];$seen=[];
        foreach((new NativePdfAnnexIntelligence)->extractorCommands($file) as $candidate){
            $args=$candidate['argv'];$i=array_search('-layout',$args,true);
            if($i===false||$i<1)continue;
            $exe=$args[$i-1];
            $args[$i-1]=preg_replace('/pdftotext(\.exe)?$/i','pdftocairo$1',$exe);
            if($args[$i-1]===$exe)continue;
            $pdf=$args[$i+3];
            $args=array_merge(array_slice($args,0,$i),['-f',(string)$page['page'],'-l',(string)$page['page'],'-svg',$pdf,'-']);
            $key=json_encode($args);
            if(isset($seen[$key]))continue;
            $seen[$key]=true;$proc=null;
            try{
                $proc=new Process($args);$proc->setTimeout(20);$svg='';$err=0;
                $proc->run(static function($type,$chunk)use(&$svg,&$err,$proc){
                    if($type===Process::OUT){$svg.=$chunk;$proc->clearOutput();if(strlen($svg)>12000000)throw new RuntimeException('PI_VECTOR_SIZE_HOLD');}
                    else{$err+=strlen($chunk);$proc->clearErrorOutput();if($err>65536)throw new RuntimeException('PI_VECTOR_STDERR_HOLD');}
                });
                if(!$proc->isSuccessful()){$attempts[]=['method'=>$candidate['label'],'state'=>'EXIT_HOLD'];continue;}
                $r=$this->parse($svg,$page);
                if(strtoupper(hash_file('sha256',$file))!==$sha)throw new RuntimeException('PI_VECTOR_SOURCE_DRIFT_HOLD');
                $attempts[]=['method'=>$candidate['label'],'state'=>$r['state']];
                if($r['state']==='GRID_CANDIDATE')return $r+['attempts'=>$attempts,'source_sha256'=>$sha];
            }catch(\Exception $e){
                if($e->getMessage()==='PI_VECTOR_SOURCE_DRIFT_HOLD')throw $e;
                $attempts[]=['method'=>$candidate['label'],'state'=>'PARSE_OR_PROCESS_HOLD'];
            }finally{if($proc&&$proc->isRunning())$proc->stop(0.5);}
        }
        return ['state'=>'HOLD','rectangles'=>[],'attempts'=>$attempts,'source_sha256'=>$sha];
    }

    public function parse(string $svg,array $page):array
    {
        if(strlen($svg)>12000000||preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$svg))
            throw new RuntimeException('PI_VECTOR_XML_HOLD');
        $doc=new DOMDocument;$old=libxml_use_internal_errors(true);
        try{if(!$doc->loadXML($svg,LIBXML_NONET))throw new RuntimeException('PI_VECTOR_XML_HOLD');}
        finally{libxml_clear_errors();libxml_use_internal_errors($old);}
        $root=$doc->documentElement;$xp=new DOMXPath($doc);
        if(!$root||$root->localName!=='svg')throw new RuntimeException('PI_VECTOR_ROOT_HOLD');
        $v=preg_split('/[\s,]+/',trim($root->getAttribute('viewBox')));
        if(count($v)!==4||count(array_filter($v,'is_numeric'))!==4
            ||abs((float)$v[0])>0.01||abs((float)$v[1])>0.01
            ||abs((float)$v[2]-$page['width'])>0.5||abs((float)$v[3]-$page['height'])>0.5)
            throw new RuntimeException('PI_VECTOR_FRAME_HOLD');
        $rect=[];$seen=[];$hash=strtoupper(hash('sha256',$svg));
        $num='(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)';
        $pattern='~^\s*M\s+'.$num.'\s+'.$num.'\s+L\s+'.$num.'\s+'.$num.'\s+L\s+'.$num.'\s+'.$num.'\s+L\s+'.$num.'\s+'.$num.'\s+Z(?:\s+M\s+'.$num.'\s+'.$num.')?\s*$~';
        foreach($xp->query('//*[local-name()="path" and not(ancestor::*[local-name()="defs"])]') as $i=>$node){
            if($i>20000)throw new RuntimeException('PI_VECTOR_PATH_LIMIT_HOLD');
            if(!$node->hasAttribute('stroke')||$node->getAttribute('stroke')==='none'
                ||($node->hasAttribute('stroke-opacity')&&(float)$node->getAttribute('stroke-opacity')<=0)
                ||$xp->query('ancestor::*[@transform or @clip-path or @mask]',$node)->length)continue;
            if(!preg_match($pattern,$node->getAttribute('d'),$m))continue;
            $t=[1,0,0,1,0,0];
            if($node->hasAttribute('transform')){
                $tr=$node->getAttribute('transform');
                if(!preg_match('~^matrix\(\s*'.$num.'[\s,]+'.$num.'[\s,]+'.$num.'[\s,]+'.$num.'[\s,]+'.$num.'[\s,]+'.$num.'\s*\)$~',$tr,$tm))continue;
                $t=array_map('floatval',array_slice($tm,1,6));
            }
            if(abs($t[1])>0.00001||abs($t[2])>0.00001)continue;
            $pts=[];
            for($j=1;$j<=7;$j+=2)$pts[]=[$t[0]*(float)$m[$j]+$t[4],$t[3]*(float)$m[$j+1]+$t[5]];
            $xs=array_column($pts,0);$ys=array_column($pts,1);
            $b=[min($xs),min($ys),max($xs),max($ys)];
            if($b[2]-$b[0]<3||$b[3]-$b[1]<3||$b[0]<-0.5||$b[1]<-0.5||$b[2]>$page['width']+0.5||$b[3]>$page['height']+0.5)continue;
            $corners=[];
            foreach($pts as $p){
                $x=abs($p[0]-$b[0])<0.01?0:(abs($p[0]-$b[2])<0.01?1:-1);
                $y=abs($p[1]-$b[1])<0.01?0:(abs($p[1]-$b[3])<0.01?1:-1);
                if($x<0||$y<0)continue 2;
                $corners[$x.':'.$y]=true;
            }
            if(count($corners)!==4)continue;
            for($j=0;$j<4;$j++){ $a=$pts[$j];$z=$pts[($j+1)%4];if(abs($a[0]-$z[0])>0.01&&abs($a[1]-$z[1])>0.01)continue 2; }
            $key=implode(',',array_map(fn($v)=>round($v,2),$b));
            if(isset($seen[$key]))continue;
            $seen[$key]=true;
            $rect[]=['box'=>$b,'path_index'=>$i+1,'svg_sha256'=>$hash];
            if(count($rect)>5000)throw new RuntimeException('PI_VECTOR_RECT_LIMIT_HOLD');
        }
        return ['state'=>$rect?'GRID_CANDIDATE':'HOLD','rectangles'=>$rect,'svg_sha256'=>$hash];
    }
}
