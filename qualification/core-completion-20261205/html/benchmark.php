<?php
spl_autoload_register(function($class){$prefix='App\\Services\\Pi\\Development\\';if(str_starts_with($class,$prefix))require __DIR__.'/../../../laravel/app/Services/Pi/Development/'.substr($class,strlen($prefix)).'.php';});
$dir=__DIR__;
$pred=json_decode(file_get_contents("$dir/sumedang-semantic.json"),true,512,JSON_THROW_ON_ERROR);
$ref=json_decode(file_get_contents("$dir/sumedang-semantic-reference.json"),true,512,JSON_THROW_ON_ERROR);
$b=new App\Services\Pi\Development\DocumentEvidenceBenchmark;
$result=$b->evaluateStructuredRelations($pred,$ref);
$wrong=$ref;$wrong['expected'][0]['year_candidate']=2026;
$result['wrong_year_negative']=$b->evaluateStructuredRelations($pred,$wrong)['counts']['mismatch']===1?'PASS':'FAIL';
$wrong=$ref;$wrong['source_sha256']=str_repeat('0',64);
try{$b->evaluateStructuredRelations($pred,$wrong);$result['source_drift_negative']='FAIL';}catch(RuntimeException $e){$result['source_drift_negative']=$e->getMessage()==='PI_RELATION_BENCHMARK_CONTRACT_HOLD'?'PASS':'FAIL';}
$result['selected_source_lexemes']=['70.39','75.59','80.20','85.10','90.00'];
$result['full_candidate_relations']=count($pred['relations']);
$result['full_explicit_candidates']=count(array_filter($pred['relations'],fn($r)=>$r['state']==='EXPLICIT_HEADER_CONTEXT_CANDIDATE'));
$result['full_held_relations']=count($pred['relations'])-$result['full_explicit_candidates'];
$result['state']=$result['counts']===['exact'=>15,'mismatch'=>0,'missing'=>0,'negative_correct'=>3,'negative_false_positive'=>0]&&$result['wrong_year_negative']==='PASS'&&$result['source_drift_negative']==='PASS'?'SELECTED_SCOPE_PASS':'HOLD';
file_put_contents("$dir/sumedang-semantic-result.json",json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
if($result['state']!=='SELECTED_SCOPE_PASS')exit(1);
