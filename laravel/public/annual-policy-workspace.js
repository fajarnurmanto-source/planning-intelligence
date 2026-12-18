'use strict';
const $=id=>document.getElementById(id), el=(tag,text,parent)=>{const n=document.createElement(tag);n.textContent=text;parent.append(n);return n;};
const guard=r=>{if(r.numeric_admission!==0||r.production_admission!=='DENIED'||r.legal_applicability!=='NOT_ASSESSED')throw Error('Kontrak keamanan hasil tidak sesuai');};
async function session(){const r=await fetch('/api/auth/session',{credentials:'same-origin',headers:{Accept:'application/json'}});if(!r.ok)throw Error('Sesi tidak tersedia');const s=await r.json();if(s.status!=='AUTHENTICATED'||!s.csrf)throw Error('Silakan login melalui Beranda');return s;}
let storedHash=null;
const discoveryCache=new Map();let discoveryHoldUntil=0;
async function request(mode,p,s){const key=JSON.stringify(p);if(mode==='discover'){const cached=discoveryCache.get(key);if(cached&&Date.now()-cached.at<300000)return {...cached.value,client_cached:true};if(Date.now()<discoveryHoldUntil)throw Error('Jeda pembatasan pencarian; bukti tersimpan tetap diperiksa');}const r=await fetch('/api/document-evidence/annual-policy/'+mode,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':s.csrf},body:JSON.stringify(p)});if(!r.ok){if(mode==='discover'&&r.status===429){const h=r.headers.get('Retry-After');const seconds=h&&/^\d+$/.test(h)?Number(h):60;discoveryHoldUntil=Date.now()+Math.max(60,seconds)*1000;}if(mode==='archive-review'){const x=await r.json().catch(()=>null);const phase=x?.diagnostic_phase,code=x?.diagnostic_code;const safe=v=>typeof v==='string'&&/^[A-Z_]{1,80}$/.test(v)?v:'UNKNOWN';throw Error('HTTP '+r.status+' · '+safe(phase)+' · '+safe(code));}throw Error('HTTP '+r.status);}const x=await r.json();guard(x);if(mode==='discover'&&x.state==='CANDIDATES_REVIEW_REQUIRED'&&x.items?.length)discoveryCache.set(key,{at:Date.now(),value:x});return x;}
const now=new Date();$('year').value=now.getFullYear()+1;$('date').value=[now.getFullYear(),String(now.getMonth()+1).padStart(2,'0'),String(now.getDate()).padStart(2,'0')].join('-');
function link(parent,url,label){if(typeof url==='string'&&/^https:\/\//.test(url)){const a=el('a',label,parent);a.href=url;a.target='_blank';a.rel='noopener noreferrer';}}
function discovery(r,p){if(r.schema!=='PI_M07_GUIDANCE_DISCOVERY_V1'||r.target_year!==p.target_year||r.family!==p.family||r.census_complete!==false||!Array.isArray(r.items)||r.items.length>15)throw Error('Kontrak discovery');const root=$('sources');if(r.pdf_probe){const x=r.pdf_probe;const match=x.observed_sha256&&storedHash&&x.observed_sha256.toLowerCase()===storedHash.toLowerCase();el('p','Akuisisi sementara: '+x.state+(match?' — hash cocok dengan bukti terpatok; bukan verifikasi keberlakuan hukum.':' — identitas substantif belum diverifikasi.'),root);if(x.observed_sha256)el('small',x.observed_sha256,root);}el('p',r.state+(r.client_cached?' — hasil pencarian sesi ini (cache 5 menit)':'')+' — daftar tidak lengkap; versi berlaku belum ditetapkan.',root);if(r.alternative){const a=r.alternative;el('p','Sumber alternatif: '+String(a.state)+' — metadata kandidat, bukan PDF terverifikasi.',root);if(/^https:\/\/www\.peraturan\.go\.id\/id\/permendagri-no-\d+-tahun-\d{4}$/.test(a.metadata_url??''))link(root,a.metadata_url,'Katalog resmi alternatif');for(const x of (a.sources??[]).slice(0,4)){if(/^https:\/\/(www\.)?peraturan\.go\.id\/files\/[A-Za-z0-9%_.-]+\.pdf$/.test(x.url))link(el('p','',root),x.url,'Kandidat PDF — '+x.component_role);}}for(const i of r.items){if(i.state!=='UNVERIFIED_CANDIDATE'||!/^https:\/\/peraturan\.bpk\.go\.id\/Details\/[0-9]+\/[a-zA-Z0-9_-]+$/.test(i.official_metadata_url))throw Error('Kandidat tidak valid');link(el('p','',root),i.official_metadata_url,i.title);}}
function screening(r,p){if(r.schema!=='PI_M07_CLAUSE_SCREEN_V1'||r.jurisdiction!==p.jurisdiction||r.effective_version_selected!==false||!Array.isArray(r.clauses)||r.clauses.length>100)throw Error('Kontrak screening');const root=$('clauses');if(r.guidance_diagnostic)el('p',JSON.stringify(r.guidance_diagnostic),root);if(r.stored_source){const x=r.stored_source;storedHash=x.sha256;if(x.target_year!==p.target_year||x.family!==p.family||x.state!=='PINNED_EVIDENCE_NOT_CURRENT_VERSION')throw Error('Identitas bukti tidak sesuai');const b=el('div','',$('sources'));el('p','Bukti tersimpan: '+String(x.instrument??'—')+' — '+x.family+' '+x.target_year,b);link(b,x.source_url,'Buka salinan PDF tersimpan');el('p','Tanggal mulai berlaku menurut salinan: '+String(x.declared_effective_date??'—')+'; versi hukum terkini belum ditetapkan.',b);}if(r.timeline){el('p','Telaah temporal: '+String(r.timeline.instrument_states?.[0]?.date_state??r.timeline.status)+'; '+String(r.timeline.status)+' — belum merupakan kesimpulan hukum.',root);}el('p',r.state+' — menggunakan bukti terpatok; bukan otomatis hasil discovery terbaru.',root);const table=el('table','',root),head=el('tr','',el('thead','',table));for(const h of ['Ketentuan','Cakupan','Bukti'])el('th',h,head);const body=el('tbody','',table);for(const c of r.clauses){const tr=el('tr','',body);el('td',String(c.meaning??'—'),tr);el('td',String(c.scope_screen??'—'),tr);const td=el('td',String(c.locator??'—'),tr);el('p','Halaman '+String(c.witness?.page??'—'),td);link(td,c.source_url,'Sumber PDF');const d=el('details','',td);el('summary','Identitas bukti',d);el('small',String(c.source_sha256??'—'),d);}}
$('form').addEventListener('submit',async e=>{e.preventDefault();storedHash=null;const p={target_year:Number($('year').value),family:$('family').value,jurisdiction:$('jurisdiction').value,as_of:$('date').value};const controls=[...$('form').elements];controls.forEach(x=>x.disabled=true);$('sources').replaceChildren();$('clauses').replaceChildren();$('status').textContent='Memeriksa sumber dan klausul…';let failures=0;try{const s=await session();for(const [mode,root,render,payload] of [['screen','clauses',screening,p],['discover','sources',discovery,{target_year:p.target_year,family:p.family}]]){try{render(await request(mode,payload,s),p);}catch(e){failures++;if(mode!=='discover')$(root).replaceChildren();el('p','Pemeriksaan tertahan: '+e.message,$(root));}}$('status').textContent=failures?'Sebagian atau seluruh pemeriksaan tertahan.':'Respons diterima; keberlakuan hukum belum dinilai.';}catch(e){$('status').textContent=e.message;}finally{controls.forEach(x=>x.disabled=false);}});
session().then(()=>{$('run').disabled=false;$('status').textContent='Siap diperiksa sesuai kebutuhan.';}).catch(e=>{$('status').textContent=e.message;});

// M07 archive-bound review. Native archive inventory and authenticated POST only.
const archiveForm=$('archive-form'), archiveSelect=$('archive-id'), archiveResult=$('archive-result');
let selectedArchives=new Set();
$('load-archives').addEventListener('click',async()=>{
 $('load-archives').disabled=true;$('review-archive').disabled=true;archiveSelect.replaceChildren();selectedArchives.clear();
 try{
  await session();
  const r=await fetch('/api/document-evidence/pdf-jobs',{credentials:'same-origin',headers:{Accept:'application/json'}});
  if(!r.ok)throw Error('HTTP '+r.status);
  const x=await r.json();if(!Array.isArray(x.independent_archives))throw Error('Inventaris tidak tersedia');
  for(const a of x.independent_archives){
   if(a.state!=='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'||!(/^[A-F0-9]{64}$/).test(a.archive_id))continue;
   const o=el('option',String(a.document_id)+' · '+a.archive_id.slice(0,12),archiveSelect);o.value=a.archive_id;selectedArchives.add(a.archive_id);
  }
  const requested=new URLSearchParams(location.search).get('archive');if(selectedArchives.has(requested))archiveSelect.value=requested;
  $('archive-status').textContent=selectedArchives.size+' arsip native; integritas diperiksa saat telaah.';
  $('review-archive').disabled=!selectedArchives.size;
 }catch(e){$('archive-status').textContent='Inventaris tertahan: '+e.message;}
 finally{$('load-archives').disabled=false;}
});
function renderArchive(x){
 guard(x);
 if(x.schema!=='PI_M07_ARCHIVE_REVIEW_V1'||x.closure!=='NOT_PROMOTED')throw Error('Kontrak telaah arsip');
 archiveResult.replaceChildren();el('h3',x.state,archiveResult);if(x.guidance_diagnostic)el('p',JSON.stringify(x.guidance_diagnostic),archiveResult);
 if(x.document){
  el('p',String(x.document.document_id)+' · '+x.document.page_count+' halaman · '+x.document.stage,archiveResult);
  el('small','SHA-256 '+x.document.sha256,archiveResult);
  el('p','Cakupan observasi: '+x.document.observed_page_count+'/'+x.document.page_count+' · '+x.document.coverage+' · '+x.document.text_basis,archiveResult);
 }
 function witness(parent,w){
  el('p','Halaman '+w.page+' · '+String(w.literal??w.excerpt??''),parent);
  if(x.document&&Number.isInteger(w.page)&&w.page>0&&w.page<=x.document.page_count){
   const a=el('a','Buka sumber arsip',parent);a.href='/api/document-evidence/'+x.document.archive_id+'/original#page='+w.page;a.target='_blank';a.rel='noopener noreferrer';
  }
 }
 for(const [k,v] of Object.entries(x.checks??{})){
  const d=el('div','',archiveResult);el('h3',k+' — '+v.state,d);if(v.expected)el('p','Rujukan yang diharapkan: '+v.expected,d);
  for(const w of v.witnesses??[])witness(d,w);
 }
 if(x.revalidation){el('h3','Revalidasi: '+x.revalidation.state,archiveResult);for(const t of x.revalidation.topics??[])el('p',t.topic+' — '+t.state,archiveResult);}
 if(x.timeline)el('p','Temporal: '+x.timeline.status,archiveResult);
 if(x.genealogy){
  el('h3','Genealogy: '+x.genealogy.state,archiveResult);el('p',x.genealogy.change_census,archiveResult);
  for(const r of x.genealogy.direct_references??[]){
   el('p',r.decision.to+' — '+r.decision.state+' · '+(r.decision.reason??'')+' · '+r.witness.source_locator+' · '+r.witness.excerpt,archiveResult);
   link(archiveResult,r.witness.source_url,'Sumber regulasi');
  }
  for(const r of (x.genealogy.trace?.relations??[]).slice(0,50))el('p',r.from+' → '+r.type+' → '+r.to,archiveResult);
 }
 if(x.closure_evidence){
  const c=x.closure_evidence;el('h3','Kesiapan kapabilitas M07: '+c.state,archiveResult);
  el('p','Cakupan: '+c.closure_scope+' · keberlakuan hukum dan harmonisasi tetap '+c.legal_applicability+'.',archiveResult);
  for(const [name,row] of Object.entries(c.checks??{}))el('p',name+' — '+row.state,archiveResult);
 }
 for(const f of x.findings??[]){
  const d=el('details','',archiveResult);el('summary',String(f.topic)+' · '+f.evidence_state,d);el('p',String(f.locator),d);
  for(const w of f.evidence_candidates??[])witness(d,w);
 }
 el('p','Kecocokan literal bukan kesimpulan kepatuhan, perubahan hukum, atau izin produksi.',archiveResult);
}
archiveForm.addEventListener('submit',async e=>{
 e.preventDefault();if(!selectedArchives.has(archiveSelect.value))return;
 const p={archive_id:archiveSelect.value,target_year:Number($('year').value),family:$('family').value,jurisdiction:$('jurisdiction').value,as_of:$('date').value};
 if($('prior-year').value)p.prior_year=Number($('prior-year').value);
 if(!document.getElementById('form').reportValidity())return;
 const controls=[...archiveForm.elements,...$('form').elements];controls.forEach(x=>x.disabled=true);
 archiveResult.replaceChildren();$('archive-status').textContent='Membaca sumber native dan menjalankan telaah…';
 try{const s=await session();const x=await request('archive-review',p,s);renderArchive(x);$('archive-status').textContent='Telaah selesai; hasil harus ditinjau.';}
 catch(e){$('archive-status').textContent='Telaah tertahan: '+e.message;}
 finally{controls.forEach(x=>x.disabled=false);}
});

for(const id of ["year","family","jurisdiction","date","archive-id","prior-year"]){$(id).addEventListener("change",()=>{archiveResult.replaceChildren();if(["year","family","jurisdiction","date"].includes(id)){storedHash=null;$("sources").replaceChildren();$("clauses").replaceChildren();}});}
