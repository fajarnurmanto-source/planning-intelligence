<?php

declare(strict_types=1);

namespace App\Services\PlanningIntelligence;

use RuntimeException;

final class AnalyticalWorkspace
{
    public function __construct(private string $base, private AnalyticalGateway $gateway) {}

    private static function need(bool $ok, string $reason): void
    {
        if (!$ok) { throw new RuntimeException($reason); }
    }

    /** Preserve the historical sorted, compact JSON digest including Python float formatting. */
    public static function canonical(mixed $v, bool $ascii = true): string
    {
        if (is_float($v)) {
            self::need(is_finite($v), 'NONFINITE');
            $s = strtolower(json_encode($v, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
            if (!str_contains($s, 'e')) {
                if (abs($v) >= 1e16) {
                    $sign = str_starts_with($s, '-') ? '-' : '';
                    $digits = ltrim($s, '-');
                    $digits = explode('.', $digits)[0];
                    $exp = strlen($digits)-1;
                    $digits = rtrim($digits, '0');
                    return $sign.$digits[0].(strlen($digits)>1?'.'.substr($digits,1):'').'e+'.str_pad((string)$exp,2,'0',STR_PAD_LEFT);
                }
                return $s;
            }
            [$m,$e] = explode('e',$s); $e=(int)$e;
            if ($e >= -4 && $e < 16) {
                $sign = str_starts_with($m,'-')?'-':'';
                $m = ltrim($m,'-');
                $digits = rtrim(str_replace('.','',$m),'0');
                $at = $e+1;
                $out = $at <= 0 ? '0.'.str_repeat('0',-$at).$digits
                    : ($at >= strlen($digits)?$digits.str_repeat('0',$at-strlen($digits)).'.0':substr($digits,0,$at).'.'.substr($digits,$at));
                return $sign.$out;
            }
            if (str_ends_with($m,'.0')) { $m=substr($m,0,-2); }
            return $m.'e'.($e<0?'-':'+').str_pad((string)abs($e),2,'0',STR_PAD_LEFT);
        }
        if (is_array($v) || is_object($v)) {
            if (is_array($v) && array_is_list($v)) {
                return '['.implode(',',array_map(fn ($a)=>self::canonical($a,$ascii),$v)).']';
            }
            $a=(array)$v; ksort($a,SORT_STRING); $parts=[];
            foreach ($a as $k=>$x) {
                $parts[]=self::canonical((string)$k,$ascii).':'.self::canonical($x,$ascii);
            }
            return '{'.implode(',',$parts).'}';
        }
        $encoded=json_encode($v, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|($ascii?0:JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_LINE_TERMINATORS));
        return $ascii?str_replace(chr(127),'\\u007f',$encoded):$encoded;
    }

    public static function digest(mixed $v, bool $ascii = true): string
    {
        return hash('sha256', self::canonical($v,$ascii));
    }

    private static function text(mixed $v): bool
    {
        return is_string($v) && trim($v) !== '' && trim($v) === $v;
    }

    public static function bind(array $req): array
    {
        $guard = ['identity_admission'=>0,'numeric_admission'=>0,'actual_inference'=>'HOLD','production_admission'=>false,'generalization'=>'PENDING'];
        try {
            self::need(AnalyticalGateway::fields($req,['schema','scope','region','period','indicator','observations']),'INVALID_FIELDS');
            self::need($req['schema']==='PI_REGIONAL_DATA_V1','SCHEMA');
            self::need(in_array($req['scope'],['SYNTHETIC','ACTUAL'],true),'SCOPE');
            $r=$req['region']; $p=$req['period']; $i=$req['indicator'];
            self::need(AnalyticalGateway::fields($r,['code','scheme','version','level'])&&AnalyticalGateway::fields($p,['start','end'])&&AnalyticalGateway::fields($i,['code','definition','unit','methodology','version','direction']),'INVALID_FIELDS');
            foreach (array_merge(array_values($r),array_values($i)) as $v) { self::need(self::text($v),'METADATA'); }
            self::need(in_array($i['direction'],['HIGHER','LOWER','NEUTRAL'],true),'DIRECTION');
            self::need(is_int($p['start'])&&is_int($p['end'])&&1900<=$p['start']&&$p['start']<=$p['end']&&$p['end']<=2200,'PERIOD');
            $obs=$req['observations']; self::need(is_array($obs)&&array_is_list($obs)&&count($obs)>0&&count($obs)<=10000,'OBSERVATIONS');
            $rows=[];
            foreach ($obs as $o) {
                self::need(AnalyticalGateway::fields($o,['year','kind','value','region','indicator','source']),'INVALID_FIELDS');
                self::need(self::canonical($o['region'])===self::canonical($r)&&self::canonical($o['indicator'])===self::canonical($i),'NOT_COMPARABLE');
                self::need(is_int($o['year'])&&$p['start']<=$o['year']&&$o['year']<=$p['end'],'YEAR');
                self::need(in_array($o['kind'],['TARGET','ACTUAL'],true),'KIND');
                self::need((is_int($o['value'])||is_float($o['value']))&&is_finite((float)$o['value']),'VALUE');
                $s=$o['source']; self::need(AnalyticalGateway::fields($s,['id','version','locator','sha256']),'INVALID_FIELDS');
                foreach ($s as $v) { self::need(self::text($v),'SOURCE'); }
                self::need((bool)preg_match('/^[0-9a-f]{64}$/D',$s['sha256']),'SOURCE');
                $k=$o['year'].'-'.$o['kind']; self::need(!isset($rows[$k]),'DUPLICATE'); $rows[$k]=$o;
            }
            $pairs=[];
            for ($y=$p['start'];$y<=$p['end'];$y++) {
                $t=$rows[$y.'-TARGET']??null; $a=$rows[$y.'-ACTUAL']??null;
                $pairs[]=['year'=>$y,'target'=>$t['value']??null,'actual'=>$a['value']??null,'status'=>$t&&$a?'PAIRED':'MISSING',
                    'gap'=>$t&&$a&&$req['scope']==='SYNTHETIC'?$a['value']-$t['value']:null];
            }
            ksort($rows,SORT_STRING); $payload=$req; $payload['observations']=array_values($rows);
            return ['status'=>$req['scope']==='SYNTHETIC'?'BOUND':'HOLD','reason'=>$req['scope']==='SYNTHETIC'?'SYNTHETIC_ONLY':'ACTUAL_IDENTITY_AND_NUMERIC_NOT_ADMITTED',
                'payload'=>$payload,'binding_sha256'=>self::digest($payload,false),'pairs'=>$pairs]+$guard;
        } catch (\Throwable $e) {
            return ['status'=>'HOLD','reason'=>$e->getMessage()]+$guard;
        }
    }

    public static function plan(string $intent,array $req,array $registry): array
    {
        $routes=['PERFORMANCE'=>['TARGET_ACTUAL_GAP'],'TREND'=>['TREND'],'REGIONAL_COMPARISON'=>['REGIONAL_COMPARISON'],
            'INEQUALITY'=>['WILLIAMSON','THEIL'],'SECTOR'=>['LQ','SHIFT_SHARE'],'SPATIAL_PATTERN'=>['GLOBAL','LOCAL','FDR'],
            'RELATIONSHIP'=>['OLS','PANEL'],'SPATIAL_RELATIONSHIP'=>['SAR','SEM','SDM'],'FORECAST'=>['FORECAST'],'IMPACT'=>['CAUSAL']];
        $guard=['actual_inference'=>'HOLD','production_admission'=>false,'numeric_admission'=>0,'identity_admission'=>0,'generalization'=>'PENDING','execution'=>'NOT_AUTHORIZED','model_selection'=>'NOT_QUALIFIED'];
        try {
            self::need(isset($routes[$intent]),'UNKNOWN_INTENT'); $b=self::bind($req);
            self::need($b['status']==='BOUND',$b['reason']);
            self::need(($registry['status']??null)==='OK'&&($registry['actual_inference']??null)==='HOLD'&&($registry['production_admission']??null)===false,'REGISTRY_NOT_QUALIFIED');
            $valid=count(array_filter($b['pairs'],fn ($p)=>$p['status']==='PAIRED'));
            $actual=count(array_filter($b['pairs'],fn ($p)=>$p['actual']!==null));
            $candidates=[];
            foreach ($routes[$intent] as $m) {
                $reason='ADAPTER_NOT_REGISTERED';$status='HOLD';
                if ($m==='TARGET_ACTUAL_GAP') { $reason=$valid?'SYNTHETIC_DESCRIPTIVE_PLAN_ONLY':'NO_PAIRED_OBSERVATIONS';$status=$valid?'PLAN_ONLY':'HOLD'; }
                elseif ($m==='TREND') { $reason=$actual<3?'INSUFFICIENT_OBSERVATIONS':'TREND_ADAPTER_NOT_BOUND'; }
                elseif (in_array($m,['GLOBAL','LOCAL','FDR','SAR','SEM','SDM'],true)) { $reason=($registry['result'][$m]['available']??null)===true?'SPATIAL_SAMPLE_WEIGHTS_AND_QUALIFICATION_REQUIRED':'NATIVE_NOT_AVAILABLE'; }
                elseif ($m==='CAUSAL') { $reason='CAUSAL_PACKAGE_PENDING'; }
                $candidates[]=['method'=>$m,'status'=>$status,'reason'=>$reason];
            }
            $out=['status'=>in_array('PLAN_ONLY',array_column($candidates,'status'),true)?'PLAN_ONLY':'HOLD','intent'=>$intent,'binding_sha256'=>$b['binding_sha256'],'registry_sha256'=>self::digest($registry),'paired_count'=>$valid,'actual_count'=>$actual,'candidates'=>$candidates]+$guard;
            return $out+['plan_sha256'=>self::digest($out)];
        } catch (\Throwable $e) { return ['status'=>'HOLD','reason'=>$e->getMessage()]+$guard; }
    }

    public static function evaluate(array $req,array $registry): array
    {
        $guard=['actual_inference'=>'HOLD','production_admission'=>false,'numeric_admission'=>0,'identity_admission'=>0,'forecast'=>'NOT_QUALIFIED','causal_inference'=>false];
        try {
            $p=self::plan('PERFORMANCE',$req,$registry);
            self::need($p['status']==='PLAN_ONLY'&&$req['scope']==='SYNTHETIC',$p['reason']??'PLAN_NOT_ELIGIBLE');
            $b=self::bind($req); $direction=$req['indicator']['direction']; $sign=['HIGHER'=>1,'LOWER'=>-1,'NEUTRAL'=>0][$direction];
            $rows=[];
            foreach ($b['pairs'] as $r) {
                $paired=$r['status']==='PAIRED';$t=$r['target'];$a=$r['actual'];$gap=$paired?$a-$t:null;
                $rows[]=['year'=>$r['year'],'target'=>$t,'actual'=>$a,'gap'=>$gap,'shortfall'=>$paired&&$sign?max(0,-$sign*$gap):null,
                    'attainment_ratio'=>$paired&&$sign===1&&$t>0&&$a>=0?(float)($a/$t):null,'met'=>$paired&&$sign?$sign*$gap>=0:null];
            }
            $observed=array_values(array_filter($rows,fn ($r)=>$r['actual']!==null));$latest=end($observed);$end=end($rows);$years=$end['year']-$latest['year'];$required=null;
            if ($years>0&&$end['target']!==null&&$sign) { $required=(float)(max(0,$sign*($end['target']-$latest['actual']))/$years); }
            $changes=[];
            for ($i=1;$i<count($observed);$i++) {
                $a=$observed[$i-1];$b2=$observed[$i];$changes[]=['from_year'=>$a['year'],'to_year'=>$b2['year'],'annual_change'=>(float)(($b2['actual']-$a['actual'])/($b2['year']-$a['year']))];
            }
            $out=['status'=>'SYNTHETIC_DESCRIPTIVE_COMPLETE','binding_sha256'=>$b['binding_sha256'],'plan_sha256'=>$p['plan_sha256'],'direction'=>$direction,'rows'=>$rows,
                'observed_changes'=>$changes,'remaining_years'=>$years,'required_annual_change_magnitude'=>$required,'trajectory_kind'=>'LINEAR_REQUIREMENT_NOT_FORECAST']+$guard;
            return $out+['evaluation_sha256'=>self::digest($out)];
        } catch (\Throwable $e) { return ['status'=>'HOLD','reason'=>$e->getMessage()]+$guard; }
    }

    public function run(array $q): array
    {
        self::need(AnalyticalGateway::fields($q,['start','end','year','target','actual','final','direction']),'INVALID_FIELDS');
        foreach (['start','end','year'] as $k) { self::need(is_int($q[$k]),'INVALID_PERIOD'); }
        self::need(1900<=$q['start']&&$q['start']<=$q['year']&&$q['year']<$q['end']&&$q['end']<=2200&&$q['end']-$q['start']<=100,'INVALID_PERIOD');
        foreach (['target','actual','final'] as $k) { self::need((is_int($q[$k])||is_float($q[$k]))&&is_finite((float)$q[$k])&&abs($q[$k])<=1e12,'INVALID_VALUE'); }
        self::need(in_array($q['direction'],['HIGHER','LOWER','NEUTRAL'],true),'INVALID_DIRECTION');
        $receipt=AnalyticalGateway::read($this->base.'/P3B_20261225-092705-136/BINDING.json');
        $req=$receipt['payload']; $req['period']=['start'=>$q['start'],'end'=>$q['end']];$req['indicator']['direction']=$q['direction'];
        $source=$req['observations'][0]['source'];$req['observations']=[];
        foreach ([[$q['year'],'TARGET',$q['target']],[$q['year'],'ACTUAL',$q['actual']],[$q['end'],'TARGET',$q['final']]] as [$y,$k,$v]) {
            $req['observations'][]=['year'=>$y,'kind'=>$k,'value'=>$v,'region'=>$req['region'],'indicator'=>$req['indicator'],'source'=>$source];
        }
        $registry=$this->gateway->request(['schema'=>'PI_ANALYTICAL_REQUEST_V1','action'=>'registry']);
        $old=AnalyticalGateway::read($this->base.'/P3A_20261225-091902-294/REGISTRY.json');
        self::need(self::canonical($registry)===self::canonical($old),'REGISTRY_CHANGED');
        return self::evaluate($req,$registry);
    }
}
