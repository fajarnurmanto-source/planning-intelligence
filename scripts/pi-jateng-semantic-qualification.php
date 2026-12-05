<?php
declare(strict_types=1);
// Selected semantic qualification against pre-existing frozen raw-cell hashes.
// No reference generated from the candidate. Exact original or separately
// hash-bound representation with independently matched selected raw scope.
require __DIR__.'/../laravel/vendor/autoload.php';
use App\Services\Pi\Development\PlanningHeaderColumnEvidence;
$refPath=__DIR__.'/../qualification/core-completion-20261205/html/jateng-reference.json';
$ref=json_decode(file_get_contents($refPath),true,512,JSON_THROW_ON_ERROR);
$path=$argv[1]??'';
if(!is_file($path)||filesize($path)>2097152)throw new RuntimeException('PI_JATENG_SEMANTIC_SOURCE_PIN_HOLD');
$sha=strtoupper(hash_file('sha256',$path));$byteIdentity=$sha===$ref['source_sha256']?'MATCH':'DISTINCT_BYTES';
if($byteIdentity==='DISTINCT_BYTES'||isset($argv[2])){
    if(!isset($argv[2])||!is_file($argv[2])||filesize($argv[2])>65536)throw new RuntimeException('PI_JATENG_REPRESENTATION_RECEIPT_HOLD');
    $v=json_decode(file_get_contents($argv[2]),true,512,JSON_THROW_ON_ERROR);
    if(($v['schema']??null)!=='PI_JATENG_INDEPENDENT_SELECTED_REPRESENTATION_V1'
        ||($v['source_sha256']??null)!==$sha||($v['reference_source_sha256']??null)!==$ref['source_sha256']
        ||($v['reference_sha256']??null)!==strtoupper(hash_file('sha256',$refPath))
        ||($v['byte_identity']??null)!==$byteIdentity||($v['scope']??null)!=='FIRST_TABLE_FIRST_NINE_PHYSICAL_ROWS'
        ||($v['state']??null)!=='SELECTED_SCOPE_MATCH'||($v['expected']??null)!==173||($v['exact']??null)!==173
        ||($v['missing']??null)!==0||($v['extra']??null)!==0||($v['mismatch']??null)!==0
        ||($v['whole_document_equivalence']??null)!=='NOT_ASSESSED'
        ||($v['numeric_admission']??null)!==0||($v['production_admission']??null)!=='DENIED')
        throw new RuntimeException('PI_JATENG_REPRESENTATION_RECEIPT_HOLD');
}
$r=(new PlanningHeaderColumnEvidence)->readStructuredTables('JATENG',$path,$sha,true);
if(($r['source_sha256']??null)!==$sha||strtoupper(hash_file('sha256',$path))!==$sha)
    throw new RuntimeException('PI_JATENG_SEMANTIC_SOURCE_DRIFT_HOLD');
$h=[];foreach($ref['expected'] as $e)$h[$e['locator']]=$e['text_sha256'];
$loc=static fn(int $row,int $col):string=>'html#table=1/row='.$row.'/column='.$col;
$matches=[];foreach($r['relations'] as $a){$l=$a['value_locator'];if(isset($matches[$l]))throw new RuntimeException('PI_JATENG_SEMANTIC_DUPLICATE_HOLD');$matches[$l]=$a;}
$hash=static fn(?string $s):string=>strtoupper(hash('sha256',$s??''));
$eid=static fn(string $l):string=>strtoupper(hash('sha256',$sha."\0".$l));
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
$out=['source_sha256'=>$sha,'reference_source_sha256'=>$ref['source_sha256'],'byte_identity'=>$byteIdentity,
    'whole_document_equivalence'=>'NOT_ASSESSED','scope'=>'FOUR_SELECTED_PHYSICAL_ROWS_RAW_HASH_AND_EXPLICIT_HEADER_ROLE_YEAR_UNIT_SCOPE',
    'expected'=>$expected,'exact'=>$exact,'expected_holds_verified'=>$held,'mismatch'=>$fail,'full_relations'=>count($r['relations']),
    'reference'=>'EXISTING_FROZEN_STRUCTURAL_HASHES_AND_PUBLIC_HEADER_LABELS; NOT_GENERAL_SEMANTIC_GOLD','numeric_admission'=>0,'production_admission'=>'DENIED'];
echo 'PI_JATENG_SEMANTIC='.json_encode($out,JSON_THROW_ON_ERROR).PHP_EOL;
if($exact!==$expected||$r['numeric_admission']!==0||$r['production_admission']!=='DENIED')exit(1);
