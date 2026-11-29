<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Development\DocumentEvidenceBenchmark;
use App\Services\Pi\Development\FullDocumentInventory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DocumentEvidenceCatalogueTest extends TestCase
{
    private function office(string $format='xlsx'): array
    {
        $locator=$format==='docx'?'word/document.xml#paragraph=1':'xl/worksheets/sheet1.xml#A1';
        $kind=$format==='docx'?'paragraph':'worksheet_cell';
        return ['schema'=>'PI_OFFICE_EVIDENCE_INVENTORY_V1','format'=>$format,
            'source_sha256'=>str_repeat('A',64),'fragment_count'=>1,
            'numeric_admission'=>0,'production_admission'=>'DENIED',
            'fragments'=>[['locator'=>$locator,'kind'=>$kind,'text'=>'Target 2027',
            'text_sha256'=>strtoupper(hash('sha256','Target 2027'))]]];
    }
    private function reference(array $c):array
    {
        return ['schema'=>'PI_DOCUMENT_EVIDENCE_REFERENCE_V1','document_id'=>$c['document_id'],
            'source_sha256'=>$c['source_sha256'],'reference_kind'=>'SYNTHETIC_FIXTURE',
            'reviewer_reference'=>'unit-test-explicit-reference','scope'=>'SELECTED_LOCATORS',
            'expected'=>[['locator'=>'xl/worksheets/sheet1.xml#A1','state'=>'PRESENT',
            'text_sha256'=>strtoupper(hash('sha256','Target 2027'))],
            ['locator'=>'xl/worksheets/sheet1.xml#B1','state'=>'PRESENT','text_sha256'=>strtoupper(hash('sha256','kg'))],
            ['locator'=>'xl/worksheets/sheet1.xml#Z99','state'=>'ABSENT']]];
    }
    public function test_cross_format_catalogue_and_search_preserve_provenance():void
    {
        $s=new DocumentEvidenceCatalogue;
        foreach(['docx','xlsx'] as $format){
            $r=$s->fromInventory('DOC-01',$this->office($format));
            self::assertSame($format,$r['format']);self::assertSame(1,$r['fragment_count']);
            self::assertSame(str_repeat('A',64),$r['records'][0]['source_sha256']);
            self::assertSame(1,$s->search($r,'TARGET 2027')['match_count']);
            self::assertSame(0,$s->search($r,'target 2026')['match_count']);
            self::assertSame('DENIED',$r['production_admission']);
        }
        $pdf=(new FullDocumentInventory)->inventory("Pasal 1\n(1) Ketentuan umum\n\f\f",2)+['source_sha256'=>str_repeat('B',64)];
        $r=$s->fromInventory('PDF-01',$pdf);
        self::assertSame(2,$r['coverage']['physical_pages']);
        self::assertSame('MARKER_EXCERPTS_ONLY',$r['coverage']['scope']);
        self::assertSame('pdf#page=1/line=1',$r['records'][0]['locator']);
        self::assertSame(strtoupper(hash('sha256','Pasal 1')),$r['records'][0]['metadata']['original_line_sha256']);
    }
    public function test_tampered_fragment_holds():void
    {
        $o=$this->office();$o['fragments'][0]['text']='wrong';
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_OFFICE_FRAGMENT_HOLD');
        (new DocumentEvidenceCatalogue)->fromInventory('DOC-01',$o);
    }
    public function test_duplicate_locator_holds():void
    {
        $o=$this->office();$o['fragments'][]=$o['fragments'][0];$o['fragment_count']=2;
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_FRAGMENT_HOLD');
        (new DocumentEvidenceCatalogue)->fromInventory('DOC-01',$o);
    }
    public function test_tampered_search_record_holds():void
    {
        $s=new DocumentEvidenceCatalogue;$c=$s->fromInventory('DOC-01',$this->office());
        $c['records'][0]['text']='wrong';
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_SEARCH_RECORD_HOLD');$s->search($c,'wrong');
    }
    public function test_benchmark_counts_missing_and_negative_without_claiming_global_precision():void
    {
        $c=(new DocumentEvidenceCatalogue)->fromInventory('DOC-01',$this->office());
        $r=(new DocumentEvidenceBenchmark)->evaluate($c,$this->reference($c));
        self::assertSame(['exact'=>1,'mismatch'=>0,'missing'=>1,'negative_correct'=>1,'negative_false_positive'=>0],$r['counts']);
        self::assertSame(0.5,$r['exact_match_rate_on_positive_reference']);
        self::assertNull($r['exact_precision_in_declared_scope']);
        self::assertSame('NOT_ASSESSED',$r['semantic_accuracy']);
    }
    public function test_benchmark_distinguishes_mismatch_from_missing():void
    {
        $c=(new DocumentEvidenceCatalogue)->fromInventory('DOC-01',$this->office());$ref=$this->reference($c);
        $ref['expected'][0]['text_sha256']=strtoupper(hash('sha256','Target 2028'));
        $r=(new DocumentEvidenceBenchmark)->evaluate($c,$ref);
        self::assertSame(1,$r['counts']['mismatch']);self::assertSame(1,$r['counts']['missing']);
        self::assertSame(0.0,$r['exact_match_rate_on_positive_reference']);
        self::assertSame(0.5,$r['locator_recall_on_positive_reference']);
    }
    public function test_benchmark_wrong_source_holds():void
    {
        $c=(new DocumentEvidenceCatalogue)->fromInventory('DOC-01',$this->office());$ref=$this->reference($c);
        $ref['source_sha256']=str_repeat('B',64);
        $this->expectExceptionMessage('PI_DOC_BENCHMARK_CONTRACT_HOLD');(new DocumentEvidenceBenchmark)->evaluate($c,$ref);
    }
    public function test_benchmark_duplicate_reference_holds():void
    {
        $c=(new DocumentEvidenceCatalogue)->fromInventory('DOC-01',$this->office());$ref=$this->reference($c);
        $ref['expected'][]=$ref['expected'][0];
        $this->expectExceptionMessage('PI_DOC_BENCHMARK_REFERENCE_HOLD');(new DocumentEvidenceBenchmark)->evaluate($c,$ref);
    }
}
