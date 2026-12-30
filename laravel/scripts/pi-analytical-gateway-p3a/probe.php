<?php
// Keep the existing command ABI; the second argument is a retired placeholder.
require $argv[1].'/vendor/autoload.php';
require __DIR__.'/AnalyticalGateway.php';
$g=new App\Services\PlanningIntelligence\AnalyticalGateway('','',$argv[3],$argv[4]);
$r=$g->request(['schema'=>'PI_ANALYTICAL_REQUEST_V1','action'=>'registry']);
if(count($r['result'])!==6) exit(2);
try {$g->request(['schema'=>'PI_ANALYTICAL_REQUEST_V1','action'=>'execute']);} catch (RuntimeException $e) {echo 'PHP_BRIDGE_PASS'; exit(0);} exit(3);
