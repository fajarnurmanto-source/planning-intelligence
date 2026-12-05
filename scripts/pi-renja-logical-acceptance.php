<?php
declare(strict_types=1);
// Read-only acceptance of a benchmark receipt. No fiscal admission.
if($argc!==2)exit(2);
$r=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
$fail=static function(string $reason):never{fwrite(STDERR,$reason.PHP_EOL);exit(1);};
if($r['schema']!=='PI_COORDINATE_BENCHMARK_V1'||$r['source_sha256']!=='481D43113D477786304C14E7482E67DFE56FF6C04B2C970E21542E1EDBC3D368'||$r['physical_pages']!==141||$r['mapped_words']+$r['held_words']!==$r['word_count']||$r['numeric_admission']!==0||$r['production_admission']!=='DENIED')$fail('PI_REAL_CORPUS_CONTRACT_HOLD');
$logical=array_values(array_filter($r['money_candidates'],static fn($m)=>($m['row_binding']??null)==='ADJACENT_EMPTY_CODE_CONTINUATION'));
$records=0;$words=0;
foreach($r['vector_diagnostics'] as $p){$records+=count($p['logical_records']??[]);$words+=$p['logical_recovered_words']??0;}
echo json_encode(['word_count'=>$r['word_count'],'mapped_words'=>$r['mapped_words'],'money_candidates'=>$r['candidate_money_cells'],'logical_records'=>$records,'logical_words'=>$words,'logical_money_candidates'=>count($logical)],JSON_THROW_ON_ERROR).PHP_EOL;
$holds=[];$budgetStates=[];$scope=[];
foreach($r['vector_diagnostics'] as $p){
    foreach($p['logical_holds']??[] as $h){
        $reason=$h['reason'];$holds[$reason]=($holds[$reason]??0)+1;
        echo 'PI_LOGICAL_HOLD='.json_encode(['page'=>$p['page']]+$h,JSON_THROW_ON_ERROR).PHP_EOL;
    }
    foreach($p['subactivity_budgets']??[] as $b){
        $state=$b['state'];$budgetStates[$state]=($budgetStates[$state]??0)+1;
        $key=$p['page'].':'.implode(',',$b['code_word_ids']).':'.$b['column'];
        if(isset($scope[$key]))$fail('PI_DUPLICATE_BUDGET_SCOPE_HOLD');
        $scope[$key]=true;
    }
}
echo 'PI_LOGICAL_SCOPE='.json_encode(['recovered'=>$records,'held'=>array_sum($holds),'hold_reasons'=>$holds,'budget_states'=>$budgetStates,'budget_slots'=>count($scope)],JSON_THROW_ON_ERROR).PHP_EOL;
if(count($scope)!==346||$records+array_sum($holds)!==173)$fail('PI_SUBACTIVITY_SCOPE_DENOMINATOR_HOLD');
if($records<80||count($logical)<160||$r['mapped_words']<8812||$r['candidate_money_cells']<316)$fail('PI_V2_BASELINE_COUNT_HOLD');
echo 'PI_FULL_SCOPE_RECOVERY='.($records===173&&count($logical)===346?'PASS':'PARTIAL').PHP_EOL;
foreach([9=>'22.392.675,00',16=>'0,00'] as $column=>$value){
    $found=array_values(array_filter($r['money_candidates'],static fn($m)=>$m['page']===54&&$m['code']==='1.06.01.2.01.0001'&&$m['column']===$column));
    echo json_encode(['page'=>54,'code'=>'1.06.01.2.01.0001','column'=>$column,'expected'=>$value,'found'=>$found],JSON_THROW_ON_ERROR).PHP_EOL;
    if(count($found)!==1||$found[0]['raw']!==$value||($found[0]['row_binding']??null)!=='ADJACENT_EMPTY_CODE_CONTINUATION')$fail('PI_REAL_LOGICAL_SAMPLE_HOLD');
}
if($r['word_count']===43571&&($r['mapped_words']<4837||$r['candidate_money_cells']<156))$fail('PI_REAL_BASELINE_COUNT_HOLD');
if($records<1||$words<1||count($logical)<2)$fail('PI_REAL_LOGICAL_RECOVERY_HOLD');
echo 'PI_REAL_LOGICAL_SAMPLE=PASS'.PHP_EOL;
echo 'PI_SEMANTIC_ACCURACY=NOT_ASSESSED'.PHP_EOL;

$recon=$r['cross_page_scope_reconciliation'];
if($recon['slot_count']!==346||$recon['baseline_position_slots']!==238
    ||$recon['slot_count']!==$recon['baseline_position_slots']+$recon['cross_page_position_slots']+$recon['remaining_slots']
    ||$recon['baseline_mutation']!==false)$fail('PI_CROSS_SCOPE_RECONCILIATION_HOLD');
echo 'PI_CROSS_SCOPE_RECONCILIATION='.json_encode(array_diff_key($recon,['slots'=>true,'holds'=>true]),JSON_THROW_ON_ERROR).PHP_EOL;
$reference=json_decode(file_get_contents(dirname(__DIR__).'/docs/acceptance/pi-renja-cross-page-visual-reference-v1.json'),true,512,JSON_THROW_ON_ERROR);
if($reference['source_sha256']!==$r['source_sha256'])$fail('PI_VISUAL_REFERENCE_PIN_HOLD');
$checked=0;
foreach($reference['samples'] as $sample){
    $found=array_values(array_filter($r['cross_page_supplement']['attempts'],static fn($a)=>$a['state']==='POSITION_CANDIDATE'
        &&$a['code_page']===$sample['code_page']&&$a['value_page']===$sample['value_page']&&$a['code']===$sample['code']));
    if(count($found)!==1)$fail('PI_VISUAL_REFERENCE_ANCHOR_HOLD:'.$sample['code']);
    $a=$found[0];
    foreach($sample['values'] as $col=>$raw){
        $cells=array_values(array_filter($a['cells'],static fn($c)=>$c['column']===(int)$col&&$c['column_end']===(int)$col));
        if(count($cells)!==1||$cells[0]['text']!==$raw)$fail('PI_VISUAL_REFERENCE_VALUE_HOLD:'.$sample['code'].':'.$col);
        $slots=array_values(array_filter($recon['slots'],static fn($s)=>$s['code_page']===$sample['code_page']
            &&$s['code_word_ids']===$a['code_word_ids']&&$s['column']===(int)$col));
        if(count($slots)!==1||$slots[0]['state']!=='CROSS_PAGE_POSITION_CANDIDATE'||$slots[0]['supplement']['raw']!==$raw)
            $fail('PI_VISUAL_REFERENCE_SCOPE_HOLD');
        $checked++;
    }
    foreach($reference['header_context'] as $col=>$expected){
        $ctx=array_values(array_filter($a['semantic_cells'],static fn($s)=>$s['column']===(int)$col));
        if(count($ctx)!==1||$ctx[0]['role_candidate']!==$expected['role']
            ||$ctx[0]['year_candidate']!==$expected['year']||$ctx[0]['unit_candidate']!==$expected['unit']
            ||$ctx[0]['state']!=='EXPLICIT_HEADER_CONTEXT_CANDIDATE'||$ctx[0]['numeric_value']!==null)
            $fail('PI_VISUAL_REFERENCE_SEMANTIC_HOLD:'.$sample['code'].':'.$col);
    }
    $target=array_values(array_filter($a['cells'],static fn($c)=>$c['column']===8&&$c['column_end']===8));
    if(count($target)!==1||$target[0]['text']!==$sample['target'])$fail('PI_VISUAL_REFERENCE_TARGET_HOLD');
    $ctx=array_values(array_filter($a['semantic_cells'],static fn($s)=>$s['column']===8));
    if(count($ctx)!==1||$ctx[0]['role_candidate']!=='TARGET'||$ctx[0]['year_candidate']!==2026
        ||$ctx[0]['unit_candidate']!=='LAPORAN'||$ctx[0]['state']!=='EXPLICIT_HEADER_CONTEXT_CANDIDATE')$fail('PI_VISUAL_REFERENCE_TARGET_SEMANTIC_HOLD');
    echo 'PI_VISUAL_REFERENCE_SAMPLE='.json_encode(['code'=>$sample['code'],'code_page'=>$sample['code_page'],
        'value_page'=>$sample['value_page'],'semantic_cells'=>$a['semantic_cells']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE).PHP_EOL;
}
echo 'PI_SELECTED_VISUAL_REFERENCE=PASS:'.$checked.' money positions, '.count($reference['samples']).' target cells'.PHP_EOL;

echo 'PI_SELECTED_VISUAL_SEMANTIC_REFERENCE=PASS:4 pagu contexts, 2 target contexts'.PHP_EOL;
foreach($recon['slots'] as $slot)if($slot['state']==='UNRESOLVED')
    echo 'PI_REMAINING_POSITION_SLOT='.json_encode($slot,JSON_THROW_ON_ERROR).PHP_EOL;

foreach($reference['placeholder_samples'] as $sample){
    $attempts=array_merge($r['cross_page_supplement']['attempts'],$r['same_page_placeholder_supplement']);
    $found=array_values(array_filter($attempts,static fn($a)=>$a['state']==='POSITION_CANDIDATE'&&$a['code_page']===$sample['code_page']
        &&$a['value_page']===$sample['value_page']&&$a['code']===$sample['code']));
    if(count($found)!==1)$fail('PI_PLACEHOLDER_VISUAL_ANCHOR_HOLD:'.$sample['code_page']);
    $a=$found[0];$cells=array_column($a['cells'],null,'column');
    if($a['indicator_state']!=='PLACEHOLDER_UNRESOLVED'||$cells[4]['text']!==$sample['indicator']||$cells[8]['text']!==$sample['target'])
        $fail('PI_PLACEHOLDER_VISUAL_CONTEXT_HOLD');
    foreach($sample['values'] as $col=>$raw){
        $matches=array_values(array_filter($recon['slots'],static fn($s)=>$s['code_page']===$sample['code_page']&&$s['column']===(int)$col&&$s['code_word_ids']===$a['code_word_ids']));
        if(count($matches)!==1||$matches[0]['supplement']['raw']!==$raw||$cells[$col]['text']!==$raw)$fail('PI_PLACEHOLDER_VISUAL_VALUE_HOLD');
    }
}
if($recon['remaining_slots']!==0||$recon['cross_page_position_slots']!==108)$fail('PI_FULL_POSITION_SCOPE_HOLD');
echo 'PI_PLACEHOLDER_VISUAL_REFERENCE=PASS:4 positions; indicator and target unresolved'.PHP_EOL;
