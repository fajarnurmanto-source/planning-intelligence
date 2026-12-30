<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class M10Cp06Policy {
 public const GATES=[
  'administrative'=>['status'=>'HOLD_AUTHORITY','allowed'=>['display_exact_source_observation'],'denied'=>['canonical_join','comparison','longitudinal','spatial','causal']],
  'forecast'=>['status'=>'HOLD_NO_UNSEEN_PERIOD','allowed'=>['exploratory_point_projection'],'denied'=>['calibrated_interval_claim']],
  'sae'=>['status'=>'HOLD_FULL_FRAME','allowed'=>['pilot_only'],'denied'=>['national_estimate','district_estimate']],
  'intervention'=>['status'=>'HOLD_EFFECT_VERIFICATION','allowed'=>['literature_review'],'denied'=>['effect_admission','benefit_based_portfolio']]
 ];
 public static function verify(string $model,string $policy):array {
  $p=M10NativeProductQuery::load($policy);$hash=hash_file('sha256',$model);
  if(!$hash||!is_string($p['model_sha256']??null)||!hash_equals($p['model_sha256'],$hash)||!is_array($p['residual_gates']??null))throw new \RuntimeException('CP06_MODEL_BINDING_HOLD');
  $g=$p['residual_gates'];
  if(count($g)!==count(self::GATES))throw new \RuntimeException('CP06_GATE_SET_HOLD');
  foreach(self::GATES as $name=>$expected){
   $actual=$g[$name]??null;
   if(!is_array($actual)||($actual['status']??null)!==$expected['status'])throw new \RuntimeException('CP06_GATE_STATUS_HOLD');
   foreach(['allowed','denied'] as $key){$a=$actual[$key]??null;$b=$expected[$key];if(!is_array($a))throw new \RuntimeException('CP06_GATE_ACTION_HOLD');sort($a);sort($b);if($a!==$b)throw new \RuntimeException('CP06_GATE_ACTION_HOLD');}
  }
  return $p;
 }
 public static function query(string $model,string $policy,string $region,int $year,string $scope,string $domain='',string $action='',string $mode='product'):array {
  $p=self::verify($model,$policy);
  if($domain!==''||$action!=='')return ['permitted'=>in_array($action,self::GATES[$domain]['allowed']??[],true),'production_admission'=>false];
  $q=M10NativeProductQuery::product($model,$policy,$region,$year,$scope);
  if($mode==='analysis')$q['scope']='ON_DEMAND_RECEIPT_ANALYSIS';
  if($mode==='preview'){
   $d=M10NativeProductQuery::load($model);
   $q['statistics']=array_values(array_filter($d['statistics'],fn($x)=>$scope==='district'&&$x['key'][0]===$region&&(int)$x['key'][1]===$year));
   $q['trends']=$q['temporal_receipts'];
   $q['forecast_evidence']=$q['spatial_context']=[];
   $q['holds']=$d['summary']['holds'];
   $q['scope']='EXPLORATORY_READ_ONLY';
  }
  if(hash_file('sha256',$model)!==$p['model_sha256']||self::verify($model,$policy)!==$p)throw new \RuntimeException('CP06_SOURCE_CHANGED');
  return $q;
 }
}
