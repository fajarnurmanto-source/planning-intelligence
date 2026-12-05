<?php
declare(strict_types=1);
use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Development\PlanningNarrativeStructure;
require dirname(__DIR__).'/laravel/vendor/autoload.php';
// Independent selected reference from public rendered preview inspected 5 Dec 2026
// before candidate execution. Preview bytes not separately hashed. The actual
// extraction is pinned to the established Renja corpus SHA and page denominator.
$sha='481D43113D477786304C14E7482E67DFE56FF6C04B2C970E21542E1EDBC3D368';
$path=$argv[1]??'';
$c=(new DocumentEvidenceCatalogue)->read('YOG-RENJA-2026',$path,$sha,141);
$r=(new PlanningNarrativeStructure)->tableReferences($c);
$expected=[['label'=>'TABEL 2.3','page'=>50,'cue'=>'dalam Tabel 2.3'],
    ['label'=>'TABEL 3.1','page'=>72,'cue'=>'sebagaimana Tabel 3.1']];
$exact=0;$results=[];
foreach($expected as $e){
    $matches=array_values(array_filter($r['relations'],static fn($a)=>
        $a['label']===$e['label']&&str_starts_with($a['source_locator'],'pdf#page='.$e['page'].'/line=')
        &&mb_strtolower(preg_replace('/\h+/u',' ',$a['citation_raw']))===mb_strtolower($e['cue'])));
    $a=count($matches)===1?$matches[0]:null;
    $ok=$a!==null&&$a['state']==='EXPLICIT_TABLE_REFERENCE_CANDIDATE'&&count($a['targets'])===1
        &&str_starts_with($a['targets'][0]['locator'],'pdf#page='.$e['page'].'/line=')
        &&$a['relation_admission']==='NOT_PERFORMED';
    if($ok)$exact++;
    $results[]=['label'=>$e['label'],'expected_physical_page'=>$e['page'],'matches'=>count($matches),
        'state'=>$a['state']??'MISSING_OR_AMBIGUOUS','binding_basis'=>$a['binding_basis']??null,
        'source_locator'=>$a['source_locator']??null,'target_locator'=>$a['targets'][0]['locator']??null,'exact'=>$ok];
}
// No list-of-tables page (physical 5) may be a resolved source/target.
$contents=0;
foreach($r['relations'] as $a)if($a['state']==='EXPLICIT_TABLE_REFERENCE_CANDIDATE'){
    if(str_starts_with($a['source_locator'],'pdf#page=5/line='))$contents++;
    foreach($a['targets'] as $t)if(str_starts_with($t['locator'],'pdf#page=5/line='))$contents++;
}
echo 'PI_RENJA_INTERNAL_REFERENCE='.json_encode(['source_sha256'=>$sha,'expected'=>2,'exact'=>$exact,
    'contents_false_candidates'=>$contents,'selected'=>$results,'all_relations'=>count($r['relations']),
    'caption_count'=>$r['caption_count'],'reference_kind'=>'INDEPENDENT_VISUAL_SELECTED_SCOPE_PRE_CANDIDATE',
    'numeric_admission'=>0,'production_admission'=>'DENIED'],JSON_THROW_ON_ERROR).PHP_EOL;
if($exact!==2||$contents!==0||$r['numeric_admission']!==0||$r['production_admission']!=='DENIED')exit(1);
