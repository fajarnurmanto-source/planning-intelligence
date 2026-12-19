'use strict';
// Selected version reconstruction only. Never infer effective dates from sequence.
function resolve(versions, expectedIds){
 const holds=[], timeline=[]; let prior=null;
 const guard={effective_budget:null,temporal_state:'EFFECTIVE_DATE_AND_AUTHORITY_NOT_VERIFIED',numeric_admission:0,production_admission:'DENIED'};
 if(!Array.isArray(versions)||!Array.isArray(expectedIds)||!expectedIds.length||new Set(expectedIds).size!==expectedIds.length||versions.length!==expectedIds.length||versions.some((v,i)=>v.id!==expectedIds[i]))return {...guard,state:'HOLD',holds:['VERSION_SEQUENCE_HOLD'],timeline};
 const hashes=new Set();
 for(let i=0;i<versions.length;i++){
  const v=versions[i], rows=v.rows||[], current=new Map(), before=new Map();
  const sha=String(v.sha256||'').toUpperCase();
  if(!/^[A-F0-9]{64}$/.test(sha)||hashes.has(sha)||!v.role_header_observed||v.section_end!=='NEXT_SUBACTIVITY_HEADING_OBSERVED'||!Array.isArray(v.holds)||v.holds.length||!rows.length){holds.push(v.id+':SOURCE_SCOPE_HOLD');break;}
  hashes.add(sha);
  for(const r of rows){const a=r.amounts;
   if(!/^5(?:\.\d+){5}$/.test(r.code)||current.has(r.code)||!Number.isInteger(r.page)||r.page<1||!/^[a-f0-9]{64}$/i.test(r.text_sha256||'')||!Array.isArray(a)||a.length!==(i?3:1)||!a.every(Number.isSafeInteger)||a[0]<0||(i&&(a[1]<0||BigInt(a[1])-BigInt(a[0])!==BigInt(a[2])))){holds.push(v.id+':ROW_HOLD');break;}
   current.set(r.code,BigInt(a[i?1:0]));before.set(r.code,BigInt(a[0]));
  }
  if(holds.length)break;
  if(prior&&(prior.size!==before.size||[...prior].some(([k,n])=>before.get(k)!==n))){holds.push(v.id+':CONTINUITY_OR_ACCOUNT_SET_HOLD');break;}
  const total=[...current.values()].reduce((a,b)=>a+b,0n);
  const old=prior?[...prior.values()].reduce((a,b)=>a+b,0n):null;
  timeline.push({id:v.id,sha256:sha,total_rupiah:total.toString(),delta_rupiah:old===null?null:(total-old).toString(),accounts:rows.map(r=>({code:r.code,page:r.page,text_sha256:r.text_sha256,amount_rupiah:current.get(r.code).toString()}))});prior=current;
 }
 return {...guard,state:holds.length?'HOLD':'SELECTED_VERSION_CHAIN_RECONCILED',holds,timeline,latest_selected_budget:holds.length?null:timeline.at(-1),scope:'SELECTED_ACCOUNT_SET_NOT_CERTIFIED_EFFECTIVE_BUDGET'};
}
module.exports={resolve};
