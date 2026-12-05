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

    public function test_environment_absolute_binding_is_supported_without_constructor_change():void
    {
        $old=getenv('PI_VISUAL_PDFTOPPM');
        try{
            putenv('PI_VISUAL_PDFTOPPM='.PHP_BINARY);
            self::assertSame(realpath(PHP_BINARY),$this->resolve(new VisualDocumentEvidence,'pdftoppm'));
        }finally{$old===false?putenv('PI_VISUAL_PDFTOPPM'):putenv('PI_VISUAL_PDFTOPPM='.$old);}
    }
}
