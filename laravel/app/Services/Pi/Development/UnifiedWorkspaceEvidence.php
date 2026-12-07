<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use Illuminate\Http\Request;
use RuntimeException;

/** Read a selected, existing verified document; never parse or duplicate its bytes. */
final class UnifiedWorkspaceEvidence
{
    public function read(Request $request,string $workspace):array
    {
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
