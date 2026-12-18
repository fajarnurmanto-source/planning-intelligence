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
    public function review(Request $request)
    {
        $user=$request->user();
        abort_unless($user && in_array($user->role,['analyst','institution_admin'],true),403);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503);
        $tenant=(string)$user->tenant_id;
        abort_unless($tenant!=='' && $tenant===(string)config('pi.tenant_id'),403);
        $v=$request->validate([
            'mode'=>'required|in:official,institution',
            'target.year'=>'required_if:mode,institution|integer|between:2000,2100',
            'target.org'=>['required_if:mode,institution','regex:/^\d+(?:\.\d+){5,9}$/D'],
            'target.code'=>['required_if:mode,institution','regex:/^\d+(?:\.\d+){5}$/D'],
            'archives'=>'sometimes|array|max:5',
            'archives.*.stage'=>'required|distinct|in:KUA_PPAS,RKA,APBD,DPA,REALISASI',
            'archives.*.id'=>['required','distinct','regex:/^[A-F0-9]{64}$/D'],
            'scenario'=>'sometimes|array',
            'scenario.archive_id'=>['required_with:scenario','regex:/^[A-F0-9]{64}$/D'],
            'scenario.row'=>'required_with:scenario|integer|between:0,99',
            'scenario.quantity'=>'required_with:scenario|integer|between:0,10000000',
        ]);
        $guard=['schema'=>'PI_M09_FISCAL_REVIEW_V1','formal_closure'=>'NOT_PROMOTED','numeric_admission'=>0,'production_admission'=>'DENIED','legal_applicability'=>'NOT_ASSESSED'];
        $phase='LEDGER';
        try{
            $payload=['mode'=>$v['mode'],'sources'=>[]];
            if($v['mode']==='official'){
                $model=(new RegulatoryChainProjector)->project((string)config('pi.regulatory.ledger_path'),(string)config('pi.regulatory.scope_path'));
                if(($model['tenant_id']??null)!==$tenant || ($model['source_integrity']['scope_links_to_ledger']??false)!==true ||
                   ($model['interpretation']['numeric_comparison']??null)!=='BLOCKED' ||
                   ($model['interpretation']['legal_harmonization']??null)!=='NOT_ASSESSED' ||
                   ($model['interpretation']['production_admission']??null)!=='DENIED')throw new \RuntimeException('LEDGER_CONTRACT_HOLD');
                $files=(new RegulatoryPdfSnapshotRegistry)->verifiedFiles($model);
                $seen=[];
                foreach($model['documents'] as $source){
                    $id=$source['id'];
                    if(!preg_match('/^(PERDA|PERWALI)(\d+)_(\d{4})$/D',$id,$m))continue;
                    $canonical=$m[1].(int)$m[2].'_'.$m[3];
                    if(isset($seen[$canonical]))throw new \RuntimeException('DUPLICATE_LEDGER_ID');
                    $seen[$canonical]=true;
                    if(isset($files[$id]))$payload['sources'][]=['id'=>$canonical,'registry_id'=>$id,'path'=>$files[$id]['path'],'sha256'=>$files[$id]['sha256'],'metadata_warning'=>$source['metadata_warning']??null];
                }
            }else{
                $phase='NATIVE_ARCHIVE';
                $payload['target']=['year'=>(int)$v['target']['year'],'org'=>$v['target']['org'],'code'=>$v['target']['code']];
                $root=(new DocumentEvidenceReplay)->tenantArchiveRoot($tenant,false,false);
                $jobs=new UnifiedPdfJob;
                foreach($v['archives']??[] as $x){
                    if(!$jobs->isIndependentArchive($root,$x['id']))throw new \RuntimeException('ARCHIVE_SELECTION_HOLD');
                    [$dir,$job,$snapshot,$receipt]=$jobs->independentContext($root,$x['id']);
                    $sha=strtoupper((string)($snapshot['source_sha256']??''));
                    $physical=$snapshot['physical_pages']??null;
                    if(!preg_match('/^[A-F0-9]{64}$/D',$sha)||!is_int($physical)||$physical<1||$physical>1800 ||
                        strtoupper((string)($receipt['source_sha256']??''))!==$sha)throw new \RuntimeException('ARCHIVE_PIN_HOLD');
                    $path=$jobs->independentOriginal($root,$x['id']);
                    if(!is_file($path)||is_link($path)||strtoupper(hash_file('sha256',$path))!==$sha)throw new \RuntimeException('ARCHIVE_BYTES_HOLD');
                    $payload['sources'][]=['id'=>$x['id'],'stage'=>$x['stage'],'path'=>$path,'sha256'=>$sha,'physical'=>$physical];
                }
                if(isset($v['scenario']))$payload['scenario']=['archive_id'=>$v['scenario']['archive_id'],'row'=>(int)$v['scenario']['row'],'quantity'=>(int)$v['scenario']['quantity']];
            }
            $phase='LOCAL_FISCAL_ENGINE';
            $p=new Process(['node',resource_path('pi/m09/fiscal-engine.cjs'),'--stdin'],base_path());
            $p->setInput(json_encode($payload,JSON_THROW_ON_ERROR));
            $p->setTimeout(120);
            $p->run();
            if(strlen($p->getOutput())>4*1024*1024)throw new \RuntimeException('ENGINE_OUTPUT_HOLD');
            $out=json_decode($p->getOutput(),true,64,JSON_THROW_ON_ERROR);
            if(!$p->isSuccessful()){
                $code=$out['error']??'ENGINE_HOLD';
                return response()->json($guard+['state'=>'FISCAL_REVIEW_HOLD','phase'=>$phase,'diagnostic'=>is_string($code)&&preg_match('/^[A-Z0-9_]{1,80}$/D',$code)?$code:'ENGINE_HOLD'],409)->header('Cache-Control','private, no-store');
            }
            foreach($guard as $key=>$value)if(($out[$key]??null)!==$value)throw new \RuntimeException('ENGINE_CONTRACT_HOLD');
            return response()->json($out)->header('Cache-Control','private, no-store');
        }catch(\Throwable $e){
            // Do not emit physical paths, document content from exceptions, or other tenant existence.
            return response()->json($guard+['state'=>'FISCAL_REVIEW_HOLD','phase'=>$phase],409)->header('Cache-Control','private, no-store');
        }
    }
}
