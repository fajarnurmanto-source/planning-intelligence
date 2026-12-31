'use strict';
(function(){
const KIND={T:'Perkembangan',E:'Target dan capaian',B:'Posisi relatif'};
const fields=['title','question','evidence','analysis','evaluation','recommendation','conclusion'];
function sameContext(c,e){return !!c&&c.region===e.region&&String(c.year)===String(e.year)&&c.scope===e.scope;}
function verifyReceipt(r,e){
 if(!r||r.schema!=='PI_M12_WORKSPACE_EVIDENCE_V2'||r.run!=='analysis'||r.scope!=='CURRENT_REQUEST_AUTHORIZED_LOCAL_READ_ONLY'||r.production_admission!==false||r.semantic_join!=='HOLD'||!sameContext(r.context,e)||r.context.archive!==''||r.context.indicator!==''||! /^[a-f0-9]{64}$/.test(r.context_sha256||'')||!r.results||!Array.isArray(r.results.facts)||!Array.isArray(r.results.charts)||!Array.isArray(r.results.narrative)||!Array.isArray(r.results.holds)||! /^[a-f0-9]{64}$/.test(r.receipt_sha256||''))throw Error('Bukti tidak sesuai konteks atau batas penggunaan.');
 const ids=new Set();for(const f of r.results.facts){if(!f||typeof f.id!=='string'||ids.has(f.id)||typeof f.fact!=='string'||f.binding!=='LOCAL_ROW_REFERENCE_ONLY'||!f.ref||!['M10_READ_MODEL_ROW','M10_TEMPORAL_ROWS'].includes(f.ref.type)||! /^[a-f0-9]{64}$/.test(f.ref.model_sha256||f.ref.file_sha256||'')||! /^[a-f0-9]{64}$/.test(f.ref.row_sha256||f.ref.rows_sha256||''))throw Error('Rujukan fakta tidak valid.');ids.add(f.id);}
 for(const n of r.results.narrative)if(!n||typeof n.heading!=='string'||typeof n.text!=='string'||!Array.isArray(n.ids)||!n.ids.length||n.ids.some(id=>!ids.has(id)))throw Error('Narasi tidak terikat pada fakta.');
 for(const c of r.results.charts)if(!c||!ids.has(c.id)||typeof c.indicator!=='string'||typeof c.unit!=='string'||!['B','E','T'].includes(c.kind)||!Array.isArray(c.rows)||c.rows.length<2||c.rows.length>3||c.rows.some(x=>!x||typeof x.label!=='string'||!(typeof x.value==='number'||typeof x.value==='string'&&x.value.trim()!=='')||!Number.isFinite(Number(x.value))))throw Error('Grafik tidak terikat atau tidak valid.');
 return r;
}
function chartPlan(rows){const values=rows.map(x=>Number(x.value));return {bar:values.every(x=>x>=0)&&Math.max(...values)>0,max:Math.max(0,...values)};}
function verifyDraft(r,e,w=null,study=""){if((r?.study||"")!==study)throw Error("Identitas kajian tidak sesuai.");if(w!==null&&(!r||r.work!==w||r.record!=='notes'))throw Error('Ruang kerja draf tidak sesuai.');if(!r||!sameContext(r.context,e)||!r.draft||!Number.isSafeInteger(r.draft.version)||r.draft.version<0||!r.draft.notes||fields.some(k=>typeof r.draft.notes[k]!=='string'))throw Error('Draf tidak sesuai konteks.');return r.draft;}
if(typeof module==='object'&&module.exports){module.exports={verifyReceipt,verifyDraft,sameContext,chartPlan};return;}
const $=id=>document.getElementById(id);const body=document.body.dataset;const expected={region:body.region,year:body.year,scope:body.scope};const work=body.work||'auditor';const study=body.study||'';const studyArg=study?{study}:{};const q=new URLSearchParams({region:expected.region,year:expected.year,work,...studyArg});let draft=null,bound=null,dirty=false,loadingDraft=false;
const form=$('draft-form'),inputs=form?[...form.querySelectorAll('[data-draft-field]')]:[];
const txt=(id,v)=>{if($(id))$(id).textContent=v;};
function el(tag,v,cls){const n=document.createElement(tag);if(v!==null)n.textContent=v;if(cls)n.className=cls;return n;}
function reportReady(){for(const id of ['export-review','print-review'])if($(id))$(id).disabled=!bound||dirty||!!form&&!draft;}
function applyDraft(v){draft=v;dirty=false;for(const n of inputs){n.value=v.notes[n.dataset.draftField];n.disabled=false;}$('save-draft').disabled=false;txt('draft-state',v.version?'Draf tersimpan':'Belum ada draf');txt('draft-status',v.updated_at?'Terakhir disimpan: '+new Date(v.updated_at).toLocaleString('id-ID'):'Belum ada catatan. Isi dan simpan sesuai kebutuhan.');reportReady();}
async function jsonFetch(url,opts={}){const r=await fetch(url,{credentials:'same-origin',cache:'no-store',redirect:'error',...opts,headers:{Accept:'application/json',...(opts.headers||{})}});if(!r.ok&&r.status!==409)throw Error(r.status===401||r.status===403?'Akses tidak tersedia. Masuk kembali atau periksa peran.':'Layanan belum tersedia (HTTP '+r.status+').');if(!r.headers.get('content-type')?.includes('application/json'))throw Error('Respons bukan data JSON.');return {status:r.status,body:await r.json()};}
async function loadDraft(){if(loadingDraft)return;if(dirty&&!confirm('Muat ulang akan membuang perubahan yang belum disimpan. Lanjutkan?'))return;loadingDraft=true;$('save-draft').disabled=true;$('reload-draft').disabled=true;inputs.forEach(n=>n.disabled=true);try{const r=await jsonFetch('/pi/planning/draft?'+q);applyDraft(verifyDraft(r.body,expected,work,study));}catch(e){txt('draft-status',e.message);txt('draft-state','Perlu diperiksa');if(draft){inputs.forEach(n=>n.disabled=false);$('save-draft').disabled=false;}}finally{loadingDraft=false;$('reload-draft').disabled=false;}}
if(form){inputs.forEach(n=>n.addEventListener('input',()=>{dirty=true;txt('draft-state','Belum disimpan');reportReady();}));$('reload-draft').onclick=loadDraft;form.addEventListener('submit',async e=>{e.preventDefault();if(!draft||loadingDraft)return;const notes={...draft.notes};inputs.forEach(n=>notes[n.dataset.draftField]=n.value);loadingDraft=true;$('save-draft').disabled=true;$('reload-draft').disabled=true;inputs.forEach(n=>n.disabled=true);try{const r=await jsonFetch('/pi/planning/draft',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({region:expected.region,year:expected.year,work,...studyArg,version:draft.version,notes})});const v=verifyDraft(r.body,expected,work,study);if(r.status===409){txt('draft-status','Draf diubah di tab lain. Salin perubahan Anda, lalu muat ulang; tidak ditimpa.');txt('draft-state','Konflik versi');return;}applyDraft(v);}catch(err){txt('draft-status',err.message);txt('draft-state','Belum disimpan');}finally{loadingDraft=false;inputs.forEach(n=>n.disabled=false);$('save-draft').disabled=false;$('reload-draft').disabled=false;}});window.addEventListener('beforeunload',e=>{if(dirty){e.preventDefault();e.returnValue='';}});loadDraft();}
const perfForm=$('performance-form');
if(perfForm){
 const nodes=[...perfForm.querySelectorAll('[data-performance-field]')];
 const names=nodes.map(n=>n.dataset.performanceField), labels=Object.fromEntries(nodes.map(n=>[n.dataset.performanceField,n.parentElement.textContent.trim()]));
 let current=null,busy=false,changed=false;
 const disable=v=>{nodes.forEach(n=>n.disabled=v);$('performance-save').disabled=v||!current;$('performance-reload').disabled=v;$('performance-export').disabled=v||!current||changed;};
 function verify(r){
  if(!r||!sameContext(r.context,expected)||r.work!==work||(r.study||'')!==study||r.record!=='performance'||!Number.isSafeInteger(r.version)||r.version<0||!r.performance||names.some(k=>typeof r.performance[k]!=='string')||r.assessment?.status!=='DRAFT_UNVERIFIED'||r.assessment?.semantic_join!=='HOLD'||r.assessment?.fiscal_amount!=='HOLD'||r.assessment?.causal_effect!=='HOLD'||r.assessment?.production_admission!==false||!r.assessment.missing||Object.values(r.assessment.missing).some(v=>!Array.isArray(v)||v.some(k=>!names.includes(k))))throw Error('Lembar tidak sesuai ruang kerja atau konteks.');
  return r;
 }
 function apply(r){current=r;changed=false;nodes.forEach(n=>n.value=r.performance[n.dataset.performanceField]);const missing=Object.values(r.assessment.missing).flat();const list=$('performance-gaps');list.replaceChildren();for(const k of missing)list.append(el('li','Lengkapi: '+labels[k]));txt('performance-status',missing.length?'Masih ada '+missing.length+' isian yang belum lengkap.':'Isian struktural lengkap; hubungan dan nilai masih perlu ditelaah.');txt('performance-state',r.version?'Draf tersimpan':'Belum disimpan');}
 async function reload(){if(busy||changed&&!confirm('Buang perubahan lembar yang belum disimpan?'))return;busy=true;disable(true);try{const u=new URLSearchParams({...expected,work,...studyArg,record:'performance'});apply(verify((await jsonFetch('/pi/planning/draft?'+u)).body));}catch(e){txt('performance-status',e.message);}finally{busy=false;disable(!current);$('performance-reload').disabled=false;}}
 $('performance-reload').onclick=reload;
 nodes.forEach(n=>n.addEventListener('input',()=>{changed=true;txt('performance-state','Belum disimpan');$('performance-export').disabled=true;}));
 perfForm.addEventListener('submit',async e=>{e.preventDefault();if(!current||busy)return;busy=true;disable(true);try{const performance=Object.fromEntries(nodes.map(n=>[n.dataset.performanceField,n.value]));const r=await jsonFetch('/pi/planning/draft',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({region:expected.region,year:expected.year,work,...studyArg,record:'performance',version:current.version,performance})});const verified=verify(r.body);if(r.status===409){txt('performance-status','Lembar berubah di tab lain. Salin perubahan Anda sebelum memuat ulang.');return;}apply(verified);}catch(e){txt('performance-status',e.message);}finally{busy=false;disable(false);}});
 $('performance-export').onclick=()=>{if(!current||changed||busy)return;const data={status:'DRAFT_UNVERIFIED',context:expected,work,...studyArg,version:current.version,performance:current.performance,assessment:current.assessment};const url=URL.createObjectURL(new Blob([JSON.stringify(data,null,2)],{type:'application/json'}));const a=el('a',null);a.href=url;a.download='PI-lembar-kinerja-'+work+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);};
 window.addEventListener('beforeunload',e=>{if(changed){e.preventDefault();e.returnValue='';}});reload();
}
function chart(c){const bars=$('bound-bars'),tb=$('bound-table');bars.replaceChildren();tb.replaceChildren();const plan=chartPlan(c.rows);txt('bound-unit',c.indicator+' · '+c.unit+' · '+(c.kind==='T'?'Titik awal/akhir, bukan deret tahunan':c.kind==='E'?'Target dan capaian':'Perbandingan deskriptif')+(!plan.bar?' · Nilai disajikan dalam tabel karena seri mengandung nilai negatif atau seluruhnya nol.':''));for(const r of c.rows){const row=el('tr',null);row.append(el('td',r.label),el('td',String(r.value)));tb.append(row);if(plan.bar){const bar=el('div',null,'bound-bar'),meter=el('meter',null);meter.min=0;meter.max=plan.max;meter.value=Number(r.value);meter.setAttribute('aria-label',r.label+' '+c.unit);bar.append(el('span',r.label),meter,el('strong',String(r.value)));bars.append(bar);}}}
let evidenceState=null,evidenceBusy=false;
const evidencePanel=$('evidence-register');
function evidencePayload(r){if(!r||!sameContext(r.context,expected)||r.work!==work||r.study!==study||r.record!=='evidence'||!Number.isSafeInteger(r.version)||r.version<0||r.reference_only!==true||r.semantic_join!=='HOLD'||r.production_admission!==false||!Array.isArray(r.items)||r.items.length>10||r.items.some(x=>!x||!['fact','archive'].includes(x.kind)||!/^[a-f0-9]{64}$/.test(x.key)||!/^[a-f0-9]{64}$/.test(x.source_sha256)||!/^[a-f0-9]{64}$/.test(x.receipt_sha256)||typeof x.label!=='string'||typeof x.source_id!=='string'))throw Error('Daftar rujukan tidak sesuai kajian.');return r;}
const evidenceQuery=()=>new URLSearchParams({...expected,work,...studyArg,record:'evidence'});
function evidenceDisplay(r){evidenceState=evidencePayload(r);const list=$('evidence-register-list');list.replaceChildren();
 for(const item of r.items){const card=el('article',null,'row-card'),remove=el('button','Lepaskan rujukan','secondary');remove.type='button';remove.onclick=()=>evidenceWrite({action:'remove',remove_key:item.key});
 const source=el('a','Periksa sumber','quiet');source.href='/pi/m12-workspace?'+new URLSearchParams({...expected,step:item.kind==='archive'?5:6,run:item.kind==='archive'?'search':'analysis',...(item.kind==='archive'?{archive:item.source_id,query:item.label}:{})});
 card.append(el('h3',item.kind==='fact'?item.label:'Arsip · '+item.label),el('p',item.kind==='fact'?'Rujukan baris statistik':'Kecocokan indeks arsip, bukan dokumen terverifikasi penuh','hint'),source,remove);list.append(card);}
 txt('evidence-register-status',r.items.length+' rujukan tersimpan. Status kesetaraan dan validasi tetap tertunda.');}
async function evidenceReload(){if(!evidencePanel||evidenceBusy)return;evidenceBusy=true;try{evidenceDisplay((await jsonFetch('/pi/planning/draft?'+evidenceQuery())).body);}catch(e){evidenceState=null;txt('evidence-register-status',e.message);}finally{evidenceBusy=false;}}
async function evidenceWrite(extra){if(!evidencePanel||evidenceBusy||!evidenceState){txt('evidence-register-status','Muat ulang daftar rujukan terlebih dahulu.');return;}evidenceBusy=true;txt('evidence-register-status','Memeriksa sumber dan menyimpan…');try{const r=await jsonFetch('/pi/planning/draft',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({...expected,work,...studyArg,record:'evidence',version:evidenceState.version,...extra})});evidenceDisplay(r.body);if(r.status===409)txt('evidence-register-status','Daftar berubah di tab lain. Periksa lalu coba lagi.');}catch(e){txt('evidence-register-status',e.message);}finally{evidenceBusy=false;}}
function pinFact(f,query=''){const hash=f.ref?.model_sha256||f.ref?.file_sha256,row=f.ref?.row_sha256||f.ref?.rows_sha256;if(!evidencePanel||!/^[a-f0-9]{64}$/.test(hash||'')||!/^[a-f0-9]{64}$/.test(row||''))return null;const b=el('button','Tautkan ke kajian','secondary');b.type='button';b.onclick=()=>evidenceWrite({action:'add',kind:'fact',source_id:f.id,source_sha256:hash,row_sha256:row,...(query?{query}:{})});return b;}
if(evidencePanel){$('evidence-reload').onclick=evidenceReload;evidenceReload();}
let analyticalState=null,analyticalBusy=false,analyticalSelection=null;
const analyticalPanel=$('analysis-register'),analyticalSave=$('save-analytical');
const analyticalTasks={data:'Data dan sumber',trend:'Tren dan perbandingan',forecast:'Perkiraan',sae:'Estimasi wilayah kecil',spatial:'Spasial',evaluation:'Target dan realisasi',recommendation:'Alternatif',causal:'Dampak',portfolio:'Portofolio'};
function updateAnalyticalButton(){if(analyticalSave)analyticalSave.disabled=!analyticalState||!analyticalSelection||analyticalBusy;}
function displayAnalytical(r){
 if(!r||r.work!==work||r.study!==study||r.record!=='analytical'||!sameContext(r.context,expected)||!Number.isSafeInteger(r.version)||r.version<0||r.semantic_join!=='HOLD'||r.production_admission!==false||!Array.isArray(r.items)||r.items.length>9||r.items.some(x=>!x||!Object.hasOwn(analyticalTasks,x.task)||!['AVAILABLE_SCOPED','HOLD_TASK_INPUT','REVIEW_ONLY_ABSTAIN'].includes(x.source_status)||x.status!=='REFERENCE_ONLY'||x.semantic_join!=='HOLD'||x.production_admission!==false||!Number.isInteger(x.row_count)||x.row_count<0||!/^[a-f0-9]{64}$/.test(x.receipt_sha256)))throw Error('Rujukan analisis tidak sesuai kajian.');
 analyticalState=r;const list=$('analytical-list');list.replaceChildren();
 for(const x of r.items){const card=el('article',null,'row-card');const remove=el('button','Lepaskan rujukan','secondary');remove.type='button';remove.onclick=()=>writeAnalytical({action:'remove',task:x.task});
 const href=el('a','Periksa ulang di PI','quiet');href.href='/pi/m12-workspace?'+new URLSearchParams({...expected,run:'task',task:x.task,step:'6'});
 const label=x.source_status==='HOLD_TASK_INPUT'?'Belum dapat disimpulkan':x.source_status==='REVIEW_ONLY_ABSTAIN'?'Perlu telaah, bukan rekomendasi':'Tersedia terbatas';
 card.append(el('h3',analyticalTasks[x.task]),el('p',label+' · '+x.row_count+' baris'),href,remove);list.append(card);}
 txt('analytical-status',r.items.length+' rujukan metode tersimpan. Bukan persetujuan hasil.');
}
async function loadAnalytical(){if(!analyticalPanel||analyticalBusy)return;analyticalBusy=true;updateAnalyticalButton();try{displayAnalytical((await jsonFetch('/pi/planning/draft?'+new URLSearchParams({...expected,work,...studyArg,record:'analytical'}))).body);}catch(e){analyticalState=null;txt('analytical-status',e.message);}finally{analyticalBusy=false;updateAnalyticalButton();}}
async function writeAnalytical(extra){if(!analyticalPanel||!analyticalState||analyticalBusy)return;analyticalBusy=true;updateAnalyticalButton();txt('analytical-status','Memeriksa ulang hasil…');try{const resp=await jsonFetch('/pi/planning/draft',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({...expected,work,...studyArg,record:'analytical',version:analyticalState.version,...extra})});displayAnalytical(resp.body);if(resp.status===409)txt('analytical-status','Daftar berubah di tab lain. Periksa lalu coba kembali.');}catch(e){txt('analytical-status','Penyimpanan tidak berhasil. Tampilkan ulang hasil apabila sumber telah berubah. '+e.message);}finally{analyticalBusy=false;updateAnalyticalButton();}}
if(analyticalPanel){$('analytical-reload').onclick=loadAnalytical;loadAnalytical();if(analyticalSave){window.addEventListener('pi:analytical-ready',e=>{analyticalSelection=e.detail;updateAnalyticalButton();});analyticalSave.onclick=()=>{if(analyticalSelection)writeAnalytical({action:'save',...analyticalSelection});};}}
function show(r){bound=r;const res=r.results;txt('bound-state',res.facts.length?'Bukti lokal tersedia':'Belum ada fakta terikat');txt('bound-status',res.facts.length+' fakta terikat pada sumber lokal; bukan validasi penerbit atau keputusan resmi.');const nar=$('bound-narrative'),facts=$('bound-facts'),holds=$('bound-holds');nar.replaceChildren();facts.replaceChildren();holds.replaceChildren();for(const n of res.narrative){const c=el('article',null,'narrative-card');c.append(el('h3',n.heading),el('p',n.text),el('p','Berdasarkan '+n.ids.length+' rujukan. Lihat dasar kesimpulan.','hint'));nar.append(c);}for(const f of res.facts){const d=el('article',null,'row-card');const detail=el('details',null,'source-details');detail.append(el('summary','Identitas sumber'),el('pre',JSON.stringify({id:f.id,...f.ref},null,2)));d.append(el('h3',f.indicator||'Indikator'),el('p',f.fact),detail);const pin=pinFact(f);if(pin)d.append(pin);facts.append(d);}for(const h of res.holds)holds.append(el('li',String(h)));holds.append(el('li','Keterkaitan substantif lintas dokumen dan data belum disahkan. Tidak ada rekomendasi keputusan otomatis.'));const select=$('bound-series');select.replaceChildren();res.charts.forEach((c,i)=>{const o=el('option',c.indicator+' · '+KIND[c.kind]);o.value=String(i);select.append(o);});$('bound-chart').hidden=!res.charts.length;if(res.charts.length){chart(res.charts[0]);select.onchange=()=>chart(res.charts[Number(select.value)]);}$('bound-content').hidden=false;reportReady();}
if($('load-bound')){$('load-bound').onclick=async()=>{const b=$('load-bound');b.disabled=true;bound=null;$('bound-content').hidden=true;reportReady();txt('bound-state','Memuat');txt('bound-status','Membaca fakta dan narasi lokal…');try{const u=new URLSearchParams({...expected,run:'analysis',step:'6',download:'1'});const r=await jsonFetch('/pi/m12-workspace?'+u);show(verifyReceipt(r.body,expected));}catch(e){bound=null;reportReady();txt('bound-state','Perlu diperiksa');txt('bound-status',e.message);}finally{b.disabled=false;}};}
if($('export-review'))$('export-review').onclick=()=>{if(!bound||dirty||form&&!draft)return;const data={schema:'PI_M15_DRAFT_REVIEW_V1',status:'DRAF_BUKAN_LAPORAN_DISAHKAN',work,...studyArg,context:expected,notes:draft?.notes??null,draft_version:draft?.version??null,source_receipt:bound,evidence_references:evidenceState?.items??null,evidence_reference_status:evidenceState?'REFERENCE_ONLY':'NOT_LOADED',analytical_references:analyticalState?.items??null,analytical_reference_status:analyticalState?'REFERENCE_ONLY':'NOT_LOADED',production_admission:false};const url=URL.createObjectURL(new Blob([JSON.stringify(data,null,2)],{type:'application/json'}));const a=el('a',null);a.href=url;a.download='PI-bahan-kajian-'+expected.region+'-'+expected.year+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);};
if($('print-review'))$('print-review').onclick=()=>{if(bound&&!dirty&&(!form||draft)){const print=$('print-notes');if(print){print.replaceChildren();const labels=['Judul kajian','Pertanyaan kajian','Bukti','Analisis','Evaluasi','Alternatif','Kesimpulan sementara'];if(draft)fields.forEach((k,i)=>{if(draft.notes[k]){const item=el('section',null);item.append(el('h3',labels[i]),el('p',draft.notes[k]));print.append(item);}});}window.print();}};
const localLink=section=>'?'+new URLSearchParams({region:expected.region,year:expected.year,work,...studyArg,mode:body.mode,area:'workspace',section});
async function workspace(run,extra={}){
 const params=new URLSearchParams({...expected,run,step:'6',download:'1',...extra});
 const {body:r,status}=await jsonFetch('/pi/m12-workspace?'+params);
 if(status!==200||r.schema!=='PI_M12_WORKSPACE_EVIDENCE_V2'||r.run!==run||!sameContext(r.context,expected)||r.production_admission!==false||r.semantic_join!=='HOLD'||r.scope!=='CURRENT_REQUEST_AUTHORIZED_LOCAL_READ_ONLY'||!r.results)throw Error('Konteks sumber berubah. Muat ulang halaman.');
 return r;
}
if($('highlights')) {
 (async()=>{
 try{
 const data=verifyReceipt(await workspace('analysis'),expected).results;
 txt('pulse',data.facts.length?'Berdasarkan '+data.facts.length+' fakta dari sumber lokal.':'Belum ada fakta terverifikasi untuk pilihan ini. Coba periode lain.');
 const list=data.charts,select=$('overview-select'),plot=$('overview-chart');
 const draw=i=>{
 const c=list[i];plot.replaceChildren();select.value=String(i);
 plot.append(el('p',KIND[c.kind]+' · '+c.unit,'hint'));
 const plan=chartPlan(c.rows);
 for(const row of c.rows){
 const d=el('div',null,'plot-row');d.append(el('span',row.label),el('strong',Number(row.value).toLocaleString('id-ID',{maximumFractionDigits:12})));
 if(plan.bar){const m=el('meter',null);m.min=0;m.max=plan.max;m.value=Number(row.value);m.setAttribute('aria-label',row.label);d.append(m);}
 plot.append(d);}
 plot.append(el('p',data.facts.find(f=>f.id===c.id).fact,'hint'));
 if(c.kind==='T')plot.append(el('small','Hanya titik awal dan akhir yang ditampilkan.'));
 };
 list.forEach((c,i)=>{
 const o=el('option',c.indicator+' · '+KIND[c.kind]);o.value=String(i);select.append(o);
 if(i>=3)return;
 const card=el('button',null,'highlight');card.type='button';
 const point=c.kind==='T'?c.rows.at(-1):c.rows.find(x=>/realisasi|wilayah/i.test(x.label))||c.rows[0];
 card.append(el('span',c.indicator),el('strong',Number(point.value).toLocaleString('id-ID',{maximumFractionDigits:12})+' '+c.unit),el('small',point.label+' · '+KIND[c.kind]+' ↘'));card.onclick=()=>draw(i);$('highlights').append(card);
 });
 if(list.length){$('chart-picker').hidden=false;draw(0);select.onchange=()=>draw(Number(select.value));}else plot.append(el('p','Belum ada seri yang dapat dibandingkan.'));
 for(const f of data.facts.slice(0,3))$('insights').append(el('p',f.fact));
 if(!data.facts.length)$('insights').append(el('p','Periksa ketersediaan sumber di Data dan bukti.'));
 }catch(e){txt('pulse','Ringkasan belum dapat dimuat. Periksa sesi atau buka Data dan bukti.');}
 })();
}
// Search the existing catalogue locally; no extra request or data inference.
if($('region-search')&&$('region-select')){
 const input=$('region-search'),select=$('region-select'),all=Array.from(select.options).map(o=>({value:o.value,label:o.textContent}));
 const norm=v=>v.normalize('NFKD').toLocaleLowerCase('id-ID').trim();
 input.addEventListener('input',()=>{const old=select.value,search=norm(input.value),matches=all.filter(o=>norm(o.label).includes(search));select.replaceChildren();for(const item of matches){const o=el('option',item.label);o.value=item.value;select.append(o);}if(matches.some(x=>x.value===old))select.value=old;else select.selectedIndex=-1;txt('region-status',matches.length?matches.length+' wilayah ditemukan; pilih nama wilayah.':'Tidak ditemukan. Coba nama lain.');});
}
if($('study-panel')&&work!=='shared'&&body.canDraft==='1'){
 const list=$('study-list'),create=$('study-create'),button=$('study-create-button'),title=$('study-title');
 let version=null,busy=false;
 const endpoint='/pi/planning/draft';
 const query=new URLSearchParams({region:expected.region,year:expected.year,work,record:'studies'});
 const stages=['workspace','evidence','analysis','evaluation','recommendation','report'];
 function studyUrl(r,section){return '/pi/planning?'+new URLSearchParams({work,region:r.region,year:r.year,study:r.id,mode:body.mode,area:'workspace',section});}
 function display(r){
  if(!r||r.work!==work||r.record!=='studies'||!Number.isSafeInteger(r.version)||!Array.isArray(r.studies)||r.studies.length>15||r.studies.some(x=>!x||!/^[a-f0-9]{32}$/.test(x.id)||!/^\d{4}$/.test(x.region)||!Number.isInteger(x.year)||typeof x.title!=='string'||typeof x.region_name!=='string'||!Number.isInteger(x.written)||x.written<0||x.written>6||!stages.includes(x.next)))throw Error('Daftar kajian tidak sesuai.');
  version=r.version;list.replaceChildren();
  for(const x of r.studies.slice().reverse()){
   const card=el('article',null,'study-item'),link=el('a','Lanjutkan kajian →','secondary'),progress=el('progress',null);
   link.href=studyUrl(x,x.next);progress.max=6;progress.value=x.written;
   const label=x.written+' dari 6 bagian berisi catatan';progress.setAttribute('aria-label',label);
   card.append(el('h3',x.title),el('p',x.region_name+' · '+x.year),progress,el('small',label),link);list.append(card);
  }
  txt('study-status',r.studies.length?'Pilih kajian untuk melanjutkan pekerjaan.':'Belum ada kajian. Buat kajian pertama Anda.');
  button.disabled=r.studies.length>=15;
  if(r.studies.length>=15)txt('study-status','Batas 15 kajian tercapai.');
  return r;
 }
 (async()=>{try{display((await jsonFetch(endpoint+'?'+query)).body);}catch(e){txt('study-status',e.message);}})();
 create.addEventListener('submit',async e=>{e.preventDefault();if(busy||version===null)return;busy=true;button.disabled=true;try{
  const r=await jsonFetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({region:expected.region,year:expected.year,work,record:'studies',version,title:title.value})});
  const out=display(r.body);if(r.status===409){txt('study-status','Daftar berubah di tab lain. Periksa lalu coba kembali.');return;}
  const entry=out.studies.find(x=>x.id===out.created);if(!entry)throw Error('Kajian belum dapat dibuka. Muat ulang daftar.');window.location.assign(studyUrl(entry,'workspace'));
 }catch(e){txt('study-status',e.message);button.disabled=false;}finally{busy=false;}});
}
if(work!=='shared'&&$('resume')&&body.canDraft==='1') (async()=>{
 try{const d=verifyDraft((await jsonFetch('/pi/planning/draft?'+q)).body,expected,work,study);
 if(!d.version)return;
 const names=['workspace','evidence','analysis','evaluation','recommendation','report'];
 const done=fields.slice(1).map(k=>!!d.notes[k].trim()),i=done.indexOf(false);
 txt('resume-title',d.notes.title||'Kajian tersimpan');txt('resume-info',done.filter(Boolean).length+' dari 6 bagian berisi catatan · '+new Date(d.updated_at).toLocaleDateString('id-ID'));
 $('resume-link').href=localLink(names[i<0?5:i]);$('resume').hidden=false;
 }catch{txt('resume-title','Catatan belum dapat dimuat.');$('resume-link').href=localLink('workspace');$('resume').hidden=false;}
const pobPanel=$('pob-panel');
if(pobPanel){
 const types={indicator:'Indikator',variable:'Variabel',program:'Program',activity:'Kegiatan',subactivity:'Subkegiatan',rka:'Baris RKA',output:'Output',outcome:'Outcome / sasaran',beneficiary:'Penerima manfaat'};
 const relations={supports:'Mendukung',component:'Komponen formula',targets:'Menargetkan indikator/variabel',funds:'Mendanai',delivers:'Menghasilkan output',contributes:'Berkontribusi pada hasil',benefits:'Memberi manfaat kepada'};
 const ops={'':'Nilai langsung dari sumber',direct:'Satu variabel',sum:'Penjumlahan',difference:'Selisih',ratio:'Rasio',percent:'Persentase',weighted:'Rata-rata berbobot'};
 const reason={LINK_EVIDENCE_MISSING:'Kaitkan sumber untuk hubungan ini',QUALIFY_MEASUREMENT:'Periksa kesetaraan dan sumber angka',DECLARED_TARGET_GAP:'Selisih target perlu ditelaah',FORMULA_HOLD:'Formula belum dapat dihitung',TRACE_BUDGET_CHAIN:'Lengkapi hubungan pembiayaan',SHARED_BUDGET_NO_ATTRIBUTION:'Anggaran bersama tidak dapat diatribusikan',DECLARED_OVERSPEND:'Realisasi tercatat melebihi pagu',OUTPUT_OUTCOME_GAP:'Output tercapai, hasil belum tercapai'};
 const status={MISSING_VALUE:'Belum diisi',DECLARED_VALUE:'Isian pengguna',DERIVED_FROM_DECLARED_INPUTS:'Hitung dari isian',FORMULA_ARITY_HOLD:'Jumlah komponen belum sesuai',INPUT_HOLD:'Komponen belum lengkap',UNIT_HOLD:'Satuan tidak setara',ZERO_DENOMINATOR_HOLD:'Penyebut nol',WEIGHT_HOLD:'Bobot belum berjumlah satu',RANGE_HOLD:'Di luar batas hitung'};
 const evidenceLabels={UNBOUND:'Belum ada rujukan',STALE_REFERENCE:'Rujukan sudah tidak tersedia',REFERENCE_ONLY:'Rujukan tercatat, belum verifikasi isi'};
 let state=null,model=null,busy=false,dirtyPob=false;
 const request=()=>({...expected,work,study,record:'pob'});
 const number=v=>v===null?'—':new Intl.NumberFormat('id-ID',{maximumFractionDigits:6}).format(v);
 const rupiah=v=>v===null?'—':'Rp '+number(v);
 const btn=(label,fn)=>{const b=el('button',label,'secondary');b.type='button';b.onclick=fn;return b;};
 function verifyPob(r){if(!r||r.record!=='pob'||r.work!==work||r.study!==study||!sameContext(r.context,expected)||!Number.isSafeInteger(r.version)||!Array.isArray(r.model?.nodes)||!Array.isArray(r.model?.links)||!Array.isArray(r.references)||r.assessment?.status!=='DRAFT_UNVERIFIED'||r.assessment?.semantic_join!=='HOLD'||r.assessment?.fiscal_amount!=='HOLD'||r.assessment?.causal_effect!=='HOLD'||r.assessment?.production_admission!==false)throw Error('Peta tidak sesuai identitas atau batas kajian.');return r;}
 function changed(){dirtyPob=true;$('pob-export').disabled=true;txt('pob-status','Perubahan belum disimpan. Ringkasan di bawah masih menggunakan versi tersimpan.');}
 function select(opts,value,fn){const t=el('select',null);for(const [k,v] of Object.entries(opts)){const o=el('option',v);o.value=k;t.append(o);}t.value=value??'';t.onchange=()=>{fn(t.value);changed();};return t;}
 function field(parent,label,input){const l=el('label',label);l.append(input);parent.append(l);}
 function input(value,fn,type='text',max=120){const n=el('input',null);n.type=type;n.value=value??'';if(type==='number')n.step='any';else n.maxLength=max;n.oninput=()=>{fn(type==='number'?(n.value===''?null:Number(n.value)):n.value);changed();};return n;}
 function refOptions(current){const opts={'':'Belum dipilih'};for(const r of state.references)opts[r.key]=r.label;if(current&&!Object.hasOwn(opts,current))opts[current]='Rujukan lama tidak tersedia';return opts;}
 function names(){return Object.fromEntries(model.nodes.map(n=>[n.id,n.name||types[n.type]]));}
 function renderEditor(){
  if(!$('pob-editor'))return;$('pob-editor').hidden=false;
  const ns=$('pob-nodes'),ls=$('pob-links');ns.replaceChildren();ls.replaceChildren();
  for(const n of model.nodes){
   const box=el('div',null,'pob-element'),grid=el('div',null,'draft-grid');
   box.append(el('h4',n.name||types[n.type]));box.append(grid);
   field(grid,'Nama unsur',input(n.name,v=>n.name=v));
   field(grid,'Jenis unsur',select(types,n.type,v=>{n.type=v;if(v!=='indicator'){n.classification='';n.operation='';}if(v!=='rka'){n.budget=null;n.spent=null;}renderEditor();}));
   if(n.type==='indicator'){field(grid,'Klasifikasi indikator',select({'':'Belum ditentukan',IKU:'IKU',IKD:'IKD',IKK:'IKK',other:'Lainnya'},n.classification,v=>n.classification=v));field(grid,'Cara menghitung',select(ops,n.operation,v=>n.operation=v));}
   if(['indicator','variable','output','outcome','beneficiary'].includes(n.type)){
    field(grid,'Satuan',input(n.unit,v=>n.unit=v,'text',32));field(grid,'Target',input(n.target,v=>n.target=v,'number'));field(grid,'Realisasi',input(n.actual,v=>n.actual=v,'number'));field(grid,'Arah keberhasilan',select({higher:'Lebih tinggi lebih baik',lower:'Lebih rendah lebih baik',neutral:'Tanpa arah'},n.direction,v=>n.direction=v));}
   if(['program','activity','subactivity','rka'].includes(n.type))field(grid,n.type==='rka'?'Kode baris RKA unik':'Kode nomenklatur (opsional)',input(n.code,v=>n.code=v,'text',70));
   if(n.type==='rka'){field(grid,'Pagu (rupiah)',input(n.budget,v=>n.budget=v,'number'));field(grid,'Realisasi (rupiah)',input(n.spent,v=>n.spent=v,'number'));}
   field(grid,'Rujukan kajian',select(refOptions(n.reference),n.reference,v=>n.reference=v));
   box.append(btn('Hapus unsur',()=>{if(!confirm('Hapus unsur beserta hubungannya?'))return;model.nodes=model.nodes.filter(x=>x.id!==n.id);model.links=model.links.filter(x=>x.from!==n.id&&x.to!==n.id);changed();renderEditor();}));ns.append(box);
  }
  for(const l of model.links){
   const box=el('div',null,'pob-element'),grid=el('div',null,'draft-grid');box.append(grid);
   field(grid,'Dari',select(names(),l.from,v=>l.from=v));field(grid,'Menuju',select(names(),l.to,v=>l.to=v));
   field(grid,'Hubungan',select(relations,l.kind,v=>{l.kind=v;l.order=v==='component'?1:0;l.weight=null;renderEditor();}));
   if(l.kind==='component'){field(grid,'Urutan komponen',input(l.order,v=>l.order=v,'number'));field(grid,'Bobot (opsional)',input(l.weight,v=>l.weight=v,'number'));}
   field(grid,'Rujukan hubungan',select(refOptions(l.reference),l.reference,v=>l.reference=v));
   box.append(btn('Hapus hubungan',()=>{model.links=model.links.filter(x=>x!==l);changed();renderEditor();}));ls.append(box);
  }
  $('pob-add-node').disabled=model.nodes.length>=24;$('pob-add-link').disabled=model.nodes.length<2||model.links.length>=48;
 }
 function renderResults(){
  const a=state.assessment,ns=Object.fromEntries(state.model.nodes.map(n=>[n.id,n]));const name=id=>ns[id]?.name||id;
  const tree=$('pob-tree');tree.replaceChildren();const parents=new Set(a.planned_relations.map(l=>l.from));
  for(const n of state.model.nodes){const links=a.planned_relations.filter(l=>l.to===n.id);if(!links.length&&!parents.has(n.id))tree.append(el('p',n.name+' — belum terhubung'));
   if(links.length){const box=el('div',null,'pob-result');box.append(el('h4',n.name+' · '+types[n.type]));const ul=el('ul',null);for(const l of links)ul.append(el('li',name(l.from)+' → '+relations[l.kind]+' · '+evidenceLabels[l.evidence_status]));box.append(ul);tree.append(box);}}
  if(!state.model.nodes.length)tree.append(el('p','Belum ada unsur. Tambahkan dari dokumen sumber pada tahap evaluasi.'));
  const meas=$('pob-measures');meas.replaceChildren();for(const [id,m] of Object.entries(a.measurements)){if(!['indicator','variable','output','outcome','beneficiary'].includes(ns[id].type))continue;const box=el('div',null,'pob-result');box.append(el('h4',name(id)),el('p','Target '+number(m.target)+' · Realisasi '+number(m.actual)+' '+m.unit+' · Selisih '+number(m.delta)),el('p',(m.met===null?'Belum dapat dinilai':m.met?'Target terpenuhi menurut isian':'Target belum terpenuhi menurut isian')+' · '+evidenceLabels[m.evidence_status]));const f=a.formulas.find(x=>x.id===id);if(f)box.append(el('p',ops[f.operation]+': '+status[f.target.status]+' / '+status[f.actual.status]));meas.append(box);}
  const budget=$('pob-budget');budget.replaceChildren();const sum=a.budget_summary;budget.append(el('p',sum.line_count+' baris RKA · Pagu tercatat '+rupiah(sum.declared_planned_idr)+' · Realisasi tercatat '+rupiah(sum.declared_recorded_idr)+' · '+sum.missing_planned+' pagu dan '+sum.missing_recorded+' realisasi belum diisi. Bukan total anggaran resmi.'));
  for(const b of a.budget_lines){const box=el('div',null,'pob-result');box.append(el('h4',name(b.id)+' · '+b.code),el('p','Pagu '+rupiah(b.planned_idr)+' · Realisasi '+rupiah(b.recorded_idr)+' · Serapan '+(b.absorption_percent===null?'—':number(b.absorption_percent)+'%')),el('p','Output: '+(b.outputs.map(name).join(', ')||'belum terhubung')),el('p','Outcome: '+(b.outcomes.map(name).join(', ')||'belum terhubung')),el('p','Penerima manfaat: '+(b.beneficiaries.map(name).join(', ')||'belum terhubung')),el('p',evidenceLabels[b.evidence_status]+' · Tidak dinilai sebagai dampak kausal.'));budget.append(box);}
  const rec=$('pob-recommendations');rec.replaceChildren();for(const r of a.recommendations){const box=el('div',null,'pob-result');box.append(el('h4',name(r.node)+' — '+reason[r.reason]),el('p',r.reason==='LINK_EVIDENCE_MISSING'?'Pilih rujukan dari dokumen atau analisis yang telah disimpan.':r.detail));rec.append(box);}if(!a.recommendations.length)rec.append(el('p','Belum ada temuan dari isian ini. Tidak berarti kajian telah tervalidasi.'));
 }
 function adopt(r){state=verifyPob(r);model=JSON.parse(JSON.stringify(state.model));dirtyPob=false;renderEditor();renderResults();$('pob-export').disabled=false;txt('pob-status','Kajian tersimpan · '+model.nodes.length+' unsur, '+model.links.length+' hubungan.');}
 async function load(){if(busy||dirtyPob&&!confirm('Buang perubahan yang belum disimpan?'))return;busy=true;try{adopt((await jsonFetch('/pi/planning/draft?'+new URLSearchParams(request()))).body);}catch(e){txt('pob-status',e.message);}finally{busy=false;}}
 $('pob-reload').onclick=load;
 $('pob-export').onclick=()=>{if(!state||dirtyPob||busy)return;const url=URL.createObjectURL(new Blob([JSON.stringify(state,null,2)],{type:'application/json'}));const a=el('a',null);a.href=url;a.download='PI-kinerja-anggaran-'+work+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);};
 if($('pob-editor')){
  $('pob-add-node').onclick=()=>{if(busy||!model||model.nodes.length>=24)return;let id;do{id='n'+Math.random().toString(36).slice(2,12);}while(model.nodes.some(n=>n.id===id));model.nodes.push({id,name:'',type:'indicator',classification:'',unit:'',target:null,actual:null,direction:'higher',budget:null,spent:null,code:'',reference:'',operation:''});changed();renderEditor();};
  $('pob-add-link').onclick=()=>{if(busy||!model||model.nodes.length<2||model.links.length>=48)return;model.links.push({from:model.nodes[0].id,to:model.nodes[1].id,kind:'supports',order:0,weight:null,reference:''});changed();renderEditor();};
  $('pob-save').onclick=async()=>{if(!state||busy)return;busy=true;const controls=[...$('pob-editor').querySelectorAll('button,input,select')];controls.forEach(n=>n.disabled=true);try{const r=await jsonFetch('/pi/planning/draft',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({...request(),version:state.version,model})});verifyPob(r.body);if(r.status===409){txt('pob-status','Kajian berubah di tab lain. Salin catatan, lalu muat ulang; perubahan tidak ditimpa.');return;}adopt(r.body);}catch(e){txt('pob-status',e.message+' Periksa isian, urutan, relasi melingkar dan kode RKA unik.');}finally{busy=false;controls.forEach(n=>n.disabled=false);$('pob-add-node').disabled=model.nodes.length>=24;$('pob-add-link').disabled=model.nodes.length<2||model.links.length>=48;}};
  window.addEventListener('beforeunload',e=>{if(dirtyPob){e.preventDefault();e.returnValue='';}});
 }
 load();
}

const decisionPanel=$('decision-panel');
if(decisionPanel){
 const labels={benefit:'Manfaat yang diharapkan',cost:'Perkiraan kebutuhan sumber daya / biaya',feasibility:'Kelayakan pelaksanaan',risk:'Risiko dan ketidakpastian',mitigation:'Mitigasi risiko',authority:'Kewenangan dan pihak yang perlu dilibatkan'};
 const issues={DUPLICATE_OPTION_NAME:'Nama alternatif harus berbeda',OPTION_INCOMPLETE:'Ada alternatif belum lengkap',BASELINE_AND_INTERVENTION_REQUIRED:'Sediakan kondisi tanpa perubahan dan minimal satu intervensi',MISSING_question:'Isi pertanyaan keputusan',MISSING_preferred:'Pilih alternatif yang diajukan',MISSING_rationale:'Jelaskan alasan pilihan',MISSING_followup:'Isi tindak lanjut',MISSING_responsible:'Isi pihak yang diusulkan bertanggung jawab',MISSING_due:'Isi target waktu',NO_REFERENCE:'Rujukan belum dipilih',STALE_REFERENCE:'Rujukan tidak tersedia atau berubah',NO_PERFORMANCE_NODE:'Sasaran belum dipilih',STALE_OR_INELIGIBLE_NODE:'Sasaran tidak tersedia atau tidak sesuai'};
 const states={DRAFT:'Draf pribadi',PACKET_PREPARED:'Bahan siap ditelaah (belum disahkan)',STALE_REVIEW_PACKET:'Sumber berubah; perlu disiapkan ulang'};
 let ds=null,dm=null,dbusy=false,ddirty=false;
 const params=()=>({...expected,work,study,record:'decision'});
 function validateDecision(r){if(!r||r.record!=='decision'||r.work!==work||r.study!==study||!sameContext(r.context,expected)||!Number.isSafeInteger(r.version)||!Array.isArray(r.model?.options)||!Array.isArray(r.references)||!Array.isArray(r.nodes)||!Array.isArray(r.events)||!Object.hasOwn(states,r.assessment?.state)||r.assessment?.independent_review!=='NOT_PERFORMED'||r.assessment?.decision_authorized!==false||r.assessment?.production_admission!==false||r.assessment?.semantic_join!=='HOLD'||r.assessment?.fiscal_amount!=='HOLD'||r.assessment?.causal_effect!=='HOLD'||!Array.isArray(r.assessment?.issues)||!Array.isArray(r.assessment?.options)||! /^[a-f0-9]{64}$/.test(r.assessment?.source_digest||''))throw Error('Bahan telaah tidak sesuai kajian.');return r;}
 const dirtyDecision=()=>{ddirty=true;$('decision-export').disabled=true;if($('decision-prepare')){$('decision-prepare').disabled=true;$('decision-reopen').disabled=true;}txt('decision-status','Perubahan belum disimpan. Perbandingan masih dari versi tersimpan.');};
 function addField(box,title,value,fn,max=200,type='textarea'){const l=el('label',title);let n=el(type==='textarea'?'textarea':'input',null);if(type==='textarea')n.rows=2;else n.type=type;n.maxLength=max;n.value=value??'';n.oninput=()=>{fn(n.value);dirtyDecision();};l.append(n);box.append(l);return n;}
 function select(box,title,opts,val,fn){const l=el('label',title),s=el('select',null);for(const [k,v] of Object.entries(opts)){const o=el('option',v);o.value=k;s.append(o);}s.value=val;s.onchange=()=>{fn(s.value);dirtyDecision();};l.append(s);box.append(l);}
 function picks(box,title,choices,selected){const wrap=el('fieldset',null,'decision-picks');wrap.append(el('legend',title+' (maksimal 3)'));const lookup=new Map(choices.map(x=>[x.key,x.label]));for(const k of selected)if(!lookup.has(k))lookup.set(k,'Rujukan/unsur lama tidak tersedia');for(const [key,name] of lookup){const l=el('label',null),ch=el('input',null);ch.type='checkbox';ch.checked=selected.includes(key);ch.onchange=()=>{if(ch.checked){if(selected.length>=3){ch.checked=false;return;}selected.push(key);}else selected.splice(selected.indexOf(key),1);dirtyDecision();};l.append(ch,document.createTextNode(name));wrap.append(l);}if(!lookup.size)wrap.append(el('p','Belum ada pilihan. Lengkapi tahap sebelumnya.'));box.append(wrap);}
 function renderEditor(){if(!$('decision-editor'))return;$('decision-editor').hidden=false;
  const question=$('decision-question'),options=$('decision-options'),follow=$('decision-followup');question.replaceChildren();options.replaceChildren();follow.replaceChildren();
  addField(question,'Pertanyaan yang perlu diputuskan',dm.question,v=>dm.question=v,300);
  for(const o of dm.options){const box=el('div',null,'pob-element'),grid=el('div',null,'draft-grid');box.append(el('h4',o.name||'Alternatif baru'),grid);addField(grid,'Nama alternatif',o.name,v=>o.name=v,100,'text');select(grid,'Jenis pilihan',{baseline:'Tanpa perubahan',intervention:'Intervensi'},o.kind,v=>o.kind=v);
   for(const [k,l] of Object.entries(labels))addField(grid,l,o[k],v=>o[k]=v);
   picks(box,'Sasaran kinerja',ds.nodes.map(n=>({key:n.id,label:n.name})),o.nodes);picks(box,'Rujukan kajian',ds.references,o.refs);
   const del=el('button','Hapus alternatif','secondary');del.type='button';del.onclick=()=>{if(dbusy)return;dm.options=dm.options.filter(x=>x!==o);if(dm.preferred===o.id)dm.preferred='';dirtyDecision();renderEditor();};box.append(del);options.append(box);}
  const opts={'':'Belum dipilih'};for(const o of dm.options)opts[o.id]=o.name||'Alternatif baru';
  select(follow,'Pilihan yang diusulkan',opts,dm.preferred,v=>dm.preferred=v);addField(follow,'Alasan memilih dibanding alternatif lain',dm.rationale,v=>dm.rationale=v,400);addField(follow,'Tindakan verifikasi atau pelaksanaan berikutnya',dm.followup,v=>dm.followup=v,300);addField(follow,'Pihak yang diusulkan bertanggung jawab',dm.responsible,v=>dm.responsible=v,120,'text');addField(follow,'Target waktu',dm.due,v=>dm.due=v,10,'date');
  $('decision-add').disabled=dm.options.length>=4;
 }
 function renderResults(){const a=ds.assessment,comparison=$('decision-comparison'),summary=$('decision-summary'),list=$('decision-issues'),history=$('decision-events');comparison.replaceChildren();summary.replaceChildren();list.replaceChildren();history.replaceChildren();
  for(const o of ds.model.options){const box=el('div',null,'pob-result');box.append(el('h4',o.name+(o.id===ds.model.preferred?' · Pilihan diusulkan':'')),el('p',o.kind==='baseline'?'Kondisi tanpa perubahan':'Intervensi'));for(const [k,l] of Object.entries(labels))box.append(el('p',l+': '+(o[k]||'Belum diisi')));const row=a.options.find(x=>x.id===o.id);if(row){box.append(el('p','Sasaran: '+(row.targets.map(t=>t.name).join(', ')||'Belum dipilih')));for(const r of row.references){const ref=ds.references.find(x=>x.key===r.key);box.append(el('p','Rujukan: '+(ref?.label||'Tidak tersedia')+' · '+(r.status==='REFERENCE_ONLY'?'Belum diverifikasi substansi':'Perlu diperbarui')));}for(const i of row.issues)box.append(el('p',issues[i]||('Lengkapi '+(labels[i.replace('MISSING_','')]||'isian'))));}comparison.append(box);}
  if(!ds.model.options.length)comparison.append(el('p','Belum ada alternatif tersimpan.'));
  for(const [k,label] of [['question','Pertanyaan'],['rationale','Alasan pilihan'],['followup','Tindak lanjut'],['responsible','Pihak yang diusulkan'],['due','Target waktu']])summary.append(el('p',label+': '+(ds.model[k]||'Belum diisi')));
  list.append(el('p',states[a.state]));for(const i of a.issues)list.append(el('p',issues[i]||'Lengkapi isian kajian'));if(a.structurally_ready)list.append(el('p','Isian minimum lengkap. Substansi, kewenangan dan bukti tetap memerlukan telaah independen.'));
  for(const e of ds.events)history.append(el('li',({save:'Draf disimpan',prepare:'Bahan disiapkan',reopen:'Draf dibuka kembali'}[e.action]||'Perubahan')+' · '+new Date(e.at).toLocaleString('id-ID')));
 }
 function adoptDecision(r){ds=validateDecision(r);dm=JSON.parse(JSON.stringify(ds.model));ddirty=false;renderEditor();renderResults();$('decision-export').disabled=false;txt('decision-status',states[ds.assessment.state]);if($('decision-prepare')){$('decision-prepare').disabled=!ds.assessment.structurally_ready||ds.assessment.state==='PACKET_PREPARED';$('decision-reopen').disabled=ds.assessment.state==='DRAFT';}}
 async function loadDecision(){if(dbusy||ddirty&&!confirm('Buang perubahan yang belum disimpan?'))return;dbusy=true;try{adoptDecision((await jsonFetch('/pi/planning/draft?'+new URLSearchParams(params()))).body);}catch(e){txt('decision-status',e.message);}finally{dbusy=false;}}
 async function writeDecision(action){if(!ds||dbusy||(action!=='save'&&ddirty))return;dbusy=true;const controls=[...$('decision-editor').querySelectorAll('input,select,textarea,button')];controls.forEach(c=>c.disabled=true);try{const r=await jsonFetch('/pi/planning/draft',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({...params(),version:ds.version,action,...(action==='save'?{model:dm}:(action==='prepare'?{source_digest:ds.assessment.source_digest}:{}))})});validateDecision(r.body);if(r.status===409){txt('decision-status','Kajian atau rujukan berubah. Muat ulang untuk memeriksa versi terbaru; tidak ditimpa.');return;}adoptDecision(r.body);}catch(e){txt('decision-status',e.message+' Periksa batas isian dan kelengkapan bahan.');}finally{dbusy=false;controls.forEach(c=>c.disabled=false);$('decision-add').disabled=dm.options.length>=4;$('decision-prepare').disabled=ddirty||!ds.assessment.structurally_ready||ds.assessment.state==='PACKET_PREPARED';$('decision-reopen').disabled=ddirty||ds.assessment.state==='DRAFT';}}
 $('decision-reload').onclick=loadDecision;
 $('decision-export').onclick=async()=>{if(!ds||ddirty||dbusy)return;dbusy=true;try{const fresh=validateDecision((await jsonFetch('/pi/planning/draft?'+new URLSearchParams(params()))).body);adoptDecision(fresh);const url=URL.createObjectURL(new Blob([JSON.stringify(fresh,null,2)],{type:'application/json'}));const a=el('a',null);a.href=url;a.download='PI-bahan-telaah-'+work+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);}catch(e){txt('decision-status',e.message);}finally{dbusy=false;}};
 if($('decision-editor')){
  $('decision-add').onclick=()=>{if(dbusy||!dm||dm.options.length>=4)return;let id;do{id='d'+Math.random().toString(36).slice(2,12);}while(dm.options.some(o=>o.id===id));dm.options.push({id,name:'',kind:dm.options.some(x=>x.kind==='baseline')?'intervention':'baseline',benefit:'',cost:'',feasibility:'',risk:'',mitigation:'',authority:'',refs:[],nodes:[]});dirtyDecision();renderEditor();};
  $('decision-save').onclick=()=>writeDecision('save');$('decision-prepare').onclick=()=>writeDecision('prepare');$('decision-reopen').onclick=()=>writeDecision('reopen');window.addEventListener('beforeunload',e=>{if(ddirty){e.preventDefault();e.returnValue='';}});
 }
 loadDecision();
}

})();
if($('source-search')){
 const search=$('source-search'),box=$('matches');
 document.querySelectorAll('[data-topic]').forEach(b=>b.addEventListener('click',()=>{search.elements.query.value=b.dataset.topic;search.requestSubmit();}));
 search.onsubmit=async e=>{
 e.preventDefault();const keyword=search.elements.query.value.trim();if(!keyword)return;
 search.querySelector('button').disabled=true;box.replaceChildren(el('p','Menelusuri sumber…'));
 try{const r=await workspace('search',{query:keyword,step:5});
 if(r.query!==keyword)throw Error('Kata kunci berubah.');
 const data=r.results;box.replaceChildren();
 for(const f of data.facts){const card=el('article',null,'row-card');card.append(el('h3',f.indicator||'Indikator'),el('p',f.fact));const pin=pinFact(f,keyword);if(pin)card.append(pin);box.append(card);}
 const found=new Map();
 for(const item of [...data.archives,...data.content_search]){
 if(!/^[0-9a-f]{64}$/i.test(item.archive_id))continue;
 found.set(item.archive_id,item);}
 for(const [id,item] of found){
 const d=el('details',null,'row-card');d.append(el('summary',item.label||'Dokumen'));
 d.ontoggle=async()=>{if(!d.open||d.dataset.loaded)return;d.dataset.loaded='1';
 const msg=el('p','Membaca dokumen…');d.append(msg);
 try{const source=await workspace('search',{query:keyword,archive:id,step:5});
 if(source.context.archive!==id.toUpperCase()||source.query!==keyword||!source.results.archive)throw Error();
 const result=source.results.archive;msg.textContent=result.match_count+' kecocokan pada bagian yang terindeks.';
 if(evidencePanel&&result.match_count>0&&/^[a-f0-9]{64}$/i.test(result.source_sha256||'')){const pin=el('button','Tautkan arsip ke kajian','secondary');pin.type='button';pin.onclick=()=>evidenceWrite({action:'add',kind:'archive',source_id:id,source_sha256:result.source_sha256.toLowerCase(),query:keyword});d.append(pin);}
 for(const row of result.records||[]){const t=row.text||row.raw_text||row.content||row.normalized_text;if(typeof t==='string')d.append(el('p',t.slice(0,650)));}
 }catch{msg.textContent='Isi belum tersedia. Tutup dan buka lagi untuk mencoba.';delete d.dataset.loaded;}};
 box.append(d);}
 if(!found.size&&!data.facts.length)box.append(el('p','Tidak ditemukan kecocokan dalam cakupan yang diperiksa.'));
 box.append(el('p','Pencarian isi otomatis mencakup hingga tiga arsip kandidat. Pilih dokumen untuk memeriksa bagian yang terindeks.','hint'));
 }catch{box.replaceChildren(el('p','Pencarian gagal. Periksa sesi atau gunakan kata kunci yang lebih singkat.'));}
 finally{search.querySelector('button').disabled=false;}
 };
}
if($('preview-ai')){
 let preview=null;
 const agree=$('agree'),ask=$('ask-ai'),provider=$('provider'),previewBtn=$('preview-ai');
 const reset=()=>{ask.disabled=true;agree.checked=false;};
 agree.onchange=()=>ask.disabled=!agree.checked||!preview;provider.onchange=reset;
 previewBtn.onclick=async()=>{
 reset();preview=null;previewBtn.disabled=true;$('ai-preview').hidden=true;txt('ai-answer','');txt('ai-status','Memeriksa indikator…');
 try{
 const {body:r}=await jsonFetch('/pi/m11-analysis?'+new URLSearchParams({...expected,pi_preview:'1'}));
 const arr=Object.values(r.context||{});
 if(!sameContext(r.scope,expected)||!/^[a-f0-9]{64}$/.test(r.digest)||new Set(arr.map(c=>c.indicator)).size<2||new Set(arr.map(c=>c.kind)).size<2)throw Error();
 const out=$('ai-material');out.replaceChildren();
 for(const c of arr)out.append(el('p',c.indicator+' · '+KIND[c.kind]+' · '+Object.entries(c.values).map(([name,v])=>name+' '+v+' '+c.unit).join(' · ')));
 const more=el('details',null);more.append(el('summary','Lihat seluruh data yang dikirim'),el('pre',JSON.stringify(r.context,null,2)));out.append(more);
 preview=r;txt('ai-status','Periksa data dan pilih penyedia sebelum menyetujui.');$('ai-preview').hidden=false;
 }catch{txt('ai-status','Periksa hak akses dan ketersediaan dua indikator berbeda dengan dua jenis bukti. Ringkasan lokal tetap tersedia.');}
 finally{previewBtn.disabled=false;}
 };
 ask.onclick=async()=>{
 if(!preview||!agree.checked||ask.disabled)return;
 const hash=preview.digest;reset();previewBtn.disabled=agree.disabled=provider.disabled=true;
 txt('ai-status','Menunggu jawaban penyedia…');txt('ai-answer','');
 try{
 const {body:r,status}=await jsonFetch('/pi/m11-analysis',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({...expected,approved_public_evidence:true,pi_assisted:true,preview_hash:hash,provider:provider.value,download_receipt:true})});
 if(status!==200||r.status!=='LIVE_SYNTHESIS_QUESTION_PASS'||!sameContext(r.scope,expected)||r.facts_sha256!==hash||r.provider!==provider.value||typeof r.plan?.[0]?.text!=='string')throw Error();
 txt('ai-answer',r.plan[0].text);txt('ai-status','Pertanyaan dari AI untuk ditelaah. Keputusan tetap pada Anda.');
 }catch{txt('ai-status','Jawaban belum dapat divalidasi. Periksa ulang data dan koneksi penyedia bersama pengelola.');}
 finally{preview=null;$('ai-preview').hidden=true;previewBtn.disabled=agree.disabled=provider.disabled=false;}
 };
}
})();

// Shell-only enhancement. No API, storage or permissions changes; no JS means menu remains visible.
(function(){
 if(typeof document==='undefined'||typeof window==='undefined'||!window.matchMedia)return;
 const button=document.getElementById('pi-nav-toggle'), menu=document.getElementById('pi-global-nav');
 if(!button||!menu)return;
 const mobile=window.matchMedia('(max-width: 700px)');
 const sync=function(){button.hidden=!mobile.matches;menu.hidden=mobile.matches;button.setAttribute('aria-expanded',String(!menu.hidden));};
 button.addEventListener('click',function(){menu.hidden=!menu.hidden;button.setAttribute('aria-expanded',String(!menu.hidden));});
 if(mobile.addEventListener)mobile.addEventListener('change',sync);else if(mobile.addListener)mobile.addListener(sync);
 sync();
})();
