<?php
declare(strict_types=1);
use App\Services\Pi\Discovery\PublicationDiscoveryService;
use App\Services\Pi\Discovery\PublicationFrontier;
use Illuminate\Support\Facades\Storage;
require dirname(__DIR__).'/laravel/vendor/autoload.php';
$app=require dirname(__DIR__).'/laravel/bootstrap/app.php';
try {
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
} catch (\Throwable $e) {
    fwrite(STDERR,'PI_M01_BOOTSTRAP_FAILURE='.get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(2);
}
if(!app()->environment('testing')||!config('pi_discovery.enabled')||config('pi_discovery.scheduled'))throw new RuntimeException('QA_ENV_HOLD');
$root=getenv('PI_M01_QA_ROOT');
if(!is_string($root)||!is_dir($root)||count(scandir($root))!==2)throw new RuntimeException('EMPTY_QA_ROOT_REQUIRED');
config(['filesystems.disks.local.root'=>$root,'cache.default'=>'array','queue.default'=>'sync']);
Storage::forgetDisk('local');
$disk=Storage::disk('local');
$service=app(PublicationDiscoveryService::class);
$frontier=app(PublicationFrontier::class);
$first=$service->run('yogyakarta-ipkd',false,2);
$a=$frontier->load($disk,'yogyakarta-ipkd');
$second=$service->run('yogyakarta-ipkd',true,8);
$b=$frontier->load($disk,'yogyakarta-ipkd');
$types=[];$documents=0;$verified=0;$quarantined=0;$holds=[];
foreach($b['items'] as $key=>$item){
    if($item['kind']==='DOCUMENT'){
        $documents++;
        foreach($item['provenance'] as $p)foreach($p['identity_hints']['type_candidates']??[] as $type)$types[$type]=($types[$type]??0)+1;
        $r=$item['last_result']??[];
        if(($r['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'){
            $quarantined++;
            if($disk->exists($r['path'])&&hash_equals($r['sha256'],hash('sha256',$disk->get($r['path'])))&&($r['extraction_authorized']??null)===false)$verified++;
        }
    }
    if(in_array($item['status'],['RETRY','HOLD'],true))$holds[]=['kind'=>$item['kind'],'url'=>$item['url'],'state'=>$item['status'],'reason'=>$item['last_result']['reason']??null];
}
$preserved=count(array_intersect_key($a['items'],$b['items']))===count($a['items']);
$receipt=['schema'=>'PI_M01_REAL_ACCEPTANCE_V1','source'=>'https://jogjakota.go.id/ipkd','first_candidates'=>count($first['candidates']),'first_attempts'=>$first['attempts'],'second_attempts'=>$second['attempts'],'document_urls'=>$documents,'type_hints'=>$types,'quarantined'=>$quarantined,'hash_verified'=>$verified,'frontier_preserved'=>$preserved,'first_frontier'=>$first['frontier_counts'],'second_frontier'=>$second['frontier_counts'],'downloads'=>$second['downloads'],'holds'=>$holds,'production_admission'=>'DENIED','full_m01_acceptance'=>'OPEN'];
echo 'PI_M01_REAL_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
if(!$first['candidates']||!$preserved||!isset($types['KUA'],$types['PPAS'])||$verified<1||$quarantined!==$verified)exit(3);
echo "PI_M01_REAL_IPKD_ACQUISITION=PASS_BOUNDED_SAMPLE\n";
