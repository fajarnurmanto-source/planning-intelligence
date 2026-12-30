<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

final class M10NativeSaeProvinceFrame
{
    public const SOURCE_SHA256='521cd2f173c149f9b12fe881b5e9ef2bf04d7e0c1d1a0e14a665faedd6d1a8ee';
    public const ENGINE_SHA256='4921a93ddd00b465a320d46c783965548a6899d166df6ace2f5e7eae4b625eb0';
    private const NAMES=['Aceh','Sumatera Utara','Sumatera Barat','Riau','Jambi','Sumatera Selatan','Bengkulu','Lampung','Kepulauan Bangka Belitung','Kepulauan Riau','DKI Jakarta','Jawa Barat','Jawa Tengah','DI Yogyakarta','Jawa Timur','Banten','Bali','Nusa Tenggara Barat','Nusa Tenggara Timur','Kalimantan Barat','Kalimantan Tengah','Kalimantan Selatan','Kalimantan Timur','Kalimantan Utara','Sulawesi Utara','Sulawesi Tengah','Sulawesi Selatan','Sulawesi Tenggara','Gorontalo','Sulawesi Barat','Maluku','Maluku Utara','Papua Barat','Papua Barat Daya','Papua','Papua Selatan','Papua Tengah','Papua Pegunungan'];
    private static function must(bool $ok,string $reason):void{if(!$ok)throw new RuntimeException($reason);}
    private static function num(mixed $v):bool{return (is_float($v)||is_int($v))&&is_finite((float)$v);}
    public static function run(string $path):array{
        self::must(is_file($path)&&hash_file('sha256',$path)===self::SOURCE_SHA256,'SAE frame source hash HOLD');
        $engine=(new \ReflectionClass(M10NativeSae::class))->getFileName();
        self::must(is_string($engine)&&hash_file('sha256',$engine)===self::ENGINE_SHA256,'SAE engine hash HOLD');
        return self::evaluate(json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR));
    }
    /** Synthetic prediction for held-out observed area; only training areas fit REML and GLS. */
    private static function held(array $y,array $x,array $d,int $hold,bool $ipm):float{
        $ys=$xs=$ds=[];foreach($y as $i=>$v){if($i===$hold)continue;$ys[]=$v;$xs[]=$ipm?$x[$i]:[1.];$ds[]=$d[$i];}
        $a=M10NativeSae::calculate(['direct'=>$ys,'covariates'=>$xs,'sampling_variance'=>$ds,'reps'=>20])['A'];
        $sw=$sx=$sy=$sxx=$sxy=0.;
        foreach($ys as $i=>$v){$w=1/($a+$ds[$i]);$z=$ipm?$xs[$i][1]:0.;$sw+=$w;$sx+=$w*$z;$sy+=$w*$v;$sxx+=$w*$z*$z;$sxy+=$w*$z*$v;}
        if(!$ipm)return $sy/$sw;
        $det=$sw*$sxx-$sx*$sx;self::must($det>0,'LOAO rank HOLD');
        $b=($sw*$sxy-$sx*$sy)/$det;return ($sy-$b*$sx)/$sw+$b*$x[$hold][1];
    }
    public static function evaluate(array $data):array{
        self::must(($data['schema']??null)==='PI_M10_SAE_PROVINCE_FRAME_V1'&&($data['scope']??null)==='INDONESIA_38_PROVINCES_2024','SAE frame scope HOLD');
        $s=$data['sources']??[];
        self::must(($s['direct']['period']??null)==='2024-03'&&($s['direct']['unit']??null)==='percent'&&($s['direct']['se_unit']??null)==='percentage_points'&&($s['ipm']['period']??null)==='2023'&&($s['ipm']['unit']??null)==='index'&&($s['population']['period']??null)==='2024'&&($s['population']['unit']??null)==='thousand_persons','SAE frame period/unit HOLD');
        $rows=$data['rows']??null;self::must(is_array($rows)&&array_is_list($rows)&&count($rows)===38,'SAE frame coverage HOLD');
        $y=$x=$d=$base=[];$pop=0.;
        foreach($rows as $i=>$r){
            self::must(($r['name']??null)===self::NAMES[$i],'SAE frame identity HOLD');
            foreach(['direct','se_pp','rse','ipm','population_thousand'] as $k)self::must(self::num($r[$k]??null),'SAE frame numeric HOLD');
            self::must($r['direct']>0&&$r['direct']<=100&&$r['se_pp']>0&&$r['rse']>0&&$r['rse']<=50&&$r['ipm']>0&&$r['ipm']<=100&&$r['population_thousand']>0,'SAE frame domain HOLD');
            // SE and RSE independently rounded in the published table.
            self::must(abs($r['se_pp']-$r['direct']*$r['rse']/100)<=0.012,'SAE SE/RSE inconsistency HOLD');
            $y[]=$r['direct'];$x[]=[1.,($r['ipm']-75.)/10.];$d[]=$r['se_pp']**2;$base[]=[1.];$pop+=$r['population_thousand'];
        }
        self::must(abs($pop-281603.8)<=1.95,'SAE national population rounding HOLD');
        $m=M10NativeSae::calculate(['direct'=>$y,'covariates'=>$x,'sampling_variance'=>$d,'reps'=>199]);
        $b=M10NativeSae::calculate(['direct'=>$y,'covariates'=>$base,'sampling_variance'=>$d,'reps'=>199]);
        $out=[];$wins=0;$mae=0.;$baseMae=0.;$weightedDirect=0.;$weightedModel=0.;
        foreach($rows as $i=>$r){
            foreach([$m,$b] as $z)self::must(self::num($z['pred'][$i])&&$z['pred'][$i]>=0&&$z['pred'][$i]<=100&&self::num($z['mse'][$i])&&$z['mse'][$i]>0&&self::num($z['lower'][$i])&&self::num($z['upper'][$i])&&$z['lower'][$i]<$z['upper'][$i],'SAE frame result HOLD');
            $p=self::held($y,$x,$d,$i,true);$q=self::held($y,$x,$d,$i,false);
            self::must(self::num($p)&&self::num($q),'LOAO result HOLD');
            $mae+=abs($p-$y[$i]);$baseMae+=abs($q-$y[$i]);$wins+=(int)($m['mse'][$i]<$d[$i]);
            $weightedDirect+=$r['population_thousand']*$y[$i];$weightedModel+=$r['population_thousand']*$m['pred'][$i];
            $out[]=$r+['sampling_variance_pp2'=>$d[$i],'estimate_percent'=>$m['pred'][$i],'bootstrap_mse_pp2'=>$m['mse'][$i],'lower_diagnostic'=>$m['lower'][$i],'upper_diagnostic'=>$m['upper'][$i],'intercept_only_mse_pp2'=>$b['mse'][$i],'loao_ipm_synthetic'=>$p,'loao_intercept_synthetic'=>$q];
        }
        return ['pass'=>true,'status'=>'M10_SAE_NATIONAL_PROVINCE_FRAME_DIAGNOSTIC','source_sha256'=>self::SOURCE_SHA256,'engine_sha256'=>self::ENGINE_SHA256,'scope'=>$data['scope'],'area_count'=>38,'expected_areas'=>38,'coverage_complete'=>true,'district_national_frame_complete'=>false,'population_total_thousand'=>$pop,'population_reference_thousand'=>281603.8,'model'=>$m['method'],'reps'=>$m['reps'],'A'=>$m['A'],'direct_mean_sampling_variance'=>array_sum($d)/38,'model_mean_mse'=>array_sum($m['mse'])/38,'intercept_only_mean_mse'=>array_sum($b['mse'])/38,'areas_model_mse_below_direct_variance'=>$wins,'loao_folds'=>38,'loao_direct_mae'=>$mae/38,'loao_intercept_mae'=>$baseMae/38,'loao_observed_direct_not_latent'=>true,'population_weighted_direct_diagnostic'=>$weightedDirect/$pop,'population_weighted_model_diagnostic'=>$weightedModel/$pop,'weighted_aggregate_official'=>false,'actual_latent_truth_observed'=>false,'source_pdf_bytes_verified'=>false,'independent_outcome_validation'=>false,'numeric_admission'=>0,'formal_m10'=>'PARTIAL','m09'=>'CLOSED','production_admission'=>false,'rows'=>$out];
    }
}
