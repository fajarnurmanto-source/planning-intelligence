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
let ramFixture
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

  await navigate('/regulatory-sources-r70b.html')
  const selector="document.querySelector('[aria-label=\"Pilih pekerjaan pembacaan PDF tersimpan\"]')"
  await until(selector+"?.options.length===2",'INVENTORY_READY')
  assert.deepEqual(await evalPage("Array.from("+selector+".options).map(o=>o.textContent)"),['QA-A — 8/9 halaman','QA-B — 9/9 halaman'])
  const button=label=>"Array.from(document.querySelectorAll('button')).find(b=>b.textContent==="+JSON.stringify(label)+"&&!b.hidden)"
  await evalPage(button('Lanjutkan pembacaan PDF tersimpan')+".click()")
  const bar="document.querySelector('progress[aria-label=\"Halaman PDF tersimpan\"]')"
  await until(bar+"?.value===8 && "+bar+".max===9 && !"+bar+".hidden",'CHECKPOINT_PROGRESS')
  assert.ok(await evalPage("document.body.innerText.includes('88.9%')"))
  assert.ok(await evalPage("document.querySelector('#document-evidence-state').textContent.includes('Menunggu worker lokal')"))
  // Simulate a known engine group-start RAM observation, using actual
  // server lock/status reading. This is not a physical low-memory stress test.
  const fixture=readFileSync(join(process.env.RUNNER_TEMP,'pi-progress-low-ram-job-path.txt'),'utf8')
  assert.ok(fixture.startsWith(process.env.LARAVEL_STORAGE_PATH+'/')&&/\.pdf-job-[A-F0-9]{64}$/.test(fixture))
  ramFixture=spawn('php',['-r','\$f=fopen(\$argv[1]."/worker-active.lock","c+b");if(!flock(\$f,LOCK_EX|LOCK_NB))exit(2);echo "READY\\n";fflush(STDOUT);sleep(60);',fixture].map(v=>v.replaceAll('\\
  await until("document.querySelector('#document-evidence-state').textContent.includes('Pembacaan dijeda')",'PAUSE')
  await until("!"+button('Lanjutkan pembacaan PDF tersimpan')+".disabled",'RESUME_ENABLED')
  assert.equal(await evalPage(bar+".value"),8)
  await evalPage("(()=>{const x="+selector+";x.value=x.options[1].value;x.dispatchEvent(new Event('change'))})()")
  await evalPage(button('Lanjutkan pembacaan PDF tersimpan')+".click()")
  await until(bar+"?.value===9 && "+bar+".max===9 && document.body.innerText.includes('Konsolidasi dan verifikasi')",'CONSOLIDATION')
  // Worker finalizes retained observations independently of browser.
  const worker=spawnSync('php',['artisan','pi:pdf-worker','--once'],{cwd:'laravel',encoding:'utf8',timeout:30000})
  assert.equal(worker.status,0,worker.stderr)
  await until("document.querySelector('#document-evidence-state').textContent.includes('Dokumen berhasil dibaca dan disimpan')",'COMPLETE')
  assert.equal(await evalPage(bar+".value"),100)
  const href=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(a=>a.textContent==='Unduh hasil ekstraksi (JSON)').href")
  const d=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(href)+");return {status:r.status,schema:(await r.json()).schema}})()")
  assert.equal(d.status,200);assert.equal(d.schema,'PI_DOCUMENT_ARCHIVE_V1')
  await navigate('/regulatory-sources-r70b.html')
  await until("document.body.innerText.includes('1 pekerjaan selesai.')",'COMPLETION_NOTICE')
  console.log('PI_WORKER_PROGRESS_BROWSER='+JSON.stringify({state:'PASS',checkpoint:'8/9',percent:88.9,pause:true,finalizing:true,complete:true,download:true,completion_notice:true,fixture:'synthetic checkpoints via actual worker finalization; no engine rerun'}))
} finally {
  try{ramFixture?.kill('SIGTERM')}catch{}
  try{ws?.close()}catch{}
  try{spawned?.kill('SIGTERM')}catch{}
  try{rmSync(profile,{recursive:true,force:true})}catch{}
}
,'
  await until("document.querySelector('#document-evidence-state').textContent.includes('Pembacaan dijeda')",'PAUSE')
  await until("!"+button('Lanjutkan pembacaan PDF tersimpan')+".disabled",'RESUME_ENABLED')
  assert.equal(await evalPage(bar+".value"),8)
  await evalPage("(()=>{const x="+selector+";x.value=x.options[1].value;x.dispatchEvent(new Event('change'))})()")
  await evalPage(button('Lanjutkan pembacaan PDF tersimpan')+".click()")
  await until(bar+"?.value===9 && "+bar+".max===9 && document.body.innerText.includes('Konsolidasi dan verifikasi')",'CONSOLIDATION')
  // Worker finalizes retained observations independently of browser.
  const worker=spawnSync('php',['artisan','pi:pdf-worker','--once'],{cwd:'laravel',encoding:'utf8',timeout:30000})
  assert.equal(worker.status,0,worker.stderr)
  await until("document.querySelector('#document-evidence-state').textContent.includes('Dokumen berhasil dibaca dan disimpan')",'COMPLETE')
  assert.equal(await evalPage(bar+".value"),100)
  const href=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(a=>a.textContent==='Unduh hasil ekstraksi (JSON)').href")
  const d=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(href)+");return {status:r.status,schema:(await r.json()).schema}})()")
  assert.equal(d.status,200);assert.equal(d.schema,'PI_DOCUMENT_ARCHIVE_V1')
  await navigate('/regulatory-sources-r70b.html')
  await until("document.body.innerText.includes('1 pekerjaan selesai.')",'COMPLETION_NOTICE')
  console.log('PI_WORKER_PROGRESS_BROWSER='+JSON.stringify({state:'PASS',checkpoint:'8/9',percent:88.9,pause:true,finalizing:true,complete:true,download:true,completion_notice:true,fixture:'synthetic checkpoints via actual worker finalization; no engine rerun'}))
} finally {
  try{ws?.close()}catch{}
  try{spawned?.kill('SIGTERM')}catch{}
  try{rmSync(profile,{recursive:true,force:true})}catch{}
}
)),{stdio:['ignore','pipe','pipe']})
  await Promise.race([new Promise((resolve,reject)=>{ramFixture.stdout.once('data',b=>String(b).includes('READY')?resolve():reject(Error('RAM_FIXTURE_NOT_READY')));ramFixture.once('error',reject);ramFixture.once('exit',()=>reject(Error('RAM_FIXTURE_EXITED')))}),delay(5000).then(()=>{throw Error('RAM_FIXTURE_TIMEOUT')})])
  await until("document.body.innerText.includes('RAM tersedia pada awal batch: 2.0 GiB.') && document.body.innerText.includes('PI tetap melanjutkan proses.')",'ACTIVE_LOW_RAM_ADVISORY')
  assert.equal(await evalPage(bar+".value"),8)
  ramFixture.kill('SIGTERM')
  await until("document.querySelector('#document-evidence-state').textContent.includes('Menunggu worker lokal')",'RETURN_TO_QUEUED')
  console.log('PI_ACTIVE_RAM_ADVISORY_BROWSER=PASS:controlled group-start 2GiB observation, actual HTTP and browser, progress retained; not physical stress')
  await evalPage(button('Jeda setelah batch berjalan')+".click()")
  await until("document.querySelector('#document-evidence-state').textContent.includes('Pembacaan dijeda')",'PAUSE')
  await until("!"+button('Lanjutkan pembacaan PDF tersimpan')+".disabled",'RESUME_ENABLED')
  assert.equal(await evalPage(bar+".value"),8)
  await evalPage("(()=>{const x="+selector+";x.value=x.options[1].value;x.dispatchEvent(new Event('change'))})()")
  await evalPage(button('Lanjutkan pembacaan PDF tersimpan')+".click()")
  await until(bar+"?.value===9 && "+bar+".max===9 && document.body.innerText.includes('Konsolidasi dan verifikasi')",'CONSOLIDATION')
  // Worker finalizes retained observations independently of browser.
  const worker=spawnSync('php',['artisan','pi:pdf-worker','--once'],{cwd:'laravel',encoding:'utf8',timeout:30000})
  assert.equal(worker.status,0,worker.stderr)
  await until("document.querySelector('#document-evidence-state').textContent.includes('Dokumen berhasil dibaca dan disimpan')",'COMPLETE')
  assert.equal(await evalPage(bar+".value"),100)
  const href=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(a=>a.textContent==='Unduh hasil ekstraksi (JSON)').href")
  const d=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(href)+");return {status:r.status,schema:(await r.json()).schema}})()")
  assert.equal(d.status,200);assert.equal(d.schema,'PI_DOCUMENT_ARCHIVE_V1')
  await navigate('/regulatory-sources-r70b.html')
  await until("document.body.innerText.includes('1 pekerjaan selesai.')",'COMPLETION_NOTICE')
  console.log('PI_WORKER_PROGRESS_BROWSER='+JSON.stringify({state:'PASS',checkpoint:'8/9',percent:88.9,pause:true,finalizing:true,complete:true,download:true,completion_notice:true,fixture:'synthetic checkpoints via actual worker finalization; no engine rerun'}))
} finally {
  try{ws?.close()}catch{}
  try{spawned?.kill('SIGTERM')}catch{}
  try{rmSync(profile,{recursive:true,force:true})}catch{}
}
