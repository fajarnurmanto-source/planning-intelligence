<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Pi\Development\NativeGridCandidateContract;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NativeGridCandidateContractTest extends TestCase
{
    private function table():array
    {
        return [
            'locator'=>'pdf#page=112/native-grid=1',
            'structure_state'=>'NATIVE_GEOMETRY_CANDIDATE_REVIEW_REQUIRED',
            'rows'=>2,'columns'=>2,'bbox'=>[0,0,20,20],
            'native_words_total'=>4,'assigned_words'=>2,
            'outside_word_indices'=>[2],
            'warnings'=>[
                ['word_index'=>1,'reason'=>'WORD_BBOX_CROSSES_CELL'],
                ['word_index'=>3,'reason'=>'AMBIGUOUS_WORD_CELL','matches'=>2],
            ],
            'cells'=>[
                ['r'=>0,'c'=>0,'rs'=>1,'cs'=>2,'bbox'=>[0,0,20,10],'words'=>[
                    ['source_word_index'=>0,'text'=>'Header','bbox'=>[1,1,9,4],'block'=>0,'line'=>0,'word'=>0,'fully_contained'=>true],
                ]],
                ['r'=>1,'c'=>0,'rs'=>1,'cs'=>1,'bbox'=>[0,10,10,20],'words'=>[
                    ['source_word_index'=>1,'text'=>'Formula','bbox'=>[7,12,11,16],'block'=>1,'line'=>0,'word'=>0,'fully_contained'=>false],
                ]],
                ['r'=>1,'c'=>1,'rs'=>1,'cs'=>1,'bbox'=>[10,10,20,20],'words'=>[]],
            ],
        ];
    }

    public function test_valid_candidate_reports_geometry_only():void
    {
        $r=NativeGridCandidateContract::validate($this->table(),112,1);
        self::assertSame(4,$r['covered_positions']);
        self::assertSame(0,$r['uncovered_positions']);
        self::assertSame(1,$r['boundary_crossing_words']);
        self::assertSame(1,$r['ambiguous_words']);
        self::assertSame(1,$r['outside_words']);
        self::assertSame('GEOMETRY_CONTRACT_VERIFIED_NOT_SEMANTIC_ADMISSION',$r['state']);
    }

    public function test_overlap_is_rejected():void
    {
        $t=$this->table();$t['cells'][]=$t['cells'][2];
        $this->expectExceptionMessage('PI_NATIVE_GRID_OUTPUT_HOLD');
        NativeGridCandidateContract::validate($t,112,1);
    }

    public function test_inconsistent_column_edge_is_rejected():void
    {
        $t=$this->table();$t['cells'][2]['bbox'][0]=11;
        $this->expectExceptionMessage('PI_NATIVE_GRID_OUTPUT_HOLD');
        NativeGridCandidateContract::validate($t,112,1);
    }

    public function test_unreported_crossing_is_rejected():void
    {
        $t=$this->table();array_shift($t['warnings']);
        $this->expectExceptionMessage('PI_NATIVE_GRID_OUTPUT_HOLD');
        NativeGridCandidateContract::validate($t,112,1);
    }

    public function test_word_partition_cannot_drop_unassigned_word():void
    {
        $t=$this->table();$t['outside_word_indices']=[];
        $this->expectExceptionMessage('PI_NATIVE_GRID_OUTPUT_HOLD');
        NativeGridCandidateContract::validate($t,112,1);
    }

    public function test_word_containment_flag_is_independently_checked():void
    {
        $t=$this->table();$t['cells'][1]['words'][0]['fully_contained']=true;
        $this->expectExceptionMessage('PI_NATIVE_GRID_OUTPUT_HOLD');
        NativeGridCandidateContract::validate($t,112,1);
    }

    public function test_partial_geometry_keeps_uncovered_positions_visible():void
    {
        $t=$this->table();array_pop($t['cells']);
        $r=NativeGridCandidateContract::validate($t,112,1);
        self::assertSame(3,$r['covered_positions']);
        self::assertSame(1,$r['uncovered_positions']);
    }

    public function test_borderless_contract_binds_selected_clip_and_never_asserts_rule_absence():void
    {
        $d=['schema'=>'PI_NATIVE_BORDERLESS_GRID_CANDIDATE_V1','selected_clip'=>[0,0,20,20],
            'strategy'=>'TEXT_ALIGNMENT_ONLY','rule_absence'=>'NOT_ESTABLISHED','semantic_binding'=>'NOT_ESTABLISHED',
            'tables'=>[$this->table()]];
        NativeGridCandidateContract::validateBorderless($d,[0.0,0.0,20.0,20.0]);
        self::assertSame(4,NativeGridCandidateContract::validate($d['tables'][0],112,1)['covered_positions']);
        foreach(['outside','drift','promotion','trace'] as $negative){
            $bad=$d;
            if($negative==='outside')$bad['tables'][0]['bbox']=[0,0,21,20];
            if($negative==='drift')$bad['selected_clip']=[0,0,21,20];
            if($negative==='promotion')$bad['rule_absence']='VERIFIED';
            if($negative==='trace')$bad['trace_supplement']=[];
            try{NativeGridCandidateContract::validateBorderless($bad,[0,0,20,20]);self::fail('Invalid mode accepted');}
            catch(RuntimeException $e){self::assertSame('PI_NATIVE_GRID_OUTPUT_HOLD',$e->getMessage());}
        }
    }

    public function test_gutter_strategy_is_explicit_and_cannot_substitute_default_mode():void
    {
        $d=['schema'=>'PI_NATIVE_BORDERLESS_GRID_CANDIDATE_V1','selected_clip'=>[0,0,20,20],
            'strategy'=>'WHITESPACE_GUTTERS_ONLY','rule_absence'=>'NOT_ESTABLISHED','semantic_binding'=>'NOT_ESTABLISHED',
            'tables'=>[$this->table()]];
        NativeGridCandidateContract::validateBorderless($d,[0,0,20,20],'WHITESPACE_GUTTERS_ONLY');
        self::assertSame(4,NativeGridCandidateContract::validate($d['tables'][0],112,1)['covered_positions']);
        foreach(['TEXT_ALIGNMENT_ONLY','UNKNOWN_MODE'] as $mode){
            try{NativeGridCandidateContract::validateBorderless($d,[0,0,20,20],$mode);self::fail('Unexpected strategy accepted');}
            catch(RuntimeException $e){self::assertSame('PI_NATIVE_GRID_OUTPUT_HOLD',$e->getMessage());}
        }
    }

    public function test_split_number_candidate_is_bound_to_two_contained_vertical_words():void
    {
        $t=['locator'=>'pdf#page=112/native-grid=1','structure_state'=>'NATIVE_GEOMETRY_CANDIDATE_REVIEW_REQUIRED',
            'rows'=>1,'columns'=>1,'bbox'=>[0,0,40,30],'native_words_total'=>2,'assigned_words'=>2,
            'outside_word_indices'=>[],'warnings'=>[],'cells'=>[
                ['r'=>0,'c'=>0,'rs'=>1,'cs'=>1,'bbox'=>[0,0,40,30],'words'=>[
                    ['source_word_index'=>0,'text'=>'1.234,','bbox'=>[2,2,24,8],'block'=>0,'line'=>0,'word'=>0,'fully_contained'=>true],
                    ['source_word_index'=>1,'text'=>'56','bbox'=>[2,10,12,16],'block'=>0,'line'=>1,'word'=>0,'fully_contained'=>true],
                ]]
            ]];
        $r=NativeGridCandidateContract::reviewSplitCells($t,112,1);
        self::assertCount(1,$r['candidates']);
        $c=$r['candidates'][0];
        self::assertSame("1.234,\n56",$c['raw_literal']);
        self::assertSame('1.234,56',$c['joined_literal_candidate']);
        self::assertSame([0,1],$c['source_word_indices']);
        self::assertSame('NOT_ASSESSED',$r['independent_parser_match']);
        self::assertSame('NOT_ESTABLISHED',$c['row_binding']);
        self::assertSame(0,$c['numeric_admission']);
        self::assertSame('DENIED',$c['production_admission']);
        foreach(['same-line','other-block','disjoint','bad-suffix','crossing','merged'] as $mutation){
            $bad=$t;$w=&$bad['cells'][0]['words'][1];
            if($mutation==='same-line')$w['line']=0;
            if($mutation==='other-block')$w['block']=1;
            if($mutation==='disjoint')$w['bbox']=[26,10,36,16];
            if($mutation==='bad-suffix')$w['text']='5';
            if($mutation==='crossing'){$w['bbox']=[-1,10,12,16];$w['fully_contained']=false;$bad['warnings']=[['word_index'=>1,'reason'=>'WORD_BBOX_CROSSES_CELL']];}
            if($mutation==='merged'){$bad['columns']=2;$bad['cells'][0]['cs']=2;
                // A second row supplies the internal column edge.
                $bad['rows']=2;$bad['bbox']=[0,0,40,40];
                $bad['cells'][]=['r'=>1,'c'=>0,'rs'=>1,'cs'=>1,'bbox'=>[0,30,20,40],'words'=>[]];
                $bad['cells'][]=['r'=>1,'c'=>1,'rs'=>1,'cs'=>1,'bbox'=>[20,30,40,40],'words'=>[]];}
            unset($w);
            self::assertSame([],NativeGridCandidateContract::reviewSplitCells($bad,112,1)['candidates'],$mutation);
        }
    }

    public function test_filled_rule_mode_requires_explicit_nonpromoting_observation():void
    {
        $d=['tables'=>[$this->table()],'filled_rule_supplement'=>[
            'strategy'=>'THIN_FILLED_VECTOR_LINES_STRICT','segment_count'=>12,
            'independent_parser_match'=>'NOT_ASSESSED','replacement_authorized'=>false]];
        NativeGridCandidateContract::validateFilledRuleMode($d,true);
        self::assertSame(4,NativeGridCandidateContract::validate($d['tables'][0],112,1)['covered_positions']);
        foreach(['unsolicited','missing','trace','clip','promotion','zero-segments','limit'] as $case){
            $bad=$d;$requested=true;
            if($case==='unsolicited')$requested=false;
            if($case==='missing')unset($bad['filled_rule_supplement']);
            if($case==='trace')$bad['trace_supplement']=[];
            if($case==='clip')$bad['selected_clip']=[0,0,20,20];
            if($case==='promotion')$bad['filled_rule_supplement']['independent_parser_match']='VERIFIED';
            if($case==='zero-segments')$bad['filled_rule_supplement']['segment_count']=0;
            if($case==='limit')$bad['filled_rule_supplement']['segment_count']=10001;
            try{NativeGridCandidateContract::validateFilledRuleMode($bad,$requested);self::fail('Unexpected mode accepted: '.$case);}
            catch(RuntimeException $e){self::assertSame('PI_NATIVE_GRID_OUTPUT_HOLD',$e->getMessage());}
        }
    }

    public function test_shifted_physical_role_slots_keep_literal_position_without_semantic_admission():void
    {
        $t=['locator'=>'pdf#page=112/native-grid=1','structure_state'=>'NATIVE_GEOMETRY_CANDIDATE_REVIEW_REQUIRED',
            'rows'=>2,'columns'=>2,'bbox'=>[0,0,80,40],'native_words_total'=>4,'assigned_words'=>4,
            'outside_word_indices'=>[],'warnings'=>[],'cells'=>[]];
        foreach([['Target',[3,2,21,8]],['Realisasi',[43,2,67,8]],['27',[29,22,37,28]],['42',[69,22,77,28]]] as $i=>[$text,$bbox]){
            $row=intdiv($i,2);$col=$i%2;
            $t['cells'][]=['r'=>$row,'c'=>$col,'rs'=>1,'cs'=>1,'bbox'=>[$col*40,$row*20,($col+1)*40,($row+1)*20],
                'words'=>[['source_word_index'=>$i,'text'=>$text,'bbox'=>$bbox,'block'=>$row,'line'=>0,'word'=>$col,'fully_contained'=>true]]];
        }
        $r=NativeGridCandidateContract::reviewShiftedRoleSlots($t,112,1);
        self::assertCount(2,$r['candidates']);
        self::assertSame(['TARGET','REALISASI'],array_column($r['candidates'],'role_literal'));
        self::assertSame(['27','42'],array_column($r['candidates'],'literal'));
        self::assertSame('NOT_ESTABLISHED',$r['header_binding']);
        self::assertSame(0,$r['numeric_admission']);
        foreach(['same_role','unknown_header','non_numeric','not_shifted'] as $case){
            $bad=$t;
            if($case==='same_role')$bad['cells'][1]['words'][0]['text']='Target';
            if($case==='unknown_header')$bad['cells'][1]['words'][0]['text']='Keterangan';
            if($case==='non_numeric')$bad['cells'][2]['words'][0]['text']='27 kelompok';
            if($case==='not_shifted')$bad['cells'][2]['words'][0]['bbox']=[8,22,16,28];
            $v=NativeGridCandidateContract::reviewShiftedRoleSlots($bad,112,1);
            self::assertCount(in_array($case,['same_role','unknown_header'],true)?0:1,$v['candidates']);
        }
    }

}
