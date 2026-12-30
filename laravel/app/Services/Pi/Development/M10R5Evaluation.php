<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class M10R5Evaluation {
 public static function evaluate(array $model,array $raw,int $year):array {
  $base=M10FinalConsolidated::evaluation($model);$rows=[];$counts=[];
  foreach($base['rows'] as $r){$status=$r['evaluation_status'];$candidates=[];
   if($r['actual']===null){if((int)$r['year']>$year)$status='NOT_YET_DUE';else{
    $candidates=M10R4Data::targetCandidates([$r],$raw)[0]['candidates'];$unique=[];
    foreach($candidates as $c){if(!is_numeric($c['value'])||!is_finite((float)$c['value'])||!preg_match('/^[a-f0-9]{64}$/D',$c['sha256'])||empty($c['locator']))continue;$v=(float)$c['value'];if($v>100||($r['indicator']==='growth'?$v< -100:$v<0))continue;$unique[(string)$v][]=$c;}
    $status=!$unique?'HOLD_NO_ACTUAL':(count($unique)>1?'HOLD_CONFLICTING_ACTUAL':'HOLD_DEFINITION_PERIOD_REVIEW');
    if(count($unique)===1){$v=(float)array_key_first($unique);$r['diagnostic_actual']=$v;$r['diagnostic_gap']=max(0.,$r['direction']==='up'?$r['target'][0]-$v:$v-$r['target'][1]);}
   }}
   $r['evaluation_status']=$status;$r['candidate_evidence']=$candidates;$rows[]=$r;$counts[$status]=($counts[$status]??0)+1;
  }
  return ['status'=>'PARTIAL_SOURCE_REPORTED_TARGET_ACTUAL','rows'=>$rows,'actual_count'=>$base['actual_count'],'due_count'=>count(array_filter($rows,fn($r)=>(int)$r['year']<=$year)),'status_counts'=>$counts,'admission'=>false];
 }
}
