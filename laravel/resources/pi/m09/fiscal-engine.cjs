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
function sectionRows(pages,first,heading,amendment){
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
function official(sources,tools=findPoppler()){
 const versions=Object.keys(PINS).map((id,index)=>{
  const s=sources.find(x=>x.id===id); const out={id,registry_id:s?.registry_id??id,sha256:PINS[id].sha256,metadata_warning:s?.metadata_warning??null};
  if(!s?.path)return {...out,state:'LOCAL_SNAPSHOT_UNAVAILABLE',rows:[]};
  try{return {...out,...scan(s.path,{id,sha256:s.sha256,sequence:index===0?null:index-1},tools)};}
  catch(e){return {...out,state:/^[A-Z0-9_]+$/.test(e.message)?e.message:'SOURCE_SCAN_HOLD',rows:[]};}
 });
 const r=reconcile(versions);
 return {...GUARD,schema:'PI_M09_FISCAL_REVIEW_V1',mode:'official',target_year:2026,code:CODE,versions,reconciliation:r,
  representative_pair_verified:r.retained_r106_crosscheck.every(x=>x.matched===6),
  complete_version_observation:versions.slice(1).every(x=>x.rows.length>0&&x.role_header_observed)&&r.continuity.every(x=>x.matched_codes>0&&!x.literal_continuity_differences&&!x.unmatched_prior&&!x.unmatched_current),
  limits:['Selected subactivity only; Perda without detail does not mean zero.','Regulatory sequence is not proof of effective or latest budget.','No aggregate-to-cost allocation.']};
}
// Exact decimal IDR arithmetic; no rounding, implied tax or aggregate-to-detail inference.
function idrCents(raw){check(typeof raw==='string'&&/^\d{1,3}(?:\.\d{3})*,\d{2}$/.test(raw),'IDR_LITERAL_HOLD');return BigInt(raw.replace(/[.,]/g,''));}
function costRows(pages,expectedCode){
 const rows=[];let bound=false,header=false,account=null;
 for(let i=0;i<pages.length;i++){
  const page=pages[i];const headings=[...page.matchAll(/^\s*Sub Kegiatan\s*:\s*(\d+(?:\.\d+){5})\b/gmi)].map(m=>m[1]);
  if(headings.length){bound=headings.every(x=>x===expectedCode);header=false;account=null;}
  if(!bound)continue;
  if(/Rinci\s+Perhitungan/i.test(page)&&/Koefisien\s+Satuan\s+Harga\s+PPN/i.test(page))header=true;
  if(!header)continue;
  for(const line of page.split('\n')){
   const leaf=/^\s*(5(?:\.\d+){4}\.\d{5})\s/.exec(line);if(leaf)account=leaf[1];
   else if(/^\s*5(?:\.\d+){0,4}\s/.test(line))account=null;
   const m=/^.*?\s{2,}(\d{1,7})\s{2,}([A-Za-z][A-Za-z /-]{0,24}?)\s{2,}(\d{1,3}(?:\.\d{3})*,\d{2})\s+(0%)\s+Rp\.?\s*(\d{1,3}(?:\.\d{3})*,\d{2})\s*$/.exec(line);if(!m||!account)continue;
   const qty=BigInt(m[1]),price=idrCents(m[3]),total=idrCents(m[5]);
   if(qty<=0n||price<=0n||qty*price!==total||total>BigInt(Number.MAX_SAFE_INTEGER))continue;
   rows.push({page:i+1,account,quantity:Number(qty),unit:m[2],unit_price_cents:Number(price),total_cents:Number(total),tax:'0%',text_sha256:hash(m[0]),state:'LITERAL_COST_ARITHMETIC_MATCH',raw:{price:m[3],total:m[5]}});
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
function document(s,target,tools){
 pdfGuard(s.path,s.sha256);const count=pageCount(s.path,tools);check(count===s.physical&&count>0&&count<=1800,'ARCHIVE_PHYSICAL_PAGE_HOLD');
 // Institutional scans bounded; no partial scan promoted as complete.
 if(count>250)return {id:s.id,stage:s.stage,sha256:s.sha256,physical_pages:count,state:'INSTITUTIONAL_SCOPE_REQUIRES_SELECTED_DETAIL_ARCHIVE',holds:['DOCUMENT_TOO_LARGE_FOR_DETAIL_SCAN'],cost_rows:[]};
 const pages=pageRange(s.path,tools,1,count);pdfGuard(s.path,s.sha256);
 const all=pages.join('\n');const holds=[];
 const years=[...new Set([...all.matchAll(/TAHUN\s+ANGGARAN\s*[:]?\s*(20\d{2})/gi)].map(x=>Number(x[1])))];
 const orgs=[...new Set([...all.matchAll(/^\s*(?:Unit )?Organisasi\s*:\s*(\d+(?:\.\d+){5,9})(?![\d.])/gmi)].map(x=>x[1]))];
 const codes=[...new Set([...all.matchAll(/^\s*Sub Kegiatan\s*:\s*(\d+(?:\.\d+){5})\b/gmi)].map(x=>x[1]))];
 const labels={KUA_PPAS:/(?:KEBIJAKAN UMUM ANGGARAN[\s\S]*PRIORITAS DAN PLAFON ANGGARAN SEMENTARA|PRIORITAS DAN PLAFON ANGGARAN SEMENTARA[\s\S]*KEBIJAKAN UMUM ANGGARAN)/i,RKA:/RENCANA KERJA DAN ANGGARAN/i,APBD:/ANGGARAN PENDAPATAN DAN BELANJA DAERAH/i,DPA:/DOKUMEN PELAKSANAAN ANGGARAN/i,REALISASI:/LAPORAN REALISASI ANGGARAN/i};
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
 const costs=costRows(pages,target.code);
 const locators=observed.slice(0,10).map(m=>({page:detail.first_page+detail.text.slice(0,m.index).split('\f').length-1,text_sha256:hash(m[0]),literal:m[1]}));
 return {id:s.id,sha256:s.sha256,stage:s.stage,physical_pages:count,observations:{years,organizations:orgs.slice(0,10),subactivities:codes.slice(0,10),observed_stages:matchedStages,draft_or_other_stage:draft,selected_scope:detail?{first_page:detail.first_page,last_page:detail.last_page,heading_count:detail.heading_count}:null},amount_cents:holds.length?null:amount,observed_amount_cents:amount,amount_witnesses:locators,holds,cost_rows:costs,state:holds.length?'EVIDENCE_HOLD':'COMPARABLE_LITERAL_CANDIDATE_REVIEW_REQUIRED'};
}
function institution(sources,target,tools=findPoppler()){
 check(Number.isInteger(target.year)&&target.year>=2000&&target.year<=2100&&/^\d+(?:\.\d+){5,9}$/.test(target.org)&&/^\d+(?:\.\d+){5}$/.test(target.code),'TARGET_SCOPE_HOLD');
 check(sources.length<=5&&new Set(sources.map(s=>s.stage)).size===sources.length&&new Set(sources.map(s=>s.sha256.toUpperCase())).size===sources.length&&sources.every(s=>STAGES.includes(s.stage)),'DISTINCT_STAGE_SOURCE_HOLD');
 const docs=sources.map(s=>{try{return document(s,target,tools)}catch(e){return {id:s.id,stage:s.stage,state:'ARCHIVE_SCAN_HOLD',holds:['ARCHIVE_SCAN_HOLD'],cost_rows:[]}}});
 const stageGate=STAGES.map(stage=>{const d=docs.find(x=>x.stage===stage);return {stage,state:!d?'MISSING_NATIVE_ARCHIVE':d.holds.length?'HOLD':'LITERAL_SCOPE_MATCH_REVIEW_REQUIRED'}});
 const edges=[];for(let i=1;i<STAGES.length;i++){const a=docs.find(d=>d.stage===STAGES[i-1]),b=docs.find(d=>d.stage===STAGES[i]);edges.push({from:STAGES[i-1],to:STAGES[i],state:a?.amount_cents!=null&&b?.amount_cents!=null?'OBSERVED_AMOUNT_DIFFERENCE_REVIEW_REQUIRED':'INCOMPATIBLE_OR_MISSING_EVIDENCE',difference_cents:a?.amount_cents!=null&&b?.amount_cents!=null?b.amount_cents-a.amount_cents:null});}
 return {...GUARD,schema:'PI_M09_FISCAL_REVIEW_V1',mode:'institution',target,documents:docs,stage_gate:stageGate,edges,rulepack:{compatible_candidate_chain:stageGate.every(x=>x.state==='LITERAL_SCOPE_MATCH_REVIEW_REQUIRED'),cost_price_authority:'NOT_VERIFIED',effective_budget:'NOT_VERIFIED',scenario:'ARITHMETIC_ONLY_NOT_ALLOCATION',numeric_gate:'BLOCKED'}};
}
function scenario(row,quantity){
 check(row?.state==='LITERAL_COST_ARITHMETIC_MATCH'&&Number.isSafeInteger(row.quantity)&&Number.isSafeInteger(row.total_cents)&&Number.isSafeInteger(row.unit_price_cents)&&row.quantity>0&&row.unit_price_cents>0&&BigInt(row.quantity)*BigInt(row.unit_price_cents)===BigInt(row.total_cents),'COST_ROW_HOLD');
 check(Number.isSafeInteger(quantity)&&quantity>=0&&quantity<=10000000,'SCENARIO_QUANTITY_HOLD');const cents=BigInt(quantity)*BigInt(row.unit_price_cents);check(cents<=BigInt(Number.MAX_SAFE_INTEGER),'SCENARIO_OVERFLOW_HOLD');
 return {...GUARD,state:'ARITHMETIC_ONLY_NOT_COST_STANDARD_OR_ALLOCATION',unit:row.unit,quantity,projected_cents:Number(cents),difference_cents:Number(cents)-row.total_cents};
}
module.exports={PINS,sectionRows,scan,reconcile,official,document,institution,costRows,scopeDetail,scenario,findPoppler};
if(require.main===module){
 try{check(process.argv.length===3&&process.argv[2]==='--stdin','INPUT_HOLD');const raw=readFileSync(0,'utf8');check(raw.length<=100000,'INPUT_HOLD');const x=JSON.parse(raw);let r;
  if(x.mode==='official')r=official(x.sources);
  else if(x.mode==='institution'){r=institution(x.sources,x.target);if(x.scenario){const d=r.documents.find(d=>d.id===x.scenario.archive_id);check(d&&d.stage==='RKA'&&!d.holds.some(h=>h!=='DRAFT_OR_OTHER_LIFECYCLE_STAGE'&&h!=='EXPLICIT_COMPARABLE_AMOUNT_NOT_BOUND'),'SCENARIO_SOURCE_SCOPE_HOLD');r.scenario={...scenario(d.cost_rows[x.scenario.row],x.scenario.quantity),source_sha256:d.sha256,source_page:d.cost_rows[x.scenario.row].page,source_holds:d.holds};}}
  else throw Error('MODE_HOLD');process.stdout.write(JSON.stringify(r));
 }catch(e){process.stdout.write(JSON.stringify({...GUARD,state:'ENGINE_HOLD',error:/^[A-Z0-9_]+$/.test(e.message)?e.message:'ENGINE_EXCEPTION_HOLD'}));process.exitCode=1;}
}
