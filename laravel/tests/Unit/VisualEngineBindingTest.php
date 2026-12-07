<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\VisualDocumentEvidence;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VisualEngineBindingTest extends TestCase
{
    private function resolve(VisualDocumentEvidence $reader,string $engine):?string
    {
        return (new \ReflectionMethod($reader,'executable'))->invoke($reader,$engine);
    }

    public function test_absolute_binding_precedes_conflicting_path_and_environment():void
    {
        $old=getenv('PI_VISUAL_PYTHON');
        try{
            putenv('PI_VISUAL_PYTHON=nonexistent-relative-alias');
            self::assertSame(realpath(PHP_BINARY),$this->resolve(new VisualDocumentEvidence(['python'=>PHP_BINARY]),'python'));
        }finally{$old===false?putenv('PI_VISUAL_PYTHON'):putenv('PI_VISUAL_PYTHON='.$old);}
    }

    public function test_invalid_explicit_binding_never_falls_back_to_available_path():void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PI_VISUAL_ENGINE_BINDING_HOLD:python');
        $this->resolve(new VisualDocumentEvidence(['python'=>'python']),'python');
    }

    public function test_missing_absolute_binding_is_held():void
    {
        $this->expectException(RuntimeException::class);
        $this->resolve(new VisualDocumentEvidence(['tesseract'=>__DIR__.'/missing-tesseract.exe']),'tesseract');
    }

    public function test_native_frame_requires_exact_page_count_rotation_and_media_crop_origin():void
    {
        $raw="Pages: 124\nPage 101 rot: 0\nPage 101 MediaBox: 0.00 0.00 935.52 609.60\nPage 101 CropBox: 0.00 0.00 935.52 609.60\n";
        self::assertTrue(VisualDocumentEvidence::nativeFrameMatches($raw,101,124,935.52,609.6));
        foreach([str_replace('rot: 0','rot: 90',$raw),str_replace('Pages: 124','Pages: 123',$raw),
            str_replace('CropBox: 0.00','CropBox: 1.00',$raw),str_replace('609.60','609.70',$raw),
            $raw."Page 101 rot: 0\n"] as $bad)
            self::assertFalse(VisualDocumentEvidence::nativeFrameMatches($bad,101,124,935.52,609.6));
    }

    public function test_environment_absolute_binding_is_supported_without_constructor_change():void
    {
        $old=getenv('PI_VISUAL_PDFTOPPM');
        try{
            putenv('PI_VISUAL_PDFTOPPM='.PHP_BINARY);
            self::assertSame(realpath(PHP_BINARY),$this->resolve(new VisualDocumentEvidence,'pdftoppm'));
        }finally{$old===false?putenv('PI_VISUAL_PDFTOPPM'):putenv('PI_VISUAL_PDFTOPPM='.$old);}
    }
}
