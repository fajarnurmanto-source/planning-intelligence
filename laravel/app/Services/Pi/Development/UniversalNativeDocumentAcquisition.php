<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Read-only entry point for U1 native document acquisition. */
final class UniversalNativeDocumentAcquisition
{
    public function acquire(string $id,string $path,string $sha,?int $pages=null):array
    {
        $sha=strtoupper($sha);
        $format=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        $scenario=match($format){
            'pdf'=>'A01','xlsx'=>'A08','docx'=>'A09',
            default=>throw new RuntimeException('PI_NATIVE_FORMAT_HOLD')
        };
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!is_file($path)||!is_readable($path)
            ||strtoupper(hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_NATIVE_SOURCE_HOLD');
        $reader=new DocumentEvidenceCatalogue;
        $coverage=null;
        $receipt=(new UniversalAcquisitionRecovery)->execute($scenario,$sha,[
            'NATIVE_CATALOGUE'=>function()use($reader,$id,$path,$sha,$pages,&$coverage):array{
                $c=$reader->read($id,$path,$sha,$pages);
                $coverage=$c['coverage'];
                return ['state'=>$c['records']?'CANDIDATE':'HOLD','reason'=>'EMPTY_CATALOGUE',
                    'source_sha256'=>$c['source_sha256'],'records'=>$c['records'],
                    'fragment_count'=>$c['fragment_count'],'coverage'=>$coverage,
                    'numeric_admission'=>$c['numeric_admission'],'production_admission'=>$c['production_admission']];
            }
        ],function(array $r)use($id,$sha,$format,$pages):array{
            return $this->validate($r,$id,$sha,$format,$pages);
        });
        if(!is_file($path)||strtoupper(hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_NATIVE_SOURCE_DRIFT_HOLD');
        $receipt['coverage']=$coverage;
        $receipt['fallback_availability']='NO_QUALIFIED_ALTERNATIVE_REGISTERED';
        $receipt['source_mutation']=false;
        $receipt['semantic_accuracy']='NOT_ASSESSED';
        $receipt['qualification']='CANDIDATE_ONLY_NOT_REAL_ACCEPTANCE';
        return $receipt;
    }


    /**
     * Stream a bounded physical-page window. Native and OCR remain separate evidence views;
     * an OCR candidate never replaces native text. A blank native page triggers local OCR only
     * within an explicitly supplied budget. Nonblank hybrid pages require explicit selection.
     */
    public function pdfPages(string $id,string $path,string $sha,int $pages,int $first,int $last,
        int $ocrBudget=0,array $additionalVisualPages=[],bool $probeImages=false,bool $autoOrientation=false,array $nativeTablePages=[]):\Generator
    {
        $sha=strtoupper($sha);
        $this->pdfWindowContract($pages,$first,$last,$ocrBudget,$additionalVisualPages);
        $this->pdfWindowContract($pages,$first,$last,0,$nativeTablePages);
        if(count($nativeTablePages)>4)throw new RuntimeException('PI_NATIVE_GRID_BUDGET_HOLD');
        if(!is_file($path)||is_link($path)||strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='pdf'
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||strtoupper((string)hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_NATIVE_WINDOW_SOURCE_HOLD');
        $inventory=(new PdfCoordinateEvidence)->read($path,$sha,$pages,$first,$last);
        $visual=new VisualDocumentEvidence;
        $probe=$probeImages?$visual->probePdfImages($path,$sha,$first,$last):['state'=>'NOT_REQUESTED','pages'=>[]];
        $auto=[];
        foreach($probe['pages'] as $p)if($p['substantial_image_objects']>0)$auto[]=$p['page'];
        $selected=array_values(array_unique(array_merge($additionalVisualPages,$auto)));
        foreach($this->composePdfPages($id,$sha,$pages,$first,$last,$inventory,$ocrBudget,$selected,
            fn(int $page):array=>$visual->read($path,$sha,$page,$pages,$autoOrientation)) as $receipt){
            if(strtoupper((string)hash_file('sha256',$path))!==$sha)
                throw new RuntimeException('PI_NATIVE_WINDOW_SOURCE_DRIFT_HOLD');
            $receipt['image_probe_state']=$probe['state'];
            $receipt['image_probe_page']=array_values(array_filter($probe['pages'],static fn($p)=>$p['page']===$receipt['page']))[0]??null;
            $receipt['visual_selection_basis']=in_array($receipt['page'],$additionalVisualPages,true)?'EXPLICIT':
                (in_array($receipt['page'],$auto,true)?'SUBSTANTIAL_IMAGE_OBJECT_SIGNAL':'NATIVE_ROUTE');
            if(in_array($receipt['page'],$nativeTablePages,true)){
                $p=$inventory['pages'][$receipt['page']-$first]??null;
                if(($inventory['state']??null)==='CANDIDATE_ONLY'&&($p['state']??null)==='GEOMETRY_CANDIDATE'){
                    $one=array_replace($inventory,['pages'=>[$p],'physical_pages'=>1,'word_count'=>count($p['words']),
                        'first_page'=>$p['page'],'last_page'=>$p['page']]);
                    $receipt['native_table']=$visual->readNativeGrid($path,$sha,$pages,$one);
                }else $receipt['native_table']=['state'=>'HOLD','reason'=>'NATIVE_GEOMETRY_NOT_QUALIFIED',
                    'page'=>$receipt['page'],'source_sha256'=>$sha,'numeric_admission'=>0,'production_admission'=>'DENIED'];
            }
            yield $receipt;
        }
    }

    /** Reusable deterministic assembly; the caller supplies a source-pinned native inventory. */
    public function composePdfPages(string $id,string $sha,int $pages,int $first,int $last,array $inventory,
        int $ocrBudget,array $additionalVisualPages,callable $readVisual):\Generator
    {
        $this->pdfWindowContract($pages,$first,$last,$ocrBudget,$additionalVisualPages);
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/D',$id)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)
            ||($inventory['schema']??null)!=='PI_PDF_COORDINATE_V1'||($inventory['source_sha256']??null)!==$sha
            ||($inventory['numeric_admission']??null)!==0||($inventory['production_admission']??null)!=='DENIED')
            throw new RuntimeException('PI_NATIVE_WINDOW_CONTRACT_HOLD');
        $nativeState=$inventory['state']??null;
        if($nativeState==='CANDIDATE_ONLY'){
            $nativePages=$inventory['pages']??null;
            if(!is_array($nativePages)||!array_is_list($nativePages)||count($nativePages)!==$last-$first+1
                ||($inventory['first_page']??null)!==$first||($inventory['last_page']??null)!==$last
                ||($inventory['physical_pages']??null)!==count($nativePages)
                ||($inventory['document_physical_pages']??null)!==$pages
                ||($inventory['rotation_correction']??null)!=='NOT_PERFORMED'
                ||($inventory['grid_detection']??null)!=='NOT_PERFORMED')
                throw new RuntimeException('PI_NATIVE_WINDOW_DENOMINATOR_HOLD');
            $count=0;
            foreach($nativePages as $i=>$p){
                if(($p['page']??null)!==$first+$i||!is_array($p['words']??null)||!array_is_list($p['words']))
                    throw new RuntimeException('PI_NATIVE_WINDOW_PAGE_HOLD');
                $count+=count($p['words']);
            }
            if($count!==($inventory['word_count']??null))throw new RuntimeException('PI_NATIVE_WINDOW_DENOMINATOR_HOLD');
        }elseif($nativeState==='NO_VALID_METHOD_HOLD'&&($inventory['pages']??null)===[]){
            $nativePages=[];
        }else throw new RuntimeException('PI_NATIVE_WINDOW_STATE_HOLD');
        $catalogue=new DocumentEvidenceCatalogue;
        for($page=$first;$page<=$last;$page++){
            $p=$nativePages[$page-$first]??null;$native=null;$ocr=null;
            $nativeRoute=$p['state']??'NATIVE_EXTRACTOR_HOLD';
            if($p!==null){
                $one=array_replace($inventory,['pages'=>[$p],'physical_pages'=>1,'word_count'=>count($p['words']),
                    'first_page'=>$page,'last_page'=>$page]);
                // Preserve a hard limit rather than silently dropping words.
                if(count($p['words'])>25000){
                    $nativeRoute='NATIVE_PAGE_RECORD_LIMIT_HOLD';
                }else{
                    $native=$catalogue->fromInventory($id,$one);
                }
            }
            // The validated native catalogue remains immutable. A separate, derived
            // review scope marks all implicated fragments, not every page fragment.
            $overlap=$native===null?null:PdfCoordinateEvidence::overlapDiagnostic($p['words']);
            $overlapReview=$overlap!==null&&($overlap['observed_pairs']>0||!$overlap['complete']);
            $textReview=$native===null?null:PdfCoordinateEvidence::textReview($p);
            $textReviewRequired=$textReview!==null&&($textReview['encoding_fragments']||$textReview['reversed_latin_pairs']>0);
            $requested=in_array($page,$additionalVisualPages,true);
            $needsVisual=$requested||$overlapReview||$textReviewRequired||in_array($nativeRoute,['OCR_REQUIRED','NATIVE_EXTRACTOR_HOLD','OVERLAP_REVIEW_REQUIRED','ENCODING_REVIEW_REQUIRED'],true);
            $ocrRoute='NOT_REQUESTED';$reason=null;
            if($needsVisual){
                if($ocrBudget===0){$ocrRoute='OCR_BUDGET_HOLD';}
                else{
                    $ocrBudget--;
                    try{$visual=$readVisual($page);}
                    catch(RuntimeException $e){
                        // Only explicit local capability/execution holds are recoverable.
                        // Integrity, scope, parser and unexpected errors must not be swallowed.
                        $reason=$e->getMessage();
                        if(!in_array($reason,['PI_VISUAL_TESSERACT_UNAVAILABLE_HOLD','PI_VISUAL_POPPLER_UNAVAILABLE_HOLD',
                            'PI_VISUAL_PROCESS_EXIT_HOLD','PI_VISUAL_PROCESS_TIMEOUT_HOLD','PI_VISUAL_OUTPUT_LIMIT_HOLD',
                            'PI_VISUAL_STDERR_LIMIT_HOLD','PI_VISUAL_LANGUAGE_UNAVAILABLE_HOLD'],true))throw $e;
                        $ocrRoute='OCR_EXECUTION_HOLD';$visual=null;
                    }
                    if($visual!==null){
                        if(($visual['format']??null)!=='pdf'||($visual['source_sha256']??null)!==$sha
                            ||($visual['page']??null)!==$page||($visual['document_physical_pages']??null)!==$pages)
                            throw new RuntimeException('PI_NATIVE_WINDOW_OCR_SCOPE_HOLD');
                        $ocr=$catalogue->fromInventory($id,$visual);
                        $ocrRoute=$ocr['coverage']['state'];
                    }
                }
            }
            $state=match(true){
                $overlapReview||$textReviewRequired=>'REVIEW_REQUIRED',
                $nativeRoute==='GEOMETRY_CANDIDATE'&&!$needsVisual=>'NATIVE_CANDIDATE_ONLY',
                $nativeRoute==='OCR_REQUIRED'&&$ocrRoute==='OCR_CANDIDATE_ONLY'=>'OCR_CANDIDATE_ONLY',
                $ocrRoute==='OCR_CANDIDATE_ONLY'&&$nativeRoute==='GEOMETRY_CANDIDATE'=>'DUAL_VIEW_RECONCILIATION_REQUIRED',
                default=>'REVIEW_REQUIRED'
            };
            yield ['schema'=>'PI_PDF_PAGE_ACQUISITION_V1','document_id'=>$id,'source_sha256'=>$sha,
                'page'=>$page,'document_physical_pages'=>$pages,'window'=>[$first,$last],
                'native_route'=>$nativeRoute,'ocr_route'=>$ocrRoute,'ocr_reason'=>$reason,'state'=>$state,
                'native_text_review'=>$textReviewRequired?$textReview:null,
                'native_overlap_review'=>$overlapReview?[
                    'state'=>$overlap['complete']?'FRAGMENT_REVIEW_REQUIRED':'SCOPE_INCOMPLETE_REVIEW_REQUIRED',
                    'affected_word_ids'=>$overlap['affected_word_ids'],
                    'conflicting_word_ids'=>$overlap['conflicting_word_ids'],
                    'same_text_pairs'=>$overlap['same_text_pairs'],'different_text_pairs'=>$overlap['different_text_pairs'],
                    'complete'=>$overlap['complete'],'raw_preserved'=>true,'resolution'=>'NOT_PERFORMED'
                ]:null,
                'native_word_count'=>$p===null?null:count($p['words']),'native_catalogue'=>$native,'ocr_catalogue'=>$ocr,
                'native_attempts'=>$inventory['attempts']??[],'ocr_budget_remaining'=>$ocrBudget,
                'visual_completeness'=>'NOT_ASSESSED','cross_view_equivalence'=>'NOT_ASSESSED',
                'semantic_accuracy'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED'];
        }
    }

    /** Native line inventory already reports sparse/encoding signals. Keep the
     * full page denominator and a stable prioritized queue, not just OCR hits.
     * Sparse is a routing signal, never a claim that a page contains an image.
     */
    public function sparsePagePlan(array $catalogue,int $budget,array $previouslyAttempted=[],bool $window=false):array
    {
        $reader=new DocumentEvidenceCatalogue;$reader->search($catalogue,'integrity-check',1);
        $coverage=$catalogue['coverage']??[];
        $pages=$coverage['physical_pages']??null;$first=1;$last=$pages;
        if($window){
            $range=$coverage['sample_pages']??null;$total=$coverage['source_physical_pages']??null;
            if(!in_array($coverage['scope']??null,['NATIVE_PREFIX_PAGE_SAMPLE','NATIVE_PHYSICAL_PAGE_WINDOW'],true)
                ||!is_array($range)||!array_is_list($range)||count($range)!==2
                ||!is_int($range[0])||!is_int($range[1])||!is_int($total)||$total>10000
                ||$range[0]<1||$range[1]<$range[0]||$range[1]>$total||$range[1]-$range[0]+1!==$pages
                ||$pages>20||($coverage['complete_document_scope']??null)!==false
                ||(($coverage['scope']??null)==='NATIVE_PREFIX_PAGE_SAMPLE'&&$range[0]!==1))
                throw new RuntimeException('PI_SPARSE_PLAN_SCOPE_HOLD');
            [$first,$last]=$range;$pages=$total;
        }
        if($budget<0||$budget>4||($catalogue['format']??null)!=='pdf'
            ||(!$window&&($coverage['scope']??null)!=='ALL_NATIVE_TEXT_LINES')
            ||!is_int($pages)||$pages<1||$pages>10000
            ||($catalogue['coverage']['native_line_count']??null)!==$catalogue['fragment_count']
            ||($catalogue['coverage']['omitted_native_lines']??null)!==0)
            throw new RuntimeException('PI_SPARSE_PLAN_SCOPE_HOLD');
        $map=[];$lines=[];
        foreach($catalogue['records'] as $v){
            if(($v['kind']??null)!=='pdf_native_text_line'||!preg_match('~\Apdf#page=([1-9]\d*)/line=([1-9]\d*)\z~D',$v['locator'],$m))
                throw new RuntimeException('PI_SPARSE_PLAN_LOCATOR_HOLD');
            $p=(int)$m[1];$line=(int)$m[2];$quality=$v['metadata']['page_quality']??null;
            if($p<$first||$p>$last||$line!==($lines[$p]??0)+1
                ||!in_array($quality,['SPARSE_OR_FRAGMENTED_REQUIRES_VISUAL','UNVERIFIED_TEXT_AVAILABLE'],true)
                ||(isset($map[$p])&&$map[$p]['quality']!==$quality))
                throw new RuntimeException('PI_SPARSE_PLAN_PAGE_HOLD');
            $lines[$p]=$line;
            $map[$p]??=['page'=>$p,'quality'=>$quality,'nonblank_lines'=>0,'encoding_review_lines'=>0];
            if(trim($v['text'])!=='')$map[$p]['nonblank_lines']++;
            if(PdfCoordinateEvidence::encodingSignals($v['text']))$map[$p]['encoding_review_lines']++;
        }
        $queue=[];$native=[];
        for($p=$first;$p<=$last;$p++){
            if(!isset($map[$p]))throw new RuntimeException('PI_SPARSE_PLAN_DENOMINATOR_HOLD');
            $v=$map[$p];
            if($v['nonblank_lines']===0)$reason='NO_NATIVE_TEXT';
            elseif($v['quality']==='SPARSE_OR_FRAGMENTED_REQUIRES_VISUAL')$reason='SPARSE_NATIVE_TEXT';
            elseif($v['encoding_review_lines']>0)$reason='ENCODING_REVIEW';
            else{$native[]=$p;continue;}
            $queue[]=$v+['reason'=>$reason];
        }
        $rank=['NO_NATIVE_TEXT'=>0,'SPARSE_NATIVE_TEXT'=>1,'ENCODING_REVIEW'=>2];
        usort($queue,static fn($a,$b)=>[$rank[$a['reason']],$a['page']]<=>[$rank[$b['reason']],$b['page']]);
        $ordered=array_column($queue,'page');
        if(!array_is_list($previouslyAttempted)||$previouslyAttempted!==array_slice($ordered,0,count($previouslyAttempted)))
            throw new RuntimeException('PI_SPARSE_PLAN_HISTORY_HOLD');
        $remaining=array_slice($ordered,count($previouslyAttempted));
        return ['schema'=>'PI_SPARSE_PAGE_PLAN_V1','source_sha256'=>$catalogue['source_sha256'],
            'physical_pages'=>$pages,'budget'=>$budget,'native_only_pages'=>$native,'visual_review_queue'=>$queue,
            'selected_pages'=>array_slice($remaining,0,$budget),
            'deferred_pages'=>array_slice($remaining,$budget),
            'visual_completeness'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED']
            +($previouslyAttempted?['previously_attempted_pages'=>$previouslyAttempted]:[])
            +($window?['native_sample_pages'=>[$first,$last],'complete_document_scope'=>false]:[]);
    }

    private function pdfWindowContract(int $pages,int $first,int $last,int $ocrBudget,array $additional):void
    {
        if($pages<1||$pages>10000||$first<1||$last<$first||$last>$pages||$last-$first+1>20
            ||$ocrBudget<0||$ocrBudget>4||!array_is_list($additional)||count($additional)>20)
            throw new RuntimeException('PI_NATIVE_WINDOW_SCOPE_HOLD');
        $seen=[];
        foreach($additional as $p){
            if(!is_int($p)||$p<$first||$p>$last||isset($seen[$p]))throw new RuntimeException('PI_NATIVE_WINDOW_SCOPE_HOLD');
            $seen[$p]=true;
        }
    }

    private function validate(array $r,string $id,string $sha,string $format,?int $pages):array
    {
        $fail=static fn($reason)=>['valid'=>false,'reason'=>$reason];
        if(count($r['records'])!==($r['fragment_count']??null))return $fail('FRAGMENT_DENOMINATOR_HOLD');
        $coverage=$r['coverage']??[];
        if($format==='pdf'&&(($coverage['scope']??null)!=='ALL_NATIVE_TEXT_LINES'
            ||($coverage['physical_pages']??null)!==$pages
            ||($coverage['native_line_count']??null)!==count($r['records'])
            ||($coverage['omitted_native_lines']??null)!==0))
            return $fail('PDF_COVERAGE_HOLD');
        if($format!=='pdf'&&($coverage['scope']??null)!=='SUPPORTED_PARTS_ONLY')return $fail('OFFICE_COVERAGE_HOLD');
        $seen=[];$page=0;$line=0;
        foreach($r['records'] as $v){
            $loc=$v['locator']??null;$text=$v['text']??null;
            if(!is_string($loc)||!is_string($text)||isset($seen[$loc])
                ||($v['document_id']??null)!==$id||($v['source_sha256']??null)!==$sha
                ||($v['status']??null)!=='EXTRACTED_CANDIDATE'
                ||strtoupper(hash('sha256',$text))!==($v['text_sha256']??null)
                ||strtoupper(hash('sha256',$sha."\0".$loc))!==($v['evidence_id']??null))
                return $fail('RECORD_INTEGRITY_HOLD');
            $seen[$loc]=true;
            if($format==='pdf'){
                if(!preg_match('/\Apdf#page=([1-9]\d*)\/line=([1-9]\d*)\z/D',$loc,$m))return $fail('PDF_LOCATOR_HOLD');
                $p=(int)$m[1];$n=(int)$m[2];
                if(!(($p===$page&&$n===$line+1)||($p===$page+1&&$n===1)))return $fail('PDF_ORDER_HOLD');
                $page=$p;$line=$n;
            }
        }
        if($format==='pdf'&&$page!==$pages)return $fail('PDF_PAGE_HOLD');
        return ['valid'=>true];
    }
}
