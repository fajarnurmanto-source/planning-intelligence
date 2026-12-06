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
        $diskName=$backup?config('pi.document_evidence.backup_disk','local'):'local';
        if(!is_string($diskName)||!preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/D',$diskName)
            ||config('filesystems.disks.'.$diskName.'.driver')!=='local')throw new RuntimeException('PI_ARCHIVE_PRIVATE_LOCAL_DISK_HOLD');
        // All paths use the same lazy adapter. Even explicit writes must
        // validate the intended private location before creating any directory.
        $disk=Storage::build(array_replace(config('filesystems.disks.'.$diskName),['lazy_root_creation'=>true]));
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
        foreach([$backup?'document-evidence-backups':'document-evidence',hash('sha256',(string)$r->user()->tenant_id)] as $part){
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
        $v=$r->validate(['file'=>['required','file','max:20480'],'document_id'=>['required','regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D'],
            'local_processing_rights'=>['sometimes','accepted'],'pdf_pages'=>['nullable','integer','min:1','max:10000'],
            'extraction_scope'=>['nullable','in:NATIVE_DEFAULT,HTML_TABLES,PDF_NATIVE_TABLES'],
            'native_table_pages'=>['sometimes','array','min:1','max:4'],'native_table_pages.*'=>['required','integer','min:1','max:10000','distinct']]);
        $ext=strtolower($r->file('file')->getClientOriginalExtension());
        abort_unless(in_array($ext,['pdf','docx','xlsx','csv','tsv','json','xml','html','htm'],true),422);
        abort_if($ext==='pdf'&&!isset($v['pdf_pages']),422);
        $scope=$v['extraction_scope']??'NATIVE_DEFAULT';
        abort_if($scope==='HTML_TABLES'&&!in_array($ext,['html','htm'],true),422);
        $selection=array_map('intval',$v['native_table_pages']??[]);
        abort_unless(array_is_list($selection)&&($scope==='PDF_NATIVE_TABLES'
            ?($ext==='pdf'&&count($selection)>0&&max($selection)<=(int)$v['pdf_pages'])
            :!$selection),422);
        $uploadSha=strtoupper((string)hash_file('sha256',$r->file('file')->getRealPath()));
        $official=$ext==='pdf'?(new \App\Services\Pi\Discovery\OfficialSourceRegistry)->publicInternalUseDocument($uploadSha):null;
        abort_unless($official!==null||$r->boolean('local_processing_rights'),422,'SOURCE_POLICY_HOLD');
        abort_if($official!==null&&$official['physical_pages']!==(int)$v['pdf_pages'],422);
        try{
            [$limit,$warning]=$this->capacityPolicy();
            $root=$this->root($r,false,true);$tmp=$root.DIRECTORY_SEPARATOR.'.upload-'.bin2hex(random_bytes(16)).'.'.$ext;
            $size=$r->file('file')->getSize();
            if(!is_int($size)||$size<0)throw new RuntimeException('PI_ARCHIVE_CAPACITY_SIZE_HOLD');
            $result=$s->withArchiveCapacity($root,$limit,$warning,$size,function(callable $reserve)use($r,$root,$tmp,$v,$s,$scope,$selection,$uploadSha):array{
                try{
            $r->file('file')->move($root,basename($tmp));
            if(DIRECTORY_SEPARATOR!=='\\'&&!chmod($tmp,0600))throw new RuntimeException('PI_ARCHIVE_FILE_MODE_HOLD');
            if(strtoupper(hash_file('sha256',$tmp))!==$uploadSha)throw new RuntimeException('PI_ARCHIVE_UPLOAD_DRIFT_HOLD');
            return $s->archiveDocument($root,$tmp,$v['document_id'],$uploadSha,isset($v['pdf_pages'])?(int)$v['pdf_pages']:null,$reserve,$scope,$selection);
                }finally{if(is_file($tmp)&&!is_link($tmp))unlink($tmp);}
            });
            return response()->json($result,201)->header('Cache-Control','private, no-store');
        }catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_ARCHIVE_UNAVAILABLE','numeric_admission'=>0,'production_admission'=>'DENIED'],503);}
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
    public function backup(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        abort_unless($r->user()->role==='institution_admin',403);
        try{
            [$limit,$warning]=$this->capacityPolicy(true);$source=$this->root($r);
            // Verify before creating destination namespaces. copyDocument
            // independently rechecks integrity before copying staged bytes.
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
            $s->inspectDocument($source,$id);$destination=$this->root($r,false,true);
            return response()->json($s->withArchiveCapacity($destination,$limit,$warning,0,
                fn(callable $reserve)=>$s->copyDocument($source,$destination,$id,$reserve)))->header('Cache-Control','private, no-store');
        }
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_RESTORE_HOLD'],409);}
    }
    public function original(Request $r,DocumentEvidenceReplay $s,string $id)
    {
        try{$root=$this->root($r);$b=$s->inspectDocument($root,$id);
        if(($b['download_authorized']??true)===false)return response()->json(['code'=>'DOCUMENT_QUARANTINE_DOWNLOAD_HOLD'],409);
        return response()->download($root.DIRECTORY_SEPARATOR.$id.DIRECTORY_SEPARATOR.'source.'.$b['format'],'source.'.$b['format'],
            ['Content-Type'=>'application/octet-stream','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);}
        catch(Throwable $e){report($e);return response()->json(['status'=>'HOLD','code'=>'DOCUMENT_ARCHIVE_INTEGRITY_OR_ACCESS_HOLD'],409);}
    }

    /** Operator visibility reuses the same no-delete quota accounting as writes. */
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
