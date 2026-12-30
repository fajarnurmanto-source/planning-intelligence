<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use RuntimeException;
/** Conservative ruled-grid candidate. No semantic or numeric admission. */
final class NativeRasterGrid {
 public static function detect(string $pixels,int $w,int $h):array {
  $hold=['state'=>'GRID_STRUCTURE_HOLD']; if($w<24||$h<24||$w*$h>12000000||strlen($pixels)!==$w*$h)return $hold;
  $rows=array_fill(0,$h,0);$cols=array_fill(0,$w,0);
  for($y=0;$y<$h;$y++)for($x=0;$x<$w;$x++)if(ord($pixels[$y*$w+$x])<100){$rows[$y]++;$cols[$x]++;}
  $edges=static function(array $counts,int $threshold):array{$out=[];$start=null;foreach([...$counts,0] as $i=>$v){if($v>=$threshold){$start??=$i;}elseif($start!==null){$out[]=intdiv($start+$i-1,2);$start=null;}}return $out;};
  $xs=$edges($cols,(int)ceil($h*.25));$ys=$edges($rows,(int)ceil($w*.35));$nr=count($ys)-1;$nc=count($xs)-1;
  if($nr<2||$nc<2||$nr*$nc>1000||$nr>100||$nc>100)return $hold;
  foreach([$xs,$ys] as $a)for($i=1;$i<count($a);$i++)if($a[$i]-$a[$i-1]<12)return $hold;
  $line=static function(int $fixed,int $a,int $b,bool $vertical)use($pixels,$w,$h):int{$hits=0;for($i=$a+3;$i<$b-2;$i++){for($d=-2;$d<=2;$d++){$x=$vertical?$fixed+$d:$i;$y=$vertical?$i:$fixed+$d;if($x>=0&&$x<$w&&$y>=0&&$y<$h&&ord($pixels[$y*$w+$x])<100){$hits++;break;}}}$ratio=$hits/max(1,$b-$a-5);return $ratio>=.85?1:($ratio<=.15?0:-1);};
  $parent=range(0,$nr*$nc-1);$root=static function(int $i)use(&$parent):int{while($parent[$i]!==$i)$i=$parent[$i];return $i;};
  for($r=0;$r<$nr;$r++)for($c=0;$c<=$nc;$c++){ $v=$line($xs[$c],$ys[$r],$ys[$r+1],true);if($v<0||(($c===0||$c===$nc)&&$v!==1))return $hold;if(!$v)$parent[$root($r*$nc+$c)]=$root($r*$nc+$c-1);}
  for($r=0;$r<=$nr;$r++)for($c=0;$c<$nc;$c++){ $v=$line($ys[$r],$xs[$c],$xs[$c+1],false);if($v<0||(($r===0||$r===$nr)&&$v!==1))return $hold;if(!$v)$parent[$root($r*$nc+$c)]=$root(($r-1)*$nc+$c);}
  $groups=[];foreach($parent as $i=>$p)$groups[$root($i)][]=$i;$rects=[];
  foreach($groups as $g){$rr=array_map(fn($i)=>intdiv($i,$nc),$g);$cc=array_map(fn($i)=>$i%$nc,$g);$r=min($rr);$re=max($rr);$c=min($cc);$ce=max($cc);if(count($g)!==($re-$r+1)*($ce-$c+1))return $hold;$rects[]=['row'=>$r+1,'row_end'=>$re+1,'column'=>$c+1,'column_end'=>$ce+1];}
  usort($rects,fn($a,$b)=>[$a['row'],$a['column']]<=>[$b['row'],$b['column']]);return ['state'=>'CLOSED_RECTANGULAR_GRID_CANDIDATE','width'=>$w,'height'=>$h,'x_edges'=>$xs,'y_edges'=>$ys,'cell_rectangles'=>$rects,'coverage'=>'OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD'];
 }
}
