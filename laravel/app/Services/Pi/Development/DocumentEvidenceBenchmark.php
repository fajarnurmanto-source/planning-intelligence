<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;

/**
 * Exact, source-pinned fragment benchmark. Independent reference preparation is
 * a prerequisite; this evaluator cannot authenticate a reviewer or certify gold.
 * Selected-locator samples do not measure whole-document recall/precision.
 */
final class DocumentEvidenceBenchmark
{
    public function evaluate(array $catalogue,array $reference):array
    {
        if(($catalogue['schema']??null)!=='PI_DOCUMENT_EVIDENCE_CATALOGUE_V1'
            ||($reference['schema']??null)!=='PI_DOCUMENT_EVIDENCE_REFERENCE_V1'
            ||($catalogue['production_admission']??null)!=='DENIED'
            ||($catalogue['numeric_admission']??null)!==0
            ||!is_string($catalogue['source_sha256']??null)
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$catalogue['source_sha256'])
            ||($reference['source_sha256']??null)!==$catalogue['source_sha256']
            ||($reference['document_id']??null)!==($catalogue['document_id']??null)
            ||!in_array($reference['reference_kind']??null,['SYNTHETIC_FIXTURE','AI_ASSISTED_INDEPENDENT','HUMAN_REVIEWED'],true)
            ||!is_string($reference['reviewer_reference']??null)||trim($reference['reviewer_reference'])===''
            ||!in_array($reference['scope']??null,['SELECTED_LOCATORS','COMPLETE_DECLARED_SCOPE'],true)
            ||!is_array($reference['expected']??null)||!count($reference['expected'])
            ||count($reference['expected'])>25000
            ||!is_array($catalogue['records']??null)||count($catalogue['records'])>25000
            ||count($catalogue['records'])!==($catalogue['fragment_count']??null)){
            throw new RuntimeException('PI_DOC_BENCHMARK_CONTRACT_HOLD');
        }
        $actual=[];
        foreach($catalogue['records'] as $r){
            $loc=$r['locator']??null;$text=$r['text']??null;
            if(!is_string($loc)||!$loc||strlen($loc)>512||isset($actual[$loc])
                ||!is_string($text)||strlen($text)>65536||!preg_match('//u',$text)
                ||($r['document_id']??null)!==$catalogue['document_id']
                ||($r['source_sha256']??null)!==$catalogue['source_sha256']
                ||($r['status']??null)!=='EXTRACTED_CANDIDATE'
                ||($r['evidence_id']??null)!==strtoupper(hash('sha256',$catalogue['source_sha256']."\0".$loc))
                ||($r['text_sha256']??null)!==strtoupper(hash('sha256',$text))){
                throw new RuntimeException('PI_DOC_BENCHMARK_ACTUAL_HOLD');
            }
            $actual[$loc]=$r['text_sha256'];
        }
        $counts=['exact'=>0,'mismatch'=>0,'missing'=>0,'negative_correct'=>0,'negative_false_positive'=>0];
        $seen=[];$details=[];
        foreach($reference['expected'] as $expected){
            $loc=$expected['locator']??null;$state=$expected['state']??null;
            if(!is_string($loc)||!$loc||strlen($loc)>512||isset($seen[$loc])
                ||!in_array($state,['PRESENT','ABSENT'],true)
                ||($state==='PRESENT'&&(!is_string($expected['text_sha256']??null)
                    ||!preg_match('/\A[A-F0-9]{64}\z/D',$expected['text_sha256'])))
                ||($state==='ABSENT'&&array_key_exists('text_sha256',$expected))){
                throw new RuntimeException('PI_DOC_BENCHMARK_REFERENCE_HOLD');
            }
            $seen[$loc]=true;
            $outcome=$state==='ABSENT'
                ?(isset($actual[$loc])?'negative_false_positive':'negative_correct')
                :(!isset($actual[$loc])?'missing':($actual[$loc]===$expected['text_sha256']?'exact':'mismatch'));
            $counts[$outcome]++;
            $details[]=['locator'=>$loc,'outcome'=>$outcome];
        }
        $extras=count(array_diff_key($actual,$seen));
        $positive=$counts['exact']+$counts['mismatch']+$counts['missing'];
        $negative=$counts['negative_correct']+$counts['negative_false_positive'];
        $complete=$reference['scope']==='COMPLETE_DECLARED_SCOPE';
        $predicted=$counts['exact']+$counts['mismatch']+$counts['negative_false_positive']+$extras;
        return [
            'schema'=>'PI_DOCUMENT_EVIDENCE_BENCHMARK_V1','document_id'=>$catalogue['document_id'],
            'source_sha256'=>$catalogue['source_sha256'],'reference_kind'=>$reference['reference_kind'],
            'scope'=>$reference['scope'],'reference_count'=>count($seen),'counts'=>$counts,
            'unreferenced_predictions'=>$extras,
            'exact_match_rate_on_positive_reference'=>$positive?(float)($counts['exact']/$positive):null,
            'locator_recall_on_positive_reference'=>$positive?(float)(($counts['exact']+$counts['mismatch'])/$positive):null,
            'negative_false_positive_rate'=>$negative?(float)($counts['negative_false_positive']/$negative):null,
            'exact_precision_in_declared_scope'=>$complete&&$predicted?(float)($counts['exact']/$predicted):null,
            'details'=>$details,'reference_authentication'=>'NOT_PERFORMED',
            'semantic_accuracy'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED',
        ];
    }
}
