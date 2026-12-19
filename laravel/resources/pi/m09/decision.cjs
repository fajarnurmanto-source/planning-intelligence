'use strict';
// Consolidated diagnostic only: observed agreement cannot establish authority.
function decide(binding){
 const checks={identity_and_pair:!!binding?.diagnostic,interval:binding?.interval_at_date==='PRINTED_INTERVAL_CONTAINS_DATE_REVIEW_ONLY',accounts:binding?.account_coverage?.state==='MATCHED_OBSERVED_ACCOUNT_SET_REVIEW_ONLY',authority:false,exhaustive_coverage:false,observed_hierarchy:binding?.account_coverage?.observed_hierarchy_complete===true};
 return {schema:'PI_EBR_DECISION_V1',state:'HOLD',reason:binding?.reason??'BINDING_UNAVAILABLE',checks,authority_history:require('./authority-history.cjs').assess(binding),normative_interval:binding?.normative_interval??null,remaining:Object.keys(checks).filter(k=>!checks[k]),observed_candidate:checks.identity_and_pair&&checks.interval&&checks.accounts?binding.diagnostic:null,effective_budget:null,numeric_admission:0,production_admission:'DENIED',legal_applicability:'NOT_ASSESSED',formal_closure:'NOT_PROMOTED'};
}
module.exports={decide};
