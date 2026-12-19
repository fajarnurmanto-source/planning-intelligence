<?php
declare(strict_types=1);
namespace App\Services\Pi\Regulatory;

/** Read-only integration. A reference witness is not proof of authority or force. */
final class M09RegulatoryBridge
{
    private const ROOT='PP-12-2019';
    public function review(string $caseDate,string $knowledgeDate):array
    {
        $out=['state'=>'M07_GRAPH_CONTEXT_HOLD','root'=>self::ROOT,'root_found'=>false,
            'registry_root_found'=>false,'relations'=>[],'verified_reference_count'=>0,
            'case_date'=>$caseDate,'knowledge_date'=>$knowledgeDate,'reason'=>'DATE_HOLD',
            'legal_applicability'=>'NOT_ASSESSED','history_complete'=>false];
        foreach([$caseDate,$knowledgeDate] as $date){
            $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
            if(!$d||$d->format('Y-m-d')!==$date)return $out;
        }
        $stage='REGISTRY_GRAPH';
        try {
            $registry=app(RegulatoryTaxonomyRegistry::class);
            $engine=app(RegulatoryGenealogyGraph::class);
            $graph=$engine->build($registry->load());
            $out['registry_root_found']=isset($graph['nodes'][self::ROOT]);
            // Do not invent a node or extrapolate from the registry. Existing M07
            // review individually validates the pinned direct reference witnesses.
            $stage='M07_REFERENCE_CATALOG';
            $path=resource_path('pi/m07/direct-citations.json');
            if(!is_file($path)||filesize($path)>1024*1024)throw new \RuntimeException('CATALOG_HOLD');
            $pins=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
            if(!is_array($pins)||count($pins)>100)throw new \RuntimeException('CATALOG_HOLD');
            $stage='M07_REFERENCE_REVIEW';
            $svc=app(M07GenealogyReview::class);
            $relations=[];
            foreach($pins as $sha=>$pin){
                if(!is_string($sha)||!preg_match('/^[a-f0-9]{64}$/D',$sha)||!is_array($pin))continue;
                if(!is_string($pin['source_url']??null)||!is_string($pin['source_id']??null)||
                    !is_string($pin['observed_on']??null)||!is_string($pin['effective_on']??null)||
                    $pin['observed_on']>$knowledgeDate||$pin['effective_on']>$caseDate)continue;
                if(!in_array(self::ROOT,array_column($pin['references']??[],'to'),true))continue;
                $review=$svc->review(['sha256'=>$sha,'source_url'=>$pin['source_url']],$caseDate,$knowledgeDate);
                if(($review['state']??null)!=='DIRECT_REFERENCE_AND_EXISTING_GRAPH_REVIEW_REQUIRED'||
                    ($review['legal_effect']??null)!=='NOT_ASSESSED')continue;
                foreach($review['direct_references']??[] as $row){
                    $w=$row['witness']??[];$d=$row['decision']??[];
                    if(($w['to']??null)!==self::ROOT||($w['from']??null)!==$pin['source_id']||
                        ($w['source_sha256']??null)!==$sha||($w['source_url']??null)!==$pin['source_url']||
                        ($w['observed_on']??null)!==$pin['observed_on']||($w['effective_on']??null)!==$pin['effective_on']||
                        ($w['relation_type']??null)!=='CITES_AS_BASIS'||
                        ($d['state']??null)!=='DIRECT_EVIDENCE_CANDIDATE_REVIEW_REQUIRED'||
                        ($d['semantic_scope']??null)!=='REFERENCE_ONLY'||
                        ($d['relation_promotion']??null)!=='NOT_PERFORMED'||
                        ($d['legal_effect']??null)!=='NOT_ASSESSED'||
                        ($d['production_admission']??null)!=='DENIED'||
                        !is_string($w['excerpt']??null)||!is_string($w['source_locator']??null)||
                        strtoupper(hash('sha256',$w['excerpt']))!==($w['excerpt_sha256']??null))continue;
                    $key=$w['from'].'|'.$w['source_sha256'].'|'.$w['source_locator'].'|'.$w['excerpt_sha256'];
                    $relations[$key]=['from'=>$w['from'],'to'=>self::ROOT,'type'=>'CITES_AS_BASIS',
                        'status'=>'DIRECT_EVIDENCE_CANDIDATE_REVIEW_REQUIRED','semantic_scope'=>'REFERENCE_ONLY',
                        'source_sha256'=>$sha,'source_url'=>$w['source_url'],'source_locator'=>$w['source_locator'],
                        'excerpt_sha256'=>$w['excerpt_sha256'],'observed_on'=>$w['observed_on'],
                        'effective_on'=>$w['effective_on'],'legal_effect'=>'NOT_ASSESSED'];
                }
                if(count($relations)>80){$out['reason']='REFERENCE_CAPACITY_HOLD';return $out;}
            }
            $out['relations']=array_values($relations);
            $out['verified_reference_count']=count($relations);
            $out['root_found']=$out['registry_root_found']||count($relations)>0;
            if(!$relations){$out['reason']='NO_ACCEPTED_REFERENCE_AT_CUTOFF';return $out;}
            $out['state']='M07_GRAPH_CANDIDATES_OBSERVED';
            $out['reason']=null;
            return $out;
        }catch(\Throwable $e){
            $out['reason']=$stage.'_HOLD';
            // Class only; never expose exception text, filesystem paths or secrets.
            $out['exception_kind']=get_class($e);
            return $out;
        }
    }
}
