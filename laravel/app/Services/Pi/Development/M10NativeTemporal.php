<?php
namespace App\Services\Pi\Development;
final class M10NativeTemporal {
 public function calculate(array $rows): array {
  $groups=[]; $seen=[];
  foreach($rows as $r){$k=$r['key'];$id=json_encode($k);if(isset($seen[$id])||!empty($r['longitudinal_admitted'])||empty($r['identity_anchor_receipts'])||empty($r['raw_verified'])||!is_numeric($r['value'])||!is_finite((float)$r['value']))throw new \RuntimeException('Invalid admitted receipt');$seen[$id]=true;$g=[$k[0],$k[1],$k[2],$k[3],$k[5]];$groups[json_encode($g)][]=$r;}
  $trends=[];$forecasts=[];
  foreach($groups as $id=>$rr){usort($rr,fn($a,$b)=>$a['key'][4]<=>$b['key'][4]);$years=array_map(fn($r)=>(int)$r['key'][4],$rr);$v=array_map(fn($r)=>(float)$r['value'],$rr);$n=count($v);if($n<3||$years!==range($years[0],$years[$n-1])||count(array_unique(array_column($rr,'region_name')))!==1)throw new \RuntimeException('Invalid series continuity');$xm=array_sum($years)/$n;$ym=array_sum($v)/$n;$xx=0;$xy=0;foreach($years as $i=>$x){$xx+=($x-$xm)**2;$xy+=($x-$xm)*($v[$i]-$ym);} $key=json_decode($id,true);$trends[]=['key'=>$key,'years'=>$years,'slope_per_year'=>$xy/$xx,'first'=>$v[0],'last'=>$v[$n-1],'scope'=>'reported_series_descriptive'];
   if($n>=8){$e=[];for($i=5;$i<$n;$i++){$last=$v[$i-1];$e[]=[abs($v[$i]-$last),abs($v[$i]-($last+($last-$v[0])/($i-1)))];}$hold=array_pop($e);$mae=[array_sum(array_column($e,0))/count($e),array_sum(array_column($e,1))/count($e)];$c=$mae[1]<$mae[0]?1:0;$forecasts[]=['key'=>$key,'folds'=>count($e)+1,'selection_mae'=>$mae,'selected'=>['naive','drift'][$c],'final_holdout_absolute_error'=>$hold[$c],'next_year_candidate'=>$v[$n-1]+($v[$n-1]-$v[0])/($n-1)*$c,'status'=>'EXPLORATORY_NOT_ADMITTED'];}
  }return ['trends'=>$trends,'backtests'=>$forecasts];
 }
}
