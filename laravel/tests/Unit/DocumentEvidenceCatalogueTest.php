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
    public function test_full_pdf_inventory_preserves_every_line_including_blank_and_nonmarkers():void
    {
        $text="BAB I\r\n  Landasan Hukum  \r\n\r\nAnggaran Rp 26.322.421.857\r\n\f\f";
        $i=(new FullDocumentInventory)->inventory($text,2,true)+['source_sha256'=>str_repeat('B',64)];
        $s=new DocumentEvidenceCatalogue;$c=$s->fromInventory('PDF-01',$i);
        self::assertSame(6,$c['fragment_count']);
        self::assertSame(6,$c['coverage']['native_line_count']);
        self::assertSame(0,$c['coverage']['omitted_native_lines']);
        self::assertSame('ALL_NATIVE_TEXT_LINES',$c['coverage']['scope']);
        self::assertSame(['BAB I','  Landasan Hukum  ','','Anggaran Rp 26.322.421.857','',''],array_column($c['records'],'text'));
        self::assertSame('CHAPTER',$c['records'][0]['metadata']['marker_kind']);
        self::assertNull($c['records'][1]['metadata']['marker_kind']);
        self::assertSame(1,$s->search($c,'26.322.421.857')['match_count']);
        self::assertSame('pdf#page=1/line=4',$s->search($c,'Anggaran')['records'][0]['locator']);
        self::assertSame(strtoupper(hash('sha256','  Landasan Hukum  ')),$c['records'][1]['text_sha256']);
        $legacy=(new FullDocumentInventory)->inventory($text,2);
        self::assertSame($legacy['marker_counts'],$i['marker_counts']);
        self::assertSame($legacy['pages'][0]['markers'],$i['pages'][0]['markers']);
    }

    public function test_full_pdf_inventory_rejects_missing_line():void
    {
        $i=(new FullDocumentInventory)->inventory("BAB I\nOther line\f",1,true)+['source_sha256'=>str_repeat('B',64)];
        array_pop($i['pages'][0]['lines']);
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_LINE_DENOMINATOR_HOLD');
        (new DocumentEvidenceCatalogue)->fromInventory('PDF-01',$i);
    }

    public function test_full_pdf_inventory_rejects_modified_line():void
    {
        $i=(new FullDocumentInventory)->inventory("BAB I\nOther line\f",1,true)+['source_sha256'=>str_repeat('B',64)];
        $i['pages'][0]['lines'][1]['text']='Altered';
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_LINE_INTEGRITY_HOLD');
        (new DocumentEvidenceCatalogue)->fromInventory('PDF-01',$i);
    }

    public function test_full_pdf_inventory_holds_instead_of_truncating_oversize_line():void
    {
        $this->expectExceptionMessage('PI_RDI_FULL_LINE_LIMIT_HOLD');
        (new FullDocumentInventory)->inventory(str_repeat('a',65537)."\f",1,true);
    }


    private function localDocument(string $format,string $body,callable $check):void
    {
        $base=tempnam(sys_get_temp_dir(),'pi-delimited-');
        if($base===false){self::fail('temporary file unavailable');}
        $path=$base.'.'.$format;
        try{
            self::assertTrue(rename($base,$path));self::assertSame(strlen($body),file_put_contents($path,$body));
            $check($path,strtoupper(hash('sha256',$body)));
        }finally{if(is_file($path))unlink($path);if(is_file($base))unlink($base);}
    }

    public function test_delimited_catalogue_preserves_raw_cells_and_ragged_rows():void
    {
        $body="\xEF\xBB\xBFkode,nilai,catatan\r\n001,\"1.000,50\",\"dua\r\nbaris\"\r\n,,=1+2\r\n\r\n";
        $this->localDocument('csv',$body,function(string $path,string $sha):void{
            $s=new DocumentEvidenceCatalogue;$c=$s->read('CSV-01',$path,$sha);
            self::assertSame('UTF-8-BOM',$c['coverage']['encoding']);
            self::assertSame([3,3,3,1],$c['coverage']['row_widths']);
            self::assertTrue($c['coverage']['ragged_rows']);
            self::assertSame(10,$c['fragment_count']);
            self::assertSame(['kode','nilai','catatan','001','1.000,50',"dua\r\nbaris",'','','=1+2',''],array_column($c['records'],'text'));
            self::assertSame('csv#row=2/column=2',$c['records'][4]['locator']);
            self::assertSame($sha,$c['records'][4]['source_sha256']);
            self::assertTrue($c['records'][6]['metadata']['blank']);
            self::assertSame(1,$s->search($c,'1.000,50')['match_count']);
            self::assertSame(0,$c['numeric_admission']);self::assertSame('DENIED',$c['production_admission']);
        });
    }

    public function test_delimited_tsv_and_utf16_bom():void
    {
        $body="\xFF\xFE".mb_convert_encoding("kode\turaian\r\n0001\tPendidikan\r\n",'UTF-16LE','UTF-8');
        $this->localDocument('tsv',$body,function(string $path,string $sha):void{
            $c=(new DocumentEvidenceCatalogue)->read('TSV-01',$path,$sha);
            self::assertSame('UTF-16LE',$c['coverage']['encoding']);
            self::assertSame(['kode','uraian','0001','Pendidikan'],array_column($c['records'],'text'));
        });
    }

    public function test_delimited_malformed_quote_holds():void
    {
        $this->localDocument('csv',"kode,nilai\n001,\"unclosed\n",function(string $path,string $sha):void{
            $this->expectExceptionMessage('PI_DOC_DELIMITED_RECORD_HOLD');
            (new DocumentEvidenceCatalogue)->read('CSV-01',$path,$sha);
        });
    }

    public function test_delimited_wrong_hash_holds():void
    {
        $this->localDocument('csv',"kode,nilai\n",function(string $path,string $sha):void{
            $this->expectExceptionMessage('PI_DOC_DELIMITED_SOURCE_PIN_HOLD');
            (new DocumentEvidenceCatalogue)->read('CSV-01',$path,str_repeat('0',64));
        });
    }

    public function test_delimited_missing_cell_holds():void
    {
        $hash=str_repeat('A',64);
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_DELIMITED_FRAGMENT_HOLD');
        (new DocumentEvidenceCatalogue)->fromInventory('CSV-01',[
            'schema'=>'PI_DELIMITED_EVIDENCE_INVENTORY_V1','format'=>'csv','source_sha256'=>$hash,
            'numeric_admission'=>0,'production_admission'=>'DENIED','encoding'=>'UTF-8',
            'row_widths'=>[2],'record_utf8_hashes'=>[$hash],'fragment_count'=>1,
            'fragments'=>[['locator'=>'csv#row=1/column=1','kind'=>'delimited_cell','text'=>'001',
                'text_sha256'=>strtoupper(hash('sha256','001')),'row'=>1,'column'=>1,'blank'=>false,
                'record_utf8_sha256'=>$hash]]]);
    }


    public function test_json_lexemes_preserve_duplicate_keys_and_exact_numbers():void
    {
        $body="\xEF\xBB\xBF".'{"kode":"001","nilai":12345678901234567890.050,"nilai":null,"text":"A\u0042","items":[]}';
        $this->localDocument('json',$body,function(string $path,string $sha):void{
            $s=new DocumentEvidenceCatalogue;$c=$s->read('JSON-01',$path,$sha);
            self::assertSame('ALL_JSON_LEXICAL_TOKENS',$c['coverage']['scope']);
            self::assertSame('json#byte=3',$c['records'][0]['locator']);
            self::assertSame(2,$s->search($c,'nilai')['match_count']);
            $n=array_values(array_filter($c['records'],fn($r)=>$r['kind']==='json_number'));
            self::assertSame('12345678901234567890.050',$n[0]['text']);
            self::assertSame(1,$s->search($c,'AB')['match_count']);
            self::assertSame(0,$c['numeric_admission']);
        });
    }

    public function test_invalid_json_is_held():void
    {
        $this->localDocument('json','{"kode":01}',function(string $path,string $sha):void{
            $this->expectExceptionMessage('PI_STRUCTURED_JSON_SYNTAX_HOLD');
            (new DocumentEvidenceCatalogue)->read('JSON-01',$path,$sha);
        });
    }

    public function test_xml_namespaces_attributes_and_mixed_text():void
    {
        $this->localDocument('xml','<r xmlns:p="urn:pi"><p:item id="001">A &amp; B<![CDATA[ C]]></p:item></r>',function(string $path,string $sha):void{
            $s=new DocumentEvidenceCatalogue;$c=$s->read('XML-01',$path,$sha);
            self::assertSame('PARSED_DOM_NODES_AND_ATTRIBUTES',$c['coverage']['scope']);
            $items=array_values(array_filter($c['records'],fn($r)=>$r['kind']==='dom_element'&&$r['text']==='p:item'));
            self::assertSame('urn:pi',$items[0]['metadata']['namespace']);
            self::assertSame(1,$s->search($c,'001')['match_count']);
            self::assertSame(1,$s->search($c,'A & B')['match_count']);
            self::assertSame('DENIED',$c['production_admission']);
        });
    }

    public function test_xml_dtd_is_held_before_parser():void
    {
        $this->localDocument('xml','<!DOCTYPE r [<!ENTITY ext SYSTEM "file:///not-readable">]><r>&ext;</r>',function(string $path,string $sha):void{
            $this->expectExceptionMessage('PI_STRUCTURED_XML_UNSAFE_HOLD');
            (new DocumentEvidenceCatalogue)->read('XML-01',$path,$sha);
        });
    }

    public function test_html5_inert_dom_and_table_attributes():void
    {
        if(!class_exists(\Dom\HTMLDocument::class)){self::markTestSkipped('PHP HTML5 parser unavailable');}
        $this->localDocument('html','<!doctype html><table><tr><td colspan="2">Pendidikan &amp; kesehatan</td></tr></table><script>throw 42</script>',function(string $path,string $sha):void{
            $s=new DocumentEvidenceCatalogue;$c=$s->read('HTML-01',$path,$sha);
            self::assertSame(1,$s->search($c,'Pendidikan')['match_count']);
            self::assertSame(1,$s->search($c,'throw 42')['match_count']);
            $attributes=array_values(array_filter($c['records'],fn($r)=>$r['kind']==='dom_attribute'&&$r['metadata']['node_name']==='colspan'));
            self::assertSame('2',$attributes[0]['text']);
            self::assertSame('NOT_EXECUTED',$c['coverage']['active_content']);
        });
    }


    private function ocrTsv(bool $words=true):string
    {
        return "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n"
            ."1\t1\t0\t0\t0\t0\t0\t0\t1000\t800\t-1\t\n"
            .($words?"5\t1\t1\t1\t1\t1\t20\t30\t40\t12\t91.123400\t001\n5\t1\t1\t1\t1\t2\t90\t30\t80\t12\t0.000000\t1.000,50\n":'');
    }
    public function test_visual_catalogue_preserves_page_raster_confidence_and_raw_values():void
    {
        $s=new DocumentEvidenceCatalogue;
        $i=(new \App\Services\Pi\Development\VisualDocumentEvidence)->parse($this->ocrTsv(),str_repeat('A',64),str_repeat('B',64),54,141,1000,800,'pdf');
        $c=$s->fromInventory('OCR-01',$i);
        self::assertSame(['001','1.000,50'],array_column($c['records'],'text'));
        self::assertSame('pdf#page=54/ocr-word=1',$c['records'][0]['locator']);
        self::assertSame([20,30,60,42],$c['records'][0]['metadata']['box']);
        self::assertSame('0.000000',$c['records'][1]['metadata']['ocr_confidence_raw']);
        self::assertSame('NOT_ASSESSED',$c['coverage']['ocr_accuracy']);
        self::assertSame(0,$c['numeric_admission']);self::assertSame('DENIED',$c['production_admission']);
    }
    public function test_visual_blank_raster_does_not_claim_ocr_success():void
    {
        $i=(new \App\Services\Pi\Development\VisualDocumentEvidence)->parse($this->ocrTsv(false),str_repeat('A',64),str_repeat('B',64),1,1,1000,800,'image');
        $c=(new DocumentEvidenceCatalogue)->fromInventory('OCR-01',$i);
        self::assertSame(0,$c['fragment_count']);
        self::assertSame('OCR_NO_WORDS_REVIEW_REQUIRED',$c['coverage']['state']);
    }
    public function test_visual_outside_raster_box_holds():void
    {
        $tsv=str_replace("90\t30\t80\t12","990\t30\t80\t12",$this->ocrTsv());
        $this->expectExceptionMessage('PI_VISUAL_TSV_WORD_HOLD');
        (new \App\Services\Pi\Development\VisualDocumentEvidence)->parse($tsv,str_repeat('A',64),str_repeat('B',64),1,1,1000,800,'image');
    }
    public function test_visual_wrong_source_hash_holds_before_executable_discovery():void
    {
        $this->localDocument('png','not a real image',function(string $path,string $sha):void{
            $this->expectExceptionMessage('PI_VISUAL_SOURCE_PIN_HOLD');
            (new DocumentEvidenceCatalogue)->readVisual('OCR-01',$path,str_repeat('0',64));
        });
    }


    public function test_raster_table_preserves_boundary_words_and_explicit_semantic_holds():void
    {
        $tsv="level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n"
            ."1\t1\t0\t0\t0\t0\t0\t0\t1000\t800\t-1\t\n";
        foreach([[20,20,90,'Indikator'],[350,20,100,'Target'],[460,20,60,'2026'],[20,260,100,'Dokumen'],[350,260,30,'0'],[390,260,100,'Laporan'],[590,260,30,'-'],[290,500,30,'cross']] as $k=>[$x,$y,$w,$text])
            $tsv.="5\t1\t1\t1\t1\t".($k+1)."\t$x\t$y\t$w\t20\t99.0\t$text\n";
        $s=new \App\Services\Pi\Development\VisualDocumentEvidence;
        $i=$s->parse($tsv,str_repeat('A',64),str_repeat('B',64),1,1,1000,800,'image',true);
        $i['grid_observation']=['state'=>'CLOSED_RECTANGULAR_GRID_CANDIDATE','raster_sha256'=>str_repeat('B',64),
            'width'=>1000,'height'=>800,'x_edges'=>[10,300,580,900],'y_edges'=>[10,200,700]];
        $r=$s->reconstructGrid($i);
        self::assertSame(7,$r['mapped_words']);self::assertSame(1,$r['held_words']);
        $i['grid_observation']['coverage']='FULL_CONNECTED_COMPONENT';
        self::assertSame($r['cells'],$s->reconstructGrid($i)['cells']);
        $i['grid_observation']['coverage']='OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD';
        $partial=$s->reconstructGrid($i);
        self::assertSame('UNQUALIFIED_REMAINDER',$partial['outside_subframe']);
        self::assertSame($r['cells'],$partial['cells']);
        unset($i['grid_observation']['coverage']);
        self::assertSame($r,$s->reconstructGrid($i));
        self::assertSame('0 Laporan',$r['cells'][4]['text']);
        $gridCatalogue=(new DocumentEvidenceCatalogue)->fromInventory('RASTER-TABLE',$i);
        self::assertSame('image#page=1/ocr-grid-word=1',$gridCatalogue['records'][0]['locator']);
        $standard=(new DocumentEvidenceCatalogue)->fromInventory('RASTER-TABLE',$s->parse($tsv,str_repeat('A',64),str_repeat('B',64),1,1,1000,800,'image'));
        self::assertNotSame($standard['records'][0]['evidence_id'],$gridCatalogue['records'][0]['evidence_id']);
        self::assertSame('NO_OCR_WORDS_UNVERIFIED',$r['cells'][2]['state']);
        $b=(new \App\Services\Pi\Development\PlanningHeaderColumnEvidence)->bindRasterTable($r,$i);
        self::assertSame('TARGET',$b['relations'][0]['role_candidate']);
        self::assertSame(2026,$b['relations'][0]['year_candidate']);
        self::assertSame('LAPORAN',$b['relations'][0]['unit_candidate']);
        self::assertSame('EXPLICIT_ZERO_WITH_UNIT_LEXEME',$b['relations'][0]['value_state']);
        self::assertSame('DASH_MEANING_UNRESOLVED',$b['relations'][1]['value_state']);
        self::assertSame(0,$b['numeric_admission']);
        $i['grid_observation']['raster_sha256']=str_repeat('C',64);
        $this->expectExceptionMessage('PI_RASTER_GRID_PIN_HOLD');$s->reconstructGrid($i);
    }


    public function test_raster_header_realisasi_without_tahun_binds_explicit_year_and_unit():void
    {
        $header='Realisasi 2025';$id=str_repeat('C',64);
        $b=(new \App\Services\Pi\Development\PlanningHeaderColumnEvidence)->bindVectorCell(
            ['column'=>2,'column_end'=>2,'text'=>'10 Laporan','word_ids'=>[str_repeat('D',64)]],
            [['column'=>2,'column_end'=>2,'text'=>$header,'word_ids'=>[$id]]],
            [['evidence_id'=>$id,'text'=>$header,'text_sha256'=>strtoupper(hash('sha256',$header))]]);
        self::assertSame('REALISASI',$b['role_candidate']);self::assertSame(2025,$b['year_candidate']);
        self::assertSame('LAPORAN',$b['unit_candidate']);self::assertSame('EXPLICIT_HEADER_CONTEXT_CANDIDATE',$b['state']);
        self::assertNull($b['numeric_value']);
    }


    public function test_raster_grid_partition_rejects_overlap_and_preserves_merged_header():void
    {
        $s=new \App\Services\Pi\Development\VisualDocumentEvidence;
        $i=$s->parse($this->ocrTsv(),str_repeat('A',64),str_repeat('B',64),1,1,1000,800,'image',true);
        $i['grid_observation']=['state'=>'CLOSED_RECTANGULAR_GRID_CANDIDATE','raster_sha256'=>str_repeat('B',64),
            'width'=>1000,'height'=>800,'x_edges'=>[10,300,580,900],'y_edges'=>[10,200,700],
            'cell_rectangles'=>[['row'=>1,'row_end'=>1,'column'=>1,'column_end'=>2],
                ['row'=>1,'row_end'=>2,'column'=>3,'column_end'=>3],
                ['row'=>2,'row_end'=>2,'column'=>1,'column_end'=>1],
                ['row'=>2,'row_end'=>2,'column'=>2,'column_end'=>2]]];
        $r=$s->reconstructGrid($i);
        self::assertCount(4,$r['cells']);self::assertSame(2,$r['cells'][0]['column_end']);
        self::assertSame('001 1.000,50',$r['cells'][0]['text']);self::assertSame(2,$r['mapped_words']);
        $i['grid_observation']['cell_rectangles'][2]['column_end']=2;
        $this->expectExceptionMessage('PI_RASTER_GRID_PARTITION_HOLD');$s->reconstructGrid($i);
    }


    public function test_structured_semantic_csv_and_html_exact_reference_and_negative_controls():void
    {
        $fixtures=[
            'csv'=>"Indikator,Target 2026,Realisasi 2025\nDokumen,12 Laporan,10 Laporan\nPaket,0 Paket,-\n",
            'html'=>'<table><tr><th>Indikator</th><th>Target 2026</th><th>Realisasi 2025</th></tr><tr><td>Dokumen</td><td>12 Laporan</td><td>10 Laporan</td></tr><tr><td>Paket</td><td>0 Paket</td><td>-</td></tr></table>'];
        foreach($fixtures as $format=>$raw)$this->localDocument($format,$raw,function(string $path,string $sha)use($format):void{
            $s=new \App\Services\Pi\Development\PlanningHeaderColumnEvidence;
            $r=$s->readStructuredTables('SEM-01',$path,$sha);
            self::assertCount(4,$r['relations']);
            $prefix=$format==='html'?'html#table=1/row=':'csv#row=';
            $loc=static fn($row,$col)=>$prefix.$row.'/column='.$col;
            $expected=[];
            foreach([[2,2,'Dokumen','12 Laporan','TARGET',2026,'LAPORAN','NONEMPTY_RAW','EXPLICIT_HEADER_CONTEXT_CANDIDATE'],
                [2,3,'Dokumen','10 Laporan','REALISASI',2025,'LAPORAN','NONEMPTY_RAW','EXPLICIT_HEADER_CONTEXT_CANDIDATE'],
                [3,2,'Paket','0 Paket','TARGET',2026,'PAKET','EXPLICIT_ZERO_WITH_UNIT_LEXEME','EXPLICIT_HEADER_CONTEXT_CANDIDATE'],
                [3,3,'Paket','-','REALISASI',2025,null,'DASH_MEANING_UNRESOLVED','CONTEXT_OR_VALUE_HOLD']] as [$row,$col,$indicator,$value,$role,$year,$unit,$vs,$state]){
                $expected[]=['value_locator'=>$loc($row,$col),'expectation'=>'PRESENT','indicator_locator'=>$loc($row,1),
                    'indicator_raw'=>$indicator,'raw'=>$value,'role_candidate'=>$role,'year_candidate'=>$year,
                    'unit_candidate'=>$unit,'value_state'=>$vs,'state'=>$state];
            }
            $expected[]=['value_locator'=>$loc(9,9),'expectation'=>'ABSENT'];
            $ref=['source_sha256'=>$r['source_sha256'],'document_id'=>'SEM-01','scope'=>'COMPLETE_DECLARED_SCOPE',
                'reference_kind'=>'SYNTHETIC_FIXTURE','expected'=>$expected];
            $bench=new DocumentEvidenceBenchmark;$score=$bench->evaluateStructuredRelations($r,$ref);
            self::assertSame(4,$score['counts']['exact']);self::assertSame(1,$score['counts']['negative_correct']);
            self::assertTrue($score['complete_scope_pass']);
            $ref['expected'][0]['year_candidate']=2027;
            self::assertSame(1,$bench->evaluateStructuredRelations($r,$ref)['counts']['mismatch']);
            self::assertSame(0,$r['numeric_admission']);
        });
    }


    public function test_target_pair_header_confusable_and_numeric_conflict_remain_evidenced():void
    {
        $sha=str_repeat('A',64);$raster=str_repeat('B',64);$n=0;
        $cell=static function($r,$c,$ce,$text,$whole='')use(&$n):array{
            return ['row'=>$r,'row_end'=>$r,'column'=>$c,'column_end'=>$ce,'text'=>$text,'word_ids'=>[$text.':'.(++$n)],
                'whole_page_text'=>$whole,'whole_page_word_ids'=>$whole!==''?[$whole.':'.(++$n)]:[]];
        };
        $cells=[$cell(1,4,5,'Target'),$cell(2,4,4,'Satuan'),$cell(2,5,5,'Jumiah'),
            $cell(3,1,1,'(1'),$cell(3,2,2,'(2)'),$cell(3,3,3,'{3)'),$cell(3,4,5,'td'),
            $cell(4,4,4,'Dokumen'),$cell(4,5,5,'4','4'),$cell(5,4,4,'Indeks'),$cell(5,5,5,'4.5','45')];
        $base=['source_sha256'=>$sha,'page'=>83,'ocr_input_raster_sha256'=>$raster,'rows'=>5];
        $view=['state'=>'ALTERNATE_CANDIDATES_ONLY','source_sha256'=>$sha,'page'=>83,'input_sha256'=>$raster,'cells'=>$cells];
        $s=new \App\Services\Pi\Development\PlanningHeaderColumnEvidence;
        $r=$s->bindTargetPairs($view,$base);
        self::assertSame('BOUNDED_OCR_I_L_CONFUSABLE_HEADER_CANDIDATE',$r['header_binding']['quantity']['state']);
        self::assertSame(3,$r['numbering_band']['row']);self::assertCount(2,$r['pairs']);
        self::assertSame('4',$r['pairs'][0]['raw']);self::assertSame('AGREEMENT',$r['pairs'][0]['value_view']);
        self::assertSame('CONFLICT_HOLD',$r['pairs'][1]['value_view']);self::assertNull($r['pairs'][1]['raw']);
        self::assertSame(0,$r['numeric_admission']);
    }


    public function test_explicit_unit_column_baseline_target_and_unrelated_column():void
    {
        $raw='<table><tr><th>No</th><th>Indikator</th><th>Satuan</th><th>Baseline 2024</th><th>Target 2025</th><th>Capaian</th></tr>'
            .'<tr><td>1</td><td>Indeks Pendidikan</td><td>Indeks</td><td>0,59</td><td>0,60</td><td>100</td></tr></table>';
        $this->localDocument('html',$raw,function(string $path,string $sha):void{
            $r=(new \App\Services\Pi\Development\PlanningHeaderColumnEvidence)->readStructuredTables('SEM',$path,$sha);
            self::assertCount(2,$r['relations']);
            self::assertSame(['BASELINE','TARGET'],array_column($r['relations'],'role_candidate'));
            self::assertSame([2024,2025],array_column($r['relations'],'year_candidate'));
            self::assertSame(['INDEKS','INDEKS'],array_column($r['relations'],'unit_candidate'));
            self::assertSame(['0,59','0,60'],array_column($r['relations'],'raw'));
            self::assertSame(['Indeks Pendidikan','Indeks Pendidikan'],array_column($r['relations'],'indicator_raw'));
            self::assertSame([null,null],array_column($r['relations'],'numeric_value'));
        });
    }
    public function test_raster_replay_exact_and_tamper_hold():void
    {
        $root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'pi-replay-test-'.bin2hex(random_bytes(8));
        mkdir($root,0700);$source=$root.DIRECTORY_SEPARATOR.'source.png';file_put_contents($source,'synthetic source identity');
        try{
            $sha=strtoupper(hash_file('sha256',$source));
            $v=new \App\Services\Pi\Development\VisualDocumentEvidence;
            $i=$v->parse($this->ocrTsv(),$sha,str_repeat('B',64),1,1,1000,800,'image',true);
            $i['grid_observation']=['state'=>'GRID_UNIQUE_CLOSED_FRAME_HOLD'];
            $s=new \App\Services\Pi\Development\DocumentEvidenceReplay;
            $r=$s->persist($root,$source,$i);
            self::assertSame('PERSISTED_REPLAY_MATCH',$r['state']);
            self::assertSame($r,$s->persist($root,$source,$i));
            $a=$s->replay($root,$source,$r['bundle_id']);
            self::assertSame(2,$a['whole_page_fragments']);self::assertSame(2,$a['held_words']);
            self::assertSame('REPLAY_MATCH',$a['state']);
            file_put_contents($root.DIRECTORY_SEPARATOR.$r['bundle_id'].'.json','tampered');
            $this->expectExceptionMessage('PI_REPLAY_BUNDLE_HASH_HOLD');
            $s->replay($root,$source,$r['bundle_id']);
        }finally{foreach(glob($root.DIRECTORY_SEPARATOR.'*') as $file)unlink($file);rmdir($root);}
    }


    public function test_html_isolated_table_recovery_and_inline_percent_with_category_hold():void
    {
        $html='<table><tr><td><input></td></tr></table><table><tr><th>No</th><th>Indikator Kinerja</th><th>Target 2025</th><th>Realisasi 2025</th><th>Capaian 2025</th></tr>'
            .'<tr><td>1</td><td>Persentase Layanan</td><td>100%</td><td>90%</td><td>90%</td></tr>'
            .'<tr><td>2</td><td>Indeks Mutu</td><td>B (88)</td><td>A (90)</td><td>102%</td></tr></table>';
        $this->localDocument('html',$html,function(string $path,string $sha):void{
            $s=new \App\Services\Pi\Development\PlanningHeaderColumnEvidence;
            $strict=$s->readStructuredTables('SEM',$path,$sha);
            self::assertSame('ACQUISITION_HOLD',$strict['state']);
            $r=$s->readStructuredTables('SEM',$path,$sha,true);
            self::assertCount(1,$r['acquisition_table_holds']);
            self::assertSame('html#table=1',$r['acquisition_table_holds'][0]['table_locator']);
            self::assertCount(4,$r['relations']);
            self::assertSame(['%','%',null,null],array_column($r['relations'],'unit_candidate'));
            self::assertSame(['EXPLICIT_HEADER_CONTEXT_CANDIDATE','EXPLICIT_HEADER_CONTEXT_CANDIDATE','CONTEXT_OR_VALUE_HOLD','CONTEXT_OR_VALUE_HOLD'],array_column($r['relations'],'state'));
            self::assertSame(['TARGET','REALISASI','TARGET','REALISASI'],array_column($r['relations'],'role_candidate'));
            self::assertSame([2025,2025,2025,2025],array_column($r['relations'],'year_candidate'));
            self::assertSame('html#table=2/row=2/column=3',$r['relations'][0]['value_locator']);
            self::assertSame(0,$r['numeric_admission']);
        });
    }

}
