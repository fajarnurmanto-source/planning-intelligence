<?php
namespace App\Services\Pi\Development;
final class M11Generative {
 public static function validate(array $facts,array $plan,array $context):array {
  $heads=['evaluation'=>'Pencapaian sasaran pembangunan','comparison'=>'Posisi relatif wilayah','trend'=>'Perkembangan pembangunan','synthesis'=>'Sintesis dan kebutuhan telaah'];
  if(!array_is_list($plan)||!count($plan)||count($plan)>20)throw new \RuntimeException('Invalid draft');
  $seen=[];$out=[];$synthesis=false;
  foreach($plan as $row){$theme=$row['theme']??null;$ids=$row['ids']??null;$text=$row['text']??null;
   if(!is_string($theme)||!isset($heads[$theme])||!is_array($ids)||!array_is_list($ids)||!count($ids)||!is_string($text)||strlen($text)>6000)throw new \RuntimeException('Invalid paragraph');
   foreach($ids as $id){if(!is_string($id)||!isset($facts[$id]))throw new \RuntimeException('Unknown reference');$seen[$id]=true;}
   if(strlen(trim($text))<40||preg_match('/[<>\[\]]|poverty_p0|constant_2010|sakernas_august|long_form_sp2020/iu',$text))throw new \RuntimeException('Unsupported prose');
   if(preg_match('/menyebabkan|terbukti efektif|dipastikan|pasti akan|alokasikan anggaran/iu',$text))throw new \RuntimeException('Unsupported assertion');
   if($theme==='evaluation'&&preg_match('/arah perubahan|meningkat|menurun|kenaikan|penurunan/iu',$text))throw new \RuntimeException('Target direction is not observed change');
   if($theme==='trend'&&preg_match('/(?<!poin )persen per tahun/iu',$text))throw new \RuntimeException('Slope unit must be percentage points');
   $allowed=[];foreach($ids as $id){$c=$context[$id]??[];foreach(array_merge(array_values($c['values']??[]),array_intersect_key($c,array_flip(['adverse_gap','observations','slope_per_year','start_year','end_year']))) as $n)if(is_numeric($n))$allowed[]=(float)$n;}
   preg_match_all('/-?\d+(?:[,.]\d+)?/u',$text,$nums);foreach($nums[0] as $n){$v=(float)str_replace(',','.',$n);if(!array_filter($allowed,fn($x)=>abs($x-$v)<1e-8))throw new \RuntimeException('Unsupported numeric literal');}
   $kinds=array_unique(array_map(fn($id)=>$id[0],$ids));if($theme==='synthesis'){if(count($kinds)<2)throw new \RuntimeException('Synthesis needs multiple evidence types');$allNames=array_unique(array_column($context,'indicator'));$names=array_unique(array_map(fn($id)=>$context[$id]['indicator']??'', $ids));if(count($allNames)>1&&count($names)<2)throw new \RuntimeException('Synthesis needs distinct indicators');$synthesis=true;}elseif($kinds!==[]&&(count($kinds)!==1||reset($kinds)!==['evaluation'=>'E','comparison'=>'B','trend'=>'T'][$theme]))throw new \RuntimeException('Theme mismatch');
   $out[]=['heading'=>$heads[$theme],'text'=>$text,'ids'=>$ids];
  }
  if(count($seen)!==count($facts))throw new \RuntimeException('Incomplete evidence');
  if(count(array_unique(array_map(fn($id)=>$id[0],array_keys($facts))))>1&&!$synthesis)throw new \RuntimeException('Missing synthesis');
  return $out;
 }
}
