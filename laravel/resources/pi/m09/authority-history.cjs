'use strict';
// Observations are not authentication or proof of exhaustive history.
function assess(binding){
 const n=binding?.normative_interval,a=n?.approval,d=binding?.diagnostic;
 const hash=x=>typeof x==='string'&&/^[a-f0-9]{64}$/i.test(x);
 const linked=hash(a?.source_sha256)&&hash(d?.dpa_sha256)&&a.source_sha256.toLowerCase()===d.dpa_sha256.toLowerCase()&&hash(a.text_sha256)&&a.page===1;
 return {state:'HOLD',approval_context:linked?'SOURCE_LINKED_PRINTED_CONTEXT':'MISSING_OR_UNBOUND',ppkd_authentication:'NOT_ESTABLISHED',sekda_consent:'NOT_ESTABLISHED',history:'NOT_ESTABLISHED',history_limitation:'EXHAUSTIVE_HISTORY_NOT_PROVEN',candidate_start:linked?n.candidate_start??null:null,effective_interval:null};
}
module.exports={assess};
