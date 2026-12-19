'use strict';
const $=id=>document.getElementById(id);
const STAGES=['KUA_PPAS','RKA','APBD','DPA','REALISASI'];
const LABEL={KUA_PPAS:'KUA–PPAS',RKA:'RKA',APBD:'APBD',DPA:'DPA',REALISASI:'Realisasi'};
const el=(tag,value,parent)=>{const n=document.createElement(tag);n.textContent=value;parent.append(n);return n;};
const money=n=>n==null?'Tidak teramati':new Intl.NumberFormat('id-ID',{style:'currency',currency:'IDR',maximumFractionDigits:2}).format(n);
const cents=n=>n==null?'Tidak teramati':money(n/100);
function table(parent,headers,rows){const wrap=el('div','',parent);wrap.className='scroll';const t=el('table','',wrap);let h=el('tr','',el('thead','',t));for(const x of headers)el('th',x,h);let b=el('tbody','',t);for(const row of rows){const tr=el('tr','',b);for(const x of row){const td=el('td','',tr);if(x instanceof Node)td.append(x);else td.textContent=String(x??'—');}}return t;}
function sourceLink(id,page,native=false){const a=document.createElement('a');a.textContent='PDF hlm. '+page;a.href=(native?'/api/document-evidence/'+encodeURIComponent(id)+'/original':'/api/qa-regulatory-r70b/pdf?source_id='+encodeURIComponent(id))+'#page='+page;a.target='_blank';a.rel='noopener noreferrer';return a;}
async function session(){const r=await fetch('/api/auth/session',{credentials:'same-origin',headers:{Accept:'application/json'}});const s=await r.json();if(!r.ok||s.status!=='AUTHENTICATED'||!s.csrf)throw Error('Login terlebih dahulu');return s;}
// Diagnostic receipt contains only allowlisted status codes, never credentials, raw response or paths.
const safeCode=v=>typeof v==='string'&&/^[A-Z][A-Z0-9_]{0,95}$/.test(v)?v:null;
function requestTrace(phase,extra={}){const r=$('institution-result');r.dataset.requestPhase=phase;for(const [k,v] of Object.entries(extra))r.dataset[k]=String(v??'');}
async function request(payload){
 const trace=payload.mode==='institution'&&!payload.scenario;
 if(trace)requestTrace('SESSION');
 const s=await session();
 if(trace)requestTrace('HTTP_PENDING');
 let r;try{r=await fetch('/api/document-evidence/fiscal-review',{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':s.csrf},body:JSON.stringify(payload)});}catch(e){if(trace)requestTrace('HTTP_NETWORK_HOLD');throw Error('HTTP_NETWORK_HOLD');}
 if(trace)requestTrace('HTTP_RECEIVED',{httpStatus:r.status});
 let x;try{x=await r.json();}catch(e){if(trace)requestTrace('HTTP_JSON_HOLD',{httpStatus:r.status});throw Error('HTTP '+r.status+' · HTTP_JSON_HOLD');}
 const diagnostic=safeCode(x?.diagnostic),phase=safeCode(x?.phase),state=safeCode(x?.state);
 if(trace)requestTrace('HTTP_JSON',{httpStatus:r.status,apiPhase:phase,apiDiagnostic:diagnostic,apiState:state,apiSchema:safeCode(x?.schema),apiEbr:safeCode(x?.ebr_resolution?.state),validationFields:Object.keys(x?.errors??{}).filter(k=>/^(mode|as_of|target(?:\.(?:year|org|code))?|archives(?:\.\d+\.(?:id|stage))?|discovery|source_pin(?:\.(?:sha256|physical_pages))?)$/.test(k)).join(',')});
 if(!r.ok)throw Error('HTTP '+r.status+' · '+[phase,state,diagnostic].filter(Boolean).join(' / '));
 if(x.schema!=='PI_M09_FISCAL_REVIEW_V1'||x.numeric_admission!==0||x.production_admission!=='DENIED'||x.formal_closure!=='NOT_PROMOTED')throw Error('API_GUARD_CONTRACT_HOLD');
 if(trace&&payload.as_of&&(!x.ebr_resolution||!['HOLD','ANALYTICAL_CANDIDATE_CONDITIONAL','RESOLVED_REVIEWER_ATTESTED_SCOPE_ONLY'].includes(x.ebr_resolution.state)||x.ebr_resolution.numeric_admission!==0||x.ebr_resolution.production_admission!=='DENIED'||x.ebr_resolution.formal_closure!=='NOT_PROMOTED'||!Array.isArray(x.ebr_resolution.observed_pairs)||!Array.isArray(x.ebr_resolution.remaining)))throw Error('EBR_RESPONSE_CONTRACT_HOLD');
 if(trace&&x.ebr_resolution?.state==='ANALYTICAL_CANDIDATE_CONDITIONAL'){const r=x.ebr_resolution,a=r.analytical_candidate,g=r.analytical_gates;if(!a||r.effective_budget!==null||r.checks?.G6_authority!==false||r.checks?.G7_history!==false||r.checks?.G4_temporal!==true||r.checks?.G5_account!==true||g?.exhaustive_history!==false||!['OBSERVED_PRINTED_CONTEXT','HOLD'].includes(g.G6_authority_context)||g.G7_tracked_history!=='TRACKED_CHAIN_OBSERVED_NOT_EXHAUSTIVE'||!/^\d+$/.test(a.amount_cents)||a.as_of!==payload.as_of||r.legal_applicability!=='NOT_ASSESSED')throw Error('CONDITIONAL_RESPONSE_CONTRACT_HOLD');}
 return x;
}
// Candidate discovery only; server remains the authority for scope and integrity.
function discoverFiscal(inventory,year){
 const candidates=[], skipped=[]; const seen=new Set();
 for(const a of inventory){
  if(a?.state!=='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'||! /^[A-F0-9]{64}$/.test(a.archive_id)||seen.has(a.archive_id))continue;
  seen.add(a.archive_id); const name=String(a.document_id??'').toUpperCase();
  const years=[...new Set(name.match(/(?<!\d)20\d{2}(?!\d)/g)??[])];
  const stages=STAGES.filter(t=>({KUA_PPAS:/\bKUA[ _-]*PPAS\b/,RKA:/\bRKA\b/,APBD:/\bAPBD\b/,DPA:/\b(?:DPA|DPPA)\b/,REALISASI:/\b(?:REALISASI|LRA)\b/}[t]).test(name.replace(/_/g,' ')));
  if(years.length!==1||years[0]!==String(year)||stages.length!==1){skipped.push(a.archive_id);continue;}
  candidates.push({stage:stages[0],id:a.archive_id});
 }
 const ambiguous=STAGES.filter(t=>t!=='DPA'&&candidates.filter(a=>a.stage===t).length>1);
 const usable=candidates.filter(a=>!ambiguous.includes(a.stage));
 return {archives:usable.length<=12?usable:[],ambiguous,skipped:skipped.length,overflow:usable.length>12};
}
const selected=new Set();let fiscalInventory=[];let autoMode=false,pinnedMode=false;let lastInstitution=null,lastPayload=null;
for(const stage of STAGES){const label=el('label',LABEL[stage],$('archives'));const s=el('select','',label);s.id='archive-'+stage;if(stage==='DPA'){s.multiple=true;s.size=4;}const o=el('option','Belum dipilih',s);o.value='';}
function renderOfficial(x){const root=$('official-result');root.replaceChildren();root.dataset.pair=x.representative_pair_verified?'PASS':'HOLD';root.dataset.guard=x.numeric_admission===0?'PASS':'HOLD';root.dataset.complete=x.complete_version_observation?'PASS':'HOLD';
 el('h3',x.representative_pair_verified?'Pasangan dasar dan perubahan III: 6/6 rekening cocok per PDF':'Pasangan sumber belum terverifikasi',root);
 table(root,['Versi tersimpan','Rekening','Peran kolom','Jumlah dasar/sebelum','Sesudah','Selisih','Status'],x.reconciliation.version_sums.map((v,i)=>[v.id,v.rows,v.role_header_observed?'Teramati':'Belum terikat',money(v.observed_literal_sums?.[0]),money(v.observed_literal_sums?.[1]),money(v.observed_literal_sums?.[2]),x.versions[i].state]));
 for(const v of x.versions){const d=el('details','',root);el('summary',v.id+' · '+v.rows.length+' rekening',d);el('small','SHA-256 '+v.sha256,d);
 if(v.metadata_warning)el('p','Anomali metadata: '+v.metadata_warning,d);
 if(v.holds?.length)el('p','Tertahan: '+v.holds.map(h=>h.state).join(', '),d);
 if(v.rows.length)table(d,['Kode rekening','Dasar / sebelum','Sesudah','Delta','Sumber'],v.rows.map(r=>[r.code,money(r.amounts[0]),money(r.amounts[1]),money(r.amounts[2]),sourceLink(v.registry_id,r.page)]));}
 el('h3','Kontinuitas antardokumen',root);table(root,['Dari','Ke','Rekening sama','Nilai berlanjut','Beda','Tidak teramati (lama/baru)'],x.reconciliation.continuity.map(e=>[e.from,e.to,e.matched_codes,e.literal_continuity_matches,e.literal_continuity_differences,e.unmatched_prior+'/'+e.unmatched_current]));
 el('p','Jumlah di atas adalah penjumlahan rekening yang teramati, bukan pengesahan pagu. Versi tanpa detail tidak berarti nol.',root);
}
$('official-run').onclick=async()=>{const b=$('official-run');b.disabled=true;$('official-result').replaceChildren();$('official-result').dataset.pair='';$('official-status').textContent='Memeriksa PDF terpatok…';try{renderOfficial(await request({mode:'official'}));$('official-status').textContent='Pemeriksaan selesai; hasil perlu ditinjau.';}catch(e){$('official-status').textContent='Tertahan: '+e.message;}finally{b.disabled=false;}};
$('load-archives').onclick=async()=>{const b=$('load-archives');b.disabled=true;selected.clear();$('institution-run').disabled=true;try{await session();const r=await fetch('/api/document-evidence/pdf-jobs',{credentials:'same-origin',headers:{Accept:'application/json'}});const x=await r.json();if(!r.ok||!Array.isArray(x.independent_archives))throw Error('Inventaris tidak tersedia');
 fiscalInventory=x.independent_archives;for(const stage of STAGES){const s=$('archive-'+stage);s.replaceChildren();el('option','Belum dipilih',s).value='';for(const a of x.independent_archives){if(a.state!=='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'||!/^[A-F0-9]{64}$/.test(a.archive_id))continue;const o=el('option',String(a.document_id)+' · '+a.archive_id.slice(0,12),s);o.value=a.archive_id;selected.add(a.archive_id);}for(const o of s.options)o.selected=o.value==='';}
 $('inventory-status').textContent=selected.size+' arsip native tersedia.';$('institution-run').disabled=false;
 }catch(e){$('inventory-status').textContent='Tertahan: '+e.message;}finally{b.disabled=false;}};
const autoButton=el('button','Temukan kandidat fiskal otomatis',$('archives'));autoButton.type='button';
const autoStatus=el('p','', $('archives'));const dateLabel=el('label','Tanggal analisis (opsional)',$('archives'));const asOf=el('input','',dateLabel);asOf.type='date';asOf.id='fiscal-as-of';
const strategyLabel=el('label','Metode versi APBD',$('archives'));const strategy=el('select','',strategyLabel);strategy.id='fiscal-version-strategy';el('option','Baseline teruji (2026)',strategy).value='';el('option','Telusuri keluarga versi dari registri',strategy).value='ledger';
autoButton.onclick=()=>{autoMode=true;pinnedMode=false;autoStatus.textContent='Mode otomatis server aktif. Jalankan pemeriksaan untuk menemukan kandidat dari arsip tenant.';$('institution-run').disabled=false;};
$('load-archives').addEventListener('click',()=>{autoMode=false;pinnedMode=false;autoStatus.textContent='Mode manual';});
const pinLabel=el('label','SHA-256 DPA asli (opsional)',$('archives'));const pinHash=el('input','',pinLabel);pinHash.id='fiscal-pin-sha';pinHash.placeholder='64 karakter heksadesimal';
const pageLabel=el('label','Jumlah halaman PDF asli',$('archives'));const pinPages=el('input','',pageLabel);pinPages.id='fiscal-pin-pages';pinPages.type='number';pinPages.min='1';pinPages.max='1800';
const pinButton=el('button','Cari DPA berdasarkan hash',$('archives'));pinButton.id='fiscal-pin-mode';pinButton.type='button';
const witnessButton=el('button','Gunakan bukti Relasi Media 2026',$('archives'));witnessButton.id='fiscal-pin-representative';witnessButton.type='button';
pinButton.onclick=()=>{pinnedMode=true;autoMode=false;autoStatus.textContent='Mode hash DPA aktif. Nama dokumen tidak dipakai sebagai bukti. Jalankan pemeriksaan.';$('institution-run').disabled=false;};
witnessButton.onclick=()=>{
 $('year').value='2026';$('org').value='2.16.2.20.2.21.01.0000';$('code').value='2.16.02.2.01.0014';asOf.value='2026-01-01';
 pinHash.value='4F9FA8A788FD72EC82EDC657D47B5B5540D039770229BBB474DE8229EC0B1793';pinPages.value='159';pinButton.onclick();
};
const raButton=el('button','Temukan target dari isi DPA terpilih',$('archives'));raButton.type='button';raButton.id='fiscal-ra-discover';
const raResult=el('div','',$('archives'));raResult.id='fiscal-ra-result';
raButton.onclick=async()=>{raButton.disabled=true;raResult.replaceChildren();raResult.dataset.state='RUNNING';try{
 const archives=[...$('archive-DPA').selectedOptions].filter(o=>o.value).map(o=>({stage:'DPA',id:o.value}));
 if(!archives.length||archives.length>3)throw Error('Pilih 1–3 arsip DPA untuk pemindaian.');
 const x=await request({mode:'representative',archives});
 if(x.state!=='REPRESENTATIVE_DISCOVERY_ONLY'||x.history_complete!==false||x.legal_applicability!=='NOT_ASSESSED')throw Error('DISCOVERY_CONTRACT_HOLD');
 for(const d of x.documents){el('p',d.id.slice(0,12)+' · '+(d.holds.join(', ')||'Kandidat isi PDF'),raResult);
 for(const t of d.targets){const b=el('button',t.year+' · '+t.org+' · '+t.code,raResult);b.type='button';b.onclick=()=>{autoMode=false;pinnedMode=false;$('year').value=String(t.year);$('org').value=t.org;$('code').value=t.code;strategy.value='ledger';for(const stage of STAGES)for(const o of $('archive-'+stage).options)o.selected=stage==='DPA'&&o.value===d.id;autoStatus.textContent='Target kandidat dipilih; tentukan tanggal analisis dan jalankan pemeriksaan.';};}}
 raResult.dataset.state='COMPLETE';raResult.dataset.count=String(x.documents.reduce((n,d)=>n+d.targets.length,0));
 }catch(e){el('p',String(e.message),raResult);raResult.dataset.state='HOLD';}finally{raButton.disabled=false;}};
const coverageButton=el('button','Temukan DPA otomatis — batch berikutnya',$('archives'));coverageButton.id='fiscal-coverage';coverageButton.type='button';
const coverageResult=el('div','',$('archives'));coverageResult.id='fiscal-coverage-result';
let coverageOffset=0,coverageFingerprint=null;const coverageScopes=new Set();const batchCandidates=new Map();
coverageButton.onclick=async()=>{coverageButton.disabled=true;if(coverageOffset===0){coverageResult.replaceChildren();batchCandidates.clear();}coverageResult.dataset.state='RUNNING';try{
 const x=await request({mode:'representative',discovery:'coverage',coverage_offset:coverageOffset,...(coverageFingerprint?{coverage_fingerprint:coverageFingerprint}:{})});
 const c=x.coverage;if(x.state!=='REPRESENTATIVE_DISCOVERY_ONLY'||x.history_complete!==false||!c||c.offset!==coverageOffset||c.history_complete!==false)throw Error('COVERAGE_CONTRACT_HOLD');
 coverageFingerprint=c.inventory_fingerprint;
 for(const d of x.documents){el('p',d.id.slice(0,12)+' · '+(d.holds.join(', ')||d.targets.length+' kandidat'),coverageResult);
 for(const t of d.targets){batchCandidates.set(d.id+":"+t.year+":"+t.org+":"+t.code,{id:d.id,target:t});coverageScopes.add(t.year+' · '+t.org);const b=el('button',t.year+' · '+t.org+' · '+t.code,coverageResult);b.type='button';b.onclick=()=>{autoMode=false;pinnedMode=false;$('year').value=String(t.year);$('org').value=t.org;$('code').value=t.code;strategy.value='ledger';const select=$('archive-DPA');if(![...select.options].some(o=>o.value===d.id)){const o=el('option',d.id,select);o.value=d.id;}selected.add(d.id);$('institution-run').disabled=false;for(const stage of STAGES)for(const o of $('archive-'+stage).options)o.selected=stage==='DPA'&&o.value===d.id;autoStatus.textContent='Kandidat dipilih; tentukan tanggal analisis.';};}}
 el('p','Cakupan teramati: '+[...coverageScopes].join('; ')+' · kandidat arsip '+c.candidate_count+' · dilewati '+c.skipped+' · bukan inventaris lengkap.',coverageResult);
 coverageResult.dataset.state='COMPLETE';coverageResult.dataset.count=String(x.documents.length);
 if(c.next_offset===null){coverageOffset=0;coverageFingerprint=null;coverageScopes.clear();coverageButton.textContent='Ulangi pemindaian kandidat DPA';}else{coverageOffset=c.next_offset;coverageButton.textContent='Lanjutkan batch DPA';}
 }catch(e){el('p',String(e.message),coverageResult);coverageResult.dataset.state='HOLD';coverageOffset=0;coverageFingerprint=null;coverageScopes.clear();batchCandidates.clear();}finally{coverageButton.disabled=false;}};
const batchButton=el('button','Analisis pasangan APBD–DPA (maks. 2 target)',$('archives'));batchButton.id='fiscal-pair-batch';batchButton.type='button';
const batchResult=el('div','',$('archives'));batchResult.id='fiscal-pair-result';
function selectBatch(items,date){
 const year=Number(date.slice(0,4));const eligible=items.filter(x=>x.target.year===year);const groups=new Map();
 for(const x of eligible){const k=x.target.org;if(!groups.has(k))groups.set(k,[]);groups.get(k).push(x);}
 const out=[];for(const g of groups.values()){if(out.length===2)break;out.push(g[0]);}
 if(out.length===1){const other=eligible.find(x=>x.target.org===out[0].target.org&&x.target.code!==out[0].target.code);if(other)out.push(other);}
 return out;
}
batchButton.onclick=async()=>{batchButton.disabled=true;coverageButton.disabled=true;batchResult.replaceChildren();batchResult.dataset.state='RUNNING';batchResult.dataset.count='0';batchResult.dataset.conditional='0';try{
 const date=asOf.value;if(!/^\d{4}-\d{2}-\d{2}$/.test(date))throw Error('Tentukan tanggal analisis terlebih dahulu.');
 const picks=selectBatch([...batchCandidates.values()],date);if(!picks.length)throw Error('Jalankan discovery DPA untuk tahun tanggal analisis.');
 let completed=0,conditional=0;for(const item of picks){const t=item.target;const line=el('p',t.year+' · '+t.org+' · '+t.code+' — memproses',batchResult);
 try{const x=await request({mode:'institution',version_strategy:'ledger',as_of:date,target:t,archives:[{id:item.id,stage:'DPA'}]});const r=x.ebr_resolution;
 if(x.target?.year!==t.year||x.target?.org!==t.org||x.target?.code!==t.code||x.legal_applicability!=='NOT_ASSESSED')throw Error('BATCH_SCOPE_HOLD');
 const v=analyticalView(x);line.textContent=t.code+' · '+v.message+' · '+(v.amount==null?'Tidak ada nominal kandidat':cents(v.amount));renderAuthorityEvidence(batchResult,x);completed++;if(v.state==='CONDITIONAL')conditional++;
 }catch(e){line.textContent=t.code+' · HOLD · '+String(e.message);}}
 batchResult.dataset.count=String(completed);batchResult.dataset.conditional=String(conditional);batchResult.dataset.state=completed===picks.length?'COMPLETE':'HOLD';el('p','Hasil '+completed+'/'+picks.length+'; kandidat bersyarat '+conditional+'; bukan pengesahan atau riwayat lengkap.',batchResult);
 }catch(e){el('p',String(e.message),batchResult);batchResult.dataset.state='HOLD';}finally{batchButton.disabled=false;coverageButton.disabled=false;}};
function rawPayload(){if(pinnedMode){
 const sha=pinHash.value.trim().toUpperCase(),pages=Number(pinPages.value);
 if(!/^[A-F0-9]{64}$/.test(sha)||!Number.isInteger(pages)||pages<1||pages>1800||!asOf.value)throw Error('Hash, jumlah halaman dan tanggal analisis harus valid.');
 return {mode:'institution',discovery:'pinned_source',source_pin:{sha256:sha,physical_pages:pages},as_of:asOf.value,target:{year:Number($('year').value),org:$('org').value.trim(),code:$('code').value.trim()}};
 }if(autoMode)return {mode:'institution',discovery:'auto',...(asOf.value?{as_of:asOf.value}:{}),target:{year:Number($('year').value),org:$('org').value.trim(),code:$('code').value.trim()}};const archives=STAGES.flatMap(stage=>[...$('archive-'+stage).selectedOptions].map(o=>({stage,id:o.value}))).filter(a=>a.id);if(archives.some(a=>!selected.has(a.id))||new Set(archives.map(a=>a.id)).size!==archives.length)throw Error('Pilih arsip berbeda yang tersedia');return {mode:'institution',...(asOf.value?{as_of:asOf.value}:{}),target:{year:Number($('year').value),org:$('org').value.trim(),code:$('code').value.trim()},archives};}
function payload(){const p=rawPayload();if(strategy.value==='ledger')p.version_strategy='ledger';return p;}
function authorityEvidence(x){
 const r=x.ebr_resolution??{}, b=r.attestation_binding??{}, g=r.analytical_gates??{};
 const hash=v=>typeof v==='string'&&/^[a-f0-9]{64}$/i.test(v);
 const same=(a,b)=>hash(a)&&hash(b)&&a.toUpperCase()===b.toUpperCase();
 const page=(v,max)=>Number.isInteger(v)&&v>0&&v<=max;
 const d=(x.documents??[]).find(d=>d.stage==='DPA'&&same(d.sha256,b.selected_dpa_sha256)&&b.dpa_history?.some(h=>h.id===d.id&&same(h.sha256,d.sha256)));
 const a=d?.execution_interval?.approval,c=g.consent,n=g.normative;
 const pp=!!(d&&a?.state==='PRINTED_APPROVAL_CONTEXT_REVIEW_ONLY'&&same(a.source_sha256,d.sha256)&&hash(a.text_sha256)&&a.page===1&&page(a.page,d.physical_pages));
 const sd=!!(pp&&c?.id===d.id&&same(c.sha256,d.sha256)&&hash(c.text_sha256)&&page(c.page,d.physical_pages)&&c.page!==a.page&&c.date===a.date);
 const norm=!!(n&&hash(n.id)&&hash(n.sha256)&&hash(n.text_sha256)&&Number.isInteger(n.page)&&n.page>0&&n.applicability==='NOT_ASSESSED');
 return {state:pp&&sd&&norm?'PRINTED_EVIDENCE_BOUND':'EVIDENCE_GAP_HOLD',rows:[
 {role:'PPKD — persetujuan tercetak',observed:pp,ref:pp?{id:d.id,page:a.page}:null,missing:'Tanda tangan tidak diverifikasi'},
 {role:'Sekda — konteks persetujuan',observed:sd,ref:sd?{id:d.id,page:c.page}:null,missing:'Tanda tangan tidak diverifikasi'},
 {role:'Dasar normatif',observed:norm,ref:norm?{id:n.id,page:n.page}:null,missing:'Keberlakuan norma terhadap kasus dan tanggal'},
 {role:'Riwayat dokumen',observed:false,ref:null,missing:'Riwayat tidak dibuktikan lengkap'}],
 signature:'NOT_VERIFIED',legal:'NOT_ASSESSED',history_complete:false};
}
function renderAuthorityEvidence(parent,x){
 const v=authorityEvidence(x), section=el('section','',parent);section.className='fiscal-authority-evidence';section.dataset.state=v.state;section.dataset.observed=String(v.rows.filter(r=>r.observed).length);section.dataset.signature=v.signature;section.dataset.history=String(v.history_complete);
 el('h4','C1 — Peta bukti otoritas dan kekurangan bukti',section);
 table(section,['Peran bukti','Observasi','Dokumen asli','Bukti lanjutan diperlukan'],v.rows.map(r=>[r.role,r.observed?'TERIKAT — bukan autentikasi':'HOLD',r.ref?sourceLink(r.ref.id,r.ref.page,true):'—',r.missing]));
 el('p','Diagnostik observasi saja; tidak mengubah G6/G7 atau keputusan anggaran.',section);
 const c=x.signature_c2;const panel=el('section','',section);panel.className='fiscal-signature-c2';
 const bound=!!(c&&x.documents?.some(d=>d.id===c.id&&d.stage==='DPA'&&d.sha256===c.sha256)&&x.ebr_resolution?.attestation_binding?.selected_dpa_sha256===c.sha256);
 panel.dataset.state=bound?c.state:'SIGNATURE_SOURCE_HOLD';panel.dataset.bound=String(bound);panel.dataset.authenticity='NOT_VERIFIED';
 el('h4','C2 — Integritas sumber analisis',panel);
 el('p',panel.dataset.state+' · Autentisitas belum terverifikasi',panel);
 if(bound&&c.signatures?.length)table(panel,['Integritas kriptografis (laporan alat)','Cakupan dokumen'],c.signatures.map(v=>[v.integrity,v.coverage]));
 el('p','Tanda tangan tidak diverifikasi. Riwayat tidak dibuktikan lengkap. Bukan pengesahan hukum.',panel);

}
function analyticalView(x){
 const s=x.scoped_decision,a=s?.analyses?.apbd_dpa,r=a?.result;
 if(s?.schema==='PI_SCOPED_FISCAL_DECISION_V1'&&s.numeric_admission===0&&a?.state==='AVAILABLE'&&r?.state==='ANALYTICAL_RECONCILIATION_AVAILABLE'&&r.effective_budget===null&&r.numeric_admission===0&&/^\d+$/.test(String(r.dpa?.amount_cents))&&r.difference_cents==='0')return {state:'AVAILABLE',amount:r.dpa.amount_cents,result:r,message:'Berfungsi — APBD dan DPA cocok pada rekening yang diperiksa; bukan pengesahan anggaran.'};
 if(a?.state==='FUNCTION_FAILURE')return {state:'FUNCTION_FAILURE',message:'Pemrosesan gagal — periksa sumber atau jalankan ulang.'};
 const legacy=x.ebr_resolution?.analytical_candidate;
 if(x.ebr_resolution?.state==='ANALYTICAL_CANDIDATE_CONDITIONAL'&&legacy&&/^\d+$/.test(String(legacy.amount_cents)))return {state:'CONDITIONAL',amount:legacy.amount_cents,message:'Kandidat analitis tersedia; cakupan belum direkonsiliasi melalui keputusan baru.'};
 return {state:'HOLD',message:'HOLD — bukti untuk analisis ini belum mencukupi.'};
}
function renderAnalytical(parent,x){const v=analyticalView(x);const section=el('section','',parent);section.dataset.scopedState=v.state;el('h3','Hasil analisis APBD–DPA',section);el('p',v.message,section);if(v.amount!=null)el('p',cents(v.amount),section);if(v.result){const r=v.result;el('p','Selisih: '+cents(r.difference_cents)+' · per '+r.as_of,section);const page=r.identity?.reference?.reference_page;if(r.dpa?.id&&Number.isInteger(page))section.append(sourceLink(r.dpa.id,page,true));}const f=x.scoped_decision?.analyses?.full_lifecycle;if(f?.missing_stages?.length)el('p','Data siklus belum tersedia: '+f.missing_stages.map(k=>LABEL[k]??k).join(', '),section);return v;}
function renderInstitution(x){const root=$('institution-result');root.replaceChildren();root.dataset.guard=x.numeric_admission===0?'PASS':'HOLD';root.dataset.chain=x.rulepack.compatible_candidate_chain?'CANDIDATE':'HOLD';renderAnalytical(root,x);
 if(x.native_discovery){
 const n=x.native_discovery;el('p','Discovery server: '+n.state+' · '+n.archives.length+' kandidat; '+n.skipped+' dilewati; riwayat belum terbukti.',root);
 if(n.state.startsWith('PINNED_SOURCE_')){
  root.dataset.nativePinState=n.state;root.dataset.nativePinMatches=String(n.matching_bundles??0);root.dataset.nativePinSelected=String(n.archives.length);
  el('p','Bukti hash: '+(n.matching_bundles??0)+' bundle cocok; '+(n.examined??0)+' diperiksa; '+(n.unverifiable??0)+' tidak dapat diverifikasi.',root);
  if(n.state==='PINNED_SOURCE_NOT_FOUND')el('p','PDF asli belum ditemukan dalam arsip independen tenant. Gunakan alur arsip dokumen native untuk memasukkan PDF yang sama; jalankan pemeriksaan hash lagi.',root);
  else if(n.state!=='PINNED_SOURCE_RECEIPT_MATCH')el('p','Inventaris belum cukup untuk membuktikan keberadaan atau ketiadaan sumber. Tidak ada penerimaan otomatis.',root);
 }
 }
 if(x.ledger_family){const f=x.ledger_family;root.dataset.ledgerFamily=f.state;root.dataset.ledgerCount=String(f.expected_ids?.length??0);el('h3','Keluarga versi APBD dari registri',root);el('p',f.state+(f.reason?' · '+f.reason:''),root);if(f.members?.length)table(root,['Instrumen','Urutan'],f.members.map(m=>[m.id,m.ordinal]));if(f.unseen?.length)el('p','Sumber belum terbaca: '+f.unseen.join(', '),root);}
 if(x.regulatory_context){const g=x.regulatory_context;root.dataset.regulatoryContext=g.state;root.dataset.regulatoryReason=g.reason??'';root.dataset.regulatoryWitnesses=String(g.verified_reference_count??0);root.dataset.regulatoryLegal=g.legal_applicability??'';root.dataset.regulatoryHistory=String(g.history_complete);root.dataset.regulatoryCase=g.case_date??'';el('h3','Konteks regulatif M07',root);el('p',g.state+' · '+g.root+' · bukan penetapan keberlakuan hukum',root);if(g.reason)el('p','Diagnostik M07: '+g.reason,root);if(g.relations?.length)table(root,['Dari','Relasi kandidat','Ke','Lokasi bukti','Tanggal observasi'],g.relations.map(e=>[e.from,e.type,e.to,e.source_locator,e.observed_on]));}
 if(x.ebr_resolution){const r=x.ebr_resolution;root.dataset.ebr=r.state;root.dataset.realPair=r.observed_pairs.some(p=>p.apbd_sha256==='E4AAA45F33B7254FDB7BBE3A0BC456999FD2CE3E19D8C07B874C640A5E1DEE24'&&p.dpa_sha256==='4F9FA8A788FD72EC82EDC657D47B5B5540D039770229BBB474DE8229EC0B1793'&&p.amount_cents==='8706300000'&&p.accounts===3)?'PASS':'HOLD';el('h3','Detail sertifikasi (bukan keputusan analitis)',root);
 el('p',r.state==='RESOLVED_REVIEWER_ATTESTED_SCOPE_ONLY'?'Anggaran efektif dalam lingkup attestasi reviewer: '+cents(r.effective_budget.amount_cents):'Keputusan efektif tertahan; kecocokan literal bukan otorisasi.',root);
 if(r.state==='ANALYTICAL_CANDIDATE_CONDITIONAL'){
 const a=r.analytical_candidate,g=r.analytical_gates;
 root.dataset.analysisAmount=a.amount_cents;root.dataset.analysisAsOf=a.as_of;root.dataset.analysisG6=g.G6_authority_context;root.dataset.analysisG7=g.G7_tracked_history;root.dataset.analysisNormativeSha=g.normative?.sha256??'';root.dataset.analysisNormativePage=String(g.normative?.page??'');root.dataset.analysisConsentPage=String(g.consent?.page??'');root.dataset.analysisNoEffective=String(r.effective_budget===null);root.dataset.analysisNoExhaustive=String(g.exhaustive_history===false);
 el('h4','Kandidat anggaran analitis (bukan pengesahan anggaran)',root);
 el('p',cents(a.amount_cents)+' · per '+a.as_of+' · versi yang teramati',root);
 table(root,['Bukti analitis','Hasil','Sumber'],[['Konteks persetujuan tercetak',g.consent?'Teramati; tanda tangan tidak diverifikasi':'Konteks belum ditemukan',g.consent?sourceLink(g.consent.id,g.consent.page,true):'HOLD'],['Konteks aturan',g.normative?'Norma kandidat; keberlakuan belum dinilai':'Norma kandidat belum ditemukan',g.normative?sourceLink(g.normative.id,g.normative.page,true):'HOLD'],['Riwayat terlacak',g.as_of_apbd_count+' APBD dan '+g.as_of_dpa_count+' DPA sampai tanggal analisis; bukan sensus lengkap','—']]);
 el('p','Tidak memerlukan attestasi reviewer untuk hasil analitis ini. Pengesahan resmi, angka produksi dan riwayat lengkap tetap belum terbukti.',root);
 }
 table(root,['Gerbang','Status'],Object.entries(r.checks).map(([k,v])=>[k,v?'PASS':'HOLD']));
 if(r.observed_pairs.length)table(root,['APBD','DPA','Nominal literal','Rekening'],r.observed_pairs.map(p=>[sourceLink(p.apbd_registry_id,p.apbd_page,false),sourceLink(p.dpa_id,p.dpa_pages[0],true),cents(p.amount_cents),p.accounts]));
 if(r.remaining.length)el('p',(r.state==='HOLD'?'Hambatan: ':'Keterbatasan: ')+r.remaining.join('; '),root);
 renderAuthorityEvidence(root,x);
 if(r.attestation_binding){const d=el('details','',root);el('summary','Binding untuk reviewer berwenang',d);el('pre',JSON.stringify(r.attestation_binding,null,2),d);}
 }
 table(root,['Tahap','Status'],x.stage_gate.map(s=>[LABEL[s.stage],s.state]));
 table(root,['Hubungan','Status','Selisih literal'],x.edges.map(e=>[LABEL[e.from]+' → '+LABEL[e.to],e.state,cents(e.difference_cents)]));
 const v=x.candidate_validation; if(v){el('p','Rantai fiskal: '+(v.state==='LITERAL_CHAIN_ARITHMETIC_PASS'?'Bukti nominal lengkap':'Bukti belum lengkap atau tidak konsisten'),root);el('p','Penyerapan: '+(v.absorption_basis_points==null?'Belum dapat dihitung':(v.absorption_basis_points/100)+'%'),root);}
 const cost=$('cost-row');cost.replaceChildren();el('option','Pilih rincian RKA/DPA',cost).value='';
 for(const d of x.documents){const det=el('details','',root);det.open=true;el('summary',LABEL[d.stage]+' · '+d.state,det);el('small','SHA-256 '+(d.sha256??'Tidak terverifikasi'),det);el('p','Bukti lingkup: '+JSON.stringify(d.observations??{}),det);el('p','Penghalang: '+(d.holds.join(', ')||'Tidak ada penghalang literal; pengesahan resmi belum dibuktikan.'),det);el('p','Nominal terikat: '+cents(d.amount_cents),det);
 if(d.amount_witnesses?.length)table(det,['Literal nominal','Bukti'],d.amount_witnesses.map(v=>[v.literal,sourceLink(d.id,v.page,true)]));
 if(d.cost_rows.length){table(det,['Rekening','Volume','Harga satuan','Jumlah','Bukti'],d.cost_rows.map(v=>[v.account,v.quantity+' '+v.unit,cents(v.unit_price_cents),cents(v.total_cents),sourceLink(d.id,v.page,true)]));
 if(['RKA','DPA'].includes(d.stage)&&!d.holds.some(h=>!['DRAFT_OR_OTHER_LIFECYCLE_STAGE','EXPLICIT_COMPARABLE_AMOUNT_NOT_BOUND'].includes(h)))d.cost_rows.forEach((v,i)=>{el('option',v.account+' · '+v.quantity+' '+v.unit+' × '+cents(v.unit_price_cents),cost).value=d.id+':'+i;});}}
 $('scenario-run').disabled=cost.options.length<=1;el('p','Penerimaan angka: BLOCKED · Dasar harga: NOT_VERIFIED · Produksi: DENIED',root);
}
$('institution-run').type='submit';
$('institution-form').onsubmit=async e=>{
 e.preventDefault();const b=$('institution-run'),root=$('institution-result');
 if(b.disabled)return;
 b.disabled=true;lastInstitution=null;lastPayload=null;$('scenario-run').disabled=true;
 root.replaceChildren();for(const k of Object.keys(root.dataset))delete root.dataset[k];
 requestTrace('SUBMIT',{runState:'RUNNING'});$('institution-status').textContent='Memeriksa arsip…';
 try{
  const p=payload();requestTrace('PAYLOAD',{archiveCount:p.archives?.length??0,asOf:p.as_of??'',discovery:p.discovery??'manual'});
  const x=await request(p);requestTrace('RENDER');
  renderInstitution(x);lastInstitution=x;lastPayload=p;
  requestTrace('COMPLETE',{runState:'COMPLETE'});
  $('institution-status').textContent=analyticalView(x).message;
 }catch(e){
  root.dataset.failurePhase=root.dataset.requestPhase??'UNKNOWN';root.dataset.runState='ERROR';
  $('institution-status').textContent='Tertahan: '+e.message;
 }finally{b.disabled=false;}
};
$('quantity').step='any';
$('scenario-form').onsubmit=async e=>{e.preventDefault();const b=$('scenario-run');b.disabled=true;try{if(!lastInstitution||JSON.stringify(payload())!==JSON.stringify(lastPayload)||!$('cost-row').value)throw Error('Periksa ulang rantai');const [archive_id,row]=$('cost-row').value.split(':');const x=await request({...lastPayload,scenario:{archive_id,row:Number(row),quantity:Number($('quantity').value)}});if(!x.scenario)throw Error('Simulasi belum tersedia');$('scenario-status').textContent='Simulasi aritmetika: '+cents(x.scenario.projected_cents)+' · Selisih '+cents(x.scenario.difference_cents)+' · Bukan persetujuan alokasi.';}catch(e){$('scenario-status').textContent='Tertahan: '+e.message;}finally{b.disabled=false;}};
session().then(()=>{$('official-run').disabled=false;$('load-archives').disabled=false;$('official-status').textContent='Siap diperiksa.';}).catch(e=>$('official-status').textContent=e.message);
