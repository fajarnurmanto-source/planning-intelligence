'use strict';
// Reuse the retained PI M09 local version-reconciliation engine, with tightened gates.
const {spawnSync}=require('node:child_process');
const {existsSync,readFileSync,lstatSync,readdirSync}=require('node:fs');
const {join}=require('node:path');
const {createHash}=require('node:crypto');
const check=(v,c)=>{if(!v)throw Error(c)};
const hash=b=>createHash('sha256').update(b).digest('hex').toUpperCase();
const MAX=128*1024*1024;
const CODE='2.11.11.2.01.0004';
function findPoppler(){
 const candidates=[];const l=process.env.LOCALAPPDATA,u=process.env.USERPROFILE;
 if(l){candidates.push(join(l,'Microsoft','WinGet','Links','pdftotext.exe'));const root=join(l,'Microsoft','WinGet','Packages');try{for(const pkg of readdirSync(root).filter(x=>x.startsWith('oschwartz10612.Poppler'))){const p=join(root,pkg);candidates.push(join(p,'Library','bin','pdftotext.exe'));for(const d of readdirSync(p).filter(x=>x.startsWith('poppler')))candidates.push(join(p,d,'Library','bin','pdftotext.exe'));}}catch{}}
 if(u)candidates.push(join(u,'scoop','apps','poppler','current','Library','bin','pdftotext.exe'));
 for(const root of [process.env.ProgramFiles,process.env['ProgramFiles(x86)']].filter(Boolean))candidates.push(join(root,'poppler','Library','bin','pdftotext.exe'),join(root,'poppler','bin','pdftotext.exe'));
 for(const exe of ['pdftotext',...candidates.filter(existsSync)]){const p=spawnSync(exe,['-v'],{timeout:10000,windowsHide:true});if(p.status===0){let info=exe==='pdftotext'?'pdfinfo':join(exe,'..','pdfinfo.exe');const i=spawnSync(info,['-v'],{timeout:10000,windowsHide:true});if(i.status===0)return {exe,info};}}throw Error('EXISTING_POPPLER_NOT_FOUND');
}
const PINS = {
  "PERDA11_2025": {
    "sha256": "F1B0656BFC594ABBAEC954BE2A3F7C2294827F526920B4578E4FB9BEFE8D346E",
    "physical": 1388,
    "heading": 217,
    "page_sha": "EC4F6787FFBF3490CEA4E459093834D6D199605A0720C87323F9F4C3B6965DB5"
  },
  "PERWALI74_2025": {
    "sha256": "E4AAA45F33B7254FDB7BBE3A0BC456999FD2CE3E19D8C07B874C640A5E1DEE24",
    "physical": 1155,
    "heading": 384,
    "page_sha": "026E40F80D26CD569751F5C4AC696DFD514A4FB4A57DA3748672F9019EE866EF"
  },
  "PERWALI1_2026": {
    "sha256": "302229A88A736638E53697EB43DC19B205024CE7B9796C96241199DE450F698C",
    "physical": 1553,
    "heading": 528,
    "page_sha": "1907DDCAC1239B590CB3234B05D0D0BD99894342944FFBFBBE79410676152828"
  },
  "PERWALI4_2026": {
    "sha256": "320D1A5551EB7E09322059809D3D0E1D3F2BF2757AA2A9F8DCB6861F7EB5B9AD",
    "physical": 1600,
    "heading": 565,
    "page_sha": "E676009AD909A4D21779CABF8385C51FD61D27D29CB697A4DED29FDA79E80184"
  },
  "PERWALI12_2026": {
    "sha256": "4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA",
    "physical": 1596,
    "heading": 561,
    "page_sha": "F0A5CE1A33367B11CE59EADECEAA7B0AA6BA1CC172CECB3C5805437DC2AF5BA1"
  },
  "PERWALI13_2026": {
    "sha256": "780863F921B7973E2C8BA25BACAC67A186AC9AD71182F7C575BD8AA813A7B14A",
    "physical": 1603,
    "heading": 566,
    "page_sha": "7C427A07DF98B084D772F15A9A5A6597555C41A519B34AA091F45DBA3662854F"
  },
  "PERWALI15_2026": {
    "sha256": "1F6080A0E3993A788181D7D0F02ADD6E5C4826CF8F5AFC4D2C617FF178A3A60C",
    "physical": 1596,
    "heading": 559,
    "page_sha": "7C427A07DF98B084D772F15A9A5A6597555C41A519B34AA091F45DBA3662854F"
  }
};
const TARGET=/\bSub\s*Kegiatan\s*:\s*2\.11\.11\.2\.01\.0004\b/giu;
const OTHER=/\bSub\s*Kegiatan\s*:\s*\d+(?:\.\d+){5}\b/giu;
function sectionRows(pages,first,heading,amendment,code=CODE){
 const TARGET=new RegExp("\\bSub\\s*Kegiatan\\s*:\\s*"+code.replace(/\./g,"\\.")+"\\b","giu");
 const source=pages.join('\f');const found=[...source.matchAll(TARGET)];check(found.length===1,'TARGET_HEADING_SCOPE_HOLD');const begin=found[0].index;check(first+source.slice(0,begin).split('\f').length-1===heading,'TARGET_PAGE_HOLD');
 const endLine=source.indexOf('\n',begin);check(endLine>=0,'HEADING_LINE_HOLD');
 const next=[...source.matchAll(OTHER)].find(m=>m.index>endLine);const end=next?next.index:source.length;
 const scope=source.slice(begin,end);const flat=scope.replace(/\f/g,'\f\n');
 const matches=[...flat.matchAll(/^[ \t]*(5(?:\.\d+){4}\.(?:\d{5}|\d{3}))(?!\d)[^\r\n]*/gm)];
 const rows=[],holds=[];const seen=new Set();
 const header=flat.slice(0,matches[0]?.index??flat.length).replace(/\s+/g,' ').toUpperCase();
 const before=header.indexOf('SEBELUM PERUBAHAN'), after=header.search(/(?:SESUDAH|SETELAH) PERUBAHAN/);
 const role_header_observed=amendment?before>=0&&after>before&&header.indexOf('BERTAMBAH',after)>after&&/BERTAMBAH\s*\//.test(header)&&/BERKURANG\s*\(RP\)/.test(header)&&/KODE REKENING/.test(header)&&(header.match(/JUMLAH\s*\(RP\)/g)||[]).length===2:/KODE REKENING\s+URAIAN\s+JUMLAH\b/.test(header);
 if(matches.length&&!role_header_observed)holds.push({page:heading,state:'COLUMN_ROLE_HEADER_HOLD'});
 if(matches.length&&!next)holds.push({page:heading,state:'SECTION_BOUNDARY_HOLD'});
 for(let i=0;i<matches.length;i++){
  const m=matches[i],chunk=flat.slice(m.index,matches[i+1]?.index??flat.length);const page=heading+flat.slice(0,m.index).split('\f').length-1;
  let code=m[1];if(code.split('.').at(-1).length===3){const suffixes=[...chunk.matchAll(/^[ \t]*(\d{2})(?:[ \t]|$)/gm)];const suffix=suffixes.length===1?suffixes[0]:null;if(!suffix){holds.push({page,code,state:'SPLIT_CODE_SUFFIX_HOLD'});continue;}code+=suffix[1];}
  const literals=[...chunk.matchAll(/(?<![\d.])-?\d{1,3}(?:\.\d{3})*,\d{2}(?!\d)/g)].map(x=>x[0]);
  if(literals.length===0){holds.push({page,code,state:'NO_AMOUNT_LITERAL'});continue;}
  if(literals.length!==(amendment?3:1)||literals.some(x=>!x.endsWith(',00'))){holds.push({page,code,state:'AMOUNT_COLUMN_OR_PRECISION_HOLD',literal_count:literals.length});continue;}
  const amounts=literals.map(x=>Number(x.slice(0,-3).replace(/\./g,'')));
  if(amounts.some(x=>!Number.isSafeInteger(x))||amounts[0]<0||(amendment&&(amounts[1]<0||amounts[1]-amounts[0]!==amounts[2]))||seen.has(code)){holds.push({page,code,state:'DUPLICATE_OR_ARITHMETIC_HOLD'});continue;}
  seen.add(code);rows.push({code,page,raw:literals,amounts,excerpt:chunk.replace(/\s+/g,' ').trim().slice(0,340),text_sha256:hash(Buffer.from(chunk)).toUpperCase(),role_basis:amendment?'THREE_LITERAL_AMOUNTS_DELTA_MATCH_REVIEW_REQUIRED':'SINGLE_LITERAL_AMOUNT_REVIEW_REQUIRED'});
 }
 return {rows:role_header_observed&&next&&!holds.length?rows:[],holds,section_end:next?'NEXT_SUBACTIVITY_HEADING_OBSERVED':'SELECTED_RANGE_END_ONLY',role_header_observed,section_text_sha256:hash(Buffer.from(scope)).toUpperCase(),state:rows.length&&role_header_observed&&next&&!holds.length?'LITERAL_ACCOUNT_CANDIDATES_REVIEW_REQUIRED':'NO_BOUND_ACCOUNT_CANDIDATES'};
}
function pdfGuard(f,sha){
 const st=lstatSync(f);check(st.isFile()&&!st.isSymbolicLink()&&st.size>=5&&st.size<=MAX,'PDF_PATH_OR_SIZE_HOLD');
 const b=readFileSync(f);check(b.subarray(0,5).toString()==='%PDF-'&&hash(b)===sha.toUpperCase(),'PDF_BYTE_PIN_HOLD');
}
const winLongPath=f=>{if(process.platform!=='win32')return f;const w=f.replace(/\//g,'\\');return !w.startsWith('\\\\?\\')&&w.length>=240?(w.startsWith('\\\\')?'\\\\?\\UNC\\'+w.slice(2):'\\\\?\\'+w):w;};
function pageCount(f,tools){const p=spawnSync(tools.info,[winLongPath(f)],{timeout:15000,maxBuffer:1024*1024,windowsHide:true,encoding:'utf8'});const m=/^Pages:\s*(\d+)\s*$/m.exec(p.stdout||'');check(p.status===0&&m,'PDF_METADATA_HOLD');return Number(m[1]);}
function pageRange(f,tools,first,last){
 const p=spawnSync(tools.exe,['-f',String(first),'-l',String(last),'-layout','-enc','UTF-8',winLongPath(f),'-'],{timeout:35000,maxBuffer:24*1024*1024,windowsHide:true,encoding:'utf8'});check(p.status===0&&typeof p.stdout==='string','NATIVE_RANGE_HOLD');
 const pages=p.stdout.replace(/\r\n/g,'\n').split('\f');if(pages.at(-1)==='')pages.pop();check(pages.length===last-first+1,'PAGE_BOUNDARY_HOLD');return pages;
}
// Normalize only explicit reversed layout labels; retain physical page boundaries.
function normalizeScopePage(page){
 return page.replace(/^([ \t]*):[ \t]*(\d+(?:\.\d+)+)[ \t]+([^\n\f]*)\n[ \t]*(Unit Organisasi|Organisasi|Sub Kegiatan)[ \t]*$/gmi,(_,indent,code,name,label)=>`${indent}${label} : ${code} ${name}\n`);
}
function scopeCandidates(pages,target){
 const text=pages.map(normalizeScopePage).join('\f');
 const events=[...text.matchAll(/^[ \t]*(Organisasi|Unit Organisasi|Sub Kegiatan)[ \t]*:[ \t]*(\d+(?:\.\d+)+)\b[^\n\f]*/gmi)];
 let org=null,unit=null;const hits=[];
 for(const e of events){const label=e[1].toLowerCase();if(label==='organisasi'){org=e;unit=null;}else if(label==='unit organisasi')unit=e;else if(e[2]===target.code){
 const next=events.find(n=>n.index>e.index);const heading=text.slice(0,e.index).split('\f').length;
 const last=next?text.slice(0,next.index).split('\f').length:heading;
 const end=next?text.indexOf('\n',next.index):-1;
 hits.push({org:org?.[2]??null,unit:unit?.[2]??null,org_header:org?.[0]??null,unit_header:unit?.[0]??null,heading,last,boundary:next?.[1]??null,pages:text.slice(e.index,next?(end<0?text.length:end):text.length).split('\f')});
 }}return hits;
}
function locateScope(pages,target){
 const hits=scopeCandidates(pages,target).filter(h=>h.org===target.org&&h.unit===target.org);
 check(hits.length===1,'DYNAMIC_SCOPE_MISSING_OR_AMBIGUOUS_HOLD');
 const hit=hits[0];check(hit.boundary?.toLowerCase()==='sub kegiatan','DYNAMIC_SCOPE_BOUNDARY_HOLD');return hit;
}
function scanDynamic(f,s,tools,target){
 const pin=PINS[s.id];check(pin&&s.sha256.toUpperCase()===pin.sha256,'PRIOR_SOURCE_PIN_HOLD');pdfGuard(f,s.sha256);check(pageCount(f,tools)===pin.physical,'PDF_METADATA_HOLD');
 const pages=[];let bytes=0;const deadline=Date.now()+90000;
 for(let first=1;first<=pin.physical;first+=160){check(Date.now()<deadline,'DOCUMENT_SCAN_TIME_HOLD');const batch=pageRange(f,tools,first,Math.min(pin.physical,first+159));bytes+=batch.reduce((n,t)=>n+Buffer.byteLength(t),0);check(bytes<=32*1024*1024,'DOCUMENT_TEXT_LIMIT_HOLD');pages.push(...batch);}
 pdfGuard(f,s.sha256);const scope=locateScope(pages,target);return {...sectionRows(scope.pages,scope.heading,scope.heading,s.sequence>=1,target.code),physical_pages:pin.physical,heading_page:scope.heading,selected_range:[scope.heading,scope.last],organization:target.org,code:target.code,numeric_admission:0};
}
// Dynamic ledger mode uses verified originals and exact target scope, not hardcoded PDF headings.
function ledgerOfficial(sources,catalog,target,asOf,tools=findPoppler()){
 const {title,selectFamily}=require('./ledger-family.cjs'),temporal=require('./temporal-budget.cjs');
 const local=sources.filter(s=>/^PERWALI[1-9]\d*_\d{4}$/.test(s.id)&&[target.year-1,target.year].includes(Number(s.id.split('_')[1])));
 const observed=[];
 if(local.length<=40)for(const s of local){try{
   pdfGuard(s.path,s.sha256);const physical=pageCount(s.path,tools);check(physical>0&&physical<=1800,'PDF_METADATA_HOLD');
   const pages=pageRange(s.path,tools,1,1);const result=title(pages[0],s.id);pdfGuard(s.path,s.sha256);
   observed.push({id:s.id,sha256:s.sha256,physical,...result});
 }catch{observed.push({id:s.id,state:'SOURCE_HOLD'});}}
 const family=selectFamily(catalog,observed,target.year),versions=[{id:'LEDGER_BASE_LAW_NOT_ACCOUNT_DETAIL',rows:[]}],witnesses={};
 if(family.state==='TRACKED_LEDGER_FAMILY_OBSERVED')for(const member of family.members){
   const s=local.find(x=>x.id===member.id),meta=observed.find(x=>x.id===member.id),out={id:s.id,registry_id:s.registry_id??s.id,sha256:s.sha256};
   try{
    const pages=[];let bytes=0;const deadline=Date.now()+90000;
    pdfGuard(s.path,s.sha256);
    for(let first=1;first<=meta.physical;first+=160){check(Date.now()<deadline,'DOCUMENT_SCAN_TIME_HOLD');const batch=pageRange(s.path,tools,first,Math.min(meta.physical,first+159));bytes+=batch.reduce((n,t)=>n+Buffer.byteLength(t),0);check(bytes<=32*1024*1024,'DOCUMENT_TEXT_LIMIT_HOLD');pages.push(...batch);}
    pdfGuard(s.path,s.sha256);
    witnesses[s.id]=temporal.observe(pages.slice(0,80),s.sha256);
    let scope;try{scope=locateScope(pages,target);}catch(err){if(err.message!=='DYNAMIC_SCOPE_MISSING_OR_AMBIGUOUS_HOLD')throw err;const candidates=scopeCandidates(pages,target).slice(0,100).map(h=>({organization:h.org,unit:h.unit,organization_header:h.org_header,unit_header:h.unit_header,heading_page:h.heading,last_page:h.last,parsed:sectionRows(h.pages,h.heading,h.heading,member.ordinal>0,target.code)}));versions.push({...out,rows:[],state:err.message,identity_candidates:candidates,identity_confirmation_required:true});continue;}versions.push({...out,...sectionRows(scope.pages,scope.heading,scope.heading,member.ordinal>0,target.code),physical_pages:meta.physical,heading_page:scope.heading});
   }catch(e){versions.push({...out,rows:[],state:/^[A-Z0-9_]+$/.test(e.message)?e.message:'SOURCE_SCAN_HOLD'});}
 }
 const budget=require('./effective-budget.cjs').resolve(versions.slice(1),family.expected_ids);
 // Legacy selection helper is year-specific; build independent date selection using existing witnesses.
 const prefix=versions.slice(1).filter(v=>witnesses[v.id]?.effective_date<=asOf);
 const chain=require('./effective-budget.cjs').resolve(prefix,family.expected_ids.slice(0,prefix.length));
 const chronological=versions.slice(1).every((v,j,a)=>witnesses[v.id]?.state==='PRINTED_CLAUSE_OBSERVED'&&(!j||witnesses[a[j-1].id]?.effective_date<witnesses[v.id]?.effective_date));
 const selection=chronological&&chain.state==='SELECTED_VERSION_CHAIN_RECONCILED'&&chain.timeline.length?{state:'SELECTED_TRACKED_VERSION_AT_DATE_REVIEW_ONLY',as_of:asOf,candidate:{...chain.timeline.at(-1),witness:witnesses[chain.timeline.at(-1).id]}}:{state:'HOLD'};
 return {...GUARD,mode:'official',schema:'PI_M09_FISCAL_REVIEW_V1',target_year:target.year,organization:target.org,code:target.code,versions,ledger_family:family,effective_budget_review:budget,temporal_review:{witnesses,selection}};
}
function scan(f,s,tools){
 const pin=PINS[s.id];check(pin&&s.sha256.toUpperCase()===pin.sha256,'PRIOR_SOURCE_PIN_HOLD');
 pdfGuard(f,s.sha256);check(pageCount(f,tools)===pin.physical,'PDF_METADATA_HOLD');
 const first=Math.max(1,pin.heading-1),last=Math.min(pin.physical,pin.heading+2);
 const pages=pageRange(f,tools,first,last);
 const pageSha=hash(Buffer.from(pages[pin.heading-first]));
 const result=sectionRows(pages,first,pin.heading,Number.isInteger(s.sequence)&&s.sequence>=1);
 pdfGuard(f,s.sha256);return {...result,physical_pages:pin.physical,selected_range:[first,last],heading_page:pin.heading,heading_text_sha256:pageSha,prior_extractor_text_match:pageSha===pin.page_sha,numeric_admission:0,legal_applicability:'NOT_ASSESSED'};
}
function reconcile(versions){
 const ids=versions.map(v=>v.id),out=[];const codes=[...new Set(versions.flatMap(v=>(v.rows||[]).map(r=>r.code)))].sort();
 for(const code of codes){const observations=versions.map(v=>{const r=v.rows?.find(x=>x.code===code);return r?{id:v.id,page:r.page,raw:r.raw,amounts:r.amounts,role_basis:r.role_basis,text_sha256:r.text_sha256}: {id:v.id,state:'NOT_OBSERVED_IN_SELECTED_SCOPE'};});out.push({code,observations});}
 const sums=versions.map(v=>({id:v.id,rows:v.rows?.length??0,observed_literal_sums:v.rows?.length?Array.from({length:v.rows[0].amounts.length},(_,i)=>{let n=v.rows.reduce((a,r)=>a+r.amounts[i],0);return Number.isSafeInteger(n)?n:null}):null,section_end:v.section_end??null,unresolved:v.holds?.length??null,role_header_observed:v.role_header_observed??null}));
 const edges=[];for(let i=2;i<versions.length;i++){const a=versions[i-1],b=versions[i];const aRows=a.rows||[],bRows=b.rows||[];const shared=bRows.filter(r=>aRows.some(x=>x.code===r.code));let matches=0,differences=0;for(const r of shared){const prev=aRows.find(x=>x.code===r.code);if(prev.amounts.at(prev.amounts.length===3?1:0)===r.amounts[0])matches++;else differences++;}edges.push({from:a.id,to:b.id,matched_codes:shared.length,literal_continuity_matches:matches,literal_continuity_differences:differences,unmatched_prior:aRows.length-shared.length,unmatched_current:bRows.length-shared.length,state:'OBSERVED_LITERAL_CONTINUITY_REVIEW_ONLY'});}
 const retained={'5.1.02.01.001.00025':18000000,'5.1.02.01.001.00026':48432250,'5.1.02.01.001.00052':27060000,'5.1.02.02.001.00086':48324000,'5.1.02.02.009.00013':75000000,'5.1.02.05.002.00001':803550000};const anchors=['PERWALI74_2025','PERWALI12_2026'].map(id=>{const v=versions.find(x=>x.id===id);const matched=Object.entries(retained).filter(([code,n])=>v?.rows?.some(r=>r.code===code&&(id==='PERWALI74_2025'?r.amounts.length===1&&r.amounts[0]===n:r.amounts.length===3&&r.amounts[0]===n&&r.amounts[1]===n&&r.amounts[2]===0))).length;return {id,expected:6,matched,state:matched===6?'RETAINED_R106_LITERALS_MATCH':'RETAINED_R106_CROSSCHECK_HOLD'};});
 return {scope:'SELECTED_NATIVE_TEXT_NOT_EFFECTIVE_BUDGET',retained_r106_crosscheck:anchors,version_ids:ids,account_matrix:out,version_sums:sums,continuity:edges,numeric_admission:0,legal_applicability:'NOT_ASSESSED',production_admission:'DENIED'};
}
const GUARD={formal_closure:'NOT_PROMOTED',numeric_admission:0,production_admission:'DENIED',legal_applicability:'NOT_ASSESSED'};
function official(sources,tools=findPoppler(),asOf=null,target=null){
 if(target)check(target.year===2026&&/^\d+(?:\.\d+){5,9}$/.test(target.org)&&/^\d+(?:\.\d+){5}$/.test(target.code),'OFFICIAL_TARGET_SCOPE_HOLD');
 const versions=Object.keys(PINS).map((id,index)=>{
  const s=sources.find(x=>x.id===id); const out={id,registry_id:s?.registry_id??id,sha256:PINS[id].sha256,metadata_warning:s?.metadata_warning??null};
  if(!s?.path)return {...out,state:'LOCAL_SNAPSHOT_UNAVAILABLE',rows:[]};
  try{return {...out,...(target?scanDynamic:scan)(s.path,{id,sha256:s.sha256,sequence:index===0?null:index-1},tools,target)};}
  catch(e){return {...out,state:/^[A-Z0-9_]+$/.test(e.message)?e.message:'SOURCE_SCAN_HOLD',rows:[]};}
 });
 const r=reconcile(versions);if(target)r.retained_r106_crosscheck=[];
 const budget=require('./effective-budget.cjs').resolve(versions.slice(1),Object.keys(PINS).slice(1));
 const temporal=require('./temporal-budget.cjs'), witnesses={};
 for(const v of versions.slice(1)){const s=sources.find(x=>x.id===v.id);try{check(s?.path&&v.rows.length,'SOURCE_HOLD');pdfGuard(s.path,v.sha256);witnesses[v.id]=temporal.observe(pageRange(s.path,tools,1,Math.min(80,PINS[v.id].physical)),v.sha256);pdfGuard(s.path,v.sha256);}catch{witnesses[v.id]={state:'TEMPORAL_WITNESS_HOLD'};}}

 return {...GUARD,schema:'PI_M09_FISCAL_REVIEW_V1',mode:'official',target_year:2026,code:target?.code??CODE,organization:target?.org??null,versions,reconciliation:r,
  effective_budget_review:budget, temporal_review:{witnesses,selection:temporal.select(budget,witnesses,asOf)},
  representative_pair_verified:!target&&r.retained_r106_crosscheck.every(x=>x.matched===6),
  complete_version_observation:versions.slice(1).every(x=>x.rows.length>0&&x.role_header_observed)&&r.continuity.every(x=>x.matched_codes>0&&!x.literal_continuity_differences&&!x.unmatched_prior&&!x.unmatched_current),
  limits:['Selected subactivity only; Perda without detail does not mean zero.','Regulatory sequence is not proof of effective or latest budget.','No aggregate-to-cost allocation.']};
}
// Exact decimal IDR arithmetic; no rounding, implied tax or aggregate-to-detail inference.
function idrCents(raw){check(typeof raw==='string'&&/^\d{1,3}(?:\.\d{3})*,\d{2}$/.test(raw),'IDR_LITERAL_HOLD');return BigInt(raw.replace(/[.,]/g,''));}
function decimalRatio(raw){
 const m=/^(\d{1,8})(?:[,.](\d{1,6}))?$/.exec(String(raw));check(m,'DECIMAL_HOLD');return [BigInt(m[1]+(m[2]??'')),10n**BigInt((m[2]??'').length)];
}
function costAmount(q,price,tax){const [n,d]=decimalRatio(q),[t,td]=decimalRatio(tax);const base=n*BigInt(price);const gross=base*(100n*td+t),den=d*100n*td;check(t<=100n*td&&gross%den===0n,'COST_ROUNDING_OR_TAX_HOLD');return gross/den;}
function costRows(pages,expectedCode){
 const detail=scopeDetail(pages,expectedCode);if(!detail)return [];
 const rows=[];let header=false,account=null;
 const segments=detail.text.split('\f');
 for(let i=0;i<segments.length;i++){
  const page=segments[i];
  if(/Rinci(?:an)?\s+Perhitungan/i.test(page)&&/Koefisien(?:\s*\/\s*Volume)?\s+Satuan\s+Harga\s+PPN/i.test(page))header=true;
  if(!header)continue;
  for(const line of page.split('\n')){
   const leaf=/^\s*(5(?:\.\d+){4}\.\d{5})\s/.exec(line);if(leaf)account=leaf[1];
   else if(/^\s*5(?:\.\d+){0,4}\s/.test(line))account=null;
   const m=/^.*?\s{2,}(\d{1,7}(?:,\d{1,6})?(?: [A-Za-z][A-Za-z -]{0,30})?(?:\s+[xX×]\s+\d{1,7}(?:,\d{1,6})? [A-Za-z][A-Za-z -]{0,30}){0,4})\s{2,}([A-Za-z][A-Za-z /-]{0,40}?)\s{2,}(?:Rp\.?\s*)?(\d{1,3}(?:\.\d{3})*,\d{2})\s+(\d{1,3}(?:,\d{1,6})?%)\s+Rp\.?\s*(\d{1,3}(?:\.\d{3})*,\d{2})\s*$/.exec(line);if(!m||!account)continue;
   const factors=m[1].split(/\s+[xX×]\s+/).map(v=>/^(\d{1,7}(?:,\d{1,6})?)(?: ([A-Za-z][A-Za-z -]{0,30}))?$/.exec(v));
   if(factors.some(v=>!v||decimalRatio(v[1])[0]<=0n))continue;
   const [qn,qd]=factors.reduce(([n,d],v)=>{const [x,y]=decimalRatio(v[1]);return [n*x,d*y];},[1n,1n]);
   const qty=Number(qn)/Number(qd),price=idrCents(m[3]),total=idrCents(m[5]);
   let gross;try{const [n,d]=decimalRatio(qty);if(n*qd!==qn*d)continue;gross=costAmount(qty,price,m[4].slice(0,-1));}catch{continue;}
   if(qty>10000000||price<=0n||gross!==total||total>BigInt(Number.MAX_SAFE_INTEGER))continue;
   rows.push({page:detail.first_page+i,account,quantity:Number(qty),unit:m[2],quantity_factors:factors.map(v=>({quantity:Number(v[1].replace(',','.')),unit:(v[2]??m[2]).trim()})),unit_price_cents:Number(price),total_cents:Number(total),tax:m[4],text_sha256:hash(line),state:'LITERAL_COST_ARITHMETIC_MATCH',raw:{coefficient:m[1],price:m[3],total:m[5]}});
  }
 }
 return rows.slice(0,100);
}
const STAGES=['KUA_PPAS','RKA','APBD','DPA','REALISASI'];
function scopeDetail(pages,code){
 const text=pages.join('\f\n');
 const hits=[...text.matchAll(/^[ \t]*Sub Kegiatan\s*:\s*(\d+(?:\.\d+){5})\b/gmi)];
 const matches=hits.filter(h=>h[1]===code);
 if(!matches.length)return null;
 const first=hits.indexOf(matches[0]),last=hits.indexOf(matches.at(-1));
 if(hits.slice(first,last+1).some(h=>h[1]!==code))return null;
 const start=matches[0].index,end=hits[last+1]?.index??text.length;
 return {text:text.slice(start,end),first_page:text.slice(0,start).split('\f').length,last_page:text.slice(0,end).split('\f').length,heading_count:matches.length};
}
// Typed observations, not authenticity or legal applicability judgments.
const NORMATIVE_PIN='17C74A5724943A39763EB2FF4735FEB61A1AB16D9B0B9C70039E452ABD13F7BB';
function observeConsent(pages,sha,year,approval){
 const unavailable={state:'APPROVAL_CONSENT_CONTEXT_NOT_CONFIRMED'};
 if(!approval||approval.source_sha256!==sha||!Array.isArray(pages))return unavailable;
 const hits=[];
 for(let i=1;i<Math.min(pages.length,8);i++){
  const t=pages[i].replace(/\s+/g,' ');
  if(!/PERSETUJUAN REKAPITULASI DOKUMEN PELAKSANAAN (?:PERUBAHAN )?ANGGARAN/i.test(t)||
     !new RegExp('TAHUN ANGGARAN '+year+'\\b','i').test(t)||
     !/hasil verifikasi Tim Anggaran Pemerintah Daerah/i.test(t)||
     !/menyetujui untuk dilakukan pengesahan/i.test(t)||
     !/Disetujui oleh,.*?Sekretaris Daerah.*?Disahkan oleh,.*?PPKD/i.test(t))continue;
  const dates=[...t.matchAll(/Yogyakarta,\s*Tanggal\s+(\d{1,2})\s+([a-z]+)\s+(\d{4})/gi)];
  if(dates.length!==1)return {state:'CONSENT_DATE_CONFLICT_OR_AMBIGUOUS'};
  const [,d,m,y]=dates[0],month='januari februari maret april mei juni juli agustus september oktober november desember'.split(' ').indexOf(m.toLowerCase())+1;
  const date=y+'-'+String(month).padStart(2,'0')+'-'+d.padStart(2,'0');
  if(!month||date!==approval.date)return {state:'CONSENT_DATE_CONFLICT_OR_AMBIGUOUS'};
  hits.push({state:'PRINTED_CONSENT_CONTEXT_OBSERVED',page:i+1,date,source_sha256:sha,text_sha256:hash(Buffer.from(pages[i]))});
 }
 return hits.length===1?hits[0]:hits.length>1?{state:'CONSENT_DATE_CONFLICT_OR_AMBIGUOUS'}:unavailable;
}
function normativeText(front,page){
 const f=front.replace(/\s+/g,' '),t=page.replace(/\s+/g,' ');
 return /NOMOR\s+12\s+TAHUN\s+2[0O][1IL]9\b/i.test(f)&&/PENGELOLAAN KEUANGAN DAERAH/i.test(f)&&/Pasal\s+133\b/i.test(t)&&/PPKD\s+mengesahkan\s+rancangan\s+DPA\s+SKPD/i.test(t)&&/persetujuan\s+sekretaris\s+daerah/i.test(t);
}
function normativeContext(s,tools){
 const missing={state:'NORMATIVE_SOURCE_NOT_CONFIRMED'};
 if(!s||s.sha256!==NORMATIVE_PIN||s.physical!==184||! /^[A-F0-9]{64}$/.test(s.id))return missing;
 try{
  pdfGuard(s.path,s.sha256);check(pageCount(s.path,tools)===184,'NORMATIVE_PHYSICAL_HOLD');
  const front=pageRange(s.path,tools,1,1)[0],page=pageRange(s.path,tools,92,92)[0];
  check(normativeText(front,page),'NORMATIVE_IDENTITY_OR_CLAUSE_HOLD');
  pdfGuard(s.path,s.sha256);
  return {state:'PINNED_NORMATIVE_CLAUSE_OBSERVED',id:s.id,sha256:s.sha256,page:92,text_sha256:hash(Buffer.from(page)),rule:'PP 12/2019 Pasal 133(3)',applicability:'NOT_ASSESSED'};
 }catch{return missing;}
}
function discoverScope(pages){
 const all=pages.join('\n');
 const years=[...new Set([...all.matchAll(/TAHUN\s+ANGGARAN\s*[:]?\s*(20\d{2})/gi)].map(x=>Number(x[1])))];
 const orgs=[...new Set([...all.matchAll(/^\s*(?:Unit )?Organisasi\s*:\s*(\d+(?:\.\d+){5,9})(?![\d.])/gmi)].map(x=>x[1]))];
 const codes=[...new Set([...all.matchAll(/^\s*Sub Kegiatan\s*:\s*(\d+(?:\.\d+){5})\b/gmi)].map(x=>x[1]))].sort();
 const holds=[];
 if(years.length!==1)holds.push('FISCAL_YEAR_NOT_BOUND');
 if(orgs.length!==1)holds.push('ORGANIZATION_NOT_BOUND');
 if(!codes.length||codes.length>200)holds.push('SUBACTIVITY_CAPACITY_OR_MISSING_HOLD');
 if(!/DOKUMEN PELAKSANAAN (?:PERUBAHAN )?ANGGARAN/i.test(pages[0]||''))holds.push('DOCUMENT_STAGE_NOT_BOUND');
 if(pages.some(x=>!x.trim()))holds.push('INCOMPLETE_NATIVE_TEXT');
 if(/^\s*(?:RANCANGAN|SIMULASI)\b/im.test(pages[0]||'')||/Penetapan\s*-\s*RKPD\s+20\d{2}/i.test(all))holds.push('DRAFT_OR_OTHER_LIFECYCLE_STAGE');
 return {holds,targets:holds.length?[]:codes.filter(code=>scopeDetail(pages,code)).map(code=>({year:years[0],org:orgs[0],code}))};
}
function discoverRepresentative(sources,tools=findPoppler()){
 const documents=[];
 for(const s of sources){try{
  pdfGuard(s.path,s.sha256);const count=pageCount(s.path,tools);check(count===s.physical&&count>0&&count<=1800,'ARCHIVE_PHYSICAL_PAGE_HOLD');
  const pages=[];let bytes=0;const deadline=Date.now()+90000;
  for(let first=1;first<=count;first+=160){check(Date.now()<deadline,'DOCUMENT_SCAN_TIME_HOLD');const batch=pageRange(s.path,tools,first,Math.min(count,first+159));bytes+=batch.reduce((n,t)=>n+Buffer.byteLength(t),0);check(bytes<=32*1024*1024,'DOCUMENT_TEXT_LIMIT_HOLD');pages.push(...batch);}
  check(pages.length===count,'PAGE_BOUNDARY_HOLD');pdfGuard(s.path,s.sha256);
  documents.push({id:s.id,sha256:s.sha256,...discoverScope(pages)});
 }catch(e){documents.push({id:s.id,holds:['SOURCE_SCAN_HOLD'],targets:[]});}}
 return {...GUARD,schema:'PI_M09_FISCAL_REVIEW_V1',state:'REPRESENTATIVE_DISCOVERY_ONLY',documents,history_complete:false};
}
function document(s,target,tools){
 pdfGuard(s.path,s.sha256);const count=pageCount(s.path,tools);check(count===s.physical&&count>0&&count<=1800,'ARCHIVE_PHYSICAL_PAGE_HOLD');
 // Institutional scans bounded; no partial scan promoted as complete.
 const pages=[];let bytes=0;const deadline=Date.now()+90000;
 for(let first=1;first<=count;first+=160){
  check(Date.now()<deadline,'DOCUMENT_SCAN_TIME_HOLD');
  const batch=pageRange(s.path,tools,first,Math.min(count,first+159));
  bytes+=batch.reduce((n,t)=>n+Buffer.byteLength(t),0);
  check(bytes<=32*1024*1024,'DOCUMENT_TEXT_LIMIT_HOLD');pages.push(...batch);
 }
 check(pages.length===count,'PAGE_BOUNDARY_HOLD');pdfGuard(s.path,s.sha256);
 const all=pages.join('\n');const holds=[];
 const years=[...new Set([...all.matchAll(/TAHUN\s+ANGGARAN\s*[:]?\s*(20\d{2})/gi)].map(x=>Number(x[1])))];
 const orgs=[...new Set([...all.matchAll(/^\s*(?:Unit )?Organisasi\s*:\s*(\d+(?:\.\d+){5,9})(?![\d.])/gmi)].map(x=>x[1]))];
 const codes=[...new Set([...all.matchAll(/^\s*Sub Kegiatan\s*:\s*(\d+(?:\.\d+){5})\b/gmi)].map(x=>x[1]))];
 const labels={KUA_PPAS:/(?:KEBIJAKAN UMUM ANGGARAN[\s\S]*PRIORITAS DAN PLAFON ANGGARAN SEMENTARA|PRIORITAS DAN PLAFON ANGGARAN SEMENTARA[\s\S]*KEBIJAKAN UMUM ANGGARAN)/i,RKA:/RENCANA KERJA DAN ANGGARAN/i,APBD:/ANGGARAN PENDAPATAN DAN BELANJA DAERAH/i,DPA:/DOKUMEN PELAKSANAAN (?:PERUBAHAN )?ANGGARAN/i,REALISASI:/LAPORAN REALISASI ANGGARAN/i};
 const matchedStages=STAGES.filter(k=>labels[k].test(pages[0]||''));
 if(years.length!==1||years[0]!==target.year)holds.push('FISCAL_YEAR_NOT_BOUND');
 if(orgs.length!==1||orgs[0]!==target.org)holds.push('ORGANIZATION_NOT_BOUND');
 const detail=scopeDetail(pages,target.code);
 if(!detail)holds.push('SUBACTIVITY_NOT_BOUND');
 if(matchedStages.length!==1||matchedStages[0]!==s.stage)holds.push('DOCUMENT_STAGE_NOT_BOUND');
 const draft=/Penetapan\s*-\s*RKPD\s+20\d{2}/i.test(detail?.text??all)||/^\s*(?:RANCANGAN|SIMULASI)\b/im.test(pages[0]||'');
 if(draft)holds.push('DRAFT_OR_OTHER_LIFECYCLE_STAGE');
 if(pages.some(p=>!p.trim()))holds.push('INCOMPLETE_NATIVE_TEXT');
 const nominalRole={KUA_PPAS:'Plafon Anggaran Sementara Sub Kegiatan',RKA:'Alokasi\\s+'+target.year+'\\s*:',APBD:'Jumlah Anggaran Sub Kegiatan',DPA:'Jumlah Anggaran Sub Kegiatan',REALISASI:'Jumlah Realisasi Sub Kegiatan'};
 const observed=detail?[...detail.text.matchAll(new RegExp(nominalRole[s.stage]+'\\s*:?[ \\t]*Rp\\.?[ \\t]*(\\d{1,3}(?:\\.\\d{3})*,\\d{2})','gi'))]:[];
 const allocations=observed.map(m=>m[1]);
 const unique=[...new Set(allocations)];
 const amount=unique.length===1&&idrCents(unique[0])<=BigInt(Number.MAX_SAFE_INTEGER)?Number(idrCents(unique[0])):null;
 if(amount===null)holds.push('EXPLICIT_COMPARABLE_AMOUNT_NOT_BOUND');
 const execution=s.stage==='DPA'?require("./execution-interval.cjs").observe(pages,s.sha256,target.year):null;
 const costs=costRows(pages,target.code);
 const locators=observed.slice(0,10).map(m=>({page:detail.first_page+detail.text.slice(0,m.index).split('\f').length-1,text_sha256:hash(m[0]),literal:m[1]}));
 return {id:s.id,sha256:s.sha256,stage:s.stage,physical_pages:count,account_coverage:s.stage==='DPA'?require("./account-coverage.cjs").observe(detail,s.sha256):null,execution_interval:execution,authority_context:s.stage==='DPA'?observeConsent(pages,s.sha256,target.year,execution?.approval):null,observations:{years,organizations:orgs.slice(0,10),subactivities:[...new Set([...(detail?[target.code]:[]),...codes])].slice(0,10),observed_stages:matchedStages,draft_or_other_stage:draft,selected_scope:detail?{first_page:detail.first_page,last_page:detail.last_page,heading_count:detail.heading_count}:null},amount_cents:holds.length?null:amount,observed_amount_cents:amount,amount_witnesses:locators,holds,cost_rows:costs,state:holds.length?'EVIDENCE_HOLD':'COMPARABLE_LITERAL_CANDIDATE_REVIEW_REQUIRED'};
}
// C2: offline integrity diagnostics only; never grant authority from pdfsig output.
function signatureReport(text,status){
 const rows=String(text||'').split(/^Signature #\d+:\s*$/m).slice(1);
 if(!rows.length)return {state:status===0||status===2?(/does not contain any signatures/i.test(text)?'NO_DIGITAL_SIGNATURE_REPORTED':'SIGNATURE_OUTPUT_HOLD'):'SIGNATURE_TOOL_HOLD',signatures:[]};
 if(status!==0||rows.length>32)return {state:'SIGNATURE_TOOL_HOLD',signatures:[]};
 const signatures=rows.map(row=>({integrity:/^\s*- Signature Validation:\s*Signature is Valid\.\s*$/m.test(row)?'VALID_REPORTED':/Signature is Invalid|Digest Mismatch/i.test(row)?'INVALID_REPORTED':'UNDETERMINED',coverage:/^\s*- Total document signed\s*$/m.test(row)?'FULL_DOCUMENT_REPORTED':'NOT_ESTABLISHED'}));
 return {state:'DIGITAL_SIGNATURE_DIAGNOSTICS',signatures};
}
function signatureEvidence(s){
 const base={schema:'PI_M09_SIGNATURE_C2_V1',id:s.id,sha256:s.sha256,authenticity:'NOT_VERIFIED',signatures:[]};
 try{pdfGuard(s.path,s.sha256);return {...base,state:'SOURCE_HASH_MATCH_SIGNATURE_NOT_CHECKED'};}
 catch{return {...base,state:'SIGNATURE_SOURCE_HOLD'};}
}
function institution(sources,target,tools=findPoppler(),selection=null){
 check(Number.isInteger(target.year)&&target.year>=2000&&target.year<=2100&&/^\d+(?:\.\d+){5,9}$/.test(target.org)&&/^\d+(?:\.\d+){5}$/.test(target.code),'TARGET_SCOPE_HOLD');
 check(sources.length<=12&&new Set(sources.filter(s=>s.stage!=='DPA').map(s=>s.stage)).size===sources.filter(s=>s.stage!=='DPA').length&&new Set(sources.map(s=>s.sha256.toUpperCase())).size===sources.length&&sources.every(s=>STAGES.includes(s.stage)),'DISTINCT_STAGE_SOURCE_HOLD');
 const docs=sources.map(s=>{try{return document(s,target,tools)}catch(e){return {id:s.id,stage:s.stage,state:'ARCHIVE_SCAN_HOLD',holds:['ARCHIVE_SCAN_HOLD'],cost_rows:[]}}});
 const history=require("./multi-history.cjs").review(docs);
 if(selection) Object.assign(history,require("./version-selection.cjs").select(docs,selection,target.year));
 const comparable=docs.filter(d=>d.stage!=="DPA"||history.selected_id===d.id);
 const stageGate=STAGES.map(stage=>{const d=comparable.find(x=>x.stage===stage);return {stage,state:!d?(docs.some(x=>x.stage===stage)?'ARCHIVE_PRESENT_SELECTION_HOLD':'MISSING_NATIVE_ARCHIVE'):d.holds.length?'HOLD':'LITERAL_SCOPE_MATCH_REVIEW_REQUIRED'}});
 const edges=[];for(let i=1;i<STAGES.length;i++){const a=comparable.find(d=>d.stage===STAGES[i-1]),b=comparable.find(d=>d.stage===STAGES[i]);edges.push({from:STAGES[i-1],to:STAGES[i],state:a?.amount_cents!=null&&b?.amount_cents!=null?'OBSERVED_AMOUNT_DIFFERENCE_REVIEW_REQUIRED':'INCOMPATIBLE_OR_MISSING_EVIDENCE',difference_cents:a?.amount_cents!=null&&b?.amount_cents!=null?b.amount_cents-a.amount_cents:null});}
 return {...GUARD,schema:'PI_M09_FISCAL_REVIEW_V1',mode:'institution',target,documents:docs,execution_history:history,stage_gate:stageGate,edges,candidate_validation:require("./fiscal-validation.cjs").validate(comparable,target),budget_execution_reconciliation:require("./budget-reconciliation.cjs").reconcile(comparable,target),rulepack:{compatible_candidate_chain:stageGate.every(x=>x.state==='LITERAL_SCOPE_MATCH_REVIEW_REQUIRED'),cost_price_authority:'NOT_VERIFIED',effective_budget:'NOT_VERIFIED',scenario:'ARITHMETIC_ONLY_NOT_ALLOCATION',numeric_gate:'BLOCKED'}};
}
function scenario(row,quantity){
 check(row?.state==='LITERAL_COST_ARITHMETIC_MATCH'&&Number.isFinite(row.quantity)&&Number.isSafeInteger(row.total_cents)&&Number.isSafeInteger(row.unit_price_cents)&&row.quantity>0&&row.unit_price_cents>0&&costAmount(row.quantity,row.unit_price_cents,(row.tax??'0%').slice(0,-1))===BigInt(row.total_cents),'COST_ROW_HOLD');
 check(Number.isFinite(quantity)&&quantity>=0&&quantity<=10000000,'SCENARIO_QUANTITY_HOLD');const cents=costAmount(quantity,row.unit_price_cents,(row.tax??'0%').slice(0,-1));check(cents<=BigInt(Number.MAX_SAFE_INTEGER),'SCENARIO_OVERFLOW_HOLD');
 return {...GUARD,state:'ARITHMETIC_ONLY_NOT_COST_STANDARD_OR_ALLOCATION',unit:row.unit,quantity,projected_cents:Number(cents),difference_cents:Number(cents)-row.total_cents};
}
// Analytical cross-code candidates: never replace source identity or admit official numbers.
function officialIdentity(r,t,c){
 const d=(r.documents??[]).find(d=>d.stage==='DPA'&&d.sha256==='4E7E7F9A647C89F66C97CC9D1B38F8C515D259A0FA8F9CBAAF954A1357F55E9D');
 if(!d||!c||t.year!==2026||t.org!=='1.05.2.22.0.00.01.0000'||c.source_organization!=='1.05.0.00.0.00.01.0000'||c.target_organization!==t.org||c.year!==t.year||c.code!==t.code||c.dpa_sha256!==d.sha256||c.source_sha256!=='E4AAA45F33B7254FDB7BBE3A0BC456999FD2CE3E19D8C07B874C640A5E1DEE24')return null;
 if(![c.organization_header,c.unit_header].every(h=>typeof h==='string'&&h.endsWith('Satuan Polisi Pamong Praja')))return null;
 return {state:'DOCUMENT_SCOPED_NAME_MATCH',name:'Satuan Polisi Pamong Praja',region:'Kota Yogyakarta',year:2026,reference_url:null,reference_status:'DOCUMENT_EVIDENCE_ONLY',reference_page:3,reference_code:t.org,other_organization_code:c.source_organization,dpa_archive_id:d.id,apbd_page:c.heading_page??null,source_sha256:c.source_sha256,dpa_sha256:d.sha256,limitation:'NOT_GENERAL_CODE_EQUIVALENCE'};
}
function identityConflict(r,t){return null;}
function crossCodeReview(o,r,t){
 const conflict=identityConflict(r,t);if(conflict)return conflict;
 const hold=reason=>({state:'HOLD',reason});
 const ds=r.documents.filter(d=>d.stage==='DPA'&&!d.holds.length&&d.observations?.draft_or_other_stage===false);
 if(ds.length!==1)return hold('DPA_SCOPE_HOLD');const d=ds[0],w=d.account_coverage;
 if(!w||w.holds.length||!w.rows.length)return hold('ACCOUNT_EVIDENCE_HOLD');
 const vs=o.versions.slice(1),v=vs[0],next=vs[1];
 if(!v||!next||!Array.isArray(v.identity_candidates)||!next.rows?.length)return hold('CROSS_CODE_SOURCE_HOLD');
 const matches=[];
 for(const c of v.identity_candidates){const p=c.parsed;if(!c.organization||c.organization!==c.unit||c.organization===t.org||p.holds.length||!p.role_header_observed||p.section_end!=='NEXT_SUBACTIVITY_HEADING_OBSERVED')continue;
 const chain=require('./effective-budget.cjs').resolve([{...v,...p},...vs.slice(1)],o.ledger_family.expected_ids);
 if(chain.state!=='SELECTED_VERSION_CHAIN_RECONCILED')continue;
 const coverage=require('./account-coverage.cjs').compare(chain.timeline[0],w,String(d.amount_cents),d.sha256);
 if(coverage.state!=='MATCHED_OBSERVED_ACCOUNT_SET_REVIEW_ONLY')continue;
 matches.push({source_organization:c.organization,target_organization:t.org,organization_header:c.organization_header,unit_header:c.unit_header,source_sha256:v.sha256,dpa_sha256:d.sha256,year:t.year,code:t.code,heading_page:c.heading_page,last_page:c.last_page,coverage,chain});}
 if(matches.length!==1)return hold('CROSS_CODE_MISSING_OR_AMBIGUOUS');
 const reference=officialIdentity(r,t,matches[0]);
 return {state:reference?'MATCHED_OBSERVED_ACCOUNTS_DOCUMENT_IDENTITY_SUPPORTED':'MATCHED_OBSERVED_ACCOUNTS_IDENTITY_REVIEW_REQUIRED',identity_confirmed:false,identity_reference:reference,formal_closure:'NOT_PROMOTED',numeric_admission:0,production_admission:'DENIED',candidate:matches[0]};
}

function substantiveReview(o,r,t,asOf){
 const hold=reason=>({state:'HOLD',reason});const conflict=identityConflict(r,t);if(conflict)return conflict;const c=r.cross_code_review?.candidate;
 if(!c)return hold('CROSS_CODE_EVIDENCE_MISSING');
 const timeline=c.chain?.timeline??[], witnesses=o.temporal_review?.witnesses??{};
 if(!/^\d{4}-\d{2}-\d{2}$/.test(asOf)||!asOf.startsWith(String(t.year)+'-')||!timeline.length)return hold('DATE_OR_CHAIN_HOLD');
 let prev='',selected=null;for(const v of timeline){const w=witnesses[v.id];if(w?.state!=='PRINTED_CLAUSE_OBSERVED'||w.source_sha256!==v.sha256||!/^\d{4}-\d{2}-\d{2}$/.test(w.effective_date)||w.effective_date<=prev)return hold('DATE_WITNESS_HOLD');prev=w.effective_date;if(prev<=asOf)selected={...v,witness:w};}
 if(!selected)return hold('NO_TRACKED_VERSION_AT_DATE');const ds=r.documents.filter(d=>d.stage==='DPA'&&d.sha256===c.dpa_sha256&&!d.holds.length&&d.observations?.draft_or_other_stage===false);if(ds.length!==1)return hold('DPA_SCOPE_HOLD');const d=ds[0];
 const coverage=require('./account-coverage.cjs').compare(selected,d.account_coverage,String(d.amount_cents),d.sha256);if(coverage.state!=='MATCHED_OBSERVED_ACCOUNT_SET_REVIEW_ONLY')return hold('SELECTED_ACCOUNT_CONFLICT');
 return {...GUARD,state:'PARTIAL_ANALYTICAL_MATCH_AT_DATE',as_of:asOf,selected_apbd:selected,dpa:{id:d.id,sha256:d.sha256,amount_cents:d.amount_cents,accounts:d.account_coverage.rows},coverage,identity:{state:r.cross_code_review.identity_reference?'DOCUMENT_SCOPED_NAME_MATCH':'USER_CONFIRMATION_REQUIRED',reference:r.cross_code_review.identity_reference??null,source:c.source_organization,target:c.target_organization,year:t.year,code:t.code,source_sha256:c.source_sha256,dpa_sha256:c.dpa_sha256},difference_cents:'0',effective_budget:null,history_complete:false,unresolved:r.stage_gate.filter(x=>x.state!=='LITERAL_SCOPE_MATCH_REVIEW_REQUIRED'),limitation:'OBSERVED_ACCOUNTS_ONLY_NOT_CERTIFIED_EFFECTIVE_BUDGET'};
}
function integrateAnalyticalDecision(r,t,asOf){
 const q=r.substantive_review, c=r.cross_code_review?.candidate;
 const hold=reason=>({...GUARD,state:'HOLD',reason});
 if(q?.state!=='PARTIAL_ANALYTICAL_MATCH_AT_DATE'||!c||!officialIdentity(r,t,c)||q.identity?.state!=='DOCUMENT_SCOPED_NAME_MATCH'||q.as_of!==asOf)return hold('SCOPED_ANALYTICAL_EVIDENCE_REQUIRED');
 const d=r.documents.filter(d=>d.stage==='DPA'&&d.sha256===c.dpa_sha256&&d.id===q.dpa?.id&&d.holds?.length===0&&d.observations?.draft_or_other_stage===false);
 if(d.length!==1||q.selected_apbd?.witness?.source_sha256!==q.selected_apbd?.sha256||q.selected_apbd?.witness?.effective_date>asOf)return hold('SOURCE_OR_DATE_HOLD');
 const a=require('./account-coverage.cjs').compare(q.selected_apbd,d[0].account_coverage,String(d[0].amount_cents),d[0].sha256);
 if(a.state!=='MATCHED_OBSERVED_ACCOUNT_SET_REVIEW_ONLY'||q.difference_cents!=='0')return hold('ACCOUNT_MATCH_HOLD');
 return {...GUARD,state:'ANALYTICAL_RECONCILIATION_AVAILABLE',scope:'OBSERVED_ACCOUNT_SET_AT_SELECTED_DATE',as_of:asOf,target:t,apbd:q.selected_apbd,dpa:q.dpa,identity:q.identity,coverage:a,difference_cents:'0',effective_budget:null,history_complete:false,limitations:['NOT_CERTIFIED_EFFECTIVE_BUDGET','OTHER_LIFECYCLE_STAGES_NOT_RECONCILED','EXHAUSTIVE_HIERARCHY_NOT_ESTABLISHED']};
}
function scopedDecision(r,t,asOf){
 const a=r.effective_budget_decision?.analytical_decision;
 const docs=r.documents??[], stages=r.stage_gate??[];
 const failed=docs.filter(d=>d.state==='ARCHIVE_SCAN_HOLD');
 const available=a?.state==='ANALYTICAL_RECONCILIATION_AVAILABLE';
 const stageStatus=stages.map(g=>({stage:g.stage,state:available&&['APBD','DPA'].includes(g.stage)?'OBSERVED_FOR_RECONCILIATION':failed.some(d=>d.stage===g.stage)?'PROCESSING_FAILURE':g.state==='MISSING_NATIVE_ARCHIVE'?'DATA_UNAVAILABLE':g.state==='LITERAL_SCOPE_MATCH_REVIEW_REQUIRED'?'OBSERVED_LITERAL':'EVIDENCE_INSUFFICIENT'}));
 const missing=stageStatus.filter(g=>g.state==='DATA_UNAVAILABLE').map(g=>g.stage);
 const state=available?'AVAILABLE':failed.some(d=>['APBD','DPA'].includes(d.stage))?'FUNCTION_FAILURE':'HOLD';
 return {...GUARD,schema:'PI_SCOPED_FISCAL_DECISION_V1',target:t,as_of:asOf,state,analyses:{apbd_dpa:{state,reason:available?null:state==='FUNCTION_FAILURE'?'SOURCE_PROCESSING_FAILED':a?.reason??'RECONCILIATION_EVIDENCE_REQUIRED',result:available?a:null},full_lifecycle:{state:failed.length?'FUNCTION_FAILURE':'HOLD',missing_stages:missing,reason:failed.length?'SOURCE_PROCESSING_FAILED':missing.length?'DATA_UNAVAILABLE':'FULL_CHAIN_NOT_ESTABLISHED'},effective_budget:{state:r.effective_budget_decision?.state??'HOLD',reason:r.effective_budget_decision?.reason??'NOT_ESTABLISHED'}},stage_status:stageStatus,processing_failures:failed.map(d=>({stage:d.stage,id:d.id,reason:'ARCHIVE_SCAN_HOLD'}))};
}
module.exports={scopedDecision,integrateAnalyticalDecision,officialIdentity,identityConflict,substantiveReview,crossCodeReview,signatureReport,signatureEvidence,discoverScope,discoverRepresentative,bindBudget:require("./binding.cjs").bind,PINS,sectionRows,scopeCandidates,locateScope,scanDynamic,scan,reconcile,official,document,institution,costRows,scopeDetail,scenario,findPoppler,observeConsent,normativeContext,normativeText,ledgerOfficial};
if(require.main===module){
 try{check(process.argv.length===3&&process.argv[2]==='--stdin','INPUT_HOLD');const raw=readFileSync(0,'utf8');check(raw.length<=100000,'INPUT_HOLD');const x=JSON.parse(raw);let r;
  if(x.mode==='representative')r=discoverRepresentative(x.sources);
  else if(x.mode==='official')r=official(x.sources,undefined,x.as_of??null);
  else if(x.mode==='institution'){const generalized=x.version_strategy==='ledger'||x.target.year!==2026;const o=x.as_of?(generalized?ledgerOfficial(x.official_sources??[],x.ledger_catalog??[],x.target,x.as_of):official(x.official_sources??[],undefined,x.as_of,x.target)):null;r=institution(x.sources,x.target,undefined,o?.temporal_review?.selection??(x.as_of?{}:null));if(x.as_of){r.effective_budget_binding=module.exports.bindBudget(o,r,x.target);r.effective_budget_decision=require("./decision.cjs").decide(r.effective_budget_binding);r.ebr_resolution=require("./integrated-resolution.cjs").evaluate(o,r,x.target,x.as_of,x.authority??null,x.tenant??null,(generalized?o.ledger_family.expected_ids:Object.keys(PINS).slice(1)),x.normative_source&&x.target.year>=2020?normativeContext(x.normative_source,findPoppler()):null);const selected=r.ebr_resolution.attestation_binding?.selected_dpa_sha256;const source=x.sources.find(s=>s.stage==='DPA'&&s.sha256===selected);if(source)r.signature_c2=signatureEvidence(source,findPoppler());if(generalized){r.ledger_family=o.ledger_family;r.cross_code_review=crossCodeReview(o,r,x.target);r.substantive_review=substantiveReview(o,r,x.target,x.as_of);r.effective_budget_decision.analytical_decision=integrateAnalyticalDecision(r,x.target,x.as_of);}r.scoped_decision=scopedDecision(r,x.target,x.as_of);r.regulatory_context=x.regulatory_context??null;}if(x.scenario){const d=r.documents.find(d=>d.id===x.scenario.archive_id);check(d&&['RKA','DPA'].includes(d.stage)&&!d.holds.some(h=>h!=='DRAFT_OR_OTHER_LIFECYCLE_STAGE'&&h!=='EXPLICIT_COMPARABLE_AMOUNT_NOT_BOUND'),'SCENARIO_SOURCE_SCOPE_HOLD');r.scenario={...scenario(d.cost_rows[x.scenario.row],x.scenario.quantity),source_sha256:d.sha256,source_page:d.cost_rows[x.scenario.row].page,source_holds:d.holds};}}
  else throw Error('MODE_HOLD');process.stdout.write(JSON.stringify(r));
 }catch(e){process.stdout.write(JSON.stringify({...GUARD,state:'ENGINE_HOLD',error:/^[A-Z0-9_]+$/.test(e.message)?e.message:'ENGINE_EXCEPTION_HOLD'}));process.exitCode=1;}
}
