<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

final class M10NativeTask
{
    public const RECEIPT_SHA='3b8407b9940cb8774122283b450f2d8dc931c03d1fb3af0dbbddc1189edef839';
    private const ACTUAL=['TREND','REGIONAL_COMPARISON','TARGET_ACTUAL_GAP','RELATIONSHIP_DESCRIPTIVE','DESCRIPTIVE','WILLIAMSON','THEIL','KLASSEN','LQ','SHIFT_SHARE','PANEL','OLS','FORECAST','INDICATIVE_PAGU_COMPARISON'];
    private const LIVE=['FORECAST','SAE','DID','PORTFOLIO','DESCRIPTIVE','WILLIAMSON','THEIL','KLASSEN','LQ','SHIFT_SHARE','PANEL','OLS','GLOBAL'];
    private const METHODS=['TREND','REGIONAL_COMPARISON','TARGET_ACTUAL_GAP','RELATIONSHIP_DESCRIPTIVE','DESCRIPTIVE','WILLIAMSON','THEIL','KLASSEN','LQ','SHIFT_SHARE','OLS','PANEL','FORECAST','SAE','GLOBAL','LOCAL','FDR','SAR','SEM','SDM','CAUSAL','DID','EVENT_STUDY','IV','RDD','SCM','DML','INDICATIVE_PAGU_COMPARISON','PORTFOLIO','EVIDENCE_RECOMMENDATION'];
    private const HOLD=['LOCAL'=>'Reviewed weights, local inference and multiplicity qualification; native binder only','FDR'=>'Qualified local tests and family definition; native binder only','SAR'=>'Reviewed weights, comparable data, spatial diagnostic and identification; native binder only','SEM'=>'Reviewed weights and spatial diagnostic; native binder only','SDM'=>'Reviewed weights and spatial specification; native binder only','CAUSAL'=>'Design-specific treatment, comparison and identifying assumptions','EVENT_STUDY'=>'Treatment timing and qualified pretrend/uncertainty','IV'=>'Valid instrument and exclusion/relevance evidence','RDD'=>'Running variable, cutoff and continuity assumptions','SCM'=>'Donor pool, treatment and preperiod fit','DML'=>'Treatment, outcome, covariates and identification','EVIDENCE_RECOMMENDATION'=>'Versioned program catalog and applicable intervention evidence'];
    private const NATIVE_LIVE=['FORECAST','DESCRIPTIVE','WILLIAMSON','THEIL','KLASSEN','LQ','SHIFT_SHARE','SAE','DID','PORTFOLIO','OLS','PANEL','GLOBAL'];
    private static function want(bool $ok,string $reason):void{if(!$ok)throw new RuntimeException($reason);}
    private static function fields(array $a,array $keys):void{$x=array_keys($a);sort($x);sort($keys);self::want($x===$keys,'fields');}
    private static function num(mixed $v):bool{return (is_int($v)||is_float($v))&&is_finite((float)$v);}
    private static function vec(array $p,string $k,bool $positive=false):array{$v=$p[$k]??null;self::want(is_array($v)&&array_is_list($v)&&count($v)>=1&&count($v)<=150,'invalid '.$k);foreach($v as $x)self::want(self::num($x)&&(!$positive||$x>0),'invalid '.$k);return $v;}
    private static function mean(array $v):float{return array_sum($v)/count($v);}
    public static function usesNative(array $r):bool
    {
        // Unmigrated valid live operations remain on the original path, never silently substituted.
        return ($r['mode']??null)!=='live'||!in_array($r['method']??null,self::LIVE,true)||in_array($r['method']??null,self::NATIVE_LIVE,true);
    }
    private static function registry():array
    {
        $out=[];foreach(self::METHODS as $m){$a=in_array($m,self::ACTUAL,true);$l=in_array($m,self::LIVE,true);$out[]=['method'=>$m,'receipt_available'=>$a,'live_diagnostic'=>$l,'scope'=>$a&&$l?'SCOPED_RECEIPT_AND_LIVE':($a?'SCOPED_RECEIPT_ONLY':($l?'USER_TYPED_DIAGNOSTIC_ONLY':'HOLD_NOT_EXPOSED')),'prerequisite'=>self::HOLD[$m]??'Compatible source, unit, geography and period; not admitted'];}return $out;
    }
    private static function receipt(string $m,array $d,array $r):mixed
    {
        $region=$r['region']??null;$period=$r['period']??null;self::want(is_string($region)&&is_string($period),'region/period');
        $filter=static fn($rows,$f)=>array_values(array_filter($rows,$f));
        if(in_array($m,['TREND','REGIONAL_COMPARISON','FORECAST','RELATIONSHIP_DESCRIPTIVE'],true)){
            if($m==='REGIONAL_COMPARISON'){self::want($region==='DIY_DISTRICTS'&&$period==='2025','scope: five districts only');return $filter($d['growth'],fn($x)=>$x['region']!=='3400'&&$x['year']===2025);}
            self::want(in_array($region,array_column($d['growth'],'region'),true),'unknown region');
            if($m==='TREND'){self::want($period==='2011-2025','actual growth data period');return $filter($d['growth'],fn($x)=>$x['region']===$region);}
            if($m==='FORECAST'){self::want(in_array($period,['2026','2027','2028','2029'],true),'forecast year');$rows=$filter($d['forecasts'],fn($x)=>$x['region']===$region&&(string)$x['period']===$period);}
            else{self::want($period==='2020-2025','association period');$rows=$filter($d['relationships'],fn($x)=>$x['region']===$region);}
            self::want(count($rows)===1,'INPUT_OR_NATIVE_METHOD_NOT_AVAILABLE');return $rows[0];
        }
        if($m==='TARGET_ACTUAL_GAP'){self::want($region==='3471'&&$period==='2025','target scope');return $d['targets'];}
        if(in_array($m,['DESCRIPTIVE','WILLIAMSON','THEIL','KLASSEN'],true)){
            self::want($region==='DIY_DISTRICTS','regional scope');
            if(in_array($m,['WILLIAMSON','THEIL'],true)){self::want(in_array($period,['2023','2024'],true),'inequality period');return [$m=>$d['regional'][$period][ucfirst(strtolower($m))]];}
            self::want($period==='2024','regional period');return $d['regional'][strtolower($m)];
        }
        if(in_array($m,['LQ','SHIFT_SHARE'],true)){self::want($region==='3471'&&$period===($m==='LQ'?'2025':'2024-2025'),'sector scope');return $d['regional'][strtolower($m)];}
        if(in_array($m,['OLS','PANEL'],true)){self::want($region==='DIY_DISTRICTS'&&$period==='2020-2024','panel scope');return $m==='PANEL'?$d['panel']:$d['panel']['CEM'];}
        if($m==='INDICATIVE_PAGU_COMPARISON'){self::want($region==='3471'&&$period==='2026-2027','fiscal scope');return $d['fiscal'];}
        throw new RuntimeException('receipt unavailable');
    }
    public static function live(string $m,array $p):mixed
    {
        foreach(['indicator','unit','period','scope','source_locator'] as $k)self::want(is_string($p[$k]??null)&&$p[$k]!==''&&mb_strlen($p[$k])<=300,'required source context');
        if($m==='GLOBAL'){return M10NativeSpatial::calculate($p['geometry'],$p['bridge'],$p['regional_values']??null);}
        if(in_array($m,['SAE','DID','PORTFOLIO','OLS','PANEL'],true)){return M10NativeAdvanced::typed($m,$p);}
        if($m==='FORECAST'){
            foreach(['indicator','unit','region_code','frequency'] as $k)self::want(is_string($p[$k]??null)&&trim($p[$k])!=='','required context');
            $v=self::vec($p,'values');$y=$p['years']??[];self::want($p['frequency']==='annual'&&count($v)>=12&&is_array($y)&&isset($y[0])&&is_int($y[0])&&$y===range($y[0],$y[0]+count($v)-1),'annual contiguous history');
            return M10NativeRollingForecast::calculate($v,$p['horizon']??1);
        }
        if($m==='DESCRIPTIVE'){$v=self::vec($p,'values');sort($v,SORT_NUMERIC);$n=count($v);return ['count'=>$n,'mean'=>self::mean($v),'median'=>($v[intdiv($n-1,2)]+$v[intdiv($n,2)])/2,'minimum'=>$v[0],'maximum'=>end($v)];}
        if(in_array($m,['WILLIAMSON','THEIL'],true)){
            $a=self::vec($p,'income',true);$b=self::vec($p,'population',true);self::want(count($a)===count($b)&&count($a)>=2,'matched domain');$sum=array_sum($b);$weights=array_map(fn($x)=>$x/$sum,$b);$mean=0.;foreach($a as $i=>$x)$mean+=$x*$weights[$i];$w=0.;$t=0.;foreach($a as $i=>$x){$w+=$weights[$i]*($x-$mean)**2;$t+=$weights[$i]*$x/$mean*log($x/$mean);}return ['Williamson'=>sqrt($w)/$mean,'Theil'=>$t];
        }
        if($m==='LQ'){$a=self::vec($p,'local');$b=self::vec($p,'reference',true);self::want(count($a)===count($b)&&min($a)>=0&&array_sum($a)>0,'sector domain');return array_map(fn($x,$y)=>($x/array_sum($a))/($y/array_sum($b)),$a,$b);}
        $keys=$m==='KLASSEN'?['income','growth','reference_income','reference_growth']:['local_base','local_end','reference_base','reference_end','reference_growth'];
        self::want(in_array($m,['KLASSEN','SHIFT_SHARE'],true),'method not available');
        $v=[];foreach($keys as $k){self::want(self::num($p[$k]??null),'arguments');$v[]=$p[$k];}
        if($m==='KLASSEN'){[$y,$g,$Y,$G]=$v;return $y==$Y||$g==$G?'BOUNDARY_REVIEW':($y>$Y?($g>$G?'I':'II'):($g>$G?'III':'IV'));}
        [$a,$b,$x,$y,$g]=$v;self::want($a>0&&$x>0&&min($b,$y)>=0,'BASE_HOLD');$r=$a*$g;$i=$a*($y/$x-1-$g);$c=$b-$a*$y/$x;self::want(abs($b-$a-$r-$i-$c)<1e-6,'IDENTITY_HOLD');return ['regional'=>$r,'industry'=>$i,'competitive'=>$c,'change'=>$b-$a];
    }
    public static function dispatch(array $req,string $path):array
    {
        $guard=['actual_inference'=>'HOLD','production_admission'=>false,'identity_admission'=>0,'numeric_admission'=>0];
        try{
            self::want(strlen(json_encode($req,JSON_THROW_ON_ERROR))<=100000,'request too large');
            $raw=file_get_contents($path);self::want(is_string($raw)&&hash_equals(self::RECEIPT_SHA,hash('sha256',$raw)),'dataset drift');$d=json_decode(preg_replace('/^\xEF\xBB\xBF/','',$raw),true,128,JSON_THROW_ON_ERROR);
            self::want(($req['schema']??null)==='PI_TASK_REQUEST_V1','schema');
            if(($req['action']??null)==='registry'){self::fields($req,['schema','action']);return ['status'=>'OK','scope'=>'METHOD_READINESS_NOT_ALL_EXECUTABLE','result'=>self::registry()]+$guard;}
            self::want(($req['action']??null)==='run','action');$m=$req['method']??null;self::want(in_array($m,self::METHODS,true),'method');
            if(($req['mode']??null)==='receipt'){self::fields($req,['schema','action','mode','method','region','period']);$result=self::receipt($m,$d,$req);$scope='ACTUAL_R18_RECEIPT_RETRIEVAL_NOT_NEW_ESTIMATION';}
            elseif(($req['mode']??null)==='live'){self::fields($req,['schema','action','mode','method','payload']);self::want(in_array($m,self::NATIVE_LIVE,true),self::HOLD[$m]??'method not executable');self::want(is_array($req['payload']),'required source context');$result=self::live($m,$req['payload']);$scope='USER_TYPED_DIAGNOSTIC_NOT_ADMITTED';}
            else throw new RuntimeException('mode');
            $out=['status'=>'OK','method'=>$m,'scope'=>$scope,'result'=>$result]+$guard;json_encode($out,JSON_THROW_ON_ERROR);return $out;
        }catch(\Throwable $e){return ['status'=>'HOLD','reason'=>$e instanceof RuntimeException?substr($e->getMessage(),0,300):'INPUT_OR_NATIVE_METHOD_NOT_AVAILABLE']+$guard;}
    }
}
