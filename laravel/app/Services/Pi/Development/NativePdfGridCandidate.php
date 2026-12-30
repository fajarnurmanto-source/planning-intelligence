<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Read-only Poppler vector/word geometry. No OCR, semantic admission or archive mutation. */
final class NativePdfGridCandidate
{
    public const VERSION='PI_PHP_POPPLER_NATIVE_GRID_V2';
    public const SPACE='PDF_PAGE_POINTS_TOP_LEFT';
    private const EPS=0.12;

    private function exe(string $name):string
    {
        $configured=getenv('PI_VISUAL_'.strtoupper($name));
        $exe=$configured!==false?$configured:(new ExecutableFinder)->find($name);
        if(!is_string($exe)||!is_file($exe)||is_link($exe)||!is_readable($exe)
            ||!preg_match('~\A(?:[A-Za-z]:[\\\\/]|/)~',$exe)
            ||preg_match('~[\\\\/]Microsoft[\\\\/]WindowsApps[\\\\/]~i',$exe))
            throw new RuntimeException('PI_NATIVE_GRID_ENGINE_UNAVAILABLE');
        return $exe;
    }

    private function run(array $argv,int $limit,int $seconds=30):string
    {
        $p=new Process($argv);$p->setTimeout($seconds);$out='';$err=0;
        try{
            $p->run(static function($type,$chunk)use($p,$limit,&$out,&$err){
                if($type===Process::OUT){$out.=$chunk;$p->clearOutput();if(strlen($out)>$limit)throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');}
                else{$err+=strlen($chunk);$p->clearErrorOutput();if($err>65536)throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');}
            });
            if(!$p->isSuccessful())throw new RuntimeException('PI_NATIVE_GRID_ENGINE_EXECUTION_HOLD');
            return $out;
        }catch(\Symfony\Component\Process\Exception\ProcessTimedOutException){throw new RuntimeException('PI_NATIVE_GRID_ENGINE_TIMEOUT_HOLD');}
        finally{if($p->isRunning())$p->stop(0.5);}
    }

    private function pin(string $path,string $sha):void
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!is_file($path)||is_link($path)||!is_readable($path)
            ||filesize($path)>80*1024*1024||strtoupper(hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_NATIVE_GRID_SOURCE_PIN_HOLD');
    }

    private static function xml(string $raw):DOMDocument
    {
        if(preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$raw))throw new RuntimeException('PI_NATIVE_GRID_XML_HOLD');
        $d=new DOMDocument;$old=libxml_use_internal_errors(true);
        try{if(!$d->loadXML($raw,LIBXML_NONET))throw new RuntimeException('PI_NATIVE_GRID_XML_HOLD');}
        finally{libxml_clear_errors();libxml_use_internal_errors($old);}
        return $d;
    }

    /** Preserve Poppler block, line and word ordinal in the actual XHTML. */
    private function words(string $xml,array $native):array
    {
        $xml=preg_replace('~<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1\.0 Transitional//EN"\s+"http://www\.w3\.org/TR/xhtml1/DTD/xhtml1-transitional\.dtd">~','',$xml,1);
        $xp=new DOMXPath(self::xml($xml));$out=[];$i=0;
        foreach($xp->query('//*[local-name()="block"]') as $bi=>$block)
            foreach($xp->query('.//*[local-name()="line"]',$block) as $li=>$line)
                foreach($xp->query('./*[local-name()="word"]',$line) as $wi=>$word){
                    $n=$native[$i]??null;
                    if(!$n||$n['text']!==$word->textContent)throw new RuntimeException('PI_NATIVE_GRID_WORD_SCOPE_HOLD');
                    $out[]=['source_word_index'=>$i,'text'=>$n['text'],'bbox'=>$n['box'],'block'=>$bi,'line'=>$li,'word'=>$wi,
                        'native_evidence_id'=>$n['evidence_id'],'text_sha256'=>$n['text_sha256']];$i++;
                }
        if($i!==count($native)||$i>50000)throw new RuntimeException('PI_NATIVE_GRID_WORD_SCOPE_HOLD');
        return $out;
    }

    private function svg(string $path,int $page):string
    {
        $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'pi-b12-'.bin2hex(random_bytes(12));
        if(!mkdir($dir,0700))throw new RuntimeException('PI_NATIVE_GRID_TEMP_HOLD');
        $f=$dir.DIRECTORY_SEPARATOR.'page.svg';
        try{
            $this->run([$this->exe('pdftocairo'),'-f',(string)$page,'-l',(string)$page,'-svg',$path,$f],65536);
            if(!is_file($f)||is_link($f)||filesize($f)>12000000)throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
            $s=file_get_contents($f);if($s===false)throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');return $s;
        }finally{if(is_file($f)&&!is_link($f))unlink($f);rmdir($dir);}
    }

    /** Cairo axis-aligned line/path evidence. Curves, clips, transforms of ancestors,
     * dashed strokes and broad fills are deliberately not inferred as table borders. */
    private function segments(string $svg,float $w,float $h,bool $filledOnly):array
    {
        $doc=self::xml($svg);$xp=new DOMXPath($doc);$root=$doc->documentElement;
        $vb=preg_split('/[\s,]+/',trim($root->getAttribute('viewBox')));
        if($root->localName!=='svg'||count($vb)!==4||count(array_filter($vb,'is_numeric'))!==4
            ||abs((float)$vb[0])>.01||abs((float)$vb[1])>.01||abs((float)$vb[2]-$w)>.01||abs((float)$vb[3]-$h)>.01)
            throw new RuntimeException('PI_NATIVE_GRID_FRAME_HOLD');
        $out=[];$rules=[];$joints=[];$num='[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d+)?';
         $add=static function(array $a,array $b,bool $joint=false)use(&$out,$w,$h){
            if(min($a[0],$b[0],$a[1],$b[1])<-.01||max($a[0],$b[0])>$w+.01||max($a[1],$b[1])>$h+.01)return;
            if(abs($a[0]-$b[0])<=.005&&abs($a[1]-$b[1])>=($joint?.001:3))$s=['v',round(($a[0]+$b[0])/2,3),round(min($a[1],$b[1]),3),round(max($a[1],$b[1]),3)];
            elseif(abs($a[1]-$b[1])<=.005&&abs($a[0]-$b[0])>=($joint?.001:3))$s=['h',round(($a[1]+$b[1])/2,3),round(min($a[0],$b[0]),3),round(max($a[0],$b[0]),3)];
            else return;
            $key=implode(':',$s);if(!$joint||!isset($out[$key]))$out[$key]=$s+[4=>$joint];
            if(count($out)>2500)throw new RuntimeException('PI_NATIVE_GRID_SEGMENT_LIMIT_HOLD');
        };
        foreach($xp->query('//*[local-name()="path" and not(ancestor::*[local-name()="defs"])]') as $i=>$node){
            if($i>20000)throw new RuntimeException('PI_NATIVE_GRID_PATH_LIMIT_HOLD');
            if($xp->query('ancestor::*[@transform or @clip-path or @mask or @opacity or @style]',$node)->length
                ||$node->hasAttribute('clip-path')||$node->hasAttribute('mask'))continue;
            $style=[];foreach(explode(';',$node->getAttribute('style')) as $item){$kv=explode(':',$item,2);if(count($kv)===2)$style[trim($kv[0])]=trim($kv[1]);}
            $attr=static fn($k,$default='')=>$node->hasAttribute($k)?$node->getAttribute($k):($style[$k]??$default);
            if((float)$attr('opacity','1')<=0)continue;
            $stroke=$attr('stroke','none')!=='none'&&(float)$attr('stroke-opacity','1')>0
                &&in_array($attr('stroke-dasharray','none'),['none',''],true)&&(float)$attr('stroke-width','1')<=5;
            $fill=$attr('fill','black')!=='none'&&(float)$attr('fill-opacity','1')>0;
            if(($filledOnly&&!$fill)||(!$filledOnly&&!$stroke&&!$fill))continue;
            $t=[1,0,0,1,0,0];
            if($node->hasAttribute('transform')){
                $re='~^matrix\(\s*('.$num.')[\s,]+('.$num.')[\s,]+('.$num.')[\s,]+('.$num.')[\s,]+('.$num.')[\s,]+('.$num.')\s*\)$~';
                if(!preg_match($re,$node->getAttribute('transform'),$m))continue;
                $t=array_map('floatval',array_slice($m,1));
                if(abs($t[1])>.000001||abs($t[2])>.000001)continue;
            }
            $d=$node->getAttribute('d');
            if(!preg_match('~\A\s*(?:[ML]\s*'.$num.'[\s,]+'.$num.'\s*|Z\s*)+\z~D',$d))continue;
            preg_match_all('~([ML])\s*('.$num.')[\s,]+('.$num.')|Z~',$d,$m,PREG_SET_ORDER);
            $paths=[];$pts=[];$closed=false;
            foreach($m as $cmd){
                if($cmd[0]==='Z'){if($pts)$paths[]=[$pts,true];$pts=[];continue;}
                if($cmd[1]==='M'){if($pts)$paths[]=[$pts,false];$pts=[];}
                $pts[]=[$t[0]*(float)$cmd[2]+$t[4],$t[3]*(float)$cmd[3]+$t[5]];
            }
            if($pts)$paths[]=[$pts,false];
            foreach($paths as [$points,$closed]){
                $n=count($points);if($n<2)continue;
                if(!$filledOnly&&$stroke){
                    for($k=1;$k<$n;$k++)$add($points[$k-1],$points[$k]);
                    if($closed)$add($points[$n-1],$points[0]);
                }
                if(!$fill||!$closed||$n!==4)continue;
                $xs=array_column($points,0);$ys=array_column($points,1);
                $x0=min($xs);$x1=max($xs);$y0=min($ys);$y1=max($ys);
                $corners=[];foreach($points as [$x,$y]){
                    if(min(abs($x-$x0),abs($x-$x1))>.005||min(abs($y-$y0),abs($y-$y1))>.005)continue 2;
                    $corners[(abs($x-$x0)<.005?'0':'1').(abs($y-$y0)<.005?'0':'1')]=1;
                }
                if(count($corners)!==4)continue;
                $dx=$x1-$x0;$dy=$y1-$y0;$paint=$attr('fill','black');
                if($dx<=0||$dy<=0)continue;
                // Explicit filled junctions are evidence, not a global gap tolerance.
                // Keep actual bounded rectangles; ignore near-white backgrounds.
                $dark=$paint==='black'||(preg_match('~^rgb\(\s*([0-9.]+)%\s*,\s*([0-9.]+)%\s*,\s*([0-9.]+)%\s*\)$~',$paint,$rgb)&&min((float)$rgb[1],(float)$rgb[2],(float)$rgb[3])<=85);
                if($dx<=2&&$dy>=5){
                    if($dark)$add([($x0+$x1)/2,$y0],[($x0+$x1)/2,$y1]);
                    if($dark)$rules[]=['v',($x0+$x1)/2,$y0,$y1,$paint];
                }elseif($dy<=2&&$dx>=5){
                    // Thin pale decoration may be a fill, not a rule; do not feed it to the closed grid.
                    if($dark)$add([$x0,($y0+$y1)/2],[$x1,($y0+$y1)/2]);
                    if($dark)$rules[]=['h',($y0+$y1)/2,$x0,$x1,$paint];
                }elseif($dx<=2&&$dy<=2&&$dark){
                    $joints[implode(':',[$x0,$y0,$x1,$y1,$paint])]=[$x0,$y0,$x1,$y1,$paint];
                }
            }
        }
        // A short rectangle can contribute only along an existing observed rule
        // whose centre axis passes through it and whose endpoint touches it.
        // Keep gaps not backed by an actual rectangle unresolved.
        if(count($rules)*count($joints)>2000000)throw new RuntimeException('PI_NATIVE_GRID_JUNCTION_LIMIT_HOLD');
        foreach($rules as [$dir,$fixed,$lo,$hi,$paint]){
            $a=$lo;$b=$hi;
            // A bounded chain of adjacent filled junction tiles can join a
            // segmented border. Each extension is separately flagged.
            for($pass=0;$pass<4;$pass++){
                $oldA=$a;$oldB=$b;
                foreach($joints as [$x0,$y0,$x1,$y1,$color]){
                    [$cross0,$cross1,$along0,$along1]=$dir==='h'?[$y0,$y1,$x0,$x1]:[$x0,$x1,$y0,$y1];
                    if($fixed<$cross0-.01||$fixed>$cross1+.01)continue;
                    if($along0<=$a+.01&&$along1>=$a-.01&&$lo-$along0<=2)$a=min($a,$along0);
                    if($along0<=$b+.01&&$along1>=$b-.01&&$along1-$hi<=2)$b=max($b,$along1);
                }
                if($a===$oldA&&$b===$oldB)break;
            }
            if($a<$lo){if($dir==='h')$add([$a,$fixed],[$lo,$fixed],true);else $add([$fixed,$a],[$fixed,$lo],true);}
            if($b>$hi){if($dir==='h')$add([$hi,$fixed],[$b,$fixed],true);else $add([$fixed,$hi],[$fixed,$b],true);}
        }
        return array_values($out);
    }

    private static function root(array &$parents,int $i):int
    {while($parents[$i]!==$i){$parents[$i]=$parents[$parents[$i]];$i=$parents[$i];}return $i;}
    private static function union(array &$p,int $i,int $j):void{$p[self::root($p,$i)]=self::root($p,$j);}
    private static function connected(array $a,array $b):bool
    {
        $e=self::EPS;
        if($a[0]===$b[0])return abs($a[1]-$b[1])<=$e&&min($a[3],$b[3])+ $e>=max($a[2],$b[2]);
        if($a[0]==='h')[$a,$b]=[$b,$a];
        return $a[1]>=$b[2]-$e&&$a[1]<=$b[3]+$e&&$b[1]>=$a[2]-$e&&$b[1]<=$a[3]+$e;
    }
    private static function edges(array $values):array
    {sort($values,SORT_NUMERIC);$out=[];foreach($values as $v)if(!$out||$v-end($out)>self::EPS)$out[]=$v;return $out;}
    /** 1 full observed border; 0 absent; -1 partial/ambiguous. */
    private static function line(array $s,string $dir,float $fixed,float $a,float $b):int
    {
        $intervals=[];$substantive=false;
        foreach($s as $v)if($v[0]===$dir&&abs($v[1]-$fixed)<=self::EPS&&min($v[3],$b)>max($v[2],$a)){
            $l=max($a,$v[2]);$r=min($b,$v[3]);
            $intervals[]=[$l,$r];if(!($v[4]??false)&&$r-$l>self::EPS)$substantive=true;
        }
        if(!$intervals)return 0;
        // Corner tiles that spill into the adjacent slot alone are not a
        // divider; this preserves intentional merged cells.
        if(!$substantive)return 0;
        sort($intervals);$cursor=$a;$gap=0.0;
        foreach($intervals as [$l,$r]){if($l>$cursor)$gap+=$l-$cursor;$cursor=max($cursor,$r);}
        $gap+=max(0,$b-$cursor);
        if($gap<=self::EPS)return 1;
        return $b-$a-$gap<=self::EPS?0:-1;
    }

    /** Closed rectangular components with rectangular merged slots. */
    private function partitions(array $s):array
    {
        $n=count($s);if(!$n)return [];
        $parents=range(0,$n-1);
        for($i=0;$i<$n;$i++)for($j=$i+1;$j<$n;$j++)if(self::connected($s[$i],$s[$j]))self::union($parents,$i,$j);
        $groups=[];foreach($s as $i=>$v)$groups[self::root($parents,$i)][]=$v;$out=[];
        foreach($groups as $g){
            $xs=self::edges(array_column(array_filter($g,fn($v)=>$v[0]==='v'),1));
            $ys=self::edges(array_column(array_filter($g,fn($v)=>$v[0]==='h'),1));
            $nr=count($ys)-1;$nc=count($xs)-1;
            if($nr<2||$nc<2||$nr>100||$nc>100||$nr*$nc>1000)continue;
            foreach([$xs,$ys] as $axis)for($i=1;$i<count($axis);$i++)if($axis[$i]-$axis[$i-1]<2)continue 3;
            $p=range(0,$nr*$nc-1);
            for($r=0;$r<$nr;$r++)for($c=0;$c<=$nc;$c++){
                $v=self::line($g,'v',$xs[$c],$ys[$r],$ys[$r+1]);
                if($v<0||(($c===0||$c===$nc)&&$v!==1))continue 3;
                if(!$v)self::union($p,$r*$nc+$c,$r*$nc+$c-1);
            }
            for($r=0;$r<=$nr;$r++)for($c=0;$c<$nc;$c++){
                $v=self::line($g,'h',$ys[$r],$xs[$c],$xs[$c+1]);
                if($v<0||(($r===0||$r===$nr)&&$v!==1))continue 3;
                if(!$v)self::union($p,$r*$nc+$c,($r-1)*$nc+$c);
            }
            $cells=[];foreach($p as $i=>$v)$cells[self::root($p,$i)][]=$i;
            $rect=[];foreach($cells as $cell){
                $rr=array_map(fn($i)=>intdiv($i,$nc),$cell);$cc=array_map(fn($i)=>$i%$nc,$cell);
                $r=min($rr);$re=max($rr)+1;$c=min($cc);$ce=max($cc)+1;
                if(count($cell)!==($re-$r)*($ce-$c))continue 2;
                $rect[]=['r'=>$r,'c'=>$c,'rs'=>$re-$r,'cs'=>$ce-$c,'bbox'=>[$xs[$c],$ys[$r],$xs[$ce],$ys[$re]],'words'=>[]];
            }
            usort($rect,fn($a,$b)=>[$a['r'],$a['c']]<=>[$b['r'],$b['c']]);
            $out[]=['bbox'=>[$xs[0],$ys[0],end($xs),end($ys)],'rows'=>$nr,'columns'=>$nc,'cells'=>$rect];
            if(count($out)>20)throw new RuntimeException('PI_NATIVE_GRID_TABLE_LIMIT_HOLD');
        }
        usort($out,fn($a,$b)=>[$a['bbox'][1],$a['bbox'][0]]<=>[$b['bbox'][1],$b['bbox'][0]]);
        return $out;
    }

    private static function contains(array $a,array $b):bool{return $a[0]<=$b[0]&&$a[1]<=$b[1]&&$a[2]>=$b[2]&&$a[3]>=$b[3];}
    private static function mid(array $b):array{$x=($b[0]+$b[2])/2;$y=($b[1]+$b[3])/2;return [$x,$y,$x,$y];}
    private static function cuts(float $lo,float $hi,array $spans,float $gap):array
    {
        sort($spans);$right=$spans[0][1];$edges=[$lo];
        foreach(array_slice($spans,1) as [$left,$end]){if($left-$right>=$gap)$edges[]=($right+$left)/2;$right=max($right,$end);}
        $edges[]=$hi;return $edges;
    }
    private function borderless(array $words,array $clip,bool $gutters):array
    {
        $selected=[];foreach($words as $word)if(self::contains($clip,self::mid($word['bbox']))){
            if(!self::contains($clip,$word['bbox']))throw new RuntimeException('PI_NATIVE_GRID_BORDERLESS_CLIP_CROSSES_WORD');
            $selected[]=$word['bbox'];
        }
        if(count($selected)<6||count($selected)>10000)return [];
        $xs=self::cuts($clip[0],$clip[2],array_map(fn($b)=>[$b[0],$b[2]],$selected),8);
        $ys=self::cuts($clip[1],$clip[3],array_map(fn($b)=>[$b[1],$b[3]],$selected),1.5);
        $nc=count($xs)-1;$nr=count($ys)-1;
        if($nc<2||$nc>30||$nr<3||$nr>100)return [];
        $occupied=[];$rect=[];
        for($r=0;$r<$nr;$r++)for($c=0;$c<$nc;$c++){
            $box=[$xs[$c],$ys[$r],$xs[$c+1],$ys[$r+1]];
            foreach($selected as $b)if(self::contains($box,self::mid($b)))$occupied[$r][$c][]=$b;
            $rect[]=['r'=>$r,'c'=>$c,'rs'=>1,'cs'=>1,'bbox'=>$box,'words'=>[]];
        }
        for($r=0;$r<$nr;$r++)if(count($occupied[$r]??[])<2)return [];
        for($c=0;$c<$nc;$c++){
            $anchors=[];for($r=0;$r<$nr;$r++)if(isset($occupied[$r][$c])){
                $bs=$occupied[$r][$c];$l=min(array_column($bs,0));$rr=max(array_column($bs,2));$anchors[]=[$l,($l+$rr)/2,$rr];
            }
            if(count($anchors)<($gutters?2:3))return [];
            if(!$gutters){
                $qualified=false;for($k=0;$k<3;$k++){
                    $vals=array_column($anchors,$k);sort($vals);$n=count($vals);
                    for($i=0;$i+2<$n;$i++)if($vals[$i+2]-$vals[$i]<=2){$qualified=true;break;}
                }
                if(!$qualified)return [];
            }
        }
        return [['bbox'=>$clip,'rows'=>$nr,'columns'=>$nc,'cells'=>$rect]];
    }

    private function assign(array $tables,array $words,int $page):array
    {
        $budget=30000000;
        foreach($tables as $ix=>&$table){
            $budget-=count($words)*count($table['cells']);if($budget<0)throw new RuntimeException('PI_NATIVE_GRID_WORD_LOOKUP_LIMIT_HOLD');
            $outside=[];$warnings=[];$assigned=0;
            foreach($words as $word){
                $b=$word['bbox'];$mid=self::mid($b);$wi=$word['source_word_index'];
                if(!self::contains($table['bbox'],$mid)){$outside[]=$wi;continue;}
                $hits=[];foreach($table['cells'] as $i=>$c)if(self::contains($c['bbox'],$mid))$hits[]=$i;
                if(count($hits)!==1){$warnings[]=['word_index'=>$wi,'reason'=>'AMBIGUOUS_WORD_CELL','matches'=>count($hits)];continue;}
                $i=$hits[0];$inside=self::contains($table['cells'][$i]['bbox'],$b);
                $table['cells'][$i]['words'][]=$word+['fully_contained'=>$inside];$assigned++;
                if(!$inside)$warnings[]=['word_index'=>$wi,'reason'=>'WORD_BBOX_CROSSES_CELL'];
            }
            $table+=['locator'=>'pdf#page='.$page.'/native-grid='.($ix+1),'native_words_total'=>count($words),'assigned_words'=>$assigned,
                'outside_word_indices'=>$outside,'warnings'=>$warnings,'structure_state'=>'NATIVE_GEOMETRY_CANDIDATE_REVIEW_REQUIRED'];
            NativeGridCandidateContract::validate($table,$page,$ix+1);
        }unset($table);
        return $tables;
    }

    public function observe(string $source,string $sha,int $page,int $pages,bool $trace=false,?array $clip=null,bool $gutters=false,bool $filled=false):array
    {
        $this->pin($source,$sha);
        if($page<1||$page>$pages||$pages>10000||($gutters&&$clip===null)||($trace&&$clip!==null)||($filled&&($trace||$clip!==null||$gutters)))
            throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
        if($clip!==null){
            if(!array_is_list($clip)||count($clip)!==4)throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
            foreach($clip as $v)if(!is_numeric($v)||!is_finite((float)$v))throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
            $clip=array_map('floatval',$clip);
            if($clip[0]>=$clip[2]||$clip[1]>=$clip[3])throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
        }
        $xml=$this->run([$this->exe('pdftotext'),'-f',(string)$page,'-l',(string)$page,'-bbox-layout','-enc','UTF-8',$source,'-'],12000000);
        $native=(new PdfCoordinateEvidence)->parse($xml,$sha,1,$page,$pages);$p=$native['pages'][0];
        $info=$this->run([$this->exe('pdfinfo'),'-f',(string)$page,'-l',(string)$page,'-box',$source],65536,20);
        if(!VisualDocumentEvidence::nativeFrameMatches($info,$page,$pages,$p['width'],$p['height']))
            throw new RuntimeException('PI_NATIVE_GRID_FRAME_HOLD');
        $words=$this->words($xml,$p['words']);$segments=[];$svgHash=null;
        if($clip!==null){
            if(!self::contains([0,0,$p['width'],$p['height']],$clip))throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
            $partitions=$this->borderless($words,$clip,$gutters);
        }else{
            $svg=$this->svg($source,$page);$svgHash=strtoupper(hash('sha256',$svg));
            $segments=$this->segments($svg,$p['width'],$p['height'],$filled);
            $partitions=$this->partitions($segments);
        }
        $tables=$this->assign($partitions,$words,$page);
        $d=['schema'=>$clip===null?'PI_NATIVE_GRID_CANDIDATE_V1':'PI_NATIVE_BORDERLESS_GRID_CANDIDATE_V1','source_sha256'=>$sha,
            'physical_pages'=>$pages,'physical_page'=>$page,'coordinate_space'=>self::SPACE,'engine_version'=>self::VERSION,
            'tables'=>$tables,'word_geometry_sha256'=>strtoupper(hash('sha256',$xml)),'vector_svg_sha256'=>$svgHash,
            'geometry_coverage'=>$clip===null?'OBSERVED_CLOSED_VECTOR_COMPONENTS_ONLY':'SELECTED_CLIP_REVIEW_ONLY',
            'junction_policy'=>$clip===null?'OBSERVED_FILLED_RECTANGLE_ENDPOINTS_ONLY':null,
            'numeric_admission'=>0,'production_admission'=>'DENIED','replacement_authorized'=>false];
        if($clip!==null)$d+=['selected_clip'=>$clip,'strategy'=>$gutters?'WHITESPACE_GUTTERS_ONLY':'TEXT_ALIGNMENT_ONLY',
            'rule_absence'=>'NOT_ESTABLISHED','semantic_binding'=>'NOT_ESTABLISHED'];
        if($filled)$d['filled_rule_supplement']=['strategy'=>'THIN_FILLED_VECTOR_LINES_STRICT','segment_count'=>count($segments),
            'independent_parser_match'=>'NOT_ASSESSED','replacement_authorized'=>false];
        if($trace){
            foreach($tables as $t)foreach($t['warnings'] as $warning)if($warning['reason']==='WORD_BBOX_CROSSES_CELL')
                throw new RuntimeException('PI_NATIVE_GRID_GLYPH_TRACE_UNAVAILABLE_HOLD');
            $d['trace_supplement']=['schema'=>'PI_NATIVE_GRID_TRACE_REVIEW_V1','source_sha256'=>$sha,'physical_page'=>$page,
                'engine_version'=>self::VERSION,'records'=>[],'replacement_authorized'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        }
        $this->pin($source,$sha);
        return $d;
    }
}
