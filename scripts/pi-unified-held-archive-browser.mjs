#!/usr/bin/env node
// Real retained document archive/partial-structure browser qualification using existing CDP harness.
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
  const ciUsername=process.env.PI_INDEPENDENT_ARCHIVE_BROWSER_QA==='true'?'r93_ci_archive_operator':'r93_ci_operator';
  const loginProbe="(async function(){"+
    "const s=await fetch('/api/auth/setup-status',{credentials:'same-origin'});"+
    "const d=await s.json();"+
    "const r=await fetch('/api/auth/login',{method:'POST',credentials:'same-origin',"+
    "headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':d.csrf},"+
    "body:JSON.stringify({username:"+JSON.stringify(ciUsername)+",password:'R93-CI-Only-Password-Not-A-User-Secret!'})});"+
    "return {status:r.status,setup:s.status,needs_setup:d.needs_setup,retryAfter:r.headers.get('Retry-After')};})()";
  let logged=await evalPage(loginProbe);
  if(logged.status===429){
    assert.match(logged.retryAfter||'',/^[0-9]{1,2}$/,'QA_LOGIN_RETRY_HEADER');
    const seconds=Number(logged.retryAfter);assert.ok(seconds>=0&&seconds<=65,'QA_LOGIN_RETRY_BOUND');
    await delay((seconds+1)*1000);
    logged=await evalPage(loginProbe);
  }
  assert.equal(logged.setup,200)
  assert.equal(logged.needs_setup,false)
  assert.equal(logged.status,200)

  if(process.env.PI_INDEPENDENT_ARCHIVE_BROWSER_QA==='true'||process.env.PI_PERSISTENT_WORKSPACE_QA==='true'){
    const independent=process.env.PI_INDEPENDENT_ARCHIVE_BROWSER_QA==='true';
    const p=JSON.parse(readFileSync(join(process.env.RUNNER_TEMP,independent?'independent-archive-http.json':'persistent-workspace-http.json'),'utf8'))
    assert.equal(p.state,'PASS');assert.equal(p.pages,124)
    await navigate('/regulatory-sources-r70b.html')
    if(independent){
      const selector="document.querySelector('[aria-label=\"Pilih arsip segmented tersimpan\"]')";
      await until(selector+"?.hidden===false",'INDEPENDENT_ARCHIVE_INVENTORY');
      await evalPage(selector+".value="+JSON.stringify(p.archive_id));
      const open="Array.from(document.querySelectorAll('button')).find(b=>b.textContent==='Buka arsip segmented tersimpan')";
      await evalPage(open+".click()");
      await until("document.querySelector('#document-evidence-state').textContent.includes('1790 fragmen')",'INDEPENDENT_ARCHIVE_RENDER');
      const review="Array.from(document.querySelectorAll('#document-evidence-result a')).find(a=>a.textContent==='Telaah di PI Superior')";
      await until('!!'+review,'INDEPENDENT_ARCHIVE_LINK');
      assert.ok((await evalPage(review+'.href')).endsWith('?archive='+p.archive_id));await evalPage(review+'.click()');
    }else{
    const panel="Array.from(document.querySelectorAll('details')).find(d=>d.querySelector('summary')?.textContent==='Cari kandidat informasi dari halaman tersimpan')"
    await until(panel+"?.hidden===false",'PERSISTENT_WORKSPACE_JOB')
    await evalPage(panel+".open=true")
    const link="Array.from(document.querySelectorAll('a')).find(a=>!a.hidden&&a.textContent==='Telaah kandidat terindeks di PI Superior dan Specialized Apps')"
    await until("!!"+link,'PERSISTENT_WORKSPACE_LINK')
    assert.ok((await evalPage(link+".href")).endsWith('?job='+p.job_id))
    await evalPage(link+".click()")
    }
    const result="document.querySelector('#pi-unified-workspace-result')"
    const status="document.querySelector('#pi-unified-workspace-status')"
    const view="document.querySelector('#pi-unified-workspace-view')"
    await until(status+"?.textContent.includes('124/124 halaman terindeks')",'PERSISTENT_WORKSPACE_READY')
    async function select(name){
      await evalPage(view+".value="+JSON.stringify(name)+";"+view+".dispatchEvent(new Event('change'))")
      try{
        await until(status+"?.textContent.includes('124/124 halaman terindeks') && "+result+".dataset.workspace==="+JSON.stringify(name)+" && "+result+".innerText.includes('halaman 112 perlu ditelaah')",'PERSISTENT_VIEW_'+name)
      }catch(e){
        console.error('PI_WORKSPACE_BROWSER_DIAGNOSTIC='+JSON.stringify(await evalPage("({selected:"+view+".value,loaded:"+result+".dataset.workspace||null,http:"+result+".dataset.httpStatus||null,status:"+status+".textContent})")));
        throw e;
      }
    }
    for(const name of p.views)await select(name)
    if(independent&&process.env.PI_NATIVE_TRACE_BROWSER_QA==='true'){
      const traceLink=await evalPage("Array.from("+result+".querySelectorAll('a')).find(a=>a.textContent==='Unduh bukti tambahan jejak karakter halaman 112')?.href");
      assert.ok(traceLink?.endsWith('/'+p.archive_id+'/native-grid?page=112&trace=1'),'TRACE_LINK');
      const observed=await evalPage("(async()=>{const url="+JSON.stringify(traceLink)+";const res=await fetch(url,{credentials:'same-origin'});const x=await res.json();const t=x.observation?.trace_supplement;const row=t?.records?.find(r=>r.row===4&&r.column===18);return {status:res.status,cache:res.headers.get('Cache-Control'),bundle:x.bundle_id,source:x.source_sha256,page:x.physical_page,checks:x.trace_checks,delta:row?.trace_only_characters,replace:x.replacement_authorized,numeric:x.numeric_admission,production:x.production_admission,traceSource:t?.source_sha256}})()");
      assert.equal(observed.status,200);assert.equal(observed.bundle,p.archive_id);assert.equal(observed.page,112);
      assert.equal(observed.source,'836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD');
      assert.equal(observed.traceSource,observed.source);
      assert.deepEqual(observed.delta,{a:2,g:1,n:2,y:1});assert.equal(observed.checks.records,2);assert.equal(observed.checks.glyphs,291);
      assert.equal(observed.replace,false);assert.equal(observed.numeric,0);assert.equal(observed.production,'DENIED');
      assert.match(observed.cache,/no-store/);
      const held=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(traceLink.replace('page=112','page=111'))+");return r.status})()");
      assert.equal(held,409,'UNHELD_PAGE_MUST_REFUSE');
      console.log('PI_NATIVE_TRACE_ARCHIVE_BROWSER='+JSON.stringify({state:'PASS',archive:p.archive_id,page:112,checks:observed.checks,delta:observed.delta,unheld_page_refused:true,replacement_authorized:false}));
    }
    await select('planning')
    await until(result+".innerText.includes('Target dan pagu (580)') && "+result+".querySelectorAll('tbody tr').length===50",'PERSISTENT_FIRST_PAGE')
    const first=await evalPage(result+".querySelector('tbody tr').innerText")
    const next="Array.from("+result+".querySelectorAll('button')).find(b=>b.textContent==='Hasil berikutnya')"
    const prev="Array.from("+result+".querySelectorAll('button')).find(b=>b.textContent==='Hasil sebelumnya')"
    await evalPage(next+".click()")
    await until(result+".querySelectorAll('tbody tr').length===50 && "+result+".querySelector('tbody tr').innerText!=="+JSON.stringify(first),'PERSISTENT_NEXT_PAGE')
    await evalPage(prev+".click()")
    await until(result+".querySelector('tbody tr')?.innerText==="+JSON.stringify(first),'PERSISTENT_PREVIOUS_PAGE')
    const filter="document.querySelector('form[aria-label=\"Saring kandidat perencanaan\"]')"
    await until(filter+"?.hidden===false",'PLANNING_FILTER_VISIBLE')
    const focus="Array.from("+result+".querySelectorAll('button')).find(b=>b.textContent==='Lihat kandidat sebaris')"
    await evalPage(focus+".click()")
    await until(result+".innerText.includes('Saringan aktif: pdf#page=') && "+result+".querySelectorAll('tbody tr').length>0 && "+result+".querySelectorAll('tbody tr').length<50",'PLANNING_ROW_FOCUS')
    const candidateTable="Array.from("+result+".querySelectorAll('[role=region]')).find(x=>x.getAttribute('aria-label')==='Target dan pagu')"
    assert.equal(await evalPage("new Set(Array.from("+candidateTable+".querySelectorAll('tbody tr')).map(r=>r.lastElementChild.textContent.split(' ')[0])).size"),1)
    const sourceReview="document.querySelector('section[aria-label=\"Telaah literal baris sumber\"]')"
    await until(sourceReview+"?.innerText.includes('kandidat pada hasil ini cocok dengan sel literal tersimpan')",'PLANNING_ROW_LITERAL_REVIEW')
    assert.ok(await evalPage(sourceReview+".innerText.includes('bukan verifikasi visual PDF')"))
    const headerDetail="Array.from("+sourceReview+".querySelectorAll('details')).find(d=>d.querySelector('summary')?.textContent==='Telusuri sumber tahun dan jenis nilai')"
    assert.ok(await evalPage(headerDetail+"!==undefined"),'HEADER_REVIEW_VISIBLE')
    await evalPage(headerDetail+".open=true")
    assert.ok(await evalPage("/Kandidat cocok dengan header|Header bertentangan|Pasangan header belum ditemukan/.test("+headerDetail+".innerText)"),'HEADER_REVIEW_STATE')
    await evalPage("Array.from("+sourceReview+".querySelectorAll('details')).find(d=>d.querySelector('summary')?.textContent==='Lihat sel baris hasil ekstraksi').open=true")
    assert.ok(await evalPage(sourceReview+".querySelectorAll('tbody tr').length>0"))
    const reset="Array.from("+filter+".querySelectorAll('button')).find(b=>b.textContent==='Hapus saringan')"
    await evalPage(reset+".click()")
    await until(result+".innerText.includes('Target dan pagu (580)')",'PLANNING_RESET')
    await evalPage(filter+".querySelector('[name=planning_indicator]').value='__NO_MATCH_PI_QA__';"+filter+".requestSubmit()")
    await until(result+".innerText.includes('Target dan pagu (0)')",'PLANNING_EMPTY_FILTER')
    await evalPage(reset+".click()")
    await until(result+".innerText.includes('Target dan pagu (580)')",'PLANNING_RESET_AFTER_EMPTY')
    console.log('PI_PLANNING_FOCUS_BROWSER=PASS:retained fixture, exact row focus, no-match and reset')
    await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:true})
    await navigate('/development-case-r85.html?'+(independent?'archive='+p.archive_id:'job='+p.job_id)+'&workspace=planning')
    await until(result+"?.innerText.includes('Target dan pagu (580)')",'PERSISTENT_MOBILE')
    const mobile=await evalPage("({width:innerWidth,doc:document.documentElement.scrollWidth})")
    assert.ok(mobile.doc<=mobile.width+3,'PERSISTENT_MOBILE_OVERFLOW_'+JSON.stringify(mobile))
    console.log((independent?'PI_INDEPENDENT_ARCHIVE_BROWSER=':'PI_PERSISTENT_WORKSPACE_BROWSER=')+JSON.stringify({state:'PASS',views:p.views,job_link:true,next_previous:true,mobile:true,table_hold:112}))
  }else{
  const receipt=JSON.parse(readFileSync(join(process.env.RUNNER_TEMP,'sharded-receipt','summary.json'),'utf8'))
  assert.equal(receipt.state,'PASS_WITH_STRUCTURE_REVIEW_REQUIRED')
  await navigate('/regulatory-sources-r70b.html')
  const selector="document.querySelector('[aria-label=\"Pilih pekerjaan pembacaan PDF tersimpan\"]')"
  await until(selector+"?.options.length===1",'REAL_ARCHIVE_INVENTORY')
  // Search retained candidates through actual browser controls before opening the final archive.
  const panel="Array.from(document.querySelectorAll('details')).find(d=>d.querySelector('summary')?.textContent==='Cari kandidat informasi dari halaman tersimpan')"
  await until(panel+"?.hidden===false",'SEGMENTED_CATALOGUE_PANEL')
  await evalPage(panel+".open=true")
  const query="document.querySelector('[aria-label=\"Cari informasi dari halaman tersimpan\"]')"
  await evalPage(query+".value='lingkungan hidup'")
  await evalPage(panel+".querySelector('button').click()")
  await until(panel+".innerText.includes('432 kandidat cocok · 12 ditampilkan · cakupan 124/124 halaman')",'SEGMENTED_SEARCH_RESULTS')
  assert.match(await evalPage(panel+".innerText"),/pdf#page=\d+\/block=\d+/)
  const catalogueLink=await evalPage(panel+".querySelector('a').href")
  assert.ok(catalogueLink.endsWith('/segmented-catalogue?download=1'))
  const structuralLink=await evalPage("Array.from(document.querySelectorAll('a')).find(a=>a.textContent.startsWith('Unduh observasi struktural tersimpan'))?.href")
  assert.ok(structuralLink?.endsWith('/structural-observations?download=1'))
  console.log('PI_SEGMENTED_CATALOGUE_BROWSER=PASS')
  const button="Array.from(document.querySelectorAll('button')).find(b=>b.textContent==='Buka hasil PDF tersimpan'&&!b.hidden)"
  await until("!!"+button,'REAL_ARCHIVE_OPEN')
  await evalPage(button+".click()")
  await until("document.querySelector('#document-evidence-state').textContent.includes('Dokumen berhasil dibaca dan disimpan')",'REAL_ARCHIVE_RESULT')
  const archive=await evalPage("document.querySelector('#document-evidence-result').innerText")
  assert.match(archive,/halaman 112 perlu ditelaah/)
  assert.match(archive,/tidak digunakan untuk relasi semantik atau perhitungan/)
  if(process.env.PI_NATIVE_GRID_PYTHON){
    const link=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(a=>a.textContent==='Periksa kandidat geometri native halaman 112')?.href")
    assert.ok(link?.endsWith('/'+receipt.bundle_id+'/native-grid?page=112'))
    const supplement=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(link)+");const v=await r.json();return {status:r.status,schema:v.schema,state:v.state,page:v.physical_page,replace:v.replacement_authorized,words:v.observation?.tables[0]?.assigned_words,disposition:r.headers.get('Content-Disposition')}})()")
    assert.equal(supplement.status,200)
    assert.equal(supplement.schema,'PI_NATIVE_GRID_SUPPLEMENT_V1')
    assert.equal(supplement.state,'CANDIDATE_REVIEW_REQUIRED')
    assert.equal(supplement.page,112);assert.equal(supplement.replace,false);assert.equal(supplement.words,2185)
    assert.match(supplement.disposition,/native-grid-page-112\.json/)
    console.log('PI_NATIVE_GRID_SUPPLEMENT_BROWSER=PASS')
  }
  const bar="document.querySelector('progress[aria-label=\"Halaman PDF tersimpan\"]')"
  assert.equal(await evalPage(bar+".value"),100)
  const href=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(a=>a.textContent==='Unduh hasil ekstraksi (JSON)').href")
  assert.ok(href.endsWith('/'+receipt.bundle_id+'/result'))
  const d=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(href)+");return {status:r.status,schema:(await r.json()).schema}})()")
  assert.equal(d.status,200);assert.equal(d.schema,'PI_DOCUMENT_ARCHIVE_V1')
  const ref=await evalPage("Array.from(document.querySelectorAll('#document-evidence-result a')).find(a=>a.textContent==='Periksa referensi tabel dalam PDF').href")
  const refs=await evalPage("(async()=>{const r=await fetch("+JSON.stringify(ref)+");return {status:r.status}})()")
  assert.equal(refs.status,200)
  await navigate('/development-case-r85.html?bundle='+receipt.bundle_id+'&workspace=superior')
  await until("document.querySelector('#pi-unified-workspace-result')?.innerText.includes('halaman 112 perlu ditelaah')",'WORKSPACE_HOLD_WARNING')
  assert.ok(await evalPage("document.querySelector('#pi-unified-workspace-result [role=status]')!==null"))
  await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:true})
  await navigate('/development-case-r85.html?bundle='+receipt.bundle_id+'&workspace=planning')
  await until("document.querySelector('#pi-unified-workspace-result')?.innerText.includes('halaman 112 perlu ditelaah')",'MOBILE_WORKSPACE_HOLD')
  const mobile=await evalPage("({width:innerWidth,doc:document.documentElement.scrollWidth})")
  assert.ok(mobile.doc<=mobile.width+3,'MOBILE_OVERFLOW_'+JSON.stringify(mobile))
  console.log('PI_REAL_HELD_ARCHIVE_BROWSER='+JSON.stringify({state:'PASS',page:112,archive_warning:true,progress_complete:true,export:true,references:true,desktop_workspace_warning:true,mobile_workspace_warning:true}))
  }
} finally {
  try{ws?.close()}catch{}
  try{spawned?.kill('SIGTERM')}catch{}
  try{rmSync(profile,{recursive:true,force:true})}catch{}
}
