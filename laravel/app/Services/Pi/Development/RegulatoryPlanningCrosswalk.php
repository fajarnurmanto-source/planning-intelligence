<?php

namespace App\Services\Pi\Development;

use App\Services\Pi\Taxonomy\AffairFirstNomenclature;
use RuntimeException;

/** Read-only composition of accepted engines; never writes a graph or review decision. */
final class RegulatoryPlanningCrosswalk
{
    public function __construct(
        private readonly DevelopmentCaseGraph $graph,
        private readonly RegulatoryBackboneLifecycle $backbone,
        private readonly HybridSemanticReasoner $semantic,
    ) {}

    public function read(array $filters): array
    {
        $year = $filters['year'] ?? 2026;
        $asOf = $filters['as_of'] ?? '2026-11-21';
        $code = $filters['code'] ?? '2.11.11.2.01.0004';
        $targetYear = $filters['target_year'] ?? min(2100, $year + 1);
        $targetCode = $filters['target_code'] ?? $code;
        $action = $filters['draft_action'] ?? 'CONTINUE';
        if (!in_array($action, ['CONTINUE','ADD','CHANGE','MERGE','REPLACE','STOP'], true)) {
            throw new RuntimeException('INVALID_DRAFT_ACTION');
        }
        $graph = $this->graph->read(['year' => $year]);
        $lifecycle = $this->backbone->read(['year' => $year, 'as_of' => $asOf, 'target_year' => $targetYear]);
        $classifier = new AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
        $classification = $classifier->classify($code, $year);
        // The source graph binds only this observed subactivity. A prefix is not an authority decision.
        $bound = $code === '2.11.11.2.01.0004' && $year === 2026 && $asOf >= '2026-11-19';
        $case = $graph['case'];
        $edges = $case['edges'] ?? [];
        $visible = $bound ? array_values(array_filter($edges,
            static fn (array $edge): bool => $edge['provenance']['as_of_date'] <= $asOf)) : [];
        $relations = array_map(static fn (array $edge): array => $edge + [
            'legal_applicability' => 'NOT_ASSESSED',
            'relation_uncertainty' => $edge['provenance']['uncertainty'],
            'temporal_status' => 'OBSERVED_BY_AS_OF_NOT_PROOF_OF_LEGAL_VALIDITY',
        ], $visible);
        $ready = $case !== null && count($visible) > 0;
        $nomenclature = $classifier->catalogue()['nomenclature'];
        $hierarchy = $ready && $asOf >= '2026-11-19' ? array_values(array_filter($nomenclature, static fn (array $row): bool => $row['year'] === $year && ($code === $row['code'] || str_starts_with($code, $row['code'].'.')))) : [];

        $definitionRaw = file_get_contents(resource_path('pi/operational-definitions-r88.json'));
        $registry = json_decode($definitionRaw, true, 64, JSON_THROW_ON_ERROR);
        if (($registry['schema'] ?? null) !== 'PI_R88_OPERATIONAL_DEFINITIONS_V1'
            || ! is_array($registry['definitions'] ?? null)) {
            throw new RuntimeException('Operational definition registry invalid.');
        }
        $definitions = [];
        foreach ($registry['definitions'] as $definition) {
            if (($definition['relation'] ?? null) !== 'RELATED_CANDIDATE_NOT_IDENTICAL'
                || ($definition['status'] ?? null) !== 'CANDIDATE_REVIEW_REQUIRED'
                || ! is_array($definition['supporting_edge_ids'] ?? null)) {
                throw new RuntimeException('Operational definition cannot promote equivalence.');
            }
            if (! $ready || $asOf < $registry['observed_at'] || $definition['code'] !== $code || $definition['planning_year'] !== $year) {
                continue;
            }
            $proof = array_values(array_filter($visible, static fn (array $edge): bool => in_array($edge['id'], $definition['supporting_edge_ids'], true)));
            if (count($proof) !== count($definition['supporting_edge_ids'])) {
                continue;
            }
            $definitions[] = $definition + ['provenance' => array_column($proof, 'provenance')];
        }
        $continuity = $classifier->comparePeriods($code, $year, $targetCode, $targetYear, $asOf);
        // The existing local seed has a single documented observation cutoff.
        // Do not expose its candidates in a historical reconstruction earlier
        // than that cutoff. This is not the legal effective date of any code.
        if ($asOf < '2026-11-19') {
            $classification['status'] = 'ABSTAIN_EVIDENCE_NOT_OBSERVED';
            $classification['match'] = null;
            $classification['match_type'] = 'NONE';
            $classification['same_year_candidates'] = [];
            $classification['other_year_observations'] = [];
            $classification['sectoral_discovery_candidates'] = [];
            $continuity['status'] = 'ABSTAIN_EVIDENCE_NOT_OBSERVED';
            $continuity['reason'] = 'The local registry evidence was not yet observed at the requested cutoff.';
            $continuity['source'] = null;
            $continuity['target'] = null;
            $continuity['signals'] = [];
        }

        $model = [
            'schema' => 'PI_R88_REGULATORY_PLANNING_CROSSWALK_V1',
            'tenant_id' => 'ID-DIY-YOG',
            'filters' => ['year' => $year, 'as_of' => $asOf, 'code' => $code, 'target_year' => $targetYear, 'target_code' => $targetCode, 'draft_action' => $action],
            'result_count' => $ready ? 1 : 0,
            'source_registry_sha256' => $graph['source_registry_sha256'],
            'backbone_registry_sha256' => $lifecycle['source_registry_sha256'],
            'classification' => $classification,
            'binding' => ['status' => $bound ? 'OBSERVED_LOCAL_CODE_REVIEW_REQUIRED' : 'ABSTAIN_UNBOUND_CODE',
                'reason' => 'Only the existing R85 .0004 documentary observation is bound; lexical similarity and parent prefixes cannot create a case relation.'],
            'hierarchy' => $hierarchy,
            'definitions_registry_sha256' => strtoupper(hash('sha256', $definitionRaw)),
            'operational_definitions' => $definitions,
            'continuity' => $continuity,
            'annual_guidance' => $lifecycle['annual_guidance'],
            'nodes' => $ready ? array_values(array_filter($case['nodes'], static fn (array $node): bool => in_array($node['id'], array_column($visible, 'from'), true)
                || in_array($node['id'], array_column($visible, 'to'), true))) : [],
            'relations' => $relations,
            'lifecycle' => $lifecycle['case']['lifecycle'] ?? null,
            'temporal_rules' => $lifecycle['case']['temporal_rules'] ?? [],
            'specialized_views' => $lifecycle['case']['specialized_views'] ?? [],
            'gaps' => [
                ['id' => 'AUTHORITY', 'status' => 'MISSING_EVIDENCE', 'detail' => 'Provision-level municipal competence and amendments require legal review; a planning document cannot confer authority.'],
                ['id' => 'INDICATOR', 'status' => 'MISSING_EVIDENCE', 'detail' => 'Indicator formula, unit and comparable target versions are not verified.'],
                ['id' => 'DPA_REALISATION_AUDIT', 'status' => 'ABSTAIN', 'detail' => 'No verified DPA, realisation or BPK finding is admitted for this case. APIP oversight is separate from external BPK audit.'],
            ],
            'interpretation' => $graph['interpretation'],
            'reviewer_url' => '/regulatory-trace-r70a.html#r84-review-workspace',
        ];

        // Embed semantic reasoning in the same canonical read model (and JSON export).
        // With no opted-in adapter, the answer is an explicit, zero-spend ABSTAIN.
        $model['draft_review'] = $this->draftReview($model, $action);
        $model['semantic_reasoning'] = $this->semantic->read($model);

        return $model;
    }

    /** Scoped deterministic preflight, not an official draft or legal verdict. */
    private function draftReview(array $model, string $action): array
    {
        $f = $model['filters'];
        $continuity = $model['continuity'];
        $planning = $continuity['planning_document_evidence'];
        $annual = $model['annual_guidance'];
        $forward = $f['target_year'] > $f['year'];
        $observed = $forward && $planning['status'] === 'PLANNED_CONTINUATION_OBSERVED_REVIEW_REQUIRED';
        $checks = [
            ['id'=>'PERIOD','status'=>$forward?'REVIEW_REQUIRED':'HOLD_INVALID_FORWARD_PERIOD',
                'detail'=>$forward?'Periode tujuan mengikuti periode referensi.':'Periode tujuan harus setelah periode referensi.'],
        ];
        foreach ($annual['groups'] as $group) {
            $available = $group['status'] === 'EVIDENCE_AVAILABLE_REVIEW_REQUIRED';
            $checks[] = ['id'=>'GUIDANCE_'.$group['artifact'],
                'status'=>$available?'REVIEW_REQUIRED':'HOLD_GUIDANCE_EVIDENCE',
                'evidence_status'=>$group['status'],
                'detail'=>'Pedoman '.$group['artifact'].' tahun tujuan: '.($available?'ketentuan terpilih tersedia untuk review; pemenuhan belum dinilai.':'bukti keberlakuan atau substansi belum mencukupi.'),
                'requirement_count'=>count($group['requirements'])];
        }
        $checks[] = ['id'=>'MANDATORY','status'=>'HOLD_MANDATORY_ASSESSMENT',
            'detail'=>'Kewenangan, kewajiban layanan dan seluruh ketentuan yang berlaku belum terverifikasi untuk usulan ini.'];
        $checks[] = ['id'=>'CONTINUITY','status'=>$observed?'REVIEW_REQUIRED':'HOLD_CONTINUITY_EVIDENCE',
            'evidence_status'=>$continuity['status'],
            'detail'=>$observed?'Kelanjutan indikatif teramati pada dokumen Renstra; Renja/RKPD dan definisi operasional pembanding masih harus diperiksa.':'Belum ada bukti rencana lintas periode yang cukup untuk menetapkan kesinambungan.'];
        $checks[] = ['id'=>'COHERENCE','status'=>'HOLD_COHERENCE_ASSESSMENT',
            'detail'=>'Koherensi substantif, vertikal, horizontal, indikator dan kewenangan belum dapat diputuskan dari kode atau judul saja.'];
        $warnings = [];
        $cross = $continuity['cross_document_evidence'];
        foreach ($cross['comparisons'] as $pair) {
            $difference = $pair['status'] === 'TARGET_LITERAL_DIFFERENCE_REVIEW_REQUIRED';
            $checks[] = ['id'=>'CROSS_DOCUMENT_'.$pair['side'],'status'=>'REVIEW_REQUIRED',
                'evidence_status'=>$pair['status'],
                'detail'=>'Perbandingan dokumen tahun '.$pair['year'].' untuk kode '.$pair['code'].': tahap, versi dan definisi operasional harus diverifikasi sebelum menyimpulkan kesesuaian.'];
            if ($difference) {
                $warnings[] = ['id'=>'CROSS_DOCUMENT_TARGET_LITERAL_DIFFERENCE',
                    'detail'=>'Target Renstra dan Renja yang teramati berbeda pada tahun '.$pair['year'].' ('.$pair['side'].'). Periksa tahap dokumen, alasan penyesuaian dan versi resmi; bukan putusan pelanggaran.',
                    'evidence_scope'=>['side'=>$pair['side'],'year'=>$pair['year'],'code'=>$pair['code'],
                        'observation_ids'=>array_column($pair['observations'],'id')]];
            }
        }
        if ($observed) {
            $warnings[] = ['id'=>'DOCUMENT_PERIOD_SCOPE_REVIEW','detail'=>'Periksa catatan cakupan periode dokumen Renstra; observasi hanya berlaku untuk kolom yang diperiksa.'];
            if ($action === 'STOP') {
                $warnings[] = ['id'=>'STOP_EXISTING_PLANNED_CONTINUATION','detail'=>'Penghentian berbeda dari arah kelanjutan indikatif yang teramati; diperlukan alasan, evaluasi, dan pemeriksaan kewajiban.'];
            }
        }
        $targetEvidence = $continuity['target_plan_evidence'];
        if ($action === 'ADD' && $targetEvidence['status'] === 'TARGET_PLAN_OBSERVED_REVIEW_REQUIRED') {
            $warnings[] = [
                'id'=>'POTENTIAL_DUPLICATE_PLANNED_ENTRY',
                'detail'=>'Kode tujuan sudah teramati pada dokumen rencana periode tujuan. Periksa OPD, lingkup substansi, versi dan tahap dokumen; bukan putusan duplikasi.',
                'evidence_scope'=>[
                    'code'=>$targetEvidence['target_code'],
                    'year'=>$targetEvidence['target_year'],
                    'observation_ids'=>array_column($targetEvidence['observations'],'id'),
                ],
            ];
        }
        if (in_array($action,['CHANGE','REPLACE','MERGE'],true)) {
            $warnings[] = ['id'=>'CHANGE_SCOPE_AND_LINEAGE_REVIEW','detail'=>'Periksa perubahan substansi, relasi versi, kewenangan, serta alasan perubahan. Penggabungan memerlukan bukti setiap objek yang digabung.'];
        }
        $checks[] = ['id'=>'CONTRADICTION','status'=>$warnings?'REVIEW_REQUIRED':'HOLD_CONTRADICTION_ASSESSMENT',
            'detail'=>$warnings?'Ada sinyal yang perlu diperiksa; bukan pelanggaran yang telah ditetapkan.':'Belum ada pembuktian menyeluruh; ketiadaan sinyal bukan bukti tidak ada kontradiksi.'];
        $checks[] = ['id'=>'FISCAL','status'=>'HOLD_NUMERIC_FISCAL',
            'detail'=>'Kelayakan biaya, pendanaan dan perbandingan angka masih tertahan.'];
        return [
            'schema'=>'PI_R88_DRAFT_CHANGE_PREFLIGHT_V1','action'=>$action,
            'status'=>$forward?'PRELIMINARY_REVIEW_ONLY':'HOLD_INVALID_FORWARD_PERIOD',
            'context'=>$f,'checks'=>$checks,'warnings'=>$warnings,
            'guidance_revalidation_token'=>$annual['revalidation_token'],
            'guidance_dependency_fingerprint'=>$annual['dependency_fingerprint'],
            'guidance_artifact_fingerprints'=>array_column($annual['groups'],'dependency_fingerprint','artifact'),
            'persisted'=>false,'official_adoption'=>false,'ready_for_adoption'=>false,
            'legal_harmonization'=>'NOT_ASSESSED','numeric_comparison'=>'BLOCKED','production_admission'=>'DENIED',
        ];
    }

}
