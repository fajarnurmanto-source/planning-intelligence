'use strict';
// PP 12/2019 art. 133(3),(4),(6): approval is necessary, not proof of continued validity.
const valid=s=>typeof s==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(s)&&Number.isFinite(Date.parse(s))&&new Date(s).toISOString().slice(0,10)===s;
const hash=s=>typeof s==='string'&&/^[a-f0-9]{64}$/i.test(s);
function derive(execution,selection,year){
 const rule={instrument:'PP 12/2019',articles:['133(3)','133(4)','133(6)'],url:'https://peraturan.bpk.go.id/Download/94590/PP%20Nomor%2012%20Tahun%202019.pdf'};
 const hold=(reason,extra={})=>({state:'HOLD',reason,rule,effective_interval:null,...extra});
 const a=execution?.approval,v=selection?.candidate,w=v?.witness;
 if(!Number.isInteger(year)||year<2000||year>2100||!valid(selection?.as_of)||!selection.as_of.startsWith(year+'-'))return hold('TARGET_DATE_HOLD');
 if(selection.state!=='SELECTED_TRACKED_VERSION_AT_DATE_REVIEW_ONLY'||!hash(v?.sha256)||w?.state!=='PRINTED_CLAUSE_OBSERVED'||w.source_sha256!==v.sha256||!valid(w.effective_date))return hold('APBD_AUTHORITY_WITNESS_HOLD');
 if(a?.state!=='PRINTED_APPROVAL_CONTEXT_REVIEW_ONLY'||!hash(a.source_sha256)||!hash(a.text_sha256)||a.page!==1||!valid(a.date)||a.date<w.effective_date)return hold('APPROVAL_WITNESS_HOLD');
 const from=[`${year}-01-01`,a.date,w.effective_date].sort().at(-1);
 if(from>selection.as_of)return hold('BEFORE_CANDIDATE_START');
 return hold('APPROVAL_AUTHENTICITY_AND_SUPERSESSION_UNPROVEN',{candidate_start:from,reviewed_as_of:selection.as_of,approval:a,apbd_witness:w,remaining:['AUTHENTIC_PPKD_APPROVAL_AND_SEKDA_CONSENT','DPA_DPPA_HISTORY_COMPLETE_THROUGH_AS_OF','NORMATIVE_APPLICABILITY_VERIFIED']});
}
module.exports={derive};
