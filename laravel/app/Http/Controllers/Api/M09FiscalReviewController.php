<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PlanningIntelligence\{RegulatoryChainProjector, RegulatoryPdfSnapshotRegistry};
use App\Services\Pi\Development\{DocumentEvidenceReplay, UnifiedPdfJob};
use Illuminate\Http\Request;
use Symfony\Component\Process\Process;

/** Existing tenant ledger and independent archive are the only source authorities. */
final class M09FiscalReviewController extends Controller
{
    private function nativeReceiptSource(string $root,string $id):array
    {
        if(!preg_match('/^[A-F0-9]{64}$/D',$id))throw new \RuntimeException('ARCHIVE_SELECTION_HOLD');
        $b=(new DocumentEvidenceReplay)->inspectDocument($root,$id);
        $sha=strtoupper((string)($b['source_sha256']??''));$physical=$b['physical_pages']??null;
        $path=$root.DIRECTORY_SEPARATOR.$id.DIRECTORY_SEPARATOR.'source.pdf';
        if(($b['schema']??null)!=='PI_DOCUMENT_ARCHIVE_RECEIPT_V1'||($b['state']??null)!=='INTEGRITY_VERIFIED'||($b['format']??null)!=='pdf'||($b['extraction_scope']??'NATIVE_DEFAULT')!=='NATIVE_DEFAULT'||($b['bundle_id']??null)!==$id||!preg_match('/^[A-F0-9]{64}$/D',$sha)||!is_int($physical)||$physical<1||$physical>1800||!is_file($path)||is_link($path)||filesize($path)>128*1024*1024||strtoupper(hash_file('sha256',$path))!==$sha)throw new \RuntimeException('NATIVE_ARCHIVE_PIN_HOLD');
        return ['id'=>$id,'path'=>$path,'sha256'=>$sha,'physical'=>$physical];
    }
    public static function coverageBatch(array $inventory,int $offset):array
    {
        if(($inventory['truncated']??true)!==false)throw new \RuntimeException('INVENTORY_TRUNCATED_HOLD');
        $ids=[];$seen=[];$skipped=0;
        foreach($inventory['archives']??[] as $a){
            $id=$a['archive_id']??'';
            if(!is_string($id)||!preg_match('/^[A-F0-9]{64}$/D',$id)||isset($seen[$id]))throw new \RuntimeException('DUPLICATE_INVENTORY_HOLD');
            $seen[$id]=true;
            $name=strtoupper(str_replace('_',' ',(string)($a['document_id']??'')));
            if(($a['state']??null)!=='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'||!preg_match('/\b(?:DPA|DPPA)\b|DOKUMEN PELAKSANAAN (?:PERUBAHAN )?ANGGARAN/',$name)){$skipped++;continue;}
            $ids[]=$id;
        }
        sort($ids,SORT_STRING);
        $batch=array_slice($ids,$offset,3);
        return ['archives'=>array_map(static fn($id)=>['id'=>$id,'stage'=>'DPA'],$batch),'offset'=>$offset,'next_offset'=>$offset+count($batch)<count($ids)?$offset+count($batch):null,'candidate_count'=>count($ids),'skipped'=>$skipped,'inventory_fingerprint'=>hash('sha256',implode('|',$ids)),'history_complete'=>false,'state'=>'METADATA_HINT_BATCH_ONLY'];
    }
    public static function discoverCandidates(array $inventory,int $year):array
    {
        $rows=[];$seen=[];$skipped=0;
        if(($inventory['truncated']??true)!==false)throw new \RuntimeException('INVENTORY_TRUNCATED_HOLD');
        foreach($inventory['archives']??[] as $a){
            $id=$a['archive_id']??'';
            if(($a['state']??null)!=='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'||!preg_match('/^[A-F0-9]{64}$/D',$id)){$skipped++;continue;}
            if(isset($seen[$id]))throw new \RuntimeException('DUPLICATE_INVENTORY_HOLD');
            $seen[$id]=true;
            $name=strtoupper(str_replace('_',' ',(string)($a['document_id']??'')));
            preg_match_all('/(?<!\d)20\d{2}(?!\d)/',$name,$years);
            $ys=array_values(array_unique($years[0]));
            $stages=[];
            foreach(['KUA_PPAS'=>'/\bKUA[ -]*PPAS\b/','RKA'=>'/\bRKA\b/','APBD'=>'/\bAPBD\b/','DPA'=>'/\b(?:DPA|DPPA)\b/','REALISASI'=>'/\b(?:REALISASI|LRA)\b/'] as $stage=>$pattern)if(preg_match($pattern,$name))$stages[]=$stage;
            if($ys!==[(string)$year]||count($stages)!==1){$skipped++;continue;}
            $rows[]=['id'=>$id,'stage'=>$stages[0]];
        }
        $counts=array_count_values(array_column($rows,'stage'));
        $ambiguous=array_keys(array_filter($counts,static fn($n,$s)=>$s!=='DPA'&&$n>1,ARRAY_FILTER_USE_BOTH));
        $rows=array_values(array_filter($rows,static fn($r)=>!in_array($r['stage'],$ambiguous,true)));
        if(count($rows)>12)throw new \RuntimeException('DISCOVERY_CAPACITY_HOLD');
        return ['archives'=>$rows,'skipped'=>$skipped,'ambiguous'=>$ambiguous,'history_complete'=>false,'state'=>'METADATA_CANDIDATES_ONLY'];
    }

    /** Match a native original by exact digest, not document name. Inventory
     * metadata only narrows candidates; each receipt is verified by the native
     * service, and the normal review loop subsequently rechecks original bytes.
     * A match is never an exhaustive history or legal admission. */
    public static function discoverPinnedSource(array $inventory,array $pin,callable $receipt):array
    {
        $sha=$pin['sha256']??null;$pages=$pin['physical_pages']??null;
        if(!is_string($sha)||!preg_match('/^[A-F0-9]{64}$/D',$sha)||!is_int($pages)||$pages<1||$pages>1800)
            throw new \RuntimeException('SOURCE_PIN_INPUT_HOLD');
        $out=['archives'=>[],'skipped'=>0,'ambiguous'=>[],'history_complete'=>false,
            'state'=>'PINNED_SOURCE_NOT_FOUND','examined'=>0,'unverifiable'=>0,'matching_bundles'=>0];
        if(($inventory['truncated']??true)!==false){$out['state']='PINNED_SOURCE_INVENTORY_TRUNCATED_HOLD';return $out;}
        $candidates=[];$seen=[];
        foreach($inventory['archives']??[] as $a){
            $id=$a['archive_id']??null;
            if(!is_string($id)||!preg_match('/^[A-F0-9]{64}$/D',$id)||isset($seen[$id]))throw new \RuntimeException('DUPLICATE_OR_INVALID_INVENTORY_HOLD');
            $seen[$id]=true;
            if(($a['state']??null)!=='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'){$out['unverifiable']++;continue;}
            if(($a['physical_pages']??null)!==$pages){$out['skipped']++;continue;}
            $candidates[]=$id;
        }
        // Bound the cost of opening and verifying native archives.
        if(count($candidates)>12){$out['state']='PINNED_SOURCE_CAPACITY_HOLD';return $out;}
        sort($candidates,SORT_STRING);$matches=[];
        foreach($candidates as $id){
            $out['examined']++;
            try{
                $r=$receipt($id);
                if(($r['schema']??null)!=='PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1'||($r['bundle_id']??null)!==$id||
                    ($r['physical_pages']??null)!==$pages||($r['numeric_admission']??null)!==0||($r['production_admission']??null)!=='DENIED'||
                    !is_string($r['source_sha256']??null)||!preg_match('/^[A-F0-9]{64}$/D',$r['source_sha256'])){$out['unverifiable']++;continue;}
                if(hash_equals($sha,$r['source_sha256']))$matches[]=$id;
            }catch(\Throwable $e){$out['unverifiable']++;}
        }
        $out['matching_bundles']=count($matches);
        if($matches){
            // Identical source bytes can have more than one independent
            // extraction bundle; select one deterministic representative.
            $out['archives']=[['id'=>$matches[0],'stage'=>'DPA']];
            $out['state']='PINNED_SOURCE_RECEIPT_MATCH';
        }elseif($out['unverifiable']>0)$out['state']='PINNED_SOURCE_CENSUS_INCOMPLETE_HOLD';
        return $out;
    }

    /** A specific previously acquired regulatory original, not a claim of legal applicability.
     * No caller-supplied path, URL, hash or proof is accepted. Read only. */
    private function normativeSource(UnifiedPdfJob $jobs,string $root):?array
    {
        $pin=['sha256'=>'17C74A5724943A39763EB2FF4735FEB61A1AB16D9B0B9C70039E452ABD13F7BB','physical_pages'=>184];
        try {
            $match=self::discoverPinnedSource($jobs->independentInventory($root),$pin,
                static fn(string $id):array=>$jobs->independentReceipt($root,$id));
            if($match['state']!=='PINNED_SOURCE_RECEIPT_MATCH')return null;
            $id=$match['archives'][0]['id'];
            [$dir,$job,$snapshot,$receipt]=$jobs->independentContext($root,$id);
            $path=$jobs->independentOriginal($root,$id);
            if(($snapshot['physical_pages']??null)!==$pin['physical_pages']||
               strtoupper((string)($snapshot['source_sha256']??''))!==$pin['sha256']||strtoupper((string)($receipt['source_sha256']??''))!==$pin['sha256']||
               !is_file($path)||is_link($path)||filesize($path)>128*1024*1024||
               strtoupper(hash_file('sha256',$path))!==$pin['sha256'])return null;
            return ['id'=>$id,'path'=>$path,'sha256'=>$pin['sha256'],'physical'=>$pin['physical_pages']];
        }catch(\Throwable $e){return null;}
    }

    /** Server-only reviewer trust material. No key or proof supplied by HTTP is accepted. */
    private function authorityBundle(string $tenant,array $target,string $asOf,UnifiedPdfJob $jobs,string $root):?array
    {
        $dir=storage_path('app/private/pi-m09-authority/'.hash('sha256',$tenant));
        $name=hash('sha256',implode('|',[$tenant,$target['year'],$target['org'],$target['code'],$asOf]));
        $key=$dir.'/authority-public.pem';
        $receipt=$dir.'/'.$name.'.json';
        if(!file_exists($receipt)&&!is_link($receipt)&&!is_link($dir))return null;
        if(!is_file($key)||!is_file($receipt)||is_link($dir)||is_link($key)||is_link($receipt))return ['invalid_receipt'=>true];
        if(filesize($key)>4096||filesize($receipt)>64000)return ['invalid_receipt'=>true];
        try {
            $envelope=json_decode(file_get_contents($receipt),true,16,JSON_THROW_ON_ERROR);
            if(!is_array($envelope)||!is_string($envelope['payload']??null)||strlen($envelope['payload'])>48000||!is_string($envelope['signature']??null))return ['invalid_receipt'=>true];
            $raw=base64_decode($envelope['payload'],true);
            if($raw===false)return ['invalid_receipt'=>true];
            $claim=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            $refs=$claim['evidence']??[];
            if(!is_array($refs)||count($refs)!==4)return ['invalid_receipt'=>true];
            $verified=[];
            foreach($refs as $ref){
                $id=$ref['id']??null;
                if(!is_string($id)||!preg_match('/^[A-F0-9]{64}$/D',$id)||!$jobs->isIndependentArchive($root,$id))continue;
                [$dirUnused,$job,$snapshot,$ack]=$jobs->independentContext($root,$id);
                $sha=strtoupper((string)($snapshot['source_sha256']??''));
                $physical=$snapshot['physical_pages']??null;
                $path=$jobs->independentOriginal($root,$id);
                if(!preg_match('/^[A-F0-9]{64}$/D',$sha)||!is_int($physical)||$physical<1||$physical>1800||strtoupper((string)($ack['source_sha256']??''))!==$sha||!is_file($path)||is_link($path)||filesize($path)>128*1024*1024||strtoupper(hash_file('sha256',$path))!==$sha)continue;
                $verified[]=['id'=>$id,'sha256'=>$sha,'physical'=>$physical];
            }
            return ['public_key'=>file_get_contents($key),'envelope'=>$envelope,'verified_refs'=>$verified];
        } catch(\Throwable $e){return ['invalid_receipt'=>true];}
    }

    public function review(Request $request)
    {
        $user=$request->user();
        abort_unless($user && in_array($user->role,['analyst','institution_admin'],true),403);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503);
        $tenant=(string)$user->tenant_id;
        abort_unless($tenant!=='' && $tenant===(string)config('pi.tenant_id'),403);
        $v=$request->validate([
            'mode'=>'required|in:official,institution,representative',
            'as_of'=>'sometimes|required|date_format:Y-m-d',
            'version_strategy'=>'sometimes|in:ledger',
            'target.year'=>'required_if:mode,institution|integer|between:2000,2100',
            'target.org'=>['required_if:mode,institution','regex:/^\d+(?:\.\d+){5,9}$/D'],
            'target.code'=>['required_if:mode,institution','regex:/^\d+(?:\.\d+){5}$/D'],
            'discovery'=>'sometimes|in:auto,pinned_source,coverage',
            'coverage_offset'=>'sometimes|integer|min:0|max:100000',
            'coverage_fingerprint'=>'sometimes|regex:/^[a-f0-9]{64}$/D',
            'source_pin'=>'required_if:discovery,pinned_source|prohibited_unless:discovery,pinned_source|array:sha256,physical_pages',
            'source_pin.sha256'=>['required_if:discovery,pinned_source','regex:/^[A-F0-9]{64}$/D'],
            'source_pin.physical_pages'=>'required_if:discovery,pinned_source|integer|between:1,1800',
            'archives'=>'sometimes|array|max:12',
            'archives.*.stage'=>'required|in:KUA_PPAS,RKA,APBD,DPA,REALISASI',
            'archives.*.id'=>['required','distinct','regex:/^[A-F0-9]{64}$/D'],
            'scenario'=>'sometimes|array',
            'scenario.archive_id'=>['required_with:scenario','regex:/^[A-F0-9]{64}$/D'],
            'scenario.row'=>'required_with:scenario|integer|between:0,99',
            'scenario.quantity'=>'required_with:scenario|numeric|between:0,10000000',
        ]);
        $guard=['schema'=>'PI_M09_FISCAL_REVIEW_V1','formal_closure'=>'NOT_PROMOTED','numeric_admission'=>0,'production_admission'=>'DENIED','legal_applicability'=>'NOT_ASSESSED'];
        $phase='LEDGER';
        try{
            // PHP Windows execution accounting can include the local subprocess wait.
            // Keep the HTTP request wall-clock budget above the bounded Node process.
            if(isset($v['as_of'])&&$v['mode']==='institution'&&(int)ini_get('max_execution_time')!==0){
                if(function_exists('set_time_limit'))set_time_limit(540);
            }
            $payload=['mode'=>$v['mode'],'sources'=>[]];
            if(isset($v['as_of']))$payload['as_of']=$v['as_of'];
            if($v['mode']==='official' || isset($v['as_of'])){
                $model=(new RegulatoryChainProjector)->project((string)config('pi.regulatory.ledger_path'),(string)config('pi.regulatory.scope_path'));
                if(($model['tenant_id']??null)!==$tenant || ($model['source_integrity']['scope_links_to_ledger']??false)!==true ||
                   ($model['interpretation']['numeric_comparison']??null)!=='BLOCKED' ||
                   ($model['interpretation']['legal_harmonization']??null)!=='NOT_ASSESSED' ||
                   ($model['interpretation']['production_admission']??null)!=='DENIED')throw new \RuntimeException('LEDGER_CONTRACT_HOLD');
                $files=(new RegulatoryPdfSnapshotRegistry)->verifiedFiles($model);
                $seen=[];$payload['ledger_catalog']=[];
                foreach($model['documents'] as $source){
                    $id=$source['id'];
                    if(!preg_match('/^(PERDA|PERWALI)(\d+)_(\d{4})$/D',$id,$m))continue;
                    $canonical=$m[1].(int)$m[2].'_'.$m[3];
                    if(isset($seen[$canonical]))throw new \RuntimeException('DUPLICATE_LEDGER_ID');
                    $seen[$canonical]=true;
                    if($m[1]==='PERWALI')$payload['ledger_catalog'][]=$canonical;
                    if(isset($files[$id]))$payload['sources'][]=['id'=>$canonical,'registry_id'=>$id,'path'=>$files[$id]['path'],'sha256'=>$files[$id]['sha256'],'metadata_warning'=>$source['metadata_warning']??null];
                }
            }
            if($v['mode']==='representative'){
                $phase='REPRESENTATIVE_DISCOVERY';
                $root=(new DocumentEvidenceReplay)->tenantArchiveRoot($tenant,false,false);
                $jobs=new UnifiedPdfJob;
                $inventory=$jobs->independentInventory($root);
                if(($inventory['truncated']??true)!==false)throw new \RuntimeException('INVENTORY_TRUNCATED_HOLD');
                $ids=[];$seen=[];
                foreach($inventory['archives']??[] as $a){
                    $id=$a['archive_id']??'';
                    if(!preg_match('/^[A-F0-9]{64}$/D',$id)||isset($seen[$id]))throw new \RuntimeException('DUPLICATE_INVENTORY_HOLD');
                    $seen[$id]=true;
                    if(($a['state']??null)==='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED')$ids[]=$id;
                }
                $requested=$v['archives']??[];
                if(($v['discovery']??null)==='coverage'){
                    if($requested||isset($v['as_of'])||isset($v['scenario']))throw new \RuntimeException('MIXED_DISCOVERY_HOLD');
                    $offset=(int)($v['coverage_offset']??0);
                    $coverage=self::coverageBatch($inventory,$offset);
                    if($offset>0&&($v['coverage_fingerprint']??null)!==$coverage['inventory_fingerprint'])throw new \RuntimeException('INVENTORY_CHANGED_HOLD');
                    $requested=$coverage['archives'];
                    if(!$requested)return response()->json($guard+['state'=>'REPRESENTATIVE_DISCOVERY_ONLY','documents'=>[],'coverage'=>$coverage,'history_complete'=>false])->header('Cache-Control','private, no-store');
                }
                if(!$requested||count($requested)>3)throw new \RuntimeException('DISCOVERY_CAPACITY_HOLD');
                foreach($requested as $a){
                    $id=$a['id'];
                    if($a['stage']!=='DPA')throw new \RuntimeException('ARCHIVE_SELECTION_HOLD');
                    if(!$jobs->isIndependentArchive($root,$id)){if(($v['discovery']??null)==='coverage')throw new \RuntimeException('ARCHIVE_SELECTION_HOLD');$payload['sources'][]=$this->nativeReceiptSource($root,$id);continue;}
                    if(!in_array($id,$ids,true))throw new \RuntimeException('ARCHIVE_SELECTION_HOLD');
                    [$dir,$job,$snapshot,$receipt]=$jobs->independentContext($root,$id);
                    $sha=strtoupper((string)($snapshot['source_sha256']??''));$physical=$snapshot['physical_pages']??null;
                    $path=$jobs->independentOriginal($root,$id);
                    if(!preg_match('/^[A-F0-9]{64}$/D',$sha)||!is_int($physical)||$physical<1||$physical>1800||strtoupper((string)($receipt['source_sha256']??''))!==$sha||!is_file($path)||is_link($path)||filesize($path)>128*1024*1024||strtoupper(hash_file('sha256',$path))!==$sha)throw new \RuntimeException('ARCHIVE_PIN_HOLD');
                    $payload['sources'][]=['id'=>$id,'path'=>$path,'sha256'=>$sha,'physical'=>$physical];
                }
                if(function_exists('set_time_limit')&&(int)ini_get('max_execution_time')!==0)set_time_limit(420);
            }
            if($v['mode']==='institution'){
                $payload['official_sources']=$payload['sources'];
                $payload['sources']=[];
                $phase='NATIVE_ARCHIVE';
                $payload['target']=['year'=>(int)$v['target']['year'],'org'=>$v['target']['org'],'code'=>$v['target']['code']];
                $root=(new DocumentEvidenceReplay)->tenantArchiveRoot($tenant,false,false);
                $jobs=new UnifiedPdfJob;
                $archives=$v['archives']??[];
                if(($v['discovery']??null)==='pinned_source'){
                    $phase='NATIVE_PIN_DISCOVERY';
                    if($archives||!isset($v['as_of']))throw new \RuntimeException('MIXED_OR_UNDATED_PIN_DISCOVERY_HOLD');
                    $pin=['sha256'=>$v['source_pin']['sha256'],'physical_pages'=>(int)$v['source_pin']['physical_pages']];
                    $discovery=self::discoverPinnedSource($jobs->independentInventory($root),$pin,
                        static fn(string $id):array=>$jobs->independentReceipt($root,$id));
                    $archives=$discovery['archives'];
                    $phase='NATIVE_ARCHIVE';
                }
                if(($v['discovery']??null)==='auto'){
                    $phase='NATIVE_DISCOVERY';
                    if($archives)throw new \RuntimeException('MIXED_DISCOVERY_HOLD');
                    $discovery=self::discoverCandidates($jobs->independentInventory($root),$payload['target']['year']);
                    $archives=$discovery['archives'];
                    $phase='NATIVE_ARCHIVE';
                }
                foreach($archives as $x){
                    if(!$jobs->isIndependentArchive($root,$x['id'])){if(isset($pin)||isset($v['discovery']))throw new \RuntimeException('ARCHIVE_SELECTION_HOLD');$payload['sources'][]=$this->nativeReceiptSource($root,$x['id'])+['stage'=>$x['stage']];continue;}
                    [$dir,$job,$snapshot,$receipt]=$jobs->independentContext($root,$x['id']);
                    $sha=strtoupper((string)($snapshot['source_sha256']??''));
                    $physical=$snapshot['physical_pages']??null;
                    if(!preg_match('/^[A-F0-9]{64}$/D',$sha)||!is_int($physical)||$physical<1||$physical>1800 ||
                        strtoupper((string)($receipt['source_sha256']??''))!==$sha)throw new \RuntimeException('ARCHIVE_PIN_HOLD');
                    $path=$jobs->independentOriginal($root,$x['id']);
                    if(!is_file($path)||is_link($path)||strtoupper(hash_file('sha256',$path))!==$sha)throw new \RuntimeException('ARCHIVE_BYTES_HOLD');
                    if(isset($pin)&&(!hash_equals($pin['sha256'],$sha)||$physical!==$pin['physical_pages']))throw new \RuntimeException('PINNED_SOURCE_REOPEN_CONFLICT');
                    $payload['sources'][]=['id'=>$x['id'],'stage'=>$x['stage'],'path'=>$path,'sha256'=>$sha,'physical'=>$physical];
                }
                $payload['tenant']=$tenant;
                if(($v['version_strategy']??null)==='ledger'||$payload['target']['year']!==2026){$payload['version_strategy']='ledger';if(isset($v['as_of']))$payload['regulatory_context']=(new \App\Services\Pi\Regulatory\M09RegulatoryBridge)->review($v['as_of'],gmdate('Y-m-d'));}
                if(isset($v['as_of'])){$payload['authority']=$this->authorityBundle($tenant,$payload['target'],$v['as_of'],$jobs,$root);$payload['normative_source']=$this->normativeSource($jobs,$root);}
                if(isset($v['scenario']))$payload['scenario']=['archive_id'=>$v['scenario']['archive_id'],'row'=>(int)$v['scenario']['row'],'quantity'=>(float)$v['scenario']['quantity']];
            }
            $phase='LOCAL_FISCAL_ENGINE';
            $p=new Process(['node',resource_path('pi/m09/fiscal-engine.cjs'),'--stdin'],base_path());
            $p->setInput(json_encode($payload,JSON_THROW_ON_ERROR));
            $p->setTimeout($v['mode']==='representative'?360:(isset($v['as_of']) && $v['mode']==='institution' ? 480 : 120));
            $p->run();
            if(strlen($p->getOutput())>4*1024*1024)throw new \RuntimeException('ENGINE_OUTPUT_HOLD');
            if(!$p->isSuccessful()&&trim($p->getOutput())==='')throw new \RuntimeException('ENGINE_PROCESS_NO_OUTPUT_HOLD');
            try{$out=json_decode($p->getOutput(),true,64,JSON_THROW_ON_ERROR);}
            catch(\JsonException $e){throw new \RuntimeException('ENGINE_JSON_HOLD');}
            if(!is_array($out))throw new \RuntimeException('ENGINE_JSON_HOLD');
            if(!$p->isSuccessful()){
                $code=$out['error']??'ENGINE_HOLD';
                return response()->json($guard+['state'=>'FISCAL_REVIEW_HOLD','phase'=>$phase,'diagnostic'=>is_string($code)&&preg_match('/^[A-Z0-9_]{1,80}$/D',$code)?$code:'ENGINE_HOLD'],409)->header('Cache-Control','private, no-store');
            }
            foreach($guard as $key=>$value)if(($out[$key]??null)!==$value)throw new \RuntimeException('ENGINE_CONTRACT_HOLD');
            if(isset($discovery))$out['native_discovery']=$discovery;
            if(isset($coverage))$out['coverage']=$coverage;
            return response()->json($out)->header('Cache-Control','private, no-store');
        }catch(\Throwable $e){
            // Do not emit physical paths, document content from exceptions, or other tenant existence.
            $known=['LEDGER_CONTRACT_HOLD','DUPLICATE_LEDGER_ID','SOURCE_PIN_INPUT_HOLD','DUPLICATE_OR_INVALID_INVENTORY_HOLD','MIXED_OR_UNDATED_PIN_DISCOVERY_HOLD','PINNED_SOURCE_REOPEN_CONFLICT','MIXED_DISCOVERY_HOLD','INVENTORY_CHANGED_HOLD','INVENTORY_TRUNCATED_HOLD','DUPLICATE_INVENTORY_HOLD','DISCOVERY_CAPACITY_HOLD','ARCHIVE_SELECTION_HOLD','ARCHIVE_PIN_HOLD','ARCHIVE_BYTES_HOLD','ENGINE_OUTPUT_HOLD','ENGINE_PROCESS_NO_OUTPUT_HOLD','ENGINE_JSON_HOLD','ENGINE_CONTRACT_HOLD'];
            $code=$e instanceof \Symfony\Component\Process\Exception\ProcessTimedOutException?'ENGINE_TIMEOUT_HOLD':(in_array($e->getMessage(),$known,true)?$e->getMessage():'PHASE_EXCEPTION_HOLD');
            return response()->json($guard+['state'=>'FISCAL_REVIEW_HOLD','phase'=>$phase,'diagnostic'=>$code],409)->header('Cache-Control','private, no-store');
        }
    }
}
