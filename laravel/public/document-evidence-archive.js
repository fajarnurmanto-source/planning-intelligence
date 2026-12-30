/* Existing Evidence workspace; immutable source+catalogue snapshots, no AI. */
(()=>{'use strict';document.addEventListener('DOMContentLoaded',()=>{const form=document.getElementById('document-evidence-upload');if(!form)return;let busy=false;const state=document.getElementById('document-evidence-state'),out=document.getElementById('document-evidence-result');const key='pi-unified-pdf-job-v1';let pending=null;try{pending=localStorage.getItem(key)}catch{}
const resume=document.createElement('button');resume.type='button';resume.textContent='Lanjutkan pembacaan PDF tersimpan';resume.hidden=!/^[A-F0-9]{64}$/.test(pending||'');const list=document.createElement('select');list.setAttribute('aria-label','Pilih pekerjaan pembacaan PDF tersimpan');list.hidden=true;form.after(list,resume);
let inventoryVersion=0;const jobStates=new Map(),jobRows=new Map();const inventoryWarning=document.createElement('p');inventoryWarning.hidden=true;inventoryWarning.setAttribute('role','status');resume.after(inventoryWarning);
const archiveList=document.createElement('select');archiveList.setAttribute('aria-label','Pilih arsip segmented tersimpan');archiveList.hidden=true;
const openArchive=document.createElement('button');openArchive.type='button';openArchive.textContent='Buka arsip segmented tersimpan';openArchive.hidden=true;
inventoryWarning.after(archiveList,openArchive);
const completedNotice=document.createElement('p');completedNotice.hidden=true;completedNotice.setAttribute('role','status');inventoryWarning.after(completedNotice);
function labelResume(){resume.textContent=jobStates.get(pending)==='COMPLETE'?'Buka hasil PDF tersimpan':'Lanjutkan pembacaan PDF tersimpan';}
async function refreshJobs(){
 if(busy)return;
 const generation=++inventoryVersion;
 try{
  const r=await fetch('/api/document-evidence/pdf-jobs',{credentials:'same-origin',headers:{Accept:'application/json'}});
  if(!r.ok)return;
  const b=await r.json();if(generation!==inventoryVersion||busy||b.schema!=='PI_PDF_JOB_INVENTORY_V1'||!Array.isArray(b.jobs))return;
  const jobs=b.jobs.filter(x=>/^[A-F0-9]{64}$/.test(x.job_id||'')&&['PENDING','READY_TO_ARCHIVE','COMPLETE'].includes(x.state));
  const oldArchive=archiveList.value;const archives=Array.isArray(b.independent_archives)?b.independent_archives.filter(a=>a.state==='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'&&/^[A-F0-9]{64}$/.test(a.archive_id||'')):[];archiveList.replaceChildren();
  for(const a of archives){const option=document.createElement('option');option.value=a.archive_id;option.textContent=a.document_id+' — '+(a.selected_pages?a.selected_pages.length+'/'+a.physical_pages:a.physical_pages)+' halaman (arsip segmented)';archiveList.append(option);}
  if(archives.some(a=>a.archive_id===oldArchive))archiveList.value=oldArchive;
  archiveList.hidden=openArchive.hidden=!archives.length;
  const old=pending;
  const completed=jobs.filter(j=>j.state==='COMPLETE');completedNotice.hidden=completed.length===0;completedNotice.textContent=completed.length+' pekerjaan selesai. Pilih dokumen untuk membuka hasil tersimpan.';
  list.replaceChildren();jobStates.clear();jobRows.clear();
  for(const j of jobs){jobStates.set(j.job_id,j.state);jobRows.set(j.job_id,j);const opt=document.createElement('option');opt.value=j.job_id;opt.textContent=j.document_id+' — '+(j.state==='COMPLETE'?'Selesai':j.completed_pages+'/'+(j.target_pages||j.physical_pages)+' halaman');list.append(opt);}
  if(jobs.length){
   pending=jobs.some(j=>j.job_id===old)?old:jobs[0].job_id;
   list.value=pending;list.hidden=false;resume.hidden=false;labelResume();paintStructural(jobRows.get(pending));
  }else if(!old){list.hidden=true;resume.hidden=true;paintStructural(null);}
  inventoryWarning.hidden=!b.jobs.some(j=>j.state==='UNAVAILABLE')&&!b.independent_archives?.some(a=>a.state==='UNAVAILABLE')&&!b.independent_archives_truncated;inventoryWarning.textContent='Sebagian checkpoint tidak dapat dibaca. Periksa log PI; dokumen lain tetap dapat diproses.';
 }catch{/* Current browser checkpoint remains usable if inventory unavailable. */}
}
openArchive.addEventListener('click',async()=>{
 if(busy||!/^[A-F0-9]{64}$/.test(archiveList.value))return;
 const id=archiveList.value;busy=true;inventoryVersion++;openArchive.disabled=true;out.replaceChildren();paintStructural(null);paintNative({});
 try{await window.PIRegulatoryIdentity.session();const r=await fetch('/api/document-evidence/'+id,{credentials:'same-origin',headers:{Accept:'application/json'}});
 const v=await r.json();if(!r.ok||v.bundle_id!==id||v.schema!=='PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1')throw Error('HOLD');render(v);}
 catch{out.replaceChildren();state.textContent='Arsip segmented tidak dapat dibuka. Periksa integritas arsip dan sesi Anda.';}
 finally{busy=false;openArchive.disabled=false;void refreshJobs();}
});
list.addEventListener('change',()=>{if(!busy&&list.value)remember(list.value);});
void refreshJobs();setInterval(()=>{if(!document.hidden&&!busy)void refreshJobs();},15000);
function remember(id){if(!/^[A-F0-9]{64}$/.test(id||''))throw Error('HOLD');pending=id;try{localStorage.setItem(key,id)}catch{}resume.hidden=false;if([...list.options].some(x=>x.value===id))list.value=id;labelResume();paintStructural(jobRows.get(id));}
function forget(){pending=null;try{localStorage.removeItem(key)}catch{}resume.hidden=true;}
const progress=document.createElement('progress');progress.hidden=true;progress.max=100;progress.value=0;progress.style.width='100%';progress.setAttribute('aria-label','Halaman PDF tersimpan');
const detail=document.createElement('p');detail.hidden=true;detail.setAttribute('role','status');
const pause=document.createElement('button');pause.type='button';pause.textContent='Jeda setelah batch berjalan';pause.hidden=true;
state.after(progress,detail,pause);
const structuralExport=document.createElement('p');structuralExport.hidden=true;
const structuralLink=document.createElement('a');structuralLink.rel='noopener';
structuralExport.append(structuralLink,document.createTextNode(' — hasil observasi engine, bukan arsip semantik terverifikasi.'));detail.after(structuralExport);
const cataloguePanel=document.createElement('details');cataloguePanel.hidden=true;
const catalogueHeading=document.createElement('summary');catalogueHeading.textContent='Cari kandidat informasi dari halaman tersimpan';
const catalogueNote=document.createElement('p');catalogueNote.textContent='Pencarian literal atas katalog bertahap. Hasil belum diverifikasi secara semantik; cakupan mengikuti checkpoint saat pencarian.';
const catalogueLink=document.createElement('a');catalogueLink.rel='noopener';catalogueLink.textContent='Unduh katalog kandidat (JSONL)';
const workspaceLink=document.createElement('a');workspaceLink.rel='noopener';workspaceLink.textContent='Telaah kandidat terindeks di PI Superior dan Specialized Apps';workspaceLink.hidden=true;
const catalogueQuery=document.createElement('input');catalogueQuery.type='search';catalogueQuery.maxLength=256;catalogueQuery.setAttribute('aria-label','Cari informasi dari halaman tersimpan');
const catalogueSearch=document.createElement('button');catalogueSearch.type='button';catalogueSearch.textContent='Cari kandidat';
const catalogueResult=document.createElement('div');catalogueResult.setAttribute('role','status');
cataloguePanel.append(catalogueHeading,catalogueNote,catalogueLink,document.createElement('br'),workspaceLink,document.createElement('br'),catalogueQuery,catalogueSearch,catalogueResult);structuralExport.after(cataloguePanel);
let catalogueJob=null,catalogueGeneration=0;
catalogueSearch.addEventListener('click',async()=>{
 const id=catalogueJob,query=catalogueQuery.value.trim();if(!id||!query||query.length>256)return;
 const generation=++catalogueGeneration;catalogueSearch.disabled=true;catalogueResult.textContent='Memeriksa kandidat dari checkpoint…';
 try{
  const r=await fetch('/api/document-evidence/pdf-jobs/'+id+'/segmented-catalogue?'+new URLSearchParams({query,limit:'12'}),{credentials:'same-origin',headers:{Accept:'application/json'}});
  const v=await r.json();if(generation!==catalogueGeneration)return;
  if(!r.ok||v.schema!=='PI_SEGMENTED_CATALOGUE_SEARCH_V1'||v.job_id!==id||v.numeric_admission!==0||v.production_admission!=='DENIED'||!Array.isArray(v.records)||v.records.length>12)throw Error('HOLD');
  catalogueResult.textContent=v.match_count+' kandidat cocok · '+v.returned_count+' ditampilkan · cakupan '+v.completed_pages+'/'+v.physical_pages+' halaman. Belum diverifikasi secara semantik.';
  for(const record of v.records){
   const p=document.createElement('p'),loc=document.createElement('strong');
   loc.textContent=record.locator+' — ';p.append(loc,document.createTextNode(String(record.text).slice(0,1600)));catalogueResult.append(p);
  }
 }catch{if(generation===catalogueGeneration)catalogueResult.textContent='Katalog belum tersedia atau pemeriksaan checkpoint gagal.';}
 finally{if(generation===catalogueGeneration)catalogueSearch.disabled=false;}
});
function paintStructural(b){
 const valid=b&&/^[A-F0-9]{64}$/.test(b.job_id||'')&&Number.isInteger(b.completed_pages)&&b.completed_pages>0;
 const id=valid?b.job_id:null;
 if(catalogueJob!==id){catalogueJob=id;catalogueGeneration++;catalogueSearch.disabled=false;catalogueQuery.value='';catalogueResult.replaceChildren();cataloguePanel.open=false;}
 structuralExport.hidden=!valid;cataloguePanel.hidden=!valid;workspaceLink.hidden=!valid||b?.persistent_catalogue_enabled!==true;
 if(workspaceLink.hidden)workspaceLink.removeAttribute('href');else workspaceLink.href='./development-case-r85.html?job='+id;
 if(!valid){structuralLink.removeAttribute('href');catalogueLink.removeAttribute('href');return;}
 structuralLink.href='/api/document-evidence/pdf-jobs/'+id+'/structural-observations?download=1';
 catalogueLink.href='/api/document-evidence/pdf-jobs/'+id+'/segmented-catalogue?download=1';
 structuralLink.textContent='Unduh observasi struktural tersimpan ('+b.completed_pages+'/'+b.physical_pages+' halaman, JSONL)';
}
const nativePanel=document.createElement('details');nativePanel.hidden=true;
const nativeHeading=document.createElement('summary');nativeHeading.textContent='Baca teks native awal (belum dianalisis)';
const nativeNote=document.createElement('p');nativeNote.textContent='Teks asli dari lapisan PDF. Halaman scan, urutan baca, tabel dan relasi belum diverifikasi; analisis struktur tetap berjalan.';
const nativeDownload=document.createElement('a');nativeDownload.textContent='Unduh semua halaman teks awal (JSONL)';nativeDownload.rel='noopener';
const nativePage=document.createElement('input');nativePage.type='number';nativePage.min='1';nativePage.value='1';nativePage.setAttribute('aria-label','Halaman teks native');
const nativeRead=document.createElement('button');nativeRead.type='button';nativeRead.textContent='Baca halaman';
const nativeOutput=document.createElement('pre');nativeOutput.style.whiteSpace='pre-wrap';nativeOutput.setAttribute('role','status');
nativePanel.append(nativeHeading,nativeNote,nativeDownload,document.createElement('br'),nativePage,nativeRead,nativeOutput);pause.after(nativePanel);
let nativeJob=null;
nativeRead.addEventListener('click',async()=>{
 const id=nativeJob,page=Number(nativePage.value);if(!id||!Number.isInteger(page)||page<1||page>Number(nativePage.max))return;
 nativeRead.disabled=true;nativeOutput.textContent='Memeriksa indeks…';
 try{
  const r=await fetch('/api/document-evidence/pdf-jobs/'+id+'/native-text?page='+page,{credentials:'same-origin',headers:{Accept:'application/json'}});
  const v=await r.json();if(id!==nativeJob)return;
  if(!r.ok||v.state!=='VERIFIED_NATIVE_TEXT_CANDIDATE'||v.numeric_admission!==0||v.production_admission!=='DENIED'||v.selected_page?.page!==page)throw Error('HOLD');
  nativeOutput.textContent=v.selected_page.text||'Tidak ada teks native yang teramati pada halaman ini. Analisis struktur/OCR terpisah.';
 }catch{if(id===nativeJob)nativeOutput.textContent='Indeks teks belum tersedia atau pemeriksaan integritas belum lulus.';}finally{nativeRead.disabled=false;}
});
function paintNative(b){
 const available=b.native_text_index_state==='AVAILABLE_UNVERIFIED'&&/^[A-F0-9]{64}$/.test(b.job_id||'');
 const id=available?b.job_id:null;
 if(nativeJob!==id){nativeJob=id;nativeOutput.textContent='';nativePage.value='1';nativePanel.open=false;}
 nativePanel.hidden=!available;
 if(available){nativePage.max=String(b.physical_pages);nativeDownload.href='/api/document-evidence/pdf-jobs/'+id+'/native-text?download=1';}
}

let pauseAction=null;
pause.addEventListener('click',()=>{if(pauseAction)void pauseAction()});
function paint(b){
 paintNative(b);paintStructural(b);
 progress.hidden=false;detail.hidden=false;
 const target=b.target_pages||b.physical_pages;progress.max=target;progress.value=b.completed_pages;
 const percent=(100*b.completed_pages/target).toFixed(1);
 const event=b.worker?.activity;
 const phase=event?.phase==='CATALOGUE_INDEXING'?'Mengindeks kandidat tersimpan':event?.phase==='CATALOGUE_INDEX_HOLD'?'Indeks kandidat perlu diperiksa':b.completed_pages===target?'Konsolidasi dan verifikasi':event?.phase==='EXTRACTING'?('Engine '+event.engine+' · halaman '+event.pages[0]+'–'+event.pages.at(-1)):event?.phase==='COMMITTING'?'Menyimpan checkpoint':event?.phase==='NATIVE_TEXT_INDEXING'?'Membuat indeks teks native awal':'Ekstraksi bertahap';
 const elapsed=b.worker?.started_at?Math.max(0,Math.floor((Date.now()-Date.parse(b.worker.started_at))/1000)):null;
 detail.textContent=percent+'% · '+b.completed_pages+'/'+target+' halaman tersimpan · '+phase+(elapsed===null?'':' · '+Math.floor(elapsed/60)+' menit '+elapsed%60+' detik sejak dimulai');
 if(event?.phase==='EXTRACTING'&&event.observed_at){const age=Math.floor((Date.now()-Date.parse(event.observed_at))/1000);if(Number.isFinite(age)&&age>=0)detail.textContent+=' · Batch aktif '+Math.floor(age/60)+' menit '+age%60+' detik. Progres halaman bertambah setelah batch tersimpan.';}
 if(event?.phase==='EXTRACTING'&&event.resource_state==='LOW'&&Number.isFinite(event.available_ram_bytes)&&event.available_ram_bytes>=0){detail.textContent+=' · RAM tersedia pada awal batch: '+(event.available_ram_bytes/1073741824).toFixed(1)+' GiB. Tutup aplikasi yang tidak diperlukan bila pembacaan lambat; PI tetap melanjutkan proses.';}
 const labels={RUNNING:'Worker lokal sedang memproses. Anda dapat membuka menu lain.',QUEUED:'Menunggu worker lokal. Jika tidak berjalan, periksa launcher PI.',PAUSE_REQUESTED:'Jeda diminta; batch berjalan akan disimpan terlebih dahulu. Tombol lanjutkan tersedia setelah status dijeda.',PAUSED:'Pembacaan dijeda. Hasil tersimpan.',RETRY_REQUIRED:'Pemrosesan terhenti. Lanjutkan dari checkpoint.'};
 state.textContent=b.worker?labels[b.worker.state]||phase:'Membaca PDF: '+b.completed_pages+' dari '+target+' halaman tersimpan. Jangan tutup halaman bila ingin melanjutkan otomatis.';
 pause.hidden=!b.worker||!['RUNNING','QUEUED'].includes(b.worker.state);
}
async function advance(id,user,initial=null){
 let b=initial;const url='/api/document-evidence/pdf-jobs/'+id;
 const request=async(method,action)=>{const r=await fetch(url,{method,credentials:'same-origin',headers:{Accept:'application/json','X-CSRF-TOKEN':user.csrf,...(action?{'Content-Type':'application/json'}:{})},...(action?{body:JSON.stringify({action})}:{})});const v=await r.json();if(!r.ok)throw Error(v.code||'PDF_JOB_RETRY_REQUIRED');return v;};
 try{
  if(b?.worker){
   if(['PAUSED','RETRY_REQUIRED'].includes(b.worker.state))b=await request('POST','resume');
   pauseAction=async()=>{pause.disabled=true;try{const v=await request('POST','pause');if(v.schema==='PI_PDF_JOB_V1')paint(v);}catch{state.textContent='Permintaan jeda belum berhasil.';}finally{pause.disabled=false;}};
   for(;;){
    if(['PI_DOCUMENT_ARCHIVE_RECEIPT_V1','PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1'].includes(b.schema)){forget();return b;}
    if(b.schema!=='PI_PDF_JOB_V1'||b.job_id!==id)throw Error('HOLD');
    paint(b);
    if(['PAUSED','RETRY_REQUIRED'].includes(b.worker.state))return null;
    await new Promise(resolve=>setTimeout(resolve,4000));
    b=await request('GET');
   }
  }
  for(;;){
   if(['PI_DOCUMENT_ARCHIVE_RECEIPT_V1','PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1'].includes(b?.schema)){forget();return b;}
   if(b?.schema==='PI_PDF_JOB_V1')paint(b);
   b=await request('POST');
   if(['PI_DOCUMENT_ARCHIVE_RECEIPT_V1','PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1'].includes(b.schema)){forget();return b;}
   if(b.schema!=='PI_PDF_JOB_V1'||b.job_id!==id)throw Error('HOLD');
  }
 }finally{pause.hidden=true;pauseAction=null;}
}
resume.addEventListener('click',async()=>{if(busy||!pending)return;busy=true;resume.disabled=true;list.disabled=true;inventoryVersion++;form.querySelector('button').disabled=true;out.replaceChildren();try{const user=await window.PIRegulatoryIdentity.session();const r=await fetch('/api/document-evidence/pdf-jobs/'+pending,{credentials:'same-origin',headers:{Accept:'application/json'}});if(!r.ok)throw Error('PDF_JOB_RETRY_REQUIRED');const result=await advance(pending,user,await r.json());if(result)render(result);}catch{state.textContent='Pembacaan belum selesai. Tekan Lanjutkan pembacaan PDF tersimpan untuk mencoba kembali.';}finally{busy=false;resume.disabled=false;list.disabled=false;void refreshJobs();form.querySelector('button').disabled=false;}});
// Read-only native-grid review. Render the observed word sequence, not a
// reconstructed semantic table; never fill blank cells or promote values.
function nativeGridReview(bundle,page,host){
 const url='/api/document-evidence/'+bundle+'/native-grid?page='+page;
 const panel=document.createElement('section');panel.setAttribute('aria-label','Telaah geometri native halaman '+page);
 const button=document.createElement('button');button.type='button';button.textContent='Tinjau geometri halaman '+page;
 const message=document.createElement('p');message.setAttribute('role','status');
 const view=document.createElement('div');
 panel.append(button,message,view);host.append(panel);
 button.addEventListener('click',async()=>{
  button.disabled=true;view.replaceChildren();message.textContent='Membaca geometri halaman terpilih secara lokal…';
  try{
   const r=await fetch(url,{credentials:'same-origin',headers:{Accept:'application/json'}});
   const v=await r.json();
   if(!r.ok){message.textContent=v.code==='NATIVE_GRID_ENGINE_UNAVAILABLE'?'Engine geometri lokal belum dikonfigurasi. PDF dan arsip asli tetap tersedia.':'Kandidat geometri belum dapat dibaca.';return;}
   if(v.schema!=='PI_NATIVE_GRID_SUPPLEMENT_V1'||v.bundle_id!==bundle||v.physical_page!==page||v.numeric_admission!==0||v.production_admission!=='DENIED'||v.replacement_authorized!==false)throw Error('HOLD');
   const tables=v.observation?.tables;
   if(!Array.isArray(tables)||tables.length>20)throw Error('HOLD');
   message.textContent=tables.length?'Kandidat geometri tersedia. Urutan kata native belum terverifikasi; struktur asli masih perlu ditelaah.':'Tidak ditemukan kandidat tabel native. Gunakan PDF asli.';
   for(const [i,t] of tables.entries()){
    if(!Number.isInteger(t.rows)||t.rows<1||t.rows>10000||!Number.isInteger(t.columns)||t.columns<1||t.columns>200||!Array.isArray(t.cells)||t.cells.length>10000)throw Error('HOLD');
    const info=document.createElement('p');info.textContent='Tabel '+(i+1)+' · '+t.rows+' baris · '+t.columns+' kolom · '+t.assigned_words+' kata · '+t.warnings.length+' peringatan batas/penempatan kata.';
    const label=document.createElement('label');label.textContent='Baris geometris ';
    const sel=document.createElement('input');sel.type='number';sel.min='1';sel.max=String(t.rows);sel.value='1';sel.setAttribute('aria-label','Baris geometris tabel '+(i+1));label.append(sel);
    const result=document.createElement('div');result.setAttribute('aria-label','Sel kandidat tabel '+(i+1));
    const paintRow=()=>{
     result.replaceChildren();const n=Number(sel.value);
     if(!Number.isInteger(n)||n<1||n>t.rows)return;
     const row=t.cells.filter(c=>c.r<=n-1&&n-1<c.r+c.rs).sort((a,b)=>a.c-b.c);
     if(row.length>200)throw Error('HOLD');
     for(const c of row){
      const p=document.createElement('p');
      if(c.r<n-1){
       p.textContent='Kolom '+(c.c+1)+(c.cs>1?'–'+(c.c+c.cs):'')+' · sel gabungan berasal dari baris '+(c.r+1)+'; teks hanya ditampilkan pada baris asal.';
       result.append(p);continue;
      }
      const words=Array.isArray(c.words)?c.words:[];
      const raw=words.map(w=>w.text).join(' ');const warnings=words.filter(w=>w.fully_contained===false).length;
      const heading=document.createElement('strong');heading.textContent='Kolom '+(c.c+1)+(c.cs>1?'–'+(c.c+c.cs):'')+(c.rs>1?' · rentang '+c.rs+' baris':'')+' · ';
      p.append(heading,document.createTextNode(raw?(raw.length>2000?raw.slice(0,2000)+'… (lengkap pada JSON)':raw):'Kosong (tidak diisi dari baris sebelumnya)'));
      if(warnings){const warn=document.createElement('span');warn.textContent=' · '+warnings+' kata melintasi batas sel — perlu telaah. '+words.filter(w=>w.fully_contained===false).map(w=>'['+w.source_word_index+'] '+w.text).join('; ').slice(0,1000);p.append(warn);}
      result.append(p);
     }
    };
    sel.addEventListener('input',paintRow);view.append(info,label,result);paintRow();
   }
  }catch{message.textContent='Kandidat geometri tidak dapat diverifikasi. Arsip asli tidak berubah.';view.replaceChildren();}finally{button.disabled=false;}
 });
 const a=document.createElement('a');a.textContent='Periksa kandidat geometri native halaman '+page;a.href=url;a.target='_blank';a.rel='noopener';panel.append(a);
}
function render(b){if(!b)return;paintNative({});if(b.schema==='PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1'){
 if(b.numeric_admission!==0||b.production_admission!=='DENIED'||!/^[A-F0-9]{64}$/.test(b.bundle_id)||!(b.complete_document_scope||b.complete_selected_scope)||!Number.isInteger(b.fragment_count))throw Error('HOLD');
 progress.hidden=false;progress.max=100;progress.value=100;detail.hidden=false;detail.textContent='100% · Arsip segmented tersedia';
 state.textContent='Dokumen tersimpan: '+b.fragment_count+' fragmen · '+(b.selected_pages?'halaman terpilih '+b.selected_pages.join(', ')+' dari '+b.physical_pages:b.physical_pages+' halaman')+'.';
 const p=document.createElement('p');p.textContent='SHA-256 sumber: '+b.source_sha256+' · Kandidat bukti, bukan kesimpulan hukum atau angka resmi. Tabel perlu ditelaah: '+b.counts.table_holds+'.';out.append(p);
 if(b.counts.table_holds>0){const a=document.createElement('a');a.textContent='Lihat halaman yang memerlukan telaah dan kandidat geometri';a.href='./development-case-r85.html?archive='+b.bundle_id;out.append(a,document.createTextNode(' · '));}
 for(const [label,href] of [['Unduh dokumen asli','/api/document-evidence/'+b.bundle_id+'/original'],['Periksa ulang hash dan replay','/api/document-evidence/'+b.bundle_id+'?replay=1'],['Unduh katalog (JSONL)','/api/document-evidence/'+b.bundle_id+'/result'],['Telaah di PI Superior','./development-case-r85.html?archive='+b.bundle_id]]){const a=document.createElement('a');a.textContent=label;a.href=href;out.append(a,document.createTextNode(' · '));}return;
 }if(b.schema!=='PI_DOCUMENT_ARCHIVE_RECEIPT_V1'||b.numeric_admission!==0||b.production_admission!=='DENIED'||!/^[A-F0-9]{64}$/.test(b.bundle_id))throw Error('HOLD');progress.hidden=false;progress.max=100;progress.value=100;detail.hidden=false;detail.textContent='100% · Arsip hasil pembacaan tersedia';state.textContent='Dokumen berhasil dibaca dan disimpan; '+b.fragment_count+' fragmen'+(b.physical_pages?' · '+b.physical_pages+' halaman':'')+'.';for(const [label,suffix]of[['Unduh dokumen asli','/original'],['Periksa ulang hash dan replay','?replay=1'],...(b.format==='pdf'?[['Periksa referensi tabel dalam PDF','?references=1']]:[]),...(b.format==='docx'?[['Unduh telaah catatan kaki dan tabel bersarang','/office-notes']]:[])]){const a=document.createElement('a');a.textContent=label;a.href='/api/document-evidence/'+b.bundle_id+suffix;a.target='_blank';a.rel='noopener';out.append(a,document.createTextNode(' · '));}const p=document.createElement('p');p.textContent='SHA-256 sumber: '+b.source_sha256+' · Retensi minimum lokal '+b.minimum_retention_days+' hari. Tidak ada penghapusan otomatis.';out.append(p);if(b.capacity&&['WARNING','OVER_LIMIT_REVIEW_REQUIRED'].includes(b.capacity.state)){const warning=document.createElement('p');warning.setAttribute('role','status');warning.textContent='Kapasitas arsip mendekati atau melewati batas kebijakan. Hubungi pengelola; arsip tidak dihapus otomatis.';out.append(warning);}if(b.source_policy?.classification==='PUBLIC_OFFICIAL_INTERNAL_USE'){const note=document.createElement('p');note.textContent='Salinan resmi dikenali dari hash sumber; penggunaan internal otomatis.';out.append(note);}if(b.format!=='pdf'){const a=document.createElement('a');a.textContent='Telaah dokumen di PI Superior';a.href='./development-case-r85.html?bundle='+b.bundle_id;out.append(a);}if(b.extraction_scope==='PDF_UNIFIED'){const v=b.unified_pdf,cv=v.coverage;const note=document.createElement('p');note.textContent='Engine: '+Object.keys(cv.engines).join(' / ')+' · '+cv.selected_pages.length+' halaman dibaca · '+cv.tables.length+' tabel · '+v.domain.planning.length+' kandidat target/pagu · '+v.domain.fiscal.length+' kandidat anggaran · '+v.domain.performance.length+' kandidat kinerja.';out.append(note);if(cv.table_holds?.length){const w=document.createElement('p');w.setAttribute('role','status');w.textContent='Dokumen sudah tersimpan, tetapi struktur tabel pada halaman '+[...new Set(cv.table_holds.map(x=>x.page))].join(', ')+' perlu ditelaah. Informasi literal tetap disimpan; tabel tersebut tidak digunakan untuk relasi semantik atau perhitungan. Buka PDF asli untuk memeriksa struktur.';out.append(w);for(const page of [...new Set(cv.table_holds.map(x=>x.page))])nativeGridReview(b.bundle_id,page,out);const n=document.createElement('p');n.textContent='Kandidat geometri hanya tersedia bila engine lokal tambahan telah dikonfigurasi. Hasil unduhan tidak menggantikan arsip atau mengesahkan struktur tabel.';out.append(n);}const review=document.createElement('a');review.textContent='Telaah hasil dokumen di PI Superior';review.href='./development-case-r85.html?bundle='+b.bundle_id;out.append(review,document.createTextNode(' · '));const exportLink=document.createElement('a');exportLink.textContent='Unduh hasil ekstraksi (JSON)';exportLink.href='/api/document-evidence/'+b.bundle_id+'/result';out.append(exportLink);if(cv.resource_advisories?.includes('BATCH_BOUNDARY_CONTINUITY_NOT_CONFIRMED')){const w=document.createElement('p');w.textContent='Kesinambungan sebagian tabel pada batas kelompok halaman belum terkonfirmasi. Periksa halaman sumber sebelum menggabungkan.';out.append(w);}if(cv.resource_advisories?.includes('RAM_LOW_CLOSE_OTHER_APPLICATIONS_IF_PARSING_SLOW')){const warning=document.createElement('p');warning.textContent='RAM tersedia rendah saat pemrosesan. Tutup aplikasi lain bila pembacaan lambat.';out.append(warning);} }if(b.extraction_scope==='PDF_NATIVE_TABLES'){const note=document.createElement('p');const views=b.native_tables?.views||[];note.textContent='Halaman tabel terpilih: '+views.length+'; bukti dapat diputar ulang: '+views.filter(x=>x.state==='RETAINED_OBSERVATION_REPLAY_MATCH').length+'. Cakupan terbatas pada halaman yang dipilih.';out.append(note);const partial=views.filter(x=>x.result?.grid_coverage==='OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD');if(partial.length){const warning=document.createElement('p');warning.setAttribute('role','status');warning.textContent='Bingkai tabel parsial pada halaman '+partial.map(x=>x.page).join(', ')+'. Bagian di luar bingkai tetap tertahan dan tidak disambung ke halaman berikutnya.';out.append(warning);}}if(b.extraction_scope==='HTML_TABLES'){const scope=document.createElement('p');scope.textContent='Cakupan: tabel HTML yang didukung; konten di luar tabel tidak dikatalogkan. Tabel tertahan: '+b.catalogue.coverage.table_holds.length+'. Dokumen asli tetap utuh.';out.append(scope);}}
form.addEventListener('submit',async e=>{e.preventDefault();if(busy)return;busy=true;resume.disabled=true;list.disabled=true;inventoryVersion++;out.replaceChildren();paintStructural(null);paintNative({});state.textContent='Menyimpan dan memeriksa bukti…';const button=form.querySelector('button');button.disabled=true;try{const user=await window.PIRegulatoryIdentity.session();const data=new FormData(form);const file=data.get('file');if(!file||!file.size)throw Error('FILE_REQUIRED');let uploadLimit=20*1024*1024;if(/\.pdf$/i.test(file.name)){state.textContent='Membaca dokumen secara lokal. PDF panjang atau hasil scan dapat menggunakan RAM/CPU besar; tutup aplikasi yang tidak diperlukan bila proses terasa lambat.';try{const rs=await fetch('/api/document-evidence/resources',{credentials:'same-origin',headers:{Accept:'application/json'},signal:AbortSignal.timeout(5000)});if(rs.ok){const ram=await rs.json();if(data.get('extraction_scope')==='NATIVE_DEFAULT'&&Number.isInteger(ram.large_pdf_upload_limit_bytes)&&ram.large_pdf_upload_limit_bytes>uploadLimit&&ram.large_pdf_upload_limit_bytes<=64*1024*1024)uploadLimit=ram.large_pdf_upload_limit_bytes;if(ram.state==='LOW'){const note=document.createElement('p');note.setAttribute('role','status');note.textContent='RAM tersedia sekitar '+(ram.available_bytes/1073741824).toFixed(1)+' GiB. Tutup aplikasi yang tidak diperlukan agar pembacaan lebih lancar. PI tetap melanjutkan pemrosesan.';out.append(note);}}}catch{/* Advisory failure is not an intake failure. */}}if(file.size>uploadLimit)throw Error('FILE_TOO_LARGE');if(!String(data.get('document_id')||'').trim()){const name=file.name.replace(/\.[^.]+$/,'').replace(/[^A-Za-z0-9_.-]+/g,'-').replace(/^[^A-Za-z0-9]+/,'').slice(0,100);data.set('document_id',name||'DOCUMENT-'+Date.now());}const selection=String(data.get('native_table_selection')||'').trim();data.delete('native_table_selection');if(['PDF_NATIVE_TABLES','PDF_UNIFIED_SELECTED'].includes(data.get('extraction_scope'))){if(!/^[1-9]\d{0,4}(?:\s*,\s*[1-9]\d{0,4}){0,3}$/.test(selection))throw Error('SCOPE');for(const page of selection.split(','))data.append('native_table_pages[]',page.trim());}else if(data.get('extraction_scope')==='PDF_UNIFIED_RANGE'){const match=/^([1-9]\d{0,4})\s*-\s*([1-9]\d{0,4})$/.exec(selection);if(!match)throw Error('RANGE_SCOPE');const first=Number(match[1]),last=Number(match[2]);if(first>=last||last>10000||last-first+1>16)throw Error('RANGE_SCOPE');for(let page=first;page<=last;page++)data.append('native_table_pages[]',String(page));}const r=await fetch('/api/document-evidence',{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','X-CSRF-TOKEN':user.csrf},body:data});let b={};try{b=await r.json()}catch{}if(!r.ok)throw Error(b.code||({413:'FILE_TOO_LARGE',422:'DOCUMENT_VALIDATION',401:'LOGIN_REQUIRED',403:'ACCESS_REQUIRED',419:'LOGIN_REQUIRED',429:'RATE_LIMIT'}[r.status]||'HOLD'));if(b.schema==='PI_PDF_JOB_V1'){remember(b.job_id);b=await advance(b.job_id,user,b);}render(b);}catch(e){out.replaceChildren();const messages={FILE_REQUIRED:'Pilih dokumen terlebih dahulu.',FILE_TOO_LARGE:'Ukuran dokumen melebihi batas untuk jenis dokumen dan konfigurasi runtime ini (standar 20 MiB; PDF segmented hingga 64 MiB bila aktif).',PDF_METADATA_INVALID:'PDF tidak dapat dibaca atau terkunci. Gunakan PDF yang dapat dibuka.',PDF_METADATA_ENGINE_UNAVAILABLE:'Pembaca PDF lokal belum tersedia. Periksa instalasi Poppler.',DOCUMENT_PAGE_OUT_OF_RANGE:'Halaman tabel yang dipilih di luar jumlah halaman PDF.',DOCUMENT_SOURCE_METADATA_MISMATCH:'Metadata PDF berbeda dari referensi sumber.',DOCUMENT_FORMAT_UNSUPPORTED:'Format dokumen belum didukung.',DOCUMENT_SCOPE_INVALID:'Pilihan analisis tidak cocok dengan format dokumen.',DOCUMENT_VALIDATION:'Periksa format dan ukuran file. Jika file di bawah 20 MB, periksa batas upload PHP.',DOCUMENT_STORAGE_FULL:'Ruang atau kuota penyimpanan tidak mencukupi.',DOCUMENT_STORAGE_BUSY:'Penyimpanan sedang digunakan. Coba kembali.',DOCUMENT_STORAGE_NOT_CONFIGURED:'Penyimpanan lokal belum dikonfigurasi.',LOGIN_REQUIRED:'Sesi berakhir. Masuk kembali.',ACCESS_REQUIRED:'Fitur belum tersedia untuk akun ini.',RATE_LIMIT:'Terlalu banyak permintaan. Coba kembali sebentar lagi.',PDF_JOB_RETRY_REQUIRED:'Pembacaan terhenti. Tekan Lanjutkan pembacaan PDF tersimpan untuk mencoba kembali.',SCOPE:'Masukkan hingga empat nomor halaman tabel, dipisahkan koma.',RANGE_SCOPE:'Masukkan rentang halaman berurutan, minimal 2 dan maksimal 16 halaman, misalnya 50-58.'};state.textContent=messages[e.message]||'Dokumen belum dapat diproses. Periksa log runtime PI untuk penyebabnya.';}finally{busy=false;resume.disabled=false;list.disabled=false;void refreshJobs();button.disabled=false;}});});})();
