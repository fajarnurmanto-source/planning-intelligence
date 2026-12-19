'use strict';
const {createPublicKey,verify,createHash}=require('node:crypto');
const {resolve}=require('./effective-budget.cjs');
const {compare}=require('./account-coverage.cjs');
const {derive}=require('./normative-interval.cjs');
const {atDate}=require('./execution-interval.cjs');
const hash=x=>typeof x==='string'&&/^[A-F0-9]{64}$/i.test(x);
const id=x=>typeof x==='string'&&/^[A-F0-9]{64}$/.test(x);
const valid=s=>typeof s==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(s)&&Number.isFinite(Date.parse(s))&&new Date(s).toISOString().slice(0,10)===s;
const canonical=x=>Array.isArray(x)?x.map(canonical):x&&typeof x==='object'?Object.fromEntries(Object.keys(x).sort().map(k=>[k,canonical(x[k])])):x;
const eq=(a,b)=>JSON.stringify(canonical(a))===JSON.stringify(canonical(b));
const GUARD={numeric_admission:0,production_admission:'DENIED',formal_closure:'NOT_PROMOTED',legal_applicability:'NOT_ASSESSED'};
const kinds=['PPKD_APPROVAL','SEKDA_CONSENT','COMPLETE_VERSION_HISTORY','NORMATIVE_APPLICABILITY'];
function evaluate(o,i,target,asOf,authority,tenant,expected,normative=null){
 const r={...GUARD,schema:'PI_EBR_G4_G7_V1',state:'HOLD',checks:{G4_temporal:false,G5_account:false,G6_authority:false,G7_history:false},observed_pairs:[],effective_budget:null,analytical_candidate:null,remaining:[]};
 const hold=(...reasons)=>({...r,remaining:reasons});
 if(!valid(asOf)||!asOf.startsWith(target.year+'-')||o?.target_year!==target.year||o?.organization!==target.org||o?.code!==target.code||!eq(i?.target,target))return hold('SCOPE_OR_DATE_HOLD');
 const docs=i.documents.filter(d=>d.stage==='DPA');
 const scoped=docs.filter(d=>id(d.id)&&hash(d.sha256)&&d.holds?.length===0&&d.observations?.years?.length===1&&d.observations.years[0]===target.year&&d.observations.organizations?.length===1&&d.observations.organizations[0]===target.org&&d.observations.subactivities?.includes(target.code)&&d.observations.selected_scope&&Number.isSafeInteger(d.amount_cents)&&d.amount_cents>=0);
 const vs=o.versions.slice(1), w=o.temporal_review.witnesses;
 const dated=v=>w[v.id]?.state==='PRINTED_CLAUSE_OBSERVED'&&w[v.id].source_sha256===v.sha256&&valid(w[v.id].effective_date)&&hash(w[v.id].text_sha256);
 // A base or amendment snapshot can supply an observed pair even when the wider chronology is missing.
 for(const v of vs){
  if(!dated(v)||w[v.id].effective_date>asOf||!v.role_header_observed||v.section_end!=='NEXT_SUBACTIVITY_HEADING_OBSERVED'||v.holds?.length!==0)continue;
  const ix=expected.indexOf(v.id); if(ix<0||!v.rows?.length)continue;
  if(v.rows.some(a=>!Array.isArray(a.amounts)||a.amounts.length!==(ix?3:1)||!a.amounts.every(Number.isSafeInteger)||a.amounts[0]<0||(ix&&(a.amounts[1]<0||BigInt(a.amounts[1])-BigInt(a.amounts[0])!==BigInt(a.amounts[2])))))continue;
  const accounts=v.rows.map(a=>({code:a.code,page:a.page,text_sha256:a.text_sha256,amount_rupiah:String(a.amounts[ix?1:0])}));
  const cents=accounts.reduce((s,a)=>s+BigInt(a.amount_rupiah)*100n,0n).toString();
  for(const d of scoped){
   const c=compare({accounts},d.account_coverage,String(d.amount_cents),d.sha256.toUpperCase());
   if(c.observed_hierarchy_complete&&cents===String(d.amount_cents))r.observed_pairs.push({apbd_id:v.id,apbd_registry_id:v.registry_id??v.id,apbd_sha256:v.sha256,dpa_id:d.id,dpa_sha256:d.sha256,amount_cents:cents,apbd_page:v.heading_page,dpa_pages:[d.account_coverage.completeness.first_page,d.account_coverage.completeness.last_page],accounts:accounts.length,apbd_printed_date:w[v.id].effective_date,dpa_printed_approval:d.execution_interval?.approval?.date??null});
  }
 }
 if(vs.length!==expected.length||vs.some((v,j)=>v.id!==expected[j]||!dated(v))||vs.some((v,j)=>j&&w[vs[j-1].id].effective_date>=w[v.id].effective_date))return hold('TRACKED_APBD_CENSUS_OR_DATES_MISSING');
 const prefix=vs.filter(v=>w[v.id].effective_date<=asOf);
 const chain=resolve(prefix,expected.slice(0,prefix.length));
 if(chain.state!=='SELECTED_VERSION_CHAIN_RECONCILED'||!prefix.length)return hold('APBD_CONTINUITY_HOLD');
 const v=chain.timeline.at(-1), selection={state:'SELECTED_TRACKED_VERSION_AT_DATE_REVIEW_ONLY',as_of:asOf,candidate:{...v,witness:w[v.id]}};
 const observed=docs.map(d=>({d,a:d.execution_interval?.approval})); 
 if(!observed.length||scoped.length!==docs.length||observed.some(({d,a})=>!['DPA','DPPA'].includes(d.execution_interval?.version)||a?.state!=='PRINTED_APPROVAL_CONTEXT_REVIEW_ONLY'||a.source_sha256!==d.sha256||a.page!==1||!hash(a.text_sha256)||!valid(a.date))||new Set(docs.map(d=>d.id)).size!==docs.length||new Set(docs.map(d=>d.sha256.toUpperCase())).size!==docs.length)return hold('DPA_VERSION_WITNESS_HOLD');
 observed.sort((a,b)=>a.a.date.localeCompare(b.a.date));
 if(observed[0].d.execution_interval.version!=='DPA'||observed.filter(z=>z.d.execution_interval.version==='DPA').length!==1||new Set(observed.map(z=>z.a.date)).size!==observed.length)return hold('DPA_SEQUENCE_HOLD');
 const current=observed.filter(z=>z.a.date<=asOf).at(-1);
 if(!current)return hold('NO_DPA_AT_DATE');
 const d=current.d, n=derive(d.execution_interval,selection,target.year);
 if(!n.candidate_start||(d.execution_interval.state==='PRINTED_INTERVAL_REVIEW_ONLY'&&atDate(d.execution_interval,asOf)==='HOLD'))return hold('EXECUTION_INTERVAL_CONFLICT');
 r.checks.G4_temporal=true;
 const pair=r.observed_pairs.find(p=>p.apbd_id===v.id&&p.dpa_id===d.id);
 if(!pair)return hold('APBD_DPA_ACCOUNT_RECONCILIATION_HOLD');
 r.checks.G5_account=true;
 const binding={schema:'PI_EBR_AUTHORITY_V1',tenant,target,as_of:asOf,apbd_history:prefix.map(v=>({id:v.id,sha256:v.sha256,date:w[v.id].effective_date})),dpa_history:observed.filter(z=>z.a.date<=asOf).map(z=>({id:z.d.id,sha256:z.d.sha256,date:z.a.date})),selected_apbd_sha256:v.sha256,selected_dpa_sha256:d.sha256,amount_cents:pair.amount_cents,candidate_start:n.candidate_start};
 r.attestation_binding=binding;
 const consent=d.authority_context;
 const consentOk=consent?.state==='PRINTED_CONSENT_CONTEXT_OBSERVED'&&consent.source_sha256===d.sha256&&consent.date===current.a.date&&Number.isInteger(consent.page)&&consent.page>1&&consent.page<=d.physical_pages&&hash(consent.text_sha256);
 const normOk=normative?.state==='PINNED_NORMATIVE_CLAUSE_OBSERVED'&&id(normative.id)&&normative.sha256==='17C74A5724943A39763EB2FF4735FEB61A1AB16D9B0B9C70039E452ABD13F7BB'&&normative.page===92&&hash(normative.text_sha256)&&normative.applicability==='NOT_ASSESSED';
 r.analytical_gates={
  G6_authority_context:consentOk&&normOk?'OBSERVED_PRINTED_CONTEXT':'HOLD',
  G7_tracked_history:'TRACKED_CHAIN_OBSERVED_NOT_EXHAUSTIVE',
  tracked_apbd_count:vs.length,as_of_apbd_count:prefix.length,as_of_dpa_count:binding.dpa_history.length,
  consent:consentOk?{id:d.id,sha256:d.sha256,page:consent.page,date:consent.date,text_sha256:consent.text_sha256}:null,
  normative:normOk?{id:normative.id,sha256:normative.sha256,page:92,text_sha256:normative.text_sha256,rule:'PP 12/2019 Pasal 133(3)',applicability:'NOT_ASSESSED'}:null,
  exhaustive_history:false,signature_authenticity:'UNVERIFIED'
 };
 if(consent?.state==='CONSENT_DATE_CONFLICT_OR_AMBIGUOUS')return hold('CONSENT_DATE_CONFLICT_OR_AMBIGUOUS');
 if(!authority){

  const limitations=['APPROVAL_SIGNATURE_AUTHENTICITY_UNVERIFIED','NORMATIVE_APPLICABILITY_NOT_ASSESSED','HISTORY_NOT_EXHAUSTIVE',...(!consentOk?['PRINTED_CONSENT_CONTEXT_NOT_CONFIRMED']:[]),...(!normOk?['NORMATIVE_SOURCE_NOT_CONFIRMED']:[])];
  return {...r,state:'ANALYTICAL_CANDIDATE_CONDITIONAL',analytical_candidate:{...pair,as_of:asOf,candidate_start:n.candidate_start,scope:'OBSERVED_TRACKED_VERSIONS_ONLY',limitations},remaining:limitations};
 }
 try{
  const {public_key,envelope,verified_refs}=authority;
  if(typeof public_key!=='string'||public_key.length>4096||typeof envelope?.payload!=='string'||envelope.payload.length>48000||typeof envelope.signature!=='string'||envelope.signature.length>128)throw Error();
  const key=createPublicKey(public_key),raw=Buffer.from(envelope.payload,'base64'),sig=Buffer.from(envelope.signature,'base64');
  if(key.asymmetricKeyType!=='ed25519'||sig.length!==64||!verify(null,raw,key,sig))return hold('ATTESTATION_SIGNATURE_HOLD');
  const p=JSON.parse(raw.toString('utf8'));
  if(!Object.keys(binding).every(k=>eq(p[k],binding[k])))return hold('ATTESTATION_SCOPE_OR_HISTORY_CONFLICT');
  if(!valid(p.valid_from)||!valid(p.valid_through)||p.valid_from<n.candidate_start||p.valid_from>asOf||p.valid_through<asOf||p.valid_through>target.year+'-12-31'||p.history_complete_through!==asOf||p.reviewed_at<asOf||!valid(p.reviewed_at)||p.reviewed_at>new Date().toISOString().slice(0,10))return hold('ATTESTED_INTERVAL_OR_CENSUS_HOLD');
  if(!Array.isArray(p.evidence)||p.evidence.length!==kinds.length||new Set(p.evidence.map(x=>x?.kind)).size!==kinds.length||!p.evidence.every(e=>e&&kinds.includes(e.kind)&&id(e.id)&&id(e.sha256)&&Number.isInteger(e.page)&&e.page>0&&verified_refs?.some(q=>q.id===e.id&&q.sha256===e.sha256&&q.physical>=e.page)))return hold('AUTHORITY_NATIVE_EVIDENCE_HOLD');
  // One actual DPA can contain both approvals on distinct physical pages.
  // Only that exact selected native archive may be shared for these two roles.
  // History and applicability remain separate evidence; signature/trust unchanged.
  for(let a=0;a<p.evidence.length;a++)for(let b=a+1;b<p.evidence.length;b++){
   const x=p.evidence[a],y=p.evidence[b];
   if(x.id!==y.id&&x.sha256!==y.sha256)continue;
   const roles=new Set([x.kind,y.kind]);
   const pp=x.kind==='PPKD_APPROVAL'?x:y,sd=x.kind==='SEKDA_CONSENT'?x:y;
   if(!roles.has('PPKD_APPROVAL')||!roles.has('SEKDA_CONSENT')||x.id!==y.id||x.sha256!==y.sha256||
      x.id!==d.id||x.sha256!==d.sha256.toUpperCase()||pp.page!==d.execution_interval.approval.page||sd.page===pp.page)
    return hold('AUTHORITY_NATIVE_EVIDENCE_HOLD');
  }
  if(d.execution_interval.state==='PRINTED_INTERVAL_REVIEW_ONLY'&&(p.valid_from<d.execution_interval.from||p.valid_through>d.execution_interval.through))return hold('ATTESTED_PRINTED_INTERVAL_CONFLICT');
  if(p.reviewer_statement!=='AUTHORIZED_REVIEWER_CONFIRMS_APPROVAL_CONSENT_APPLICABILITY_AND_EXHAUSTIVE_HISTORY')return hold('REVIEWER_STATEMENT_HOLD');
  r.checks.G6_authority=true;r.checks.G7_history=true;
  return {...r,state:'RESOLVED_REVIEWER_ATTESTED_SCOPE_ONLY',effective_budget:{...pair,valid_from:p.valid_from,valid_through:p.valid_through,receipt_sha256:createHash('sha256').update(raw).digest('hex'),scope:'REVIEWER_ATTESTED_AS_OF_ONLY'},remaining:[]};
 }catch{return hold('ATTESTATION_FORMAT_HOLD');}
}
module.exports={evaluate};
