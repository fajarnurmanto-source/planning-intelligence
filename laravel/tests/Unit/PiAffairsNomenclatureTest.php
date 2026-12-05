<?php

namespace Tests\Unit;

use App\Services\Pi\Taxonomy\AffairFirstNomenclature;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PiAffairsNomenclatureTest extends TestCase
{
    private function subject(): AffairFirstNomenclature
    {
        return new AffairFirstNomenclature(dirname(__DIR__, 2).'/resources/pi/affairs-nomenclature-seed-r87.json');
    }

    public function test_all_statutory_affairs_present_without_unearned_national_codes(): void
    {
        $data = $this->subject()->catalogue();
        self::assertCount(32, $data['affairs']);
        self::assertSame(6, count(array_filter($data['affairs'], fn ($a) => $a['group'] === 'BASIC')));
        self::assertSame(18, count(array_filter($data['affairs'], fn ($a) => $a['group'] === 'NON_BASIC')));
        self::assertSame(8, count(array_filter($data['affairs'], fn ($a) => $a['group'] === 'OPTIONAL')));
        self::assertSame(0, $data['coverage']['national_master_codes_verified']);
        self::assertFalse($data['coverage']['national_nomenclature_complete']);
    }

    public function test_real_waste_code_is_a_local_observation_not_a_legal_verdict(): void
    {
        $result = $this->subject()->classify('2.11.11.2.01.0004', 2026);
        self::assertSame('EXACT_LOCAL_OBSERVATION', $result['status']);
        self::assertSame('CONC-NON_BASIC-05', $result['match']['affair_id']);
        self::assertFalse($result['national_master_verified']);
        self::assertSame('NOT_ASSESSED', $result['legal_applicability']);
        self::assertCount(1, $result['sectoral_discovery_candidates']);
    }

    public function test_unmapped_prefix_only_and_other_year_do_not_promote(): void
    {
        self::assertSame('ABSTAIN_UNMAPPED', $this->subject()->classify('1.99.99', 2026)['status']);
        self::assertSame('PREFIX_DERIVED_REVIEW_REQUIRED', $this->subject()->classify('2.11', 2026)['status']);
        self::assertSame('PARENT_PREFIX_CANDIDATE', $this->subject()->classify('2.11.11.2.01.9999', 2026)['status']);
        self::assertSame('YEAR_SCOPE_REVIEW_REQUIRED', $this->subject()->classify('2.11.11.2.01.0004', 2027)['status']);
    }

    public function test_incremental_batch_reports_collisions_without_writing(): void
    {
        $record = [
            'code' => '2.11.11.2.01.0004', 'label' => 'Candidate', 'version' => 'LOCAL_YOG_2026_OBSERVED',
            'year' => 2026, 'source_url' => 'https://jdih.jogjakota.go.id/asset/naskah/2026pw3405004.pdf',
            'locator' => 'QA unit case',
        ];
        $result = $this->subject()->stageBatch([$record]);
        self::assertSame('COLLISION_REVIEW_REQUIRED', $result['entries'][0]['status']);
        self::assertFalse($result['persisted']);
        self::assertFalse($result['promoted']);
    }

    public function test_unsafe_candidate_source_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->subject()->stageBatch([[
            'code' => '2.11.11.2.01.0099', 'label' => 'Invalid', 'version' => 'QA',
            'year' => 2026, 'source_url' => 'https://evil.example/unverified',
            'locator' => 'QA',
        ]]);
    }
    public function test_year_selection_and_version_ambiguity_are_independent_of_seed_order(): void
    {
        $data=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        $item=$data['nomenclature'][3];
        $older=array_replace($item,['year'=>2025,'version'=>'QA_OLDER','label'=>'Historical label']);
        $variant=array_replace($item,['version'=>'QA_OTHER_2026','label'=>'Different representation']);
        $data['nomenclature']=[$older,...$data['nomenclature']];
        $p=tempnam(sys_get_temp_dir(),'pi-affair-');
        try {
            file_put_contents($p,json_encode($data,JSON_THROW_ON_ERROR));
            $s=new AffairFirstNomenclature($p);
            $r=$s->classify($item['code'],2026);
            self::assertSame('EXACT_LOCAL_OBSERVATION',$r['status']);
            self::assertSame($item['version'],$r['match']['version']);
            self::assertCount(1,$r['other_year_observations']);
            $r=$s->classify($item['code'],2027);
            self::assertSame('YEAR_SCOPE_REVIEW_REQUIRED',$r['status']);
            self::assertNull($r['match']);
            self::assertSame([],$r['sectoral_discovery_candidates']);
            $data['nomenclature'][]=$variant;
            foreach([$data['nomenclature'],array_reverse($data['nomenclature'])] as $rows){
                $data['nomenclature']=$rows;
                file_put_contents($p,json_encode($data,JSON_THROW_ON_ERROR));
                $r=$s->classify($item['code'],2026);
                self::assertSame('VERSION_SCOPE_REVIEW_REQUIRED',$r['status']);
                self::assertNull($r['match']);
                self::assertCount(2,$r['same_year_candidates']);
                self::assertSame([],$r['sectoral_discovery_candidates']);
                self::assertSame('DENIED',$r['production_admission']);
            }
            // A longer prefix from another period must not defeat a shorter
            // prefix in the requested year. Use the valid six-segment shape.
            $program=array_replace($data['nomenclature'][0],[
                'code'=>'2.11.11','year'=>2025,'version'=>'QA_OLDER_PROGRAM',
                'level'=>'PROGRAM','parent_code'=>'2.11','label'=>'Historical program']);
            $data['nomenclature'][]=$program;
            file_put_contents($p,json_encode($data,JSON_THROW_ON_ERROR));
            $r=$s->classify('2.11.11.2.01.9999',2025);
            self::assertSame('PARENT_PREFIX_CANDIDATE',$r['status']);
            self::assertSame('QA_OLDER_PROGRAM',$r['match']['version']);
            self::assertSame('2.11.11',$r['match']['code']);
        } finally {if(is_file($p))unlink($p);}
    }

}
