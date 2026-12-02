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
