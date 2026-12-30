<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Services\Pi\Development\DocumentEvidenceReplay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Private tenant-scoped original+analysis snapshots. No reviewer or numeric admission. */
final class DocumentEvidenceArchiveController extends Controller
{
    private function root(Request $r,bool $backup=false,bool $create=false):string
    {
        abort_unless(config('pi.document_evidence.enabled',false)===true,503,'DOCUMENT_STORAGE_NOT_ENABLED');
        abort_unless(in_array($r->user()->role,['viewer','analyst','reviewer','institution_admin'],true),403);
        return (new DocumentEvidenceReplay)->tenantArchiveRoot((string)$r->user()->tenant_id,$backup,$create);
    }
    private function capacityPolicy(bool $backup=false):array
    {
        $limit=filter_var(config('pi.document_evidence.'.($backup?'backup_quota_bytes':'archive_quota_bytes')),
            FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $warning=filter_var(config('pi.document_evidence.warning_percent'),
            FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99]]);
        if($limit===false||$warning===false)throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        return [$limit,$warning];
    }
    public function store(Request $r,DocumentEvidenceReplay $s)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        $candidate=$r->file('file');
        $largeLimit=$candidate instanceof \Illuminate\Http\UploadedFile
            &&strtolower($candidate->getClientOriginalExtension())==='pdf'
            &&in_array($r->input('extraction_scope'),[null,'NATIVE_DEFAULT'],true)
            &&!$r->has('native_table_pages')
            ?\App\Services\Pi\Development\UnifiedPdfJob::largeIntakeLimit():0;
        $maxKb=max(20480,intdiv($largeLimit,1024));
        $v=$r->validate(['file'=>['required','file','max:'.$maxKb],'document_id'=>['required','regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D'],
            'extraction_scope'=>['nullable','in:NATIVE_DEFAULT,HTML_TABLES,PDF_NATIVE_TABLES,PDF_UNIFIED_SELECTED,PDF_UNIFIED_RANGE'],
            'native_table_pages'=>['sometimes','array','min:1','max:'.($r->input('extraction_scope')==='PDF_UNIFIED_RANGE'?16:4)],'native_table_pages.*'=>['required','integer','min:1','max:10000','distinct']]);
        $ext=strtolower($r->file('file')->getClientOriginalExtension());
        abort_unless(in_array($ext,['pdf','docx','xlsx','csv','tsv','json','xml','html','htm','txt'],true),422,'DOCUMENT_FORMAT_UNSUPPORTED');
        $scope=$v['extraction_scope']??'NATIVE_DEFAULT';
        abort_if($scope==='HTML_TABLES'&&!in_array($ext,['html','htm'],true),422,'DOCUMENT_SCOPE_INVALID');
        $selection=array_map('intval',$v['native_table_pages']??[]);
        abort_unless(array_is_list($selection)&&(in_array($scope,['PDF_NATIVE_TABLES','PDF_UNIFIED_SELECTED','PDF_UNIFIED_RANGE'],true)
            ?($ext==='pdf'&&count($selection)>0):!$selection),422,'DOCUMENT_SCOPE_INVALID');
        abort_if($scope==='PDF_UNIFIED_RANGE'&&(count($selection)<2||$selection!==range(min($selection),max($selection))),422,'DOCUMENT_RANGE_SCOPE_INVALID');
        abort_if(in_array($scope,['PDF_UNIFIED_SELECTED','PDF_UNIFIED_RANGE'],true)&&(!\App\Services\Pi\Development\UnifiedPdfWorker::enabled()||!\App\Services\Pi\Development\UnifiedPdfPersistentCatalogue::enabled()),503,'SELECTED_INDEX_WORKER_NOT_ENABLED');
        $largeIntake=$r->file('file')->getSize()>20*1024*1024;
        abort_if($largeIntake&&($largeLimit===0||$r->file('file')->getSize()>$largeLimit||$selection),422,'DOCUMENT_SIZE_OR_SCOPE_UNSUPPORTED');
        $uploadSha=strtoupper((string)hash_file('sha256',$r->file('file')->getRealPath()));
        $official=$ext==='pdf'?(new \App\Services\Pi\Discovery\OfficialSourceRegistry)->publicInternalUseDocument($uploadSha):null;
        // Existing account authorization permits ordinary local analysis.
        // Official-source classification remains derived from bytes, never
        // from a checkbox or a client-supplied source label.
        $pages=null;
        if($ext==='pdf'){
            try{$pages=(new \App\Services\Pi\Development\VisualDocumentEvidence)->pdfPageCount($r->file('file')->getRealPath());}
            catch(RuntimeException $e){
                $code=$e->getMessage()==='PI_PDF_METADATA_INVALID'?'PDF_METADATA_INVALID':'PDF_METADATA_ENGINE_UNAVAILABLE';
                return response()->json(['code'=>$code],$code==='PDF_METADATA_INVALID'?422:503);
            }
            abort_if($selection&&max($selection)>$pages,422,'DOCUMENT_PAGE_OUT_OF_RANGE');
            abort_if($official!==null&&$official['physical_pages']!==$pages,422,'DOCUMENT_SOURCE_METADATA_MISMATCH');
        }
        try{
            // Explicit experiment flag; legacy archives remain readable unchanged.
            if($r->boolean('m09_native_only')){abort_unless($ext==='pdf'&&$scope==='NATIVE_DEFAULT'&&!$selection&&!$largeIntake,422,'M09_NATIVE_SCOPE_INVALID');}else if($ext==='pdf'&&!in_array($scope,['PDF_UNIFIED_SELECTED','PDF_UNIFIED_RANGE'],true)&&getenv('PI_UNIFIED_PDF')==='true')$scope='PDF_UNIFIED';
            [$limit,$warning]=$this->capacityPolicy();
            $root=$this->root($r,false,true);$tmp=$root.DIRECTORY_SEPARATOR.'.upload-'.bin2hex(random_bytes(16)).'.'.$ext;
            $size=$r->file('file')->getSize();
            if(!is_int($size)||$size<0)throw new RuntimeException('PI_ARCHIVE_CAPACITY_SIZE_HOLD');
            $result=$s->withArchiveCapacity($root,$limit,$warning,$size,function(callable $reserve)use($r,$root,$tmp,$v,$s,$scope,$selection,$uploadSha,$pages,$largeIntake):array{
                try{
            $r->file('file')->move($root,basename($tmp));
            if(DIRECTORY_SEPARATOR!=='\\'&&!chmod($tmp,0600))throw new RuntimeException('PI_ARCHIVE_FILE_MODE_HOLD');
            if(strtoupper(hash_file('sha256',$tmp))!==$uploadSha)throw new RuntimeException('PI_ARCHIVE_UPLOAD_DRIFT_HOLD');
            if(in_array($scope,['PDF_UNIFIED_SELECTED','PDF_UNIFIED_RANGE'],true))
                return (new \App\Services\Pi\Development\UnifiedPdfJob)->start($root,$tmp,$v['document_id'],$uploadSha,$pages,$reserve,true,$selection,$scope==='PDF_UNIFIED_RANGE');
            if($scope==='PDF_UNIFIED'&&!$selection&&($pages>8||$largeIntake))
                return (new \App\Services\Pi\Development\UnifiedPdfJob)->start($root,$tmp,$v['document_id'],$uploadSha,$pages,$reserve,$largeIntake);
            return $s->archiveDocument($root,$tmp,$v['document_id'],$uploadSha,$pages,$reserve,$scope,$selection);
                }finally{if(is_file($tmp)&&!is_link($tmp))unlink($tmp);}
            });
            if(($result['schema']??null)==='PI_PDF_JOB_V1'&&\App\Services\Pi\Development\UnifiedPdfWorker::enabled())
                $result=(new \App\Services\Pi\Development\UnifiedPdfWorker)->request($root,$result['job_id'],'RUN');
            return response()->json($result,($result['schema']??null)==='PI_PDF_JOB_V1'?202:201)->header('Cache-Control','private, no-store');
        }catch(Throwable $e){report($e);$code=match($e->getMessage()){'PI_ARCHIVE_CAPACITY_LIMIT_HOLD'=>'DOCUMENT_STORAGE_FULL','PI_ARCHIVE_CAPACITY_BUSY_HOLD'=>'DOCUMENT_STORAGE_BUSY','PI_ARCHIVE_CAPACITY_POLICY_HOLD'=>'DOCUMENT_STORAGE_NOT_CONFIGURED',default=>'DOCUMENT_ARCHIVE_UNAVAILABLE'};return response()->json(['status'=>'HOLD','code'=>$code,'numeric_admission'=>0,'production_admission'=>'DENIED'],503);}
    }
    /** The input is only an immutable discovery receipt identifier. No URL, upload,
     * client source policy or raw path is accepted. Retention is not extraction.
     */
    public function retainOfficial(Request $r,DocumentEvidenceReplay $s)
    {
        abort_unless($r->user()->role==='institution_admin',403);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503,'DOCUMENT_STORAGE_NOT_ENABLED');
        $v=$r->validate(['observation_id'=>['required','string','regex:/\A[a-f0-9]{64}\z/D']]);
        try{
            [$limit,$warning]=$this->capacityPolicy();
            $disk=Storage::build(array_replace(config('filesystems.disks.local'),['lazy_root_creation'=>true]));
            $receipt='pi/discovery/observations/'.$v['observation_id'].'.json';
            // Verify before creating a tenant namespace; reverified inside capacity lock.
            (new \App\Services\Pi\Discovery\PublicationCandidateCatalogue)->verifiedPublicOriginal($receipt,$disk);
            $root=$this->root($r,false,true);
            $result=$s->withArchiveCapacity($root,$limit,$warning,0,
                fn(callable $reserve)=>$s->archiveRetainedPublicOriginal($root,$receipt,$disk,$reserve));
            return response()->json($result,201)->header('Cache-Control','private, no-store');
        }catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'OFFICIAL_ORIGINAL_RETENTION_HOLD',
            'extraction_authorized'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'],409);}
    }

    public function show(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        // Explicit selected same-tenant bundles only. No open-ended scan of
        // private archives and no arbitrary path or network inputs.
        $v=$r->validate(['reference_targets'=>['sometimes','required','array','min:1','max:2'],
            'reference_targets.*'=>['required','string','distinct','regex:/\A[A-F0-9]{64}\z/D']]);
        $ids=$v['reference_targets']??[];
        if(!array_is_list($ids)||in_array($id,$ids,true))return response()->json(['code'=>'REFERENCE_TARGET_SELECTION_HOLD'],422);
        try{
            $root=$this->root($r);
            $jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
            if($jobs->isIndependentArchive($root,$id)){
                if($ids||$r->boolean('references'))return response()->json(['code'=>'SEGMENTED_REFERENCE_SCOPE_HOLD'],409);
                return response()->json($jobs->independentReceipt($root,$id,$r->boolean('replay')))->header('Cache-Control','private, no-store');
            }
            $result=$s->inspectDocument($root,$id,$r->boolean('replay'));
            if(($result['state']??null)==='QUARANTINED_ORIGINAL_VERIFIED'){
                if($ids||$r->boolean('references'))return response()->json(['code'=>'DOCUMENT_QUARANTINE_ANALYSIS_HOLD'],409);
                return response()->json($result)->header('Cache-Control','private, no-store');
            }
            if($r->boolean('references')){
                // Read-only analysis of the verified tenant archive. Never
                // rewrite the immutable catalogue or request external data.
                $result['internal_table_references']=$result['format']==='pdf'
                    ?(new \App\Services\Pi\Development\PlanningNarrativeStructure)->tableReferences($result['catalogue'])
                    :['state'=>'FORMAT_SCOPE_HOLD','relations'=>[],'numeric_admission'=>0,'production_admission'=>'DENIED'];
            }
            if($ids){
                $held=static fn(string $code):array=>['state'=>$code,'relations'=>[],'numeric_admission'=>0,'production_admission'=>'DENIED'];
                $relations=$held('FORMAT_SCOPE_HOLD');
                if($result['format']==='pdf'){
                    // Bound aggregate decoded catalogue cost before opening the
                    // next manifest; retain the source response on analysis HOLD.
                    try{
                        $targets=[];$records=$result['fragment_count'];$seen=[$result['source_sha256']=>true];
                        if($records>20000)throw new RuntimeException('PI_ARCHIVE_REFERENCE_RESOURCE_HOLD');
                        $total=strlen(json_encode($result['catalogue'],JSON_THROW_ON_ERROR));
                        if($total>12000000)throw new RuntimeException('PI_ARCHIVE_REFERENCE_RESOURCE_HOLD');
                        foreach($ids as $target){
                            $b=$s->inspectDocument($root,$target);
                            if(($b['extraction_authorized']??true)===false)throw new RuntimeException('PI_ARCHIVE_REFERENCE_TARGET_HOLD');
                            if($b['format']!=='pdf'||isset($seen[$b['source_sha256']]))
                                throw new RuntimeException('PI_ARCHIVE_REFERENCE_TARGET_HOLD');
                            $records+=$b['fragment_count'];
                            $total+=strlen(json_encode($b['catalogue'],JSON_THROW_ON_ERROR));
                            if($records>20000||$total>12000000)
                                throw new RuntimeException('PI_ARCHIVE_REFERENCE_RESOURCE_HOLD');
                            $seen[$b['source_sha256']]=true;$targets[]=$b['catalogue'];unset($b);
                        }
                        $relations=(new \App\Services\Pi\Discovery\PublicationIdentityHints)->explicitReferences($result['catalogue'],$targets);
                        $relations['state']='CANDIDATES_ONLY';$relations['target_bundle_ids']=$ids;
                    }catch(RuntimeException|\JsonException $e){
                        // Same response for missing, foreign, tampered or
                        // unsupported targets; do not reveal other-tenant existence.
                        $relations=$held('REFERENCE_SCOPE_OR_TARGET_HOLD');
                    }
                }
                $result['cross_document_references']=$relations;
            }
            return response()->json($result)->header('Cache-Control','private, no-store');
        }
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_ARCHIVE_INTEGRITY_OR_ACCESS_HOLD','numeric_admission'=>0,'production_admission'=>'DENIED'],409);}
    }
    public function pdfJobs(Request $r)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503);
        try{
            $root=$this->root($r);
            return response()->json((new \App\Services\Pi\Development\UnifiedPdfJob)->inventory($root))->header('Cache-Control','private, no-store');
        }catch(RuntimeException $e){
            return response()->json(['code'=>'PDF_JOB_INVENTORY_UNAVAILABLE'],409);
        }
    }

    public function nativeTextIndex(Request $r,string $job)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        $v=$r->validate(['page'=>['sometimes','integer','min:1','max:10000'],'download'=>['sometimes','boolean']]);
        abort_if(isset($v['page'])&&$r->boolean('download'),422,'NATIVE_TEXT_INDEX_SCOPE');
        try{
            $root=$this->root($r);
            $result=(new \App\Services\Pi\Development\UnifiedPdfJob)->nativeTextIndex($root,$job,isset($v['page'])?(int)$v['page']:null);
            if($r->boolean('download'))
                return response()->download($root.DIRECTORY_SEPARATOR.'.pdf-job-'.$job.DIRECTORY_SEPARATOR.'native-text-index'.DIRECTORY_SEPARATOR.'pages.jsonl',
                    'native-text-candidate.jsonl',['Content-Type'=>'application/x-ndjson','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);
            return response()->json($result)->header('Cache-Control','private, no-store');
        }catch(Throwable $e){
            report($e);return response()->json(['code'=>'NATIVE_TEXT_INDEX_UNAVAILABLE_OR_INTEGRITY_HOLD','numeric_admission'=>0,'production_admission'=>'DENIED'],409)
                ->header('Cache-Control','private, no-store');
        }
    }

    /** Authenticated export of the committed structural prefix, not a semantic receipt. */
    public function structuralObservations(Request $r,string $job)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        $v=$r->validate(['download'=>['sometimes','boolean']]);
        try{
            $root=$this->root($r);
            $service=new \App\Services\Pi\Development\UnifiedPdfJob;
            $snapshot=$service->structuralSnapshot($root,$job);
            if(!$r->boolean('download'))return response()->json($snapshot)->header('Cache-Control','private, no-store');
            return response()->streamDownload(static function()use($service,$root,$job,$snapshot):void{
                // A complete stream has an independently checkable footer.
                // Do not append a success marker if a retained file changes.
                foreach($service->streamStructuralSnapshot($root,$job,$snapshot) as $line)echo $line;
            },'structural-observations.jsonl',['Content-Type'=>'application/x-ndjson',
                'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store','X-Accel-Buffering'=>'no']);
        }catch(Throwable $e){
            report($e);return response()->json(['code'=>'STRUCTURAL_OBSERVATIONS_UNAVAILABLE_OR_INTEGRITY_HOLD',
                'numeric_admission'=>0,'production_admission'=>'DENIED'],409)->header('Cache-Control','private, no-store');
        }
    }

    /** Derived candidates over an immutable prefix, never a published archive. */
    public function segmentedCatalogue(Request $r,string $job)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        $v=$r->validate(['query'=>['sometimes','required','string','max:256'],'limit'=>['sometimes','integer','min:1','max:100'],
            'download'=>['sometimes','boolean']]);
        abort_unless(isset($v['query'])!==$r->boolean('download'),422,'SEGMENTED_CATALOGUE_SCOPE');
        try{
            $root=$this->root($r);
            $service=new \App\Services\Pi\Development\UnifiedPdfJob;
            $snapshot=$service->structuralSnapshot($root,$job);
            if(isset($v['query']))
                return response()->json($service->searchCatalogueSnapshot($root,$job,$snapshot,$v['query'],(int)($v['limit']??25)))
                    ->header('Cache-Control','private, no-store');
            return response()->streamDownload(static function()use($service,$root,$job,$snapshot):void{
                foreach($service->streamCatalogueSnapshot($root,$job,$snapshot) as $line)echo $line;
            },'segmented-catalogue.jsonl',['Content-Type'=>'application/x-ndjson','X-Content-Type-Options'=>'nosniff',
                'Cache-Control'=>'private, no-store','X-Accel-Buffering'=>'no']);
        }catch(Throwable $e){
            report($e);return response()->json(['code'=>'SEGMENTED_CATALOGUE_UNAVAILABLE_OR_INTEGRITY_HOLD',
                'numeric_admission'=>0,'production_admission'=>'DENIED'],409)->header('Cache-Control','private, no-store');
        }
    }

    public function persistentDomainCandidates(Request $r,string $job)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        $v=$r->validate(['domain'=>['required','in:planning,fiscal,performance,nomenclature'],
            'offset'=>['sometimes','integer','min:0','max:10000000'],'limit'=>['sometimes','integer','min:1','max:100'],
            'snapshot_sha256'=>['sometimes','regex:/\A[A-F0-9]{64}\z/D']]);
        try{
            if(!\App\Services\Pi\Development\UnifiedPdfPersistentCatalogue::enabled())
                throw new \RuntimeException('PI_PERSISTENT_CATALOGUE_DISABLED');
            $root=$this->root($r);$service=new \App\Services\Pi\Development\UnifiedPdfJob;
            $snapshot=$service->structuralSnapshot($root,$job);
            $result=(new \App\Services\Pi\Development\UnifiedPdfPersistentCatalogue)->domainCandidates(
                $root,$job,$snapshot,$v['domain'],(int)($v['offset']??0),(int)($v['limit']??25));
            if($result===null||isset($v['snapshot_sha256'])&&$v['snapshot_sha256']!==$result['snapshot_sha256'])
                return response()->json(['code'=>'PERSISTENT_DOMAIN_PREFIX_NOT_READY_OR_CHANGED'],409)->header('Cache-Control','private, no-store');
            return response()->json($result)->header('Cache-Control','private, no-store');
        }catch(Throwable $e){
            report($e);return response()->json(['code'=>'PERSISTENT_DOMAIN_UNAVAILABLE_OR_INTEGRITY_HOLD',
                'numeric_admission'=>0,'production_admission'=>'DENIED'],409)->header('Cache-Control','private, no-store');
        }
    }

    public function pdfJob(Request $r,DocumentEvidenceReplay $s,string $job)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        try{
            $root=$this->root($r);$service=new \App\Services\Pi\Development\UnifiedPdfJob;
            if(\App\Services\Pi\Development\UnifiedPdfWorker::enabled()){
                $worker=new \App\Services\Pi\Development\UnifiedPdfWorker;
                if($r->isMethod('get'))$result=$worker->status($root,$job);
                else{
                    $v=$r->validate(['action'=>['nullable','in:resume,pause']]);
                    $result=$worker->request($root,$job,($v['action']??'resume')==='pause'?'PAUSED':'RUN');
                }
                if(isset($result['bundle_id']))$result=$service->completedReceipt($root,$job);
                return response()->json($result,($result['schema']??null)==='PI_PDF_JOB_V1'?202:200)->header('Cache-Control','private, no-store');
            }
            if($r->isMethod('get'))return response()->json($service->state($root,$job))->header('Cache-Control','private, no-store');
            [$limit,$warning]=$this->capacityPolicy();
            $result=$s->withArchiveCapacity($root,$limit,$warning,0,fn(callable $reserve)=>$service->advance($root,$job,$reserve));
            return response()->json($result,($result['schema']??null)==='PI_PDF_JOB_V1'?202:200)->header('Cache-Control','private, no-store');
        }catch(Throwable $e){
            report($e);
            return response()->json(['code'=>'PDF_JOB_RETRY_REQUIRED','job_id'=>$job,'message'=>'Pemrosesan terhenti. Lanjutkan dari halaman terakhir yang tersimpan.'],503);
        }
    }

    public function workspace(Request $r)
    {
        $v=$r->validate(['workspace'=>['required','in:regulatory,planning,fiscal,control,evaluation,superior']]);
        // Authorization is not an integrity error. Keep HTTP 403 outside
        // the legacy RuntimeException-to-409 archive read handler.
        if($r->has('job')||$r->has('archive'))abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        try{
            return response()->json((new \App\Services\Pi\Development\UnifiedWorkspaceEvidence)->read($r,$v['workspace']))
                ->header('Cache-Control','private, no-store');
        }catch(RuntimeException $e){
            report($e);return response()->json(['code'=>'UNIFIED_WORKSPACE_EVIDENCE_UNAVAILABLE'],409);
        }
    }

    public function backup(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        abort_unless($r->user()->role==='institution_admin',403);
        try{
            [$limit,$warning]=$this->capacityPolicy(true);$source=$this->root($r);
            // Verify before creating destination namespaces. copyDocument
            // independently rechecks integrity before copying staged bytes.
            $jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
            if($jobs->isIndependentArchive($source,$id)){
                $jobs->independentReceipt($source,$id);
                $destination=$this->root($r,true,true);
                return response()->json($s->withArchiveCapacity($destination,$limit,$warning,0,
                    fn(callable $reserve)=>$jobs->copyIndependentArchive($source,$destination,$id,$reserve)))->header('Cache-Control','private, no-store');
            }
            $s->inspectDocument($source,$id);$destination=$this->root($r,true,true);
            return response()->json($s->withArchiveCapacity($destination,$limit,$warning,0,
                fn(callable $reserve)=>$s->copyDocument($source,$destination,$id,$reserve)))->header('Cache-Control','private, no-store');
        }
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_BACKUP_HOLD'],409);}
    }

    public function restore(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        abort_unless($r->user()->role==='institution_admin',403);
        try{
            [$limit,$warning]=$this->capacityPolicy();$source=$this->root($r,true);
            $jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
            if($jobs->isIndependentArchive($source,$id)){
                $jobs->independentReceipt($source,$id);
                $destination=$this->root($r,false,true);
                return response()->json($s->withArchiveCapacity($destination,$limit,$warning,0,
                    fn(callable $reserve)=>$jobs->copyIndependentArchive($source,$destination,$id,$reserve)))->header('Cache-Control','private, no-store');
            }
            $s->inspectDocument($source,$id);$destination=$this->root($r,false,true);
            return response()->json($s->withArchiveCapacity($destination,$limit,$warning,0,
                fn(callable $reserve)=>$s->copyDocument($source,$destination,$id,$reserve)))->header('Cache-Control','private, no-store');
        }
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_RESTORE_HOLD'],409);}
    }

    /** Explicit bounded read of a verified, tenant-scoped independent archive. */
    public function independentSearch(Request $r,string $id)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        $v=$r->validate(['query'=>['required','string','max:256'],'limit'=>['sometimes','integer','min:1','max:100']]);
        try{
            $jobs=new \App\Services\Pi\Development\UnifiedPdfJob;$root=$this->root($r);
            if(!$jobs->isIndependentArchive($root,$id))throw new RuntimeException('PI_SEGMENTED_ARCHIVE_PATH_HOLD');
            return response()->json($jobs->searchIndependentArchive($root,$id,$v['query'],(int)($v['limit']??25)))
                ->header('Cache-Control','private, no-store');
        }catch(Throwable $e){report($e);return response()->json(['code'=>'SEGMENTED_ARCHIVE_SEARCH_HOLD'],409);}
    }

    /** Read only one explicitly selected physical table interval from a
     * verified independent archive. No ingestion or persistent review writes. */
    public function subtotalReview(Request $r,string $id)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        $root=$this->root($r);
        $v=$r->validate(['snapshot_sha256'=>['required','regex:/\A[A-F0-9]{64}\z/D'],
            'table'=>['required','string','regex:~\Apdf#page=[1-9]\d{0,4}/block=[1-9]\d{0,4}\z~D'],
            'first'=>['required','integer','min:1','max:9999'],'last'=>['required','integer','min:1','max:9999','gte:first'],
            'column'=>['required','integer','min:2','max:200']]);
        abort_if((int)$v['last']-(int)$v['first']>199,422);
        preg_match('~\Apdf#page=(\d+)/~',$v['table'],$m);$page=(int)$m[1];
        try{
            $jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
            [$archiveRoot,$job,$snapshot]=$jobs->independentContext($root,$id);
            if($page>$snapshot['physical_pages']||!in_array($page,$snapshot['observed_pages']??range(1,$snapshot['completed_pages']),true))
                throw new RuntimeException('PI_SUBTOTAL_PAGE_SCOPE_HOLD');
            $index=new \App\Services\Pi\Development\UnifiedPdfPersistentCatalogue;
            $coverage=$index->workspaceCoverage($archiveRoot,$job,$snapshot);
            if($coverage===null||$coverage['snapshot_sha256']!==$v['snapshot_sha256'])
                throw new RuntimeException('PI_SUBTOTAL_SNAPSHOT_HOLD');
            $result=null;
            foreach($index->exportSegments($archiveRoot,$job,$snapshot,$page) as $part){
                $result=(new \App\Services\Pi\Development\FiscalRecordReconstruction)->reviewSubtotal($part['catalogue'],$v['table'],(int)$v['first'],(int)$v['last'],(int)$v['column']);
                break;
            }
            if($result===null)throw new RuntimeException('PI_SUBTOTAL_PAGE_SCOPE_HOLD');
            $jobs->independentReceipt($root,$id);
            foreach(['computed_minor_units','difference_minor_units'] as $key)$result[$key.'_decimal_string']=$result[$key]===null?null:(string)$result[$key];
            return response()->json(['schema'=>'PI_ARCHIVED_SUBTOTAL_REVIEW_V1','archive_id'=>$id,
                'snapshot_sha256'=>$coverage['snapshot_sha256'],'physical_page'=>$page]+$result)
                ->header('Cache-Control','private, no-store');
        }catch(RuntimeException $e){
            report($e);return response()->json(['code'=>'SUBTOTAL_SCOPE_OR_INTEGRITY_HOLD','numeric_admission'=>0,
                'production_admission'=>'DENIED'],409)->header('Cache-Control','private, no-store');
        }
    }

    public function officeNotes(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        abort_unless(in_array($r->user()->role,['analyst','reviewer','institution_admin'],true),403);
        $root=$this->root($r);
        try{
            return response()->json($s->officeFootnoteSupplement($root,$id))
                ->header('Cache-Control','private, no-store')->header('X-Content-Type-Options','nosniff')
                ->header('Content-Disposition','attachment; filename="office-note-review.json"');
        }catch(RuntimeException $e){
            report($e);return response()->json(['code'=>'OFFICE_NOTE_SCOPE_OR_INTEGRITY_HOLD','numeric_admission'=>0,'production_admission'=>'DENIED'],409)
                ->header('Cache-Control','private, no-store');
        }
    }

    public function nativeGrid(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        abort_unless(in_array($r->user()->role,['analyst','reviewer','institution_admin'],true),403);
        $v=$r->validate(['page'=>['required','integer','min:1','max:10000'],'trace'=>['sometimes','boolean'],'gutters'=>['sometimes','boolean'],'filled_rules'=>['sometimes','boolean'],'clip'=>['sometimes','array','size:4'],'clip.*'=>['required','numeric','min:0','max:20000']]);
        abort_if((bool)($v['gutters']??false)&&!isset($v['clip']),422);
        abort_if((bool)($v['filled_rules']??false)&&((bool)($v['trace']??false)||(bool)($v['gutters']??false)||isset($v['clip'])),422);
        abort_if(isset($v['clip'])&&((bool)($v['trace']??false)||!array_is_list($v['clip'])||(float)$v['clip'][0]>=(float)$v['clip'][2]||(float)$v['clip'][1]>=(float)$v['clip'][3]),422);
        try{
            $result=$s->nativeGridCandidate($this->root($r),$id,(int)$v['page'],(bool)($v['trace']??false),$v['clip']??null,(bool)($v['gutters']??false),(bool)($v['filled_rules']??false));
            return response()->json($result)->header('Cache-Control','private, no-store')
                ->header('X-Content-Type-Options','nosniff')
                ->header('Content-Disposition','attachment; filename="native-grid-page-'.(int)$v['page'].'.json"');
        }catch(Throwable $e){
            report($e);
            $code=$e->getMessage()==='PI_NATIVE_GRID_ENGINE_UNAVAILABLE'?'NATIVE_GRID_ENGINE_UNAVAILABLE':'NATIVE_GRID_SCOPE_OR_OBSERVATION_HOLD';
            return response()->json(['code'=>$code,'numeric_admission'=>0,'production_admission'=>'DENIED'],409)
                ->header('Cache-Control','private, no-store');
        }
    }

    public function consolidated(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        try{
            $root=$this->root($r);
            $jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
            if($jobs->isIndependentArchive($root,$id)){
                if(!in_array($r->user()->role,['analyst','institution_admin'],true))return response()->json(['code'=>'ACCESS_REQUIRED'],403);
                $jobs->independentReceipt($root,$id);
                return response()->streamDownload(static function()use($jobs,$root,$id):void{
                    foreach($jobs->streamIndependentArchive($root,$id) as $line)echo $line;
                },'segmented-catalogue.jsonl',['Content-Type'=>'application/x-ndjson','X-Content-Type-Options'=>'nosniff',
                    'Cache-Control'=>'private, no-store','X-Accel-Buffering'=>'no']);
            }
            $b=$s->inspectDocument($root,$id);
            if(($b['extraction_scope']??null)!=='PDF_UNIFIED'||($b['download_authorized']??true)===false)
                return response()->json(['code'=>'DOCUMENT_RESULT_UNAVAILABLE'],409);
            return response()->download($root.DIRECTORY_SEPARATOR.$id.DIRECTORY_SEPARATOR.'bundle.json','document.json',
                ['Content-Type'=>'application/json','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);
        }catch(Throwable $e){report($e);return response()->json(['code'=>'DOCUMENT_RESULT_UNAVAILABLE'],409);}
    }
    public function original(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        try{$root=$this->root($r);
        $jobs=new \App\Services\Pi\Development\UnifiedPdfJob;
        if($jobs->isIndependentArchive($root,$id))
            return response()->download($jobs->independentOriginal($root,$id),'source.pdf',
                ['Content-Type'=>'application/octet-stream','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);
        $b=$s->inspectDocument($root,$id);
        if(($b['download_authorized']??true)===false)return response()->json(['code'=>'DOCUMENT_QUARANTINE_DOWNLOAD_HOLD'],409);
        return response()->download($root.DIRECTORY_SEPARATOR.$id.DIRECTORY_SEPARATOR.'source.'.$b['format'],'source.'.$b['format'],
            ['Content-Type'=>'application/octet-stream','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);}
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_ARCHIVE_INTEGRITY_OR_ACCESS_HOLD'],409);}
    }

    /** Operator visibility reuses the same no-delete quota accounting as writes. */
    public function resources(Request $r)
    {
        $result=getenv('PI_UNIFIED_PDF')==='true'
            ?(new \App\Services\Pi\Development\UnifiedPdfEvidence)->resourceStatus()
            :['state'=>'NOT_ENABLED','available_bytes'=>null,'advisory_only'=>true];
        $result['large_pdf_upload_limit_bytes']=\App\Services\Pi\Development\UnifiedPdfJob::largeIntakeLimit();
        return response()->json($result)->header('Cache-Control','private, no-store');
    }

    public function capacity(Request $r,DocumentEvidenceReplay $s)
    {
        abort_unless($r->user()->role==='institution_admin',403);
        try{
            $result=['schema'=>'PI_DOCUMENT_ARCHIVE_CAPACITY_V1','automatic_deletion'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
            foreach(['archive'=>false,'backup'=>true] as $key=>$backup){
                [$limit,$warning]=$this->capacityPolicy($backup);
                $result[$key]=$s->archiveCapacityStatus($this->root($r,$backup,false),$limit,$warning);
            }
            $result['backup_scope']='CONFIGURED_LOCAL_FILESYSTEM_COPY; PHYSICAL_INDEPENDENCE_AND_ENCRYPTION_NOT_PROVEN';
            return response()->json($result)->header('Cache-Control','private, no-store');
        }catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'ARCHIVE_CAPACITY_POLICY_OR_STORAGE_HOLD','automatic_deletion'=>false],503);}
    }
}
