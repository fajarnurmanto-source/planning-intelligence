<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
final class NativeRasterImage {
 public static function read(string $data):array {
 if(!preg_match('/\AP5\s+(\d+)\s+(\d+)\s+255(?:\r\n|\s)/D',$data,$m))throw new \RuntimeException('PGM_FORMAT_HOLD');
 $w=(int)$m[1];$h=(int)$m[2];$p=substr($data,strlen($m[0]));
 if($w<1||$h<1||$w>12000000/$h||strlen($p)!==$w*$h)throw new \RuntimeException('PGM_SIZE_HOLD');return [$p,$w,$h];
 }
 public static function clean(string $p,int $w,int $h):string {
 // Remove only long continuous rules near crop edges, not interior glyphs.
 $out=$p;for($y=0;$y<$h;$y++)if($y<5||$y>=$h-5){$s=substr($p,$y*$w,$w);if(strlen(str_replace("\xff",'', $s))>=.95*$w && substr_count($s,"\x00")>=.85*$w)$out=substr_replace($out,str_repeat("\xff",$w),$y*$w,$w);}
 for($x=0;$x<$w;$x++)if($x<5||$x>=$w-5){$n=0;for($y=0;$y<$h;$y++)if(ord($p[$y*$w+$x])<100)$n++;if($n>=.95*$h)for($y=0;$y<$h;$y++)$out[$y*$w+$x]="\xff";}return $out;
 }
}
