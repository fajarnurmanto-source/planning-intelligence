<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;
use Symfony\Component\Process\Process;

final class M10NativeStatisticalPipeline
{
    public static function need(bool $ok,string $reason):void {if(!$ok){throw new RuntimeException($reason);}}
    public static function number(mixed $v):bool{return (is_int($v)||is_float($v))&&is_finite((float)$v);}
    public static function load(string $path):array {
        self::need(is_file($path)&&filesize($path)<=30000000,'source missing or oversized: '.$path);$raw=file_get_contents($path);self::need(is_string($raw),'source read HOLD');$j=json_decode(preg_replace('/^\xEF\xBB\xBF/','',$raw),true,128,JSON_THROW_ON_ERROR);self::need(is_array($j),'source schema');return [$j,hash('sha256',$raw)];
    }
    public static function write(string $path,array $data):void {
        $bytes=json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);self::need(file_put_contents($path,$bytes,LOCK_EX)===strlen($bytes),'report write HOLD');
    }
    public static function bps(string $path,int $var,int $year,string $unit):array {
        [$j,$sha]=self::load($path);$v=$j['var'][0]??$j['var']??[];self::need(($v['val']??null)===$var&&($v['unit']??null)===$unit&&($j['tahun']??null)===[['val'=>$year-1900,'label'=>(string)$year]],'METADATA_HOLD '.$path);return [$j,$sha];
    }
    public static function val(array $j,int $r,int $v,int $t,int $year):float {
        $k="$r$v$t".($year-1900).'0';$x=$j['datacontent'][$k]??null;self::need(self::number($x),'VALUE_HOLD '.$k);return (float)$x;
    }
    private static function axis(array $j,string $axis,string $code,string $label):bool {
        $items=$j[$axis]??[];if(!array_is_list($items)){$items=[$items];}foreach($items as $i){if((string)($i['val']??'')===$code&&($i['label']??null)===$label){return true;}}return false;
    }
    public static function pdfPage(string $pdf,int $n):string {
        self::need(is_file($pdf)&&hash_file('sha256',$pdf)===M10NativeReconciliation::PDF_SHA,'PDF identity HOLD');
        $bin=getenv('PI_VISUAL_PDFTOTEXT')?:getenv('PI_PDFTOTEXT')?:'pdftotext';$p=new Process([$bin,'-f',(string)$n,'-l',(string)$n,'-layout','-enc','UTF-8',$pdf,'-']);$p->setTimeout(45);$p->mustRun();$t=$p->getOutput();self::need(mb_check_encoding($t,'UTF-8')&&strlen($t)<4000000&&hash_file('sha256',$pdf)===M10NativeReconciliation::PDF_SHA,'PDF text HOLD');return $t;
    }
    public static function ranges(string $text,bool $growth=false):array {
        $prefix=$growth?'Pertumbuhan\s+Ekonomi\s+Persen\s+':'Persen\s+(?:5,8\s+)?';
        $pattern=$growth?'(5,05\s*[-–−]\s*6,02\s+(?:\d+,\d+\s*[-–−]\s*\d+,\d+\s*){5})':'(5,42\s*[-–−]\s*5,80\s+5,41\s*[-–−]\s*5,71\s+5,30\s*[-–−]\s*5,61\s+5,20\s*[-–−]\s*5,51\s+4,97\s*[-–−]\s*5,41\s+4,78\s*[-–−]\s*5,31)';
        self::need(preg_match('/'.$prefix.$pattern.'/u',$text,$m)===1,'Target row HOLD');preg_match_all('/(\d+,\d+)\s*[-–−]\s*(\d+,\d+)/u',$m[1],$a,PREG_SET_ORDER);self::need(count($a)===6,'Target coverage HOLD');$res=[];foreach($a as $i=>$v){$l=(float)str_replace(',','.',$v[1]);$h=(float)str_replace(',','.',$v[2]);self::need($l<=$h,'Range HOLD');$res[2025+$i]=[$l,$h];}return $res;
    }
    public static function evaluate(string $dl):array {
        $pdf=$dl.'/PI_M10A_Official/RPJMD.pdf';$a=self::ranges(self::pdfPage($pdf,308));$b=self::ranges(self::pdfPage($pdf,378));self::need($a===$b,'Target conflict HOLD');
        [$ev]=self::load($dl.'/PI_M10B_TargetEvidence.json');self::need(($ev['sha256']??null)===M10NativeReconciliation::PDF_SHA,'Evidence identity HOLD');
        // Verify the target row in both pinned pages, not byte equality across different PDF renderers.
        foreach([308,378] as $page){$hits=array_values(array_filter($ev['hits']??[],fn($r)=>($r['page']??null)===$page));self::need(count($hits)===1&&self::ranges($hits[0]['text'])===$a,'Evidence target row HOLD');}
        [$j,$sha]=self::load($dl.'/PI_BPS_Acquisition/var-149.json');$v=$j['var'][0]??$j['var']??[];
        self::need(($v['val']??null)===149&&($v['unit']??null)==='Persen'&&str_contains($v['label']??'','Tingkat Pengangguran Terbuka')&&($j['labelvervar']??null)==='Kab/Kota'&&self::axis($j,'vervar','5','Yogyakarta')&&self::axis($j,'tahun','125','2025')&&self::axis($j,'turvar','0','Tidak ada')&&self::axis($j,'turtahun','0','Tahun'),'Indicator/axis HOLD');
        $actual=$j['datacontent']['514901250']??null;self::need(is_numeric($actual)&&is_finite((float)$actual)&&$actual>=0&&$actual<=100,'Value HOLD');$actual=(float)$actual;$gap=max(0,$actual-$a[2029][1]);
        $r=['identity'=>['TPT','3471',2025,'Persen'],'actual'=>$actual,'target'=>$a,'status'=>self::status($actual,$a[2025]),'gap_to_2029_upper'=>$gap,'linear_required_per_year'=>$gap/4,'forecast'=>'NOT_ELIGIBLE_SINGLE_ACTUAL','source'=>['pdf_sha256'=>M10NativeReconciliation::PDF_SHA,'pages'=>[308,378],'bps_sha256'=>$sha,'locator'=>'/datacontent/514901250'],'numeric_admission'=>0,'scope'=>'SCOPED_EVALUATION_CANDIDATE'];$persist=$r;foreach(['actual','gap_to_2029_upper','linear_required_per_year'] as $k){$persist[$k]=self::decimal($r[$k]);}$persist['target']=array_map(fn($a)=>array_map([self::class,'decimal'],$a),$r['target']);self::write($dl.'/PI_M10B_TPT_Evaluation.json',$persist);return $r;
    }
    private static function decimal(float $v):string {return rtrim(rtrim(sprintf('%.12F',$v),'0'),'.') ?: '0';}
    private static function status(float $actual,array $range):string {return $actual<$range[0]?'BELOW_RANGE':($actual>$range[1]?'ABOVE_RANGE':'WITHIN_RANGE');}
    public static function assess(array $history,array $targets,int $end,string $direction):array {
        self::need(in_array($direction,['lower','higher'],true),'DIRECTION_HOLD');ksort($history);ksort($targets);$years=array_keys($history);$now=end($years);self::need(count($years)>=2&&$years===range($years[0],$now)&&$end>$now&&isset($targets[$now],$targets[$end]),'HISTORY_OR_TARGET_PERIOD_HOLD');
        foreach($history as $v){self::need(self::number($v),'VALUE_HOLD');}foreach($targets as [$lo,$hi]){self::need(self::number($lo)&&self::number($hi)&&$lo<=$hi,'RANGE_HOLD');}
        $actual=$history[$now];$sign=$direction==='lower'?-1:1;$gap=max(0,$sign===-1?$actual-$targets[$end][1]:$targets[$end][0]-$actual);$changes=[];foreach(array_slice($years,1) as $yr){$changes[$yr]=$history[$yr]-$history[$yr-1];}$required=$gap/($end-$now);$recent=$sign*$changes[$now];$path=[];foreach($targets as $yr=>$r){$path[$yr]=['lower'=>$r[0],'upper'=>$r[1]];}
        return ['status'=>self::status($actual,$targets[$now]),'gap'=>$gap,'required_per_year'=>$required,'recent_improvement'=>$recent,'pace_margin'=>$recent-$required,'changes'=>$changes,'slowing'=>count($changes)>=2&&$recent<$sign*$changes[$now-1],'forecast'=>'NOT_ASSESSED','target_path'=>$path,'target_direction'=>$direction];
    }
    public static function performance(string $dl):array {
        $ev=self::evaluate($dl);$hist=[];$peer=[];$sources=[];
        for($t=119;$t<=125;$t++){$yr=1900+$t;[$j,$sha]=self::bps($dl."/PI_M10B3/TPT-$t.json",149,$yr,'Persen');$v=$j['var'][0];
            self::need(str_contains($v['label'],'Tingkat Pengangguran Terbuka')&&str_contains($v['note']??'','Sakernas) Agustus')&&($j['turvar']??null)===[['val'=>'0','label'=>'Tidak ada']]&&($j['turtahun']??null)===[['val'=>0,'label'=>'Tahun']],'METADATA_HOLD');
            $regions=[];foreach($j['vervar'] as $r){$regions[$r['val']]=$r['label'];}ksort($regions);self::need($regions===[1=>'Kulon Progo',2=>'Bantul',3=>'Gunungkidul',4=>'Sleman',5=>'Yogyakarta',6=>'Total'],'REGION_HOLD');
            $a=$j['datacontent']["51490{$t}0"]??null;$b=$j['datacontent']["61490{$t}0"]??null;self::need(is_numeric($a)&&is_numeric($b)&&is_finite((float)$a)&&is_finite((float)$b),'VALUE_HOLD');$a=(float)$a;$b=(float)$b;self::need($a>=0&&$a<=100&&$b>=0&&$b<=100,'VALUE_HOLD');$hist[$yr]=$a;$peer[$yr]=$b;$sources[]=['year'=>$yr,'sha256'=>$sha,'city_locator'=>"/datacontent/51490{$t}0",'peer_locator'=>"/datacontent/61490{$t}0"];
        }
        self::need(abs($hist[2025]-$ev['actual'])<1e-10,'ACTUAL_CONFLICT');$r=self::assess($hist,$ev['target'],2029,'lower');self::need(abs($r['gap']-.31)<1e-9&&abs($r['required_per_year']-.0775)<1e-9&&abs($r['recent_improvement']-.08)<1e-9&&$r['slowing'],'REGRESSION_HOLD');
        $diff=[];foreach($hist as $y=>$v){$diff[$y]=$v-$peer[$y];}$out=['evaluation'=>$r,'history'=>$hist,'peer'=>$peer,'peer_gap'=>$diff,'sources'=>$sources,'target_source'=>$ev['source'],'numeric_admission'=>0,'scope'=>'TPT_REPRESENTATIVE'];$persist=$out;foreach(['history','peer','peer_gap'] as $k){$persist[$k]=array_map([self::class,'decimal'],$out[$k]);}foreach(['gap','required_per_year','recent_improvement','pace_margin'] as $k){$persist['evaluation'][$k]=self::decimal($r[$k]);}$persist['evaluation']['changes']=array_map([self::class,'decimal'],$r['changes']);$persist['evaluation']['target_path']=array_map(fn($a)=>array_map([self::class,'decimal'],$a),$r['target_path']);self::write($dl.'/PI_M10B3_Performance.json',$persist);return $out;
    }
    public static function regional(string $dl):array {
        $p=$dl.'/PI_M10B2_DIY';$sources=[];$load=static function($path,$var,$year,$unit)use(&$sources){[$j,$sha]=self::bps($path,$var,$year,$unit);$sources[]=['file'=>$path,'sha256'=>$sha,'variable'=>$var,'year'=>$year];return $j;};
        $codes=[3401,3402,3403,3404,3471];$out=[];$ctx=['indicator'=>'regional','unit'=>'fixture','period'=>'2024','scope'=>'SCOPED','source_locator'=>'BPS'];
        foreach([2023,2024] as $yr){$t=$yr-1900;$z=$load("$p/var-374-th-$t.json",374,$yr,'Ribu Rupiah');$n=$load("$p/var-367-th-$t.json",367,$yr,'Ribu Jiwa');$ys=array_map(fn($r)=>self::val($z,$r,374,2,$yr),$codes);$ns=array_map(fn($r)=>self::val($n,$r,367,0,$yr),$codes);$out[$yr]=M10NativeTask::live('WILLIAMSON',$ctx+['income'=>$ys,'population'=>$ns]);}
        $g=$load("$p/var-383-th-124.json",383,2024,'Persen');$out['klassen']=[];foreach($codes as $i=>$r){$out['klassen'][$r]=M10NativeTask::live('KLASSEN',$ctx+['income'=>$ys[$i],'growth'=>self::val($g,$r,383,0,2024),'reference_income'=>self::val($z,3400,374,2,2024),'reference_growth'=>self::val($g,3400,383,0,2024)]);}$out['descriptive']=M10NativeTask::live('DESCRIPTIVE',$ctx+['values'=>$ys]);
        $c0=$load("$p/city-var-75-th-124.json",75,2024,'Milyar Rupiah');$c1=$load("$p/city-var-75-th-125.json",75,2025,'Milyar Rupiah');$p0=$load("$p/var-268-th-124.json",268,2024,'Miliar Rupiah');$p1=$load("$p/var-268.json",268,2025,'Miliar Rupiah');$ch=$load("$dl/PI_BPS_Acquisition/var-73.json",73,2025,'Milyar Rupiah');
        $ids=[1000,2000,3000,5000,6000,7000,8000,9000,10000,20000,30000,40000,50000,60000,70000,80000,90000];
        $sector=static function($j,$r){$m=array_values(array_filter($j['vervar'],fn($x)=>$x['val']===$r));self::need(count($m)===1,'SECTOR_HOLD');return trim(explode('.',$m[0]['label'])[0]);};$names=[];$a=$b=$x=$y=$h=$j=[];
        foreach($ids as $i=>$s){$r=$i+1;$names[]=$name=$sector($c0,$r);foreach([$c1,$ch] as $f){self::need($sector($f,$r)===$name,'SECTOR_HOLD');}foreach([$p0,$p1] as $f){self::need($sector($f,$s)===$name,'SECTOR_HOLD');}$a[]=self::val($c0,$r,75,0,2024);$b[]=self::val($c1,$r,75,0,2025);$x[]=self::val($p0,$s,268,2,2024);$y[]=self::val($p1,$s,268,2,2025);$h[]=self::val($ch,$r,73,0,2025);$j[]=self::val($p1,$s,268,1,2025);}
        foreach([[$a,self::val($c0,18,75,0,2024)],[$b,self::val($c1,18,75,0,2025)],[$x,self::val($p0,99000,268,2,2024)],[$y,self::val($p1,99000,268,2,2025)],[$h,self::val($ch,18,73,0,2025)],[$j,self::val($p1,99000,268,1,2025)]] as [$arr,$total]){self::need(abs(array_sum($arr)-$total)<=.1,'TOTAL_HOLD');}
        $out['lq']=array_combine($names,M10NativeTask::live('LQ',$ctx+['local'=>$h,'reference'=>$j]));$growth=self::val($p1,99000,268,2,2025)/self::val($p0,99000,268,2,2024)-1;$out['shift_share']=[];foreach($names as $i=>$name){$out['shift_share'][$name]=M10NativeTask::live('SHIFT_SHARE',$ctx+['local_base'=>$a[$i],'local_end'=>$b[$i],'reference_base'=>$x[$i],'reference_end'=>$y[$i],'reference_growth'=>$growth]);}
        self::need(round($out[2024]['Williamson'],6)===.578213&&round($out[2024]['Theil'],6)===.128124&&array_values($out['klassen'])===['IV','III','IV','I','I']&&count(array_filter($out['lq'],fn($v)=>$v>1))===12,'REGIONAL_REGRESSION_HOLD');
        $out+=['sources'=>$sources,'numeric_admission'=>0,'scope'=>'REPRESENTATIVE_BPS_FIXTURE','limitations'=>['Population denominator vintage unconfirmed','City/province release dates differ','No causal inference','Generic kernels; fixture adapter only']];self::write($dl.'/PI_M10B2_Regional_Integrated.json',$out);return $out;
    }
}
