<?php
declare(strict_types=1);
const PI_BACKUP_SCHEMA='PI_LARAVEL_DATA_BACKUP_V1';
function bfail(string $message):never{throw new RuntimeException($message);}
function bsha(string $p):string{clearstatcache(true,$p);$h=hash_file('sha256',$p);if($h===false)bfail('HASH_HOLD');return $h;}
function bpath(string $root,string $rel):string{
 if($rel===''||str_contains($rel,'\\')||str_contains($rel,':')||str_starts_with($rel,'/')||preg_match('~(^|/)\.\.?(/|$)|[\x00-\x1f]~',$rel))bfail('RELATIVE_PATH_HOLD');
 $path=$root;foreach(explode('/',$rel) as $part){if($part==='')bfail('RELATIVE_PATH_HOLD');$path.='/'.$part;if(is_link($path))bfail('LINK_HOLD');}if(file_exists($path)){ $real=realpath($path);$r=realpath($root);if(!$real||!$r||!str_starts_with(strtolower(str_replace('\\','/',$real)),strtolower(str_replace('\\','/',$r)).'/'))bfail('PATH_ESCAPE_HOLD'); }return $path;
}
function bmkdir(string $p):void{if(!is_dir($p)&&!mkdir($p,0700,true))bfail('MKDIR_HOLD');}
function bnew(string $p):void{if(file_exists($p)||is_link($p))bfail('DESTINATION_EXISTS');bmkdir($p);}
function binfo(string $p):array{if(!is_file($p)||is_link($p))bfail('FILE_HOLD');$h=bsha($p);$n=filesize($p);if($n===false)bfail('SIZE_HOLD');return ['bytes'=>$n,'sha256'=>$h];}
function bcopy(string $src,string $dest,array $info):void{
 bmkdir(dirname($dest));if(file_exists($dest)||!copy($src,$dest)||binfo($dest)!==$info)bfail('COPY_HASH_HOLD');
}
function bsides(string $p):void{foreach(['-wal','-shm','-journal'] as $s)if(file_exists($p.$s))bfail('SQLITE_SIDECAR_HOLD');}
function bsqlite(string $p):array{
 bsides($p);$before=bsha($p);$db=new PDO('sqlite:'.$p,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('PRAGMA query_only=ON');
 if($db->query('PRAGMA integrity_check')->fetchColumn()!=='ok')bfail('SQLITE_INTEGRITY_HOLD');
 $tables=[];foreach($db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t){
  $tables[$t]=(int)$db->query('SELECT count(*) FROM "'.str_replace('"','""',$t).'"')->fetchColumn();
 }
 $db=null;bsides($p);if(bsha($p)!==$before)bfail('SQLITE_CHANGED');return $tables;
}
function binventory(string $root,string $auth):array{
 if(!preg_match('~^database/[A-Za-z0-9_.-]+$~D',$auth))bfail('AUTH_PATH_HOLD');
 $app=bpath($root,'storage/app');$db=bpath($root,$auth);
 if(!is_dir($app))bfail('STORAGE_HOLD');
 bsides($db);bsides(bpath($root,'storage/app/pi-legacy-native/candidate.sqlite'));
 $files=[$auth=>binfo($db)];$dirs=['storage/app'];
 $visit=function(string $rel)use($root,&$files,&$dirs,&$visit){
  foreach(new FilesystemIterator(bpath($root,$rel),FilesystemIterator::SKIP_DOTS) as $f){
   $r=$rel.'/'.$f->getFilename();$p=bpath($root,$r);if($r==='storage/app/pi_launcher_state.json')continue;
   if($f->isLink())bfail('LINK_HOLD');
   if($f->isDir()){$dirs[]=$r;$visit($r);}
   elseif($f->isFile()){if(preg_match('/(?:-wal|-shm|-journal)$/D',$r))bfail('SQLITE_SIDECAR_HOLD');$files[$r]=binfo($p);}
   else bfail('FILE_TYPE_HOLD');
  }
 };
 $visit('storage/app');ksort($files,SORT_STRING);sort($dirs,SORT_STRING);return ['files'=>$files,'dirs'=>$dirs];
}
function bchecks(string $root,string $auth):array{
 $authCounts=bsqlite(bpath($root,$auth));if(!isset($authCounts['users']))bfail('AUTH_SCHEMA_HOLD');
 $candidate=bpath($root,'storage/app/pi-legacy-native/candidate.sqlite');$counts=bsqlite($candidate);
 if(!isset($counts['document_versions'],$counts['source_units']))bfail('CANDIDATE_SCHEMA_HOLD');
 $db=new PDO('sqlite:'.$candidate,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('PRAGMA query_only=ON');$n=0;
 foreach($db->query('SELECT DISTINCT relative_path,sha256,size_bytes FROM document_versions')->fetchAll(PDO::FETCH_ASSOC) as $r){
  $p=bpath($root,'storage/app/pi-legacy-native/data/'.$r['relative_path']);$i=binfo($p);
  if($i['sha256']!==strtolower($r['sha256'])||$i['bytes']!==(int)$r['size_bytes'])bfail('DOCUMENT_HASH_HOLD');$n++;
 }
 $db=null;return ['auth_tables'=>$authCounts,'candidate_tables'=>$counts,'documents'=>$n];
}
function bmanifest(string $dir):array{
 $raw=file_get_contents($dir.'/MANIFEST.json');if($raw===false)bfail('MANIFEST_HOLD');
 $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
 if(($m['schema']??null)!==PI_BACKUP_SCHEMA||!isset($m['auth'],$m['tenant'],$m['inventory'],$m['checks']))bfail('MANIFEST_SCHEMA_HOLD');
 return $m;
}
function bverify(string $dir):array{
 $m=bmanifest($dir);$root=$dir.'/data';
 if(binventory($root,$m['auth'])!==$m['inventory']||bchecks($root,$m['auth'])!==$m['checks'])bfail('BACKUP_VERIFY_HOLD');
 return $m;
}
function bmaterialize(string $src,string $dest,array $inventory):void{
 bnew($dest);$free=disk_free_space($dest);$need=array_sum(array_column($inventory['files'],'bytes'));if($free===false||$free<$need+10485760)bfail('DISK_SPACE_HOLD');foreach($inventory['dirs'] as $r)bmkdir(bpath($dest,$r));
 foreach($inventory['files'] as $r=>$i)bcopy(bpath($src,$r),bpath($dest,$r),$i);
}
function bbackup(string $root,string $auth,string $tenant,string $dest):array{
 $before=binventory($root,$auth);$checks=bchecks($root,$auth);bnew($dest);
 bmaterialize($root,$dest.'/data',$before);
 if(binventory($root,$auth)!==$before||bchecks($root,$auth)!==$checks)bfail('SOURCE_CHANGED_RETRY_WHEN_IDLE');
 $m=['schema'=>PI_BACKUP_SCHEMA,'tenant'=>$tenant,'auth'=>$auth,'inventory'=>$before,'checks'=>$checks];
 if(file_put_contents($dest.'/MANIFEST.json',json_encode($m,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))===false)bfail('MANIFEST_WRITE_HOLD');
 bverify($dest);return $m;
}
function brestore(string $backup,string $dest):array{
 $m=bverify($backup);bmaterialize($backup.'/data',$dest,$m['inventory']);
 if(binventory($dest,$m['auth'])!==$m['inventory']||bchecks($dest,$m['auth'])!==$m['checks'])bfail('RESTORE_PARITY_HOLD');
 return $m;
}
/** Explicit offline restore only. Old data stays in rescue; no permanent deletion. */
function bapply(string $root,string $backup,string $run,string $auth,string $tenant):array{
 $m=bverify($backup);if($m['tenant']!==$tenant||$m['auth']!==$auth)bfail('RESTORE_IDENTITY_HOLD');
 bnew($run);$stage=$run.'/staged';brestore($backup,$stage);
 $current=binventory($root,$auth);$currentChecks=bchecks($root,$auth);
 $rescue=$run.'/rescue';bnew($rescue);bmkdir($rescue.'/database');bmkdir($rescue.'/storage');
 $journal=['schema'=>'PI_LARAVEL_RESTORE_V1','auth'=>$auth,'tenant'=>$tenant,'original'=>$current,'original_checks'=>$currentChecks,'target'=>$m['inventory']];
 if(file_put_contents($run.'/transaction.json',json_encode($journal,JSON_THROW_ON_ERROR))===false)bfail('JOURNAL_HOLD');
 $old=[];$new=[];
 try{
  if(binventory($root,$auth)!==$current)bfail('SOURCE_CHANGED');
  foreach([$auth,'storage/app'] as $rel){if(!rename(bpath($root,$rel),bpath($rescue,$rel)))bfail('RESCUE_MOVE_HOLD');$old[]=$rel;}
  foreach([$auth,'storage/app'] as $rel){if(!rename(bpath($stage,$rel),bpath($root,$rel)))bfail('RESTORE_MOVE_HOLD');$new[]=$rel;}
  if(binventory($root,$auth)!==$m['inventory']||bchecks($root,$auth)!==$m['checks']||binventory($rescue,$auth)!==$current)bfail('LIVE_RESTORE_VERIFY_HOLD');
  return $m;
 }catch(Throwable $e){
  foreach(array_reverse($new) as $rel)if(!rename(bpath($root,$rel),bpath($stage,$rel)))bfail('ROLLBACK_HOLD '.$run);
  foreach(array_reverse($old) as $rel)if(!rename(bpath($rescue,$rel),bpath($root,$rel)))bfail('ROLLBACK_HOLD '.$run);
  if(binventory($root,$auth)!==$current||bchecks($root,$auth)!==$currentChecks)bfail('ROLLBACK_VERIFY_HOLD '.$run);
  throw $e;
 }
}
function bcontext(string $root):array{
 chdir($root);require $root.'/vendor/autoload.php';$app=require $root.'/bootstrap/app.php';
 $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
 $db=Illuminate\Support\Facades\DB::connection();
 $path=realpath($db->getDatabaseName());$r=realpath($root);
 if(!$path||!$r||$db->getDriverName()!=='sqlite'||!str_starts_with(strtolower(str_replace('\\','/',$path)),strtolower(str_replace('\\','/',$r)).'/database/'))bfail('AUTH_DATABASE_PATH_HOLD');
 $auth=substr(str_replace('\\','/',$path),strlen(str_replace('\\','/',$r))+1);
 $dir=$root.'/storage/app/pi-legacy-native';$tenant=(string)config('pi.tenant_id');
 if($tenant===''||config('pi_legacy.enabled')!==true||realpath(storage_path('app'))!==realpath($root.'/storage/app')||realpath((string)config('pi_legacy.database_path'))!==realpath($dir.'/candidate.sqlite')||realpath((string)config('pi_legacy.data_root'))!==realpath($dir.'/data'))bfail('NATIVE_CONFIG_HOLD');
 Illuminate\Support\Facades\DB::disconnect();return [$auth,$tenant];
}
function bsummary(array $m):array{return ['pass'=>true,'files'=>count($m['inventory']['files']),'bytes'=>array_sum(array_column($m['inventory']['files'],'bytes')),'candidate_rows'=>array_sum($m['checks']['candidate_tables']),'documents'=>$m['checks']['documents'],'source_units'=>$m['checks']['candidate_tables']['source_units']];}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
 try{
  $action=$argv[1]??'';$root=realpath($argv[2]??'');if(!$root)bfail('ROOT_HOLD');
  [$auth,$tenant]=bcontext($root);$dest=$argv[3]??'';
  if($action==='backup')$m=bbackup($root,$auth,$tenant,$dest);
  elseif($action==='restore'){$m=bverify($argv[4]);if($m['tenant']!==$tenant||$m['auth']!==$auth)bfail('RESTORE_IDENTITY_HOLD');$m=brestore($argv[4],$dest);}
  elseif($action==='apply')$m=bapply($root,$argv[4],$dest,$auth,$tenant);
  else bfail('ACTION_HOLD');
  echo json_encode(bsummary($m),JSON_THROW_ON_ERROR);exit(0);
 }catch(Throwable $e){echo json_encode(['pass'=>false,'failure'=>$e->getMessage()]);exit(1);}
}
