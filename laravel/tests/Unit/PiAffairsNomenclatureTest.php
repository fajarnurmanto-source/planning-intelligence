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

    public function test_planning_target_period_review_keeps_local_registry_scope_and_abstains_for_other_year(): void
    {
        $code='2.11.11.2.01.0004';
        $r=$this->subject()->reviewPlanningPeriod($code,2026);
        self::assertSame('EXACT_LOCAL_OBSERVATION',$r['state']);
        self::assertSame('LOCAL_YOG_2026_OBSERVED',$r['match']['version']);
        self::assertSame('2026-11-19',$r['registry_snapshot_date']);
        self::assertSame('TARGET_YEAR_LOOKUP_NOT_DOCUMENT_YEAR_OR_LEGAL_VALIDITY',$r['temporal_basis']);
        self::assertFalse($r['source_bytes_pinned']);
        self::assertFalse($r['national_master_verified']);
        self::assertSame('NOT_VERIFIED',$r['document_jurisdiction']);
        self::assertSame('NOT_ASSESSED',$r['legal_applicability']);
        self::assertSame('DENIED',$r['production_admission']);
        $other=$this->subject()->reviewPlanningPeriod($code,2027);
        self::assertSame('YEAR_SCOPE_REVIEW_REQUIRED',$other['state']);
        self::assertNull($other['match']);
        self::assertSame(0,$other['same_year_count']);
        self::assertGreaterThan(0,$other['other_year_count']);
        $prefix=$this->subject()->reviewPlanningPeriod('2.11.11.2.01.9999',2026);
        self::assertSame('PARENT_PREFIX_CANDIDATE',$prefix['state']);
        self::assertSame('NOT_VERIFIED',$prefix['hierarchy_membership']);
    }

    public function test_pinned_target_links_only_exact_independent_selected_literal_scope(): void
    {
        $sha='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD';
        $code='2.11.11.2.01.0004';
        $label='Jumlah Masyarakat, Kelompok Masyarakat atau Para Pihak Lainnya yang Terlibat Aktif dalam Kegiatan Pengelolaan Sampah Berbasis Masyarakat';
        $args=[$sha,101,$code,2026,$label,'Kelompok','45'];
        $subject=$this->subject();$r=$subject->reviewPinnedPlanningTarget(...$args);
        self::assertSame('SCOPED_ARTIFACT_COMPARISON_REVIEW_REQUIRED',$r['status']);
        self::assertSame($sha,$r['source_match']['source_sha256']);
        self::assertSame('YOG-DLH-RENSTRA-OBS-0004-20261206',$r['source_match']['observation_id']);
        self::assertCount(1,$r['comparisons']);
        $p=$r['comparisons'][0];
        self::assertSame('TARGET_LITERAL_DIFFERENCE_REVIEW_REQUIRED',$p['status']);
        self::assertSame(['45','27'],array_column(array_column($p['observations'],'selected_period'),'target_literal'));
        self::assertSame(['INDEPENDENT_SELECTED_SCOPE_MATCH','INDEPENDENT_SELECTED_REGION_MATCH'],array_column($p['source_evidence_scopes'],'state'));
        self::assertSame('4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901',$p['source_evidence_scopes'][1]['source_sha256']);
        self::assertSame('MANUALLY_REFERENCED_NOT_AUTOMATICALLY_VERIFIED',$p['source_evidence_scopes'][1]['header_continuation']);
        self::assertCount(9,$p['observations'][1]['selected_region_evidence']['regions']);
        self::assertSame('BLOCKED',$r['numeric_comparison']);
        self::assertFalse($r['contradiction_asserted']);
        self::assertSame('NOT_ESTABLISHED',$r['cross_document_identity']);
        foreach([0=>str_repeat('A',64),1=>102,2=>'2.11.11.2.01.0008',3=>2028,4=>'Indikator berbeda',5=>'Dokumen',6=>'44'] as $i=>$bad){
            $variant=$args;$variant[$i]=$bad;
            $no=$subject->reviewPinnedPlanningTarget(...$variant);
            self::assertSame('ABSTAIN_NO_PINNED_TARGET_MATCH',$no['status']);
            self::assertNull($no['source_match']);self::assertSame([],$no['comparisons']);
        }
        $next=$args;$next[3]=2027;
        self::assertSame('PINNED_TARGET_MATCH_NO_ARTIFACT_PAIR',$subject->reviewPinnedPlanningTarget(...$next)['status']);
    }

    public function test_retained_region_reference_has_exact_historical_receipt_parity(): void
    {
        $base=dirname(__DIR__,3);
        $data=json_decode(file_get_contents($base.'/laravel/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        $e=$data['planning_observations'][1]['selected_region_evidence'];
        $r=json_decode(file_get_contents($base.'/'.$e['qualification_receipt']),true,128,JSON_THROW_ON_ERROR);
        self::assertSame($r['run_id'],$e['qualification_run']);
        self::assertSame($r['job_id'],$e['qualification_job']);
        self::assertSame($r['technical_commit'],$e['qualification_commit']);
        $actual=array_values(array_filter($r['receipt']['sources'],static fn($x)=>$x['id']==='DLH-RENJA'));
        self::assertCount(1,$actual);$a=$actual[0];
        self::assertSame($a['sha256'],$e['source_sha256']);
        self::assertSame(9,$a['exact_regions']);
        self::assertSame($a['expected_regions'],$a['exact_regions']);
        self::assertSame($e['regions'],array_map(static fn($c)=>array_replace(array_fill_keys(array_keys($e['regions'][0]),null),array_intersect_key($c,$e['regions'][0])),$a['checks']));
        self::assertSame('NOT_PERFORMED',$r['receipt']['header_continuation_automatic']);
        self::assertSame(0,$r['receipt']['numeric_admission']);
    }

    public function test_selected_region_reference_rejects_tampering_and_future_observation(): void
    {
        $data=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        $i=1;$path=tempnam(sys_get_temp_dir(),'pi-region-');
        try{
            foreach(['literal','missing','boundary','page'] as $mutation){
                $bad=$data;$e=&$bad['planning_observations'][$i]['selected_region_evidence'];
                if($mutation==='literal')$e['regions'][6]['actual']='28 Kelompok';
                if($mutation==='missing')array_pop($e['regions']);
                if($mutation==='boundary')$e['regions'][6]['boundary_word_ids']=[str_repeat('A',64)];
                if($mutation==='page')$e['regions'][7]['page']=58;
                unset($e);
                file_put_contents($path,json_encode($bad,JSON_THROW_ON_ERROR));
                try{(new AffairFirstNomenclature($path))->classify('2.11.11.2.01.0004',2026);self::fail('Invalid region receipt accepted');}
                catch(RuntimeException $ex){self::assertStringStartsWith('PLANNING_REGION_EVIDENCE_',$ex->getMessage());}
            }
            $data['planning_observations'][$i]['selected_region_evidence']['observed_on']='2026-12-13';
            file_put_contents($path,json_encode($data,JSON_THROW_ON_ERROR));
            $r=(new AffairFirstNomenclature($path))->comparePeriods('2.11.11.2.01.0004',2026,'2.11.11.2.01.0004',2027,'2026-12-06');
            self::assertArrayNotHasKey('selected_region_evidence',$r['cross_document_evidence']['comparisons'][0]['observations'][1]);
            self::assertSame('UNPINNED_VISUAL_OBSERVATION',$r['cross_document_evidence']['comparisons'][0]['source_evidence_scopes'][1]['state']);
        }finally{unlink($path);}
    }

    public function test_ministry_byte_provenance_is_exact_but_not_independent_or_legal_admission(): void
    {
        $subject=$this->subject();
        $review=$subject->reviewPairHierarchy('2.11.11.2.01.0004',2026)['selected_861_ministry_provenance'];
        self::assertSame('PI_861_MINISTRY_BYTE_REVIEW_V1',$review['schema']);
        self::assertSame('MINISTRY_DOMAIN_EXACT_BYTE_MATCH_OCR_HEADING_REVIEW_REQUIRED',$review['state']);
        self::assertTrue($review['same_original_not_independent']);
        self::assertTrue($review['receipt']['exact_public_copy_byte_match']);
        self::assertSame($review['receipt']['source_sha256'],$review['receipt']['compared_public_copy_sha256']);
        self::assertSame('NOT_PERFORMED',$review['signature_authentication']);
        self::assertFalse($review['effective_version_selected']);
        self::assertSame('NOT_ASSESSED',$review['legal_applicability']);
        self::assertSame('NOT_VERIFIED',$review['deactivation_status']);
        self::assertSame(0,$review['numeric_admission']);
        self::assertSame('DENIED',$review['production_admission']);
        $seed=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,512,JSON_THROW_ON_ERROR);
        foreach(['source_sha256'=>str_repeat('A',64),'signature_authentication'=>'VERIFIED','exact_public_copy_byte_match'=>false] as $key=>$value){
            $bad=$seed;
            $bad['selected_861_ministry_byte_provenance'][$key]=$value;
            $path=tempnam(sys_get_temp_dir(),'pi-861-ministry-');
            try{
                file_put_contents($path,json_encode($bad,JSON_THROW_ON_ERROR));
                try{(new AffairFirstNomenclature($path))->catalogue();self::fail('Invalid provenance admitted');}
                catch(RuntimeException $e){self::assertSame('PI_861_MINISTRY_PROVENANCE_HOLD',$e->getMessage());}
            }finally{unlink($path);}
        }
    }

    public function test_public_copy_annex_row_parity_is_code_scoped_and_never_admits_legal_status(): void
    {
        $subject=$this->subject();
        $review=$subject->reviewPairHierarchy('2.11.11.2.01.0004',2026)['selected_861_annex_row_review'];
        self::assertSame('PI_SELECTED_861_ANNEX_ROW_REVIEW_V1',$review['schema']);
        self::assertSame('EXACT_PUBLIC_COPY_ROW_LITERAL_PARITY_REVIEW_REQUIRED',$review['state']);
        self::assertSame(1675,$review['receipt']['page']);
        $cells=$review['receipt']['rows'][0]['cells'];
        self::assertCount(9,$cells);
        self::assertSame('2.11.11.2.01.0004',implode('.',array_column(array_slice($cells,0,5),'native_literal')));
        self::assertSame('Kelompok',$cells[8]['native_literal']);
        self::assertSame($review,$subject->reviewPairHierarchy('2.11.11.2.01.0004',2027)['selected_861_annex_row_review']);
        self::assertSame('NOT_VERIFIED',$review['deactivation_status']);
        self::assertFalse($review['primary_text_verified']);
        self::assertFalse($review['effective_version_selected']);
        self::assertSame('NOT_ASSESSED',$review['legal_applicability']);
        self::assertSame(0,$review['numeric_admission']);
        self::assertSame('DENIED',$review['production_admission']);
        $absent=$subject->reviewPairHierarchy('2.11.11.2.01.0005',2026)['selected_861_annex_row_review'];
        self::assertSame('NO_SELECTED_PUBLIC_COPY_ROW_MATCH',$absent['state']);
        self::assertNull($absent['receipt']);
        $seed=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,512,JSON_THROW_ON_ERROR);
        foreach(['promote','tamper_cell','tamper_bbox'] as $mode){
            $bad=$seed;
            if($mode==='promote')$bad['selected_861_annex_row_evidence']['deactivation_status']='VERIFIED';
            elseif($mode==='tamper_cell')$bad['selected_861_annex_row_evidence']['rows'][0]['cells'][8]['poppler_literal']='Orang';
            else $bad['selected_861_annex_row_evidence']['rows'][0]['cells'][8]['bbox'][0]=1;
            $path=tempnam(sys_get_temp_dir(),'pi-861-row-');
            try{
                file_put_contents($path,json_encode($bad,JSON_THROW_ON_ERROR));
                try{(new AffairFirstNomenclature($path))->catalogue();self::fail('Invalid receipt admitted');}
                catch(RuntimeException $e){self::assertSame('PI_SELECTED_861_ANNEX_ROW_HOLD',$e->getMessage());}
            }finally{unlink($path);}
        }
    }

    public function test_transition_context_preserves_document_role_and_never_promotes_legal_applicability(): void
    {
        $subject=$this->subject();
        foreach([2025=>[false,false,false,null],2026=>[true,true,false,null],2027=>[true,true,true,null],2028=>[true,false,true,null],2029=>[true,false,false,null]] as $year=>$matches){
            $review=$subject->reviewPlanningPeriod('2.11.11.2.01.0004',$year)['regulatory_transition_context'];
            self::assertSame('PI_REGULATORY_TRANSITION_CONTEXT_REVIEW_V1',$review['schema']);
            self::assertSame($year,$review['target_year']);
            self::assertSame('PUBLIC_COPY_VISUAL_REVIEW_NOT_BYTE_PINNED',$review['state']);
            self::assertSame($matches,array_column($review['items'],'requested_year_mention_match'));
            self::assertSame([4,4,4,5],array_column($review['items'],'page'));
            self::assertSame(['PLANNING_DEACTIVATION','BUDGET_DEACTIVATION','REPORTING_DEACTIVATION','COMMENCEMENT_AT_STIPULATION'],array_column($review['items'],'role'));
            self::assertNull($review['source_sha256']);
            self::assertFalse($review['primary_text_verified']);
            self::assertSame('NOT_VERIFIED',$review['annex_code_membership']);
            self::assertFalse($review['effective_version_selected']);
            self::assertSame('NOT_ASSESSED',$review['legal_applicability']);
            self::assertSame(0,$review['numeric_admission']);
            self::assertSame('DENIED',$review['production_admission']);
            self::assertSame($review,$subject->reviewPairHierarchy('2.11.11.2.01.0004',$year)['regulatory_transition_context']);
        }
        $data=json_decode(file_get_contents(dirname(__DIR__, 2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,512,JSON_THROW_ON_ERROR);
        $data['selected_regulatory_transition_context']['qualification']['annex_code_membership']='VERIFIED';
        $path=tempnam(sys_get_temp_dir(),'pi-transition-');
        try{
            file_put_contents($path,json_encode($data,JSON_THROW_ON_ERROR));
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('PI_REGULATORY_TRANSITION_CONTEXT_HOLD');
            (new \App\Services\Pi\Taxonomy\AffairFirstNomenclature($path))->catalogue();
        }finally{unlink($path);}
    }

    public function test_official_version_discovery_is_not_a_legal_effective_version(): void
    {
        $subject=$this->subject();$inventory=$subject->catalogue()['official_version_inventory'];
        self::assertSame('2026-12-13',$inventory['observed_on']);
        $rows=$inventory['instruments'];
        self::assertSame([2019,2021,2023,2024,2025,2026],array_column($rows,'document_year'));
        self::assertSame([1,2,3,4],array_column(array_slice($rows,2),'amendment_ordinal'));
        foreach(array_slice($rows,2) as $r)self::assertSame($rows[1]['id'],$r['amends']);
        foreach($rows as $r){self::assertNull($r['effective_date']);self::assertNull($r['applicable_planning_periods']);}
        self::assertSame([112],$rows[3]['source_pdf_pin']['selected_pages']);
        self::assertSame(2748,$rows[3]['source_pdf_pin']['physical_pages']);
        self::assertFalse($inventory['national_master_verified']);
        self::assertSame(2300,$rows[0]['source_acquisition']['physical_pages']);
        self::assertSame('PDF_BYTES_OBSERVED_COVER_MATCH',$rows[0]['source_acquisition']['state']);
        self::assertSame(8114,$rows[1]['source_acquisition']['physical_pages']);
        self::assertSame('PDF_BYTES_OBSERVED_COVER_MATCH',$rows[1]['source_acquisition']['state']);
        self::assertSame('PDF_BYTES_OBSERVED_IDENTITY_HOLD',$rows[4]['source_acquisition']['state']);
        self::assertSame(3675,$rows[4]['source_acquisition']['physical_pages']);
        self::assertNull($rows[4]['source_pdf_pin']);
        $review=$subject->reviewPlanningPeriod('2.11.11.2.01.0004',2027);
        self::assertSame('YEAR_SCOPE_REVIEW_REQUIRED',$review['state']);
        self::assertNull($review['match']);
        $discovery=$review['official_version_discovery'];
        $temporal=$discovery['temporal_clause_review'];
        $lineage=$discovery['version_lineage_review'];
        unset($discovery['temporal_clause_review'],$discovery['version_lineage_review']);
        self::assertSame('PI_VERSION_LINEAGE_REVIEW_V1',$lineage['schema']);
        self::assertSame('INVENTORY_LINEAGE_REVIEW_REQUIRED',$lineage['state']);
        self::assertSame(2027,$lineage['target_year']);
        self::assertFalse($lineage['effective_version_selected']);
        self::assertSame('NOT_ASSESSED',$lineage['legal_applicability']);
        self::assertSame(0,$lineage['numeric_admission']);
        self::assertSame('DENIED',$lineage['production_admission']);
        self::assertSame([2019,2021,2023,2024,2025,2026],array_column($lineage['items'],'document_year'));
        self::assertSame(['PDF_BYTES_OBSERVED_COVER_MATCH','PDF_BYTES_OBSERVED_COVER_MATCH','OCR_CLAUSE_CANDIDATE','SELECTED_PAGE_PIN','PDF_BYTES_OBSERVED_IDENTITY_HOLD','METADATA_ONLY'],array_column($lineage['items'],'evidence_state'));
        self::assertSame([null,0,1,2,3,4],array_column($lineage['items'],'amendment_ordinal'));
        foreach($lineage['items'] as $item){
            self::assertSame('EARLIER_DOCUMENT_YEAR',$item['document_year_relation']);
            self::assertNull($item['effective_date']);
            self::assertNull($item['applicable_planning_periods']);
            self::assertSame('NOT_PERFORMED',$item['legal_version_selection']);
        }
        self::assertSame('3371D4ACD57C4B28D51FC613E6CA36F1DCBD334D41129A4A3D086868AA4A2A65',$lineage['items'][3]['source_sha256']);
        self::assertNull($lineage['items'][5]['source_sha256']);
        $context=$review['official_implementation_context'];
        self::assertSame('PI_OFFICIAL_IMPLEMENTATION_CONTEXT_REVIEW_V1',$context['schema']);
        self::assertSame('2026-12-15',$context['observed_on']);
        self::assertSame('SECONDARY_OFFICIAL_CONTEXT_REVIEW_REQUIRED',$context['state']);
        self::assertSame([null,true,null],array_column($context['items'],'requested_year_match'));
        self::assertSame('2026-05-07',$context['items'][0]['reported_date']);
        self::assertSame(2027,$context['items'][1]['reported_year']);
        self::assertFalse($context['primary_text_verified']);
        self::assertFalse($context['effective_version_selected']);
        self::assertSame('NOT_ASSESSED',$context['legal_applicability']);
        self::assertSame(0,$context['numeric_admission']);
        self::assertSame('DENIED',$context['production_admission']);
        $context2026=$subject->reviewPairHierarchy('2.11.11.2.01.0004',2026)['official_implementation_context'];
        self::assertSame([null,false,null],array_column($context2026['items'],'requested_year_match'));
        $earlier=$subject->reviewPlanningPeriod('2.11.11.2.01.0004',2024)['official_version_discovery']['version_lineage_review'];
        self::assertSame(['EARLIER_DOCUMENT_YEAR','EARLIER_DOCUMENT_YEAR','EARLIER_DOCUMENT_YEAR','SAME_DOCUMENT_YEAR','LATER_DOCUMENT_YEAR','LATER_DOCUMENT_YEAR'],array_column($earlier['items'],'document_year_relation'));
        self::assertFalse($earlier['effective_version_selected']);
        self::assertSame(['observed_on'=>'2026-12-13','instrument_count'=>6,'pdf_pinned_count'=>1,
            'latest_observed_number'=>'900.1-861','latest_observed_document_year'=>2026,'observed_pdf_count'=>4,'native_heading_candidate_count'=>2,'effective_version_selected'=>false],$discovery);
        self::assertSame('TEMPORAL_ROLE_HINTS_REVIEW_REQUIRED',$temporal['state']);
        self::assertCount(9,$temporal['items']);
        self::assertNull($temporal['effective_date']);
        self::assertNull($temporal['applicable_planning_periods']);
        self::assertFalse($temporal['effective_version_selected']);
        self::assertSame('NOT_ASSESSED',$temporal['legal_applicability']);
        self::assertSame(0,$temporal['numeric_admission']);
        self::assertSame('DENIED',$temporal['production_admission']);
        self::assertSame(['BUDGET_PREPARATION_HINT'],$temporal['items'][0]['role_hints']);
        self::assertSame([2024],$temporal['items'][0]['year_mentions']);
        self::assertContains('REPORTING_COMPARABILITY_HINT',$temporal['items'][2]['role_hints']);
        self::assertSame([2026,2024,2025],$temporal['items'][2]['year_mentions']);
        self::assertSame(['EFFECTIVE_DATE_CLAUSE_HINT'],$temporal['items'][8]['role_hints']);
        self::assertSame([],$temporal['items'][8]['year_mentions']);
        foreach($temporal['items'] as $item)self::assertFalse($item['requested_year_mentioned']);
        $review2026=$subject->reviewPlanningPeriod('2.11.11.2.01.0004',2026);
        self::assertTrue($review2026['official_version_discovery']['temporal_clause_review']['items'][2]['requested_year_mentioned']);
        self::assertFalse($review2026['official_version_discovery']['temporal_clause_review']['effective_version_selected']);
        $data=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        $path=tempnam(sys_get_temp_dir(),'pi-version-');
        try{
            foreach(['ordinal','effective','host','page','clause-pin','cover'] as $mutation){
                $bad=$data;$rows=&$bad['official_version_inventory']['instruments'];
                if($mutation==='ordinal')$rows[4]['amendment_ordinal']=2;
                if($mutation==='effective')$rows[5]['effective_date']='2026-05-07';
                if($mutation==='host')$rows[5]['source_discovery'][0]['url']='https://example.com/unverified';
                if($mutation==='page')$rows[3]['source_pdf_pin']['selected_pages']=[2749];
                if($mutation==='clause-pin')$rows[1]['source_acquisition']['clause_candidates'][0]['text_sha256']=str_repeat('A',64);
                if($mutation==='cover')$rows[4]['source_acquisition']['cover_page']=1;
                unset($rows);file_put_contents($path,json_encode($bad,JSON_THROW_ON_ERROR));
                try{(new AffairFirstNomenclature($path))->catalogue();self::fail('Invalid inventory accepted');}
                catch(RuntimeException $e){self::assertSame(match($mutation){
                    'ordinal'=>'NOMENCLATURE_VERSION_LINEAGE_HOLD','effective'=>'NOMENCLATURE_VERSION_ENTRY_HOLD',
                    'host'=>'NOMENCLATURE_VERSION_SOURCE_HOLD','page'=>'NOMENCLATURE_VERSION_PIN_HOLD',
                    'clause-pin'=>'NOMENCLATURE_SOURCE_CLAUSE_HOLD','cover'=>'NOMENCLATURE_SOURCE_COVER_HOLD'},$e->getMessage());}
            }
        }finally{unlink($path);}
    }

    public function test_actual_ocr_clause_receipt_parity_and_nonpromotion():void
    {
        $base=dirname(__DIR__,3);
        $receipt=json_decode(file_get_contents($base.'/qualification/nomenclature-version-discovery-20261213/tarakan-clause-observed-receipt.json'),true,128,JSON_THROW_ON_ERROR);
        $data=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        $i=2;$a=$data['official_version_inventory']['instruments'][$i]['ocr_clause_observation'];
        self::assertSame($receipt['run_id'],$a['run_id']);
        self::assertSame($receipt['job_id'],$a['job_id']);
        foreach(['source_sha256','url','bytes','physical_pages','cover_identity','clause_candidates'] as $key)
            self::assertSame($receipt['observation'][$key],$a[$key]);
        $path=tempnam(sys_get_temp_dir(),'pi-ocr-clause-');
        try{
            foreach(['effective','period','promotion','page','host','basis'] as $mutation){
                $bad=$data;$v=&$bad['official_version_inventory']['instruments'][$i]['ocr_clause_observation'];
                if($mutation==='effective')$v['effective_date']='2023-01-01';
                if($mutation==='period')$v['applicable_planning_periods']=[2024];
                if($mutation==='promotion')$v['production_admission']='ALLOWED';
                if($mutation==='page')$v['clause_candidates'][0]['page']=5;
                if($mutation==='host')$v['url']='https://example.com/unverified';
                if($mutation==='basis')$v['clause_candidates'][0]['basis']='CERTIFIED';
                unset($v);file_put_contents($path,json_encode($bad,JSON_THROW_ON_ERROR));
                try{(new AffairFirstNomenclature($path))->catalogue();self::fail('Invalid OCR observation accepted');}
                catch(RuntimeException $e){self::assertSame('NOMENCLATURE_OCR_CLAUSE_HOLD',$e->getMessage());}
            }
        }finally{unlink($path);}
    }

    public function test_nomenclature_transport_observations_match_retained_actual_runner_receipts():void
    {
        $base=dirname(__DIR__,3).'/qualification/nomenclature-version-discovery-20261213/';
        $records=[];
        foreach(['first-observed-receipts.json','followup-observed-receipts.json'] as $file){
            $report=json_decode(file_get_contents($base.$file),true,128,JSON_THROW_ON_ERROR);
            foreach($report['receipts'] as $r)$records[$r['job_id']]=[$report['run_id'],$r];
        }
        $rows=$this->subject()->catalogue()['official_version_inventory']['instruments'];
        $observed=0;
        foreach($rows as $row){
            if(!isset($row['source_acquisition']))continue;
            $a=$row['source_acquisition'];[$run,$r]=$records[$a['job_id']];
            self::assertSame($run,$a['run_id']);
            self::assertSame($row['id'],$r['instrument_id']??$r['id']);
            foreach(['state','url','source_sha256','bytes','physical_pages','cover_identity','observed_pages','clause_candidates'] as $key)
                self::assertSame($r[$key],$a[$key]);
            self::assertSame($r['cover_page']??null,$a['cover_page']);
            self::assertNull($a['effective_date']);self::assertNull($a['applicable_planning_periods']);
            self::assertSame('DISPOSABLE_RUNNER_BYTES_NOT_ARCHIVED',$a['original_retention']);
            $observed++;
        }
        self::assertSame(3,$observed);
        self::assertSame('SOURCE_FORMAT_HOLD',$records[150997166868][1]['state']);
        self::assertNull($records[150997166868][1]['source_sha256']);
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

    public function test_continuity_never_promotes_missing_or_matching_code_to_equivalence(): void
    {
        $code='2.11.11.2.01.0004';
        $real=$this->subject()->comparePeriods($code,2026,$code,2027);
        self::assertSame('ABSTAIN_MISSING_COMPARISON_VERSION',$real['status']);
        self::assertSame('EXACT_LOCAL_OBSERVATION',$real['source']['status']);
        self::assertSame('YEAR_SCOPE_REVIEW_REQUIRED',$real['target']['status']);
        self::assertFalse($real['continuity_asserted']);
        self::assertFalse($real['equivalence_asserted']);
        self::assertSame('ABSTAIN_INVALID_FORWARD_PERIOD',$this->subject()->comparePeriods($code,2026,$code,2026)['status']);
        $data=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        // Synthetic control only: never inject a fabricated 2027 observation
        // into the product catalogue or claim real-source acceptance.
        $base=$data['nomenclature'][3];
        $future=array_replace($base,['year'=>2027,'version'=>'QA_SYNTHETIC_2027']);
        $p=tempnam(sys_get_temp_dir(),'pi-affair-period-');
        try {
            $data['nomenclature'][]=$future;
            file_put_contents($p,json_encode($data,JSON_THROW_ON_ERROR));
            $subject=new AffairFirstNomenclature($p);
            $candidate=$subject->comparePeriods($code,2026,$code,2027);
            self::assertSame('CANDIDATE_REVIEW_REQUIRED',$candidate['status']);
            self::assertTrue($candidate['signals']['same_code']);
            self::assertTrue($candidate['signals']['same_normalized_label']);
            self::assertFalse($candidate['signals']['target_bytes_pinned']);
            self::assertFalse($candidate['continuity_asserted']);
            self::assertFalse($candidate['equivalence_asserted']);
            self::assertSame('DENIED',$candidate['production_admission']);
            $changed=array_replace($future,['code'=>'2.11.11.2.01.0099','label'=>'QA revised label']);
            $data['nomenclature'][]=$changed;
            file_put_contents($p,json_encode($data,JSON_THROW_ON_ERROR));
            $candidate=$subject->comparePeriods($code,2026,$changed['code'],2027);
            self::assertSame('CANDIDATE_REVIEW_REQUIRED',$candidate['status']);
            self::assertFalse($candidate['signals']['same_code']);
            self::assertFalse($candidate['signals']['same_normalized_label']);
            self::assertFalse($candidate['continuity_asserted']);
            $other=array_replace($future,['version'=>'QA_COMPETING_2027']);
            $data['nomenclature'][]=$other;
            file_put_contents($p,json_encode($data,JSON_THROW_ON_ERROR));
            self::assertSame('ABSTAIN_AMBIGUOUS_COMPARISON_VERSION',$subject->comparePeriods($code,2026,$code,2027)['status']);
            $different=array_replace($changed,['code'=>'2.11.99','level'=>'PROGRAM','parent_code'=>'2.11']);
            $data['nomenclature'][]=$different;
            file_put_contents($p,json_encode($data,JSON_THROW_ON_ERROR));
            self::assertSame('ABSTAIN_STRUCTURAL_SCOPE_DIFFERENCE',$subject->comparePeriods($code,2026,$different['code'],2027)['status']);
        } finally {if(is_file($p))unlink($p);}
    }

    public function test_real_published_renstra_observation_is_planned_intent_not_annual_identity(): void
    {
        $code='2.11.11.2.01.0004';
        $result=$this->subject()->comparePeriods($code,2026,$code,2027,'2026-12-06');
        self::assertSame('ABSTAIN_MISSING_COMPARISON_VERSION',$result['status']);
        self::assertFalse($result['continuity_asserted']);
        $planning=$result['planning_document_evidence'];
        self::assertSame('PLANNED_CONTINUATION_OBSERVED_REVIEW_REQUIRED',$planning['status']);
        self::assertCount(1,$planning['observations']);
        $row=$planning['observations'][0];
        self::assertSame('ID-DIY-YOG',$row['jurisdiction_id']);
        self::assertSame('RENSTRA',$row['artifact_type']);
        self::assertSame('UNVERIFIED_PUBLIC_COPY',$row['artifact_stage']);
        self::assertSame('PLANNED_OUTPUT',$row['indicator_role']);
        self::assertSame('Kelompok',$row['unit']);
        self::assertSame([['year'=>2026,'target_literal'=>'45'],['year'=>2027,'target_literal'=>'45']],$row['periods']);
        self::assertNull($row['source_sha256']);
        $qualified=$row['selected_literal_evidence'];
        self::assertSame('INDEPENDENT_SELECTED_SCOPE_MATCH',$qualified['state']);
        self::assertSame('836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD',$qualified['source_sha256']);
        self::assertSame([2026,2027],array_column($qualified['periods'],'year'));
        self::assertSame(['45','45'],array_column($qualified['periods'],'target_literal'));
        self::assertSame('UNVERIFIED_PUBLIC_COPY',$qualified['document_stage']);
        self::assertSame(0,$qualified['numeric_admission']);
        self::assertSame('BLOCKED',$planning['numeric_comparison']);
        self::assertFalse($planning['actual_results_asserted']);
        self::assertFalse($planning['annual_plan_adoption_asserted']);
        foreach ([
            [$code,2026,$code,2027,'2026-12-05'],
            [$code,2026,$code,2028,'2026-12-06'],
            [$code,2026,'2.11.11.2.01.0008',2027,'2026-12-06'],
            [$code,2027,$code,2026,'2026-12-06'],
        ] as $args) {
            $held=$this->subject()->comparePeriods(...$args)['planning_document_evidence'];
            self::assertSame('ABSTAIN_NO_SCOPED_PLANNING_OBSERVATION',$held['status']);
            self::assertSame([],$held['observations']);
        }
    }

    public function test_target_object_evidence_is_independent_of_reference_continuity(): void
    {
        $subject=$this->subject();
        $r=$subject->comparePeriods('2.11.11.2.01.0008',2026,'2.11.11.2.01.0004',2027,'2026-12-06');
        self::assertSame('ABSTAIN_NO_SCOPED_PLANNING_OBSERVATION',$r['planning_document_evidence']['status']);
        $target=$r['target_plan_evidence'];
        self::assertSame('TARGET_PLAN_OBSERVED_REVIEW_REQUIRED',$target['status']);
        self::assertFalse($target['duplicate_asserted']);
        self::assertSame('BLOCKED',$target['numeric_comparison']);
        self::assertSame([2027],array_column($target['observations'][0]['periods'],'year'));
        self::assertSame('YOG-DLH-RENSTRA-OBS-0004-20261206',$target['observations'][0]['id']);
        foreach ([
            ['2.11.11.2.01.0008',2026,'2.11.11.2.01.0004',2027,'2026-11-21'],
            ['2.11.11.2.01.0008',2026,'2.11.11.2.01.9999',2027,'2026-12-06'],
            ['2.11.11.2.01.0008',2026,'2.11.11.2.01.0004',2028,'2026-12-06'],
            ['2.11.11.2.01.0008',2026,'2.11.11.2.01.0004',2026,'2026-12-06'],
        ] as $args) {
            $held=$subject->comparePeriods(...$args)['target_plan_evidence'];
            self::assertSame('ABSTAIN_NO_SCOPED_TARGET_OBSERVATION',$held['status']);
            self::assertSame([],$held['observations']);
        }
    }

    public function test_real_renstra_renja_same_year_literal_difference_preserves_stage_and_scope(): void
    {
        $code='2.11.11.2.01.0004';
        $r=$this->subject()->comparePeriods($code,2026,$code,2027,'2026-12-06')['cross_document_evidence'];
        self::assertSame('SCOPED_ARTIFACT_COMPARISON_REVIEW_REQUIRED',$r['status']);
        self::assertCount(1,$r['comparisons']);
        $pair=$r['comparisons'][0];
        self::assertSame('REFERENCE',$pair['side']);
        self::assertSame(2026,$pair['year']);
        self::assertSame('TARGET_LITERAL_DIFFERENCE_REVIEW_REQUIRED',$pair['status']);
        self::assertTrue($pair['same_indicator_text']);
        self::assertTrue($pair['same_unit']);
        self::assertFalse($pair['same_target_literal']);
        self::assertSame(['RENSTRA','RENJA'],array_column($pair['observations'],'artifact_type'));
        self::assertSame(['45','27'],array_map(static fn($o)=>$o['selected_period']['target_literal'],$pair['observations']));
        self::assertSame(['INDICATIVE_TARGET_TABLE_OBSERVED','RANCANGAN_AWAL_LABEL_OBSERVED'],array_column($pair['observations'],'table_stage'));
        self::assertTrue($pair['stage_review_required']);
        self::assertSame([2026],array_column($pair['observations'][0]['selected_literal_evidence']['periods'],'year'));
        self::assertArrayNotHasKey('selected_literal_evidence',$pair['observations'][1]);
        self::assertSame('BLOCKED',$r['numeric_comparison']);
        self::assertFalse($r['contradiction_asserted']);
        self::assertFalse($r['operational_equivalence_asserted']);
        self::assertFalse($r['final_version_asserted']);
        foreach ([[$code,2026,$code,2027,'2026-12-05'],[$code,2027,$code,2028,'2026-12-06'],['2.11.11.2.01.0008',2026,'2.11.11.2.01.0008',2027,'2026-12-06']] as $args) {
            self::assertSame([],$this->subject()->comparePeriods(...$args)['cross_document_evidence']['comparisons']);
        }
        // Synthetic competing annual artifact must never be chosen by order.
        $data=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        $other=array_replace($data['planning_observations'][1],['id'=>'QA competing annual artifact','document_version'=>'QA']);
        $data['planning_observations'][]=$other;
        $p=tempnam(sys_get_temp_dir(),'pi-artifact-pair-');
        try {
            file_put_contents($p,json_encode($data,JSON_THROW_ON_ERROR));
            $held=(new AffairFirstNomenclature($p))->comparePeriods($code,2026,$code,2027,'2026-12-06')['cross_document_evidence']['comparisons'][0];
            self::assertSame('ARTIFACT_VERSION_REVIEW_REQUIRED',$held['status']);
            self::assertNull($held['same_target_literal']);
        } finally {if(is_file($p))unlink($p);}
    }

    public function test_historical_exact_code_does_not_suppress_separate_current_parent_hint():void
    {
        $data=json_decode(file_get_contents(dirname(__DIR__,2).'/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        $parent=array_values(array_filter($data['nomenclature'],static fn($x)=>$x['code']==='2.11.11.2.01'&&$x['year']===2026))[0]??null;
        self::assertNotNull($parent);
        $parent['year']=2027;$parent['version']='QA_PARENT_2027';
        $data['nomenclature'][]=$parent;
        $path=tempnam(sys_get_temp_dir(),'pi-parent-');
        try{
            file_put_contents($path,json_encode($data,JSON_THROW_ON_ERROR));
            $r=(new AffairFirstNomenclature($path))->classify('2.11.11.2.01.0004',2027);
            self::assertSame('YEAR_SCOPE_REVIEW_REQUIRED',$r['status']);
            self::assertNull($r['match']);
            self::assertSame([],$r['sectoral_discovery_candidates']);
            $h=$r['same_year_parent_review'];
            self::assertSame('LONGEST_PREFIX_HINT_ONLY',$h['state']);
            self::assertSame('2.11.11.2.01',$h['candidates'][0]['code']);
            self::assertSame('NOT_VERIFIED',$h['hierarchy_membership']);
            self::assertFalse($h['substitution_authorized']);
        }finally{unlink($path);}
    }

    public function test_official_hierarchy_receipt_is_scoped_and_not_an_effective_version():void
    {
        $base=dirname(__DIR__,3);
        $receipt=json_decode(file_get_contents($base.'/qualification/legal-annex-20261214/official-hierarchy-receipt.json'),true,128,JSON_THROW_ON_ERROR);
        $r=$this->subject()->reviewPlanningPeriod('2.11.11.2.01.0004',2027);
        $h=$r['selected_official_hierarchy_review'];
        self::assertSame($receipt['observations'],$h['observations']);
        self::assertSame($receipt['source_sha256'],$h['source_sha256']);
        self::assertSame('YEAR_SCOPE_REVIEW_REQUIRED',$r['state']);
        self::assertNull($r['match']);self::assertFalse($h['effective_version_selected']);
        self::assertSame('NOT_VERIFIED',$h['hierarchy_membership']);
        self::assertSame('NOT_ASSESSED',$h['legal_applicability']);
        self::assertSame('DENIED',$h['production_admission']);
        $data=json_decode(file_get_contents($base.'/laravel/resources/pi/affairs-nomenclature-seed-r87.json'),true,128,JSON_THROW_ON_ERROR);
        $path=tempnam(sys_get_temp_dir(),'pi-official-hierarchy-');
        try{
            foreach(['literal','row','pin','admission'] as $mutation){
                $bad=$data;$e=&$bad['selected_official_hierarchy_evidence'];
                if($mutation==='literal')$e['observations'][2]['cells'][4]['literal']='0005';
                if($mutation==='row')$e['observations'][2]['row']=8;
                if($mutation==='pin')$e['source_sha256']=str_repeat('A',64);
                if($mutation==='admission')$e['production_admission']='ALLOWED';
                unset($e);file_put_contents($path,json_encode($bad,JSON_THROW_ON_ERROR));
                try{(new AffairFirstNomenclature($path))->catalogue();self::fail('Invalid hierarchy receipt accepted');}
                catch(RuntimeException $e){self::assertSame('OFFICIAL_HIERARCHY_LITERAL_HOLD',$e->getMessage());}
            }
        }finally{unlink($path);}
    }
    public function test_legal_annex_literal_candidate_respects_observation_cutoff():void
    {
        $code='2.11.11.2.01.0004';
        $before=$this->subject()->comparePeriods($code,2026,$code,2027,'2026-12-13');
        self::assertArrayNotHasKey('legal_annex_literal_evidence',$before['cross_document_evidence']['comparisons'][0]['observations'][1]);
        $after=$this->subject()->comparePeriods($code,2026,$code,2027,'2026-12-14');
        $h=$after['cross_document_evidence']['comparisons'][0]['observations'][1]['legal_annex_literal_evidence'];
        self::assertSame('27 Kelompok',$h['literal']);
        self::assertSame('NOT_ESTABLISHED',$h['code_year_binding']);
        self::assertSame('NOT_ASSESSED',$h['legal_adoption']);
        self::assertSame(0,$h['numeric_admission']);
        $receipt=json_decode(file_get_contents(dirname(__DIR__,3).'/qualification/legal-annex-20261214/renja-selected-target-receipt.json'),true,128,JSON_THROW_ON_ERROR);
        self::assertSame($receipt['source_sha256'],$h['source_sha256']);
        self::assertSame($receipt['selected_row']['legal_page'],$h['page']);
        $current=$this->subject()->reviewPinnedPlanningTarget('836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD',101,$code,2026,$h['indicator'],'Kelompok','45');
        self::assertSame('2026-12-14',$current['registry_observation_cutoff']);
        self::assertSame($h,$current['comparisons'][0]['observations'][1]['legal_annex_literal_evidence']);
        $g=$h['selected_components'];
        $componentReceipt=json_decode(file_get_contents(dirname(__DIR__,3).'/qualification/legal-annex-20261214/renja-target-component-receipt.json'),true,128,JSON_THROW_ON_ERROR);
        self::assertSame($componentReceipt['geometry'],$g);
        self::assertSame($code,$g['code_candidate']['literal']);
        self::assertSame('NOT_ESTABLISHED',$g['physical_column_continuation']);
        self::assertCount(5,array_filter($g['pages'],static fn($p)=>$p['state']==='TABLE_SCOPE_HOLD'));
        self::assertSame('NOT_ESTABLISHED',$g['semantic_identity']);
        $cellReceipt=json_decode(file_get_contents(dirname(__DIR__,3).'/qualification/legal-annex-20261214/renja-target-cell-parity-supplement.json'),true,128,JSON_THROW_ON_ERROR);
        self::assertSame($cellReceipt,$h['cell_parity_supplement']);
        self::assertSame(707,$h['cell_parity_supplement']['totals']['exact']);
        self::assertSame(0,$h['cell_parity_supplement']['totals']['unmatched']);
        self::assertSame('NOT_ESTABLISHED',$h['cell_parity_supplement']['header_binding']);
        self::assertArrayNotHasKey('stated_artifact_relation_evidence',$before['cross_document_evidence']['comparisons'][0]['observations'][1]);
        $relation=json_decode(file_get_contents(dirname(__DIR__,3).'/qualification/legal-annex-20261214/renja-stated-artifact-relation-receipt.json'),true,128,JSON_THROW_ON_ERROR);
        self::assertSame($relation,$after['cross_document_evidence']['comparisons'][0]['observations'][1]['stated_artifact_relation_evidence']);
        self::assertSame($relation,$current['comparisons'][0]['observations'][1]['stated_artifact_relation_evidence']);
        self::assertSame('NOT_ESTABLISHED',$relation['referenced_artifact_bytes_identity']);
        self::assertSame('UNFILLED_DOCUMENT_FIELDS_OBSERVED',$relation['version_warning']);
    }

    public function test_pinned_indicator_definition_formula_review_does_not_substitute_unrelated_metrics():void
    {
        $sha='836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD';
        $receipt=json_decode(file_get_contents(dirname(__DIR__,3).'/qualification/legal-annex-20261214/yogyakarta-indicator-definition-formula-receipt.json'),true,128,JSON_THROW_ON_ERROR);
        foreach($receipt['observations'] as $obs){
            $r=$this->subject()->reviewPinnedIndicatorDefinition($sha,$obs['indicator']['literal']);
            self::assertSame('UNIQUE_PINNED_DEFINITION_FORMULA_CANDIDATE',$r['state']);
            self::assertCount(1,$r['matches']);
            self::assertSame($obs,$r['matches'][0]['observation']);
            self::assertSame(123,$r['matches'][0]['page']);
            self::assertSame('NOT_ESTABLISHED',$r['measurement_applicability']);
            self::assertSame(0,$r['numeric_admission']);
        }
        foreach([[$sha,'Jumlah Masyarakat, Kelompok Masyarakat'],[str_repeat('A',64),'Tonase pengurangan sampah'],[$sha,'Tonase sampah']] as [$source,$indicator]){
            $r=$this->subject()->reviewPinnedIndicatorDefinition($source,$indicator);
            self::assertSame('NO_PINNED_DEFINITION_FORMULA_MATCH',$r['state']);
            self::assertSame([],$r['matches']);
        }
    }

}
