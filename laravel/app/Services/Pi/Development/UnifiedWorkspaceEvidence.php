<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use Illuminate\Http\Request;
use RuntimeException;

/** Read a selected, existing verified document; never parse or duplicate its bytes. */
final class UnifiedWorkspaceEvidence
{
    /** The same six views can consume a committed, indexed job before final
     * archive publication. A bounded page of candidates is not a final case. */
    public function readPersistent(Request $request,string $workspace):array
    {
        $independent=$request->has('archive');
        $v=$request->validate(['archive'=>[$independent?'required':'prohibited','regex:/\A[A-F0-9]{64}\z/D'],
            'job'=>[$independent?'prohibited':'required','regex:/\A[A-F0-9]{64}\z/D'],
            'bundle'=>['prohibited'],'offset'=>['sometimes','integer','min:0','max:10000000'],
            'limit'=>['sometimes','integer','min:1','max:100'],
            'snapshot_sha256'=>['sometimes','regex:/\A[A-F0-9]{64}\z/D'],
            'planning_code'=>['sometimes','string','regex:/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D'],
            'planning_year'=>['sometimes','integer','min:1900','max:2200'],
            'planning_role'=>['sometimes','in:TARGET,PAGU'],
            'planning_indicator'=>['sometimes','string','min:1','max:120'],
            'planning_locator'=>['sometimes','string','regex:~\Apdf#page=[1-9]\d{0,4}/block=[1-9]\d{0,5}/row=[1-9]\d{0,4}\z~D'],
            'timeline_years'=>['required_with:timeline_as_of,timeline_additional_archives','array','list','min:1','max:12'],
            'timeline_years.*'=>['required','integer','min:2000','max:2100','distinct'],
            'timeline_as_of'=>['required_with:timeline_years,timeline_additional_archives','date_format:Y-m-d'],
            'timeline_additional_archives'=>['sometimes','array','list','min:1','max:4'],
            'timeline_additional_archives.*'=>['required','string','distinct','regex:/\A[A-F0-9]{64}\z/D'],
            'compare_archive'=>['required_with:compare_column','regex:/\A[A-F0-9]{64}\z/D'],
            'compare_column'=>['required_with:compare_archive','integer','min:1','max:200'],
            'source_cover_archive'=>['sometimes','regex:/\A[A-F0-9]{64}\z/D'],
            'comparison_cover_archive'=>['sometimes','regex:/\A[A-F0-9]{64}\z/D'],
            'compare_locator'=>['sometimes','string','regex:~\Apdf#page=[1-9]\d{0,4}/block=[1-9]\d{0,5}/row=[1-9]\d{0,4}\z~D']]);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503);
        abort_unless(in_array($request->user()->role,['analyst','institution_admin'],true),403);
        if(!$independent&&!UnifiedPdfPersistentCatalogue::enabled())throw new RuntimeException('PI_PERSISTENT_CATALOGUE_DISABLED');
        $root=(new DocumentEvidenceReplay)->tenantArchiveRoot((string)$request->user()->tenant_id);
        $service=new UnifiedPdfJob;$archiveRoot=$root;
        if($independent)[$root,$job,$snapshot]=$service->independentContext($root,$v['archive']);
        else{$job=$v['job'];$snapshot=$service->structuralSnapshot($root,$job);}
        $index=new UnifiedPdfPersistentCatalogue;
        $coverage=$index->workspaceCoverage($root,$job,$snapshot);
        if($coverage===null||isset($v['snapshot_sha256'])&&$v['snapshot_sha256']!==$coverage['snapshot_sha256'])
            throw new RuntimeException('PI_PERSISTENT_WORKSPACE_PREFIX_NOT_READY_OR_CHANGED');
        $domains=match($workspace){
            'planning'=>['targets_and_pagu'=>'planning','nomenclature'=>'nomenclature'],
            'fiscal'=>['accounts_and_amendments'=>'fiscal'],
            'regulatory'=>['nomenclature'=>'nomenclature'],
            'control'=>['planned_targets'=>'planning','budget_candidates'=>'fiscal','reported_performance'=>'performance'],
            'evaluation'=>['reported_performance'=>'performance','planned_targets'=>'planning'],
            'superior'=>['targets_and_pagu'=>'planning','accounts_and_amendments'=>'fiscal',
                'reported_performance'=>'performance','nomenclature'=>'nomenclature'],
            default=>throw new RuntimeException('PI_UNIFIED_WORKSPACE_UNKNOWN'),
        };
        $filter=[];
        foreach(['code','year','role','indicator','locator'] as $key)if(isset($v['planning_'.$key]))
            $filter[$key]=$key==='year'?(int)$v['planning_'.$key]:$v['planning_'.$key];
        abort_if($filter&&!in_array('planning',$domains,true),422);
        if(isset($v['compare_archive'])&&!($independent&&in_array('planning',$domains,true)
            &&array_keys($filter)===['locator']&&(int)($v['offset']??0)===0&&$v['compare_archive']!==$v['archive']))
            throw \Illuminate\Validation\ValidationException::withMessages(['compare_archive'=>'Pilih arsip pembanding yang berbeda dan satu baris target arsip sumber.']);
        abort_if((isset($v['compare_locator'])||isset($v['source_cover_archive'])||isset($v['comparison_cover_archive']))&&!isset($v['compare_archive']),422);
        $data=[];$pagination=[];$rowReview=null;$splitReview=null;$focusComplete=false;$offset=(int)($v['offset']??0);$limit=(int)($v['limit']??50);
        foreach($domains as $key=>$domain){
            $r=$index->domainCandidates($root,$job,$snapshot,$domain,$offset,$limit,$domain==='planning'?$filter:[]);
            if($r===null||$r['snapshot_sha256']!==$coverage['snapshot_sha256'])
                throw new RuntimeException('PI_PERSISTENT_WORKSPACE_PREFIX_NOT_READY_OR_CHANGED');
            $data[$key]=$r['records'];
            if($domain==='planning'&&isset($r['source_row_review'])){
                $rowReview=$r['source_row_review'];$focusComplete=$r['offset']===0&&$r['next_offset']===null;
            }
            if($domain==='planning'&&isset($r['split_target_review']))$splitReview=$r['split_target_review'];
            $pagination[$key]=array_intersect_key($r,array_flip(['match_count','offset','returned_count','next_offset']));
        }
        if(in_array($workspace,['control','evaluation'],true))$data['comparison_state']='NO_VERIFIED_PLAN_REALIZATION_BINDING';
        if($workspace==='superior')$data['comparison_state']='NO_VERIFIED_CROSS_DOMAIN_BINDING';
        $comparison=isset($v['compare_archive'])?$this->compareFocusedTarget($service,$index,$archiveRoot,$root,$v,$snapshot,$coverage,$focusComplete?$rowReview:null):null;
        $timeline=null;
        if(isset($v['timeline_years'])||isset($v['timeline_as_of'])){
            abort_unless(isset($v['timeline_years'],$v['timeline_as_of'])&&$independent&&
                in_array('planning',$domains,true)&&isset($comparison['source']['code'],$comparison['identity_review'])
                &&$comparison['identity_review']['state']==='LITERAL_DIMENSIONS_MATCH_SEMANTIC_IDENTITY_REVIEW_REQUIRED',422);
            $classifier=new \App\Services\Pi\Taxonomy\AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
            $timeline=$classifier->reviewPlanningTimeline($comparison['source']['code'],
                array_map('intval',$v['timeline_years']),$v['timeline_as_of']);
            // The reference registry is shared, not the tenant archive itself.
            // Each optional archive must independently pass the same literal
            // target review against the focused source. No archive discovery,
            // cover reuse from another original, or silent partial inclusion.
            $pins=[$comparison['source']['source_sha256'],$comparison['comparison']['source_sha256']];
            $additional=$v['timeline_additional_archives']??[];
            if(array_intersect($additional,[$v['archive'],$v['compare_archive']]))
                throw \Illuminate\Validation\ValidationException::withMessages(['timeline_additional_archives'=>'Arsip sumber dan pembanding tidak boleh dipilih kembali.']);
            // Current validated archive candidates are not historical registry
            // observations. Keep the two scopes separate, even at an old cutoff.
            $literalTarget=static fn(array $x):array=>array_intersect_key($x,array_flip(
                ['document_id','code','indicator','unit','year','raw','value_reference']));
            $relationshipSources=[
                ['archive_id'=>$v['archive'],'source_sha256'=>$pins[0],'snapshot_sha256'=>$comparison['source_snapshot_sha256'],
                    'state'=>'FOCUSED_SOURCE_LITERAL_REVIEW','literal_target'=>$literalTarget($comparison['source'])],
                ['archive_id'=>$v['compare_archive'],'source_sha256'=>$pins[1],'snapshot_sha256'=>$comparison['comparison_snapshot_sha256'],
                    'state'=>$comparison['state'],'literal_target'=>$literalTarget($comparison['comparison'])]
            ];
            foreach($additional as $id){
                [,,$extraSnapshot]=$service->independentContext($archiveRoot,$id);
                if(in_array($extraSnapshot['source_sha256'],$pins,true))
                    throw \Illuminate\Validation\ValidationException::withMessages(['timeline_additional_archives'=>'Arsip tambahan harus berasal dari dokumen asli yang berbeda.']);
                $extraRequest=$v;
                unset($extraRequest['compare_locator'],$extraRequest['comparison_cover_archive']);
                $extraRequest['compare_archive']=$id;
                $extra=$this->compareFocusedTarget($service,$index,$archiveRoot,$root,$extraRequest,$snapshot,$coverage,$focusComplete?$rowReview:null);
                if(($extra['identity_review']['state']??null)!=='LITERAL_DIMENSIONS_MATCH_SEMANTIC_IDENTITY_REVIEW_REQUIRED'
                    ||!in_array($extra['state'],['SAME_LITERAL_TARGET_REVIEW_REQUIRED','DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED'],true)
                    ||($extra['source']['source_sha256']??null)!==$pins[0]
                    ||in_array($extra['comparison']['source_sha256']??null,$pins,true))
                    throw \Illuminate\Validation\ValidationException::withMessages(['timeline_additional_archives'=>'Setiap arsip tambahan harus berbeda sumber dan memiliki kecocokan komponen target literal dengan sumber fokus.']);
                $pins[]=$extra['comparison']['source_sha256'];
                $relationshipSources[]=['archive_id'=>$id,'source_sha256'=>$extra['comparison']['source_sha256'],
                    'snapshot_sha256'=>$extra['comparison_snapshot_sha256'],'state'=>$extra['state'],'literal_target'=>$literalTarget($extra['comparison'])];
            }
            $timeline['relationship_sources']=$relationshipSources;
            $timeline['relationship_source_scope']='CURRENT_ARCHIVE_LITERAL_REVIEW_NOT_HISTORICAL_REGISTRY';
            foreach($timeline['periods'] as &$period){
                $period['observations']=array_values(array_filter($period['observations'],static fn($o)=>
                    in_array($o['selected_literal_evidence']['source_sha256']??$o['selected_region_evidence']['source_sha256']??null,$pins,true)));
                $period['state']=$period['observations']?'OBSERVED_LITERAL_REVIEW_REQUIRED':'NO_SCOPED_OBSERVATION';
            }
            unset($period);
            $timeline['same_year_artifact_review']['comparisons']=array_values(array_filter(
                $timeline['same_year_artifact_review']['comparisons'],static function($p)use($pins){
                    foreach($p['observations'] as $o)if(!in_array($o['selected_literal_evidence']['source_sha256']??$o['selected_region_evidence']['source_sha256']??null,$pins,true))return false;
                    return true;
                }));
            $timeline['same_year_artifact_review']['status']=$timeline['same_year_artifact_review']['comparisons']
                ?'SCOPED_ARTIFACT_COMPARISON_REVIEW_REQUIRED':'ABSTAIN_NO_SCOPED_ARTIFACT_PAIR';
            $timeline['scope']=$additional?'MULTI_SOURCE_PINNED_LOCAL_REGISTRY_NOT_COMPLETE_DOCUMENT_INVENTORY':'PAIR_SOURCE_PINNED_LOCAL_REGISTRY_NOT_COMPLETE_DOCUMENT_INVENTORY';
            $timeline['relationship_review']=$classifier->reviewTimelineRelationships($timeline['periods'],$pins);
        }
        $definitionCatalogue=null;
        if(in_array('planning',$domains,true)){
            $definitionCatalogue=['state'=>'NO_SOURCE_PINNED_DEFINITION_RECEIPTS','receipts'=>[],
                'scope'=>'RETAINED_REFERENCE_REGISTRY_ONLY_NOT_INDEXED_PAGE_EVIDENCE','numeric_admission'=>0,'production_admission'=>'DENIED'];
            try{
                $classifier=new \App\Services\Pi\Taxonomy\AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
                $catalogue=$classifier->catalogue();
                foreach($catalogue['selected_indicator_definition_formula_evidence']??[] as $receipt){
                    if($receipt['source_sha256']!==$snapshot['source_sha256']||$receipt['physical_pages']!==$snapshot['physical_pages'])continue;
                    $definitionCatalogue['receipts'][]=$receipt;
                }
                if($definitionCatalogue['receipts'])$definitionCatalogue['state']='SOURCE_PINNED_DEFINITION_RECEIPTS_AVAILABLE';
            }catch(RuntimeException $e){$definitionCatalogue['state']='LOCAL_REFERENCE_UNAVAILABLE';}
        }
        if($independent)$service->independentReceipt($archiveRoot,$v['archive']);
        return ($independent?['archive_id'=>$v['archive']]:[])+['schema'=>'PI_PERSISTENT_WORKSPACE_EVIDENCE_V1','workspace'=>$workspace,
            'job_id'=>$job,'source_sha256'=>$snapshot['source_sha256'],'document_id'=>$snapshot['document_id'],
            'physical_pages'=>$snapshot['physical_pages'],'completed_pages'=>$snapshot['completed_pages'],
            'complete_document_scope'=>$snapshot['complete_document_scope'],
            'state'=>$independent?'INDEPENDENT_SEGMENTED_EVIDENCE_CANDIDATES':'INDEXED_PREFIX_CANDIDATES_NOT_FINAL_ARCHIVE','interpretation_version'=>2,
            'identity_state'=>in_array($workspace,['regulatory','superior'],true)?'DEFERRED_TO_ARCHIVED_IDENTITY_REVIEW':'NOT_REQUESTED',
            'data'=>$data,'pagination'=>$pagination,'planning_filter'=>$filter,'source_row_review'=>$rowReview,'archive_comparison'=>$comparison,'planning_timeline'=>$timeline,'source_definition_catalogue'=>$definitionCatalogue,'semantic_verification'=>'NOT_PERFORMED',
            'numeric_admission'=>0,'production_admission'=>'DENIED']+($splitReview!==null?['split_target_review'=>$splitReview]:[])+$coverage+array_intersect_key($snapshot,array_flip(['selected_pages','target_pages','observed_pages','complete_selected_scope','selected_scope_mode']));
    }

    /** Explicitly selected independent archives in the authenticated tenant.
     * A lexical target comparison is never identity, adoption or performance. */
    private function compareFocusedTarget(UnifiedPdfJob $jobs,UnifiedPdfPersistentCatalogue $index,string $root,string $sourceRoot,
        array $v,array $snapshot,array $coverage,?array $review):array
    {
        $result=['schema'=>'PI_MULTI_ARCHIVE_TARGET_REVIEW_V1','state'=>'ABSTAIN_SOURCE_COMPONENTS_HELD',
            'source_archive'=>$v['archive'],'comparison_archive'=>$v['compare_archive'],
            'source_snapshot_sha256'=>$coverage['snapshot_sha256'],'comparison_snapshot_sha256'=>null,
            'source'=>null,'comparison'=>null,'comparison_candidate_count'=>null,
            'scope'=>'EXPLICIT_TWO_ARCHIVE_SELECTED_TARGET_ONLY','identity'=>'NOT_ESTABLISHED',
            'organization_scope'=>'NOT_VERIFIED','document_stage'=>'NOT_VERIFIED','operational_definition'=>'NOT_VERIFIED',
            'contradiction_asserted'=>false,'numeric_comparison'=>'BLOCKED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        // Resolve both paths under the same tenant even if the source is held.
        [$otherRoot,$otherJob,$otherSnapshot]=$jobs->independentContext($root,$v['compare_archive']);
        $otherCoverage=$index->workspaceCoverage($otherRoot,$otherJob,$otherSnapshot);
        if($otherCoverage===null)throw new RuntimeException('PI_COMPARE_ARCHIVE_INDEX_HOLD');
        $result['comparison_snapshot_sha256']=$otherCoverage['snapshot_sha256'];
        $result['coverage']=['source_complete_document_scope'=>$snapshot['complete_document_scope'],
            'comparison_complete_document_scope'=>$otherSnapshot['complete_document_scope']];
        $leftCover=$index->planningCoverReview($sourceRoot,$snapshot['job_id'],$snapshot);
        $rightCover=$index->planningCoverReview($otherRoot,$otherJob,$otherSnapshot);
        $result['cover_review']=['source'=>$leftCover,'comparison'=>$rightCover,'organization_label_relation'=>'NOT_ESTABLISHED'];

        // Explicitly selected companion cover archives must be independent
        // verified observations of the exact same original as their target.
        foreach(['source'=>$snapshot,'comparison'=>$otherSnapshot] as $side=>$targetSnapshot){
            $key=$side==='source'?'source_cover_archive':'comparison_cover_archive';
            $automatic=false;
            if(!isset($v[$key])){
                if($result['cover_review'][$side]['observed_cover_pages'])continue;
                $discovery=$jobs->discoverCoverCompanion($root,$targetSnapshot);
                $result['cover_review'][$side.'_discovery']=$discovery;
                if($discovery['state']!=='UNIQUE_PAGE_ONE_COMPANION_CANDIDATE')continue;
                $v[$key]=$discovery['archive_id'];$automatic=true;
            }
            [$coverRoot,$coverJob,$coverSnapshot]=$jobs->independentContext($root,$v[$key]);
            if($coverSnapshot['source_sha256']!==$targetSnapshot['source_sha256']
                ||$coverSnapshot['physical_pages']!==$targetSnapshot['physical_pages'])
                throw \Illuminate\Validation\ValidationException::withMessages([$key=>'Arsip sampul harus berasal dari dokumen asli yang sama.']);
            $cover=$index->planningCoverReview($coverRoot,$coverJob,$coverSnapshot);
            if(!$cover['observed_cover_pages'])
                throw \Illuminate\Validation\ValidationException::withMessages([$key=>'Arsip sampul tidak memuat halaman awal.']);
            $result['cover_review'][$side]=$cover;
            $result['cover_review'][$side.'_archive']=$v[$key];
            $result['cover_review'][$side.'_basis']=$automatic?'AUTO_EXACT_SAME_ORIGINAL_COMPANION_ARCHIVE':'EXACT_SAME_ORIGINAL_COMPANION_ARCHIVE';
            if($side==='source')$leftCover=$cover;else $rightCover=$cover;
        }

        $aOrg=$leftCover['organization_label'];$bOrg=$rightCover['organization_label'];
        if(!$leftCover['truncated']&&!$rightCover['truncated']&&$aOrg['state']==='UNIQUE_LITERAL_HINT'&&$bOrg['state']==='UNIQUE_LITERAL_HINT')
            $result['cover_review']['organization_label_relation']=$aOrg['candidates'][0]['label']===$bOrg['candidates'][0]['label']
                ?'SAME_LITERAL_LABEL_REVIEW_REQUIRED':'DIFFERENT_LITERAL_LABEL_REVIEW_REQUIRED';
        if($snapshot['source_sha256']===$otherSnapshot['source_sha256']){
            $result['state']='ABSTAIN_SAME_ORIGINAL_SOURCE';return $result;
        }
        $column=(int)$v['compare_column'];
        $left=array_values(array_filter($review['object_checks']??[],static fn($o)=>$o['column']===$column));
        if(count($left)!==1||$left[0]['state']!=='OBJECT_COMPONENT_CANDIDATE'||$left[0]['holds']
            ||$left[0]['header_binding']['state']!=='CONSISTENT_HEADER_PAIR_CANDIDATE'
            ||$left[0]['header_binding']['role']!=='TARGET'||$left[0]['unit_reference']===null)return $result;
        $a=$left[0];$year=$a['header_binding']['year'];
        $pin=static fn(array $o,array $snap):array=>['document_id'=>$snap['document_id'],'source_sha256'=>$snap['source_sha256'],
            'code'=>$o['code'],'indicator'=>$o['indicator'],'unit'=>$o['literal_indicator_unit'],'year'=>$o['header_binding']['year'],
            'raw'=>$o['raw'],'value_reference'=>$o['value_reference'],'code_reference'=>$o['code_reference'],
            'indicator_reference'=>$o['indicator_reference'],'unit_reference'=>$o['unit_reference'],
            'year_reference'=>$o['year_reference'],'role_reference'=>$o['role_reference']];
        $result['source']=$pin($a,$snapshot);
        $filter=['code'=>$a['code'],'year'=>$year,'role'=>'TARGET'];
        $candidates=$index->domainCandidates($otherRoot,$otherJob,$otherSnapshot,'planning',0,50,$filter);
        if($candidates===null||$candidates['snapshot_sha256']!==$otherCoverage['snapshot_sha256'])
            throw new RuntimeException('PI_COMPARE_ARCHIVE_INDEX_HOLD');
        $result['comparison_candidate_count']=$candidates['match_count'];
        if($candidates['match_count']>50){$result['state']='ABSTAIN_COMPARISON_SCOPE_LIMIT';return $result;}
        $normalize=static fn(string $v):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$v)??''));
        $matches=array_values(array_filter($candidates['records'],static fn($r)=>
            $normalize($r['indicator'])===$normalize($a['indicator'])&&$r['unit']===$a['literal_indicator_unit']));
        $discovered=false;
        if(!isset($v['compare_locator'])&&!$matches&&$candidates['match_count']===0
            &&($otherSnapshot['selected_scope_mode']??null)==='CONTIGUOUS_RANGE_V1'){
            $label=trim(preg_replace('/\s*\([^()]+\)\s*$/u','',$a['indicator'])??'');
            $discovery=$index->discoverSplitTarget($otherRoot,$otherJob,$otherSnapshot,$a['code'],$year,$label,$a['literal_indicator_unit']);
            $result['split_discovery']=$discovery;
            if($discovery['state']!=='UNIQUE_SELECTED_INTERVAL_LITERAL_CANDIDATE'){
                $result['state']='ABSTAIN_'.$discovery['state'];return $result;
            }
            $v['compare_locator']=$discovery['locator'];$discovered=true;
        }
        // Explicit two-row review only. Never silently substitute an unindexed
        // row for a legacy search result or assert document-wide uniqueness.
        if(isset($v['compare_locator'])){
            $focus=$index->domainCandidates($otherRoot,$otherJob,$otherSnapshot,'planning',0,50,['locator'=>$v['compare_locator']]);
            if($focus===null||$focus['snapshot_sha256']!==$otherCoverage['snapshot_sha256'])
                throw new RuntimeException('PI_COMPARE_ARCHIVE_INDEX_HOLD');
            $split=$focus['split_target_review']??null;
            $result['scope']=$discovered?'AUTO_MATCH_COMPLETE_SELECTED_INTERVAL_ONLY':'EXPLICIT_TWO_ARCHIVE_TWO_ROW_LITERAL_REVIEW';
            $result['state']='ABSTAIN_COMPARISON_COMPONENTS_HELD';
            if($matches||$focus['match_count']!==0||($split['state']??null)!=='SPLIT_CODE_TARGET_COMPONENT_REVIEW_REQUIRED'
                ||!($split['value']['value_anchor']??false)||!($split['value']['indicator_anchor']??false)
                ||count($split['code']['references']??[])!==5)return $result;
            $label=trim(preg_replace('/\s*\([^()]+\)\s*$/u','',$a['indicator'])??'');
            if($split['code']['literal']!==$a['code']||$split['header']['year']!==$year
                ||$split['header']['role']!=='TARGET'||$split['value']['unit']!==$a['literal_indicator_unit']
                ||$normalize($split['value']['indicator']['literal'])!==$normalize($label)){
                $result['state']='ABSTAIN_EXPLICIT_ROW_LITERAL_MISMATCH';return $result;
            }
            $result['comparison']=['document_id'=>$otherSnapshot['document_id'],'source_sha256'=>$otherSnapshot['source_sha256'],
                'code'=>$split['code']['literal'],'indicator'=>$split['value']['indicator']['literal'],
                'unit'=>$split['value']['unit'],'year'=>$year,'raw'=>$split['value']['raw'],
                'value_reference'=>$split['value']+['page'=>(int)substr($split['value']['locator'],9)],'code_reference'=>$split['code']['references'],
                'indicator_reference'=>$split['value']['indicator'],'unit_reference'=>$split['value'],
                'year_reference'=>$split['header']+['page'=>(int)substr($split['header']['locator'],9)],'role_reference'=>$split['header']+['page'=>(int)substr($split['header']['locator'],9)]];
            $result['state']=$a['raw']===$split['value']['raw']?'SAME_LITERAL_TARGET_REVIEW_REQUIRED':'DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED';
            $result['comparison_header_lineage']=$split['header_lineage']??null;
            $result['identity_review']=$this->literalPairIdentityReview($result);
        $result['narrative_review']=[
            'source'=>$index->planningNarrativeReview($sourceRoot,$snapshot['job_id'],$snapshot),
            'comparison'=>$index->planningNarrativeReview($otherRoot,$otherJob,$otherSnapshot),
            'artifact_relation'=>'NOT_VERIFIED','numeric_admission'=>0,'production_admission'=>'DENIED'];
            $jobs->independentReceipt($root,$v['compare_archive']);
            return $result;
        }
        if(count($matches)!==1){
            $result['state']=$matches?'ABSTAIN_AMBIGUOUS_TARGET_CANDIDATES':'ABSTAIN_NO_EXACT_LITERAL_CANDIDATE';
            return $result;
        }
        $match=$matches[0];
        $focus=$index->domainCandidates($otherRoot,$otherJob,$otherSnapshot,'planning',0,50,$filter+['locator'=>$match['locator']]);
        if($focus===null||$focus['snapshot_sha256']!==$otherCoverage['snapshot_sha256'])
            throw new RuntimeException('PI_COMPARE_ARCHIVE_INDEX_HOLD');
        $right=array_values(array_filter($focus['source_row_review']['object_checks']??[],static fn($o)=>$o['column']===$match['column']));
        if(count($right)!==1||$right[0]['state']!=='OBJECT_COMPONENT_CANDIDATE'||$right[0]['holds']
            ||$right[0]['header_binding']['state']!=='CONSISTENT_HEADER_PAIR_CANDIDATE'
            ||$right[0]['header_binding']['role']!=='TARGET'||$right[0]['unit_reference']===null){
            $result['state']='ABSTAIN_COMPARISON_COMPONENTS_HELD';return $result;
        }
        $b=$right[0];
        if($b['code']!==$match['code']||$b['raw']!==$match['raw']||$b['header_binding']['year']!==$year
            ||$normalize($b['indicator'])!==$normalize($a['indicator'])||$b['literal_indicator_unit']!==$a['literal_indicator_unit']
            ||$b['value_reference']['locator']!==$match['locator'])throw new RuntimeException('PI_COMPARE_FOCUS_PIN_HOLD');
        $result['comparison']=$pin($b,$otherSnapshot);
        $result['state']=$a['raw']===$b['raw']?'SAME_LITERAL_TARGET_REVIEW_REQUIRED':'DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED';
        $result['identity_review']=$this->literalPairIdentityReview($result);
        $result['narrative_review']=[
            'source'=>$index->planningNarrativeReview($sourceRoot,$snapshot['job_id'],$snapshot),
            'comparison'=>$index->planningNarrativeReview($otherRoot,$otherJob,$otherSnapshot),
            'artifact_relation'=>'NOT_VERIFIED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        // A fresh integrity observation; no comparison or review is persisted.
        $jobs->independentReceipt($root,$v['compare_archive']);
        return $result;
    }

    /** Distinguish positive literal alignment from the remaining evidence
     * required to assert semantic identity or calculate target differences. */
    private function literalPairIdentityReview(array $result):array
    {
        $left=$result['source'];$right=$result['comparison'];
        $normal=static fn(string $s):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$s)??''));
        $label=static fn(string $s):string=>trim(preg_replace('/\s*\([^()]+\)\s*$/u','',$s)??'');
        $dimensions=['code_literal_equal'=>$left['code']===$right['code'],
            'indicator_label_equal'=>$normal($label($left['indicator']))===$normal($label($right['indicator'])),
            'unit_literal_equal'=>$left['unit']===$right['unit'],
            'year_equal'=>$left['year']===$right['year'],'role'=>'TARGET',
            'independent_originals'=>$left['source_sha256']!==$right['source_sha256']];
        if(in_array(false,$dimensions,true))throw new RuntimeException('PI_COMPARE_LITERAL_DIMENSION_HOLD');
        $cover=$result['cover_review'];
        // A jurisdiction suffix is a literal hint only, not an OPD crosswalk.
        // Preserve both original labels and their evidence references.
        $orgHints=[];
        foreach(['source','comparison'] as $side){
            $c=$cover[$side];
            $org=$c['organization_label'];
            $orgHints[$side]=(!$c['truncated']&&$org['state']==='UNIQUE_LITERAL_HINT')
                ?$org['candidates'][0]:null;
        }
        $orgRelation='INSUFFICIENT_UNIQUE_COVER_HINTS';
        if($orgHints['source']!==null&&$orgHints['comparison']!==null){
            $a=$normal($orgHints['source']['label']);$b=$normal($orgHints['comparison']['label']);
            $suffix=' kota yogyakarta';
            $strip=static fn(string $v):string=>str_ends_with($v,$suffix)?substr($v,0,-strlen($suffix)):$v;
            $orgRelation=$a===$b?'EXACT_NORMALIZED_LITERAL_HINT':
                ($strip($a)===$strip($b)&&$strip($a)!==''?'YOGYAKARTA_CITY_SUFFIX_ONLY_HINT':'DISTINCT_LITERAL_HINTS');
        }
        // Check each explicit title period independently against the target
        // year. Never infer adoption, applicability, or artifact equivalence.
        $periodReview=[];
        foreach(['source'=>$left,'comparison'=>$right] as $side=>$target){
            $c=$cover[$side];$hint=$c['title_period_hint']??null;
            $ref=null;$state='INSUFFICIENT_UNIQUE_TITLE_PERIOD';
            if(!$c['truncated']&&($hint['state']??null)==='UNIQUE_LITERAL_HINT'){
                $candidate=$hint['candidates'][0]??null;
                if(is_array($candidate)&&preg_match('/\A(20\d{2}):(20\d{2})\z/D',$candidate['label']??'',$m)
                    &&(int)$m[1]<=(int)$m[2]&&(int)$m[2]-(int)$m[1]<=30){
                    $ref=$candidate;
                    $state=$target['year']>=(int)$m[1]&&$target['year']<=(int)$m[2]
                        ?'TARGET_YEAR_WITHIN_LITERAL_TITLE_PERIOD':'TARGET_YEAR_OUTSIDE_LITERAL_TITLE_PERIOD';
                }
            }
            $periodReview[$side]=['state'=>$state,'target_year'=>$target['year'],'reference'=>$ref];
        }
        // Definitions are evidence only for their exact original and indicator.
        // A related activity's tonnage definition must not be attributed to a
        // subactivity measured in groups merely because both concern waste.
        $hierarchyReview=['schema'=>'PI_PAIR_HIERARCHY_REVIEW_V1','state'=>'LOCAL_REFERENCE_UNAVAILABLE',
            'registry_shared_not_independent'=>true,'effective_version_selected'=>false,
            'hierarchy_membership'=>'NOT_VERIFIED','legal_applicability'=>'NOT_ASSESSED',
            'semantic_identity'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        $definitionReview=[];
        try{
            $classifier=new \App\Services\Pi\Taxonomy\AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
            $hierarchyReview=$classifier->reviewPairHierarchy($left['code'],$left['year'])+['state'=>'SHARED_REGISTRY_REVIEW_REQUIRED'];
            $hierarchyReview['scoped_authority_crosswalk']=$classifier->reviewScopedAuthorityCrosswalk($left,$right);
            $receipts=$classifier->catalogue()['selected_indicator_definition_formula_evidence']??[];
            foreach(['source'=>$left,'comparison'=>$right] as $side=>$target){
                $sameSource=0;$exact=[];
                foreach($receipts as $receipt){
                    if(($receipt['source_sha256']??null)!==$target['source_sha256'])continue;
                    ++$sameSource;
                    foreach($receipt['observations']??[] as $observation){
                        $literal=$observation['indicator']['literal']??null;
                        if(!is_string($literal)||$normal($literal)!==$normal($label($target['indicator'])))continue;
                        $exact[]=['source_sha256'=>$receipt['source_sha256'],'page'=>$receipt['page'],
                            'observation'=>$observation];
                    }
                }
                $definitionReview[$side]=['state'=>count($exact)===1?'EXACT_LITERAL_DEFINITION_REFERENCE_REVIEW_REQUIRED':
                    (count($exact)>1?'AMBIGUOUS_LITERAL_DEFINITION_REFERENCES':($sameSource?'SOURCE_RECEIPTS_EXIST_NO_EXACT_INDICATOR':'NO_SOURCE_PINNED_DEFINITION_RECEIPT')),
                    'source_receipt_count'=>$sameSource,'exact_matches'=>count($exact),
                    'reference'=>count($exact)===1?$exact[0]:null,'measurement_scope'=>'NOT_ESTABLISHED'];
            }
        }catch(RuntimeException $e){
            foreach(['source','comparison'] as $side)$definitionReview[$side]=['state'=>'LOCAL_REFERENCE_UNAVAILABLE',
                'source_receipt_count'=>0,'exact_matches'=>0,'reference'=>null,'measurement_scope'=>'NOT_ESTABLISHED'];
        }
        return ['state'=>'LITERAL_DIMENSIONS_MATCH_SEMANTIC_IDENTITY_REVIEW_REQUIRED',
            'hierarchy_review'=>$hierarchyReview,
            'operational_definition_review'=>$definitionReview,
            'title_period_review'=>['source'=>$periodReview['source'],'comparison'=>$periodReview['comparison'],
                'legal_applicability'=>'NOT_ASSESSED','version_verified'=>false],
            'organization_hint_review'=>['state'=>$orgRelation,'references'=>$orgHints,
                'identity'=>'NOT_ESTABLISHED','crosswalk_verified'=>false],
            'literal_dimensions'=>$dimensions,
            'source_scope'=>$result['coverage'],
            'organization_literal_relation'=>$cover['organization_label_relation'],
            'missing_semantic_evidence'=>['VERIFIED_ORGANIZATION_IDENTITY','VERIFIED_DOCUMENT_STAGE_AND_VERSION',
                'VERIFIED_OPERATIONAL_DEFINITION_AND_MEASUREMENT_SCOPE','VERIFIED_RELATION_BETWEEN_PLANNING_ARTIFACTS'],
            'semantic_identity'=>'NOT_ESTABLISHED','contradiction_asserted'=>false,'numeric_comparison'=>'BLOCKED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    public function read(Request $request,string $workspace):array
    {
        if($request->has('job')||$request->has('archive'))return $this->readPersistent($request,$workspace);
        $v=$request->validate(['bundle'=>['required','string','regex:/\A[A-F0-9]{64}\z/D'],'compare_archive'=>['prohibited'],'compare_column'=>['prohibited'],'timeline_years'=>['prohibited'],'timeline_as_of'=>['prohibited'],'timeline_additional_archives'=>['prohibited']]);
        abort_unless(config('pi.document_evidence.enabled',false)===true,503);
        abort_unless(in_array($request->user()->role,['viewer','analyst','reviewer','institution_admin'],true),403);
        $reader=new DocumentEvidenceReplay;
        $root=$reader->tenantArchiveRoot((string)$request->user()->tenant_id);
        $b=$reader->inspectDocument($root,$v['bundle']);
        if(($b['format']??null)!=='pdf')return (new MultiformatWorkspaceEvidence)->read($root,$b,$workspace);
        if(($b['extraction_scope']??null)!=='PDF_UNIFIED')throw new RuntimeException('PI_UNIFIED_WORKSPACE_SCOPE');
        // The archived interpretation remains immutable; consumers use the current
        // domain interpretation of the same verified observations.
        $d=(new UnifiedPdfEvidence)->domain($b['catalogue'],2);
        $identity=static fn()=>(new \App\Services\Pi\Discovery\PublicationIdentityHints)->fromCatalogue($b['catalogue'],$b['source_sha256']);
        $data=match($workspace){
            'planning'=>['targets_and_pagu'=>$d['planning'],'nomenclature'=>$d['nomenclature']],
            'fiscal'=>['accounts_and_amendments'=>$d['fiscal']],
            'regulatory'=>['identity'=>$identity(),'nomenclature'=>$d['nomenclature']],
            'control'=>['planned_targets'=>$d['planning'],'budget_candidates'=>$d['fiscal'],'reported_performance'=>$d['performance'],
                'comparison_state'=>'NO_VERIFIED_PLAN_REALIZATION_BINDING'],
            'evaluation'=>['reported_performance'=>$d['performance'],'planned_targets'=>$d['planning'],
                'comparison_state'=>'NO_VERIFIED_PLAN_REALIZATION_BINDING'],
            'superior'=>['identity'=>$identity(),'targets_and_pagu'=>$d['planning'],'accounts_and_amendments'=>$d['fiscal'],
                'reported_performance'=>$d['performance'],'nomenclature'=>$d['nomenclature'],
                'comparison_state'=>'NO_VERIFIED_CROSS_DOMAIN_BINDING'],
            default=>throw new RuntimeException('PI_UNIFIED_WORKSPACE_UNKNOWN'),
        };
        return ['schema'=>'PI_UNIFIED_WORKSPACE_EVIDENCE_V1','workspace'=>$workspace,
            'bundle_id'=>$b['bundle_id'],'source_sha256'=>$b['source_sha256'],'document_id'=>$b['document_id'],
            'physical_pages'=>$b['physical_pages'],'selected_pages'=>$b['unified_pdf']['coverage']['selected_pages'],
            'complete_document_scope'=>$b['unified_pdf']['coverage']['complete_document_scope'],
            'table_holds'=>$b['unified_pdf']['coverage']['table_holds']??[],
            'structural_coverage'=>$b['unified_pdf']['coverage']['structural_coverage']??'NOT_INDEPENDENTLY_VERIFIED',
            'archived_domain_version'=>$b['unified_pdf']['domain_version'],'interpretation_version'=>2,
            'state'=>'DOCUMENT_EVIDENCE_CANDIDATES','data'=>$data,
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
