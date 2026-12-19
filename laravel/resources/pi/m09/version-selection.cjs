'use strict';
const {derive}=require('./normative-interval.cjs');
const valid=s=>typeof s==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(s)&&Number.isFinite(Date.parse(s))&&new Date(s).toISOString().slice(0,10)===s;
const hash=s=>typeof s==='string'&&/^[a-f0-9]{64}$/i.test(s);
function select(docs,s,year){
 const hold=(reason,extra={})=>({state:'HOLD',selection_reason:reason,selected_id:null,history_complete:false,effective_budget:null,...extra});
 if(!valid(s?.as_of)||!s.as_of.startsWith(year+'-')||s.state!=='SELECTED_TRACKED_VERSION_AT_DATE_REVIEW_ONLY')return hold('APBD_DATE_SELECTION_HOLD');
 const rows=docs.filter(d=>d.stage==='DPA');
 if(!rows.length||rows.some(d=>!hash(d.sha256)||d.holds?.length!==0||!['DPA','DPPA'].includes(d.execution_interval?.version)||!valid(d.execution_interval?.approval?.date)||d.execution_interval?.approval?.source_sha256!==d.sha256||d.execution_interval?.source_sha256!==d.sha256||d.execution_interval?.approval?.state!=='PRINTED_APPROVAL_CONTEXT_REVIEW_ONLY'||!hash(d.execution_interval?.approval?.text_sha256)||d.execution_interval?.approval?.page!==1))return hold('VERSION_WITNESS_HOLD');
 rows.sort((a,b)=>a.execution_interval.approval.date.localeCompare(b.execution_interval.approval.date));
 if(rows[0].execution_interval.version!=='DPA'||rows.filter(d=>d.execution_interval.version==='DPA').length!==1||new Set(rows.map(d=>d.execution_interval.approval.date)).size!==rows.length||new Set(rows.map(d=>d.id)).size!==rows.length||new Set(rows.map(d=>d.sha256.toLowerCase())).size!==rows.length)return hold('VERSION_SEQUENCE_HOLD');
 const d=rows.filter(d=>d.execution_interval.approval.date<=s.as_of).at(-1);
 if(!d)return hold('NO_OBSERVED_VERSION_AT_DATE');
 const n=derive(d.execution_interval,s,year);
 if(!n.candidate_start)return hold('APBD_EXECUTION_CHRONOLOGY_HOLD');
 const w=d.execution_interval;
 if(w.state==='PRINTED_INTERVAL_REVIEW_ONLY'&&require('./execution-interval.cjs').atDate(w,s.as_of)==='HOLD')return hold('EXPLICIT_INTERVAL_CONFLICT');
 return hold('AUTHENTICATION_AND_EXHAUSTIVE_HISTORY_PENDING',{selected_id:d.id,selection_state:'OBSERVED_VERSION_CANDIDATE_REVIEW_ONLY',candidate_start:n.candidate_start,as_of:s.as_of,selected_sha256:d.sha256});
}
module.exports={select};
