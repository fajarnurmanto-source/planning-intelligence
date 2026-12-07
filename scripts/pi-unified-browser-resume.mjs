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

  const source=join(process.env.RUNNER_TEMP,'resume.pdf')
  const pin=createHash('sha256').update(readFileSync(source)).digest('hex').toUpperCase()
  await navigate('/regulatory-sources-r70b.html')
  await until("!!document.querySelector('#document-evidence-upload')",'UPLOAD_READY')
  // Deliberate network interruption only on the second advance; first actual
  // engine checkpoint must already exist. No mock engine or mock result.
  await evalPage("(()=>{let n=0;const native=window.fetch.bind(window);window.fetch=(url,opt)=>{if(String(url).includes('/pdf-jobs/')&&opt?.method==='POST'&&++n===2)return Promise.reject(new Error('PDF_JOB_RETRY_REQUIRED'));return native(url,opt)}})()")
  const root=await send('DOM.getDocument')
  const input=await send('DOM.querySelector',{nodeId:root.root.nodeId,selector:'#document-evidence-upload input[type=file]'})
  await send('DOM.setFileInputFiles',{nodeId:input.nodeId,files:[source]})
  await evalPage("document.querySelector('#document-evidence-upload button').click()")
  async function waitLong(expr,label){for(let n=0;n<2400;n++){try{if(await evalPage(expr))return}catch{}await delay(200)}throw Error(label)}
  await waitLong("document.querySelector('#document-evidence-state')?.textContent.includes('Pembacaan terhenti')",'EXPECTED_INTERRUPTION')
  const id=await evalPage("localStorage.getItem('pi-unified-pdf-job-v1')")
  assert.match(id,/^[A-F0-9]{64}$/)
  const state=await evalPage("(async()=>await (await fetch('/api/document-evidence/pdf-jobs/"+id+"')).json())()")
  assert.equal(state.completed_pages,8);assert.equal(state.physical_pages,9);assert.equal(state.source_sha256,pin)
  console.log('PI_RESUME_CHECKPOINT='+JSON.stringify({completed:8,physical:9,source_sha256:pin}))
  await navigate('/regulatory-sources-r70b.html')
  await until("Array.from(document.querySelectorAll('button')).some(b=>b.textContent==='Lanjutkan pembacaan PDF tersimpan'&&!b.hidden)",'RESUME_VISIBLE')
  // A new page has no file input data. Observe only one new engine advance
  // and one archive finalization; no upload request may occur.
  await evalPage("(()=>{window.piRequests=[];const native=window.fetch.bind(window);window.fetch=(url,opt)=>{if(opt?.method==='POST')window.piRequests.push(String(url));return native(url,opt)}})()")
  await evalPage("Array.from(document.querySelectorAll('button')).find(b=>b.textContent==='Lanjutkan pembacaan PDF tersimpan').click()")
  await waitLong("document.querySelector('#document-evidence-state')?.textContent.includes('Dokumen berhasil dibaca dan disimpan')",'RESUME_COMPLETE')
  const posts=await evalPage("window.piRequests")
  assert.deepEqual(posts,['/api/document-evidence/pdf-jobs/'+id,'/api/document-evidence/pdf-jobs/'+id])
  assert.equal(await evalPage("localStorage.getItem('pi-unified-pdf-job-v1')"),null)
  const href=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(x=>x.textContent.includes('replay')).href")
  const q=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(href)+");const q=await r.json();return {status:r.status,state:q.state,sha:q.source_sha256,pages:q.unified_pdf.coverage.selected_pages,tables:q.unified_pdf.coverage.tables,advisories:q.unified_pdf.coverage.resource_advisories,planning:q.unified_pdf.domain.planning}})()")
  assert.equal(q.status,200);assert.equal(q.state,'RETAINED_OBSERVATION_REPLAY_MATCH');assert.equal(q.sha,pin);assert.equal(q.pages.length,9)
  const last=q.tables.filter(t=>t.page===9&&t.columns===15)
  assert.equal(last.length,1);assert.equal(last[0].continues_prev,true,'Actual same-table continuation across batch boundary')
  assert.ok(q.planning.some(r=>r.code==='2.11.11.2.01.0004'&&r.raw==='1.404.846.250'&&r.page===9))
  console.log('PI_REAL_BROWSER_RESUME='+JSON.stringify({state:'PASS',pages:9,resumed_from:8,upload_repeated:false,replay:q.state,continuation:last[0].continues_prev,advisories:q.advisories}))
} finally {
  try{ws?.close()}catch{}
  try{spawned?.kill('SIGTERM')}catch{}
  try{rmSync(profile,{recursive:true,force:true})}catch{}
}
