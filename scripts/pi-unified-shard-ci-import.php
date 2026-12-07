<?php
declare(strict_types=1);
// CI-only consolidation of actual raw engine observations from isolated shards.
// The ordinary upload endpoint creates the job; no public import endpoint.
// Do not touch owner storage, account or runtime.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('APP_ENV')!=='testing'||getenv('DB_CONNECTION')!=='sqlite')exit(2);
$temp=realpath((string)getenv('RUNNER_TEMP'));$db=realpath((string)getenv('DB_DATABASE'));
if(!$temp||!$db||!str_starts_with($db,$temp.DIRECTORY_SEPARATOR)||!str_ends_with($db,'.sqlite'))exit(2);
$source=realpath($temp.'/renstra.pdf');$incoming=realpath($temp.'/shards');
if(!$source||!$incoming||!str_starts_with($source,$temp.DIRECTORY_SEPARATOR)||!str_starts_with($incoming,$temp.DIRECTORY_SEPARATOR))exit(2);
$sha='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD';
if(strtoupper(hash_file('sha256',$source))!==$sha)exit(2);
require dirname(__DIR__).'/laravel/vendor/autoload.php';
$app=require dirname(__DIR__).'/laravel/bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!$app->environment('testing')||realpath((string)config('database.connections.sqlite.database'))!==$db)exit(2);
$root=(new \App\Services\Pi\Development\DocumentEvidenceReplay)->tenantArchiveRoot('ID-DIY-YOG');
$storage=realpath((string)config('filesystems.disks.local.root'));
if(!$storage||!str_starts_with($storage,$temp.DIRECTORY_SEPARATOR))exit(2);
$id=$argv[1]??'';if(!preg_match('/\A[A-F0-9]{64}\z/D',$id))exit(2);
$dir=$root.'/.pdf-job-'.$id;
if(!is_dir($dir)||is_link($dir)||strtoupper(hash_file('sha256',$dir.'/source.pdf'))!==$sha)exit(2);
$service=new \App\Services\Pi\Development\UnifiedPdfJob;
$state=$service->state($root,$id);
if($state['physical_pages']!==124||$state['completed_pages']!==0)exit(2);
$files=[];foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($incoming,FilesystemIterator::SKIP_DOTS)) as $f){
    if(preg_match('/\Aobservations-(\d+)\.json\z/D',$f->getFilename(),$m)){
        if(isset($files[(int)$m[1]])||$f->isLink()||$f->getSize()>24*1024*1024)throw new RuntimeException('PI_SHARD_DUPLICATE_OR_SIZE');
        $files[(int)$m[1]]=$f->getPathname();
    }
}
ksort($files);
if(array_keys($files)!==range(1,124,8))throw new RuntimeException('PI_SHARD_INCOMPLETE');
$last=null;$versions=[];$total=0;
$encode=static fn(array $a)=>json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
foreach($files as $start=>$file){
    $raw=file_get_contents($file);$o=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
    $expected=range(max(1,$start-1),min($start+7,124));
    if($o['schema']!=='PI_UNIFIED_PDF_V1'||$o['source_sha256']!==$sha||$o['physical_pages']!==124||$o['selected_pages']!==$expected||array_column($o['pages'],'page')!==$expected)throw new RuntimeException('PI_SHARD_SCOPE');
    foreach($o['engines'] as $k=>$v)if(isset($versions[$k])&&$versions[$k]!==$v)throw new RuntimeException('PI_SHARD_VERSION');
    $versions=array_replace($versions,$o['engines']);
    if($last!==null){
        $overlap=array_shift($o['pages']);
        $o['pages'][0]=$service->reconcileBoundary($last,$overlap,$o['pages'][0],$o['resource_advisories']);
    }
    $last=end($o['pages']);$o['selected_pages']=range($start,min($start+7,124));
    $target=$dir.'/batch-'.$start.'.json';
    if(file_exists($target))throw new RuntimeException('PI_SHARD_BATCH_ALREADY_EXISTS');
    $bytes=$encode($o);$total+=strlen($bytes);
    if($total>128*1024*1024)throw new RuntimeException('PI_SHARD_TOTAL_SIZE');
    if(file_put_contents($target,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('PI_SHARD_WRITE');
    echo 'PI_SHARD_IMPORTED='.json_encode(['start'=>$start,'end'=>end($o['selected_pages']),'observation_sha256'=>strtoupper(hash('sha256',$raw))]).PHP_EOL;
}
echo 'PI_SHARD_CONSOLIDATION='.json_encode($service->state($root,$id)).PHP_EOL;
