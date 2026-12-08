<?php
declare(strict_types=1);
// CI only, actual worker ticks on the existing retained real Renstra job.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('APP_ENV')!=='testing'||getenv('DB_CONNECTION')!=='sqlite'||getenv('PI_PERSISTENT_CATALOGUE')!=='true')exit(2);
$temp=realpath((string)getenv('RUNNER_TEMP'));$db=realpath((string)getenv('DB_DATABASE'));
if(!$temp||!$db||!str_starts_with($db,$temp.DIRECTORY_SEPARATOR))exit(2);
require dirname(__DIR__).'/laravel/vendor/autoload.php';
$app=require dirname(__DIR__).'/laravel/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$storage=realpath((string)config('filesystems.disks.local.root'));
if(!$app->environment('testing')||!$storage||!str_starts_with($storage,$temp.DIRECTORY_SEPARATOR)
    ||realpath((string)config('database.connections.sqlite.database'))!==$db)exit(2);
$reader=new \App\Services\Pi\Development\DocumentEvidenceReplay;
$root=$reader->tenantArchiveRoot('ID-DIY-YOG');$job=$argv[1]??'';
$jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
$snapshot=$jobs->structuralSnapshot($root,$job);
if($snapshot['source_sha256']!=='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD'
    ||$snapshot['document_id']!=='QA-RENSTRA-FULL-SHARDED'||$snapshot['completed_pages']!==124)exit(2);
$worker=new \App\Services\Pi\Development\UnifiedPdfWorker;
$worker->request($root,$job,'RUN');
$dir=$root.'/.pdf-job-'.$job;$start=microtime(true);
try{
    foreach($snapshot['segments'] as $segment){
        if(!$worker->tick($root,536870912,80))throw new RuntimeException('PI_INDEX_WORKER_NO_PROGRESS');
        if(!is_file($dir.'/catalogue-v1-'.$segment['start'].'/manifest.json')||is_file($dir.'/complete.json'))
            throw new RuntimeException('PI_INDEX_WORKER_SCOPE');
    }
}finally{$worker->request($root,$job,'PAUSED');}
echo 'PI_REAL_INDEX_WORKER='.json_encode(['state'=>'PASS','segments'=>count($snapshot['segments']),
    'seconds'=>round(microtime(true)-$start,3),'sqlite'=> (new PDO('sqlite::memory:'))->query('select sqlite_version()')->fetchColumn(),
    'php_peak_allocated_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR).PHP_EOL;
