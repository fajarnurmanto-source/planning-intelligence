<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class M10NativeForecastCalibration {
    public const SOURCE_SHA='5f4d1e6330766337f4909871269eaaecf183b21c16e64b8a7fd85130758775ed';
    public const CONTRACT='PI_M10_FORECAST_CALIBRATION_V1';
    private static function need(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);}
    public static function run(string $source):array{
        self::need(is_file($source)&&hash_file('sha256',$source)===self::SOURCE_SHA,'SOURCE_HASH_HOLD');
        $rows=json_decode(file_get_contents($source),true,512,JSON_THROW_ON_ERROR);
        self::need(count($rows)===7337,'SOURCE_COUNT_HOLD');
        $result=self::calculate($rows);
        self::need(count($result['candidates'])===464&&count($result['evaluations'])===1392,'SERIES_COUNT_HOLD');
        $result['source_sha256']=self::SOURCE_SHA;
        return $result;
    }
    private static function point(array $series,int $year,string $method):float{
        $history=array_filter($series,fn($v,$y)=>$y<$year,ARRAY_FILTER_USE_BOTH);
        self::need(count($history)>=2&&array_key_last($history)===$year-1,'TRAINING_PERIOD_HOLD');
        $last=end($history);
        return $method==='drift'?$last+($last-reset($history))/(count($history)-1):$last;
    }
    private static function metrics(array $rows):array{
        $n=count($rows);self::need($n>0,'EMPTY_METRICS');
        $e=array_column($rows,'absolute_error');$base=array_column($rows,'naive_absolute_error');
        $covered=array_values(array_filter(array_column($rows,'covered'),fn($v)=>is_bool($v)));
        return ['n'=>$n,'mae'=>array_sum($e)/$n,'rmse'=>sqrt(array_sum(array_map(fn($v)=>$v*$v,$e))/$n),
            'naive_mae'=>array_sum($base)/$n,'coverage_n'=>count($covered),
            'covered'=>count(array_filter($covered)),'coverage'=>$covered?count(array_filter($covered))/count($covered):null];
    }
    private static function quantile90(array $errors):?float{
        sort($errors,SORT_NUMERIC);$n=count($errors);$rank=(int)ceil(($n+1)*0.9);
        return $n>=30&&$rank<=$n?(float)$errors[$rank-1]:null;
    }
    public static function calculate(array $rows):array{
        $groups=[];$seen=[];
        foreach($rows as $r){
            $k=$r['key'];self::need(count($k)===6&&is_int($k[4])&&$k[4]<=2025&&$k[4]>=2010&&in_array($k[1],[621,383],true),'KEY_PERIOD_HOLD');
            self::need($r['raw_verified']===true&&$r['district_candidate']===true&&$r['range_pass']===true&&$r['longitudinal_admitted']===false&&!empty($r['identity_anchor_receipts'])&&$r['unit']==='percent'&&is_numeric($r['value'])&&is_finite((float)$r['value'])&&preg_match('/^[0-9a-f]{64}$/D',$r['receipt_sha256'])===1,'SOURCE_ROW_HOLD');
            self::need(($k[1]===621&&$r['series']==='poverty')||($k[1]===383&&$r['series']==='growth_constant_2010'),'SERIES_UNIT_HOLD');
            self::need($k[1]!==621||($r['value']>=0&&$r['value']<=100),'PERCENT_RANGE_HOLD');
            $id=json_encode($k,JSON_THROW_ON_ERROR);self::need(!isset($seen[$id]),'DUPLICATE');$seen[$id]=true;
            $g=json_encode([$k[0],$k[1],$k[2],$k[3],$k[5]],JSON_THROW_ON_ERROR);
            if(isset($groups[$g]))self::need($groups[$g]['label']===$r['region_name'],'LABEL_HOLD');
            $groups[$g]['label']=$r['region_name'];$groups[$g]['values'][$k[4]]=(float)$r['value'];$groups[$g]['hashes'][$k[4]]=$r['receipt_sha256'];
        }
        ksort($groups,SORT_STRING);$cal=[];$selected=[];
        foreach($groups as $id=>&$g){
            ksort($g['values'],SORT_NUMERIC);ksort($g['hashes'],SORT_NUMERIC);$v=$g['values'];$years=array_keys($v);
            self::need($years===range($years[0],2025)&&$years[0]<=2016,'GAP_HOLD');
            $key=json_decode($id,true,512,JSON_THROW_ON_ERROR);$indicator=(string)$key[1];
            $errors=['naive'=>[],'drift'=>[]];
            // Method selection only uses pre-2020 rolling one-step errors.
            for($y=$years[0]+3;$y<=2019;$y++)foreach(array_keys($errors) as $method)$errors[$method][]=abs($v[$y]-self::point($v,$y,$method));
            $n=count($errors['naive']);$mae=[];foreach($errors as $method=>$e)$mae[$method]=$n>=3?array_sum($e)/$n:null;
            $method=$n>=3&&$mae['drift']<$mae['naive']?'drift':'naive';
            $g['selected']=$method;$g['selection_n']=$n;$g['selection_mae']=$mae;
            $selected[$method]=($selected[$method]??0)+1;
            for($y=2020;$y<=2022;$y++)$cal[$indicator][$y][]=abs($v[$y]-self::point($v,$y,$method));
        }unset($g);
        $radius=[];$calReport=[];
        foreach($cal as $indicator=>$byYear){
            $r=[];foreach($byYear as $y=>$e){$q=self::quantile90($e);$r[]=$q;$calReport[$indicator][$y]=['n'=>count($e),'quantile90'=>$q];}
            // Separate indicators. Maximum annual empirical radius; not a distribution-free guarantee.
            $radius[$indicator]=in_array(null,$r,true)?null:max($r);
        }
        $eval=[];$future=[];$blocks=[];$provinceBlocks=[];
        foreach($groups as $id=>$g){
            $key=json_decode($id,true,512,JSON_THROW_ON_ERROR);$indicator=(string)$key[1];$v=$g['values'];$method=$g['selected'];$r=$radius[$indicator];
            for($y=2023;$y<=2025;$y++){
                $p=self::point($v,$y,$method);$a=$v[$y];$err=abs($a-$p);
                $e=['key'=>$key,'year'=>$y,'training_through'=>$y-1,'method'=>$method,'predicted'=>$p,'actual'=>$a,'actual_receipt'=>$g['hashes'][$y],'absolute_error'=>$err,'naive_absolute_error'=>abs($v[$y-1]-$a),'covered'=>$r===null?null:$err<=$r+1e-12];
                $eval[]=$e;$blocks[$indicator][$y][]=$e;$provinceBlocks[$indicator][$y][substr($key[2],0,2)][]=$e;
            }
            $future[]=['key'=>$key,'label'=>$g['label'],'year'=>2026,'training_through'=>2025,'method'=>$method,'selection_n'=>$g['selection_n'],'selection_mae'=>$g['selection_mae'],'point_candidate'=>self::point($v,2026,$method),'diagnostic_radius'=>$r,'last_source_receipt'=>$g['hashes'][2025],'forecast_admitted'=>false,'interval_admitted'=>false,'actual'=>null];
        }
        $metrics=[];$blockMetrics=[];$provinceMetrics=[];
        foreach($blocks as $indicator=>$years){$all=[];foreach($years as $y=>$e){$blockMetrics[$indicator][$y]=self::metrics($e);$all=array_merge($all,$e);foreach($provinceBlocks[$indicator][$y] as $p=>$ee)$provinceMetrics[$indicator][$y][$p]=self::metrics($ee);}$metrics[$indicator]=self::metrics($all);}
        return ['pass'=>true,'schema'=>self::CONTRACT,'status'=>'HISTORICAL_DIAGNOSTIC_PASS_FORECAST_ADMISSION_HOLD','source_rows'=>count($rows),'series_count'=>count($groups),'selection_counts'=>$selected,
            'protocol'=>['method_candidates'=>['naive','drift'],'selection_through'=>2019,'minimum_selection_folds'=>3,'calibration_years'=>[2020,2021,2022],'evaluation_years'=>[2023,2024,2025],'future_year'=>2026,'nominal_diagnostic_coverage'=>0.9,'radius_rule'=>'max annual 90% absolute residual quantile; minimum 30 rows per indicator-year','dependence'=>'report province and year blocks; no independent/exchangeable claim','issued_before_actual_release'=>false],
            'calibration'=>$calReport,'diagnostic_radius'=>$radius,'evaluation_metrics'=>$metrics,'year_blocks'=>$blockMetrics,'province_blocks'=>$provinceMetrics,'evaluations'=>$eval,'candidates'=>$future,
            'new_unseen_period'=>'NOT_VERIFIED','certified_series'=>false,'independent_holdout'=>false,'forecast_admission'=>false,'interval_admission'=>false,'production_admission'=>false,'m09'=>'CLOSED','formal_m10'=>'PARTIAL'];
    }
}
