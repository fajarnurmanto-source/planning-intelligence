/* Present selected document evidence, not a new case or an official comparison. */
document.addEventListener('DOMContentLoaded',()=>{
 const params=new URLSearchParams(location.search),bundle=params.get('bundle'),job=params.get('job'),archive=params.get('archive');
 const independent=/^[A-F0-9]{64}$/.test(archive||'')&&!bundle&&!job;
 const persistent=independent||(/^[A-F0-9]{64}$/.test(job||'')&&!bundle&&!archive);
 const panel=document.getElementById('pi-unified-workspace');if(!panel||(!persistent&&(!/^[A-F0-9]{64}$/.test(bundle||'')||job||archive)))return;
 panel.hidden=false;
 const status=document.getElementById('pi-unified-workspace-status'),view=document.getElementById('pi-unified-workspace-view'),out=document.getElementById('pi-unified-workspace-result');
 const selected=new URLSearchParams(location.search).get('workspace');if([...view.options].some(o=>o.value===selected))view.value=selected;
 const labels={targets_and_pagu:'Target dan pagu',nomenclature:'Nomenklatur',accounts_and_amendments:'Rekening dan perubahan anggaran',planned_targets:'Target rencana',budget_candidates:'Anggaran',reported_performance:'Indikator kinerja dalam dokumen'};
 const fields={code:'Kode',year:'Tahun',role:'Jenis',indicator:'Indikator',label:'Uraian',unit:'Satuan',raw:'Nilai asli',amount:'Anggaran',subactivity:'Subkegiatan',before:'Sebelum',after:'Sesudah',change:'Perubahan',percent:'Persentase',page:'Halaman',locator:'Lokasi bukti'};
 const node=(tag,txt,parent)=>{const n=document.createElement(tag);if(txt!==null)n.textContent=txt;parent.append(n);return n;};
 let generation=0,offset=0,pinned=null;
 async function load(reset=true){
  if(reset){offset=0;pinned=null;}
  const g=++generation;out.replaceChildren();status.textContent='Memuat hasil pembacaan tersimpan…';
  try{
   const query=persistent?{...(independent?{archive}:{job}),workspace:view.value,offset:String(offset),limit:'50',...(pinned?{snapshot_sha256:pinned}:{})}:{bundle,workspace:view.value};
   const r=await fetch('/api/document-evidence/workspace?'+new URLSearchParams(query),{credentials:'same-origin',headers:{Accept:'application/json'}});
   if(!r.ok)throw Error('read');const b=await r.json();if(g!==generation)return;
   if(b.workspace!==view.value||b.numeric_admission!==0||b.production_admission!=='DENIED')throw Error('schema');
   if(persistent){
    if(b.schema!=='PI_PERSISTENT_WORKSPACE_EVIDENCE_V1'||(independent?b.archive_id!==archive:b.job_id!==job)||!/^[A-F0-9]{64}$/.test(b.snapshot_sha256||'')||!b.pagination||b.state!==(independent?'INDEPENDENT_SEGMENTED_EVIDENCE_CANDIDATES':'INDEXED_PREFIX_CANDIDATES_NOT_FINAL_ARCHIVE')||(pinned&&pinned!==b.snapshot_sha256))throw Error('schema');
    pinned=b.snapshot_sha256;
    status.textContent=b.document_id+' · '+b.completed_pages+'/'+b.physical_pages+' halaman terindeks. '+(independent?'Arsip segmented; kandidat bukti, bukan nilai resmi.':'Kandidat dari checkpoint; bukan arsip final atau nilai resmi.');
    if(b.identity_state==='DEFERRED_TO_ARCHIVED_IDENTITY_REVIEW')node('p','Telaah identitas regulasi dilakukan melalui arsip final. Identitas belum disimpulkan dari indeks ini.',out);
   }else{
    if(b.schema!=='PI_UNIFIED_WORKSPACE_EVIDENCE_V1'||b.bundle_id!==bundle)throw Error('schema');
    status.textContent=b.document_id+' · '+b.selected_pages.length+'/'+b.physical_pages+' halaman dibaca. Data sumber, bukan kesimpulan hukum atau evaluasi.';
   }
   if(b.table_holds?.length){const w=node('p','Struktur tabel pada halaman '+[...new Set(b.table_holds.map(x=>x.page))].join(', ')+' perlu ditelaah; informasi literal disimpan tetapi tabel tersebut tidak digunakan dalam kandidat relasi atau perhitungan.',out);w.setAttribute('role','status');}
   if(persistent&&b.selected_pages){node('p','Halaman yang dipilih: '+b.selected_pages.join(', ')+' dari '+b.physical_pages+' halaman fisik. Tidak ada inferensi untuk halaman di luar cakupan.',out);}
   if(independent&&b.table_holds?.length){
    for(const page of [...new Set(b.table_holds.map(h=>h.page))]){
     if(!Number.isInteger(page)||page<1||page>b.physical_pages)throw Error('hold page');
     const link=node('a','Unduh kandidat geometri native halaman '+page,out);
     link.href='/api/document-evidence/'+archive+'/native-grid?page='+page;link.target='_blank';link.rel='noopener';
    }
    node('p','Kandidat geometri tidak mengganti struktur arsip dan tidak mengesahkan relasi semantik atau angka.',out);
   }
   if(persistent&&b.table_holds_truncated)node('p','Total '+b.table_hold_count+' tabel perlu ditelaah; rincian yang ditampilkan dibatasi.',out);
   if(b.data.identity){const i=b.data.identity;node('h3','Identitas regulasi',out);if(!i.headings.length)node('p','Identitas regulasi belum ditemukan pada cakupan dokumen ini.',out);else for(const h of i.headings)node('p',h.instrument+' '+h.issuer_text+' Nomor '+h.number+' Tahun '+h.instrument_year+' (halaman '+h.page+')',out);}
   if(b.data.comparison_state)node('p','Belum tersedia hubungan rencana–realisasi atau lintas domain yang terverifikasi. Nilai ditampilkan terpisah, tanpa perhitungan capaian otomatis.',out);
   if(persistent){
    const summary=node('section',null,out);summary.setAttribute('aria-label','Ringkasan hasil dokumen');
    node('h3','Ringkasan hasil pembacaan',summary);
    const totals=Object.entries(labels).filter(([k])=>Number.isInteger(b.pagination[k]?.match_count));
    node('p',totals.map(([k,label])=>label+': '+b.pagination[k].match_count).join(' · '),summary);
    node('p','Jumlah di atas adalah kandidat informasi, bukan target atau anggaran yang telah diverifikasi. Nol kandidat tidak berarti program atau anggaran tidak ada.',summary);
    node('p','Arsip yang ditelaah tidak otomatis terhubung ke kasus pembangunan di bawah halaman ini.',summary);
    if(independent){const original=node('a','Unduh PDF asli untuk memeriksa sumber',summary);original.href='/api/document-evidence/'+archive+'/original';}
   }
   for(const [key,label] of Object.entries(labels)){
    const rows=b.data[key];if(!Array.isArray(rows))continue;
    const meta=persistent?b.pagination[key]:null;
    if(persistent&&(!meta||!Number.isInteger(meta.match_count)||meta.offset!==offset||meta.returned_count!==rows.length||rows.length>50))throw Error('pagination');
    const h=node('h3',label+' ('+(meta?meta.match_count:rows.length)+')',out);
    if(!rows.length){node('p',meta&&meta.match_count>0?'Tidak ada baris pada halaman hasil ini.':'Tidak ditemukan pada cakupan yang dibaca.',out);continue;}
    const columns=Object.keys(fields).filter(k=>rows.some(row=>row[k]!==undefined));
    if(meta)node('p','Menampilkan '+(offset+1)+'–'+(offset+rows.length)+' dari '+meta.match_count+' kandidat.',out);
    const scroller=node('div',null,out);scroller.style.overflowX='auto';scroller.style.maxHeight='32rem';scroller.style.overflowY='auto';scroller.setAttribute('role','region');scroller.setAttribute('aria-label',label);scroller.tabIndex=0;
    const table=node('table',null,scroller);table.className='pi-table';
    const head=node('tr',null,node('thead',null,table));for(const k of columns)node('th',fields[k],head);
    const body=node('tbody',null,table);let rowOffset=0;
    const more=node('button','Tampilkan baris berikutnya',out);more.type='button';
    function append(){for(const row of rows.slice(rowOffset,rowOffset+50)){const tr=node('tr',null,body);for(const k of columns){
      const td=node('td',null,tr);
      if(k==='role'&&['TARGET','PAGU'].includes(row[k]))td.textContent=row[k]==='TARGET'?'Target':'Pagu';
      else if(k==='page'&&independent&&Number.isInteger(row.page)&&row.page>=1&&row.page<=b.physical_pages&&typeof row.locator==='string'&&row.locator.startsWith('pdf#page='+row.page+'/')){
       const a=node('a','Halaman '+row.page,td);a.href='/api/document-evidence/'+archive+'/original#page='+row.page;a.target='_blank';a.rel='noopener';a.title='Jika PDF diunduh, buka halaman fisik '+row.page;
      }else td.textContent=String(row[k]??'—');
    }}rowOffset+=50;more.hidden=rowOffset>=rows.length;}
    more.addEventListener('click',append);append();
   }
   if(persistent){
    const nav=node('div',null,out);const prev=node('button','Hasil sebelumnya',nav);prev.type='button';prev.disabled=offset===0;
    prev.addEventListener('click',()=>{offset=Math.max(0,offset-50);void load(false);});
    const next=node('button','Hasil berikutnya',nav);next.type='button';next.disabled=!Object.values(b.pagination).some(x=>Number.isInteger(x.next_offset));
    next.addEventListener('click',()=>{offset+=50;void load(false);});
    const refresh=node('button','Muat checkpoint terbaru',nav);refresh.type='button';refresh.addEventListener('click',()=>void load(true));
    const a=node('a','Unduh katalog kandidat tersimpan',out);a.href=independent?'/api/document-evidence/'+archive+'/result':'/api/document-evidence/pdf-jobs/'+job+'/segmented-catalogue?download=1';
    if(independent){const original=node('a','Buka PDF asli',out);original.href='/api/document-evidence/'+archive+'/original';}
   }else{const a=node('a','Buka PDF asli',out);a.href='/api/document-evidence/'+bundle+'/original';a.target='_blank';a.rel='noopener';}
  }catch{if(g===generation){out.replaceChildren();status.textContent=persistent?'Indeks belum lengkap, snapshot berubah, atau pemeriksaan integritas gagal. Muat checkpoint terbaru setelah indeks siap.':'Bukti dokumen belum tersedia. Periksa sesi atau arsip yang dipilih.';if(persistent){const retry=node('button','Muat checkpoint terbaru',out);retry.type='button';retry.addEventListener('click',()=>void load(true));}}}
 }
 view.addEventListener('change',()=>void load(true));void load();
});
