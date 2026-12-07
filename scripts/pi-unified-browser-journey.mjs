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

  const source=join(process.env.RUNNER_TEMP,'nomenclature.pdf')
  const pin='3371D4ACD57C4B28D51FC613E6CA36F1DCBD334D41129A4A3D086868AA4A2A65'
  assert.equal(createHash('sha256').update(readFileSync(source)).digest('hex').toUpperCase(),pin)
  await navigate('/regulatory-sources-r70b.html')
  await until("!!document.querySelector('#document-evidence-upload')",'UNIFIED_FORM')
  assert.ok(await evalPage("!document.querySelector('#document-evidence-upload [name=local_processing_rights]') && !document.querySelector('#document-evidence-upload [name=pdf_pages]')"))
  const root=await send('DOM.getDocument')
  const input=await send('DOM.querySelector',{nodeId:root.root.nodeId,selector:'#document-evidence-upload input[type=file]'})
  await send('DOM.setFileInputFiles',{nodeId:input.nodeId,files:[source]})
  await evalPage("document.querySelector('#document-evidence-upload details').open=true; document.querySelector('[name=extraction_scope]').value='PDF_NATIVE_TABLES'; document.querySelector('[name=native_table_selection]').value='112'; document.querySelector('#document-evidence-upload button').click()")
  let status=''
  for(let i=0;i<900;i++){
    status=await evalPage("document.querySelector('#document-evidence-state')?.textContent||''")
    if(status.includes('Dokumen berhasil dibaca dan disimpan'))break
    if(status.includes('belum dapat diproses')||status.includes('tidak dapat dibaca'))throw new Error(status)
    await delay(200)
  }
  assert.match(status,/Dokumen berhasil dibaca dan disimpan/)
  assert.match(await evalPage("document.querySelector('#document-evidence-result').textContent"),/Engine: mineru/)
  const href=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(x=>x.textContent.includes('replay')).href")
  const q=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(href)+");const q=await r.json();return {status:r.status,state:q.state,hash:q.source_sha256,bundle:q.bundle_id,physical:q.physical_pages,scope:q.unified_pdf?.coverage?.selected_pages,nom:q.unified_pdf?.domain?.nomenclature}})()")
  assert.equal(q.status,200);assert.equal(q.state,'RETAINED_OBSERVATION_REPLAY_MATCH');assert.equal(q.hash,pin);assert.deepEqual(q.scope,[112])
  const expected=[
    ['1.01.06.1.01.0005','Penyediaan dan Pendistribusian Buku Cerita Rakyat Daerah Penunjang Literasi Kewenangan Provinsi','Buku'],
    ['1.01.06.1.01.0006','Peningkatan Apresiasi Siswa Terhadap Bahasa dan Sastra Daerah Kewenangan Provinsi','Peserta Didik'],
    ['1.01.06.1.01.0007','Penyusunan Modul dan Bahan Ajar Bahasa Daerah Kewenangan Provinsi','Dokumen'],
    ['1.01.07','PROGRAM PENDIDIKAN DAYAH',''],
    ['1.01.07.7.01','Pengelolaan Pendidikan Dayah',''],
    ['1.01.07.7.01.0001','Pembangunan Sarana dan Prasarana Dayah','Unit'],
    ['1.01.07.7.01.0002','Rehabilitasi Sarana dan Prasarana Dayah','Unit']]
  for(const [code,label,unit] of expected)assert.ok(q.nom.some(r=>r.code===code&&r.label===label&&r.unit===unit&&r.page===112),'NOMENCLATURE_MISMATCH_'+code)
  const original=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(x=>x.textContent.includes('Unduh dokumen asli')).href")
  const downloaded=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(original)+");const h=await crypto.subtle.digest('SHA-256',await r.arrayBuffer());return {status:r.status,hash:Array.from(new Uint8Array(h),x=>x.toString(16).padStart(2,'0')).join('').toUpperCase()}})()")
  assert.equal(downloaded.status,200);assert.equal(downloaded.hash,pin)
  console.log('PI_UNIFIED_REAL_BROWSER='+JSON.stringify({state:'PASS',bundle:q.bundle,physical:q.physical,selected:q.scope,nomenclature_matches:7,original_hash:'MATCH',replay:q.state,no_manual_rights_or_page_count:true}))
} finally {
  try{ws?.close()}catch{}
  try{spawned?.kill('SIGTERM')}catch{}
  try{rmSync(profile,{recursive:true,force:true})}catch{}
}
