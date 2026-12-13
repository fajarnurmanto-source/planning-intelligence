<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use Illuminate\Http\Request;
use RuntimeException;

/** Read a selected, existing verified document; never parse or duplicate its bytes. */
final class UnifiedWorkspaceEvidence
{
    /** The same six views can consume a committed, indexed job before final
     * archive publication. A bounded page of candidates is not a final case. */
    public function readPersistent(Request $request,string $workspace):array
    {
        $independent=$request->has('archive');
        $v=$request->validate(['archive'=>[$independent?'required':'prohibited','regex:/\A[A-F0-9]{64}\z/D'],
            'job'=>[$independent?'prohibited':'required','regex:/\A[A-F0-9]{64}\z/D'],
            'bundle'=>['prohibited'],'offset'=>['sometimes','integer','min:0','max:10000000'],
            'limit'=>['sometimes','integer','min:1','max:100'],
            'snapshot_sha256'=>['sometimes','regex:/\A[A-F0-9]{64}\z/D'],
            'planning_code'=>['sometimes','string','regex:/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D'],
            'planning_year'=>['sometimes','integer','min:1900','max:2200'],
            'planning_role'=>['sometimes','in:TARGET,PAGU'],
            'planning_indicator'=>['sometimes','string','min:1','max:120'],
            'planning_locator'=>['sometimes','string','regex:~\Apdf#page=[1-9]\d{0,4}/block=[1-9]\d{0,5}/row=[1-9]\d{0,4}\z~D']]);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503);
        abort_unless(in_array($request->user()->role,['analyst','institution_admin'],true),403);
        if(!$independent&&!UnifiedPdfPersistentCatalogue::enabled())throw new RuntimeException('PI_PERSISTENT_CATALOGUE_DISABLED');
        $root=(new DocumentEvidenceReplay)->tenantArchiveRoot((string)$request->user()->tenant_id);
        $service=new UnifiedPdfJob;$archiveRoot=$root;
        if($independent)[$root,$job,$snapshot]=$service->independentContext($root,$v['archive']);
        else{$job=$v['job'];$snapshot=$service->structuralSnapshot($root,$job);}
        $index=new UnifiedPdfPersistentCatalogue;
        $coverage=$index->workspaceCoverage($root,$job,$snapshot);
        if($coverage===null||isset($v['snapshot_sha256'])&&$v['snapshot_sha256']!==$coverage['snapshot_sha256'])
            throw new RuntimeException('PI_PERSISTENT_WORKSPACE_PREFIX_NOT_READY_OR_CHANGED');
        $domains=match($workspace){
            'planning'=>['targets_and_pagu'=>'planning','nomenclature'=>'nomenclature'],
            'fiscal'=>['accounts_and_amendments'=>'fiscal'],
            'regulatory'=>['nomenclature'=>'nomenclature'],
            'control'=>['planned_targets'=>'planning','budget_candidates'=>'fiscal','reported_performance'=>'performance'],
            'evaluation'=>['reported_performance'=>'performance','planned_targets'=>'planning'],
            'superior'=>['targets_and_pagu'=>'planning','accounts_and_amendments'=>'fiscal',
                'reported_performance'=>'performance','nomenclature'=>'nomenclature'],
            default=>throw new RuntimeException('PI_UNIFIED_WORKSPACE_UNKNOWN'),
        };
        $filter=[];
        foreach(['code','year','role','indicator','locator'] as $key)if(isset($v['planning_'.$key]))
            $filter[$key]=$key==='year'?(int)$v['planning_'.$key]:$v['planning_'.$key];
        abort_if($filter&&!in_array('planning',$domains,true),422);
        $data=[];$pagination=[];$rowReview=null;$offset=(int)($v['offset']??0);$limit=(int)($v['limit']??50);
        foreach($domains as $key=>$domain){
            $r=$index->domainCandidates($root,$job,$snapshot,$domain,$offset,$limit,$domain==='planning'?$filter:[]);
            if($r===null||$r['snapshot_sha256']!==$coverage['snapshot_sha256'])
                throw new RuntimeException('PI_PERSISTENT_WORKSPACE_PREFIX_NOT_READY_OR_CHANGED');
            $data[$key]=$r['records'];
            if($domain==='planning'&&isset($r['source_row_review']))$rowReview=$r['source_row_review'];
            $pagination[$key]=array_intersect_key($r,array_flip(['match_count','offset','returned_count','next_offset']));
        }
        if(in_array($workspace,['control','evaluation'],true))$data['comparison_state']='NO_VERIFIED_PLAN_REALIZATION_BINDING';
        if($workspace==='superior')$data['comparison_state']='NO_VERIFIED_CROSS_DOMAIN_BINDING';
        if($independent)$service->independentReceipt($archiveRoot,$v['archive']);
        return ($independent?['archive_id'=>$v['archive']]:[])+['schema'=>'PI_PERSISTENT_WORKSPACE_EVIDENCE_V1','workspace'=>$workspace,
            'job_id'=>$job,'source_sha256'=>$snapshot['source_sha256'],'document_id'=>$snapshot['document_id'],
            'physical_pages'=>$snapshot['physical_pages'],'completed_pages'=>$snapshot['completed_pages'],
            'complete_document_scope'=>$snapshot['complete_document_scope'],
            'state'=>$independent?'INDEPENDENT_SEGMENTED_EVIDENCE_CANDIDATES':'INDEXED_PREFIX_CANDIDATES_NOT_FINAL_ARCHIVE','interpretation_version'=>2,
            'identity_state'=>in_array($workspace,['regulatory','superior'],true)?'DEFERRED_TO_ARCHIVED_IDENTITY_REVIEW':'NOT_REQUESTED',
            'data'=>$data,'pagination'=>$pagination,'planning_filter'=>$filter,'source_row_review'=>$rowReview,'semantic_verification'=>'NOT_PERFORMED',
            'numeric_admission'=>0,'production_admission'=>'DENIED']+$coverage+array_intersect_key($snapshot,array_flip(['selected_pages','target_pages','observed_pages','complete_selected_scope']));
    }

    public function read(Request $request,string $workspace):array
    {
        if($request->has('job')||$request->has('archive'))return $this->readPersistent($request,$workspace);
        $v=$request->validate(['bundle'=>['required','string','regex:/\A[A-F0-9]{64}\z/D']]);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503);
        abort_unless(in_array($request->user()->role,['viewer','analyst','reviewer','institution_admin'],true),403);
        $reader=new DocumentEvidenceReplay;
        $root=$reader->tenantArchiveRoot((string)$request->user()->tenant_id);
        $b=$reader->inspectDocument($root,$v['bundle']);
        if(($b['extraction_scope']??null)!=='PDF_UNIFIED')throw new RuntimeException('PI_UNIFIED_WORKSPACE_SCOPE');
        // The archived interpretation remains immutable; consumers use the current
        // domain interpretation of the same verified observations.
        $d=(new UnifiedPdfEvidence)->domain($b['catalogue'],2);
        $identity=static fn()=>(new \App\Services\Pi\Discovery\PublicationIdentityHints)->fromCatalogue($b['catalogue'],$b['source_sha256']);
        $data=match($workspace){
            'planning'=>['targets_and_pagu'=>$d['planning'],'nomenclature'=>$d['nomenclature']],
            'fiscal'=>['accounts_and_amendments'=>$d['fiscal']],
            'regulatory'=>['identity'=>$identity(),'nomenclature'=>$d['nomenclature']],
            'control'=>['planned_targets'=>$d['planning'],'budget_candidates'=>$d['fiscal'],'reported_performance'=>$d['performance'],
                'comparison_state'=>'NO_VERIFIED_PLAN_REALIZATION_BINDING'],
            'evaluation'=>['reported_performance'=>$d['performance'],'planned_targets'=>$d['planning'],
                'comparison_state'=>'NO_VERIFIED_PLAN_REALIZATION_BINDING'],
            'superior'=>['identity'=>$identity(),'targets_and_pagu'=>$d['planning'],'accounts_and_amendments'=>$d['fiscal'],
                'reported_performance'=>$d['performance'],'nomenclature'=>$d['nomenclature'],
                'comparison_state'=>'NO_VERIFIED_CROSS_DOMAIN_BINDING'],
            default=>throw new RuntimeException('PI_UNIFIED_WORKSPACE_UNKNOWN'),
        };
        return ['schema'=>'PI_UNIFIED_WORKSPACE_EVIDENCE_V1','workspace'=>$workspace,
            'bundle_id'=>$b['bundle_id'],'source_sha256'=>$b['source_sha256'],'document_id'=>$b['document_id'],
            'physical_pages'=>$b['physical_pages'],'selected_pages'=>$b['unified_pdf']['coverage']['selected_pages'],
            'complete_document_scope'=>$b['unified_pdf']['coverage']['complete_document_scope'],
            'table_holds'=>$b['unified_pdf']['coverage']['table_holds']??[],
            'structural_coverage'=>$b['unified_pdf']['coverage']['structural_coverage']??'NOT_INDEPENDENTLY_VERIFIED',
            'archived_domain_version'=>$b['unified_pdf']['domain_version'],'interpretation_version'=>2,
            'state'=>'DOCUMENT_EVIDENCE_CANDIDATES','data'=>$data,
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
