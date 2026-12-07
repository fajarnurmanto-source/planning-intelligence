/* R69E inline account menu. Backend authorizes every resource. */
(() => {
  let cataloguePromise, sessionPromise
  const activeSession=()=>{
    if(!sessionPromise)sessionPromise=fetch('/api/auth/session',{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}})
      .then(async r=>{if(!r.ok){location.replace('./login.html');throw Error('Sesi tidak tersedia')}const user=await r.json();if(typeof user.tenant_id!=='string'||!user.tenant_id.trim())throw Error('Identitas institusi tidak tersedia');return user})
      .catch(e=>{sessionPromise=null;throw e})
    return sessionPromise
  }
  window.PIRegulatoryIdentity=Object.freeze({
    label(doc){
      const kinds={PERWAL:'Perwal',PERDA:'Perda',KEPWAL:'Kepwal'}
      return (kinds[doc.instrument]||doc.instrument)+' '+doc.number+'/'+doc.year+' tentang '+doc.title
    },
    session(){return activeSession()},
    load(){return this.readModel().then(model=>model.documents)},
    readModel(){
      if(!cataloguePromise)cataloguePromise=activeSession().then(user=>fetch('/api/qa-superior-r100/official-sources',{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}})
        .then(async r=>{if(!r.ok){if(r.status===401){sessionPromise=null;location.replace('./login.html')}throw Error('Katalog tidak tersedia')}const d=await r.json();if(d.schema!=='PI_R100_OFFICIAL_SOURCE_METADATA_READ_MODEL_V1'||d.tenant_id!==user.tenant_id||d.interpretation?.production_admission!=='DENIED'||!Array.isArray(d.documents)||!d.documents.every(doc=>doc&&['id','instrument','title','official_url'].every(k=>typeof doc[k]==='string'&&doc[k].trim())&&(Number.isInteger(doc.number)&&doc.number>0||typeof doc.number==='string'&&/^[0-9]+$/.test(doc.number))&&Number.isInteger(doc.year)))throw Error('Kontrak katalog tidak sesuai');return d}))
        .catch(e=>{cataloguePromise=null;throw e})
      return cataloguePromise
    },
    async resolve(id,fallback){
      try{const d=(await this.load()).find(x=>x.id===id);return d?this.label(d):fallback+' · judul belum terverifikasi'}
      catch{return fallback+' · judul belum terverifikasi'}
    }
  })
  async function setup() {
    const user = await activeSession()
    const menu = document.createElement('div')
    menu.className = 'pi-user-bar'
    const identity = document.createElement('span')
    identity.textContent = `${user.username} · ${window.PIGlossary?.role(user.role)||user.role.replace('_',' ')}`
    const button = document.createElement('button')
    button.textContent = 'Keluar'
    button.onclick = async () => {
      button.disabled = true
      try {
        const end = await fetch('/api/auth/logout', {method:'POST',credentials:'same-origin',headers:{'X-CSRF-TOKEN':user.csrf}})
        if (!end.ok) throw new Error('Gagal keluar')
        location.replace('./login.html')
      } catch {button.textContent='Coba lagi';button.disabled=false}
    }
    const search=document.createElement('button')
    search.type='button';search.className='pi-search-icon';search.title='Cari di PI (Ctrl+K)';search.setAttribute('aria-label','Cari di PI (Ctrl+K)')
    Object.assign(search.style,{display:'inline-flex',alignItems:'center',justifyContent:'center',width:'38px',height:'38px',minWidth:'38px',padding:'0',background:'transparent',color:'#106965',border:'1px solid #b9d1ce',borderRadius:'8px',boxSizing:'border-box',flexShrink:'0'})
    const ns='http://www.w3.org/2000/svg'
    const svg=document.createElementNS(ns,'svg');for(const [k,v] of Object.entries({width:'20',height:'20',viewBox:'0 0 24 24',fill:'none',stroke:'currentColor','stroke-width':'2','stroke-linecap':'round','aria-hidden':'true',focusable:'false'}))svg.setAttribute(k,v)
    const lens=document.createElementNS(ns,'circle');lens.setAttribute('cx','11');lens.setAttribute('cy','11');lens.setAttribute('r','7')
    const handle=document.createElementNS(ns,'path');handle.setAttribute('d','m16 16 4 4');svg.append(lens,handle);search.append(svg)
    const dialog=document.createElement('dialog')
    dialog.setAttribute('aria-label','Pencarian PI')
    Object.assign(dialog.style,{width:'min(640px, 92vw)',maxHeight:'80vh',background:'#102e37',color:'#eaf8f3',border:'1px solid #39726d',borderRadius:'12px',padding:'20px',boxSizing:'border-box'})
    const heading=document.createElement('h2');heading.textContent='Cari di PI'
    const input=document.createElement('input');input.type='search';input.placeholder='Cari fitur, produk hukum, dokumen…';input.setAttribute('aria-label','Kata kunci pencarian')
    Object.assign(input.style,{width:'100%',padding:'12px',boxSizing:'border-box',fontSize:'16px'})
    const close=document.createElement('button');close.type='button';close.textContent='Tutup';close.onclick=()=>dialog.close()
    const retry=document.createElement('button');retry.type='button';retry.textContent='Muat ulang katalog';retry.hidden=true;
    const status=document.createElement('p');status.setAttribute('role','status')
    const results=document.createElement('div')
    dialog.append(heading,input,close,retry,status,results);document.body.append(dialog)
    let catalogue=[],loading=false,catalogueFailed=false,guidance=[],guidanceState='pasal terpilih belum dimuat',guidanceRequest=0
    const normalize=v=>String(v??'').normalize('NFKC').toLowerCase().replace(/[^\p{L}\p{N}]+/gu,' ').trim()
    const render=()=>{
      results.replaceChildren()
      retry.hidden=!catalogueFailed||loading;
      const terms=normalize(input.value).split(' ').filter(Boolean)
      if(!terms.length){status.textContent=(catalogueFailed?'Katalog dokumen belum tersedia. Pencarian fitur tetap dapat digunakan; pilih Muat ulang katalog.':loading?'Memuat katalog dokumen…':'Ketik kata kunci untuk mencari fitur dan katalog produk hukum.')+' · '+guidanceState;return}
      const entries=[]
      for(const a of document.querySelectorAll('nav[data-pi-app-nav] a.pi-app-item[href]')){
        const u=new URL(a.href,location.href)
        if(u.origin===location.origin)entries.push({label:a.textContent,href:u.href,kind:'Fitur'})
      }
      for(const d of catalogue){
        try{
          const u=new URL(d.official_url)
          if(u.protocol!=='https:'||u.hostname!=='jdih.jogjakota.go.id'||u.username||u.password||u.port||u.search||u.hash||!/^\/home\/produk_hukum\/detail\/[0-9]+$/.test(u.pathname))continue
          entries.push({label:window.PIRegulatoryIdentity.label(d),href:u.href,kind:'Metadata resmi · '+d.id,keywords:d.title+' '+d.kind+' '+d.period})
        }catch{}
      }
      entries.push(...guidance)
      const matches=entries.filter(e=>terms.every(t=>normalize(e.label+' '+e.kind+' '+(e.keywords||'')).includes(t))).slice(0,30)
      status.textContent=matches.length+' hasil ditampilkan'+(loading?' · memuat katalog…':catalogueFailed?' · katalog tidak tersedia':' · indeks awal, bukan seluruh isi PDF')+' · '+guidanceState
      for(const e of matches){
        const a=document.createElement('a');a.href=e.href;a.textContent=e.label+' · '+e.kind
        Object.assign(a.style,{display:'block',padding:'10px',color:'#baf1d5',borderBottom:'1px solid #31545b',overflowWrap:'anywhere'})
        a.addEventListener('click',()=>dialog.close());results.append(a)
      }
    }
    const reloadCatalogue=async()=>{
      if(loading)return;
      loading=true;render()
      try{catalogue=await window.PIRegulatoryIdentity.load();catalogueFailed=false}catch{catalogue=[];catalogueFailed=true}
      finally{loading=false;if(dialog.open)render()}
    }
    const reloadGuidance=async()=>{
      const request=++guidanceRequest
      guidance=[];guidanceState='memuat pasal pedoman terpilih';render()
      const selected=document.getElementById('r86-target-year')?.value||String(new Date().getFullYear()+1)
      const asOf=document.getElementById('r86-as-of')?.value||new Date().toLocaleDateString('en-CA')
      const read=async year=>{
        const r=await fetch('/api/qa-superior-r86/regulatory-lifecycle?'+new URLSearchParams({target_year:year,as_of:asOf}),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}})
        if(!r.ok)throw Error('GUIDANCE_UNAVAILABLE')
        const d=await r.json(),a=d.annual_guidance
        if(d.schema!=='PI_R86_REGULATORY_DEVELOPMENT_LIFECYCLE_V1'||d.tenant_id!==user.tenant_id||a?.schema!=='PI_ANNUAL_GUIDANCE_CONTEXT_V1'
          ||a.production_admission!=='DENIED'||a.legal_harmonization!=='NOT_ASSESSED'||a.numeric_comparison!=='BLOCKED'||!Array.isArray(a.groups))throw Error('GUIDANCE_CONTRACT')
        return d
      }
      try{
        const first=await read(selected),years=first.annual_guidance.available_target_years
        if(!Array.isArray(years)||!years.every(y=>Number.isInteger(y)&&y>=2000&&y<=2100))throw Error('GUIDANCE_SCOPE')
        const models=[first,...await Promise.all(years.filter(y=>String(y)!==selected).slice(0,3).map(read))]
        const found=[]
        for(const d of models){
          if(d.source_registry_sha256!==first.source_registry_sha256)throw Error('GUIDANCE_VERSION_CHANGED')
          for(const g of d.annual_guidance.groups)for(const item of g.requirements){
            if(typeof item.summary!=='string'||typeof item.locator!=='string'||!Number.isInteger(item.physical_page))throw Error('GUIDANCE_RECORD')
            found.push({label:item.locator+' · '+item.summary,kind:'Ringkasan pasal terpilih '+d.annual_guidance.target_year+' · halaman '+item.physical_page,
              keywords:g.artifact+' '+item.regulation_version_id,href:'/development-case-r85.html?'+new URLSearchParams({annual_target_year:d.annual_guidance.target_year,annual_as_of:asOf})+'#r86-lifecycle'})
          }
        }
        if(request!==guidanceRequest)return
        guidance=found;guidanceState='ringkasan pasal pedoman terdaftar; bukan seluruh isi dokumen'
      }catch{if(request!==guidanceRequest)return;guidance=[];guidanceState='pasal pedoman belum tersedia; pencarian fitur tetap dapat digunakan'}
      if(dialog.open)render()
    }
    const open=async()=>{
      if(dialog.open)return
      dialog.showModal();input.focus();await Promise.all([reloadCatalogue(),reloadGuidance()])
    }
    retry.onclick=reloadCatalogue;
    search.onclick=open;input.addEventListener('input',render)
    document.addEventListener('keydown',e=>{if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){e.preventDefault();open()}})
    dialog.addEventListener('close',()=>search.focus())
    menu.append(search,identity,button)
    const attach = () => {
      const host = document.querySelector('.topbar, .shell > main > header, .masthead')
      if(!host)return false
      if(menu.parentNode!==host)host.appendChild(menu)
      return true
    }
    if(!attach()) {
      const observer = new MutationObserver(() => {if(attach())observer.disconnect()})
      observer.observe(document.body,{childList:true,subtree:true})
    }
  }
  document.addEventListener('DOMContentLoaded', () => setup().catch(() => location.replace('./login.html')))
})()
