'use strict';
// Pure diagnostic gate. Inputs must originate from trusted extraction, not user assertions.
function bind(official, institutional, target){
 const guard={effective_budget:null,numeric_admission:0,production_admission:'DENIED',legal_applicability:'NOT_ASSESSED',formal_closure:'NOT_PROMOTED'};
 const hold=reason=>({...guard,state:'HOLD',reason});
 if(!target||!official||!institutional||official.target_year!==target.year||official.code!==target.code||institutional.target?.year!==target.year||institutional.target?.org!==target.org||institutional.target?.code!==target.code)return hold('FISCAL_IDENTITY_HOLD');
 const s=official.temporal_review?.selection,p=institutional.budget_execution_reconciliation;
 if(s?.state!=='SELECTED_TRACKED_VERSION_AT_DATE_REVIEW_ONLY'||!s.candidate)return hold('TEMPORAL_SELECTION_HOLD');
 if(p?.state!=='MATCHED_LITERAL_TOTALS_REVIEW_ONLY'||p.pair?.length!==2)return hold('PAIR_RECONCILIATION_HOLD');
 const [a,d]=p.pair,v=s.candidate;
 if(a.stage!=='APBD'||d.stage!=='DPA'||a.sha256!==v.sha256)return hold('APBD_VERSION_HASH_HOLD');
 if(!/^\d+$/.test(v.total_rupiah)||!/^\d+$/.test(a.amount_cents)||BigInt(v.total_rupiah)*100n!==BigInt(a.amount_cents))return hold('SELECTED_ACCOUNT_TOTAL_CONFLICT');
 // Existing extractors do not prove full account coverage or DPA/DPPA effective interval.
 const w=institutional.documents?.find(x=>x.id===d.id&&x.sha256?.toUpperCase()===d.sha256)?.execution_interval;
 const interval=w?.source_sha256?.toUpperCase()===d.sha256?require('./execution-interval.cjs').atDate(w,s.as_of):'HOLD';
 const coverage=require("./account-coverage.cjs").compare(v,institutional.documents?.find(x=>x.id===d.id&&x.sha256?.toUpperCase()===d.sha256)?.account_coverage,a.amount_cents,d.sha256);
 const normative_interval=require("./normative-interval.cjs").derive(w,s,target.year);
 return {...hold('DPA_INTERVAL_AND_ACCOUNT_COVERAGE_UNPROVEN'),normative_interval,account_coverage:coverage,execution_interval:w??null,interval_at_date:interval,diagnostic:{version_id:v.id,as_of:s.as_of,apbd_sha256:a.sha256,dpa_sha256:d.sha256,matched_literal_cents:a.amount_cents}};
}
module.exports={bind};
