<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\NativeRasterPlanningEvidence;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NativeRasterPlanningEvidenceTest extends TestCase
{
    private function fixture():array
    {
        $sha=str_repeat('A',64);$raster=str_repeat('B',64);
        $rects=[];$words=[];$lines=[];
        $add=function(int $r,int $re,int $c,int $ce,string $text='')use(&$rects,&$words,&$lines,$sha){
            $rects[]=['row'=>$r,'row_end'=>$re,'column'=>$c,'column_end'=>$ce];
            if($text==='')return;
            $loc='pdf#page=1/word='.(count($words)+1);$id=strtoupper(hash('sha256',$sha."\0".$loc));
            $words[]=['locator'=>$loc,'evidence_id'=>$id,'text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),
                'box'=>[($c-1)*100+10,($r-1)*50+10,($ce)*100-10,$r*50-10]];
            $lines[]=['line'=>count($lines)+1,'word_ids'=>[$id]];
        };
        $add(1,3,1,1,'PROGRAM KEGIATAN SUBKEGIATAN');
        $add(1,3,2,2,'INDIKATOR OUTCOME / OUTPUT');
        $add(1,1,3,4,'TARGET DAN PAGU INDIKATIF TAHUN');
        $add(1,3,5,5,'KETERANGAN');
        $add(2,2,3,4,'2027');$add(3,3,3,3,'TARGE T');$add(3,3,4,4,'PAGU');
        for($c=1;$c<=5;$c++)$add(4,4,$c,$c,'(0'.$c.')');
        $add(5,5,1,1,'2.11.11.2.01.0004 - QA');$add(5,5,2,2);$add(5,5,3,3);$add(5,5,4,4,'1000');$add(5,5,5,5);
        $add(6,6,1,1,'Output QA');$add(6,6,2,2,'Jumlah peserta (Kelompok)');$add(6,6,3,3,'45');$add(6,6,4,4,'1000');$add(6,6,5,5);
        $native=['schema'=>'PI_PDF_COORDINATE_V1','state'=>'CANDIDATE_ONLY','source_sha256'=>$sha,'word_count'=>count($words),'numeric_admission'=>0,'production_admission'=>'DENIED',
            'pages'=>[['page'=>1,'state'=>'GEOMETRY_CANDIDATE','width'=>520.0,'height'=>320.0,'words'=>$words,'lines'=>$lines]]];
        $grid=['state'=>'CLOSED_RECTANGULAR_GRID_CANDIDATE','raster_sha256'=>$raster,'width'=>520,'height'=>320,
            'x_edges'=>[0,100,200,300,400,500],'y_edges'=>[0,50,100,150,200,250,300],'cell_rectangles'=>$rects];
        $frame=['source_sha256'=>$sha,'raster_sha256'=>$raster,'page'=>1,'rotation'=>0,'origin'=>[0,0],'media_crop_equal'=>true,'size'=>[520,320],'native_size'=>[520.0,320.0]];
        return [$native,$grid,$frame];
    }
    public function test_dynamic_partition_and_explicit_header_bind_only_native_literals():void
    {
        $r=(new NativeRasterPlanningEvidence)->reconstruct(...$this->fixture());
        self::assertSame(5,$r['columns']);self::assertSame($r['word_count'],$r['mapped_words']+$r['held_words']);
        self::assertCount(1,$r['semantic']['relations']);
        $v=$r['semantic']['relations'][0];
        self::assertSame(['2.11.11.2.01.0004',2027,'TARGET','Kelompok','45'],[$v['code'],$v['year'],$v['role'],$v['unit_raw'],$v['raw']]);
        self::assertNull($v['numeric_value']);self::assertSame('DENIED',$r['production_admission']);
        self::assertNotEmpty($v['header_word_ids']);
    }
    public function test_boundary_word_does_not_become_a_target():void
    {
        [$n,$g,$f]=$this->fixture();
        foreach($n['pages'][0]['words'] as &$w)if($w['text']==='45')$w['box']=[195,260,245,280];unset($w);
        $r=(new NativeRasterPlanningEvidence)->reconstruct($n,$g,$f);
        self::assertCount(0,$r['semantic']['relations']);self::assertSame(1,$r['held_words']);
        self::assertSame($r['word_count'],$r['mapped_words']+$r['held_words']);
    }
    public function test_unique_subpixel_edge_preserves_original_word_and_provenance():void
    {
        [$n,$g,$f]=$this->fixture();
        foreach($n['pages'][0]['words'] as &$w)if($w['text']==='45')$w['box']=[210,260,290,300.5];unset($w);
        $r=(new NativeRasterPlanningEvidence)->reconstruct($n,$g,$f);
        self::assertCount(1,$r['semantic']['relations']);
        self::assertCount(1,$r['edge_recoveries']);
        self::assertSame([210,260,290,300.5],$r['edge_recoveries'][0]['native_box']);
        self::assertSame(0.5,$r['edge_recoveries'][0]['edge_overshoot_pixels']);
        self::assertSame($r['word_count'],$r['mapped_words']+$r['held_words']);
    }
    public function test_edge_exceeding_single_pixel_is_held():void
    {
        [$n,$g,$f]=$this->fixture();
        foreach($n['pages'][0]['words'] as &$w)if($w['text']==='45')$w['box']=[210,260,290,301.01];unset($w);
        $r=(new NativeRasterPlanningEvidence)->reconstruct($n,$g,$f);
        self::assertCount(0,$r['semantic']['relations']);
        self::assertSame(1,$r['held_words']);
        self::assertCount(0,$r['edge_recoveries']);
    }
    private function splitFixture():array
    {
        [$n,$g,$f]=$this->fixture();
        $page=static function(array $n,array $g,array $f,int $number,int $keep):array{
            $p=$n['pages'][0];$words=[];$lines=[];
            foreach($p['words'] as $w){
                $row=(int)floor($w['box'][1]/50)+1;
                if($row>4&&$row!==$keep)continue;
                if($row===6){$w['box'][1]-=50;$w['box'][3]-=50;}
                $loc='pdf#page='.$number.'/word='.(count($words)+1);
                $w['locator']=$loc;$w['evidence_id']=strtoupper(hash('sha256',$n['source_sha256']."\0".$loc));
                $words[]=$w;$lines[]=['line'=>count($lines)+1,'word_ids'=>[$w['evidence_id']]];
            }
            $rects=[];foreach($g['cell_rectangles'] as $z){
                if($z['row']>4&&$z['row']!==$keep)continue;
                if($z['row']===6){$z['row']=5;$z['row_end']=5;}
                $rects[]=$z;
            }
            $g['cell_rectangles']=$rects;$g['y_edges']=array_slice($g['y_edges'],0,6);
            $p['page']=$number;$p['words']=$words;$p['lines']=$lines;
            $n['pages']=[$p];$n['word_count']=count($words);$n['document_physical_pages']=2;
            $f['page']=$number;
            return [$n,$g,$f];
        };
        return [$page($n,$g,$f,1,5),$page($n,$g,$f,2,6)];
    }
    public function test_variable_width_cross_page_supplement_preserves_both_baselines():void
    {
        [$a,$b]=$this->splitFixture();$engine=new NativeRasterPlanningEvidence;
        $before=[$engine->reconstruct(...$a),$engine->reconstruct(...$b)];
        $v=$engine->crossPageTargets(...[...$a,...$b]);
        self::assertSame('SCOPED_CROSS_PAGE_TARGET_CANDIDATES_ONLY',$v['state']);
        self::assertCount(1,$v['relations']);$x=$v['relations'][0];
        self::assertSame(['2.11.11.2.01.0004',2027,'Kelompok','45',1,2],
            [$x['code'],$x['year'],$x['unit_raw'],$x['raw'],$x['anchor_page'],$x['value_page']]);
        self::assertFalse($v['baseline_mutation']);self::assertNull($x['numeric_value']);
        self::assertSame($before,[$engine->reconstruct(...$a),$engine->reconstruct(...$b)]);
    }
    public function test_cross_page_header_drift_and_nonadjacent_pages_hold():void
    {
        [$a,$b]=$this->splitFixture();$engine=new NativeRasterPlanningEvidence;
        foreach($b[0]['pages'][0]['words'] as &$w)if($w['text']==='2027'){
            $w['text']='2028';$w['text_sha256']=strtoupper(hash('sha256',$w['text']));
        }unset($w);
        self::assertSame('REPEATED_HEADER_DRIFT',$engine->crossPageTargets(...[...$a,...$b])['reason']);
        self::assertSame('SOURCE_OR_PAGE_SEQUENCE',$engine->crossPageTargets(...[...$a,...$a])['reason']);
    }
    public function test_bad_frame_is_rejected():void
    {
        [$n,$g,$f]=$this->fixture();$f['rotation']=90;
        $this->expectException(RuntimeException::class);$this->expectExceptionMessage('PI_NATIVE_RASTER_FRAME_HOLD');
        (new NativeRasterPlanningEvidence)->reconstruct($n,$g,$f);
    }
    public function test_new_mass_unit_profile_preserves_historical_replay():void
    {
        [$n,$g,$f]=$this->fixture();
        foreach($n['pages'][0]['words'] as &$w)if($w['text']==='Jumlah peserta (Kelompok)'){
            $w['text']='Jumlah sampah (Ton)';$w['text_sha256']=strtoupper(hash('sha256',$w['text']));
        }unset($w);
        $engine=new NativeRasterPlanningEvidence;$old=$engine->reconstruct($n,$g,$f);
        self::assertCount(0,$old['semantic']['relations']);
        $f['target_unit_profile']='LITERAL_TARGET_UNITS_V2';$new=$engine->reconstruct($n,$g,$f);
        self::assertSame('Ton',$new['semantic']['relations'][0]['unit_raw']);
        unset($f['target_unit_profile']);self::assertSame($old,$engine->reconstruct($n,$g,$f));
    }
    public function test_subframe_is_explicit_and_never_joins_the_next_page():void
    {
        [$a,$b]=$this->splitFixture();$engine=new NativeRasterPlanningEvidence;
        $before=$engine->reconstruct(...$a);
        $a[1]['coverage']='FULL_CONNECTED_COMPONENT';
        self::assertSame($before,$engine->reconstruct(...$a)); // Historical replay identity.
        $a[1]['coverage']='OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD';
        self::assertSame('UNQUALIFIED_REMAINDER',$engine->reconstruct(...$a)['outside_subframe']);
        self::assertSame('PARTIAL_PAGE_GRID_COVERAGE',$engine->crossPageTargets(...[...$a,...$b])['reason']);
    }
    public function test_duplicate_partition_is_rejected():void
    {
        [$n,$g,$f]=$this->fixture();$g['cell_rectangles'][]=$g['cell_rectangles'][0];
        $this->expectException(RuntimeException::class);$this->expectExceptionMessage('PI_NATIVE_RASTER_PARTITION_HOLD');
        (new NativeRasterPlanningEvidence)->reconstruct($n,$g,$f);
    }
}
