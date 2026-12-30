<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;
use RuntimeException;
final class MultiformatWorkspaceEvidence {
 public function read(string $root,array $b,string $workspace):array {
  if(($b['schema']??null)!=='PI_DOCUMENT_ARCHIVE_RECEIPT_V1'||!in_array($b['state']??null,['INTEGRITY_VERIFIED','REPLAY_MATCH'],true))throw new RuntimeException('MULTIFORMAT_ARCHIVE_HOLD');
  $format=$b['format'];$sha=$b['source_sha256'];$id=$b['document_id'];$bundle=$b['bundle_id'];
  $b=(new DocumentEvidenceReplay)->inspectDocument($root,$bundle);
  if($b['source_sha256']!==$sha||$b['format']!==$format||$b['document_id']!==$id)throw new RuntimeException('MULTIFORMAT_SOURCE_HOLD');
  $plan=[];$fiscal=[];$performance=[];$literal=[];
  if(in_array($format,['docx','xlsx','csv','tsv','html','htm'],true)){
   $path=$root.DIRECTORY_SEPARATOR.$bundle.DIRECTORY_SEPARATOR.'source.'.$format;
   $r=(new PlanningHeaderColumnEvidence)->readStructuredTables($id,$path,$sha,($b['extraction_scope']??null)==='HTML_TABLES');
   if($r['source_sha256']!==$sha)throw new RuntimeException('MULTIFORMAT_SOURCE_HOLD');
   foreach($r['relations'] as $v){
    if($v['state']!=='EXPLICIT_HEADER_CONTEXT_CANDIDATE')continue;
    $row=['indicator'=>$v['indicator_raw'],'role'=>$v['role_candidate'],'year'=>$v['year_candidate'],'raw'=>$v['raw'],'unit'=>$v['unit_raw']??$v['unit_candidate'],'locator'=>$v['value_locator'],'evidence_id'=>$v['value_evidence_id'],'source_sha256'=>$sha,'references'=>$v];
    if(in_array($row['role'],['TARGET','PAGU','PAGU_INDIKATIF'],true))$plan[]=$row;
    if(in_array($row['role'],['PAGU','PAGU_INDIKATIF'],true))$fiscal[]=$row;
    if(in_array($row['role'],['BASELINE','REALISASI','TARGET'],true))$performance[]=$row;
   }
  }
  $reg=[];
  foreach($b['catalogue']['records'] as $v){
   $text=trim($v['text']);
   if(in_array($v['kind'],['plain_text_line','paragraph','table_cell','worksheet_cell','json_string','dom_text','dom_cdata'],true)){
    $ref=['locator'=>$v['locator'],'evidence_id'=>$v['evidence_id'],'source_sha256'=>$sha];
    if(preg_match('/\A(Pasal [0-9]+[A-Z]?(?: ayat \([0-9]+\))?)\s*[:.]\s*(.+)\z/isu',$text,$m))$reg[]=$ref+['indicator'=>$m[1],'raw'=>$m[2],'role'=>'KETENTUAN_LITERAL'];
    if(in_array($format,['txt','json','xml'],true)&&preg_match('/\A(Target|Realisasi|Pagu) (20[0-9]{2})[ ]*:[ ]*([^;\r\n]+);[ ]*nilai[ ]*=[ ]*([0-9]+(?:[.,][0-9]+)*);[ ]*satuan[ ]*=[ ]*([^;\r\n]+)\z/iu',$text,$m)){
     $role=strtoupper($m[1]);$unit=trim($m[5]);
     if($role!=='PAGU'||$unit==='Rp'){
      $row=$ref+['indicator'=>trim($m[3]),'role'=>$role,'year'=>(int)$m[2],'raw'=>$m[4],'unit'=>$unit,'references'=>['literal'=>$text,'locator'=>$v['locator']]];
      if(in_array($role,['TARGET','PAGU'],true))$plan[]=$row;
      if($role==='PAGU')$fiscal[]=$row;else $performance[]=$row;
     }
    }
   }
  }
  foreach($b['catalogue']['records'] as $v){if(count($literal)>=100)break;if(trim($v['text'])==='')continue;$literal[]=['raw'=>$v['text'],'locator'=>$v['locator'],'evidence_id'=>$v['evidence_id'],'source_sha256'=>$sha];}
  $data=match($workspace){'planning'=>['targets_and_pagu'=>$plan],'fiscal'=>['accounts_and_amendments'=>$fiscal],'evaluation'=>['reported_performance'=>$performance,'planned_targets'=>$plan],'control'=>['planned_targets'=>$plan,'budget_candidates'=>$fiscal,'reported_performance'=>$performance],'regulatory'=>['ketentuan_literal'=>$reg],'superior'=>['targets_and_pagu'=>$plan,'accounts_and_amendments'=>$fiscal,'reported_performance'=>$performance],default=>throw new RuntimeException('WORKSPACE_HOLD')};
  $data['Bukti literal (maks. 100 fragmen)']=$literal;
  (new DocumentEvidenceReplay)->inspectDocument($root,$bundle);
  return ['schema'=>'PI_UNIFIED_WORKSPACE_EVIDENCE_V1','workspace'=>$workspace,'bundle_id'=>$bundle,'source_sha256'=>$sha,'document_id'=>$id,'format'=>$format,'state'=>'DOCUMENT_EVIDENCE_CANDIDATES','data'=>$data,'numeric_admission'=>0,'production_admission'=>'DENIED'];
 }
}
