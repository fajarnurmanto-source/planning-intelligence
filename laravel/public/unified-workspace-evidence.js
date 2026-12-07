/* Present selected document evidence, not a new case or an official comparison. */
document.addEventListener('DOMContentLoaded',()=>{
 const bundle=new URLSearchParams(location.search).get('bundle');
 const panel=document.getElementById('pi-unified-workspace');if(!panel||!/^[A-F0-9]{64}$/.test(bundle||''))return;
 panel.hidden=false;
 const status=document.getElementById('pi-unified-workspace-status'),view=document.getElementById('pi-unified-workspace-view'),out=document.getElementById('pi-unified-workspace-result');
 const selected=new URLSearchParams(location.search).get('workspace');if([...view.options].some(o=>o.value===selected))view.value=selected;
 const labels={targets_and_pagu:'Target dan pagu',nomenclature:'Nomenklatur',accounts_and_amendments:'Rekening dan perubahan anggaran',planned_targets:'Target rencana',budget_candidates:'Anggaran',reported_performance:'Indikator kinerja dalam dokumen'};
 const fields={code:'Kode',year:'Tahun',role:'Jenis',indicator:'Indikator',label:'Uraian',unit:'Satuan',raw:'Nilai asli',amount:'Anggaran',subactivity:'Subkegiatan',before:'Sebelum',after:'Sesudah',change:'Perubahan',percent:'Persentase',page:'Halaman',locator:'Lokasi bukti'};
 const node=(tag,txt,parent)=>{const n=document.createElement(tag);if(txt!==null)n.textContent=txt;parent.append(n);return n;};
 let generation=0;
 async function load(){
  const g=++generation;out.replaceChildren();status.textContent='Memuat hasil pembacaan tersimpan…';
  try{
   const r=await fetch('/api/document-evidence/workspace?'+new URLSearchParams({bundle,workspace:view.value}),{credentials:'same-origin',headers:{Accept:'application/json'}});
   if(!r.ok)throw Error('read');const b=await r.json();if(g!==generation)return;
   if(b.schema!=='PI_UNIFIED_WORKSPACE_EVIDENCE_V1'||b.bundle_id!==bundle||b.workspace!==view.value)throw Error('schema');
   status.textContent=b.document_id+' · '+b.selected_pages.length+'/'+b.physical_pages+' halaman dibaca. Data sumber, bukan kesimpulan hukum atau evaluasi.';
   if(b.table_holds?.length){const w=node('p','Struktur tabel pada halaman '+[...new Set(b.table_holds.map(x=>x.page))].join(', ')+' perlu ditelaah; informasi literal disimpan tetapi tabel tersebut tidak digunakan dalam kandidat relasi atau perhitungan.',out);w.setAttribute('role','status');}
   if(b.data.identity){const i=b.data.identity;node('h3','Identitas regulasi',out);if(!i.headings.length)node('p','Identitas regulasi belum ditemukan pada cakupan dokumen ini.',out);else for(const h of i.headings)node('p',h.instrument+' '+h.issuer_text+' Nomor '+h.number+' Tahun '+h.instrument_year+' (halaman '+h.page+')',out);}
   if(b.data.comparison_state)node('p','Belum tersedia hubungan rencana–realisasi atau lintas domain yang terverifikasi. Nilai ditampilkan terpisah, tanpa perhitungan capaian otomatis.',out);
   for(const [key,label] of Object.entries(labels)){
    const rows=b.data[key];if(!Array.isArray(rows))continue;
    const h=node('h3',label+' ('+rows.length+')',out);
    if(!rows.length){node('p','Tidak ditemukan pada cakupan yang dibaca.',out);continue;}
    const columns=Object.keys(fields).filter(k=>rows.some(row=>row[k]!==undefined));
    const scroller=node('div',null,out);scroller.style.overflowX='auto';
    const table=node('table',null,scroller);table.className='pi-table';
    const head=node('tr',null,node('thead',null,table));for(const k of columns)node('th',fields[k],head);
    const body=node('tbody',null,table);let offset=0;
    const more=node('button','Tampilkan baris berikutnya',out);more.type='button';
    function append(){for(const row of rows.slice(offset,offset+50)){const tr=node('tr',null,body);for(const k of columns)node('td',String(row[k]??'—'),tr);}offset+=50;more.hidden=offset>=rows.length;}
    more.addEventListener('click',append);append();
   }
   const a=node('a','Buka PDF asli',out);a.href='/api/document-evidence/'+bundle+'/original';a.target='_blank';a.rel='noopener';
  }catch{if(g===generation)status.textContent='Bukti dokumen belum tersedia. Periksa sesi atau arsip yang dipilih.';}
 }
 view.addEventListener('change',load);load();
});
