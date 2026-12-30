<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Bind Batch 1A pixels to the existing visual evidence wire format. No numeric admission. */
final class NativeVisualRasterAdapter
{
    private const MAX_PIXELS = 12000000;

    private static function pixels(string $path, string $sha, ?callable $jpegDecoder=null): array
    {
        if (!is_file($path) || is_link($path) || filesize($path)>32*1024*1024)
            throw new RuntimeException('PI_NATIVE_RASTER_INPUT_HOLD');
        $raw=file_get_contents($path);
        if ($raw===false || !hash_equals($sha,strtoupper(hash('sha256',$raw))))
            throw new RuntimeException('PI_NATIVE_RASTER_PIN_HOLD');
        $size=@getimagesizefromstring($raw);
        if (!$size || !in_array($size[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true) ||
            $size[0]<1 || $size[1]<1 || $size[0]>8000 || $size[1]>8000 || $size[0]*$size[1]>self::MAX_PIXELS)
            throw new RuntimeException('PI_NATIVE_RASTER_DIMENSION_HOLD');
        if ($size[2]===IMAGETYPE_JPEG && $jpegDecoder!==null && ($size['bits']??null)===8 && in_array($size['channels']??null,[1,3],true)) {
            // Poppler is already the native PI PDF rasterizer. Decode the embedded JPEG
            // in an exact 1:1 pixel frame; no EXIF rotation, rescale, or source rewrite.
            $pgm=$jpegDecoder(self::jpegPdf($raw,$size[0],$size[1],$size['channels']));
            [$p,$w,$h]=NativeRasterImage::read($pgm);
            if ([$w,$h]!==[$size[0],$size[1]]) throw new RuntimeException('PI_NATIVE_JPEG_FRAME_HOLD');
            if (strtoupper(hash_file('sha256',$path))!==$sha) throw new RuntimeException('PI_NATIVE_RASTER_PIN_HOLD');
            return [$p,$w,$h,'POPPLER_JPEG_DCT_PGM'];
        }
        if (!extension_loaded('gd')) throw new RuntimeException('PI_NATIVE_RASTER_GD_UNAVAILABLE_HOLD');
        $im=@imagecreatefromstring($raw);
        if ($im===false) throw new RuntimeException('PI_NATIVE_RASTER_DECODE_HOLD');
        unset($raw);
        $w=imagesx($im);$h=imagesy($im);$p='';
        try {
            if ($w!==$size[0] || $h!==$size[1]) throw new RuntimeException('PI_NATIVE_RASTER_DIMENSION_HOLD');
            for ($y=0;$y<$h;$y++) for ($x=0;$x<$w;$x++) {
                $c=imagecolorat($im,$x,$y);
                if (imageistruecolor($im)) {
                    $a=($c>>24)&127;$r=($c>>16)&255;$g=($c>>8)&255;$b=$c&255;
                } else {
                    $v=imagecolorsforindex($im,$c);$a=$v['alpha'];$r=$v['red'];$g=$v['green'];$b=$v['blue'];
                }
                $gray=intdiv(299*$r+587*$g+114*$b+500,1000);
                $p.=chr(intdiv((127-$a)*$gray+$a*255+63,127));
            }
        } finally { unset($im); }
        if (strtoupper(hash_file('sha256',$path))!==$sha) throw new RuntimeException('PI_NATIVE_RASTER_PIN_HOLD');
        return [$p,$w,$h,'PHP_GD'];
    }

    /** Minimal inert PDF image wrapper; JPEG bytes are copied intact into a DCT stream. */
    private static function jpegPdf(string $raw,int $w,int $h,int $channels):string
    {
        $cs=$channels===1?'/DeviceGray':'/DeviceRGB';
        $stream="q\n$w 0 0 $h 0 0 cm\n/Im0 Do\nQ\n";
        $objects=[
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $w $h] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>",
            "<< /Type /XObject /Subtype /Image /Width $w /Height $h /BitsPerComponent 8 /ColorSpace $cs /Filter /DCTDecode /Interpolate false /Length ".strlen($raw)." >>\nstream\n".$raw."\nendstream",
            "<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream"
        ];
        $pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offsets=[];
        foreach($objects as $i=>$o){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$o."\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";
        foreach($offsets as $o)$pdf.=sprintf("%010d 00000 n \n",$o);
        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** Lossless grayscale PNG, same pixel dimensions and origin as input. */
    public static function png(string $pixels,int $w,int $h): string
    {
        if ($w<1 || $h<1 || $w*$h>self::MAX_PIXELS || strlen($pixels)!==$w*$h)
            throw new RuntimeException('PI_NATIVE_RASTER_DIMENSION_HOLD');
        $raw='';
        for ($y=0;$y<$h;$y++) $raw.="\0".substr($pixels,$y*$w,$w);
        $chunk=static fn(string $tag,string $data):string=>pack('N',strlen($data)).$tag.$data.hash('crc32b',$tag.$data,true);
        $z=gzcompress($raw,6);
        if ($z===false) throw new RuntimeException('PI_NATIVE_RASTER_ENCODE_HOLD');
        return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',$w,$h,8,0,0,0,0)).$chunk('IDAT',$z).$chunk('IEND','');
    }

    /** Only observed cell boundaries; never erase a missing merged-cell divider. */
    private static function clean(string $p,int $w,int $h,array $grid): string
    {
        $out=$p;$xs=$grid['x_edges'];$ys=$grid['y_edges'];
        $erase=static function(int $fixed,int $a,int $b,bool $vertical) use ($p,$w,$h,&$out):void {
            for ($d=-2;$d<=2;$d++) {
                $f=$fixed+$d;
                if ($f<0 || $f>=($vertical?$w:$h)) continue;
                $hits=0;
                for ($i=$a;$i<=$b;$i++) if (ord($p[$vertical?$i*$w+$f:$f*$w+$i])<160) $hits++;
                if ($hits<.85*($b-$a+1)) continue;
                for ($i=$a;$i<=$b;$i++) $out[$vertical?$i*$w+$f:$f*$w+$i]="\xff";
            }
        };
        foreach ($grid['cell_rectangles'] as $c) {
            $l=$xs[$c['column']-1];$r=$xs[$c['column_end']];
            $t=$ys[$c['row']-1];$b=$ys[$c['row_end']];
            $erase($l,$t,$b,true);$erase($r,$t,$b,true);
            $erase($t,$l,$r,false);$erase($b,$l,$r,false);
        }
        return $out;
    }

    public static function grid(string $path,string $sha,string $cleaned,?callable $jpegDecoder=null): array
    {
        [$p,$w,$h,$decoder]=self::pixels($path,$sha,$jpegDecoder);
        $g=NativeRasterGrid::detect($p,$w,$h);
        if (($g['state']??null)!=='CLOSED_RECTANGULAR_GRID_CANDIDATE') return $g;
        $pixels=self::clean($p,$w,$h,$g);
        if(in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),['jpg','jpeg'],true)){
            // Suppress near-white/near-black JPEG ringing while preserving midtone glyphs.
            $lut='';for($i=0;$i<256;$i++)$lut.=chr($i<=12?0:($i>=243?255:$i));
            $pixels=strtr($pixels,implode('',array_map('chr',range(0,255))),$lut);
        }
        $png=self::png($pixels,$w,$h);
        if (file_exists($cleaned) || is_link($cleaned) || file_put_contents($cleaned,$png,LOCK_EX)!==strlen($png))
            throw new RuntimeException('PI_NATIVE_RASTER_WRITE_HOLD');
        return $g+['raster_sha256'=>$sha,'ocr_input_raster_sha256'=>strtoupper(hash('sha256',$png)),
            'raster_decoder'=>$decoder,'decoded_pixel_sha256'=>strtoupper(hash('sha256',$p))];
    }

    /** Crop/margin/scale/padding exactly match VisualDocumentEvidence::cellOcrView(). */
    public static function cells(string $path,string $sha,array $grid,string $profile,string $work,callable $ocr,?callable $jpegDecoder=null): array
    {
        if (!in_array($profile,['GRID_CLEANED_DEFAULT','ORIGINAL_GRAYSCALE'],true) ||
            ($grid['state']??null)!=='CLOSED_RECTANGULAR_GRID_CANDIDATE' ||
            ($grid[$profile==='ORIGINAL_GRAYSCALE'?'raster_sha256':'ocr_input_raster_sha256']??null)!==$sha)
            throw new RuntimeException('PI_NATIVE_CELL_SCOPE_HOLD');
        [$p,$w,$h,$decoder]=self::pixels($path,$sha,$jpegDecoder);
        if ([$w,$h]!==[$grid['width'],$grid['height']]) throw new RuntimeException('PI_NATIVE_CELL_DIMENSION_HOLD');
        if($profile==='ORIGINAL_GRAYSCALE' && isset($grid['decoded_pixel_sha256']) &&
            ($grid['decoded_pixel_sha256']!==strtoupper(hash('sha256',$p)) || ($grid['raster_decoder']??null)!==$decoder))
            throw new RuntimeException('PI_NATIVE_CELL_PIXEL_PIN_HOLD');
        $deadline=microtime(true)+110;$bytes=0;$cells=[];
        foreach ($grid['cell_rectangles'] as $c) {
            $box=[$grid['x_edges'][$c['column']-1],$grid['y_edges'][$c['row']-1],$grid['x_edges'][$c['column_end']],$grid['y_edges'][$c['row_end']]];
            [$x,$y,$r,$b]=$box;
            $m=min($profile==='ORIGINAL_GRAYSCALE'?4:8,intdiv($r-$x,8),intdiv($b-$y,8));
            [$crop,$cw,$ch]=NativeRasterImage::read(NativeCellOcr::crop($p,$w,$h,[$x+$m,$y+$m,$r-$m,$b-$m]));
            $scale=($ch<100 && ($cw*2+24)*($ch*2+24)<=self::MAX_PIXELS)?2:1;
            $width=$cw*$scale+24;$height=$ch*$scale+24;
            if ($width*$height>self::MAX_PIXELS || $width>8000 || $height>8000)
                throw new RuntimeException('PI_NATIVE_CELL_DIMENSION_HOLD');
            $border=str_repeat("\xff",12);$white=str_repeat("\xff",$width);
            $buf=str_repeat($white,12);
            for ($i=0;$i<$ch;$i++) {
                $row=substr($crop,$i*$cw,$cw);
                if ($scale===2) { $expanded='';for ($j=0;$j<$cw;$j++) $expanded.=$row[$j].$row[$j];$row=$expanded; }
                $buf.=str_repeat($border.$row.$border,$scale);
            }
            $buf.=str_repeat($white,12);
            $png=self::png($buf,$width,$height);
            $psm='6';
            $z=$c+['box'=>$box,'crop_sha256'=>strtoupper(hash('sha256',$png)),'crop_width'=>$width,'crop_height'=>$height,
                'origin'=>[$x+$m,$y+$m],'scale'=>$scale,'padding'=>12,'psm'=>$psm,'state'=>'BUDGET_HOLD'];
            $remaining=(int)floor($deadline-microtime(true));
            if ($remaining>0 && $bytes<3*1024*1024) {
                $f=$work.DIRECTORY_SEPARATOR.'cell-'.bin2hex(random_bytes(8)).'.png';
                try {
                    if (file_put_contents($f,$png,LOCK_EX)!==strlen($png)) throw new RuntimeException('PI_NATIVE_CELL_WRITE_HOLD');
                    $tsv=$ocr($f,$psm,min(15,$remaining),min(262144,3*1024*1024-$bytes));
                    if (strtoupper(hash_file('sha256',$f))!==$z['crop_sha256']) throw new RuntimeException('PI_NATIVE_CELL_PIN_HOLD');
                    $bytes+=strlen($tsv);$z['tsv']=$tsv;$z['state']='TSV_CANDIDATE';
                } catch (RuntimeException $e) {
                    if ($e->getMessage()==='PI_NATIVE_CELL_PIN_HOLD') throw $e;
                    $z['state']='OCR_EXECUTION_HOLD';
                } finally { if (is_file($f)) unlink($f); }
            }
            $cells[]=$z;
            unset($buf,$png,$crop);
        }
        if (strtoupper(hash_file('sha256',$path))!==$sha) throw new RuntimeException('PI_NATIVE_CELL_PIN_HOLD');
        return ['schema'=>'PI_CELL_OCR_VIEW_V1','profile'=>$profile,'input_sha256'=>$sha,'cells'=>$cells];
    }
}
