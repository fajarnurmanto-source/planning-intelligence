'use strict';
// Institutional pair only: no inference of effective date or DPPA authority.
function reconcile(docs,target){
 const guard={effective_budget:null,numeric_admission:0,production_admission:'DENIED',legal_applicability:'NOT_ASSESSED',scope:'SUBACTIVITY_TOTAL_ONLY',temporal_authority:'NOT_BOUND'};
 const hold=reason=>({...guard,state:'HOLD',reason});
 if(!Array.isArray(docs)||!target||!Number.isInteger(target.year)||typeof target.org!=='string'||typeof target.code!=='string')return hold('TARGET_HOLD');
 const pair=[];
 for(const stage of ['APBD','DPA']){
  const matches=docs.filter(d=>d.stage===stage);if(matches.length!==1)return hold(stage+'_MISSING_OR_AMBIGUOUS');const d=matches[0],o=d.observations;
  if(d.holds?.length!==0||d.state!=='COMPARABLE_LITERAL_CANDIDATE_REVIEW_REQUIRED'||!Number.isSafeInteger(d.amount_cents)||d.amount_cents<0||! /^[a-f0-9]{64}$/i.test(d.sha256||'')||o?.years?.length!==1||o.years[0]!==target.year||o.organizations?.length!==1||o.organizations[0]!==target.org||!o.subactivities?.includes(target.code)||o.observed_stages?.length!==1||o.observed_stages[0]!==stage||o.draft_or_other_stage!==false||!o.selected_scope)return hold(stage+'_SCOPE_HOLD');
  const w=d.amount_witnesses;if(!Array.isArray(w)||!w.length||!w.every(x=>Number.isInteger(x.page)&&x.page>=o.selected_scope.first_page&&x.page<=o.selected_scope.last_page&&x.page<=d.physical_pages&&/^[a-f0-9]{64}$/i.test(x.text_sha256||'')&&/^\d{1,3}(?:\.\d{3})*,\d{2}$/.test(x.literal||'')&&BigInt(x.literal.replace(/[.,]/g,''))===BigInt(d.amount_cents)))return hold(stage+'_WITNESS_HOLD');
  pair.push({stage,id:d.id,sha256:d.sha256.toUpperCase(),amount_cents:String(d.amount_cents),witnesses:w});
 }
 if(pair[0].sha256===pair[1].sha256||pair[0].id===pair[1].id)return hold('SOURCE_INDEPENDENCE_HOLD');
 const delta=BigInt(pair[1].amount_cents)-BigInt(pair[0].amount_cents);
 return {...guard,state:delta===0n?'MATCHED_LITERAL_TOTALS_REVIEW_ONLY':'HOLD',reason:delta===0n?'VERSION_AND_EFFECTIVE_DATE_NOT_BOUND':'APBD_DPA_TOTAL_CONFLICT',target,pair,difference_cents:delta.toString()};
}
module.exports={reconcile};
