<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\UniversalStructuredAcquisition;
use PHPUnit\Framework\TestCase;

final class UniversalStructuredAcquisitionTest extends TestCase
{
    private function read(string $ext,string $raw):array
    {
        $tmp=tempnam(sys_get_temp_dir(),'pi-structured-');
        if($tmp===false)self::fail('Temporary file unavailable');
        $path=$tmp.'.'.$ext;
        rename($tmp,$path);
        try{
            file_put_contents($path,$raw);
            $sha=strtoupper(hash('sha256',$raw));
            $r=(new UniversalStructuredAcquisition)->acquire('STRUCTURED-TEST',$path,$sha);
            self::assertSame($sha,strtoupper(hash_file('sha256',$path)));
            self::assertSame(0,$r['numeric_admission']);
            self::assertSame('DENIED',$r['production_admission']);
            foreach($r['records'] as $v){
                self::assertSame(strtoupper(hash('sha256',$v['text'])),$v['text_sha256']);
                self::assertSame(strtoupper(hash('sha256',$sha."\0".$v['locator'])),$v['evidence_id']);
            }
            return $r;
        }finally{unlink($path);}
    }
    public function test_csv_recovers_semicolon_and_preserves_quoted_newlines():void
    {
        $r=$this->read('csv',"Kode;Indikator;Nilai\r\n001;\"Jumlah\nDokumen\";\"12,50\"\r\n");
        self::assertSame('DELIMITED_SEMICOLON',$r['selected_method']);
        self::assertSame(['Kode','Indikator','Nilai','001',"Jumlah\nDokumen",'12,50'],array_column($r['records'],'text'));
    }
    public function test_tsv_preserves_empty_and_zero():void
    {
        $r=$this->read('tsv',"Kode\tNilai\tCatatan\n01\t0\t\n");
        self::assertSame('DELIMITED_TAB',$r['selected_method']);
        self::assertSame(['Kode','Nilai','Catatan','01','0',''],array_column($r['records'],'text'));
    }
    public function test_ambiguous_dialect_is_held():void
    {
        $r=$this->read('csv',"a,b;c\n1,2;3\n");
        self::assertSame('CONFLICT_HOLD',$r['state']);
        self::assertSame([],$r['records']);
    }
    public function test_ragged_rows_are_held():void
    {
        $r=$this->read('csv',"a,b,c\n1,2\n");
        self::assertSame('NO_VALID_METHOD_HOLD',$r['state']);
    }
    public function test_json_preserves_large_numbers_and_escaped_paths():void
    {
        $r=$this->read('json','{"a/b":123456789012345678901234567890,"~x":0.0000000000000000001,"list":[true,null,"001"],"empty":{}}');
        self::assertSame('CANDIDATE_ONLY',$r['state']);
        self::assertSame(['123456789012345678901234567890','0.0000000000000000001','true','null','001','{}'],array_column($r['records'],'text'));
        self::assertSame('json#/a~1b',$r['records'][0]['locator']);
        self::assertSame('json#/~0x',$r['records'][1]['locator']);
    }
    public function test_duplicate_json_keys_are_held():void
    {
        $r=$this->read('json','{"a":1,"\u0061":2}');
        self::assertSame('NO_VALID_METHOD_HOLD',$r['state']);
    }
    public function test_xml_preserves_attributes_and_text():void
    {
        $r=$this->read('xml','<data><row kode="001"><nilai>12.50</nilai></row></data>');
        self::assertSame('CANDIDATE_ONLY',$r['state']);
        self::assertSame(['001','12.50'],array_column($r['records'],'text'));
    }
    public function test_xml_external_entities_are_held():void
    {
        $r=$this->read('xml','<!DOCTYPE data [<!ENTITY x SYSTEM "file:///etc/passwd">]><data>&x;</data>');
        self::assertSame('NO_VALID_METHOD_HOLD',$r['state']);
    }
    public function test_html_table_preserves_indonesian_text():void
    {
        $r=$this->read('html','<html><body><table><tr><th>Indikator</th><th>Nilai</th></tr><tr><td>Pelayanan masyarakat – daerah</td><td>12,50</td></tr></table></body></html>');
        self::assertSame('CANDIDATE_ONLY',$r['state']);
        self::assertSame(['Indikator','Nilai','Pelayanan masyarakat – daerah','12,50'],array_column($r['records'],'text'));
    }
    public function test_html_merged_cells_preserve_one_value_and_logical_coordinates():void
    {
        $r=$this->read('html','<table><tr><th colspan="2">Target</th></tr><tr><td>1</td><td>2</td></tr></table>');
        self::assertSame('CANDIDATE_ONLY',$r['state']);
        self::assertSame(['Target','1','2'],array_column($r['records'],'text'));
        self::assertSame(2,$r['records'][0]['metadata']['column_end']);
        self::assertSame('html#table=1/row=2/column=2',$r['records'][2]['locator']);
    }
    public function test_html_rowspan_and_nested_cells_do_not_duplicate_parent_text():void
    {
        $r=$this->read('html','<!DOCTYPE html><html><body><table><tbody><tr><th rowspan="2">2026</th><td>Parent<table><tr><td>001</td></tr></table>End</td></tr><tr><td>0</td></tr></tbody></table></body></html>');
        self::assertSame('CANDIDATE_ONLY',$r['state']);
        self::assertSame(['2026','ParentEnd','001','0'],array_column($r['records'],'text'));
        self::assertSame(2,$r['records'][0]['metadata']['row_end']);
        self::assertSame('html#table=1/row=1/column=2/table=1/row=1/column=1',$r['records'][2]['locator']);
        self::assertSame('html#table=1/row=2/column=2',$r['records'][3]['locator']);
    }
    public function test_html_rowspan_zero_ends_at_explicit_group():void
    {
        $r=$this->read('html','<table><tbody><tr><td rowspan="0">A</td><td>1</td></tr><tr><td>2</td></tr></tbody><tbody><tr><td>3</td><td>4</td></tr></tbody></table>');
        self::assertSame('CANDIDATE_ONLY',$r['state']);
        self::assertSame(2,$r['records'][0]['metadata']['row_end']);
        self::assertSame('html#table=1/row=3/column=1',$r['records'][3]['locator']);
    }
    public function test_html_overlap_and_out_of_group_span_hold():void
    {
        foreach(['<table><tr><td>1</td><td rowspan="2">2</td></tr><tr><td colspan="2">3</td></tr></table>',
            '<table><tbody><tr><td rowspan="2">1</td></tr></tbody><tbody><tr><td>2</td></tr></tbody></table>'] as $html){
            $r=$this->read('html',$html);self::assertSame('NO_VALID_METHOD_HOLD',$r['state']);
        }
    }
    public function test_html_active_content_inside_cell_is_held():void
    {
        $r=$this->read('html','<table><tr><td><script>alert(1)</script>1</td></tr></table>');
        self::assertSame('NO_VALID_METHOD_HOLD',$r['state']);
    }

    public function test_invalid_utf8_is_not_repaired_by_lossy_coercion():void
    {
        $this->expectExceptionMessage('PI_STRUCTURED_ENCODING_HOLD');
        $this->read('json',"{\"value\":\"\xC3\x28\"}");
    }

}
