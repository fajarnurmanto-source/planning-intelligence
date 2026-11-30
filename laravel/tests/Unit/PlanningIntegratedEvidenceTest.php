<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Development\FullDocumentInventory;
use App\Services\Pi\Development\PlanningIntegratedEvidence;
use PHPUnit\Framework\TestCase;

final class PlanningIntegratedEvidenceTest extends TestCase
{
    private function catalogue(string $text,int $pages=1):array
    {
        return (new DocumentEvidenceCatalogue)->fromInventory('RENJA-TEST',
            (new FullDocumentInventory)->inventory($text,$pages,true)+['source_sha256'=>str_repeat('A',64)]);
    }

    public function test_explicit_program_role_values_are_source_bound_and_not_admitted():void
    {
        $c=$this->catalogue("BAB II\n2.1 Evaluasi Program\nA. Program Pemberdayaan Sosial\nTarget program tahun 2024 sebesar 90 persen.\nRealisasi program sebesar 92 persen.\nAnggaran sebesar Rp 20.000.000.\n\f");
        $r=(new PlanningIntegratedEvidence)->build($c);
        self::assertSame($c['fragment_count'],$r['native_lines']);
        self::assertSame(['TARGET','REALISASI','ANGGARAN'],array_column($r['narrative_role_candidates'],'role'));
        self::assertSame(['90 persen','92 persen','Rp 20.000.000'],array_column($r['narrative_role_candidates'],'raw_value'));
        self::assertSame(['2024',null,null],array_column($r['narrative_role_candidates'],'year_candidate'));
        $source=array_column($c['records'],null,'evidence_id');
        foreach($r['narrative_role_candidates'] as $v){
            self::assertSame($source[$v['evidence_id']]['locator'],$v['locator']);
            self::assertSame($v['raw_value'],mb_substr($source[$v['evidence_id']]['text'],$v['character_offset'],mb_strlen($v['raw_value'])));
            self::assertNull($v['indicator_evidence_id']);
            self::assertNull($v['numeric_value']);
        }
        self::assertSame(0,$r['numeric_admission']);
        self::assertSame('DENIED',$r['production_admission']);
    }

    public function test_unlabelled_values_and_cross_page_program_context_are_not_bound():void
    {
        $c=$this->catalogue("BAB II\n2.1 Evaluasi Program\nA. Program Pemberdayaan Sosial\nIndikator pelayanan publik tahun ini sebesar 95 persen.\nAnggaran sebesar 90 persen.\n\fRealisasi program pembangunan daerah sebesar 92 persen.\n\f",2);
        $r=(new PlanningIntegratedEvidence)->build($c);
        self::assertSame([],$r['narrative_role_candidates']);
        self::assertGreaterThan(0,$r['narrative_hold_counts']['EXPLICIT_PAIR_HOLD']);
        self::assertGreaterThan(0,$r['narrative_hold_counts']['ROLE_UNIT_HOLD']);
        self::assertGreaterThan(0,$r['narrative_hold_counts']['PROGRAM_CONTEXT_HOLD']);
    }

    public function test_existing_planning_and_fiscal_engines_preserve_original_locators():void
    {
        $c=$this->catalogue("BAB IV\nRencana pembangunan daerah dan pendanaan program tahunan\nOrganisasi: Dinas Sosial\nSub Kegiatan: 1.02.03.2.01.0001\n5.1.02.01.01.00001 Belanja barang  1.000,00\n\n1.02.03.2.01.0001  Pelayanan publik  2.000,00\n\f");
        $r=(new PlanningIntegratedEvidence)->build($c);
        self::assertSame(1,$r['fiscal']['fragment_count']);
        self::assertSame('pdf#page=1/line=5',$r['fiscal']['records'][0]['evidence'][0]['locator']);
        self::assertSame('pdf#page=1/line=7',$r['planning_table_candidates'][0]['anchor']);
        self::assertSame('HEADER_HOLD',$r['planning_table_candidates'][0]['mapping']['header_status']);
        self::assertSame('BLOCKED',$r['planning_table_candidates'][0]['mapping']['numeric_comparison']);
    }

    public function test_self_review_distinguishes_equivalent_formats_and_withholds_conflicting_values():void
    {
        $c=$this->catalogue("BAB II\n2.1 Evaluasi Program\nA. Program Pemberdayaan Sosial\nAnggaran sebesar Rp 20.000.000.\nAnggaran sebesar Rp20.000.000,00.\nRealisasi sebesar 90 persen.\nRealisasi sebesar 91 persen.\n\f");
        $r=(new PlanningIntegratedEvidence)->build($c);
        $v=$r['narrative_role_candidates'];
        self::assertCount(4,$v);
        self::assertSame(['SOURCE_MATCHED_CONTEXT_UNCERTIFIED','SOURCE_MATCHED_CONTEXT_UNCERTIFIED','HOLD_CONFLICT_OR_DISTINCT_INDICATOR','HOLD_CONFLICT_OR_DISTINCT_INDICATOR'],array_column($v,'review_state'));
        self::assertCount(1,$r['self_review']['issues']);
        self::assertFalse($r['self_review']['source_mutation']);
        self::assertSame(0,$r['numeric_admission']);
        self::assertSame(json_encode($r,JSON_THROW_ON_ERROR),json_encode((new PlanningIntegratedEvidence)->build($c),JSON_THROW_ON_ERROR));
    }

    public function test_subactivity_boundary_withholds_program_attribution_until_new_program():void
    {
        $c=$this->catalogue("BAB II\n2.1 Evaluasi Program\nA. Program Pemberdayaan Sosial\nAnggaran sebesar Rp 20.000.000.\n1. Kegiatan Pelayanan Sosial\nRealisasi sebesar Rp 10.000.000.\nB. Program Rehabilitasi Sosial\nAnggaran sebesar Rp 30.000.000.\n\f");
        $r=(new PlanningIntegratedEvidence)->build($c);
        self::assertSame(['Rp 20.000.000','Rp 30.000.000'],array_column($r['narrative_role_candidates'],'raw_value'));
        self::assertSame(['Program Pemberdayaan Sosial','Program Rehabilitasi Sosial'],array_column($r['narrative_role_candidates'],'program_label'));
    }

    public function test_self_review_rejects_altered_candidate_value():void
    {
        $c=$this->catalogue("BAB II\n2.1 Evaluasi Program\nA. Program Pemberdayaan Sosial\nAnggaran sebesar Rp 20.000.000.\n\f");
        $r=(new PlanningIntegratedEvidence)->build($c);
        $v=$r['narrative_role_candidates'];
        self::assertCount(1,$v);
        $v[0]['raw_value']='Rp 99.000.000';
        $this->expectExceptionMessage('PI_SELF_REVIEW_SOURCE_HOLD');
        (new \App\Services\Pi\Development\PlanningEvidenceSelfReview)->review($c,$v);
    }
}
