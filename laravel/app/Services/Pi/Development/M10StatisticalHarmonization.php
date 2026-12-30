<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class M10StatisticalHarmonization {
 public function rank(array $datasets,array $terms):array {
  $out=[];foreach($datasets as $d){$title=(string)($d['title']??'');$score=0;foreach(array_unique($terms) as $t){if(trim($t)!==''&&stripos($title,$t)!==false)$score+=2;elseif(trim($t)!==''&&stripos(strip_tags((string)($d['notes']??'')),$t)!==false)$score++;}if($score)$out[]=['score'=>$score,'dataset'=>$d];}usort($out,fn($a,$b)=>$b['score']<=>$a['score']);return $out;
 }
 public function bps(array $d,string $domain,string $sha):array {
  $axes=['vervar','var','turvar','tahun','turtahun'];$map=[''=>[[]]];
  foreach($axes as $axis){$items=$d[$axis]??[];if(isset($items['val']))$items=[$items];$next=[];$pathsCount=0;foreach($map as $prefix=>$paths)foreach($paths as $path)foreach($items as $v){if(!isset($v['val'],$v['label'])||!preg_match('/^\d+$/D',(string)$v['val']))continue;$next[$prefix.$v['val']][]=array_merge($path,[$axis=>$v]);if(++$pathsCount>100000)throw new \RuntimeException('AXIS_LIMIT');}$map=$next;}
  $rows=[];$holds=[];foreach(($d['datacontent']??[]) as $k=>$v){$p=$map[$k]??[];if(count($p)!==1||!is_numeric($v)||!is_finite((float)$v)){$holds[]=['key'=>(string)$k,'reason'=>'AMBIGUOUS_OR_NONNUMERIC'];continue;}$a=$p[0];$rows[]=['indicator'=>$a['var']['label'],'indicator_id'=>$a['var']['val'],'unit'=>$a['var']['unit']??null,'domain'=>$domain,'category'=>$a['vervar']['label'],'category_axis'=>$d['labelvervar']??null,'dimensions'=>$a,'period'=>$a['tahun']['label'],'value'=>$v,'sha256'=>$sha,'locator'=>'/datacontent/'.$k,'state'=>'CANDIDATE_ONLY'];}return ['rows'=>$rows,'holds'=>$holds,'numeric_admission'=>0];
 }
 public function reconcile(array $rows):array {
  $groups=[];$holds=[];foreach($rows as $r){$fields=['indicator_id','definition_id','region_id','period_id','unit_id','dimension_id','origin_id','sha256','locator'];foreach($fields as $f)if(!isset($r[$f])||trim((string)$r[$f])===''){$holds[]=$r;continue 2;}if(!isset($r['value'])||!is_numeric($r['value'])||!is_finite((float)$r['value'])){$holds[]=$r;continue;}$key=json_encode(array_map(fn($f)=>$r[$f],array_slice($fields,0,6)),JSON_THROW_ON_ERROR);$groups[$key][]=$r;}
  $out=[];foreach($groups as $g){$values=array_unique(array_map(fn($r)=>(float)$r['value'],$g),SORT_REGULAR);$out[]=['state'=>count($values)>1?'CONFLICT_HOLD':'CONSISTENT_CANDIDATE','independent_origins'=>count(array_unique(array_column($g,'origin_id'))),'evidence'=>$g];}return ['groups'=>$out,'holds'=>$holds,'numeric_admission'=>0];
 }
}
