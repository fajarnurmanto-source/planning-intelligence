<?php
namespace App\Services\Pi\Development;
final class M11Semantics {
 public static function classify(array $c):array {
  $v=$c['values'];$k=$c['kind'];
  if($k==='E'){$a=$v['Realisasi'];$lo=$v['Target bawah'];$hi=$v['Target atas'];if($lo>$hi)throw new \RuntimeException('Invalid target interval');$pos=$a<$lo?'BELOW_TARGET':($a>$hi?'ABOVE_TARGET':'WITHIN_TARGET');$dir=$c['preferred_direction_not_observed_change']??null;return ['position'=>$pos,'assessment'=>$pos==='WITHIN_TARGET'?'WITHIN_BAND':($dir==='up'?($pos==='ABOVE_TARGET'?'FAVORABLE':'ADVERSE'):($dir==='down'?($pos==='BELOW_TARGET'?'FAVORABLE':'ADVERSE'):'HOLD_DIRECTION'))];}
  if($k==='B')return ['position'=>$v['Wilayah']<$v['Median']?'BELOW_MEDIAN':($v['Wilayah']>$v['Median']?'ABOVE_MEDIAN':'AT_MEDIAN')];
  if($k==='T')return ['position'=>$c['slope_per_year']<0?'NEGATIVE_SLOPE':($c['slope_per_year']>0?'POSITIVE_SLOPE':'ZERO_SLOPE')];
  throw new \RuntimeException('Unknown kind');
 }
 public static function enrich(array $a):array {foreach($a['context'] as &$c)$c['computed']=self::classify($c);unset($c);return $a;}
 public static function canonical(array $context):array {
  $groups=[];$heads=['E'=>'Pencapaian sasaran pembangunan','B'=>'Posisi relatif wilayah','T'=>'Perkembangan pembangunan'];
  foreach($context as $id=>$c){$k=$c['kind'];$v=$c['values'];$n=$c['indicator'];$u=$c['unit'];$s=self::classify($c);$pos=$s['position'];
   if($k==='E'){$relation=['BELOW_TARGET'=>'di bawah batas bawah','ABOVE_TARGET'=>'di atas batas atas','WITHIN_TARGET'=>'dalam rentang'][$pos];$text="$n mencapai {$v['Realisasi']} $u, $relation target {$v['Target bawah']}–{$v['Target atas']} $u.";$text.=' '.(['FAVORABLE'=>'Posisi ini menguntungkan menurut arah sasaran.','ADVERSE'=>'Posisi ini menunjukkan kesenjangan terhadap sasaran.','WITHIN_BAND'=>'Capaian berada dalam rentang sasaran.','HOLD_DIRECTION'=>'Arah sasaran belum terkonfirmasi.'][$s['assessment']]);}
   elseif($k==='B'){$relation=['BELOW_MEDIAN'=>'di bawah','ABOVE_MEDIAN'=>'di atas','AT_MEDIAN'=>'setara dengan'][$pos];$text="$n sebesar {$v['Wilayah']} $u, $relation median {$v['Median']} $u dari {$c['observations']} observasi.";if($c['observations']<10)$text.=' Kelompok pembanding terbatas; jangan generalisasikan.';}
   else{$start=$c['start_year'];$end=$c['end_year'];$unit=$u==='persen'?'poin persentase per tahun':($u==='poin'?'poin per tahun':'satuan indikator per tahun');$text="$n: {$v[$start]} $u ($start) menjadi {$v[$end]} $u ($end), dengan kemiringan tren {$c['slope_per_year']} $unit. Tren deskriptif, bukan prediksi.";}
   $groups[$k]['heading']=$heads[$k];$groups[$k]['text']=trim(($groups[$k]['text']??'').' '.$text);$groups[$k]['ids'][]=$id;
  }return array_values($groups);
 }
 // Only questions are admitted as AI synthesis. Factual assertions remain server-owned.
 public static function draft(array $facts,array $plan,array $context):array {
  if(!array_is_list($plan)||count($plan)!==1)throw new \RuntimeException('Expected one synthesis question');$r=$plan[0];$ids=$r['ids']??[];$text=$r['text']??'';
  if(($r['theme']??null)!=='synthesis'||!is_array($ids)||!array_is_list($ids)||count($ids)<2||!is_string($text)||strlen($text)>1200||!preg_match('/^(Bagaimana|Apa|Faktor apa|Sejauh mana)\b[^.!?]*\?$/iu',trim($text))||preg_match('/[0-9<>\[\]]|menyebabkan|terbukti|dipastikan|alokasi|di atas|di bawah|dalam rentang|meningkat|menurun/iu',$text))throw new \RuntimeException('Unsafe synthesis question');
  $names=[];$kinds=[];foreach($ids as $id){if(!is_string($id)||!isset($facts[$id],$context[$id]))throw new \RuntimeException('Unknown reference');$names[]=$context[$id]['indicator'];$kinds[]=$context[$id]['kind'];}if(count(array_unique($names))<2||count(array_unique($kinds))<2)throw new \RuntimeException('Insufficient synthesis evidence');
  return array_merge(self::canonical($context),[['heading'=>'Pertanyaan telaah AI (draf)','text'=>trim($text),'ids'=>$ids]]);
 }
}
