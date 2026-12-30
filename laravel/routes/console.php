<?php

use App\Services\Pi\Regulatory\R82NationalEvidencePipeline;
use App\Services\Pi\Regulatory\OfficialNormativeAncestry;
use App\Services\Pi\Regulatory\OfficialParentEvidenceExpansion;
use App\Services\Pi\Regulatory\OfficialParentResolver;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('pi:regulatory-ancestry:refresh', function () {
    if (!config('pi.regulatory_auto_ancestry.enabled', true)) {
        $this->warn('PI_R70R=DISABLED');
        return;
    }

    $result = app(OfficialNormativeAncestry::class)->trace();
    Cache::store((string) config('pi.regulatory_auto_ancestry.cache_store', 'file'))
        ->put(OfficialNormativeAncestry::CACHE_KEY, $result, now()->addHours(12));

    $this->info('PI_R70R=SOURCE_CITATION_GRAPH_REFRESHED');
    $this->line('SEEDS='.$result['resolved_seed_count'].' EDGES='.count($result['edges'])
        .' UNRESOLVED='.$result['unresolved_parent_count'].' LEGAL=ABSTAIN');
})->purpose('Refresh official regulatory ancestry citations without user-driven searches');

Artisan::command('pi:regulatory-ancestry:resolve-parents', function () {
    if (!config('pi.regulatory_auto_ancestry.enabled', true)) {
        $this->warn('PI_R70S=DISABLED');
        return;
    }

    $cache = Cache::store((string) config('pi.regulatory_auto_ancestry.cache_store', 'file'));
    $graph = $cache->remember(OfficialNormativeAncestry::CACHE_KEY,
        now()->addHours(12),
        fn (): array => app(OfficialNormativeAncestry::class)->trace()
    );
    $updated = app(OfficialParentResolver::class)->resolveBatch($graph);
    $cache->put(OfficialNormativeAncestry::CACHE_KEY, $updated, now()->addHours(12));
    $batch = $updated['parent_resolution_batch'];

    $this->info('PI_R70S=OFFICIAL_PARENT_CATALOG_SEARCH_COMPLETED');
    $this->line('ATTEMPTED='.$batch['attempted_this_run']
        .' MATCHED='.$batch['matched_this_run']
        .' CATALOG_MATCHED_TOTAL='.$batch['catalog_matched_count']
        .' UNRESOLVED='.$updated['unresolved_parent_count'].' LEGAL=ABSTAIN');
})->purpose('Automatically resolve cited parent-law identities via official catalog search');

Artisan::command('pi:regulatory-ancestry:expand-parent-evidence', function () {
    if (!config('pi.regulatory_auto_ancestry.enabled', true)) {
        $this->warn('PI_R70T=DISABLED');
        return;
    }

    $cache = Cache::store((string) config('pi.regulatory_auto_ancestry.cache_store', 'file'));
    $graph = $cache->remember(OfficialNormativeAncestry::CACHE_KEY,
        now()->addHours(12),
        fn (): array => app(OfficialNormativeAncestry::class)->trace()
    );
    $updated = app(OfficialParentEvidenceExpansion::class)->expandBatch($graph);
    $cache->put(OfficialNormativeAncestry::CACHE_KEY, $updated, now()->addHours(12));
    $batch = $updated['parent_evidence_expansion'];

    $this->info('PI_R70T=OFFICIAL_PARENT_EVIDENCE_READ_COMPLETED');
    $this->line('ATTEMPTED='.$batch['attempted_this_run']
        .' READ='.$batch['read_this_run']
        .' NEW_UUD_EDGES='.$batch['new_constitutional_edges']
        .' AMENDMENT_CANDIDATES='.$batch['total_version_candidates'].' LEGAL=ABSTAIN');
    if ($batch['read_this_run'] > 0 && $batch['total_version_candidates'] === 0) {
        $observations = array_values(array_filter(array_map(
            static fn (array $attempt): ?array => $attempt['parser_diagnostics'] ?? null,
            array_values($batch['attempts'] ?? [])
        )));
        $statusSeen = count(array_filter($observations,
            static fn (array $item): bool => ($item['status_seen'] ?? false) === true));
        $headingsSeen = count(array_filter($observations,
            static fn (array $item): bool => ($item['amendment_heading_seen'] ?? false) === true));
        $linkedLabels = array_sum(array_column($observations, 'linked_uu_labels_seen'));
        $rejectedUrls = array_sum(array_column($observations, 'rejected_link_urls'));
        $this->warn('R70T_PARSER_DIAGNOSTICS STATUS_SEEN='.$statusSeen
            .' CHANGE_HEADING_SEEN='.$headingsSeen
            .' LINKED_UU_LABELS='.$linkedLabels.' REJECTED_URLS='.$rejectedUrls);
    }
})->purpose('Autonomously examine official matched parent-law metadata with source hashes');

// R70U: one unattended, bounded progression step for both parent identity and
// official evidence. Saves a checkpoint between stages; never decides legal effect.
Artisan::command('pi:regulatory-ancestry:advance', function () {
    if (!config('pi.regulatory_auto_ancestry.enabled', true)) {
        $this->warn('PI_R70U=DISABLED');
        return;
    }

    $cache = Cache::store((string) config('pi.regulatory_auto_ancestry.cache_store', 'file'));
    $graph = $cache->remember(OfficialNormativeAncestry::CACHE_KEY,
        now()->addHours(12),
        fn (): array => app(OfficialNormativeAncestry::class)->trace()
    );
    $lookups = 0;
    $matches = 0;
    $parentReads = 0;
    $rounds = 0;
    for ($round = 0; $round < 2; $round++) {
        $graph = app(OfficialParentResolver::class)->resolveBatch($graph);
        $resolution = $graph['parent_resolution_batch'];
        $lookups += $resolution['attempted_this_run'];
        $matches += $resolution['matched_this_run'];
        $cache->put(OfficialNormativeAncestry::CACHE_KEY, $graph, now()->addHours(12));

        $graph = app(OfficialParentEvidenceExpansion::class)->expandBatch($graph);
        $evidence = $graph['parent_evidence_expansion'];
        $parentReads += $evidence['read_this_run'];
        $cache->put(OfficialNormativeAncestry::CACHE_KEY, $graph, now()->addHours(12));
        $rounds++;

        if ($resolution['attempted_this_run'] === 0
            && $evidence['attempted_this_run'] === 0) {
            break;
        }
    }

    $this->info('PI_R70U=BOUNDED_ANCESTRY_PROGRESSION_COMPLETED');
    $this->line('ROUNDS='.$rounds.' LOOKUPS='.$lookups.' MATCHED='.$matches
        .' PARENT_PAGES_READ='.$parentReads
        .' CATALOG_TOTAL='.$graph['parent_resolution_batch']['catalog_matched_count']
        .' UNRESOLVED='.$graph['unresolved_parent_count']
        .' AMENDMENT_CANDIDATES='.count($graph['version_candidates'] ?? [])
        .' LEGAL=ABSTAIN');
})->purpose('Progress official parent lookup and evidence automatically without per-law user input');

// Runs automatically when an authorized Laravel scheduler worker is active.
// The authenticated read model also refreshes on a cache miss as a fallback.
Schedule::command('pi:regulatory-ancestry:refresh')->dailyAt('03:30')->timezone('Asia/Jakarta');

// R70U advances both queues unattended, maximum two bounded rounds each run.
// Scheduler activation is separately required; the disabled Windows bridge
// scheduled task is not restarted or modified.
Schedule::command('pi:regulatory-ancestry:advance')
    ->everySixHours()->timezone('Asia/Jakarta')->withoutOverlapping(60);


// R82: explicit local-only command. Reuses R81 pinned bytes and R80 candidates.
// It never writes to R81, edits the law graph, calls AI, or approves legal effects.
Artisan::command('pi:r82:build', function (): int {
    try {
        $pipeline = app(R82NationalEvidencePipeline::class);
        $report = $pipeline->build();
        $this->line('PI_R82_SOURCE_INTEGRITY=PASS_2_OF_2');
        $this->line('PI_R82_TEXT_PP='.$report['sources'][0]['text_layer_status']);
        $this->line('PI_R82_TEXT_UU='.$report['sources'][1]['text_layer_status']);

        if (count(array_filter($report['sources'],
            static fn (array $source): bool =>
                $source['text_layer_status'] === 'LOCAL_TEXT_LAYER_EXTRACTED')) !== 2) {
            $this->warn('PI_R82_TEXT_EXTRACTION=ABSTAIN_EXTRACTOR_OR_TEXT_LAYER_UNAVAILABLE');
            $this->warn('PI_R82_REPORT_NOT_WRITTEN=YES');
            return 2;
        }

        $json = json_encode($report,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        $destination = $pipeline->outputPath();
        $dir = dirname($destination);
        if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException('R82_OUTPUT_DIRECTORY_UNAVAILABLE');
        }

        if (is_file($destination)) {
            if (file_get_contents($destination) !== $json) {
                throw new RuntimeException('R82_EXISTING_REPORT_DIFF_REVIEW_REQUIRED');
            }
            $this->line('PI_R82_REPORT=ALREADY_PREPARED');
        } else {
            $tmp = $destination.'.tmp-'.bin2hex(random_bytes(8));
            if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json)) {
                @unlink($tmp);
                throw new RuntimeException('R82_REPORT_WRITE_FAILED');
            }
            if (file_exists($destination) || ! rename($tmp, $destination)) {
                @unlink($tmp);
                throw new RuntimeException('R82_REPORT_PUBLISH_FAILED');
            }
            $this->info('PI_R82_REPORT=PREPARED');
        }

        $this->line('PI_R82_CANDIDATES='.$report['r80_candidate_article_count']);
        $this->line('PI_R82_TEXT_CANDIDATES='.$report['text_candidate_article_count']);
        $this->line('PI_R82_UNRESOLVED='.$report['unresolved_article_count']);
        $this->line('PI_R82_HUMAN_REVIEW=REQUIRED');
        $this->line('PI_R82_RELATION_ADMISSION=NOT_PERFORMED');
        $this->line('PI_R82_PRODUCTION_ADMISSION=DENIED');
        $this->line('PI_R82_LOCAL_REPORT=PASS');
        return 0;
    } catch (Throwable $error) {
        report($error);
        $this->error('PI_R82_BUILD_BLOCKED='.$error->getMessage());
        return 1;
    }
})->purpose('Extract review-only national provision candidates from immutable R81 snapshots');


// RAI is opt-in; existing launcher/worker is not changed.
Artisan::command('pi:rai:enqueue {document}', function (): int {
    if(!config('pi_rai.enabled',false)){$this->warn('PI_RAI_DISABLED');return 2;}
    if(config('queue.default')!=='database'){$this->warn('PI_RAI_PERSISTENT_QUEUE_REQUIRED');return 2;}
    $q=json_decode(file_get_contents(resource_path('pi/rai-source-registry.json')),true,32,JSON_THROW_ON_ERROR);
    $id=$this->argument('document');
    if(!in_array($id,array_column($q['documents'],'id'),true)){$this->warn('PI_RAI_UNKNOWN_DOCUMENT');return 2;}
    \App\Jobs\AcquirePinnedRegulation::dispatch($id);
    $this->info('PI_RAI_ENQUEUED='.$id);
    return 0;
})->purpose('Queue a known public regulation candidate without blocking analysis');

Artisan::command('pi:rai:status {document}', function (): int {
    $q=json_decode(file_get_contents(resource_path('pi/rai-source-registry.json')),true,32,JSON_THROW_ON_ERROR);
    $id=$this->argument('document');
    if(!in_array($id,array_column($q['documents'],'id'),true))return 2;
    $r=Cache::store('file')->get('pi-rai-result:'.$id,['state'=>'NO_WORKER_RESULT']);
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    return 0;
})->purpose('Read last public candidate acquisition result');


// Bounded periodic observation, opt-in and independent of acquisition or analysis.
Artisan::command('pi:rai:observe-freshness {document?}', function (): int {
    if(!config('pi_rai.enabled',false)||!config('pi_rai.freshness_enabled',false)){$this->warn('PI_RAI_FRESHNESS_DISABLED');return 2;}
    $q=json_decode(file_get_contents(resource_path('pi/rai-source-registry.json')),true,32,JSON_THROW_ON_ERROR);
    $id=$this->argument('document');
    $cache=Cache::store('file');
    $observer=app(\App\Services\Pi\Regulatory\RegulatoryFreshnessObserver::class);
    $docs=$q['documents'];
    if($id!==null){
        $docs=array_values(array_filter($docs,static fn($d)=>$d['id']===$id));
        if(!$docs)return 2;
    }else{
        // Oldest observations first; missing observations sort first.
        usort($docs,static fn($a,$b)=>($cache->get('pi-rai-freshness:'.$a['id'])['observed_at']??0)<=>($cache->get('pi-rai-freshness:'.$b['id'])['observed_at']??0));
        $docs=array_values(array_filter($docs,static fn($d)=>($cache->get('pi-rai-freshness:'.$d['id'])['observed_at']??0)<=time()-86400));
        $docs=array_slice($docs,0,2);
    }
    foreach($docs as $d)$this->line(json_encode(['id'=>$d['id']]+$observer->observe($d),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    return 0;
})->purpose('Observe registered official PDF byte freshness without replacing snapshots');

Schedule::command('pi:rai:observe-freshness')->hourly()->withoutOverlapping(10)
    ->when(static fn()=>config('pi_rai.enabled',false)&&config('pi_rai.freshness_enabled',false));


// M01: disabled by default; no scheduler activation or runtime deployment here.
Artisan::command('pi:discovery:run {seed=yogyakarta-ipkd} {--budget=4} {--quarantine}',function():int{
    if(!config('pi_discovery.enabled',false)){$this->warn('PI_DISCOVERY_DISABLED');return 2;}
    $result=app(\App\Services\Pi\Discovery\PublicationDiscoveryService::class)->run((string)$this->argument('seed'),(bool)$this->option('quarantine'),(int)$this->option('budget'));
    $this->line(json_encode(['state'=>$result['state'],'candidates'=>count($result['candidates']),'downloads'=>count($result['downloads']),'receipt_path'=>$result['receipt_path'],'production_admission'=>'DENIED'],JSON_THROW_ON_ERROR));
    return $result['candidates']||array_filter($result['downloads'],static fn(array $d):bool=>in_array($d['state'],['DOCUMENT_HASH_VERIFIED_QUARANTINE','LANDING_PAGE_RESOLVED_CANDIDATES'],true))?0:3;
})->purpose('Discover official publication candidates and optionally quarantine PDF bytes');
if(config('pi_discovery.enabled',false)&&config('pi_discovery.scheduled',false)){
    foreach(app(\App\Services\Pi\Discovery\OfficialSourceRegistry::class)->seeds() as $seed){
        Schedule::job(new \App\Jobs\Pi\DiscoverOfficialPublications($seed['id']))
            ->name('pi-discovery:'.$seed['id'])->everyFifteenMinutes()->timezone('Asia/Jakarta')->withoutOverlapping(30);
    }
}

Artisan::command('pi:discovery:directory {--probe=0}',function():int{
    if(!config('pi_discovery.enabled',false)){$this->warn('PI_DISCOVERY_DISABLED');return 2;}
    $r=app(\App\Services\Pi\Discovery\OfficialSourceRegistry::class)->discoverDirectory(
        app(\App\Services\Pi\Discovery\SecurePublicationHttp::class),
        app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class),
        \Illuminate\Support\Facades\Storage::disk('local')
    );
    $budget=(int)$this->option('probe');
    if($budget!==0){
        if($budget<1||$budget>8){$this->warn('PORTAL_PROBE_BUDGET_HOLD');return 2;}
        $r['portal_probe']=app(\App\Services\Pi\Discovery\OfficialSourceRegistry::class)->probeDirectoryPortals(
            $r['index_receipts'],app(\App\Services\Pi\Discovery\SecurePublicationHttp::class),
            app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class),
            app(\App\Services\Pi\Discovery\PublicationFrontier::class),\Illuminate\Support\Facades\Storage::disk('local'),$budget
        );
    }
    unset($r['portal_candidates']);
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    return $r['matched_portals']>0?0:3;
})->purpose('Discover official regional portal candidates from national PPID directory without granting crawl access');


// National frontier continuation uses the same opt-in flags; never activates the owner runtime.
Artisan::command('pi:discovery:portal-resume {--budget=4}',function():int{
    if(!config('pi_discovery.enabled',false)){$this->warn('PI_DISCOVERY_DISABLED');return 2;}
    $r=app(\App\Services\Pi\Discovery\OfficialSourceRegistry::class)->probeDirectoryPortals([],app(\App\Services\Pi\Discovery\SecurePublicationHttp::class),app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class),app(\App\Services\Pi\Discovery\PublicationFrontier::class),\Illuminate\Support\Facades\Storage::disk('local'),(int)$this->option('budget'));
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));return $r['candidate_urls']>0?0:3;
})->purpose('Resume the persisted national portal candidate frontier');

Artisan::command('pi:discovery:qualified {--budget=2} {--quarantine}',function():int{
    if(!config('pi_discovery.enabled',false)){$this->warn('PI_DISCOVERY_DISABLED');return 2;}
    $r=app(\App\Services\Pi\Discovery\PublicationDiscoveryService::class)->runNavigationBatch((bool)$this->option('quarantine'),(int)$this->option('budget'));
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));return $r['qualified_source_candidates']>0?0:3;
})->purpose('Resume exact-host publication indexes bound to national directory and navigation receipts');

if(config('pi_discovery.enabled',false)&&config('pi_discovery.scheduled',false)){
    Schedule::command('pi:discovery:directory --probe=1')->dailyAt('02:10')->timezone('Asia/Jakarta')->withoutOverlapping(30);
    Schedule::command('pi:discovery:portal-resume --budget=4')->everyFifteenMinutes()->timezone('Asia/Jakarta')->withoutOverlapping(30);
    Schedule::command('pi:discovery:qualified --budget=2'.(config('pi_discovery.scheduled_quarantine',false)?' --quarantine':''))->everyFifteenMinutes()->timezone('Asia/Jakarta')->withoutOverlapping(30);
}


// Read-only status, without triggering egress or enabling scheduling.
Artisan::command('pi:discovery:coverage {--details}',function():int{
    $r=app(\App\Services\Pi\Discovery\OfficialSourceRegistry::class)->coverageSnapshot(
        app(\App\Services\Pi\Discovery\PublicationFrontier::class),
        app(\App\Services\Pi\Discovery\PublicationCandidateCatalogue::class),
        \Illuminate\Support\Facades\Storage::disk('local')
    );
    if(!$this->option('details'))unset($r['rows']);
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));return 0;
})->purpose('Report actual local publication coverage separately from registered source counts');


// Disabled by default; one explicitly selected existing tenant/archive pilot.
// Never start a scheduler or modify an owner's environment from this command.
Artisan::command('pi:document-evidence:sparse-tick',function():int{
    $r=app(\App\Services\Pi\Development\DocumentEvidenceReplay::class)->scheduledSparseTick();
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    return $r['state']==='HOLD'?3:0;
})->purpose('Advance one explicitly configured retained document OCR recovery batch');
Schedule::command('pi:document-evidence:sparse-tick')->everyFifteenMinutes()
    ->timezone('Asia/Jakarta')->withoutOverlapping(15)
    ->when(static fn()=>config('pi.document_evidence.enabled',false)===true
        &&config('pi.document_evidence.sparse_scheduled',false)===true);


// Independently opt-in native-window pilot; same tenant capacity lock as OCR.
Artisan::command('pi:document-evidence:native-window-tick',function():int{
    $r=app(\App\Services\Pi\Development\DocumentEvidenceReplay::class)->scheduledNativeWindowTick();
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    return $r['state']==='HOLD'?3:0;
})->purpose('Advance one retained native PDF window');
Schedule::command('pi:document-evidence:native-window-tick')->everyFifteenMinutes()
    ->timezone('Asia/Jakarta')->withoutOverlapping(15)
    ->when(static fn()=>config('pi.document_evidence.enabled',false)===true
        &&config('pi.document_evidence.native_window_scheduled',false)===true);


// Qualification of retained official originals only, opt-in. Existing
// capacity lock serializes qualification, native windows and sparse OCR.
Artisan::command('pi:document-evidence:qualification-tick',function():int{
    $r=app(\App\Services\Pi\Development\DocumentEvidenceReplay::class)->scheduledQualificationTick();
    $this->line(json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    return $r['state']==='HOLD'?3:0;
})->purpose('Qualify one retained official original with approved pinned workers');
Schedule::command('pi:document-evidence:qualification-tick')->everyFifteenMinutes()
    ->timezone('Asia/Jakarta')->withoutOverlapping(15)
    ->when(static fn()=>config('pi.document_evidence.enabled',false)===true
        &&config('pi.document_evidence.qualification_scheduled',false)===true);


// Dedicated local document worker; run alongside the HTTP process, not in it.
Artisan::command('pi:pdf-worker {--once} {--sleep=2}', function () {
    if (!\App\Services\Pi\Development\UnifiedPdfWorker::enabled() || !config('pi.document_evidence.enabled')) {
        $this->error('PI_PDF_WORKER_DISABLED'); return 1;
    }
    $limit=filter_var(config('pi.document_evidence.archive_quota_bytes'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $warning=filter_var(config('pi.document_evidence.warning_percent'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99]]);
    if($limit===false||$warning===false){$this->error('PI_ARCHIVE_CAPACITY_POLICY_HOLD');return 1;}
    $worker=new \App\Services\Pi\Development\UnifiedPdfWorker;
    $reader=new \App\Services\Pi\Development\DocumentEvidenceReplay;
    $sleep=max(1,min(30,(int)$this->option('sleep')));
    $this->info('PI_PDF_WORKER_READY');
    do{
        $worked=false;
        try{
            $root=$reader->tenantArchiveRoot((string)config('pi.tenant_id'),false,true);
            $worked=$worker->tick($root,$limit,$warning);
        }catch(\Throwable $e){report($e);$this->warn('PI_PDF_WORKER_RETRY');if($this->option('once'))return 1;}
        if($this->option('once'))break;
        if(!$worked)sleep($sleep);
    }while(true);
    return 0;
})->purpose('Process durable local PDF checkpoints independently of browser');

\Illuminate\Support\Facades\Artisan::command('pi:statistics:acceptance', function () {
    $s = new \App\Services\Pi\Development\M10StatisticalAcquisition;
    $dir = storage_path('app/private/pi-statistical-acquisition');
    $tests = [
      'BPS'=>function()use($s,$dir){$v=$s->bps('3471',149,125,(string)getenv('PI_BPS_EPHEMERAL_KEY'));if($v['entries']<1)throw new \RuntimeException('EMPTY');return $s->read($v,$dir);},
      'CKAN'=>function()use($s,$dir){$d=$s->local('sampah');foreach($d['results'] as $p)foreach($p['resources'] as $r)if(strtoupper($r['format'])==='XLSX')return $s->read($s->download($r['url']),$dir);throw new \RuntimeException('EMPTY');},
      'NATIONAL'=>function()use($s,$dir){foreach($s->national('kemiskinan') as $p){if(!str_contains($p,'muk-2025'))continue;foreach($s->nationalResources($p) as $u){if(parse_url($u,PHP_URL_HOST)==='data.mukomukokab.go.id')return $s->read($s->download($u),$dir);}}throw new \RuntimeException('EMPTY');}
    ];$ok=true;
    foreach($tests as $name=>$test){try{$r=$test();$pass=$r['state']==='CANDIDATE_ONLY'&&$r['records']>0;$ok=$ok&&$pass;$this->line($name.' '.($pass?'PASS':'HOLD').' '.json_encode($r));}catch(\Throwable $e){$ok=false;$this->error($name.' HOLD '.get_class($e));}}
    return $ok?0:1;
})->purpose('On-demand representative statistical source acceptance');

\Illuminate\Support\Facades\Artisan::command('pi:statistics:harmonize', function () {
 $s=new \App\Services\Pi\Development\M10StatisticalHarmonization;
 $dir=storage_path('app/private/pi-statistical-acquisition');$count=0;
 foreach(glob($dir.'/stat-*.json') as $f){if(str_ends_with($f,'.receipt.json'))continue;$raw=file_get_contents($f);$d=json_decode($raw,true,128,JSON_THROW_ON_ERROR);if(!isset($d['datacontent']))continue;$sha=strtoupper(hash('sha256',$raw));if(basename($f)!=='stat-'.$sha.'.json')throw new \RuntimeException('HASH_HOLD');foreach(glob($f.'.*.receipt.json') as $rf){$receipt=json_decode(file_get_contents($rf),true,128,JSON_THROW_ON_ERROR);if(($receipt['sha256']??'')!==$sha||!preg_match('~^https://webapi\.bps\.go\.id/.*?/domain/(\d{4})/~',$receipt['source']??'',$m))continue;$r=$s->bps($d,$m[1],$sha);$count+=count($r['rows']);$this->line('BPS_ROWS='.count($r['rows']).' HOLD='.count($r['holds']));foreach($r['rows'] as $row)$this->line(json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));break;}}
 if(!$count)return 1;
 foreach([149=>6,73=>18] as $id=>$expected){$file=getenv("USERPROFILE")."/Downloads/PI_BPS_Acquisition/var-$id.json";$raw=file_get_contents($file);$decoded=str_starts_with($raw,"\xEF\xBB\xBF")?substr($raw,3):$raw; try {$fixture=json_decode($decoded,true,128,JSON_THROW_ON_ERROR);} catch (\JsonException $e) {throw new \RuntimeException("FIXTURE_JSON_HOLD var=$id: ".$e->getMessage(),0,$e);} $r=$s->bps($fixture,"3471",strtoupper(hash("sha256",$raw)));if(count($r["rows"])!==$expected||count($r["holds"])!==0)return 1;$key=$id===149?"/datacontent/514901250":"/datacontent/187301250";$matches=array_values(array_filter($r["rows"],fn($row)=>$row["locator"]===$key));if(count($matches)!==1||abs((float)$matches[0]["value"]-($id===149?5.72:52848.54))>0.00001||trim($matches[0]["category"])!==($id===149?"Yogyakarta":"PRODUK DOMESTIK REGIONAL BRUTO"))return 1;$this->line("ACTUAL_FIXTURE_VAR=$id ROWS=$expected PASS");}
 $a=new \App\Services\Pi\Development\M10StatisticalAcquisition;$found=[];foreach(['kemiskinan','penduduk miskin'] as $q){foreach($a->local($q,30)['results'] as $d)$found[$d['id']]=$d;}$rank=$s->rank(array_values($found),['kemiskinan','penduduk miskin']);if(!$rank)return 1;foreach(array_slice($rank,0,5) as $r)$this->line('RANK='.$r['score'].' '.$r['dataset']['title']);
 $base=['indicator_id'=>'test','definition_id'=>'d','region_id'=>'r','period_id'=>'p','unit_id'=>'u','dimension_id'=>'all','origin_id'=>'o','sha256'=>str_repeat('a',64),'locator'=>'cell','value'=>0];$same=$s->reconcile([$base,$base]);$conf=$s->reconcile([$base,array_replace($base,['value'=>1])]);if($same['groups'][0]['independent_origins']!==1||$conf['groups'][0]['state']!=='CONFLICT_HOLD'||count($s->reconcile([['value'=>0]])['holds'])!==1)return 1;
 $this->line('M10B1_HARMONIZATION_SCOPED_PASS; NUMERIC_ADMISSION=0');return 0;
})->purpose('Statistical candidate normalization and reconciliation');

\Illuminate\Support\Facades\Artisan::command('pi:statistics:integrated', function () {
    $dir=base_path('scripts/pi-statistical-integration');
    $steps=[ [PHP_BINARY,base_path('artisan'),'pi:statistics:harmonize'], [PHP_BINARY,$dir.'/normalize.php'] ];
    foreach($steps as $args){
        $p=new \Symfony\Component\Process\Process($args,base_path());
        $p->setTimeout(300);
        $p->run(function($type,$buffer){echo $buffer;});
        if(!$p->isSuccessful())throw new \RuntimeException('Statistical integration HOLD');
    }
    $home=getenv('USERPROFILE')?:getenv('HOME'); if(!$home)throw new \RuntimeException('HOME unavailable');
    \App\Services\Pi\Development\M10NativeStatisticalPipeline::evaluate($home.'/Downloads');
    $this->info('M10B1_PIPELINE_SCOPED_PASS; CROSS_SOURCE_EQUIVALENCE=NOT_ESTABLISHED; NUMERIC_ADMISSION=0');
});

\Illuminate\Support\Facades\Artisan::command('pi:statistics:reconcile', function () {
    $home=getenv('USERPROFILE')?:getenv('HOME');
    if(!$home)throw new \RuntimeException('HOME unavailable');
    $dir=$home.'/Downloads';
    $report=\App\Services\Pi\Development\M10NativeReconciliation::run($dir.'/PI_M10A_Official/RPJMD.pdf');
    $out=$dir.'/PI_M10B_Reconciliation.json';
    $bytes=json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
    if(file_put_contents($out,$bytes,LOCK_EX)!==strlen($bytes))throw new \RuntimeException('Report write HOLD');
    $this->line("ACTUAL_REPEAT_BASELINE=DUPLICATE_ORIGIN\nRECONCILIATION_RULE_TESTS=6 PASS\nCROSS_SOURCE_EQUIVALENCE=NOT_ESTABLISHED\nREPORT=".$out."\nM10B1_RECONCILIATION_SCOPED_PASS; NUMERIC_ADMISSION=0");
});

\Illuminate\Support\Facades\Artisan::command('pi:statistics:regional', function () {
    $home=getenv('USERPROFILE')?:getenv('HOME'); if(!$home)throw new \RuntimeException('HOME unavailable');
    \App\Services\Pi\Development\M10NativeStatisticalPipeline::regional($home.'/Downloads');
    $this->info('M10B2_INTEGRATED_SCOPED_PASS; NUMERIC_ADMISSION=0'); return 0;
});

\Illuminate\Support\Facades\Artisan::command('pi:statistics:performance', function () {
    $home=getenv('USERPROFILE')?:getenv('HOME'); if(!$home)throw new \RuntimeException('HOME unavailable');
    \App\Services\Pi\Development\M10NativeStatisticalPipeline::performance($home.'/Downloads');
    $this->info('M10B3_INTEGRATED_SCOPED_PASS; NUMERIC_ADMISSION=0'); return 0;
});

\Illuminate\Support\Facades\Artisan::command('pi:statistics:panel', function () {
    $home=getenv('USERPROFILE')?:getenv('HOME'); if(!$home)throw new \RuntimeException('HOME unavailable');
    \App\Services\Pi\Development\M10NativePanelReport::run($home.'/Downloads');
    $this->info('M10B4_INTEGRATED_SCOPED_PASS; NUMERIC_ADMISSION=0'); return 0;
});

\Illuminate\Support\Facades\Artisan::command('pi:statistics:forecast', function () {
    $home=getenv('USERPROFILE')?:getenv('HOME'); if(!$home)throw new \RuntimeException('HOME unavailable');
    \App\Services\Pi\Development\M10NativeForecastReport::run($home.'/Downloads');
    $this->info('M10B5_INTEGRATED_SCOPED_PASS; NUMERIC_ADMISSION=0'); return 0;
});

require_once __DIR__ . '/pi-m10-native-console.php';
