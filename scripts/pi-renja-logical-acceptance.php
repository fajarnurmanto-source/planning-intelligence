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
