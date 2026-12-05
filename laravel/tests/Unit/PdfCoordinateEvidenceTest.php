<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\PdfCoordinateEvidence;
use App\Services\Pi\Development\PdfNumberedTableGeometry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PdfCoordinateEvidenceTest extends TestCase
{
    private const SHA='AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private function word(string $text,float $x,float $y,float $w=6):string
    {
        return '<word xMin="'.$x.'" yMin="'.$y.'" xMax="'.($x+$w).'" yMax="'.($y+5).'">'.htmlspecialchars($text,ENT_XML1,'UTF-8').'</word>';
    }
    private function xml(array $lines,bool $blank=false):string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><body><doc><page width="900" height="600"><flow><block>'.implode('',array_map(fn($s)=>'<line>'.$s.'</line>',$lines)).'</block></flow></page>'.($blank?'<page width="600" height="900"/>':'').'</doc></body></html>';
    }
    private function header():string
    {
        $s='';
        for($i=1;$i<=17;$i++)$s.=$this->word((string)$i,25+($i-1)*50,20);
        return $s;
    }
    public function test_geometry_preserves_page_and_word_denominators_and_flags_blank_pages():void
    {
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20)],true),self::SHA,2);
        self::assertSame(2,$r['physical_pages']);
        self::assertSame(1,$r['word_count']);
        self::assertSame('LANDSCAPE',$r['pages'][0]['orientation']);
        self::assertSame('OCR_REQUIRED',$r['pages'][1]['state']);
        self::assertSame('pdf#page=1/word=1',$r['pages'][0]['words'][0]['locator']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_page_count_mismatch_is_rejected():void
    {
        $this->expectExceptionMessage('PI_COORD_PAGE_COUNT_HOLD');
        (new PdfCoordinateEvidence)->parse($this->xml([]),self::SHA,2);
    }
    public function test_outside_page_box_is_rejected():void
    {
        $this->expectExceptionMessage('PI_COORD_BOX_HOLD');
        (new PdfCoordinateEvidence)->parse($this->xml([$this->word('X',899,20,5)]),self::SHA,1);
    }
    public function test_xml_external_entity_is_rejected():void
    {
        $this->expectExceptionMessage('PI_COORD_XML_HOLD');
        (new PdfCoordinateEvidence)->parse('<!DOCTYPE html [<!ENTITY ext SYSTEM "file:///etc/passwd">]><html>&ext;</html>',self::SHA,1);
    }
    public function test_duplicate_boxes_hold_geometry():void
    {
        $w=$this->word('Pagu',30,20);
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$w.$w]),self::SHA,1);
        self::assertSame(1,$r['pages'][0]['exact_duplicate_box_count']);
        self::assertSame('OVERLAP_REVIEW_REQUIRED',$r['pages'][0]['state']);
        $g=(new PdfNumberedTableGeometry)->reconstruct($r);
        self::assertSame(0,$g['mapped_words']);
        self::assertSame(2,$g['held_words']);
    }
    public function test_numbered_header_recovers_code_anchored_band_independently_of_reading_order():void
    {
        $raw=$this->xml([$this->word('22.392.675,00',413,45,29),$this->header(),$this->word('1.06.01',65,45,22),$this->word('0,00',765,45,12),$this->word('melintasi',445,45,20)]);
        $r=(new PdfCoordinateEvidence)->parse($raw,self::SHA,1);
        $g=(new PdfNumberedTableGeometry)->reconstruct($r);
        self::assertSame(21,$g['word_count']);
        self::assertSame(3,$g['mapped_words']);
        self::assertSame(18,$g['held_words']);
        $band=$g['pages'][0]['bands'][0];
        self::assertSame('1.06.01',$band['code']);
        self::assertSame([2,9,16],array_column($band['cells'],'column'));
        self::assertSame(['1.06.01','22.392.675,00','0,00'],array_column($band['cells'],'text'));
        self::assertCount(1,$band['unassigned_word_ids']);
        self::assertSame('NOT_PERFORMED',$g['semantic_binding']);
        self::assertSame('DENIED',$g['production_admission']);
    }
    public function test_repeated_numbered_header_abstains_instead_of_guessing_table_scope():void
    {
        $header='';
        for($i=1;$i<=17;$i++)$header.=$this->word((string)$i,25+($i-1)*50,60);
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$this->header(),$header]),self::SHA,1);
        $g=(new PdfNumberedTableGeometry)->reconstruct($r);
        self::assertSame('NO_UNIQUE_17_COLUMN_HEADER',$g['pages'][0]['reason']);
        self::assertSame(34,$g['held_words']);
    }
    public function test_tampered_word_is_rejected():void
    {
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20)]),self::SHA,1);
        $r['pages'][0]['words'][0]['text']='Anggaran';
        $this->expectExceptionMessage('PI_GEOMETRY_WORD_HOLD');
        (new PdfNumberedTableGeometry)->reconstruct($r);
    }

    public function test_vector_recovery_uses_real_cell_boundaries_and_multiline_rows():void
    {
        $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 900 600">';
        $rect=static fn($l,$t,$r,$b)=>'<path stroke="black" d="M '.$l.' '.$t.' L '.$r.' '.$t.' L '.$r.' '.$b.' L '.$l.' '.$b.' Z"/>';
        $header='';$body='';
        for($i=1;$i<=17;$i++){
            $x=5+($i-1)*50;
            $svg.=$rect($x,15,$x+50,30).$rect($x,30,$x+50,90);
            $header.=$this->word((string)$i,$x+15,20);
        }
        $body.=$this->word('1.06.01',57,35,40).$this->word('22.392.675,00',407,65,40).$this->word('0,00',757,50,20);
        $svg.='</svg>';
        $g=(new PdfCoordinateEvidence)->parse($this->xml([$header,$body]),self::SHA,1);
        $p=$g['pages'][0];
        $grid=(new \App\Services\Pi\Development\PdfVectorGridEvidence)->parse($svg,$p);
        self::assertCount(34,$grid['rectangles']);
        $r=(new \App\Services\Pi\Development\PdfVectorTableGeometry)->reconstruct($p,$grid);
        self::assertSame('POSITION_CANDIDATE',$r['state']);
        self::assertSame(3,$r['mapped_words']);
        self::assertSame(17,$r['held_words']);
        self::assertSame('1.06.01',$r['bands'][0]['code']);
        self::assertSame('22.392.675,00',$r['bands'][0]['cells'][8]['text']);
        self::assertSame('0,00',$r['bands'][0]['cells'][15]['text']);
    }

    public function test_vector_rejects_mismatched_coordinate_frame():void
    {
        $this->expectExceptionMessage('PI_VECTOR_FRAME_HOLD');
        (new \App\Services\Pi\Development\PdfVectorGridEvidence)->parse('<svg viewBox="0 0 800 600"/>',['width'=>900,'height'=>600]);
    }

    public function test_vector_applies_vertical_flip_and_ignores_diagonal_paths():void
    {
        $svg='<svg viewBox="0 0 900 600"><path stroke="black" transform="matrix(1, 0, 0, -1, 0, 600)" d="M 10 100 L 30 100 L 30 120 L 10 120 Z M 10 100 "/><path stroke="black" d="M 10 10 L 30 30 L 30 10 L 10 30 Z"/></svg>';
        $r=(new \App\Services\Pi\Development\PdfVectorGridEvidence)->parse($svg,['width'=>900,'height'=>600]);
        self::assertCount(1,$r['rectangles']);
        self::assertSame([10.0,480.0,30.0,500.0],$r['rectangles'][0]['box']);
    }

    public function test_vector_split_code_preserves_fragments_and_rejects_unrelated_digits():void
    {
        $svg='<svg viewBox="0 0 900 600">';
        $rect=static fn($l,$t,$r,$b)=>'<path stroke="black" d="M '.$l.' '.$t.' L '.$r.' '.$t.' L '.$r.' '.$b.' L '.$l.' '.$b.' Z"/>';
        $head='';
        for($i=1;$i<=17;$i++){
            $x=5+($i-1)*50;
            $svg.=$rect($x,15,$x+50,30).$rect($x,30,$x+50,90).$rect($x,90,$x+50,150);
            $head.=$this->word((string)$i,$x+15,20);
        }
        $svg.='</svg>';
        $body=$this->word('1.06.01.',57,35,40).$this->word('2.01.',57,45,30).$this->word('0001',57,55,25)
            .$this->word('22.392.675,00',407,65,40)
            .$this->word('1.06.01.2.01.00',57,95,40).$this->word('02',57,105,15);
        $g=(new PdfCoordinateEvidence)->parse($this->xml([$head,$body]),self::SHA,1);
        $p=$g['pages'][0];
        $grid=(new \App\Services\Pi\Development\PdfVectorGridEvidence)->parse($svg,$p);
        $r=(new \App\Services\Pi\Development\PdfVectorTableGeometry)->reconstruct($p,$grid);
        self::assertCount(1,$r['bands']);
        self::assertSame('1.06.01.2.01.0001',$r['bands'][0]['code']);
        self::assertCount(3,$r['bands'][0]['code_word_ids']);
        self::assertSame('1.06.01. 2.01. 0001',$r['bands'][0]['cells'][1]['raw_text']);
        self::assertSame(4,$r['mapped_words']);
        self::assertSame($g['word_count']-4,$r['held_words']);
    }

    public function test_vertical_subcell_recovery_requires_unique_containment_and_no_competing_amount():void
    {
        $rect=static fn($l,$t,$r,$b)=>'<path stroke="black" d="M '.$l.' '.$t.' L '.$r.' '.$t.' L '.$r.' '.$b.' L '.$l.' '.$b.' Z"/>';
        $svg='<svg viewBox="0 0 900 600">';$head='';
        for($i=1;$i<=17;$i++){
            $x=5+($i-1)*50;
            $svg.=$rect($x,15,$x+50,30);
            $head.=$this->word((string)$i,$x+15,20);
        }
        $svg.=$rect(55,30,105,90).$rect(55,90,105,150)
            .$rect(405,40,455,60).$rect(405,100,455,120).$rect(405,125,455,145)
            .$rect(755,70,805,110).'</svg>';
        $body=$this->word('1.06.01.2.01.0001',57,35,40)
            .$this->word('1.06.01.2.01.0002',57,95,40)
            .$this->word('22.392.675,00',407,45,40)
            .$this->word('100,00',407,105,30)
            .$this->word('200,00',407,130,30)
            .$this->word('300,00',757,75,30);
        $g=(new PdfCoordinateEvidence)->parse($this->xml([$head,$body]),self::SHA,1);
        $p=$g['pages'][0];
        $grid=(new \App\Services\Pi\Development\PdfVectorGridEvidence)->parse($svg,$p);
        $r=(new \App\Services\Pi\Development\PdfVectorTableGeometry)->reconstruct($p,$grid);
        self::assertSame(3,$r['mapped_words']);
        self::assertSame(1,$r['vertical_recovered_words']);
        self::assertSame(3,$r['vertical_held_cells']);
        self::assertSame('22.392.675,00',$r['bands'][0]['cells'][1]['text']);
        self::assertSame('UNIQUE_CONTAINED_INTERVAL',$r['bands'][0]['cells'][1]['row_binding']);
        self::assertSame('NOT_ASSESSED',$r['bands'][0]['cells'][1]['semantic_binding']);
        self::assertCount(1,$r['bands'][1]['cells']);
        self::assertSame($g['word_count'],$r['mapped_words']+$r['held_words']);
        self::assertSame($g['word_count'],array_sum($r['word_diagnostic_counts']));
        self::assertSame(3,$r['word_diagnostic_counts']['MAPPED']);
        self::assertSame(2,$r['word_diagnostic_counts']['UNRESOLVED_SINGLE_INTERVAL']);
        self::assertSame(1,$r['word_diagnostic_counts']['MULTIPLE_CODE_INTERVALS']);
        self::assertCount(3,$r['unmapped_cells']);
        self::assertCount(4,$r['subactivity_budget_diagnostics']);
        self::assertSame(['MONEY_POSITION_CANDIDATE','UNBOUND_CELL_PRESENT','UNBOUND_CELL_PRESENT','UNBOUND_CELL_PRESENT'],array_column($r['subactivity_budget_diagnostics'],'state'));
        self::assertSame(['1.06.01.2.01.0001','1.06.01.2.01.0002'],$r['subactivity_budget_diagnostics'][1]['unbound_cells'][0]['candidate_codes']);

    }

    public function test_logical_continuation_recovers_adjacent_indicator_row_and_holds_unsafe_variants():void
    {
        $rect=static fn($l,$t,$r,$b)=>'<path stroke="black" d="M '.$l.' '.$t.' L '.$r.' '.$t.' L '.$r.' '.$b.' L '.$l.' '.$b.' Z"/>';
        foreach(['VALID','MERGED_TITLE','MERGED_FISCAL_TEXT','GAP','OCCUPIED','AMBIGUOUS_BLANK','NO_INDICATOR','COMPETING_BUDGET','MISSING_TITLE'] as $variant){
            $svg='<svg viewBox="0 0 900 600">';$head='';
            $top=$variant==='GAP'?62:60;
            for($i=1;$i<=17;$i++){
                $x=5+($i-1)*50;
                $svg.=$rect($x,15,$x+50,30).$rect($x,$top,$x+50,110).$rect($x,110,$x+50,150);
                if(!str_starts_with($variant,'MERGED_')||$i<=2)$svg.=$rect($x,30,$x+50,60);
                elseif($i===3)$svg.=$rect($x,30,855,60);
                $head.=$this->word((string)$i,$x+15,20);
            }
            $svg.='</svg>';
            $body=$this->word('1.06.01.2.01.0001',57,35,40).$this->word('1.06.01.2.01.0002',57,115,40)
                .$this->word('22.392.675,00',407,75,40).$this->word('0,00',757,75,20);
            if($variant!=='MISSING_TITLE')$body.=$this->word('Penyusunan',107,35,40);
            if($variant!=='NO_INDICATOR')$body.=$this->word('Jumlah',157,70,25).$this->word('Dokumen',157,80,30);
            if($variant==='OCCUPIED')$body.=$this->word('Kode',57,70,20);
            if($variant==='AMBIGUOUS_BLANK')$body.=$this->word('X',53,70,6);
            if(in_array($variant,['COMPETING_BUDGET','MERGED_FISCAL_TEXT'],true))$body.=$this->word('100,00',407,35,25);
            $g=(new PdfCoordinateEvidence)->parse($this->xml([$head,$body]),self::SHA,1);
            $p=$g['pages'][0];
            $grid=(new \App\Services\Pi\Development\PdfVectorGridEvidence)->parse($svg,$p);
            $r=(new \App\Services\Pi\Development\PdfVectorTableGeometry)->reconstruct($p,$grid);
            self::assertSame($g['word_count'],$r['mapped_words']+$r['held_words'],$variant);
            self::assertSame($g['word_count'],array_sum($r['word_diagnostic_counts']),$variant);
            self::assertSame(in_array($variant,['VALID','MERGED_TITLE'],true)?4:0,$r['logical_recovered_words'],$variant);
            if(in_array($variant,['VALID','MERGED_TITLE'],true)){
                self::assertCount(1,$r['logical_records']);
                self::assertSame('1.06.01.2.01.0001',$r['logical_records'][0]['code']);
                self::assertSame([4,9,16],$r['logical_records'][0]['columns']);
                $byKey=[];
                foreach($r['subactivity_budget_diagnostics'] as $d)$byKey[$d['code'].':'.$d['column']]=$d;
                self::assertCount(4,$byKey,$variant);
                $budget=$byKey['1.06.01.2.01.0001:9'];
                self::assertSame('MONEY_POSITION_CANDIDATE',$budget['state'],$variant);
                self::assertSame('22.392.675,00',$budget['bound_cells'][0]['text'],$variant);
                self::assertSame('ADJACENT_EMPTY_CODE_CONTINUATION',$budget['bound_cells'][0]['row_binding'],$variant);
                self::assertSame('MONEY_POSITION_CANDIDATE',$byKey['1.06.01.2.01.0001:16']['state'],$variant);
                self::assertSame('0,00',$byKey['1.06.01.2.01.0001:16']['bound_cells'][0]['text'],$variant);
                self::assertSame('NO_NONEMPTY_BOUND_CELL',$byKey['1.06.01.2.01.0002:9']['state'],$variant);
            }
        }
    }

    public function test_shared_catalogue_preserves_existing_geometry_identity_and_blank_page():void
    {
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20).$this->word('001',90,20)],true),self::SHA,2);
        $s=new \App\Services\Pi\Development\DocumentEvidenceCatalogue;
        $c=$s->fromInventory('GEO-01',$r);
        self::assertSame('NATIVE_WORD_GEOMETRY_ONLY',$c['coverage']['scope']);
        self::assertSame(2,$c['coverage']['physical_pages']);
        self::assertSame(1,$c['coverage']['pages_without_words']);
        self::assertSame('OCR_REQUIRED',$c['coverage']['pages'][1]['state']);
        self::assertSame($r['pages'][0]['words'][0]['evidence_id'],$c['records'][0]['evidence_id']);
        self::assertSame($r['pages'][0]['words'][0]['box'],$c['records'][0]['metadata']['box']);
        self::assertSame(['Pagu','001'],array_column($c['records'],'text'));
        self::assertSame(1,$s->search($c,'001')['match_count']);
        self::assertSame('DENIED',$c['production_admission']);
    }

    public function test_shared_catalogue_retains_duplicate_geometry_as_review_required():void
    {
        $w=$this->word('Pagu',30,20);
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$w.$w]),self::SHA,1);
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('GEO-01',$r);
        self::assertSame(2,$c['fragment_count']);
        self::assertSame(1,$c['coverage']['overlap_review_pages']);
        self::assertSame('OVERLAP_REVIEW_REQUIRED',$c['coverage']['pages'][0]['state']);
    }

    public function test_shared_catalogue_rejects_geometry_missing_line_mapping():void
    {
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20)]),self::SHA,1);
        $r['pages'][0]['lines']=[];
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_GEOMETRY_DENOMINATOR_HOLD');
        (new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('GEO-01',$r);
    }

    public function test_shared_catalogue_rejects_tampered_geometry_box():void
    {
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20)]),self::SHA,1);
        $r['pages'][0]['words'][0]['box'][2]=999;
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_GEOMETRY_BOX_HOLD');
        (new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('GEO-01',$r);
    }


    public function test_geometry_window_retains_absolute_page_ids_and_scope():void
    {
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20)],true),self::SHA,2,51,141);
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('GEO-01',$r);
        self::assertSame('pdf#page=51/word=1',$c['records'][0]['locator']);
        self::assertSame(51,$c['coverage']['first_page']);
        self::assertSame(52,$c['coverage']['last_page']);
        self::assertSame(141,$c['coverage']['document_physical_pages']);
        self::assertFalse($c['coverage']['complete_document_scope']);
        self::assertSame(52,$c['coverage']['pages'][1]['page']);
    }
    public function test_geometry_window_outside_document_holds():void
    {
        $this->expectExceptionMessage('PI_COORD_RANGE_HOLD');
        (new PdfCoordinateEvidence)->parse($this->xml([]),self::SHA,1,142,141);
    }
    public function test_geometry_window_mismatched_range_holds():void
    {
        $r=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20)]),self::SHA,1,51,141);
        $r['last_page']=52;
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_GEOMETRY_RANGE_HOLD');
        (new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('GEO-01',$r);
    }


    public function test_numbered_geometry_supports_absolute_page_window():void
    {
        $raw=$this->xml([$this->header(),$this->word('1.06.01',65,45,22)]);
        $r=(new PdfCoordinateEvidence)->parse($raw,self::SHA,1,51,141);
        $g=(new PdfNumberedTableGeometry)->reconstruct($r);
        self::assertSame(51,$g['pages'][0]['page']);
        self::assertSame(141,$g['document_physical_pages']);
        self::assertSame(1,$g['mapped_words']);
    }
    private function visualInventory(int $page,int $pages):array
    {
        $tsv="level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n"
            ."1\t1\t0\t0\t0\t0\t0\t0\t1000\t800\t-1\t\n"
            ."5\t1\t1\t1\t1\t1\t20\t30\t40\t12\t91.123400\t001\n";
        return (new \App\Services\Pi\Development\VisualDocumentEvidence)->parse($tsv,self::SHA,str_repeat('B',64),$page,$pages,1000,800,'pdf');
    }
    public function test_hybrid_window_preserves_separate_views_and_absolute_pages():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20)],true),self::SHA,2,51,141);
        $s=new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition;
        $calls=[];
        $r=iterator_to_array($s->composePdfPages('HYBRID',self::SHA,141,51,52,$g,2,[51],function(int $p)use(&$calls):array{
            $calls[]=$p;return $this->visualInventory($p,141);
        }),false);
        self::assertSame([51,52],$calls);
        self::assertSame(['DUAL_VIEW_RECONCILIATION_REQUIRED','OCR_CANDIDATE_ONLY'],array_column($r,'state'));
        self::assertSame('pdf#page=51/word=1',$r[0]['native_catalogue']['records'][0]['locator']);
        self::assertSame('pdf#page=51/ocr-word=1',$r[0]['ocr_catalogue']['records'][0]['locator']);
        self::assertSame(0,$r[1]['native_word_count']);
        self::assertSame('NOT_ASSESSED',$r[0]['cross_view_equivalence']);
        self::assertSame('DENIED',$r[1]['production_admission']);
    }
    public function test_hybrid_window_budget_and_missing_engine_remain_visible():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([],true),self::SHA,2,51,141);
        $s=new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition;
        $r=iterator_to_array($s->composePdfPages('HYBRID',self::SHA,141,51,52,$g,1,[],function(int $p):array{
            throw new RuntimeException('PI_VISUAL_TESSERACT_UNAVAILABLE_HOLD');
        }),false);
        self::assertSame(['OCR_EXECUTION_HOLD','OCR_BUDGET_HOLD'],array_column($r,'ocr_route'));
        self::assertSame(['REVIEW_REQUIRED','REVIEW_REQUIRED'],array_column($r,'state'));
    }
    public function test_hybrid_window_rejects_wrong_ocr_page():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([]),self::SHA,1,51,141);
        $s=new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition;
        $this->expectExceptionMessage('PI_NATIVE_WINDOW_OCR_SCOPE_HOLD');
        iterator_to_array($s->composePdfPages('HYBRID',self::SHA,141,51,51,$g,1,[],fn($p)=>$this->visualInventory(52,141)),false);
    }
    public function test_hybrid_window_rejects_tampered_native_denominator():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([$this->word('Pagu',30,20)],true),self::SHA,2,51,141);
        $g['word_count']=0;
        $s=new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition;
        $this->expectExceptionMessage('PI_NATIVE_WINDOW_DENOMINATOR_HOLD');
        iterator_to_array($s->composePdfPages('HYBRID',self::SHA,141,51,52,$g,0,[],fn($p)=>throw new RuntimeException('UNEXPECTED')),false);
    }


    public function test_cross_page_supplement_rejects_nonadjacent_pages():void
    {
        $s=new \App\Services\Pi\Development\PdfCrossPageContinuation;
        $r=$s->supplement(['page'=>51],['page'=>53],['page'=>51],['page'=>53]);
        self::assertSame(['state'=>'HOLD','reason'=>'PAGE_SEQUENCE'],$r);
    }
    public function test_cross_page_supplement_retains_hold_without_header():void
    {
        $s=new \App\Services\Pi\Development\PdfCrossPageContinuation;
        $r=$s->supplement(['page'=>51],['page'=>52],['page'=>51,'width'=>900,'height'=>600],['page'=>52,'width'=>900,'height'=>600]);
        self::assertSame(['state'=>'HOLD','reason'=>'FRAME_MISSING'],$r);
    }


    public function test_cross_scope_reconciles_exact_anchor_without_overwriting_baseline():void
    {
        $id=str_repeat('A',64);$diag=[['page'=>54,'subactivity_budgets'=>[
            ['code'=>'1.06.01.2.01.0006','code_word_ids'=>[$id],'column'=>9,'state'=>'NO_NONEMPTY_BOUND_CELL'],
            ['code'=>'1.06.01.2.01.0006','code_word_ids'=>[$id],'column'=>16,'state'=>'NO_NONEMPTY_BOUND_CELL']]]];
        $a=['state'=>'POSITION_CANDIDATE','code_page'=>54,'value_page'=>55,'code'=>'1.06.01.2.01.0006','code_word_ids'=>[$id],
            'cells'=>[['column'=>9,'column_end'=>9,'text'=>'173.765.917,00','word_ids'=>[str_repeat('B',64)]],
                ['column'=>16,'column_end'=>16,'text'=>'0,00','word_ids'=>[str_repeat('C',64)]]]];
        $service=new \App\Services\Pi\Development\PdfCrossPageContinuation;
        $r=$service->reconcile($diag,[$a]);
        self::assertSame(2,$r['cross_page_position_slots']);self::assertSame(0,$r['remaining_slots']);
        self::assertSame('0,00',$r['slots'][1]['supplement']['raw']);
        $diag[0]['subactivity_budgets'][0]['state']='MONEY_POSITION_CANDIDATE';
        $r=$service->reconcile($diag,[$a]);
        self::assertSame(1,$r['baseline_position_slots']);self::assertSame(0,$r['cross_page_position_slots']);
        self::assertSame('BASELINE_SLOT_CONFLICT',$r['holds'][0]['reason']);
    }
    public function test_vector_semantics_requires_explicit_year_and_distinguishes_zero_dash_blank():void
    {
        $words=[];foreach(['PAGU INDIKATIF (Rp)','PRAKIRAAN MAJU RENCANA TAHUN 2027'] as $i=>$text){
            $words[]=['evidence_id'=>str_repeat($i?'B':'A',64),'text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text))];
        }
        $path=[['column'=>16,'column_end'=>16,'text'=>$words[0]['text'],'word_ids'=>[$words[0]['evidence_id']]],
            ['column'=>15,'column_end'=>16,'text'=>$words[1]['text'],'word_ids'=>[$words[1]['evidence_id']]]];
        $s=new \App\Services\Pi\Development\PlanningHeaderColumnEvidence;
        $cell=['column'=>16,'column_end'=>16,'text'=>'0,00','word_ids'=>[str_repeat('C',64)]];
        $r=$s->bindVectorCell($cell,$path,$words);
        self::assertSame('EXPLICIT_HEADER_CONTEXT_CANDIDATE',$r['state']);self::assertSame(2027,$r['year_candidate']);
        self::assertSame('IDR',$r['unit_candidate']);self::assertSame('EXPLICIT_ZERO_LEXEME',$r['value_state']);self::assertNull($r['numeric_value']);
        self::assertSame('CONTEXT_OR_VALUE_HOLD',$s->bindVectorCell($cell,[$path[0]],$words)['state']);
        $cell['text']='-';self::assertSame('DASH_MEANING_UNRESOLVED',$s->bindVectorCell($cell,$path,$words)['value_state']);
        $cell['text']='';$cell['word_ids']=[];self::assertSame('EXPLICIT_EMPTY_CELL',$s->bindVectorCell($cell,$path,$words)['value_state']);
    }


    public function test_named_funding_group_year_requires_explicit_contained_target_and_no_conflict():void
    {
        $labels=['CAPAIAN KINERJA DAN KERANGKA PENDANAAN','PAGU INDIKATIF (Rp)','TARGET 2026','TARGET 2025'];
        $words=[];foreach($labels as $i=>$text)$words[]=['evidence_id'=>str_repeat(dechex($i+10),64),'text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text))];
        $h=[['column'=>8,'column_end'=>13,'box'=>[100,10,400,20],'text'=>$labels[0],'word_ids'=>[$words[0]['evidence_id']]],
            ['column'=>9,'column_end'=>9,'box'=>[150,20,200,40],'text'=>$labels[1],'word_ids'=>[$words[1]['evidence_id']]],
            ['column'=>8,'column_end'=>8,'box'=>[100,20,150,40],'text'=>$labels[2],'word_ids'=>[$words[2]['evidence_id']]]];
        $s=new \App\Services\Pi\Development\PlanningHeaderColumnEvidence;
        $c=['column'=>9,'column_end'=>9,'text'=>'173.765.917,00','word_ids'=>[str_repeat('F',64)]];
        $r=$s->bindVectorCell($c,$h,$words);
        self::assertSame(2026,$r['year_candidate']);self::assertSame('NAMED_FUNDING_GROUP_UNIQUE_TARGET_YEAR',$r['year_evidence_basis']);
        self::assertSame('EXPLICIT_HEADER_CONTEXT_CANDIDATE',$r['state']);
        $target=['column'=>8,'column_end'=>8,'text'=>'74 Laporan','word_ids'=>[str_repeat('F',64)]];
        self::assertSame('LAPORAN',$s->bindVectorCell($target,$h,$words)['unit_candidate']);
        $h[]=['column'=>10,'column_end'=>10,'box'=>[200,20,250,40],'text'=>$labels[3],'word_ids'=>[$words[3]['evidence_id']]];
        self::assertNull($s->bindVectorCell($c,$h,$words)['year_candidate']);
        self::assertNull($s->bindVectorCell($c,[$h[1],$h[2]],$words)['year_candidate']);
    }


    public function test_pdf_image_probe_distinguishes_masks_and_substantial_objects():void
    {
        $s=new \App\Services\Pi\Development\VisualDocumentEvidence;
        $raw="page num type width height color comp bpc enc interp object ID x-ppi y-ppi size ratio\n-----------------\n"
            ." 51 0 image 1200 900 rgb 3 8 image no 1 0 150 150 5K 1%\n"
            ." 52 1 smask 1200 900 gray 1 8 image no 2 0 150 150 5K 1%\n"
            ." 52 2 image 100 100 rgb 3 8 image no 3 0 150 150 1K 1%\n";
        $r=$s->parseImageList($raw,51,52);
        self::assertSame('OBJECT_INVENTORY_CANDIDATE',$r['state']);
        self::assertSame([1,0],array_column($r['pages'],'substantial_image_objects'));
        self::assertSame('NOT_ASSESSED',$r['spatial_coverage']);
        self::assertSame('PROBE_SCOPE_HOLD',$s->parseImageList($raw,51,51)['state']);
        self::assertSame('PROBE_FORMAT_HOLD',$s->parseImageList('invalid',51,52)['state']);
    }


    public function test_colocated_conflicting_words_and_encoding_damage_hold_without_loss():void
    {
        $p=new PdfCoordinateEvidence;
        $g=$p->parse($this->xml([$this->word('100',30,20).$this->word('900',30,20)]),self::SHA,1);
        self::assertSame('OVERLAP_REVIEW_REQUIRED',$g['pages'][0]['state']);
        self::assertSame(1,$g['pages'][0]['conflicting_colocated_word_count']);
        self::assertSame(0,$g['pages'][0]['exact_duplicate_box_count']);
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('REVIEW',$g);
        self::assertSame(['100','900'],array_column($c['records'],'text'));
        self::assertSame(1,$c['coverage']['overlap_review_pages']);
        $a=(new PdfNumberedTableGeometry)->reconstruct($g);
        self::assertSame(0,$a['mapped_words']);self::assertSame(2,$a['held_words']);
        $g=$p->parse($this->xml([$this->word("Pagu\u{FFFD}",30,20)]),self::SHA,1);
        self::assertSame('ENCODING_REVIEW_REQUIRED',$g['pages'][0]['state']);
        self::assertSame(1,$g['pages'][0]['replacement_character_word_count']);
        $a=iterator_to_array((new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition)->composePdfPages(
            'REVIEW',self::SHA,1,1,1,$g,1,[],fn($page)=>$this->visualInventory($page,1)),false);
        self::assertSame('REVIEW_REQUIRED',$a[0]['state']);
        self::assertSame('OCR_CANDIDATE_ONLY',$a[0]['ocr_route']);
        self::assertSame("Pagu\u{FFFD}",$a[0]['native_catalogue']['records'][0]['text']);
        self::assertSame(1,$a[0]['native_catalogue']['coverage']['encoding_review_pages']);
        self::assertSame(0,$a[0]['numeric_admission']);
        $g['pages'][0]['replacement_character_word_count']=0;
        $this->expectExceptionMessage('PI_DOC_CATALOGUE_GEOMETRY_PAGE_STATE_HOLD');
        (new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('REVIEW',$g);
    }

    public function test_nonidentical_overlap_is_bounded_diagnostic_not_page_admission():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([
            $this->word('100',30,20,20).$this->word('900',32,20,20)
        ]),self::SHA,1);
        $page=$g['pages'][0];
        $d=PdfCoordinateEvidence::overlapDiagnostic($page['words']);
        self::assertSame('DIAGNOSTIC_ONLY',$d['state']);
        self::assertSame(1,$d['observed_pairs']);
        self::assertTrue($d['complete']);
        self::assertFalse($d['sample_pairs'][0]['same_text']);
        self::assertSame(array_column($page['words'],'evidence_id'),$d['sample_pairs'][0]['word_ids']);
        self::assertSame('GEOMETRY_CANDIDATE',$page['state']);
        self::assertSame(0,$g['numeric_admission']);
        self::assertSame('DENIED',$g['production_admission']);
        $c=(new \App\Services\Pi\Development\DocumentEvidenceCatalogue)->fromInventory('DIAG',$g);
        self::assertSame(['100','900'],array_column($c['records'],'text'));
    }
    public function test_overlap_diagnostic_excludes_minor_overlap_and_caps_work():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([
            $this->word('Alpha',30,20,20).$this->word('Beta',48,20,20).$this->word('Gamma',68,20,20)
        ]),self::SHA,1);
        self::assertSame(0,PdfCoordinateEvidence::overlapDiagnostic($g['pages'][0]['words'])['observed_pairs']);
        $d=PdfCoordinateEvidence::overlapDiagnostic([['box'=>[0,0,20000,20000],'text'=>'Oversized']]);
        self::assertSame('DIAGNOSTIC_LIMIT_HOLD',$d['state']);
        self::assertFalse($d['complete']);
    }

    public function test_nonidentical_overlap_routes_visual_review_without_destroying_native_positions():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([
            $this->word('100',30,20,20).$this->word('900',32,20,20).$this->word('Other',90,20,20)
        ]),self::SHA,1);
        $service=new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition;
        $calls=[];
        $r=iterator_to_array($service->composePdfPages('LOCALIZED',self::SHA,1,1,1,$g,1,[],
            function($n)use(&$calls){$calls[]=$n;return $this->visualInventory($n,1);}),false)[0];
        self::assertSame([1],$calls);
        self::assertSame('REVIEW_REQUIRED',$r['state']);
        self::assertSame('GEOMETRY_CANDIDATE',$r['native_route']);
        self::assertSame('OCR_CANDIDATE_ONLY',$r['ocr_route']);
        self::assertSame(['100','900','Other'],array_column($r['native_catalogue']['records'],'text'));
        $ids=array_column($g['pages'][0]['words'],'evidence_id');
        self::assertSame(array_slice($ids,0,2),$r['native_overlap_review']['affected_word_ids']);
        self::assertSame(array_slice($ids,0,2),$r['native_overlap_review']['conflicting_word_ids']);
        self::assertSame(1,$r['native_overlap_review']['different_text_pairs']);
        self::assertSame('NOT_PERFORMED',$r['native_overlap_review']['resolution']);
        self::assertSame('DENIED',$r['production_admission']);
        $held=iterator_to_array($service->composePdfPages('LOCALIZED',self::SHA,1,1,1,$g,0,[],
            fn($n)=>throw new RuntimeException('UNEXPECTED')),false)[0];
        self::assertSame('OCR_BUDGET_HOLD',$held['ocr_route']);
        self::assertSame('REVIEW_REQUIRED',$held['state']);
        self::assertSame($r['native_overlap_review'],$held['native_overlap_review']);
    }

    public function test_identical_shifted_text_not_automatically_deduplicated():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([
            $this->word('Pagu',30,20,20).$this->word('Pagu',32,20,20)
        ]),self::SHA,1);
        $r=PdfCoordinateEvidence::overlapDiagnostic($g['pages'][0]['words']);
        self::assertSame(1,$r['same_text_pairs']);
        self::assertSame(0,$r['different_text_pairs']);
        self::assertCount(2,$r['affected_word_ids']);
        self::assertSame([],$r['conflicting_word_ids']);
    }

    public function test_encoding_and_reversed_latin_word_review_preserves_raw_order():void
    {
        $g=(new PdfCoordinateEvidence)->parse($this->xml([
            $this->word('Kedua',90,20,20).$this->word('Pertama',30,20,20),
            $this->word("Pagu\u{E000}",30,40,20).$this->word("R\u{00C3}\u{00A9}",90,40,20),
            $this->word('سلام',90,60,20).$this->word('عالم',30,60,20)
        ]),self::SHA,1);
        $r=iterator_to_array((new \App\Services\Pi\Development\UniversalNativeDocumentAcquisition)->composePdfPages(
            'TEXT-REVIEW',self::SHA,1,1,1,$g,0,[],fn($n)=>throw new RuntimeException('UNEXPECTED')),false)[0];
        self::assertSame('REVIEW_REQUIRED',$r['state']);
        self::assertSame('OCR_BUDGET_HOLD',$r['ocr_route']);
        self::assertSame(1,$r['native_text_review']['reversed_latin_pairs']);
        self::assertSame(array_slice(array_column($g['pages'][0]['words'],'evidence_id'),0,2),$r['native_text_review']['reading_order_word_ids']);
        self::assertSame([['PRIVATE_USE_GLYPH'],['POSSIBLE_MOJIBAKE']],array_column($r['native_text_review']['encoding_fragments'],'signals'));
        self::assertSame(array_column($g['pages'][0]['words'],'text'),array_column($r['native_catalogue']['records'],'text'));
        self::assertSame([],PdfCoordinateEvidence::encodingSignals("Café dan Bahasa Indonesia"));
        self::assertSame('DENIED',$r['production_admission']);
    }

}
