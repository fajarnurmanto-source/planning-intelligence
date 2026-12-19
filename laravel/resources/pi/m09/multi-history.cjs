'use strict';
function review(docs){
 const rows=docs.filter(d=>d.stage==='DPA').map(d=>({id:d.id,sha256:d.sha256??null,version:d.execution_interval?.version??null,approval_date:d.execution_interval?.approval?.date??null,holds:d.holds??[]}));
 rows.sort((a,b)=>(a.approval_date??'9999').localeCompare(b.approval_date??'9999'));
 const reasons=[];if(rows.length>1){reasons.push('MULTIPLE_EXECUTION_VERSIONS_REQUIRE_TEMPORAL_AUTHORITY');if(rows.filter(r=>r.version==='DPA').length!==1)reasons.push('BASE_VERSION_AMBIGUOUS');if(rows.some(r=>!r.approval_date||!r.version||r.holds.length))reasons.push('VERSION_EVIDENCE_INCOMPLETE');if(new Set(rows.map(r=>r.approval_date)).size!==rows.length)reasons.push('APPROVAL_DATE_COLLISION');if(rows[0].version!=='DPA')reasons.push('BASE_ORDER_UNPROVEN');}
 return {state:'HOLD',rows,reasons,selected_id:rows.length===1?rows[0].id:null,history_complete:false,effective_budget:null};
}
module.exports={review};
