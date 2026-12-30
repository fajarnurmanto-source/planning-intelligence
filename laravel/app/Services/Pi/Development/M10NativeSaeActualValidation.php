<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Bounded actual-area diagnostic; no canonical estimates or policy admission. */
final class M10NativeSaeActualValidation
{
    public const SOURCE_SHA256 = '54b8b54808af354db9a7e10accb964bb336ece904d0191f21885260e647a086d';
    public const ENGINE_SHA256 = '4921a93ddd00b465a320d46c783965548a6899d166df6ace2f5e7eae4b625eb0';
    private static function must(bool $ok,string $why):void {if(!$ok) throw new RuntimeException($why);}
    private static function numeric(mixed $v):bool {return (is_float($v)||is_int($v))&&is_finite((float)$v);}
    public static function run(string $path):array {
        self::must(is_file($path)&&hash_file('sha256',$path)===self::SOURCE_SHA256,'SAE source hash HOLD');
        $engine=(new \ReflectionClass(M10NativeSae::class))->getFileName();
        self::must(is_string($engine)&&hash_file('sha256',$engine)===self::ENGINE_SHA256,'SAE engine hash HOLD');
        $data=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        return self::evaluate($data);
    }
    public static function evaluate(array $data):array {
        self::must(($data['schema']??null)==='PI_M10_SAE_ACEH_ACTUAL_V1'&&($data['scope']??null)==='ACEH_KABUPATEN_KOTA_2024','SAE scope HOLD');
        $s=$data['sources']??[];
        self::must(($s['direct']['period']??null)==='2024-03'&&($s['direct']['unit']??null)==='percent'&&($s['direct']['rse_unit']??null)==='percent'&&($s['ipm']['period']??null)==='2023'&&($s['ipm']['unit']??null)==='index'&&($s['population']['period']??null)==='2024'&&($s['population']['unit']??null)==='persons','SAE period/unit HOLD');
        $expected=array_map('strval',array_merge(range(1101,1118),range(1171,1175)));
        $rows=$data['rows']??null;
        self::must(is_array($rows)&&array_is_list($rows)&&count($rows)===23,'SAE coverage HOLD');
        $y=$x=$d=$baseline=$seen=[];$pop=0;
        foreach($rows as $i=>$r){
            self::must(($r['code']??null)===$expected[$i]&&is_string($r['name']??null)&&$r['name']!==''&&!isset($seen[$r['name']]),'SAE identity HOLD');
            $seen[$r['name']]=true;
            foreach(['direct','rse','ipm'] as $k) self::must(self::numeric($r[$k]??null),'SAE numeric HOLD');
            self::must($r['direct']>0&&$r['direct']<=100&&$r['rse']>0&&$r['rse']<=50&&$r['ipm']>0&&$r['ipm']<=100&&is_int($r['population']??null)&&$r['population']>0,'SAE domain HOLD');
            $y[]=$r['direct'];$d[]=($r['direct']*$r['rse']/100)**2;
            $x[]=[1.,($r['ipm']-75.)/10.];$baseline[]=[1.];$pop+=$r['population'];
        }
        $model=M10NativeSae::calculate(['direct'=>$y,'sampling_variance'=>$d,'covariates'=>$x,'reps'=>199]);
        $base=M10NativeSae::calculate(['direct'=>$y,'sampling_variance'=>$d,'covariates'=>$baseline,'reps'=>199]);
        $output=[];$improved=0;$weightedDirect=0.;$weightedModel=0.;
        foreach($rows as $i=>$r){
            foreach([$model,$base] as $m) {
                self::must(self::numeric($m['pred'][$i])&&self::numeric($m['mse'][$i])&&$m['mse'][$i]>0&&self::numeric($m['lower'][$i])&&self::numeric($m['upper'][$i])&&$m['lower'][$i]<$m['upper'][$i]&&$m['pred'][$i]>=0&&$m['pred'][$i]<=100,'SAE result HOLD');
            }
            $improved+=(int)($model['mse'][$i]<$d[$i]);$weightedDirect+=$r['population']*$y[$i];$weightedModel+=$r['population']*$model['pred'][$i];
            $output[]=$r+['se_pp'=>sqrt($d[$i]),'sampling_variance_pp2'=>$d[$i],'estimate_percent'=>$model['pred'][$i],'bootstrap_mse_pp2'=>$model['mse'][$i],'lower_diagnostic'=>$model['lower'][$i],'upper_diagnostic'=>$model['upper'][$i],'intercept_only_mse_pp2'=>$base['mse'][$i]];
        }
        return ['pass'=>true,'status'=>'M10_SAE_ACTUAL_ACEH_DISTRICT_DIAGNOSTIC','source_sha256'=>self::SOURCE_SHA256,'engine_sha256'=>self::ENGINE_SHA256,'scope'=>$data['scope'],'area_count'=>count($output),'expected_areas'=>23,'coverage_complete'=>true,'population_total'=>$pop,'model'=>$model['method'],'reps'=>$model['reps'],'A'=>$model['A'],'intercept_only_A'=>$base['A'],'direct_mean_sampling_variance'=>array_sum($d)/23,'model_mean_mse'=>array_sum($model['mse'])/23,'intercept_only_mean_mse'=>array_sum($base['mse'])/23,'areas_model_mse_below_direct_variance'=>$improved,'population_weighted_direct_diagnostic'=>$weightedDirect/$pop,'population_weighted_model_diagnostic'=>$weightedModel/$pop,'weighted_aggregate_official'=>false,'actual_latent_truth_observed'=>false,'source_pdf_bytes_verified'=>false,'national_scope'=>false,'independent_outcome_validation'=>false,'numeric_admission'=>0,'production_admission'=>false,'m09'=>'CLOSED','formal_m10'=>'PARTIAL','rows'=>$output];
    }
}
