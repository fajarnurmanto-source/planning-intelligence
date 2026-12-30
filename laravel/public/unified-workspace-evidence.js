/* Present selected document evidence, not a new case or an official comparison. */
document.addEventListener('DOMContentLoaded',()=>{
 const navLink=document.createElement('a');navLink.href='/annual-policy-workspace.html';navLink.textContent='Pedoman tahunan RKPD & APBD';navLink.style.cssText='display:block;padding:10px;margin:8px 0;color:#176b65;font-weight:600';
 const navHost=[...document.querySelectorAll('aside,nav')].find(x=>x.textContent.includes('Telaah perencanaan'));
 if(navHost)navHost.append(navLink);else (document.querySelector('main')||document.body).prepend(navLink);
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
 let generation=0,offset=0,pinned=null,filter={};
 // Filter the entire pinned planning candidate feed, not only visible rows.
 // No target/pagu association or numeric calculation is inferred.
 const filterPanel=node('form',null,panel);filterPanel.setAttribute('aria-label','Saring kandidat perencanaan');
 panel.insertBefore(filterPanel,out);
 const inputs={};
 for(const [key,label,placeholder] of [['indicator','Indikator','Contoh: Dokumen Perencanaan'],['code','Kode subkegiatan','2.11.01.2.01.0001'],['year','Tahun','2026']]){
  const field=node('label',label+' ',filterPanel);const input=node('input',null,field);input.name='planning_'+key;input.placeholder=placeholder;input.maxLength=key==='indicator'?120:key==='code'?18:4;inputs[key]=input;
 }
 const roleLabel=node('label','Jenis ',filterPanel),role=node('select',null,roleLabel);
 for(const [value,label] of [['','Semua'],['TARGET','Target'],['PAGU','Pagu']]){const o=node('option',label,role);o.value=value;}
 const apply=node('button','Saring kandidat',filterPanel);apply.type='submit';
 const clear=node('button','Hapus saringan',filterPanel);clear.type='button';
 const focusStatus=node('p','',filterPanel);focusStatus.setAttribute('role','status');
 function clearInputs(){for(const input of Object.values(inputs))input.value='';role.value='';}
 filterPanel.addEventListener('submit',event=>{
  event.preventDefault();const next={};
  for(const [key,input] of Object.entries(inputs))if(input.value.trim())next['planning_'+key]=input.value.trim();
  if(role.value)next.planning_role=role.value;
  if(next.planning_code&&!/^\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}$/.test(next.planning_code)){focusStatus.textContent='Masukkan kode subkegiatan lengkap.';return;}
  if(next.planning_year&&(!/^\d{4}$/.test(next.planning_year)||Number(next.planning_year)<1900||Number(next.planning_year)>2200)){focusStatus.textContent='Masukkan tahun 1900–2200.';return;}
  filter=next;focusStatus.textContent='Saringan hanya berlaku pada kandidat perencanaan.';void load(true);
 });
 clear.addEventListener('click',()=>{filter={};clearInputs();focusStatus.textContent='';void load(true);});
 function syncFilters(){filterPanel.hidden=!persistent||!['planning','control','evaluation','superior'].includes(view.value);}
 syncFilters();
 async function load(reset=true){
  if(reset){offset=0;pinned=null;}
  const g=++generation;delete out.dataset.workspace;delete out.dataset.httpStatus;out.replaceChildren();status.textContent='Memuat hasil pembacaan tersimpan…';
  try{
   const query=persistent?{...(independent?{archive}:{job}),workspace:view.value,offset:String(offset),limit:'50',...(pinned?{snapshot_sha256:pinned}:{}),...filter}:{bundle,workspace:view.value};
   const r=await fetch('/api/document-evidence/workspace?'+new URLSearchParams(query),{credentials:'same-origin',headers:{Accept:'application/json'}});
   if(g!==generation)return;
   out.dataset.httpStatus=String(r.status);
   if(r.status===429){
    const retry=r.headers.get('Retry-After')||'';
    const seconds=/^\d{1,3}$/.test(retry)?Number(retry):null;
    status.textContent='Batas permintaan telaah sementara tercapai.'+(seconds===null?' Coba kembali nanti.':' Coba kembali setelah '+seconds+' detik.');
    const button=node('button','Coba kembali',out);button.type='button';
    button.addEventListener('click',()=>void load(false));
    return;
   }
   if(!r.ok)throw Error('read');const b=await r.json();if(g!==generation)return;
   if(b.workspace!==view.value||b.numeric_admission!==0||b.production_admission!=='DENIED')throw Error('schema');
   if(persistent){
    if(b.schema!=='PI_PERSISTENT_WORKSPACE_EVIDENCE_V1'||(independent?b.archive_id!==archive:b.job_id!==job)||!/^[A-F0-9]{64}$/.test(b.snapshot_sha256||'')||!b.pagination||b.state!==(independent?'INDEPENDENT_SEGMENTED_EVIDENCE_CANDIDATES':'INDEXED_PREFIX_CANDIDATES_NOT_FINAL_ARCHIVE')||(pinned&&pinned!==b.snapshot_sha256))throw Error('schema');
    pinned=b.snapshot_sha256;
    status.textContent=b.document_id+' · '+b.completed_pages+'/'+b.physical_pages+' halaman terindeks. '+(independent?'Arsip segmented; kandidat bukti, bukan nilai resmi.':'Kandidat dari checkpoint; bukan arsip final atau nilai resmi.');
    if(b.identity_state==='DEFERRED_TO_ARCHIVED_IDENTITY_REVIEW')node('p','Telaah identitas regulasi dilakukan melalui arsip final. Identitas belum disimpulkan dari indeks ini.',out);
   }else{
    if(b.schema!=='PI_UNIFIED_WORKSPACE_EVIDENCE_V1'||b.bundle_id!==bundle)throw Error('schema');
    if(b.format&&b.format!=='pdf'){status.textContent=b.document_id+' - '+b.format.toUpperCase()+' - kandidat bukti';const a=node('a','Unduh dokumen asli',out);a.href='/api/document-evidence/'+bundle+'/original';for(const [key,rows] of Object.entries(b.data)){if(!Array.isArray(rows))continue;node('h3',labels[key]||key,out);if(!rows.length)node('p','Belum ada kandidat terikat.',out);for(const row of rows){const line=node('p',null,out);line.textContent=[row.indicator,row.role,row.year,row.raw,row.unit,row.locator].filter(x=>x!=null).join(' | ');}}out.dataset.workspace=b.workspace;return;}
    status.textContent=b.document_id+' · '+b.selected_pages.length+'/'+b.physical_pages+' halaman dibaca. Data sumber, bukan kesimpulan hukum atau evaluasi.';
   }
   if(b.table_holds?.length){const w=node('p','Struktur tabel pada halaman '+[...new Set(b.table_holds.map(x=>x.page))].join(', ')+' perlu ditelaah; informasi literal disimpan tetapi tabel tersebut tidak digunakan dalam kandidat relasi atau perhitungan.',out);w.setAttribute('role','status');}
   if(persistent&&b.selected_pages){node('p','Halaman yang dipilih: '+b.selected_pages.join(', ')+' dari '+b.physical_pages+' halaman fisik. Tidak ada inferensi untuk halaman di luar cakupan.',out);}
   if(independent&&b.table_holds?.length){
    for(const page of [...new Set(b.table_holds.map(h=>h.page))]){
     if(!Number.isInteger(page)||page<1||page>b.physical_pages)throw Error('hold page');
     const link=node('a','Unduh kandidat geometri native halaman '+page,out);
     link.href='/api/document-evidence/'+archive+'/native-grid?page='+page;link.target='_blank';link.rel='noopener';
     const trace=node('a','Unduh bukti tambahan jejak karakter halaman '+page,out);
     trace.href=link.href+'&trace=1';trace.target='_blank';trace.rel='noopener';
     const filled=node('a','Unduh kandidat garis vektor terisi halaman '+page,out);
     filled.href=link.href+'&filled_rules=1';filled.target='_blank';filled.rel='noopener';
    }
    node('p','Kandidat geometri tidak mengganti struktur arsip dan tidak mengesahkan relasi semantik atau angka.',out);
   }
   if(independent){
    const detail=node('details',null,out);node('summary','Telaah kandidat tabel tanpa garis',detail);
    node('p','Tentukan wilayah tabel dalam koordinat PDF (point, dari kiri atas halaman tanpa rotasi). Mode ini memakai keselarasan teks; keberadaan atau ketiadaan garis dan hubungan antarsel belum disahkan.',detail);
    const form=node('form',null,detail);form.setAttribute('aria-label','Pilih wilayah tabel tanpa garis');
    const inputs={};
    for(const [key,label,min,max,step] of [['page','Halaman',1,b.physical_pages,'1'],['x0','Kiri',0,20000,'0.01'],['y0','Atas',0,20000,'0.01'],['x1','Kanan',0,20000,'0.01'],['y1','Bawah',0,20000,'0.01']]){
     const l=node('label',label+' ',form),input=node('input',null,l);input.type='number';input.required=true;input.min=String(min);input.max=String(max);input.step=step;inputs[key]=input;
    }
    const button=node('button','Unduh kandidat wilayah terpilih',form);button.type='submit';
    const message=node('p','',detail);message.setAttribute('role','status');
    form.addEventListener('submit',event=>{
     event.preventDefault();const v=Object.fromEntries(Object.entries(inputs).map(([k,input])=>[k,Number(input.value)]));
     if(!Number.isInteger(v.page)||v.page<1||v.page>b.physical_pages||Object.entries(inputs).some(([k,input])=>!input.value.trim()||!Number.isFinite(v[k])||v[k]<Number(input.min)||v[k]>Number(input.max))||v.x0>=v.x1||v.y0>=v.y1||(Array.isArray(b.selected_pages)&&!b.selected_pages.includes(v.page))){message.textContent='Halaman atau koordinat wilayah di luar cakupan.';return;}
     const q=new URLSearchParams({page:String(v.page)});for(const x of [v.x0,v.y0,v.x1,v.y1])q.append('clip[]',String(x));
     message.replaceChildren();
     const link=node('a','Buka hasil kandidat JSON untuk wilayah ini',message);link.href='/api/document-evidence/'+archive+'/native-grid?'+q;link.target='_blank';link.rel='noopener';
     const gutter=node('a','Buka kandidat alternatif whitespace gutter',message);gutter.href=link.href+'&gutters=1';gutter.target='_blank';gutter.rel='noopener';
      node('p','Arsip asli tidak diganti. Periksa hasil HOLD apabila wilayah atau engine tidak memenuhi syarat.',message);
    });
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
   if(independent&&['fiscal','superior','control'].includes(view.value)){
    const detail=node('details',null,out);node('summary','Periksa subtotal tabel yang dipilih',detail);
    node('p','Pilih nomor halaman fisik, blok tabel, baris komponen pertama dan terakhir, serta kolom nominal. Baris subtotal harus tepat sesudah komponen terakhir. Hasil hanya pemeriksaan aritmetika literal.',detail);
    const form=node('form',null,detail);form.setAttribute('aria-label','Pemeriksaan subtotal terpilih');
    const values={};
    for(const [key,label,min,max] of [['page','Halaman',1,b.physical_pages],['block','Blok tabel',1,99999],['first','Baris pertama',1,9999],['last','Baris terakhir',1,9999],['column','Kolom nominal',2,200]]){
     const l=node('label',label+' ',form),input=node('input',null,l);input.type='number';input.min=String(min);input.max=String(max);input.required=true;input.step='1';values[key]=input;
    }
    const submit=node('button','Periksa subtotal',form);submit.type='submit';
    const result=node('section',null,detail);result.setAttribute('role','status');
    form.addEventListener('submit',async event=>{
     event.preventDefault();const v=Object.fromEntries(Object.entries(values).map(([k,input])=>[k,Number(input.value)]));
     if(Object.entries(values).some(([k,input])=>!Number.isInteger(v[k])||v[k]<Number(input.min)||v[k]>Number(input.max))||v.last<v.first||v.last-v.first>199){result.textContent='Periksa rentang baris dan nomor kolom.';return;}
     const table='pdf#page='+v.page+'/block='+v.block;result.textContent='Memeriksa bukti subtotal…';submit.disabled=true;
     try{
      const q=new URLSearchParams({snapshot_sha256:b.snapshot_sha256,table,first:String(v.first),last:String(v.last),column:String(v.column)});
      const response=await fetch('/api/document-evidence/'+archive+'/subtotal-review?'+q,{credentials:'same-origin',headers:{Accept:'application/json'}});
      if(g!==generation)return;if(!response.ok)throw Error('subtotal unavailable');
      const x=await response.json();if(g!==generation)return;
      if(x.schema!=='PI_ARCHIVED_SUBTOTAL_REVIEW_V1'||x.archive_id!==archive||x.snapshot_sha256!==b.snapshot_sha256||x.table_locator!==table||x.numeric_admission!==0||x.production_admission!=='DENIED'||x.hierarchy_complete!=='NOT_ESTABLISHED'||x.unit_verified!==false||!Array.isArray(x.components)||x.components.length>200)throw Error('subtotal contract');
      result.replaceChildren();
      const states={SELECTED_SUBTOTAL_ARITHMETIC_MATCH_REVIEW_REQUIRED:'Jumlah komponen cocok secara aritmetika',SELECTED_SUBTOTAL_ARITHMETIC_DIFFERENCE_REVIEW_REQUIRED:'Jumlah komponen berbeda secara aritmetika',SUBTOTAL_COMPONENT_REVIEW_REQUIRED:'Bukti subtotal belum memadai'};
      if(!Object.hasOwn(states,x.state))throw Error('subtotal state');
      node('p',states[x.state]+'. Kelengkapan hierarki dan satuan belum terverifikasi; bukan pengesahan anggaran.',result);
      for(const item of x.components)node('p',item.locator+' · '+item.label+' · '+item.raw,result);
      if(x.subtotal){
       node('p','Subtotal literal: '+x.subtotal.raw,result);
       // Display integer hundredths exactly, without floating point conversion.
       const decimal=n=>{if(typeof n!=='string'||!/^-?\d{1,18}$/.test(n))throw Error('subtotal range');const s=n.replace(/^-/,'').padStart(3,'0');return(n.startsWith('-')?'-':'')+s.slice(0,-2).replace(/\B(?=(\d{3})+(?!\d))/g,'.')+','+s.slice(-2);};
       node('p','Jumlah terpilih: '+decimal(x.computed_minor_units_decimal_string)+' · Selisih subtotal dikurangi jumlah: '+decimal(x.difference_minor_units_decimal_string),result);
      }
      const link=node('a','Periksa PDF asli halaman '+v.page,result);link.href='/api/document-evidence/'+archive+'/original#page='+v.page;link.target='_blank';link.rel='noopener';
     }catch{if(g===generation)result.textContent='Pemeriksaan subtotal tidak tersedia atau integritas/cakupan belum memadai.';}
     finally{submit.disabled=false;}
    });
   }
   if(persistent&&Object.keys(filter).length)node('p','Saringan aktif: '+Object.values(filter).join(' · ')+'. Jumlah kandidat perencanaan mengikuti saringan; domain lain tidak disaring.',out);
   if(persistent&&b.source_definition_catalogue){
    const dc=b.source_definition_catalogue;
    if(dc.scope!=='RETAINED_REFERENCE_REGISTRY_ONLY_NOT_INDEXED_PAGE_EVIDENCE'||dc.numeric_admission!==0||dc.production_admission!=='DENIED'||!Array.isArray(dc.receipts))throw Error('source definition catalogue');
    if(dc.state==='SOURCE_PINNED_DEFINITION_RECEIPTS_AVAILABLE'){
     const section=node('details',null,out);node('summary','Definisi operasional dan formula pada dokumen asli',section);
     node('p','Referensi teruji pada hash dokumen yang sama; tidak menambah halaman terindeks atau mengesahkan penerapan pengukuran.',section);
     for(const receipt of dc.receipts){
      if(receipt.schema!=='PI_SELECTED_INDICATOR_DEFINITION_FORMULA_RECEIPT_V1'||receipt.source_sha256!==b.source_sha256||receipt.physical_pages!==b.physical_pages||!Number.isInteger(receipt.page)||receipt.page<1||receipt.page>b.physical_pages||receipt.indicator_identity!=='NOT_ESTABLISHED'||receipt.numeric_admission!==0||receipt.production_admission!=='DENIED'||!Array.isArray(receipt.observations))throw Error('source definition receipt');
      for(const v of receipt.observations){
       if(v.state!=='EXACT_SELECTED_DEFINITION_FORMULA_CELL_SCOPE'||v.measurement_applicability!=='NOT_ESTABLISHED'||v.indicator_identity!=='NOT_ESTABLISHED'||typeof v.indicator?.literal!=='string'||typeof v.definition?.literal!=='string'||typeof v.formula?.literal!=='string')throw Error('source definition observation');
       node('h4',v.indicator.literal,section);node('p','Definisi: '+v.definition.literal,section);node('p','Formula: '+v.formula.literal,section);
       node('p','Halaman fisik '+receipt.page+' · referensi registry, bukan hasil tambahan pengindeksan.',section);
       if(independent){const link=node('a','Periksa PDF asli halaman '+receipt.page,section);link.href='/api/document-evidence/'+archive+'/original#page='+receipt.page;link.target='_blank';link.rel='noopener';}
      }
     }
    }else if(!['NO_SOURCE_PINNED_DEFINITION_RECEIPTS','LOCAL_REFERENCE_UNAVAILABLE'].includes(dc.state)||dc.receipts.length)throw Error('source definition catalogue state');
   }
   if(persistent&&b.source_row_review){
    const review=b.source_row_review;
    if(review.schema!=='PI_PLANNING_SOURCE_ROW_REVIEW_V1'||review.locator!==filter.planning_locator||review.numeric_admission!==0||review.production_admission!=='DENIED'||review.semantic_verification!=='NOT_PERFORMED'||!Array.isArray(review.cells)||review.cells.length>200||!Array.isArray(review.checks)||review.checks.length>50)throw Error('row review');
    const section=node('section',null,out);section.setAttribute('aria-label','Telaah literal baris sumber');
    node('h3','Telaah baris sumber · halaman '+review.page,section);
    node('p','Pemeriksaan terhadap baris hasil ekstraksi yang tersimpan, bukan verifikasi visual PDF atau pengesahan hubungan indikator dan anggaran.',section);
    if(review.state==='ROW_SIZE_REVIEW_REQUIRED')node('p','Baris terlalu besar untuk paparan ini; periksa dokumen asli.',section);
    else if(review.state==='LITERAL_ROW_REVIEW_ONLY'){
     const matching=review.checks.filter(c=>c.literal_state==='MATCH_PINNED_ROW_CELL').length;
     node('p',matching+' dari '+review.checks.length+' kandidat pada hasil ini cocok dengan sel literal tersimpan.',section);
     const codes=review.checks.filter(c=>c.code_state==='CODE_CONTEXT_REVIEW_REQUIRED').length;
     if(codes)node('p','Kode subkegiatan tidak terbaca langsung pada baris untuk '+codes+' kandidat; konteks perlu diperiksa.',section);
     const reconstructed=review.checks.filter(c=>c.code_origin==='RECONSTRUCTED_CELL_ORIGIN_UNVERIFIED').length;
     if(reconstructed)node('p',reconstructed+' kandidat memiliki kode dalam grid hasil rekonstruksi tanpa jangkar sel pada baris ini; periksa kemungkinan sel gabungan pada PDF asli.',section);
     const uncertain=review.checks.filter(c=>c.indicator_origin==='ORIGIN_UNVERIFIED'||c.value_origin==='ORIGIN_UNVERIFIED').length;
     if(uncertain)node('p',uncertain+' kandidat memiliki asal sel indikator atau nilai yang belum terverifikasi.',section);
     const lineage=review.code_lineage;
     if(lineage){
      const lineageLabels={CURRENT_ENGINE_ANCHOR:'Jangkar kode pada baris ini',ENGINE_MERGED_SPAN_ANCHOR_CANDIDATE:'Kandidat jangkar kode sel gabungan',PRIOR_SAME_CHAIN_ANCHOR_CANDIDATE:'Kandidat jangkar kode sebelumnya dalam rantai tabel',PRIOR_CODE_ANCHOR_NOT_ESTABLISHED:'Jangkar kode sebelumnya belum ditemukan dalam batas penelusuran'};
      if(!Object.hasOwn(lineageLabels,lineage.state))throw Error('code lineage');
      const ref=lineage.reference;
      const info=node('p',lineageLabels[lineage.state],section);
      if(ref&&Number.isInteger(ref.page)&&ref.page>=1&&ref.page<=b.physical_pages&&typeof ref.locator==='string'&&ref.locator.startsWith('pdf#page='+ref.page+'/')){
       info.textContent+=' · '+ref.locator+'. Ini bukti ekstraksi, bukan verifikasi visual atau semantik.';
       if(independent){const a=node('a','Periksa PDF halaman asal kode '+ref.page,section);a.href='/api/document-evidence/'+archive+'/original#page='+ref.page;a.target='_blank';a.rel='noopener';}
      }
     }
     if(Array.isArray(review.header_checks)){
      if(review.header_checks.length!==review.checks.length)throw Error('header check count');
      const header=node('details',null,section);node('summary','Telusuri sumber tahun dan jenis nilai',header);
      const states={MATCH_CURRENT_TABLE_HEADER_CANDIDATE:'Kandidat cocok dengan header tabel ini',MATCH_PRIOR_SAME_CHAIN_HEADER_CANDIDATE:'Kandidat cocok dengan header tabel sebelumnya',HEADER_CONFLICT_REVIEW_REQUIRED:'Header bertentangan atau posisi perlu ditelaah',HEADER_PAIR_NOT_ESTABLISHED:'Pasangan header belum ditemukan'};
      node('p','Label pada grid ekstraksi, bukan verifikasi geometri asli. Hubungan indikator dan pagu tetap belum terverifikasi.',header);
      for(const check of review.header_checks){
       if(!Object.hasOwn(states,check.state)||check.semantic_relation!=='NOT_VERIFIED')throw Error('header state');
       const item=node('p','Kolom '+check.column+' · '+check.year+' · '+check.role+' — '+states[check.state],header);
       const binding=check.header_binding;
       if(binding?.state==='HEADER_CORRECTION_CANDIDATE')node('span',' · Usulan koreksi: '+binding.year+' / '+binding.role+' (belum diterapkan pada arsip).',item);
       else if(binding?.state==='HEADER_BINDING_REVIEW_REQUIRED')node('span',' · Belum ada pasangan header yang cukup konsisten untuk usulan.',item);
       const refs=[['Kandidat label tahun',check.year_reference],['Kandidat label jenis nilai',check.role_reference]];
       if(check.state==='HEADER_CONFLICT_REVIEW_REQUIRED'){
        refs.push(['Sel yang dipakai parser sebagai tahun',check.selected_year_reference],['Sel yang dipakai parser sebagai jenis nilai',check.selected_role_reference]);
       }
       for(const [label,ref] of refs){
        if(!ref)continue;
        if(!Number.isInteger(ref.page)||ref.page<1||ref.page>b.physical_pages||typeof ref.locator!=='string'||!ref.locator.startsWith('pdf#page='+ref.page+'/'))throw Error('header reference');
        node('span',' · '+label+' '+ref.value+' ('+ref.locator+') ',item);
        if(independent){const a=node('a','PDF halaman '+ref.page,item);a.href='/api/document-evidence/'+archive+'/original#page='+ref.page;a.target='_blank';a.rel='noopener';}
       }
      }
     }
     if(Array.isArray(review.object_checks)){
      if(review.object_checks.length!==review.checks.length)throw Error('object review count');
      const objects=node('details',null,section);node('summary','Telaah komponen objek perencanaan',objects);
      node('p','Kode berjenjang adalah awalan leksikal, bukan keanggotaan nomenklatur yang disahkan. Satuan indikator tidak otomatis berlaku untuk pagu.',objects);
      const holds={CODE_EVIDENCE_REQUIRED:'bukti kode',INDICATOR_ORIGIN_REQUIRED:'asal indikator',VALUE_ORIGIN_REQUIRED:'asal nilai',HEADER_EVIDENCE_REQUIRED:'bukti header',HEADER_CORRECTION_REVIEW_REQUIRED:'telaah koreksi header',BUDGET_ATTRIBUTION_NOT_VERIFIED:'atribusi pagu',UNIT_EVIDENCE_REQUIRED:'bukti satuan'};
      const temporalShown=new Set();
      for(const o of review.object_checks){
       if(o.numeric_admission!==0||o.production_admission!=='DENIED'||o.semantic_relation!=='NOT_VERIFIED'||!Array.isArray(o.holds))throw Error('object review');
       const line=node('p','Kolom '+o.column+' · '+o.code+' · '+o.historical_role+' · '+o.raw,objects);
       if(o.unit_state==='INDICATOR_SUFFIX_MATCH_CANDIDATE')node('span',' · Satuan literal: '+o.literal_indicator_unit,line);
       if(o.hierarchy)node('span',' · Awalan program '+o.hierarchy.program_prefix+' / kegiatan '+o.hierarchy.activity_prefix,line);
       const n=o.nomenclature_review;
       if(n){
        if(n.numeric_admission!==0||n.production_admission!=='DENIED')throw Error('nomenclature review');
        const states={EXACT_LOCAL_OBSERVATION:'Observasi lokal pada tahun target',PARENT_PREFIX_CANDIDATE:'Kandidat awalan kode saja',PREFIX_DERIVED_REVIEW_REQUIRED:'Awalan kode perlu telaah',YEAR_SCOPE_REVIEW_REQUIRED:'Tidak ada observasi pada tahun target',VERSION_SCOPE_REVIEW_REQUIRED:'Versi ganda perlu telaah',ABSTAIN_UNMAPPED:'Kode belum dipetakan',ABSTAIN_UNRESOLVED_CODE_OR_HEADER:'Kode atau header belum cukup',LOCAL_REFERENCE_UNAVAILABLE:'Referensi lokal tidak tersedia'};
        if(!Object.hasOwn(states,n.state))throw Error('nomenclature state');
        node('span',' · Nomenklatur: '+states[n.state],line);
        if(n.match)node('span',' · '+n.match.code+' '+n.match.label+' ('+n.match.version+'); '+(n.source_bytes_pinned?'hash sumber tercatat':'hash sumber belum tersedia'),line);
        if(n.registry_snapshot_date)node('span',' · Registri lokal '+n.registry_snapshot_date+'; bukan bukti keberlakuan hukum atau identitas dokumen.',line);
        const hierarchy=n.selected_official_hierarchy_review;
        if(hierarchy){
         if(hierarchy.effective_version_selected!==false||hierarchy.hierarchy_membership!=='NOT_VERIFIED'||hierarchy.legal_applicability!=='NOT_ASSESSED'||hierarchy.numeric_admission!==0||hierarchy.production_admission!=='DENIED'||!Array.isArray(hierarchy.observations)||hierarchy.observations.length>3)throw Error('official hierarchy review');
         if(hierarchy.observations.length){
          const panel=node('details',null,objects);node('summary','Bukti hierarki resmi terpilih — '+hierarchy.instrument_id,panel);
          for(const h of hierarchy.observations){
           if(h.state!=='EXACT_DUAL_PARSER_SELECTED_ROW'||!Array.isArray(h.cells)||!h.cells.length||!Number.isInteger(h.page)||!Number.isInteger(h.row))throw Error('official hierarchy reference');
           node('p',h.code+' · '+h.cells[h.cells.length-1].literal+' · Halaman '+h.page+', baris '+h.row,panel);
          }
          if(hierarchy.source_url==='https://rkpd.salatiga.go.id/wp-content/uploads/2024/10/Kepmendagri-No-900.1.15.5-3406-Tahun-2024_476_1.pdf'){
           const link=node('a','Lihat dokumen sumber resmi',panel);link.href=hierarchy.source_url+'#page='+hierarchy.observations[0].page;link.target='_blank';link.rel='noopener';
          }
          node('p','Bukti literal hierarki; versi efektif pada tahun tujuan dan keanggotaan hierarki belum disahkan.',panel);
         }
        }
        const vi=n.official_version_discovery;
        if(vi?.instrument_count){
         if(vi.effective_version_selected!==false)throw Error('version discovery');
         node('span',' · Inventaris '+vi.instrument_count+' instrumen; '+vi.pdf_pinned_count+' sumber PDF terikat hash pada cakupan pilihan; '+(vi.observed_pdf_count??vi.pdf_pinned_count)+' sumber PDF telah teramati (termasuk receipt akuisisi sementara); versi teramati terakhir '+vi.latest_observed_number+' Tahun '+vi.latest_observed_document_year+' (bukan pemilihan versi berlaku).',line);
         const tr=vi.temporal_clause_review;
         if(tr&&!temporalShown.has(o.year??o.column)){
          if(tr.effective_version_selected!==false||tr.legal_applicability!=='NOT_ASSESSED'||tr.effective_date!==null||tr.applicable_planning_periods!==null||tr.numeric_admission!==0||tr.production_admission!=='DENIED'||!Array.isArray(tr.items)||tr.items.length>120)throw Error('temporal clause review');
          temporalShown.add(o.year??o.column);
          const panel=node('details',null,objects);node('summary','Telaah konteks waktu regulasi — '+tr.items.length+' kandidat OCR',panel);
          node('p','Tahun penyusunan anggaran, tahun laporan, dan tanggal mulai berlaku tidak sama. Tidak ada versi berlaku yang dipilih.',panel);
          const roleLabels={EFFECTIVE_DATE_CLAUSE_HINT:'Petunjuk mulai berlaku',BUDGET_PREPARATION_HINT:'Petunjuk penyusunan anggaran',REPORTING_COMPARABILITY_HINT:'Petunjuk pelaporan/keterbandingan',CONTEXT_REVIEW_REQUIRED:'Konteks perlu telaah'};
          for(const c of tr.items){
           if(c.state!=='OCR_LITERAL_REVIEW_REQUIRED'||!Array.isArray(c.role_hints)||!c.role_hints.every(k=>Object.hasOwn(roleLabels,k))||!Array.isArray(c.year_mentions)||!/^[A-F0-9]{64}$/.test(c.source_sha256)||!Number.isInteger(c.page)||!Number.isInteger(c.line_start)||!Number.isInteger(c.line_end))throw Error('temporal clause item');
           node('p',c.instrument_id+' · Halaman '+c.page+' · Baris '+c.line_start+'–'+c.line_end+' · '+c.role_hints.map(k=>roleLabels[k]).join('; ')+' · '+(c.year_mentions.length?'Tahun disebut: '+c.year_mentions.join(', '):'Tidak ada tahun eksplisit')+(c.requested_year_mentioned?' · Tahun target disebut, bukan bukti berlaku':'')+' · '+c.literal+' · SHA-256 '+c.source_sha256,panel);
          }
         }
        }
       }
       const def=o.definition_review;
       if(def){
        if(def.schema!=='PI_PINNED_INDICATOR_DEFINITION_REVIEW_V1'||def.indicator_identity!=='NOT_ESTABLISHED'||def.measurement_applicability!=='NOT_ESTABLISHED'||def.numeric_admission!==0||def.production_admission!=='DENIED'||!Array.isArray(def.matches))throw Error('definition review');
        if(def.state==='UNIQUE_PINNED_DEFINITION_FORMULA_CANDIDATE'){
         if(def.matches.length!==1)throw Error('definition match');
         const m=def.matches[0],v=m.observation;
         if(m.source_sha256!==b.source_sha256||!Number.isInteger(m.page)||m.page<1||m.page>b.physical_pages||v?.state!=='EXACT_SELECTED_DEFINITION_FORMULA_CELL_SCOPE'||v?.indicator_identity!=='NOT_ESTABLISHED'||v?.measurement_applicability!=='NOT_ESTABLISHED')throw Error('definition source scope');
         for(const k of ['indicator','definition','formula']){
          const c=v[k];if(typeof c?.literal!=='string'||!/^[A-F0-9]{64}$/.test(c.literal_sha256)||!Number.isInteger(c.row)||!Number.isInteger(c.column))throw Error('definition cell');
         }
         const details=node('details',null,line);node('summary','Definisi dan formula pada sumber asli · halaman '+m.page,details);
         node('p','Indikator: '+v.indicator.literal,details);
         node('p','Definisi: '+v.definition.literal,details);
         node('p','Formula: '+v.formula.literal,details);
         node('p','Kecocokan label dan hash sumber saja; penerapan pengukuran dan identitas lintas dokumen belum disahkan.',details);
        }else if(def.state==='NO_PINNED_DEFINITION_FORMULA_MATCH'&&!def.matches.length)node('span',' · Definisi/formula terikat sumber belum ditemukan.',line);
        else if(def.state==='LOCAL_REFERENCE_UNAVAILABLE'&&!def.matches.length)node('span',' · Referensi definisi tidak tersedia.',line);
        else if(def.state==='AMBIGUOUS_PINNED_DEFINITION_CANDIDATES'&&def.matches.length>1)node('span',' · Definisi ambigu; perlu telaah.',line);
        else throw Error('definition state');
       }
       const ar=o.artifact_review;
       if(ar){
        if(ar.numeric_comparison!=='BLOCKED'||ar.production_admission!=='DENIED'||!Array.isArray(ar.comparisons))throw Error('artifact review');
        if(ar.source_match)node('span',' · Referensi literal arsip cocok dengan observasi '+ar.source_match.observation_id,line);
        if(ar.status==='SCOPED_ARTIFACT_COMPARISON_REVIEW_REQUIRED')for(const pair of ar.comparisons){
         const desc=pair.status==='TARGET_LITERAL_DIFFERENCE_REVIEW_REQUIRED'?'Literal target berbeda':pair.status==='SAME_TARGET_LITERAL_REVIEW_REQUIRED'?'Literal target sama':'Ruang lingkup atau versi perlu telaah';
         node('span',' · '+desc+' pada '+pair.year+'; bukan putusan kesinambungan atau kontradiksi.',line);
         for(const obs of pair.observations??[]){
          const e=obs.selected_literal_evidence??obs.selected_region_evidence;
          const scope=obs.selected_region_evidence?'hash + wilayah pilihan; header dirujuk manual':e?'hash + literal terpilih':'observasi visual belum terikat hash';
          node('span',' · '+obs.artifact_type+': '+obs.selected_period.target_literal+' '+obs.unit+' ('+obs.locator+'; tahap '+obs.artifact_stage+'; '+scope+')',line);
          const rel=obs.stated_artifact_relation_evidence;
          if(rel){
           if(rel.schema!=='PI_STATED_PLANNING_ARTIFACT_RELATION_RECEIPT_V1'||rel.source_sha256!==obs.selected_region_evidence?.source_sha256||rel.stated_artifact_relation!=='RENSTRA_AND_RKPD_REFERENCES_OBSERVED'||rel.version_warning!=='UNFILLED_DOCUMENT_FIELDS_OBSERVED'||rel.referenced_artifact_bytes_identity!=='NOT_ESTABLISHED'||rel.numeric_admission!==0||rel.production_admission!=='DENIED'||!Array.isArray(rel.references)||rel.references.length!==4)throw Error('stated relation evidence');
           const note=node('span',' · Renja menyebut Renstra dan RKPD (halaman 81); isian tanggal pengantar belum lengkap (halaman 3). Identitas versi dan dokumen rujukan belum disahkan. ',line);
           if(rel.source==='https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf'){
            const link=node('a','Buka rujukan',note);link.href=rel.source+'#page=81';link.target='_blank';link.rel='noopener';
           }
          }
          const legal=obs.legal_annex_literal_evidence;
          if(legal){
           if(legal.state!=='DUAL_PARSER_SELECTED_LITERAL_MATCH'||legal.code_year_binding!=='NOT_ESTABLISHED'||legal.legal_adoption!=='NOT_ASSESSED'||legal.numeric_admission!==0||legal.production_admission!=='DENIED'||!Number.isInteger(legal.page)||legal.page<1||legal.page>10000)throw Error('legal annex review');
           const note=node('span',' · Lampiran penetapan: literal '+legal.literal+' pada halaman '+legal.page+'; pengikatan tahun/kode belum disahkan. ',line);
           const cp=legal.cell_parity_supplement;
           if(cp){
            if(cp.schema!=='PI_LEGAL_TARGET_CELL_PARITY_SUPPLEMENT_V1'||cp.source_sha256!==legal.source_sha256||cp.numeric_admission!==0||cp.production_admission!=='DENIED'||cp.header_binding!=='NOT_ESTABLISHED'||cp.full_table_partition!=='NOT_ESTABLISHED'||cp.semantic_identity!=='NOT_ESTABLISHED'||!Array.isArray(cp.pages)||cp.pages.length!==5)throw Error('legal cell parity scope');
            let count=0;
            for(const p of cp.pages){
             const q=p.cell_parity;
             if(!Number.isInteger(p.page)||p.original_state!=='TABLE_SCOPE_HOLD'||!q||!Number.isInteger(q.reference_cells)||q.reference_cells<1||q.exact_geometry_and_literal!==q.reference_cells||q.geometry_only!==0||q.unmatched!==0||q.ambiguous!==0)throw Error('legal cell parity item');
             count+=q.reference_cells;
            }
            if(cp.totals?.refs!==count||cp.totals?.exact!==count)throw Error('legal cell parity totals');
            node('span',' · Bukti sel lampiran: '+count+'/'+count+' sel referensi cocok pada '+cp.pages.length+' halaman ('+cp.pages.map(p=>p.page).join(', ')+'). Pembagian baris dan pengikatan header masih perlu telaah.',note);
           }
           if(legal.source_url==='https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf'){
            const link=node('a','Buka sumber',note);link.href=legal.source_url+'#page='+legal.page;link.target='_blank';link.rel='noopener';
           }
          }
         }
        }
        else if(ar.status==='ABSTAIN_NO_PINNED_TARGET_MATCH')node('span',' · Belum ada observasi lintas dokumen dengan kecocokan sumber literal terikat.',line);
       }
       node('span',o.holds.length?' · Perlu telaah: '+o.holds.map(h=>holds[h]??h).join(', '):' · Komponen bukti tersedia; hubungan belum disahkan.',line);
       if(independent&&!o.holds.length&&o.header_binding?.role==='TARGET'){
        const selectButton=node('button','Bandingkan dengan arsip lain',line);selectButton.type='button';
        const area=node('div',null,objects);
        selectButton.addEventListener('click',async()=>{
         selectButton.disabled=true;area.replaceChildren();node('p','Memuat daftar arsip tersimpan…',area);
         try{
          const response=await fetch('/api/document-evidence/pdf-jobs',{credentials:'same-origin',headers:{Accept:'application/json'}});
          if(!response.ok)throw Error('inventory');const inventory=await response.json();if(g!==generation)return;
          if(!Array.isArray(inventory.independent_archives))throw Error('inventory schema');
          area.replaceChildren();
          const choices=inventory.independent_archives.filter(x=>x.archive_id!==archive&&x.state==='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'&&/^[A-F0-9]{64}$/.test(x.archive_id));
          if(!choices.length){node('p','Belum ada arsip segmented lain dalam daftar.',area);return;}
          const field=node('label','Arsip pembanding ',area),select=node('select',null,field);
          for(const x of choices){const opt=node('option',x.document_id+' · '+x.archive_id.slice(0,12),select);opt.value=x.archive_id;}
          const compare=node('button','Telaah target',area);compare.type='button';
          const result=node('div',null,area);
          compare.addEventListener('click',async()=>{
           compare.disabled=true;result.replaceChildren();node('p','Memeriksa bukti kedua arsip…',result);
           try{
            const selectedArchive=select.value;
            const query={archive,workspace:view.value,planning_locator:review.locator,snapshot_sha256:b.snapshot_sha256,compare_archive:selectedArchive,compare_column:String(o.column),limit:'50'};
            const response=await fetch('/api/document-evidence/workspace?'+new URLSearchParams(query),{credentials:'same-origin',headers:{Accept:'application/json'}});
            if(!response.ok)throw Error('comparison');const data=await response.json();if(g!==generation)return;
            const c=data.archive_comparison;
            if(!c||c.schema!=='PI_MULTI_ARCHIVE_TARGET_REVIEW_V1'||c.source_archive!==archive||c.comparison_archive!==selectedArchive||c.source_snapshot_sha256!==b.snapshot_sha256||c.numeric_comparison!=='BLOCKED'||c.production_admission!=='DENIED'||c.identity!=='NOT_ESTABLISHED')throw Error('comparison schema');
            result.replaceChildren();
            const labels={SAME_LITERAL_TARGET_REVIEW_REQUIRED:'Literal target sama',DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED:'Literal target berbeda',ABSTAIN_SAME_ORIGINAL_SOURCE:'Kedua arsip berasal dari PDF yang sama',ABSTAIN_SOURCE_COMPONENTS_HELD:'Bukti target sumber belum memadai',ABSTAIN_COMPARISON_SCOPE_LIMIT:'Terlalu banyak kandidat pembanding; telaah lebih lanjut diperlukan',ABSTAIN_AMBIGUOUS_TARGET_CANDIDATES:'Lebih dari satu kandidat cocok; tidak dipilih otomatis',ABSTAIN_NO_EXACT_LITERAL_CANDIDATE:'Tidak ada kandidat literal yang cocok dalam cakupan terindeks',ABSTAIN_COMPARISON_COMPONENTS_HELD:'Bukti komponen pembanding belum memadai',ABSTAIN_HOLD_SPLIT_DISCOVERY_SCOPE:'Cakupan arsip belum cukup untuk penelusuran otomatis',ABSTAIN_HOLD_SPLIT_DISCOVERY_UNRESOLVED:'Ada baris pembanding yang belum terurai',ABSTAIN_HOLD_SPLIT_DISCOVERY_AMBIGUOUS:'Lebih dari satu baris pembanding cocok',ABSTAIN_NO_SPLIT_LITERAL_MATCH:'Tidak ada kecocokan literal pada rentang terpilih',ABSTAIN_EXPLICIT_ROW_LITERAL_MISMATCH:'Komponen literal baris pembanding tidak cocok'};
            if(!Object.hasOwn(labels,c.state))throw Error('comparison state');
            node('p',labels[c.state]+'. Identitas OPD, tahap dokumen dan definisi operasional belum diverifikasi; tidak ada kesimpulan atau perhitungan capaian.',result);
            if(c.identity_review){
             const ir=c.identity_review,d=ir.literal_dimensions;
             if(ir.state!=='LITERAL_DIMENSIONS_MATCH_SEMANTIC_IDENTITY_REVIEW_REQUIRED'||ir.semantic_identity!=='NOT_ESTABLISHED'||ir.numeric_comparison!=='BLOCKED'||ir.numeric_admission!==0||ir.production_admission!=='DENIED'||!Array.isArray(ir.missing_semantic_evidence)||!d||d.code_literal_equal!==true||d.indicator_label_equal!==true||d.unit_literal_equal!==true||d.year_equal!==true||d.role!=='TARGET'||d.independent_originals!==true)throw Error('literal dimensions');
             const detail=node('details',null,result);node('summary','Kecocokan komponen dan batas identitas',detail);
             node('p','Kode, label indikator, satuan, tahun dan jenis nilai cocok secara literal; dokumen asli berbeda.',detail);
             if(ir.organization_hint_review){
              const o=ir.organization_hint_review;
              const states={EXACT_NORMALIZED_LITERAL_HINT:'Label organisasi sama setelah normalisasi',YOGYAKARTA_CITY_SUFFIX_ONLY_HINT:'Label berbeda hanya pada akhiran Kota Yogyakarta',DISTINCT_LITERAL_HINTS:'Label organisasi berbeda',INSUFFICIENT_UNIQUE_COVER_HINTS:'Petunjuk sampul belum memadai'};
              if(!Object.hasOwn(states,o.state)||o.identity!=='NOT_ESTABLISHED'||o.crosswalk_verified!==false)throw Error('organization hint review');
              node('p',states[o.state]+'. Identitas organisasi dan crosswalk resmi belum terverifikasi.',detail);
             }
             if(ir.title_period_review){
              const p=ir.title_period_review;
              const states={TARGET_YEAR_WITHIN_LITERAL_TITLE_PERIOD:'Tahun target dalam periode judul',TARGET_YEAR_OUTSIDE_LITERAL_TITLE_PERIOD:'Tahun target di luar periode judul',INSUFFICIENT_UNIQUE_TITLE_PERIOD:'Petunjuk periode belum memadai'};
              if(p.legal_applicability!=='NOT_ASSESSED'||p.version_verified!==false)throw Error('period admission');
              for(const [side,label] of [['source','Sumber'],['comparison','Pembanding']]){
               const v=p[side];
               if(!v||!Object.hasOwn(states,v.state)||!Number.isInteger(v.target_year))throw Error('period review');
               node('p',label+' · '+v.target_year+' · '+states[v.state]+(v.reference?' · '+v.reference.reference.literal:'')+'. Bukan bukti versi berlaku.',detail);
              }
             }
             if(ir.hierarchy_review){
              const h=ir.hierarchy_review;
              if(h.schema!=='PI_PAIR_HIERARCHY_REVIEW_V1'||h.registry_shared_not_independent!==true||h.effective_version_selected!==false||h.hierarchy_membership!=='NOT_VERIFIED'||h.legal_applicability!=='NOT_ASSESSED'||h.semantic_identity!=='NOT_ESTABLISHED'||h.numeric_admission!==0||h.production_admission!=='DENIED')throw Error('hierarchy admission');
              const section=node('details',null,detail);node('summary','Telaah hierarki dan versi nomenklatur bersama',section);
              if(h.state==='LOCAL_REFERENCE_UNAVAILABLE')node('p','Referensi lokal belum tersedia.',section);
              else{
               if(h.state!=='SHARED_REGISTRY_REVIEW_REQUIRED'||h.code!==c.source.code||h.target_year!==c.source.year||!Array.isArray(h.official_exact_rows)||!Array.isArray(h.official_prefix_rows)||!Number.isInteger(h.same_year_count)||h.same_year_count<0)throw Error('hierarchy scope');
               const states={EXACT_LOCAL_OBSERVATION:'Observasi kode lokal pada tahun target',PARENT_PREFIX_CANDIDATE:'Kandidat awalan kode saja',PREFIX_DERIVED_REVIEW_REQUIRED:'Awalan kode perlu telaah',YEAR_SCOPE_REVIEW_REQUIRED:'Tidak ada observasi pada tahun target',VERSION_SCOPE_REVIEW_REQUIRED:'Versi ganda perlu telaah',ABSTAIN_UNMAPPED:'Kode belum dipetakan'};
               if(!Object.hasOwn(states,h.registry_state))throw Error('hierarchy registry state');
               node('p',states[h.registry_state]+' · '+h.same_year_count+' observasi tahun target.',section);
               const p=h.same_year_parent_review;
               if(!p||p.hierarchy_membership!=='NOT_VERIFIED'||p.substitution_authorized!==false||!Array.isArray(p.candidates))throw Error('hierarchy parent');
               node('p','Kandidat induk lokal: '+p.candidates.length+' (bukan pengganti kode).',section);
               const rows=[...h.official_exact_rows,...h.official_prefix_rows];
               if(rows.length&&(!/^[A-F0-9]{64}$/.test(h.official_source_sha256)||typeof h.official_instrument_id!=='string'))throw Error('hierarchy pin');
               for(const [kind,items] of [['Kode tepat',h.official_exact_rows],['Awalan induk',h.official_prefix_rows]]){
                for(const row of items){
                 if(row.state!=='EXACT_DUAL_PARSER_SELECTED_ROW'||!Number.isInteger(row.page)||!Array.isArray(row.cells)||!row.cells.length||(kind==='Kode tepat'?row.code!==h.code:!h.code.startsWith(row.code+'.')))throw Error('hierarchy row');
                 node('p',kind+' · '+row.code+' · '+row.cells[row.cells.length-1].literal+' · halaman '+row.page,section);
                }
               }
               if(rows.length)node('p',h.official_instrument_id+' · SHA-256 '+h.official_source_sha256,section);
               if(h.version_lineage_review){
                const v=h.version_lineage_review;
                if(v.schema!=='PI_VERSION_LINEAGE_REVIEW_V1'||v.target_year!==h.target_year||v.effective_version_selected!==false||v.legal_applicability!=='NOT_ASSESSED'||v.numeric_admission!==0||v.production_admission!=='DENIED'||!Array.isArray(v.items)||v.items.length>30||v.state!==(v.items.length?'INVENTORY_LINEAGE_REVIEW_REQUIRED':'NO_VERSION_INVENTORY'))throw Error('version lineage scope');
                const lineage=node('details',null,section);node('summary','Riwayat instrumen dan perubahan nomenklatur',lineage);
                const kinds={REGULATORY_FRAMEWORK:'Kerangka regulasi',BASE_DECISION:'Keputusan dasar',AMENDMENT:'Perubahan'};
                const evidence={SELECTED_PAGE_PIN:'Bukti halaman terpilih terikat hash',OCR_CLAUSE_CANDIDATE:'Kandidat klausul OCR',PDF_BYTES_OBSERVED_COVER_MATCH:'Kandidat identitas sampul',PDF_BYTES_OBSERVED_IDENTITY_HOLD:'Identitas PDF belum terverifikasi',METADATA_ONLY:'Metadata saja'};
                const relations={EARLIER_DOCUMENT_YEAR:'Terbit sebelum tahun target',SAME_DOCUMENT_YEAR:'Terbit pada tahun target',LATER_DOCUMENT_YEAR:'Terbit setelah tahun target'};
                let base=null,ordinal=0,previous=0;const ids=new Set();
                for(const [i,item] of v.items.entries()){
                 if(!/^[A-Z0-9-]{1,80}$/.test(item.instrument_id)||ids.has(item.instrument_id)||!/^[0-9.-]{1,60}$/.test(item.number)||!Number.isInteger(item.document_year)||item.document_year<previous||!Object.hasOwn(kinds,item.kind)||!Object.hasOwn(evidence,item.evidence_state)||item.document_year_relation!==(item.document_year<h.target_year?'EARLIER_DOCUMENT_YEAR':item.document_year===h.target_year?'SAME_DOCUMENT_YEAR':'LATER_DOCUMENT_YEAR')||item.effective_date!==null||item.applicable_planning_periods!==null||item.legal_version_selection!=='NOT_PERFORMED')throw Error('version lineage item');
                 if(item.evidence_state==='METADATA_ONLY'?item.source_sha256!==null:!(/^[A-F0-9]{64}$/.test(item.source_sha256)))throw Error('version lineage source');
                 if(i===0){if(item.kind!=='REGULATORY_FRAMEWORK'||item.amends!==null||item.amendment_ordinal!==null)throw Error('version framework');}
                 else if(i===1){if(item.kind!=='BASE_DECISION'||item.amends!==null||item.amendment_ordinal!==0)throw Error('version base');base=item.instrument_id;}
                 else if(item.kind!=='AMENDMENT'||item.amends!==base||item.amendment_ordinal!==++ordinal)throw Error('version amendment');
                 ids.add(item.instrument_id);previous=item.document_year;
                 node('p',item.document_year+' · '+item.number+' · '+kinds[item.kind]+(item.kind==='AMENDMENT'?' ke-'+item.amendment_ordinal+' atas '+item.amends:''),lineage);
                 node('p',relations[item.document_year_relation]+' · '+evidence[item.evidence_state]+(item.source_sha256?' · SHA-256 '+item.source_sha256:''),lineage);
                }
                if(!v.items.length)node('p','Inventaris instrumen belum tersedia.',lineage);
                node('p','Urutan perubahan berdasarkan inventaris. Tahun penerbitan bukan tanggal berlaku; belum ada pemilihan versi hukum.',lineage);
               }
               if(h.official_implementation_context){
                const c=h.official_implementation_context;
                if(c.schema!=='PI_OFFICIAL_IMPLEMENTATION_CONTEXT_REVIEW_V1'||c.target_year!==h.target_year||c.primary_text_verified!==false||c.effective_version_selected!==false||c.legal_applicability!=='NOT_ASSESSED'||c.numeric_admission!==0||c.production_admission!=='DENIED'||!Array.isArray(c.items)||c.state!==(c.items.length?'SECONDARY_OFFICIAL_CONTEXT_REVIEW_REQUIRED':'NO_OFFICIAL_CONTEXT_OBSERVED'))throw Error('implementation context scope');
                const detail=node('details',null,section);node('summary','Konteks resmi penerapan nomenklatur',detail);
                const allowed={
                 REPORTED_EFFECTIVE_DATE:['https://simfoni.kaltimprov.go.id/berita-dan-informasi/perhitungan-mandatory-spending-belanja-pegawai-daerah','BPKAD Kalimantan Timur'],
                 REPORTED_PLANNING_IMPLEMENTATION_YEAR:['https://bapperida.purworejokab.go.id/sosialisasi-kepmendagri-no-9001861-tahun-2026-','Bapperida Purworejo'],
                 OFFICIAL_DOWNLOAD_REFERRAL:['https://bpkad.denpasarkota.go.id/page/portal-penyusunan-rka','BPKAD Denpasar']
                };
                if(c.items.length!==0&&c.items.length!==3)throw Error('implementation context count');
                const seen=new Set();
                for(const item of c.items){
                 if(!Object.hasOwn(allowed,item.kind)||seen.has(item.kind)||item.instrument_id!=='KMD-861-2026'||item.source_url!==allowed[item.kind][0])throw Error('implementation context source');
                 seen.add(item.kind);let label;
                 if(item.kind==='REPORTED_EFFECTIVE_DATE'){
                  if(item.reported_date!=='2026-05-07'||item.reported_year!==null||item.requested_year_match!==null)throw Error('reported date');
                  label='Tanggal berlaku yang diberitakan: '+item.reported_date;
                 }else if(item.kind==='REPORTED_PLANNING_IMPLEMENTATION_YEAR'){
                  if(item.reported_date!==null||item.reported_year!==2027||item.requested_year_match!==(h.target_year===2027))throw Error('reported year');
                  label='Tahun penyusunan dokumen yang disebut dalam sosialisasi: '+item.reported_year+(item.requested_year_match?' (sama dengan tahun target)':'');
                 }else{
                  if(item.reported_date!==null||item.reported_year!==null||item.requested_year_match!==null)throw Error('referral');
                  label='Rujukan unduhan publik; byte dokumen belum diperoleh';
                 }
                 const line=node('p',label+' · ',detail);const link=node('a',allowed[item.kind][1],line);link.href=allowed[item.kind][0];link.target='_blank';link.rel='noopener';
                }
                node('p','Konteks pemerintah sekunder, bukan klausul hukum primer. Tidak menetapkan versi berlaku atau keterikatan tahun target.',detail);
               }
               if(h.selected_861_ministry_provenance){
                const p=h.selected_861_ministry_provenance;
                if(p.schema!=='PI_861_MINISTRY_BYTE_REVIEW_V1'||p.same_original_not_independent!==true||p.signature_authentication!=='NOT_PERFORMED'||p.effective_version_selected!==false||p.legal_applicability!=='NOT_ASSESSED'||p.deactivation_status!=='NOT_VERIFIED'||p.numeric_admission!==0||p.production_admission!=='DENIED')throw Error('861 Ministry provenance scope');
                if(p.state==='NO_MINISTRY_BYTE_RECEIPT'){
                 if(p.receipt!==null)throw Error('861 Ministry absent');
                }else{
                 const r=p.receipt;
                 const url='https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf';
                 if(p.state!=='MINISTRY_DOMAIN_EXACT_BYTE_MATCH_OCR_HEADING_REVIEW_REQUIRED'||!r||r.schema!=='PI_861_MINISTRY_BYTE_PROVENANCE_V1'||r.instrument_id!=='KMD-861-2026'||r.source_url!==url||r.source_sha256!=='B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD'||r.compared_public_copy_sha256!==r.source_sha256||r.exact_public_copy_byte_match!==true||r.cover_identity!=='OCR_HEADING_CANDIDATE'||r.cover_page!==1||r.cover_evidence?.heading_match!==true||r.physical_pages!==2684||r.signature_authentication!=='NOT_PERFORMED'||r.legal_applicability!=='NOT_ASSESSED'||r.numeric_admission!==0||r.production_admission!=='DENIED')throw Error('861 Ministry receipt');
                 if(h.selected_861_annex_row_review?.receipt&&h.selected_861_annex_row_review.receipt.source_sha256!==r.source_sha256)throw Error('861 Ministry annex mismatch');
                 const detail=node('details',null,section);node('summary','Sumber Kemendagri 861/2026 — byte identik',detail);
                 node('p','PDF domain SIPD Kemendagri · 2684 halaman · SHA-256 '+r.source_sha256,detail);
                 node('p','Kandidat judul OCR halaman 1 cocok. File identik dengan salinan yang ditelaah; bukan sumber dokumen independen tambahan.',detail);
                 const link=node('a','Buka PDF pada SIPD Kemendagri',detail);link.href=url;link.target='_blank';link.rel='noopener';
                 node('p','Autentikasi tanda tangan belum dilakukan. Versi berlaku, status penonaktifan, dan keberlakuan hukum tetap belum ditetapkan.',detail);
                }
               }
               {
                const ap=h.annual_policy_review, expected=[{"id":"RKPD2026","family":"RKPD","target_year":2026,"instrument":"Permendagri 10/2025","publication_year":2025,"number":10,"stage":"PUBLISHED_COPY","issue_date":"2025-06-23","promulgation_date":"2025-06-23","declared_effective_date":"2025-06-23","effective_basis":"PRINTED_CLAUSE_AND_PROMULGATION_DATE_NOT_APPLICABILITY","observed_on":"2026-12-17","metadata_url":"https://peraturan.bpk.go.id/Details/321470/permendagri-no-10-tahun-2025","source_url":"https://peraturan.bpk.go.id/Download/383215/Permendagri%20Nomor%2010%20Tahun%202025.pdf","sha256":"31ca28ddfa4ca837e8209a6c72f82159fb88ae7f3e82a2a3c83fd23524660274","bytes":2630845,"pages":133,"signature_authentication":"NOT_PERFORMED","date_metadata_note":"PRINTED_DATE_TEXT_OBSERVED","cover":{"page":1,"normalized_text_sha256":"aff3c6a8028bf5629dd632651b61b0c6762b6321e86935a5b49533ed20bb90c8","marker":"NOMOR 10 TAHUN 2025"},"issue":{"page":12,"normalized_text_sha256":"7918d567c11f1dc4f37aab8eb7f6fea3bc9f6c0fe3faacfd3bc6d911085891b6","marker":"23 Juni 2025"},"promulgation":{"page":12,"normalized_text_sha256":"7918d567c11f1dc4f37aab8eb7f6fea3bc9f6c0fe3faacfd3bc6d911085891b6","marker":"23 Juni 2025"},"effect":{"page":11,"normalized_text_sha256":"959a9ceb6dd213163d52a340259cb8524b9635a5be10f70c101590e81110c160","marker":"mulai berlaku"},"annex":{"page":13,"normalized_text_sha256":"0d222ffae42214a7986e9c2c13a81bfdf50d5c58d33ed7e2ad0a300d70e072e3","marker":"LAMPIRAN"},"clauses":[{"topic":"RPJMD_BASIS","locator":"Pasal 2 ayat (1)","meaning":"Berpedoman visi, misi dan program kepala daerah terpilih dalam RPJMD 2025–2029.","witness":{"page":4,"normalized_text_sha256":"f8af8d4bf074c7b152c608ebdb695167d42c6a3eb39a669caf361e9ea9a04a8b","marker":"RPJMD 2025-2029"}},{"topic":"RENJA_BASIS","locator":"Pasal 3 ayat (1)","meaning":"RKPD menjadi pedoman bagi Renja perangkat daerah.","witness":{"page":5,"normalized_text_sha256":"aef59aa9b66ea139253f2e1576e3710a16a9446ec94c2186d1e684eca758f07b","marker":"menjadi pedoman penyusunan Renja Perangkat"}},{"topic":"NOMENCLATURE","locator":"Pasal 3 ayat (3)","meaning":"Program, kegiatan dan subkegiatan merujuk ketentuan nomenklatur.","witness":{"page":5,"normalized_text_sha256":"aef59aa9b66ea139253f2e1576e3710a16a9446ec94c2186d1e684eca758f07b","marker":"klasifikasi, kodefikasi dan nomenklatur"}},{"topic":"PROVINCE_DIY_EXCEPTION","locator":"Pasal 2 ayat (6)","meaning":"Khusus Provinsi DIY, rujukan RPJMD 2022–2027; jangan perluas ke Kota Yogyakarta.","witness":{"page":5,"normalized_text_sha256":"aef59aa9b66ea139253f2e1576e3710a16a9446ec94c2186d1e684eca758f07b","marker":"berpedoman pada RPJMD Tahun 2022-2027"}},{"topic":"ANNEX_SCOPE","locator":"Lampiran I, pendahuluan","meaning":"Lampiran membahas komponen substansi rencana, termasuk indikator dan pagu indikatif.","witness":{"page":13,"normalized_text_sha256":"0d222ffae42214a7986e9c2c13a81bfdf50d5c58d33ed7e2ad0a300d70e072e3","marker":"indikator kinerja, pagu indikatif"}}]},{"id":"RKPD2027","family":"RKPD","target_year":2027,"instrument":"Permendagri 14/2026","publication_year":2026,"number":14,"stage":"PUBLISHED_COPY","issue_date":"2026-06-11","promulgation_date":"2026-06-17","declared_effective_date":"2026-06-17","effective_basis":"PRINTED_CLAUSE_AND_PROMULGATION_DATE_NOT_APPLICABILITY","observed_on":"2026-12-17","metadata_url":"https://peraturan.bpk.go.id/Details/357698/permendagri-no-14-tahun-2026-pedoman-penyusunan-rencana-kerja-pemerintah-daerah","source_url":"https://peraturan.bpk.go.id/Download/421769/permendagri_no_14_tahun_2026.pdf","sha256":"6175d5dfdeaff3bebbc16d32b1a8b3612624b733459c72647535bf08388778cb","bytes":1439306,"pages":116,"signature_authentication":"NOT_PERFORMED","date_metadata_note":"PRINTED_DATE_TEXT_OBSERVED","cover":{"page":1,"normalized_text_sha256":"922cfd275c01571df627f82b69a8f5419e76858919de404cf8d05df4a09ea3f9","marker":"NOMOR 14 TAHUN 2026"},"issue":{"page":14,"normalized_text_sha256":"78ba527c7b70cfa67389f80c3662a9c878159f0f57cb63b6b750347fa76d81fe","marker":"11 Juni 2026"},"promulgation":{"page":14,"normalized_text_sha256":"78ba527c7b70cfa67389f80c3662a9c878159f0f57cb63b6b750347fa76d81fe","marker":"17 Juni 2026"},"effect":{"page":13,"normalized_text_sha256":"e0381633056a9416a92e53cd5c328e1f026e9855a55112550cd256a8236a30c6","marker":"mulai berlaku"},"annex":{"page":15,"normalized_text_sha256":"64f072b0e592c83efb348da84315452f9f80caf7bcb831f34e0c6b99fb48249c","marker":"LAMPIRAN"},"clauses":[{"topic":"RPJMD_BASIS","locator":"Pasal 2 ayat (1)","meaning":"Rujukan RPJMD 2025–2029 dan evaluasi hasil RKPD 2025.","witness":{"page":4,"normalized_text_sha256":"5189e80f21057bfca863b849a41e876334033f06999695911f02085fbc415006","marker":"berdasarkan evaluasi terhadap hasil RKPD Tahun 2025"}},{"topic":"RENJA_BASIS","locator":"Pasal 2 ayat (3)","meaning":"RKPD menjadi pedoman bagi Renja perangkat daerah.","witness":{"page":5,"normalized_text_sha256":"cd23b56a5334ff5fdb34fbd460205a14c925be706d180b9da9203d7bbf7a6f01","marker":"menjadi pedoman penyusunan Renja Perangkat Daerah"}},{"topic":"NOMENCLATURE","locator":"Pasal 3 ayat (1)","meaning":"Program, kegiatan dan subkegiatan merujuk ketentuan nomenklatur.","witness":{"page":5,"normalized_text_sha256":"cd23b56a5334ff5fdb34fbd460205a14c925be706d180b9da9203d7bbf7a6f01","marker":"klasifikasi, kodefikasi dan nomenklatur"}},{"topic":"PROVINCE_DIY_EXCEPTION","locator":"Pasal 2 ayat (4)","meaning":"Khusus Provinsi DIY, rujukan RPJMD 2022–2027; jangan perluas ke Kota Yogyakarta.","witness":{"page":5,"normalized_text_sha256":"cd23b56a5334ff5fdb34fbd460205a14c925be706d180b9da9203d7bbf7a6f01","marker":"berpedoman pada RPJMD Tahun 2022-2027"}},{"topic":"ANNEX_SCOPE","locator":"Lampiran I, pendahuluan","meaning":"Lampiran mencakup sistematika RKPD/Renja, perubahan dan fasilitasi.","witness":{"page":15,"normalized_text_sha256":"64f072b0e592c83efb348da84315452f9f80caf7bcb831f34e0c6b99fb48249c","marker":"SISTEMATIKA RKPD DAN RENJA PERANGKAT DAERAH"}},{"topic":"EVALUATION_FEEDBACK","locator":"Pasal 5 ayat (1)","meaning":"Evaluasi hasil RKPD 2025 menghasilkan rekomendasi output/outcome dan pencapaian sasaran.","witness":{"page":6,"normalized_text_sha256":"82a7bdd6845eded0ae2f52ca2b4fcd80949a2ee39f05ea62e067fcb63aa81a55","marker":"efektifitas output dalam pencapaian outcome"}}]},{"id":"APBD2026","family":"APBD","target_year":2026,"instrument":"Permendagri 14/2025","publication_year":2025,"number":14,"stage":"PUBLISHED_COPY","issue_date":"2025-09-17","promulgation_date":"2025-09-30","declared_effective_date":"2025-09-30","effective_basis":"PRINTED_CLAUSE_AND_PROMULGATION_DATE_NOT_APPLICABILITY","observed_on":"2026-12-17","metadata_url":"https://peraturan.bpk.go.id/Details/331189/permendagri-no-14-tahun-2025","source_url":"https://peraturan.bpk.go.id/Download/393217/Permendagri%20No.%2014%20Tahun%202025.pdf","sha256":"113adaeb8436987cef99333e8bbda48e66f289f9db61137f1c05b855e4f8b205","bytes":6482512,"pages":316,"signature_authentication":"NOT_PERFORMED","date_metadata_note":"PRINTED_DATE_TEXT_OBSERVED","cover":{"page":1,"normalized_text_sha256":"f2108a6ce35dfdab989731f9694d257cae8ff744716d2271db8cd972d57ca26c","marker":"NOMOR 14 TAHUN 2025"},"issue":{"page":4,"normalized_text_sha256":"25e942b2e5628fa721fc9b27820a81a95dbce4d84c67da3d8d5a4e8a7a70a18d","marker":"17 September 2025"},"promulgation":{"page":4,"normalized_text_sha256":"25e942b2e5628fa721fc9b27820a81a95dbce4d84c67da3d8d5a4e8a7a70a18d","marker":"30 September 2025"},"effect":{"page":3,"normalized_text_sha256":"732e75fc693bc88f581cbb82ac4b5e6a5fb6f4b7343070d6688c19651e3e8b1a","marker":"mulai berlaku"},"annex":{"page":5,"normalized_text_sha256":"3e93e618acf32f9cc4569e3d1de8e8718596575bedf0d8613fcdf22073b537f5","marker":"LAMPIRAN"},"clauses":[{"topic":"ANNUAL_GUIDANCE","locator":"Pasal 2 ayat (1)","meaning":"APBD tahun anggaran 2026 menggunakan pedoman tahun anggaran 2026.","witness":{"page":2,"normalized_text_sha256":"f0e41e4132c96d930677db827b0657193a016e277be81cb20b2ca77badc13ae2","marker":"Pedoman Penyusunan APBD Tahun Anggaran 2026"}},{"topic":"RKPD_ALIGNMENT","locator":"Pasal 3 ayat (1)","meaning":"KUA/PPAS dan target kinerja diselaraskan dengan kebijakan makro/fiskal serta kegiatan RKPD.","witness":{"page":3,"normalized_text_sha256":"732e75fc693bc88f581cbb82ac4b5e6a5fb6f4b7343070d6688c19651e3e8b1a","marker":"kegiatan dan subkegiatan yang tercantum dalam rencana kerja"}},{"topic":"THEMATIC_TAGGING","locator":"Pasal 3 ayat (3)","meaning":"Perhatikan pengaturan penandaan melalui SIPD-RI.","witness":{"page":3,"normalized_text_sha256":"732e75fc693bc88f581cbb82ac4b5e6a5fb6f4b7343070d6688c19651e3e8b1a","marker":"penandaan yang diformulasikan melalui SIPD-RI"}},{"topic":"ANNEX_SCOPE","locator":"Lampiran I","meaning":"Lampiran menguraikan sinkronisasi daerah dengan pemerintah pusat.","witness":{"page":5,"normalized_text_sha256":"3e93e618acf32f9cc4569e3d1de8e8718596575bedf0d8613fcdf22073b537f5","marker":"SINKRONISASI KEBIJAKAN PEMERINTAH DAERAH"}}]},{"id":"APBD2027","family":"APBD","target_year":2027,"instrument":"Permendagri 17/2026","publication_year":2026,"number":17,"stage":"PUBLISHED_COPY","issue_date":"2026-08-27","promulgation_date":"2026-08-31","declared_effective_date":"2026-08-31","effective_basis":"PRINTED_CLAUSE_AND_PROMULGATION_DATE_NOT_APPLICABILITY","observed_on":"2026-12-17","metadata_url":"https://jdih.pasuruankota.go.id/PublicPage/ProdukHukum/detail/67v50d86c5ca4.59317676","source_url":"https://bpbd.kalbarprov.go.id/files/PERMENDAGRI%20NOMOR%2017%20TAHUN%202026%20TTG%20PEDOMAN%20PENYUSUNAN%20APBD%202027.pdf","sha256":"1000d0b3b5b04e09ddb8ae08f0575be9e491447096f3ab1a303b78875dc6df0e","bytes":1411670,"pages":308,"signature_authentication":"NOT_PERFORMED","date_metadata_note":"SECONDARY_METADATA_CONFLICT_PRINTED_PAGE_VISUALLY_REVIEWED","cover":{"page":1,"normalized_text_sha256":"4230a87d940bdde793e45dcd79da1e66d777443759358fb1dc36064eaabb912a","marker":"NOMOR 17 TAHUN 2026"},"issue":{"page":7,"normalized_text_sha256":"e5724180a460d6f204124ca813221294a4afc0dd50e65119e902427dc9009127","marker":"27 Agustus 2026"},"promulgation":{"page":7,"normalized_text_sha256":"e5724180a460d6f204124ca813221294a4afc0dd50e65119e902427dc9009127","marker":"31 Agustus 2026"},"effect":{"page":6,"normalized_text_sha256":"46f6e49dc6e868722e7f2ae4cb6da5bc6aa25b0f1eb428ade32bf2622135ecbc","marker":"mulai berlaku"},"annex":{"page":8,"normalized_text_sha256":"035b0c2efe3602afc1d0f5c6f5a7eef514ca2e8c5981329885382d5f12d7584f","marker":"LAMPIRAN"},"clauses":[{"topic":"ANNUAL_GUIDANCE","locator":"Pasal 2 ayat (1)","meaning":"APBD tahun anggaran 2027 menggunakan pedoman tahun anggaran 2027.","witness":{"page":2,"normalized_text_sha256":"d5f036384d2ab59cbd6306ce8278f4a787b3a4bdbe56fd5d45595cd98e437dea","marker":"Pedoman Penyusunan APBD Tahun Anggaran 2027"}},{"topic":"RKPD_ALIGNMENT","locator":"Pasal 3 ayat (1)","meaning":"Sinkronisasi merujuk RPJMD 2025–2029, KEM PPKF 2027, dan RKPD 2027.","witness":{"page":3,"normalized_text_sha256":"5eaac7656e3ea5a2184c9abd91fc3c310a35d1006a0cb96851fd582a67afb8df","marker":"kerangka ekonomi makro dan pokok-pokok kebijakan fiskal tahun 2027"}},{"topic":"THEMATIC_TAGGING","locator":"Pasal 6 ayat (1)–(2)","meaning":"Penandaan tematik disusun berbasis bukti dan diformulasikan melalui SIPD.","witness":{"page":4,"normalized_text_sha256":"174071b1355388ed49ab27c5cbaa5e86d8bace5fb39aeaf68d787bb733907180","marker":"disusun berbasis bukti dengan melibatkan"}},{"topic":"ANNEX_SCOPE","locator":"Lampiran 1","meaning":"Lampiran menempatkan RKP 2027, KEM PPKF dan karakteristik/kemampuan daerah dalam sinkronisasi.","witness":{"page":8,"normalized_text_sha256":"035b0c2efe3602afc1d0f5c6f5a7eef514ca2e8c5981329885382d5f12d7584f","marker":"serta mempertimbangkan karakteristik dan kemampuan keuangan daerah"}}]}];
                const docEq=(a,b)=>JSON.stringify(a)===JSON.stringify(b);
                if(ap?.schema!=='PI_ANNUAL_POLICY_CONTEXT_V1'||ap.target_year!==h.target_year||ap.observed_on!=='2026-12-17'||ap.coverage!=='FOUR_SELECTED_OFFICIAL_PUBLIC_COPIES_NOT_EXHAUSTIVE'||ap.actual_document_cutoff!==null||ap.legal_applicability!=='NOT_ASSESSED'||ap.numeric_admission!==0||ap.production_admission!=='DENIED'||!docEq(ap.source_evidence,expected)||!Array.isArray(ap.reviews)||ap.reviews.length!==2)throw Error('annual policy context contract');
                const apd=node('details',null,section);node('summary','Pedoman tahunan RKPD dan APBD — tahun tujuan',apd);
                node('p','Tahun tujuan '+ap.target_year+' · cutoff dokumen belum ditetapkan. Empat salinan resmi terpilih; tidak menetapkan versi hukum efektif.',apd);
                function apLink(parent,d,p,label){const a=node('a',label,parent);a.href=d.source_url+'#page='+p;a.target='_blank';a.rel='noopener noreferrer';}
                for(let i=0;i<2;i++){
                  const r=ap.reviews[i],family=['RKPD','APBD'][i],d=expected.find(d=>d.family===family&&d.target_year===ap.target_year)??null;
                  if(r?.schema!=='PI_ANNUAL_POLICY_YEAR_REVIEW_V1'||r.family!==family||r.target_year!==ap.target_year||r.as_of!==null||r.state!==(d?'REVIEW_CUTOFF_REQUIRED':'PENDING_TARGET_YEAR_GUIDANCE')||!docEq(r.source,d)||r.version_review!=='NOT_COMPARED'||r.draft_reference_year!==null||r.document_stage!==null||r.draft_reference_review!=='NOT_ASSESSED'||r.effective_version_selected!==false||r.legal_applicability!=='NOT_ASSESSED'||r.legal_harmonization!=='NOT_ASSESSED'||r.numeric_admission!==0||r.production_admission!=='DENIED')throw Error('annual policy year contract');
                  node('p',family+' '+ap.target_year+' · '+r.state,apd);
                  if(d){node('p',d.instrument+' · terbit '+d.publication_year+' · ditetapkan '+d.issue_date+' · diundangkan '+d.promulgation_date+' · berlaku tertulis '+d.declared_effective_date,apd);apLink(apd,d,d.cover.page,'Naskah resmi');apLink(apd,d,d.promulgation.page,'Tanggal naskah');}
                }
                {
                 const target=ap.target_year;
                 const checkBox=node('div',null,apd);
                 const checkBtn=node('button','Periksa regulasi tahun '+target,checkBox);
                 checkBtn.type='button';
                 const feedback=node('p','Pemeriksaan sumber resmi hanya berjalan atas permintaan Anda.',checkBox);
                 feedback.setAttribute('role','status');
                 const checks=node('div',null,checkBox);
                 checks.dataset.annualDemandYear=String(target);
                 checkBtn.disabled=!expected.some(d=>d.target_year===target);
                 if(checkBtn.disabled)feedback.textContent='Pedoman tahun sasaran belum tersedia dalam corpus terpilih; tidak menggunakan tahun lain.';
                 checkBtn.addEventListener('click',async()=>{
                  if(checkBtn.disabled)return;
                  checkBtn.disabled=true;checks.replaceChildren();delete checks.dataset.annualDemandState;
                  feedback.textContent='Memeriksa sumber resmi tahun '+target+'…';
                  try{
                   const auth=await fetch('/api/auth/session',{credentials:'same-origin',headers:{Accept:'application/json'}});
                   if(!auth.ok)throw Error('session');
                   const session=await auth.json();if(session.status!=='AUTHENTICATED'||!session.csrf)throw Error('session');
                   const response=await fetch('/api/document-evidence/annual-policy/check',{method:'POST',credentials:'same-origin',
                    headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':session.csrf},
                    body:JSON.stringify({target_year:target})});
                   if(!response.ok)throw Error('request');
                   const r=await response.json(),docs=expected.filter(d=>d.target_year===target);
                   if(r.schema!=='PI_ANNUAL_POLICY_ON_DEMAND_V1'||r.target_year!==target||r.trigger!=='EXPLICIT_USER_REQUEST'||r.scope!=='PINNED_YEAR_GUIDANCE_ONLY'||r.legal_applicability!=='NOT_ASSESSED'||r.effective_version_selected!==false||r.numeric_admission!==0||r.production_admission!=='DENIED'||!Array.isArray(r.records)||r.records.length!==docs.length||typeof r.observed_at!=='string')throw Error('contract');
                   for(let i=0;i<docs.length;i++){
                    const d=docs[i],v=r.records[i];
                    if(v.id!==d.id||v.family!==d.family||v.baseline_sha256!==d.sha256||!Number.isInteger(v.candidate_count)||v.candidate_count<0||v.candidate_count>8||
                     !['SOURCE_UNAVAILABLE_HOLD','SAME_OBSERVED_BYTES','SOURCE_HASH_CHANGED_REVALIDATION_REQUIRED'].includes(v.source_state)||
                     !['METADATA_UNAVAILABLE_HOLD','METADATA_OBSERVED_NO_OTHER_LINKS','OTHER_PDF_LINKS_REVIEW_REQUIRED'].includes(v.metadata_state))throw Error('record');
                    if(v.source_state==='SAME_OBSERVED_BYTES'&&v.observed_sha256!==d.sha256||v.source_state==='SOURCE_UNAVAILABLE_HOLD'&&v.observed_sha256!==null||v.source_state==='SOURCE_HASH_CHANGED_REVALIDATION_REQUIRED'&&(!/^[a-f0-9]{64}$/.test(v.observed_sha256)||v.observed_sha256===d.sha256))throw Error('hash');
                    node('p',v.family+' '+target+' · '+v.source_state+' · '+v.metadata_state+' · tautan kandidat lain: '+v.candidate_count,checks);
                   }
                   const changed=r.records.some(v=>v.source_state==='SOURCE_HASH_CHANGED_REVALIDATION_REQUIRED'||v.candidate_count>0);
                   const held=r.records.some(v=>v.source_state==='SOURCE_UNAVAILABLE_HOLD'||v.metadata_state==='METADATA_UNAVAILABLE_HOLD');
                   const state=changed?'REVALIDATION_REQUIRED':held?'SOURCE_EVIDENCE_HOLD':'SAME_TRACKED_BYTES_NOT_LEGAL_VERDICT';
                   if(r.target_review!==state)throw Error('disposition');
                   const messages={REVALIDATION_REQUIRED:'Perlu validasi ulang sebelum menggunakan pedoman.',SOURCE_EVIDENCE_HOLD:'Sumber belum dapat diverifikasi. Jangan menganggap regulasi tidak berubah.',SAME_TRACKED_BYTES_NOT_LEGAL_VERDICT:'Salinan PDF yang dipantau identik; bukan penetapan versi hukum berlaku.'};
                   feedback.textContent=messages[state];checks.dataset.annualDemandState=state;node('p','Observasi: '+r.observed_at+' UTC',checks);
                  }catch(e){checks.replaceChildren();checks.dataset.annualDemandState='REQUEST_HOLD';feedback.textContent='Pemeriksaan tertahan. Coba kembali saat diperlukan.';}
                  finally{checkBtn.disabled=false;}
                 });
                }
                {
                 const form=node('form',null,apd);form.setAttribute('aria-label','Telaah pedoman tahunan');
                 const year=node('input',null,node('label','Tahun sasaran ',form));year.type='number';year.min='2000';year.max='2100';year.required=true;year.value=String(ap.target_year);
                 const family=node('select',null,node('label','Jenis dokumen ',form));for(const v of ['RKPD','APBD'])node('option',v,family).value=v;
                 const jurisdiction=node('select',null,node('label','Yurisdiksi ',form));for(const [v,l] of [['','Pilih yurisdiksi'],['KABUPATEN_KOTA','Kabupaten/kota'],['PROVINSI_DIY','Provinsi DIY'],['PROVINSI_LAIN','Provinsi lain']])node('option',l,jurisdiction).value=v;
                 const cutoff=node('input',null,node('label','Tanggal telaah ',form));cutoff.type='date';
                 const discover=node('button','Cari pedoman resmi',form);discover.type='button';
                 const screen=node('button','Saring klausul',form);screen.type='button';
                 const result=node('div',null,form);result.setAttribute('role','status');
                 form.addEventListener('submit',e=>e.preventDefault());
                 async function review(mode){
                  if(!year.checkValidity()||!Number.isInteger(Number(year.value))||(mode==='screen'&&(!jurisdiction.value||!cutoff.value))){result.textContent='Lengkapi tahun, yurisdiksi dan tanggal telaah sesuai kebutuhan.';return;}
                  const y=Number(year.value),f=family.value,j=jurisdiction.value,date=cutoff.value;
                  discover.disabled=screen.disabled=true;result.textContent='Memeriksa kandidat…';
                  try{
                   const auth=await fetch('/api/auth/session',{credentials:'same-origin',headers:{Accept:'application/json'}});if(!auth.ok)throw Error('session');const session=await auth.json();if(session.status!=='AUTHENTICATED'||!session.csrf)throw Error('session');
                   const response=await fetch('/api/document-evidence/annual-policy/'+mode,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':session.csrf},body:JSON.stringify({target_year:y,family:f,...(mode==='screen'?{jurisdiction:j,as_of:date}:{})})});
                   if(!response.ok)throw Error('request');const r=await response.json();if(g!==generation)return;
                   if(r.numeric_admission!==0||r.production_admission!=='DENIED'||r.legal_applicability!=='NOT_ASSESSED')throw Error('guard');
                   result.replaceChildren();
                   if(mode==='discover'){
                    if(r.schema!=='PI_M07_GUIDANCE_DISCOVERY_V1'||r.target_year!==y||r.family!==f||r.census_complete!==false||!Array.isArray(r.items)||r.items.length>15)throw Error('contract');
                    node('p',r.state+' — kandidat, bukan daftar lengkap atau versi berlaku.',result);
                    for(const item of r.items){if(item.state!=='UNVERIFIED_CANDIDATE'||typeof item.title!=='string'||!/^https:\/\/peraturan\.bpk\.go\.id\/Details\/[0-9]+\/[a-zA-Z0-9_-]+$/.test(item.official_metadata_url))throw Error('candidate');const a=node('a',item.title,node('p',null,result));a.href=item.official_metadata_url;a.target='_blank';a.rel='noopener noreferrer';}
                   }else{
                    if(r.schema!=='PI_M07_CLAUSE_SCREEN_V1'||r.jurisdiction!==j||r.effective_version_selected!==false||!Array.isArray(r.clauses)||r.clauses.length>100)throw Error('contract');
                    node('p',r.state+' — penyaringan klausul, bukan putusan hukum atau validasi draft.',result);
                    for(const c of r.clauses){node('p',c.locator+' · '+c.meaning+' · '+c.scope_screen+' · halaman '+c.witness?.page+' · SHA256 '+c.source_sha256,result);}
                   }
                  }catch{if(g===generation)result.textContent='Telaah tertahan; sumber atau kontrak belum terverifikasi.';}finally{discover.disabled=screen.disabled=false;}
                 }
                 discover.addEventListener('click',()=>void review('discover'));screen.addEventListener('click',()=>void review('screen'));
                }
                const cp=node('details',null,apd);node('summary','Konteks ketentuan terpilih 2026–2027',cp);
                const ordered=[];
                for(const family of ['RKPD','APBD']){
                  const l=expected.find(d=>d.family===family&&d.target_year===2026),r=expected.find(d=>d.family===family&&d.target_year===2027);
                  for(const topic of new Set([...l.clauses.map(x=>x.topic),...r.clauses.map(x=>x.topic)])){
                    const a=l.clauses.find(x=>x.topic===topic)??null,b=r.clauses.find(x=>x.topic===topic)??null;
                    ordered.push({family,topic,state:!a||!b?'NO_COUNTERPART_IN_SELECTED_SAMPLE':a.meaning===b.meaning?'SAME_SELECTED_TOPIC_CONTEXT':'SELECTED_CONTEXT_CHANGED_REVIEW_REQUIRED',earlier:a,later:b});
                  }
                }
                if(!docEq(ap.selected_cross_year_context,ordered))throw Error('annual policy cross-year contract');
                for(const d of expected){node('p',d.family+' '+d.target_year+' · '+d.instrument+' · SHA-256 '+d.sha256,cp);apLink(cp,d,d.annex.page,'Lampiran resmi');for(const cl of d.clauses){const row=node('p',cl.locator+' · '+cl.meaning,cp);apLink(row,d,cl.witness.page,'Halaman '+cl.witness.page);}}
                for(const v of ordered)node('p',v.family+' · '+v.topic+' · '+v.state,cp);
                node('p','Perbedaan hanya pada konteks klausul yang ditelaah, bukan inventaris lengkap perubahan hukum. Ketentuan tahun lama tidak otomatis berlaku pada tahun tujuan. Angka tetap tertahan.',apd);
               }
               if(h.selected_861_primary_visual_context){
                const p=h.selected_861_primary_visual_context;
                if(p.numeric_admission!==0||p.production_admission!=='DENIED')throw Error('primary context admission');
                if(p.state==='PRIMARY_PUBLIC_COPY_VISUAL_REVIEW_ONLY'){
                 const r=p.receipt;
                 if(p.schema!=='PI_861_PRIMARY_VISUAL_CONTEXT_REVIEW_V1'||!r||r.schema!=='PI_861_PRIMARY_VISUAL_CONTEXT_V1'||r.hierarchy?.subactivity_code!==h.code||r.source_url!=="https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf"||r.previous_hosted_source_sha256!=="B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD"||r.hash_basis!=='PRIOR_HOSTED_PIN_NOT_REHASHED_IN_VISUAL_REVIEW'||r.declared_effective_date!=='2026-05-07'||r.signature_authentication!=='NOT_PERFORMED'||r.code_deactivation_status!=='NOT_VERIFIED'||r.legal_applicability!=='NOT_ASSESSED'||p.effective_version_selected!==false||p.legal_applicability!=='NOT_ASSESSED'||r.numeric_admission!==0||r.production_admission!=='DENIED')throw Error('primary visual context contract');
                 const d=node('details',null,section);node('summary','Telaah visual sumber primer 861/2026 — hierarki dan waktu',d);
                 node('p','Naskah mencantumkan tanggal berlaku 7 Mei 2026 (halaman 5). Dasar pemutakhiran yang dirujuk: '+r.authority_reference+'.',d);
                 node('p','Program '+r.hierarchy.program_code+' · '+r.hierarchy.program_label+'; kegiatan '+r.hierarchy.activity_code+' · '+r.hierarchy.activity_label+'; subkegiatan '+r.hierarchy.subactivity_code+' · '+r.hierarchy.subactivity_label+' · satuan '+r.hierarchy.unit+'.',d);
                 node('p','Diktum Keempat: konteks penonaktifan perencanaan mulai 2026, penganggaran 2026/2027, pelaporan 2027/2028; hanya jika lampiran mengikat kode. Penyebutan tahun bukan bukti keberlakuan untuk objek tertentu.',d);
                 for(const page of [1,4,5,6,1674,1675]){const a=node('a','Sumber resmi · halaman '+page,d);a.href=r.source_url+'#page='+page;a.target='_blank';a.rel='noopener noreferrer';}
                 node('p','Telaah visual atas salinan resmi; hash merujuk pin hosted sebelumnya, tidak dihitung ulang pada telaah visual ini. Autentikasi tanda tangan, status penonaktifan dan keberlakuan hukum spesifik masih terbuka.',d);
                 node('p','Kontrol pembanding: kode '+r.planning_deactivation_example.code+' tercantum pada bagian II.C penonaktifan perencanaan kabupaten/kota, halaman 2562. Bukti ini berbeda dari daftar pemutakhiran kode persampahan.',d);
                 const ex=node('a','Periksa contoh penonaktifan · halaman 2562',d);ex.href=r.source_url+'#page=2562';ex.target='_blank';ex.rel='noopener noreferrer';
                 const root=node('a','Metadata resmi Permendagri 90/2019',d);root.href='https://peraturan.bpk.go.id/Details/139075/permendagri-no-90-tahun-2019';root.target='_blank';root.rel='noopener noreferrer';
                }else if(p.state==='PRIMARY_PLANNING_DEACTIVATION_ROW_REVIEW_ONLY'){
                 const r=p.receipt,e=r?.planning_deactivation_example;
                 if(p.schema!=='PI_861_PRIMARY_VISUAL_CONTEXT_REVIEW_V1'||!e||e.code!==h.code||e.code!=='1.01.02.2.01.0002'||e.page!==2562||e.annex_section!=='II.C'||e.role!=='PLANNING'||e.from_year!==2026||r.source_url!=="https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf"||r.previous_hosted_source_sha256!=="B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD"||p.planning_year_match!==(p.target_year>=2026)||p.budget_reporting_relation!=='NOT_ESTABLISHED_FOR_PLANNING_CODE'||p.effective_version_selected!==false||p.legal_applicability!=='NOT_ASSESSED'||r.numeric_admission!==0||r.production_admission!=='DENIED')throw Error('deactivation visual context contract');
                 const d=node('details',null,section);node('summary','Telaah penonaktifan perencanaan 861/2026',d);node('p',e.code+' · '+e.label+' · bagian II.C; tahun '+p.target_year+(p.planning_year_match?' sesuai rentang diktum perencanaan.':' sebelum rentang diktum perencanaan.'),d);
                 node('p','Kandidat bukti untuk perencanaan kabupaten/kota; tidak mengesahkan hubungan penganggaran/pelaporan atau keberlakuan hukum.',d);const a=node('a','Sumber resmi · halaman 2562',d);a.href=r.source_url+'#page=2562';a.target='_blank';a.rel='noopener noreferrer';
                }else if(!['NO_PRIMARY_VISUAL_CONTEXT','OUTSIDE_SELECTED_CODE_SCOPE'].includes(p.state)||p.receipt!==null)throw Error('primary context state');
               }
               if(h.scoped_authority_crosswalk){
                const g=h.scoped_authority_crosswalk;
                if(g.schema!=='PI_GKI_SCOPED_AUTHORITY_REVIEW_V1'||g.numeric_admission!==0||g.production_admission!=='DENIED'||g.legal_applicability!=='NOT_ASSESSED'||g.semantic_identity!=='NOT_ESTABLISHED'||g.organization_identity!=='DOCUMENT_CONTEXT_ONLY'||g.fiscal_organization_binding!=='NOT_ESTABLISHED')throw Error('GKI crosswalk guards');
                if(g.state==='SCOPED_TYPED_CROSSWALK_REVIEW_REQUIRED'){
                 const e=g.evidence;
                 if(!e||e.schema!=='PI_GKI_SCOPED_AUTHORITY_EVIDENCE_V1'||e.scope_code!==h.code||e.year!==2026||e.jurisdiction!=='ID-DIY-YOG'||e.legal_applicability!=='NOT_ASSESSED'||e.numeric_admission!==0||e.production_admission!=='DENIED'||!Array.isArray(g.edges)||!Array.isArray(e.provisions)||!Array.isArray(e.fiscal))throw Error('GKI crosswalk evidence');
                 const expected={"schema":"PI_GKI_SCOPED_AUTHORITY_EVIDENCE_V1","observed_on":"2026-12-15","jurisdiction":"ID-DIY-YOG","scope_code":"2.11.11.2.01.0004","year":2026,"planning":{"source_sha256":"836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD","source_url":"https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","archive":"963AE3415C420E4E805A5C322A29246810D3FB6EC76320F4441C75DDE05230A8","target_page":101,"hierarchy_page":105,"organization_page":13,"source_basis":"PRIOR_OWNER_HASH_AND_LIVE_PAGE_REVIEW_NOT_REHASHED","organization":"Dinas Lingkungan Hidup Kota Yogyakarta","indicator_unit":"Kelompok","indicator":"Jumlah Masyarakat, Kelompok Masyarakat atau Para Pihak Lainnya yang Terlibat Aktif dalam Kegiatan Pengelolaan Sampah Berbasis Masyarakat","artifact":"RENSTRA"},"provisions":[{"id":"UU23_212_4","instrument":"UU 23/2014","locator":"Pasal 212 ayat (4)","url":"https://jdih.kemenkeu.go.id/api/download/fulltext/2014/23TAHUN2014UU.htm","basis":"OFFICIAL_HTML_ORIGINAL_VERSION","meaning":"Pengaturan rincian organisasi dan tugas perangkat daerah melalui Perkada.","page":null},{"id":"PP18_4","instrument":"PP 18/2016","locator":"Pasal 4","url":"https://peraturan.bpk.go.id/Download/27237/PP%20Nomor%2018%20Tahun%202016.pdf","basis":"OFFICIAL_PDF_PAGE_TEXT_OBSERVED_NOT_BYTE_PINNED","meaning":"Perkada menetapkan kedudukan, susunan, tugas, fungsi dan tata kerja perangkat daerah.","page":6},{"id":"PW37_48_49_50","instrument":"Perwali Yogyakarta 37/2023","locator":"Pasal 48–50","url":"https://jdih.jogjakota.go.id/asset/naskah/2023pw3405037.pdf","basis":"OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED","meaning":"DLH mempunyai bidang pengelolaan persampahan dan tugas serta fungsi lingkungan hidup.","page":18},{"id":"PW37_102","instrument":"Perwali Yogyakarta 37/2023","locator":"Pasal 102 huruf j","url":"https://jdih.jogjakota.go.id/asset/naskah/2023pw3405037.pdf","basis":"OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED","meaning":"Pencabutan Perwali 104/2021; penutup daftar pada halaman 37.","page":36},{"id":"PW37_103","instrument":"Perwali Yogyakarta 37/2023","locator":"Pasal 103","url":"https://jdih.jogjakota.go.id/asset/naskah/2023pw3405037.pdf","basis":"OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED","meaning":"Tanggal berlaku tertulis 1 Januari 2023; penetapan dan pengundangan 27 April 2023.","page":37},{"id":"PW17_I","instrument":"Perwali Yogyakarta 17/2024","locator":"Pasal I","url":"https://jdih.jogjakota.go.id/asset/naskah/2024pw3405017.pdf","basis":"OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED","meaning":"Perubahan terbatas Lampiran I angka I dan VII serta Lampiran III angka V; tidak menyebut Pasal 48–50 atau Lampiran X.","page":2},{"id":"PW17_II","instrument":"Perwali Yogyakarta 17/2024","locator":"Pasal II","url":"https://jdih.jogjakota.go.id/asset/naskah/2024pw3405017.pdf","basis":"OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED","meaning":"Mulai berlaku pada pengundangan 7 Februari 2024.","page":3},{"id":"PM90_METADATA","instrument":"Permendagri 90/2019","locator":"Metadata JDIH BPK","url":"https://peraturan.bpk.go.id/Details/139075/permendagri-no-90-tahun-2019","basis":"OFFICIAL_METADATA_ONLY_PDF_ACCESS_HOLD","meaning":"Tercatat berlaku 1 Januari 2020; teks primer Pasal 6 belum diverifikasi.","page":null},{"id":"UU23_272_273_277","instrument":"UU 23/2014","locator":"Pasal 272, 273, 277","url":"https://jdih.kemenkeu.go.id/api/download/fulltext/2014/23TAHUN2014UU.htm","basis":"OFFICIAL_HTML_ORIGINAL_VERSION","meaning":"Renstra dan Renja perangkat daerah serta pendelegasian tata cara perencanaan kepada Peraturan Menteri. Rantai perubahan UU belum diverifikasi seluruhnya.","page":null},{"id":"PM86_13","instrument":"Permendagri 86/2017","locator":"Pasal 13 ayat (1) dan (2)","url":"https://peraturan.bpk.go.id/Download/372669/Permendagri%20Nomor%2086%20Tahun%202017.pdf","basis":"OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED","meaning":"Renstra berpedoman pada RPJMD; Renja berpedoman pada Renstra dan RKPD.","page":16},{"id":"PM86_15","instrument":"Permendagri 86/2017","locator":"Pasal 15 ayat (1)","url":"https://peraturan.bpk.go.id/Download/372669/Permendagri%20Nomor%2086%20Tahun%202017.pdf","basis":"OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED","meaning":"Perangkat daerah menyusun Renstra dan Renja.","page":17}],"fiscal":[{"instrument":"PERWALI74_2025","source_sha256":"E4AAA45F33B7254FDB7BBE3A0BC456999FD2CE3E19D8C07B874C640A5E1DEE24","heading_page":384,"state":"PRIOR_OWNER_RECONCILIATION_SELECTED_SECTION","rows":[{"code":"5.1.02.01.001.00025","page":384,"text_sha256":"D40B2FF96498F56C61FA09AB179C8B5CAB9511565AE8287BD6C931E067D07B60"},{"code":"5.1.02.01.001.00026","page":384,"text_sha256":"F052EF8AB7FC294A030FD1407DF98FED18C4D3730F95FC5F909F65EE3E400C7F"},{"code":"5.1.02.01.001.00052","page":384,"text_sha256":"70F02E2F16AC689429D6E6B723B545FF1BA025D4B0C4C2440B4E8E73D35936CB"},{"code":"5.1.02.02.001.00086","page":384,"text_sha256":"24D11211795C93E532B10869DB1FFEF452397B8547A1774E14B51FB433E418D3"},{"code":"5.1.02.02.009.00013","page":385,"text_sha256":"74765F96FB1AF90A1AE2A2DF718BF243807F23CADFF5543B4EDDC851AFFC4FA7"},{"code":"5.1.02.05.002.00001","page":385,"text_sha256":"5056108FDCD269C7B0C9FF50607AE4A3527F082B116B040B8B50676CD87E478E"}],"archive":"11872792020C4D46559756BA613B35AE01BC569AE8BCDD5F52CC2F858F06287F"},{"instrument":"PERWALI12_2026","source_sha256":"4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA","heading_page":561,"state":"PRIOR_OWNER_RECONCILIATION_SELECTED_SECTION","rows":[{"code":"5.1.02.01.001.00025","page":561,"text_sha256":"B7F9E08F965052495DCA3E10D484DA8A5DABB35101CA8A4E77FA4584E5CB566D"},{"code":"5.1.02.01.001.00026","page":561,"text_sha256":"A3B9F22751FA3354CBC928EA6CCFF80158D22D8A6CA61C38BEF4D8926B99738A"},{"code":"5.1.02.01.001.00052","page":561,"text_sha256":"6C8C9CE426DAE0C11C442DE630CA9CE660485DDA20FED4346124CD9110573372"},{"code":"5.1.02.02.001.00086","page":561,"text_sha256":"125DB3B27F901002C9C29193C065BF4A357ADC4F86B8333CC9CF41337DF6BEF6"},{"code":"5.1.02.02.009.00013","page":561,"text_sha256":"71B9BB5707BE7796F1681D5148A4FE15F337996516377633DEEA4A0A04A59E1A"},{"code":"5.1.02.05.002.00001","page":561,"text_sha256":"B5A107C236A8A2BA359384A6238272FE7C0CF913FC61A31C2C1CE72BE586747C"}],"archive":"BD0C8E334104AC062A39EC5BFF743FC12FCF08D935B212B34FBA356F4930CD20"}],"fiscal_basis":"PRIOR_OWNER_RECEIPT_NOT_LIVE_REPLAY_NO_OPD_BINDING","legal_applicability":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED","comparators":[{"artifact":"RENJA","sha256":"4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901","page":58,"archive":"83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6"},{"artifact":"RKPD","sha256":"56397218C338B0C44915141D58E5733B653B466BC5F54C78C06372C1D5C68E90","page":572,"archive":"066BA2A79D949D2E3114A7E1FCAA41948D431F39FC40FE69602A929B9DC60874"}]};
                 if(JSON.stringify(e)!==JSON.stringify(expected))throw Error('GKI crosswalk receipt drift');
                 const d=node('details',null,section);node('summary','Crosswalk organisasi, norma dan rekening — telaah sumber',d);
                 node('p',e.planning.organization+' · '+e.scope_code+' · '+e.planning.indicator+' · '+e.planning.indicator_unit,d);
                 node('p','Konteks organisasi tingkat dokumen, bukan identitas OPD pada setiap baris. Hubungan normatif jenis dokumen tidak membuktikan kepatuhan atau kesetaraan target.',d);
                 function link(label,url){const a=node('a',label,d);a.href=url;a.target='_blank';a.rel='noopener noreferrer';}
                 for(const p of [e.planning.organization_page,e.planning.target_page,e.planning.hierarchy_page])link('Renstra tersimpan · halaman '+p,'/api/document-evidence/'+e.planning.archive+'/original#page='+p);
                 for(const p of e.provisions){node('p',p.instrument+' · '+p.locator+' · '+p.meaning+' ['+p.basis+']',d);link('Sumber resmi '+p.instrument,p.url+(p.page?'#page='+p.page:''));}
                 for(const x of g.edges){node('p',x.from+' → '+x.to+' · '+x.type+' · '+x.state,d);}
                 for(const f of e.fiscal){node('p',f.instrument+' · '+f.rows.length+' rekening terpilih · receipt historis, bukan replay terbaru.',d);for(const r of f.rows)link(r.code+' · halaman '+r.page,'/api/document-evidence/'+f.archive+'/original#page='+r.page);}
                 if(g.fiscal_organization_context){
                  const ctx=g.fiscal_organization_context;
                  const expectedContext={"schema":"PI_GKI_OPD_CONTEXT_RECONCILED_V1","scope_code":"2.11.11.2.01.0004","year":2026,"jurisdiction":"ID-DIY-YOG","organization_code":"2.11.0.00.0.00.01.0000","basis":"OWNER_REPORTED_HASH_PINNED_TEXT_LAYER_CONTEXT_NOT_PDF_GEOMETRY","source_receipt":"PI_GKI_OPD_context_v2_1797353935631708800.json","source_paste_sha256":"1724eca4c888dc59496aff4f299e8099030ffd16c633b63b23a56a396775d964","versions":[{"instrument":"PERWALI74_2025","archive":"11872792020C4D46559756BA613B35AE01BC569AE8BCDD5F52CC2F858F06287F","source_sha256":"E4AAA45F33B7254FDB7BBE3A0BC456999FD2CE3E19D8C07B874C640A5E1DEE24","headers":[{"page":376,"line":49,"literal":"Organisasi            : 2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup","line_sha256":"EBA18692EA1928A3A5C89E69E87EF434DE4F7808B8BA5710926E6B4ED0DC23C4","kind":"EXPLICIT_ORGANIZATION_HEADER","role":"Organisasi","codes":["2.11.0.00.0.00.01.0000"],"dlh":true,"label":"2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup"},{"page":376,"line":51,"literal":"Unit Organisasi       : 2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup","line_sha256":"6FD565C1333AE2C74520C1290D6040F40D753744E78054030B8A0FDF032C785A","kind":"EXPLICIT_ORGANIZATION_HEADER","role":"Unit Organisasi","codes":["2.11.0.00.0.00.01.0000"],"dlh":true,"label":"2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup"}],"target_page":384,"target_line":61,"section_end":[385,11],"source_prefix":[1,386],"rows":[{"code":"5.1.02.01.001.00025","page":384,"text_sha256":"D40B2FF96498F56C61FA09AB179C8B5CAB9511565AE8287BD6C931E067D07B60"},{"code":"5.1.02.01.001.00026","page":384,"text_sha256":"F052EF8AB7FC294A030FD1407DF98FED18C4D3730F95FC5F909F65EE3E400C7F"},{"code":"5.1.02.01.001.00052","page":384,"text_sha256":"70F02E2F16AC689429D6E6B723B545FF1BA025D4B0C4C2440B4E8E73D35936CB"},{"code":"5.1.02.02.001.00086","page":384,"text_sha256":"24D11211795C93E532B10869DB1FFEF452397B8547A1774E14B51FB433E418D3"},{"code":"5.1.02.02.009.00013","page":385,"text_sha256":"74765F96FB1AF90A1AE2A2DF718BF243807F23CADFF5543B4EDDC851AFFC4FA7"},{"code":"5.1.02.05.002.00001","page":385,"text_sha256":"5056108FDCD269C7B0C9FF50607AE4A3527F082B116B040B8B50676CD87E478E"}],"no_intervening_recognized_organization_marker":true,"prior_page_text_pin":"PASS"},{"instrument":"PERWALI12_2026","archive":"BD0C8E334104AC062A39EC5BFF743FC12FCF08D935B212B34FBA356F4930CD20","source_sha256":"4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA","headers":[{"page":539,"line":53,"literal":"Organisasi           : 2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup","line_sha256":"766B2B2868AD64301BEFFAC2792185E8B2DA5B956BA2AC30D6BDB6D351132717","kind":"EXPLICIT_ORGANIZATION_HEADER","role":"Organisasi","codes":["2.11.0.00.0.00.01.0000"],"dlh":true,"label":"2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup"},{"page":539,"line":55,"literal":"Unit Organisasi      : 2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup","line_sha256":"653DCF9161F91C734B359E99684C92948CEDAA4968D17F50666692BD7A22E35B","kind":"EXPLICIT_ORGANIZATION_HEADER","role":"Unit Organisasi","codes":["2.11.0.00.0.00.01.0000"],"dlh":true,"label":"2.11.0.00.0.00.01.0000 Dinas Lingkungan Hidup"}],"target_page":561,"target_line":17,"section_end":[561,83],"source_prefix":[1,563],"rows":[{"code":"5.1.02.01.001.00025","page":561,"text_sha256":"B7F9E08F965052495DCA3E10D484DA8A5DABB35101CA8A4E77FA4584E5CB566D"},{"code":"5.1.02.01.001.00026","page":561,"text_sha256":"A3B9F22751FA3354CBC928EA6CCFF80158D22D8A6CA61C38BEF4D8926B99738A"},{"code":"5.1.02.01.001.00052","page":561,"text_sha256":"6C8C9CE426DAE0C11C442DE630CA9CE660485DDA20FED4346124CD9110573372"},{"code":"5.1.02.02.001.00086","page":561,"text_sha256":"125DB3B27F901002C9C29193C065BF4A357ADC4F86B8333CC9CF41337DF6BEF6"},{"code":"5.1.02.02.009.00013","page":561,"text_sha256":"71B9BB5707BE7796F1681D5148A4FE15F337996516377633DEEA4A0A04A59E1A"},{"code":"5.1.02.05.002.00001","page":561,"text_sha256":"B5A107C236A8A2BA359384A6238272FE7C0CF913FC61A31C2C1CE72BE586747C"}],"no_intervening_recognized_organization_marker":true,"prior_page_text_pin":"PASS"}],"numeric_admission":0,"legal_applicability":"NOT_ASSESSED","semantic_identity":"NOT_ESTABLISHED","production_admission":"DENIED"};
                  if(JSON.stringify(ctx)!==JSON.stringify(expectedContext))throw Error('GKI OPD context drift');
                  const org=node('details',null,d);node('summary','Konteks OPD dalam dua versi APBD — bukti text layer',org);
                  node('p','Dinas Lingkungan Hidup · '+ctx.organization_code+' · '+ctx.scope_code,org);
                  for(const v of ctx.versions){
                   node('p',v.instrument+' · '+v.rows.length+' rekening · header organisasi dan unit organisasi mendahului subkegiatan.',org);
                   for(const p of v.headers){node('p','Halaman '+p.page+', baris '+p.line+' · '+p.literal,org);const a=node('a','Buka halaman header OPD',org);a.href='/api/document-evidence/'+v.archive+'/original#page='+p.page;a.target='_blank';a.rel='noopener noreferrer';}
                   const a=node('a','Buka halaman subkegiatan '+v.target_page,org);a.href='/api/document-evidence/'+v.archive+'/original#page='+v.target_page;a.target='_blank';a.rel='noopener noreferrer';
                   node('p','SHA-256 PDF: '+v.source_sha256,org);
                  }
                  node('p','Dua kandidat konteks berdasarkan receipt owner: tidak ada pergantian organisasi terdeteksi dalam cakupan yang ditelaah. Bukan verifikasi ulang geometri PDF, identitas semantik, keberlakuan hukum, atau persetujuan angka.',org);
                 }
                 const nr=g.normative_rule_review;
                 const rootExpected={"schema":"PI_NOMENCLATURE_NORMATIVE_ROOT_V1","observed_on":"2026-12-16","instrument":"Permendagri 90/2019","metadata_url":"https://peraturan.bpk.go.id/Details/139075/permendagri-no-90-tahun-2019","text_url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","alternate_text_url":"https://stunting.go.id/wp-content/uploads/2021/02/Permendagri-No-90-Tahun-2019-Klasifikasi-Kodefikasi-dan-Nomenklatur.pdf","basis":"OFFICIAL_INDEXED_PDF_TEXT_AND_METADATA_NOT_BYTE_OR_VISUAL_VERIFIED","effective_date":"2020-01-01","provisions":[{"article":"2(2)","page":3,"meaning":"Klasifikasi digunakan sepanjang tahap perencanaan dan pengelolaan keuangan daerah; daftar tahapan berlanjut pada halaman 4."},{"article":"3(4)","page":4,"meaning":"Klasifikasi organisasi mengikuti susunan perangkat daerah."},{"article":"3(7)","page":5,"meaning":"Rekening memiliki enam jenjang kode dari akun hingga subrincian objek."},{"article":"4(2)","page":5,"meaning":"Nomenklatur menjadi acuan baku penyusunan dokumen daerah."},{"article":"6(1)-(2)","page":6,"meaning":"Menteri memutakhirkan nomenklatur melalui verifikasi dan validasi berdasarkan usulan, perubahan kebijakan atau peraturan."},{"article":"7(1)","page":6,"meaning":"Tim pemutakhiran dibentuk dengan keputusan Menteri."},{"article":"8","page":6,"meaning":"Penyesuaian bertahap terhadap nomenklatur rencana jangka menengah yang ditetapkan sebelumnya; lanjutan pada halaman 7."},{"article":"10","page":7,"meaning":"Tanggal mulai berlaku 1 Januari 2020."}],"linked_instrument":"KMD-861-2026","linked_instrument_basis":"MENIMBANG_A_REFERS_TO_PASAL_6_AND_LAMPIRAN_A_4_VISUAL_P1","signature_authentication":"NOT_PERFORMED","legal_applicability":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"};
                 function validRule(v){return v?.schema==='PI_SCOPED_NOMENCLATURE_RULE_REVIEW_V1'&&v.legal_applicability==='NOT_ASSESSED'&&v.semantic_identity==='NOT_ESTABLISHED'&&v.effective_version_selected===false&&v.numeric_admission===0&&v.production_admission==='DENIED'&&v.date_basis==='REQUESTED_REVIEW_CUTOFF_NOT_DOCUMENT_DATE'&&v.declared_effective_date==='2026-05-07'&&v.jurisdiction_level==='KABUPATEN_KOTA'&&JSON.stringify(v.root)===JSON.stringify(rootExpected);}
                 const controls=[['2.11.11.2.01.0004','PLANNING','2026-05-07','UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE',1675],['1.01.02.2.01.0002','PLANNING','2026-05-06','BEFORE_DECLARED_EFFECTIVE_DATE',2562],['1.01.02.2.01.0002','PLANNING','2026-05-07','POTENTIAL_CONFLICT_REVIEW',2562],['1.01.02.2.01.0002','BUDGET','2026-05-07','ROLE_ANNEX_NOT_BOUND',2562]];
                 if(!validRule(nr?.actual_case)||nr.actual_case.code!==h.code||nr.actual_case.target_year!==2026||nr.actual_case.role!=='PLANNING'||nr.actual_case.as_of!==null||nr.actual_case.annex_page!==1675||nr.actual_case.state!=='REVIEW_CUTOFF_REQUIRED'||!Array.isArray(nr.controls)||nr.controls.length!==4||!nr.controls.every((v,i)=>validRule(v)&&v.target_year===2026&&JSON.stringify([v.code,v.role,v.as_of,v.state,v.annex_page])===JSON.stringify(controls[i])))throw Error('GKI normative rule drift');
                 const nd=node('details',null,d);node('summary','Norma induk dan evaluasi aturan bertanggal',nd);
                 node('p','Permendagri 90/2019 · teks PDF terindeks resmi, belum diverifikasi ulang secara visual atau hash byte; berlaku 1 Januari 2020 menurut metadata JDIH BPK.',nd);
                 for(const p of rootExpected.provisions){node('p','Pasal '+p.article+' · '+p.meaning,nd);const a=node('a','Teks sumber · halaman '+p.page,nd);a.href=rootExpected.text_url+'#page='+p.page;a.target='_blank';a.rel='noopener noreferrer';}
                 node('p','Kepmendagri 861/2026 merujuk Pasal 6 dan Lampiran A angka 4; naskah menyatakan berlaku 7 Mei 2026. Tanggal evaluasi tidak sama dengan tanggal dokumen.',nd);
                 node('p','Kasus aktual '+nr.actual_case.code+' · '+nr.actual_case.state+' · tanggal dokumen/cutoff belum ditetapkan; tidak ada putusan hukum.',nd);
                 node('p','Kontrol aturan (skenario, bukan hasil audit dokumen aktual):',nd);
                 for(const v of nr.controls){node('p',v.code+' · '+v.role+' · '+v.as_of+' · '+v.state,nd);const a=node('a','Lampiran 861/2026 · halaman '+v.annex_page,nd);a.href="https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf"+'#page='+v.annex_page;a.target='_blank';a.rel='noopener noreferrer';}
                 const tr=g.temporal_review,te={"schema":"PI_GKI_DOCUMENT_TEMPORAL_OBSERVATIONS_V1","observed_on":"2026-12-16","basis":"LIVE_OFFICIAL_PDF_VISUAL_NOT_BYTE_MATCHED_TO_LOCAL_ARCHIVE","documents":[{"artifact":"RENSTRA","expected_archive_source_sha256":"836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD","url":"https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","date_page":2,"date_role":"PREFACE_DATE","precision":"DAY","earliest":"2025-09-15","latest":"2025-09-15","literal":"Yogyakarta, 15 September 2025","references":[]},{"artifact":"RENJA","expected_archive_source_sha256":"4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901","url":"https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf","date_page":3,"date_role":"PREFACE_YEAR_WITH_UNFILLED_DAY_MONTH","precision":"YEAR","earliest":"2025-01-01","latest":"2025-12-31","literal":"Yogyakarta, … 2025","references":[{"page":3,"instrument_literal":"900.1.15.5-3406 Tahun 2024","ordinal_literal":"Perubahan Kedua"},{"page":7,"instrument_literal":"900.1.15.5-1317 Tahun 2024","ordinal_literal":"Perubahan Kedua"}]}],"legal_applicability":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"};
                 if(tr?.schema!=='PI_GKI_TEMPORAL_REVIEW_V1'||tr.observed_on!==te.observed_on||tr.review_date_basis!=='FIXED_SOURCE_OBSERVATION_CUTOFF_NOT_ADOPTION_DATE'||tr.legal_applicability!=='NOT_ASSESSED'||tr.semantic_identity!=='NOT_ESTABLISHED'||tr.numeric_admission!==0||tr.production_admission!=='DENIED'||!validRule(tr.review_case)||tr.review_case.code!==h.code||tr.review_case.target_year!==2026||tr.review_case.role!=='PLANNING'||tr.review_case.as_of!==te.observed_on||tr.review_case.state!=='UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE'||!Array.isArray(tr.documents)||tr.documents.length!==2)throw Error('Temporal review guard');
                 const td=node('details',null,nd);node('summary','Konteks tanggal dan referensi dokumen aktual',td);
                 node('p','Cutoff penelaahan '+tr.observed_on+' · '+tr.review_case.state+' · bukan tanggal penetapan.',td);
                 if(!Array.isArray(g.sides)||g.sides.length!==2)throw Error('Temporal sides');
                 for(const [i,v] of tr.documents.entries()){
                  const expected=te.documents.find(x=>x.artifact===g.sides[i]);
                  if(!expected){if(v.state!=='NO_SCOPED_DATE_OBSERVATION'||v.observation!==null||v.adoption_date!==null||v.artifact!==null)throw Error('Temporal absent');node('p',g.sides[i]+' · tanggal belum tersedia',td);continue;}
                  if(v.artifact!==expected.artifact||v.state!=='LIVE_COPY_TEMPORAL_CONTEXT_ONLY'||v.adoption_date!==null||v.archive_visual_identity!=='NOT_VERIFIED'||v.legal_applicability!=='NOT_ASSESSED'||JSON.stringify(v.observation)!==JSON.stringify(expected)||v.range_state!=='BEFORE_DECLARED_EFFECTIVE_DATE'||v.reference_state!==(expected.references.length>1?'DISTINCT_INSTRUMENT_REFERENCES_REVIEW_REQUIRED':'NO_REFERENCE_CONFLICT_OBSERVED_IN_SELECTED_PAGES'))throw Error('Temporal document evidence');
                  node('p',v.artifact+' · '+expected.literal+' · '+expected.precision+' · '+v.range_state+' · '+v.reference_state,td);
                  const a=node('a','Salinan web · halaman '+expected.date_page,td);a.href=expected.url+'#page='+expected.date_page;a.target='_blank';a.rel='noopener noreferrer';
                  for(const ref of expected.references){node('p',ref.instrument_literal+' · '+ref.ordinal_literal,td);const b=node('a','Referensi · halaman '+ref.page,td);b.href=expected.url+'#page='+ref.page;b.target='_blank';b.rel='noopener noreferrer';}
                 }
                 node('p','Observasi web awal dipertahankan sebagai histori; lihat bukti visual versi yang ditelaah pada panel berikut. Tahun atau kata pengantar bukan tanggal penetapan.',td);
                 const db=g.document_binding_review,be={"schema":"PI_GKI_DOCUMENT_BINDING_VISUAL_V1","scope_code":"2.11.11.2.01.0004","year":2026,"jurisdiction":"ID-DIY-YOG","reviewed_on":"2026-12-17","receipt_name":"PI_M07_document_binding_1797509107265140700.json","receipt_sha256":"F4B820A2101FD9684C1BC02CB28F1829C31C2DD7725DBDCE8A3408732AC336D1","bundle_sha256":"5E0B48693B9F04242DDF3B070B4FCBBC41C933126DBD0485E5C031EC76C44C01","basis":"OWNER_HASH_PINNED_PDF_RENDER_REVIEW_13_JPEG_HASHES_MATCH","documents":[{"artifact":"RENSTRA","source_sha256":"836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD","archive":"963AE3415C420E4E805A5C322A29246810D3FB6EC76320F4441C75DDE05230A8","url":"https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","date_role":"PREFACE_DATE","date_literal":"15 September 2025","date_precision":"DAY","date_visual":{"page":2,"jpeg_sha256":"2B4DCCE784FC2740292E8D29FBAF27E001B6CCF283F4F85FF203F739E9437DD3"},"target_visual":{"page":101,"jpeg_sha256":"3B6F149A11774FA2DE3339D9BB3C25A75863E6DFC4ECA11B0F5CEF75A08A798B"},"target_raw":"45","unit":"Kelompok","target_role":"2026_TARGET_HEADER_VISUALLY_CONFIRMED","adoption_date":null,"references":[]},{"artifact":"RENJA","source_sha256":"4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901","archive":"83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6","url":"https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf","date_role":"PREFACE_YEAR_WITH_UNFILLED_DAY_MONTH","date_literal":"2025 (hari dan bulan kosong)","date_precision":"YEAR","date_visual":{"page":3,"jpeg_sha256":"A53C72EEBBC35EA948E8D833B3EC4C161CABEFF31BEB915B5DE824ECC94A30F1"},"target_visual":{"page":58,"jpeg_sha256":"D818E93F3E32F194806EE7ECEA9B6F5B3856711B8CF65A4FF7C3C426CBD2EABE"},"target_raw":"27","unit":"Kelompok","target_role":"SELECTED_ROW_LITERAL_COLUMN_HEADER_NOT_IN_RENDER","adoption_date":null,"references":[{"literal":"900.1.15.5-3406 Tahun 2024","visual":{"page":3,"jpeg_sha256":"A53C72EEBBC35EA948E8D833B3EC4C161CABEFF31BEB915B5DE824ECC94A30F1"}},{"literal":"900.1.15.5-1317 Tahun 2024","visual":{"page":7,"jpeg_sha256":"58FD0AAC0F0F1E4766F6525A0AE113AEB1056B154A44DA325164817B20C9876F"}}]}],"annex_observations":[{"instrument":"Perwali 47/2025","source_sha256":"10FF7F1CF7353B3CF6BDABB9AA3C1BCE62639720DA894877601C2C988010F224","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf","instrument_date_literal":"2025-09-15","date_basis":"OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL","visual":{"page":1390,"jpeg_sha256":"963A04A3338AE823609FE63E6735FA9C59191F068545938B442A7ACE1B3F951B"},"relation":"EXACT_SELECTED_PAGE_TEXT_AND_VISUAL_MATCH","matches_document":"RENSTRA","target_raw":"45","target_role":"TARGET_2026","unit":"Kelompok","annual_before_raw":null,"annual_after_raw":null,"amount_observations":[{"role":"PAGU_INDIKATIF_2026","raw":"1.404.846.250"}]},{"instrument":"Perwali 42/2025","source_sha256":"6594EF5EDC6B439DAC4A5D19735F9B34E911980C5AA33C6B2F5EC7BE85E5938F","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","instrument_date_literal":"2025-08-07","date_basis":"OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL","visual":{"page":2027,"jpeg_sha256":"01B697C21D4DD4FDC2ECA2B87546E033EDB0D7177E23BEE517516944BF805492"},"relation":"EXACT_SELECTED_ROW_TEXT_AND_VISUAL_MATCH","matches_document":"RENJA","target_raw":"27","target_role":"SELECTED_ROW_LITERAL_COLUMN_HEADER_NOT_IN_RENDER","unit":"Kelompok","annual_before_raw":null,"annual_after_raw":null,"amount_observations":[{"role":"ROW_AMOUNT_COLUMN_HEADER_NOT_IN_RENDER","raw":"1.143.846.250,00"}]},{"instrument":"Perwali 42/2025","source_sha256":"6594EF5EDC6B439DAC4A5D19735F9B34E911980C5AA33C6B2F5EC7BE85E5938F","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","instrument_date_literal":"2025-08-07","date_basis":"OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL","visual":{"page":2058,"jpeg_sha256":"7E2C6688AE4437C3EF3BC401841B3467EA3393589CB3C49EFFE87FCC7D0C8CAE"},"relation":"DISTINCT_TABLE_OBSERVATION_SAME_CODE_DO_NOT_MERGE","matches_document":null,"target_raw":"45","target_role":"ROW_LITERAL_COLUMN_HEADER_NOT_IN_RENDER","unit":"Kelompok","annual_before_raw":null,"annual_after_raw":null,"amount_observations":[{"role":"ROW_AMOUNT_COLUMN_HEADER_NOT_IN_RENDER","raw":"1.404.846.250,00"},{"role":"OTHER_ROW_AMOUNT_COLUMN_HEADER_NOT_IN_RENDER","raw":"1.143.846.250,00"}]},{"instrument":"Kepwal 304/2026","source_sha256":"8E716BCDFEEAC0060FECB10346A6D3C907C8D77637AD5AB4C27ED2F69B96D3AD","url":"https://jdih.jogjakota.go.id/asset/naskah/2026kw3405304.pdf","instrument_date_literal":"2026-08-27","date_basis":"OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL","visual":{"page":929,"jpeg_sha256":"DF9089F946351D7F6B1486498A8736FF4793430FA26218D1F9D6ABF503CC51DF"},"narrative_visual":{"page":916,"jpeg_sha256":"B8FCCF4C9B07C3CD1E3FBDE8B8E61DC330C04D642FE3DA4C14A5C681C54066D9"},"relation":"SPLIT_SUFFIX_VISUAL_ROW_ROLE_CONFIRMED_NO_ANNUAL_TARGET","matches_document":null,"target_raw":"45","target_role":"TARGET_AKHIR_PERIODE_RENSTRA_OPD","unit":"Kelompok","annual_before_raw":null,"annual_after_raw":null,"annual_cell_basis":"BOTH_2026_TARGET_CELLS_VISUALLY_BLANK_NOT_ZERO","amount_observations":[{"role":"RKPD_2026","raw":"1.404.846.250"},{"role":"APBD_2026","raw":"1,020,366,250"},{"role":"RKPD_PERUBAHAN_2026","raw":"1,014,941,250"}]}],"normative_root":{"instrument":"Permendagri 90/2019","source_sha256":"B76974E6FFB8DB0A6B54F594C045F374B98A98790003DF531393CCD2F231FAAC","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","visuals":[{"page":6,"jpeg_sha256":"C93F9BBE9E42426EE82AFA20E48DE019067EC662488FC8E1094ED46E6C8E0EC5"},{"page":7,"jpeg_sha256":"56916ED8E70D79EBA3DD582D65D8A512870587C6AA30E121938142CD7045C4D9"},{"page":8,"jpeg_sha256":"193C89A8B3D929FD6F915BE8370CC695F38E6130063C5483DBDC13AB61015CF1"}],"visual_confirmed":["Pasal 6","Pasal 7","Pasal 8","Pasal 9","Pasal 10"],"effective_date_literal":"2020-01-01","enactment_date_literal":"2019-10-18","promulgation_date_literal":"2019-11-12","signature_authentication":"NOT_PERFORMED"},"legal_adoption":"NOT_ESTABLISHED","document_cutoff":null,"legal_applicability":"NOT_ASSESSED","semantic_identity":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"};
                 if(db?.schema!=='PI_GKI_DOCUMENT_BINDING_REVIEW_V1'||db.numeric_admission!==0||db.production_admission!=='DENIED'||db.legal_applicability!=='NOT_ASSESSED'||db.legal_adoption!=='NOT_ESTABLISHED'||db.semantic_identity!=='NOT_ESTABLISHED'||db.document_cutoff!==null||db.effective_version_selected!==false)throw Error('Document binding guards');
                 const selectedPair=g.sides.length===2&&g.sides.includes('RENSTRA')&&g.sides.includes('RENJA');
                 if(!selectedPair){if(db.state!=='OUTSIDE_SELECTED_PLANNING_PAIR'||db.evidence!==null)throw Error('Document binding scope');}
                 else {
                  if(db.state!=='SOURCE_BOUND_VISUAL_CONTEXT_REVIEW_REQUIRED'||JSON.stringify(db.evidence)!==JSON.stringify(be)||be.scope_code!==h.code||be.year!==2026)throw Error('Document binding receipt');
                  const bd=node('details',null,nd);node('summary','Bukti visual versi dan peran kolom dokumen',bd);
                  node('p','13 citra halaman cocok dengan hash receipt pemilik dan ditelaah. Kesamaan bagian dokumen bukan penetapan keberlakuan hukum.',bd);
                  function bindingLink(label,url){const a=node('a',label,bd);a.href=url;a.target='_blank';a.rel='noopener noreferrer';}
                  for(const x of be.documents){
                   node('p',x.artifact+' · '+x.date_literal+' · '+x.date_role+' · '+x.target_raw+' '+x.unit+' · '+x.target_role,bd);
                   bindingLink(x.artifact+' tersimpan · halaman '+x.date_visual.page,'/api/document-evidence/'+x.archive+'/original#page='+x.date_visual.page);
                   bindingLink(x.artifact+' tersimpan · halaman '+x.target_visual.page,'/api/document-evidence/'+x.archive+'/original#page='+x.target_visual.page);
                   for(const ref of x.references){node('p',ref.literal,bd);bindingLink(x.artifact+' tersimpan · halaman '+ref.visual.page,'/api/document-evidence/'+x.archive+'/original#page='+ref.visual.page);}
                  }
                  for(const x of be.annex_observations){
                   node('p',x.instrument+' · tanggal instrumen (kontrol teks) '+x.instrument_date_literal+' · halaman fisik '+x.visual.page+' · '+x.relation,bd);
                   node('p',x.target_raw+' '+x.unit+' · '+x.target_role,bd);
                   if(x.annual_cell_basis)node('p','Target 2026 sebelum: kosong · sesudah: kosong (bukan nol). 45 adalah target akhir periode RENSTRA OPD.',bd);
                   for(const a of x.amount_observations)node('p','Literal anggaran tertahan · '+a.role+' · '+a.raw,bd);
                   bindingLink('Lampiran resmi · halaman '+x.visual.page,x.url+'#page='+x.visual.page);
                   if(x.narrative_visual)bindingLink('Narasi perubahan · halaman '+x.narrative_visual.page,x.url+'#page='+x.narrative_visual.page);
                  }
                  const root=be.normative_root;
                  node('p',root.instrument+' · Pasal 6–10 ditelaah visual · mulai berlaku tertulis '+root.effective_date_literal+' · autentikasi tanda tangan tidak dilakukan.',bd);
                  for(const p of root.visuals)bindingLink('Permendagri 90/2019 · halaman '+p.page,root.url+'#page='+p.page);
                  node('p','Tanggal kata pengantar bukan tanggal penetapan; tanggal instrumen bukan tanggal adopsi salinan asli. Cutoff dokumen belum ditetapkan. Angka tetap tertahan, bukan hasil perbandingan numerik.',bd);
                 }
                 const hh=g.historical_harmonization,he={"schema":"PI_GKI_HISTORICAL_HARMONIZATION_V1","state":"SCOPED_REVIEW_REQUIRED","scope_code":"2.11.11.2.01.0004","year":2026,"jurisdiction":"ID-DIY-YOG","document_cutoff":null,"legal_adoption":"NOT_ESTABLISHED","effective_version_selected":false,"legal_applicability":"NOT_ASSESSED","legal_harmonization":"NOT_ASSESSED","semantic_identity":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED","reviewer_status":"NO_ACTIVE_DECISION","timeline":[{"as_of":"2025-08-07","date_basis":"TANGGAL_INSTRUMEN_PW42","source":{"instrument":"Perwali 42/2025","locator":"Tanggal instrumen (kontrol teks header)","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","page":null,"basis":"OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL"},"rule_state":"BEFORE_DECLARED_EFFECTIVE_DATE"},{"as_of":"2025-09-15","date_basis":"TANGGAL_INSTRUMEN_PW47_DAN_KATA_PENGANTAR_RENSTRA","source":{"instrument":"Perwali 47/2025","locator":"Tanggal instrumen (kontrol teks header)","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf","page":null,"basis":"OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL"},"rule_state":"BEFORE_DECLARED_EFFECTIVE_DATE"},{"as_of":"2026-05-06","date_basis":"SKENARIO_SEHARI_SEBELUM_TANGGAL_BERLAKU_861","source":{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},"rule_state":"BEFORE_DECLARED_EFFECTIVE_DATE"},{"as_of":"2026-05-07","date_basis":"TANGGAL_BERLAKU_TERTULIS_861","source":{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},"rule_state":"UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE"},{"as_of":"2026-08-27","date_basis":"TANGGAL_INSTRUMEN_KW304","source":{"instrument":"Kepwal 304/2026","locator":"Tanggal instrumen (kontrol teks header)","url":"https://jdih.jogjakota.go.id/asset/naskah/2026kw3405304.pdf","page":null,"basis":"OWNER_HEADER_TEXT_CONTROL_NOT_ADOPTION_OF_ORIGINAL"},"rule_state":"UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE"},{"as_of":"2026-12-16","date_basis":"CUTOFF_OBSERVASI_NORMA","source":{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},"rule_state":"UPDATE_ROW_ONLY_NO_DEACTIVATION_INFERENCE"}],"actual_findings":[{"id":"VERTICAL_APPLICABILITY","relation":"NORMATIVE_ROOT_TO_LOCAL_PLANNING","state":"ABSTAIN","reason":"Tanggal instrumen dan kata pengantar tidak menetapkan tanggal adopsi arsip; baris pemutakhiran bukan penonaktifan.","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Menimbang a","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Ketentuan transisi","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":4,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Perwali 47/2025","locator":"Halaman 1390","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf","page":1390,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Perwali 42/2025","locator":"Halaman 2027","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","page":2027,"basis":"OWNER_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"RENSTRA","locator":"Halaman 2","url":"/api/document-evidence/963AE3415C420E4E805A5C322A29246810D3FB6EC76320F4441C75DDE05230A8/original","page":2,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"RENJA","locator":"Halaman 3","url":"/api/document-evidence/83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6/original","page":3,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepwal 304/2026","locator":"Halaman 929","url":"https://jdih.jogjakota.go.id/asset/naskah/2026kw3405304.pdf","page":929,"basis":"OWNER_VISUAL_REVIEW"}],"missing_dimensions":["ADOPTION_DATE","COMPLETE_AMENDMENT_CHAIN","ACTUAL_DOCUMENT_CUTOFF"],"uncertainty_score":3,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":false},{"id":"HORIZONTAL_LITERAL_TARGET","relation":"RENSTRA_RENJA_RKPD_SCOPE","state":"ABSTAIN","reason":"Literal berbeda tidak membuktikan kewajiban yang sama; peran kolom RENJA dan perubahan RKPD belum sebanding.","evidence":[{"instrument":"Permendagri 86/2017","locator":"Pasal 13 ayat (1) dan (2)","url":"https://peraturan.bpk.go.id/Download/372669/Permendagri%20Nomor%2086%20Tahun%202017.pdf","page":16,"basis":"OFFICIAL_PDF_VISUAL_NOT_BYTE_PINNED"},{"instrument":"RENSTRA","locator":"Halaman 101","url":"/api/document-evidence/963AE3415C420E4E805A5C322A29246810D3FB6EC76320F4441C75DDE05230A8/original","page":101,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"RENJA","locator":"Halaman 58","url":"/api/document-evidence/83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6/original","page":58,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Perwali 42/2025","locator":"Halaman 2027","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","page":2027,"basis":"OWNER_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Perwali 42/2025","locator":"Halaman 2058","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","page":2058,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepwal 304/2026","locator":"Halaman 929","url":"https://jdih.jogjakota.go.id/asset/naskah/2026kw3405304.pdf","page":929,"basis":"OWNER_VISUAL_REVIEW"}],"missing_dimensions":["COMPARABLE_COLUMN_ROLE","SEMANTIC_IDENTITY","EFFECTIVE_VERSION"],"uncertainty_score":3,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":false},{"id":"HORIZONTAL_REFERENCE","relation":"RENJA_INSTRUMENT_REFERENCES","state":"ABSTAIN","reason":"Dua referensi instrumen berbeda dengan ordinal sama perlu ditelaah; tidak otomatis bertentangan.","evidence":[{"instrument":"RENJA","locator":"Halaman 3","url":"/api/document-evidence/83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6/original","page":3,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"RENJA","locator":"Referensi instrumen pada halaman 7","url":"/api/document-evidence/83D38D727566B1E066AB0A1D776D2A44109E42CCDBD314ED2BB601AB3810EBE6/original","page":7,"basis":"OWNER_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Perwali 42/2025","locator":"Halaman 2027","url":"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","page":2027,"basis":"OWNER_VISUAL_REVIEW"}],"missing_dimensions":["REFERENCED_INSTRUMENT_BINDING","AMENDMENT_CHAIN","ADOPTION_DATE"],"uncertainty_score":3,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":false}],"controlled_scenarios":[{"code":"1.01.02.2.01.0002","target_year":2026,"role":"PLANNING","jurisdiction_level":"KABUPATEN_KOTA","as_of":"2026-05-06","rule_state":"BEFORE_DECLARED_EFFECTIVE_DATE","finding":{"id":"RULE_SCENARIO","relation":"NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW","state":"NO_FINDING","reason":"Cutoff sebelum tanggal berlaku tertulis: tidak ada temuan dari aturan 861 yang diuji, bukan jaminan kepatuhan.","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Menimbang a","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Ketentuan transisi","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":4,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Lampiran penonaktifan perencanaan","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":2562,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"missing_dimensions":["ACTUAL_DOCUMENT_NOT_PROVIDED","COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED"],"uncertainty_score":2,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":true}},{"code":"1.01.02.2.01.0002","target_year":2026,"role":"PLANNING","jurisdiction_level":"KABUPATEN_KOTA","as_of":"2026-05-07","rule_state":"POTENTIAL_CONFLICT_REVIEW","finding":{"id":"RULE_SCENARIO","relation":"NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW","state":"POTENTIAL_CONFLICT_REVIEW","reason":"Skenario penggunaan kode perencanaan yang tercatat pada contoh penonaktifan, setelah tanggal berlaku tertulis dan mulai tahun transisi.","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Menimbang a","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Ketentuan transisi","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":4,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Lampiran penonaktifan perencanaan","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":2562,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"missing_dimensions":["ACTUAL_DOCUMENT_NOT_PROVIDED","COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED"],"uncertainty_score":2,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":true}},{"code":"1.01.02.2.01.0002","target_year":2026,"role":"BUDGET","jurisdiction_level":"KABUPATEN_KOTA","as_of":"2026-05-07","rule_state":"ROLE_ANNEX_NOT_BOUND","finding":{"id":"RULE_SCENARIO","relation":"NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW","state":"ABSTAIN","reason":"Prasyarat ruang lingkup aturan tidak terpenuhi: ROLE_ANNEX_NOT_BOUND","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Menimbang a","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Ketentuan transisi","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":4,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Lampiran penonaktifan perencanaan","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":2562,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"missing_dimensions":["ACTUAL_DOCUMENT_NOT_PROVIDED","COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED"],"uncertainty_score":2,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":true}},{"code":"1.01.02.2.01.0002","target_year":2025,"role":"PLANNING","jurisdiction_level":"KABUPATEN_KOTA","as_of":"2026-05-07","rule_state":"BEFORE_PLANNING_TRANSITION_YEAR","finding":{"id":"RULE_SCENARIO","relation":"NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW","state":"NO_FINDING","reason":"Tahun skenario mendahului tahun transisi tertulis: tidak ada temuan dari aturan yang diuji, bukan jaminan kepatuhan.","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Menimbang a","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Ketentuan transisi","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":4,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Lampiran penonaktifan perencanaan","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":2562,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"missing_dimensions":["ACTUAL_DOCUMENT_NOT_PROVIDED","COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED"],"uncertainty_score":2,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":true}},{"code":"1.01.02.2.01.0002","target_year":2026,"role":"PLANNING","jurisdiction_level":"PROVINSI","as_of":"2026-05-07","rule_state":"JURISDICTION_SCOPE_HOLD","finding":{"id":"RULE_SCENARIO","relation":"NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW","state":"ABSTAIN","reason":"Prasyarat ruang lingkup aturan tidak terpenuhi: JURISDICTION_SCOPE_HOLD","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Menimbang a","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Ketentuan transisi","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":4,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Lampiran penonaktifan perencanaan","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":2562,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"missing_dimensions":["ACTUAL_DOCUMENT_NOT_PROVIDED","COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED"],"uncertainty_score":2,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":true}},{"code":"1.01.02.2.01.0002","target_year":2026,"role":"PLANNING","jurisdiction_level":"KABUPATEN_KOTA","as_of":null,"rule_state":"REVIEW_CUTOFF_REQUIRED","finding":{"id":"RULE_SCENARIO","relation":"NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW","state":"ABSTAIN","reason":"Prasyarat ruang lingkup aturan tidak terpenuhi: REVIEW_CUTOFF_REQUIRED","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Menimbang a","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Ketentuan transisi","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":4,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Lampiran penonaktifan perencanaan","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":2562,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"missing_dimensions":["ACTUAL_DOCUMENT_NOT_PROVIDED","COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED"],"uncertainty_score":2,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":true}},{"code":"1.01.02.2.01.0002","target_year":2026,"role":"PLANNING","jurisdiction_level":"KABUPATEN_KOTA","as_of":"2026-12-17","rule_state":"AFTER_OBSERVATION_CUTOFF_HOLD","finding":{"id":"RULE_SCENARIO","relation":"NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW","state":"ABSTAIN","reason":"Prasyarat ruang lingkup aturan tidak terpenuhi: AFTER_OBSERVATION_CUTOFF_HOLD","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Menimbang a","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Tanggal berlaku tertulis","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":5,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Ketentuan transisi","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":4,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"},{"instrument":"Kepmendagri 861/2026","locator":"Lampiran penonaktifan perencanaan","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":2562,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"missing_dimensions":["ACTUAL_DOCUMENT_NOT_PROVIDED","COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED"],"uncertainty_score":2,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":true}},{"code":"2.11.11.2.01.0005","target_year":2026,"role":"PLANNING","jurisdiction_level":"KABUPATEN_KOTA","as_of":"2026-05-07","rule_state":"OUTSIDE_SELECTED_CODE_SCOPE","finding":{"id":"RULE_SCENARIO","relation":"NOMENCLATURE_TRANSITION_TO_HYPOTHETICAL_PLANNING_ROW","state":"ABSTAIN","reason":"Prasyarat ruang lingkup aturan tidak terpenuhi: OUTSIDE_SELECTED_CODE_SCOPE","evidence":[{"instrument":"Permendagri 90/2019","locator":"Pasal 6(1)-(2)","url":"https://peraturan.bpk.go.id/Download/228128/Permendagri%20Nomor%2090%20Tahun%202019.pdf","page":6,"basis":"OWNER_VISUAL_REVIEW"}],"counter_evidence":[{"instrument":"Kepmendagri 861/2026","locator":"Lampiran pemutakhiran","url":"https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf","page":1675,"basis":"SELECTED_PRIMARY_VISUAL_REVIEW"}],"missing_dimensions":["ACTUAL_DOCUMENT_NOT_PROVIDED","COMPLETE_NORMATIVE_CHAIN_NOT_ESTABLISHED"],"uncertainty_score":2,"uncertainty_scale":"COUNT_OF_UNRESOLVED_EVIDENCE_DIMENSIONS_NOT_PROBABILITY","reviewer_status":"NO_ACTIVE_DECISION","controlled_scenario":true}}]};
                 if(!selectedPair){if(hh!==null)throw Error('Historical harmonization scope');}
                 else {
                   if(JSON.stringify(hh)!==JSON.stringify(he)||hh.scope_code!==h.code)throw Error('Historical harmonization contract');
                   const hd=node('details',null,nd);node('summary','Telaah historis dan harmonisasi berbasis bukti',hd);
                   node('p','Tanggal evaluasi di bawah adalah kronologi observasi atau skenario, bukan tanggal adopsi dokumen. Versi efektif belum dipilih.',hd);
                   function hLink(parent,x){const a=node('a',x.instrument+' · '+x.locator+' · '+x.basis,parent);a.href=x.url+(x.page===null?'':'#page='+x.page);a.target='_blank';a.rel='noopener noreferrer';}
                   for(const r of hh.timeline){const line=node('p',r.as_of+' · '+r.date_basis+' · '+r.rule_state,hd);hLink(line,r.source);}
                   function hFinding(f,parent){
                     const p=node('p',f.relation+' · '+f.state,parent);node('p',f.reason,parent);
                     node('p','Bukti yang mendukung penelaahan:',parent);for(const x of f.evidence)hLink(parent,x);
                     node('p','Kontra-bukti / pembatas inferensi:',parent);for(const x of f.counter_evidence)hLink(parent,x);
                     node('p','Dimensi bukti belum tuntas: '+f.uncertainty_score+' · '+f.missing_dimensions.join(', ')+' · '+f.reviewer_status,parent);
                   }
                   node('h4','Kasus dokumen aktual',hd);for(const f of hh.actual_findings)hFinding(f,hd);
                   const sc=node('details',null,hd);node('summary','Skenario kontrol aturan (bukan temuan aktual)',sc);
                   for(const x of hh.controlled_scenarios){node('p',x.code+' · '+x.target_year+' · '+x.role+' · '+x.jurisdiction_level+' · '+(x.as_of??'cutoff kosong')+' · '+x.rule_state,sc);hFinding(x.finding,sc);}
                   node('p','ABSTAIN bukan putusan hukum; tidak ada perbandingan angka yang diizinkan. Skor adalah jumlah dimensi bukti yang belum tuntas, bukan probabilitas konflik.',hd);
                 }
                 node('p','Telaah web baru belum dihitung ulang hash PDF. Tidak ada penetapan keberlakuan, kesetaraan OPD/indikator, kelengkapan rekening atau penerimaan angka.',d);
                }else if(!['NO_SCOPED_EVIDENCE','OUTSIDE_EXACT_SOURCE_SCOPE'].includes(g.state)||g.evidence!==null)throw Error('GKI crosswalk state');
               }
               if(h.selected_861_annex_row_review){
                const a=h.selected_861_annex_row_review;
                if(a.schema!=='PI_SELECTED_861_ANNEX_ROW_REVIEW_V1'||a.code!==h.code||a.registry_shared_not_independent!==true||a.effective_version_selected!==false||a.primary_text_verified!==false||a.annex_code_membership!=='NOT_VERIFIED'||a.deactivation_status!=='NOT_VERIFIED'||a.legal_applicability!=='NOT_ASSESSED'||a.semantic_identity!=='NOT_ESTABLISHED'||a.numeric_admission!==0||a.production_admission!=='DENIED')throw Error('861 annex scope');
                if(a.state==='NO_SELECTED_PUBLIC_COPY_ROW_MATCH'){
                 if(a.receipt!==null)throw Error('861 annex absent');
                }else{
                 const r=a.receipt;
                 if(a.state!=='EXACT_PUBLIC_COPY_ROW_LITERAL_PARITY_REVIEW_REQUIRED'||!r||r.schema!=='PI_861_ANNEX_ROW_REVIEW_V1'||r.state!=='EXACT_SELECTED_ROW_LITERAL_PARITY_REVIEW_REQUIRED'||r.target_code!==h.code||r.source_provenance!=='PUBLIC_COPY_NOT_AUTHENTICATED'||r.source_sha256!=='B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD'||r.page!==1675||r.primary_text_verified!==false||r.deactivation_status!=='NOT_VERIFIED'||r.legal_applicability!=='NOT_ASSESSED'||r.numeric_admission!==0||r.production_admission!=='DENIED'||!Array.isArray(r.rows)||r.rows.length!==1)throw Error('861 annex receipt');
                 const row=r.rows[0];
                 if(row.table!==1||row.row!==3||row.all_cells_exact!==true||!Array.isArray(row.cells)||row.cells.length!==9||row.cells.slice(0,5).map(x=>x.native_literal).join('.')!==h.code)throw Error('861 annex row');
                 for(const [i,cell] of row.cells.entries()){
                  if(cell.column!==i+1||cell.state!=='EXACT_LITERAL_PARITY'||typeof cell.native_literal!=='string'||cell.native_literal!==cell.poppler_literal||!/^[A-F0-9]{64}$/.test(cell.native_sha256)||cell.native_sha256!==cell.poppler_sha256||!Array.isArray(cell.bbox)||cell.bbox.length!==4||cell.bbox.some(n=>!Number.isFinite(n))||cell.bbox[0]>=cell.bbox[2]||cell.bbox[1]>=cell.bbox[3])throw Error('861 annex cell');
                 }
                 const annex=node('details',null,section);node('summary','Baris lampiran 861/2026 — 9/9 sel cocok',annex);
                 node('p',h.code+' · '+row.cells[5].native_literal,annex);
                 node('p','Kinerja: '+row.cells[6].native_literal,annex);
                 node('p','Indikator: '+row.cells[7].native_literal,annex);
                 node('p','Satuan: '+row.cells[8].native_literal,annex);
                 node('p','Halaman fisik 1675 · SHA-256 '+r.source_sha256,annex);
                 if(r.source_url!=='https://samsatwamena.id/download.php?id=19')throw Error('861 annex source');
                 const link=node('a','Periksa salinan publik halaman 1675',annex);link.href=r.source_url+'#page=1675';link.target='_blank';link.rel='noopener';
                 node('p','Paritas literal dua parser pada baris terpilih. Salinan belum terautentikasi; status penonaktifan, versi berlaku, dan identitas indikator belum ditetapkan.',annex);
                }
               }
               if(h.regulatory_transition_context){
                const t=h.regulatory_transition_context;
                if(t.schema!=='PI_REGULATORY_TRANSITION_CONTEXT_REVIEW_V1'||t.target_year!==h.target_year||t.source_sha256!==null||t.primary_text_verified!==false||t.annex_code_membership!=='NOT_VERIFIED'||t.effective_version_selected!==false||t.legal_applicability!=='NOT_ASSESSED'||t.numeric_admission!==0||t.production_admission!=='DENIED'||!Array.isArray(t.items)||t.state!==(t.items.length?'PUBLIC_COPY_VISUAL_REVIEW_NOT_BYTE_PINNED':'NO_TRANSITION_CONTEXT_OBSERVED'))throw Error('regulatory transition scope');
                const transition=node('details',null,section);node('summary','Klausul transisi menurut jenis dokumen (belum terautentikasi)',transition);
                if(t.items.length){
                 if(t.instrument_id!=='KMD-861-2026'||t.observed_on!=='2026-12-15'||t.source_url!=='https://samsatwamena.id/download.php?id=19'||t.official_referral!=='https://bappeda.bengkaliskab.go.id/web/download/produk-hukum'||t.items.length!==4)throw Error('regulatory transition provenance');
                 const specs=[
                  ['PLANNING_DEACTIVATION','KEEMPAT a',4,'Perencanaan: mulai 2026',h.target_year>=2026],
                  ['BUDGET_DEACTIVATION','KEEMPAT b',4,'Penganggaran: 2026 dan 2027',[2026,2027].includes(h.target_year)],
                  ['REPORTING_DEACTIVATION','KEEMPAT c',4,'Pelaporan: 2027 dan 2028',[2027,2028].includes(h.target_year)],
                  ['COMMENCEMENT_AT_STIPULATION','KEENAM',5,'Tanggal penetapan yang terbaca: 7 Mei 2026',null]
                 ];
                 for(const [i,item] of t.items.entries()){
                  const [role,clause,page,label,match]=specs[i];
                  if(item.role!==role||item.clause!==clause||item.page!==page||item.requested_year_mention_match!==match||item.year_relation_state!=='ROLE_SPECIFIC_LITERAL_CONTEXT_ONLY')throw Error('regulatory transition item');
                  if(i===0&&(item.year_from!==2026||item.year_to!==null||item.annex_binding_required!==true))throw Error('planning transition');
                  if(i===1&&(JSON.stringify(item.years)!=='[2026,2027]'||item.annex_binding_required!==true))throw Error('budget transition');
                  if(i===2&&(JSON.stringify(item.years)!=='[2027,2028]'||item.annex_binding_required!==true))throw Error('reporting transition');
                  if(i===3&&item.reported_date!=='2026-05-07')throw Error('commencement transition');
                  node('p',clause+' · halaman '+page+' · '+label+(match===true?' · tahun target tercakup dalam petunjuk literal':match===false?' · tahun target tidak tercakup dalam petunjuk literal':''),transition);
                 }
                 const link=node('a','Rujukan resmi Bappeda Bengkalis',transition);link.href=t.official_referral;link.target='_blank';link.rel='noopener';
                }else node('p','Konteks transisi belum tersedia.',transition);
                node('p','Khusus konteks penonaktifan dalam lampiran; tidak membuktikan bahwa kode target termasuk lampiran. Salinan publik belum terikat hash atau terautentikasi. Tidak menetapkan keberlakuan hukum.',transition);
               }
               if(h.temporal_clause_review){
                const t=h.temporal_clause_review;
                if(!['TEMPORAL_ROLE_HINTS_REVIEW_REQUIRED','NO_OCR_CLAUSE_OBSERVATION'].includes(t.state)||!Array.isArray(t.items)||t.effective_date!==null||t.applicable_planning_periods!==null||t.effective_version_selected!==false||t.legal_applicability!=='NOT_ASSESSED'||t.numeric_admission!==0||t.production_admission!=='DENIED')throw Error('temporal admission');
                const temporal=node('details',null,section);node('summary','Telaah periode regulasi (kandidat OCR)',temporal);
                const labels={BUDGET_PREPARATION_YEAR:'Tahun penyusunan penganggaran',REPORTING_BUDGET_YEAR:'Tahun anggaran dalam laporan',REPORT_PRESENTATION_YEAR:'Tahun penyajian laporan',UNSCOPED_COMMENCEMENT_YEAR:'Tahun mulai pemberlakuan; cakupan belum pasti'};
                for(const item of t.items){
                 if(item.state!=='OCR_LITERAL_REVIEW_REQUIRED'||!Array.isArray(item.role_year_hints)||typeof item.literal!=='string'||typeof item.instrument_id!=='string'||!Number.isInteger(item.page)||item.page<1||!/^[A-F0-9]{64}$/.test(item.source_sha256))throw Error('temporal provenance');
                 if(!item.role_year_hints.length)continue;
                 for(const hint of item.role_year_hints){
                  if(!Object.hasOwn(labels,hint.role)||!Number.isInteger(hint.year)||hint.year<1900||hint.year>2099||hint.state!=='ADJACENT_OCR_LITERAL_HINT_ONLY'||hint.requested_year_match!==(hint.year===h.target_year))throw Error('temporal role');
                  node('p',labels[hint.role]+' · '+hint.year+(hint.requested_year_match?' · sama dengan tahun target, bukan bukti berlaku':''),temporal);
                 }
                 node('p',item.instrument_id+' · halaman '+item.page+' · '+item.literal,temporal);
                }
                node('p','Kandidat OCR belum diverifikasi secara hukum. Tanggal berlaku dan periode yang mengikat belum ditetapkan.',temporal);
               }

              }
              node('p','Registri bersama bukan dua bukti independen. Versi berlaku, keanggotaan hierarki dan identitas belum disahkan.',section);
             }
             if(ir.operational_definition_review){
              const states={EXACT_LITERAL_DEFINITION_REFERENCE_REVIEW_REQUIRED:'Definisi dengan label indikator yang sama ditemukan',AMBIGUOUS_LITERAL_DEFINITION_REFERENCES:'Beberapa definisi cocok; tidak dipilih otomatis',SOURCE_RECEIPTS_EXIST_NO_EXACT_INDICATOR:'Dokumen memiliki definisi indikator lain, bukan indikator ini',NO_SOURCE_PINNED_DEFINITION_RECEIPT:'Belum ada referensi definisi untuk dokumen ini',LOCAL_REFERENCE_UNAVAILABLE:'Referensi lokal belum tersedia'};
              for(const [side,label] of [['source','Sumber'],['comparison','Pembanding']]){
               const v=ir.operational_definition_review[side];
               if(!v||!Object.hasOwn(states,v.state)||v.measurement_scope!=='NOT_ESTABLISHED'||!Number.isInteger(v.exact_matches)||v.exact_matches<0||!Number.isInteger(v.source_receipt_count)||v.source_receipt_count<0)throw Error('definition review');
               const positive=v.state==='EXACT_LITERAL_DEFINITION_REFERENCE_REVIEW_REQUIRED';
               if(positive!==(v.exact_matches===1)||positive!==(v.reference!==null)|| (v.state==='AMBIGUOUS_LITERAL_DEFINITION_REFERENCES')!==(v.exact_matches>1))throw Error('definition match count');
               node('p',label+' · '+states[v.state]+'. Cakupan pengukuran belum terverifikasi.',detail);
               if(positive){
                const ref=v.reference,obs=ref.observation;
                if(ref.source_sha256!==c[side]?.source_sha256||!Number.isInteger(ref.page)||ref.page<1||!obs||typeof obs.indicator?.literal!=='string'||typeof obs.definition?.literal!=='string'||typeof obs.formula?.literal!=='string')throw Error('definition reference');
                node('p',obs.indicator.literal+' · halaman '+ref.page,detail);
                node('p','Definisi: '+obs.definition.literal,detail);
                node('p','Formula: '+obs.formula.literal,detail);
               }
              }
             }
             const missing={VERIFIED_ORGANIZATION_IDENTITY:'Identitas organisasi',VERIFIED_DOCUMENT_STAGE_AND_VERSION:'Tahap dan versi dokumen',VERIFIED_OPERATIONAL_DEFINITION_AND_MEASUREMENT_SCOPE:'Definisi operasional dan cakupan pengukuran',VERIFIED_RELATION_BETWEEN_PLANNING_ARTIFACTS:'Hubungan antara artefak perencanaan'};
             for(const key of ir.missing_semantic_evidence){if(!Object.hasOwn(missing,key))throw Error('identity hold');node('p','Belum terverifikasi: '+missing[key],detail);}
             const h=c.comparison_header_lineage;
             if(h){
              if(!['SAME_PAGE_HEADER_REFERENCE','CONTIGUOUS_CHAIN_HEADER_REFERENCE_REVIEW_REQUIRED'].includes(h.state)||h.header_inherited_as_fact!==false||h.semantic_binding!=='NOT_ESTABLISHED'||!Array.isArray(h.observed_pages)||h.observed_pages.length>64||!h.observed_pages.every((p,i)=>Number.isInteger(p)&&p>0&&(!i||p===h.observed_pages[i-1]+1)))throw Error('header lineage');
              node('p','Rujukan header '+h.header_locator+' → '+h.target_locator+'; halaman teramati '+h.observed_pages.join(', ')+'. Rujukan tidak menyalin header sebagai fakta.',detail);
             }
            }
            if(c.narrative_review){
             const n=c.narrative_review;
             if(n.artifact_relation!=='NOT_VERIFIED'||n.numeric_admission!==0||n.production_admission!=='DENIED')throw Error('narrative guard');
             const detail=node('details',null,result);node('summary','Rujukan hubungan dokumen perencanaan',detail);
             for(const [side,id,label] of [['source',archive,'Sumber'],['comparison',selectedArchive,'Pembanding']]){
              const v=n[side];
              if(v?.schema!=='PI_PLANNING_NARRATIVE_REVIEW_V1'||v.artifact_identity!=='NOT_ESTABLISHED'||v.legal_adoption!=='NOT_ASSESSED'||!Array.isArray(v.references)||v.references.length>32)throw Error('narrative review');
              node('p',label+' · '+(v.complete_document_scope?'dokumen lengkap':'cakupan arsip terpilih')+(v.truncated?' · hasil dibatasi':''),detail);
              if(!v.references.length)node('p','Tidak ditemukan rujukan dalam cakupan pencarian; bukan bukti ketiadaan hubungan.',detail);
              for(const ref of v.references){
               if(!['RENSTRA_REFERENCE','RKPD_REFERENCE'].includes(ref.kind)||!Number.isInteger(ref.page)||ref.page<1||ref.page>10000||typeof ref.literal!=='string')throw Error('narrative reference');
               const p=node('p',ref.literal+' ',detail);const link=node('a','Halaman '+ref.page,p);link.href='/api/document-evidence/'+id+'/original#page='+ref.page;link.target='_blank';link.rel='noopener';
              }
             }
             node('p','Rujukan literal bukan bukti identitas artefak, versi berlaku, atau definisi pengukuran yang sama.',detail);
            }
            if(c.cover_review){
             const detail=node('details',null,result);node('summary','Telaah petunjuk identitas halaman awal',detail);
             for(const [id,hint,label] of [[archive,c.cover_review.source,'Sumber'],[selectedArchive,c.cover_review.comparison,'Pembanding']]){
              if(hint?.schema!=='PI_PLANNING_COVER_REVIEW_V1'||hint.identity!=='NOT_ESTABLISHED'||hint.production_admission!=='DENIED')throw Error('cover');
              node('p',label+' · halaman teramati: '+(hint.observed_cover_pages.join(', ')||'tidak tersedia')+(hint.truncated?' (dibatasi)':''),detail);
              for(const [key,name] of [['document_type','Jenis'],['organization_label','OPD'],['stage_label','Tahap'],['version_warning_review','Peringatan isian versi']]){
               if(key==='version_warning_review'&&!hint[key])continue;
               const h=hint[key];if(!Array.isArray(h.candidates))throw Error('cover candidates');
               if(!h.candidates.length)node('p',name+': belum ditemukan'+(key==='version_warning_review'?' pada cakupan halaman awal; bukan bukti pengesahan':''),detail);
               for(const item of h.candidates){const line=node('p',name+': '+item.reference.literal+' ',detail);const page=item.reference.page;
                if(Number.isInteger(page)&&page>=1&&page<=3){const link=node('a','Halaman '+page,line);link.href='/api/document-evidence/'+id+'/original#page='+page;link.target='_blank';link.rel='noopener';}}
              }
             }
             node('p','Petunjuk literal tidak membuktikan identitas, tahap final, atau pengesahan hukum.',detail);
            }
            if(c.identity_review&&c.source&&c.comparison){
             const timeline=node('details',null,result);node('summary','Telaah lintas periode perencanaan',timeline);
             node('p','Pilih rentang maksimal 12 tahun. Hanya observasi registri dengan sumber yang sama persis dengan pasangan arsip ini.',timeline);
             const form=node('form',null,timeline);
             const first=node('input',null,node('label','Tahun awal ',form));first.type='number';first.min='2000';first.max='2100';first.required=true;first.value=String(c.source.year);
             const last=node('input',null,node('label','Tahun akhir ',form));last.type='number';last.min='2000';last.max='2100';last.required=true;last.value=String(Math.min(2100,c.source.year+1));
             const cutoff=node('input',null,node('label','Batas tanggal observasi ',form));cutoff.type='date';cutoff.required=true;cutoff.value=new Date().toISOString().slice(0,10);
             const extras=node('select',null,node('label','Arsip tambahan (opsional, maksimal 4) ',form));extras.multiple=true;extras.size=3;
             for(const x of choices.filter(x=>x.archive_id!==selectedArchive)){
              const opt=node('option',x.document_id+' · '+x.archive_id.slice(0,12),extras);opt.value=x.archive_id;
             }
             extras.disabled=extras.options.length===0;
             node('p','Arsip tambahan harus memiliki sumber asli berbeda dan target literal yang cocok dengan komponen sumber fokus. Arsip tanpa kecocokan ditolak.',form);
             const submit=node('button','Telaah periode',form);submit.type='submit';
             const output=node('div',null,timeline);output.setAttribute('aria-live','polite');
             form.addEventListener('submit',async event=>{
              event.preventDefault();if(g!==generation||!timeline.isConnected)return;
              const a=Number(first.value),z=Number(last.value),date=cutoff.value;
              output.replaceChildren();
              if(!Number.isInteger(a)||!Number.isInteger(z)||a<2000||z>2100||z<a||z-a>=12||!/^\d{4}-\d{2}-\d{2}$/.test(date)){node('p','Pilih 1–12 tahun yang valid dan tanggal batas observasi.',output);return;}
              const years=Array.from({length:z-a+1},(_,i)=>a+i);
              const additional=Array.from(extras.selectedOptions,x=>x.value);
              if(additional.length>4||new Set(additional).size!==additional.length||additional.some(id=>!choices.some(x=>x.archive_id===id)||id===archive||id===selectedArchive)){node('p','Pilih maksimal empat arsip tambahan berbeda.',output);return;}
              const q=new URLSearchParams(query);for(const year of years)q.append('timeline_years[]',String(year));q.set('timeline_as_of',date);
              for(const id of additional)q.append('timeline_additional_archives[]',id);
              submit.disabled=true;node('p','Memeriksa observasi periode…',output);
              try{
               const response=await fetch('/api/document-evidence/workspace?'+q,{credentials:'same-origin',headers:{Accept:'application/json'}});
               if(!response.ok)throw Error('timeline response');
               const payload=await response.json();if(g!==generation||!timeline.isConnected)return;
               const t=payload.planning_timeline,pc=payload.archive_comparison;
               if(!pc||pc.source_archive!==archive||pc.comparison_archive!==selectedArchive||pc.source_snapshot_sha256!==c.source_snapshot_sha256||pc.comparison_snapshot_sha256!==c.comparison_snapshot_sha256||pc.source?.source_sha256!==c.source.source_sha256||pc.comparison?.source_sha256!==c.comparison.source_sha256||pc.identity!=='NOT_ESTABLISHED'||pc.numeric_admission!==0||pc.production_admission!=='DENIED')throw Error('timeline pair changed');
               if(!t||t.schema!=='PI_PLANNING_TIMELINE_REVIEW_V1'||t.code!==c.source.code||t.as_of!==date||t.scope!==(additional.length?'MULTI_SOURCE_PINNED_LOCAL_REGISTRY_NOT_COMPLETE_DOCUMENT_INVENTORY':'PAIR_SOURCE_PINNED_LOCAL_REGISTRY_NOT_COMPLETE_DOCUMENT_INVENTORY')||t.continuity_asserted!==false||t.actual_results_asserted!==false||t.legal_applicability!=='NOT_ASSESSED'||t.semantic_identity!=='NOT_ESTABLISHED'||t.numeric_comparison!=='BLOCKED'||t.numeric_admission!==0||t.production_admission!=='DENIED'||!Array.isArray(t.periods)||t.periods.length!==years.length)throw Error('timeline scope');
               const expectedIds=[archive,selectedArchive,...additional],sources=t.relationship_sources;
               if(t.relationship_source_scope!=='CURRENT_ARCHIVE_LITERAL_REVIEW_NOT_HISTORICAL_REGISTRY'||!Array.isArray(sources)||sources.length!==expectedIds.length)throw Error('timeline source list');
               const pins=new Set();
               for(const [i,source] of sources.entries()){
                if(source.archive_id!==expectedIds[i]||!/^[A-F0-9]{64}$/.test(source.source_sha256)||pins.has(source.source_sha256)||!/^[A-F0-9]{64}$/.test(source.snapshot_sha256))throw Error('timeline source pin');
                if(i===0){if(source.state!=='FOCUSED_SOURCE_LITERAL_REVIEW'||source.source_sha256!==c.source.source_sha256||source.snapshot_sha256!==c.source_snapshot_sha256)throw Error('timeline focused source');}
                else if(!['SAME_LITERAL_TARGET_REVIEW_REQUIRED','DIFFERENT_LITERAL_TARGET_REVIEW_REQUIRED'].includes(source.state)||(i===1&&(source.source_sha256!==c.comparison.source_sha256||source.snapshot_sha256!==c.comparison_snapshot_sha256)))throw Error('timeline comparison source');
                const literal=source.literal_target;
                if(!literal||literal.code!==t.code||literal.year!==c.source.year||literal.unit!==c.source.unit||typeof literal.raw!=='string'||typeof literal.indicator!=='string'||typeof literal.document_id!=='string'||!Number.isInteger(literal.value_reference?.page)||literal.value_reference.page<1)throw Error('timeline archive literal');
                if(i===0||i===1){
                 const original=i===0?c.source:c.comparison;
                 if(['document_id','code','indicator','unit','year','raw'].some(k=>literal[k]!==original[k])||JSON.stringify(literal.value_reference)!==JSON.stringify(original.value_reference))throw Error('timeline archive literal changed');
                }
                if(i>0&&((source.state==='SAME_LITERAL_TARGET_REVIEW_REQUIRED')!==(literal.raw===c.source.raw)))throw Error('timeline archive state');
                pins.add(source.source_sha256);
               }
               const fragment=document.createDocumentFragment();
               node('p',sources.length+' arsip berbeda sumber lolos telaah komponen literal. Observasi registri dapat tersedia hanya untuk sebagian sumber.',fragment);
               node('h4','Kandidat literal arsip yang sedang ditelaah',fragment);
               node('p','Kandidat arsip saat ini tidak mewakili registri historis pada tanggal batas observasi yang dipilih.',fragment);
               for(const source of sources){
                const literal=source.literal_target;
                node('p',literal.document_id+' · '+literal.year+' · '+literal.raw+' '+literal.unit+' · kandidat literal',fragment);
                const link=node('a','Periksa PDF halaman '+literal.value_reference.page,fragment);
                link.href='/api/document-evidence/'+source.archive_id+'/original#page='+literal.value_reference.page;
                link.target='_blank';link.rel='noopener';
               }
               node('h4','Observasi registri pada batas tanggal terpilih',fragment);
               for(const [i,p] of t.periods.entries()){
                if(p.year!==years[i]||!Array.isArray(p.observations)||p.state!==(p.observations.length?'OBSERVED_LITERAL_REVIEW_REQUIRED':'NO_SCOPED_OBSERVATION'))throw Error('timeline period');
                node('h4',String(p.year),fragment);
                if(!p.observations.length)node('p','Belum ada observasi terikat sumber pada cakupan ini; bukan bukti ketiadaan target.',fragment);
                for(const o of p.observations){
                 const e=o.selected_literal_evidence??o.selected_region_evidence;
                 if(!e||!pins.has(e.source_sha256)||o.code!==t.code||o.observed_on>date||e.observed_on>date||!Number.isInteger(e.page)||e.page<1||!Array.isArray(o.periods)||o.periods.length!==1||o.periods[0].year!==p.year||typeof o.periods[0].target_literal!=='string'||typeof o.unit!=='string'||typeof o.artifact_type!=='string')throw Error('timeline observation');
                 node('p',o.artifact_type+' · '+o.periods[0].target_literal+' '+o.unit+' · kandidat literal; belum disahkan',fragment);
                 node('p','Halaman '+e.page+' · SHA-256 '+e.source_sha256,fragment);
                }
               }
               const graph=t.relationship_review;
               if(!graph||graph.schema!=='PI_SCOPED_RELATIONSHIP_REVIEW_V1'||graph.continuity_asserted!==false||graph.legal_applicability!=='NOT_ASSESSED'||graph.semantic_identity!=='NOT_ESTABLISHED'||graph.numeric_admission!==0||graph.production_admission!=='DENIED'||!Array.isArray(graph.nodes)||graph.nodes.length>100||!Array.isArray(graph.edges)||graph.edges.length>4950||graph.state!==(graph.edges.length?'LITERAL_RELATIONSHIPS_REVIEW_REQUIRED':'ABSTAIN_NO_SCOPED_RELATIONSHIPS'))throw Error('relationship scope');
               const refs=new Map(),seen=new Set(),sourcePins=new Set();
               const observations=t.periods.flatMap(p=>p.observations.map(o=>({o,year:p.year,e:o.selected_literal_evidence??o.selected_region_evidence})));
               if(graph.nodes.length!==observations.length)throw Error('relationship coverage');
               for(const n of graph.nodes){
                const matches=observations.filter(({o,year,e})=>o.id===n.observation_id&&year===n.year&&e.source_sha256===n.source_sha256);
                if(!/^[a-f0-9]{64}$/.test(n.node_id)||refs.has(n.node_id)||matches.length!==1||!pins.has(n.source_sha256))throw Error('relationship node');
                const {o,e}=matches[0],key=JSON.stringify([n.source_sha256,n.observation_id,n.year]);
                if(seen.has(key)||n.page!==e.page||n.artifact_type!==o.artifact_type||n.code!==o.code||n.jurisdiction_id!==o.jurisdiction_id||n.organization_label!==o.organization_label||n.indicator_text!==o.indicator_text||n.unit!==o.unit||n.target_literal!==o.periods[0].target_literal)throw Error('relationship evidence');
                seen.add(key);refs.set(n.node_id,n);sourcePins.add(n.source_sha256);
               }
               if(graph.source_count!==sourcePins.size)throw Error('relationship source count');
               const rel=node('details',null,fragment);node('summary','Relasi kandidat antardokumen dan periode ('+graph.edges.length+')',rel);
               node('p',graph.source_count+' sumber · '+refs.size+' observasi terikat bukti',rel);
               const edgeKeys=new Set(),norm=v=>v.trim().replace(/\s+/gu,' ').toLowerCase();
               for(const edge of graph.edges){
                const a=refs.get(edge.from),b=refs.get(edge.to),key=[edge.from,edge.to].sort().join(':');
                if(!a||!b||a===b||edgeKeys.has(key)||a.code!==b.code||a.jurisdiction_id!==b.jurisdiction_id||a.organization_label!==b.organization_label||norm(a.indicator_text)!==norm(b.indicator_text)||norm(a.unit)!==norm(b.unit)||edge.semantic_identity!=='NOT_ESTABLISHED'||edge.numeric_comparison!=='BLOCKED'||edge.same_target_literal!==(a.target_literal===b.target_literal))throw Error('relationship edge');
                const kind=a.year===b.year&&a.source_sha256!==b.source_sha256?'SAME_YEAR_DISTINCT_SOURCE_LITERAL_REVIEW':a.year!==b.year&&a.source_sha256===b.source_sha256&&a.observation_id===b.observation_id?'SAME_SOURCE_MULTI_PERIOD_LITERAL_REVIEW':null;
                if(!kind||edge.kind!==kind)throw Error('relationship kind');
                edgeKeys.add(key);
                node('p',a.artifact_type+' '+a.year+' ('+a.target_literal+' '+a.unit+') ↔ '+b.artifact_type+' '+b.year+' ('+b.target_literal+' '+b.unit+')',rel);
                node('p',(kind==='SAME_YEAR_DISTINCT_SOURCE_LITERAL_REVIEW'?'Tahun sama, sumber berbeda':'Sumber sama, periode berbeda')+' · '+(edge.same_target_literal?'Literal sama':'Literal berbeda')+' · perlu telaah',rel);
               }
               if(!graph.edges.length)node('p','Tidak ada relasi kandidat dalam cakupan sumber terpilih.',rel);
               node('p','Observasi registri bukan inventaris dokumen lengkap. Tidak menetapkan keberlanjutan, realisasi, identitas, versi berlaku, atau perbandingan numerik.',fragment);
               output.replaceChildren(fragment);
              }catch{if(g===generation&&timeline.isConnected){output.replaceChildren();node('p','Telaah periode belum tersedia atau validasi bukti gagal. Periksa kembali pasangan arsip.',output);}}
              finally{submit.disabled=false;}
             });
            }
            for(const [id,item] of [[archive,c.source],[selectedArchive,c.comparison]])if(item){
             node('p',item.document_id+' · '+item.year+' · '+item.raw+' '+item.unit+' · '+item.indicator,result);
             const page=item.value_reference?.page;
             if(Number.isInteger(page)&&page>=1&&page<=10000){const a=node('a','Periksa PDF halaman '+page,result);a.href='/api/document-evidence/'+id+'/original#page='+page;a.target='_blank';a.rel='noopener';}
            }
           }catch{if(g===generation){result.replaceChildren();node('p','Arsip pembanding tidak tersedia atau pemeriksaan integritas gagal. Coba kembali.',result);}}
           finally{compare.disabled=false;}
          });
         }catch{if(g===generation){area.replaceChildren();node('p','Daftar arsip belum tersedia. Coba kembali.',area);}}
         finally{selectButton.disabled=false;}
        });
       }
      }
     }
     node('p','Pagu tidak otomatis merupakan anggaran indikator tersebut.',section);
     const detail=node('details',null,section);node('summary','Lihat sel baris hasil ekstraksi',detail);
     const table=node('table',null,detail);table.className='pi-table';
     const head=node('tr',null,node('thead',null,table));node('th','Kolom',head);node('th','Nilai literal',head);
     const body=node('tbody',null,table);
     for(const [i,value] of review.cells.entries()){const tr=node('tr',null,body);node('td',String(i+1),tr);node('td',String(value),tr);}
    }else throw Error('row state');
    if(independent&&Number.isInteger(review.page)&&review.page>=1&&review.page<=b.physical_pages){const a=node('a','Periksa PDF asli halaman '+review.page,section);a.href='/api/document-evidence/'+archive+'/original#page='+review.page;a.target='_blank';a.rel='noopener';}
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
      }else if(k==='locator'&&persistent&&['targets_and_pagu','planned_targets'].includes(key)&&typeof row.locator==='string'&&/^pdf#page=[1-9]\d{0,4}\/block=[1-9]\d{0,5}\/row=[1-9]\d{0,4}$/.test(row.locator)){
       td.textContent=row.locator+' ';const focus=node('button','Lihat kandidat sebaris',td);focus.type='button';
       focus.addEventListener('click',()=>{clearInputs();filter={planning_locator:row.locator};focusStatus.textContent='Fokus pada satu baris bukti; tidak mengesahkan hubungan target dan pagu.';void load(true);});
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
   out.dataset.workspace=b.workspace;
  }catch{if(g===generation){delete out.dataset.workspace;out.replaceChildren();status.textContent=persistent?'Indeks belum lengkap, snapshot berubah, atau pemeriksaan integritas gagal. Muat checkpoint terbaru setelah indeks siap.':'Bukti dokumen belum tersedia. Periksa sesi atau arsip yang dipilih.';if(persistent){const retry=node('button','Muat checkpoint terbaru',out);retry.type='button';retry.addEventListener('click',()=>void load(true));}}}
 }
 view.addEventListener('change',()=>{filter={};clearInputs();focusStatus.textContent='';syncFilters();void load(true);});void load();
});
