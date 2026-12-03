<?php
namespace Tests\Unit;

use App\Services\Pi\Development\FullDocumentInventory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FullDocumentInventoryTest extends TestCase
{
    public function test_physical_pages_and_candidate_zones_are_preserved(): void
    {
        $r=(new FullDocumentInventory)->inventory("Pasal 5A\n(1) Ketentuan\n a. isi\n\f\fPENJELASAN\nPasal 5A\n\fLAMPIRAN II\nSub Kegiatan: 2.11.11.2.01.0004\n5.1.02.01.01.001\n\f",4);
        self::assertSame(4,$r['inventoried_pages']);
        self::assertSame(1,$r['no_text_pages']);
        self::assertSame('NO_TEXT_OCR_OR_VISUAL_REQUIRED',$r['pages'][1]['state']);
        self::assertSame('EXPLANATION_HEADING',$r['pages'][2]['markers'][1]['zone_signal']);
        self::assertSame(2,$r['marker_counts']['ARTICLE']);
        self::assertSame(1,$r['marker_counts']['ACCOUNT_SPLIT_MARKER']);
        self::assertSame('NOT_PERFORMED',$r['structure_verification']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_mismatched_physical_count_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        (new FullDocumentInventory)->inventory("Pasal 1\f",2);
    }
    public function test_empty_final_physical_page_is_not_discarded(): void
    {
        $r=(new FullDocumentInventory)->inventory("Pasal 1\f\f",2);
        self::assertSame(1,$r['no_text_pages']);
    }

    public function test_visual_footer_and_fragmented_glyphs_are_not_usable_native_text(): void
    {
        $text="2023, No.144\n-37-\nwww.peraturan.go.id\n\f.. c ~ ~8 8 !;\n f. -\n .l! c ~\n\fPasal 1\nKetentuan berlaku\n\f";
        $r=(new FullDocumentInventory)->inventory($text,3);
        self::assertSame('SPARSE_OR_FRAGMENTED_REQUIRES_VISUAL',$r['pages'][0]['native_text_quality']['state']);
        self::assertSame('SPARSE_OR_FRAGMENTED_REQUIRES_VISUAL',$r['pages'][1]['native_text_quality']['state']);
        self::assertSame('UNVERIFIED_TEXT_AVAILABLE',$r['pages'][2]['native_text_quality']['state']);
        self::assertSame(strtoupper(hash('sha256',explode("\f",$text)[0])),$r['pages'][0]['text_sha256']);
    }

    private function geometrySample():string
    {
        return "level\tpage_num\tpar_num\tblock_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n"
            ."1\t1\t0\t0\t0\t0\t0.000000\t0.000000\t595.275600\t841.889800\t-1\t###PAGE###\n"
            ."3\t1\t0\t0\t0\t0\t80.000000\t113.273800\t28.020000\t11.100000\t-1\t###FLOW###\n"
            ."4\t1\t0\t0\t0\t0\t80.000000\t113.273800\t28.020000\t11.100000\t-1\t###LINE###\n"
            ."5\t1\t0\t0\t0\t0\t80.00\t113.27\t28.02\t11.10\t100\t001\n"
            ."5\t1\t0\t0\t0\t1\t220.00\t113.27\t46.70\t11.10\t100\t1.000,50\n"
            ."1\t2\t0\t0\t0\t0\t220.000000\t113.273800\t595.275600\t841.889800\t-1\t###PAGE###\n";
    }
    public function test_geometry_preserves_words_blank_page_and_source_locators():void
    {
        $i=(new FullDocumentInventory)->geometryInventory($this->geometrySample(),2)+['source_sha256'=>str_repeat('A',64)];
        self::assertSame(2,$i['word_count']);
        self::assertSame(1,$i['pages_without_words']);
        self::assertSame('NO_NATIVE_WORDS_OCR_OR_VISUAL_REQUIRED',$i['pages'][1]['state']);
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('PDF-GEO',$i);
        self::assertSame(['001','1.000,50'],array_column($c['records'],'text'));
        self::assertSame('pdf#page=1/tsv-row=5',$c['records'][0]['locator']);
        self::assertSame('80.00',$c['records'][0]['metadata']['left']);
        self::assertSame('NOT_ASSESSED',$c['records'][0]['metadata']['confidence']);
        self::assertSame('NOT_PERFORMED',$c['coverage']['table_reconstruction']);
        self::assertSame(0,$c['numeric_admission']);
    }
    public function test_geometry_missing_page_holds():void
    {
        $this->expectExceptionMessage('PI_RDI_GEOMETRY_PAGE_COUNT_HOLD');
        (new FullDocumentInventory)->geometryInventory($this->geometrySample(),3);
    }
    public function test_geometry_tampered_word_denominator_holds():void
    {
        $i=(new FullDocumentInventory)->geometryInventory($this->geometrySample(),2)+['source_sha256'=>str_repeat('A',64)];
        $i['pages'][0]['word_count']=1;
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_GEOMETRY_DENOMINATOR_HOLD');
        (new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('PDF-GEO',$i);
    }
    public function test_geometry_command_reuses_extractor_discovery():void
    {
        $n=new \App\Services\Pi\Development\NativePdfAnnexIntelligence;
        self::assertSame(['pdftotext','-tsv','-enc','UTF-8','sample.pdf','-'],$n->extractorCommands('sample.pdf',null,'Linux','-tsv')[0]['argv']);
        self::assertSame('-layout',$n->extractorCommands('sample.pdf',null,'Linux')[0]['argv'][1]);
    }

}
