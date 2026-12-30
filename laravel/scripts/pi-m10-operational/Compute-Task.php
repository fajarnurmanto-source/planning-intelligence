<?php
declare(strict_types=1);
// User-supplied input is diagnostic only. No acquisition, no production write, no credentials.
use App\Services\Pi\Development\M10NativeTask;
if(PHP_SAPI!=='cli'||$argc!==3)exit(64);
$root=dirname(__DIR__,2);
require $root.'/vendor/autoload.php';
try{
 $method=$argv[1];if(!in_array($method,['FORECAST','SAE','DID','PORTFOLIO','DESCRIPTIVE','WILLIAMSON','THEIL','KLASSEN','LQ','SHIFT_SHARE','PANEL','OLS','GLOBAL'],true))throw new RuntimeException('METHOD_NOT_AVAILABLE');
 $f=$argv[2];if(!is_file($f)||filesize($f)>100000)throw new RuntimeException('INPUT_SIZE_HOLD');
 $p=json_decode(file_get_contents($f),true,32,JSON_THROW_ON_ERROR);
 if(!is_array($p))throw new RuntimeException('INVALID_INPUT');
 $result=M10NativeTask::live($method,$p);
 $q=['status'=>($result['status']??null)==='HOLD'?'HOLD_TASK_INPUT':'DIAGNOSTIC_COMPUTED','method'=>$method,'input_sha256'=>hash_file('sha256',$f),'result'=>$result,'source_mode'=>'USER_DECLARED_NOT_VERIFIED','certified'=>false,'production_admission'=>false,'formal_m10'=>'PARTIAL'];
 echo json_encode($q,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);exit($q['status']==='DIAGNOSTIC_COMPUTED'?0:2);
}catch(Throwable $e){echo json_encode(['status'=>'HOLD_TASK_INPUT','reason'=>'Invalid inputs or native design limits','error_type'=>get_class($e),'production_admission'=>false,'formal_m10'=>'PARTIAL']);exit(2);}
