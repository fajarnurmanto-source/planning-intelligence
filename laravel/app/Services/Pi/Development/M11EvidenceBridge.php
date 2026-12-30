<?php
namespace App\Services\Pi\Development;
final class M11EvidenceBridge {
 public static function bind(array $q,string $model,string $policy,string $region,int $year,string $scope):array {
 $raw=file_get_contents($model);$p=M10NativeProductQuery::load($policy);
 if($raw===false||!hash_equals($p['model_sha256'],hash('sha256',$raw)))throw new \RuntimeException('Evidence model mismatch');
 $d=json_decode($raw,true,512,JSON_THROW_ON_ERROR);$hash=hash('sha256',$raw);
 foreach(['evaluation','benchmarks','source_reported_cohorts'] as $kind)foreach($q[$kind]??[] as $i=>$r){
 $matches=[];$cohort=[];$table=$kind==='evaluation'?'evaluation':($kind==='benchmarks'?'statistics':'source_reported_statistics');
 foreach($d[$table]??[] as $j=>$x){
 if($kind==='evaluation'){if($x===$r)$matches[$j]=$x;continue;}
 $k=$x['key']??[];if(($kind==='source_reported_cohorts'&&($x['scope']??null)!==$scope)|| (int)($k[1]??0)!==$year||array_slice($k,2)!==($r['series']??[]))continue;
 $cohort[$j]=$x;if(($k[0]??null)===$region&&($x['value']??null)===$r['value'])$matches[$j]=$x;
 }
 if(count($matches)!==1)continue;
 if($kind!=='evaluation'){ $values=array_column($cohort,'value');sort($values,SORT_NUMERIC);$n=count($values);if(!$n||$n!=(int)$r['n']||abs(($values[intdiv($n-1,2)]+$values[intdiv($n,2)])/2-$r['median'])>1e-9)continue; }
 $j=array_key_first($matches);$x=$matches[$j];$q[$kind][$i]['evidence_ref']=['type'=>'M10_READ_MODEL_ROW','model_sha256'=>$hash,'table'=>$table,'row'=>$j,'row_sha256'=>hash('sha256',json_encode($x)),'upstream_receipt'=>$x['receipt_sha256']??null,'publisher_source_status'=>'HOLD_UNLESS_UPSTREAM_RESOLVED','cohort_rows'=>count($cohort),'cohort_sha256'=>$cohort?hash('sha256',json_encode($cohort)):null];
 }
 $path=dirname($model).'/temporal-source.json';if(is_file($path)){$bytes=file_get_contents($path);$h=hash('sha256',$bytes);if(hash_equals('5f4d1e6330766337f4909871269eaaecf183b21c16e64b8a7fd85130758775ed',$h)){$rows=json_decode($bytes,true,512,JSON_THROW_ON_ERROR);foreach($q['temporal_receipts']??[] as $i=>$r){$matched=[];foreach($rows as $j=>$x){$k=$x['key'];if([$k[0],$k[1],$k[2],$k[3],$k[5]]===$r['key']&&in_array((int)$k[4],$r['years'],true))$matched[$j]=$x;}if(count($matched)!==count($r['years']))continue;$calc=(new M10NativeTemporal)->calculate(array_values($matched))['trends'];if(count($calc)!==1||$calc[0]!==$r)continue;$q['temporal_receipts'][$i]['evidence_ref']=['type'=>'M10_TEMPORAL_ROWS','file_sha256'=>$h,'rows'=>array_keys($matched),'rows_sha256'=>hash('sha256',json_encode($matched)),'publisher_source_status'=>'HOLD_UNLESS_UPSTREAM_RESOLVED'];}}}
 return $q;
 }
}
