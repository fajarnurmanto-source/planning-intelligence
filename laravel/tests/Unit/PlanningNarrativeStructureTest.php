<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Development\FullDocumentInventory;
use App\Services\Pi\Development\PlanningNarrativeStructure;
use PHPUnit\Framework\TestCase;

final class PlanningNarrativeStructureTest extends TestCase
{
    private function catalogue(string $text,int $pages):array
    {
        return (new DocumentEvidenceCatalogue)->fromInventory('RENJA-TEST',
            (new FullDocumentInventory)->inventory($text,$pages,true)+['source_sha256'=>str_repeat('A',64)]);
    }
    public function test_structure_distinguishes_contents_and_body_and_preserves_all_lines():void
    {
        $c=$this->catalogue("DAFTAR ISI\nBAB I PENDAHULUAN......1\n1.1 Latar Belakang.....2\nDaftar rencana kegiatan daerah tahunan\n\fBAB I\n1.1. Latar Belakang\nPemerintah menyusun rencana pembangunan daerah tahunan.\nA. Program Pemberdayaan Sosial\nTarget indikator sebesar 90 persen.\nAnggaran Rp 20.000.000.\n\f",2);
        $r=(new PlanningNarrativeStructure)->build($c);
        self::assertSame($c['fragment_count'],$r['line_count']);
        self::assertSame(3,count($r['nodes']));
        self::assertSame(['CHAPTER','SECTION','PROGRAM_HEADING'],array_column($r['nodes'],'kind'));
        self::assertSame($r['nodes'][0]['id'],$r['nodes'][1]['parent_candidate']);
        self::assertSame($r['nodes'][1]['id'],$r['nodes'][2]['parent_candidate']);
        self::assertSame(2,count($r['observations']));
        self::assertSame('DENIED',$r['production_admission']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_program_context_does_not_cross_page_boundary():void
    {
        $c=$this->catalogue("BAB II\n2.1 Evaluasi Program\nA. Program Pemberdayaan Sosial\nTarget indikator pembangunan daerah tahun ini.\n\fRealisasi program pembangunan daerah tahun lalu sebesar 90 persen.\n\f",2);
        $r=(new PlanningNarrativeStructure)->build($c);
        self::assertSame($r['nodes'][1]['id'],$r['observations'][1]['context_candidate']);
    }
    public function test_inline_chapter_mention_does_not_create_duplicate_root():void
    {
        $c=$this->catalogue("BAB I\n1.1 Latar Belakang\nPemerintah menyusun rencana pembangunan daerah tahunan.\nBAB I\nPemerintah melaksanakan rencana pembangunan daerah tahunan.\n\f",1);
        $r=(new PlanningNarrativeStructure)->build($c);
        self::assertSame(['CHAPTER','SECTION'],array_column($r['nodes'],'kind'));
        self::assertSame(['CANDIDATE_ONLY','CANDIDATE_ONLY'],array_column($r['nodes'],'state'));
        self::assertSame($r['nodes'][0]['id'],$r['nodes'][1]['parent_candidate']);
        self::assertSame($c['fragment_count'],$r['line_count']);
    }
    public function test_duplicate_physical_chapter_invalidates_candidate_descendants():void
    {
        $c=$this->catalogue("BAB I\n1.1 Latar Belakang\nPemerintah menyusun rencana pembangunan daerah tahunan.\n\fBAB I\nPemerintah melaksanakan rencana pembangunan daerah tahunan.\n\f",2);
        $r=(new PlanningNarrativeStructure)->build($c);
        self::assertSame(['AMBIGUOUS_REVIEW_REQUIRED','AMBIGUOUS_REVIEW_REQUIRED','AMBIGUOUS_REVIEW_REQUIRED'],array_column($r['nodes'],'state'));
        self::assertSame([null,null,null],array_column($r['nodes'],'parent_candidate'));
    }
    public function test_outline_nested_sections_and_decimal_values_are_distinguished():void
    {
        $c=$this->catalogue("BAB I\n1.3 Maksud dan Tujuan\n1.3.1 Maksud\nPemerintah menyusun rencana pembangunan daerah tahunan.\n1.4 Sistematika Penulisan\nBAB II HASIL EVALUASI\n2.1 Evaluasi Pelaksanaan\n\fBAB II\n2.1 Evaluasi Pelaksanaan\nA. Program Pemberdayaan Sosial\n62.98 persen realisasi program pembangunan daerah.\n2.2 persen capaian program pembangunan daerah.\n\f",2);
        $r=(new PlanningNarrativeStructure)->build($c);
        self::assertSame(['I','1.3','1.3.1','1.4','II','2.1','Program Pemberdayaan Sosial'],array_column($r['nodes'],'label'));
        self::assertSame($r['nodes'][1]['id'],$r['nodes'][2]['parent_candidate']);
        self::assertSame($r['nodes'][5]['id'],$r['nodes'][6]['parent_candidate']);
        self::assertSame(2,$r['classification_counts']['OUTLINE_TEXT']);
        self::assertSame($c['fragment_count'],$r['line_count']);
    }
    public function test_line_tampering_holds():void
    {
        $c=$this->catalogue("BAB I\nPemerintah menyusun rencana pembangunan daerah tahunan.\n\f",1);
        $c['records'][1]['text']='Changed';
        $this->expectExceptionMessage('PI_PLAN_STRUCTURE_LINE_HOLD');
        (new PlanningNarrativeStructure)->build($c);
    }
    public function test_explicit_table_reference_uses_unique_caption_not_contents_or_bare_mentions():void
    {
        $c=$this->catalogue("DAFTAR TABEL\nTabel 2.1 Daftar indikator ........ 10\nTabel 2.2 Daftar indikator ........ 12\nDaftar tabel rencana pembangunan daerah tahunan\n\fBAB II\n2.1 Evaluasi Program\nLihat Tabel 2.1 untuk rincian program pembangunan daerah.\nData pada Tabel 2.2 menjadi bahan evaluasi daerah.\nTabel 2.3 hanya disebut sebagai judul tanpa rujukan.\nLihat Tabel 2.9 untuk data yang belum tersedia.\nTabel 2.1 Indikator pembangunan daerah\nTabel 2.2 Target program pembangunan daerah\nTabel 2.2 Target program pembangunan daerah lanjutan\n\f",2);
        $r=(new PlanningNarrativeStructure)->tableReferences($c);
        self::assertSame(['EXPLICIT_TABLE_REFERENCE_CANDIDATE','AMBIGUOUS_CAPTION_HOLD','UNRESOLVED_CAPTION_HOLD'],array_column($r['relations'],'state'));
        $a=$r['relations'][0];
        self::assertSame('TABEL 2.1',$a['label']);
        self::assertSame('pdf#page=2/line=7',$a['targets'][0]['locator']);
        self::assertSame('pdf#page=2/line=3',$a['source_locator']);
        self::assertSame('DENIED',$r['production_admission']);
        self::assertSame(0,$r['numeric_admission']);
        self::assertCount(2,$r['relations'][1]['targets']);
        self::assertSame([],$r['relations'][2]['targets']);
        $c['records'][0]['text']='changed';
        $this->expectExceptionMessage('PI_PLAN_STRUCTURE_LINE_HOLD');
        (new PlanningNarrativeStructure)->tableReferences($c);
    }

    public function test_same_page_forward_reference_recovers_without_chapter_and_excludes_unrelated_caption():void
    {
        $c=$this->catalogue("Narasi pelaksanaan program pembangunan daerah tahun ini.\nCapaian indikator terdapat dalam Tabel 2.3\nberikut:\n\nTabel 2.3 Indikator kinerja pembangunan daerah\nData indikator dan satuan target tahunan.\nSebagaimana Tabel 3.1 berikut:\nKalimat lain yang bukan penghubung.\nTabel 3.1 Indikator layanan daerah\n\f",1);
        $r=(new PlanningNarrativeStructure)->tableReferences($c);
        self::assertSame(['EXPLICIT_TABLE_REFERENCE_CANDIDATE','CAPTION_CONTEXT_HOLD'],array_column($r['relations'],'state'));
        self::assertSame('EXPLICIT_FORWARD_SAME_PAGE_ADJACENT_CAPTION',$r['relations'][0]['binding_basis']);
        self::assertSame('pdf#page=1/line=5',$r['relations'][0]['targets'][0]['locator']);
        self::assertSame('UNRESOLVED',$r['relations'][1]['binding_basis']);
        self::assertSame(0,$r['numeric_admission']);
        $contents=$this->catalogue("DAFTAR TABEL\nSebagaimana Tabel 3.1 berikut:\nTabel 3.1 Indikator pembangunan daerah\nDaftar judul tabel rencana pembangunan daerah.\n\f",1);
        self::assertSame([],(new PlanningNarrativeStructure)->tableReferences($contents)['relations']);
    }

}
