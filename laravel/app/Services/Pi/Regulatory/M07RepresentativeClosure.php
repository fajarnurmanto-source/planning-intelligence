<?php
declare(strict_types=1);

namespace App\Services\Pi\Regulatory;

use App\Services\Pi\Taxonomy\AffairFirstNomenclature;

/**
 * Representative M07 capability evidence assembled from the existing PI engines.
 * This deliberately does not decide legal applicability or approve production use.
 */
final class M07RepresentativeClosure
{
    public function review(): array
    {
        $checks=[];
        $pass=static function(array &$checks,string $name,bool $ok,array $evidence=[]): void {
            $checks[$name]=['state'=>$ok?'PASS':'HOLD','evidence'=>$evidence];
        };
        $nomenclature=new AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));

        $annual=[];
        foreach([[2026,'RKPD'],[2027,'RKPD'],[2026,'APBD'],[2027,'APBD']] as [$year,$family]){
            $review=$nomenclature->reviewAnnualPolicy($year,$family,'2026-12-17');
            $source=$review['source']??[];
            $annual[]=['year'=>$year,'family'=>$family,'state'=>$review['state']??null,
                'instrument'=>$source['instrument']??null,'sha256'=>$source['sha256']??null,
                'clause_count'=>count($source['clauses']??[]),'annex_page'=>$source['annex']['page']??null];
        }
        $pass($checks,'ANNUAL_GUIDANCE_TWO_YEARS_TWO_FAMILIES',count(array_filter($annual,static fn(array $x): bool =>
            $x['state']==='SOURCE_CANDIDATE_REVIEW_REQUIRED'
            && preg_match('/^[a-f0-9]{64}$/D',(string)$x['sha256'])===1
            && $x['clause_count']>=4 && is_int($x['annex_page'])))===4,['sources'=>$annual]);

        $draftOk=$nomenclature->reviewAnnualPolicy(2027,'RKPD','2026-12-17',null,2027,'DRAFT');
        $draftWrong=$nomenclature->reviewAnnualPolicy(2027,'RKPD','2026-12-17',null,2026,'DRAFT');
        $final=$nomenclature->reviewAnnualPolicy(2027,'RKPD','2026-12-17',null,2027,'FINAL');
        $pass($checks,'DRAFT_STAGE_AND_CORRECT_YEAR_CONTROLS',
            ($draftOk['draft_reference_review']??null)==='TARGET_YEAR_REFERENCE_CANDIDATE'
            &&($draftWrong['draft_reference_review']??null)==='WRONG_TARGET_YEAR_REFERENCE_HOLD'
            &&($final['draft_reference_review']??null)==='NOT_DRAFT_REVIEW',[
                'draft_correct'=>$draftOk['draft_reference_review']??null,
                'draft_wrong_year'=>$draftWrong['draft_reference_review']??null,
                'final_stage'=>$final['draft_reference_review']??null]);

        $registry=app(RegulatoryTaxonomyRegistry::class);
        $taxonomy=$registry->load();
        $types=array_column($taxonomy['types']??[],null,'code');
        $pass($checks,'NORMATIVE_ROOT_HIERARCHY',
            ($types['UUD']['rank']??null)===1&&($types['UU']['rank']??null)===3
            &&($types['PP']['rank']??null)===4&&($types['PERPRES']['rank']??null)===5
            &&($types['PERDA_KABKOTA']['rank']??null)===7,[
                'UUD'=>$types['UUD']['rank']??null,'UU'=>$types['UU']['rank']??null,
                'PP'=>$types['PP']['rank']??null,'PERPRES'=>$types['PERPRES']['rank']??null,
                'PERDA_KABKOTA'=>$types['PERDA_KABKOTA']['rank']??null]);
        $graph=app(RegulatoryGenealogyGraph::class);
        $built=$graph->build($taxonomy);
        $authority=$graph->traverse($built,'PP-81-2012','ancestors','legal',3);
        $amendment=$graph->traverse($built,'UU-12-2011','descendants','version',3);
        $pass($checks,'AUTHORITY_DELEGATION_GRAPH',
            in_array('UU-18-2008:PASAL-16',array_column($authority['nodes'],'id'),true)
            &&in_array('IMPLEMENTS_PROVISION_OF',array_column($authority['relations'],'type'),true),[
                'root'=>$authority['root'],'node_count'=>$authority['node_count'],'edge_count'=>$authority['edge_count']]);
        $pass($checks,'AMENDMENT_PROVISION_GRAPH',
            in_array('AMENDS_PROVISION_OF',array_column($amendment['relations'],'type'),true)
            &&in_array('UU-13-2022',array_column($amendment['nodes'],'id'),true),[
                'root'=>$amendment['root'],'node_count'=>$amendment['node_count'],'edge_count'=>$amendment['edge_count']]);

        $pre=$nomenclature->reviewSelectedNomenclatureRule('1.01.02.2.01.0002',2026,'PLANNING','KABUPATEN_KOTA','2026-05-06');
        $post=$nomenclature->reviewSelectedNomenclatureRule('1.01.02.2.01.0002',2026,'PLANNING','KABUPATEN_KOTA','2026-05-07');
        $pass($checks,'TRANSITIONAL_DATE_AND_SCOPE_CONTROLS',
            ($pre['state']??null)==='BEFORE_DECLARED_EFFECTIVE_DATE'
            &&($post['state']??null)==='POTENTIAL_CONFLICT_REVIEW'
            &&($pre['legal_applicability']??null)==='NOT_ASSESSED'
            &&($post['legal_applicability']??null)==='NOT_ASSESSED',[
                'before'=>$pre['state']??null,'effective_date'=>$post['state']??null]);

        $indicator='Jumlah Masyarakat, Kelompok Masyarakat atau Para Pihak Lainnya yang Terlibat Aktif dalam Kegiatan Pengelolaan Sampah Berbasis Masyarakat';
        $crosswalk=$nomenclature->reviewScopedAuthorityCrosswalk([
            'source_sha256'=>'836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD',
            'code'=>'2.11.11.2.01.0004','year'=>2026,'unit'=>'Kelompok','indicator'=>$indicator,
            'value_reference'=>['page'=>101],
        ],[
            'source_sha256'=>'4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901',
            'code'=>'2.11.11.2.01.0004','year'=>2026,'unit'=>'Kelompok','indicator'=>$indicator,
            'value_reference'=>['page'=>58],
        ]);
        $edgeTypes=array_column($crosswalk['edges']??[],'type');
        $historical=$crosswalk['historical_harmonization']??[];
        $pass($checks,'REPEAL_AMENDMENT_AND_REQUIRED_REFERENCE_CENSUS',
            ($crosswalk['state']??null)==='SCOPED_TYPED_CROSSWALK_REVIEW_REQUIRED'
            &&in_array('REVOKES',$edgeTypes,true)&&in_array('AMENDS_LIMITED_ANNEX',$edgeTypes,true)
            &&in_array('REQUIRED_REFERENCE',$edgeTypes,true),['edge_types'=>array_values(array_unique($edgeTypes))]);
        $pass($checks,'HISTORICAL_APPLICABILITY_AND_HARMONIZATION',
            ($historical['state']??null)==='SCOPED_REVIEW_REQUIRED'
            &&($historical['legal_applicability']??null)==='NOT_ASSESSED'
            &&($historical['legal_harmonization']??null)==='NOT_ASSESSED'
            &&count($historical['timeline']??[])>=4
            &&count($historical['actual_findings']??[])>=3,[
                'state'=>$historical['state']??null,'timeline_count'=>count($historical['timeline']??[]),
                'finding_count'=>count($historical['actual_findings']??[])]);

        $ready=!array_filter($checks,static fn(array $x): bool => $x['state']!=='PASS');
        return ['schema'=>'PI_M07_REPRESENTATIVE_CLOSURE_EVIDENCE_V1',
            'state'=>$ready?'REPRESENTATIVE_CAPABILITY_READY':'REPRESENTATIVE_CAPABILITY_HOLD',
            'closure_scope'=>'REPRESENTATIVE_CAPABILITY_ONLY','checks'=>$checks,
            'legal_applicability'=>'NOT_ASSESSED','legal_harmonization'=>'NOT_ASSESSED',
            'effective_version_selected'=>false,'numeric_admission'=>0,'production_admission'=>'DENIED',
            'formal_closure'=>'NOT_PROMOTED_BY_APPLICATION'];
    }
}
