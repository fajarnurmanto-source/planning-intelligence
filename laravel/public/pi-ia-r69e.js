/* R69E: canonical product information architecture, 1 Superior + 5 Specialized.
 * Runs on QA HTML home and inherited React workspace, preserving underlying
 * compiled feature controls. Navigation labels are NOT authorization gates.
 */
(() => {
  'use strict'
  let modulesAllowed = new Set(["regulatory"]) // fail-closed until server confirms
  let planName = "FREE"
  // Canonical Laravel equivalents, not claims of complete R70A-D feature parity.
  const laravelHashes = {perubahan:'#r72-title',cakupan:'#r70g-documents',genealogi:'#r74-title',laravel:'#r75-title'}
  // R108 work-oriented navigation. "Kasus pembangunan terpadu" is the
  // unchanged legacy route name, not a user-facing developer milestone.
  // Internal module entitlements remain enforced by the existing API.
  const spec = [
    {id:'superior',label:'Beranda kerja',subtitle:'Pekerjaan dan konteks yang sedang ditelaah',items:[
      {label:'Beranda',href:'./index.html',key:'home'},
      {label:'Lanjutkan telaah kasus',href:'./development-case-r85.html',key:'development-case'},
    ]},
    {id:'planning',label:'Telaah perencanaan',subtitle:'Permasalahan, kewenangan, sasaran dan program',items:[
      {label:'Ringkasan kasus',href:'./development-case-r85.html#pi-view=ringkasan',key:'ringkasan'},
      {label:'Permasalahan & kewenangan',href:'./development-case-r85.html#pi-view=kewenangan',key:'kewenangan'},
      {label:'Program & subkegiatan',href:'./development-case-r85.html#pi-view=rencana',key:'rencana'},
      {label:'Telaah dasar hukum lanjutan',href:'./regulatory-r69e.html',key:'regulasi',module:'regulatory'},
    ]},
    {id:'fiscal',label:'Anggaran dan pendanaan',subtitle:'Kesesuaian, rekening dan perubahan APBD',items:[
      {label:'Lampiran APBD & rekening',href:'./development-case-r85.html#pi-view=anggaran',key:'anggaran'},
      {label:'Telaah anggaran lanjutan',href:'./workspace.html?pi_section=penganggaran',key:'penganggaran',module:'fiscal'},
    ]},
    {id:'evaluation',label:'Pelaksanaan dan evaluasi',subtitle:'Capaian, kendala dan perbaikan',items:[
      {label:'Temuan yang perlu ditelaah',href:'./index.html#actions-title',key:'temuan'},
      {label:'Evaluasi hasil lanjutan',status:'Belum tersedia untuk data kasus ini'},
    ]},
    {id:'evidence',label:'Dokumen dan dasar hukum',subtitle:'Berkas, sumber dan riwayat bukti',items:[
      {label:'Katalog dokumen',href:'./development-case-r85.html#pi-view=dokumen',key:'dokumen'},
      {label:'Pemeriksaan hukum lanjutan',href:'./regulatory-laravel-r70g.html',key:'regulatory-detail',module:'regulatory'},
    ]},
    {id:'review',label:'Temuan dan tindak lanjut',subtitle:'Pemeriksaan, rekomendasi dan keputusan manusia',items:[
      {label:'Meja pemeriksa',href:'./regulatory-trace-r70a.html#r84-review-workspace',key:'reviewer',module:'regulatory'},
      {label:'Rincian hubungan bukti',href:'./development-case-r85.html#pi-view=rinci',key:'rinci'},
    ]},
    {id:'specialist',label:'Telaah regulasi lanjutan',subtitle:'Riwayat perubahan dan hubungan ketentuan hukum',items:[
      {label:'Jejak ketentuan',href:'./regulatory-trace-r70a.html',key:'norma',module:'regulatory'},
      {label:'Naskah dan PDF regulasi',href:'./regulatory-sources-r70b.html',key:'naskah',module:'regulatory'},
      {label:'Riwayat perubahan peraturan',href:'./regulatory-laravel-r70g.html#r72-title',key:'perubahan',module:'regulatory'},
      {label:'Sasaran dan ruang lingkup lampiran',href:'./regulatory-laravel-r70g.html#r70g-documents',key:'cakupan',module:'regulatory'},
      {label:'Hubungan antar peraturan',href:'./regulatory-laravel-r70g.html#r74-title',key:'genealogi',module:'regulatory'},
      {label:'Meja telaah terpadu',href:'./regulatory-laravel-r70g.html#r75-title',key:'laravel',module:'regulatory'},
    ]},
    {id:'settings',label:'Pengaturan dan bantuan',subtitle:'Layanan AI opsional dan pengaturan lanjutan',items:[
      {label:'Bantuan analisis AI',href:'./ai-gateway.html',key:'ai'},
      {label:'Pengaturan AI',href:'./ai-settings.html',key:'ai-settings'},
      {label:'Paket dan akses layanan',href:'./subscription-r69e.html',key:'subscription'},
    ]},
  ]
  // Resolve exactly one canonical active leaf. Duplicate destinations are
  // intentional shortcuts, not independent current pages.
  function activeKey() {
    const page=location.pathname.split('/').pop() || 'index.html'
    const hash=location.hash || ''
    const section=new URLSearchParams(location.search).get('pi_section')
    if(page==='development-case-r85.html'){
      const match=/^#pi-view=(ringkasan|kewenangan|rencana|anggaran|dokumen|rinci)$/.exec(hash)
      const anchors={'#r106-annex-review':'anggaran','#r88-crosswalk':'rencana','#r86-lifecycle':'kewenangan','#r100-official-sources':'dokumen','#r85-evidence-title':'dokumen','#r85-graphs-title':'rinci','#r85-questions-title':'ringkasan'}
      return match ? match[1] : anchors[hash] || 'ringkasan'
    }
    if(page==='index.html'||page==='free-home-r69e.html')return hash==='#actions-title'?'temuan':'home'
    if(page==='workspace.html')return section
    if(page==='regulatory-trace-r70a.html')return hash==='#r84-review-workspace'?'reviewer':'norma'
    if(page==='regulatory-laravel-r70g.html')return Object.keys(laravelHashes).find(k=>laravelHashes[k]===hash)||'regulatory-detail'
    const routes={'regulatory-r69e.html':'regulasi','regulatory-sources-r70b.html':'naskah','regulatory-ledger-r70c.html':'perubahan','regulatory-scope-r70d.html':'cakupan','ai-gateway.html':'ai','ai-settings.html':'ai-settings','subscription-r69e.html':'subscription'}
    return routes[page]||null
  }
  function create(tag,cls,text,parent) {
    const el=document.createElement(tag)
    if(cls) el.className=cls
    if(text!=null) el.textContent=text
    if(parent) parent.appendChild(el)
    return el
  }
  // Scroll only the sidebar, never the document or the active work pane.
  function revealActive(nav, leaf) {
    if(!leaf)return
    requestAnimationFrame(()=>{
      if(!leaf.isConnected || !leaf.closest)return
      const sidebar=nav.closest('.sidebar, .shell > aside')
      if(!sidebar || sidebar.scrollHeight<=sidebar.clientHeight)return
      const bounds=sidebar.getBoundingClientRect(), target=leaf.getBoundingClientRect()
      const top=bounds.top+12,bottom=bounds.bottom-12
      if(target.top<top)sidebar.scrollTop+=target.top-top
      else if(target.bottom>bottom)sidebar.scrollTop+=target.bottom-bottom
    })
  }
  function draw(nav) {
    if(nav.dataset.piHierarchyReady==='true') return
    nav.dataset.piHierarchyReady='true'
    nav.classList.add('pi-app-menu')
    nav.replaceChildren()
    const current=activeKey()
    let activeLeaf=null
    nav.dataset.piActiveKey=current||''
    for(let i=0;i<spec.length;i++) {
      const group=spec[i]
      const locked=false // task navigation itself never grants domain access
      if(i===0) create('div','pi-app-group-label','MULAI PEKERJAAN',nav)
      if(i===1) create('div','pi-app-group-label','PILIH TAHAP TELAAH',nav)
      const details=create('details','pi-app-group',null,nav)
      details.dataset.piApp=group.id
      const hasActive=group.items.some(x=>x.key===current && (!x.module||modulesAllowed.has(x.module)))
      details.open=!locked && hasActive
      if(hasActive)details.classList.add('is-current')
      const summary=create('summary','pi-app-group-summary',null,details)
      create('span','pi-app-group-name',group.label,summary)
      const chevron=create('span','pi-app-group-chevron','⌄',summary)
      chevron.setAttribute('aria-hidden','true')
      create('small','pi-app-subtitle',group.subtitle,details)
      if(locked){
        details.classList.add("is-locked")
        const upsell=create("a","pi-app-upgrade","Perlu berlangganan · lihat katalog",details)
        upsell.href="./subscription-r69e.html"
        continue
      }
      const list=create('div','pi-app-submenu',null,details)
      const displayItems=group.id==="superior"&&planName==="FREE"
        ? group.items.filter(item=>item.key==="home"||item.key==="development-case")
        : group.items
      for(const item of displayItems) {
        if(item.href && (!item.module || modulesAllowed.has(item.module))) {
          const a=create('a','pi-app-item',item.label,list)
          a.href=item.href
          if(item.key===current) {
            a.classList.add('active')
            a.setAttribute('aria-current','page')
            activeLeaf=a
          }
        } else {
          const row=create('div','pi-app-item pi-app-unavailable',null,list)
          create('span','',item.label,row)
          create('small','',item.status||(item.module?'Memerlukan akses modul terkait':'Belum tersedia'),row)
          row.title='Fitur belum tersedia atau akses modul belum diberikan'
        }
      }
      // Keep the current context visible while another group is explored.
      // Native details toggles must not race with entitlement redraws.
    }
    revealActive(nav,activeLeaf)
    const route=create('div','pi-app-route',null,nav)
    create('strong','','CARA MENGGUNAKAN PI',route)
    create("span","","Pilih pekerjaan, periksa dokumen dan bukti, lalu catat hal yang perlu ditindaklanjuti. Data belum lengkap tidak berarti disetujui.",route)
  }
  function updateLegacyAside(aside) {
    if(!aside)return
    aside.classList.add('pi-r69e-grouped-sidebar')
    let nav=aside.querySelector(':scope > nav[data-pi-app-nav]')
    if(!nav) {
      nav=document.createElement('nav')
      nav.setAttribute('aria-label','Hierarki aplikasi Planning Intelligence')
      nav.setAttribute('data-pi-app-nav','')
      aside.appendChild(nav)
    }
    draw(nav)
    const disclaimer=aside.querySelector('.pi-tenant-disclaimer')
    if(disclaimer&&disclaimer.textContent!=='Autentikasi server QA aktif · SSO produksi belum aktif')
      disclaimer.textContent='Autentikasi server QA aktif · SSO produksi belum aktif'
    const caveat=aside.querySelector('.pi-ux-caveat')
    if(caveat&&caveat.textContent!=='R69E · Login QA aktif; tenant produksi dan SSO belum diaktifkan')
      caveat.textContent='Login lokal aktif; SSO dan layanan produksi belum disahkan'
  }
  let scheduled=false
  function patch() {
    scheduled=false
    const home=document.querySelector('nav[data-pi-app-nav]')
    if(home)draw(home)
    const legacy=document.querySelector('.shell > aside')
    if(legacy)updateLegacyAside(legacy)
  }
  function schedule(){if(scheduled)return;scheduled=true;requestAnimationFrame(patch)}
  patch()
  fetch("/api/qa-subscription-r69e/entitlements",{credentials:"same-origin",cache:"no-store"})
    .then(r=>{if(!r.ok)throw Error("ENTITLEMENT_UNAVAILABLE");return r.json()})
    .then(data=>{
      if(!Array.isArray(data.modules))throw Error("INVALID_ENTITLEMENTS")
      modulesAllowed=new Set(data.modules)
      planName=data.plan
      for(const el of document.querySelectorAll("nav[data-pi-app-nav]")){el.dataset.piHierarchyReady="";draw(el)}
    }).catch(()=>{ /* default Free; server rejects unauthorized routes */ })
  const root=document.getElementById('root')
  if(root)new MutationObserver(schedule).observe(root,{subtree:true,childList:true,characterData:true})
  function refreshActive() {
    // R74 and R75 share one HTML document: a hash-only navigation must
    // refresh the active sidebar item without reloading the page.
    for (const nav of document.querySelectorAll('nav[data-pi-app-nav]')) {
      if(nav.dataset.piActiveKey===(activeKey()||'')) {
        const leaf=nav.querySelector?.('a[aria-current="page"]')
        const group=leaf?.closest?.('details.pi-app-group')
        if(group)group.open=true
        revealActive(nav,leaf)
        continue
      }
      nav.dataset.piHierarchyReady = ''
      draw(nav)
    }
  }
  window.addEventListener('hashchange',refreshActive)
  window.addEventListener('popstate',refreshActive)
  window.addEventListener('pageshow',refreshActive)
  document.addEventListener('pi:workspace-view',refreshActive)
  document.addEventListener('DOMContentLoaded',schedule)
})()
