<?php
namespace Tests\Unit;
use App\Services\Pi\Development\PlanningHeaderColumnEvidence;
use PHPUnit\Framework\TestCase;
final class PlanningHeaderColumnEvidenceTest extends TestCase
{
    private function line(int $n,string $s): array{return ['line'=>$n,'text'=>$s,'sha256'=>strtoupper(hash('sha256',$s)),'truncated'=>false];}
    public function test_repeated_positions_are_not_deduplicated_or_admitted(): void
    {
        $code='1.01.01';$a=$code.'  PROGRAM';$b=str_repeat(' ',20).'1.000,00'.str_repeat(' ',32).'2.000,00';
        $r=(new PlanningHeaderColumnEvidence)->map(['page'=>1,'line'=>5,'code'=>$code,'page_sha256'=>str_repeat('A',64),'header_signals'=>[],'window'=>[$this->line(5,$a),$this->line(6,$b),$this->line(7,$b)],'token_rows'=>array_map(static fn($n)=>['line'=>$n,'offset_basis'=>'FULL_LINE','tokens'=>[['raw'=>'1.000,00','offset'=>20],['raw'=>'2.000,00','offset'=>60]]],[6,7]),'boundary'=>'PAGE_END']);
        self::assertSame([[6,7]],$r['identical_positional_groups']);
        self::assertCount(4,$r['tokens']);
        self::assertSame('CROSS_PAGE_HOLD',$r['continuation_state']);
        self::assertSame('BLOCKED',$r['numeric_comparison']);
    }
    public function test_paired_header_and_absolute_offset(): void
    {
        $code='1.01.01';$head=str_repeat(' ',24).'2026'.str_repeat(' ',36).'2027';
        $roles=str_repeat(' ',16).'TARGET'.str_repeat(' ',6).'PAGU'.str_repeat(' ',24).'TARGET'.str_repeat(' ',6).'PAGU';
        $raw=$code.str_repeat(' ',17).'1.000,00';
        $r=(new PlanningHeaderColumnEvidence)->map(['page'=>1,'line'=>5,'code'=>$code,'page_sha256'=>str_repeat('A',64),'header_signals'=>[$this->line(2,$head),$this->line(3,$roles)],'window'=>[$this->line(5,$raw)],'token_rows'=>[['line'=>5,'offset_basis'=>'AFTER_CODE','tokens'=>[['raw'=>'1.000,00','offset'=>17]]]],'boundary'=>'STRUCTURAL_BOUNDARY']);
        self::assertSame('PAIRED_YEAR_ROLE_CANDIDATE',$r['header_status']);
        self::assertSame(24,$r['tokens'][0]['start']);
        self::assertSame('PAGU',$r['tokens'][0]['column']['role']);
        self::assertNull($r['tokens'][0]['numeric_value']);
    }
    public function test_producer_consumer_offset_contract_with_actual_ordinal_shape(): void
    {
        $raw='   1.   1.01.01                PROGRAM PENUNJANG            Nilai SPIP Dindikpora     -                                         4,930 Nilai       247.911.494.484,00';
        $page=$raw."\n";
        $hash=strtoupper(hash('sha256',$page));
        $a=(new \App\Services\Pi\Development\AdaptivePlanningTableEvidence)->scan($page."\f",109,109,[109=>$hash],[109=>[1=>['code'=>'1.01.01','window'=>[['sha256'=>strtoupper(hash('sha256',$raw))]]]]]);
        $r=(new PlanningHeaderColumnEvidence)->map($a['records'][0]);
        self::assertSame(['4,930','247.911.494.484,00'],array_column($r['tokens'],'raw'));
        foreach($r['tokens'] as $token)self::assertSame($token['raw'],mb_substr($raw,$token['start'],$token['end']-$token['start'],'UTF-8'));
        $bad=$a['records'][0];$bad['token_rows'][0]['tokens'][0]['offset']++;
        $this->expectException(\RuntimeException::class);
        (new PlanningHeaderColumnEvidence)->map($bad);
    }
    public function test_provincial_period_headers_separate_identity_and_hold_unknown_year_and_markers():void
    {
        $html='<!doctype html><table><tr><th rowspan="2">Kode Indikator</th><th rowspan="2">Nama Indikator Nasional</th><th rowspan="2">Nama Indikator Provinsi</th><th rowspan="2">Satuan</th><th rowspan="2">Baseline</th><th colspan="2">2019</th><th colspan="2">2020</th></tr><tr><th>Target</th><th>Realisasi</th><th>Target</th><th>Realisasi</th></tr>'
            .'<tr><td>1.2.1*</td><td>Nasional</td><td>Provinsi</td><td>%</td><td>100</td><td>10.57</td><td>10.58</td><td>0</td><td>NA</td></tr>'
            .'<tr><td>1.3.1.(a)</td><td>Nasional lain</td><td>-</td><td>%</td><td>10</td><td>5</td><td>6</td><td></td><td>PM</td></tr></table>';
        $p=tempnam(sys_get_temp_dir(),'pi-prov-');
        $path=$p.'.html';rename($p,$path);
        try{
            file_put_contents($path,$html);
            $r=(new PlanningHeaderColumnEvidence)->readStructuredTables('QA-PROV',$path,hash_file('sha256',$path),true);
            self::assertCount(10,$r['relations']);
            $a=$r['relations'];
            self::assertSame(['BASELINE','TARGET','REALISASI','TARGET','REALISASI'],array_column(array_slice($a,0,5),'role_candidate'));
            self::assertSame([null,2019,2019,2020,2020],array_column(array_slice($a,0,5),'year_candidate'));
            self::assertSame('CONTEXT_OR_VALUE_HOLD',$a[0]['state']);
            self::assertSame('Provinsi',$a[1]['indicator_raw']);
            self::assertSame('Nasional',$a[1]['national_indicator_raw']);
            self::assertSame('NOT_ASSESSED',$a[1]['indicator_equivalence']);
            self::assertSame('EXPLICIT_HEADER_CONTEXT_CANDIDATE',$a[1]['state']);
            self::assertSame('EXPLICIT_ZERO_LEXEME',$a[3]['value_state']);
            self::assertSame('SOURCE_MARKER_MEANING_UNRESOLVED',$a[4]['value_state']);
            self::assertSame('CONTEXT_OR_VALUE_HOLD',$a[4]['state']);
            foreach(array_slice($a,5) as $row)self::assertSame('CONTEXT_OR_VALUE_HOLD',$row['state']);
            self::assertSame(0,$r['numeric_admission']);
            // Conflicting duplicate role under the same year must not bind.
            file_put_contents($path,str_replace('<th>Target</th><th>Realisasi</th>','<th>Target</th><th>Target</th>',$html));
            $bad=(new PlanningHeaderColumnEvidence)->readStructuredTables('QA-PROV',$path,hash_file('sha256',$path),true);
            self::assertSame([],$bad['relations']);
        }finally{unlink($path);}
    }

}
