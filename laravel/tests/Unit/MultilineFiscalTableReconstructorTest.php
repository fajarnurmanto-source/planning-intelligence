<?php
namespace Tests\Unit;
use App\Services\Pi\Development\MultilineFiscalTableReconstructor;
use PHPUnit\Framework\TestCase;
final class MultilineFiscalTableReconstructorTest extends TestCase
{
    public function test_r106_style_split_and_exact_delta(): void
    {
        $r=(new MultilineFiscalTableReconstructor)->reconstruct("Organisasi: DLH\nSub Kegiatan: 2.11.11.2.01.0004\n5.1.02.01.01.001  Barang\n25  100,00  150,00  50,00\n5.1.02.01.01.002  Barang\n26  100,00  150,00  49,00\n\f",1,true);
        self::assertSame(2,$r['fragment_count']);
        self::assertSame('5.1.02.01.01.00125',$r['records'][0]['account_code_candidate']);
        self::assertSame([10000,15000,5000],$r['records'][0]['positional_minor_units']);
        self::assertSame(1,$r['row_shape_candidates']);
        self::assertContains('POSITIONAL_DELTA_MISMATCH',$r['records'][1]['reasons']);
    }
    public function test_boundary_and_page_carry_do_not_certify_scope(): void
    {
        $r=(new MultilineFiscalTableReconstructor)->reconstruct("Halaman 1\nSub Kegiatan: 2.11.11.2.01.0004\n5.1.02.01.01.001\n\fHalaman 2\n5.1.02.01.01.002\n25  100,00  100,00  0,00\nOrganisasi: Baru\n5.1.02.01.01.003\n26  100,00  100,00  0,00\n\f",2,true);
        self::assertNull($r['records'][0]['account_code_candidate']);
        self::assertSame('2.11.11.2.01.0004',$r['records'][1]['previous_page_scope_candidate']);
        self::assertNull($r['records'][1]['subactivity_same_page']);
        self::assertNull($r['records'][2]['previous_page_scope_candidate']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_r106_amount_before_suffix_and_conflicting_suffixes(): void
    {
        $text="Organisasi: DLH\nSub Kegiatan : 2.11.11.2.01.0004 Peningkatan\n5.1.02.01.001.000 URAIAN BELANJA\n        18.000.000,00  18.000.000,00  0,00\n25   URAIAN LANJUTAN\n5.1.02.01.001.001 URAIAN\n        100,00  100,00  0,00\n26   LANJUTAN\n27   KONFLIK\n\f";
        $r=(new MultilineFiscalTableReconstructor)->reconstruct($text,1,true);
        self::assertSame('5.1.02.01.001.00025',$r['records'][0]['account_code_candidate']);
        self::assertSame('2.11.11.2.01.0004',$r['records'][0]['subactivity_same_page']);
        self::assertNull($r['records'][1]['account_code_candidate']);
        self::assertContains('SPLIT_SUFFIX_UNRESOLVED',$r['records'][1]['reasons']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_real_change3_grouped_rupiah_is_not_a_dotted_code_boundary(): void
    {
        $text="4.1.01.09.001.000         Pajak Reklame\n                                                             7.175.000.000,00       7.175.000.000,00                  0,00\n01                  Papan/Billboard/Videotron/ Megatron\n\n4.1.01.09.002            Pajak Reklame Kain                    734.000.000,00         734.000.000,00                  0,00\n\n4.1.01.09.002.000\n                          Pajak Reklame Kain                   734.000.000,00         734.000.000,00                  0,00\n01\n\f";
        $r=(new MultilineFiscalTableReconstructor)->reconstruct($text,1,true);
        self::assertSame(2,$r['fragment_count']);
        self::assertSame(2,$r['resolved_code_candidates']);
        self::assertSame(2,$r['positional_amount_candidates']);
        self::assertSame('4.1.01.09.001.00001',$r['records'][0]['account_code_candidate']);
        self::assertSame([717500000000,717500000000,0],$r['records'][0]['positional_minor_units']);
        self::assertSame('4.1.01.09.002.00001',$r['records'][1]['account_code_candidate']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_actual_hierarchical_code_still_stops_continuation(): void
    {
        $r=(new MultilineFiscalTableReconstructor)->reconstruct("4.1.01.09.001.000 Pajak\n4.1.01.09.002  subtotal  734.000.000,00  734.000.000,00  0,00\n01\n\f",1,true);
        self::assertNull($r['records'][0]['account_code_candidate']);
        self::assertSame([], $r['records'][0]['money_tokens']);
    }

    public function test_split_decimal_is_not_an_account_suffix_or_certified_amount():void
    {
        $text="Organisasi: DLH\nSub Kegiatan: 2.11.11.2.01.0004\n5.1.02.01.01.001 Barang\n        1.234,\n        56\n5.1.02.01.01.002 Barang\n        1.234,\n        56\n25 URAIAN\n\f";
        $r=(new MultilineFiscalTableReconstructor)->reconstruct($text,1,false);
        self::assertSame(2,$r['fragment_count']);
        self::assertNull($r['records'][0]['account_code_candidate']);
        self::assertSame('5.1.02.01.01.00225',$r['records'][1]['account_code_candidate']);
        foreach($r['records'] as $row){
            self::assertContains('SPLIT_AMOUNT_REVIEW_REQUIRED',$row['reasons']);
            self::assertSame('1.234,56',$row['split_amount_candidates'][0]['joined_literal_candidate']);
            self::assertSame([], $row['positional_minor_units']);
            self::assertSame('HOLD',$row['state']);
        }
        self::assertSame(0,$r['positional_amount_candidates']);
        self::assertSame(0,$r['numeric_admission']);
    }

    public function test_physical_split_cell_preserves_exact_parts_and_refuses_ambiguous_fragments():void
    {
        $engine=new MultilineFiscalTableReconstructor;
        foreach(["1.234,\n56"=>'1.234,56',"-2.000,\r\n07"=>'-2.000,07',"0,\n00"=>'0,00',"65.000.00\n0"=>'65.000.000',"4.383.20\n0"=>'4.383.200',"605.963\n.019,00"=>'605.963.019,00',"75.000.000\n,00"=>'75.000.000,00',"515.000.0\n00,00"=>'515.000.000,00'] as $raw=>$joined){
            $r=$engine->reviewSplitCellLiteral($raw);
            self::assertSame('SPLIT_CELL_LITERAL_REVIEW_REQUIRED',$r['state']);
            self::assertSame($joined,$r['joined_literal_candidate']);
            self::assertSame(strtoupper(hash('sha256',$raw)),$r['raw_sha256']);
            self::assertSame('NOT_ESTABLISHED',$r['row_binding']);
            self::assertSame(0,$r['numeric_admission']);
            self::assertSame('DENIED',$r['production_admission']);
        }
        foreach(["1.234,56","1.234,\n5","1.234,\n567","1.234,\n56\n78","1.234,\n\n56","1.234, 56","1234,\n56","Kode 1.234,\n56","1.234.567.890.123.456,\n78"] as $raw){
            $r=$engine->reviewSplitCellLiteral($raw);
            self::assertSame('SPLIT_CELL_LITERAL_HOLD',$r['state']);
            self::assertNull($r['joined_literal_candidate']);
        }
    }

}
