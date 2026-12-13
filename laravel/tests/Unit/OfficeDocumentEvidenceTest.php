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

    public function test_word_explicit_grid_vertical_merge_and_nested_table_preserve_locators():void
    {
        $parts=$this->wordParts();
        $parts['word/document.xml']='<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:tbl><w:tblGrid><w:gridCol/><w:gridCol/><w:gridCol/></w:tblGrid>'
            .'<w:tr><w:tc><w:tcPr><w:gridSpan w:val="2"/><w:vMerge w:val="restart"/></w:tcPr><w:p><w:r><w:t>Header</w:t></w:r></w:p></w:tc><w:tc><w:p/><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Nested</w:t></w:r></w:p></w:tc></w:tr></w:tbl></w:tc></w:tr>'
            .'<w:tr><w:tc><w:tcPr><w:gridSpan w:val="2"/><w:vMerge/></w:tcPr><w:p/></w:tc><w:tc><w:p><w:r><w:t>0</w:t></w:r></w:p></w:tc></w:tr></w:tbl></w:body></w:document>';
        $r=$this->read($this->package('docx',$parts));$f=$r['fragments'];
        self::assertSame(['Header','','Nested','','0'],array_column($f,'text'));
        self::assertSame(2,$f[0]['column_end']);self::assertSame(3,$f[1]['column_start']);
        self::assertSame('word/document.xml#table=1/row=1/cell=2/table=1/row=1/cell=1',$f[2]['locator']);
        self::assertSame('EXPLICIT_CONTINUATION_CANDIDATE',$f[3]['vertical_merge_state']);
        self::assertSame($f[0]['locator'],$f[3]['merge_anchor_locator']);
        self::assertSame('',$f[3]['text']);
    }
    public function test_sheet_merge_preserves_anchor_and_nonempty_covered_conflicts():void
    {
        $p=$this->bookParts();
        $p['xl/worksheets/sheet1.xml']=str_replace('</worksheet>','<mergeCells count="2"><mergeCell ref="A1:B1"/><mergeCell ref="C1:C2"/></mergeCells></worksheet>',$p['xl/worksheets/sheet1.xml']);
        $r=$this->read($this->package('xlsx',$p));$m=$r['sheets']['Renja']['merged_ranges'];
        self::assertSame('COVERED_NONEMPTY_CONFLICT_HOLD',$m[0]['state']);
        self::assertSame(['xl/worksheets/sheet1.xml#B1'],$m[0]['conflict_locators']);
        self::assertSame('EXPLICIT_MERGE_CANDIDATE',$m[1]['state']);
        self::assertSame('xl/worksheets/sheet1.xml#C1',$m[1]['anchor_locator']);
        self::assertSame(4,$r['fragment_count']);
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('OFFICE',$r);
        self::assertSame($m,$c['coverage']['sheets']['Renja']['merged_ranges']);
    }
    public function test_sheet_overlapping_merge_ranges_hold():void
    {
        $p=$this->bookParts();
        $p['xl/worksheets/sheet1.xml']=str_replace('</worksheet>','<mergeCells><mergeCell ref="A1:B2"/><mergeCell ref="B2:C3"/></mergeCells></worksheet>',$p['xl/worksheets/sheet1.xml']);
        $this->expectExceptionMessage('PI_OFFICE_MERGE_OVERLAP_HOLD');
        $this->read($this->package('xlsx',$p));
    }


    public function test_office_semantic_routes_and_formula_negative_control():void
    {
        $rows=[['Indikator','Target 2026','Realisasi 2025'],['Dokumen','12 Laporan','10 Laporan'],['Paket','0 Paket','-']];
        $s=new \App\Services\Pi\Development\PlanningHeaderColumnEvidence;
        $p=$this->wordParts();$xml='<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:tbl>';
        foreach($rows as $row){$xml.='<w:tr>';foreach($row as $v)$xml.='<w:tc><w:p><w:r><w:t>'.$v.'</w:t></w:r></w:p></w:tc>';$xml.='</w:tr>';}
        $p['word/document.xml']=$xml.'</w:tbl></w:body></w:document>';
        $q=$this->package('docx',$p);$d=$s->readStructuredTables('OFFICE',$q,hash_file('sha256',$q));
        $p=$this->bookParts();$xml='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach($rows as $i=>$row){$n=$i+1;$xml.='<row r="'.$n.'">';foreach($row as $k=>$v)$xml.='<c r="'.chr(65+$k).$n.'" t="inlineStr"><is><t>'.$v.'</t></is></c>';$xml.='</row>';}
        $p['xl/worksheets/sheet1.xml']=$xml.'</sheetData></worksheet>';
        $q=$this->package('xlsx',$p);$x=$s->readStructuredTables('OFFICE',$q,hash_file('sha256',$q));
        foreach([$d,$x] as $result){
            self::assertCount(4,$result['relations']);self::assertSame(['TARGET','REALISASI','TARGET','REALISASI'],array_column($result['relations'],'role_candidate'));
            self::assertSame([2026,2025,2026,2025],array_column($result['relations'],'year_candidate'));
            self::assertSame(['12 Laporan','10 Laporan','0 Paket','-'],array_column($result['relations'],'raw'));
            self::assertSame(['LAPORAN','LAPORAN','PAKET',null],array_column($result['relations'],'unit_candidate'));
            self::assertSame(0,$result['unbound_source_records']);self::assertSame(0,$result['numeric_admission']);
        }
        $p['xl/worksheets/sheet1.xml']=str_replace('<c r="B2" t="inlineStr"><is><t>12 Laporan</t></is></c>','<c r="B2"><f>1+1</f><v>2</v></c>',$p['xl/worksheets/sheet1.xml']);
        $q=$this->package('xlsx',$p);$r=$s->readStructuredTables('OFFICE',$q,hash_file('sha256',$q));
        self::assertSame('NO_RELATIONS_HOLD',$r['state']);self::assertSame('STRUCTURE_OR_FORMULA_HOLD',$r['table_receipts'][0]['state']);
    }


    public function test_scoped_workbook_plan_header_holds_formula_and_unlabelled_units():void
    {
        $p=$this->bookParts();
        $p['xl/worksheets/sheet1.xml']='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>Indikator Kinerja</t></is></c><c r="B1" t="inlineStr"><is><t>Rencana 2026</t></is></c></row>'
            .'<row r="2"><c r="B2" t="inlineStr"><is><t>Target Capaian Kinerja</t></is></c><c r="C2" t="inlineStr"><is><t>Pagu</t></is></c></row>'
            .'<row r="3"><c r="A3" t="inlineStr"><is><t>Jumlah Dokumen</t></is></c><c r="B3" t="inlineStr"><is><t>5 dokumen</t></is></c><c r="C3"><f>1+1</f><v>2</v></c></row>'
            .'<row r="4"><c r="A4" t="inlineStr"><is><t>Jumlah Laporan</t></is></c><c r="B4" t="str"><f>1+1</f><v>2 laporan</v></c></row>'
            .'<row r="5"><c r="A5" t="inlineStr"><is><t>Persentase Layanan</t></is></c><c r="B5"><v>1</v></c></row>'
            .'</sheetData><mergeCells count="2"><mergeCell ref="A1:A2"/><mergeCell ref="B1:C1"/></mergeCells></worksheet>';
        $q=$this->package('xlsx',$p);
        $r=(new \App\Services\Pi\Development\PlanningHeaderColumnEvidence)->readWorkbookPlanTargets('PLAN',$q,hash_file('sha256',$q));
        self::assertCount(3,$r['relations']);self::assertSame([2026,2026,2026],array_column($r['relations'],'year_candidate'));
        self::assertSame(['DOKUMEN',null,null],array_column($r['relations'],'unit_candidate'));
        self::assertSame(['EXPLICIT_HEADER_CONTEXT_CANDIDATE','CONTEXT_OR_VALUE_HOLD','CONTEXT_OR_VALUE_HOLD'],array_column($r['relations'],'state'));
        self::assertSame([false,true,false],array_column($r['relations'],'formula_or_error_hold'));
        self::assertSame(0,$r['numeric_admission']);
    }


    public function test_opt_in_footnote_scope_distinguishes_nested_and_parent_cells():void
    {
        $parts=$this->wordParts();
        $parts['word/document.xml']='<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Outer</w:t><w:footnoteReference w:id="1"/></w:r></w:p><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Inner</w:t><w:footnoteReference w:id="2"/></w:r></w:p></w:tc></w:tr></w:tbl><w:p><w:r><w:footnoteReference w:id="3"/></w:r></w:p></w:tc></w:tr></w:tbl></w:body></w:document>';
        $parts['word/_rels/document.xml.rels']='<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footnotes" Target="footnotes.xml"/></Relationships>';
        $parts['word/footnotes.xml']='<w:footnotes xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:footnote w:id="1"><w:p><w:r><w:t>Parent note</w:t></w:r></w:p></w:footnote><w:footnote w:id="2"><w:p><w:r><w:t>Nested note</w:t></w:r></w:p></w:footnote><w:footnote w:id="4"><w:p><w:r><w:t>Unreferenced</w:t></w:r></w:p></w:footnote></w:footnotes>';
        $path=$this->package('docx',$parts);$sha=hash_file('sha256',$path);
        $legacy=$this->read($path);$r=(new OfficeDocumentEvidence)->read($path,$sha,true);
        self::assertSame(array_column($legacy['fragments'],'text'),array_column($r['fragments'],'text'));
        self::assertArrayNotHasKey('footnote_review',$legacy);
        self::assertSame(['1','3'],$r['fragments'][0]['footnote_reference_ids']);
        self::assertSame(['2'],$r['fragments'][1]['footnote_reference_ids']);
        $notes=array_column($r['footnote_review']['notes'],null,'id');
        self::assertCount(3,$notes);
        self::assertSame([$r['fragments'][0]['locator']],$notes[1]['reference_locators']);
        self::assertSame([$r['fragments'][1]['locator']],$notes[2]['reference_locators']);
        self::assertSame('UNRESOLVED_REFERENCE',$notes[3]['state']);
        self::assertSame('Nested note',$notes[2]['text']);
        self::assertSame('NOT_ESTABLISHED',$notes[2]['semantic_scope']);
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->read('NOTES',$path,$sha,null,true);
        self::assertSame($r['footnote_review'],$c['coverage']['footnote_review']);
        self::assertSame(0,$c['numeric_admission']);
        self::assertSame('DENIED',$c['production_admission']);
        $r['footnote_review']['notes'][0]['reference_locators']=[$r['fragments'][1]['locator']];
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_FOOTNOTE_HOLD');
        (new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('NOTES',$r);
    }

    public function test_footnote_external_relation_holds():void
    {
        $parts=$this->wordParts();
        $parts['word/document.xml']=str_replace('<w:t>Target</w:t>','<w:t>Target</w:t><w:footnoteReference w:id="1"/>',$parts['word/document.xml']);
        $parts['word/_rels/document.xml.rels']='<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footnotes" Target="https://example.invalid/footnotes.xml" TargetMode="External"/></Relationships>';
        $parts['word/footnotes.xml']='<w:footnotes xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>';
        $path=$this->package('docx',$parts);
        $this->expectExceptionMessage('PI_OFFICE_FOOTNOTE_RELATION_HOLD');
        (new OfficeDocumentEvidence)->read($path,hash_file('sha256',$path),true);
    }

}
