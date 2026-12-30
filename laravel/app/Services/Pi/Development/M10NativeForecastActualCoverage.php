<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

final class M10NativeForecastActualCoverage {
    public const FROZEN_SHA='bb043cf2aea13184866bf4b5dbe4741166f05d8e2ccd4c24e7c12e5a17007c51';
    public const TEMPORAL_SHA='5f4d1e6330766337f4909871269eaaecf183b21c16e64b8a7fd85130758775ed';
    public const PRIOR_SHA='7068bd8cdbab3f69698c15054630176cef923c1183e588f08c923ac7c8642621';
    public const CAPTURE_SHA='16025cb779ab528a59b40d76d0cd991d905dcab97a2f3f68e02a48a744d44868';
    private static function need(bool $ok,string $why):void{if(!$ok)throw new \RuntimeException($why);}
    private static function read(string $p,string $sha):array{
        self::need(is_file($p)&&hash_file('sha256',$p)===$sha,'HASH_HOLD: '.basename($p));
        return json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR);
    }
    private static function key(array $k):string{return json_encode($k,JSON_THROW_ON_ERROR);}
    private static function decimal(mixed $s):float{
        self::need(is_string($s)&&preg_match('/^(?:[0-9]{1,2}|100)\.[0-9]{2}$/D',$s)===1,'DECIMAL_HOLD');
        $v=(float)$s;self::need($v>=0&&$v<=100,'RANGE_HOLD');return $v;
    }
    private static function metrics(array $rows):array{
        $n=count($rows);self::need($n>0,'EMPTY_METRICS');
        $e=array_column($rows,'absolute_error');$b=array_column($rows,'naive_absolute_error');$c=count(array_filter(array_column($rows,'inside_diagnostic_radius')));
        return ['n'=>$n,'mae'=>array_sum($e)/$n,'rmse'=>sqrt(array_sum(array_map(fn($v)=>$v*$v,$e))/$n),'naive_mae'=>array_sum($b)/$n,'inside_radius'=>$c,'empirical_coverage'=>$c/$n];
    }
    public static function run(string $f,string $h,string $p,string $c):array{
        return self::evaluate(self::read($f,self::FROZEN_SHA),self::read($h,self::TEMPORAL_SHA),self::read($p,self::PRIOR_SHA),self::read($c,self::CAPTURE_SHA));
    }
    public static function evaluate(array $f,array $h,array $p,array $c):array{
        self::need($f['schema']==='PI_M10_FORECAST_CALIBRATION_V1'&&$f['pass']===true&&$f['source_sha256']===self::TEMPORAL_SHA&&$f['protocol']['issued_before_actual_release']===false&&$f['forecast_admission']===false&&$f['interval_admission']===false&&count($f['candidates'])===464,'FROZEN_HOLD');
        self::need($p['schema']==='PI_M10_FORECAST_ACTUAL_DIAGNOSTIC_V1'&&$p['pass']===true&&$p['matched']===16&&count($p['rows'])===16&&$p['frozen_sha256']===self::FROZEN_SHA&&$p['temporal_sha256']===self::TEMPORAL_SHA&&$p['forecast_admission']===false&&$p['interval_admission']===false&&$p['production_admission']===false,'PRIOR_HOLD');
        self::need($c['schema']==='PI_FORECAST_JABAR_ACTUAL_CAPTURE_V1'&&$c['source_url']==='https://statistik.jabarprov.go.id/dashboard/kemiskinan'&&$c['source_type']==='GOVERNMENT_BPS_API_REPUBLICATION'&&$c['source_period']==='2026_ANNUAL_TABLE_MONTH_UNSPECIFIED'&&$c['capture_kind']==='TRANSCRIPTION_NOT_RAW_DOWNLOAD'&&count($c['rows'])===27,'CAPTURE_HOLD');
        $cs=[];$last=[];$cohort=[621=>0,383=>0];
        foreach($f['candidates'] as $r){
            $k=self::key($r['key']);$ind=$r['key'][1];
            self::need(isset($cohort[$ind])&&!isset($cs[$k])&&$r['training_through']===2025&&$r['year']===2026&&$r['actual']===null&&$r['forecast_admitted']===false&&$r['interval_admitted']===false,'CANDIDATE_HOLD');
            $cs[$k]=$r;$cohort[$ind]++;
        }
        self::need($cohort===[621=>460,383=>4],'COHORT_HOLD');
        foreach($h as $r){$k=$r['key'];if($k[4]!==2025)continue;$key=self::key([$k[0],$k[1],$k[2],$k[3],$k[5]]);self::need(!isset($last[$key])&&$r['raw_verified']===true,'HISTORY_HOLD');$last[$key]=$r;}
        $out=[];$seen=[];$new=[];$blocks=[];
        foreach($p['rows'] as $r){
            $k=self::key($r['key']);$fc=$cs[$k]??null;
            self::need(!isset($seen[$k])&&is_array($fc)&&$r['key'][1]===621&&$r['year']===2026&&$r['forecast_admitted']===false&&$r['interval_admitted']===false&&abs($r['frozen_point_percent']-$fc['point_candidate'])<1e-10,'PRIOR_ROW_HOLD');
            $seen[$k]=true;$out[]=$r;$blocks[substr($r['key'][2],0,2)][]=$r;
        }
        $expected=array_map('strval',array_merge(range(3201,3218),range(3271,3279)));$actualCodes=[];
        foreach($c['rows'] as $r){
            $code=$r['key'][2];$k=self::key($r['key']);$fc=$cs[$k]??null;$b=$last[$k]??null;
            self::need(in_array($code,$expected,true)&&!isset($seen[$k])&&is_array($fc)&&is_array($b)&&$r['key']===['0000',621,$code,'0','0']&&$r['year']===2026&&$r['unit']==='percent'&&$b['unit']==='percent'&&$b['series']==='poverty','IDENTITY_HOLD');
            $sourceLabel=str_starts_with($r['source_label'],'Kabupaten ')?substr($r['source_label'],10):$r['source_label'];
            self::need(strtoupper($sourceLabel)===strtoupper($b['region_name'])&&strtoupper($r['label'])===strtoupper($fc['label'])&&strtoupper($r['label'])===strtoupper($b['region_name'])&&$b['receipt_sha256']===$fc['last_source_receipt'],'LABEL_HOLD');
            self::need(abs(self::decimal($r['reported_2025'])-(float)$b['value'])<=1e-9,'BASELINE_HOLD');
            $a=self::decimal($r['actual_2026']);$point=(float)$fc['point_candidate'];$radius=(float)$fc['diagnostic_radius'];
            self::need(is_finite($point)&&is_finite($radius)&&$radius>0&&abs($radius-(float)$f['diagnostic_radius'][621])<1e-12,'POINT_RADIUS_HOLD');
            $e=abs($a-$point);
            $row=['key'=>$r['key'],'label'=>$r['label'],'source_label'=>$r['source_label'],'year'=>2026,'unit'=>'percentage_points_for_errors','actual_percent'=>$a,'frozen_point_percent'=>$point,'naive_2025_percent'=>(float)$b['value'],'method'=>$fc['method'],'diagnostic_radius'=>$radius,'absolute_error'=>$e,'naive_absolute_error'=>abs($a-(float)$b['value']),'inside_diagnostic_radius'=>$e<=$radius+1e-12,'source_id'=>'jabar_gov','source_url'=>$c['source_url'],'source_type'=>$c['source_type'],'source_period'=>$c['source_period'],'reported_baseline_matched'=>true,'period_certified_equivalent'=>false,'boundary_certified'=>false,'forecast_admitted'=>false,'interval_admitted'=>false];
            $seen[$k]=true;$new[]=$row;$out[]=$row;$blocks['32'][]=$row;$actualCodes[]=$code;
        }
        sort($actualCodes);sort($expected);self::need($actualCodes===$expected,'JABAR_FRAME_HOLD');
        $missing=[];$missingCounts=[621=>0,383=>0];foreach($cs as $k=>$r){if(!isset($seen[$k])){$missing[]=$r['key'];$missingCounts[$r['key'][1]]++;}}
        self::need(count($out)===43&&$missingCounts===[621=>417,383=>4]&&count($missing)===421,'PARTITION_HOLD');
        return ['pass'=>true,'schema'=>'PI_M10_FORECAST_ACTUAL_COVERAGE_V1','status'=>'PARTIAL_OFFICIAL_REPORTED_DIAGNOSTIC_PASS','matched'=>43,'prior_matched'=>16,'new_matched'=>27,'jabar_baseline_matches'=>27,'eligible_poverty'=>460,'unmatched_poverty'=>417,'unmatched_growth'=>4,'poverty_fraction'=>43/460,'matched_metrics'=>self::metrics($out),'new_metrics'=>self::metrics($new),'province_blocks'=>array_map([self::class,'metrics'],$blocks),'rows'=>$out,'missing_keys'=>$missing,'frozen_sha256'=>self::FROZEN_SHA,'temporal_sha256'=>self::TEMPORAL_SHA,'prior_sha256'=>self::PRIOR_SHA,'capture_sha256'=>self::CAPTURE_SHA,'source_capture_kind'=>'TRANSCRIPTION_NOT_RAW_DOWNLOAD','national_coverage_complete'=>false,'prospective_independent_validation'=>false,'certified_series'=>false,'forecast_admission'=>false,'interval_admission'=>false,'production_admission'=>false,'m09'=>'CLOSED','formal_m10'=>'PARTIAL'];
    }
}
