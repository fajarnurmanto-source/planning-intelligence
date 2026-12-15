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
