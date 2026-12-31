<?php
declare(strict_types=1);
use App\Services\Pi\Development\{M10Operational as Engine,M12Integration as Workspace,M10NativeProductQuery as Query,M11EvidenceBridge as Bridge,M11Analysis as Analysis,M11Semantics as Semantics};
if(PHP_SAPI!=='cli')exit(1);
function demand(bool $ok,string $reason):void{if(!$ok)throw new RuntimeException($reason);}
function folder(string $p):void{demand(!is_link($p)&&(is_dir($p)||mkdir($p,0700,true)),'DIRECTORY');}
function encodeData(mixed $v):string{return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);}
function digest(string $p):string{demand(is_file($p)&&!is_link($p),'MISSING_FILE');return hash_file('sha256',$p);}
function saveNew(string $p,array $data):void{
 $tmp=$p.'.'.bin2hex(random_bytes(6)).'.part';$bytes=encodeData($data);
 try{demand(file_put_contents($tmp,$bytes,LOCK_EX)===strlen($bytes)&&digest($tmp)===hash('sha256',$bytes)&&!file_exists($p)&&rename($tmp,$p),'WRITE');}finally{if(is_file($tmp))unlink($tmp);}
}
function readData(string $p):array{return json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR);}
function sourceMap(string $dir):array{
 $files=['extended-read-model.json','product/policy.json','temporal-source.json','operational/receipt-index.json'];
 foreach(glob($dir.'/operational/*.json')?:[] as $f)$files[]='operational/'.basename($f);
 $out=[];foreach(array_unique($files) as $f){demand(preg_match('~^(?:operational/|product/)?[a-zA-Z0-9_-]+\.json$~D',$f)===1,'SOURCE_PATH');$out[$f]=digest("$dir/$f");}
 ksort($out);demand((readData($dir.'/product/policy.json')['model_sha256']??'')===$out['extended-read-model.json'],'MODEL_POLICY');return $out;
}
function copyModel(string $from,string $to,array $map):void{
 demand(!file_exists($to),'DESTINATION_EXISTS');folder($to);
 foreach($map as $rel=>$sha){$dest="$to/$rel";folder(dirname($dest));demand(copy("$from/$rel",$dest)&&digest($dest)===$sha,'COPY_VERIFY');}
 demand(sourceMap($to)===$map,'RESTORE_MISMATCH');
}
function executeTask(string $src,array $c,string $task):array{
 $r=$c['region'];$y=$c['year'];$s=$c['scope'];
 if($task==='summary'){
  $model=$src.'/extended-read-model.json';$policy=$src.'/product/policy.json';
  $q=Query::product($model,$policy,$r,$y,$s);
  $facts=Workspace::facts(Semantics::enrich(Analysis::compose(Bridge::bind($q,$model,$policy,$r,$y,$s))),$c);
  return ['status'=>$facts?'AVAILABLE_SCOPED':'HOLD_NO_BOUND_FACTS','rows'=>$facts,'production_admission'=>false];
 }
 $v=Engine::run($src,$task,$r,$y,$s);
 demand($v['region']===$r&&$v['year']===$y&&$v['scope']===$s&&$v['production_admission']===false,'CONTEXT');return $v;
}
function jobRun(string $src,string $store,array $c,int $limit):array{
 $map=sourceMap($src);$engine=[digest(__FILE__)];
 foreach([Engine::class,Workspace::class,Query::class,Bridge::class,Analysis::class,Semantics::class,App\Services\Pi\Development\M10NativeTemporal::class,App\Services\Pi\Development\M10Cp06Policy::class] as $class)$engine[]=digest((new ReflectionClass($class))->getFileName());
 $id=hash('sha256',encodeData([$map,$engine,$c,PHP_VERSION]));$dir="$store/jobs/$id";folder($dir);
 $tasks=array_merge(['summary'],array_keys(Engine::TASKS));$done=[];$new=0;$reuse=0;
 foreach($tasks as $task){
  $p="$dir/$task.json";
  if(is_file($p)){
   $saved=readData($p);demand($saved['job']===$id&&$saved['task']===$task&&$saved['context']===$c&&$saved['sha256']===hash('sha256',encodeData($saved['result']))&&$saved['result']['production_admission']===false,'CHECKPOINT_INTEGRITY');$v=$saved['result'];$reuse++;
  }else{
   if($new>=$limit)break;
   $start=microtime(true);$v=executeTask($src,$c,$task);
   demand(sourceMap($src)===$map,'SOURCE_CHANGED');
   saveNew($p,['job'=>$id,'context'=>$c,'task'=>$task,'result'=>$v,'sha256'=>hash('sha256',encodeData($v)),'seconds'=>microtime(true)-$start]);$new++;
  }
  $done[$task]=['status'=>$v['status'],'rows'=>count($v['rows'])];unset($v,$saved);gc_collect_cycles();
 }
 demand(sourceMap($src)===$map,'SOURCE_CHANGED');
 return ['state'=>count($done)===count($tasks)?'BATCH_FINISHED':'PENDING','job'=>$id,'completed'=>count($done),'total'=>count($tasks),'reused'=>$reuse,'computed'=>$new,'tasks'=>$done,'source_sha256'=>hash('sha256',encodeData($map))];
}
function mainOps(array $args):array{
 [, $base,$store,$mode,$region,$year]=$args;require $base.'/vendor/autoload.php';
 $c=Workspace::context(['region'=>$region,'year'=>$year,'scope'=>Workspace::scopeFor($region)]);
 $src=$base.'/storage/app/pi-m10';folder($store);
 $lock=fopen("$store/worker.lock",'c');demand($lock!==false&&flock($lock,LOCK_EX|LOCK_NB),'BUSY');
 try{
  $free=disk_free_space($store);demand(is_float($free)&&$free>67108864,'LOW_DISK');
  if($mode==='health')return ['state'=>'READABLE','free_bytes'=>$free,'php'=>PHP_VERSION,'limit'=>ini_get('memory_limit'),'inputs'=>count(sourceMap($src)),'jobs'=>count(glob("$store/jobs/*",GLOB_ONLYDIR)?:[])];
  if($mode==='cleanup'){
   $n=0;foreach(glob("$store/jobs/*/*.part")?:[] as $p)if(!is_link($p)&&!is_link(dirname($p))&&filemtime($p)<time()-86400&&unlink($p))$n++;
   return ['state'=>'CLEANED','expired_parts'=>$n];
  }
  if($mode==='enqueue'||$mode==='drain'){
   $queue="$store/queue";folder($queue);
   if($mode==='enqueue'){
    $ticket=gmdate('YmdHis').'-'.bin2hex(random_bytes(6));saveNew("$queue/$ticket.json",['context'=>$c]);return ['state'=>'QUEUED','ticket'=>$ticket];
   }
   $items=glob("$queue/*.json")?:[];sort($items);
   if(!$items)return ['state'=>'EMPTY'];
   $file=$items[0];$ctx=Workspace::context(readData($file)['context']);
   $job=jobRun($src,$store,$ctx,1);
   if($job['state']==='BATCH_FINISHED')demand(rename($file,$file.'.done'),'QUEUE_ACK');
   return $job+['ticket'=>basename($file),'context'=>$ctx];
  }
  if($mode==='restore'){
   $snap=$args[6]??'';demand(preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/D',$snap)===1,'SNAPSHOT_ID');
   $from="$store/snapshots/$snap";$map=sourceMap("$from/backup");demand($map===readData("$from/manifest.json"),'SNAPSHOT_CHANGED');
   $dest="$store/restored/$snap-".bin2hex(random_bytes(4));copyModel("$from/backup",$dest,$map);
   $summary=executeTask($dest,$c,'summary');return ['state'=>'RESTORED_ISOLATED','facts'=>count($summary['rows']),'directory'=>basename($dest)];
  }
  if($mode==='step')return jobRun($src,$store,$c,1);
  if($mode==='backup'||$mode==='test'){
   $map=sourceMap($src);$dir=$store.'/snapshots/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));folder($dir);
   copyModel($src,"$dir/backup",$map);saveNew("$dir/manifest.json",$map);
   copyModel("$dir/backup","$dir/isolated",$map);
   $live=executeTask($src,$c,'summary');$restored=executeTask("$dir/isolated",$c,'summary');
   demand($live===$restored&&sourceMap($src)===$map,'REPLAY_MISMATCH');
   $report=['state'=>'ISOLATED_REPLAY_MATCH','snapshot'=>basename($dir),'files'=>count($map),'facts'=>count($live['rows']),'scope'=>'M10_LOCAL_ANALYTICAL_INPUTS_ONLY'];
   if($mode==='test'){
    demand(count($live['rows'])===12,'REFERENCE_FACT_COUNT');
    $a=jobRun($src,"$dir/probe",$c,1);$b=jobRun($src,"$dir/probe",$c,10);$d=jobRun($src,"$dir/probe",$c,10);
    demand($a['completed']===1&&$b['reused']===1&&$d['reused']===10&&$d['computed']===0&&$d['tasks']['trend']['rows']===8&&$d['tasks']['recommendation']['status']==='REVIEW_ONLY_ABSTAIN','RESUME_OR_GATES');
    $report['resume']=$b;$report['replay']=$d['reused'];
   }
   saveNew("$dir/verification.json",$report);return $report;
  }
  throw new RuntimeException('MODE');
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}
if(realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__){
 $started=microtime(true);$rc=0;
 try{$out=mainOps($argv);}catch(Throwable $e){$msg=$e->getMessage();$out=['state'=>'HOLD','reason'=>preg_match('/^[A-Z_]{2,60}$/D',$msg)?$msg:'ENGINE_OR_IO_ERROR'];$rc=$msg==='BUSY'?75:1;}
 $out+=['utc'=>gmdate('c'),'peak_bytes'=>memory_get_peak_usage(true),'seconds'=>microtime(true)-$started,'production_admission'=>false,'formal_m13'=>'PARTIAL'];
 echo encodeData($out),PHP_EOL;exit($rc);
}
