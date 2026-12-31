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
function verifyDraft(r,e){if(!r||!sameContext(r.context,e)||!r.draft||!Number.isSafeInteger(r.draft.version)||r.draft.version<0||!r.draft.notes||fields.some(k=>typeof r.draft.notes[k]!=='string'))throw Error('Draf tidak sesuai konteks.');return r.draft;}
if(typeof module==='object'&&module.exports){module.exports={verifyReceipt,verifyDraft,sameContext,chartPlan};return;}
const $=id=>document.getElementById(id);const body=document.body.dataset;const expected={region:body.region,year:body.year,scope:body.scope};const q=new URLSearchParams({region:expected.region,year:expected.year});let draft=null,bound=null,dirty=false,loadingDraft=false;
const form=$('draft-form'),inputs=form?[...form.querySelectorAll('[data-draft-field]')]:[];
const txt=(id,v)=>{if($(id))$(id).textContent=v;};
function el(tag,v,cls){const n=document.createElement(tag);if(v!==null)n.textContent=v;if(cls)n.className=cls;return n;}
function reportReady(){for(const id of ['export-review','print-review'])if($(id))$(id).disabled=!bound||dirty||!!form&&!draft;}
function applyDraft(v){draft=v;dirty=false;for(const n of inputs){n.value=v.notes[n.dataset.draftField];n.disabled=false;}$('save-draft').disabled=false;txt('draft-state',v.version?'Draf tersimpan':'Belum ada draf');txt('draft-status',v.updated_at?'Terakhir disimpan: '+new Date(v.updated_at).toLocaleString('id-ID'):'Belum ada catatan. Isi dan simpan sesuai kebutuhan.');reportReady();}
async function jsonFetch(url,opts={}){const r=await fetch(url,{credentials:'same-origin',cache:'no-store',redirect:'error',...opts,headers:{Accept:'application/json',...(opts.headers||{})}});if(!r.ok&&r.status!==409)throw Error(r.status===401||r.status===403?'Akses tidak tersedia. Masuk kembali atau periksa peran.':'Layanan belum tersedia (HTTP '+r.status+').');if(!r.headers.get('content-type')?.includes('application/json'))throw Error('Respons bukan data JSON.');return {status:r.status,body:await r.json()};}
async function loadDraft(){if(loadingDraft)return;if(dirty&&!confirm('Muat ulang akan membuang perubahan yang belum disimpan. Lanjutkan?'))return;loadingDraft=true;$('save-draft').disabled=true;$('reload-draft').disabled=true;inputs.forEach(n=>n.disabled=true);try{const r=await jsonFetch('/pi/planning/draft?'+q);applyDraft(verifyDraft(r.body,expected));}catch(e){txt('draft-status',e.message);txt('draft-state','Perlu diperiksa');if(draft){inputs.forEach(n=>n.disabled=false);$('save-draft').disabled=false;}}finally{loadingDraft=false;$('reload-draft').disabled=false;}}
if(form){inputs.forEach(n=>n.addEventListener('input',()=>{dirty=true;txt('draft-state','Belum disimpan');reportReady();}));$('reload-draft').onclick=loadDraft;form.addEventListener('submit',async e=>{e.preventDefault();if(!draft||loadingDraft)return;const notes={...draft.notes};inputs.forEach(n=>notes[n.dataset.draftField]=n.value);loadingDraft=true;$('save-draft').disabled=true;$('reload-draft').disabled=true;inputs.forEach(n=>n.disabled=true);try{const r=await jsonFetch('/pi/planning/draft',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({region:expected.region,year:expected.year,version:draft.version,notes})});const v=verifyDraft(r.body,expected);if(r.status===409){txt('draft-status','Draf diubah di tab lain. Salin perubahan Anda, lalu muat ulang; tidak ditimpa.');txt('draft-state','Konflik versi');return;}applyDraft(v);}catch(err){txt('draft-status',err.message);txt('draft-state','Belum disimpan');}finally{loadingDraft=false;inputs.forEach(n=>n.disabled=false);$('save-draft').disabled=false;$('reload-draft').disabled=false;}});window.addEventListener('beforeunload',e=>{if(dirty){e.preventDefault();e.returnValue='';}});loadDraft();}
function chart(c){const bars=$('bound-bars'),tb=$('bound-table');bars.replaceChildren();tb.replaceChildren();const plan=chartPlan(c.rows);txt('bound-unit',c.indicator+' · '+c.unit+' · '+(c.kind==='T'?'Titik awal/akhir, bukan deret tahunan':c.kind==='E'?'Target dan capaian':'Perbandingan deskriptif')+(!plan.bar?' · Nilai disajikan dalam tabel karena seri mengandung nilai negatif atau seluruhnya nol.':''));for(const r of c.rows){const row=el('tr',null);row.append(el('td',r.label),el('td',String(r.value)));tb.append(row);if(plan.bar){const bar=el('div',null,'bound-bar'),meter=el('meter',null);meter.min=0;meter.max=plan.max;meter.value=Number(r.value);meter.setAttribute('aria-label',r.label+' '+c.unit);bar.append(el('span',r.label),meter,el('strong',String(r.value)));bars.append(bar);}}}
function show(r){bound=r;const res=r.results;txt('bound-state',res.facts.length?'Bukti lokal tersedia':'Belum ada fakta terikat');txt('bound-status',res.facts.length+' fakta terikat pada sumber lokal; bukan validasi penerbit atau keputusan resmi.');const nar=$('bound-narrative'),facts=$('bound-facts'),holds=$('bound-holds');nar.replaceChildren();facts.replaceChildren();holds.replaceChildren();for(const n of res.narrative){const c=el('article',null,'narrative-card');c.append(el('h3',n.heading),el('p',n.text),el('p','Berdasarkan '+n.ids.length+' rujukan. Lihat dasar kesimpulan.','hint'));nar.append(c);}for(const f of res.facts){const d=el('article',null,'row-card');const detail=el('details',null,'source-details');detail.append(el('summary','Identitas sumber'),el('pre',JSON.stringify({id:f.id,...f.ref},null,2)));d.append(el('h3',f.indicator||'Indikator'),el('p',f.fact),detail);facts.append(d);}for(const h of res.holds)holds.append(el('li',String(h)));holds.append(el('li','Keterkaitan substantif lintas dokumen dan data belum disahkan. Tidak ada rekomendasi keputusan otomatis.'));const select=$('bound-series');select.replaceChildren();res.charts.forEach((c,i)=>{const o=el('option',c.indicator+' · '+KIND[c.kind]);o.value=String(i);select.append(o);});$('bound-chart').hidden=!res.charts.length;if(res.charts.length){chart(res.charts[0]);select.onchange=()=>chart(res.charts[Number(select.value)]);}$('bound-content').hidden=false;reportReady();}
if($('load-bound')){$('load-bound').onclick=async()=>{const b=$('load-bound');b.disabled=true;bound=null;$('bound-content').hidden=true;reportReady();txt('bound-state','Memuat');txt('bound-status','Membaca fakta dan narasi lokal…');try{const u=new URLSearchParams({...expected,run:'analysis',step:'6',download:'1'});const r=await jsonFetch('/pi/m12-workspace?'+u);show(verifyReceipt(r.body,expected));}catch(e){bound=null;reportReady();txt('bound-state','Perlu diperiksa');txt('bound-status',e.message);}finally{b.disabled=false;}};}
if($('export-review'))$('export-review').onclick=()=>{if(!bound||dirty||form&&!draft)return;const data={schema:'PI_M15_DRAFT_REVIEW_V1',status:'DRAF_BUKAN_LAPORAN_DISAHKAN',context:expected,notes:draft?.notes??null,draft_version:draft?.version??null,source_receipt:bound,production_admission:false};const url=URL.createObjectURL(new Blob([JSON.stringify(data,null,2)],{type:'application/json'}));const a=el('a',null);a.href=url;a.download='PI-bahan-kajian-'+expected.region+'-'+expected.year+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);};
if($('print-review'))$('print-review').onclick=()=>{if(bound&&!dirty&&(!form||draft)){const print=$('print-notes');if(print){print.replaceChildren();const labels=['Judul kajian','Pertanyaan kajian','Bukti','Analisis','Evaluasi','Alternatif','Kesimpulan sementara'];if(draft)fields.forEach((k,i)=>{if(draft.notes[k]){const item=el('section',null);item.append(el('h3',labels[i]),el('p',draft.notes[k]));print.append(item);}});}window.print();}};
const localLink=section=>'?'+new URLSearchParams({region:expected.region,year:expected.year,mode:body.mode,area:'workspace',section});
async function workspace(run,extra={}){
 const params=new URLSearchParams({...expected,run,step:'6',download:'1',...extra});
 const {body:r,status}=await jsonFetch('/pi/m12-workspace?'+params);
 if(status!==200||r.schema!=='PI_M12_WORKSPACE_EVIDENCE_V2'||r.run!==run||!sameContext(r.context,expected)||r.production_admission!==false||r.semantic_join!=='HOLD'||r.scope!=='CURRENT_REQUEST_AUTHORIZED_LOCAL_READ_ONLY'||!r.results)throw Error('Konteks sumber berubah. Muat ulang halaman.');
 return r;
}
if($('resume')) {
 if($('highlights')) (async()=>{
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
 else txt('pulse','Pilih pekerjaan yang tersedia untuk peran Anda.');
}
if($('resume')&&body.canDraft==='1') (async()=>{
 try{const d=verifyDraft((await jsonFetch('/pi/planning/draft?'+q)).body,expected);
 if(!d.version)return;
 const names=['workspace','evidence','analysis','evaluation','recommendation','report'];
 const done=fields.slice(1).map(k=>!!d.notes[k].trim()),i=done.indexOf(false);
 txt('resume-title',d.notes.title||'Kajian tersimpan');txt('resume-info',done.filter(Boolean).length+' dari 6 bagian berisi catatan · '+new Date(d.updated_at).toLocaleDateString('id-ID'));
 $('resume-link').href=localLink(names[i<0?5:i]);$('resume').hidden=false;
 }catch{txt('resume-title','Catatan belum dapat dimuat.');$('resume-link').href=localLink('workspace');$('resume').hidden=false;}
})();
if($('source-search')){
 const search=$('source-search'),box=$('matches');
 search.onsubmit=async e=>{
 e.preventDefault();const keyword=search.elements.query.value.trim();if(!keyword)return;
 search.querySelector('button').disabled=true;box.replaceChildren(el('p','Menelusuri sumber…'));
 try{const r=await workspace('search',{query:keyword,step:5});
 if(r.query!==keyword)throw Error('Kata kunci berubah.');
 const data=r.results;box.replaceChildren();
 for(const f of data.facts)box.append(el('h3',f.indicator||'Indikator'),el('p',f.fact));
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
