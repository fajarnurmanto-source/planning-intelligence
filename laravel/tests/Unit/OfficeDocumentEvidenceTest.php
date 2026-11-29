<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\OfficeDocumentEvidence;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

final class OfficeDocumentEvidenceTest extends TestCase
{
    private array $paths=[];
    protected function tearDown(): void
    {
        foreach($this->paths as $path){if(is_file($path))unlink($path);}
        parent::tearDown();
    }
    private function package(string $format,array $parts): string
    {
        $tmp=tempnam(sys_get_temp_dir(),'pi-office-');
        $path=$tmp.'.'.$format;rename($tmp,$path);$this->paths[]=$path;
        $zip=new ZipArchive;
        self::assertTrue($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE));
        $main=$format==='docx'?'/word/document.xml':'/xl/workbook.xml';
        $type=$format==='docx'?'wordprocessingml.document':'spreadsheetml.sheet';
        $parts['[Content_Types].xml']='<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="'.$main.'" ContentType="application/vnd.openxmlformats-officedocument.'.$type.'.main+xml"/></Types>';
        foreach($parts as $name=>$xml)self::assertTrue($zip->addFromString($name,$xml));
        self::assertTrue($zip->close());return $path;
    }
    private function read(string $path):array
    {
        return (new OfficeDocumentEvidence)->read($path,hash_file('sha256',$path));
    }
    private function wordParts():array
    {
        return ['word/document.xml'=>'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Rencana </w:t></w:r><w:r><w:t>2027</w:t></w:r></w:p><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Indikator</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Target</w:t></w:r></w:p></w:tc></w:tr></w:tbl><w:sectPr/></w:body></w:document>'];
    }
    private function bookParts(string $target='worksheets/sheet1.xml'):array
    {
        return [
          'xl/workbook.xml'=>'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Renja" sheetId="1" r:id="rId1"/></sheets></workbook>',
          'xl/_rels/workbook.xml.rels'=>'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="'.$target.'"/></Relationships>',
          'xl/sharedStrings.xml'=>'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><r><t>Target </t></r><r><t>2027</t></r></si></sst>',
          'xl/worksheets/sheet1.xml'=>'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>kg</t></is></c><c r="C1"><v>100</v></c><c r="D1"><f>C1*2</f><v>200</v></c></row></sheetData></worksheet>'
        ];
    }
    public function test_word_fragments_and_exact_locators():void
    {
        $r=$this->read($this->package('docx',$this->wordParts()));
        self::assertSame(['Rencana 2027','Indikator','Target'],array_column($r['fragments'],'text'));
        self::assertSame('word/document.xml#table=1/row=1/cell=2',$r['fragments'][2]['locator']);
        self::assertSame(strtoupper(hash('sha256','Rencana 2027')),$r['fragments'][0]['text_sha256']);
        self::assertSame(0,$r['numeric_admission']);self::assertSame('DENIED',$r['production_admission']);
    }
    public function test_sheet_raw_values_shared_strings_and_formula_hold():void
    {
        $r=$this->read($this->package('xlsx',$this->bookParts()));
        self::assertSame(['Target 2027','kg','100','200'],array_column($r['fragments'],'text'));
        self::assertSame('xl/worksheets/sheet1.xml#D1',$r['fragments'][3]['locator']);
        self::assertTrue($r['fragments'][3]['formula_present']);
        self::assertSame('CACHED_FORMULA_NOT_VERIFIED',$r['fragments'][3]['value_status']);
        self::assertSame('NOT_ASSESSED',$r['source_rights']);
    }
    public function test_bad_source_hash_holds():void
    {
        $p=$this->package('docx',$this->wordParts());
        $this->expectExceptionMessage('PI_OFFICE_SOURCE_PIN_HOLD');
        (new OfficeDocumentEvidence)->read($p,str_repeat('0',64));
    }
    public function test_xml_doctype_holds():void
    {
        $parts=$this->wordParts();$parts['word/document.xml']='<!DOCTYPE x [<!ENTITY x SYSTEM "file:///etc/passwd">]>'.$parts['word/document.xml'];
        $this->expectExceptionMessage('PI_OFFICE_UNSAFE_XML_HOLD');
        $this->read($this->package('docx',$parts));
    }
    public function test_external_or_traversal_sheet_target_holds():void
    {
        $this->expectExceptionMessage('PI_OFFICE_SHEET_RELATION_HOLD');
        $this->read($this->package('xlsx',$this->bookParts('../evil.xml')));
    }
    public function test_active_content_holds():void
    {
        $parts=$this->wordParts();$parts['word/vbaProject.bin']='not executable';
        $this->expectExceptionMessage('PI_OFFICE_ACTIVE_CONTENT_HOLD');
        $this->read($this->package('docx',$parts));
    }
    public function test_duplicate_cell_holds():void
    {
        $parts=$this->bookParts();$parts['xl/worksheets/sheet1.xml']=str_replace('r="D1"','r="C1"',$parts['xl/worksheets/sheet1.xml']);
        $this->expectExceptionMessage('PI_OFFICE_CELL_IDENTITY_HOLD');
        $this->read($this->package('xlsx',$parts));
    }
}
