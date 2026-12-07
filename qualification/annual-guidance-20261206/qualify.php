<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/laravel/vendor/autoload.php';
use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Development\RegulatoryBackboneLifecycle;

$reference=json_decode(file_get_contents(__DIR__.'/frozen-reference.json'),true,64,JSON_THROW_ON_ERROR);
$cataloguer=new DocumentEvidenceCatalogue;
$result=[];
foreach($reference['sources'] as $source){
    $year=$source['id']==='REG-PMD10-2025'?2026:2027;
    $file=__DIR__.'/input/'.$year.'.pdf';
    if(!is_file($file)||strtoupper(hash_file('sha256',$file))!==$source['sha256'])throw new RuntimeException('ANNUAL_SOURCE_PIN_HOLD');
    $catalogue=$cataloguer->read($source['id'],$file,$source['sha256'],$source['pages']);
    $checks=$year===2026
        ? [[4,['RPJMD 2025-2029','simultan']],[5,['Provinsi Daerah Istimewa Yogyakarta','2022-2027']],[5,['Renja','Renstra']],[11,['LAMPIRAN','TAHUN 2026']]]
        : [[4,['evaluasi terhadap','RKPD Tahun 2025']],[5,['pedoman penyusunan Renja']],[5,['Provinsi Daerah Istimewa Yogyakarta','2022-2027']],[15,['LAMPIRAN','TAHUN 2027']]];
    $selected=[];
    foreach($checks as [$page,$terms]){
        $records=array_values(array_filter($catalogue['records'],fn($r)=>str_starts_with($r['locator'],'pdf#page='.$page.'/')));
        $text=preg_replace('/\s+/u',' ',implode(' ',array_column($records,'text')));
        $exact=count($records)>0;
        foreach($terms as $term)$exact=$exact&&str_contains($text,$term);
        $selected[]=['physical_page'=>$page,'match'=>$exact,'page_record_count'=>count($records),'page_text_sha256'=>strtoupper(hash('sha256',$text))];
    }
    $result[]=['id'=>$source['id'],'sha256'=>$source['sha256'],'fragment_count'=>$catalogue['fragment_count'],'selected'=>$selected,'exact'=>count(array_filter($selected,fn($x)=>$x['match'])),'expected'=>4];
}
$app=require dirname(__DIR__,2).'/laravel/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$engine=$app->make(RegulatoryBackboneLifecycle::class);
$model=$engine->read(['year'=>2026,'target_year'=>2027,'as_of'=>'2026-12-06']);
if($model['annual_guidance']['groups'][0]['status']!=='EVIDENCE_AVAILABLE_REVIEW_REQUIRED'
    ||$model['annual_guidance']['groups'][1]['status']!=='REVIEW_REQUIRED'
    ||$model['case']['id']!=='YOG-2026-PERSAMPAHAN')throw new RuntimeException('ANNUAL_REAL_COMPOSITION_HOLD');
$receipt=['schema'=>'PI_ANNUAL_GUIDANCE_REAL_QUALIFICATION_V1','sources'=>$result,'model_schema'=>$model['schema'],
    'target_year'=>2027,'local_case_preserved'=>true,'legal_harmonization'=>'NOT_ASSESSED','numeric_comparison'=>'BLOCKED','production_admission'=>'DENIED'];
file_put_contents(__DIR__.'/native-receipt.json',json_encode($receipt,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($receipt,JSON_UNESCAPED_SLASHES)."\n";
foreach($result as $row)if($row['exact']!==$row['expected'])exit(3);
