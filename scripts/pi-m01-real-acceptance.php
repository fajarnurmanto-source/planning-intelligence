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
$phase=$argv[1]??'';
if(!in_array($phase,['discover','resume','ppid','dip','regional','regional-fallback','gunungkidul','directory','bima','kulonprogo','tapteng','alternate-identity','identity-pair'],true)||!is_string($root)||!is_dir($root))throw new RuntimeException('QA_PHASE_OR_ROOT_HOLD');
if($phase==='discover'&&count(scandir($root))!==2)throw new RuntimeException('EMPTY_QA_ROOT_REQUIRED');
config(['filesystems.disks.local.root'=>$root,'cache.default'=>'array','queue.default'=>'sync']);
Storage::forgetDisk('local');
$disk=Storage::disk('local');
$service=app(PublicationDiscoveryService::class);
$frontier=app(PublicationFrontier::class);
$cooldown=static function(string $url):int{
    $host=parse_url($url,PHP_URL_HOST);
    if(!is_string($host))throw new RuntimeException('QA_COOLDOWN_HOST_HOLD');
    $seconds=app(\App\Services\Pi\Discovery\SecurePublicationHttp::class)->cooldownSeconds($url,[$host]);
    if($seconds>61)throw new RuntimeException('QA_RATE_WINDOW_HOLD');
    if($seconds>0)sleep($seconds+1);
    return $seconds>0?$seconds+1:0;
};
$checkpoint='pi/discovery/frontier/yogyakarta-ipkd.json';
if($phase==='identity-pair'){
    // Focused real proof, no re-download of unrelated regional samples.
    $registry=app(\App\Services\Pi\Discovery\OfficialSourceRegistry::class);
    $pins=[
      ['seed'=>'yogyakarta-ipkd','url'=>'https://bpkad.jogjakota.go.id/assets/instansi/bpkad/files/peraturan-daerah-tentang-apbd-tahun-anggaran-2025-16547.pdf','sha'=>'699105e10b4626e18aeb6e792aec4b69721c211e766449af0e5d9fdab3f7d262'],
      ['seed'=>'yogyakarta-local-jdih-apbd','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2024pd3405010.pdf','sha'=>'979e6721f21f1dba7d393b2ba699a3abc5fe8a434376168b405457c6b5570e84']
    ];
    foreach($pins as $pin){
        $first=$service->run($pin['seed'],false,$pin['seed']==='yogyakarta-ipkd'?2:1);
        $state=$frontier->load($disk,$pin['seed']);$matched=false;
        foreach($state['items'] as &$item){
            if($item['kind']==='DOCUMENT'&&$item['url']===$pin['url']&&in_array($item['status'],['PENDING','RETRY'],true)&&$item['next_at']<=time()){$matched=true;continue;}
            // Isolate other candidates in this fresh QA root only; never clear a HOLD or rate cap.
            if($item['status']==='PENDING')$item['next_at']=time()+86400;
        }unset($item);
        if(!$matched){echo 'PI_M01_IDENTITY_PAIR_HOLD='.json_encode(['reason'=>'IDENTITY_PAIR_OBSERVED_URL_HOLD','seed'=>$pin['seed'],'attempts'=>$first['attempts']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;exit(3);}
        $frontier->save($disk,$state);$cooldown($pin['url']);
        $run=$service->run($pin['seed'],true,1);
        $found=false;
        foreach($run['downloads'] as $d)if(($d['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&($d['final_url']??null)===$pin['url']&&hash_equals($pin['sha'],$d['sha256'])&&$disk->exists($d['path'])&&hash_equals($pin['sha'],hash_file('sha256',$disk->path($d['path'])))&&$d['extraction_authorized']===false)$found=true;
        echo 'PI_M01_IDENTITY_PAIR_ACQUISITION='.json_encode(['pin'=>$pin,'verified'=>$found,'attempts'=>$first['attempts'],'downloads'=>$run['downloads']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
        if(!$found){echo "PI_M01_IDENTITY_PAIR_ACQUISITION=HOLD\n";exit(3);}
    }
    echo "PI_M01_IDENTITY_PAIR_ACQUISITION=PASS\n";exit(0);
}

if($phase==='alternate-identity'){
    $attempts=[];$downloads=[];
    foreach(['yogyakarta-bpk-jdih-apbd','yogyakarta-local-jdih-apbd'] as $seed){
        $first=$service->run($seed,false,1);
        $attempts=array_merge($attempts,$first['attempts']);
        if(!$first['candidates']&&$seed!=='yogyakarta-local-jdih-apbd')continue;
        $next=$service->run($seed,true,2);
        $downloads=array_merge($downloads,$next['downloads']);
        if(array_filter($downloads,static fn($v)=>($v['sha256']??null)==='699105e10b4626e18aeb6e792aec4b69721c211e766449af0e5d9fdab3f7d262'))break;
    }
    $first=['attempts'=>$attempts];$next=['downloads'=>$downloads];
    $pin='699105e10b4626e18aeb6e792aec4b69721c211e766449af0e5d9fdab3f7d262';
    $verified=[];$same=[];
    foreach($next['downloads'] as $d){
        if(($d['state']??null)!=='DOCUMENT_HASH_VERIFIED_QUARANTINE'||!$disk->exists($d['path'])||!hash_equals($d['sha256'],hash_file('sha256',$disk->path($d['path'])))||$d['extraction_authorized']!==false)continue;
        $verified[]=$d;
        if(hash_equals($pin,$d['sha256']))$same[]=$d;
    }
    $receipt=['state'=>$same?'EXACT_BYTES_ALTERNATE_OFFICIAL_SOURCE_MATCH':'ALTERNATE_IDENTITY_HOLD','original_reference_sha256'=>$pin,'original_reference_run'=>47058146038,'original_reference_url'=>'https://bpkad.jogjakota.go.id/assets/instansi/bpkad/files/peraturan-daerah-tentang-apbd-tahun-anggaran-2025-16547.pdf','verified_count'=>count($verified),'same_byte_count'=>count($same),'attempts'=>$first['attempts'],'downloads'=>$next['downloads'],'legal_authenticity'=>'NOT_ASSESSED','production_admission'=>'DENIED'];
    echo 'PI_M01_ALTERNATE_IDENTITY_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    if(!$same){echo "PI_M01_ALTERNATE_IDENTITY=HOLD\n";exit(3);}
    echo "PI_M01_ALTERNATE_IDENTITY=PASS_EXACT_BYTES\n";exit(0);
}
if(in_array($phase,['bima','kulonprogo','tapteng'],true)){
    $seed=match($phase){'bima'=>'bima-planning-budget','tapteng'=>'tapteng-apbd-pair',default=>'kulonprogo-ipkd'};
    $first=$service->run($seed,false,1);
    $required=$phase==='bima'?[
        'https://bimakab.go.id/home2/download/Konsideran_Perda_APBD_2025.pdf',
        'https://bimakab.go.id/home2/download/Lampiran_I_Perda_APBD_2025.pdf',
        'https://bimakab.go.id/home3/download/Konsideran_Perda_Perubahan_2025.pdf',
        'https://bimakab.go.id/home3/download/Lampiran_I_Perda_Perubahan_2025.pdf'
    ]:($phase==='tapteng'?['https://tapteng.go.id/ipkd/v1/download/26','https://tapteng.go.id/ipkd/v1/download/27']:[]);
    $observed=array_column($first['candidates'],'url');
    $missing=array_values(array_diff($required,$observed));
    $results=[];$verified=0;$selected=[];
    if($observed&&!$missing){
        // Isolated QA chooses explicit observed sample only, leaving all other entries intact.
        $state=$frontier->load($disk,$seed);
        $selected=$required?:array_slice(array_values(array_unique($observed)),0,3);
        foreach($state['items'] as &$item){
            $item['next_at']=$item['kind']==='DOCUMENT'&&in_array($item['url'],$selected,true)?0:time()+86400;
        }unset($item);
        $frontier->save($disk,$state);
        $results=$service->run($seed,true,count($selected))['downloads'];
        if($phase==='tapteng'){
            // Preserve successful bytes and retry only the actual due failed URLs, once.
            $saved=$frontier->load($disk,$seed);$due=[];
            foreach($saved['items'] as $item)if($item['kind']==='DOCUMENT'&&in_array($item['url'],$selected,true)&&$item['status']==='RETRY'&&in_array($item['last_result']['reason']??null,['TRANSFER_TIMEOUT','PARTIAL_TRANSFER','CONNECTION_FAILED','DOMAIN_RATE_LIMIT'],true))$due[]=$item['next_at'];
            if($due){$wait=max(0,max($due)-time());if($wait<=120){if($wait>0)sleep($wait+1);$results=array_merge($results,$service->run($seed,true,count($due))['downloads']);}}
        }
        if($phase==='kulonprogo'&&array_filter($results,static fn($d)=>($d['state']??null)==='LANDING_PAGE_RESOLVED_CANDIDATES')){
            $cooldown('https://kulonprogokab.go.id/ipkd/2025/');
            $results=array_merge($results,$service->run($seed,true,3)['downloads']);
        }
        foreach($results as $d)if(($d['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&$disk->exists($d['path'])&&hash_equals($d['sha256'],hash_file('sha256',$disk->path($d['path'])))&&$d['extraction_authorized']===false)$verified++;
    }
    $marker=match($phase){'bima'=>'PI_M01_BIMA_PAIR','tapteng'=>'PI_M01_TAPTENG_PAIR',default=>'PI_M01_KULONPROGO'};
    echo $marker.'_RECEIPT='.json_encode(['seed'=>$seed,'candidates'=>count($observed),'required_missing'=>$missing,'selected_urls'=>$selected,'hash_verified'=>$verified,'attempts'=>$first['attempts'],'downloads'=>$results,'relation_admission'=>'NOT_PERFORMED','production_admission'=>'DENIED'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    if(!$observed||$missing||($phase==='bima'&&$verified!==4)||($phase==='tapteng'&&$verified!==2)||($phase==='kulonprogo'&&$verified<1)){echo $marker."=HOLD\n";exit(3);}
    echo $marker."=PASS_BOUNDED_QUARANTINE_ONLY\n";exit(0);
}
if($phase==='directory'){
    $registry=app(\App\Services\Pi\Discovery\OfficialSourceRegistry::class);
    $result=$registry->discoverDirectory(app(\App\Services\Pi\Discovery\SecurePublicationHttp::class),app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class),$disk);
    $verified=0;$scopes=[];
    foreach($result['attempts'] as $attempt)if(($attempt['state']??null)==='DISCOVERY_CANDIDATES'){
        $path=$attempt['receipt_path'];
        if($disk->exists($path)&&hash_equals(basename($path,'.json'),hash_file('sha256',$disk->path($path)))){$verified++;$scopes[]=$attempt['scope'];}
    }
    $result['verified_receipts']=$verified;$result['verified_scopes']=$scopes;
    // Test two disjoint scopes via persistent queue. Include explicitly registered jurisdictions as
    // a positive control; do not treat failed first six arbitrary portals as failure of all discovery.
    $probe=$registry->probeDirectoryPortals($result['index_receipts'],app(\App\Services\Pi\Discovery\SecurePublicationHttp::class),app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class),$frontier,$disk,4);
    $previous=$frontier->load($disk,'national-directory-portals');
    $known=array_keys($registry->administrativeCoverage()['registered_seed_map']);
    $qa=$previous;
    foreach($qa['items'] as &$item){
        if($item['status']!=='PENDING')continue;
        $codes=array_column(array_values($item['provenance']),'jurisdiction_code');
        if(!array_intersect($known,$codes))$item['next_at']=time()+86400;
    }unset($item);
    $frontier->save($disk,$qa);
    $next=$registry->probeDirectoryPortals($result['index_receipts'],app(\App\Services\Pi\Discovery\SecurePublicationHttp::class),app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class),$frontier,$disk,6);
    $next['attempts']=array_merge($probe['attempts'],$next['attempts']);
    $next['qa_control_selection']='REGISTERED_JURISDICTIONS_AFTER_UNSELECTED_BATCH';
    $next['prior_checkpoint_items']=count($previous['items']);
    $probe=$next;
    $checkpoint=$frontier->load($disk,'national-directory-portals');
    $probe['persisted_candidate_count']=count($checkpoint['items']);
    $probe['verified_navigation_receipts']=0;
    foreach($probe['navigation_evidence'] as $path)if($disk->exists($path)&&hash_equals(basename($path,'.json'),hash_file('sha256',$disk->path($path))))$probe['verified_navigation_receipts']++;
    echo 'PI_M01_PORTAL_PROBE_RECEIPT='.json_encode($probe,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    $batch=$service->runNavigationBatch(true,4);
    $firstBatch=$batch;$secondBatch=null;
    // Isolated QA: promote only sources whose prior real run produced pending child documents.
    // Never reset a failed source's retry or a domain rate counter.
    if($batch['hash_verified_this_batch']===0){
        $qaState=$frontier->load($disk,'national-navigation-indexes');$ready=0;$hosts=[];
        foreach($qaState['items'] as &$item){
            $last=$item['last_result']??[];$counts=$last['frontier_counts']??[];
            if($item['status']!=='COMPLETE'||($last['state']??null)!=='SOURCE_WORK_OBSERVED'||($counts['DOCUMENT_PENDING']??0)<1)continue;
            $item['next_at']=0;$hosts[$item['url']]=true;$ready++;
        }unset($item);
        if($ready){
            $frontier->save($disk,$qaState);
            foreach(array_keys($hosts) as $url)$cooldown($url);
            $secondBatch=$service->runNavigationBatch(true,min(4,$ready));
        }
    }
    // Inspect retained originals from this actual navigation run without
    // reacquiring any document. Report unsupported scopes separately.
    $policyProof=['verified'=>[],'unqualified'=>[],'holds'=>[]];
    $catalogue=app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class);
    $national=$frontier->load($disk,'national-navigation-indexes');
    foreach($national['items'] as $sourceItem){
        $seedId=$sourceItem['last_success']['seed_id']??$sourceItem['last_result']['seed_id']??null;
        if(!is_string($seedId)||!preg_match('/\Anational-\d{2,4}-[a-f0-9]{24}\z/D',$seedId))continue;
        foreach($frontier->load($disk,$seedId)['items'] as $document){
            $last=$document['last_success']??[];
            if(($last['state']??null)!=='DOCUMENT_HASH_VERIFIED_QUARANTINE')continue;
            if(!isset($last['public_source_policy'])){
                $policyProof['unqualified'][]=['seed'=>$seedId,'url'=>$document['url'],'sha256'=>$last['sha256']];continue;
            }
            try{
                $verified=$catalogue->verifiedPublicOriginal($last['observation_receipt_path'],$disk);
                $policyProof['verified'][]=['seed'=>$seedId,'url'=>$document['url'],'sha256'=>$verified['sha256'],
                    'receipt'=>$verified['observation_receipt_path'],'network_used'=>$verified['network_used']];
            }catch(\Throwable $e){
                $policyProof['holds'][]=['seed'=>$seedId,'url'=>$document['url'],'reason'=>'RETAINED_PUBLIC_ORIGINAL_VERIFICATION_HOLD'];
            }
        }
    }
    $policyProof['state']=$policyProof['verified']?'REAL_DYNAMIC_PUBLIC_ORIGINAL_VERIFIED':'NO_QUALIFIED_DYNAMIC_ORIGINAL_OBSERVED';
    echo 'PI_M01_DYNAMIC_PUBLIC_ORIGINAL_RECEIPT='.json_encode($policyProof,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    $batch['qa_followup']=$secondBatch;
    $batch['verified_across_batches']=$firstBatch['hash_verified_this_batch']+($secondBatch['hash_verified_this_batch']??0);
    echo 'PI_M01_NAVIGATION_BATCH_RECEIPT='.json_encode($batch,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    $coverage=$registry->coverageSnapshot($frontier,app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class),$disk);
    $coverage['rows_with_evidence']=array_values(array_filter($coverage['rows'],static fn($r)=>$r['historically_hash_verified_urls']>0));
    unset($coverage['rows']);
    echo 'PI_M01_COVERAGE_RECEIPT='.json_encode($coverage,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    $acquisitionPassed=$batch['verified_across_batches']>0&&$coverage['jurisdictions_with_historical_hash_verified_urls']>0&&$coverage['administrative_denominator']===552;
    echo 'PI_M01_NAVIGATION_ACQUISITION='.($acquisitionPassed?'PASS_BOUNDED':'HOLD').PHP_EOL;
    if($probe['persisted_candidate_count']<20||$probe['verified_navigation_receipts']<1){echo "PI_M01_PORTAL_PROBE=HOLD\n";$probePassed=false;}
    else {echo "PI_M01_PORTAL_PROBE=PASS_BOUNDED_NAVIGATION\n";$probePassed=true;}
    $result['sample_portals']=array_slice($result['portal_candidates'],0,5);
    unset($result['portal_candidates']);
    echo 'PI_M01_NATIONAL_DIRECTORY_RECEIPT='.json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    if($verified!==2||$result['https_candidates']<20||!$probePassed||!$acquisitionPassed){echo "PI_M01_NATIONAL_DIRECTORY=HOLD\n";exit(3);}
    echo "PI_M01_NATIONAL_DIRECTORY=PASS_BOUNDED_DIRECTORY\n";exit(0);
}
if(in_array($phase,['regional-fallback','gunungkidul'],true)){
    $seed=$phase==='regional-fallback'?'bantul-archives-rkpd':'gunungkidul-ipkd';
    $first=$service->run($seed,false,1);
    // Respect the real persisted retry timestamp. Only retry transient timeouts once.
    if($phase==='gunungkidul'&&!$first['candidates']&&count($first['attempts'])===1&&($first['attempts'][0]['reason']??null)==='TRANSFER_TIMEOUT'){
        $initial=$first['attempts'];$state=$frontier->load($disk,$seed);
        $retry=array_values(array_filter($state['items'],static fn($v)=>$v['kind']==='INDEX'&&$v['status']==='RETRY'));
        if(count($retry)===1){$wait=max(0,$retry[0]['next_at']-time());if($wait<=120){if($wait>0)sleep($wait+1);$first=$service->run($seed,false,1);$first['attempts']=array_merge($initial,$first['attempts']);}}
    }
    $second=$first['candidates']?$service->run($seed,true,$phase==='regional-fallback'?5:2):['downloads'=>[],'frontier_counts'=>[]];
    $verified=0;
    foreach($second['downloads'] as $d)if(($d['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&$disk->exists($d['path'])&&hash_equals($d['sha256'],hash_file('sha256',$disk->path($d['path'])))&&$d['extraction_authorized']===false)$verified++;
    $alternate=null;
    if($phase==='gunungkidul'&&$verified===0){
        $fallback='gunungkidul-rkpd-archive';$index=$service->run($fallback,false,1);
        $acquired=$index['candidates']?$service->run($fallback,true,2):['downloads'=>[]];
        $n=0;foreach($acquired['downloads'] as $d)if(($d['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&$disk->exists($d['path'])&&hash_equals($d['sha256'],hash_file('sha256',$disk->path($d['path'])))&&$d['extraction_authorized']===false)$n++;
        $alternate=['seed'=>$fallback,'catalogue_candidates'=>count($index['candidates']),'attempts'=>$index['attempts'],'downloads'=>$acquired['downloads'],'hash_verified'=>$n,'identity_equivalence'=>'NOT_ASSESSED'];
    }
    // Bounded real refresh in QA only; no false clock, no production scheduler changes.
    $refresh=null;$historical=null;
    if($phase==='regional-fallback'&&$verified>0){
        $state=$frontier->load($disk,$seed);
        $targets=array_values(array_unique(array_column($first['candidates'],'url')));
        $finished=[];$held=[];
        foreach($state['items'] as $k=>$v)if($v['kind']==='DOCUMENT'&&in_array($v['url'],$targets,true)){
            $r=$v['last_success']??[];
            if(($r['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&$disk->exists($r['path'])&&hash_equals($r['sha256'],hash_file('sha256',$disk->path($r['path']))))$finished[$k]=$r;
            else $held[]=['url'=>$v['url'],'status'=>$v['status'],'reason'=>$v['last_result']['reason']??null];
        }
        $historical=['catalogue_unique_urls'=>count($targets),'verified'=>count($finished),'unresolved'=>$held,'scope'=>'OBSERVED_ARCHIVE_INDEX_ONLY'];
        if($finished){
            $key=array_key_first($finished);$original=$finished[$key];
            // Make only the already verified document and its index due in the isolated checkpoint.
            $isolated=$state;
            foreach($isolated['items'] as $k=>&$item)$item['next_at']=$k===$key||($item['kind']==='INDEX'&&$item['url']==='https://dispusip.bantulkab.go.id/publication/perencanaan/rkpd/rencana-kerja-pemerintahan-daerah')?0:time()+86400;
            unset($item);$frontier->save($disk,$isolated);
            $wait=$cooldown('https://dispusip.bantulkab.go.id/publication/perencanaan/rkpd/rencana-kerja-pemerintahan-daerah');
            $observed=$service->run($seed,true,1);
            $actual=$frontier->load($disk,$seed)['items'][$key];
            $r=$actual['last_result']??[];
            $refresh=['observation_receipt_path'=>$r['observation_receipt_path']??null,'prior_observation_receipt_path'=>$original['observation_receipt_path']??null,'qa_due_override'=>true,'natural_rate_cooldown_seconds'=>$wait,'prior_sha256'=>$original['sha256'],'current_sha256'=>$r['sha256']??null,'changed'=>$r['changed']??null,'index_attempts'=>$observed['attempts'],'state'=>($r['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&($r['prior_sha256']??null)===$original['sha256']?'REAL_REFRESH_OBSERVED':'HOLD'];
        }
    }
    if($phase==='regional-fallback'){
        $refreshObserved=($refresh['state']??null)==='REAL_REFRESH_OBSERVED'
            &&is_string($refresh['observation_receipt_path']??null)&&is_string($refresh['prior_observation_receipt_path']??null)
            &&$disk->exists($refresh['observation_receipt_path'])&&$disk->exists($refresh['prior_observation_receipt_path'])
            &&hash_equals(basename($refresh['observation_receipt_path'],'.json'),hash_file('sha256',$disk->path($refresh['observation_receipt_path'])))
            &&hash_equals(basename($refresh['prior_observation_receipt_path'],'.json'),hash_file('sha256',$disk->path($refresh['prior_observation_receipt_path'])))
            &&is_string($refresh['prior_sha256']??null)&&is_string($refresh['current_sha256']??null)
            &&($refresh['changed']??null)===($refresh['prior_sha256']!==$refresh['current_sha256'])
            &&count(array_filter($refresh['index_attempts']??[],static fn($v)=>($v['state']??null)==='INDEX_READ'&&in_array($v['candidate_change']??null,['UNCHANGED','CHANGED'],true)))===1;
        $historicalComplete=($historical['catalogue_unique_urls']??0)>0&&$historical['verified']===$historical['catalogue_unique_urls']&&$historical['unresolved']===[];
    }
    $marker=$phase==='regional-fallback'?'PI_M01_REGIONAL_FALLBACK':'PI_M01_GUNUNGKIDUL';
    echo $marker.'_RECEIPT='.json_encode(['seed'=>$seed,'candidates'=>count($first['candidates']),'attempts'=>$first['attempts'],'hash_verified'=>$verified,'downloads'=>$second['downloads'],'historical'=>$historical,'refresh'=>$refresh,'alternate'=>$alternate,'frontier'=>$second['frontier_counts'],'production_admission'=>'DENIED','full_m01_acceptance'=>'OPEN'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    if(($phase==='gunungkidul'&&$verified<1&&($alternate['hash_verified']??0)<1)||($phase==='regional-fallback'&&(!$first['candidates']||!$historicalComplete||!$refreshObserved))){echo $marker."=HOLD\n";exit(3);}
    echo $marker.'='.($verified?'PASS_BOUNDED_ACQUISITION':'PASS_BOUNDED_ALTERNATE_ACQUISITION_PRIMARY_HOLD').PHP_EOL;exit(0);
}
if(in_array($phase,['dip','regional'],true)){
    $seed=$phase==='dip'?'yogyakarta-bappeda-dip':'bantul-ipkd';
    $first=$service->run($seed,false,1);
    $candidates=$first['candidates'];
    $qualified=array_values(array_filter($candidates,static fn(array $c):bool=>$phase==='dip'?in_array('DIP',$c['identity_hints']['type_candidates']??[],true):($c['candidate_kind']??null)==='DETAIL_PAGE'));
    $linked=count(array_filter($qualified,static fn(array $c):bool=>!empty($c['obligation_hints'])&&($c['obligation_assessment']??null)==='UNASSESSED'));
    $marker=$phase==='dip'?'PI_M01_DIP':'PI_M01_REGIONAL';
    $second=$qualified?$service->run($seed,true,2):['downloads'=>[],'frontier_counts'=>[]];
    $children=['downloads'=>[],'frontier_counts'=>[]];$wait=0;$childVerified=0;
    if($phase==='regional'&&array_filter($second['downloads'],static fn(array $d):bool=>($d['state']??null)==='LANDING_PAGE_RESOLVED_CANDIDATES')){
        $wait=$cooldown('https://bantulkab.go.id/ipkd.html');
        $children=$service->run($seed,true,2);
        foreach($children['downloads'] as $d)if(($d['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'&&$disk->exists($d['path'])&&hash_equals($d['sha256'],hash_file('sha256',$disk->path($d['path'])))&&$d['extraction_authorized']===false)$childVerified++;
    }
    echo $marker.'_RECEIPT='.json_encode(['seed'=>$seed,'candidates'=>count($candidates),'qualified'=>count($qualified),'provision_hint_count'=>$linked,'attempts'=>$first['attempts'],'downloads'=>$second['downloads'],'child_downloads'=>$children['downloads'],'child_hash_verified'=>$childVerified,'natural_rate_cooldown_seconds'=>$wait,'frontier'=>$children['frontier_counts']?:$second['frontier_counts'],'production_admission'=>'DENIED','full_m01_acceptance'=>'OPEN'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    if(!$qualified||($phase==='dip'&&$linked!==count($qualified))||($phase==='regional'&&$childVerified<1)){echo $marker."=HOLD\n";exit(3);}
    echo $marker.($phase==='regional'?"=PASS_BOUNDED_DETAIL_ACQUISITION\n":"=PASS_BOUNDED_INDEX_ONLY\n");exit(0);
}
if($phase==='ppid'){
    $result=$service->run('yogyakarta-ppid',false,5);
    $qualified=array_values(array_filter($result['candidates'],static fn(array $c):bool=>!empty($c['identity_hints']['type_candidates'])));
    $central=array_values(array_filter($qualified,static fn(array $c):bool=>parse_url($c['index_url'],PHP_URL_HOST)==='ppid.jogjakota.go.id'));
    $alternate=array_values(array_filter($qualified,static fn(array $c):bool=>parse_url($c['index_url'],PHP_URL_HOST)==='bpkad.jogjakota.go.id'));
    $scope=$central?'CENTRAL_PPID_BOUNDED':($alternate?'OPD_ALTERNATE_ONLY':'HOLD');
    echo 'PI_M01_PPID_RECEIPT='.json_encode(['candidates'=>count($result['candidates']),'planning_fiscal_candidates'=>count($qualified),'central_ppid_candidates'=>count($central),'opd_alternate_candidates'=>count($alternate),'scope'=>$scope,'attempts'=>$result['attempts'],'frontier'=>$result['frontier_counts'],'production_admission'=>'DENIED','full_m01_acceptance'=>'OPEN'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    if(!$central&&!$alternate){echo "PI_M01_PPID=HOLD\n";exit(3);}
    echo 'PI_M01_PPID='.($central?'PASS_BOUNDED_DISCOVERY':'PASS_OPD_ALTERNATE_ONLY').PHP_EOL;exit(0);
}
if($phase==='discover'){
    $first=$service->run('yogyakarta-ipkd',false,2);
    $a=$frontier->load($disk,'yogyakarta-ipkd');
    if(!$first['candidates']||!$a['items'])exit(3);
    $snapshot=['first'=>$first,'checkpoint_sha256'=>hash_file('sha256',$disk->path($checkpoint)),'pid'=>getmypid()];
    if(!$disk->put('qa-first.json',json_encode($snapshot,JSON_THROW_ON_ERROR)))exit(3);
    echo 'PI_M01_DISCOVERY_CHECKPOINT=PASS'.PHP_EOL;exit(0);
}
$snapshot=json_decode($disk->get('qa-first.json'),true,512,JSON_THROW_ON_ERROR);
if(($snapshot['pid']??null)===getmypid()||!hash_equals($snapshot['checkpoint_sha256'],hash_file('sha256',$disk->path($checkpoint))))throw new RuntimeException('CROSS_PROCESS_CHECKPOINT_HOLD');
$first=$snapshot['first'];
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
            if($disk->exists($r['path'])&&hash_equals($r['sha256'],hash_file('sha256',$disk->path($r['path'])))&&($r['extraction_authorized']??null)===false)$verified++;
        }
    }
    if(in_array($item['status'],['RETRY','HOLD'],true))$holds[]=['kind'=>$item['kind'],'url'=>$item['url'],'state'=>$item['status'],'reason'=>$item['last_result']['reason']??null];
}
$preserved=count(array_intersect_key($a['items'],$b['items']))===count($a['items']);
$receipt=['schema'=>'PI_M01_REAL_ACCEPTANCE_V1','source'=>'https://jogjakota.go.id/ipkd','first_candidates'=>count($first['candidates']),'first_attempts'=>$first['attempts'],'second_attempts'=>$second['attempts'],'document_urls'=>$documents,'type_hints'=>$types,'quarantined'=>$quarantined,'hash_verified'=>$verified,'frontier_preserved'=>$preserved,'cross_process'=>true,'first_pid'=>$snapshot['pid'],'resume_pid'=>getmypid(),'large_pdf_count'=>count(array_filter($second['downloads'],static fn($d)=>($d['size']??0)>33554432)),'first_frontier'=>$first['frontier_counts'],'second_frontier'=>$second['frontier_counts'],'downloads'=>$second['downloads'],'holds'=>$holds,'production_admission'=>'DENIED','full_m01_acceptance'=>'OPEN'];
echo 'PI_M01_REAL_RECEIPT='.json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
if(!$first['candidates']||!$preserved||!isset($types['KUA'],$types['PPAS'])||$verified<1||$quarantined!==$verified)exit(3);
echo "PI_M01_REAL_IPKD_ACQUISITION=PASS_BOUNDED_SAMPLE\n";
