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

    private function recoveryFixture(string $header,array $positions):array
    {
        $h=['line'=>1,'text'=>$header,'sha256'=>strtoupper(hash('sha256',$header)),'truncated'=>false];
        $row=['line'=>2,'header_signals'=>[$h]];
        $tokens=[];
        foreach($positions as [$start,$end])$tokens[]=['line'=>2,'raw'=>'10','start'=>$start,'end'=>$end,'column'=>null,'state'=>'COLUMN_HOLD','numeric_value'=>null];
        $primary=['header_status'=>'HEADER_HOLD','tokens'=>$tokens,'columns'=>[],'token_counts'=>['COLUMN_HOLD'=>count($tokens)]];
        return [$row,$primary];
    }

    public function test_recovery_tries_centered_alignment_after_right_edge_fails():void
    {
        [$row,$primary]=$this->recoveryFixture(str_pad('Indikator',20).str_pad('Realisasi',20).'Anggaran',[[22,24],[42,44]]);
        $r=(new \App\Services\Pi\Development\PlanningColumnRecovery)->recover($row,$primary);
        self::assertSame('RECOVERED_CANDIDATE',$r['attempt']['state']);
        self::assertSame('CENTERED_HEADER_ALIGNMENT',$r['attempt']['alignment_method']);
        self::assertSame(['RIGHT_EDGE_ALIGNMENT','CENTERED_HEADER_ALIGNMENT'],$r['attempt']['methods_tried']);
        self::assertSame(['REALISASI','ANGGARAN'],array_map(fn($t)=>$t['column']['role'],$r['mapping']['tokens']));
        self::assertSame([null,null],array_column($r['mapping']['tokens'],'numeric_value'));
    }

    public function test_recovery_holds_incomplete_and_ambiguous_rows():void
    {
        $engine=new \App\Services\Pi\Development\PlanningColumnRecovery;
        $header=str_pad('Indikator',20).str_pad('Realisasi',20).'Anggaran';
        [$row,$primary]=$this->recoveryFixture($header,[[27,29]]);
        $r=$engine->recover($row,$primary);
        self::assertSame('HOLD',$r['attempt']['state']);
        self::assertSame($primary,$r['mapping']);
        [$row,$primary]=$this->recoveryFixture($header,[[27,29],[46,48]]);
        $other=str_pad('Indikator',20).str_pad('Anggaran',20).'Realisasi';
        $row['line']=3;
        $row['header_signals'][]=['line'=>2,'text'=>$other,'sha256'=>strtoupper(hash('sha256',$other)),'truncated'=>false];
        $r=$engine->recover($row,$primary);
        self::assertSame('HOLD',$r['attempt']['state']);
        self::assertSame('NO_UNIQUE_HEADER',$r['attempt']['reason']);
        self::assertSame($primary,$r['mapping']);
    }

    public function test_recovery_preserves_primary_and_prefers_right_edge():void
    {
        [$row,$primary]=$this->recoveryFixture(str_pad('Indikator',20).str_pad('Realisasi',20).'Anggaran',[[27,29],[46,48]]);
        $engine=new \App\Services\Pi\Development\PlanningColumnRecovery;
        $r=$engine->recover($row,$primary);
        self::assertSame('RIGHT_EDGE_ALIGNMENT',$r['attempt']['alignment_method']);
        self::assertSame(2,$r['attempt']['mapped_tokens']);
        $r2=$engine->recover($row,$r['mapping']);
        self::assertSame('SKIPPED',$r2['attempt']['state']);
        self::assertSame($r['mapping'],$r2['mapping']);
    }

    public function test_numbered_sipd_recovery_requires_header_roles_and_years():void
    {
        $line=static function(array $cells):string{
            $s='';
            foreach($cells as $col=>$value){
                $start=($col-1)*24;
                $s=str_pad($s,$start).$value;
            }
            return $s;
        };
        $page=[
            1=>$line([4=>'INDIKATOR PROGRAM',5=>'RENSTRA',6=>'REALISASI',7=>'PRAKIRAAN',8=>'TARGET',9=>'PAGU INDIKATIF',11=>'SUMBER DANA',15=>'TARGET',16=>'PAGU INDIKATIF',17=>'PENANGGUNG JAWAB']),
            2=>$line([6=>'2024',7=>'2025',8=>'2026',15=>'2027']),
            3=>$line(array_combine(range(1,17),array_map('strval',range(1,17)))),
            4=>$line([2=>'1.06.01',9=>'2.000,00',16=>'0,00']),
        ];
        $tokens=[];
        foreach([9=>'2.000,00',16=>'0,00'] as $col=>$raw){
            $start=($col-1)*24;
            $tokens[]=['line'=>4,'raw'=>$raw,'start'=>$start,'end'=>$start+strlen($raw),'column'=>null,'state'=>'COLUMN_HOLD','numeric_value'=>null];
        }
        $primary=['header_status'=>'HEADER_HOLD','tokens'=>$tokens,'columns'=>[],'token_counts'=>['COLUMN_HOLD'=>2]];
        $engine=new \App\Services\Pi\Development\PlanningNumberedColumnRecovery;
        $r=$engine->recover($page,['line'=>4],$primary);
        self::assertSame('RECOVERED_CANDIDATE',$r['attempt']['state']);
        self::assertSame([2026,2027],array_map(fn($t)=>$t['column']['year'],$r['mapping']['tokens']));
        self::assertSame(['PAGU','PAGU'],array_map(fn($t)=>$t['column']['role'],$r['mapping']['tokens']));
        self::assertSame([null,null],array_column($r['mapping']['tokens'],'numeric_value'));
        $page[2]=$line([6=>'2024',7=>'2025',8=>'2026']);
        $r=$engine->recover($page,['line'=>4],$primary);
        self::assertSame('HOLD',$r['attempt']['state']);
        self::assertSame($primary,$r['mapping']);
    }
    public function test_encoding_damage_cannot_be_used_for_narrative_role_candidate():void
    {
        $c=$this->catalogue("BAB II\n2.1 Evaluasi Program\nA. Program Pemberdayaan Sosial\nTarget program sebesar 90 persen.\nAnggaran sebesar Rp 20.000.000 \u{FFFD}.\nRealisasi program sebesar 92 persen.\n\f");
        self::assertSame(1,$c['coverage']['pages_requiring_visual_review']);
        self::assertSame(['REPLACEMENT_CHARACTER'],$c['records'][4]['metadata']['encoding_review_signals']);
        $r=(new PlanningIntegratedEvidence)->build($c);
        self::assertSame(['90 persen'],array_column($r['narrative_role_candidates'],'raw_value'));
        self::assertSame('VISUAL_REVIEW_REQUIRED',$r['structure']['line_assignments'][4]['kind']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_explicit_cross_document_references_do_not_guess_jurisdiction_or_version():void
    {
        $make=static function(string $id,string $sha,string $text):array{
            return (new DocumentEvidenceCatalogue)->fromInventory($id,
                (new FullDocumentInventory)->inventory($text,1,true)+['source_sha256'=>str_repeat($sha,64)]);
        };
        $source=$make('RENJA','A',"BAB I\nDasar penyusunan rencana pembangunan daerah tahunan.\nMengacu pada Peraturan Bupati Bantul Nomor 07 Tahun 2025 tentang rencana kerja.\nPeraturan Bupati Sleman Nomor 7 Tahun 2025 tentang rencana kerja.\nPeraturan Bupati Bantul Nomor 7 Tahun 2024 tentang rencana kerja.\n\f");
        $target=$make('BANTUL','B',"PERATURAN BUPATI BANTUL\nNOMOR 7 TAHUN 2025\nTENTANG RENCANA KERJA PEMERINTAH DAERAH\n\f");
        $engine=new \App\Services\Pi\Discovery\PublicationIdentityHints;
        $r=$engine->explicitReferences($source,[$target]);
        self::assertSame(['EXPLICIT_REFERENCE_CANDIDATE','UNRESOLVED_TARGET_HOLD','UNRESOLVED_TARGET_HOLD'],array_column($r['relations'],'state'));
        self::assertSame(str_repeat('B',64),$r['relations'][0]['targets'][0]['source_sha256']);
        self::assertSame($source['records'][2]['evidence_id'],$r['relations'][0]['source_evidence_id']);
        self::assertSame('NOT_ASSESSED',$r['relations'][0]['legal_effect']);
        self::assertSame(0,$r['numeric_admission']);
        $other=$make('BANTUL-ALTERNATE','C',"PERATURAN BUPATI BANTUL\nNOMOR 7 TAHUN 2025\nTENTANG RENCANA KERJA PEMERINTAH DAERAH\nSALINAN\n\f");
        $r=$engine->explicitReferences($source,[$target,$other]);
        self::assertSame('MULTIPLE_TARGETS_REVIEW_REQUIRED',$r['relations'][0]['state']);
        self::assertCount(2,$r['relations'][0]['targets']);
        $target['records'][0]['text']='Altered';
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_SEARCH_RECORD_HOLD');
        $engine->explicitReferences($source,[$target]);
    }

}
