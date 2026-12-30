<?php
namespace App\Services\Pi\Development;
final class M11Narrative {
 public static function render(array $facts,array $plan):array {
  $heads=['evaluation'=>'Pencapaian sasaran pembangunan','comparison'=>'Posisi relatif wilayah','trend'=>'Perkembangan pembangunan'];
  $kinds=['evaluation'=>'E','comparison'=>'B','trend'=>'T'];$seen=[];$out=[];
  if(!array_is_list($plan)||!count($plan)||count($plan)>count($facts))throw new \RuntimeException('Invalid plan');
  foreach($plan as $row){$theme=$row['theme']??'';$ids=$row['ids']??null;if(!is_string($theme)||!isset($heads[$theme])||!is_array($ids)||!array_is_list($ids)||!count($ids))throw new \RuntimeException('Invalid theme');$parts=[];foreach($ids as $id){if(!is_string($id)||!isset($facts[$id])||isset($seen[$id])||$id[0]!==$kinds[$theme])throw new \RuntimeException('Invalid evidence');$seen[$id]=true;$parts[]=$facts[$id];}$out[]=['heading'=>$heads[$theme],'text'=>implode(' Selain itu, ', $parts),'ids'=>$ids];}
  if(count($seen)!==count($facts))throw new \RuntimeException('Incomplete evidence');return $out;
 }
 public static function fallback(array $facts):array { $plan=[];foreach(['evaluation'=>'E','comparison'=>'B','trend'=>'T'] as $theme=>$kind){$ids=array_values(array_filter(array_keys($facts),fn($id)=>$id[0]===$kind));if($ids)$plan[]=['theme'=>$theme,'ids'=>$ids];}return $plan?self::render($facts,$plan):[]; }
 public static function readable(array $facts,array $charts,array $plan):array {
  $out=self::render($facts,$plan);$by=[];foreach($charts as $c)$by[$c['id']]=$c;
  $names=['ipm'=>'Indeks Pembangunan Manusia','poverty_p0'=>'Tingkat kemiskinan','growth'=>'Pertumbuhan ekonomi','tpt'=>'Tingkat pengangguran terbuka'];
  $fmt=fn($v)=>rtrim(rtrim(number_format((float)$v,2,',','.'),'0'),',');
  foreach($out as &$row){$parts=[];foreach($row['ids'] as $id){$c=$by[$id]??null;if(!$c){$parts[]=$facts[$id];continue;}$k=explode(' / ',$c['label']);$key=$k[0];if($key==='0000'&&($k[1]??'')==='621')$key='poverty_p0';if($key==='3400'&&($k[1]??'')==='383')$key='growth';$name=$names[$key]??$c['label'];foreach(['laki-laki','perempuan'] as $sex)if(in_array($sex,$k,true))$name.=' '.$sex;$unit=$key==='ipm'?' poin':(isset($names[$key])?' persen':'');$v=$c['values'];
   if($c['kind']==='E'){$position=$v[0]<$v[1]?'di bawah':($v[0]>$v[2]?'di atas':'dalam');$parts[]="$name tercatat sebesar ".$fmt($v[0])."$unit, berada $position rentang sasaran ".$fmt($v[1]).' hingga '.$fmt($v[2])."$unit. ".(str_contains($facts[$id],'Perlu telaah percepatan')?'Capaian ini memerlukan telaah kebutuhan percepatan.':'Menurut ukuran kesenjangan yang digunakan, tidak terdapat kesenjangan merugikan.');}
   elseif($c['kind']==='B'){$position=$v[0]<$v[1]?'lebih rendah daripada':($v[0]>$v[1]?'lebih tinggi daripada':'setara dengan');$parts[]="$name sebesar ".$fmt($v[0])."$unit, $position median pembanding sebesar ".$fmt($v[1])."$unit. Ini merupakan perbandingan deskriptif, bukan ukuran efektivitas program.";}
   else{$first=reset($v);$last=end($v);$direction=$last>$first?'meningkat':($last<$first?'menurun':'tidak berubah');$parts[]="$name $direction dari ".$fmt($first)."$unit pada ".reset($c['labels']).' menjadi '.$fmt($last)."$unit pada ".end($c['labels']).'. Perubahan ini menggambarkan perkembangan historis, bukan prediksi atau bukti dampak program.';}
  }$row['text']=implode(' ', $parts);}unset($row);return $out;
 }
 public static function defaultPlan(array $facts):array {$p=[];foreach(self::fallback($facts) as $r)$p[]=['theme'=>['E'=>'evaluation','B'=>'comparison','T'=>'trend'][$r['ids'][0][0]],'ids'=>$r['ids']];return $p;}
}
