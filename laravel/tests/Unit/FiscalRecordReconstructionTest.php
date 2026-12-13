<?php
namespace Tests\Unit;

use App\Services\Pi\Development\FiscalRecordReconstruction;
use App\Services\Pi\Development\FullDocumentInventory;
use App\Services\Pi\Development\DocumentLayoutReconstructor;
use PHPUnit\Framework\TestCase;

final class FiscalRecordReconstructionTest extends TestCase
{
    private function runCase(string $text,bool $amendment=false): array
    {
        $doc=(new FullDocumentInventory)->inventory($text,1);
        $doc['source_sha256']=str_repeat('A',64);
        $doc['layout_candidates']=(new DocumentLayoutReconstructor)->reconstruct($text,1);
        return (new FiscalRecordReconstruction)->reconstruct($doc,$amendment);
    }
    public function test_exact_minor_units_and_split_hold(): void
    {
        $r=$this->runCase("Sub Kegiatan: 2.11.11.2.01.0004\n5.1.02.01.01.00001  barang  1.234,56\n5.1.02.01.01.001  barang  12,00\n\f");
        self::assertSame(1,$r['row_shape_candidates']);
        self::assertSame(123456,$r['records'][0]['positional_minor_units'][0]);
        self::assertContains('SPLIT_CODE_NEEDS_CONTINUATION',$r['records'][1]['reasons']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_delta_mismatch_and_duplicates_are_held(): void
    {
        $r=$this->runCase("Sub Kegiatan: 2.11.11.2.01.0004\n5.1.02.01.01.00001  barang  10,00  12,00  2,00\n5.1.02.01.01.00001  barang  10,00  12,00  3,00\n\f",true);
        self::assertSame(0,$r['row_shape_candidates']);
        self::assertSame(2,$r['hold_reason_counts']['REPEATED_SUBACTIVITY_ACCOUNT_IDENTITY']);
        self::assertSame(1,$r['hold_reason_counts']['POSITIONAL_DELTA_MISMATCH']);
    }
    public function test_different_subactivities_do_not_collapse_and_legacy_is_held(): void
    {
        $text="Sub Kegiatan: 2.11.11.2.01.0004\n5.1.02.01.01.00001  barang  1,00\nSub Kegiatan: 2.11.11.2.01.0005\n5.1.02.01.01.00001  barang  2,00\n\f";
        $r=$this->runCase($text);
        self::assertSame(2,$r['row_shape_candidates']);
        self::assertSame('2.11.11.2.01.0004',$r['records'][0]['subactivity_candidate']);
        self::assertSame('2.11.11.2.01.0005',$r['records'][1]['subactivity_candidate']);
        $doc=(new FullDocumentInventory)->inventory($text,1);
        $doc['source_sha256']=str_repeat('A',64);
        $doc['layout_candidates']=(new DocumentLayoutReconstructor)->reconstruct($text,1);
        $doc['layout_candidates']['schema']='PI_RDI_LAYOUT_CANDIDATES_V1';
        $old=(new FiscalRecordReconstruction)->reconstruct($doc,false);
        self::assertSame(0,$old['row_shape_candidates']);
        self::assertSame(2,$old['hold_reason_counts']['LEGACY_SCOPE_REEXTRACTION_REQUIRED']);
    }

    public function test_selected_subtotal_exact_arithmetic_and_structural_negative_controls():void
    {
        $cells=[];
        foreach([['Barang A','1.234,56'],['Barang B','10,44'],['Jumlah','1.245,00']] as $i=>$row)
            foreach($row as $j=>$v)$cells[]=['r'=>$i,'c'=>$j,'rs'=>1,'cs'=>1,'text'=>$v];
        $d=['source_sha256'=>str_repeat('A',64),'physical_pages'=>1,'selected_pages'=>[1],
            'engines'=>['mineru'],'resource_advisories'=>[],'pages'=>[['page'=>1,'engine'=>'mineru','blocks'=>[
                ['kind'=>'table','cells'=>$cells,'continues_prev'=>false]
            ]]]];
        $e=new \App\Services\Pi\Development\UnifiedPdfEvidence;
        $c=$e->catalogue('SUBTOTAL',$d);
        $service=new FiscalRecordReconstruction;
        $table='pdf#page=1/block=1';
        $r=$service->reviewSubtotal($c,$table,1,2,2);
        self::assertSame('SELECTED_SUBTOTAL_ARITHMETIC_MATCH_REVIEW_REQUIRED',$r['state']);
        self::assertSame(124500,$r['computed_minor_units']);self::assertSame(0,$r['difference_minor_units']);
        self::assertSame('NOT_ESTABLISHED',$r['hierarchy_complete']);
        self::assertFalse($r['unit_verified']);self::assertSame(0,$r['numeric_admission']);
        $d['pages'][0]['blocks'][0]['cells'][5]['text']='1.245,01';
        $r=$service->reviewSubtotal($e->catalogue('SUBTOTAL',$d),$table,1,2,2);
        self::assertSame('SELECTED_SUBTOTAL_ARITHMETIC_DIFFERENCE_REVIEW_REQUIRED',$r['state']);
        self::assertSame(1,$r['difference_minor_units']);
        $bad=$c;$bad['coverage']['table_holds']=[['locator'=>$table,'state'=>'STRUCTURE_REVIEW_REQUIRED']];
        self::assertSame('TABLE_STRUCTURE_HOLD',$service->reviewSubtotal($bad,$table,1,2,2)['reason']);
        $bad=$c;$bad['records'][0]['metadata']['cell_anchors'][1]['cs']=2;
        self::assertSame('AMOUNT_ANCHOR_HOLD',$service->reviewSubtotal($bad,$table,1,2,2)['reason']);
        self::assertSame('EXPLICIT_TOTAL_BOUNDARY_HOLD',$service->reviewSubtotal($c,$table,1,1,2)['reason']);
    }


    public function test_subtotal_labels_allow_same_row_horizontal_span_but_hold_vertical_inheritance():void
    {
        $cells=[];
        foreach([['Barang A','1.234,56'],['Barang B','10,44'],['Jumlah','1.245,00']] as $i=>$r){
            $cells[]=['r'=>$i,'c'=>0,'rs'=>1,'cs'=>2,'text'=>$r[0]];
            $cells[]=['r'=>$i,'c'=>2,'rs'=>1,'cs'=>1,'text'=>$r[1]];
        }
        $d=['source_sha256'=>str_repeat('B',64),'physical_pages'=>1,'selected_pages'=>[1],
            'engines'=>['mineru'],'resource_advisories'=>[],'pages'=>[['page'=>1,'engine'=>'mineru','blocks'=>[
            ['kind'=>'table','cells'=>$cells,'continues_prev'=>false]]]]];
        $e=new \App\Services\Pi\Development\UnifiedPdfEvidence;$service=new FiscalRecordReconstruction;
        $c=$e->catalogue('SUBTOTAL-MERGE',$d);$table='pdf#page=1/block=1';
        self::assertSame('SELECTED_SUBTOTAL_ARITHMETIC_MATCH_REVIEW_REQUIRED',$service->reviewSubtotal($c,$table,1,2,3)['state']);
        $cells[0]['rs']=2;unset($cells[2]);
        $d['pages'][0]['blocks'][0]['cells']=array_values($cells);
        $r=$service->reviewSubtotal($e->catalogue('SUBTOTAL-MERGE',$d),$table,1,2,3);
        self::assertSame('LABEL_ANCHOR_HOLD',$r['reason']);
        self::assertNull($r['computed_minor_units']);self::assertSame(0,$r['numeric_admission']);
    }

}
