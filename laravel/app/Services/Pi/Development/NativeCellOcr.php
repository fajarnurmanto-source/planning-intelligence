<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class NativeCellOcr {
 public static function crop(string $pixels,int $w,int $h,array $box):string {
  [$x,$y,$r,$b]=$box;
  if($w<1||$h<1||$w*$h>12000000||strlen($pixels)!==$w*$h||$x<0||$y<0||$r>$w||$b>$h||$r<=$x||$b<=$y)throw new \RuntimeException('CROP_SCOPE_HOLD');
  $out='';for($i=$y;$i<$b;$i++)$out.=substr($pixels,$i*$w+$x,$r-$x);
  return "P5\n".($r-$x).' '.($b-$y)."\n255\n".$out;
 }
 public static function observe(string $pixels,int $w,int $h,array $grid,callable $ocr):array {
  if(($grid['state']??null)!=='CLOSED_RECTANGULAR_GRID_CANDIDATE'||($grid['width']??null)!==$w||($grid['height']??null)!==$h)throw new \RuntimeException('GRID_SCOPE_HOLD');
  $cells=[];foreach($grid['cell_rectangles'] as $c){
   $box=[$grid['x_edges'][$c['column']-1]+3,$grid['y_edges'][$c['row']-1]+3,$grid['x_edges'][$c['column_end']]-2,$grid['y_edges'][$c['row_end']]-2];
   $crop=self::crop($pixels,$w,$h,$box);$cells[]=$c+['crop_box'=>$box,'crop_sha256'=>hash('sha256',$crop),'ocr_text'=>$ocr($crop)];
  }return ['state'=>'CELL_OCR_CANDIDATE','pixel_sha256'=>hash('sha256',$pixels),'cells'=>$cells,'numeric_admission'=>false];
 }
}
