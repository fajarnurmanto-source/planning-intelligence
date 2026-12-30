<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class M10NativeForecastActualValidation {
    public const FROZEN_SHA='bb043cf2aea13184866bf4b5dbe4741166f05d8e2ccd4c24e7c12e5a17007c51';
    public const TEMPORAL_SHA='5f4d1e6330766337f4909871269eaaecf183b21c16e64b8a7fd85130758775ed';
    public const CAPTURE_SHA='62850ea336c40277bc195fc62b3786138858fceaa4811a04c76e98c99f787b83';
    private static function need(bool $ok,string $message):void {if(!$ok)throw new \RuntimeException($message);}
    private static function read(string $file,string $sha):array{
        self::need(is_file($file)&&hash_file('sha256',$file)===$sha,'HASH_HOLD: '.basename($file));
        return json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    }
    private static function key(array $k):string{return json_encode($k,JSON_THROW_ON_ERROR);}
    private static function value(string $s):float{
        self::need(preg_match('/^(?:[0-9]{1,2}|100),[0-9]{2}$/D',$s)===1,'DECIMAL_HOLD');
        $v=(float)str_replace(',','.',$s);self::need($v>=0&&$v<=100,'RANGE_HOLD');return $v;
    }
    private static function norm(string $s):string{return strtoupper(trim(preg_replace('/\s+/',' ',$s)));}
    public static function run(string $frozen,string $source,string $capture):array{
        $r=self::evaluate(self::read($frozen,self::FROZEN_SHA),self::read($source,self::TEMPORAL_SHA),self::read($capture,self::CAPTURE_SHA));
        $r['frozen_sha256']=self::FROZEN_SHA;$r['temporal_sha256']=self::TEMPORAL_SHA;$r['capture_sha256']=self::CAPTURE_SHA;return $r;
    }
    private static function metrics(array $rows):array{
        $n=count($rows);self::need($n>0,'EMPTY_METRICS');
        $e=array_column($rows,'absolute_error');$b=array_column($rows,'naive_absolute_error');
        $c=count(array_filter(array_column($rows,'inside_diagnostic_radius')));
        return ['n'=>$n,'mae'=>array_sum($e)/$n,'rmse'=>sqrt(array_sum(array_map(fn($v)=>$v*$v,$e))/$n),'naive_mae'=>array_sum($b)/$n,'inside_radius'=>$c,'empirical_coverage'=>$c/$n];
    }
    public static function evaluate(array $f,array $history,array $cap):array{
        self::need($f['schema']==='PI_M10_FORECAST_CALIBRATION_V1'&&$f['pass']===true&&$f['forecast_admission']===false&&$f['interval_admission']===false&&$f['protocol']['issued_before_actual_release']===false&&$f['source_sha256']===self::TEMPORAL_SHA&&count($f['candidates'])===464,'FROZEN_CONTRACT_HOLD');
        self::need($cap['schema']==='PI_BPS_ACTUAL_CAPTURE_V1'&&$cap['independent_holdout']===false&&$cap['boundary_continuity_certified']===false&&count($cap['rows'])===16,'CAPTURE_CONTRACT_HOLD');
        $candidates=[];$last=[];$eligible=0;$growth=0;
        foreach($f['candidates'] as $c){
            $k=self::key($c['key']);self::need(!isset($candidates[$k])&&$c['training_through']===2025&&$c['year']===2026&&$c['actual']===null&&$c['forecast_admitted']===false&&$c['interval_admitted']===false&&is_finite((float)$c['point_candidate']),'FROZEN_CANDIDATE_HOLD');
            $candidates[$k]=$c;if($c['key'][1]===621)$eligible++;elseif($c['key'][1]===383)$growth++;else throw new \RuntimeException('INDICATOR_HOLD');
        }
        self::need($eligible===460&&$growth===4,'FROZEN_COHORT_HOLD');
        foreach($history as $r){$k=$r['key'];if($k[4]!==2025)continue;$g=self::key([$k[0],$k[1],$k[2],$k[3],$k[5]]);self::need(!isset($last[$g])&&$r['raw_verified']===true,'LAST_ACTUAL_HOLD');$last[$g]=$r;}
        $out=[];$seen=[];$groups=[];$periods=[];
        $allowed=['kalbar'=>['6101','6102','6103','6104','6105','6106','6107','6108','6109','6110','6111','6112','6171','6172'],'kediri'=>['3571'],'surabaya'=>['3578']];
        $counts=[];
        foreach($cap['rows'] as $r){
            $k=self::key($r['key']);$c=$candidates[$k]??null;$h=$last[$k]??null;$s=$cap['sources'][$r['source_id']]??null;
            self::need(!isset($seen[$k])&&is_array($c)&&is_array($h)&&is_array($s),'ROW_IDENTITY_HOLD');
            $code=$r['key'][2];self::need(in_array($code,$allowed[$r['source_id']]??[],true)&&$r['key']===['0000',621,$code,'0','0']&&$r['year']===2026&&$r['unit']==='percent'&&$h['unit']==='percent'&&$h['series']==='poverty','SERIES_HOLD');
            self::need(self::norm($r['label'])===self::norm($c['label'])&&self::norm($r['label'])===self::norm($h['region_name'])&&$h['receipt_sha256']===$c['last_source_receipt'],'LABEL_OR_BASELINE_HOLD');
            if(isset($r['reported_2025']))self::need(abs(self::value($r['reported_2025'])-(float)$h['value'])<=1e-9,'PUBLISHED_BASELINE_MISMATCH');
            $host=parse_url($s['url'],PHP_URL_HOST);self::need(parse_url($s['url'],PHP_URL_SCHEME)==='https'&&is_string($host)&&str_ends_with($host,'.bps.go.id')&&in_array($s['period'],['2026_MARCH','2026_ANNUAL_TABLE_MONTH_UNSPECIFIED'],true),'SOURCE_HOLD');
            $a=self::value($r['raw_value']);$p=(float)$c['point_candidate'];$rad=$c['diagnostic_radius'];
            self::need(is_numeric($rad)&&is_finite((float)$rad)&&$rad>0&&abs($rad-(float)$f['diagnostic_radius'][621])<=1e-12,'RADIUS_HOLD');
            $e=abs($a-$p);
            $row=['key'=>$r['key'],'label'=>$r['label'],'year'=>2026,'unit'=>'percentage_points_for_errors','actual_percent'=>$a,'frozen_point_percent'=>$p,'naive_2025_percent'=>(float)$h['value'],'method'=>$c['method'],'diagnostic_radius'=>(float)$rad,'absolute_error'=>$e,'naive_absolute_error'=>abs($a-(float)$h['value']),'inside_diagnostic_radius'=>$e<=$rad+1e-12,'source_id'=>$r['source_id'],'source_url'=>$s['url'],'source_period'=>$s['period'],'period_certified_equivalent'=>false,'boundary_certified'=>false,'forecast_admitted'=>false,'interval_admitted'=>false];
            $seen[$k]=true;$out[]=$row;$groups[substr($code,0,2)][]=$row;$periods[$s['period']][]=$row;$counts[$r['source_id']]=($counts[$r['source_id']]??0)+1;
        }
        self::need($counts===['kalbar'=>14,'kediri'=>1,'surabaya'=>1],'SOURCE_COVERAGE_HOLD');
        $missing=[];foreach($candidates as $k=>$c)if(!isset($seen[$k]))$missing[]=$c['key'];
        self::need(count($missing)===448,'PARTITION_HOLD');
        return ['pass'=>true,'schema'=>'PI_M10_FORECAST_ACTUAL_DIAGNOSTIC_V1','status'=>'NEW_PERIOD_PARTIAL_DIAGNOSTIC_PASS','matched'=>16,'eligible_poverty'=>460,'unmatched_poverty'=>444,'unmatched_growth'=>4,'matched_metrics'=>self::metrics($out),'province_blocks'=>array_map([self::class,'metrics'],$groups),'period_blocks'=>array_map([self::class,'metrics'],$periods),'rows'=>$out,'missing_keys'=>$missing,
            'source_capture_kind'=>'TRANSCRIPTION_NOT_RAW_DOWNLOAD','new_period'=>'PARTIAL_2026_REPORTED_VALUES','prospective_independent_validation'=>false,'certified_series'=>false,'forecast_admission'=>false,'interval_admission'=>false,'production_admission'=>false,'m09'=>'CLOSED','formal_m10'=>'PARTIAL'];
    }
}
