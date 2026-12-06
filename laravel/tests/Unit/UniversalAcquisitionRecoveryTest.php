<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\UniversalAcquisitionRecovery;
use App\Services\Pi\Development\UniversalNativeDocumentAcquisition;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class UniversalAcquisitionRecoveryTest extends TestCase
{
    private const SHA='AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private function candidate(string $text):array
    {
        return ['state'=>'CANDIDATE','source_sha256'=>self::SHA,'records'=>[['text'=>$text]],
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    public function test_recoverable_failure_invokes_alternative():void
    {
        $hold=['state'=>'HOLD','reason'=>'LAYOUT_UNREADABLE','source_sha256'=>self::SHA,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $r=(new UniversalAcquisitionRecovery)->execute('T04',self::SHA,[
            'PRIMARY'=>fn()=>$hold,'ALTERNATIVE'=>fn()=>$this->candidate('value')
        ],fn($r)=>['valid'=>true]);
        self::assertSame('CANDIDATE_ONLY',$r['state']);
        self::assertSame('ALTERNATIVE',$r['selected_method']);
        self::assertSame(['HOLD','VALIDATED_CANDIDATE'],array_column($r['attempts'],'state'));
        self::assertSame(0,$r['numeric_admission']);
    }

    public function test_conflict_between_validated_methods_is_not_admitted():void
    {
        $r=(new UniversalAcquisitionRecovery)->execute('A01',self::SHA,[
            'PRIMARY'=>fn()=>$this->candidate('one'),'ALTERNATIVE'=>fn()=>$this->candidate('two')
        ],fn($r)=>['valid'=>true]);
        self::assertSame('CONFLICT_HOLD',$r['state']);
        self::assertNull($r['selected_method']);
        self::assertSame([],$r['records']);
    }

    public function test_validator_rejects_bad_candidate_and_consensus_is_deterministic():void
    {
        $methods=['PRIMARY'=>fn()=>$this->candidate('bad'),'ALT_ONE'=>fn()=>$this->candidate('good'),'ALT_TWO'=>fn()=>$this->candidate('good')];
        $validate=fn($r)=>['valid'=>$r['records'][0]['text']==='good','reason'=>'INVALID_VALUE'];
        $engine=new UniversalAcquisitionRecovery;
        $r=$engine->execute('S06',self::SHA,$methods,$validate);
        self::assertSame('ALT_ONE',$r['selected_method']);
        self::assertSame(['VALIDATION_HOLD','VALIDATED_CANDIDATE','VALIDATED_CANDIDATE'],array_column($r['attempts'],'state'));
        self::assertSame($r,$engine->execute('S06',self::SHA,$methods,$validate));
    }

    public function test_source_identity_violation_stops_recovery():void
    {
        $attempted=false;
        $bad=$this->candidate('value');$bad['source_sha256']=str_repeat('B',64);
        try {
            (new UniversalAcquisitionRecovery)->execute('A08',self::SHA,[
                'PRIMARY'=>fn()=>$bad,
                'ALTERNATIVE'=>function()use(&$attempted){$attempted=true;return $this->candidate('value');}
            ],fn($r)=>['valid'=>true]);
            self::fail('Expected integrity exception');
        }catch(RuntimeException $e){
            self::assertSame('PI_UNIVERSAL_SOURCE_OR_ADMISSION_HOLD',$e->getMessage());
        }
        self::assertFalse($attempted);
    }

    public function test_sparse_page_plan_retains_all_pages_and_defers_budget_excess():void
    {
        $text="Banyak kata pada halaman yang cukup lengkap.\f\fNomor 1\fTeks sangat singkat\f";
        $i=(new \App\Services\Pi\Development\FullDocumentInventory)->inventory($text,4,true)
            +['source_sha256'=>self::SHA];
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('QA-SPARSE',$i);
        $n=new UniversalNativeDocumentAcquisition;
        $p=$n->sparsePagePlan($c,2);
        self::assertSame([1],$p['native_only_pages']);
        self::assertSame([2,3],$p['selected_pages']);
        self::assertSame([4],$p['deferred_pages']);
        self::assertSame(['NO_NATIVE_TEXT','SPARSE_NATIVE_TEXT','SPARSE_NATIVE_TEXT'],array_column($p['visual_review_queue'],'reason'));
        self::assertSame([2,3,4],$n->sparsePagePlan($c,0)['deferred_pages']);
        $next=$n->sparsePagePlan($c,2,$p['selected_pages']);
        self::assertSame([4],$next['selected_pages']);
        self::assertSame([],$next['deferred_pages']);
        self::assertSame([2,3],$next['previously_attempted_pages']);
        self::assertSame([],$n->sparsePagePlan($c,2,[2,3,4])['selected_pages']);
        self::assertSame('NOT_ASSESSED',$p['visual_completeness']);
        self::assertSame('DENIED',$p['production_admission']);
    }

    public function test_sparse_page_plan_rejects_skipped_or_repeated_history():void
    {
        $i=(new \App\Services\Pi\Development\FullDocumentInventory)->inventory("\f\f\f",3,true)
            +['source_sha256'=>self::SHA];
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('QA-SPARSE',$i);
        foreach([[2],[1,1],[1,3],[1,2,3,4]] as $bad){
            try{(new UniversalNativeDocumentAcquisition)->sparsePagePlan($c,2,$bad);self::fail('History must hold');}
            catch(RuntimeException $e){self::assertSame('PI_SPARSE_PLAN_HISTORY_HOLD',$e->getMessage());}
        }
    }

    public function test_native_windows_use_absolute_page_identity_and_reject_missing_pages():void
    {
        $r=new \App\Services\Pi\Development\DocumentEvidenceCatalogue;
        $c=$r->nativeWindow('QA-WINDOW',self::SHA,1586,21,22,"Pasal 1\f\f");
        self::assertSame([21,22],$c['coverage']['sample_pages']);
        self::assertSame('pdf#page=21/line=1',$c['records'][0]['locator']);
        self::assertSame('pdf#page=22/line=1',$c['records'][1]['locator']);
        self::assertSame(strtoupper(hash('sha256',self::SHA."\0pdf#page=21/line=1")),$c['records'][0]['evidence_id']);
        $c['records']=array_slice($c['records'],0,1);$c['fragment_count']=1;$c['coverage']['native_line_count']=1;
        $this->expectExceptionMessage('PI_DOC_NATIVE_WINDOW_DENOMINATOR_HOLD');
        $r->verifyNativeWindow($c,'QA-WINDOW',self::SHA,1586,21,22);
    }

    public function test_sparse_window_routing_keeps_absolute_pages_and_never_claims_full_coverage():void
    {
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->nativeWindow('QA-WINDOW',self::SHA,1586,21,24,
            "Banyak kata pada halaman yang cukup lengkap.\f\fNomor 1\fTeks sangat singkat\f");
        $n=new UniversalNativeDocumentAcquisition;
        $p=$n->sparsePagePlan($c,2,[],true);
        self::assertSame([21,24],$p['native_sample_pages']);
        self::assertSame(1586,$p['physical_pages']);
        self::assertFalse($p['complete_document_scope']);
        self::assertSame([21],$p['native_only_pages']);
        self::assertSame([22,23],$p['selected_pages']);
        self::assertSame([24],$p['deferred_pages']);
        self::assertSame([24],$n->sparsePagePlan($c,2,[22,23],true)['selected_pages']);
        $this->expectExceptionMessage('PI_SPARSE_PLAN_SCOPE_HOLD');
        $n->sparsePagePlan($c,1);
    }

    public function test_sparse_page_plan_rejects_partial_native_prefix_as_full_document():void
    {
        $i=(new \App\Services\Pi\Development\FullDocumentInventory)->inventory("satu\fdua\f",2,true)
            +['source_sha256'=>self::SHA];
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('QA-PREFIX',$i);
        $c['coverage']['scope']='NATIVE_PREFIX_PAGE_SAMPLE';
        $c['coverage']['source_physical_pages']=100;
        $c['coverage']['sample_pages']=[1,2];
        $c['coverage']['complete_document_scope']=false;
        $this->expectExceptionMessage('PI_SPARSE_PLAN_SCOPE_HOLD');
        (new UniversalNativeDocumentAcquisition)->sparsePagePlan($c,1);
    }

    public function test_sparse_page_plan_rejects_missing_physical_page():void
    {
        $i=(new \App\Services\Pi\Development\FullDocumentInventory)->inventory("satu\fdua\f",2,true)
            +['source_sha256'=>self::SHA];
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('QA-SPARSE',$i);
        $c['records']=array_slice($c['records'],0,1);$c['fragment_count']=1;$c['coverage']['native_line_count']=1;
        $this->expectExceptionMessage('PI_SPARSE_PLAN_DENOMINATOR_HOLD');
        (new UniversalNativeDocumentAcquisition)->sparsePagePlan($c,1);
    }

    public function test_native_office_adapter_reads_pinned_docx_without_mutation():void
    {
        $tmp=tempnam(sys_get_temp_dir(),'pi-native-');
        if($tmp===false)self::fail('Temp path failed');
        $path=$tmp.'.docx';
        rename($tmp,$path);
        try {
            $zip=new \ZipArchive;
            self::assertTrue($zip->open($path,\ZipArchive::CREATE|\ZipArchive::OVERWRITE));
            $zip->addFromString('[Content_Types].xml','<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
            $zip->addFromString('_rels/.rels','<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
            $zip->addFromString('word/document.xml','<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Rencana kerja daerah</w:t></w:r></w:p></w:body></w:document>');
            self::assertTrue($zip->close());
            $sha=strtoupper(hash_file('sha256',$path));
            $r=(new UniversalNativeDocumentAcquisition)->acquire('DOCX-TEST',$path,$sha);
            self::assertSame('A09',$r['scenario']);
            self::assertSame('CANDIDATE_ONLY',$r['state']);
            self::assertSame(['Rencana kerja daerah'],array_column($r['records'],'text'));
            self::assertSame($sha,strtoupper(hash_file('sha256',$path)));
            self::assertSame('DENIED',$r['production_admission']);
        }finally{if(is_file($path))unlink($path);}
    }
}
