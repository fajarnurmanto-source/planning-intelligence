<?php
declare(strict_types=1);
// Selected semantic qualification against pre-existing frozen raw-cell hashes.
// No reference is generated from the candidate. Exact source bytes mandatory.
require __DIR__.'/../laravel/vendor/autoload.php';
use App\Services\Pi\Development\PlanningHeaderColumnEvidence;
$ref=json_decode(file_get_contents(__DIR__.'/../qualification/core-completion-20261205/html/jateng-reference.json'),true,512,JSON_THROW_ON_ERROR);
$path=$argv[1]??'';
if(!is_file($path)||strtoupper(hash_file('sha256',$path))!==$ref['source_sha256'])throw new RuntimeException('PI_JATENG_SEMANTIC_SOURCE_PIN_HOLD');
$r=(new PlanningHeaderColumnEvidence)->readStructuredTables('JATENG',$path,$ref['source_sha256'],true);
$h=[];foreach($ref['expected'] as $e)$h[$e['locator']]=$e['text_sha256'];
$loc=static fn(int $row,int $col):string=>'html#table=1/row='.$row.'/column='.$col;
$matches=[];foreach($r['relations'] as $a){$l=$a['value_locator'];if(isset($matches[$l]))throw new RuntimeException('PI_JATENG_SEMANTIC_DUPLICATE_HOLD');$matches[$l]=$a;}
$hash=static fn(?string $s):string=>strtoupper(hash('sha256',$s??''));
$eid=static fn(string $l):string=>strtoupper(hash('sha256',$ref['source_sha256']."\0".$l));
$exact=0;$expected=0;$held=0;$fail=[];
foreach([4,7,8,9] as $row){
    for($col=9;$col<=19;$col++){
        $expected++;$l=$loc($row,$col);$a=$matches[$l]??null;
        $year=$col===9?null:2019+intdiv($col-10,2);$role=$col===9?'BASELINE':($col%2===0?'TARGET':'REALISASI');
        // Selected rows 4 and 7 have raw numeric values in all annual pairs.
        // Row 8 has inline percent in the first two target cells; row 9 NA.
        $wantHold=$col===9||$row===9||($row===8&&in_array($col,[10,12],true));
        $ok=$a&&$a['year_candidate']===$year&&$a['role_candidate']===$role
            &&$a['indicator_scope']==='PROVINCIAL_EXPLICIT_COLUMN'&&$a['indicator_equivalence']==='NOT_ASSESSED'
            &&$a['indicator_locator']===$loc($row,3)&&$a['value_evidence_id']===$eid($l)
            &&$a['national_indicator_evidence_id']===$eid($loc($row,2))
            &&$a['unit_evidence_id']===$eid($loc($row,8))
            &&$hash($a['raw'])===$h[$l]&&$hash($a['indicator_raw'])===$h[$loc($row,3)]
            &&$hash($a['national_indicator_raw'])===$h[$loc($row,2)]
            &&$hash($a['unit_raw'])===$h[$loc($row,8)]
            &&$hash($a['indicator_code_raw'])===$h[$loc($row,1)]
            &&in_array($eid($loc(1,$col===9?9:10+2*intdiv($col-10,2))),$a['header_word_ids'],true)
            &&($col===9||in_array($eid($loc(2,$col)),$a['header_word_ids'],true))
            &&$a['state']===($wantHold?'CONTEXT_OR_VALUE_HOLD':'EXPLICIT_HEADER_CONTEXT_CANDIDATE')
            &&$a['numeric_value']===null;
        if($ok){$exact++;if($wantHold)$held++;}else $fail[]=['locator'=>$l,'state'=>$a['state']??'MISSING','expected_hold'=>$wantHold];
    }
}
$out=['source_sha256'=>$ref['source_sha256'],'scope'=>'FOUR_SELECTED_PHYSICAL_ROWS_RAW_HASH_AND_EXPLICIT_HEADER_ROLE_YEAR_UNIT_SCOPE',
    'expected'=>$expected,'exact'=>$exact,'expected_holds_verified'=>$held,'mismatch'=>$fail,'full_relations'=>count($r['relations']),
    'reference'=>'EXISTING_FROZEN_STRUCTURAL_HASHES_AND_PUBLIC_HEADER_LABELS; NOT_GENERAL_SEMANTIC_GOLD','numeric_admission'=>0,'production_admission'=>'DENIED'];
echo 'PI_JATENG_SEMANTIC='.json_encode($out,JSON_THROW_ON_ERROR).PHP_EOL;
if($exact!==$expected||$r['numeric_admission']!==0||$r['production_admission']!=='DENIED')exit(1);
