#!/usr/bin/env node
// PI R95: dependency-free Chrome DevTools browser acceptance.
// Only GitHub Actions Linux runner, synthetic R93 user and localhost:19893.
// Real browser desktop 1440px + mobile 390px; clicks R88 crosswalk and
// R89 *preview only*, never provider-run/consent/reviewer POST.
// Requires Chrome preinstalled on hosted runner, zero npm packages.
import assert from 'node:assert/strict'
import {spawn, spawnSync} from 'node:child_process'
import {existsSync, mkdtempSync, readFileSync, rmSync, renameSync, statSync} from 'node:fs'
import {join} from 'node:path'
import {createHash} from 'node:crypto'
import {setTimeout as delay} from 'node:timers/promises'

assert.equal(process.env.GITHUB_ACTIONS,'true','R95 only runs on CI')
assert.equal(process.env.APP_ENV,'testing','R95 requires testing environment')
assert.equal(process.env.PI_R93_CI_ORIGIN,'http://127.0.0.1:19893','no owner 8820 access')
assert.ok(process.env.RUNNER_TEMP,'R95 runner temporary home required')
let chrome=''
for(const executable of ['google-chrome','google-chrome-stable','chromium','chromium-browser']){
  const result=spawnSync('which',[executable],{encoding:'utf8'})
  if(result.status===0){chrome=result.stdout.trim();break}
}
assert.ok(chrome,'PI_R95_CHROME_NOT_INSTALLED_ON_RUNNER')
let profile,spawned,port
async function startChrome(){
 for(let attempt=1;attempt<=2;attempt++){
  profile=mkdtempSync(join(process.env.RUNNER_TEMP,'pi-r95-cdp-'))
  let stderr=''
  let spawnError=false
  spawned=spawn(chrome,[
  '--headless=new','--disable-gpu','--disable-dev-shm-usage',
  '--no-first-run','--disable-background-networking','--disable-extensions',
  '--remote-allow-origins=*','--remote-debugging-port=0',
  '--user-data-dir='+profile,'--window-size=1440,900','about:blank',
],{stdio:['ignore','ignore','pipe']})
  spawned.on('error',()=>{spawnError=true})
  spawned.stderr.on('data',chunk=>{stderr=(stderr+chunk.toString()).slice(-4000)})
  for(let i=0;i<150;i++){
    if(spawnError||spawned.exitCode!==null)break
    const file=join(profile,'DevToolsActivePort')
    if(existsSync(file)){
      const candidate=Number(readFileSync(file,'utf8').split(/\r?\n/)[0])
      if(candidate>0&&candidate<=65535){
        try{
          const response=await fetch('http://127.0.0.1:'+candidate+'/json/version',{signal:AbortSignal.timeout(1000)})
          if(response.ok){port=candidate;return}
        }catch{}
      }
    }
    await delay(200)
  }
  console.error('PI_R95_CHROME_START_ATTEMPT_FAILED='+attempt+' '+stderr)
  try{spawned.kill('SIGKILL')}catch{}
  await delay(500)
  try{rmSync(profile,{recursive:true,force:true})}catch{}
 }
 throw new Error('PI_R95_CHROME_DEBUG_PORT_TIMEOUT_AFTER_TWO_ATTEMPTS')
}
let ws
let send
try{
  await startChrome()
  let targets=await (await fetch('http://127.0.0.1:'+port+'/json')).json()
  let tab=targets.find(t=>t.type==='page')
  if(!tab){
    tab=await (await fetch('http://127.0.0.1:'+port+'/json/new?about:blank',{method:'PUT'})).json()
  }
  assert.ok(tab.webSocketDebuggerUrl,'PI_R95_DEVTOOLS_PAGE_TARGET_NOT_FOUND')
  ws=new WebSocket(tab.webSocketDebuggerUrl)
  await new Promise((resolve,reject)=>{
    ws.addEventListener('open',resolve,{once:true})
    ws.addEventListener('error',reject,{once:true})
  })
  let seq=0
  const pending=new Map()
  let externalRequests=0
  ws.addEventListener('message',event=>{
    const data=JSON.parse(event.data)
    if(data.method==='Network.requestWillBeSent'){
      const url=data.params?.request?.url||''
      if(/^https?:\/\//i.test(url)&&!url.startsWith('http://127.0.0.1:19893/')){
        externalRequests++
      }
    }
    if(typeof data.id!=='number')return
    const p=pending.get(data.id)
    if(!p)return
    pending.delete(data.id)
    if(data.error)p.reject(new Error(data.error.message||'CDP error'))
    else p.resolve(data.result||{})
  })
  send=(method,params={})=>{
    const id=++seq
    return Promise.race([
      new Promise((resolve,reject)=>{
        pending.set(id,{resolve,reject})
        ws.send(JSON.stringify({id,method,params}))
      }),
      delay(12000).then(()=>{throw new Error('PI_R95_CDP_TIMEOUT_'+method)})
    ])
  }
  async function evalPage(expression){
    const data=await send('Runtime.evaluate',{
      expression,awaitPromise:true,returnByValue:true,
    })
    if(data.exceptionDetails)throw new Error('PI_R95_PAGE_JAVASCRIPT_EXCEPTION')
    return data.result?.value
  }
  async function until(expression,label){
    for(let i=0;i<90;i++){
      try{
        if(await evalPage(expression))return
      }catch{ /* page navigation or DOM not yet ready */ }
      await delay(200)
    }
    throw new Error('PI_R95_BROWSER_WAIT_FAILED_'+label)
  }
  async function navigate(path){
    await send('Page.navigate',{url:'http://127.0.0.1:19893'+path})
    await until("document.readyState === 'complete'",'PAGE_LOADED')
  }
  await send('Page.enable')
  await send('Runtime.enable')
  await send('Network.enable')
  await send('Emulation.setDeviceMetricsOverride',{
    width:1440,height:900,deviceScaleFactor:1,mobile:false,
  })
  // Observe the running Linux browser's isolation, not just absence of a flag.
  await send('Page.navigate',{url:'chrome://sandbox/'})
  await until("document.readyState === 'complete' && document.body.innerText.includes('Seccomp-BPF sandbox')",'BROWSER_SANDBOX_STATUS')
  const sandbox=await evalPage('document.body.innerText')
  assert.match(sandbox,/Seccomp-BPF sandbox\s+Yes/i,'PI_ARCHIVE_SECCOMP_REQUIRED')
  assert.ok(/PID namespaces\s+Yes/i.test(sandbox)||/SUID sandbox\s+Yes/i.test(sandbox),'PI_ARCHIVE_PROCESS_SANDBOX_REQUIRED')
  console.log('PI_ARCHIVE_BROWSER_SANDBOX=PASS:Seccomp-BPF and process isolation observed')
  await navigate('/login.html')
  // PXT actual browser, isolated account only. No visual mock or production auth.
  await until("document.querySelector('#submit')?.disabled===false",'PXT_LOGIN_READY')
  async function pxtCheck(path,mobile){
    await send('Emulation.setDeviceMetricsOverride',{width:mobile?390:1440,height:mobile?844:900,deviceScaleFactor:1,mobile})
    await navigate(path)
    await until("document.body.classList.contains('pi-pxt') && getComputedStyle(document.body).colorScheme==='light'",'PXT_LIGHT_READY')
    const metrics=await evalPage("({width:innerWidth,doc:document.documentElement.scrollWidth,mark:document.querySelector('.pi-mark')?.naturalWidth,focus:getComputedStyle(document.body).colorScheme})")
    assert.ok(metrics.width>=(mobile?385:1300)&&metrics.width<=(mobile?400:1440),'PXT_VIEWPORT_'+JSON.stringify(metrics))
    assert.ok(metrics.doc<=metrics.width+3,'PXT_OVERFLOW_'+JSON.stringify(metrics))
    assert.ok(metrics.mark>0,'PXT_LOGOMARK_MISSING')
  }
  await pxtCheck('/login.html',false)
  await pxtCheck('/login.html',true)
  await pxtCheck('/login.html',false)
  await until("document.querySelector('#submit')?.disabled===false",'PXT_LOGIN_DESKTOP_READY')
  const logged=await evalPage("(async function(){"+
    "const s=await fetch('/api/auth/setup-status',{credentials:'same-origin'});"+
    "const d=await s.json();"+
    "const r=await fetch('/api/auth/login',{method:'POST',credentials:'same-origin',"+
    "headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':d.csrf},"+
    "body:JSON.stringify({username:'r93_ci_operator',password:'R93-CI-Only-Password-Not-A-User-Secret!'})});"+
    "return {status:r.status,setup:s.status,needs_setup:d.needs_setup};})()")
  assert.equal(logged.setup,200)
  assert.equal(logged.needs_setup,false)
  assert.equal(logged.status,200)

  const source=join(process.env.RUNNER_TEMP,'metro.xlsx')
  const hash='18AF0CA3A8D66F32AB07D5829693157655BFE83A1F4676BEDE27F7B46F25979C'
  assert.equal(createHash('sha256').update(readFileSync(source)).digest('hex').toUpperCase(),hash)
  await navigate('/regulatory-sources-r70b.html')
  await until("!!document.querySelector('#document-evidence-upload')",'ARCHIVE_FORM')
  // Browser real multipart request, no CSRF header must be rejected.
  // Laravel may accept a browser same-origin request via Fetch Metadata.
  // Exercise a genuinely non-same-origin tokenless request using the disposable session.
  assert.ok(await evalPage("!document.querySelector('#document-evidence-upload [name=local_processing_rights]') && !document.querySelector('#document-evidence-upload [name=pdf_pages]')"),'NO_REDUNDANT_UPLOAD_FIELDS')
  const cookies=await send('Network.getCookies',{urls:['http://127.0.0.1:19893/']})
  const cookie=cookies.cookies.map(c=>c.name+'='+c.value).join('; ')
  const bad=await fetch('http://127.0.0.1:19893/api/document-evidence',{method:'POST',headers:{Cookie:cookie,Accept:'application/json','Content-Type':'application/json','Origin':'http://127.0.0.1:19894','Sec-Fetch-Site':'cross-site'},body:'{}'})
  assert.ok([403,419].includes(bad.status),'ARCHIVE_CSRF_CROSS_SITE_'+bad.status)
  const root=await send('DOM.getDocument')
  const input=await send('DOM.querySelector',{nodeId:root.root.nodeId,selector:'#document-evidence-upload input[type=file]'})
  assert.ok(input.nodeId)
  await send('DOM.setFileInputFiles',{nodeId:input.nodeId,files:[source]})
  await evalPage("document.querySelector('#document-evidence-upload [name=document_id]').value='QA-METRO'; document.querySelector('#document-evidence-upload button').click()")
  await until("document.querySelector('#document-evidence-state')?.textContent.match(/Dokumen berhasil dibaca dan disimpan|Dokumen belum dapat diproses/)",'ARCHIVE_UPLOAD')
  assert.match(await evalPage("document.querySelector('#document-evidence-state').textContent"),/^Dokumen berhasil dibaca dan disimpan/,'ARCHIVE_UI_UPLOAD_HOLD')
  const href=await evalPage("document.querySelector('#document-evidence-result a').getAttribute('href')")
  assert.match(href,/^\/api\/document-evidence\/[A-F0-9]{64}\/original$/)
  const id=href.split('/')[3]
  async function api(path,method='GET'){
    return evalPage("(async()=>{const u=await (await fetch('/api/auth/session')).json();const r=await fetch("+JSON.stringify(path)+",{method:"+JSON.stringify(method)+",credentials:'same-origin',headers:{Accept:'application/json','X-CSRF-TOKEN':u.csrf}});let b={};try{b=await r.json()}catch{}return {status:r.status,state:b.state,source:b.source_sha256,count:b.fragment_count,numeric:b.numeric_admission,production:b.production_admission}})()")
  }
  let receipt=await api('/api/document-evidence/'+id+'?replay=1')
  assert.deepEqual(receipt,{status:200,state:'REPLAY_MATCH',source:hash,count:8954,numeric:0,production:'DENIED'})
  const download=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(href)+");const b=await r.arrayBuffer();const d=await crypto.subtle.digest('SHA-256',b);return {status:r.status,hash:Array.from(new Uint8Array(d),x=>x.toString(16).padStart(2,'0')).join('').toUpperCase(),type:r.headers.get('content-type'),cache:r.headers.get('cache-control'),nosniff:r.headers.get('x-content-type-options')}})()")
  assert.equal(download.status,200);assert.equal(download.hash,hash);assert.match(download.type,/application\/octet-stream/);assert.equal(download.nosniff,'nosniff');assert.match(download.cache,/no-store/)
  assert.equal((await api('/api/document-evidence/'+id+'/backup','POST')).status,200)
  const tenant=createHash('sha256').update('ID-DIY-YOG').digest('hex')
  const archive=join(process.env.LARAVEL_STORAGE_PATH,'app/private/document-evidence',tenant,id)
  assert.ok(existsSync(archive))
  assert.equal(statSync(join(archive,'source.xlsx')).mode&0o077,0)
  renameSync(archive,archive+'-forensic')
  assert.equal((await api('/api/document-evidence/'+id+'/restore','POST')).status,200)
  assert.equal((await api('/api/document-evidence/'+id+'?replay=1')).state,'REPLAY_MATCH')
  // Direct unsigned web paths are not valid download paths.
  const direct=await evalPage("(async()=>{let r=await fetch('/storage/document-evidence/"+tenant+"/"+id+"/source.xlsx');return r.status})()")
  assert.notEqual(direct,200)
  // Same authenticated browser and retained independent HTML source pin.
  const htmlSource=join(process.env.RUNNER_TEMP,'sumedang.html')
  if(existsSync(htmlSource)){
    const htmlHash='9CF7B24E421E0B4770FE8A6225409DA5CAD0B70178965F7EC1D5B7B99317B285'
    assert.equal(createHash('sha256').update(readFileSync(htmlSource)).digest('hex').toUpperCase(),htmlHash)
    // Use a fresh page so the previous success message cannot satisfy the wait.
    await navigate('/regulatory-sources-r70b.html')
    await until("!!document.querySelector('#document-evidence-upload')",'HTML_ARCHIVE_FORM')
    const doc=await send('DOM.getDocument')
    const file=await send('DOM.querySelector',{nodeId:doc.root.nodeId,selector:'#document-evidence-upload input[type=file]'})
    await send('DOM.setFileInputFiles',{nodeId:file.nodeId,files:[htmlSource]})
    await evalPage("document.querySelector('#document-evidence-upload [name=document_id]').value='QA-SUMEDANG'; document.querySelector('#document-evidence-upload [name=extraction_scope]').value='HTML_TABLES'; document.querySelector('#document-evidence-upload button').click()")
    await until("document.querySelector('#document-evidence-state')?.textContent.match(/Dokumen berhasil dibaca dan disimpan|Dokumen belum dapat diproses/)",'HTML_ARCHIVE_UPLOAD')
    assert.match(await evalPage("document.querySelector('#document-evidence-state').textContent"),/^Dokumen berhasil dibaca dan disimpan/,'HTML_ARCHIVE_UI_HOLD')
    const htmlHref=await evalPage("document.querySelector('#document-evidence-result a').getAttribute('href')")
    const htmlId=htmlHref.split('/')[3]
    const htmlReceipt=await api('/api/document-evidence/'+htmlId+'?replay=1')
    assert.deepEqual(htmlReceipt,{status:200,state:'REPLAY_MATCH',source:htmlHash,count:14534,numeric:0,production:'DENIED'})
    assert.ok(await evalPage("(async()=>{const r=await fetch('/api/document-evidence/"+htmlId+"');const b=await r.json();return b.extraction_scope==='HTML_TABLES'&&b.catalogue.coverage.scope==='SELECTED_SUPPORTED_DOM_TABLES_ONLY'&&b.catalogue.coverage.complete_document_scope===false&&b.catalogue.coverage.table_holds.length===0;})()"))
    assert.match(await evalPage("document.querySelector('#document-evidence-result').textContent"),/konten di luar tabel tidak dikatalogkan/)
    const downloaded=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(htmlHref)+");const d=await crypto.subtle.digest('SHA-256',await r.arrayBuffer());return {status:r.status,hash:Array.from(new Uint8Array(d),x=>x.toString(16).padStart(2,'0')).join('').toUpperCase(),type:r.headers.get('content-type'),nosniff:r.headers.get('x-content-type-options')}})()")
    assert.equal(downloaded.status,200);assert.equal(downloaded.hash,htmlHash)
    assert.match(downloaded.type,/application\/octet-stream/);assert.equal(downloaded.nosniff,'nosniff')
    assert.equal((await api('/api/document-evidence/'+htmlId+'/backup','POST')).status,200)
    const htmlArchive=join(process.env.LARAVEL_STORAGE_PATH,'app/private/document-evidence',tenant,htmlId)
    renameSync(htmlArchive,htmlArchive+'-forensic')
    assert.equal((await api('/api/document-evidence/'+htmlId+'/restore','POST')).status,200)
    assert.equal((await api('/api/document-evidence/'+htmlId+'?replay=1')).state,'REPLAY_MATCH')
    console.log('PI_ARCHIVE_REAL_HTML=PASS:Sumedang14534, original SHA, replay, backup/restore, safe download')
  }else{
    console.log('PI_ARCHIVE_REAL_HTML=NOT_EXECUTED_PINNED_ORIGINAL_UNAVAILABLE')
  }
  await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:true})
  assert.ok(await evalPage("document.documentElement.scrollWidth<=innerWidth+3"),'ARCHIVE_MOBILE_OVERFLOW')
  assert.equal((await api('/api/auth/logout','POST')).status,200)
  assert.equal((await api('/api/document-evidence/'+id)).status,401)
  await navigate('/login.html')
  const viewer=await evalPage("(async()=>{const d=await (await fetch('/api/auth/setup-status')).json();return (await fetch('/api/auth/login',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':d.csrf},body:JSON.stringify({username:'r93_ci_viewer',password:'R93-CI-Viewer-Password-Not-A-Secret!'})})).status})()")
  assert.equal(viewer,200)
  assert.equal((await api('/api/document-evidence/'+id)).status,200)
  assert.equal((await api('/api/document-evidence/'+id+'/backup','POST')).status,403)
  assert.equal(externalRequests,0)
  console.log('PI_ARCHIVE_REAL_BROWSER=PASS:Metro8954, CSRF, original SHA, replay, backup/restore, public-path denial, viewer, mobile')
} finally {
  try{ws?.close()}catch{}
  try{spawned?.kill('SIGTERM')}catch{}
  try{rmSync(profile,{recursive:true,force:true})}catch{}
}
