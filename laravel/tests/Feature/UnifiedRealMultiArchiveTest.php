<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Models\User;
use App\Services\Pi\Development\DocumentEvidenceReplay;
use App\Services\Pi\Development\UnifiedPdfJob;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Real selected-page engine run, independently archived originals.
 * Missing cross-page context is a hold, not a repaired or invented candidate. */
final class UnifiedRealMultiArchiveTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_actual_selected_renstra_and_renja_archives_compare_without_invented_continuation():void
    {
        $fixture=getenv('PI_REAL_MULTI_ARCHIVE_FIXTURES');
        if(!$fixture)$this->markTestSkipped('Requires two exact public originals and existing local engine');
        self::assertSame('true',getenv('GITHUB_ACTIONS'));
        self::assertSame('testing',app()->environment());
        $tmp=realpath((string)getenv('RUNNER_TEMP'));
        self::assertNotFalse($tmp);
        self::assertSame($tmp,realpath($fixture));
        Storage::fake('local');
        config(['filesystems.disks.local.root'=>Storage::disk('local')->path(''),'pi.document_evidence.enabled'=>true]);
        $service=new DocumentEvidenceReplay;$jobs=new UnifiedPdfJob;
        $root=$service->tenantArchiveRoot('ID-DIY-YOG',false,true);
        $flag=getenv('PI_PERSISTENT_CATALOGUE');putenv('PI_PERSISTENT_CATALOGUE=true');
        $range=getenv('PI_REAL_MULTI_ARCHIVE_RANGE')==='true';
        $cases=[
            'renstra'=>['QA-REAL-RENSTRA-SELECTED','836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD',124,[101]],
            'renja'=>['QA-REAL-RENJA-SELECTED','4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901',82,$range?range(50,58):[1,50,58]],
        ];
        $archives=[];
        try{
            foreach($cases as $case=>[$name,$pin,$pages,$selected]){
                $source=$tmp.'/'.$case.'.pdf';
                self::assertFileExists($source);
                self::assertFalse(is_link($source));
                self::assertSame($pin,strtoupper(hash_file('sha256',$source)));
                $contiguous=$range&&$case==='renja';
                $archive=$service->withArchiveCapacity($root,536870912,80,0,function(callable $reserve)use($jobs,$root,$source,$name,$pin,$pages,$selected,$contiguous){
                    $s=$jobs->start($root,$source,$name,$pin,$pages,$reserve,true,$selected,$contiguous);$id=$s['job_id'];$done=0;
                    while($done<count($selected)){
                        $next=min(count($selected),$done+($contiguous?8:1));
                        $s=$jobs->advance($root,$id,$reserve);
                        self::assertSame($next,$s['completed_pages']);
                        self::assertSame(array_slice($selected,0,$next),$s['observed_pages']);
                        $index=$jobs->advancePersistentCatalogue($root,$id,$reserve);
                        self::assertSame($next,$index['indexed_pages']);
                        $done=$next;
                        echo 'PI_REAL_MULTI_ARCHIVE_PAGE='.json_encode(['case'=>$name,'page'=>$selected[$done-1],'done'=>$done]).PHP_EOL;
                    }
                    return $jobs->advance($root,$id,$reserve);
                });
                $aid=$archive['bundle_id'];$replay=$jobs->independentReceipt($root,$aid,true);
                self::assertSame($pin,$replay['source_sha256']);
                self::assertSame($selected,$replay['selected_pages']);
                self::assertSame($selected,$replay['observed_pages']);
                self::assertSame($contiguous?'CONTIGUOUS_RANGE_V1':null,$replay['selected_scope_mode']??null);
                self::assertSame($pages,$replay['physical_pages']);
                self::assertTrue($replay['complete_selected_scope']);
                self::assertFalse($replay['complete_document_scope']);
                self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$replay['replay_state']);
                self::assertSame($pin,strtoupper(hash_file('sha256',$jobs->independentOriginal($root,$aid))));
                self::assertSame(0,$replay['numeric_admission']);
                self::assertSame('DENIED',$replay['production_admission']);
                $archives[$case]=$replay;
                if($contiguous){
                    [$archiveRoot,$job,$snapshot]=$jobs->independentContext($root,$aid);
                    self::assertSame([[50,57],[58,58]],array_map(static fn($x)=>[$x['start'],$x['end']],$snapshot['segments']));
                    $summary=[];$rows=[];
                    foreach($jobs->catalogueSegments($archiveRoot,$job,$snapshot) as $part){
                        foreach($part['catalogue']['coverage']['tables'] as $table)$summary[]=array_intersect_key($table,array_flip(['page','locator','chain','columns','rows','continues_prev']));
                        foreach($part['catalogue']['records'] as $f){
                            if($f['kind']!=='pdf_engine_table_row'||!in_array($f['metadata']['page'],[50,58],true))continue;
                            $cells=$f['metadata']['cells'];$literal=implode(' ',$cells);
                            if(count($rows)<12&&(preg_match('/27\s*Kelompok/iu',$literal)||($f['metadata']['page']===50&&preg_match('/Target|2026/i',$literal))))
                                $rows[]=['locator'=>$f['locator'],'chain'=>$f['metadata']['chain'],'text_sha256'=>$f['text_sha256'],'cells'=>array_map(static fn($c)=>mb_substr($c,0,240),$cells)];
                        }
                    }
                    echo 'PI_REAL_CONTIGUOUS_TABLE_TRACE='.json_encode(['tables'=>$summary,'selected_literal_rows'=>$rows,'scope'=>'DIAGNOSTIC_NOT_SEMANTIC_ADMISSION'],JSON_UNESCAPED_UNICODE).PHP_EOL;
                }
                echo 'PI_REAL_SELECTED_ARCHIVE='.json_encode(['case'=>$case,'archive'=>$aid,'sha'=>$pin,'selected'=>$selected,
                    'counts'=>$replay['counts'],'replay'=>$replay['replay_state']]).PHP_EOL;
            }
            $covers=[];
            if($range){
                foreach($cases as $case=>[$name,$pin,$pages,$selected]){
                    $source=$tmp.'/'.$case.'.pdf';
                    $cover=$service->withArchiveCapacity($root,536870912,80,0,function(callable $reserve)use($jobs,$root,$source,$name,$pin,$pages){
                        $s=$jobs->start($root,$source,$name.'-COVER',$pin,$pages,$reserve,true,[1]);$id=$s['job_id'];
                        $s=$jobs->advance($root,$id,$reserve);
                        self::assertSame([1],$s['observed_pages']);
                        $jobs->advancePersistentCatalogue($root,$id,$reserve);
                        return $jobs->advance($root,$id,$reserve);
                    });
                    $receipt=$jobs->independentReceipt($root,$cover['bundle_id'],true);
                    self::assertSame($pin,$receipt['source_sha256']);
                    self::assertSame([1],$receipt['observed_pages']);
                    self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$receipt['replay_state']);
                    $covers[$case]=$cover['bundle_id'];
                }
            }
            $this->actingAs(User::factory()->create(['tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']));
            $left=$archives['renstra']['bundle_id'];$right=$archives['renja']['bundle_id'];
            self::assertNotSame($left,$right);
            $this->getJson('/api/document-evidence/'.$right.'?replay=1')->assertOk()
                ->assertJsonPath('observed_pages',$range?range(50,58):[1,50,58])->assertJsonPath('complete_document_scope',false);
            if($range){
                $focus='/api/document-evidence/workspace?archive='.$right.'&workspace=planning&planning_locator='
                    .rawurlencode('pdf#page=58/block=1/row=9');
                $diagnostic=$this->getJson($focus)->assertOk()->json();
                self::assertArrayHasKey('split_target_review',$diagnostic);
                $review=$diagnostic['split_target_review'];
                self::assertSame('PI_SPLIT_TARGET_REVIEW_V1',$review['schema']);
                self::assertContains($review['state'],['HOLD_CODE_LINEAGE','SPLIT_CODE_TARGET_COMPONENT_REVIEW_REQUIRED']);
                self::assertSame(2026,$review['header']['year']);
                self::assertSame(12,$review['header']['column']);
                self::assertSame('27',$review['value']['raw']);
                self::assertSame('Kelompok',$review['value']['unit']);
                self::assertSame(8,$review['value']['indicator']['column']);
                self::assertSame('CONTIGUOUS_CHAIN_HEADER_REFERENCE_REVIEW_REQUIRED',$review['header_lineage']['state']);
                self::assertSame(range(50,58),$review['header_lineage']['observed_pages']);
                self::assertFalse($review['header_lineage']['header_inherited_as_fact']);
                self::assertSame('NOT_ESTABLISHED',$review['header_lineage']['semantic_binding']);
                self::assertSame(0,$review['numeric_admission']);
                self::assertSame('DENIED',$review['production_admission']);
                if($review['code']!==null){
                    self::assertSame('2.11.11.2.01.0004',$review['code']['literal']);
                    self::assertCount(5,$review['code']['references']);
                }
                self::assertSame(0,$diagnostic['pagination']['targets_and_pagu']['match_count']);
                self::assertSame($review,$this->getJson($focus)->assertOk()->json('split_target_review'));
                echo 'PI_REAL_SPLIT_TARGET_REVIEW='.json_encode($review,JSON_UNESCAPED_UNICODE).PHP_EOL;
                self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$jobs->independentReceipt($root,$right,true)['replay_state']);
            }
            $base='/api/document-evidence/workspace?archive='.$left.'&workspace=planning';
            $selected=$this->getJson($base.'&planning_code=2.11.11.2.01.0004&planning_year=2026&planning_role=TARGET&limit=100')->assertOk()->json();
            $defs=$selected['source_definition_catalogue'];
            self::assertSame('SOURCE_PINNED_DEFINITION_RECEIPTS_AVAILABLE',$defs['state']);
            self::assertSame('RETAINED_REFERENCE_REGISTRY_ONLY_NOT_INDEXED_PAGE_EVIDENCE',$defs['scope']);
            self::assertCount(1,$defs['receipts']);
            self::assertSame($cases['renstra'][1],$defs['receipts'][0]['source_sha256']);
            self::assertSame(123,$defs['receipts'][0]['page']);
            self::assertCount(2,$defs['receipts'][0]['observations']);
            self::assertFalse($selected['complete_document_scope']);
            self::assertSame(0,$defs['numeric_admission']);
            $matches=array_values(array_filter($selected['data']['targets_and_pagu'],static fn($r)=>$r['page']===101&&$r['raw']==='45'&&$r['unit']==='Kelompok'));
            self::assertCount(1,$matches,'Known independent Renstra target literal missing or ambiguous in new engine run');
            $m=$matches[0];
            $url=$base.'&planning_locator='.rawurlencode($m['locator']).'&compare_column='.$m['column'].'&compare_archive='.$right.'&snapshot_sha256='.$selected['snapshot_sha256'].'&limit=100';
            if($range){
                $explicit=$this->getJson($url.'&compare_locator='.rawurlencode('pdf#page=58/block=1/row=9'))->assertOk()->json('archive_comparison');
                self::assertSame('EXPLICIT_TWO_ARCHIVE_TWO_ROW_LITERAL_REVIEW',$explicit['scope']);
                self::assertSame('DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED',$explicit['state']);
                self::assertSame('45',$explicit['source']['raw']);self::assertSame('27',$explicit['comparison']['raw']);
                self::assertSame('2.11.11.2.01.0004',$explicit['comparison']['code']);
                self::assertSame('Kelompok',$explicit['comparison']['unit']);
                self::assertSame(2026,$explicit['comparison']['year']);
                self::assertCount(5,$explicit['comparison']['code_reference']);
                self::assertSame('NOT_ESTABLISHED',$explicit['identity']);
                self::assertSame('BLOCKED',$explicit['numeric_comparison']);
                self::assertSame(0,$explicit['numeric_admission']);
                self::assertSame('DENIED',$explicit['production_admission']);
                self::assertFalse($explicit['contradiction_asserted']);
                $wrong=$this->getJson($url.'&compare_locator='.rawurlencode('pdf#page=58/block=1/row=1'))->assertOk()->json('archive_comparison');
                self::assertNull($wrong['comparison']);self::assertStringStartsWith('ABSTAIN_',$wrong['state']);
                echo 'PI_REAL_EXPLICIT_PAIR='.json_encode($explicit,JSON_UNESCAPED_UNICODE).PHP_EOL;
            }
            if($range){
                $coverPair=$this->getJson($url.'&source_cover_archive='.$covers['renstra'].'&comparison_cover_archive='.$covers['renja'])->assertOk()->json('archive_comparison');
                self::assertSame('DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED',$coverPair['state']);
                foreach(['source'=>'renstra','comparison'=>'renja'] as $side=>$case){
                    self::assertSame($covers[$case],$coverPair['cover_review'][$side.'_archive']);
                    self::assertSame('EXACT_SAME_ORIGINAL_COMPANION_ARCHIVE',$coverPair['cover_review'][$side.'_basis']);
                    self::assertSame($cases[$case][1],$coverPair['cover_review'][$side]['source_sha256']);
                    self::assertSame([1],$coverPair['cover_review'][$side]['observed_cover_pages']);
                }
                self::assertSame('NOT_ESTABLISHED',$coverPair['identity']);
                self::assertSame('BLOCKED',$coverPair['numeric_comparison']);
                self::assertSame(0,$coverPair['numeric_admission']);
                $this->getJson($url.'&source_cover_archive='.$covers['renja'])->assertUnprocessable();
                $this->getJson($url.'&source_cover_archive='.$left)->assertUnprocessable();
                echo 'PI_REAL_COMPANION_COVER_REVIEW='.json_encode($coverPair['cover_review'],JSON_UNESCAPED_UNICODE).PHP_EOL;
            }
            $response=$this->getJson($url)->assertOk()->json();
            $c=$response['archive_comparison'];
            if($range){
                foreach(['source'=>'renstra','comparison'=>'renja'] as $side=>$case){
                    self::assertSame('UNIQUE_PAGE_ONE_COMPANION_CANDIDATE',$c['cover_review'][$side.'_discovery']['state']);
                    self::assertSame(1,$c['cover_review'][$side.'_discovery']['matches']);
                    self::assertSame($covers[$case],$c['cover_review'][$side.'_archive']);
                    self::assertSame('AUTO_EXACT_SAME_ORIGINAL_COMPANION_ARCHIVE',$c['cover_review'][$side.'_basis']);
                    self::assertSame($coverPair['cover_review'][$side],$c['cover_review'][$side]);
                }
                self::assertSame($coverPair['cover_review']['organization_label_relation'],$c['cover_review']['organization_label_relation']);
                echo 'PI_REAL_AUTO_COVER_DISCOVERY='.json_encode($c['cover_review'],JSON_UNESCAPED_UNICODE).PHP_EOL;
            }

            if($range){
                self::assertSame('AUTO_MATCH_COMPLETE_SELECTED_INTERVAL_ONLY',$c['scope']);
                self::assertSame('DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED',$c['state']);
                self::assertSame('UNIQUE_SELECTED_INTERVAL_LITERAL_CANDIDATE',$c['split_discovery']['state']);
                self::assertSame('pdf#page=58/block=1/row=9',$c['split_discovery']['locator']);
                self::assertSame(1,$c['split_discovery']['matches']);
                self::assertSame(0,$c['split_discovery']['unresolved']);
                self::assertGreaterThan(0,$c['split_discovery']['rows_examined']);
                self::assertSame($explicit['comparison'],$c['comparison']);
                self::assertSame($review['header_lineage'],$c['comparison_header_lineage']);
                self::assertSame('LITERAL_DIMENSIONS_MATCH_SEMANTIC_IDENTITY_REVIEW_REQUIRED',$c['identity_review']['state']);
                self::assertSame(['code_literal_equal'=>true,'indicator_label_equal'=>true,'unit_literal_equal'=>true,'year_equal'=>true,'role'=>'TARGET','independent_originals'=>true],$c['identity_review']['literal_dimensions']);
                $org=$c['identity_review']['organization_hint_review'];
                self::assertSame('YOGYAKARTA_CITY_SUFFIX_ONLY_HINT',$org['state']);
                self::assertSame('NOT_ESTABLISHED',$org['identity']);
                self::assertFalse($org['crosswalk_verified']);
                self::assertSame('DINAS LINGKUNGAN HIDUP',$org['references']['source']['label']);
                self::assertSame('DINAS LINGKUNGAN HIDUP KOTA YOGYAKARTA',$org['references']['comparison']['label']);
                self::assertSame($coverPair['identity_review']['organization_hint_review'],$org);
                self::assertCount(4,$c['identity_review']['missing_semantic_evidence']);
                $taxonomy=new \App\Services\Pi\Taxonomy\AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
                $temporal=$taxonomy->reviewPlanningPeriod('2.11.11.2.01.0004',2026)['official_version_discovery']['temporal_clause_review'];
                $roleYears=[];
                foreach($temporal['items'] as $item){
                    foreach($item['role_year_hints'] as $hint){
                        self::assertSame('ADJACENT_OCR_LITERAL_HINT_ONLY',$hint['state']);
                        self::assertSame($hint['year']===2026,$hint['requested_year_match']);
                        $roleYears[$hint['role']][$hint['year']]=true;
                    }
                }
                self::assertSame([2024],array_keys($roleYears['BUDGET_PREPARATION_YEAR']));
                self::assertSame([2024,2023],array_keys($roleYears['REPORTING_BUDGET_YEAR']));
                self::assertSame([2025],array_keys($roleYears['REPORT_PRESENTATION_YEAR']));
                self::assertSame([2026],array_keys($roleYears['UNSCOPED_COMMENCEMENT_YEAR']));
                self::assertNull($temporal['effective_date']);
                self::assertNull($temporal['applicable_planning_periods']);
                self::assertFalse($temporal['effective_version_selected']);
                self::assertSame('NOT_ASSESSED',$temporal['legal_applicability']);
                self::assertSame(0,$temporal['numeric_admission']);
                echo 'PI_TEMPORAL_ROLE_YEAR_HINTS='.json_encode($roleYears).PHP_EOL;
                $timeline=$taxonomy->reviewPlanningTimeline('2.11.11.2.01.0004',[2028,2026,2025,2027],'2026-12-15');
                self::assertSame([2025,2026,2027,2028],array_column($timeline['periods'],'year'));
                self::assertSame([0,2,1,0],array_map(static fn($p)=>count($p['observations']),$timeline['periods']));
                self::assertSame('NO_SCOPED_OBSERVATION',$timeline['periods'][0]['state']);
                self::assertSame('NO_SCOPED_OBSERVATION',$timeline['periods'][3]['state']);
                self::assertCount(1,$timeline['same_year_artifact_review']['comparisons']);
                self::assertSame(2026,$timeline['same_year_artifact_review']['comparisons'][0]['year']);
                self::assertFalse($timeline['continuity_asserted']);
                self::assertFalse($timeline['actual_results_asserted']);
                self::assertSame('NOT_ESTABLISHED',$timeline['semantic_identity']);
                self::assertSame(0,$timeline['numeric_admission']);
                self::assertSame('DENIED',$timeline['production_admission']);
                $prior=$taxonomy->reviewPlanningTimeline('2.11.11.2.01.0004',[2026,2027],'2026-12-05');
                self::assertSame([0,0],array_map(static fn($p)=>count($p['observations']),$prior['periods']));
                self::assertSame([],$prior['same_year_artifact_review']['comparisons']);
                foreach([[2026,2026],['2026'],[],range(2000,2012)] as $invalid){
                    try{$taxonomy->reviewPlanningTimeline('2.11.11.2.01.0004',$invalid,'2026-12-15');self::fail('Invalid timeline admitted');}
                    catch(\RuntimeException $e){self::assertSame('PI_PLANNING_TIMELINE_QUERY_HOLD',$e->getMessage());}
                }
                echo 'PI_PLANNING_TIMELINE_QUALIFICATION='.json_encode(['years'=>array_column($timeline['periods'],'year'),'observation_counts'=>array_map(static fn($p)=>count($p['observations']),$timeline['periods']),'cutoff_negative'=>true,'numeric_admission'=>0]).PHP_EOL;
                $timelineQuery='&timeline_years%5B%5D=2025&timeline_years%5B%5D=2026&timeline_years%5B%5D=2027&timeline_years%5B%5D=2028&timeline_as_of=2026-12-15';
                $api=$this->getJson($url.$timelineQuery)->assertOk()->json('planning_timeline');
                self::assertSame('PAIR_SOURCE_PINNED_LOCAL_REGISTRY_NOT_COMPLETE_DOCUMENT_INVENTORY',$api['scope']);
                self::assertSame([$left,$right],array_column($api['relationship_sources'],'archive_id'));
                self::assertSame([$c['source']['source_sha256'],$c['comparison']['source_sha256']],array_column($api['relationship_sources'],'source_sha256'));
                self::assertSame([$c['source_snapshot_sha256'],$c['comparison_snapshot_sha256']],array_column($api['relationship_sources'],'snapshot_sha256'));
                self::assertSame('CURRENT_ARCHIVE_LITERAL_REVIEW_NOT_HISTORICAL_REGISTRY',$api['relationship_source_scope']);
                self::assertSame(['45','27'],array_map(static fn($v)=>$v['literal_target']['raw'],$api['relationship_sources']));
                self::assertSame([101,58],array_map(static fn($v)=>$v['literal_target']['value_reference']['page'],$api['relationship_sources']));
                $extraKey='&timeline_additional_archives%5B%5D=';
                $this->getJson($url.$timelineQuery.$extraKey.$left)->assertUnprocessable()->assertJsonValidationErrors('timeline_additional_archives');
                $this->getJson($url.$timelineQuery.$extraKey.$right)->assertUnprocessable()->assertJsonValidationErrors('timeline_additional_archives');
                $this->getJson($url.$timelineQuery.$extraKey.$covers['renja'].$extraKey.$covers['renja'])->assertUnprocessable();
                $this->getJson($url.$extraKey.$covers['renja'])->assertUnprocessable();
                $this->getJson($url.$timelineQuery.$extraKey.$covers['renstra'])->assertUnprocessable()->assertJsonValidationErrors('timeline_additional_archives');
                self::assertSame([2025,2026,2027,2028],array_column($api['periods'],'year'));
                self::assertSame([0,2,1,0],array_map(static fn($p)=>count($p['observations']),$api['periods']));
                $pins=[];
                foreach($api['periods'][1]['observations'] as $observation){
                    $e=$observation['selected_literal_evidence']??$observation['selected_region_evidence'];
                    $pins[$observation['artifact_type']]=$e['source_sha256'];
                }
                self::assertSame($c['source']['source_sha256'],$pins['RENSTRA']);
                self::assertSame($c['comparison']['source_sha256'],$pins['RENJA']);
                self::assertCount(1,$api['same_year_artifact_review']['comparisons']);
                $graph=$api['relationship_review'];
                self::assertSame('PI_SCOPED_RELATIONSHIP_REVIEW_V1',$graph['schema']);
                self::assertSame(2,$graph['source_count']);
                self::assertCount(3,$graph['nodes']);
                self::assertCount(2,$graph['edges']);
                self::assertSame('LITERAL_RELATIONSHIPS_REVIEW_REQUIRED',$graph['state']);
                $edges=array_column($graph['edges'],null,'kind');
                self::assertFalse($edges['SAME_YEAR_DISTINCT_SOURCE_LITERAL_REVIEW']['same_target_literal']);
                self::assertTrue($edges['SAME_SOURCE_MULTI_PERIOD_LITERAL_REVIEW']['same_target_literal']);
                foreach($graph['edges'] as $edge){
                    self::assertContains($edge['from'],array_column($graph['nodes'],'node_id'));
                    self::assertContains($edge['to'],array_column($graph['nodes'],'node_id'));
                    self::assertSame('NOT_ESTABLISHED',$edge['semantic_identity']);
                    self::assertSame('BLOCKED',$edge['numeric_comparison']);
                }
                self::assertFalse($graph['continuity_asserted']);
                self::assertSame(0,$graph['numeric_admission']);
                self::assertSame('DENIED',$graph['production_admission']);
                $single=$taxonomy->reviewTimelineRelationships($api['periods'],[$pins['RENJA']]);
                self::assertCount(1,$single['nodes']);
                self::assertSame([],$single['edges']);
                self::assertSame('ABSTAIN_NO_SCOPED_RELATIONSHIPS',$single['state']);
                $absent=$taxonomy->reviewTimelineRelationships($api['periods'],[str_repeat('F',64)]);
                self::assertSame([],$absent['nodes']);
                self::assertSame([],$absent['edges']);
                self::assertSame(0,$api['numeric_admission']);
                self::assertSame('DENIED',$api['production_admission']);
                $past=$this->getJson($url.'&timeline_years%5B%5D=2026&timeline_as_of=2026-12-05')->assertOk()->json('planning_timeline');
                self::assertSame([],$past['periods'][0]['observations']);
                $this->getJson($url.'&timeline_years%5B%5D=2026&timeline_years%5B%5D=2026&timeline_as_of=2026-12-15')->assertUnprocessable();
                $this->getJson($url.'&timeline_years%5B%5D=2026')->assertUnprocessable();
                $this->getJson($url.'&timeline_as_of=2026-12-15')->assertUnprocessable();
                $this->getJson($url.'&timeline_years%5Bnamed%5D=2026&timeline_as_of=2026-12-15')->assertUnprocessable();
                $this->getJson($url.'&timeline_years%5B2%5D=2026&timeline_as_of=2026-12-15')->assertUnprocessable();
                $this->getJson($url.'&timeline_years%5B%5D=1999&timeline_as_of=2026-12-15')->assertUnprocessable();
                $this->getJson($url.'&timeline_years%5B%5D=2026&timeline_as_of=2026-02-30')->assertUnprocessable();
                // Isolated browser replay uses only public-document response data.
                // No account, session, token, local owner archive or PDF is exported.
                if(getenv('PI_REAL_MULTI_ARCHIVE_BROWSER_REPLAY')==='true'){
                    $fixture=['schema'=>'PI_REAL_PAIR_BROWSER_REPLAY_V1','source_archive'=>$left,'comparison_archive'=>$right,
                        'column'=>$m['column'],'locator'=>$m['locator'],'initial'=>$selected,'focused'=>$response,
                        'timeline'=>$api,'past'=>$past,'additional_archive'=>$covers['renstra']];
                    $written=file_put_contents($tmp.'/pi-real-pair-browser-replay.json',json_encode($fixture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),LOCK_EX);
                    self::assertGreaterThan(0,$written);
                }
                echo 'PI_REAL_TIMELINE_API_QUALIFICATION='.json_encode(['counts'=>array_map(static fn($p)=>count($p['observations']),$api['periods']),'pins'=>$pins,'numeric_admission'=>0]).PHP_EOL;
                $hierarchy=$c['identity_review']['hierarchy_review'];
                self::assertSame('PI_PAIR_HIERARCHY_REVIEW_V1',$hierarchy['schema']);
                self::assertSame('SHARED_REGISTRY_REVIEW_REQUIRED',$hierarchy['state']);
                self::assertSame('2.11.11.2.01.0004',$hierarchy['code']);
                self::assertSame(2026,$hierarchy['target_year']);
                self::assertSame('EXACT_LOCAL_OBSERVATION',$hierarchy['registry_state']);
                self::assertSame(1,$hierarchy['same_year_count']);
                self::assertSame(['2.11.11.2.01.0004'],array_column($hierarchy['official_exact_rows'],'code'));
                self::assertSame(['2.11.11','2.11.11.2.01'],array_column($hierarchy['official_prefix_rows'],'code'));
                foreach(array_merge($hierarchy['official_exact_rows'],$hierarchy['official_prefix_rows']) as $row){
                    self::assertSame(1475,$row['page']);
                    self::assertSame('EXACT_DUAL_PARSER_SELECTED_ROW',$row['state']);
                }
                self::assertTrue($hierarchy['registry_shared_not_independent']);
                self::assertFalse($hierarchy['effective_version_selected']);
                self::assertFalse($hierarchy['same_year_parent_review']['substitution_authorized']);
                self::assertSame('NOT_VERIFIED',$hierarchy['hierarchy_membership']);
                self::assertSame('NOT_ASSESSED',$hierarchy['legal_applicability']);
                self::assertSame('NOT_ESTABLISHED',$hierarchy['semantic_identity']);
                self::assertSame(0,$hierarchy['numeric_admission']);
                self::assertSame('DENIED',$hierarchy['production_admission']);
                self::assertSame($hierarchy,$explicit['identity_review']['hierarchy_review']);
                echo 'PI_REAL_PAIR_HIERARCHY_REVIEW='.json_encode($hierarchy,JSON_UNESCAPED_UNICODE).PHP_EOL;
                $definitions=$c['identity_review']['operational_definition_review'];
                self::assertSame('SOURCE_RECEIPTS_EXIST_NO_EXACT_INDICATOR',$definitions['source']['state']);
                self::assertGreaterThan(0,$definitions['source']['source_receipt_count']);
                self::assertSame(0,$definitions['source']['exact_matches']);
                self::assertNull($definitions['source']['reference']);
                self::assertSame('NO_SOURCE_PINNED_DEFINITION_RECEIPT',$definitions['comparison']['state']);
                self::assertNull($definitions['comparison']['reference']);
                foreach($definitions as $definition)self::assertSame('NOT_ESTABLISHED',$definition['measurement_scope']);
                self::assertSame($definitions,$explicit['identity_review']['operational_definition_review']);
                echo 'PI_REAL_SOURCE_BOUND_DEFINITION_REVIEW='.json_encode($definitions,JSON_UNESCAPED_UNICODE).PHP_EOL;
                self::assertSame('BLOCKED',$c['identity_review']['numeric_comparison']);
                echo 'PI_REAL_LITERAL_IDENTITY_REVIEW='.json_encode($c['identity_review'],JSON_UNESCAPED_UNICODE).PHP_EOL;
                echo 'PI_REAL_HEADER_LINEAGE='.json_encode($c['comparison_header_lineage'],JSON_UNESCAPED_UNICODE).PHP_EOL;
                echo 'PI_REAL_AUTO_SPLIT_DISCOVERY='.json_encode($c['split_discovery'],JSON_UNESCAPED_UNICODE).PHP_EOL;
            }
            self::assertSame($left,$c['source_archive']);self::assertSame($right,$c['comparison_archive']);
            self::assertSame('NOT_ESTABLISHED',$c['identity']);self::assertSame('BLOCKED',$c['numeric_comparison']);
            self::assertSame(0,$c['numeric_admission']);self::assertSame('DENIED',$c['production_admission']);
            self::assertSame(['source_complete_document_scope'=>false,'comparison_complete_document_scope'=>false],$c['coverage']);
            self::assertContains($c['state'],['ABSTAIN_SOURCE_COMPONENTS_HELD','ABSTAIN_COMPARISON_SCOPE_LIMIT',
                'ABSTAIN_AMBIGUOUS_TARGET_CANDIDATES','ABSTAIN_NO_EXACT_LITERAL_CANDIDATE','ABSTAIN_COMPARISON_COMPONENTS_HELD',
                'DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED']);
            if($c['state']==='DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED'){
                self::assertSame('45',$c['source']['raw']);self::assertSame('27',$c['comparison']['raw']);
                self::assertSame(58,$c['comparison']['value_reference']['page']);
                // Sparse pages cannot inherit the page 50 header. A contiguous
                // archive can only use a verified reference within its interval.
                if(!$range){self::assertSame(58,$c['comparison']['year_reference']['page']);self::assertSame(58,$c['comparison']['role_reference']['page']);}
                else{self::assertContains($c['comparison']['year_reference']['page'],range(50,58));self::assertContains($c['comparison']['role_reference']['page'],range(50,58));}
            }else self::assertNull($c['comparison']);
            if($range&&getenv('PI_REAL_THIRD_ARCHIVE')==='true'){
                $thirdPin='56397218C338B0C44915141D58E5733B653B466BC5F54C78C06372C1D5C68E90';
                $thirdSource=$tmp.'/rkpd.pdf';
                self::assertFileExists($thirdSource);
                self::assertFalse(is_link($thirdSource));
                self::assertSame($thirdPin,strtoupper(hash_file('sha256',$thirdSource)));
                $selectedPages=range(570,573);
                $third=$service->withArchiveCapacity($root,536870912,80,0,function(callable $reserve)use($jobs,$root,$thirdSource,$thirdPin,$selectedPages){
                    $s=$jobs->start($root,$thirdSource,'QA-REAL-RKPD-2026-SELECTED',$thirdPin,856,$reserve,true,$selectedPages,true);
                    $id=$s['job_id'];
                    $s=$jobs->advance($root,$id,$reserve);
                    self::assertSame($selectedPages,$s['observed_pages']);
                    self::assertSame(4,$jobs->advancePersistentCatalogue($root,$id,$reserve)['indexed_pages']);
                    return $jobs->advance($root,$id,$reserve);
                });
                $thirdId=$third['bundle_id'];
                self::assertNotContains($thirdId,[$left,$right]);
                $receipt=$jobs->independentReceipt($root,$thirdId,true);
                self::assertSame($thirdPin,$receipt['source_sha256']);
                self::assertSame($selectedPages,$receipt['observed_pages']);
                self::assertSame('EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH',$receipt['replay_state']);
                self::assertFalse($receipt['complete_document_scope']);
                self::assertSame(0,$receipt['numeric_admission']);
                self::assertSame('DENIED',$receipt['production_admission']);
                $thirdBase='/api/document-evidence/workspace?archive='.$thirdId.'&workspace=planning';
                $thirdWorkspace=$this->getJson($thirdBase.'&planning_code=2.11.11.2.01.0004&planning_year=2026&limit=50')->assertOk()->json();
                self::assertSame($thirdPin,$thirdWorkspace['source_sha256']);
                self::assertSame(0,$thirdWorkspace['numeric_admission']);
                $thirdPair=$this->getJson(str_replace('compare_archive='.$right,'compare_archive='.$thirdId,$url))->assertOk()->json('archive_comparison');
                self::assertSame('NOT_ESTABLISHED',$thirdPair['identity']);
                self::assertSame('BLOCKED',$thirdPair['numeric_comparison']);
                self::assertSame(0,$thirdPair['numeric_admission']);
                self::assertSame('DENIED',$thirdPair['production_admission']);
                $positive=in_array($thirdPair['state'],['SAME_LITERAL_TARGET_REVIEW_REQUIRED','DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED'],true);
                $combined=$this->getJson($url.$timelineQuery.'&timeline_additional_archives%5B%5D='.$thirdId);
                if($positive){
                    $combined->assertOk();
                    $review=$combined->json('planning_timeline');
                    self::assertSame('MULTI_SOURCE_PINNED_LOCAL_REGISTRY_NOT_COMPLETE_DOCUMENT_INVENTORY',$review['scope']);
                    self::assertSame([$left,$right,$thirdId],array_column($review['relationship_sources'],'archive_id'));
                    self::assertSame([$c['source']['source_sha256'],$c['comparison']['source_sha256'],$thirdPin],array_column($review['relationship_sources'],'source_sha256'));
                    self::assertSame(0,$review['numeric_admission']);
                    self::assertSame('DENIED',$review['production_admission']);
                    // The RKPD is not yet in the selected-evidence registry.
                    self::assertSame(2,$review['relationship_review']['source_count']);
                    self::assertSame('CURRENT_ARCHIVE_LITERAL_REVIEW_NOT_HISTORICAL_REGISTRY',$review['relationship_source_scope']);
                    self::assertSame(['45','27','45'],array_map(static fn($v)=>$v['literal_target']['raw'],$review['relationship_sources']));
                    self::assertSame([101,58,572],array_map(static fn($v)=>$v['literal_target']['value_reference']['page'],$review['relationship_sources']));
                    self::assertSame($thirdPair['comparison']['indicator'],$review['relationship_sources'][2]['literal_target']['indicator']);
                    if(getenv('PI_REAL_MULTI_ARCHIVE_BROWSER_REPLAY')==='true'){
                        $file=$tmp.'/pi-real-pair-browser-replay.json';
                        $browserFixture=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
                        $browserFixture['third_archive']=$thirdId;
                        $browserFixture['third_timeline']=$review;
                        self::assertGreaterThan(0,file_put_contents($file,json_encode($browserFixture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),LOCK_EX));
                    }
                }else{
                    self::assertStringStartsWith('ABSTAIN_',$thirdPair['state']);
                    $combined->assertUnprocessable()->assertJsonValidationErrors('timeline_additional_archives');
                }
                echo 'PI_REAL_THIRD_ARCHIVE_QUALIFICATION='.json_encode([
                    'archive_id'=>$thirdId,'source_sha256'=>$thirdPin,'pages'=>$selectedPages,
                    'replay'=>$receipt['replay_state'],'planning_matches'=>$thirdWorkspace['pagination']['targets_and_pagu']['match_count'],
                    'pair_state'=>$thirdPair['state'],'positive_three_source_admission'=>$positive,
                    'combined_http'=>$combined->getStatusCode(),'semantic_identity'=>'NOT_ESTABLISHED',
                    'numeric_admission'=>0,'production_admission'=>'DENIED'],JSON_UNESCAPED_UNICODE).PHP_EOL;
            }
            self::assertFalse($c['contradiction_asserted']);
            echo 'PI_REAL_MULTI_ARCHIVE_REVIEW='.json_encode(['state'=>$c['state'],'archives'=>[$left,$right],
                'source_raw'=>$c['source']['raw']??null,'comparison_raw'=>$c['comparison']['raw']??null,
                'complete_document_scope'=>false,'semantic_identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,
                'positive_pair_qualified'=>$c['state']==='DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED']).PHP_EOL;
        }finally{$flag===false?putenv('PI_PERSISTENT_CATALOGUE'):putenv('PI_PERSISTENT_CATALOGUE='.$flag);}
    }
}
