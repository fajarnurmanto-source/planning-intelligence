<?php
declare(strict_types=1);
namespace App\Services\Pi\Regulatory;

final class M07GenealogyReview
{
    public function review(array $source,string $caseDate,string $knowledgeDate): array
    {
        $out=['state'=>'GENEALOGY_HOLD','direct_references'=>[],'trace'=>null,'change_census'=>'NOT_EXHAUSTIVELY_VERIFIED','legal_effect'=>'NOT_ASSESSED'];
        $pins=json_decode(file_get_contents(resource_path('pi/m07/direct-citations.json')),true,32,JSON_THROW_ON_ERROR);
        $record=$pins[strtolower($source['sha256']??'')]??null;
        if(!$record||$record['source_url']!==($source['source_url']??null)||$record['observed_on']>$knowledgeDate)return $out;
        $registry=app(RegulatoryTaxonomyRegistry::class);
        if(!$registry->officialUrl($record['source_url'])){
            $annual=(new \App\Services\Pi\Taxonomy\AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json')))->reviewAnnualPolicy(2027,'APBD',$knowledgeDate);
            $canonical=$annual['source']??[];
            if(($canonical['sha256']??null)!==strtolower($source['sha256'])||($canonical['source_url']??null)!==$record['source_url']
                ||($canonical['observed_on']??null)!==$record['observed_on']||($canonical['declared_effective_date']??null)!==$record['effective_on'])return $out;
        }
        $engine=app(RegulatoryGenealogyGraph::class);
        $g=$engine->build($registry->load());
        $root=$record['source_id'];
        $g['nodes'][$root]??=['id'=>$root,'node_type'=>'INSTRUMENT','label'=>$root,'kind'=>'PERMENDAGRI','jurisdiction'=>'ID','source_status'=>'PINNED_PUBLIC_COPY'];
        foreach($record['references'] as $i=>$ref){
            // Only direct observed references; a citation cannot establish delegation, amendment or repeal.
            $to=$ref['to'];
            $g['nodes'][$to]??=['id'=>$to,'node_type'=>'INSTRUMENT','label'=>$to,'source_status'=>'CITED_IDENTITY_CANDIDATE'];
            $id='M07-'.$i;
            $e=['from'=>$root,'to'=>$to,'relation_type'=>'CITES_AS_BASIS','source_url'=>$record['source_url'],
                'source_locator'=>'PDF physical page '.$ref['page'],'source_sha256'=>$source['sha256'],'excerpt'=>$ref['excerpt'],
                'excerpt_sha256'=>$ref['excerpt_sha256'],'status'=>'SOURCE_TEXT_CANDIDATE','source_instrument_id'=>$root,
                'observed_on'=>$record['observed_on'],'effective_on'=>$record['effective_on']];
            $decision=$engine->assessProposal($g['nodes'],[$id=>$e],['type'=>'CITES_AS_BASIS','from'=>$root,'to'=>$to,'evidence_id'=>$id],$caseDate,$knowledgeDate);
            $out['direct_references'][]=['decision'=>$decision,'witness'=>$e];
        }
        $out['trace']=$engine->traverse($g,$root,'both','all',2);
        $out['state']='DIRECT_REFERENCE_AND_EXISTING_GRAPH_REVIEW_REQUIRED';
        return $out;
    }
}
