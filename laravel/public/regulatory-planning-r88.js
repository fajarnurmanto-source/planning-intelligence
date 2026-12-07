(() => {
  'use strict'
  const get = id => document.getElementById(id)
  const add = (parent, tag, text) => {
    const el = document.createElement(tag)
    el.textContent = String(text ?? '')
    parent.appendChild(el)
    return el
  }
  let data = null
  let semanticPreview = null
  let generation=0, previewGeneration=0, crosswalkBusy=false, previewBusy=false, runBusy=false
  // Disabled controls are excluded from FormData; read named values even during a locked run.
  const currentFilters=()=>{
    const field=name=>get('r88-controls').elements.namedItem(name).value
    const year=field('year'),code=field('code')
    return new URLSearchParams({code,year,as_of:field('as_of'),target_year:field('target_year')||String(Math.min(2100,Number(year)+1)),target_code:field('target_code').trim()||code,draft_action:field('draft_action')})
  }
  const filterMatches=(filters,query)=>['year','as_of','code','target_year','target_code','draft_action'].every(k=>String(filters?.[k])===query.get(k))
  // R89 analyses the reference case only; proposed changes never expand cloud scope.
  const semanticScope=next=>next?.result_count===1&&next.filters.draft_action==='CONTINUE'&&next.filters.target_code===next.filters.code&&next.filters.target_year===Math.min(2100,next.filters.year+1)
  const labelStatus=code=>window.PIGlossary?.status(code)||'Perlu pemeriksaan lanjutan'
  const labelRelation=code=>window.PIGlossary?.relation(code)||'Hubungan perlu diperiksa'
  const detail=(parent,summary,content)=>{const el=add(parent,'details','');el.className='r85-technical';add(el,'summary',summary);add(el,'p',content);return el}
  const sourceLink=(parent,value)=>{
    if(value==='./overview-r69c.json')return // local projection is not a primary PDF
    try{const url=new URL(value);if(url.protocol!=='https:'||!['peraturan.bpk.go.id','peraturan.go.id','www.peraturan.go.id','jdih.jogjakota.go.id','lingkunganhidup.jogjakota.go.id'].includes(url.hostname)||url.username||url.password||url.port)return;const a=add(parent,'a','Buka sumber resmi');a.href=url.href;a.target='_blank';a.rel='noopener noreferrer'}catch(_){}
  }
  const recoveryMessages = {
    PROVIDER_BALANCE:'Saldo layanan AI tidak mencukupi. Periksa saldo atau pilih layanan lain dengan persetujuan baru.',
    PROVIDER_ACCESS:'Akses layanan AI ditolak. Periksa pengaturan API dan izin.',
    PROVIDER_RATE_LIMIT:'Kuota sementara tercapai. Tunggu sebelum mengajukan analisis baru.',
    PROVIDER_TRANSIENT:'Layanan AI sedang terganggu. Telaah bukti tetap dapat digunakan.',
    PROVIDER_OUTPUT_INVALID:'Keluaran AI tidak memenuhi kontrak. Tidak ada hasil yang disahkan.',
    PROVIDER_TRANSPORT_OR_REQUEST:'Koneksi atau permintaan AI belum berhasil. Periksa layanan sebelum meminta analisis baru.',
    PROVIDER_PREFLIGHT:'Konfigurasi permintaan AI belum sesuai.',
    PROVIDER_BUSY:'Analisis lain sedang berlangsung pada layanan ini.',
    PROVIDER_REQUEST_UNCERTAIN:'Status permintaan sebelumnya belum pasti. Tunggu untuk mencegah pemanggilan ganda.',
    RECOVERY_GUARD_UNAVAILABLE:'Pengaman operasional tidak tersedia. Pemanggilan AI ditahan.',
    LOCAL_AI_BUDGET_EXHAUSTED:'Batas penggunaan harian internal PI tercapai. Tunggu pergantian hari UTC atau tinjau kebijakan administrator.',
    LOCAL_AI_CONTEXT_TOO_LARGE:'Konteks bukti melebihi batas. Pilih bukti yang lebih terarah, lalu periksa dan setujui pratinjau baru; tidak ada pengiriman otomatis.',
    LOCAL_AI_BUDGET_UNAVAILABLE:'Pencatatan anggaran AI internal tidak tersedia. Pemanggilan ditahan.'
  }
  const resetSemantic = message => {
    // Visible invalidation and exported evidence must share the same lifetime.
    if(data){delete data.semantic_reasoning;delete data.semantic_analysis}
    previewGeneration++
    semanticPreview = null
    get('r89-run').disabled = true
    get('r89-consent').checked = false
    get('r89-consent').disabled = true
    get('r89-data').hidden = true
    get('r89-data').textContent = ''
    get('r89-results').replaceChildren()
    get('r89-status').textContent = message
  }
  const fail = message => {
    resetSemantic('Crosswalk belum siap; tidak ada panggilan AI.')
    get('r89-preview').disabled = true
    data = null
    clearScreen()
    get('r88-export').disabled = true
    get('r88-results').replaceChildren()
    get('r88-status').textContent = `ABSTAIN · ${message}`
    get('r88-context').textContent='Belum ada konteks crosswalk yang diterima.'
  }
  function checked(next,query){
    const gates=next?.interpretation
    if(next?.schema!=='PI_R88_REGULATORY_PLANNING_CROSSWALK_V1'||next.tenant_id!=='ID-DIY-YOG'
      ||!filterMatches(next.filters,query)||![0,1].includes(next.result_count)
      ||gates?.legal_harmonization !== 'NOT_ASSESSED'||gates?.substantive_alignment !== 'NOT_ASSESSED'
      ||gates?.numeric_comparison !== 'BLOCKED'||gates?.review_decision !== 'NO_ACTIVE_DECISION'||gates?.production_admission !== 'DENIED'
      ||next.continuity?.equivalence_asserted!==false||next.continuity?.continuity_asserted!==false
      ||!['ABSTAIN_MISSING_COMPARISON_VERSION','ABSTAIN_INVALID_FORWARD_PERIOD','ABSTAIN_AMBIGUOUS_COMPARISON_VERSION','ABSTAIN_STRUCTURAL_SCOPE_DIFFERENCE','ABSTAIN_EVIDENCE_NOT_OBSERVED','CANDIDATE_REVIEW_REQUIRED'].includes(next.continuity?.status)
      ||next.continuity?.comparison_year!==next.filters.target_year||next.continuity?.comparison_code!==next.filters.target_code
      ||!['OBSERVED_LOCAL_CODE_REVIEW_REQUIRED','ABSTAIN_UNBOUND_CODE'].includes(next.binding?.status)
      ||next.classification?.national_master_verified!==false||next.classification?.authority!=='NOT_ASSESSED'
      ||next.classification?.legal_applicability!=='NOT_ASSESSED'||next.classification?.production_admission!=='DENIED'
      ||!['source_registry_sha256','definitions_registry_sha256','backbone_registry_sha256'].every(k=>/^[A-F0-9]{64}$/.test(next[k]||''))
      ||!['hierarchy','operational_definitions','nodes','relations','gaps'].every(k=>Array.isArray(next[k])))throw Error('CROSSWALK_CONTRACT_HOLD')
    const pre=next.draft_review, planning=next.continuity.planning_document_evidence, annual=next.annual_guidance
    if(pre?.schema!=='PI_R88_DRAFT_CHANGE_PREFLIGHT_V1'||!filterMatches(pre.context,query)||pre.action!==query.get('draft_action')
      ||pre.ready_for_adoption!==false||pre.persisted!==false||pre.official_adoption!==false||pre.numeric_comparison!=='BLOCKED'||pre.production_admission!=='DENIED'
      ||pre.legal_harmonization!=='NOT_ASSESSED'||!Array.isArray(pre.checks)||!Array.isArray(pre.warnings)
      ||!pre.checks.every(x=>typeof x.id==='string'&&typeof x.detail==='string'&&typeof x.status==='string')
      ||!pre.warnings.every(x=>typeof x.id==='string'&&typeof x.detail==='string')
      ||!planning||planning.numeric_comparison!=='BLOCKED'||planning.actual_results_asserted!==false||planning.annual_plan_adoption_asserted!==false||!Array.isArray(planning.observations)
      ||!annual||annual.target_year!==next.filters.target_year||annual.as_of!==next.filters.as_of||annual.production_admission!=='DENIED'||annual.numeric_comparison!=='BLOCKED'||!Array.isArray(annual.groups)||pre.guidance_revalidation_token!==annual.revalidation_token)throw Error('DRAFT_PREFLIGHT_CONTRACT_HOLD')
    for(const row of planning.observations){
      if(row.jurisdiction_id!==next.tenant_id||row.code!==next.filters.code||row.code!==next.filters.target_code||row.observed_on>next.filters.as_of||row.artifact_stage!=='UNVERIFIED_PUBLIC_COPY'||row.indicator_role!=='PLANNED_OUTPUT'||row.source_sha256!==null||!Array.isArray(row.periods)||row.periods.length!==2||row.periods[0].year!==next.filters.year||row.periods[1].year!==next.filters.target_year)throw Error('PLANNING_EVIDENCE_SCOPE_HOLD')
    }
    const cross=next.continuity.cross_document_evidence
    // Historical UI fixtures/receipts may omit this additive capability.
    if(cross!==undefined){
      if(!cross||cross.numeric_comparison!=='BLOCKED'||cross.legal_harmonization!=='NOT_ASSESSED'||cross.production_admission!=='DENIED'||cross.contradiction_asserted!==false||cross.operational_equivalence_asserted!==false||cross.final_version_asserted!==false||cross.actual_results_asserted!==false||!Array.isArray(cross.comparisons)||cross.as_of!==next.filters.as_of)throw Error('CROSS_DOCUMENT_SCOPE_HOLD')
      for(const p of cross.comparisons){
        const reference=p.side==='REFERENCE'
        if(!['REFERENCE','TARGET'].includes(p.side)||p.year!==(reference?next.filters.year:next.filters.target_year)||p.code!==(reference?next.filters.code:next.filters.target_code)||p.numeric_comparison!=='BLOCKED'||p.stage_review_required!==true||!Array.isArray(p.observations)||p.observations.length<2)throw Error('CROSS_DOCUMENT_PAIR_HOLD')
        for(const o of p.observations)if(o.jurisdiction_id!==next.tenant_id||o.code!==p.code||o.observed_on>next.filters.as_of||o.artifact_stage!=='UNVERIFIED_PUBLIC_COPY'||o.indicator_role!=='PLANNED_OUTPUT'||o.source_sha256!==null||!['RENSTRA','RENJA'].includes(o.artifact_type)||o.selected_period?.year!==p.year||typeof o.selected_period.target_literal!=='string')throw Error('CROSS_DOCUMENT_OBSERVATION_HOLD')
      }
    }
    if(next.result_count===0&&[next.hierarchy,next.operational_definitions,next.nodes,next.relations].some(a=>a.length))throw Error('CROSSWALK_EMPTY_HOLD')
    if(next.result_count===1&&(!next.relations.length||next.binding.status!=='OBSERVED_LOCAL_CODE_REVIEW_REQUIRED'))throw Error('CROSSWALK_BINDING_HOLD')
    const nodes=new Map(),edges=new Set()
    for(const n of next.nodes){if(!n||typeof n.id!=='string'||typeof n.label!=='string'||nodes.has(n.id))throw Error('CROSSWALK_NODE_HOLD');nodes.set(n.id,n)}
    for(const e of next.relations){
      const p=e?.provenance
      if(!e||typeof e.id!=='string'||edges.has(e.id)||!nodes.has(e.from)||!nodes.has(e.to)||e.legal_applicability!=='NOT_ASSESSED'
        ||e.temporal_status!=='OBSERVED_BY_AS_OF_NOT_PROOF_OF_LEGAL_VALIDITY'||!p||typeof p.as_of_date!=='string'||p.as_of_date>next.filters.as_of
        ||typeof p.locator!=='string'||typeof p.version!=='string'||p.jurisdiction!=='ID-DIY-YOG'&&p.jurisdiction!=='ID'&&p.jurisdiction!=='ID-DIY')throw Error('CROSSWALK_EDGE_HOLD')
      edges.add(e.id)
    }
    const codes=new Set()
    for(const row of next.hierarchy){
      if(!row||typeof row.code!=='string'||codes.has(row.code)||row.year!==next.filters.year||row.national_master_verified!==false
        ||!(next.filters.code===row.code||next.filters.code.startsWith(row.code+'.')))throw Error('CROSSWALK_HIERARCHY_HOLD')
      codes.add(row.code)
    }
    for(const item of next.operational_definitions){
      if(!item||item.code!==next.filters.code||item.planning_year!==next.filters.year||item.relation!=='RELATED_CANDIDATE_NOT_IDENTICAL'||item.status!=='CANDIDATE_REVIEW_REQUIRED'||!Array.isArray(item.supporting_edge_ids)||!item.supporting_edge_ids.length||item.supporting_edge_ids.some(id=>!edges.has(id)))throw Error('CROSSWALK_DEFINITION_HOLD')
    }
    return next
  }
  function render(next){
    const root=get('r88-results')
    const context=get('r88-context')
    context.textContent='Konteks crosswalk: Kota Yogyakarta · '+next.filters.year+' · kode '+next.filters.code+' · bukti tercatat hingga '+next.filters.as_of+'. Tanggal acuan bukti bukan penetapan keberlakuan hukum.'
    const summary=add(root,'article','');summary.className='pi-crosswalk-summary'
    add(summary,'h3','Apa yang dapat ditelaah?')
    add(summary,'p',next.result_count?'Jejak dokumen tersedia untuk telaah. Kode yang diamati secara lokal belum membuktikan nomenklatur nasional atau kewenangan OPD.':'Belum ada jejak kasus yang terikat pada pilihan ini.')
    add(summary,'p','Pembanding '+next.continuity.comparison_year+': versi kode, definisi indikator dan target belum terverifikasi. Tidak ada kesetaraan atau perbandingan angka yang disahkan.')
    detail(summary,'Status pengikatan dan versi',next.binding.status+' · '+next.continuity.status+' · '+next.classification.status)
    const preflight=add(root,'article','');preflight.id='r88-draft-preflight'
    add(preflight,'h3','Telaah awal usulan periode berikutnya')
    const actions={CONTINUE:'Lanjutkan',ADD:'Tambahkan',CHANGE:'Ubah',MERGE:'Gabungkan',REPLACE:'Ganti',STOP:'Hentikan'}
    add(preflight,'p','Usulan '+actions[next.draft_review.action]+' · '+next.filters.year+' → '+next.filters.target_year+' · '+next.filters.target_code)
    add(preflight,'p','Belum siap ditetapkan. Ini telaah awal, bukan dokumen resmi atau persetujuan hukum/anggaran.')
    for(const check of next.draft_review.checks){const row=add(preflight,'div','');row.className='pi-crosswalk-row';add(row,'strong',check.id+' · '+labelStatus(check.status));add(row,'p',check.detail)}
    for(const warning of next.draft_review.warnings){const row=add(preflight,'div','');row.className='pi-crosswalk-row';row.dataset.warning=warning.id;add(row,'strong','Perlu perhatian');add(row,'p',warning.detail)}
    const intent=add(root,'article','');intent.id='r88-planned-continuity'
    add(intent,'h3','Bukti rencana lintas periode')
    if(!next.continuity.planning_document_evidence.observations.length)add(intent,'p','Belum ada observasi rencana yang sesuai kode, periode dan tanggal bukti.')
    for(const row of next.continuity.planning_document_evidence.observations){
      add(intent,'p',row.document_label+' · '+row.organization_label)
      add(intent,'p',row.indicator_label_summary+' · '+row.unit)
      for(const p of row.periods)add(intent,'p',p.year+': '+p.target_literal+' '+row.unit+' (target indikatif, bukan realisasi)')
      add(intent,'p',row.scope_note);const audit=detail(intent,'Lokasi dan status bukti',row.locator+' · '+row.evidence_state);sourceLink(audit,row.source_url)
    }
    const compare=add(root,'article','');compare.id='r88-cross-document-evidence'
    add(compare,'h3','Pemeriksaan target Renstra dan Renja pada tahun yang sama')
    const pairs=next.continuity.cross_document_evidence?.comparisons||[]
    if(!pairs.length)add(compare,'p','Belum ada pasangan bukti yang sesuai kode, tahun dan tanggal acuan.')
    for(const p of pairs){
      const row=add(compare,'article','');row.dataset.comparison=p.status
      add(row,'strong',p.year+' · '+p.code+' · '+labelStatus(p.status))
      for(const o of p.observations){
        add(row,'p',o.document_label+' · '+o.selected_period.target_literal+' '+o.unit+' (target rencana)')
        add(row,'p',o.scope_note);sourceLink(row,o.source_url)
      }
      add(row,'p','Periksa tahap, versi final, definisi operasional dan alasan perubahan. Perbedaan literal bukan penetapan kontradiksi hukum atau hasil perbandingan kuantitatif.')
    }
    const policy=add(root,'article','');policy.id='r88-target-guidance'
    add(policy,'h3','Pedoman tahun tujuan '+next.annual_guidance.target_year)
    for(const group of next.annual_guidance.groups){
      add(policy,'strong',group.artifact+' · '+labelStatus(group.status))
      for(const r of group.requirements||[]){add(policy,'p',r.locator+' · '+r.summary);sourceLink(policy,r.source_url)}
    }
    const levels={BIDANG_URUSAN:'Bidang urusan',PROGRAM:'Program',KEGIATAN:'Kegiatan',SUB_KEGIATAN:'Subkegiatan'}
    if(next.hierarchy.length){
      const card=add(root,'article','');card.className='pi-crosswalk-hierarchy'
      add(card,'h3','Nomenklatur yang diamati pada dokumen')
      for(const item of next.hierarchy){
        const row=add(card,'div','');row.className='pi-crosswalk-row'
        add(row,'small',(levels[item.level]||'Tingkat nomenklatur')+' · '+item.code)
        add(row,'p',item.label)
        add(row,'p',item.status==='PREFIX_DERIVED_REVIEW_REQUIRED'?'Awalan kode · klasifikasi perlu diperiksa':'Pengamatan dokumen lokal · belum verifikasi master nasional')
        const audit=detail(row,'Versi dan lokasi sumber',item.version+' · '+item.locator+' · '+item.status)
        sourceLink(audit,item.source_url)
      }
    }
    for(const item of next.operational_definitions){
      const card=add(root,'article','')
      add(card,'h3','Definisi indikator · kandidat keterkaitan')
      add(card,'p','Istilah subkegiatan: '+item.preferred_term)
      add(card,'p','Istilah yang ditemukan: '+item.observed_term)
      add(card,'p','Kemiripan istilah bukan kesetaraan definisi. Rumus, satuan dan target pembanding masih perlu dibuktikan.')
      detail(card,'Alasan dan referensi teknis',item.relation+' · '+item.reason+' · '+item.supporting_edge_ids.join(', '))
    }
    const gaps=add(root,'article','');gaps.className='pi-crosswalk-gaps'
    add(gaps,'h3','Bukti yang masih diperlukan')
    const names={AUTHORITY:['Kewenangan OPD','Ketentuan kewenangan dan perubahan yang relevan belum selesai diperiksa. Dokumen rencana tidak menetapkan kewenangan dengan sendirinya.'],INDICATOR:['Indikator dan target','Rumus, satuan dan versi target pembanding belum terverifikasi.'],DPA_REALISATION_AUDIT:['DPA, realisasi dan audit','Bukti DPA, realisasi dan temuan BPK belum diterima. Pengawasan APIP berbeda dari audit eksternal BPK.']}
    for(const gap of next.gaps){
      const row=add(gaps,'div','');row.className='pi-crosswalk-row'
      const known=Object.prototype.hasOwnProperty.call(names,gap.id)?names[gap.id]:['Bukti lain perlu diperiksa','Belum dapat menyimpulkan dari bukti yang tersedia.']
      add(row,'strong',known[0]);add(row,'p',known[1]);detail(row,'Rincian kekurangan bukti',gap.id+' · '+gap.status+' · '+gap.detail)
    }
    const traces=add(root,'article','');traces.className='pi-crosswalk-traces'
    add(traces,'h3','Hubungan dokumen dan sumber')
    if(!next.relations.length)add(traces,'p','Tidak ada hubungan terikat bukti pada pilihan ini.')
    const nodes=new Map(next.nodes.map(n=>[n.id,n.label]))
    for(const edge of next.relations){
      const row=add(traces,'div','');row.className='pi-crosswalk-row'
      add(row,'strong',labelRelation(edge.relation))
      add(row,'p',nodes.get(edge.from)+' → '+nodes.get(edge.to))
      const p=edge.provenance
      add(row,'p',labelStatus(p.verification_status)+' · Hubungan belum disahkan')
      const audit=detail(row,'Lokasi, versi dan identitas bukti',p.locator+' · '+p.version+' · '+p.as_of_date+' · '+p.jurisdiction)
      add(audit,'p',edge.id+' · '+edge.relation+' · '+edge.status+' · '+edge.relation_uncertainty+' · '+p.verification_status)
      add(audit,'p',p.source_sha256?'SHA-256 '+p.source_sha256:'Hash sumber belum tersedia')
      if(p.source_url==='./overview-r69c.json')add(audit,'p','Proyeksi lokal, bukan PDF sumber primer.')
      sourceLink(audit,p.source_url)
    }
  }
  const runCrosswalk = async event => {
    event.preventDefault()
    if(crosswalkBusy||runBusy)return
    const own=++generation
    fail('Sedang memeriksa bukti…')
    get('r88-status').textContent='Sedang memeriksa bukti…'
    const query=currentFilters()
    crosswalkBusy=true
    get('r88-run').disabled=true
    get('r88-results').setAttribute('aria-busy','true')
    try {
      const response=await fetch('/api/qa-superior-r88/planning-crosswalk?'+query,{credentials:'same-origin',cache:'no-store'})
      if(!response.ok)throw Error('CROSSWALK_REQUEST_HOLD')
      const next=await response.json()
      if(own!==generation)return
      if(query.toString()!==currentFilters().toString()){fail('Pilihan berubah. Periksa kesesuaian untuk konteks baru.');return}
      checked(next,query)
      render(next)
      data=next
      resetSemantic('Crosswalk dimuat. Periksa pratinjau sebelum menyetujui panggilan cloud.')
      get('r89-preview').disabled=!semanticScope(next)
      get('r88-export').disabled=false
      get('r88-status').textContent=next.result_count?'Jejak tersedia untuk review · pembanding belum terverifikasi':'ABSTAIN · Tidak ada jejak sesuai filter'
    }catch(error){if(own===generation)fail('Bukti belum dapat diperiksa. Periksa akses atau pilih Periksa kesesuaian kembali.')}
    finally{crosswalkBusy=false;get('r88-run').disabled=false;get('r88-results').setAttribute('aria-busy','false')}
  }
  get('r88-controls').addEventListener('submit',runCrosswalk)
  const approved = get('r89-consent')
  const sameFilters = () => {
    if (!data) return false
    const current = currentFilters()
    return filterMatches(data.filters,current)
  }
  const invalidate=()=>{
    generation++;draftEdit++;fail('Pilihan berubah. Periksa kesesuaian untuk konteks baru.')
    draftStatus('Konteks berubah. Periksa kembali bukti sebelum menyimpan snapshot telaah.')
  }
  get('r88-controls').addEventListener('change',invalidate)
  get('r88-controls').addEventListener('input',invalidate)
  get('r89-provider').addEventListener('change', () => {
    resetSemantic('Provider berubah; periksa ulang data yang akan dikirim.')
    get('r89-preview').disabled = !semanticScope(data) || !sameFilters()
  })
  approved.addEventListener('change', () => {
    get('r89-run').disabled = !approved.checked || !semanticPreview || !sameFilters()
    if (!approved.checked) get('r89-status').textContent = 'Persetujuan belum diberikan; tidak ada panggilan AI.'
  })
  get('r89-preview').addEventListener('click', async () => {
    if (!semanticScope(data) || !sameFilters() || previewBusy || runBusy) return
    resetSemantic('Memverifikasi bukti untuk pratinjau…')
    const own=previewGeneration, snapshot=data, provider=get('r89-provider').value
    previewBusy=true
    const query = new URLSearchParams({year:data.filters.year,as_of:data.filters.as_of,code:data.filters.code})
    try {
      const response = await fetch('/api/qa-superior-r89/semantic-preview?' + query, {
        credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}
      })
      const payload = await response.json()
      if(own!==previewGeneration)return
      if(data!==snapshot||provider!==get('r89-provider').value||!sameFilters()){resetSemantic('Konteks berubah. Periksa kembali sebelum menyetujui.');return}
      if (!response.ok) throw new Error(payload.code || 'HTTP ' + response.status)
      if (payload.schema !== 'PI_R89_EVIDENCE_BOUND_SEMANTIC_ANALYSIS_V1'
        || payload.tenant_id !== data.tenant_id
        || payload.source_registry_sha256 !== data.source_registry_sha256
        || payload.definitions_registry_sha256 !== data.definitions_registry_sha256
        || payload.semantic_reasoning?.gates?.production_admission !== 'DENIED'
        || payload.preview?.status !== 'READY_FOR_EXPLICIT_CLOUD_APPROVAL'
        || !/^[A-F0-9]{64}$/.test(payload.preview.sha256 || '')
        || !payload.preview.context) {
        throw new Error('Pratinjau atau kontrak bukti tidak valid; ABSTAIN')
      }
      semanticPreview = payload
      get('r89-data').textContent = JSON.stringify(payload.preview.context,null,2)
      get('r89-data').hidden = false
      approved.disabled = false
      get('r89-status').textContent = 'Pratinjau siap. Pengiriman hanya dilakukan setelah persetujuan Anda.'
    } catch(error) { if(own===previewGeneration)resetSemantic('Pratinjau belum tersedia. Periksa bukti dan coba kembali.') }
    finally{previewBusy=false}
  })
  get('r89-run').addEventListener('click', async () => {
    if (!approved.checked || !semanticPreview || !semanticScope(data) || !sameFilters()) return
    if(runBusy||crosswalkBusy||previewBusy)return
    const snapshot=data,preview=semanticPreview,provider=get('r89-provider').value,own=generation
    const valid=()=>data===snapshot&&semanticPreview===preview&&generation===own&&get('r89-provider').value===provider&&sameFilters()
    runBusy=true
    const locked=Array.from(get('r88-controls').elements).map(el=>[el,el.disabled])
    locked.forEach(([el])=>el.disabled=true)
    get('r89-run').disabled = true
    // Consume this approval even on timeout or rejected response.
    approved.checked = false
    approved.disabled = true
    get('r89-preview').disabled = true
    get('r89-provider').disabled = true
    get('r89-results').replaceChildren()
    get('r89-status').textContent = 'Memeriksa konfigurasi dan memanggil provider pilihan…'
    try {
      const sessionResponse = await fetch('/api/auth/session',{credentials:'same-origin',cache:'no-store'})
      if (!sessionResponse.ok) throw new Error('Sesi login berakhir')
      const session = await sessionResponse.json()
      if (typeof session.csrf !== 'string' || !session.csrf) throw new Error('Token CSRF tidak tersedia')
      if(!valid()){resetSemantic('Konteks berubah sebelum pengiriman. Tidak ada panggilan AI.');return}
      const response = await fetch('/api/qa-superior-r89/semantic-candidates', {
        method:'POST', credentials:'same-origin', cache:'no-store',
        headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':session.csrf},
        body:JSON.stringify({
          provider:get('r89-provider').value, consent:true,
          approved_cloud_metadata:true, approved_provider_charges:true,
          approved_context_sha256:semanticPreview.preview.sha256,
          year:data.filters.year,as_of:data.filters.as_of,code:data.filters.code
        })
      })
      const payload = await response.json()
      if(!valid()){resetSemantic('Konteks berubah setelah permintaan dikirim. Hasil tidak ditampilkan; periksa status layanan sebelum mengajukan permintaan baru.');return}
      if (!response.ok) throw new Error(payload.semantic_reasoning?.status || payload.code || 'HTTP ' + response.status)
      const gate = payload.semantic_reasoning?.gates
      if (payload.schema !== 'PI_R89_EVIDENCE_BOUND_SEMANTIC_ANALYSIS_V1'
        || payload.tenant_id !== data.tenant_id
        || payload.context_sha256 !== semanticPreview.preview.sha256
        || payload.source_registry_sha256 !== data.source_registry_sha256
        || payload.definitions_registry_sha256 !== data.definitions_registry_sha256
        || gate?.equivalence_asserted !== false
        || gate?.relation_promotion !== 'NOT_PERFORMED'
        || gate?.numeric_comparison !== 'BLOCKED'
        || gate?.production_admission !== 'DENIED'
        || !Array.isArray(payload.semantic_reasoning?.candidates)) {
        throw new Error('Hasil tidak cocok dengan bukti atau pengaman hukum')
      }
      const reasoning = payload.semantic_reasoning
      get('r89-status').textContent = reasoning.status + ' · ' + reasoning.provider_execution + ' · Legal ' + reasoning.legal_validation_status
      const recovery=payload.provider_recovery
      if(recovery && recovery.failure_class){
        const card=add(get('r89-results'),'article','')
        add(card,'h3','Analisis AI ditahan')
        add(card,'p',recoveryMessages[recovery.failure_class] || 'Layanan AI belum dapat digunakan.')
        if(Number.isInteger(recovery.retry_not_before)&&recovery.retry_not_before>0){
          add(card,'p','Batas waktu penahanan: '+new Date(recovery.retry_not_before*1000).toLocaleString('id-ID'))
        }
        add(card,'p','Tidak ada pemanggilan ulang otomatis. Periksa pratinjau dan beri persetujuan baru untuk analisis berikutnya.')
        add(card,'p','Telaah bukti dan fitur non-AI tetap tersedia.')
      }
      const budget=payload.resource_budget
      if(budget?.scope==='PI_LOCAL_TENANT_GEMINI_SEMANTIC_ROUTES_ONLY'){
        const card=add(get('r89-results'),'article','')
        add(card,'h3','Penggunaan Gemini di PI')
        add(card,'p','Reservasi request hari UTC: '+budget.attempt_reservations+' / '+budget.request_limit)
        add(card,'p','Token dilaporkan provider: '+budget.provider_reported_tokens+' ('+budget.usage_reports+' laporan)')
        add(card,'p','Ini batas internal PI, bukan kuota atau tagihan Google.')
      }
      if (reasoning.candidates.length > 0) {
        const card = add(get('r89-results'),'article','')
        const candidate = reasoning.candidates[0]
        add(card,'h3','Usulan semantik: ' + candidate.semantic_relation)
        add(card,'p',candidate.explanation)
        add(card,'p','Model: ' + payload.provider + ' · ' + payload.model)
        add(card,'p','Keyakinan model: ' + candidate.semantic_confidence + ' · Bukti: ' + candidate.evidence_confidence)
        add(card,'p','Jalur bukti: ' + candidate.supporting_relation_ids.join(' → '))
        add(card,'p','Tidak ada keputusan hukum, kesetaraan indikator, atau anggaran yang disahkan.')
      }
      data.semantic_reasoning = reasoning
      data.semantic_analysis = {
        schema:payload.schema,provider:payload.provider,model:payload.model,
        context_sha256:payload.context_sha256,context_class:payload.context_class,
        source_rights:payload.source_rights,provider_recovery:payload.provider_recovery || null,resource_budget:payload.resource_budget || null
      }
    } catch(error) {
      if(valid()){
        get('r89-results').replaceChildren()
        get('r89-status').textContent = 'ABSTAIN · '+(recoveryMessages[error.message]||'Analisis belum dapat diselesaikan. Periksa status layanan sebelum mengajukan persetujuan baru.')
      }
    } finally {
      semanticPreview = null
      approved.checked = false
      approved.disabled = true
      get('r89-run').disabled = true
      get('r89-provider').disabled = false
      runBusy=false
      locked.forEach(([el,was])=>el.disabled=was)
      get('r88-export').disabled=!data||!sameFilters()
      get('r89-preview').disabled = !semanticScope(data) || !sameFilters()
    }
  })
  // Portable working copies are deliberately separate from the server review ledger.
  // Imported evidence is never rendered/admitted. A fresh authenticated crosswalk
  // is the sole authority for the displayed comparison at the selected cutoff.
  const draftFields={title:200,indicator:300,target:80,unit:80,location:300,reason:4000,artifact:8,rpjmd_period:20,evaluation_year:4,rkpd_year:4}
  const optionalDraftFields=new Set(['artifact','rpjmd_period','evaluation_year','rkpd_year'])
  const draftKeys=['year','as_of','code','target_year','target_code','draft_action']
  let draftEdit=0, openSequence=0, opening=false
  const draftStatus=message=>{get('r88-draft-status').textContent=message}
  const readProposal=()=>Object.fromEntries(Object.keys(draftFields).map(k=>[k,get('r88-draft-'+k).value.trim()]))
  const validDate=v=>{
    if(typeof v!=='string'||!/^\d{4}-\d{2}-\d{2}$/.test(v))return false
    const d=new Date(v+'T00:00:00Z')
    return !Number.isNaN(d.valueOf())&&d.toISOString().slice(0,10)===v
  }
  const validateContext=f=>{
    if(!f||typeof f!=='object'||!['year','target_year'].every(k=>Number.isInteger(f[k])&&f[k]>=2000&&f[k]<=2100)
      ||!validDate(f.as_of)||!['code','target_code'].every(k=>typeof f[k]==='string'&&/^\d{1,2}(?:\.\d{1,4}){1,5}$/.test(f[k]))
      ||!['CONTINUE','ADD','CHANGE','MERGE','REPLACE','STOP'].includes(f.draft_action))throw Error('DRAFT_CONTEXT_HOLD')
    return Object.fromEntries(draftKeys.map(k=>[k,f[k]]))
  }
  const validateProposal=p=>{
    if(!p||typeof p!=='object'||Array.isArray(p))throw Error('DRAFT_PROPOSAL_HOLD')
    // Older V1 portable files lacked the optional declared reference fields.
    const v=Object.fromEntries(Object.keys(draftFields).map(k=>[k,optionalDraftFields.has(k)&&!Object.hasOwn(p,k)?'':p[k]]))
    if(!Object.entries(draftFields).every(([k,n])=>typeof v[k]==='string'&&v[k].length<=n)
      ||!v.title.trim()||!v.reason.trim()||!['','RKPD','RENJA'].includes(v.artifact))throw Error('DRAFT_PROPOSAL_HOLD')
    return Object.fromEntries(Object.keys(draftFields).map(k=>[k,v[k].trim()]))
  }
  const readContext=()=>{
    const q=currentFilters(),f=Object.fromEntries(draftKeys.map(k=>[k,q.get(k)]))
    f.year=Number(f.year);f.target_year=Number(f.target_year)
    return validateContext(f)
  }
  const evidenceSnapshot=d=>({
    source_registry_sha256:d.source_registry_sha256,
    backbone_registry_sha256:d.backbone_registry_sha256,
    definitions_registry_sha256:d.definitions_registry_sha256,
    review:d.draft_review,
    guidance:d.annual_guidance,
    continuity:d.continuity,
    relations:d.relations
  })
  // Only these previously selected provisions have an implemented literal check.
  // Scope and pin must match the fresh server read model. Not a general legal rulepack.
  const selectedGuidance={
    2026:{id:'REG-PMD10-2025',pin:'31CA28DDFA4CA837E8209A6C72F82159FB88AE7F3E82A2A3C83FD23524660274',
      rp:'Pasal 2 ayat (1) dan (3)',rpPage:4,renja:'Pasal 3 ayat (1) dan (2)',renjaPage:5},
    2027:{id:'REG-PMD14-2026',pin:'6175D5DFDEAFF3BEBBC16D32B1A8B3612624B733459C72647535BF08388778CB',
      rp:'Pasal 2 ayat (1)',rpPage:4,renja:'Pasal 2 ayat (3)',renjaPage:5,evaluation:'2025'}
  }
  const normalize=v=>String(v??'').normalize('NFKC').trim().replace(/\s+/gu,' ').toLocaleLowerCase('id-ID')
  const screenProposal=(context,p,model)=>{
    const rows=[]
    const push=(id,status,detail,evidence=null)=>rows.push({id,status,detail,evidence})
    const checkLiteral=(id,value,expected,evidence)=>{
      const actual=normalize(value),wanted=normalize(expected)
      const status=!actual?'HOLD_DECLARATION_MISSING':actual===wanted?'LITERAL_MATCH_REVIEW_REQUIRED':'LITERAL_DIFFERENCE_REVIEW_REQUIRED'
      push(id,status,(!actual?'Acuan belum diisi. ':actual===wanted?'Teks acuan cocok. ':'Acuan berbeda; periksa alasan dan keberlakuannya. ')+'Rujukan yang teramati: '+expected+'. Belum membuktikan substansi atau kepatuhan.',evidence)
    }
    if(context.target_year<=context.year)push('PERIOD','HOLD_INVALID_FORWARD_PERIOD','Tahun tujuan harus setelah tahun referensi.')
    if(context.draft_action!=='STOP'){
      const missing=['indicator','target','unit','location'].filter(k=>!p[k])
      push('PROPOSAL_FIELDS',missing.length?'HOLD_DECLARATION_MISSING':'DECLARED_FIELDS_REVIEW_REQUIRED',missing.length?'Masukan belum lengkap: '+missing.join(', ')+'.':'Indikator, target, satuan dan lokasi telah diisi; kualitas dan kelayakannya belum dinilai.')
    }
    if(!model||context.target_year<=context.year){
      push('SOURCE_CONTEXT','HOLD_FRESH_EVIDENCE','Periksa konteks melalui server PI terlebih dahulu.')
    }else{
      const planning=model.continuity.planning_document_evidence
      if(context.draft_action!=='STOP'&&planning.status==='PLANNED_CONTINUATION_OBSERVED_REVIEW_REQUIRED'&&planning.observations.length===1){
        const o=planning.observations[0],q=o.periods.find(x=>x.year===context.target_year)
        if(q&&typeof o.indicator_label_summary==='string'&&typeof o.unit==='string'&&typeof q.target_literal==='string'){
          const ev={source_url:o.source_url,locator:o.locator,evidence_state:o.evidence_state,year:q.year}
          checkLiteral('INDICATOR_TEXT',p.indicator,o.indicator_label_summary,ev)
          checkLiteral('UNIT_TEXT',p.unit,o.unit,ev)
          checkLiteral('TARGET_LITERAL',p.target,q.target_literal,ev)
        }else push('PLANNED_REFERENCE','HOLD_EVIDENCE_SCOPE','Bukti indikator/target belum mencukupi.')
      }else if(context.draft_action!=='STOP')push('PLANNED_REFERENCE','HOLD_EVIDENCE_SCOPE','Belum ada satu rujukan rencana yang cocok dengan kode, periode, dan tanggal acuan.')
      const rule=selectedGuidance[context.target_year]
      const group=model.annual_guidance.groups.find(g=>g.artifact==='RKPD')
      const pick=(locator,page)=>rule&&group?.status==='EVIDENCE_AVAILABLE_REVIEW_REQUIRED'&&Array.isArray(group.requirements)
        ?group.requirements.find(r=>r.regulation_version_id===rule.id&&r.source_sha256===rule.pin&&r.target_year===context.target_year&&r.locator===locator&&r.physical_page===page&&r.status==='SELECTED_PROVISION_CANDIDATE_NOT_LEGAL_ADMISSION'):null
      const provenance=r=>({regulation_version_id:r.regulation_version_id,source_sha256:r.source_sha256,source_url:r.source_url,locator:r.locator,physical_page:r.physical_page})
      if(!p.artifact)push('GUIDANCE_SCOPE','HOLD_DECLARATION_MISSING','Tentukan jenis dokumen tujuan untuk pemeriksaan acuan tahunan.')
      else if(p.artifact==='RKPD'){
        const r=rule?pick(rule.rp,rule.rpPage):null
        if(r){
          checkLiteral('RPJMD_REFERENCE',p.rpjmd_period.replace(/[–—−]/gu,'-').replace(/\s*-\s*/gu,'-'),'2025-2029',provenance(r))
          if(rule.evaluation)checkLiteral('EVALUATION_REFERENCE_YEAR',p.evaluation_year,rule.evaluation,provenance(r))
        }else push('RKPD_REFERENCE','HOLD_GUIDANCE_EVIDENCE','Tidak ada aturan pemeriksaan terpilih yang cocok dengan versi pedoman tahun tujuan.')
      }else{
        const r=rule?pick(rule.renja,rule.renjaPage):null
        if(r)checkLiteral('RENJA_RKPD_REFERENCE_YEAR',p.rkpd_year,String(context.target_year),provenance(r))
        else push('RENJA_RKPD_REFERENCE_YEAR','HOLD_GUIDANCE_EVIDENCE','Rujukan pedoman yang cocok belum tersedia.')
      }
    }
    push('SUBSTANTIVE_REVIEW','HOLD_FULL_SUBSTANTIVE_ASSESSMENT','Kesamaan teks bukan kesetaraan indikator; perbedaan teks bukan pelanggaran. Alasan, kewenangan, substansi, manfaat, lokasi dan pendanaan masih memerlukan bukti dan telaah.')
    return {schema:'PI_R88_DECLARED_CONTENT_SCREEN_V1',status:'LIMITED_LITERAL_SCREEN_ONLY',
      context,rows,guidance_revalidation_token:model?.annual_guidance.revalidation_token??null,
      proposal_substance_assessed:false,legal_harmonization:'NOT_ASSESSED',numeric_comparison:'BLOCKED',production_admission:'DENIED',ready_for_adoption:false}
  }
  const freshModel=()=>data&&sameFilters()&&!crosswalkBusy&&!runBusy?data:null
  const clearScreen=()=>get('r88-draft-screen-results').replaceChildren()
  const renderScreen=()=>{
    clearScreen()
    const root=get('r88-draft-screen-results')
    try{
      const result=screenProposal(readContext(),validateProposal(readProposal()),freshModel())
      add(root,'h4','Pemeriksaan terbatas terhadap masukan penyusun')
      for(const item of result.rows){
        const row=add(root,'article','');row.dataset.check=item.id;row.dataset.status=item.status
        add(row,'strong',item.id+' · '+item.status);add(row,'p',item.detail)
        if(item.evidence){add(row,'p',item.evidence.locator);sourceLink(row,item.evidence.source_url)}
      }
    }catch(_){add(root,'p','Lengkapi judul, alasan dan konteks yang valid untuk telaah isi.')}
  }
  get('r88-draft-screen').addEventListener('click',renderScreen)
  const makeCopy=()=>{
    const context=readContext(),proposal=validateProposal(readProposal())
    const current=data&&sameFilters()&&!crosswalkBusy&&!runBusy
    return {schema:'PI_PORTABLE_PLANNING_WORKING_COPY_V1',jurisdiction_id:'ID-DIY-YOG',
      context,proposal,saved_at:new Date().toISOString(),
      evidence_state:current?'PRELIMINARY_CONTEXT_REVIEW_SNAPSHOT':'NOT_REVIEWED',
      evidence:current?evidenceSnapshot(data):null,
      content_screening:screenProposal(context,proposal,current?data:null),
      proposal_substance_assessed:false,official_adoption:false,ready_for_adoption:false,
      legal_harmonization:'NOT_ASSESSED',numeric_comparison:'BLOCKED',production_admission:'DENIED'}
  }
  const parseCopy=raw=>{
    const v=JSON.parse(raw)
    if(!v||v.schema!=='PI_PORTABLE_PLANNING_WORKING_COPY_V1'||v.jurisdiction_id!=='ID-DIY-YOG'
      ||v.official_adoption!==false||v.ready_for_adoption!==false||v.proposal_substance_assessed!==false
      ||v.legal_harmonization!=='NOT_ASSESSED'||v.numeric_comparison!=='BLOCKED'||v.production_admission!=='DENIED'
      ||!['PRELIMINARY_CONTEXT_REVIEW_SNAPSHOT','NOT_REVIEWED'].includes(v.evidence_state)
      ||(v.evidence_state==='NOT_REVIEWED'?v.evidence!==null:!v.evidence||typeof v.evidence!=='object'||Array.isArray(v.evidence)))throw Error('DRAFT_FILE_HOLD')
    return {context:validateContext(v.context),proposal:validateProposal(v.proposal),prior:v.evidence}
  }
  for(const k of Object.keys(draftFields))get('r88-draft-'+k).addEventListener('input',()=>{
    draftEdit++;clearScreen();draftStatus('Masukan berubah. Jalankan telaah isi kembali; narasi usulan belum dinilai.')
  })
  get('r88-draft-save').addEventListener('click',()=>{
    if(opening||runBusy||crosswalkBusy){draftStatus('Tunggu pemeriksaan aktif selesai.');return}
    try{
      const v=makeCopy(),raw=JSON.stringify(v,null,2),blob=new Blob([raw],{type:'application/json;charset=utf-8'})
      if(blob.size>1024*1024)throw Error('DRAFT_FILE_SIZE_HOLD')
      const url=URL.createObjectURL(blob),link=document.createElement('a')
      link.href=url;link.download='PI-rancangan-kerja-'+v.context.target_year+'.json';link.click()
      setTimeout(()=>URL.revokeObjectURL(url),1000)
      draftStatus('Berkas rancangan disiapkan untuk unduhan · '+(v.evidence?'snapshot telaah awal':'belum diperiksa')+'. Bukan dokumen resmi.')
    }catch(_){draftStatus('Rancangan belum dapat disimpan. Lengkapi judul, alasan, kode dan periode yang valid.')}
  })
  get('r88-draft-open').addEventListener('change',async()=>{
    const input=get('r88-draft-open'),file=input.files?.[0]
    input.value=''
    if(!file)return
    if(opening||runBusy||crosswalkBusy){draftStatus('Pemeriksaan aktif; buka kembali berkas setelah selesai.');return}
    const own=++openSequence,edit=draftEdit
    opening=true
    try{
      if(!Number.isInteger(file.size)||file.size<1||file.size>1024*1024)throw Error('DRAFT_FILE_SIZE_HOLD')
      const parsed=parseCopy(await file.text())
      if(own!==openSequence||edit!==draftEdit||runBusy||crosswalkBusy){draftStatus('Konteks berubah; berkas tidak diterapkan.');return}
      // The reference-year selector has bounded supported choices.
      const yearField=get('r88-controls').elements.namedItem('year')
      if(yearField.options&&![...yearField.options].some(o=>o.value===String(parsed.context.year)))throw Error('DRAFT_REFERENCE_YEAR_UNSUPPORTED')
      invalidate()
      for(const k of draftKeys)get('r88-controls').elements.namedItem(k).value=String(parsed.context[k])
      for(const k of Object.keys(draftFields))get('r88-draft-'+k).value=parsed.proposal[k]
      draftEdit++
      const appliedEdit=draftEdit
      draftStatus('Berkas dibuka. Memeriksa ulang sumber pada tanggal acuan tersimpan; bukti dari berkas tidak digunakan sebagai otoritas.')
      await runCrosswalk({preventDefault(){}})
      if(appliedEdit!==draftEdit){draftStatus('Rancangan berubah saat pemeriksaan. Periksa ulang konteks.');return}
      if(!data||!sameFilters()){draftStatus('Rancangan terbuka, tetapi verifikasi ulang sumber belum berhasil. Bukti lama tidak ditampilkan.');return}
      renderScreen()
      const same=parsed.prior!==null&&JSON.stringify(parsed.prior)===JSON.stringify(evidenceSnapshot(data))
      draftStatus(parsed.prior===null?'Rancangan terbuka; telaah awal baru diperoleh pada tanggal acuan tersimpan.':same?'Rancangan terbuka; snapshot cocok dengan telaah ulang pada tanggal acuan tersimpan.':'Rancangan terbuka; snapshot berbeda. Gunakan telaah baru dan periksa perubahan bukti.')
    }catch(_){draftStatus('Berkas rancangan tidak valid atau tidak didukung. Tidak ada bukti impor yang diterima.')}
    finally{opening=false}
  })
  // Portable collection: independent scoped checks, no persistence or approval.
  let collection=[],collectionBusy=false
  const collectionStatus=message=>{get('r88-collection-status').textContent=message}
  const scopeOf=x=>[x.proposal.artifact,x.context.target_year,x.context.as_of].join('|')
  const validateItem=x=>{
    const context=validateContext(x?.context),proposal=validateProposal(x?.proposal)
    if(!proposal.artifact||context.target_year<=context.year)throw Error('COLLECTION_SCOPE')
    const field=get('r88-controls').elements.namedItem('year')
    if(field.options&&![...field.options].some(o=>o.value===String(context.year)))throw Error('COLLECTION_YEAR')
    return {context,proposal,review:null}
  }
  const validateScope=items=>{
    if(items.length>12||items.some(x=>scopeOf(x)!==scopeOf(items[0])))throw Error('COLLECTION_SCOPE')
  }
  const findings=items=>{
    const result=[]
    for(let i=0;i<items.length;i++)for(let j=i+1;j<items.length;j++){
      const a=items[i],b=items[j],pair=[i+1,j+1],sa=a.context.draft_action==='STOP',sb=b.context.draft_action==='STOP'
      if(!sa&&!sb&&a.context.target_code===b.context.target_code){
        result.push({id:'REPEATED_TARGET_CODE',pair,detail:'Kode tujuan sama. Periksa potensi duplikasi atau perbedaan ruang lingkup yang sah.'})
        if(normalize(a.proposal.unit)&&normalize(b.proposal.unit)&&normalize(a.proposal.unit)!==normalize(b.proposal.unit))
          result.push({id:'DIFFERENT_UNIT_SAME_TARGET',pair,detail:'Satuan berbeda untuk kode tujuan sama. Jangan jumlahkan target.'})
      }
      if(sa!==sb){
        const stop=sa?a:b,other=sa?b:a
        if([other.context.code,other.context.target_code].includes(stop.context.code))
          result.push({id:'STOP_AND_ACTIVE_OBJECT',pair,detail:'Usulan penghentian beririsan dengan usulan aktif. Periksa identitas dan alasan kebijakan.'})
      }
      if(!sa&&!sb&&a.context.code===b.context.code&&a.context.draft_action!==b.context.draft_action)
        result.push({id:'MULTIPLE_ACTIONS_REFERENCE',pair,detail:'Objek referensi sama memiliki tindakan berbeda; periksa hubungan perubahan.'})
    }
    return result
  }
  const locked=()=>collectionBusy||opening||runBusy||crosswalkBusy
  const renderCollection=()=>{
    const root=get('r88-collection-results');root.replaceChildren()
    if(!collection.length){add(root,'p','Belum ada usulan.');return}
    add(root,'p',collection.length+' usulan · '+collection[0].proposal.artifact+' '+collection[0].context.target_year+' · acuan '+collection[0].context.as_of)
    for(const [i,item] of collection.entries()){
      const row=add(root,'article','');row.dataset.collectionIndex=String(i)
      add(row,'strong',(i+1)+'. '+item.proposal.title)
      add(row,'p',item.context.code+' → '+item.context.target_code+' · '+item.context.draft_action)
      add(row,'p',item.proposal.indicator+' · '+item.proposal.target+' '+item.proposal.unit)
      add(row,'p',item.review?.status==='REVIEWED_PRELIMINARY'?'Telaah awal tersedia (bukan persetujuan)':item.review?.status==='HOLD_SOURCE'?'Bukti tertahan; masukan dipertahankan':'Belum diperiksa')
      if(item.review?.status==='REVIEWED_PRELIMINARY'){
        for(const check of item.review.screen.rows.filter(x=>x.status.startsWith('HOLD_')||x.status==='LITERAL_DIFFERENCE_REVIEW_REQUIRED')){
          add(row,'p',check.detail);if(check.evidence)sourceLink(row,check.evidence.source_url)
        }
        for(const warning of item.review.warnings)add(row,'p',warning.detail)
      }
      const edit=add(row,'button','Muat untuk diedit');edit.type='button';edit.disabled=collectionBusy
      edit.addEventListener('click',()=>{
        if(locked())return
        invalidate()
        for(const k of draftKeys)get('r88-controls').elements.namedItem(k).value=String(item.context[k])
        for(const k of Object.keys(draftFields))get('r88-draft-'+k).value=item.proposal[k]
        draftEdit++;collectionStatus('Usulan dimuat. Tambahkan hasil perubahan sebagai usulan baru dan keluarkan versi lama bila diperlukan.')
      })
      const remove=add(row,'button','Keluarkan');remove.type='button';remove.disabled=collectionBusy
      remove.addEventListener('click',()=>{
        if(locked())return
        collection=collection.filter((_,j)=>i!==j);renderCollection()
        collectionStatus('Usulan dikeluarkan dari kumpulan aktif; berkas terdahulu tidak diubah.')
      })
    }
    for(const f of findings(collection)){
      const row=add(root,'article','');row.dataset.collectionFinding=f.id
      add(row,'strong','Usulan '+f.pair.join(' dan ')+' · Perlu pemeriksaan');add(row,'p',f.detail)
    }
    add(root,'p','Sinyal hubungan terbatas pada kode dan tindakan yang dinyatakan. Bukan penetapan duplikasi, kontradiksi hukum, atau kelayakan fiskal.')
  }
  get('r88-collection-add').addEventListener('click',()=>{
    if(locked())return
    try{
      const next=[...collection,validateItem({context:readContext(),proposal:readProposal()})]
      validateScope(next);collection=next;renderCollection()
      collectionStatus('Usulan ditambahkan; belum diperiksa ulang.')
    }catch(_){collectionStatus('Lengkapi usulan dan samakan jenis dokumen, tahun tujuan dan tanggal acuan; batas 12 usulan.')}
  })
  get('r88-collection-check').addEventListener('click',async()=>{
    if(locked()||!collection.length)return
    collectionBusy=true;collection=collection.map(x=>({...x,review:null}));renderCollection()
    let stopped=false
    try{
      for(const [i,item] of collection.entries()){
        collectionStatus('Memeriksa usulan '+(i+1)+' dari '+collection.length+'…')
        try{
          const query=new URLSearchParams(item.context)
          const response=await fetch('/api/qa-superior-r88/planning-crosswalk?'+query,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(12000)})
          if(!response.ok){
            item.review={status:'HOLD_SOURCE',reason:'HTTP_'+response.status}
            if([401,403,419,429].includes(response.status))stopped=true
          }else{
            const model=checked(await response.json(),query)
            item.review={status:'REVIEWED_PRELIMINARY',screen:screenProposal(item.context,item.proposal,model),warnings:model.draft_review.warnings,checks:model.draft_review.checks,evidence:evidenceSnapshot(model)}
          }
        }catch(_){item.review={status:'HOLD_SOURCE',reason:'SOURCE_OR_CONTRACT_UNAVAILABLE'}}
        renderCollection()
        if(stopped)break
      }
    }finally{
      collectionBusy=false;renderCollection()
      collectionStatus(collection.filter(x=>x.review?.status==='REVIEWED_PRELIMINARY').length+' dari '+collection.length+' usulan memperoleh telaah awal. '+(stopped?'Dihentikan karena akses/sesi/batas permintaan. ':'')+'Usulan lain tetap tersimpan, bukan dianggap lulus.')
    }
  })
  get('r88-collection-save').addEventListener('click',()=>{
    if(locked()||!collection.length)return
    try{
      const v={schema:'PI_PORTABLE_PLANNING_COLLECTION_V1',jurisdiction_id:'ID-DIY-YOG',saved_at:new Date().toISOString(),items:collection,findings:findings(collection),proposal_substance_assessed:false,official_adoption:false,ready_for_adoption:false,legal_harmonization:'NOT_ASSESSED',numeric_comparison:'BLOCKED',production_admission:'DENIED'}
      const blob=new Blob([JSON.stringify(v,null,2)],{type:'application/json;charset=utf-8'})
      if(blob.size>2*1024*1024)throw Error('COLLECTION_SIZE')
      const url=URL.createObjectURL(blob),link=document.createElement('a')
      link.href=url;link.download='PI-kumpulan-rancangan-'+collection[0].context.target_year+'.json';link.click()
      setTimeout(()=>URL.revokeObjectURL(url),1000);collectionStatus('Berkas kumpulan disiapkan untuk unduhan; bukan dokumen resmi.')
    }catch(_){collectionStatus('Berkas belum dapat disimpan. Periksa ukuran dan fasilitas unduhan.')}
  })
  get('r88-collection-open').addEventListener('change',async()=>{
    const input=get('r88-collection-open'),file=input.files?.[0];input.value=''
    if(!file||locked())return
    if(collection.length){collectionStatus('Simpan dan kosongkan kumpulan aktif sebelum membuka berkas lain.');return}
    collectionBusy=true
    try{
      if(!Number.isInteger(file.size)||file.size<1||file.size>2*1024*1024)throw Error('COLLECTION_SIZE')
      const v=JSON.parse(await file.text())
      if(!v||v.schema!=='PI_PORTABLE_PLANNING_COLLECTION_V1'||v.jurisdiction_id!=='ID-DIY-YOG'||v.proposal_substance_assessed!==false||v.official_adoption!==false||v.ready_for_adoption!==false||v.legal_harmonization!=='NOT_ASSESSED'||v.numeric_comparison!=='BLOCKED'||v.production_admission!=='DENIED'||!Array.isArray(v.items)||v.items.length<1||v.items.length>12)throw Error('COLLECTION_FILE')
      const next=v.items.map(validateItem);validateScope(next);collection=next
      collectionStatus('Kumpulan dibuka; snapshot impor diabaikan. Pilih Periksa seluruh usulan.')
    }catch(_){collectionStatus('Berkas tidak valid atau lingkup berbeda; tidak ada bukti impor diterima.')}
    finally{collectionBusy=false;renderCollection()}
  })
  get('r88-export').addEventListener('click', () => {
    if (!data || !sameFilters() || runBusy || crosswalkBusy) return
    const url = URL.createObjectURL(new Blob([JSON.stringify(data,null,2)],{type:'application/json;charset=utf-8'}))
    const link = document.createElement('a')
    link.href = url
    link.download = 'PI-R88-crosswalk-review-not-approved.json'
    link.click()
    setTimeout(() => URL.revokeObjectURL(url),1000)
  })
})()
