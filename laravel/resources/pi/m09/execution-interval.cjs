'use strict';
const {createHash}=require('node:crypto');
const valid=s=>typeof s==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(s)&&Number.isFinite(Date.parse(s))&&new Date(s).toISOString().slice(0,10)===s;
function observe(pages,sha,year){
 let approval=null,version=null; const hold=reason=>({state:'HOLD',reason,approval,version,source_sha256:sha});
 if(!Array.isArray(pages)||!pages.length||!/^[a-f0-9]{64}$/i.test(sha)||!Number.isInteger(year))return hold('SOURCE_HOLD');
 const title=pages[0];const changed=/^\s*DOKUMEN PELAKSANAAN PERUBAHAN ANGGARAN\b/im.test(title),base=/^\s*DOKUMEN PELAKSANAAN ANGGARAN\b/im.test(title);
 if(changed===base)return hold('EXECUTION_VERSION_AMBIGUOUS');
 version=changed?'DPPA':'DPA'; const cover=pages[0];
 const dates=[...cover.matchAll(/Yogyakarta,\s*Tanggal\s+(\d{1,2})\s+([a-z]+)\s+(\d{4})/gi)];
 if(dates.length===1&&/Disahkan oleh,\s*/i.test(cover)&&/\bPPKD\b/.test(cover)&&new RegExp('TAHUN\\s+ANGGARAN\\s+'+year+'\\b','i').test(cover)){
 const [,d,m,y]=dates[0];const month='januari februari maret april mei juni juli agustus september oktober november desember'.split(' ').indexOf(m.toLowerCase())+1;
 const iso=`${y}-${String(month).padStart(2,'0')}-${d.padStart(2,'0')}`;
 if(month&&valid(iso))approval={state:'PRINTED_APPROVAL_CONTEXT_REVIEW_ONLY',date:iso,page:1,source_sha256:sha,text_sha256:createHash('sha256').update(cover).digest('hex'),literal:dates[0][0]};
 }
 const hits=[];for(let i=0;i<pages.length;i++){for(const m of pages[i].matchAll(/^\s*(?:DPA|DPPA)\s+berlaku\s+sejak\s+(\d{4}-\d{2}-\d{2})\s+sampai\s+(\d{4}-\d{2}-\d{2})\s*$/gmi)){hits.push({from:m[1],through:m[2],page:i+1,text_sha256:createHash('sha256').update(pages[i]).digest('hex'),literal:m[0].trim()});}}
 if(hits.length!==1)return hold('EXPLICIT_INTERVAL_MISSING_OR_AMBIGUOUS');const w=hits[0];if(!valid(w.from)||!valid(w.through)||w.from>w.through||!w.from.startsWith(year+'-')||!w.through.startsWith(year+'-'))return hold('INTERVAL_DATE_HOLD');
 if(!w.literal.toUpperCase().startsWith(changed?'DPPA ':'DPA '))return hold('INTERVAL_VERSION_CONFLICT');
 return {state:'PRINTED_INTERVAL_REVIEW_ONLY',version:changed?'DPPA':'DPA',source_sha256:sha,approval,...w};
}
function atDate(w,asOf){return w?.state==='PRINTED_INTERVAL_REVIEW_ONLY'&&valid(asOf)&&asOf>=w.from&&asOf<=w.through?'PRINTED_INTERVAL_CONTAINS_DATE_REVIEW_ONLY':'HOLD';}
module.exports={observe,atDate};
