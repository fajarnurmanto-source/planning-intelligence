<?php

use App\Http\Controllers\Api\AiCloudInferenceController;
use App\Http\Controllers\Api\AiEvidenceContextController;
use App\Http\Controllers\Api\AiLocalInferenceController;
use App\Http\Controllers\Api\AiProviderSettingsController;
use App\Http\Controllers\Api\AiProviderStatusController;
use App\Http\Controllers\Api\AiReviewBriefController;
use App\Http\Controllers\Api\AutomatedAncestryController;
use App\Http\Controllers\Api\EntitlementController;
use App\Http\Controllers\Api\GovernmentDevelopmentCaseController;
use App\Http\Controllers\Api\OfficialSourceMetadataController;
use App\Http\Controllers\Api\NormativePlanningReadinessController;
use App\Http\Controllers\Api\NormativeRootController;
use App\Http\Controllers\Api\PlanningLineageController;
use App\Http\Controllers\Api\PlanningProgramCandidateController;
use App\Http\Controllers\Api\R82NationalPassageReviewController;
use App\Http\Controllers\Api\R83NationalPdfReviewController;
use App\Http\Controllers\Api\R106NativeAnnexController;
use App\Http\Controllers\Api\R106AnnexPdfController;
use App\Http\Controllers\Api\R84EvidenceReviewController;
use App\Http\Controllers\Api\RegulatoryChangeTraceController;
use App\Http\Controllers\Api\RegulatoryDelegationCoverageController;
use App\Http\Controllers\Api\RegulatoryDiscoveryController;
use App\Http\Controllers\Api\RegulatoryEvidenceController;
use App\Http\Controllers\Api\RegulatoryGenealogyController;
use App\Http\Controllers\Api\RegulatoryLegacyProjectionController;
use App\Http\Controllers\Api\RegulatoryLegalTraceController;
use App\Http\Controllers\Api\RegulatoryLifecycleController;
use App\Http\Controllers\Api\RegulatoryReadModelController;
use App\Http\Controllers\Api\R89SemanticRegulatoryController;
use App\Http\Controllers\Api\RegulatorySnapshotController;
use App\Http\Controllers\Auth\SessionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/index.html');
});

Route::prefix('api')->group(function (): void {
    Route::get('/auth/setup-status', [SessionController::class, 'setupStatus'])
        ->name('auth.setup-status');
    Route::post('/auth/login', [SessionController::class, 'store'])
        ->middleware('throttle:5,1')->name('auth.login');

    Route::middleware(['auth', 'pi.tenant'])->group(function (): void {
        Route::get('/document-evidence/pdf-jobs', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'pdfJobs'])->middleware('throttle:12,1,document-pdf-inventory-')->name('pi.document-evidence.pdf-jobs');
        Route::get('/document-evidence/pdf-jobs/{job}/native-text', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'nativeTextIndex'])->where('job','[A-F0-9]{64}')->middleware('throttle:12,1,document-native-text-')->name('pi.document-evidence.native-text');
        Route::get('/document-evidence/pdf-jobs/{job}/structural-observations', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'structuralObservations'])->where('job','[A-F0-9]{64}')->middleware('throttle:6,1,document-structural-stream-')->name('pi.document-evidence.structural-observations');
        Route::get('/document-evidence/pdf-jobs/{job}/segmented-catalogue', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'segmentedCatalogue'])->where('job','[A-F0-9]{64}')->middleware('throttle:6,1,document-segmented-catalogue-')->name('pi.document-evidence.segmented-catalogue');
        Route::get('/document-evidence/pdf-jobs/{job}/persistent-domain', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'persistentDomainCandidates'])->where('job','[A-F0-9]{64}')->middleware('throttle:30,1,document-persistent-domain-')->name('pi.document-evidence.persistent-domain');
        Route::match(['get','post'],'/document-evidence/pdf-jobs/{job}', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'pdfJob'])->where('job','[A-F0-9]{64}')->middleware('throttle:30,1,document-pdf-job-')->name('pi.document-evidence.pdf-job');
        Route::post('/document-evidence/annual-policy/check', function (\Illuminate\Http\Request $r) {
            abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
            abort_unless(config('pi.document_evidence.enabled',false)===true,503);
            $v=$r->validate(['target_year'=>['required','integer','min:2000','max:2100']]);
            $service=new \App\Services\Pi\Taxonomy\AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
            return response()->json($service->checkAnnualPolicyOnDemand((int)$v['target_year']))->header('Cache-Control','private, no-store');
        })->middleware('throttle:3,1,pi-annual-policy-check-')->name('pi.document-evidence.annual-policy-check');
        Route::post('/document-evidence/annual-policy/discover', function (\Illuminate\Http\Request $r) {
            abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
            abort_unless(config('pi.document_evidence.enabled',false)===true,503);
            $v=$r->validate(['target_year'=>['required','integer','min:2000','max:2100'],'family'=>['required','in:RKPD,APBD']]);
            $service=app(\App\Services\Pi\Regulatory\OfficialRegulationDiscovery::class);
            return response()->json((new \App\Services\Pi\Regulatory\AnnualGuidanceReview())->discover((int)$v['target_year'],$v['family'],[$service,'search']))->header('Cache-Control','private, no-store');
        })->middleware('throttle:3,1,pi-annual-discovery-')->name('pi.document-evidence.annual-discovery');
        Route::post('/document-evidence/annual-policy/screen', function (\Illuminate\Http\Request $r) {
            abort_unless(in_array($r->user()->role,['analyst','institution_admin'],true),403);
            abort_unless(config('pi.document_evidence.enabled',false)===true,503);
            $v=$r->validate(['target_year'=>['required','integer','min:2000','max:2100'],'family'=>['required','in:RKPD,APBD'],'as_of'=>['required','date_format:Y-m-d'],'jurisdiction'=>['required','in:KABUPATEN_KOTA,PROVINSI_DIY,PROVINSI_LAIN']]);
            $service=new \App\Services\Pi\Taxonomy\AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
            $review=\App\Services\Pi\Regulatory\M07Freshness::refresh($service->reviewAnnualPolicy((int)$v['target_year'],$v['family'],$v['as_of']),[$service,'checkAnnualPolicyOnDemand']);
            return response()->json((new \App\Services\Pi\Regulatory\AnnualGuidanceReview())->screen($review,$v['jurisdiction']))->header('Cache-Control','private, no-store');
        })->middleware('throttle:12,1,pi-annual-screen-')->name('pi.document-evidence.annual-screen');
        Route::post('/document-evidence/annual-policy/archive-review', [\App\Http\Controllers\Api\M07ArchiveReviewController::class,'review'])->middleware('throttle:4,1,pi-m07-archive-review-')->name('pi.document-evidence.annual-archive-review');
        Route::post('/document-evidence/fiscal-review', [\App\Http\Controllers\Api\M09FiscalReviewController::class,'review'])->middleware('throttle:10,1,pi-m09-fiscal-review-')->name('pi.document-evidence.fiscal-review');
        Route::get('/document-evidence/workspace', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'workspace'])->middleware('throttle:30,1,document-workspace-')->name('pi.document-evidence.workspace');
        Route::get('/document-evidence/resources', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'resources'])->middleware('throttle:12,1,document-resources-')->name('pi.document-evidence.resources');
        Route::get('/document-evidence/capacity', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'capacity'])->middleware('throttle:12,1,document-capacity-')->name('pi.document-evidence.capacity');
        Route::post('/document-evidence/retain-official', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'retainOfficial'])->middleware('throttle:3,1,document-archive-')->name('pi.document-evidence.retain-official');
        Route::post('/document-evidence', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'store'])->middleware('throttle:3,1,document-archive-')->name('pi.document-evidence.store');
        Route::get('/document-evidence/{id}', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'show'])->where('id','[A-F0-9]{64}')->middleware('throttle:12,1,document-read-')->name('pi.document-evidence.show');
        Route::post('/document-evidence/{id}/backup', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'backup'])->where('id','[A-F0-9]{64}')->middleware('throttle:3,1,document-backup-')->name('pi.document-evidence.backup');
        Route::post('/document-evidence/{id}/restore', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'restore'])->where('id','[A-F0-9]{64}')->middleware('throttle:3,1,document-restore-')->name('pi.document-evidence.restore');
        Route::get('/document-evidence/{id}/result', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'consolidated'])->where('id','[A-F0-9]{64}')->middleware('throttle:12,1,document-result-')->name('pi.document-evidence.result');
        Route::get('/document-evidence/{id}/search', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'independentSearch'])->where('id','[A-F0-9]{64}')->middleware('throttle:12,1,document-independent-search-')->name('pi.document-evidence.independent-search');
        Route::get('/document-evidence/{id}/subtotal-review', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'subtotalReview'])->where('id','[A-F0-9]{64}')->middleware('throttle:6,1,document-subtotal-review-')->name('pi.document-evidence.subtotal-review');
        Route::get('/document-evidence/{id}/office-notes', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'officeNotes'])->where('id','[A-F0-9]{64}')->middleware('throttle:6,1,document-office-notes-')->name('pi.document-evidence.office-notes');
        Route::get('/document-evidence/{id}/native-grid', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'nativeGrid'])->where('id','[A-F0-9]{64}')->middleware('throttle:3,1,document-native-grid-')->name('pi.document-evidence.native-grid');
        Route::get('/document-evidence/{id}/original', [\App\Http\Controllers\Api\DocumentEvidenceArchiveController::class,'original'])->where('id','[A-F0-9]{64}')->middleware('throttle:12,1,document-original-')->name('pi.document-evidence.original');
        Route::get('/auth/session', [SessionController::class, 'show'])->name('auth.session');
        Route::get('/ai-r69a/status', AiProviderStatusController::class)
            ->name('pi.ai.provider-status');
        Route::get('/ai-r69a/provider-settings', [AiProviderSettingsController::class, 'index'])
            ->name('pi.ai.provider-settings');
        Route::put('/ai-r69a/provider-settings/{provider}', [AiProviderSettingsController::class, 'save'])
            ->middleware('throttle:5,1,pi-pi.ai.provider-settings.save-')->name('pi.ai.provider-settings.save');
        Route::delete('/ai-r69a/provider-settings/{provider}', [AiProviderSettingsController::class, 'forget'])
            ->middleware('throttle:5,1,pi-pi.ai.provider-settings.forget-')->name('pi.ai.provider-settings.forget');
        Route::get('/ai-r69a/evidence-context', AiEvidenceContextController::class)
            ->name('pi.ai.evidence-context');
        Route::get('/ai-r69a/review-brief', AiReviewBriefController::class)
            ->name('pi.ai.review-brief');
        Route::post('/ai-r69a/local-inference', AiLocalInferenceController::class)
            ->middleware('throttle:3,1,pi-pi.ai.local-inference-')->name('pi.ai.local-inference');
        Route::post('/ai-r69a/cloud-inference', AiCloudInferenceController::class)
            ->middleware('throttle:2,1,pi-pi.ai.cloud-inference-')->name('pi.ai.cloud-inference');
        Route::post('/auth/logout', [SessionController::class, 'destroy'])->name('auth.logout');
        Route::get('/qa-subscription-r69e/entitlements', EntitlementController::class)
            ->name('pi.entitlements');
        Route::get('/qa-superior-r88/planning-crosswalk', \App\Http\Controllers\Api\RegulatoryPlanningCrosswalkController::class)->name('pi.superior.planning-crosswalk');
        Route::get('/qa-superior-hria/primary-preview', [\App\Http\Controllers\Api\HybridPrimaryLegalController::class, 'preview'])
            ->middleware('throttle:4,1,pi-pi.superior.hria-preview-')->name('pi.superior.hria-preview');
        Route::post('/qa-superior-hria/primary-analysis', [\App\Http\Controllers\Api\HybridPrimaryLegalController::class, 'analyze'])
            ->middleware('throttle:2,1,pi-pi.superior.hria-analysis-')->name('pi.superior.hria-analysis');
        Route::get('/qa-superior-r89/semantic-preview', [R89SemanticRegulatoryController::class, 'preview'])
            ->middleware('throttle:10,1,pi-pi.superior.semantic-preview-')->name('pi.superior.semantic-preview');
        Route::post('/qa-superior-r89/semantic-candidates', [R89SemanticRegulatoryController::class, 'analyze'])
            ->middleware('throttle:2,1,pi-pi.superior.semantic-candidates-')->name('pi.superior.semantic-candidates');
        Route::get('/qa-superior-r106/annex-fiscal-review', R106NativeAnnexController::class)
            ->middleware('throttle:3,1,pi-pi.superior.r106-native-annex-review-')->name('pi.superior.r106-native-annex-review');
        Route::get('/qa-superior-r106/annex-pdf', R106AnnexPdfController::class)
            ->middleware('throttle:10,1,pi-pi.superior.r106-annex-source-pdf-')->name('pi.superior.r106-annex-source-pdf');
        Route::get('/qa-superior-r100/official-sources', OfficialSourceMetadataController::class)
            ->middleware('throttle:20,1,pi-pi.superior.official-source-metadata-')->name('pi.superior.official-source-metadata');
        Route::get('/qa-superior-r85/development-case', GovernmentDevelopmentCaseController::class)
            ->name('pi.superior.development-case');
        Route::get('/qa-superior-r86/regulatory-lifecycle', RegulatoryLifecycleController::class)
            ->name('pi.superior.regulatory-lifecycle');
        Route::get('/qa-planning-r70k/program-candidate', PlanningProgramCandidateController::class)
            ->name('pi.planning.program-candidate');
        Route::get('/qa-regulatory-r70l/normative-root', NormativeRootController::class)
            ->name('pi.regulatory.normative-root');
        Route::get('/qa-regulatory-r70r/auto-ancestry', AutomatedAncestryController::class)
            ->middleware('throttle:10,1,pi-pi.regulatory.auto-ancestry-')->name('pi.regulatory.auto-ancestry');
        Route::get('/qa-regulatory-r70o/discover', RegulatoryDiscoveryController::class)
            ->middleware('throttle:10,1,pi-pi.regulatory.discover-')->name('pi.regulatory.discover');
        Route::get('/qa-planning-r71/normative-readiness', NormativePlanningReadinessController::class)
            ->name('pi.planning.normative-readiness');
        Route::get('/qa-planning-r70j/lineage-candidates', PlanningLineageController::class)
            ->name('pi.planning.lineage-candidates');
        Route::get('/qa-regulatory-r70g/laravel-read-model', RegulatoryReadModelController::class)
            ->name('pi.regulatory.read-model');
        Route::get('/qa-regulatory-r70a/trace', RegulatoryLegalTraceController::class)
            ->name('pi.regulatory.legal-trace');
        Route::get('/qa-regulatory-r70b/sources', [RegulatorySnapshotController::class, 'sources'])
            ->name('pi.regulatory.snapshot-catalog');
        Route::get('/qa-regulatory-r70b/pdf', [RegulatorySnapshotController::class, 'pdf'])
            ->middleware('throttle:12,1,pi-pi.regulatory.snapshot-pdf-')->name('pi.regulatory.snapshot-pdf');
        Route::get('/qa-regulatory-r70c/ledger', [RegulatoryLegacyProjectionController::class, 'ledger'])
            ->name('pi.regulatory.legacy-ledger');
        Route::get('/qa-regulatory-r70d/scope', [RegulatoryLegacyProjectionController::class, 'scope'])
            ->name('pi.regulatory.legacy-scope');
        Route::get('/qa-regulatory-r72/change-trace', RegulatoryChangeTraceController::class)
            ->name('pi.regulatory.change-trace');
        Route::get('/qa-regulatory-r83/national-pdf', R83NationalPdfReviewController::class)
            ->middleware('throttle:12,1,pi-pi.regulatory.national-pdf-review-')->name('pi.regulatory.national-pdf-review');
        Route::get('/qa-regulatory-r84/evidence-reviews', [R84EvidenceReviewController::class, 'index'])
            ->name('pi.regulatory.evidence-reviews');
        Route::post('/qa-regulatory-r84/evidence-reviews', [R84EvidenceReviewController::class, 'store'])
            ->middleware('throttle:12,1,pi-pi.regulatory.evidence-reviews.store-')->name('pi.regulatory.evidence-reviews.store');
        Route::get('/qa-regulatory-r82/passage-candidates', R82NationalPassageReviewController::class)
            ->middleware('throttle:8,1,pi-pi.regulatory.national-passage-candidates-')->name('pi.regulatory.national-passage-candidates');
        Route::get('/qa-regulatory-r80/delegation-coverage', RegulatoryDelegationCoverageController::class)
            ->middleware('throttle:20,1,pi-pi.regulatory.delegation-coverage-')->name('pi.regulatory.delegation-coverage');
        Route::get('/qa-regulatory-r74/taxonomy', [RegulatoryGenealogyController::class, 'catalogue'])
            ->middleware('throttle:20,1,pi-pi.regulatory.taxonomy-')->name('pi.regulatory.taxonomy');
        Route::get('/qa-regulatory-r74/genealogy', [RegulatoryGenealogyController::class, 'trace'])
            ->middleware('throttle:20,1,pi-pi.regulatory.genealogy-')->name('pi.regulatory.genealogy');
        Route::get('/qa-regulatory-r70h/evidence/{sourceId}/{excerptSha256}', RegulatoryEvidenceController::class)
            ->where(['sourceId' => '[A-Z0-9_]+', 'excerptSha256' => '[A-Fa-f0-9]{64}'])
            ->name('pi.regulatory.evidence');
    });
});


// PI M10A scoped document map (local evidence snapshot).
\Illuminate\Support\Facades\Route::middleware(['web','auth','pi.tenant'])->group(function () {
    \Illuminate\Support\Facades\Route::get('/pi/m10a/document-map', function () {
        abort_unless(in_array(request()->ip(), ['127.0.0.1','::1'], true), 403);
        $dir=storage_path('app/private/pi-m10a-yog-2026');
        abort_unless(is_file($dir.'/acceptance.json'), 404);
        $data=json_decode(file_get_contents($dir.'/acceptance.json'),true,512,JSON_THROW_ON_ERROR);
        abort_unless(($data['tenant']??null)===config('pi.tenant_id'),403);
        require_once app_path('Services/Pi/Development/M10VersionReview.php');
        $data=m10validate($data);
        $h=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
        $body='<h1>Peta dokumen Kota Yogyakarta 2026</h1><p>Snapshot bukti lokal. Keselarasan indikator belum dinilai.</p><a href="/development-case-r85.html">Kembali ke kasus pembangunan</a>';
        foreach($data['edges'] as $e){
            $body.='<section data-edge><h2>'.$h($e['from'].' → '.$e['to']).'</h2><p>'.$h($e['status']).'</p><ul>';
            foreach($e['legal_bases'] as $r) $body.='<li>'.$h($r['locator'].' — '.$r['status']).'</li>';
            $body.='</ul>';
            foreach($e['version_flags'] as $f) $body.='<p data-version-flag>'.$h($f['code']).' - <a data-source href="/pi/m10a/source/'.$h($e['to']).'#page='.(int)$f['page'].'">Halaman '.(int)$f['page'].'</a> - '.$h($f['text']).'</p>';

            foreach($e['references'] as $r) $body.='<p><a data-source href="/pi/m10a/source/'.$h($e['to']).'#page='.(int)$r['page'].'">Halaman '.(int)$r['page'].'</a> — '.$h($r['text']).'</p>';
            $body.='</section>';
        }
        return response('<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Peta dokumen</title><style>body{font:16px system-ui;max-width:960px;margin:32px auto;padding:16px}section{border-top:1px solid #aaa;padding:16px 0}a{color:#1459a0}</style>'.$body.'</html>')->header('Cache-Control','no-store');
    });
    \Illuminate\Support\Facades\Route::get('/pi/m10a/source/{type}', function (string $type) {
        abort_unless(in_array(request()->ip(), ['127.0.0.1','::1'], true),403);
        $dir=storage_path('app/private/pi-m10a-yog-2026');
        $data=json_decode(file_get_contents($dir.'/acceptance.json'),true,512,JSON_THROW_ON_ERROR);
        abort_unless(($data['tenant']??null)===config('pi.tenant_id'),403);
        abort_unless(in_array($type,['RPJPD','RPJMD','RKPD','RENSTRA','RENJA'],true),404);
        $p=$dir.'/'.$type.'.pdf';
        abort_unless(is_file($p),404);
        return response()->file($p,['Content-Type'=>'application/pdf','Cache-Control'=>'no-store']);
    });
});

require __DIR__ . '/pi-m10-preview.php';

require __DIR__ . '/pi-m10-analysis.php';

require __DIR__ . '/pi-m10-extended.php';

require __DIR__ . '/pi-m10-product.php';

require __DIR__."/pi-legacy-native.php";

require __DIR__ . '/pi-m10-operational.php';

require __DIR__.'/pi-m11-analysis.php';

require __DIR__.'/pi-m12-integration.php';

require __DIR__ . '/pi-m15-product.php';
