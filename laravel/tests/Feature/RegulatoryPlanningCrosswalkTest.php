<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class RegulatoryPlanningCrosswalkTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const URL = '/api/qa-superior-r88/planning-crosswalk';

    public function test_crosswalk_preserves_evidence_and_blocks_unsupported_equivalence(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['tenant_id' => 'OTHER']))->getJson(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['tenant_id' => 'ID-DIY-YOG']));
        $r = $this->getJson(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('schema', 'PI_R88_REGULATORY_PLANNING_CROSSWALK_V1')
            ->assertJsonPath('classification.status', 'EXACT_LOCAL_OBSERVATION')
            ->assertJsonPath('continuity.status', 'ABSTAIN_MISSING_COMPARISON_VERSION')
            ->assertJsonPath('interpretation.numeric_comparison', 'BLOCKED')
            ->assertJsonPath('interpretation.review_decision', 'NO_ACTIVE_DECISION')
            ->assertJsonPath('semantic_reasoning.schema', 'PI_HYBRID_SEMANTIC_BOUNDARY_V1')
            ->assertJsonPath('semantic_reasoning.status', 'ABSTAIN_PROVIDER_NOT_CONFIGURED')
            ->assertJsonPath('semantic_reasoning.provider_execution', 'NOT_RUN')
            ->assertJsonPath('semantic_reasoning.gates.equivalence_asserted', false)
            ->assertJsonPath('semantic_reasoning.gates.relation_promotion', 'NOT_PERFORMED')
            ->assertJsonCount(0, 'semantic_reasoning.candidates');
        $this->assertNotEmpty($r->json('relations'));
        foreach ($r->json('relations') as $edge) {
            $this->assertNotEmpty($edge['provenance']['locator']);
            $this->assertSame('NOT_ASSESSED', $edge['legal_applicability']);
        }
        $this->assertCount(10, $r->json('lifecycle.stages'));
        $this->assertCount(5, $r->json('specialized_views'));
        $this->getJson(self::URL.'?year=2027')->assertOk()
            ->assertJsonPath('result_count', 0)->assertJsonCount(0, 'relations')
            ->assertJsonPath('semantic_reasoning.status', 'ABSTAIN_NO_VERSIONED_CASE');
        $this->getJson(self::URL.'?as_of=2020-01-01')->assertOk()
            ->assertJsonPath('result_count', 0)->assertJsonCount(0, 'relations')->assertJsonCount(0, 'operational_definitions')->assertJsonCount(0, 'hierarchy');
        $this->getJson(self::URL.'?code=2.11.99')->assertOk()
            ->assertJsonPath('binding.status', 'ABSTAIN_UNBOUND_CODE');
        $this->getJson(self::URL.'?as_of=invalid')->assertUnprocessable();
    }

    public function test_target_period_and_historical_cutoff_keep_independent_guidance_and_continuity_safe(): void
    {
        $this->actingAs(User::factory()->create(['tenant_id' => 'ID-DIY-YOG']));
        $response = $this->getJson(self::URL.'?year=2026&target_year=2027&as_of=2026-12-06')->assertOk()
            ->assertJsonPath('filters.target_year', 2027)
            ->assertJsonPath('continuity.comparison_year', 2027)
            ->assertJsonPath('continuity.status', 'ABSTAIN_MISSING_COMPARISON_VERSION')
            ->assertJsonPath('continuity.continuity_asserted', false)
            ->assertJsonPath('continuity.planning_document_evidence.status', 'PLANNED_CONTINUATION_OBSERVED_REVIEW_REQUIRED')
            ->assertJsonPath('continuity.planning_document_evidence.observations.0.periods.1.target_literal', '45')
            ->assertJsonPath('continuity.planning_document_evidence.numeric_comparison', 'BLOCKED')
            ->assertJsonPath('continuity.cross_document_evidence.comparisons.0.status','TARGET_LITERAL_DIFFERENCE_REVIEW_REQUIRED')
            ->assertJsonPath('continuity.cross_document_evidence.comparisons.0.observations.0.selected_period.target_literal','45')
            ->assertJsonPath('continuity.cross_document_evidence.comparisons.0.observations.1.selected_period.target_literal','27')
            ->assertJsonPath('continuity.cross_document_evidence.contradiction_asserted',false)
            ->assertJsonPath('annual_guidance.target_year', 2027)
            ->assertJsonPath('annual_guidance.groups.0.status', 'EVIDENCE_AVAILABLE_REVIEW_REQUIRED')
            ->assertJsonPath('interpretation.numeric_comparison', 'BLOCKED');
        $this->assertNotEmpty($response->json('relations'));
        $this->getJson(self::URL.'?target_year=2028&target_code=2.11.11.2.01.0008')->assertOk()
            ->assertJsonPath('continuity.comparison_year', 2028)
            ->assertJsonPath('continuity.comparison_code', '2.11.11.2.01.0008')
            ->assertJsonPath('annual_guidance.target_year', 2028)
            ->assertJsonPath('annual_guidance.groups.0.status', 'PENDING_TARGET_YEAR_GUIDANCE')
            ->assertJsonPath('result_count', 1);
        $this->getJson(self::URL.'?as_of=2020-01-01&target_year=2027')->assertOk()
            ->assertJsonPath('classification.status', 'ABSTAIN_EVIDENCE_NOT_OBSERVED')
            ->assertJsonCount(0, 'classification.same_year_candidates')
            ->assertJsonCount(0, 'classification.other_year_observations')
            ->assertJsonPath('continuity.status', 'ABSTAIN_EVIDENCE_NOT_OBSERVED')
            ->assertJsonPath('continuity.source', null)
            ->assertJsonPath('continuity.target', null)
            ->assertJsonCount(0, 'continuity.planning_document_evidence.observations')
            ->assertJsonCount(0, 'continuity.cross_document_evidence.comparisons')
            ->assertJsonPath('binding.status', 'ABSTAIN_UNBOUND_CODE')
            ->assertJsonCount(0, 'relations');
        $this->getJson(self::URL.'?year=2027&target_year=2028')->assertOk()
            ->assertJsonPath('binding.status', 'ABSTAIN_UNBOUND_CODE')
            ->assertJsonPath('result_count', 0);
        $this->getJson(self::URL.'?target_year=2200')->assertUnprocessable();
        $this->getJson(self::URL.'?target_code=bad')->assertUnprocessable();
    }

    public function test_draft_change_preflight_does_not_promote_observed_plans_or_guidance(): void
    {
        $this->actingAs(User::factory()->create(['tenant_id' => 'ID-DIY-YOG']));
        $base=self::URL.'?year=2026&target_year=2027&as_of=2026-12-06';
        $r=$this->getJson($base.'&draft_action=STOP')->assertOk()
            ->assertJsonPath('draft_review.schema','PI_R88_DRAFT_CHANGE_PREFLIGHT_V1')
            ->assertJsonPath('draft_review.action','STOP')
            ->assertJsonPath('draft_review.ready_for_adoption',false)
            ->assertJsonPath('draft_review.persisted',false)
            ->assertJsonPath('draft_review.numeric_comparison','BLOCKED');
        $this->assertContains('STOP_EXISTING_PLANNED_CONTINUATION',array_column($r->json('draft_review.warnings'),'id'));
        $this->assertContains('CROSS_DOCUMENT_TARGET_LITERAL_DIFFERENCE',array_column($r->json('draft_review.warnings'),'id'));
        $warning=collect($r->json('draft_review.warnings'))->firstWhere('id','CROSS_DOCUMENT_TARGET_LITERAL_DIFFERENCE');
        $this->assertSame('REFERENCE',$warning['evidence_scope']['side']);
        $this->assertSame(2026,$warning['evidence_scope']['year']);
        $this->assertSame($r->json('annual_guidance.revalidation_token'),$r->json('draft_review.guidance_revalidation_token'));
        $r=$this->getJson($base.'&draft_action=ADD')->assertOk();
        $this->assertContains('POTENTIAL_DUPLICATE_PLANNED_ENTRY',array_column($r->json('draft_review.warnings'),'id'));
        $r=$this->getJson($base.'&draft_action=CHANGE&target_code=2.11.11.2.01.0008')->assertOk();
        $this->assertContains('CHANGE_SCOPE_AND_LINEAGE_REVIEW',array_column($r->json('draft_review.warnings'),'id'));
        $this->assertNotContains('POTENTIAL_DUPLICATE_PLANNED_ENTRY',array_column($r->json('draft_review.warnings'),'id'));
        $this->getJson(self::URL.'?year=2026&target_year=2026&draft_action=CONTINUE')->assertOk()
            ->assertJsonPath('draft_review.status','HOLD_INVALID_FORWARD_PERIOD');
        $r=$this->getJson(self::URL.'?year=2026&target_year=2027&as_of=2026-11-21&draft_action=STOP')->assertOk();
        $this->assertNotContains('STOP_EXISTING_PLANNED_CONTINUATION',array_column($r->json('draft_review.warnings'),'id'));
        $this->assertNotContains('CROSS_DOCUMENT_TARGET_LITERAL_DIFFERENCE',array_column($r->json('draft_review.warnings'),'id'));
        $this->getJson($base.'&draft_action=APPROVE')->assertUnprocessable();
    }

    public function test_addition_checks_target_object_even_without_same_reference_code(): void
    {
        $this->actingAs(User::factory()->create(['tenant_id' => 'ID-DIY-YOG']));
        $base=self::URL.'?year=2026&target_year=2027&draft_action=ADD&code=2.11.11.2.01.0008';
        $r=$this->getJson($base.'&target_code=2.11.11.2.01.0004&as_of=2026-12-06')->assertOk()
            ->assertJsonPath('continuity.planning_document_evidence.status','ABSTAIN_NO_SCOPED_PLANNING_OBSERVATION')
            ->assertJsonPath('continuity.target_plan_evidence.status','TARGET_PLAN_OBSERVED_REVIEW_REQUIRED')
            ->assertJsonPath('continuity.target_plan_evidence.duplicate_asserted',false)
            ->assertJsonPath('continuity.target_plan_evidence.observations.0.periods.0.year',2027)
            ->assertJsonCount(1,'continuity.target_plan_evidence.observations.0.periods')
            ->assertJsonPath('draft_review.ready_for_adoption',false);
        $warning=collect($r->json('draft_review.warnings'))->firstWhere('id','POTENTIAL_DUPLICATE_PLANNED_ENTRY');
        $this->assertNotNull($warning);
        $this->assertSame('2.11.11.2.01.0004',$warning['evidence_scope']['code']);
        $this->assertSame(2027,$warning['evidence_scope']['year']);
        $this->assertSame(['YOG-DLH-RENSTRA-OBS-0004-20261206'],$warning['evidence_scope']['observation_ids']);
        foreach ([
            $base.'&target_code=2.11.11.2.01.0004&as_of=2026-11-21',
            $base.'&target_code=2.11.11.2.01.9999&as_of=2026-12-06',
        ] as $url) {
            $r=$this->getJson($url)->assertOk()
                ->assertJsonPath('continuity.target_plan_evidence.status','ABSTAIN_NO_SCOPED_TARGET_OBSERVATION')
                ->assertJsonCount(0,'continuity.target_plan_evidence.observations');
            $this->assertNotContains('POTENTIAL_DUPLICATE_PLANNED_ENTRY',array_column($r->json('draft_review.warnings'),'id'));
        }
    }

    public function test_missing_case_provenance_fails_closed_without_partial_output(): void
    {
        $this->actingAs(User::factory()->create(['tenant_id' => 'ID-DIY-YOG']));
        config()->set('pi.development_case.registry_path', storage_path('missing-r88-source.json'));
        $this->getJson(self::URL)->assertStatus(503)->assertJsonPath('status', 'ABSTAIN')
            ->assertJsonMissingPath('relations');
    }
}
