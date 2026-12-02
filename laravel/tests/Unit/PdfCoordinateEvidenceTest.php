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
}
