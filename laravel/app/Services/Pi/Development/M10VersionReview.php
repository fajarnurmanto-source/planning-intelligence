<?php
function m10validate(array $d): array {
 foreach($d['documents'] as &$doc){
  $flags=[];
  foreach($doc['references'] as $r){
   $t=$r['text']; $p=$r['page'];
   $patterns=['NUMBER_PLACEHOLDER'=>'/Nomor\s*(?:\.{2,}|…|â€¦)/iu','DRAFT_REFERENCE'=>'/Rancangan Peraturan Daerah.{0,150}Rencana Pembangunan Jangka Menengah/iu','TARGET_PLACEHOLDER'=>'/yaitu.{0,25}(?:…|â€¦|\.{3,})/iu'];
   if($doc['type']==='RENJA') $patterns['YEAR_CONFLICT_CANDIDATE']='/indikator pada Renstra untuk tahun (?!'.(int)$d['map']['year'].')\d{4} telah termuat/iu';
   foreach($patterns as $code=>$pat) if(preg_match($pat,$t)) $flags[$code.'-'.$p]=['code'=>$code,'page'=>$p,'text'=>$t];
  }
  $doc['version_flags']=array_values($flags);
 }
 unset($doc);
 $by=array_column($d['documents'],null,'type');
 foreach($d['edges'] as &$e){
  $e['normative_status']=in_array('SOURCE_PROVISION_VERIFIED',array_column($e['legal_bases'],'status'),true)?'LOCAL_PROVISION_VERIFIED':'NATIONAL_PROVISION_REVIEW_REQUIRED';
  $e['status']=empty($by[$e['to']]['version_flags'])?'HOLD_REFERENCE_REVIEW':'HOLD_VERSION_REVIEW';
  $e['version_flags']=$by[$e['to']]['version_flags'];
 }
 unset($e);return $d;
}
