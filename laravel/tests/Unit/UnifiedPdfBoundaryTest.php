<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\UnifiedPdfJob;
use PHPUnit\Framework\TestCase;

final class UnifiedPdfBoundaryTest extends TestCase
{
    private function page(int $n,int $columns,bool $continues,string $text='Data'):array
    {
        return ['page'=>$n,'engine'=>'mineru','blocks'=>[
            ['kind'=>'table','bbox'=>[0,0,100,100],'coordinate_space'=>'NORMALIZED_PAGE',
             'continues_prev'=>$continues,'cells'=>[['r'=>0,'c'=>0,'rs'=>1,'cs'=>$columns,'text'=>$text]]]
        ]];
    }

    public function test_distinct_next_table_does_not_emit_unnecessary_warning():void
    {
        $job=new UnifiedPdfJob;$notes=[];
        $next=$this->page(9,6,false);
        self::assertSame($next,$job->reconcileBoundary($this->page(8,15,true),$this->page(8,15,false),$next,$notes));
        self::assertSame([],$notes);
    }

    public function test_inbound_flag_is_relative_to_engine_request():void
    {
        $job=new UnifiedPdfJob;$notes=[];
        $next=$this->page(9,15,true);
        self::assertSame($next,$job->reconcileBoundary($this->page(8,15,true),$this->page(8,15,false),$next,$notes));
        self::assertSame([],$notes);
    }

    public function test_changed_literal_or_geometry_withholds_continuation():void
    {
        $job=new UnifiedPdfJob;$notes=[];
        $next=$this->page(9,15,true);
        $result=$job->reconcileBoundary($this->page(8,15,true,'1.000'),$this->page(8,15,false,'10.000'),$next,$notes);
        self::assertFalse($result['blocks'][0]['continues_prev']);
        self::assertSame(['BATCH_BOUNDARY_CONTINUITY_NOT_CONFIRMED'],$notes);
        $notes=[];$overlap=$this->page(8,15,false);
        $overlap['blocks'][0]['bbox']=[1,0,100,100];
        $result=$job->reconcileBoundary($this->page(8,15,true),$overlap,$next,$notes);
        self::assertFalse($result['blocks'][0]['continues_prev']);
        self::assertSame(['BATCH_BOUNDARY_CONTINUITY_NOT_CONFIRMED'],$notes);
    }
}
