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

    public function test_explicit_header_mixed_alignment_recovers_each_complete_row_and_holds_partial_rows():void
    {
        $header='Indikator           Target (Rp)            Anggaran (Rp)';
        $left=strpos($header,'Target');$right=strpos($header,'Anggaran');
        $token=static fn(int $line,int $start,int $end)=>[
            'line'=>$line,'start'=>$start,'end'=>$end,'raw'=>'1','state'=>'COLUMN_HOLD'];
        $tokens=[
            $token(2,$left+10,$left+11),$token(2,$right+12,$right+13),
            $token(3,$left+5,$left+6),$token(3,$right+6,$right+7),
            $token(4,$left+10,$left+11),
            $token(5,$left+10,$left+11),$token(5,$left+5,$left+6),
        ];
        $row=['line'=>2,'header_signals'=>[['line'=>1,'text'=>$header,'truncated'=>false,
            'sha256'=>strtoupper(hash('sha256',$header))]]];
        $primary=['header_status'=>'HEADER_HOLD','tokens'=>$tokens,'token_counts'=>['COLUMN_HOLD'=>7]];
        $r=(new \App\Services\Pi\Development\PlanningColumnRecovery)->recover($row,$primary);
        self::assertSame('MIXED_ROW_ALIGNMENT',$r['attempt']['alignment_method']);
        self::assertSame(4,$r['attempt']['mapped_tokens']);
        self::assertSame(['TARGET','ANGGARAN','TARGET','ANGGARAN'],array_map(
            static fn($t)=>$t['column']['role'],array_slice($r['mapping']['tokens'],0,4)));
        self::assertSame(array_slice($tokens,4),array_slice($r['mapping']['tokens'],4));
        self::assertSame(array_column($tokens,'raw'),array_column($r['mapping']['tokens'],'raw'));
        self::assertSame(['COLUMN_POSITION_CANDIDATE'=>4,'COLUMN_HOLD'=>3],$r['mapping']['token_counts']);
    }


    public function test_same_width_explicit_year_role_transition_withholds_only_conflicting_continuation():void
    {
        $page=function(int $n,int $year,bool $flag,bool $swapped=false):array{
            $p=$this->page($n,3,$flag);$cells=[];
            foreach([['Indikator',(string)$year,(string)$year],['', $swapped?'Pagu':'Target',$swapped?'Target':'Pagu']] as $r=>$row)
                foreach($row as $c=>$v)$cells[]=['r'=>$r,'c'=>$c,'rs'=>1,'cs'=>1,'text'=>$v];
            $p['blocks'][0]['cells']=$cells;return $p;
        };
        $job=new UnifiedPdfJob;$prior=$page(8,2026,true);$overlap=$page(8,2026,false);
        $notes=[];$same=$page(9,2026,true);
        self::assertSame($same,$job->reconcileBoundary($prior,$overlap,$same,$notes));
        self::assertSame([],$notes);
        foreach([$page(9,2027,true),$page(9,2026,true,true)] as $next){
            $notes=[];$result=$job->reconcileBoundary($prior,$overlap,$next,$notes);
            self::assertFalse($result['blocks'][0]['continues_prev']);
            self::assertSame($next['blocks'][0]['cells'],$result['blocks'][0]['cells']);
            self::assertSame(['BATCH_BOUNDARY_EXPLICIT_HEADER_CONFLICT'],$notes);
        }
        $notes=[];$missing=$this->page(9,3,true);
        self::assertSame($missing,$job->reconcileBoundary($prior,$overlap,$missing,$notes));
        self::assertSame([],$notes);
    }

}
