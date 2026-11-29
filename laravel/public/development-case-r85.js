(() => {
  'use strict'

  const byId = id => document.getElementById(id)
  const add = (parent, tag, className, text) => {
    const element = document.createElement(tag)
    if (className) element.className = className
    if (text != null) element.textContent = String(text)
    parent.appendChild(element)
    return element
  }
  const allowedSource = value => {
    if (value === './overview-r69c.json') return value
    try {
      const url = new URL(value)
      const hosts = new Set(['peraturan.go.id', 'www.peraturan.go.id', 'peraturan.bpk.go.id', 'jdih.jogjakota.go.id'])
      return url.protocol === 'https:' && hosts.has(url.hostname) && !url.username && !url.password && !url.port ? url.href : null
    } catch (_) {
      return null
    }
  }
  // Planner labels are a PRESENTATION of the original machine statuses.
  // The unmodified raw status stays available in an audit disclosure.
  const explainStatus=code=>window.PIGlossary?.status(code)||'Perlu pemeriksaan lanjutan'
  const technical=(parent,code,refs)=> {
    const details=add(parent,'details','r85-technical')
    add(details,'summary','','Lihat jejak bukti teknis')
    add(details,'code','r85-edge-ref',refs||'Identitas bukti tidak tersedia')
    add(details,'code','r85-edge-ref','Status sistem: '+code)
  }
  const fail = message => {
    byId('pi-performance-evidence')?.replaceChildren(add(document.createDocumentFragment(),'p','','Bukti kasus belum tersedia. Belum dapat disimpulkan.'))
    for (const id of ['r85-questions', 'r85-graphs', 'r85-evidence', 'r85-guards']) {
      const target = byId(id)
      target.replaceChildren(add(document.createDocumentFragment(), 'p', 'r85-error', message))
    }
    byId('r85-case-label').textContent = 'Kasus tidak tersedia'
    byId('r85-case-summary').textContent = 'Pemeriksaan dihentikan untuk mencegah tampilan data tanpa kontrak.'
    byId('r85-case-status').textContent = '● Belum dapat disimpulkan'
    document.dispatchEvent(new CustomEvent('pi:case-state',{detail:{ready:false}}))
  }
  const assertData = data => {
    const caseData = data.case
    if (data.schema !== 'PI_R85_GOVERNMENT_DEVELOPMENT_CASE_READ_MODEL_V1'
      || data.tenant_id !== 'ID-DIY-YOG'
      || data.result_count !== 1
      || !caseData
      || caseData.id !== 'YOG-2026-PERSAMPAHAN'
      || caseData.planning_year !== 2026
      || caseData.questions?.length !== 5
      || caseData.graphs?.length !== 4
      || !Array.isArray(caseData.nodes)
      || !Array.isArray(caseData.edges)
      || data.interpretation?.legal_harmonization !== 'NOT_ASSESSED'
      || data.interpretation?.substantive_alignment !== 'NOT_ASSESSED'
      || data.interpretation?.numeric_comparison !== 'BLOCKED'
      || data.interpretation?.review_decision !== 'NO_ACTIVE_DECISION'
      || data.interpretation?.production_admission !== 'DENIED') throw new Error('Kontrak kasus atau gerbang keamanan tidak cocok')
    return caseData
  }
  const fillSelect = (id, values, selected, label = value => value) => {
    const select = byId(id)
    select.replaceChildren()
    for (const value of values) {
      const raw = typeof value === 'object' ? value.id : value
      const option = add(select, 'option', '', label(value))
      option.value = String(raw)
      option.selected = String(raw) === String(selected)
    }
  }
  const renderFilters = data => {
    const available = data.filters.available
    const selected = data.filters.selected
    fillSelect('r85-jurisdiction', available.jurisdictions, selected.jurisdiction)
    fillSelect('r85-year', available.years, selected.year)
    fillSelect('r85-topic', available.topics, selected.topic, value => value === 'PERSAMPAHAN' ? 'Persampahan' : value)
    fillSelect('r85-case', available.cases, selected.case, value => value.label)
    document.dispatchEvent(new CustomEvent('pi:case-state',{detail:{ready:true}}))
  }
  const renderQuestions = caseData => {
    const container = byId('r85-questions')
    container.replaceChildren()
    for (const item of caseData.questions) {
      const card = add(container, 'article', 'r85-question')
      const badge=add(card, 'span', 'r85-status', explainStatus(item.status))
      badge.title='Status sumber: '+item.status
      add(card, 'h3', '', item.question)
      add(card, 'p', '', item.answer)
      technical(card,item.status,`Relasi: ${item.edge_ids.join(' · ')}`)
    }
  }
  const renderGraphs = caseData => {
    const nodes = new Map(caseData.nodes.map(node => [node.id, node]))
    const edges = new Map(caseData.edges.map(edge => [edge.id, edge]))
    const container = byId('r85-graphs')
    container.replaceChildren()
    // A compact, selectable relationship map, with the original directed edge
    // and evidence locator retained. No inferred links or legal conclusions.
    const toolbar=add(container,'div','r85-graph-toolbar')
    const label=add(toolbar,'label','','Pilih kelompok hubungan')
    const selector=add(label,'select','r85-graph-select')
    selector.setAttribute('aria-label','Kelompok hubungan bukti')
    const stage=add(container,'div','r85-graph-stage')
    const renderGroup=index=>{
      stage.replaceChildren()
      const graph=caseData.graphs[index]
      if(!graph)return
      const card=add(stage,'article','r85-graph')
      add(card,'h3','',graph.label)
      const members=graph.edge_ids.map(id=>{
        const edge=edges.get(id)
        if(!edge||!nodes.has(edge.from)||!nodes.has(edge.to))throw Error('Hubungan bukti tidak lengkap')
        return edge
      })
      const note=add(card,'p','r85-graph-note','Pilih hubungan untuk memeriksa arah, status dan sumber. Hubungan kandidat bukan kesimpulan hukum.')
      const graphTools=add(card,'div','r85-network-tools')
      const filter=add(graphTools,'select','r85-graph-select')
      filter.setAttribute('aria-label','Filter jenis hubungan')
      const all=add(filter,'option','','Semua jenis hubungan');all.value=''
      for(const relation of new Set(members.map(e=>e.relation))){
        const option=add(filter,'option','',window.PIGlossary?.relation(relation)||relation)
        option.value=relation
      }
      const zoomLabel=add(graphTools,'label','','Ukuran graf')
      const zoom=add(zoomLabel,'input','');zoom.type='range';zoom.min='75';zoom.max='200';zoom.value='100'
      zoom.setAttribute('aria-label','Ukuran graf')
      const viewport=add(card,'div','r85-network-viewport')
      viewport.setAttribute('tabindex','0')
      viewport.setAttribute('aria-label','Graf hubungan bukti; geser untuk melihat bagian lain')
      const network=add(viewport,'div','r85-network')
      zoom.addEventListener('input',()=>{network.style.width=zoom.value+'%';network.style.minWidth=Math.round(640*Number(zoom.value)/100)+'px'})
      const grid=add(card,'div','r85-edge-picker')
      const detail=add(card,'div','r85-edge-detail')
      detail.setAttribute('aria-live','polite')
      const buttons=[]
      let selectedNode=null
      const nodeSummary=add(card,'p','r85-graph-note','Pilih objek pada graf untuk melihat hubungan langsungnya.')
      const resetNode=add(graphTools,'button','r85-edge-choice','Tampilkan semua objek');resetNode.type='button';resetNode.hidden=true
      const show=edge=>{
        detail.replaceChildren()
        buttons.forEach(([btn,id])=>btn.setAttribute('aria-pressed',String(id===edge.id)))
        const from=nodes.get(edge.from),to=nodes.get(edge.to)
        const row=add(detail,'div','r85-flow-row')
        const fromBox=add(row,'div','r85-node')
        add(fromBox,'small','',window.PIGlossary?.node(from.type)||'Jenis bukti perlu diperiksa')
        add(fromBox,'span','',from.label)
        add(row,'span','r85-arrow','→')
        const toBox=add(row,'div','r85-node')
        add(toBox,'small','',window.PIGlossary?.node(to.type)||'Jenis bukti perlu diperiksa')
        add(toBox,'span','',to.label)
        add(row,'p','r85-relation',(window.PIGlossary?.relation(edge.relation)||'Hubungan perlu diperiksa')+' · '+explainStatus(edge.status))
        technical(row,edge.status,`${edge.id} · ${edge.relation} · ${from.type} → ${to.type}`)
        const proof=add(detail,'p','r85-graph-note',edge.provenance.locator)
        const href=allowedSource(edge.provenance.source_url)
        if(!href)throw Error('Origin sumber tidak diizinkan')
        const source=add(detail,'a','r85-graph-source','Buka dokumen sumber')
        source.href=href
        if(href!=='./overview-r69c.json'){source.target='_blank';source.rel='noopener noreferrer'}
      }
      for(const edge of members){
        const btn=add(grid,'button','r85-edge-choice',nodes.get(edge.from).label+' → '+nodes.get(edge.to).label)
        btn.type='button';btn.setAttribute('aria-pressed','false')
        btn.addEventListener('click',()=>show(edge));buttons.push([btn,edge.id])
      }
      function renderNetwork(){
        network.replaceChildren()
        const matching=members.filter(e=>!filter.value||e.relation===filter.value)
        const visible=matching.filter(e=>!selectedNode||e.from===selectedNode||e.to===selectedNode)
        resetNode.hidden=!selectedNode
        nodeSummary.textContent=selectedNode?nodes.get(selectedNode).label+' · '+visible.length+' hubungan langsung':'Pilih objek pada graf untuk melihat hubungan langsungnya.'
        const ids=[...new Set(visible.flatMap(e=>[e.from,e.to]))]
        const ns='http://www.w3.org/2000/svg'
        const svg=document.createElementNS(ns,'svg')
        const height=Math.max(240,Math.ceil(ids.length/3)*120+40)
        svg.setAttribute('viewBox','0 0 660 '+height)
        svg.setAttribute('role','group')
        svg.setAttribute('aria-label','Arah hubungan kandidat. Pilih hubungan pada daftar untuk melihat sumber.')
        const point=new Map(ids.map((id,i)=>[id,{x:110+(i%3)*220,y:55+Math.floor(i/3)*120}]))
        const shape=(tag,attrs,parent=svg)=>{
          const el=document.createElementNS(ns,tag)
          for(const [key,value] of Object.entries(attrs))el.setAttribute(key,String(value))
          parent.appendChild(el);return el
        }
        for(const e of visible){
          const a=point.get(e.from),b=point.get(e.to)
          const dx=b.x-a.x,dy=b.y-a.y,len=Math.hypot(dx,dy)||1
          const inset=Math.min(len/3,Math.min(92/Math.max(Math.abs(dx/len),.001),34/Math.max(Math.abs(dy/len),.001)))
          const x1=a.x+dx/len*inset,y1=a.y+dy/len*inset,x2=b.x-dx/len*inset,y2=b.y-dy/len*inset
          const line=shape('path',{d:'M'+x1+' '+y1+' L'+x2+' '+y2,stroke:'#527a80','stroke-width':1.8,fill:'none','stroke-dasharray':'5 3'})
          shape('title',{},line).textContent=e.id+' · '+e.relation+' · '+e.status
          shape('path',{d:'M'+(x2-dx/len*10-dy/len*5)+' '+(y2-dy/len*10+dx/len*5)+' L'+x2+' '+y2+' L'+(x2-dx/len*10+dy/len*5)+' '+(y2-dy/len*10-dx/len*5),stroke:'#527a80','stroke-width':2,fill:'none'})
        }
        for(const id of ids){
          const p=point.get(id),node=nodes.get(id)
          const group=shape('g',{role:'button',tabindex:0,'aria-label':node.label,'aria-pressed':String(selectedNode===id),class:'r85-network-node'})
          const selectNode=()=>{selectedNode=selectedNode===id?null:id;renderNetwork();network.querySelector?.('[aria-pressed="true"]')?.focus?.()}
          group.addEventListener('click',selectNode)
          group.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();selectNode()}})
          shape('rect',{x:p.x-92,y:p.y-34,width:184,height:68,rx:10,fill:selectedNode===id?'#eaf5f2':'#ffffff',stroke:selectedNode===id?'#106b66':'#9dbdb8'},group)
          shape('title',{},group).textContent=node.label
          const label=node.label.length>64?node.label.slice(0,61)+'…':node.label
          const words=label.match(/.{1,22}(?:\s|$)|.{1,22}/g)||[label]
          words.slice(0,3).forEach((word,i)=>{shape('text',{x:p.x,y:p.y-12+i*16,'text-anchor':'middle','font-size':11,fill:'#142a40'},group).textContent=word.trim()})
        }
        network.appendChild(svg)
        buttons.forEach(([btn,id])=>{btn.hidden=!visible.some(e=>e.id===id)})
        if(visible.length)show(visible[0])
        else {detail.replaceChildren();add(detail,'p','','Tidak ada hubungan untuk filter ini.')}
      }
      filter.addEventListener('change',()=>{selectedNode=null;renderNetwork()})
      resetNode.addEventListener('click',()=>{selectedNode=null;renderNetwork();filter.focus?.()})
      renderNetwork()
    }
    caseData.graphs.forEach((graph,index)=>{
      const option=add(selector,'option','',graph.label+' · '+graph.edge_ids.length+' hubungan')
      option.value=String(index)
    })
    selector.addEventListener('change',()=>renderGroup(Number(selector.value)))
    renderGroup(0)
  }
  const renderEvidence = caseData => {
    const container = byId('r85-evidence')
    container.replaceChildren()
    const nodeLabels=new Map(caseData.nodes.map(node=>[node.id,node.label]))
    for (const edge of caseData.edges) {
      const source = edge.provenance
      const item = add(container, 'article', 'r85-evidence-item')
      add(item, 'code', '', 'Bukti '+edge.id)
      const relation = add(item, 'div')
      add(relation, 'strong', '', (nodeLabels.get(edge.from)||edge.from)+' → '+(nodeLabels.get(edge.to)||edge.to))
      add(relation, 'p', '', 'Hubungan kandidat untuk diperiksa; bukan kesimpulan otomatis.')
      const proof = add(item, 'div')
      const href = allowedSource(source.source_url)
      if (!href) throw new Error('Origin sumber tidak diizinkan')
      const anchor = add(proof, 'a', '', 'Buka dokumen sumber')
      anchor.href = href
      if (href !== './overview-r69c.json') {
        anchor.target = '_blank'
        anchor.rel = 'noopener noreferrer'
      }
      const technicalSource=add(proof,'details','r85-technical')
      add(technicalSource,'summary','','Lihat identitas sumber')
      add(technicalSource,'p','',source.locator)
      add(technicalSource,'code','r85-edge-ref',edge.id+' · '+edge.relation+' · '+edge.from+' → '+edge.to)
      add(technicalSource,'code','r85-edge-ref',source.source_id+' · '+source.version+' · '+source.as_of_date)
      add(technicalSource,'span','r85-hash',source.source_sha256 ? 'SHA-256 '+source.source_sha256 : 'SHA-256 belum tersedia')
      const status = add(item, 'div', 'r85-verification')
      const sourceBadge=add(status, 'span', '', explainStatus(source.verification_status))
      sourceBadge.title='Status sumber: '+source.verification_status
      add(status, 'span', source.uncertainty === 'HIGH' ? 'high' : '', `Ketidakpastian ${explainStatus(source.uncertainty)}`)
      add(status, 'small', '', source.as_of_date)
    }
    const cards=new Map(caseData.edges.map((edge,index)=>[edge.id,container.children[index]]))
    const used=new Set()
    container.replaceChildren()
    const grouped=[]
    for(const graph of caseData.graphs){
      const ids=graph.edge_ids.filter(id=>cards.has(id)&&!used.has(id))
      ids.forEach(id=>used.add(id))
      if(ids.length)grouped.push({title:graph.label,ids})
    }
    const remaining=caseData.edges.map(edge=>edge.id).filter(id=>!used.has(id))
    if(remaining.length)grouped.push({title:'Bukti lain untuk diperiksa',ids:remaining})
    add(container,'p','r85-evidence-summary',caseData.edges.length+' hubungan bukti dalam '+grouped.length+' kelompok. Pilih kelompok untuk melihat sumber dan status pemeriksaannya.')
    for(const group of grouped){
      const details=add(container,'details','r85-evidence-group')
      add(details,'summary','r85-evidence-group-heading',group.title+' · '+group.ids.length+' hubungan')
      const rows=add(details,'div','r85-evidence-rows')
      group.ids.forEach(id=>rows.append(cards.get(id)))
    }
  }

  // R108 W3C: read-only presentation of the already authenticated R85 graph.
  // No numeric inference, causal claim, new source, or SCP-01 engine admission.
  const renderPerformance = caseData => {
    const root=byId('pi-performance-evidence')
    if(!root)return
    root.replaceChildren()
    const nodes=new Map(caseData.nodes.map(n=>[n.id,n]))
    const edges=new Map(caseData.edges.map(e=>[e.id,e]))
    const lanes=[
      ['Arah kebijakan dan sasaran',['E06','E08','E09']],
      ['Program dan subkegiatan',['E10','E11']],
      ['Indikator keluaran',['E12']]
    ]
    for(const [label,ids] of lanes){
      const card=add(root,'article','pi-performance-card')
      add(card,'h4','',label)
      for(const id of ids){
        const e=edges.get(id)
        const from=nodes.get(e?.from),to=nodes.get(e?.to)
        if(!e||!from||!to)continue
        add(card,'p','',from.label+' → '+to.label)
        add(card,'small','',explainStatus(e.provenance.verification_status)+' · Hubungan perlu telaah')
        const audit=add(card,'details','r85-technical')
        add(audit,'summary','','Sumber dan status hubungan')
        add(audit,'p','',e.provenance.locator+' · '+e.provenance.version)
        add(audit,'code','r85-edge-ref',e.id+' · '+e.status+' · '+e.provenance.as_of_date)
        const href=allowedSource(e.provenance.source_url)
        if(href && href!=='./overview-r69c.json'){
          const link=add(audit,'a','','Buka sumber resmi')
          link.href=href;link.target='_blank';link.rel='noopener noreferrer'
        }
      }
      if(!card.querySelector('details'))add(card,'p','','Belum tersedia bukti hubungan.')
    }
    const gaps=add(root,'article','pi-performance-card')
    add(gaps,'h4','','Nilai dan hasil yang belum dapat dinilai')
    for(const name of ['Sasaran substantif','Baseline','Target dan satuan','Realisasi','Outcome dan dampak']){
      add(gaps,'p','',name+': belum tersedia bukti nilai pada kasus ini.')
    }
    add(gaps,'small','','Keluaran tidak membuktikan outcome. Anggaran bukan realisasi kinerja.')
    const link=add(gaps,'a','','Periksa dokumen dan bukti')
    link.href='#pi-view=dokumen'
  }
  const renderGuards = interpretation => {
    const guards = byId('r85-guards')
    guards.replaceChildren()
    const labels = [
      `Harmonisasi hukum: ${explainStatus(interpretation.legal_harmonization)}`,
      `Keselarasan substansi: ${explainStatus(interpretation.substantive_alignment)}`,
      `Perbandingan angka: ${explainStatus(interpretation.numeric_comparison)}`,
      `Keputusan pemeriksa: ${explainStatus(interpretation.review_decision)}`,
      `Penggunaan resmi: ${explainStatus(interpretation.production_admission)}`,
    ]
    for (const label of labels) add(guards, 'span', '', label)
  }
  async function load(filters = {}) {
    try {
      const query = new URLSearchParams(filters)
      const response = await fetch(`/api/qa-superior-r85/development-case${query.size ? `?${query}` : ''}`, {credentials:'same-origin', cache:'no-store'})
      if (!response.ok) throw new Error(response.status === 401 ? 'Sesi login diperlukan' : `Endpoint menolak permintaan (${response.status})`)
      const data = await response.json()
      const caseData = assertData(data)
      byId('r85-case-label').textContent = caseData.label
      byId('r85-case-summary').textContent = caseData.summary
      byId('r85-case-status').textContent = `● ${explainStatus(caseData.case_status)}`
      byId('r85-case-status').title = 'Status sistem: '+caseData.case_status
      renderFilters(data)
      renderQuestions(caseData)
      renderGraphs(caseData)
      renderEvidence(caseData)
      renderGuards(data.interpretation)
      renderPerformance(caseData)
    } catch (error) {
      fail(error?.message==='Sesi login diperlukan'?'Sesi masuk diperlukan. Masuk kembali untuk melanjutkan.':'Kasus belum dapat ditampilkan. Periksa akses dan ketersediaan sumber, lalu pilih Muat kasus. Belum dapat menyimpulkan hasil.')
    }
  }
  document.addEventListener('DOMContentLoaded', () => {
    byId('r85-filters').addEventListener('submit', event => {
      event.preventDefault()
      byId('pi-performance-evidence')?.replaceChildren(add(document.createDocumentFragment(),'p','','Memuat kembali bukti kasus…'))
      load({
        jurisdiction: byId('r85-jurisdiction').value,
        year: byId('r85-year').value,
        topic: byId('r85-topic').value,
        case: byId('r85-case').value,
      })
    })
    load()
  })
})()
