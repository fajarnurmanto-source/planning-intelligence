<?php
use App\Services\Pi\Development\M10ForecastPeriod as P;
[$self,$root,$bundle,$out]=$argv;
require $root.'/vendor/autoload.php';$app=require $root.'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$s=json_decode(file_get_contents($bundle.'/evidence/period-sources.json'),true,512,JSON_THROW_ON_ERROR);
$meta=P::acquire($s,$root.'/storage/app/pi-m10/official-period-cache');
$f=json_decode(file_get_contents($out.'/forecast-coverage.json'),true,512,JSON_THROW_ON_ERROR);
$evidence=[];$rejected=[];$pdf=[];$links=[];$cache=$root.'/storage/app/pi-m10/official-period-cache';
foreach($meta as $m){if(!empty($m['cache_file']))$links=array_merge($links,P::pdfLinks(file_get_contents($cache.'/'.$m['cache_file'])));}
$links=array_values(array_unique($links));foreach(array_slice($links,0,6) as $url)$pdf[]=P::extract($url,$cache);

$table=[];foreach($pdf as $doc)$table=array_merge($table,P::tableRows($doc,$cache,$out.'/official-period-archive',$f['rows']));
$evidence=array_merge($evidence,$table);
$import=$root.'/storage/app/pi-m10/official-period-import';
foreach(glob($import.'/*.json')?:[] as $file){
 try{$doc=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);foreach($doc['rows']??[] as $e){
 $name=$e['document']??'';if(!preg_match('/^[a-zA-Z0-9_.-]+$/D',$name)||!is_file($import.'/'.$name)||!hash_equals(hash_file('sha256',$import.'/'.$name),$e['sha256']??'')){ $rejected[]=['file'=>basename($file),'reason'=>'DOCUMENT_HASH_HOLD'];continue; }
 // Imported rows are review candidates, not independently verified extraction.
 $e['status']='IMPORTED_REVIEW_CANDIDATE';$evidence[]=$e;
 }}catch(Throwable $ex){$rejected[]=['file'=>basename($file),'reason'=>'IMPORT_PARSE_HOLD'];}
}
$rows=array_map(fn($r)=>P::qualify($r,$evidence),$f['rows']);
$r=['status'=>'HOLD_ROW_LEVEL_PERIOD_EVIDENCE','metadata'=>$meta,'pdf_links'=>$links,'pdf_extraction'=>$pdf,'import_candidates'=>$evidence,'import_rejected'=>$rejected,'rows'=>$rows,'raw_count'=>count($rows),'certified_count'=>count(array_filter($rows,fn($r)=>$r['actual_period_certified']&&$r['historical_period_certified'])),'actual_period_count'=>count(array_filter($rows,fn($r)=>$r['actual_period_certified'])),'table_candidates'=>$table,'growth_missing'=>$f['missing_keys']??[],'formal_m10'=>'PARTIAL','admission'=>false];
file_put_contents($out.'/forecast-period.json',json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo json_encode(['status'=>$r['status'],'raw_count'=>count($rows)]);
