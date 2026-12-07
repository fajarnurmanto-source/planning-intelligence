<?php
spl_autoload_register(function($class){$prefix='App\\Services\\Pi\\Development\\';if(str_starts_with($class,$prefix))require __DIR__.'/../../../laravel/app/Services/Pi/Development/'.substr($class,strlen($prefix)).'.php';});
$dir=__DIR__;
foreach(['jateng','sumedang'] as $name){
 $ref=json_decode(file_get_contents("$dir/$name-reference.json"),true,512,JSON_THROW_ON_ERROR);
 $r=(new App\Services\Pi\Development\UniversalStructuredAcquisition)->acquire(strtoupper($name),"$dir/$name.html",$ref['source_sha256'],true);
 file_put_contents("$dir/$name-prediction.json",json_encode($r,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
 echo $name.' '.json_encode(['state'=>$r['state'],'records'=>count($r['records']??[]),'holds'=>$r['table_holds']??[]]).PHP_EOL;
 $s=(new App\Services\Pi\Development\PlanningHeaderColumnEvidence)->readStructuredTables(strtoupper($name),"$dir/$name.html",$ref['source_sha256'],true);
 file_put_contents("$dir/$name-semantic.json",json_encode($s,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
 echo $name.' semantic '.json_encode(['state'=>$s['state'],'relations'=>count($s['relations']),'receipt'=>array_slice($s['table_receipts'],0,2)]).PHP_EOL;
}
