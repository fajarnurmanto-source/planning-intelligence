<?php
declare(strict_types=1);
use App\Services\Pi\Discovery\PublicationDiscoveryService;
use App\Services\Pi\Discovery\PublicationFrontier;
use App\Services\Pi\Development\DocumentEvidenceReplay;
use Illuminate\Support\Facades\Storage;
require dirname(__DIR__,3).'/laravel/vendor/autoload.php';
$app=require dirname(__DIR__,3).'/laravel/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(getenv('GITHUB_ACTIONS')!=='true'||PHP_OS_FAMILY!=='Linux'||!app()->environment('testing')
    ||config('pi_discovery.scheduled'))throw new RuntimeException('ISOLATED_QA_REQUIRED');
$root=getenv('PI_PUBLIC_QA_ROOT');
if(!is_string($root)||!is_dir($root)||is_link($root)||realpath($root)!==$root
    ||!str_starts_with($root,sys_get_temp_dir().DIRECTORY_SEPARATOR))throw new RuntimeException('QA_ROOT_HOLD');
$receiptFile=getenv('PI_PUBLIC_QA_RECEIPT');
if(!is_string($receiptFile)||dirname($receiptFile)!==$root)throw new RuntimeException('QA_RECEIPT_PATH_HOLD');
// Exact original hashes were independently observed in prior real runs.
$samples=[
    ['seed'=>'gunungkidul-esakip-reporting','url'=>'https://e-gov.gunungkidulkab.go.id/uploads/2026/58_DINAS%20PERDAGANGAN%20DAN%20TENAGA%20KERJA/69b7aad14a8f2Laporan_Kinerja.pdf',
        'sha'=>'ba65a1f5700187720a7f0712c1ad072168ed61dd81fa42b091410416c124c3cf'],
    ['seed'=>'yogyakarta-local-jdih-apbd','url'=>'https://jdih.jogjakota.go.id/asset/naskah/2024pd3405010.pdf',
        'sha'=>'979e6721f21f1dba7d393b2ba699a3abc5fe8a434376168b405457c6b5570e84'],
    ['seed'=>'tapteng-apbd-pair','url'=>'https://tapteng.go.id/ipkd/v1/download/26',
        'sha'=>'3f134a562ee169ba8d8290f9cca2843a10c30cb582da3a08bfd313a29002eeb1'],
];
$out=['schema'=>'PI_REAL_OFFICIAL_RETAINED_WORKER_QA_V1','production_admission'=>'DENIED',
    'numeric_admission'=>0,'owner_runtime'=>'NOT_RUN','state'=>'HOLD','sample_attempts'=>[]];
try{
    foreach(['discovery','archive','backup','restore'] as $name)
        if(!mkdir($root.'/'.$name,0700))throw new RuntimeException('QA_NAMESPACE_HOLD');
    config(['filesystems.disks.local.root'=>$root.'/discovery','cache.default'=>'array','queue.default'=>'sync']);
    Storage::forgetDisk('local');$disk=Storage::disk('local');
    $discovery=app(PublicationDiscoveryService::class);$frontier=app(PublicationFrontier::class);
    $matches=[];
    foreach($samples as $sample){
        $seed=$sample['seed'];$url=$sample['url'];$sha=$sample['sha'];
        $first=$discovery->run($seed,false,1);
        $attempt=['source_seed'=>$seed,'source_url'=>$url,'expected_sha256'=>$sha,'index_attempts'=>$first['attempts']];
        $state=$frontier->load($disk,$seed);$found=false;
        foreach($state['items'] as &$item){
            if($item['kind']==='DOCUMENT'&&$item['url']===$url&&$item['status']==='PENDING'&&$item['next_at']<=time()){$found=true;continue;}
            if($item['status']==='PENDING')$item['next_at']=time()+86400;
        }unset($item);
        if(!$found){
            $out['sample_attempts'][]=$attempt+['state'=>'QA_SELECTED_OFFICIAL_LINK_HOLD'];continue;
        }
        $frontier->save($disk,$state);
        // One attempt per source, then use an independent previously observed
        // official original. Never clear a provider's persisted cooldown.
        $run=$discovery->run($seed,true,1);
        $matches=array_values(array_filter($run['downloads'],static fn($d)=>($d['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'
            &&($d['sha256']??null)===$sha&&($d['final_url']??null)===$url
            &&($d['public_source_policy']['classification']??null)==='PUBLIC_OFFICIAL_INTERNAL_USE'));
        $out['sample_attempts'][]=$attempt+['downloads'=>$run['downloads'],'state'=>count($matches)===1?'EXACT_RETAINED_SAMPLE':'QA_SELECTED_PUBLIC_SOURCE_POLICY_HOLD'];
        if(count($matches)===1){
            $out+=['source_sha256'=>$sha,'source_url'=>$url,'source_seed'=>$seed,'index_attempts'=>$first['attempts'],'downloads'=>$run['downloads']];
            break;
        }
    }
    if(count($matches)!==1)throw new RuntimeException('QA_ALL_SELECTED_OFFICIAL_SAMPLES_HOLD');
    $obs=$matches[0]['observation_receipt_path'];$service=new DocumentEvidenceReplay;
    $with=static fn(string $dir,callable $op)=>$service->withArchiveCapacity($dir,134217728,80,0,$op);
    $a=$with($root.'/archive',fn($reserve)=>$service->archiveRetainedPublicOriginal($root.'/archive',$obs,$disk,$reserve));
    $parent=$a['bundle_id'];$out['parent_bundle_id']=$parent;
    $again=$with($root.'/archive',fn($reserve)=>$service->archiveRetainedPublicOriginal($root.'/archive',$obs,$disk,$reserve));
    if($again['bundle_id']!==$parent||$a['download_authorized']!==false)throw new RuntimeException('QA_RETENTION_IDEMPOTENCE_HOLD');
    $bindings=[];
    foreach(['PI_QA_SCANNER','PI_QA_PDFINFO','PI_QA_EXTRACTOR'] as $key){
        $p=getenv($key);if(!is_string($p)||!is_file($p)||realpath($p)!==$p)throw new RuntimeException('QA_WORKER_BINDING_HOLD');
        $bindings[]=$p;$bindings[]=strtoupper(hash_file('sha256',$p));
    }
    $visual=[];
    foreach(['pdftoppm'=>'PI_QA_RENDERER','tesseract'=>'PI_QA_TESSERACT'] as $name=>$key){
        $p=getenv($key);
        if(!is_string($p)||!is_file($p)||realpath($p)!==$p)throw new RuntimeException('QA_VISUAL_BINDING_HOLD');
        $visual[$name]=['path'=>$p,'sha256'=>strtoupper(hash_file('sha256',$p))];
    }
    // Exercise ordinary scheduler entrypoint, not an ad hoc qualification call.
    // Same already retained real official bytes; explicit disposable tenant.
    $tenant='QA-SPARSE-ISOLATED';$pilot=$service->tenantArchiveRoot($tenant,false,true);
    config(['cache.stores.file.path'=>$root.'/qualification-cache',
        'cache.stores.file.lock_path'=>$root.'/qualification-locks',
        'pi.document_evidence.enabled'=>true,'pi.document_evidence.qualification_scheduled'=>true,
        'pi.document_evidence.qualification_worker_approved'=>true,'pi.document_evidence.qualification_tenant'=>$tenant,
        'pi.document_evidence.archive_quota_bytes'=>134217728,'pi.document_evidence.warning_percent'=>80,
        'pi.document_evidence.sparse_budget'=>2,'pi.document_evidence.sparse_workers'=>$visual,
        'pi.document_evidence.native_window_first_threshold'=>100,
        'pi.document_evidence.qualification_workers'=>[
            'scanner'=>['path'=>$bindings[0],'sha256'=>$bindings[1]],
            'pdfinfo'=>['path'=>$bindings[2],'sha256'=>$bindings[3]],
            'extractor'=>['path'=>$bindings[4],'sha256'=>$bindings[5]],
        ]]);
    config(['pi.document_evidence.retention_auto_admit'=>true,'pi.document_evidence.retention_seeds'=>$seed]);
    $intake=$service->scheduledQualificationTick();
    if(($intake['state']??null)!=='TICK_OBSERVED'||($intake['action']??null)!=='RETAIN_DISCOVERED_ORIGINAL'
        ||($intake['checkpoint']['bundle_id']??null)!==$parent||($intake['observation_receipt_path']??null)!==$obs
        ||($intake['network_used']??null)!==false)
        throw new RuntimeException('QA_AUTOMATIC_DISCOVERY_RETENTION_HOLD');
    $out['automatic_discovery_retention']='ACTUAL_FRONTIER_RECEIPT_RETAINED_EXACT_PARENT';
    $key='pi:retained-qualification:'.hash('sha256',$tenant."\0".strtoupper($sha));
    $cache=\Illuminate\Support\Facades\Cache::store('file');
    // Simulated interrupted attempt: no worker may be re-run until due.
    $cache->forever($key,['attempts'=>1,'next_at'=>time()+1800,'terminal'=>false,'reason'=>'INTERRUPTED_OR_IN_PROGRESS']);
    $waiting=$service->scheduledQualificationTick();
    if(($waiting['state']??null)!=='QUEUE_WAITING'||($waiting['queue'][0]['state']??null)!=='COOLDOWN')
        throw new RuntimeException('QA_QUALIFICATION_INTERRUPTION_COOLDOWN_HOLD');
    // Cache eviction must not discard the imported budget. Then expire only
    // this isolated operational fixture, without changing immutable evidence.
    $cache->forget($key);
    $durableWaiting=$service->scheduledQualificationTick();
    if(($durableWaiting['state']??null)!=='QUEUE_WAITING'||($durableWaiting['queue'][0]['attempts']??null)!==1)
        throw new RuntimeException('QA_CACHE_CLEAR_RETRY_BUDGET_HOLD');
    $retryPath=$pilot.'/.continuation-'.hash('sha256',$key).'.json';
    $retry=json_decode(file_get_contents($retryPath),true,16,JSON_THROW_ON_ERROR);
    $retry['state']['next_at']=time()-1;
    $retry['state_sha256']=strtoupper(hash('sha256',json_encode($retry['state'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION)));
    file_put_contents($retryPath,json_encode($retry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION),LOCK_EX);
    $out['durable_retry']='LEGACY_IMPORT_CACHE_EVICTION_PRESERVED_ATTEMPT_BUDGET';
    $qualified=$service->scheduledQualificationTick();
    $out['automatic_qualification_tick']=$qualified;
    if(($qualified['state']??null)!=='TICK_OBSERVED'||($qualified['parent_bundle_id']??null)!==$parent
        ||($qualified['attempts']??null)!==2||($qualified['network_used']??null)!==false)
        throw new RuntimeException('QA_AUTOMATIC_QUALIFICATION_TICK_HOLD');
    $qualifiedId=$qualified['qualified_bundle_id'];
    $idle=$service->scheduledQualificationTick();
    if(($idle['state']??null)!=='QUEUE_IDLE'||($idle['queue'][0]['state']??null)!=='ALREADY_QUALIFIED')
        throw new RuntimeException('QA_AUTOMATIC_QUALIFICATION_IDEMPOTENCE_HOLD');
    $out['automatic_qualification_cooldown']='CONTROLLED_INTERRUPTION_COOLDOWN_AND_RESUME_PASS';
    $out['automatic_qualification_replay']='ALREADY_QUALIFIED_NO_REPARSE';
    // Controlled refresh of the actual verified receipt; no new network
    // transfer is claimed. A second observation of identical bytes/policy
    // must not create another retained original or rerun the parser.
    $frontierState=$frontier->load($disk,$seed);
    $realItemId=$matches[0]['item_id'];$realItem=$frontierState['items'][$realItemId];
    $realResult=$realItem['last_success'];
    $newReceipt=(new \App\Services\Pi\Discovery\PublicationCandidateCatalogue)->persistObservation(
        $seed,$realItemId,$realItem,$realResult,time(),$disk);
    if($newReceipt===$obs)throw new RuntimeException('QA_HISTORY_REFRESH_RECEIPT_HOLD');
    $realResult['observation_receipt_path']=$newReceipt;
    $frontier->complete($frontierState,$realItemId,$realResult,time());$frontier->save($disk,$frontierState);
    config(['pi.document_evidence.retention_history_enabled'=>true,'pi.document_evidence.archive_index_enabled'=>true]);
    $beforeIds=glob($pilot.DIRECTORY_SEPARATOR.str_repeat('[A-F0-9]',64),GLOB_ONLYDIR);
    $h1=$service->scheduledQualificationTick();$h2=$service->scheduledQualificationTick();
    $afterIds=glob($pilot.DIRECTORY_SEPARATOR.str_repeat('[A-F0-9]',64),GLOB_ONLYDIR);
    if($beforeIds!==$afterIds||($h1['state']??null)!=='QUEUE_WAITING'||($h2['state']??null)!=='QUEUE_IDLE'
        ||!is_file($pilot.DIRECTORY_SEPARATOR.'.retention-history.json'))
        throw new RuntimeException('QA_HISTORY_SAME_VERSION_CONTINUITY_HOLD');
    $out['controlled_history_refresh']=['state'=>'PASS_SAME_REAL_BYTES_POLICY_NO_DUPLICATE_RETENTION',
        'original_receipt'=>$obs,'controlled_refresh_receipt'=>$newReceipt,'actual_network_refresh'=>false,
        'archive_bundle_count'=>count($afterIds),'history_tick_states'=>[$h1['state'],$h2['state']]];
    config(['pi.document_evidence.qualification_scheduled'=>false,'pi.document_evidence.retention_history_enabled'=>false]);
    $q=$with($root.'/archive',fn($reserve)=>$service->copyDocument($pilot,$root.'/archive',$qualifiedId,$reserve));
    $id=$q['bundle_id'];$out['qualified_bundle_id']=$id;$out['qualification']=$q['qualification'];
    // A real additional bounded ClamAV scan on these same retained bytes.
    // It does not manufacture an expired original timestamp or reparse native/OCR.
    $beforeManifest=file_get_contents($root.'/archive/'.$id.'/bundle.json');
    $renewed=$with($root.'/archive',fn($reserve)=>$service->renewRetainedScan($root.'/archive',$id,$bindings[0],$bindings[1],$reserve,true));
    $recent=$with($root.'/archive',fn($reserve)=>$service->renewRetainedScan($root.'/archive',$id,$bindings[0],$bindings[1],$reserve));
    $renewal=$service->inspectDocument($root.'/archive',$id)['security_scan_renewal']??[];
    if($renewed['action']!=='IMMUTABLE_SCAN_RENEWED_NO_EXTRACTION'||$recent['action']!=='RECENT_SCAN_REUSED_NO_EXECUTION'
        ||count($renewal['records']??[])!==1||file_get_contents($root.'/archive/'.$id.'/bundle.json')!==$beforeManifest
        ||$service->inspectDocument($root.'/archive',$id)['qualification']!==$q['qualification'])
        throw new RuntimeException('QA_IMMUTABLE_SCAN_RENEWAL_HOLD');
    $out['immutable_scan_renewal']=['state'=>'REAL_CLAMAV_RENEWAL_PRESERVED_QUALIFICATION',
        'receipt'=>$renewal,'recent_scan_action'=>$recent['action'],'native_reparsed'=>false,
        'original_timestamp_mutated'=>false,'stale_schedule_simulation'=>'SEPARATE_POSIX_FEATURE_CONTROL'];
    if(($q['qualification']['extractor_scope']??null)==='EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK'){
        $out['native_prefix_state']='RETAINED_BOUNDED_PREFIX_ONLY';
        $prefix=$id;$native=$service->nativeWindowStatus($root.'/archive',$prefix);
        if($native['native_observed_pages']!==20||$native['next_page']!==21
            ||$native['physical_pages']!==$q['qualification']['physical_pages'])
            throw new RuntimeException('QA_NATIVE_WINDOW_PREFIX_HOLD');
        $w1=$service->advanceNativeWindow($root.'/archive',$prefix,21,$bindings[4],$bindings[5],134217728,80);
        $w2=$service->advanceNativeWindow($root.'/archive',$prefix,41,$bindings[4],$bindings[5],134217728,80);
        $stale=$service->advanceNativeWindow($root.'/archive',$prefix,21,'never-executed',str_repeat('A',64),134217728,80);
        if($w1['native_observed_pages']!==40||$w2['native_observed_pages']!==60
            ||array_column($w2['windows'],'sample_pages')!==[[21,40],[41,60]]
            ||$w2['candidate_fragment_count']<=$native['candidate_fragment_count']
            ||$stale['action']!=='STALE_OR_COMPLETE_NO_EXTRACTION'
            ||$stale['predecessor_sha256']!==$w2['predecessor_sha256']
            ||$service->inspectDocument($root.'/archive',$prefix)['qualification']!==$q['qualification'])
            throw new RuntimeException('QA_NATIVE_WINDOW_CONTINUATION_HOLD');
        $out['native_windows']=$w2;$out['native_window_stale']=$stale['action'];
        $b=$with($root.'/backup',fn($reserve)=>$service->copyDocument($root.'/archive',$root.'/backup',$prefix,$reserve));
        $restored=$with($root.'/restore',fn($reserve)=>$service->copyDocument($root.'/backup',$root.'/restore',$prefix,$reserve));
        $again=$with($root.'/restore',fn($reserve)=>$service->copyDocument($root.'/backup',$root.'/restore',$prefix,$reserve));
        foreach([$b,$restored,$again] as $copy){
            if(($copy['security_scan_renewal']??null)!==$renewal)throw new RuntimeException('QA_SCAN_RENEWAL_RESTORE_HOLD');
            $v=$copy['native_window_status']??[];
            if(($v['native_observed_pages']??null)!==60||($v['windows']??null)!==$w2['windows']
                ||($v['predecessor_sha256']??null)!==$w2['predecessor_sha256'])
                throw new RuntimeException('QA_NATIVE_WINDOW_BACKUP_RESTORE_HOLD');
        }
        if(hash_file('sha256',$root.'/restore/'.$prefix.'/source.pdf')!==$sha)
            throw new RuntimeException('QA_NATIVE_WINDOW_RESTORED_SOURCE_HOLD');
        $out['native_window_backup_restore']='MATCH_ALL_RETAINED_WINDOWS_AND_ORIGINAL';
        $out['native_window_backup_idempotence']='PASS';
        $tenant='QA-SPARSE-ISOLATED';$pilot=$service->tenantArchiveRoot($tenant,false,true);
        $with($pilot,fn($reserve)=>$service->copyDocument($root.'/archive',$pilot,$prefix,$reserve));
        config(['pi.document_evidence.enabled'=>true,'pi.document_evidence.native_window_scheduled'=>true,
            'pi.document_evidence.native_window_worker_approved'=>true,'pi.document_evidence.native_window_tenant'=>$tenant,
            'pi.document_evidence.native_window_prefix'=>null,'pi.document_evidence.native_window_auto_admit'=>true,
            'pi.document_evidence.archive_quota_bytes'=>134217728,
            'pi.document_evidence.warning_percent'=>80,'pi.document_evidence.native_window_extractor'=>['path'=>$bindings[4],'sha256'=>$bindings[5]]]);
        $tick=$service->scheduledNativeWindowTick();
        if(($tick['state']??null)!=='TICK_OBSERVED'||($tick['admission']??null)!=='EXISTING_QUALIFIED_TENANT_PREFIXES'
            ||($tick['checkpoint']['native_observed_pages']??null)!==80
            ||($tick['checkpoint']['windows'][2]['sample_pages']??null)!==[61,80])
            throw new RuntimeException('QA_NATIVE_WINDOW_SCHEDULE_TICK_HOLD');
        $out['native_window_scheduled_tick']=$tick;
        if($seed==='gunungkidul-esakip-reporting'){
            $window=$service->scheduledNativeWindowTick();
            if(($window['checkpoint']['native_observed_pages']??null)!==100)
                throw new RuntimeException('QA_NATIVE_VISUAL_SELECTED_WINDOW_HOLD');
            $out['native_window_selected_scan_pages']=$window['checkpoint']['windows'][3]['sample_pages'];
        }
        $before=$service->nativeVisualStatus($pilot,$prefix);
        config(['pi.document_evidence.sparse_scheduled'=>true,'pi.document_evidence.sparse_worker_approved'=>true,
            'pi.document_evidence.sparse_tenant'=>$tenant,'pi.document_evidence.sparse_auto_admit'=>true,
            'pi.document_evidence.native_window_visual_enabled'=>true]);
        if($before['pending']){
            $visualTick=$service->scheduledSparseTick();
            $after=$service->nativeVisualStatus($pilot,$prefix);
            if(($visualTick['state']??null)!=='TICK_OBSERVED'||($visualTick['admission']??null)!=='EXISTING_NATIVE_WINDOW_VISUAL'
                ||count($after['records'])!==1||$after['native_predecessor_sha256']!==$before['native_predecessor_sha256'])
                throw new RuntimeException('QA_NATIVE_VISUAL_SCHEDULER_HOLD');
            $page=$after['records'][0]['page'];
            $repeat=$service->advanceNativeVisual($pilot,$prefix,$page,[],134217728,80);
            if($repeat['action']!=='ALREADY_OBSERVED_NO_OCR'||$repeat['records']!==$after['records'])
                throw new RuntimeException('QA_NATIVE_VISUAL_REPLAY_HOLD');
            $later=array_values(array_filter($after['pending'],static fn($v)=>$v['page']>20));
            if($page<=20&&$later){
                $after=$service->advanceNativeVisual($pilot,$prefix,$later[0]['page'],$visual,134217728,80);
                if(count($after['records'])!==2||$after['native_predecessor_sha256']!==$before['native_predecessor_sha256'])
                    throw new RuntimeException('QA_NATIVE_VISUAL_LATER_WINDOW_HOLD');
            }
            try{$service->advanceNativeVisual($pilot,$prefix,$after['native_observed_pages']+1,[],134217728,80);throw new RuntimeException('QA_NATIVE_VISUAL_UNOBSERVED_NOT_HELD');}
            catch(RuntimeException $e){if($e->getMessage()!=='PI_ARCHIVE_NATIVE_VISUAL_PAGE_HOLD')throw $e;}
            $copy=$with($root.'/backup',fn($reserve)=>$service->copyDocument($pilot,$root.'/backup',$prefix,$reserve));
            $restore=$with($root.'/restore',fn($reserve)=>$service->copyDocument($root.'/backup',$root.'/restore',$prefix,$reserve));
            if($copy['native_visual_status']['records']!==$after['records']||$restore['native_visual_status']['records']!==$after['records'])
                throw new RuntimeException('QA_NATIVE_VISUAL_RESTORE_HOLD');
            $tamper=$root.'/backup/.native-visual-'.$prefix.'/'.$after['records'][0]['file'];$saved=file_get_contents($tamper);
            $bad=json_decode($saved,true,96,JSON_THROW_ON_ERROR);$bad['sha256']=str_repeat('A',64);
            file_put_contents($tamper,json_encode($bad,JSON_THROW_ON_ERROR));
            try{$service->nativeVisualStatus($root.'/backup',$prefix);throw new RuntimeException('QA_NATIVE_VISUAL_TAMPER_NOT_HELD');}
            catch(RuntimeException $e){if($e->getMessage()!=='PI_ARCHIVE_NATIVE_VISUAL_INTEGRITY_HOLD')throw $e;}
            finally{file_put_contents($tamper,$saved);}
            $positive=array_values(array_filter($after['records'],static fn($v)=>$v['state']==='OCR_CANDIDATE_ONLY'));
            $out['native_window_visual_bridge']=['state'=>$positive?'PASS_REAL_WINDOW_OCR_CANDIDATE':'ATTEMPT_RETAINED_HOLD_OR_NO_WORDS',
                'scheduled_page'=>$page,'records'=>$after['records'],'native_observed_pages'=>$after['native_observed_pages'],
                'positive_later_window_pages'=>array_values(array_column(array_filter($positive,static fn($v)=>$v['page']>20),'page')),
                'native_reparsed'=>false,'idempotence'=>'PASS','logical_restore'=>'PASS','tamper'=>'HOLD','unobserved_page'=>'HOLD',
                'full_visual_coverage'=>'NOT_ASSESSED'];
        }else $out['native_window_visual_bridge']=['state'=>'NO_VISUAL_CANDIDATES_IN_OBSERVED_WINDOWS'];
        config(['pi.document_evidence.sparse_scheduled'=>false,'pi.document_evidence.native_window_visual_enabled'=>false]);
        config(['pi.document_evidence.native_window_scheduled'=>false]);
        if($service->scheduledNativeWindowTick()['state']!=='DISABLED')throw new RuntimeException('QA_NATIVE_WINDOW_SCHEDULE_DISABLE_HOLD');
        // Check gap and hash rejection without changing retained originals.
        try{$service->advanceNativeWindow($root.'/archive',$prefix,81,'never-executed',str_repeat('A',64),134217728,80);
            throw new RuntimeException('QA_NATIVE_WINDOW_GAP_NOT_HELD');}
        catch(RuntimeException $e){if($e->getMessage()!=='PI_ARCHIVE_NATIVE_WINDOW_GAP_HOLD')throw $e;}
        $side=$root.'/archive/.native-windows-'.$prefix.'/00041-00060.json';
        $originalSide=file_get_contents($side);$bad=json_decode($originalSide,true,96,JSON_THROW_ON_ERROR);
        $bad['sha256']=str_repeat('A',64);file_put_contents($side,json_encode($bad,JSON_THROW_ON_ERROR));
        try{$service->nativeWindowStatus($root.'/archive',$prefix);throw new RuntimeException('QA_NATIVE_WINDOW_TAMPER_NOT_HELD');}
        catch(RuntimeException $e){if($e->getMessage()!=='PI_ARCHIVE_NATIVE_WINDOW_INTEGRITY_HOLD')throw $e;}
        finally{file_put_contents($side,$originalSide);}
        $out['native_window_gap']='HOLD';$out['native_window_tamper']='HOLD';
        $out['state']='PASS_BOUNDED_REAL_NATIVE_WINDOWS';
        $out['sparse_scheduler_state']='NOT_REACHED_NATIVE_PREFIX_ONLY';
        // Distinct acceptance track: not a PASS for sparse OCR or full PDF.
    }else{
    if($q['qualification']['candidate_fragment_count']<1||$q['qualification']['physical_pages']<2
        ||$q['fragment_count']!==0||$q['download_authorized']!==false||$q['extraction_authorized']!==false
        ||$q['qualification']['parent_bundle_id']!==$parent||$id===$parent)
        throw new RuntimeException('QA_QUALIFICATION_SCOPE_HOLD');
    $recovery=$q['qualification']['sparse_recovery']??[];
    $plan=$recovery['plan']??[];
    $observations=$recovery['attempts']??[];
    $recovered=array_values(array_filter($observations,static fn($v)=>($v['state']??null)==='OCR_CANDIDATE_ONLY'
        &&($v['candidate_fragment_count']??0)>0));
    $out['sparse_recovery_scope']=['physical_pages'=>$plan['physical_pages']??null,
        'native_only_pages'=>$plan['native_only_pages']??[],'selected_pages'=>$plan['selected_pages']??[],
        'deferred_pages'=>$plan['deferred_pages']??[],'nonempty_candidate_pages'=>array_column($recovered,'page'),
        'independent_semantic_reference'=>'NOT_ESTABLISHED','language_model_pin'=>'NOT_VERIFIED'];
    if(($plan['physical_pages']??null)!==$q['qualification']['physical_pages']
        ||count($plan['native_only_pages'])+count($plan['visual_review_queue'])!==$plan['physical_pages']
        ||count($observations)!==count($plan['selected_pages'])||!$recovered)
        throw new RuntimeException('QA_SPARSE_RECOVERY_CANDIDATE_HOLD');
    // Resume only pages that have not yet been attempted, using the already
    // scanned original and retained native catalogue. Preserve the first bundle.
    if(!$plan['deferred_pages'])throw new RuntimeException('QA_SPARSE_RESUME_NO_DEFERRED_SAMPLE_HOLD');
    $firstId=$id;$firstQualification=$q['qualification'];
    $next=$service->advanceRetainedSparseRecovery($root.'/archive',$firstId,2,$visual,134217728,80);
    if(($next['recovery_checkpoint']['action']??null)!=='BOUNDED_BATCH_ATTEMPTED')
        throw new RuntimeException('QA_SPARSE_STEP_HOLD');
    // A repeated stale request with no usable workers must not run OCR.
    $stale=$service->advanceRetainedSparseRecovery($root.'/archive',$firstId,2,[],134217728,80);
    if($stale['bundle_id']!==$next['bundle_id']
        ||($stale['recovery_checkpoint']['action']??null)!=='STALE_CHECKPOINT_RECONCILED_NO_OCR'
        ||$stale['qualification']!==$next['qualification'])
        throw new RuntimeException('QA_SPARSE_STALE_CHECKPOINT_HOLD');
    $out['stale_checkpoint']=$stale['recovery_checkpoint'];
    $chain=$next['qualification']['sparse_continuations']??[];
    $last=$chain[0]??[];
    if(count($chain)!==1||($last['predecessor_bundle_id']??null)!==$firstId
        ||($last['plan']['previously_attempted_pages']??null)!==$plan['selected_pages']
        ||($last['plan']['selected_pages']??null)!==array_slice($plan['deferred_pages'],0,2)
        ||array_intersect($plan['selected_pages'],$last['plan']['selected_pages'])
        ||$next['qualification']['sparse_recovery']!==$firstQualification['sparse_recovery']
        ||$next['qualification']['candidate_fragment_count']!==$firstQualification['candidate_fragment_count']
        ||$service->inspectDocument($root.'/archive',$firstId)['qualification']!==$firstQualification
        ||$next['source_sha256']!==$q['source_sha256']||$next['bundle_id']===$firstId
        ||$next['download_authorized']!==false||$next['extraction_authorized']!==false)
        throw new RuntimeException('QA_SPARSE_RESUME_HISTORY_HOLD');
    $out['sparse_resume']=['state'=>'RETAINED_DEFERRED_BATCH_OBSERVED','predecessor'=>$firstId,
        'bundle_id'=>$next['bundle_id'],'first_pages'=>$plan['selected_pages'],
        'next_pages'=>$last['plan']['selected_pages'],'remaining_pages'=>$last['plan']['deferred_pages'],
        'attempts'=>$last['attempts'],'native_reparsed'=>false,'network_used'=>false,
        'prior_bundle_unchanged'=>true,'independent_semantic_reference'=>'NOT_ESTABLISHED'];
    $q=$next;$id=$q['bundle_id'];
    $b=$with($root.'/backup',fn($reserve)=>$service->copyDocument($root.'/archive',$root.'/backup',$id,$reserve));
    $c=$with($root.'/restore',fn($reserve)=>$service->copyDocument($root.'/backup',$root.'/restore',$id,$reserve));
    if($b['bundle_id']!==$id||$c['bundle_id']!==$id||$c['qualification']!==$q['qualification']
        ||($b['security_scan_renewal']??null)!==$renewal||($c['security_scan_renewal']??null)!==$renewal
        ||hash_file('sha256',$root.'/restore/'.$id.'/source.pdf')!==$sha)
        throw new RuntimeException('QA_QUALIFICATION_RESTORE_HOLD');
    $with($root.'/restore',fn($reserve)=>$service->copyDocument($root.'/archive',$root.'/restore',$firstId,$reserve));
    if($service->retainedSparseHead($root.'/restore',$firstId)['bundle_id']!==$id)
        throw new RuntimeException('QA_SPARSE_RESTORED_HEAD_HOLD');
    $out['restored_stale_checkpoint']='MATCH_WITHOUT_CURSOR';
    // Exercise the actual scheduled service on an explicit disposable tenant.
    // Existing private namespace guard is reused; no owner configuration.
    $tenant='QA-SPARSE-ISOLATED';
    config(['pi.document_evidence.enabled'=>true,'pi.document_evidence.sparse_scheduled'=>true,
        'pi.document_evidence.sparse_worker_approved'=>true,'pi.document_evidence.sparse_tenant'=>$tenant,
        'pi.document_evidence.sparse_anchor'=>null,'pi.document_evidence.sparse_anchors'=>null,
        'pi.document_evidence.sparse_auto_admit'=>true,'pi.document_evidence.sparse_budget'=>2,
        'pi.document_evidence.archive_quota_bytes'=>134217728,'pi.document_evidence.warning_percent'=>80,
        'pi.document_evidence.sparse_workers'=>$visual]);
    $pilot=$service->tenantArchiveRoot($tenant,false,true);
    $with($pilot,fn($reserve)=>$service->copyDocument($root.'/archive',$pilot,$firstId,$reserve));
    $with($pilot,fn($reserve)=>$service->copyDocument($root.'/archive',$pilot,$id,$reserve));
    $tick=$service->scheduledSparseTick();
    $checkpoint=$tick['checkpoint']??[];
    if($tick['state']!=='TICK_OBSERVED'||($tick['admission']??null)!=='EXISTING_QUALIFIED_TENANT_ARCHIVES'
        ||($checkpoint['requested_head']??null)!==$id
        ||($checkpoint['action']??null)!=='BOUNDED_BATCH_ATTEMPTED'
        ||($checkpoint['deferred_pages']??null)!==array_slice($last['plan']['deferred_pages'],2)
        ||$checkpoint['network_used']!==false||$checkpoint['native_reparsed']!==false)
        throw new RuntimeException('QA_SPARSE_SCHEDULER_TICK_HOLD');
    $out['scheduled_tick']=$tick;
    config(['pi.document_evidence.sparse_scheduled'=>false,'pi.document_evidence.sparse_worker_approved'=>false]);
    if($service->scheduledSparseTick()['state']!=='DISABLED')throw new RuntimeException('QA_SPARSE_SCHEDULER_DISABLE_HOLD');
    $tamper=$root.'/restore/'.$id.'/bundle.json';
    file_put_contents($tamper,file_get_contents($tamper).' ');
    try{$service->inspectDocument($root.'/restore',$id);throw new RuntimeException('QA_TAMPER_NOT_HELD');}
    catch(RuntimeException $e){if($e->getMessage()!=='PI_ARCHIVE_HASH_HOLD')throw $e;}
    $out+=['retention_idempotence'=>'PASS','original_sha'=>'MATCH','logical_restore'=>'PASS','tamper'=>'HOLD',
        'network_after_acquisition'=>false,'independent_physical_dr'=>'NOT_ASSESSED'];
    $out['state']='PASS_BOUNDED_REAL_RETAIN_SCAN_NATIVE_CANDIDATE';
    }
    // Independent second official document; actual acquisition can be held by
    // the publisher. No alteration of the original qualification or owner.
    $secondary=null;$attempts=[];
    foreach(array_reverse($samples) as $sample){
        if($sample['sha']===$sha)continue;
        $s2=$sample['seed'];$u2=$sample['url'];$h2=$sample['sha'];
        try{
            $discovery->run($s2,false,1);$f2=$frontier->load($disk,$s2);$found=false;
            foreach($f2['items'] as &$item){
                if($item['kind']==='DOCUMENT'&&$item['url']===$u2&&$item['status']==='PENDING'&&$item['next_at']<=time()){$found=true;continue;}
                if($item['status']==='PENDING')$item['next_at']=time()+86400;
            }unset($item);
            if(!$found){$attempts[]=['seed'=>$s2,'state'=>'SOURCE_NOT_READY_HOLD'];continue;}
            $frontier->save($disk,$f2);$r2=$discovery->run($s2,true,1);
            $m2=array_values(array_filter($r2['downloads'],static fn($d)=>($d['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'
                &&($d['sha256']??null)===$h2&&($d['final_url']??null)===$u2
                &&($d['public_source_policy']['classification']??null)==='PUBLIC_OFFICIAL_INTERNAL_USE'));
            if(count($m2)===1){$secondary=['seed'=>$s2,'sha'=>$h2,'receipt'=>$m2[0]['observation_receipt_path']];break;}
            $attempts[]=['seed'=>$s2,'state'=>'SECONDARY_SOURCE_HELD'];
        }catch(RuntimeException|\JsonException $e){$attempts[]=['seed'=>$s2,'state'=>'SECONDARY_SOURCE_HELD'];}
    }
    if($secondary===null)$out['multi_document_recovery']=['state'=>'HOLD_SECONDARY_OFFICIAL_SOURCE_UNAVAILABLE','attempts'=>$attempts];
    else{
        $tenant2='QA-MULTI-RECOVERY';$pilot2=$service->tenantArchiveRoot($tenant2,false,true);
        // Select the lexicographically earlier SHA as the exhausted one,
        // ensuring the scheduler actually traverses the held item first.
        $pairs=[['sha'=>$sha,'receipt'=>$obs],$secondary];
        usort($pairs,static fn($a,$b)=>strcmp($a['sha'],$b['sha']));
        $ids=[];
        foreach($pairs as $pair){
            $v=$with($pilot2,fn($reserve)=>$service->archiveRetainedPublicOriginal($pilot2,$pair['receipt'],$disk,$reserve));
            $ids[$pair['sha']]=$v['bundle_id'];
        }
        config(['pi.document_evidence.qualification_scheduled'=>true,'pi.document_evidence.qualification_tenant'=>$tenant2,
            'pi.document_evidence.retention_auto_admit'=>false,'pi.document_evidence.retention_history_enabled'=>false]);
        $blocked=$pairs[0]['sha'];$ready=$pairs[1]['sha'];
        $key2='pi:retained-qualification:'.hash('sha256',$tenant2."\0".strtoupper($blocked));
        // Controlled prior exhaustion (not three actual crashes).
        $cache->forever($key2,['attempts'=>3,'next_at'=>0,'terminal'=>true,'reason'=>'PI_ARCHIVE_WORKER_TIMEOUT_HOLD']);
        $tick=$service->scheduledQualificationTick();
        if(($tick['state']??null)!=='TICK_OBSERVED'||($tick['source_sha256']??null)!==strtoupper($ready)
            ||($tick['parent_bundle_id']??null)!==$ids[$ready]||($tick['queue'][0]['state']??null)!=='HOLD'
            ||($tick['queue'][0]['attempts']??null)!==3)
            throw new RuntimeException('QA_MULTI_DOCUMENT_ISOLATION_HOLD');
        $cache->forget($key2);$repeat=$service->scheduledQualificationTick();
        if(($repeat['state']??null)!=='HOLD'||($repeat['queue'][0]['attempts']??null)!==3
            ||($repeat['queue'][1]['state']??null)!=='ALREADY_QUALIFIED')
            throw new RuntimeException('QA_MULTI_DOCUMENT_EXHAUSTION_REPLAY_HOLD');
        $out['multi_document_recovery']=['state'=>'PASS_REAL_INDEPENDENT_DOCUMENT_WITH_CONTROLLED_EXHAUSTION',
            'secondary_seed'=>$secondary['seed'],'blocked_sha256'=>$blocked,'qualified_sha256'=>$ready,
            'actual_worker_qualified_bundle'=>$tick['qualified_bundle_id'],'blocked_attempts'=>3,
            'cache_eviction'=>'PRESERVED_EXHAUSTION','repeat'=>'NO_REPARSE','actual_crashes'=>false,'attempts'=>$attempts];
        config(['pi.document_evidence.qualification_scheduled'=>false]);
    }
}catch(Throwable $e){
    $out['state']='HOLD';$out['reason']=preg_match('/\A[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED_QUALIFICATION_HOLD';
    $out['exception_class']=get_class($e);
}finally{
    $bytes=json_encode($out,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    if(file_put_contents($receiptFile,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('QA_RECEIPT_WRITE_HOLD');
    echo $bytes;
}
exit(in_array($out['state'],['PASS_BOUNDED_REAL_RETAIN_SCAN_NATIVE_CANDIDATE','PASS_BOUNDED_REAL_NATIVE_WINDOWS'],true)?0:3);
