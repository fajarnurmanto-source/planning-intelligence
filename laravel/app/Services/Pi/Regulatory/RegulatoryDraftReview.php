<?php
namespace App\Services\Pi\Regulatory;
/** Evidence triage only: lexical matches never establish compliance. */
final class RegulatoryDraftReview {
 public function review(array $screen,array $document,int $year,string $family):array {
  $out=['state'=>'EVIDENCE_HOLD','legal_applicability'=>'NOT_ASSESSED','compliance'=>'NOT_ASSESSED','numeric_admission'=>0,'production_admission'=>'DENIED','findings'=>[]];
  if(($document['target_year']??null)!==$year||($document['family']??null)!==$family||!preg_match('/^[a-f0-9]{64}$/iD',(string)($document['sha256']??''))||($screen['stored_source']['target_year']??null)!==$year||($screen['stored_source']['family']??null)!==$family||($screen['state']??null)!=='CLAUSE_REVIEW_REQUIRED')return $out;
  $pages=$document['pages']??null;if(!is_array($pages)||!array_is_list($pages)||!$pages||count($pages)>300)return $out;
  foreach($pages as $p)if(!is_string($p)||strlen($p)>200000)return $out;
  foreach($screen['clauses']??[] as $clause){
   if(($clause['scope_screen']??null)==='OUTSIDE_EXPLICIT_PROVINCE_SCOPE')continue;
   $terms=preg_split('/[^\pL\pN]+/u',strtolower((string)($clause['meaning']??'')), -1,PREG_SPLIT_NO_EMPTY)?:[];
   $terms=array_values(array_unique(array_filter($terms,static fn($t)=>strlen($t)>=5&&!in_array($t,['dalam','untuk','dengan','tahun','harus','daerah','secara','sesuai'],true))));
   $matches=[];
   foreach($pages as $i=>$page){
    $hits=array_values(array_filter($terms,static fn($t)=>preg_match('/(?<![\pL\pN])'.preg_quote($t,'/').'(?![\pL\pN])/iu',$page)===1));
    if(count($hits)<2)continue;
    preg_match('/'.preg_quote($hits[0],'/').'/iu',$page,$m,PREG_OFFSET_CAPTURE);
    $offset=$m[0][1]??0;
    $matches[]=['page'=>$i+1,'matched_terms'=>$hits,'excerpt'=>substr($page,max(0,$offset-100),350),'score'=>count($hits)];
   }
   usort($matches,static fn($a,$b)=>$b['score']<=>$a['score']?:$a['page']<=>$b['page']);
   $out['findings'][]=['evidence_candidates'=>array_slice($matches,0,5),'evidence_state'=>$matches?'LEXICAL_WITNESS_REVIEW_REQUIRED':'NO_LEXICAL_WITNESS_NOT_NONCOMPLIANCE','topic'=>$clause['topic']??null,'locator'=>$clause['locator']??null,'source_sha256'=>$clause['source_sha256']??null,'state'=>'SUBSTANTIVE_REVIEW_REQUIRED'];
  }
  $out['state']='DOCUMENT_BOUND_REVIEW_REQUIRED';$out['document_sha256']=$document['sha256'];return $out;
 }
}
