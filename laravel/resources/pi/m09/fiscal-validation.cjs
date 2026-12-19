'use strict';
// Pure candidate validation. No authority or production admission inferred.
const stages=['KUA_PPAS','RKA','APBD','DPA','REALISASI'];
function validate(docs,target){
 const holds=[]; const amounts={}; const seen=new Set();
 for(const stage of stages){const matches=docs.filter(d=>d.stage===stage);const d=matches[0];
 if(matches.length!==1||!d||d.holds?.length!==0||!Number.isSafeInteger(d.amount_cents)||d.amount_cents<0||!/^[a-fA-F0-9]{64}$/.test(d.sha256||'')||seen.has(d.sha256.toUpperCase())||d.observations?.years?.length!==1||d.observations.years[0]!==target.year||d.observations?.organizations?.length!==1||d.observations.organizations[0]!==target.org||!d.observations?.subactivities?.includes(target.code)||!d.amount_witnesses?.length){holds.push(stage+'_EVIDENCE_HOLD');continue;}
 seen.add(d.sha256.toUpperCase());amounts[stage]=d.amount_cents;}
 if(amounts.APBD!==undefined&&amounts.DPA!==undefined&&amounts.APBD!==amounts.DPA)holds.push('APBD_DPA_DIFFERENCE');
 if(amounts.REALISASI!==undefined&&amounts.DPA!==undefined&&amounts.REALISASI>amounts.DPA)holds.push('REALISASI_EXCEEDS_DPA');
 return {state:holds.length?'HOLD':'LITERAL_CHAIN_ARITHMETIC_PASS',holds,amounts,absorption_basis_points:!holds.length&&amounts.DPA>0?Number((BigInt(amounts.REALISASI)*10000n+BigInt(amounts.DPA)/2n)/BigInt(amounts.DPA)):null,version_authority:'NOT_VERIFIED',cost_authority:'NOT_VERIFIED',numeric_admission:0,production_admission:'DENIED'};
}
module.exports={validate};
