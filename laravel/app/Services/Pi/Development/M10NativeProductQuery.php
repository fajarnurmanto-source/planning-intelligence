<?php
namespace App\Services\Pi\Development;
final class M10NativeProductQuery {
 public static function load(string $path): array { $raw=file_get_contents($path); if($raw===false) throw new \RuntimeException('Model unavailable'); return json_decode(preg_replace('/^\xEF\xBB\xBF/','',$raw),true,512,JSON_THROW_ON_ERROR); }
 private static function median(array $v): float {sort($v,SORT_NUMERIC);$n=count($v);return ($v[intdiv($n-1,2)]+$v[intdiv($n,2)])/2;}
 private static function matches(array $r,string $region,int $year): bool {return $r['key'][0]===$region && (int)$r['key'][1]===$year;}
 public static function analyze(array $d,string $region,int $year): array {
 $q=self::base($region,$year);$q['scope']='ON_DEMAND_RECEIPT_ANALYSIS';$q['holds']=$d['summary']['holds'];
 foreach($d['statistics'] as $r){if(!self::matches($r,$region,$year))continue;$v=[];foreach($d['statistics'] as $x)if(array_slice($x['key'],1)===array_slice($r['key'],1))$v[]=$x['value'];$q['benchmarks'][]=['series'=>array_slice($r['key'],2),'value'=>$r['value'],'median'=>self::median($v),'n'=>count($v),'scope'=>'same_year_unweighted_descriptive'];}
 if($region==='3471'){foreach(['evaluation','problems'] as $k)$q[$k]=array_values(array_filter($d[$k],fn($r)=>(int)$r['year']===$year));if($year===2025)$q['candidates']=$d['candidates'];}return $q; }
 private static function base(string $region,int $year):array{return ['region'=>$region,'year'=>$year,'benchmarks'=>[],'evaluation'=>[],'problems'=>[],'candidates'=>[],'portfolio'=>['status'=>'ABSTAIN_NO_ELIGIBLE_OPTIONS','selected'=>[]],'production_admission'=>false,'actual_inference'=>'HOLD'];}
 public static function extended(array $d,string $region,int $year,string $scope):array {
 $q=$scope==='district'?self::analyze($d,$region,$year):self::base($region,$year);$q['scope']=$scope;$q['additional_use']='SOURCE_REPORTED_DESCRIPTIVE_ONLY';$q['additional_observations']=[];$q['native_display_only']=[];
 foreach($d['source_reported_statistics'] as $x)if($x['scope']===$scope&&self::matches($x,$region,$year))$q['additional_observations'][]=array_intersect_key($x,array_flip(['key','value','receipt_sha256','unit_proof']));
 if($scope==='district')foreach(array_merge($d['source_native_identity_unresolved'],$d['source_native_identity_aliases']??[]) as $x)if(self::matches($x,$region,$year))$q['native_display_only'][]=$x;return $q;}
 public static function product(string $model,string $policy,string $region,int $year,string $scope,string $domain='',string $action=''):array {
 $raw=file_get_contents($model);$p=self::load($policy);if($raw===false||!hash_equals($p['model_sha256'],hash('sha256',$raw)))throw new \RuntimeException('policy/model mismatch');$g=$p['residual_gates'];
 if($domain!==''||$action!=='')return ['permitted'=>in_array($action,$g[$domain]['allowed']??[],true),'production_admission'=>false];
 $d=json_decode($raw,true,512,JSON_THROW_ON_ERROR);$q=self::extended($d,$region,$year,$scope);$q['source_reported_cohorts']=[];
 foreach($d['source_reported_statistics'] as $r){if($r['scope']!==$scope||!self::matches($r,$region,$year))continue;$v=[];foreach($d['source_reported_statistics'] as $x)if($x['scope']===$scope&&array_slice($x['key'],1)===array_slice($r['key'],1))$v[]=$x['value'];$q['source_reported_cohorts'][]=['series'=>array_slice($r['key'],2),'n'=>count($v),'median'=>self::median($v),'value'=>$r['value'],'cohort'=>'source_reported_only','receipt'=>$r['receipt_sha256']];}
 $q['temporal_receipts']=[];
 if($scope==='district'){
 $source=dirname($model).'/temporal-source.json';
 $bytes=file_get_contents($source);
 if($bytes===false||!hash_equals('5f4d1e6330766337f4909871269eaaecf183b21c16e64b8a7fd85130758775ed',hash('sha256',$bytes)))throw new \RuntimeException('Temporal source integrity mismatch');
 $rows=json_decode($bytes,true,512,JSON_THROW_ON_ERROR);
 $rows=array_values(array_filter($rows,fn($r)=>$r['key'][2]===$region));
 $computed=(new M10NativeTemporal)->calculate($rows)['trends'];
 $q['temporal_receipts']=array_values(array_filter($computed,fn($r)=>max($r['years'])===$year));
 }
 foreach($q['evaluation'] as $r)if($r['actual']!==null){[$lo,$hi]=$r['target'];$gap=max(0,$r['direction']==='up'?$lo-$r['actual']:$r['actual']-$hi);if(abs($gap-$r['adverse_gap'])>1e-9)throw new \RuntimeException('Gap mismatch');}
 $q['forecast_receipts']=$q['spatial_receipts']=$q['candidates']=[];$q['spatial_scope']='national exploratory receipt; not regional estimate';$q['execution_modes']=['CP01'=>'dynamic_descriptive','CP02'=>'native_temporal_dynamic_other_receipts_only','CP03'=>'receipt_only','CP04'=>'gap_recomputed','CP05'=>'receipt_only_abstain'];$q['capability_policy']=$g;return $q; }
}
