<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Pi\Regulatory\{AnnualGuidanceReview,M07NativeArchive,M07ArchiveReview,M07GenealogyReview,M07RepresentativeClosure};
use App\Services\Pi\Taxonomy\AffairFirstNomenclature;
use Illuminate\Http\Request;

final class M07ArchiveReviewController extends Controller
{
    public function review(Request $r)
    {
        abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503);
        $v=$r->validate(['archive_id'=>['required','regex:/^[A-F0-9]{64}$/D'],
            'target_year'=>['required','integer','between:2000,2100'],'family'=>['required','in:RKPD,APBD'],
            'as_of'=>['required','date_format:Y-m-d'],'jurisdiction'=>['required','in:KABUPATEN_KOTA,PROVINSI_DIY,PROVINSI_LAIN'],
            'prior_year'=>['nullable','integer','between:2000,2100']]);
        $phase='GUIDANCE';
        try{
            $year=(int)$v['target_year'];$family=$v['family'];$date=$v['as_of'];
            $nomenclature=new AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
            $annual=\App\Services\Pi\Regulatory\M07Freshness::refresh($nomenclature->reviewAnnualPolicy($year,$family,$date),[$nomenclature,'checkAnnualPolicyOnDemand']);
            $screen=(new AnnualGuidanceReview())->screen($annual,$v['jurisdiction']);
            $prior=null;
            if(isset($v['prior_year'])){
                $p=\App\Services\Pi\Regulatory\M07Freshness::refresh($nomenclature->reviewAnnualPolicy((int)$v['prior_year'],$family,$date),[$nomenclature,'checkAnnualPolicyOnDemand']);
                if(($p['state']??null)==='SOURCE_CANDIDATE_REVIEW_REQUIRED')$prior=$p['source'];
            }
            $phase='NATIVE_ARCHIVE';
            $doc=(new M07NativeArchive())->read((string)$r->user()->tenant_id,$v['archive_id']);
            $phase='ARCHIVE_RULES';
            $out=(new M07ArchiveReview())->review($screen,$doc,$year,$family,$v['jurisdiction'],$prior);
            $out['guidance_diagnostic']=$screen['guidance_diagnostic']??null;
            $out['timeline']=$screen['timeline']??null;
            $phase='GENEALOGY';
            $out['genealogy']=isset($screen['stored_source'])?(new M07GenealogyReview())->review($screen['stored_source'],$date,$date):null;
            $phase='REPRESENTATIVE_CLOSURE_EVIDENCE';
            $out['closure_evidence']=(new M07RepresentativeClosure())->review();
            $out['prior_period_requested']=$v['prior_year']??null;
            $phase='RESPONSE_ENCODING';
            return response()->json($out)->header('Cache-Control','private, no-store');
        }catch(\Throwable $e){
            // Do not disclose paths, other tenant existence, PDF payload or internal exception text.
            return response()->json(['schema'=>'PI_M07_ARCHIVE_REVIEW_V1','state'=>'ARCHIVE_OR_ENGINE_INTEGRITY_HOLD','diagnostic_phase'=>$phase,'diagnostic_code'=>in_array($e->getMessage(),['ARCHIVE_SELECTION_HOLD','INDEPENDENT_ARCHIVE_REQUIRED','ARCHIVE_PIN_HOLD','ARCHIVE_BYTES_HOLD','INDEX_SCOPE_HOLD','INDEX_OPEN_HOLD','INDEX_RECORD_HOLD','INDEX_INCOMPLETE','NATIVE_INDEX_OR_LOCAL_READER_HOLD','TEXT_OUTPUT_HOLD','TEXT_PIN_HOLD','ARCHIVE_TEXT_BINDING_HOLD','STRUCTURAL_SCOPE_HOLD','STRUCTURAL_HEADER_HOLD','STRUCTURAL_PAGE_HOLD','STRUCTURAL_RECEIPT_HOLD','STRUCTURAL_RECORD_HOLD','STRUCTURAL_TEXT_HOLD'],true)?$e->getMessage():'ENGINE_EXCEPTION_HOLD','legal_applicability'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED','closure'=>'NOT_PROMOTED'],409)->header('Cache-Control','private, no-store');
        }
    }
}
