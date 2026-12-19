'use strict';
const {createHash}=require('node:crypto');
const digest=s=>createHash('sha256').update(s).digest('hex');
const code=/^5(?:\.\d+){4}\.\d{5}$/;
function observe(detail,sha){
 const rows=[],holds=[];if(!detail)return {rows,holds:['NO_SCOPE'],source_sha256:sha};
 for(const [i,line] of detail.text.split('\f').entries())for(const l of line.split('\n')){
 const m=/^\s*(5(?:\.\d+){4}\.\d{5})\s+(.+)$/.exec(l);if(!m)continue;
 const amounts=[...m[2].matchAll(/(?<![\d.])-?\d{1,3}(?:\.\d{3})*,\d{2}(?!\d)/g)].map(x=>x[0]);
 if(amounts.length!==1||amounts[0].startsWith('-')){holds.push('AMBIGUOUS_ACCOUNT_AMOUNT');continue;}
 rows.push({code:m[1],amount_cents:amounts[0].replace(/[.,]/g,'').replace(/^0+(?=\d)/,''),page:detail.first_page+i,text_sha256:digest(l)});
 }
 return {rows,holds,source_sha256:sha,scope_sha256:digest(detail.text),completeness:require("./account-completeness.cjs").prove(detail)};
}
function compare(v,w,total,sha){
 const hold=reason=>({state:'HOLD',reason});
 if(!w||w.source_sha256?.toUpperCase()!==sha||!Array.isArray(w.rows)||!Array.isArray(w.holds)||w.holds.length||!Array.isArray(v.accounts)||!v.accounts.length)return hold('ACCOUNT_EVIDENCE_HOLD');
 const map=(rows,field,factor)=>{const m=new Map();for(const r of rows){if(!code.test(r.code)||m.has(r.code)||!/^\d+$/.test(r[field])||!Number.isInteger(r.page)||r.page<1||!/^[a-f0-9]{64}$/i.test(r.text_sha256||''))return null;m.set(r.code,BigInt(r[field])*factor);}return m;};
 const a=map(v.accounts,'amount_rupiah',100n),b=map(w.rows,'amount_cents',1n);
 if(!a||!b||a.size!==b.size||[...a].some(([k,n])=>b.get(k)!==n))return hold('ACCOUNT_SET_OR_AMOUNT_CONFLICT');
 if(!/^\d+$/.test(total)||[...b.values()].reduce((x,y)=>x+y,0n)!==BigInt(total))return hold('ACCOUNT_TOTAL_CONFLICT');
 const c=w.completeness;
 const leaves=Array.isArray(c?.nodes)?c.nodes.filter(r=>code.test(r.code)):[];
 const cm=map(leaves,'amount_cents',1n);
 const complete=c?.state==='OBSERVED_HIERARCHY_COMPLETE_REVIEW_ONLY'&&/^[a-f0-9]{64}$/i.test(w.scope_sha256||'')&&c.scope_sha256===w.scope_sha256&&c.total_cents===total&&c.leaf_count===b.size&&cm&&cm.size===b.size&&[...b].every(([k,n])=>cm.get(k)===n)&&leaves.every(r=>w.rows.some(q=>q.code===r.code&&q.page===r.page&&q.text_sha256===r.text_sha256));
 return {observed_hierarchy_complete:!!complete,state:'MATCHED_OBSERVED_ACCOUNT_SET_REVIEW_ONLY',reason:'EXHAUSTIVE_COVERAGE_AND_AUTHORITY_NOT_ESTABLISHED',count:a.size,total_cents:total};
}
module.exports={observe,compare};
