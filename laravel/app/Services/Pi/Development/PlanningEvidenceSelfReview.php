<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Deterministic fail-closed review. Never edits source or admits numeric facts. */
final class PlanningEvidenceSelfReview
{
    public function review(array $catalogue,array $relations):array
    {
        $source=array_column($catalogue['records'],null,'evidence_id');
        $groups=[];$issues=[];$counts=[];
        foreach($relations as $i=>&$r){
            $s=$source[$r['evidence_id']]??null;
            $p=$source[$r['program_evidence_id']]??null;
            if(!$s||!$p||$s['locator']!==$r['locator']||$s['text_sha256']!==$r['text_sha256']
                ||mb_substr($s['text'],$r['character_offset'],mb_strlen($r['raw_value'],'UTF-8'),'UTF-8')!==$r['raw_value']){
                throw new RuntimeException('PI_SELF_REVIEW_SOURCE_HOLD');
            }
            $key=$r['program_evidence_id'].'|'.($r['indicator_evidence_id']??'UNRESOLVED').'|'.($r['year_candidate']??'UNRESOLVED').'|'.$r['role'].'|'.$r['unit'];
            $groups[$key][]=$i;
            $r['review_state']='SOURCE_MATCHED_CONTEXT_UNCERTIFIED';
        }unset($r);
        foreach($groups as $indices){
            $values=[];
            foreach($indices as $i){$values[$this->canonical($relations[$i]['raw_value'],$relations[$i]['unit'])][]=$i;}
            if(count($values)<2)continue;
            $ids=[];
            foreach($indices as $i){
                $relations[$i]['review_state']='HOLD_CONFLICT_OR_DISTINCT_INDICATOR';
                $ids[]=$relations[$i]['evidence_id'];
            }
            $issues[]=['kind'=>'CONFLICT_OR_DISTINCT_INDICATOR','evidence_ids'=>array_values(array_unique($ids)),
                'action'=>'WITHHOLD_RELATION_CERTIFICATION','reason'=>'Multiple distinct values share unresolved or identical context; never select one automatically.'];
        }
        foreach($relations as $r){$k=$r['review_state'];$counts[$k]=($counts[$k]??0)+1;}
        return ['schema'=>'PI_PLANNING_SELF_REVIEW_V1','relations'=>$relations,'review_counts'=>$counts,
            'issues'=>$issues,'source_mutation'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED',
            'policy'=>'DETERMINISTIC_HOLD_NOT_AUTONOMOUS_CODE_CHANGE'];
    }

    private function canonical(string $raw,string $unit):string
    {
        if($unit==='IDR'&&preg_match('/^Rp\h*(\d{1,3}(?:\.\d{3})+)(?:,(\d{2}))?$/iu',$raw,$m))
            return str_replace('.','',$m[1]).'.'.($m[2]??'00');
        if($unit==='PERCENT'&&preg_match('/^(\d+)(?:[.,](\d+))?\h*(?:persen|%)$/iu',$raw,$m))
            return ltrim($m[1],'0').'.'.rtrim($m[2]??'','0');
        return $raw;
    }
}
