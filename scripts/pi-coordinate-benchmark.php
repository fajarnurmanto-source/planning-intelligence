<?php
declare(strict_types=1);

use App\Services\Pi\Development\PdfCoordinateEvidence;
use App\Services\Pi\Development\PdfNumberedTableGeometry;

require dirname(__DIR__).'/laravel/vendor/autoload.php';
if(!in_array($argc,[4,6],true)){fwrite(STDERR,"Usage: php scripts/pi-coordinate-benchmark.php <pdf> <sha256> <physical-pages> [first-page last-page]\n");exit(2);}
try{
    $sha=strtoupper($argv[2]);$pages=filter_var($argv[3],FILTER_VALIDATE_INT);
    if($pages===false||$pages<1)throw new RuntimeException('PI_BENCHMARK_PAGE_COUNT_HOLD');
    $first=$argc===6?filter_var($argv[4],FILTER_VALIDATE_INT):null;
    $last=$argc===6?filter_var($argv[5],FILTER_VALIDATE_INT):null;
    if($first===false||$last===false)throw new RuntimeException('PI_BENCHMARK_RANGE_HOLD');
    $g=(new PdfCoordinateEvidence)->read($argv[1],$sha,$pages,$first,$last);
    if($g['state']!=='CANDIDATE_ONLY'){
        echo json_encode($g,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;exit(3);
    }
    // Unqualified heuristic must never mutate the existing benchmark baseline.
    $overlapDiagnostics=[];
    foreach($g['pages'] as $nativePage){
        $diag=PdfCoordinateEvidence::overlapDiagnostic($nativePage['words']);
        if($diag['observed_pairs']>0||!$diag['complete']){
            $entry=['page'=>$nativePage['page']]+$diag;
            $overlapDiagnostics[]=$entry;
            fwrite(STDERR,'PI_GEOMETRY_OVERLAP_DIAGNOSTIC='.json_encode($entry,JSON_THROW_ON_ERROR).PHP_EOL);
        }
    }
    $r=(new PdfNumberedTableGeometry)->reconstruct($g);
    $summary=[];$money=[];$vectorAttempts=[];$diagnostics=[];$crossPage=[];$previous=null;$supplementIds=[];$extraMoney=[];$samePage=[];
    $continuation=new \App\Services\Pi\Development\PdfCrossPageContinuation;
    $semantics=new \App\Services\Pi\Development\PlanningHeaderColumnEvidence;
    $vector=new \App\Services\Pi\Development\PdfVectorGridEvidence;
    $geometry=new \App\Services\Pi\Development\PdfVectorTableGeometry;
    foreach($r['pages'] as $i=>$p){
        $vectorResult=null;$headerPath=[];
        // Bounded automatic fallback only on pages with a detected numbered header.
        if($p['reason']==='NO_CODE_ANCHORED_BANDS'){
            $grid=$vector->readPage($argv[1],$sha,$g['pages'][$i]);
            $alt=$geometry->reconstruct($g['pages'][$i],$grid);
            $vectorResult=$alt;
            if(count(array_filter($alt['logical_holds']??[],static fn($h)=>$h['reason']==='INDICATOR_NOT_QUALIFIED'))===1){
                $extra=$continuation->samePagePlaceholder($alt,$geometry->reconstruct($g['pages'][$i],$grid,true),$g['pages'][$i]);
                if($extra['state']==='POSITION_CANDIDATE'){
                    foreach($extra['word_ids'] as $id){
                        if(isset($supplementIds[$id]))throw new RuntimeException('PI_CROSS_PAGE_SUPPLEMENT_REUSE_HOLD');
                        $supplementIds[$id]=true;
                    }
                    $samePage[]=$extra;
                }
            }
            $headerPath=$semantics->vectorHeaderPath($g['pages'][$i],$grid,$alt['header_geometry']??[]);
            $vectorAttempts[]=['page'=>$p['page'],'attempts'=>$grid['attempts'],'state'=>$alt['state'],'reason'=>$alt['reason']];
            $diagnostics[]=['page'=>$p['page'],'state'=>$alt['state'],'reason'=>$alt['reason'],
                'word_counts'=>$alt['word_diagnostic_counts']??null,'unmapped_cells'=>$alt['unmapped_cells']??[],
                'subactivity_budgets'=>$alt['subactivity_budget_diagnostics']??[],
                'logical_recovered_words'=>$alt['logical_recovered_words']??0,'logical_records'=>$alt['logical_records']??[],'logical_holds'=>$alt['logical_holds']??[],
                'vertical_recovered_words'=>$alt['vertical_recovered_words']??0,'vertical_held_cells'=>$alt['vertical_held_cells']??0];
            if($alt['mapped_words']>0){
                $r['mapped_words']+=$alt['mapped_words']-$p['mapped_words'];
                $r['held_words']+=$alt['held_words']-$p['held_words'];
                $p=$alt;
            }
        }
        // Only consider pages where the existing vector path was actually selected, or
        // a zero-mapped vector candidate retained the same zero-mapped baseline.
        $qualifiedVector=$vectorResult!==null&&($p===$vectorResult||$p['mapped_words']===0)&&isset($vectorResult['position_cells']);
        if($previous!==null&&$qualifiedVector){
            $extra=$continuation->supplement($previous['result'],$vectorResult,$previous['native'],$g['pages'][$i]);
            if($extra['state']==='POSITION_CANDIDATE'){
                foreach($extra['word_ids'] as $id){
                    if(isset($supplementIds[$id]))throw new RuntimeException('PI_CROSS_PAGE_SUPPLEMENT_REUSE_HOLD');
                    $supplementIds[$id]=true;
                }
                $extra['semantic_cells']=[];
                foreach($extra['cells'] as $cell){
                    if(in_array($cell['column'],[5,6,7,8,9,15,16],true))
                        $extra['semantic_cells'][]=['column'=>$cell['column']]+$semantics->bindVectorCell($cell,$headerPath,$g['pages'][$i]['words']);
                    if(!in_array($cell['column'],[9,16],true))continue;
                    $extraMoney[]=['code_page'=>$extra['code_page'],'page'=>$extra['value_page'],'code'=>$extra['code'],
                        'column'=>$cell['column'],'raw'=>$cell['text'],'word_ids'=>$cell['word_ids'],
                        'row_binding'=>$extra['row_binding'],'semantic_binding'=>'NOT_ASSESSED'];
                }
            }
            $crossPage[]=['left_page'=>$previous['native']['page'],'right_page'=>$g['pages'][$i]['page']]+$extra;
        }
        $previous=$qualifiedVector?['result'=>$vectorResult,'native'=>$g['pages'][$i]]:null;
        $summary[]=['page'=>$p['page'],'state'=>$p['state'],'reason'=>$p['reason'],'mapped_words'=>$p['mapped_words'],'held_words'=>$p['held_words'],'code_anchored_bands'=>count($p['bands'])];
        foreach($p['bands'] as $band)foreach($band['cells'] as $cell){
            if(($cell['column_end']??$cell['column'])!==$cell['column']||!in_array($cell['column'],[9,16],true)||!preg_match('/\A-?\d{1,3}(?:\.\d{3})*,\d{2}\z/D',$cell['text']))continue;
            $money[]=['page'=>$p['page'],'code'=>$band['code'],'column'=>$cell['column'],'raw'=>$cell['text'],'word_ids'=>$cell['word_ids'],'row_binding'=>$cell['row_binding']??'EXISTING_GEOMETRY','semantic_binding'=>'NOT_ASSESSED'];
        }
    }
    if(count($supplementIds)>$r['held_words'])throw new RuntimeException('PI_CROSS_PAGE_GLOBAL_DENOMINATOR_HOLD');
    $reconciliation=$continuation->reconcile($diagnostics,array_merge($crossPage,$samePage));
    // Intersect the complete observed fragment IDs with reconstructed money
    // position candidates; retain the original denominator and raw tuples.
    $affected=[];$incomplete=[];
    foreach($overlapDiagnostics as $diag){
        foreach($diag['affected_word_ids'] as $id)$affected[$id]=true;
        if(!$diag['complete'])$incomplete[$diag['page']]=true;
    }
    $positionReview=[];
    foreach(array_merge($money,$extraMoney) as $candidate){
        $hits=array_values(array_filter($candidate['word_ids'],static fn($id)=>isset($affected[$id])));
        if($hits||isset($incomplete[$candidate['page']])){
            $positionReview[]=['page'=>$candidate['page'],'code'=>$candidate['code'],'column'=>$candidate['column'],
                'affected_word_ids'=>$hits,'state'=>'REVIEW_REQUIRED'];
        }
    }
    $overlapScope=['pages'=>count($overlapDiagnostics),'same_text_pairs'=>array_sum(array_column($overlapDiagnostics,'same_text_pairs')),
        'different_text_pairs'=>array_sum(array_column($overlapDiagnostics,'different_text_pairs')),
        'position_review_count'=>count($positionReview),'position_reviews'=>$positionReview,
        'incomplete_pages'=>array_keys($incomplete),'numeric_admission'=>0,'production_admission'=>'DENIED'];
    fwrite(STDERR,'PI_GEOMETRY_LOCALIZED_REVIEW='.json_encode($overlapScope,JSON_THROW_ON_ERROR).PHP_EOL);
    $receipt=['schema'=>'PI_COORDINATE_BENCHMARK_V1','source_sha256'=>$sha,'physical_pages'=>$g['physical_pages'],'document_physical_pages'=>$pages,'first_page'=>$g['first_page'],'last_page'=>$g['last_page'],'engine'=>$g['engine'],
        'overlap_diagnostics'=>$overlapDiagnostics,'overlap_review_scope'=>$overlapScope,'attempts'=>$g['attempts'],'vector_attempts'=>$vectorAttempts,'word_count'=>$r['word_count'],'mapped_words'=>$r['mapped_words'],'held_words'=>$r['held_words'],
        'vector_diagnostics'=>$diagnostics,'candidate_money_cells'=>count($money),'money_candidates'=>$money,'page_summary'=>$summary,'semantic_accuracy'=>'NOT_ASSESSED',
        'cross_page_scope_reconciliation'=>$reconciliation,
        'same_page_placeholder_supplement'=>$samePage,
        'cross_page_supplement'=>['attempts'=>$crossPage,'additional_word_count'=>count($supplementIds),
            'remaining_held_words'=>$r['held_words']-count($supplementIds),'money_candidates'=>$extraMoney,'baseline_mutation'=>false],
        'numeric_admission'=>0,'production_admission'=>'DENIED','qualification'=>'POSITION_CANDIDATES_ONLY'];
    echo json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
