<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
$app=require dirname(__DIR__,2).'/laravel/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!$app->environment('testing'))throw new RuntimeException('QA_ENV_HOLD');
$root=realpath(__DIR__.'/local-kulonprogo');
if(!$root||is_link(__DIR__.'/local-kulonprogo'))throw new RuntimeException('QA_ROOT_HOLD');
$disk=Illuminate\Support\Facades\Storage::build(['driver'=>'local','root'=>$root,'throw'=>true,'lazy_root_creation'=>true]);
$catalogue=new App\Services\Pi\Discovery\PublicationCandidateCatalogue;
$frontier=new App\Services\Pi\Discovery\PublicationFrontier;
$state=$frontier->load($disk,'kulonprogo-ipkd');$verified=[];$holds=[];
foreach($state['items'] as $key=>$item){
    $result=$item['last_success']??[];
    if(($result['state']??null)!=='DOCUMENT_HASH_VERIFIED_QUARANTINE')continue;
    $policy=$catalogue->publicSourcePolicy('kulonprogo-ipkd',$item,$result,$disk);
    if($policy===null){$holds[]=['item_id'=>$key,'state'=>'PUBLIC_SOURCE_POLICY_HOLD'];continue;}
    $parent=$result['observation_receipt_path'];$parentRaw=$disk->get($parent);
    $result['public_source_policy']=$policy;$result['public_source_provenance']=array_values($item['provenance']);
    $result['classification_parent_receipt_path']=$parent;
    $path=$catalogue->persistObservation('kulonprogo-ipkd',$key,$item,$result,time(),$disk);
    $read=$catalogue->verifiedPublicOriginal($path,$disk);
    if($disk->get($parent)!==$parentRaw)throw new RuntimeException('QA_PARENT_MUTATION_HOLD');
    $verified[]=['source_sha256'=>$read['sha256'],'bytes'=>$read['size'],'url'=>$item['url'],
        'classification'=>$policy['classification'],'document_stage'=>$policy['document_stage'],
        'basis_kinds'=>array_column($policy['basis'],'kind'),'prior_observation'=>$parent,'observation'=>$path,
        'source_and_prior_receipt_preserved'=>true,'network_used'=>$read['network_used'],
        'extraction_authorized'=>$read['extraction_authorized']];
}
$report=['schema'=>'PI_REAL_PUBLIC_LANDING_RETAINED_QUALIFICATION_V1','seed_id'=>'kulonprogo-ipkd',
    'state'=>count($verified)===2&&!$holds?'PASS_BOUNDED_TWO_RETAINED_PUBLIC_ORIGINALS':'HOLD',
    'verified'=>$verified,'holds'=>$holds,'acquisition_note'=>'Two PDFs retained; third acquisition held TRANSFER_FAILED_CURL_56. No retry or redownload in this verification.',
    'network_used'=>false,'pdf_parsing'=>'NOT_RUN','malware_scan'=>'NOT_PERFORMED',
    'legal_harmonization'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
$out=__DIR__.'/retained-qualification-observation.json';
if(file_exists($out)||is_link($out))throw new RuntimeException('QA_REPORT_EXISTS_HOLD');
$raw=json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
if(file_put_contents($out,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('QA_REPORT_WRITE_HOLD');
echo json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
if($report['state']==='HOLD')exit(3);
