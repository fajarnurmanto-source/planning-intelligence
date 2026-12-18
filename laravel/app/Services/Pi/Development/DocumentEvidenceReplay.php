<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;

/** Opt-in local evidence bundles. Content-addressed, no database migration,
 * no network and no admission. Source original must remain available for replay. */
final class DocumentEvidenceReplay
{
    private const MAX_BYTES=24*1024*1024;
    private const SCAN_OPTIONS=['--official-db-only=yes','--fail-if-cvd-older-than=7','--scan-pdf=yes',
        '--alert-encrypted=yes','--alert-exceeds-max=yes','--max-filesize=128M','--max-scansize=512M','--follow-file-symlinks=0'];
    private array $continuationRoots=[];

    public function derive(array $inventory):array
    {
        $v=new VisualDocumentEvidence;
        $r=$v->reconstructGrid($inventory);
        $s=new PlanningHeaderColumnEvidence;
        if($r['state']==='POSITION_CANDIDATE'){
            $base=$r;$r['semantic']=$s->bindRasterTable($base,$inventory);
            if(isset($inventory['cell_ocr_observation'])){
                $r['cell_view']=$v->cellOcrView($inventory,$base);
                if($r['cell_view']['state']==='ALTERNATE_CANDIDATES_ONLY')
                    $r['target_pairs']=$s->bindTargetPairs($r['cell_view'],$base);
            }
        }
        return $r;
    }

    private function encode(array $x):string
    {
        $raw=json_encode($x,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
        if(strlen($raw)>self::MAX_BYTES)throw new RuntimeException('PI_REPLAY_SIZE_HOLD');
        return $raw;
    }

    private function source(string $path,string $sha):void
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!is_file($path)||is_link($path)||filesize($path)>80*1024*1024
            ||!hash_equals($sha,strtoupper((string)hash_file('sha256',$path))))
            throw new RuntimeException('PI_REPLAY_SOURCE_PIN_HOLD');
    }

    private function file(string $root,string $id):string
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$id)||is_link($root)||!is_dir($root)||($r=realpath($root))===false)
            throw new RuntimeException('PI_REPLAY_ROOT_HOLD');
        $path=$r.DIRECTORY_SEPARATOR.$id.'.json';
        if(is_link($path))throw new RuntimeException('PI_REPLAY_PATH_HOLD');
        return $path;
    }

    public function persist(string $root,string $original,array $inventory):array
    {
        $sha=$inventory['source_sha256']??'';
        $this->source($original,$sha);
        $derived=$this->derive($inventory);
        $raw=$this->encode(['schema'=>'PI_RASTER_REPLAY_BUNDLE_V1','source_sha256'=>$sha,'inventory'=>$inventory,
            'derived_sha256'=>strtoupper(hash('sha256',$this->encode($derived))),
            'source_rights'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED']);
        $id=strtoupper(hash('sha256',$raw));$path=$this->file($root,$id);
        // Exclusive creation, no overwrite. A partial write is held on replay.
        $fp=@fopen($path,'xb');
        if($fp!==false){
            try{
                if(!flock($fp,LOCK_EX)||fwrite($fp,$raw)!==strlen($raw)||!fflush($fp))
                    throw new RuntimeException('PI_REPLAY_WRITE_HOLD');
                if(function_exists('fsync')&&!fsync($fp))throw new RuntimeException('PI_REPLAY_SYNC_HOLD');
            }finally{fclose($fp);}
        }
        $verified=$this->replay($root,$original,$id);
        return ['bundle_id'=>$id,'bytes'=>strlen($raw),'state'=>'PERSISTED_REPLAY_MATCH','derived_sha256'=>$verified['derived_sha256']];
    }

    public function replay(string $root,string $original,string $id):array
    {
        $path=$this->file($root,$id);
        if(!is_file($path)||($fp=@fopen($path,'rb'))===false)throw new RuntimeException('PI_REPLAY_FILE_HOLD');
        try{
            if(!flock($fp,LOCK_SH))throw new RuntimeException('PI_REPLAY_LOCK_HOLD');
            $raw=stream_get_contents($fp,self::MAX_BYTES+1);
        }finally{fclose($fp);}
        if(!is_string($raw)||strlen($raw)>self::MAX_BYTES||!hash_equals($id,strtoupper(hash('sha256',$raw))))
            throw new RuntimeException('PI_REPLAY_BUNDLE_HASH_HOLD');
        $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
        if(($b['schema']??null)!=='PI_RASTER_REPLAY_BUNDLE_V1'||($b['numeric_admission']??null)!==0
            ||($b['production_admission']??null)!=='DENIED'||($b['source_rights']??null)!=='NOT_ASSESSED'
            ||($b['inventory']['source_sha256']??null)!==($b['source_sha256']??null))
            throw new RuntimeException('PI_REPLAY_CONTRACT_HOLD');
        $this->source($original,$b['source_sha256']);
        $r=$this->derive($b['inventory']);
        $hash=strtoupper(hash('sha256',$this->encode($r)));
        if(!hash_equals($b['derived_sha256'],$hash))throw new RuntimeException('PI_REPLAY_DERIVATION_HOLD');
        $this->source($original,$b['source_sha256']);
        return ['state'=>'REPLAY_MATCH','bundle_id'=>$id,'source_sha256'=>$b['source_sha256'],'derived_sha256'=>$hash,
            'whole_page_fragments'=>$b['inventory']['fragment_count'],'held_words'=>$r['held_words'],
            'cell_view_words'=>$r['cell_view']['word_count']??0,'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function privateFile(string $path):void
    {
        if(!is_file($path)||is_link($path))throw new RuntimeException('PI_ARCHIVE_FILE_MODE_HOLD');
        if(DIRECTORY_SEPARATOR!=='\\'){
            if(!chmod($path,0600))throw new RuntimeException('PI_ARCHIVE_FILE_MODE_HOLD');
            clearstatcache(true,$path);
            if((fileperms($path)&0077)!==0)throw new RuntimeException('PI_ARCHIVE_FILE_MODE_HOLD');
        }
    }


    /** Count retained logical bytes including forensic, orphan staging and upload
     * files. Never follow links, silently skip entries or delete evidence. */
    /** Shared tenant archive namespace guard. Callers must enforce authorization.
     * Scheduled pilot uses existing namespaces only; never accepts a raw path.
     */
    public function tenantArchiveRoot(string $tenantId,bool $backup=false,bool $create=false):string
    {
        if($tenantId===''||strlen($tenantId)>255||str_contains($tenantId,"\0"))
            throw new RuntimeException('PI_ARCHIVE_TENANT_SCOPE_HOLD');
        $diskName=$backup?config('pi.document_evidence.backup_disk','local'):'local';
        if(!is_string($diskName)||!preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/D',$diskName)
            ||config('filesystems.disks.'.$diskName.'.driver')!=='local')throw new RuntimeException('PI_ARCHIVE_PRIVATE_LOCAL_DISK_HOLD');
        // All paths use the same lazy adapter. Even explicit writes must
        // validate the intended private location before creating any directory.
        $disk=\Illuminate\Support\Facades\Storage::build(array_replace(config('filesystems.disks.'.$diskName),['lazy_root_creation'=>true]));
        $base=rtrim($disk->path(''),'/\\');
        $normalize=static function(string $p):string{
            $p=rtrim(str_replace('\\','/',$p),'/');
            return DIRECTORY_SEPARATOR==='\\'?strtolower($p):$p;
        };
        $inside=static fn(string $a,string $b):bool=>$normalize($a)===$normalize($b)||str_starts_with($normalize($a),$normalize($b).'/');
        if($base===''||is_link($base)||(!is_dir($base)&&!$create))
            throw new RuntimeException('PI_ARCHIVE_ROOT_HOLD');
        // Refuse relative, traversal and aliased ancestors, including a
        // missing root below a link. Resolve the nearest existing directory
        // without walking through or creating an untrusted location.
        $n=$normalize($base);
        if(!(DIRECTORY_SEPARATOR==='\\'?preg_match('~\A[a-z]:/~D',$n):str_starts_with($n,'/'))
            ||preg_match('~(?:\A|/)\.{1,2}(?:/|\z)~D',$n))
            throw new RuntimeException('PI_ARCHIVE_PATH_HOLD');
        $ancestor=$base;
        while(!is_dir($ancestor)){
            if(file_exists($ancestor)||is_link($ancestor)||dirname($ancestor)===$ancestor)
                throw new RuntimeException('PI_ARCHIVE_PATH_HOLD');
            $ancestor=dirname($ancestor);
        }
        $real=realpath($ancestor);
        if($real===false||is_link($ancestor)||$normalize($real)!==$normalize($ancestor))
            throw new RuntimeException('PI_ARCHIVE_PATH_HOLD');
        // Compare planned and resolved public roots before any mkdir.
        foreach([public_path(),config('filesystems.disks.public.root')] as $public){
            if(!is_string($public)||$public==='')continue;
            foreach(array_unique([$public,realpath($public)?:$public]) as $pub)
                if($inside($base,$pub)||$inside($pub,$base))
                    throw new RuntimeException('PI_ARCHIVE_PUBLIC_ROOT_HOLD');
        }
        if(!is_dir($base)&&(!$create||!mkdir($base,0700,true)))
            throw new RuntimeException('PI_ARCHIVE_ROOT_HOLD');
        $canonical=realpath($base);
        if($canonical===false||$normalize($canonical)!==$normalize($base))
            throw new RuntimeException('PI_ARCHIVE_PATH_HOLD');
        $root=$canonical;
        foreach([$backup?'document-evidence-backups':'document-evidence',hash('sha256',$tenantId)] as $part){
            $next=$root.DIRECTORY_SEPARATOR.$part;
            if(is_link($next)||(!is_dir($next)&&(!$create||!mkdir($next,0700))))
                throw new RuntimeException('PI_ARCHIVE_ROOT_HOLD');
            $actual=realpath($next);
            if($actual===false||$normalize($actual)!==$normalize($next))
                throw new RuntimeException('PI_ARCHIVE_PATH_HOLD');
            // POSIX mode only; Windows ACL must be verified by operator preflight.
            if(DIRECTORY_SEPARATOR!=='\\'&&((fileperms($actual)&0077)!==0))
                throw new RuntimeException('PI_ARCHIVE_DIRECTORY_MODE_HOLD');
            $root=$actual;
        }
        return $root;
    }

    private function archiveUsage(string $root,?int $stopAbove=null):array
    {
        if(is_link($root)||!is_dir($root)||($canonical=realpath($root))===false)
            throw new RuntimeException('PI_ARCHIVE_CAPACITY_ROOT_HOLD');
        $normalize=static fn(string $p):string=>DIRECTORY_SEPARATOR==='\\'?strtolower(str_replace('\\','/',$p)):$p;
        // Fresh filesystem observations on every admission; never use the
        // routing cache for quota arithmetic. Stream directories and reject as
        // soon as the exact observed lower bound proves a write impossible.
        clearstatcache(true);
        $stack=[[$canonical,0]];$bytes=0;$entries=0;$files=0;
        while($stack){
            [$dir,$depth]=array_pop($stack);
            foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
                if(++$entries>50000||$entry->isLink())throw new RuntimeException('PI_ARCHIVE_CAPACITY_INVENTORY_HOLD');
                $path=$entry->getPathname();$real=realpath($path);
                if($real===false||$normalize($real)!==$normalize($path))
                    throw new RuntimeException('PI_ARCHIVE_CAPACITY_PATH_HOLD');
                if($entry->isDir()){
                    if($depth>=8)throw new RuntimeException('PI_ARCHIVE_CAPACITY_DEPTH_HOLD');
                    $stack[]=[$path,$depth+1];continue;
                }
                if(!$entry->isFile())throw new RuntimeException('PI_ARCHIVE_CAPACITY_ENTRY_HOLD');
                clearstatcache(true,$path);
                $size=filesize($path);
                if(!is_int($size)||$size<0||$size>PHP_INT_MAX-$bytes)throw new RuntimeException('PI_ARCHIVE_CAPACITY_SIZE_HOLD');
                $bytes+=$size;$files++;
                if($stopAbove!==null&&$bytes>$stopAbove)
                    throw new RuntimeException('PI_ARCHIVE_CAPACITY_LIMIT_HOLD');
            }
        }
        return ['logical_bytes'=>$bytes,'file_count'=>$files,'entry_count'=>$entries];
    }

    /**
     * Read-only capacity observation, including retained forensic/staging bytes.
     * No lock file creation, no deletion, no application boot required.
     * Concurrent writers can change usage: never use this as write admission.
     */
    public function archiveCapacityStatus(string $root,int $limit,int $warningPercent):array
    {
        if($limit<1||$warningPercent<1||$warningPercent>99)
            throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        $usage=$this->archiveUsage($root);
        $used=$usage['logical_bytes'];$free=disk_free_space($root);
        if($free===false)throw new RuntimeException('PI_ARCHIVE_VOLUME_HEADROOM_HOLD');
        return $usage+['limit_bytes'=>$limit,'warning_percent'=>$warningPercent,
            'quota_remaining_bytes'=>max(0,$limit-$used),'volume_free_bytes'=>(int)$free,
            'state'=>$used>$limit?'OVER_LIMIT_REVIEW_REQUIRED':($used/$limit*100>=$warningPercent?'WARNING':'WITHIN_LIMIT'),
            'scope'=>'TENANT_ROOT_LOGICAL_BYTES','observation'=>'READ_ONLY_NON_ATOMIC_OBSERVATION',
            'automatic_deletion'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /**
     * Serialize application writes per tenant/root. Policy is explicit; the
     * owner must still approve NTFS ACLs and actual disk headroom. The callback
     * reserves upload/staged bytes before writing them; existing forensic
     * artifacts count toward usage. This is not an OS quota or deletion engine.
     */
    public function withArchiveCapacity(string $root,int $limit,int $warningPercent,int $initialBytes,callable $operation):array
    {
        if($limit<1||$warningPercent<1||$warningPercent>99||$initialBytes<0)
            throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        $this->archivePath($root,str_repeat('A',64)); // existing root validator
        $lock=$root.DIRECTORY_SEPARATOR.'.capacity.lock';
        if(is_link($lock)||(file_exists($lock)&&!is_file($lock)))
            throw new RuntimeException('PI_ARCHIVE_CAPACITY_LOCK_PATH_HOLD');
        $fp=@fopen($lock,'c+b');
        if($fp===false)throw new RuntimeException('PI_ARCHIVE_CAPACITY_LOCK_HOLD');
        try{
            $this->privateFile($lock);
            if(!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('PI_ARCHIVE_CAPACITY_BUSY_HOLD');
            $reserve=function(int $additional)use($root,$limit):void{
                if($additional<0||$additional>$limit)
                    throw new RuntimeException('PI_ARCHIVE_CAPACITY_LIMIT_HOLD');
                $free=disk_free_space($root);
                if($free===false||$free<$additional)
                    throw new RuntimeException('PI_ARCHIVE_VOLUME_HEADROOM_HOLD');
                // Only a refusal may short-circuit. Successful admission still
                // enumerates every entry and validates path/type/size.
                $this->archiveUsage($root,$limit-$additional);
            };
            $reserve($initialBytes);
            $result=$operation($reserve);
            $usage=$this->archiveUsage($root);
            $used=$usage['logical_bytes'];
            $result['capacity']=$usage+['limit_bytes'=>$limit,'warning_percent'=>$warningPercent,
                'state'=>$used>$limit?'OVER_LIMIT_REVIEW_REQUIRED':($used/$limit*100>=$warningPercent?'WARNING':'WITHIN_LIMIT'),
                'scope'=>'TENANT_ROOT_LOGICAL_BYTES','automatic_deletion'=>false];
            return $result;
        }finally{fclose($fp);}
    }

    private function documentCatalogue(string $id,string $original,string $sha,?int $pages,string $scope):array
    {
        $reader=new DocumentEvidenceCatalogue;
        return match($scope){
            'NATIVE_DEFAULT'=>$reader->read($id,$original,$sha,$pages),
            'HTML_TABLES'=>$reader->readHtmlTables($id,$original,$sha),
            default=>throw new RuntimeException('PI_ARCHIVE_EXTRACTION_SCOPE_HOLD')
        };
    }

    private function nativeTableSelection(?int $pages,array $selection):void
    {
        if($pages===null||$pages<1||$pages>10000||!array_is_list($selection)||!count($selection)||count($selection)>4
            ||count(array_unique($selection,SORT_REGULAR))!==count($selection))
            throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_SELECTION_HOLD');
        foreach($selection as $n)if(!is_int($n)||$n<1||$n>$pages)throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_SELECTION_HOLD');
    }

    /** Derive on server from verified original bytes; never accept uploaded result manifests. */
    private function deriveNativeTables(string $id,string $original,string $sha,int $pages,array $selection):array
    {
        $this->nativeTableSelection($pages,$selection);$entries=[];
        foreach($selection as $n){
            $views=iterator_to_array((new UniversalNativeDocumentAcquisition)->pdfPages($id,$original,$sha,$pages,$n,$n,0,[],false,false,[$n]),false);
            $table=$views[0]['native_table']??null;
            if(count($views)!==1||!is_array($table)||($table['source_sha256']??null)!==$sha||($table['page']??null)!==$n
                ||($table['numeric_admission']??null)!==0||($table['production_admission']??null)!=='DENIED')
                throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_SCOPE_HOLD');
            if(($table['state']??null)==='HOLD'&&!isset($table['result'])){
                $entries[]=['page'=>$n,'state'=>'HOLD','reason'=>$table['reason']];continue;
            }
            if(($table['ocr_used']??null)!==false||!isset($table['native'],$table['grid'],$table['frame'],$table['result']))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_SCOPE_HOLD');
            $entries[]=['page'=>$n,'state'=>'REPLAYABLE_CANDIDATE','native'=>$table['native'],'grid'=>$table['grid'],'frame'=>$table['frame'],
                'box_info_sha256'=>$table['box_info_sha256'],'derived_sha256'=>strtoupper(hash('sha256',$this->encode($table['result'])))];
        }
        $this->source($original,$sha);
        return ['schema'=>'PI_ARCHIVED_NATIVE_TABLES_V1','source_sha256'=>$sha,'selected_pages'=>$selection,'entries'=>$entries,
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Deterministic retained-observation replay, not fresh PDF rendering. */
    private function verifyNativeTables(array $b):array
    {
        $tables=$b['native_tables']??null;$sha=$b['source_sha256'];$pages=$b['expected_pages'];
        if($b['format']!=='pdf'||!is_array($tables)||($tables['schema']??null)!=='PI_ARCHIVED_NATIVE_TABLES_V1'
            ||($tables['source_sha256']??null)!==$sha||($tables['numeric_admission']??null)!==0||($tables['production_admission']??null)!=='DENIED'
            ||!is_array($tables['selected_pages']??null)||!is_array($tables['entries']??null)||!array_is_list($tables['entries']))
            throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_CONTRACT_HOLD');
        $this->nativeTableSelection($pages,$tables['selected_pages']);
        if(count($tables['entries'])!==count($tables['selected_pages']))throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_DENOMINATOR_HOLD');
        $views=[];
        foreach($tables['entries'] as $i=>$entry){
            $n=$tables['selected_pages'][$i];
            if(($entry['page']??null)!==$n)throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_PAGE_HOLD');
            if(($entry['state']??null)==='HOLD'){
                if(array_diff(array_keys($entry),['page','state','reason'])||!is_string($entry['reason']??null)
                    ||!preg_match('/\A[A-Z0-9_]+\z/D',$entry['reason']))throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_HOLD_CONTRACT');
                $views[]=$entry;continue;
            }
            if(($entry['state']??null)!=='REPLAYABLE_CANDIDATE'||($entry['native']['source_sha256']??null)!==$sha
                ||($entry['native']['document_physical_pages']??null)!==$pages||($entry['frame']['page']??null)!==$n
                ||!preg_match('/\A[A-F0-9]{64}\z/D',$entry['box_info_sha256']??'')
                ||!preg_match('/\A[A-F0-9]{64}\z/D',$entry['derived_sha256']??''))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_SOURCE_HOLD');
            $derived=(new NativeRasterPlanningEvidence)->reconstruct($entry['native'],$entry['grid'],$entry['frame']);
            if(!hash_equals($entry['derived_sha256'],strtoupper(hash('sha256',$this->encode($derived)))))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_REPLAY_HOLD');
            $views[]=['page'=>$n,'state'=>'RETAINED_OBSERVATION_REPLAY_MATCH','derived_sha256'=>$entry['derived_sha256'],'result'=>$derived];
        }
        $continuations=[];$entries=$tables['entries'];
        for($i=1;$i<count($entries);$i++){
            $a=$entries[$i-1];$z=$entries[$i];
            if($z['page']!==$a['page']+1||$a['state']!=='REPLAYABLE_CANDIDATE'||$z['state']!=='REPLAYABLE_CANDIDATE')continue;
            $continuations[]=['pages'=>[$a['page'],$z['page']],'result'=>(new NativeRasterPlanningEvidence)->crossPageTargets(
                $a['native'],$a['grid'],$a['frame'],$z['native'],$z['grid'],$z['frame'])];
        }
        return ['selected_pages'=>$tables['selected_pages'],'views'=>$views,'scope'=>'SELECTED_PAGE_OBSERVATION_REPLAY_NOT_FRESH_RENDER',
            'numeric_admission'=>0,'production_admission'=>'DENIED']+($continuations?['cross_page_continuations'=>$continuations]:[]);
    }

    /** Private application snapshots reuse the catalogue and its exact evidence IDs. */
    public function archiveDocument(string $root,string $original,string $id,string $sha,?int $pages=null,?callable $reserve=null,string $scope='NATIVE_DEFAULT',array $nativeTablePages=[],?array $unifiedObservations=null,?string $unifiedFinalizationAt=null):array
    {
        if($reserve===null)throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        $this->source($original,$sha);
        $format=strtolower(pathinfo($original,PATHINFO_EXTENSION));
        if(in_array($scope,['PDF_NATIVE_TABLES','PDF_UNIFIED'],true)){
            if($format!=='pdf')throw new RuntimeException('PI_ARCHIVE_EXTRACTION_SCOPE_HOLD');
            if($scope==='PDF_NATIVE_TABLES'||$nativeTablePages)$this->nativeTableSelection($pages,$nativeTablePages);
        }elseif($nativeTablePages)throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_SELECTION_HOLD');
        $official=$format==='pdf'?(new \App\Services\Pi\Discovery\OfficialSourceRegistry)->publicInternalUseDocument($sha):null;
        if($official!==null&&$official['physical_pages']!==$pages)throw new RuntimeException('PI_ARCHIVE_OFFICIAL_PAGE_COUNT_HOLD');
        if($unifiedObservations!==null&&($scope!=='PDF_UNIFIED'||($unifiedObservations['source_sha256']??null)!==$sha||($unifiedObservations['physical_pages']??null)!==$pages||($unifiedObservations['selected_pages']??null)!==range(1,$pages)||array_column($unifiedObservations['pages'],'page')!==range(1,$pages)))throw new RuntimeException('PI_UNIFIED_OUTPUT_SCOPE');
        if($unifiedFinalizationAt!==null&&($unifiedObservations===null||!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00\z/D',$unifiedFinalizationAt)))throw new RuntimeException('PI_UNIFIED_FINALIZATION_TIMESTAMP');
        $catalogue=$scope==='PDF_UNIFIED'?($unifiedObservations===null?(new UnifiedPdfEvidence)->read($id,$original,$sha,$pages??0,$nativeTablePages):(new UnifiedPdfEvidence)->catalogue($id,$unifiedObservations)):$this->documentCatalogue($id,$original,$sha,$pages,$scope==='PDF_NATIVE_TABLES'?'NATIVE_DEFAULT':$scope);
        $data=['schema'=>'PI_DOCUMENT_ARCHIVE_V1','source_sha256'=>$sha,'format'=>$format,'document_id'=>$id,
            'expected_pages'=>$pages,'created_at'=>$unifiedFinalizationAt??gmdate('c'),'minimum_retention_days'=>365,
            'retention_policy'=>'NO_AUTOMATIC_DELETION; REVIEW_AFTER_MINIMUM; NOT_A_STATUTORY_POLICY',
            'catalogue'=>$catalogue,'source_rights'=>'ACCOUNT_AUTHORIZED_LOCAL_PROCESSING_NOT_LEGAL_ADMISSION',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if($scope!=='NATIVE_DEFAULT')$data['extraction_scope']=$scope;
        if($official!==null){$data['source_rights']='PUBLIC_OFFICIAL_INTERNAL_USE';$data['official_source']=$official;}
        if($scope==='PDF_NATIVE_TABLES')$data['native_tables']=$this->deriveNativeTables($id,$original,$sha,$pages,$nativeTablePages);
        if($scope==='PDF_UNIFIED'){
            $data['unified_domain_version']=2;
            $data['unified_derivation_sha256']=strtoupper(hash('sha256',$this->encode((new UnifiedPdfEvidence)->domain($catalogue,2))));
        }
        return $this->publishDocument($root,$original,$sha,$format,$data,$reserve);
    }

    /** Retain a verified public discovery original in the same private archive,
     * without parsing or granting download/extraction. Deterministic receipt identity.
     * Never accept a user-supplied source policy or filesystem path.
     */
    public function archiveRetainedPublicOriginal(string $root,string $receipt,\Illuminate\Filesystem\FilesystemAdapter $disk,?callable $reserve=null,?array $expected=null):array
    {
        if($reserve===null)throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        $v=(new \App\Services\Pi\Discovery\PublicationCandidateCatalogue)->verifiedPublicOriginal($receipt,$disk);
        if($expected!==null){
            $obs=json_decode($v['observation_receipt'],true,64,JSON_THROW_ON_ERROR);
            if($expected!==['seed_id'=>$obs['seed_id']??null,'item_id'=>$obs['item_id']??null,'sha256'=>$v['sha256']])
                throw new RuntimeException('PI_ARCHIVE_RETENTION_FRONTIER_BINDING_HOLD');
        }
        $sha=strtoupper($v['sha256']);$original=$disk->path($v['path']);
        $this->source($original,$sha);
        $data=['schema'=>'PI_DOCUMENT_ARCHIVE_QUARANTINE_V1','source_sha256'=>$sha,'format'=>'pdf',
            'document_id'=>'PUBLIC-'.$sha,'observation_receipt_path'=>$receipt,'observation_receipt'=>$v['observation_receipt'],
            'source_policy'=>$v['source_policy'],'minimum_retention_days'=>365,
            'retention_policy'=>'NO_AUTOMATIC_DELETION; REVIEW_AFTER_MINIMUM; NOT_A_STATUTORY_POLICY',
            'extraction_authorized'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        return $this->publishDocument($root,$original,$sha,'pdf',$data,$reserve);
    }

    /** Explicit local worker binding. No PATH search, shell interpolation or
     * fallback. Caller is a trusted server/operator, never HTTP input. Binary
     * pins alone do not establish worker isolation or approval.
     */
    private function pinnedWorker(string $path,string $sha):void
    {
        $real=realpath($path);
        $normalize=static fn(string $p):string=>DIRECTORY_SEPARATOR==='\\'?strtolower(str_replace('\\','/',$p)):$p;
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||$real===false||$normalize($real)!==$normalize($path)
            ||is_link($path)||!is_file($path)||!is_readable($path)
            ||(DIRECTORY_SEPARATOR!=='\\'&&!is_executable($path))
            ||!hash_equals($sha,strtoupper((string)hash_file('sha256',$path))))
            throw new RuntimeException('PI_ARCHIVE_WORKER_PIN_HOLD');
    }

    private function boundedWorkerOutput(array $argv,int $seconds,int $limit):string
    {
        $proc=new \Symfony\Component\Process\Process($argv);
        $proc->setTimeout($seconds);$out='';$err=0;
        try{
            $proc->run(static function(string $type,string $chunk)use(&$out,&$err,$proc,$limit):void{
                if($type===\Symfony\Component\Process\Process::OUT){
                    if(strlen($out)+strlen($chunk)>$limit)throw new RuntimeException('PI_ARCHIVE_WORKER_OUTPUT_HOLD');
                    $out.=$chunk;$proc->clearOutput();
                }else{
                    $err+=strlen($chunk);$proc->clearErrorOutput();
                    if($err>65536)throw new RuntimeException('PI_ARCHIVE_WORKER_STDERR_HOLD');
                }
            });
            if(!$proc->isSuccessful())throw new RuntimeException('PI_ARCHIVE_WORKER_EXIT_HOLD');
        }catch(\Symfony\Component\Process\Exception\ProcessTimedOutException $e){
            throw new RuntimeException('PI_ARCHIVE_WORKER_TIMEOUT_HOLD',0,$e);
        }finally{if($proc->isRunning())$proc->stop(0.5);}
        return $out;
    }

    /** Candidate-only offline qualification of a previously retained original.
     * Retain the source observation, scan and explicit native catalogue in the
     * same immutable archive format. No download, review or operational admission.
     * No HTTP route; the approved retained-original scheduler may invoke it.
     */
    private function scanOriginal(string $original,string $sha,string $scanner,string $pin):array
    {
        $this->pinnedWorker($scanner,$pin);$this->source($original,$sha);
        $version=trim($this->boundedWorkerOutput([$scanner,'--version'],15,4096));
        if(!preg_match('/\AClamAV\s+\d+\.\d+\.\d+\/\d+\/[^\r\n]{1,150}\z/D',$version))
            throw new RuntimeException('PI_ARCHIVE_SCANNER_VERSION_HOLD');
        $output=$this->boundedWorkerOutput(array_merge([$scanner],self::SCAN_OPTIONS,[$original]),180,131072);
        if(!preg_match('/^Scanned files:\s+1\s*$/m',$output)||!preg_match('/^Infected files:\s+0\s*$/m',$output))
            throw new RuntimeException('PI_ARCHIVE_SCANNER_SUMMARY_HOLD');
        $this->source($original,$sha);$this->pinnedWorker($scanner,$pin);
        return [$version,self::SCAN_OPTIONS,$output];
    }

    /** Append-only scan sidecars, like existing native windows. Qualification,
     * sparse predecessor hashes and original bundle IDs are never rewritten. */
    private function scanRenewals(string $root,array $b):array
    {
        $base=$b;unset($base['qualification']['sparse_continuations']);
        $anchor=strtoupper(hash('sha256',$this->encode($base)));$q=$b['qualification'];
        $dir=dirname($this->archivePath($root,$anchor)).DIRECTORY_SEPARATOR.'.scan-renewals-'.$anchor;
        $previous=$anchor;$when=$q['observed_at']??null;$records=[];$files=[];
        if(!is_string($when)||strtotime($when)===false||strtotime($when)>time())throw new RuntimeException('PI_ARCHIVE_SCAN_TIME_HOLD');
        if(is_link($dir)||(file_exists($dir)&&!is_dir($dir)))throw new RuntimeException('PI_ARCHIVE_SCAN_PATH_HOLD');
        if(is_dir($dir)){
            if(realpath($dir)!==$dir||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($dir)&0077)!==0))
                throw new RuntimeException('PI_ARCHIVE_SCAN_PATH_HOLD');
            foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
                if($entry->isLink()||!$entry->isFile())throw new RuntimeException('PI_ARCHIVE_SCAN_PATH_HOLD');
                $name=$entry->getFilename();
                if(preg_match('/\A\.stage-[a-f0-9]{32}\z/D',$name))continue;
                if(!preg_match('/\A\d{5}-[A-F0-9]{64}\.json\z/D',$name)||count($files)>=512)
                    throw new RuntimeException('PI_ARCHIVE_SCAN_HISTORY_HOLD');
                $files[$name]=$entry->getPathname();
            }
            ksort($files,SORT_STRING);
            foreach($files as $name=>$path){
                $size=filesize($path);
                if(!is_int($size)||$size<1||$size>65536)throw new RuntimeException('PI_ARCHIVE_SCAN_SIZE_HOLD');
                $raw=file_get_contents($path,false,null,0,65537);$hash=is_string($raw)?strtoupper(hash('sha256',$raw)):'';
                if(!is_string($raw)||strlen($raw)!==$size||$name!==sprintf('%05d-%s.json',count($records)+1,$hash))
                    throw new RuntimeException('PI_ARCHIVE_SCAN_HASH_HOLD');
                $v=json_decode($raw,true,32,JSON_THROW_ON_ERROR);$at=strtotime($v['observed_at']??'');
                if(($v['schema']??null)!=='PI_RETAINED_SCAN_RENEWAL_V1'||($v['qualification_anchor']??null)!==$anchor
                    ||($v['source_sha256']??null)!==$b['source_sha256']||($v['predecessor_sha256']??null)!==$previous
                    ||($v['scanner_sha256']??null)!==$q['scanner_sha256']||($v['scan_options']??null)!==self::SCAN_OPTIONS
                    ||!preg_match('/\AClamAV\s+\d+\.\d+\.\d+\/\d+\/[^\r\n]{1,150}\z/D',$v['scanner_version']??'')
                    ||!preg_match('/\A[A-F0-9]{64}\z/D',$v['scan_output_sha256']??'')
                    ||($v['scan_exit']??null)!==0||($v['malware_scan']??null)!=='NO_DETECTION_BOUNDED_OFFICIAL_SIGNATURE_SCAN'
                    ||$at===false||$at>time()||$at<strtotime($when)||($v['numeric_admission']??null)!==0
                    ||($v['production_admission']??null)!=='DENIED')throw new RuntimeException('PI_ARCHIVE_SCAN_INTEGRITY_HOLD');
                $records[]=['file'=>$name,'sha256'=>$hash,'bytes'=>$size,'observed_at'=>$v['observed_at']];
                $when=$v['observed_at'];$previous=$hash;
            }
        }
        return ['schema'=>'PI_RETAINED_SCAN_STATUS_V1','qualification_anchor'=>$anchor,'source_sha256'=>$b['source_sha256'],
            'predecessor_sha256'=>$previous,'effective_observed_at'=>$when,'records'=>$records,
            'original_qualification_preserved'=>true,'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function scanFresh(array $receipt):bool
    {
        $when=strtotime($receipt['security_scan_renewal']['effective_observed_at']??$receipt['qualification']['observed_at']??'');
        return $when!==false&&$when<=time()&&time()-$when<=86400;
    }

    private function writePrivateRecord(string $dir,string $name,string $raw,bool $replace=false):void
    {
        if(!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('PI_ARCHIVE_SCAN_PATH_HOLD');
        if(is_link($dir)||realpath($dir)!==$dir||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($dir)&0077)!==0))
            throw new RuntimeException('PI_ARCHIVE_SCAN_PATH_HOLD');
        $target=$dir.DIRECTORY_SEPARATOR.$name;
        if(is_link($target)||(!$replace&&file_exists($target)))throw new RuntimeException('PI_ARCHIVE_SCAN_EXISTS_HOLD');
        $tmp=$dir.DIRECTORY_SEPARATOR.'.stage-'.bin2hex(random_bytes(16));$fp=fopen($tmp,'xb');
        try{
            if(!$fp)throw new RuntimeException('PI_ARCHIVE_SCAN_WRITE_HOLD');$this->privateFile($tmp);
            if(fwrite($fp,$raw)!==strlen($raw)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))
                throw new RuntimeException('PI_ARCHIVE_SCAN_WRITE_HOLD');
        }finally{if(is_resource($fp))fclose($fp);}
        if(is_link($target)||(!$replace&&file_exists($target))||!rename($tmp,$target))throw new RuntimeException('PI_ARCHIVE_SCAN_COMMIT_HOLD');
    }

    /** Server-only; caller holds the existing tenant capacity lock. Force only
     * requests another bounded scan; it cannot override any failed scan gate. */
    public function renewRetainedScan(string $root,string $id,string $scanner,string $pin,?callable $reserve=null,bool $force=false):array
    {
        if($reserve===null)throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        $p=$this->inspectDocument($root,$id);
        if(($p['state']??null)!=='QUARANTINED_ORIGINAL_VERIFIED'||!isset($p['qualification']))
            throw new RuntimeException('PI_ARCHIVE_SCAN_QUALIFICATION_HOLD');
        if($pin!==$p['qualification']['scanner_sha256'])throw new RuntimeException('PI_ARCHIVE_SCAN_WORKER_DRIFT_HOLD');
        $this->pinnedWorker($scanner,$pin);
        $manifest=$this->archivePath($root,$id).DIRECTORY_SEPARATOR.'bundle.json';$raw=file_get_contents($manifest);
        if(!is_string($raw)||strtoupper(hash('sha256',$raw))!==$id)throw new RuntimeException('PI_ARCHIVE_HASH_HOLD');
        $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);$status=$this->scanRenewals($root,$b);
        if(!$force&&$this->scanFresh($p))return $status+['action'=>'RECENT_SCAN_REUSED_NO_EXECUTION'];
        if(count($status['records'])>=512)throw new RuntimeException('PI_ARCHIVE_SCAN_HISTORY_HOLD');
        [$version,$options,$scan]=$this->scanOriginal($this->archivePath($root,$id).DIRECTORY_SEPARATOR.'source.pdf',$p['source_sha256'],$scanner,$pin);
        $v=['schema'=>'PI_RETAINED_SCAN_RENEWAL_V1','qualification_anchor'=>$status['qualification_anchor'],
            'source_sha256'=>$p['source_sha256'],'predecessor_sha256'=>$status['predecessor_sha256'],
            'observed_at'=>gmdate('c'),'scanner_version'=>$version,'scanner_sha256'=>$pin,'scan_options'=>$options,
            'scan_exit'=>0,'scan_output_sha256'=>strtoupper(hash('sha256',$scan)),
            'malware_scan'=>'NO_DETECTION_BOUNDED_OFFICIAL_SIGNATURE_SCAN','numeric_admission'=>0,'production_admission'=>'DENIED'];
        $bytes=$this->encode($v);$hash=strtoupper(hash('sha256',$bytes));$reserve(strlen($bytes));
        $dir=dirname($manifest,2).DIRECTORY_SEPARATOR.'.scan-renewals-'.$status['qualification_anchor'];
        $this->writePrivateRecord($dir,sprintf('%05d-%s.json',count($status['records'])+1,$hash),$bytes);
        if(file_get_contents($manifest)!==$raw)throw new RuntimeException('PI_ARCHIVE_HASH_HOLD');
        return $this->scanRenewals($root,$b)+['action'=>'IMMUTABLE_SCAN_RENEWED_NO_EXTRACTION'];
    }

    public function qualifyRetainedPublicOriginal(string $root,string $parent,string $scanner,string $scannerSha,
        string $pdfInfo,string $pdfInfoSha,string $extractor,string $extractorSha,?callable $reserve=null,
        int $ocrBudget=0,array $visualWorkers=[],?int $windowFirstThreshold=null):array
    {
        if($reserve===null)throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        $p=$this->inspectDocument($root,$parent);
        if($p['state']!=='QUARANTINED_ORIGINAL_VERIFIED'||isset($p['qualification']))
            throw new RuntimeException('PI_ARCHIVE_QUALIFICATION_PARENT_HOLD');
        $dir=$this->archivePath($root,$parent);$original=$dir.DIRECTORY_SEPARATOR.'source.pdf';$sha=$p['source_sha256'];
        if($windowFirstThreshold!==null&&($windowFirstThreshold<21||$windowFirstThreshold>10000))
            throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_POLICY_HOLD');
        if($ocrBudget<0||$ocrBudget>4||($ocrBudget===0&&$visualWorkers!==[])
            ||($ocrBudget>0&&array_keys($visualWorkers)!==['pdftoppm','tesseract']))
            throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_SCOPE_HOLD');
        foreach($visualWorkers as $binding){
            if(!is_array($binding)||!is_string($binding['path']??null)||!is_string($binding['sha256']??null))
                throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_SCOPE_HOLD');
            $this->pinnedWorker($binding['path'],$binding['sha256']);
        }
        // Verify all explicit bindings before executing even the scanner.
        foreach([[$scanner,$scannerSha],[$pdfInfo,$pdfInfoSha],[$extractor,$extractorSha]] as [$exe,$pin])$this->pinnedWorker($exe,$pin);
        [$version,$args,$scan]=$this->scanOriginal($original,$sha,$scanner,$scannerSha);
        $info=$this->boundedWorkerOutput([$pdfInfo,$original],30,131072);
        if(!preg_match('/^Pages:\s+([1-9]\d{0,4})\s*$/m',$info,$m)||(int)$m[1]>10000)
            throw new RuntimeException('PI_ARCHIVE_SCANNED_PAGE_COUNT_HOLD');
        $pages=(int)$m[1];$this->source($original,$sha);$this->pinnedWorker($pdfInfo,$pdfInfoSha);
        // Explicit extractor binding uses the existing all-lines inventory;
        // NativePdfAnnexIntelligence returns exactly one command in this mode.
        $extractorScope='EXPLICIT_POPPLER_NO_FALLBACK';$nativeHold=null;
        $windowFirst=$windowFirstThreshold!==null&&$pages>=$windowFirstThreshold;
        try{
            // An explicit bounded strategy avoids an expensive known-large full read.
            // This is a scope decision, not an observed parser failure.
            if($windowFirst)throw new RuntimeException('PI_RDI_NATIVE_WINDOW_POLICY_HOLD');
            $inventory=(new FullDocumentInventory)->read($original,$sha,$pages,$extractor,false,null,true);
            $catalogue=(new DocumentEvidenceCatalogue)->fromInventory($p['document_id'],$inventory);
        }catch(RuntimeException $e){
            // Preserve the actual full-read hold, and retain only a separately
            // bounded native prefix. Never describe a prefix as full coverage.
            $nativeHold=$e->getMessage();
            if($pages<=20||!in_array($nativeHold,['PI_RDI_FULL_LINE_LIMIT_HOLD','PI_RDI_TEXT_SIZE_HOLD',
                'PI_RDI_STDERR_SIZE_HOLD','PI_RDI_EXPLICIT_EXTRACTOR_TIMEOUT_HOLD','PI_RDI_EXPLICIT_EXTRACTOR_EXIT_HOLD',
                'PI_RDI_PAGE_COUNT_HOLD','PI_RDI_TEXT_BOUNDARY_HOLD','PI_RDI_EXTRACTOR_OR_PAGE_COUNT_HOLD','PI_RDI_NATIVE_WINDOW_POLICY_HOLD'],true))throw $e;
            $this->source($original,$sha);$this->pinnedWorker($extractor,$extractorSha);
            $prefix=$this->boundedWorkerOutput([$extractor,'-f','1','-l','20','-layout','-enc','UTF-8',$original,'-'],75,2000000);
            $inventory=(new FullDocumentInventory)->inventory($prefix,20,true)+['source_sha256'=>$sha,'engine'=>'EXPLICIT_POPPLER_PREFIX'];
            $catalogue=(new DocumentEvidenceCatalogue)->fromInventory($p['document_id'],$inventory);
            $catalogue['coverage']['scope']='NATIVE_PREFIX_PAGE_SAMPLE';
            $catalogue['coverage']['source_physical_pages']=$pages;
            $catalogue['coverage']['sample_pages']=[1,20];
            $catalogue['coverage']['complete_document_scope']=false;
            $extractorScope='EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK';
        }
        $this->source($original,$sha);$this->pinnedWorker($extractor,$extractorSha);
        // Re-read the immutable parent manifest, verify exact bytes, never rewrite it.
        $parentRaw=file_get_contents($dir.DIRECTORY_SEPARATOR.'bundle.json');
        if(!is_string($parentRaw)||!hash_equals($parent,strtoupper(hash('sha256',$parentRaw))))
            throw new RuntimeException('PI_ARCHIVE_QUALIFICATION_PARENT_HOLD');
        $data=json_decode($parentRaw,true,96,JSON_THROW_ON_ERROR);
        $data['qualification']=['schema'=>'PI_PUBLIC_ORIGINAL_SCAN_NATIVE_CANDIDATE_V1','parent_bundle_id'=>$parent,
            'source_sha256'=>$sha,'observed_at'=>gmdate('c'),'scanner'=>'ClamAV','scanner_version'=>$version,
            'scanner_sha256'=>$scannerSha,'scan_options'=>$args,'scan_exit'=>0,
            'scan_output_sha256'=>strtoupper(hash('sha256',$scan)),
            'malware_scan'=>'NO_DETECTION_BOUNDED_OFFICIAL_SIGNATURE_SCAN','pdfinfo_sha256'=>$pdfInfoSha,
            'pdfinfo_output_sha256'=>strtoupper(hash('sha256',$info)),'physical_pages'=>$pages,
            'extractor_sha256'=>$extractorSha,'extractor_scope'=>$extractorScope,
            'candidate_catalogue'=>$catalogue,'privacy_review'=>'NOT_ASSESSED','worker_operational_approval'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if($nativeHold!==null)$data['qualification']['native_full_read_hold']=$nativeHold;
        if($windowFirst)$data['qualification']['native_read_strategy']=['mode'=>'CONFIGURED_WINDOW_FIRST','threshold_pages'=>$windowFirstThreshold,'full_read_attempted'=>false];
        if($ocrBudget>0&&$nativeHold===null){
            $plan=(new UniversalNativeDocumentAcquisition)->sparsePagePlan($catalogue,$ocrBudget);
            $attempts=$this->runSparseBatch($original,$sha,$pages,$p['document_id'],$plan,$visualWorkers);
            $data['qualification']['sparse_recovery']=['schema'=>'PI_RETAINED_SPARSE_RECOVERY_V1','plan'=>$plan,
                'worker_sha256'=>array_map(static fn($b)=>$b['sha256'],$visualWorkers),'attempts'=>$attempts,
                'native_preserved'=>true,'semantic_accuracy'=>'NOT_ASSESSED','visual_completeness'=>'NOT_ASSESSED',
                'numeric_admission'=>0,'production_admission'=>'DENIED'];
        }
        return $this->publishDocument($root,$original,$sha,'pdf',$data,$reserve);
    }

    /** Shared OCR batch; no re-download, native extraction or hidden retry. */
    private function runSparseBatch(string $original,string $sha,int $pages,string $documentId,array $plan,array $visualWorkers):array
    {
        $visual=new VisualDocumentEvidence(array_map(static fn($b)=>$b['path'],$visualWorkers));
        $attempts=[];
        foreach($plan['selected_pages'] as $page){
            foreach($visualWorkers as $b)$this->pinnedWorker($b['path'],$b['sha256']);
            $this->source($original,$sha);
            try{
                $view=$visual->read($original,$sha,$page,$pages,true);
                $ocr=(new DocumentEvidenceCatalogue)->fromInventory($documentId,$view);
                $attempts[]=['page'=>$page,'state'=>$ocr['fragment_count']?'OCR_CANDIDATE_ONLY':'OCR_NO_WORDS_REVIEW_REQUIRED',
                    'inventory'=>$view];
            }catch(RuntimeException $e){
                if(!in_array($e->getMessage(),['PI_VISUAL_TESSERACT_UNAVAILABLE_HOLD','PI_VISUAL_POPPLER_UNAVAILABLE_HOLD',
                    'PI_VISUAL_PROCESS_EXIT_HOLD','PI_VISUAL_PROCESS_TIMEOUT_HOLD','PI_VISUAL_OUTPUT_LIMIT_HOLD',
                    'PI_VISUAL_STDERR_LIMIT_HOLD','PI_VISUAL_LANGUAGE_UNAVAILABLE_HOLD'],true))throw $e;
                $attempts[]=['page'=>$page,'state'=>'OCR_EXECUTION_HOLD','reason'=>$e->getMessage()];
            }
            $this->source($original,$sha);
            foreach($visualWorkers as $b)$this->pinnedWorker($b['path'],$b['sha256']);
        }
        return $attempts;
    }

    /** Continue from the last immutable qualification. No repeated native
     * parsing, no replacement of earlier observations, no HTTP admission.
     * A recent exact-source scan and the same explicit worker pins are required.
     */
    public function resumeRetainedSparseRecovery(string $root,string $parent,int $budget,array $visualWorkers,?callable $reserve=null):array
    {
        if($reserve===null)throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        if($budget<1||$budget>4||array_keys($visualWorkers)!==['pdftoppm','tesseract'])
            throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_SCOPE_HOLD');
        $p=$this->inspectDocument($root,$parent);$q=$p['qualification']??null;
        $first=$q['sparse_recovery']??null;
        if($p['state']!=='QUARANTINED_ORIGINAL_VERIFIED'||!is_array($first))
            throw new RuntimeException('PI_ARCHIVE_SPARSE_RESUME_PARENT_HOLD');
        $history=$q['sparse_continuations']??[];
        $last=$history?end($history):$first;
        if(!$last['plan']['deferred_pages'])return $p;
        // Do not permit an old scan or a changed worker to authorize new parsing.
        if(!$this->scanFresh($p))
            throw new RuntimeException('PI_ARCHIVE_SPARSE_SCAN_STALE_HOLD');
        $pins=[];
        foreach($visualWorkers as $name=>$b){
            if(!is_array($b)||!is_string($b['path']??null)||!is_string($b['sha256']??null))
                throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_SCOPE_HOLD');
            $this->pinnedWorker($b['path'],$b['sha256']);$pins[$name]=$b['sha256'];
        }
        if($pins!==$first['worker_sha256'])throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_DRIFT_HOLD');
        if(count($history)>=31)throw new RuntimeException('PI_ARCHIVE_SPARSE_HISTORY_LIMIT_HOLD');
        $dir=$this->archivePath($root,$parent);$original=$dir.DIRECTORY_SEPARATOR.'source.pdf';$sha=$p['source_sha256'];
        $raw=file_get_contents($dir.DIRECTORY_SEPARATOR.'bundle.json');
        if(!is_string($raw)||!hash_equals($parent,strtoupper(hash('sha256',$raw))))
            throw new RuntimeException('PI_ARCHIVE_SPARSE_RESUME_PARENT_HOLD');
        $data=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
        $attempted=array_merge($last['plan']['previously_attempted_pages']??[],$last['plan']['selected_pages']);
        $native=$data['qualification']['candidate_catalogue'];
        $plan=(new UniversalNativeDocumentAcquisition)->sparsePagePlan($native,$budget,$attempted);
        $attempts=$this->runSparseBatch($original,$sha,$q['physical_pages'],$p['document_id'],$plan,$visualWorkers);
        $data['qualification']['sparse_continuations'][]=['schema'=>'PI_RETAINED_SPARSE_RECOVERY_V1',
            'predecessor_bundle_id'=>$parent,'plan'=>$plan,'worker_sha256'=>$pins,'attempts'=>$attempts,
            'native_preserved'=>true,'semantic_accuracy'=>'NOT_ASSESSED','visual_completeness'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        return $this->publishDocument($root,$original,$sha,'pdf',$data,$reserve);
    }

    /**
     * Resolve a stale checkpoint using existing immutable archive manifests.
     * No mutable cursor or network. A fork or exceeded search bound is a HOLD.
     */
    public function retainedSparseHead(string $root,string $anchor):array
    {
        return $this->resolveSparseHead($root,$anchor,$this->sparseManifestIndex($root));
    }

    /** Read the bounded archive namespace once. Store only lineage metadata,
     * not raw text or manifests. Every selected head is independently inspected.
     */
    private function quarantineManifests(string $root):\Generator
    {
        $dir=dirname($this->archivePath($root,str_repeat('A',64)));
        if(config('pi.document_evidence.archive_index_enabled',false)===true){
            foreach($this->archiveRoutingIndex($dir) as $id=>$header)if($header!==null)yield $id=>$header;
            return;
        }
        $count=0;$bytes=0;
        foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
            if($entry->isLink())throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_PATH_HOLD');
            $id=$entry->getFilename();
            if(!preg_match('/\A[A-F0-9]{64}\z/D',$id)||!$entry->isDir())continue;
            if(++$count>512)throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_SEARCH_LIMIT_HOLD');
            $manifest=$this->archivePath($root,$id).DIRECTORY_SEPARATOR.'bundle.json';
            if(is_link($manifest)||!is_file($manifest))throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
            $size=filesize($manifest);
            if(!is_int($size)||$size<1||$size>self::MAX_BYTES||$bytes+$size>268435456)
                throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_SEARCH_LIMIT_HOLD');
            $bytes+=$size;
            $raw=file_get_contents($manifest);
            if(!is_string($raw)||strlen($raw)!==$size||!hash_equals($id,strtoupper(hash('sha256',$raw))))
                throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
            $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
            if(($b['schema']??null)==='PI_DOCUMENT_ARCHIVE_QUARANTINE_V1')yield $id=>$b;
        }
    }

    /** Derived routing metadata only. Immutable manifest IDs remain the authority.
     * A cold/revalidation tick is bounded by the original 512/256MiB budget.
     * Never yield partial inventory: a new/forked lineage must be discovered
     * before any scheduler decision. Every selected bundle is still inspected.
     */
    private function archiveRoutingIndex(string $root):array
    {
        $secret=config('app.key');
        if(!is_string($secret)||strlen($secret)<32||config('cache.stores.file.driver')!=='file')
            throw new RuntimeException('PI_ARCHIVE_INDEX_CONFIGURATION_HOLD');
        $key='pi:archive-routing-v1:'.hash('sha256',$root);
        $cache=\Illuminate\Support\Facades\Cache::store('file');
        $previous=[];$stored=$cache->get($key);
        if(is_string($stored)&&strlen($stored)<=24000000){
            try{
                $envelope=json_decode($stored,true,96,JSON_THROW_ON_ERROR);
                $payload=$envelope['payload']??null;$mac=$envelope['mac']??null;
                if(is_string($payload)&&is_string($mac)&&hash_equals(hash_hmac('sha256',$key."\0".$payload,$secret),$mac)){
                    $v=json_decode($payload,true,96,JSON_THROW_ON_ERROR);
                    if(($v['schema']??null)==='PI_ARCHIVE_ROUTING_INDEX_V1'&&is_array($v['rows']??null)&&count($v['rows'])<=10000)
                        $previous=$v['rows'];
                }
            }catch(\JsonException){$previous=[];}
        }
        $rows=[];$headers=[];$cold=0;$bytes=0;$pending=false;$now=time();
        foreach(new \FilesystemIterator($root,\FilesystemIterator::SKIP_DOTS) as $entry){
            if($entry->isLink())throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_PATH_HOLD');
            $id=$entry->getFilename();
            if(!preg_match('/\A[A-F0-9]{64}\z/D',$id)||!$entry->isDir())continue;
            if(count($headers)>=10000)throw new RuntimeException('PI_ARCHIVE_INDEX_ENTRY_LIMIT_HOLD');
            $manifest=$this->archivePath($root,$id).DIRECTORY_SEPARATOR.'bundle.json';
            clearstatcache(true,$manifest);
            if(is_link($manifest)||!is_file($manifest))throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
            $stat=stat($manifest);
            if($stat===false||$stat['size']<1||$stat['size']>self::MAX_BYTES)
                throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
            $fingerprint=[$stat['size'],$stat['mtime'],$stat['ctime'],$stat['ino'],$stat['dev']];
            $old=$previous[$id]??null;
            // Exact content address plus authenticated previously verified header.
            // Stat checks detect ordinary drift; periodic rehash is bounded.
            // Nonselected same-stat corruption is not a new accepted observation.
            if(is_array($old)&&($old['stat']??null)===$fingerprint&&is_int($old['verified_at']??null)
                &&$old['verified_at']<=$now&&$now-$old['verified_at']<86400&&array_key_exists('header',$old)
                &&($old['header']===null||is_array($old['header']))){
                $rows[$id]=$old;$headers[$id]=$old['header'];continue;
            }
            if($cold>=512||$bytes+$stat['size']>268435456){
                $pending=true;$headers[$id]=null;continue;
            }
            $cold++;$bytes+=$stat['size'];
            $raw=file_get_contents($manifest,false,null,0,self::MAX_BYTES+1);
            if(!is_string($raw)||strlen($raw)!==$stat['size']||!hash_equals($id,strtoupper(hash('sha256',$raw))))
                throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
            $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
            $header=null;
            if(($b['schema']??null)==='PI_DOCUMENT_ARCHIVE_QUARANTINE_V1'){
                $header=['source_sha256'=>$b['source_sha256']??null,'observation_receipt_path'=>$b['observation_receipt_path']??null];
                if(isset($b['qualification'])){
                    if(!is_array($b['qualification']))throw new RuntimeException('PI_ARCHIVE_QUALIFICATION_CONTRACT_HOLD');
                    $q=$b['qualification'];$header['qualification']=['extractor_scope'=>$q['extractor_scope']??null,'parent_bundle_id'=>$q['parent_bundle_id']??null];
                    if(isset($q['sparse_recovery'])){
                        $chain=$q['sparse_continuations']??[];
                        if(!is_array($chain)||!array_is_list($chain)||count($chain)>31)
                            throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
                        $header['qualification']['sparse_recovery']=true;
                        $header['qualification']['sparse_continuations']=array_map(static fn($v)=>['predecessor_bundle_id'=>is_array($v)?($v['predecessor_bundle_id']??null):null],$chain);
                    }
                }
            }
            $rows[$id]=['stat'=>$fingerprint,'verified_at'=>$now,'header'=>$header];$headers[$id]=$header;
        }
        ksort($rows,SORT_STRING);ksort($headers,SORT_STRING);
        if($rows!==$previous){
            $payload=$this->encode(['schema'=>'PI_ARCHIVE_ROUTING_INDEX_V1','rows'=>$rows]);
            $raw=$this->encode(['payload'=>$payload,'mac'=>hash_hmac('sha256',$key."\0".$payload,$secret)]);
            if(!$cache->forever($key,$raw))throw new RuntimeException('PI_ARCHIVE_INDEX_WRITE_HOLD');
        }
        if($pending)throw new RuntimeException('PI_ARCHIVE_INDEX_BUILD_PENDING');
        return $headers;
    }

    private function sparseManifestIndex(string $root):array
    {
        $index=[];
        foreach($this->quarantineManifests($root) as $id=>$b){
            if(!isset($b['qualification']['sparse_recovery']))continue;
            $q=$b['qualification'];$chain=$q['sparse_continuations']??[];
            $sha=$b['source_sha256']??null;$parent=$q['parent_bundle_id']??null;
            if(!is_string($sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)
                ||!is_string($parent)||!preg_match('/\A[A-F0-9]{64}\z/D',$parent)
                ||!is_array($chain)||!array_is_list($chain)||count($chain)>31)
                throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
            $ancestors=array_column($chain,'predecessor_bundle_id');
            if(count($ancestors)!==count($chain)||count(array_unique($ancestors,SORT_REGULAR))!==count($ancestors))
                throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
            foreach($ancestors as $ancestor)if(!is_string($ancestor)||!preg_match('/\A[A-F0-9]{64}\z/D',$ancestor)||$ancestor===$id)
                throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_MANIFEST_HOLD');
            $index[$id]=['source_sha256'=>$sha,'parent'=>$parent,'lineage_root'=>$ancestors[0]??$id,'ancestors'=>$ancestors];
        }
        ksort($index,SORT_STRING);return $index;
    }

    private function resolveSparseHead(string $root,string $anchor,array $index):array
    {
        $base=$this->inspectDocument($root,$anchor);$q=$base['qualification']??null;
        if(($base['state']??null)!=='QUARANTINED_ORIGINAL_VERIFIED'||!isset($q['sparse_recovery'])||!isset($index[$anchor]))
            throw new RuntimeException('PI_ARCHIVE_SPARSE_RESUME_PARENT_HOLD');
        $entry=$index[$anchor];$candidates=[];
        foreach($index as $id=>$v){
            if($v['source_sha256']!==$entry['source_sha256']||$v['parent']!==$entry['parent']
                ||$v['lineage_root']!==$entry['lineage_root'])continue;
            $candidates[$id]=$v;
        }
        uasort($candidates,static fn($a,$b)=>count($b['ancestors'])<=>count($a['ancestors']));
        $id=array_key_first($candidates);$best=$candidates[$id];
        foreach(array_keys($candidates) as $candidate)
            if($candidate!==$id&&!in_array($candidate,$best['ancestors'],true))
                throw new RuntimeException('PI_ARCHIVE_SPARSE_HEAD_FORK_HOLD');
        return $id===$anchor?$base:$this->inspectDocument($root,$id);
    }

    /** Automatically discover existing qualified lineages in this tenant only.
     * Distinct initial qualifications for one source remain an explicit HOLD.
     * The returned anchor is an existing bundle even after a partial restore.
     */
    private function admittedSparseAnchors(array $index):array
    {
        $groups=[];
        foreach($index as $id=>$v)$groups[$v['source_sha256']][$v['lineage_root']][]=$id;
        $anchors=[];$holds=[];
        foreach($groups as $sha=>$lineages){
            if(count($lineages)!==1){
                $holds[]=['source_sha256'=>$sha,'state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_QUEUE_DUPLICATE_SOURCE_HOLD'];continue;
            }
            $ids=reset($lineages);
            usort($ids,static fn($a,$b)=>[count($index[$b]['ancestors']),$b]<=>[count($index[$a]['ancestors']),$a]);
            $anchors[]=$ids[0];
        }
        sort($anchors,SORT_STRING);return ['anchors'=>$anchors,'holds'=>$holds];
    }

    /** One scheduler-ready step under the existing capacity lock. A repeated
     * request returns the recovered head without advancing twice. No activation.
     */
    public function advanceRetainedSparseRecovery(string $root,string $expectedHead,int $budget,array $visualWorkers,
        int $limit,int $warningPercent):array
    {
        if($budget<1||$budget>4)throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_SCOPE_HOLD');
        return $this->withArchiveCapacity($root,$limit,$warningPercent,0,function(callable $reserve)use($root,$expectedHead,$budget,$visualWorkers):array{
            $current=$this->retainedSparseHead($root,$expectedHead);
            if($current['bundle_id']!==$expectedHead){
                $result=$current;$action='STALE_CHECKPOINT_RECONCILED_NO_OCR';
            }else{
                $q=$current['qualification'];$history=$q['sparse_continuations']??[];
                $last=$history?end($history):$q['sparse_recovery'];
                if(!$last['plan']['deferred_pages']){
                    $result=$current;$action='NO_UNATTEMPTED_PAGES';
                }else{
                    $result=$this->resumeRetainedSparseRecovery($root,$expectedHead,$budget,$visualWorkers,$reserve);
                    $action='BOUNDED_BATCH_ATTEMPTED';
                }
            }
            $q=$result['qualification'];$batches=array_merge([$q['sparse_recovery']],$q['sparse_continuations']??[]);
            $last=end($batches);$holds=[];$candidatePages=[];
            foreach($batches as $batch)foreach($batch['attempts'] as $a){
                if($a['state']==='OCR_CANDIDATE_ONLY')$candidatePages[]=$a['page'];
                else $holds[]=['page'=>$a['page'],'state'=>$a['state'],'reason'=>$a['reason']??null];
            }
            $result['recovery_checkpoint']=['schema'=>'PI_RETAINED_SPARSE_STEP_V1','requested_head'=>$expectedHead,
                'current_head'=>$result['bundle_id'],'action'=>$action,'candidate_pages'=>$candidatePages,
                'held_pages'=>$holds,'deferred_pages'=>$last['plan']['deferred_pages'],
                'state'=>$last['plan']['deferred_pages']?'DEFERRED_WORK_REMAINS':($holds?'ATTEMPTS_COMPLETE_WITH_HOLDS':'ATTEMPTS_COMPLETE_CANDIDATES_ONLY'),
                'network_used'=>false,'native_reparsed'=>false,'semantic_accuracy'=>'NOT_ASSESSED',
                'numeric_admission'=>0,'production_admission'=>'DENIED'];
            return $result;
        });
    }

    /** Explicit owner-configured single-document pilot. No discovery scan,
     * arbitrary tenant selection, raw path input or operational activation.
     * A tick can advance at most one bounded batch; immutable history is the cursor.
     */
    /** Existing Laravel file-cache atomic lock and bounded checkpoint retry.
     * Operational intent only; verified archive history is still authoritative.
     * Cache eviction can reset the retry budget; preserve the operational cache.
     */
    private function continuationKey(string $kind,string $tenant,string $checkpoint):string
    {
        $key='pi:retained-continuation:'.hash('sha256',$kind."\0".$tenant."\0".$checkpoint);
        $this->continuationRoots[$key]=$this->tenantArchiveRoot($tenant,false,false);
        return $key;
    }

    private function continuationPath(string $key):string
    {
        $root=$this->continuationRoots[$key]??null;
        if(!is_string($root))throw new RuntimeException('PI_ARCHIVE_CONTINUATION_SCOPE_HOLD');
        $this->archivePath($root,str_repeat('A',64));
        return $root.DIRECTORY_SEPARATOR.'.continuation-'.hash('sha256',$key).'.json';
    }

    private function continuationLock(string $key)
    {
        $lock=$this->continuationPath($key).'.lock';
        if(is_link($lock)||(file_exists($lock)&&!is_file($lock)))throw new RuntimeException('PI_ARCHIVE_CONTINUATION_LOCK_HOLD');
        $fp=fopen($lock,'c+b');
        if(!$fp)throw new RuntimeException('PI_ARCHIVE_CONTINUATION_LOCK_HOLD');
        $this->privateFile($lock);
        if(!flock($fp,LOCK_EX|LOCK_NB)){fclose($fp);return false;}
        return $fp;
    }

    private function writeContinuationState(string $key,array $state):void
    {
        $path=$this->continuationPath($key);
        $raw=$this->encode(['schema'=>'PI_RETAINED_RETRY_STATE_V1','key_sha256'=>strtoupper(hash('sha256',$key)),
            'state_sha256'=>strtoupper(hash('sha256',$this->encode($state))),'state'=>$state]);
        $this->writePrivateRecord(dirname($path),basename($path),$raw,true);
    }

    /** Operational state is private archive data, not Laravel cache. Import
     * an existing legacy budget once under a process lock; never dual-write. */
    private function continuationState(string $key,bool $locked=false):array
    {
        $fp=null;
        if(!$locked){
            $fp=$this->continuationLock($key);
            if($fp===false)return ['state'=>'COOLDOWN','reason'=>'PI_ARCHIVE_CONTINUATION_BUSY_HOLD'];
        }
        try{
        $path=$this->continuationPath($key);$exists=file_exists($path);
        if(is_link($path)||($exists&&!is_file($path)))throw new RuntimeException('PI_ARCHIVE_CONTINUATION_RETRY_STATE_HOLD');
        if($exists){
            $raw=file_get_contents($path,false,null,0,8193);
            try{$envelope=is_string($raw)&&strlen($raw)<=8192?json_decode($raw,true,16,JSON_THROW_ON_ERROR):null;}
            catch(\JsonException){throw new RuntimeException('PI_ARCHIVE_CONTINUATION_RETRY_STATE_HOLD');}
            $p=$envelope['state']??null;
            if(!is_array($p)||($envelope['schema']??null)!=='PI_RETAINED_RETRY_STATE_V1'
                ||($envelope['key_sha256']??null)!==strtoupper(hash('sha256',$key))
                ||($envelope['state_sha256']??null)!==strtoupper(hash('sha256',$this->encode($p))))
                throw new RuntimeException('PI_ARCHIVE_CONTINUATION_RETRY_STATE_HOLD');
        }else{
            $default=['attempts'=>0,'next_at'=>0,'terminal'=>false,'reason'=>null];
            $p=config('cache.stores.file.driver')==='file'?\Illuminate\Support\Facades\Cache::store('file')->get($key,$default):$default;
        }
        if(!is_array($p)||array_diff(array_keys($p),['attempts','next_at','terminal','reason'])
            ||!is_int($p['attempts']??null)||$p['attempts']<0||$p['attempts']>3
            ||!is_int($p['next_at']??null)||$p['next_at']<0||!is_bool($p['terminal']??null)
            ||(($p['reason']??null)!==null&&(!is_string($p['reason'])||!preg_match('/\A[A-Z0-9_]{1,100}\z/D',$p['reason'])))){
            if(!$exists)$this->writeContinuationState($key,['attempts'=>3,'next_at'=>0,'terminal'=>true,'reason'=>'PI_ARCHIVE_CONTINUATION_RETRY_STATE_HOLD']);
            throw new RuntimeException('PI_ARCHIVE_CONTINUATION_RETRY_STATE_HOLD');
        }
        $p+=['reason'=>null];
        if(!$exists)$this->writeContinuationState($key,$p);
        return $p+['state'=>$p['reason']==='COMPLETED'?'COMPLETE':($p['terminal']||$p['attempts']>=3?'HOLD':($p['next_at']>time()?'COOLDOWN':'READY'))];
        }finally{if(is_resource($fp)){flock($fp,LOCK_UN);fclose($fp);}}
    }

    private function runContinuation(string $key,callable $operation):array
    {
        // Separate from the existing tenant capacity lock: protects intent
        // across concurrent invocations, even during cache clearing. OS releases
        // flock after a crash; persisted intent still enforces cooldown/budget.
        $lock=$this->continuationLock($key);
        if($lock===false)return ['state'=>'COOLDOWN','reason'=>'PI_ARCHIVE_CONTINUATION_BUSY_HOLD'];
        try{
            $prior=$this->continuationState($key,true);
            if($prior['state']!=='READY')return $prior;
            $attempt=$prior['attempts']+1;
            $this->writeContinuationState($key,['attempts'=>$attempt,'next_at'=>time()+1800,'terminal'=>false,
                'reason'=>'INTERRUPTED_OR_IN_PROGRESS']);
            try{
                $result=$operation();
                $this->writeContinuationState($key,['attempts'=>$attempt,'next_at'=>0,'terminal'=>false,'reason'=>'COMPLETED']);
                return ['state'=>'TICK_OBSERVED','checkpoint'=>$result,'attempts'=>$attempt];
            }catch(RuntimeException|\JsonException $e){
                $reason=preg_match('/\API_[A-Z0-9_]{1,97}\z/D',$e->getMessage())
                    ?$e->getMessage():'PI_ARCHIVE_CONTINUATION_ITEM_HOLD';
                // Shared capacity/busy prerequisites are not document defects.
                // Wait without consuming its extraction attempt budget.
                $shared=in_array($reason,['PI_ARCHIVE_CAPACITY_BUSY_HOLD','PI_ARCHIVE_CAPACITY_LIMIT_HOLD',
                    'PI_ARCHIVE_VOLUME_HEADROOM_HOLD','PI_ARCHIVE_INDEX_BUILD_PENDING'],true);
                $retry=$shared||(in_array($reason,['PI_ARCHIVE_WORKER_TIMEOUT_HOLD',
                    'PI_RDI_EXPLICIT_EXTRACTOR_TIMEOUT_HOLD','PI_VISUAL_PROCESS_TIMEOUT_HOLD'],true)&&$attempt<3);
                $saved=['attempts'=>$shared?$prior['attempts']:$attempt,
                    'next_at'=>time()+($shared?900:1800*$attempt),'terminal'=>!$retry,'reason'=>$reason];
                $this->writeContinuationState($key,$saved);
                return $saved+['state'=>$retry?'COOLDOWN':'HOLD'];
            }
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }

    private function scanRenewalOpportunity(string $tenant,array $receipt):array
    {
        if(config('pi.document_evidence.scan_renewal_enabled',false)!==true)
            return ['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_SCAN_STALE_HOLD'];
        if(config('pi.document_evidence.qualification_worker_approved',false)!==true
            ||config('pi.document_evidence.qualification_tenant')!==$tenant)
            return ['state'=>'HOLD','reason'=>'PI_ARCHIVE_SCAN_RENEWAL_APPROVAL_HOLD'];
        $path=config('pi.document_evidence.qualification_workers.scanner.path');
        $pin=config('pi.document_evidence.qualification_workers.scanner.sha256');
        if(!is_string($path)||!is_string($pin)||$pin!==($receipt['qualification']['scanner_sha256']??null))
            return ['state'=>'HOLD','reason'=>'PI_ARCHIVE_SCAN_WORKER_DRIFT_HOLD'];
        $this->pinnedWorker($path,$pin);
        $checkpoint=$receipt['source_sha256'].'|'.($receipt['security_scan_renewal']['predecessor_sha256']??$receipt['qualification']['observed_at']);
        return $this->continuationState($this->continuationKey('scan',$tenant,$checkpoint))
            +['scanner_path'=>$path,'scanner_sha256'=>$pin,'checkpoint'=>$checkpoint];
    }

    private function scheduledScanRenewal(string $root,string $tenant,array $receipt,int $limit,int $warning):array
    {
        $ready=$this->scanRenewalOpportunity($tenant,$receipt);
        if($ready['state']!=='READY')return ['state'=>$ready['state'],'reason'=>$ready['reason']];
        return $this->runContinuation($this->continuationKey('scan',$tenant,$ready['checkpoint']),
            fn()=> $this->withArchiveCapacity($root,$limit,$warning,0,
                fn($reserve)=>$this->renewRetainedScan($root,$receipt['bundle_id'],$ready['scanner_path'],$ready['scanner_sha256'],$reserve)))
            +['action'=>'SECURITY_RENEWAL_ONLY','resume'=>'NEXT_SCHEDULED_TICK_NO_REPARSE'];
    }

    public function scheduledSparseTick():array
    {
        $base=['schema'=>'PI_SPARSE_SCHEDULE_TICK_V1','network_used'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(config('pi.document_evidence.enabled',false)!==true||config('pi.document_evidence.sparse_scheduled',false)!==true)
            return $base+['state'=>'DISABLED'];
        if(config('pi.document_evidence.sparse_worker_approved',false)!==true)
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_WORKER_APPROVAL_HOLD'];
        $tenant=config('pi.document_evidence.sparse_tenant');
        $anchor=config('pi.document_evidence.sparse_anchor');
        $configured=config('pi.document_evidence.sparse_anchors');
        $anchors=$configured===null||$configured===''?[$anchor]:
            (is_string($configured)?array_map('trim',explode(',',$configured)):[]);
        $automatic=config('pi.document_evidence.sparse_auto_admit',false)===true;
        if($automatic&&($anchor!==null&&$anchor!==''||$configured!==null&&$configured!==''))
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_QUEUE_CONFIG_HOLD'];
        if($automatic)$anchors=[];
        if((!$automatic&&count($anchors)<1)||count($anchors)>4||count(array_unique($anchors,SORT_REGULAR))!==count($anchors))
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_QUEUE_CONFIG_HOLD'];
        foreach($anchors as $id)if(!is_string($id)||!preg_match('/\A[A-F0-9]{64}\z/D',$id))
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_PILOT_CONFIG_HOLD'];
        if($anchor!==null&&$anchor!==''&&$configured!==null&&$configured!==''&&!in_array($anchor,$anchors,true))
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_QUEUE_CONFIG_HOLD'];
        $budget=filter_var(config('pi.document_evidence.sparse_budget'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4]]);
        $limit=filter_var(config('pi.document_evidence.archive_quota_bytes'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $warning=filter_var(config('pi.document_evidence.warning_percent'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99]]);
        if(!is_string($tenant)||$tenant===''||$budget===false||$limit===false||$warning===false)
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_PILOT_CONFIG_HOLD'];
        // Existing tenant namespace, explicit same-tenant anchor and owner pins.
        $workers=[];
        foreach(['pdftoppm','tesseract'] as $name){
            $path=config('pi.document_evidence.sparse_workers.'.$name.'.path');
            $pin=config('pi.document_evidence.sparse_workers.'.$name.'.sha256');
            if(!is_string($path)||!is_string($pin)||!preg_match('/\A[A-F0-9]{64}\z/D',$pin))
                return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_PILOT_CONFIG_HOLD'];
            $workers[$name]=['path'=>$path,'sha256'=>$pin];
        }
        try{
            $root=$this->tenantArchiveRoot($tenant,false,false);
            $index=$this->sparseManifestIndex($root);
            $observed=[];$heads=[];$sourceIds=[];
            if($automatic){
                $admission=$this->admittedSparseAnchors($index);
                $anchors=$admission['anchors'];$observed=$admission['holds'];
            }
            foreach($anchors as $id){
                try{
                    $head=$this->resolveSparseHead($root,$id,$index);$q=$head['qualification'];
                    // Two configured anchors for the same source are not two jobs.
                    // Explicitly hold duplicates rather than running competing lineages.
                    $sha=$head['source_sha256'];
                    if(isset($sourceIds[$sha]))return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_SPARSE_QUEUE_DUPLICATE_SOURCE_HOLD'];
                    $sourceIds[$sha]=true;
                    $history=$q['sparse_continuations']??[];
                    $last=$history?end($history):$q['sparse_recovery'];
                    $attempted=count($last['plan']['previously_attempted_pages']??[])+count($last['plan']['selected_pages']);
                    $deferred=count($last['plan']['deferred_pages']);
                    $status=$deferred?'READY':'NO_UNATTEMPTED_PAGES';$reason=null;
                    $renew=$deferred&&!$this->scanFresh($head);
                    if($renew){
                        $scan=$this->scanRenewalOpportunity($tenant,$head);
                        $status=$scan['state'];$reason=$scan['reason']??'PI_ARCHIVE_SCAN_RENEWAL_DUE';
                    }
                    $pins=array_map(static fn($b)=>$b['sha256'],$workers);
                    if($deferred&&$status==='READY'&&$pins!==$q['sparse_recovery']['worker_sha256']){
                        $status='HOLD';$reason='PI_ARCHIVE_SPARSE_WORKER_DRIFT_HOLD';
                    }
                    if($deferred&&$status==='READY'&&count($history)>=31){
                        $status='HOLD';$reason='PI_ARCHIVE_SPARSE_HISTORY_LIMIT_HOLD';
                    }
                    if($status==='READY'&&!$renew){
                        $retry=$this->continuationState($this->continuationKey('sparse',$tenant,$head['bundle_id']));
                        if($retry['state']!=='READY'){$status=$retry['state'];$reason=$retry['reason'];}
                    }
                    $observed[]=['anchor'=>$id,'head'=>$head['bundle_id'],'source_sha256'=>$sha,
                        'attempted_pages'=>$attempted,'deferred_pages'=>$deferred,'state'=>$status,'reason'=>$reason];
                    $heads[$id]=$head;
                }catch(RuntimeException $e){
                    $observed[]=['anchor'=>$id,'state'=>'HOLD','reason'=>preg_match('/\API_[A-Z0-9_]+\z/D',$e->getMessage())
                        ?$e->getMessage():'PI_ARCHIVE_SPARSE_QUEUE_ITEM_HOLD'];
                }
            }
            $nativeReady=[];
            if($automatic&&config('pi.document_evidence.native_window_visual_enabled',false)===true){
                $exclude=array_fill_keys(array_column($index,'source_sha256'),true);
                $bridge=$this->nativeVisualOpportunity($root,$tenant,$workers,$exclude);
                $observed=array_merge($observed,$bridge['queue']);$nativeReady=$bridge['ready'];
            }
            $ready=self::selectSparseQueueItem($observed);
            if($ready===null){
                $holds=array_filter($observed,static fn($v)=>$v['state']==='HOLD');
                $waiting=array_filter($observed,static fn($v)=>$v['state']==='COOLDOWN');
                return $base+['state'=>$holds?'HOLD':($waiting?'QUEUE_WAITING':'QUEUE_IDLE'),'reason'=>$holds?'PI_ARCHIVE_SPARSE_QUEUE_NO_READY_WITH_HOLDS':null,
                    'queue'=>$observed,'admission'=>$automatic?'EXISTING_QUALIFIED_TENANT_ARCHIVES':'EXPLICIT_ANCHORS'];
            }
            if(isset($nativeReady[$ready])){
                $job=$nativeReady[$ready];
                $out=$job['renew']?$this->scheduledScanRenewal($root,$tenant,$job['receipt'],$limit,$warning):
                    $this->runContinuation($job['key'],fn()=> $this->advanceNativeVisual($root,$ready,$job['page'],$workers,$limit,$warning));
                return $base+$out+['selected_anchor'=>$ready,'queue'=>$observed,'admission'=>'EXISTING_NATIVE_WINDOW_VISUAL'];
            }
            $headId=$heads[$ready]['bundle_id'];
            if(!$this->scanFresh($heads[$ready]))return $base+$this->scheduledScanRenewal($root,$tenant,$heads[$ready],$limit,$warning)
                +['selected_anchor'=>$ready,'queue'=>$observed];
            $out=$this->runContinuation($this->continuationKey('sparse',$tenant,$headId),
                fn()=> $this->advanceRetainedSparseRecovery($root,$headId,$budget,$workers,$limit,$warning)['recovery_checkpoint']);
            return $base+$out+['selected_anchor'=>$ready,'queue'=>$observed,
                'admission'=>$automatic?'EXISTING_QUALIFIED_TENANT_ARCHIVES':'EXPLICIT_ANCHORS'];
        }catch(RuntimeException $e){
            // No exception detail or paths in scheduled output. Preserve exact known HOLD.
            return $base+['state'=>'HOLD','reason'=>preg_match('/\API_[A-Z0-9_]+\z/D',$e->getMessage())
                ?$e->getMessage():'PI_ARCHIVE_SPARSE_TICK_HOLD'];
        }
    }

    /** Deterministic fairness from retained attempt counts; no reset-prone cursor.
     * HOLD and exhausted documents never consume a processing slot.
     */
    public static function selectSparseQueueItem(array $observations):?string
    {
        $ready=array_values(array_filter($observations,static fn($v)=>($v['state']??null)==='READY'));
        usort($ready,static fn($a,$b)=>[$a['attempted_pages'],$a['anchor']]<=>[$b['attempted_pages'],$b['anchor']]);
        return $ready[0]['anchor']??null;
    }

    /** Window sidecars are separate immutable observations tied to an existing
     * verified prefix archive. The original PDF is not duplicated per window.
     * Read-only status validates contiguous ranges and predecessor hashes.
     */
    public function nativeWindowStatus(string $root,string $prefix,bool $includeVisualRouting=false):array
    {
        $p=$this->inspectDocument($root,$prefix);$q=$p['qualification']??[];
        if(($p['state']??null)!=='QUARANTINED_ORIGINAL_VERIFIED'
            ||($q['extractor_scope']??null)!=='EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK')
            throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_PARENT_HOLD');
        $pages=$q['physical_pages'];$sha=$p['source_sha256'];$id=$p['document_id'];
        $dir=dirname($this->archivePath($root,$prefix)).DIRECTORY_SEPARATOR.'.native-windows-'.$prefix;
        $files=[];$bytes=0;
        if(is_link($dir)||(file_exists($dir)&&!is_dir($dir)))throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_PATH_HOLD');
        if(is_dir($dir)){
            if(realpath($dir)!==$dir||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($dir)&0077)!==0))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_PATH_HOLD');
            foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
                $name=$entry->getFilename();
                if($entry->isLink()||!$entry->isFile())throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_PATH_HOLD');
                // Crash staging files are retained and counted by archive quota.
                if(preg_match('/\A\.stage-[a-f0-9]{32}\z/D',$name))continue;
                if(!preg_match('/\A([0-9]{5})-([0-9]{5})\.json\z/D',$name,$m)||count($files)>=500)
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_FILE_HOLD');
                $files[$name]=[(int)$m[1],(int)$m[2]];
            }
        }
        ksort($files,SORT_STRING);$next=21;$previous=$prefix;$views=[];$fragments=$q['candidate_fragment_count'];
        $reader=new DocumentEvidenceCatalogue;$routing=[];
        if($includeVisualRouting){
            $raw=file_get_contents($this->archivePath($root,$prefix).DIRECTORY_SEPARATOR.'bundle.json',false,null,0,self::MAX_BYTES+1);
            if(!is_string($raw)||strtoupper(hash('sha256',$raw))!==$prefix)throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_INTEGRITY_HOLD');
            $native=json_decode($raw,true,96,JSON_THROW_ON_ERROR)['qualification']['candidate_catalogue'];
            $plan=(new UniversalNativeDocumentAcquisition)->sparsePagePlan($native,0,[],true);
            foreach($plan['visual_review_queue'] as $v)$routing[]=$v+['native_observation_sha256'=>$prefix];
        }
        foreach($files as $name=>[$first,$last]){
            if($first!==$next||$last!==min($first+19,$pages)||$first>$pages)
                throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_GAP_HOLD');
            $file=$dir.DIRECTORY_SEPARATOR.$name;$size=filesize($file);
            if(!is_int($size)||$size<1||$size>self::MAX_BYTES||($bytes+=$size)>268435456)
                throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_SIZE_HOLD');
            $raw=file_get_contents($file);
            if(!is_string($raw)||strlen($raw)!==$size)throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_FILE_HOLD');
            $envelope=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
            $v=$envelope['observation']??null;$hash=$envelope['sha256']??null;
            if(!is_array($v)||!is_string($hash)||!hash_equals($hash,strtoupper(hash('sha256',$this->encode($v))))
                ||($v['schema']??null)!=='PI_RETAINED_NATIVE_WINDOW_V1'||($v['prefix_bundle_id']??null)!==$prefix
                ||($v['predecessor_sha256']??null)!==$previous||($v['source_sha256']??null)!==$sha
                ||($v['physical_pages']??null)!==$pages||($v['sample_pages']??null)!==[$first,$last]
                ||($v['extractor_sha256']??null)!==$q['extractor_sha256']
                ||!preg_match('/\A[A-F0-9]{64}\z/D',$v['native_output_sha256']??'')
                ||($v['numeric_admission']??null)!==0||($v['production_admission']??null)!=='DENIED')
                throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_INTEGRITY_HOLD');
            $catalogue=$v['catalogue']??[];
            $reader->verifyNativeWindow($catalogue,$id,$sha,$pages,$first,$last);
            if($includeVisualRouting){
                $plan=(new UniversalNativeDocumentAcquisition)->sparsePagePlan($catalogue,0,[],true);
                foreach($plan['visual_review_queue'] as $route)$routing[]=$route+['native_observation_sha256'=>$hash];
            }
            $views[]=['sample_pages'=>[$first,$last],'sha256'=>$hash,'file_sha256'=>strtoupper(hash('sha256',$raw)),
                'bytes'=>$size,'candidate_fragment_count'=>$catalogue['fragment_count']];
            $fragments+=$catalogue['fragment_count'];$previous=$hash;$next=$last+1;
        }
        return ['schema'=>'PI_NATIVE_WINDOW_STATUS_V1','prefix_bundle_id'=>$prefix,'source_sha256'=>$sha,
            'physical_pages'=>$pages,'native_observed_pages'=>$next-1,'next_page'=>$next<=$pages?$next:null,
            'remaining_pages'=>max(0,$pages-$next+1),'predecessor_sha256'=>$previous,
            'candidate_fragment_count'=>$fragments,'windows'=>$views,
            'state'=>$next>$pages?'ALL_PHYSICAL_PAGES_NATIVE_OBSERVED':'NATIVE_WINDOWS_REMAIN',
            'visual_completeness'=>'NOT_ASSESSED','semantic_accuracy'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED']
            +($includeVisualRouting?['visual_routing'=>$routing]:[]);
    }

    /** Window visual observations are independent immutable per-page sidecars.
     * The native chain supplies the only eligible page set; no unobserved page,
     * native-only page, duplicate original, or unreviewed text is exported.
     */
    public function nativeVisualStatus(string $root,string $prefix):array
    {
        $native=$this->nativeWindowStatus($root,$prefix,true);
        $p=$this->inspectDocument($root,$prefix);
        $sha=$native['source_sha256'];$pages=$native['physical_pages'];
        $scanTimes=[$prefix=>$p['qualification']['observed_at']];
        foreach($p['security_scan_renewal']['records']??[] as $scan)$scanTimes[$scan['sha256']]=$scan['observed_at'];
        $routing=array_column($native['visual_routing'],null,'page');
        $dir=dirname($this->archivePath($root,$prefix)).DIRECTORY_SEPARATOR.'.native-visual-'.$prefix;
        $records=[];$pins=null;$bytes=0;
        if(is_link($dir)||(file_exists($dir)&&!is_dir($dir)))throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_PATH_HOLD');
        if(is_dir($dir)){
            if(realpath($dir)!==$dir||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($dir)&0077)!==0))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_PATH_HOLD');
            foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
                $name=$entry->getFilename();
                if($entry->isLink()||!$entry->isFile())throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_PATH_HOLD');
                if(preg_match('/\A\.stage-[a-f0-9]{32}\z/D',$name))continue;
                if(!preg_match('/\A([0-9]{5})\.json\z/D',$name,$m)||!isset($routing[(int)$m[1]]))
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_PAGE_HOLD');
                $page=(int)$m[1];$size=$entry->getSize();
                if($size<1||$size>self::MAX_BYTES||($bytes+=$size)>268435456)
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_SIZE_HOLD');
                $raw=file_get_contents($entry->getPathname(),false,null,0,self::MAX_BYTES+1);
                if(!is_string($raw)||strlen($raw)!==$size)throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_SIZE_HOLD');
                $e=json_decode($raw,true,96,JSON_THROW_ON_ERROR);$v=$e['observation']??null;$hash=$e['sha256']??null;
                $workerPins=$v['worker_sha256']??null;$a=$v['attempt']??null;
                $scanAnchor=$v['scan_anchor_sha256']??null;$scanAt=$v['scan_observed_at']??null;$started=$v['started_at']??null;
                $scanTime=is_string($scanAt)?strtotime($scanAt):false;$startTime=is_string($started)?strtotime($started):false;
                if(!is_string($scanAnchor)||!isset($scanTimes[$scanAnchor])||$scanAt!==$scanTimes[$scanAnchor]
                    ||$scanTime===false||$startTime===false||$startTime<$scanTime||$startTime>time()||$startTime-$scanTime>86400)
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_SCAN_BINDING_HOLD');
                if(!is_array($v)||!is_string($hash)||!hash_equals($hash,strtoupper(hash('sha256',$this->encode($v))))
                    ||($v['schema']??null)!=='PI_RETAINED_NATIVE_VISUAL_PAGE_V1'||($v['prefix_bundle_id']??null)!==$prefix
                    ||($v['source_sha256']??null)!==$sha||($v['physical_pages']??null)!==$pages
                    ||($v['routing']??null)!==$routing[$page]||!is_array($a)||($a['page']??null)!==$page
                    ||!is_array($workerPins)||array_keys($workerPins)!==['pdftoppm','tesseract']
                    ||($pins!==null&&$pins!==$workerPins)||($v['numeric_admission']??null)!==0
                    ||($v['production_admission']??null)!=='DENIED'||($v['semantic_accuracy']??null)!=='NOT_ASSESSED')
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_INTEGRITY_HOLD');
                foreach($workerPins as $pin)if(!is_string($pin)||!preg_match('/\A[A-F0-9]{64}\z/D',$pin))
                    throw new RuntimeException('PI_ARCHIVE_SPARSE_PIN_HOLD');
                $pins=$workerPins;
                $row=$this->inspectVisualAttempts([$a],$p['document_id'],$sha,$pages)[0];
                $records[$page]=['file'=>$name,'sha256'=>$hash,'file_sha256'=>strtoupper(hash('sha256',$raw)),'bytes'=>$size,
                    'native_observation_sha256'=>$routing[$page]['native_observation_sha256'],'scan_anchor_sha256'=>$scanAnchor,
                    'scan_observed_at'=>$scanAt,'started_at'=>$started]+$row;
            }
        }
        ksort($records,SORT_NUMERIC);
        $pending=array_values(array_diff_key($routing,$records));
        $rank=['NO_NATIVE_TEXT'=>0,'SPARSE_NATIVE_TEXT'=>1,'ENCODING_REVIEW'=>2];
        usort($pending,static fn($a,$b)=>[$rank[$a['reason']],$a['page']]<=>[$rank[$b['reason']],$b['page']]);
        return ['schema'=>'PI_NATIVE_VISUAL_STATUS_V1','prefix_bundle_id'=>$prefix,'source_sha256'=>$sha,
            'physical_pages'=>$pages,'native_observed_pages'=>$native['native_observed_pages'],
            'remaining_native_pages'=>$native['remaining_pages'],'native_predecessor_sha256'=>$native['predecessor_sha256'],
            'visual_review_pages'=>count($routing),'records'=>array_values($records),'pending'=>$pending,'worker_sha256'=>$pins,
            'visual_completeness'=>'NOT_ASSESSED','semantic_accuracy'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    public function advanceNativeVisual(string $root,string $prefix,int $page,array $workers,int $limit,int $warning):array
    {
        return $this->withArchiveCapacity($root,$limit,$warning,0,function(callable $reserve)use($root,$prefix,$page,$workers):array{
            $s=$this->nativeVisualStatus($root,$prefix);
            foreach($s['records'] as $v)if($v['page']===$page)
                return $s+['action'=>'ALREADY_OBSERVED_NO_OCR'];
            $route=array_column($s['pending'],null,'page')[$page]??null;
            if($route===null)throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_PAGE_HOLD');
            $p=$this->inspectDocument($root,$prefix);
            if(!$this->scanFresh($p))throw new RuntimeException('PI_ARCHIVE_SPARSE_SCAN_STALE_HOLD');
            if(array_keys($workers)!==['pdftoppm','tesseract'])throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_SCOPE_HOLD');
            $pins=[];
            foreach($workers as $name=>$b){
                if(!is_string($b['path']??null)||!is_string($b['sha256']??null))throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_SCOPE_HOLD');
                $this->pinnedWorker($b['path'],$b['sha256']);$pins[$name]=$b['sha256'];
            }
            if($s['worker_sha256']!==null&&$s['worker_sha256']!==$pins)throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_DRIFT_HOLD');
            $original=$this->archivePath($root,$prefix).DIRECTORY_SEPARATOR.'source.pdf';
            $started=gmdate('c');
            $attempt=$this->runSparseBatch($original,$s['source_sha256'],$s['physical_pages'],$p['document_id'],
                ['selected_pages'=>[$page]],$workers)[0];
            if(($attempt['reason']??null)==='PI_VISUAL_PROCESS_TIMEOUT_HOLD')throw new RuntimeException('PI_VISUAL_PROCESS_TIMEOUT_HOLD');
            $this->inspectVisualAttempts([$attempt],$p['document_id'],$s['source_sha256'],$s['physical_pages']);
            $v=['schema'=>'PI_RETAINED_NATIVE_VISUAL_PAGE_V1','prefix_bundle_id'=>$prefix,'source_sha256'=>$s['source_sha256'],
                'physical_pages'=>$s['physical_pages'],'routing'=>$route,'worker_sha256'=>$pins,'attempt'=>$attempt,
                'scan_anchor_sha256'=>$p['security_scan_renewal']['predecessor_sha256']??$prefix,
                'scan_observed_at'=>$p['security_scan_renewal']['effective_observed_at']??$p['qualification']['observed_at'],
                'started_at'=>$started,
                'semantic_accuracy'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
            $raw=$this->encode(['sha256'=>strtoupper(hash('sha256',$this->encode($v))),'observation'=>$v]);$reserve(strlen($raw));
            $this->writePrivateRecord(dirname($this->archivePath($root,$prefix)).DIRECTORY_SEPARATOR.'.native-visual-'.$prefix,
                sprintf('%05d.json',$page),$raw);
            return $this->nativeVisualStatus($root,$prefix)+['action'=>'BOUNDED_NATIVE_VISUAL_PAGE_RETAINED'];
        });
    }

    /** Same sparse scheduler and durable retry; independently route each page
     * so a terminal failure or cooldown does not block the remaining pages.
     */
    private function nativeVisualOpportunity(string $root,string $tenant,array $workers,array $exclude):array
    {
        $groups=[];$queue=[];$ready=[];
        foreach($this->quarantineManifests($root) as $id=>$b){
            if(($b['qualification']['extractor_scope']??null)!=='EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK')continue;
            $sha=$b['source_sha256']??null;
            if(!is_string($sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha))throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_SOURCE_HOLD');
            $groups[$sha][]=$id;
        }
        foreach($groups as $sha=>$ids){
            if(count($ids)!==1||isset($exclude[$sha])){
                $queue[]=['source_sha256'=>$sha,'state'=>'HOLD','reason'=>'PI_ARCHIVE_NATIVE_VISUAL_DUPLICATE_SOURCE_HOLD'];continue;
            }
            $id=$ids[0];
            try{
                $s=$this->nativeVisualStatus($root,$id);$p=$this->inspectDocument($root,$id);
                $pins=array_map(static fn($v)=>$v['sha256'],$workers);
                if($s['worker_sha256']!==null&&$s['worker_sha256']!==$pins)throw new RuntimeException('PI_ARCHIVE_SPARSE_WORKER_DRIFT_HOLD');
                $waiting=false;$held=false;$selected=null;$renew=!$this->scanFresh($p);
                if($s['pending']&&$renew){
                    $scan=$this->scanRenewalOpportunity($tenant,$p);
                    if($scan['state']==='READY')$selected=['renew'=>true,'receipt'=>$p];
                    else{$waiting=$scan['state']==='COOLDOWN';$held=!$waiting;}
                }else foreach($s['pending'] as $route){
                    $key=$this->continuationKey('native-visual',$tenant,$route['native_observation_sha256'].'|'.$route['page']);
                    try{$retry=$this->continuationState($key);}
                    catch(RuntimeException){$held=true;continue;}
                    if($retry['state']==='READY'){$selected=['renew'=>false,'page'=>$route['page'],'key'=>$key];break;}
                    if($retry['state']==='COOLDOWN')$waiting=true;else $held=true;
                }
                $state=$selected!==null?'READY':($held?'HOLD':($waiting?'COOLDOWN':'NO_UNATTEMPTED_OBSERVED_PAGES'));
                $queue[]=['anchor'=>$id,'source_sha256'=>$sha,'attempted_pages'=>count($s['records']),
                    'deferred_pages'=>count($s['pending']),'native_observed_pages'=>$s['native_observed_pages'],
                    'state'=>$state,'kind'=>'NATIVE_WINDOW_VISUAL'];
                if($selected!==null)$ready[$id]=$selected;
            }catch(RuntimeException|\JsonException $e){
                $queue[]=['anchor'=>$id,'state'=>'HOLD','kind'=>'NATIVE_WINDOW_VISUAL',
                    'reason'=>preg_match('/\API_[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'PI_ARCHIVE_NATIVE_VISUAL_ITEM_HOLD'];
            }
        }
        return ['queue'=>$queue,'ready'=>$ready];
    }

    /** One exact next window, serialized with the existing tenant quota lock.
     * Stale caller input reconciles without running the extractor again.
     */
    public function advanceNativeWindow(string $root,string $prefix,int $expectedNext,string $extractor,string $pin,
        int $limit,int $warningPercent):array
    {
        if($expectedNext<21||$expectedNext>10001)throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_SCOPE_HOLD');
        return $this->withArchiveCapacity($root,$limit,$warningPercent,0,function(callable $reserve)
            use($root,$prefix,$expectedNext,$extractor,$pin):array{
            $status=$this->nativeWindowStatus($root,$prefix);$first=$status['next_page'];
            if($first===null||$expectedNext<$first)return $status+['action'=>'STALE_OR_COMPLETE_NO_EXTRACTION'];
            if($expectedNext!==$first)throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_GAP_HOLD');
            $p=$this->inspectDocument($root,$prefix);$q=$p['qualification'];$sha=$p['source_sha256'];$pages=$q['physical_pages'];
            if(!$this->scanFresh($p))
                throw new RuntimeException('PI_ARCHIVE_SPARSE_SCAN_STALE_HOLD');
            if($pin!==$q['extractor_sha256'])throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_WORKER_DRIFT_HOLD');
            $this->pinnedWorker($extractor,$pin);
            $original=$this->archivePath($root,$prefix).DIRECTORY_SEPARATOR.'source.pdf';$this->source($original,$sha);
            $last=min($first+19,$pages);
            $body=$this->boundedWorkerOutput([$extractor,'-f',(string)$first,'-l',(string)$last,'-layout','-enc','UTF-8',$original,'-'],75,2000000);
            $c=(new DocumentEvidenceCatalogue)->nativeWindow($p['document_id'],$sha,$pages,$first,$last,$body);
            $this->source($original,$sha);$this->pinnedWorker($extractor,$pin);
            $v=['schema'=>'PI_RETAINED_NATIVE_WINDOW_V1','prefix_bundle_id'=>$prefix,'predecessor_sha256'=>$status['predecessor_sha256'],
                'source_sha256'=>$sha,'physical_pages'=>$pages,'sample_pages'=>[$first,$last],'extractor_sha256'=>$pin,
                'native_output_sha256'=>strtoupper(hash('sha256',$body)),'catalogue'=>$c,'numeric_admission'=>0,'production_admission'=>'DENIED'];
            $hash=strtoupper(hash('sha256',$this->encode($v)));
            $raw=$this->encode(['sha256'=>$hash,'observation'=>$v]);$reserve(strlen($raw));
            $dir=dirname($this->archivePath($root,$prefix)).DIRECTORY_SEPARATOR.'.native-windows-'.$prefix;
            if(!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_PATH_HOLD');
            if(is_link($dir)||realpath($dir)!==$dir||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($dir)&0077)!==0))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_PATH_HOLD');
            $target=$dir.DIRECTORY_SEPARATOR.sprintf('%05d-%05d.json',$first,$last);
            if(file_exists($target)||is_link($target))throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_EXISTS_HOLD');
            $tmp=$dir.DIRECTORY_SEPARATOR.'.stage-'.bin2hex(random_bytes(16));$fp=fopen($tmp,'xb');
            try{
                if(!$fp)throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_WRITE_HOLD');
                $this->privateFile($tmp);
                if(fwrite($fp,$raw)!==strlen($raw)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_WRITE_HOLD');
            }finally{if(is_resource($fp))fclose($fp);}
            if(!rename($tmp,$target))throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_COMMIT_HOLD');
            return $this->nativeWindowStatus($root,$prefix)+['action'=>'BOUNDED_NATIVE_WINDOW_RETAINED'];
        });
    }

    /** Single existing prefix pilot, separately opt-in. No arbitrary paths,
     * acquisition, scan bypass or repeated extraction of committed pages. */
    /** One retained-original intake step. Reuse tenant/archive locks and
     * private durable retry checkpoints for bounded retries. No network,
     * unapproved workers, raw-path input or automatic extraction admission.
     */
    /** One latest successful receipt from explicitly approved existing frontiers.
     * No network, raw path, new tenant, external worker or implied admission.
     * Historical observations remain in discovery; this is not a full backfill.
     */
    /** Reuse an already retained exact version only when the independently
     * verified new receipt has identical policy, source bytes and occurrence.
     * Separate publisher occurrences or changed policy remain independent.
     */
    private function equivalentRetainedVersion(string $root,string $receipt,string $sha,array $expected,array $policy,
        array $retainedBySha,\Illuminate\Filesystem\FilesystemAdapter $disk):?string
    {
        $candidates=$retainedBySha[strtoupper($sha)]??[];
        if(!$candidates)return null;
        // Preserve a hard bound on ambiguous duplicate lineage work.
        if(count($candidates)>128)throw new RuntimeException('PI_ARCHIVE_RETENTION_DUPLICATE_SCOPE_HOLD');
        foreach($candidates as $id){
            $existing=$this->inspectDocument($root,$id);
            if(($existing['source_sha256']??null)!==strtoupper($sha)||($existing['source_policy']??null)!==$policy)continue;
            $verified=(new \App\Services\Pi\Discovery\PublicationCandidateCatalogue)->verifiedPublicOriginal($receipt,$disk);
            $obs=json_decode($verified['observation_receipt'],true,64,JSON_THROW_ON_ERROR);
            if($expected!==['seed_id'=>$obs['seed_id']??null,'item_id'=>$obs['item_id']??null,'sha256'=>$verified['sha256']]
                ||$verified['source_policy']!==$existing['source_policy'])
                throw new RuntimeException('PI_ARCHIVE_RETENTION_FRONTIER_BINDING_HOLD');
            return $id;
        }
        return null;
    }

    private function retainDiscoveredOriginalTick(string $root,string $tenant,array $retained,array $retainedBySha,callable $reserve):array
    {
        if(config('pi.document_evidence.retention_auto_admit',false)!==true)return ['state'=>'DISABLED'];
        $configured=config('pi.document_evidence.retention_seeds');
        $seeds=is_string($configured)?array_map('trim',explode(',',$configured)):[];
        if(!$seeds||count($seeds)>4||count(array_unique($seeds))!==count($seeds)
            ||config('filesystems.disks.local.driver')!=='local')
            return ['state'=>'HOLD','reason'=>'PI_ARCHIVE_RETENTION_CONFIG_HOLD'];
        foreach($seeds as $seed)if(!preg_match('/\A[a-z0-9-]{1,80}\z/D',$seed))
            return ['state'=>'HOLD','reason'=>'PI_ARCHIVE_RETENTION_CONFIG_HOLD'];
        $disk=\Illuminate\Support\Facades\Storage::disk('local');
        $frontier=new \App\Services\Pi\Discovery\PublicationFrontier;
        $queue=[];$historyHeads=[];
        foreach($seeds as $seed){
            try{$state=$frontier->load($disk,$seed);}
            catch(RuntimeException|\JsonException $e){
                $queue[]=['seed_id'=>$seed,'state'=>'HOLD','reason'=>'PI_ARCHIVE_RETENTION_FRONTIER_HOLD'];continue;
            }
            foreach($state['items'] as $itemId=>$item){
                if(($item['kind']??null)!=='DOCUMENT')continue;
                $last=$item['last_success']??null;
                if(!is_array($last))continue;
                $eligible=($last['state']??null)==='DOCUMENT_HASH_VERIFIED_QUARANTINE'
                    &&($last['public_source_policy']['classification']??null)==='PUBLIC_OFFICIAL_INTERNAL_USE';
                $historical=config('pi.document_evidence.retention_history_enabled',false)===true;
                if(!$eligible&&!$historical)continue;
                $receipt=$last['observation_receipt_path']??null;$sha=$last['sha256']??null;
                if(!$eligible&&$receipt===null)continue;
                if(!is_string($receipt)||!preg_match('~\Api/discovery/observations/([a-f0-9]{64})\.json\z~D',$receipt,$m)
                    ||!is_string($itemId)||!preg_match('/\A[a-f0-9]{64}\z/D',$itemId)
                    ||!is_string($sha)||!preg_match('/\A[a-f0-9]{64}\z/D',$sha)){
                    $queue[]=['seed_id'=>$seed,'state'=>'HOLD','reason'=>'PI_ARCHIVE_RETENTION_RECEIPT_SCOPE_HOLD'];continue;
                }
                if($historical)$historyHeads[$seed.'|'.$itemId]=['seed'=>$seed,'item'=>$itemId,'head'=>$receipt,'sha'=>$sha];
                if(!$eligible)continue;
                if(isset($retained[$receipt])){
                    // Do not repeat retention based only on an unverified manifest.
                    try{$this->inspectDocument($root,$retained[$receipt]);}
                    catch(RuntimeException|\JsonException $e){
                        $queue[]=['seed_id'=>$seed,'state'=>'HOLD','reason'=>'PI_ARCHIVE_RETENTION_EXISTING_RESULT_HOLD'];
                    }
                    continue;
                }
                try{
                    if($historical&&$this->equivalentRetainedVersion($root,$receipt,$sha,
                        ['seed_id'=>$seed,'item_id'=>$itemId,'sha256'=>$sha],$last['public_source_policy'],$retainedBySha,$disk)!==null)continue;
                    $key=$this->continuationKey('retention',$tenant,$m[1]);
                    $retry=$this->continuationState($key);
                    if($retry['state']!=='READY'){
                        $queue[]=['seed_id'=>$seed,'state'=>$retry['state']==='COMPLETE'?'HOLD':$retry['state'],
                            'reason'=>$retry['state']==='COMPLETE'?'PI_ARCHIVE_RETENTION_COMPLETED_RESULT_MISSING_HOLD':$retry['reason']];continue;
                    }
                    $out=$this->runContinuation($key,fn()=> $this->archiveRetainedPublicOriginal($root,$receipt,$disk,$reserve,
                        ['seed_id'=>$seed,'item_id'=>$itemId,'sha256'=>$sha]));
                    return $out+['action'=>'RETAIN_DISCOVERED_ORIGINAL','seed_id'=>$seed,
                        'observation_receipt_path'=>$receipt,'queue'=>$queue];
                }catch(RuntimeException|\JsonException $e){
                    $queue[]=['seed_id'=>$seed,'state'=>'HOLD','reason'=>'PI_ARCHIVE_RETENTION_ITEM_HOLD'];
                }
            }
        }
        if($historyHeads){
            $history=$this->retainHistoricalReceiptTick($root,$tenant,$historyHeads,$retained,$retainedBySha,$disk,$reserve);
            if(isset($history['action']))return $history+['latest_queue'=>$queue];
            $queue=array_merge($queue,$history['queue']);
        }
        $holds=array_filter($queue,static fn($v)=>$v['state']==='HOLD');
        $waiting=array_filter($queue,static fn($v)=>$v['state']==='COOLDOWN');
        return ['state'=>$holds?'HOLD':($waiting?'QUEUE_WAITING':'QUEUE_IDLE'),'queue'=>$queue];
    }

    /** One bounded historical slice after current receipt work. Cursor is
     * operational, not evidence; original links and selected policy/hash are
     * independently verified. Lost/corrupt cursor fails closed, no admission.
     */
    private function retainHistoricalReceiptTick(string $root,string $tenant,array $heads,array $retained,array $retainedBySha,
        \Illuminate\Filesystem\FilesystemAdapter $disk,callable $reserve):array
    {
        $secret=config('app.key');$name='.retention-history.json';$path=$root.DIRECTORY_SEPARATOR.$name;
        if(!is_string($secret)||strlen($secret)<32||is_link($path)||(file_exists($path)&&!is_file($path)))
            throw new RuntimeException('PI_ARCHIVE_HISTORY_CURSOR_HOLD');
        $rows=[];
        if(is_file($path)){
            $raw=file_get_contents($path,false,null,0,8000001);
            if(!is_string($raw)||strlen($raw)>8000000)throw new RuntimeException('PI_ARCHIVE_HISTORY_CURSOR_HOLD');
            $e=json_decode($raw,true,64,JSON_THROW_ON_ERROR);$payload=$e['payload']??null;$mac=$e['mac']??null;
            if(!is_string($payload)||!is_string($mac)||!hash_equals(hash_hmac('sha256',$tenant."\0".$payload,$secret),$mac))
                throw new RuntimeException('PI_ARCHIVE_HISTORY_CURSOR_HOLD');
            $v=json_decode($payload,true,64,JSON_THROW_ON_ERROR);
            if(($v['schema']??null)!=='PI_RETENTION_HISTORY_CURSOR_V1'||!is_array($v['rows']??null)||count($v['rows'])>10000)
                throw new RuntimeException('PI_ARCHIVE_HISTORY_CURSOR_HOLD');
            $rows=$v['rows'];
        }
        $old=$rows;$queue=[];$catalogue=new \App\Services\Pi\Discovery\PublicationCandidateCatalogue;
        $save=function()use(&$rows,$old,$tenant,$secret,$root,$name,$reserve):void{
            if($rows===$old)return;
            ksort($rows,SORT_STRING);
            $payload=$this->encode(['schema'=>'PI_RETENTION_HISTORY_CURSOR_V1','rows'=>$rows]);
            $raw=$this->encode(['payload'=>$payload,'mac'=>hash_hmac('sha256',$tenant."\0".$payload,$secret)]);
            if(strlen($raw)>8000000||count($rows)>10000)throw new RuntimeException('PI_ARCHIVE_HISTORY_CURSOR_LIMIT_HOLD');
            $reserve(strlen($raw));$this->writePrivateRecord($root,$name,$raw,true);
        };
        // Retain prior cursors for temporarily unobserved seed items; order
        // current chains by last service to avoid one long chain monopolizing.
        // Revisit completed chains periodically; the cursor is not evidence.
        uksort($heads,static fn($a,$b)=>[($rows[$a]['last_service']??0),$a]<=>[($rows[$b]['last_service']??0),$b]);
        $visited=0;$sequence=max(array_column($rows,'last_service')?:[0]);
        foreach($heads as $key=>$h){
            $state=$rows[$key]??null;
            if(!is_array($state)||($state['head']??null)!==$h['head']
                ||(($state['next']??null)===null&&($state['completed_at']??0)<time()-86400)){
                $state=['head'=>$h['head'],'next'=>$h['head'],'sha'=>$h['sha'],'not_after'=>time(),
                    'last_service'=>0,'observed_links'=>0,'holds'=>$state['holds']??[]];
            }
            if($state['next']===null){
                if($state['holds'])$queue[]=['seed_id'=>$h['seed'],'state'=>'HOLD','reason'=>'PI_ARCHIVE_HISTORY_CHAIN_HAS_HOLDS','held_receipts'=>count($state['holds'])];
                continue;
            }
            if($visited>=16){$queue[]=['state'=>'COOLDOWN','reason'=>'PI_ARCHIVE_HISTORY_BOUNDED_SLICE_PENDING'];break;}
            $visited++;
            $state['last_service']=++$sequence;
            try{
                if(count($state['holds'])>128||$state['observed_links']>=10000)
                    throw new RuntimeException('PI_ARCHIVE_HISTORY_CHAIN_LIMIT_HOLD');
                $link=$catalogue->verifiedHistoryLink($state['next'],$h['seed'],$h['item'],$state['sha'],$state['not_after'],$disk);
                $receipt=$link['receipt'];$sha=$link['sha256'];
                // Exact archived receipt remains verified before skipping.
                if(isset($retained[$receipt])){
                    $this->inspectDocument($root,$retained[$receipt]);
                    unset($state['holds'][$receipt]);
                }elseif($link['eligible']){
                    $expected=['seed_id'=>$h['seed'],'item_id'=>$h['item'],'sha256'=>$sha];
                    $reused=$this->equivalentRetainedVersion($root,$receipt,$sha,$expected,$link['policy'],$retainedBySha,$disk);
                    if($reused!==null)unset($state['holds'][$receipt]);
                    else{
                        $retryKey=$this->continuationKey('retention',$tenant,basename($receipt,'.json'));
                        $out=[];$retry=$this->continuationState($retryKey);
                        if($retry['state']==='COOLDOWN'){
                            $rows[$key]=$state;$queue[]=['seed_id'=>$h['seed'],'state'=>'COOLDOWN','reason'=>$retry['reason']];continue;
                        }
                        if($retry['state']==='READY'){
                            $out=$this->runContinuation($retryKey,fn()=> $this->archiveRetainedPublicOriginal($root,$receipt,$disk,$reserve,
                                ['seed_id'=>$h['seed'],'item_id'=>$h['item'],'sha256'=>$sha]));
                            // No cursor advancement before actual immutable commit.
                            if(($out['state']??null)==='TICK_OBSERVED'){
                                unset($state['holds'][$receipt]);
                                if($link['history_scope']==='LEGACY_CHECKPOINT_ONLY')$state['holds'][$receipt]='PI_ARCHIVE_HISTORY_LEGACY_GAP_HOLD';
                                $state['next']=$link['previous'];$state['sha']=$link['prior_sha256'];$state['not_after']=$link['observed_at'];
                                if($state['next']===null)$state['completed_at']=time();
                                $state['observed_links']++;$rows[$key]=$state;$save();
                                return $out+['action'=>'RETAIN_DISCOVERED_ORIGINAL','history'=>true,'seed_id'=>$h['seed'],'observation_receipt_path'=>$receipt,'queue'=>$queue];
                            }
                            if(($out['state']??null)==='COOLDOWN'){$rows[$key]=$state;$queue[]=['seed_id'=>$h['seed'],'state'=>'COOLDOWN','reason'=>$out['reason']];continue;}
                        }
                        // Terminal/exhausted or missing completed result is an
                        // explicit unresolved receipt, never silently completed.
                        $state['holds'][$receipt]=$out['reason']??$retry['reason']??'PI_ARCHIVE_HISTORY_RETENTION_HOLD';
                        $queue[]=['seed_id'=>$h['seed'],'state'=>'HOLD','reason'=>'PI_ARCHIVE_HISTORY_RETENTION_HOLD'];
                    }
                }else{
                    $state['holds'][$receipt]='PI_ARCHIVE_HISTORY_POLICY_HOLD';
                    $queue[]=['seed_id'=>$h['seed'],'state'=>'HOLD','reason'=>'PI_ARCHIVE_HISTORY_POLICY_HOLD'];
                }
                if($link['history_scope']==='LEGACY_CHECKPOINT_ONLY')$state['holds'][$receipt]='PI_ARCHIVE_HISTORY_LEGACY_GAP_HOLD';
                if(count($state['holds'])>128||$state['observed_links']>=10000)
                    throw new RuntimeException('PI_ARCHIVE_HISTORY_CHAIN_LIMIT_HOLD');
                $state['next']=$link['previous'];$state['sha']=$link['prior_sha256'];$state['not_after']=$link['observed_at'];
                if($state['next']===null)$state['completed_at']=time();
                $state['observed_links']++;$rows[$key]=$state;
                if($state['holds'])$queue[]=['seed_id'=>$h['seed'],'state'=>'HOLD','reason'=>'PI_ARCHIVE_HISTORY_CHAIN_HAS_HOLDS','held_receipts'=>count($state['holds'])];
                if($state['next']!==null)$queue[]=['seed_id'=>$h['seed'],'state'=>'COOLDOWN','reason'=>'PI_ARCHIVE_HISTORY_LINKS_REMAIN'];
            }catch(RuntimeException|\JsonException $e){
                $rows[$key]=$state;
                $queue[]=['seed_id'=>$h['seed'],'state'=>'HOLD','reason'=>'PI_ARCHIVE_HISTORY_LINK_HOLD'];
            }
        }
        $save();
        return ['state'=>'HISTORY_SLICE_OBSERVED','queue'=>$queue];
    }

    public function scheduledQualificationTick():array
    {
        $base=['schema'=>'PI_RETAINED_QUALIFICATION_TICK_V1','network_used'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(config('pi.document_evidence.enabled',false)!==true||config('pi.document_evidence.qualification_scheduled',false)!==true)
            return $base+['state'=>'DISABLED'];
        if(config('pi.document_evidence.qualification_worker_approved',false)!==true)
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_QUALIFICATION_WORKER_APPROVAL_HOLD'];
        $tenant=config('pi.document_evidence.qualification_tenant');
        $limit=filter_var(config('pi.document_evidence.archive_quota_bytes'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $warning=filter_var(config('pi.document_evidence.warning_percent'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99]]);
        $budget=filter_var(config('pi.document_evidence.sparse_budget'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4]]);
        if(!is_string($tenant)||$tenant===''||$limit===false||$warning===false||$budget===false)
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_QUALIFICATION_CONFIG_HOLD'];
        $threshold=config('pi.document_evidence.native_window_first_threshold');
        $threshold=$threshold===null||$threshold===''?null:filter_var($threshold,FILTER_VALIDATE_INT,['options'=>['min_range'=>21,'max_range'=>10000]]);
        if($threshold===false)return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_NATIVE_WINDOW_POLICY_HOLD'];
        $bindings=[];$visual=[];
        try{
            foreach(['scanner','pdfinfo','extractor','pdftoppm','tesseract'] as $name){
                $prefix='pi.document_evidence.'.(in_array($name,['pdftoppm','tesseract'],true)?'sparse_workers.':'qualification_workers.').$name;
                $path=config($prefix.'.path');$pin=config($prefix.'.sha256');
                if(!is_string($path)||!is_string($pin)||!preg_match('/\A[A-F0-9]{64}\z/D',$pin))
                    throw new RuntimeException('PI_ARCHIVE_QUALIFICATION_CONFIG_HOLD');
                $this->pinnedWorker($path,$pin);
                if(in_array($name,['pdftoppm','tesseract'],true))$visual[$name]=['path'=>$path,'sha256'=>$pin];
                else{$bindings[]=$path;$bindings[]=$pin;}
            }
            $root=$this->tenantArchiveRoot($tenant,false,false);
            return $this->withArchiveCapacity($root,$limit,$warning,0,function(callable $reserve)
                use($base,$root,$tenant,$bindings,$visual,$budget,$threshold):array{
                $raw=[];$qualified=[];$observed=[];$retained=[];
                foreach($this->quarantineManifests($root) as $id=>$b){
                    $sha=$b['source_sha256']??null;
                    if(!is_string($sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha))
                        throw new RuntimeException('PI_ARCHIVE_QUALIFICATION_QUEUE_MANIFEST_HOLD');
                    if(isset($b['qualification']))$qualified[$sha][]=$id;
                    else {
                        $raw[$sha][]=$id;
                        if(is_string($b['observation_receipt_path']??null))$retained[$b['observation_receipt_path']]=$id;
                    }
                }
                ksort($raw,SORT_STRING);$completed=[];
                foreach($raw as $sha=>$ids){
                    // Verify an existing qualified result before treating it as done.
                    // A corrupt or competing qualification must not be overwritten.
                    if(isset($qualified[$sha])){
                        // Do not claim verified completion here; defer the
                        // independent completed-lineage scrub until no ready
                        // qualification remains. A large completed archive
                        // must not precede every new document with a full replay.
                        $completed[$sha]=$qualified[$sha];continue;
                    }
                    sort($ids,SORT_STRING);$parent=$ids[0];
                    $key='pi:retained-qualification:'.hash('sha256',$tenant."\0".$sha);
                    $this->continuationRoots[$key]=$root;
                    try{$prior=$this->continuationState($key);}
                    catch(RuntimeException){$observed[]=['source_sha256'=>$sha,'state'=>'HOLD','reason'=>'PI_ARCHIVE_QUALIFICATION_RETRY_STATE_HOLD'];continue;}
                    if($prior['state']!=='READY'){
                        $observed[]=['source_sha256'=>$sha,'state'=>$prior['state']==='COOLDOWN'?'COOLDOWN':'HOLD',
                            'attempts'=>$prior['attempts']??null,'next_at'=>$prior['next_at']??null,
                            'reason'=>$prior['state']==='COMPLETE'?'PI_ARCHIVE_QUALIFICATION_COMPLETED_RESULT_MISSING_HOLD':($prior['reason']??null)];
                        continue;
                    }
                    // Same durable process lock, intent and shared-capacity
                    // cooldown as native/visual/retention. No duplicated retry
                    // policy; a completed intent without evidence is HOLD.
                    $out=$this->runContinuation($key,function()use($root,$parent,$sha,$bindings,$reserve,$budget,$visual,$threshold):array{
                        $q=$this->qualifyRetainedPublicOriginal($root,$parent,...[...$bindings,$reserve,$budget,$visual,$threshold]);
                        if($q['source_sha256']!==$sha||($q['qualification']['parent_bundle_id']??null)!==$parent)
                            throw new RuntimeException('PI_ARCHIVE_QUALIFICATION_RESULT_HOLD');
                        return $q;
                    });
                    if($out['state']==='TICK_OBSERVED'){
                        $q=$out['checkpoint'];
                        return $base+['state'=>'TICK_OBSERVED','action'=>'QUALIFIED_RETAINED_ORIGINAL',
                            'parent_bundle_id'=>$parent,'qualified_bundle_id'=>$q['bundle_id'],'source_sha256'=>$sha,
                            'extractor_scope'=>$q['qualification']['extractor_scope'],'attempts'=>$out['attempts'],'queue'=>$observed];
                    }
                    return $base+$out+['source_sha256'=>$sha,'queue'=>$observed];
                }
                foreach($completed as $sha=>$ids){
                    try{
                        foreach($ids as $id)$this->inspectDocument($root,$id);
                        $observed[]=['source_sha256'=>$sha,'state'=>'ALREADY_QUALIFIED'];
                    }catch(RuntimeException|\JsonException $e){
                        $observed[]=['source_sha256'=>$sha,'state'=>'HOLD','reason'=>'PI_ARCHIVE_QUALIFICATION_EXISTING_RESULT_HOLD'];
                    }
                }
                usort($observed,static fn($a,$b)=>strcmp($a['source_sha256'],$b['source_sha256']));
                // Existing ready qualification has priority. When it is idle,
                // resume retained intake from successful discovery checkpoints.
                $intake=$this->retainDiscoveredOriginalTick($root,$tenant,$retained,$raw,$reserve);
                if(isset($intake['action']))return $base+$intake+['qualification_queue'=>$observed];
                $holds=array_filter($observed,static fn($v)=>$v['state']==='HOLD');
                $waiting=array_filter($observed,static fn($v)=>$v['state']==='COOLDOWN');
                $held=$holds||$intake['state']==='HOLD';$wait=$waiting||$intake['state']==='QUEUE_WAITING';
                return $base+['state'=>$held?'HOLD':($wait?'QUEUE_WAITING':'QUEUE_IDLE'),
                    'reason'=>$held?'PI_ARCHIVE_QUALIFICATION_QUEUE_NO_READY_WITH_HOLDS':null,'queue'=>$observed,'retention'=>$intake];
            });
        }catch(RuntimeException|\JsonException $e){
            return $base+['state'=>'HOLD','reason'=>preg_match('/\API_[A-Z0-9_]+\z/D',$e->getMessage())
                ?$e->getMessage():'PI_ARCHIVE_QUALIFICATION_TICK_HOLD'];
        }catch(\Throwable $e){
            // An unexpected storage/cache/runtime fault is not a successful
            // recovery. Preserve the committed intent and surface a hold.
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_QUALIFICATION_INTERNAL_FAILURE_HOLD'];
        }
    }

    public function scheduledNativeWindowTick():array
    {
        $base=['schema'=>'PI_NATIVE_WINDOW_TICK_V1','network_used'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(config('pi.document_evidence.enabled',false)!==true||config('pi.document_evidence.native_window_scheduled',false)!==true)
            return $base+['state'=>'DISABLED'];
        if(config('pi.document_evidence.native_window_worker_approved',false)!==true)
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_NATIVE_WINDOW_WORKER_APPROVAL_HOLD'];
        $tenant=config('pi.document_evidence.native_window_tenant');
        $prefix=config('pi.document_evidence.native_window_prefix');
        $auto=config('pi.document_evidence.native_window_auto_admit',false)===true;
        $path=config('pi.document_evidence.native_window_extractor.path');
        $pin=config('pi.document_evidence.native_window_extractor.sha256');
        $limit=filter_var(config('pi.document_evidence.archive_quota_bytes'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $warning=filter_var(config('pi.document_evidence.warning_percent'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99]]);
        if(!is_string($tenant)||$tenant===''||($auto&&$prefix!==null&&$prefix!=='')
            ||(!$auto&&(!is_string($prefix)||!preg_match('/\A[A-F0-9]{64}\z/D',$prefix)))
            ||!is_string($path)||!is_string($pin)||!preg_match('/\A[A-F0-9]{64}\z/D',$pin)||$limit===false||$warning===false)
            return $base+['state'=>'HOLD','reason'=>'PI_ARCHIVE_NATIVE_WINDOW_CONFIG_HOLD'];
        try{
            $root=$this->tenantArchiveRoot($tenant,false,false);
            if(!$auto){
                $status=$this->nativeWindowStatus($root,$prefix);
                if($status['next_page']===null)return $base+['state'=>'QUEUE_IDLE','checkpoint'=>$status];
                $p=$this->inspectDocument($root,$prefix);
                if(!$this->scanFresh($p))return $base+$this->scheduledScanRenewal($root,$tenant,$p,$limit,$warning);
                $key=$this->continuationKey('native',$tenant,$status['predecessor_sha256']);
                return $base+$this->runContinuation($key,
                    fn()=> $this->advanceNativeWindow($root,$prefix,$status['next_page'],$path,$pin,$limit,$warning));
            }
            $groups=[];$observed=[];$ready=[];
            foreach($this->quarantineManifests($root) as $id=>$b){
                if(($b['qualification']['extractor_scope']??null)!=='EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK')continue;
                $sha=$b['source_sha256']??null;
                if(!is_string($sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha))
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_QUEUE_MANIFEST_HOLD');
                $groups[$sha][]=$id;
            }
            ksort($groups,SORT_STRING);
            foreach($groups as $sha=>$ids){
                if(count($ids)!==1){
                    $observed[]=['source_sha256'=>$sha,'state'=>'HOLD','reason'=>'PI_ARCHIVE_NATIVE_WINDOW_DUPLICATE_SOURCE_HOLD'];continue;
                }
                $id=$ids[0];
                try{
                    $status=$this->nativeWindowStatus($root,$id);
                    $p=$this->inspectDocument($root,$id);$q=$p['qualification'];
                    $reason=null;$state=$status['next_page']===null?'COMPLETE':'READY';
                    $renew=$state==='READY'&&!$this->scanFresh($p);
                    if($renew){
                        $scan=$this->scanRenewalOpportunity($tenant,$p);
                        $state=$scan['state'];$reason=$scan['reason']??'PI_ARCHIVE_SCAN_RENEWAL_DUE';
                    }
                    if($state==='READY'&&$pin!==$q['extractor_sha256']){
                        $state='HOLD';$reason='PI_ARCHIVE_NATIVE_WINDOW_WORKER_DRIFT_HOLD';
                    }
                    if($state==='READY'&&!$renew){
                        $retry=$this->continuationState($this->continuationKey('native',$tenant,$status['predecessor_sha256']));
                        if($retry['state']!=='READY'){$state=$retry['state'];$reason=$retry['reason'];}
                    }
                    $observed[]=['prefix_bundle_id'=>$id,'source_sha256'=>$sha,'state'=>$state,'reason'=>$reason,
                        'native_observed_pages'=>$status['native_observed_pages'],'remaining_pages'=>$status['remaining_pages']];
                    if($state==='READY')$ready[]=$status;
                }catch(RuntimeException|\JsonException $e){
                    $observed[]=['prefix_bundle_id'=>$id,'source_sha256'=>$sha,'state'=>'HOLD',
                        'reason'=>preg_match('/\API_[A-Z0-9_]+\z/D',$e->getMessage())?$e->getMessage():'PI_ARCHIVE_NATIVE_WINDOW_ITEM_HOLD'];
                }
            }
            usort($ready,static fn($a,$b)=>[$a['native_observed_pages'],$a['prefix_bundle_id']]<=>[$b['native_observed_pages'],$b['prefix_bundle_id']]);
            if(!$ready){
                $holds=array_filter($observed,static fn($v)=>$v['state']==='HOLD');
                $waiting=array_filter($observed,static fn($v)=>$v['state']==='COOLDOWN');
                return $base+['state'=>$holds?'HOLD':($waiting?'QUEUE_WAITING':'QUEUE_IDLE'),'reason'=>$holds?'PI_ARCHIVE_NATIVE_WINDOW_QUEUE_NO_READY_WITH_HOLDS':null,
                    'admission'=>'EXISTING_QUALIFIED_TENANT_PREFIXES','queue'=>$observed];
            }
            $selected=$ready[0];
            $p=$this->inspectDocument($root,$selected['prefix_bundle_id']);
            if(!$this->scanFresh($p))return $base+$this->scheduledScanRenewal($root,$tenant,$p,$limit,$warning)
                +['selected_prefix'=>$selected['prefix_bundle_id'],'queue'=>$observed];
            $out=$this->runContinuation($this->continuationKey('native',$tenant,$selected['predecessor_sha256']),
                fn()=> $this->advanceNativeWindow($root,$selected['prefix_bundle_id'],$selected['next_page'],$path,$pin,$limit,$warning));
            return $base+$out+['admission'=>'EXISTING_QUALIFIED_TENANT_PREFIXES','queue'=>$observed];
        }catch(RuntimeException $e){
            return $base+['state'=>'HOLD','reason'=>preg_match('/\API_[A-Z0-9_]+\z/D',$e->getMessage())
                ?$e->getMessage():'PI_ARCHIVE_NATIVE_WINDOW_TICK_HOLD'];
        }
    }

    private function publishDocument(string $root,string $original,string $sha,string $format,array $data,callable $reserve):array
    {
        $raw=$this->encode($data);
        if(strlen($raw)>self::MAX_BYTES)throw new RuntimeException('PI_ARCHIVE_MANIFEST_SIZE_HOLD');
        $bundle=strtoupper(hash('sha256',$raw));
        $target=$this->archivePath($root,$bundle);
        if(!is_dir($target)){
            $size=filesize($original);
            if(!is_int($size)||$size<0)throw new RuntimeException('PI_ARCHIVE_CAPACITY_SIZE_HOLD');
            $reserve($size+strlen($raw));
            $stage=$root.DIRECTORY_SEPARATOR.'.stage-'.bin2hex(random_bytes(16));
            if(!mkdir($stage,0700))throw new RuntimeException('PI_ARCHIVE_STAGE_HOLD');
            if(!copy($original,$stage.DIRECTORY_SEPARATOR.'source.'.$format))throw new RuntimeException('PI_ARCHIVE_COPY_HOLD');
            $this->privateFile($stage.DIRECTORY_SEPARATOR.'source.'.$format);
            $this->source($stage.DIRECTORY_SEPARATOR.'source.'.$format,$sha);
            $fp=fopen($stage.DIRECTORY_SEPARATOR.'bundle.json','xb');
            try{if(!$fp||fwrite($fp,$raw)!==strlen($raw)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))throw new RuntimeException('PI_ARCHIVE_WRITE_HOLD');}
            finally{if(is_resource($fp))fclose($fp);}
            $this->privateFile($stage.DIRECTORY_SEPARATOR.'bundle.json');
            if(!rename($stage,$target))throw new RuntimeException('PI_ARCHIVE_COMMIT_HOLD');
        }
        return $this->inspectDocument($root,$bundle);
    }

    private function archivePath(string $root,string $id):string
    {
        // Existing root/id validator also rejects root or final-path symlinks.
        $path=substr($this->file($root,$id),0,-5);
        if(is_link($path))throw new RuntimeException('PI_ARCHIVE_PATH_HOLD');
        return $path;
    }

    public function inspectDocument(string $root,string $id,bool $rederive=false):array
    {
        $dir=$this->archivePath($root,$id);$file=$dir.DIRECTORY_SEPARATOR.'bundle.json';
        if(is_link($file)||!is_file($file)||filesize($file)>self::MAX_BYTES)throw new RuntimeException('PI_ARCHIVE_MANIFEST_HOLD');
        $raw=file_get_contents($file);
        if(!is_string($raw)||!hash_equals($id,strtoupper(hash('sha256',$raw))))throw new RuntimeException('PI_ARCHIVE_HASH_HOLD');
        $b=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
        if(($b['schema']??null)==='PI_DOCUMENT_ARCHIVE_QUARANTINE_V1')
            return $this->inspectQuarantinedOriginal($dir,$id,$b,$rederive);
        if(($b['schema']??null)!=='PI_DOCUMENT_ARCHIVE_V1'||($b['numeric_admission']??null)!==0
            ||($b['production_admission']??null)!=='DENIED'||($b['minimum_retention_days']??null)!==365
            ||!in_array($b['format']??null,['pdf','docx','xlsx','csv','tsv','json','xml','html','htm'],true)
            ||($b['catalogue']['source_sha256']??null)!==($b['source_sha256']??null))throw new RuntimeException('PI_ARCHIVE_CONTRACT_HOLD');
        $scope=$b['extraction_scope']??'NATIVE_DEFAULT';
        if(!in_array($scope,['NATIVE_DEFAULT','HTML_TABLES','PDF_NATIVE_TABLES','PDF_UNIFIED'],true)
            ||($scope==='HTML_TABLES'&&(!in_array($b['format'],['html','htm'],true)
                ||($b['catalogue']['coverage']['scope']??null)!=='SELECTED_SUPPORTED_DOM_TABLES_ONLY'))
            ||($scope==='NATIVE_DEFAULT'&&($b['catalogue']['coverage']['scope']??null)==='SELECTED_SUPPORTED_DOM_TABLES_ONLY'))
            throw new RuntimeException('PI_ARCHIVE_EXTRACTION_SCOPE_HOLD');
        $original=$dir.DIRECTORY_SEPARATOR.'source.'.$b['format'];$this->source($original,$b['source_sha256']);
        (new DocumentEvidenceCatalogue)->search($b['catalogue'],'integrity-check',1);
        $official=null;
        if(($b['source_rights']??null)==='PUBLIC_OFFICIAL_INTERNAL_USE'){
            $official=(new \App\Services\Pi\Discovery\OfficialSourceRegistry)->publicInternalUseDocument($b['source_sha256']);
            if($b['format']!=='pdf'||$official===null||($b['official_source']??null)!==$official||$official['physical_pages']!==$b['expected_pages'])
                throw new RuntimeException('PI_ARCHIVE_OFFICIAL_SOURCE_HOLD');
        }elseif(isset($b['official_source'])||(
            !in_array($b['source_rights']??null,['USER_LOCAL_PROCESSING_ATTESTATION_NOT_LEGAL_ADMISSION','ACCOUNT_AUTHORIZED_LOCAL_PROCESSING_NOT_LEGAL_ADMISSION'],true)
            &&!( !array_key_exists('source_rights',$b)&&in_array($scope,['NATIVE_DEFAULT','HTML_TABLES'],true)&&!isset($b['native_tables']) )
        ))throw new RuntimeException('PI_ARCHIVE_SOURCE_POLICY_HOLD');
        // Historical V1 manifests can lack source_rights. Their existing private
        // integrity/read scope is preserved; never infer public classification.
        $tables=null;
        if($scope==='PDF_NATIVE_TABLES')$tables=$this->verifyNativeTables($b);
        elseif(isset($b['native_tables']))throw new RuntimeException('PI_ARCHIVE_NATIVE_TABLE_SCOPE_HOLD');
        $unified=null;
        if($scope==='PDF_UNIFIED'){
            if($b['format']!=='pdf'||($b['catalogue']['coverage']['scope']??null)!=='UNIFIED_PDF_ENGINE')
                throw new RuntimeException('PI_UNIFIED_ARCHIVE_SCOPE');
            $interpreter=new UnifiedPdfEvidence;
            $version=$b['unified_domain_version']??2;
            if(!is_int($version)||!in_array($version,[1,2],true))throw new RuntimeException('PI_UNIFIED_DOMAIN_VERSION_UNSUPPORTED');
            $domain=$interpreter->domain($b['catalogue'],$version);
            $expected=$b['unified_derivation_sha256']??'';
            $matches=hash_equals($expected,strtoupper(hash('sha256',$this->encode($domain))));
            if(!$matches&&!isset($b['unified_domain_version'])){
                $version=1;$domain=$interpreter->domain($b['catalogue'],1);
                $matches=hash_equals($expected,strtoupper(hash('sha256',$this->encode($domain))));
            }
            if(!$matches)throw new RuntimeException('PI_UNIFIED_DERIVATION_MISMATCH');
            $unified=['domain'=>$domain,'domain_version'=>$version,'coverage'=>$b['catalogue']['coverage'],
                'replay_basis'=>'RETAINED_ENGINE_OBSERVATIONS_NOT_FRESH_MODEL_INFERENCE'];
        }
        if($rederive&&$scope!=='PDF_UNIFIED'){
            $new=$this->documentCatalogue($b['document_id'],$original,$b['source_sha256'],$b['expected_pages'],$scope==='PDF_NATIVE_TABLES'?'NATIVE_DEFAULT':$scope);
            if(!hash_equals(hash('sha256',$this->encode($b['catalogue'])),hash('sha256',$this->encode($new))))throw new RuntimeException('PI_ARCHIVE_DERIVATION_HOLD');
        }
        return ['schema'=>'PI_DOCUMENT_ARCHIVE_RECEIPT_V1','bundle_id'=>$id,'state'=>$rederive?($scope==='PDF_UNIFIED'?'RETAINED_OBSERVATION_REPLAY_MATCH':'REPLAY_MATCH'):'INTEGRITY_VERIFIED',
            'source_sha256'=>$b['source_sha256'],'document_id'=>$b['document_id'],'format'=>$b['format'],
            'fragment_count'=>$b['catalogue']['fragment_count'],'catalogue'=>$b['catalogue'],'created_at'=>$b['created_at'],
            'physical_pages'=>$b['expected_pages']??null,'source_rights'=>$b['source_rights']??'NOT_ASSESSED',
            'minimum_retention_days'=>365,'deletion'=>'NOT_IMPLEMENTED_NO_AUTOMATIC_PURGE','numeric_admission'=>0,'production_admission'=>'DENIED']
            +($scope!=='NATIVE_DEFAULT'?['extraction_scope'=>$scope]:[])
            +($official!==null?['source_policy'=>$official]:[])
            +($tables!==null?['native_tables'=>$tables]:[])
            +($unified!==null?['unified_pdf'=>$unified]:[]);
    }

    /** On-demand supplemental geometry of a known held page, not a new archive
     * or an authoritative replacement. No client-selected executable or path. */
    /** An explicit supplemental DOCX inspection, not a new archive or replay derivation. */
    public function officeFootnoteSupplement(string $root,string $id):array
    {
        $before=$this->inspectDocument($root,$id);
        if(($before['format']??null)!=='docx'||($before['schema']??null)!=='PI_DOCUMENT_ARCHIVE_RECEIPT_V1')
            throw new RuntimeException('PI_OFFICE_NOTE_SCOPE_HOLD');
        $source=$this->archivePath($root,$id).DIRECTORY_SEPARATOR.'source.docx';
        $new=(new DocumentEvidenceCatalogue)->read($before['document_id'],$source,$before['source_sha256'],null,true);
        $old=$before['catalogue'];
        // Opt-in metadata may add note IDs but must not change any retained physical
        // locator, text, hash, kind, source or record count.
        if(count($new['records'])!==count($old['records']))throw new RuntimeException('PI_OFFICE_NOTE_BASELINE_HOLD');
        $nested=0;
        foreach($new['records'] as $i=>$r){
            if(substr_count($r['locator'],'/table=')>0)$nested++;
            unset($r['metadata']['footnote_reference_ids']);
            if($r!==$old['records'][$i])throw new RuntimeException('PI_OFFICE_NOTE_BASELINE_HOLD');
        }
        if($this->inspectDocument($root,$id)!==$before)throw new RuntimeException('PI_OFFICE_NOTE_ARCHIVE_DRIFT_HOLD');
        return ['schema'=>'PI_ARCHIVED_OFFICE_NOTE_REVIEW_V1','bundle_id'=>$id,
            'source_sha256'=>$before['source_sha256'],'physical_fragments'=>$old['fragment_count'],
            'nested_cells'=>$nested,'footnote_review'=>$new['coverage']['footnote_review'],
            'baseline_unchanged'=>true,'persistence'=>'DOWNLOADABLE_SUPPLEMENT_NOT_ARCHIVE_MUTATION',
            'semantic_verification'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    public function nativeGridCandidate(string $root,string $id,int $page,bool $includeTrace=false,?array $borderlessClip=null,bool $gutters=false,bool $filledRules=false):array
    {
        if($filledRules&&($includeTrace||$borderlessClip!==null||$gutters))throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
        if($gutters&&$borderlessClip===null)throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
        if($borderlessClip!==null){
            if($includeTrace||!array_is_list($borderlessClip)||count($borderlessClip)!==4)
                throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
            foreach($borderlessClip as $n)if(!is_numeric($n)||!is_finite((float)$n)||(float)$n<0||(float)$n>20000)
                throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
            $borderlessClip=array_map('floatval',$borderlessClip);
            if($borderlessClip[0]>=$borderlessClip[2]||$borderlessClip[1]>=$borderlessClip[3])
                throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
        }
        $jobs=new UnifiedPdfJob;$independent=$jobs->isIndependentArchive($root,$id);
        if($independent){
            [$archiveRoot,$job,$snapshot,$b]=$jobs->independentContext($root,$id);
            if($page<1||$page>$b['physical_pages']||isset($b['selected_pages'])&&!in_array($page,$b['selected_pages'],true))
                throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
            $holds=[];
            foreach((new UnifiedPdfPersistentCatalogue)->exportSegments($archiveRoot,$job,$snapshot) as $part){
                if($page<$part['segment']['start']||$page>$part['segment']['end'])continue;
                $holds=array_values(array_filter($part['catalogue']['coverage']['table_holds']??[],
                    static fn($h)=>($h['page']??null)===$page&&($h['state']??null)==='STRUCTURE_REVIEW_REQUIRED'));
                break;
            }
        }else{
            $b=$this->inspectDocument($root,$id);
            if(($b['extraction_scope']??null)!=='PDF_UNIFIED'||($b['format']??null)!=='pdf'
                ||!in_array($page,$b['unified_pdf']['coverage']['selected_pages']??[],true))
                throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
            $holds=array_values(array_filter($b['unified_pdf']['coverage']['table_holds']??[],
                static fn($h)=>($h['page']??null)===$page&&($h['state']??null)==='STRUCTURE_REVIEW_REQUIRED'));
        }
        if(!$holds&&$borderlessClip===null)throw new RuntimeException('PI_NATIVE_GRID_SCOPE_HOLD');
        $python=getenv('PI_NATIVE_GRID_PYTHON');
        if(!$python||!is_file($python)||!is_readable($python)||realpath($python)===false
            ||!(DIRECTORY_SEPARATOR==='\\'?preg_match('~\A[A-Za-z]:[\\\\/]~D',$python):str_starts_with($python,'/')))
            throw new RuntimeException('PI_NATIVE_GRID_ENGINE_UNAVAILABLE');
        $source=$independent?$jobs->independentOriginal($root,$id):$this->archivePath($root,$id).DIRECTORY_SEPARATOR.'source.pdf';
        $script=base_path('scripts/pi-pdf-native-grid-candidate.py');
        if(!is_file($script)||is_link($script))throw new RuntimeException('PI_NATIVE_GRID_ENGINE_UNAVAILABLE');
        // Native PDF libraries can emit diagnostics on stdout. Use a private
        // bounded result file, as the existing unified adapter does, rather
        // than interpreting the entire diagnostic stream as JSON.
        $out=tempnam(sys_get_temp_dir(),'pi-native-grid-');
        if($out===false)throw new RuntimeException('PI_NATIVE_GRID_TEMP_HOLD');
        try{
            $this->privateFile($out);
            $command=[$python,$script,$source,(string)$page,$b['source_sha256'],$out];
            if($includeTrace)$command[]='--include-trace';
            if($borderlessClip!==null){$command[]='--borderless-clip';foreach($borderlessClip as $n)$command[]=(string)$n;}
            if($gutters)$command[]='--borderless-gutters';
            if($filledRules)$command[]='--filled-rules';
            $this->boundedWorkerOutput($command,45,65536);
            clearstatcache(true,$out);
            if(is_link($out)||!is_file($out)||filesize($out)>12*1024*1024)
                throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
            $raw=file_get_contents($out,false,null,0,12*1024*1024+1);
            if(!is_string($raw)||strlen($raw)>12*1024*1024)throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
            $d=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        }finally{
            if(is_file($out)&&!is_link($out))unlink($out);
        }
        if(($d['schema']??null)!==($borderlessClip===null?'PI_NATIVE_GRID_CANDIDATE_V1':'PI_NATIVE_BORDERLESS_GRID_CANDIDATE_V1')||($d['source_sha256']??null)!==$b['source_sha256']
            ||($d['physical_pages']??null)!==$b['physical_pages']||($d['physical_page']??null)!==$page
            ||($d['engine_version']??null)!=='1.26.7'||($d['coordinate_space']??null)!=='PYMUPDF_PAGE_POINTS'
            ||($d['numeric_admission']??null)!==0||($d['production_admission']??null)!=='DENIED'
            ||($d['replacement_authorized']??null)!==false||!is_array($d['tables']??null)
            ||!array_is_list($d['tables'])||count($d['tables'])>20)
            throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
        if($borderlessClip!==null){
            NativeGridCandidateContract::validateBorderless($d,$borderlessClip,$gutters?'WHITESPACE_GUTTERS_ONLY':'TEXT_ALIGNMENT_ONLY');
        }elseif(isset($d['selected_clip'])||isset($d['strategy']))throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
        NativeGridCandidateContract::validateFilledRuleMode($d,$filledRules);
        $geometry=[];
        foreach($d['tables'] as $i=>$table){
            if(!is_array($table))throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
            $geometry[]=NativeGridCandidateContract::validate($table,$page,$i+1);
        }
        $splitCellReviews=[];
        foreach($d['tables'] as $i=>$table)$splitCellReviews[]=NativeGridCandidateContract::reviewSplitCells($table,$page,$i+1);
        $shiftedRoleSlotReviews=[];
        foreach($d['tables'] as $i=>$table)$shiftedRoleSlotReviews[]=NativeGridCandidateContract::reviewShiftedRoleSlots($table,$page,$i+1);
        $traceChecks=null;
        if($includeTrace){
            if(!is_array($d['trace_supplement']??null))throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
            $traceChecks=NativeGridCandidateContract::validateTrace($d['trace_supplement'],$d);
        }elseif(array_key_exists('trace_supplement',$d))throw new RuntimeException('PI_NATIVE_GRID_OUTPUT_HOLD');
        $this->source($source,$b['source_sha256']);
        // The original receipt and its derivation must remain unchanged.
        if($independent)$jobs->independentReceipt($root,$id);else $this->inspectDocument($root,$id);
        return ['schema'=>$borderlessClip===null?'PI_NATIVE_GRID_SUPPLEMENT_V1':'PI_NATIVE_BORDERLESS_GRID_SUPPLEMENT_V1','bundle_id'=>$id,
            'source_sha256'=>$b['source_sha256'],'physical_page'=>$page,
            'state'=>$d['tables']?'CANDIDATE_REVIEW_REQUIRED':'NO_NATIVE_GRID',
            'prior_holds'=>$holds,'observation_sha256'=>strtoupper(hash('sha256',$raw)),
            'observation'=>$d,'geometry_checks'=>$geometry,'split_cell_reviews'=>$splitCellReviews,'shifted_role_slot_reviews'=>$shiftedRoleSlotReviews,'persistence'=>'DOWNLOADABLE_SUPPLEMENT_NOT_ARCHIVE_MUTATION',
            'replacement_authorized'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED']
            +($includeTrace?['trace_checks'=>$traceChecks]:[]);
    }

    private function inspectQuarantinedOriginal(string $dir,string $id,array $b,bool $rederive):array
    {
        if($rederive)throw new RuntimeException('PI_ARCHIVE_QUARANTINE_EXTRACTION_HOLD');
        $sha=$b['source_sha256']??null;$raw=$b['observation_receipt']??null;$path=$b['observation_receipt_path']??null;
        $policy=$b['source_policy']??null;
        if(!is_string($sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||($b['format']??null)!=='pdf'
            ||($b['document_id']??null)!=='PUBLIC-'.$sha||($b['minimum_retention_days']??null)!==365
            ||($b['extraction_authorized']??null)!==false||($b['numeric_admission']??null)!==0
            ||($b['production_admission']??null)!=='DENIED'||(isset($b['catalogue'])||isset($b['native_tables']))
            ||!is_string($raw)||strlen($raw)>2000000||!is_string($path)
            ||$path!=='pi/discovery/observations/'.hash('sha256',$raw).'.json'
            ||!is_array($policy)||($policy['classification']??null)!=='PUBLIC_OFFICIAL_INTERNAL_USE'
            ||($policy['source_sha256']??null)!==$sha||($policy['extraction_authorized']??null)!==false
            ||($policy['production_admission']??null)!=='DENIED')
            throw new RuntimeException('PI_ARCHIVE_QUARANTINE_CONTRACT_HOLD');
        $receipt=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        $result=$receipt['result']??[];$url=$receipt['url']??null;
        if(($receipt['schema']??null)!=='PI_PUBLICATION_OBSERVATION_V1'||($receipt['kind']??null)!=='DOCUMENT'
            ||($receipt['production_admission']??null)!=='DENIED'||!is_string($url)
            ||($receipt['item_id']??null)!==hash('sha256','DOCUMENT'."\0".$url)
            ||($receipt['seed_id']??null)!==($policy['seed_id']??null)||($policy['url']??null)!==$url
            ||($result['public_source_policy']??null)!==$policy||($result['sha256']??null)!==strtolower($sha)
            ||($result['state']??null)!=='DOCUMENT_HASH_VERIFIED_QUARANTINE'||($result['extraction_authorized']??null)!==false)
            throw new RuntimeException('PI_ARCHIVE_QUARANTINE_RECEIPT_HOLD');
        $original=$dir.DIRECTORY_SEPARATOR.'source.pdf';$this->source($original,$sha);
        if(filesize($original)!==($result['size']??null))throw new RuntimeException('PI_ARCHIVE_QUARANTINE_SIZE_HOLD');
        $qualified=null;
        if(array_key_exists('qualification',$b)){
            $q=$b['qualification'];$catalogue=$q['candidate_catalogue']??null;
            $parentData=$b;unset($parentData['qualification']);
            if(!is_array($q)||($q['schema']??null)!=='PI_PUBLIC_ORIGINAL_SCAN_NATIVE_CANDIDATE_V1'
                ||($q['source_sha256']??null)!==$sha||($q['parent_bundle_id']??null)!==strtoupper(hash('sha256',$this->encode($parentData)))
                ||($q['scan_exit']??null)!==0||($q['malware_scan']??null)!=='NO_DETECTION_BOUNDED_OFFICIAL_SIGNATURE_SCAN'
                ||!in_array($q['extractor_scope']??null,['EXPLICIT_POPPLER_NO_FALLBACK','EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK'],true)
                ||($q['privacy_review']??null)!=='NOT_ASSESSED'||($q['worker_operational_approval']??null)!=='NOT_ASSESSED'
                ||($q['numeric_admission']??null)!==0||($q['production_admission']??null)!=='DENIED'
                ||!is_int($q['physical_pages']??null)||$q['physical_pages']<1||$q['physical_pages']>10000
                ||!is_array($catalogue)||($catalogue['source_sha256']??null)!==$sha
                ||($catalogue['document_id']??null)!==$b['document_id']||($catalogue['format']??null)!=='pdf'
                ||($catalogue['numeric_admission']??null)!==0||($catalogue['production_admission']??null)!=='DENIED')
                throw new RuntimeException('PI_ARCHIVE_QUALIFICATION_CONTRACT_HOLD');
            foreach(['scanner_sha256','scan_output_sha256','pdfinfo_sha256','pdfinfo_output_sha256','extractor_sha256'] as $k)
                if(!preg_match('/\A[A-F0-9]{64}\z/D',$q[$k]??''))throw new RuntimeException('PI_ARCHIVE_QUALIFICATION_PIN_HOLD');
            (new DocumentEvidenceCatalogue)->search($catalogue,'integrity-check',1);
            $coverage=$catalogue['coverage']??[];
            if($q['extractor_scope']==='EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK'){
                if($q['physical_pages']<=20||($coverage['scope']??null)!=='NATIVE_PREFIX_PAGE_SAMPLE'
                    ||($coverage['physical_pages']??null)!==20||($coverage['sample_pages']??null)!==[1,20]
                    ||($coverage['source_physical_pages']??null)!==$q['physical_pages']||($coverage['complete_document_scope']??null)!==false
                    ||!is_string($q['native_full_read_hold']??null)||!preg_match('/\API_RDI_[A-Z0-9_]+\z/D',$q['native_full_read_hold'])
                    ||isset($q['sparse_recovery'])||isset($q['sparse_continuations']))
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_PREFIX_SCOPE_HOLD');
                $strategy=$q['native_read_strategy']??null;
                if($q['native_full_read_hold']==='PI_RDI_NATIVE_WINDOW_POLICY_HOLD'){
                    if(!is_array($strategy)||($strategy['mode']??null)!=='CONFIGURED_WINDOW_FIRST'
                        ||($strategy['full_read_attempted']??null)!==false||!is_int($strategy['threshold_pages']??null)
                        ||$strategy['threshold_pages']<21||$strategy['threshold_pages']>$q['physical_pages'])
                        throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_POLICY_HOLD');
                }elseif($strategy!==null)throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_POLICY_HOLD');
                foreach($catalogue['records'] as $record){
                    if(($record['kind']??null)!=='pdf_native_text_line'
                        ||!preg_match('~\Apdf#page=([1-9]\d*)/line=[1-9]\d*\z~D',$record['locator'],$m)||(int)$m[1]>20)
                        throw new RuntimeException('PI_ARCHIVE_NATIVE_PREFIX_SCOPE_HOLD');
                }
            }elseif(($coverage['scope']??null)!=='ALL_NATIVE_TEXT_LINES'||($coverage['physical_pages']??null)!==$q['physical_pages']
                ||isset($q['native_full_read_hold'])||isset($q['native_read_strategy']))throw new RuntimeException('PI_ARCHIVE_NATIVE_FULL_SCOPE_HOLD');
            // Metadata only. Unreviewed text never crosses the quarantine boundary.
            $qualified=$q;unset($qualified['candidate_catalogue']);
            $qualified['candidate_fragment_count']=$catalogue['fragment_count'];
            if($q['extractor_scope']==='EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK')$qualified['candidate_coverage']=$coverage;
            if(isset($q['sparse_recovery'])){
                $qualified['sparse_recovery']=$this->inspectSparseRecovery($q['sparse_recovery'],$catalogue,$sha,$q['physical_pages']);
                if(array_key_exists('sparse_continuations',$q)){
                    $chain=$q['sparse_continuations'];
                    if(!is_array($chain)||!array_is_list($chain)||!count($chain)||count($chain)>31)
                        throw new RuntimeException('PI_ARCHIVE_SPARSE_HISTORY_HOLD');
                    $prefix=$b;unset($prefix['qualification']['sparse_continuations']);
                    $attempted=$q['sparse_recovery']['plan']['selected_pages'];$views=[];
                    foreach($chain as $batch){
                        if(!is_array($batch)||($batch['predecessor_bundle_id']??null)!==strtoupper(hash('sha256',$this->encode($prefix)))
                            ||($batch['worker_sha256']??null)!==$q['sparse_recovery']['worker_sha256'])
                            throw new RuntimeException('PI_ARCHIVE_SPARSE_HISTORY_HOLD');
                        $view=$this->inspectSparseRecovery($batch,$catalogue,$sha,$q['physical_pages'],$attempted);
                        if(!$view['plan']['selected_pages'])throw new RuntimeException('PI_ARCHIVE_SPARSE_HISTORY_HOLD');
                        $attempted=array_merge($attempted,$view['plan']['selected_pages']);
                        $views[]=$view;$prefix['qualification']['sparse_continuations'][]=$batch;
                    }
                    $qualified['sparse_continuations']=$views;
                }
            }elseif(array_key_exists('sparse_continuations',$q))throw new RuntimeException('PI_ARCHIVE_SPARSE_HISTORY_HOLD');
        }
        $renewal=$qualified!==null?$this->scanRenewals(dirname($dir),$b):null;
        return ['schema'=>'PI_DOCUMENT_ARCHIVE_RECEIPT_V1','bundle_id'=>$id,'state'=>'QUARANTINED_ORIGINAL_VERIFIED',
            'source_sha256'=>$sha,'document_id'=>$b['document_id'],'format'=>'pdf','fragment_count'=>0,
            'source_policy'=>$policy,'observation_receipt_path'=>$path,'minimum_retention_days'=>365,
            'deletion'=>'NOT_IMPLEMENTED_NO_AUTOMATIC_PURGE','extraction_authorized'=>false,'download_authorized'=>false,
            'numeric_admission'=>0,'production_admission'=>'DENIED']+($qualified!==null?['qualification'=>$qualified]:[])
            +($renewal!==null&&$renewal['records']?['security_scan_renewal'=>$renewal]:[]);
    }

    /** Re-derive the routing plan and OCR catalogues from retained observations.
     * Only metadata is returned; no unreviewed native/OCR text leaves quarantine.
     */
    private function inspectSparseRecovery(array $v,array $native,string $sha,int $pages,array $attempted=[]):array
    {
        $plan=$v['plan']??null;$attempts=$v['attempts']??null;$pins=$v['worker_sha256']??null;
        if(($v['schema']??null)!=='PI_RETAINED_SPARSE_RECOVERY_V1'||!is_array($plan)
            ||!is_int($plan['budget']??null)||$plan['budget']<1
            ||$plan!==(new UniversalNativeDocumentAcquisition)->sparsePagePlan($native,$plan['budget'],$attempted)
            ||$plan['physical_pages']!==$pages||!is_array($attempts)||!array_is_list($attempts)
            ||array_column($attempts,'page')!==$plan['selected_pages']||!is_array($pins)
            ||array_keys($pins)!==['pdftoppm','tesseract']||($v['native_preserved']??null)!==true
            ||($v['semantic_accuracy']??null)!=='NOT_ASSESSED'||($v['visual_completeness']??null)!=='NOT_ASSESSED'
            ||($v['numeric_admission']??null)!==0||($v['production_admission']??null)!=='DENIED')
            throw new RuntimeException('PI_ARCHIVE_SPARSE_REPLAY_HOLD');
        foreach($pins as $pin)if(!is_string($pin)||!preg_match('/\A[A-F0-9]{64}\z/D',$pin))
            throw new RuntimeException('PI_ARCHIVE_SPARSE_PIN_HOLD');
        $v['attempts']=$this->inspectVisualAttempts($attempts,$native['document_id'],$sha,$pages);
        $v['replay']='RETAINED_OBSERVATION_VALIDATED_NOT_FRESH_OCR';
        return $v;
    }

    private function inspectVisualAttempts(array $attempts,string $documentId,string $sha,int $pages):array
    {
        $rows=[];$reader=new DocumentEvidenceCatalogue;
        foreach($attempts as $a){
            if(($a['state']??null)==='OCR_EXECUTION_HOLD'){
                if(isset($a['inventory'])||!is_string($a['reason']??null))throw new RuntimeException('PI_ARCHIVE_SPARSE_ATTEMPT_HOLD');
                $rows[]=$a;continue;
            }
            $i=$a['inventory']??null;
            if(!is_array($i)||($i['schema']??null)!=='PI_VISUAL_EVIDENCE_INVENTORY_V1'
                ||($i['source_sha256']??null)!==$sha||($i['format']??null)!=='pdf'
                ||($i['page']??null)!==$a['page']||($i['document_physical_pages']??null)!==$pages)
                throw new RuntimeException('PI_ARCHIVE_SPARSE_PAGE_HOLD');
            $c=$reader->fromInventory($documentId,$i);
            if(($a['state']??null)!==($c['fragment_count']?'OCR_CANDIDATE_ONLY':'OCR_NO_WORDS_REVIEW_REQUIRED'))
                throw new RuntimeException('PI_ARCHIVE_SPARSE_STATE_HOLD');
            $rows[]=['page'=>$a['page'],'state'=>$a['state'],'candidate_fragment_count'=>$c['fragment_count'],
                'raster_sha256'=>$i['raster_sha256'],'catalogue_sha256'=>strtoupper(hash('sha256',$this->encode($c)))];
        }
        return $rows;
    }

    /** Verified logical backup/restore; never overwrite an existing archive or delete data. */
    /** Copy validated window observations in order. Destination capacity lock
     * is already held by the caller. Existing exact prefixes are reusable;
     * never truncate a newer backup or replace a conflicting observation.
     * A partial copy remains a valid contiguous prefix and can be resumed.
     */
    private function copyNativeWindows(string $sourceRoot,string $destinationRoot,string $id,array $snapshot,callable $reserve):array
    {
        $target=$this->nativeWindowStatus($destinationRoot,$id);
        $common=min(count($snapshot['windows']),count($target['windows']));
        if(array_slice($snapshot['windows'],0,$common)!==array_slice($target['windows'],0,$common))
            throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_BACKUP_CONFLICT_HOLD');
        if(count($target['windows'])>=count($snapshot['windows']))return $target;
        $src=dirname($this->archivePath($sourceRoot,$id)).DIRECTORY_SEPARATOR.'.native-windows-'.$id;
        $dst=dirname($this->archivePath($destinationRoot,$id)).DIRECTORY_SEPARATOR.'.native-windows-'.$id;
        $pending=array_slice($snapshot['windows'],$common);
        $reserve(array_sum(array_column($pending,'bytes')));
        if(!is_dir($dst)&&!mkdir($dst,0700))throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_PATH_HOLD');
        if(is_link($dst)||realpath($dst)!==$dst||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($dst)&0077)!==0))
            throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_PATH_HOLD');
        foreach($pending as $v){
            [$first,$last]=$v['sample_pages'];$name=sprintf('%05d-%05d.json',$first,$last);
            $from=$src.DIRECTORY_SEPARATOR.$name;$to=$dst.DIRECTORY_SEPARATOR.$name;
            if(is_link($src)||realpath($src)!==$src||is_link($from)||!is_file($from)||is_link($to)||file_exists($to))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_BACKUP_PATH_HOLD');
            $raw=file_get_contents($from,false,null,0,self::MAX_BYTES+1);
            if(!is_string($raw)||strlen($raw)!==$v['bytes']||strtoupper(hash('sha256',$raw))!==$v['file_sha256'])
                throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_BACKUP_HASH_HOLD');
            $tmp=$dst.DIRECTORY_SEPARATOR.'.stage-'.bin2hex(random_bytes(16));$fp=fopen($tmp,'xb');
            try{
                if(!$fp)throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_WRITE_HOLD');
                $this->privateFile($tmp);
                if(fwrite($fp,$raw)!==strlen($raw)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))
                    throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_WRITE_HOLD');
            }finally{if(is_resource($fp))fclose($fp);}
            if(is_link($to)||file_exists($to)||!rename($tmp,$to))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_COMMIT_HOLD');
        }
        $target=$this->nativeWindowStatus($destinationRoot,$id);
        if($target['windows']!==$snapshot['windows']||$target['predecessor_sha256']!==$snapshot['predecessor_sha256'])
            throw new RuntimeException('PI_ARCHIVE_NATIVE_WINDOW_BACKUP_REPLAY_HOLD');
        return $target;
    }

    private function copyNativeVisual(string $sourceRoot,string $destinationRoot,string $id,array $snapshot,callable $reserve):array
    {
        $target=$this->nativeVisualStatus($destinationRoot,$id);
        if($target['worker_sha256']!==null&&$snapshot['worker_sha256']!==null&&$target['worker_sha256']!==$snapshot['worker_sha256'])
            throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_BACKUP_CONFLICT_HOLD');
        $source=array_column($snapshot['records'],null,'page');$existing=array_column($target['records'],null,'page');
        foreach(array_intersect_key($source,$existing) as $page=>$record)if($existing[$page]!==$record)
            throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_BACKUP_CONFLICT_HOLD');
        $pending=array_diff_key($source,$existing);
        if($pending)$reserve(array_sum(array_column($pending,'bytes')));
        $src=dirname($this->archivePath($sourceRoot,$id)).DIRECTORY_SEPARATOR.'.native-visual-'.$id;
        $dst=dirname($this->archivePath($destinationRoot,$id)).DIRECTORY_SEPARATOR.'.native-visual-'.$id;
        foreach($pending as $record){
            $path=$src.DIRECTORY_SEPARATOR.$record['file'];
            if(is_link($src)||realpath($src)!==$src||is_link($path)||!is_file($path))
                throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_BACKUP_PATH_HOLD');
            $raw=file_get_contents($path,false,null,0,self::MAX_BYTES+1);
            if(!is_string($raw)||strlen($raw)!==$record['bytes']||strtoupper(hash('sha256',$raw))!==$record['file_sha256'])
                throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_BACKUP_HASH_HOLD');
            $this->writePrivateRecord($dst,$record['file'],$raw);
        }
        $actual=$this->nativeVisualStatus($destinationRoot,$id);
        $restored=array_column($actual['records'],null,'page');
        foreach($source as $page=>$record)if(($restored[$page]??null)!==$record)
            throw new RuntimeException('PI_ARCHIVE_NATIVE_VISUAL_BACKUP_REPLAY_HOLD');
        return $actual;
    }

    private function copyScanRenewals(string $sourceRoot,string $destinationRoot,string $id,array $snapshot,callable $reserve):void
    {
        $target=$this->inspectDocument($destinationRoot,$id)['security_scan_renewal']['records']??[];
        $source=$snapshot['records'];$common=min(count($target),count($source));
        if(array_slice($target,0,$common)!==array_slice($source,0,$common))
            throw new RuntimeException('PI_ARCHIVE_SCAN_BACKUP_CONFLICT_HOLD');
        $pending=array_slice($source,count($target));
        if($pending)$reserve(array_sum(array_column($pending,'bytes')));
        $anchor=$snapshot['qualification_anchor'];
        $src=dirname($this->archivePath($sourceRoot,$id)).DIRECTORY_SEPARATOR.'.scan-renewals-'.$anchor;
        $dst=dirname($this->archivePath($destinationRoot,$id)).DIRECTORY_SEPARATOR.'.scan-renewals-'.$anchor;
        foreach($pending as $record){
            $path=$src.DIRECTORY_SEPARATOR.$record['file'];
            if(is_link($src)||realpath($src)!==$src||is_link($path)||!is_file($path))
                throw new RuntimeException('PI_ARCHIVE_SCAN_BACKUP_PATH_HOLD');
            $raw=file_get_contents($path,false,null,0,65537);
            if(!is_string($raw)||strlen($raw)!==$record['bytes']||strtoupper(hash('sha256',$raw))!==$record['sha256'])
                throw new RuntimeException('PI_ARCHIVE_SCAN_BACKUP_HASH_HOLD');
            $this->writePrivateRecord($dst,$record['file'],$raw);
        }
        $actual=$this->inspectDocument($destinationRoot,$id)['security_scan_renewal']['records']??[];
        if(array_slice($actual,0,count($source))!==$source)throw new RuntimeException('PI_ARCHIVE_SCAN_BACKUP_REPLAY_HOLD');
    }

    public function copyDocument(string $sourceRoot,string $destinationRoot,string $id,?callable $reserve=null):array
    {
        if($reserve===null)throw new RuntimeException('PI_ARCHIVE_CAPACITY_POLICY_HOLD');
        $r=$this->inspectDocument($sourceRoot,$id);$src=$this->archivePath($sourceRoot,$id);$dst=$this->archivePath($destinationRoot,$id);
        $snapshot=($r['qualification']['extractor_scope']??null)==='EXPLICIT_POPPLER_PREFIX_WINDOW_NO_FALLBACK'
            ?$this->nativeWindowStatus($sourceRoot,$id):null;
        $visualSnapshot=$snapshot!==null?$this->nativeVisualStatus($sourceRoot,$id):null;
        if(!is_dir($dst)){
        $sourceBytes=filesize($src.DIRECTORY_SEPARATOR.'source.'.$r['format']);
        $bundleBytes=filesize($src.DIRECTORY_SEPARATOR.'bundle.json');
        if(!is_int($sourceBytes)||!is_int($bundleBytes)||$sourceBytes<0||$bundleBytes<0)
            throw new RuntimeException('PI_ARCHIVE_CAPACITY_SIZE_HOLD');
        $reserve($sourceBytes+$bundleBytes);
        $stage=$destinationRoot.DIRECTORY_SEPARATOR.'.stage-'.bin2hex(random_bytes(16));
        if(!mkdir($stage,0700))throw new RuntimeException('PI_ARCHIVE_STAGE_HOLD');
        foreach(['bundle.json','source.'.$r['format']] as $name){if(!copy($src.DIRECTORY_SEPARATOR.$name,$stage.DIRECTORY_SEPARATOR.$name))throw new RuntimeException('PI_ARCHIVE_BACKUP_HOLD');}
        foreach(['bundle.json','source.'.$r['format']] as $name)$this->privateFile($stage.DIRECTORY_SEPARATOR.$name);
        // Validate staged bytes before atomic visibility; original and backups stay intact.
        if(strtoupper(hash_file('sha256',$stage.DIRECTORY_SEPARATOR.'bundle.json'))!==$id)throw new RuntimeException('PI_ARCHIVE_BACKUP_HOLD');
        $this->source($stage.DIRECTORY_SEPARATOR.'source.'.$r['format'],$r['source_sha256']);
        if(!rename($stage,$dst))throw new RuntimeException('PI_ARCHIVE_BACKUP_HOLD');
        }
        if(isset($r['security_scan_renewal']))$this->copyScanRenewals($sourceRoot,$destinationRoot,$id,$r['security_scan_renewal'],$reserve);
        $result=$this->inspectDocument($destinationRoot,$id);
        if($snapshot!==null){
            $result['native_window_status']=$this->copyNativeWindows($sourceRoot,$destinationRoot,$id,$snapshot,$reserve);
            $result['native_window_backup_scope']='VERIFIED_CONTIGUOUS_SOURCE_SNAPSHOT_OR_NEWER_MATCHING_PREFIX';
            $result['native_visual_status']=$this->copyNativeVisual($sourceRoot,$destinationRoot,$id,$visualSnapshot,$reserve);
        }
        return $result;
    }
}
