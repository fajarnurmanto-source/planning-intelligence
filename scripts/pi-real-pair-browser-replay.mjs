#!/usr/bin/env node
// Isolated browser replay of actual qualified public-document API responses; no owner runtime.
// Only GitHub Actions Linux runner, synthetic R93 user and localhost:19893.
// Real browser desktop 1440px + mobile 390px; clicks R88 crosswalk and
// R89 *preview only*, never provider-run/consent/reviewer POST.
// Requires Chrome preinstalled on hosted runner, zero npm packages.
import assert from 'node:assert/strict'
import {createServer} from 'node:http'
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
const fixture=JSON.parse(readFileSync(join(process.env.RUNNER_TEMP,'pi-real-pair-browser-replay.json'),'utf8'))
assert.equal(fixture.schema,'PI_REAL_PAIR_BROWSER_REPLAY_V1')
assert.equal(fixture.timeline.relationship_review.edges.length,2)
const html='<!doctype html><html lang="id"><meta charset="utf-8"><body><section id="pi-unified-workspace" hidden><p id="pi-unified-workspace-status"></p><select id="pi-unified-workspace-view"><option value="planning">Perencanaan</option></select><div id="pi-unified-workspace-result"></div></section><script src="/unified-workspace-evidence.js"></script></body></html>'
const source=readFileSync('laravel/public/unified-workspace-evidence.js','utf8')
let tamper=false, timelineRequests=0, additionalRequests=0
const server=createServer((req,res)=>{
 const u=new URL(req.url,'http://127.0.0.1:19893'),q=u.searchParams
 const json=(status,value)=>{res.writeHead(status,{'Content-Type':'application/json','Cache-Control':'no-store'});res.end(JSON.stringify(value))}
 if(req.method!=='GET')return json(405,{})
 if(u.pathname==='/workspace'){res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'});return res.end(html)}
 if(u.pathname==='/unified-workspace-evidence.js'){res.writeHead(200,{'Content-Type':'text/javascript; charset=utf-8'});return res.end(source)}
 if(u.pathname==='/api/document-evidence/pdf-jobs')return json(200,{independent_archives:[
  {archive_id:fixture.comparison_archive,document_id:'QA actual Renja',state:'MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'},
  {archive_id:fixture.additional_archive,document_id:'QA same-original cover',state:'MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'},
  ...(fixture.third_archive?[{archive_id:fixture.third_archive,document_id:'QA actual RKPD',state:'MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'}]:[])]})
 if(u.pathname!=='/api/document-evidence/workspace')return json(404,{})
 if(q.get('archive')!==fixture.source_archive||q.get('workspace')!=='planning')return json(422,{})
 if(q.has('compare_archive')){
  if(q.get('compare_archive')!==fixture.comparison_archive||q.get('compare_column')!==String(fixture.column)||q.get('planning_locator')!==fixture.locator||q.get('snapshot_sha256')!==fixture.focused.snapshot_sha256)return json(422,{})
  if(q.has('timeline_years[]')){
   timelineRequests++
   if(q.has('timeline_additional_archives[]')){
    additionalRequests++;
    const selected=q.getAll('timeline_additional_archives[]');
    if(fixture.third_archive&&selected.length===1&&selected[0]===fixture.third_archive&&q.get('timeline_as_of')===fixture.third_timeline.as_of&&JSON.stringify(q.getAll('timeline_years[]').map(Number))===JSON.stringify(fixture.third_timeline.periods.map(p=>p.year)))
     return json(200,{...fixture.focused,planning_timeline:fixture.third_timeline})
    return json(422,{errors:{timeline_additional_archives:['Same original']}})
   }
   const years=q.getAll('timeline_years[]').map(Number),date=q.get('timeline_as_of')
   const t=structuredClone(date==='2026-12-05'?fixture.past:fixture.timeline)
   if(JSON.stringify(years)!==JSON.stringify(t.periods.map(p=>p.year))||date!==t.as_of)return json(422,{})
   if(tamper)t.relationship_review.edges[0].same_target_literal=!t.relationship_review.edges[0].same_target_literal
   return json(200,{...fixture.focused,planning_timeline:t})
  }
  return json(200,fixture.focused)
 }
 if(q.has('planning_locator'))return json(200,fixture.focused)
 return json(200,fixture.initial)
})
await new Promise((resolve,reject)=>{server.once('error',reject);server.listen(19893,'127.0.0.1',resolve)})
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
  await navigate('/workspace?archive='+fixture.source_archive+'&workspace=planning')
  const out="document.querySelector('#pi-unified-workspace-result')"
  await until(out+".dataset.workspace==='planning'",'PAIR_REPLAY_INITIAL')
  const focus="Array.from("+out+".querySelectorAll('button')).find(b=>b.textContent==='Lihat kandidat sebaris'&&b.parentElement.textContent.includes("+JSON.stringify(fixture.locator)+"))"
  await until('!!('+focus+')','PAIR_REPLAY_FOCUS')
  await evalPage(focus+'.click()')
  const objects="Array.from("+out+".querySelectorAll('details')).find(d=>d.querySelector('summary')?.textContent==='Telaah komponen objek perencanaan')"
  await until('!!('+objects+')','PAIR_REPLAY_OBJECTS')
  await evalPage(objects+'.open=true')
  const compare="Array.from("+objects+".querySelectorAll('button')).find(b=>b.textContent==='Bandingkan dengan arsip lain'&&b.parentElement.textContent.startsWith("+JSON.stringify('Kolom '+fixture.column+' · ')+"))"
  await until('!!('+compare+')','PAIR_REPLAY_COMPARE')
  await evalPage(compare+'.click()')
  const picker="Array.from("+objects+".querySelectorAll('select')).find(s=>Array.from(s.options).some(o=>o.value==="+JSON.stringify(fixture.comparison_archive)+"))"
  await until('!!('+picker+')','PAIR_REPLAY_PICKER')
  await evalPage(picker+'.value='+JSON.stringify(fixture.comparison_archive))
  await evalPage("Array.from("+objects+".querySelectorAll('button')).find(b=>b.textContent==='Telaah target').click()")
  const detail=label=>"Array.from("+out+".querySelectorAll('details')).find(d=>d.querySelector('summary')?.textContent==="+JSON.stringify(label)+")"
  const timeline=detail('Telaah lintas periode perencanaan')
  await until('!!('+timeline+')','PAIR_REPLAY_TIMELINE')
  assert.match(await evalPage(out+'.textContent'),/Literal target berbeda/)
  for(const label of ['Telaah hierarki dan versi nomenklatur bersama','Riwayat instrumen dan perubahan nomenklatur','Konteks resmi penerapan nomenklatur','Klausul transisi menurut jenis dokumen (belum terautentikasi)','Baris lampiran 861/2026 — 9/9 sel cocok','Sumber Kemendagri 861/2026 — byte identik']){
   const d=detail(label)
   assert.ok(await evalPage('!!('+d+')'),'MISSING_'+label)
   await evalPage(d+'.open=true')
  }
  assert.match(await evalPage(out+'.textContent'),/PDF domain SIPD Kemendagri/)
  assert.match(await evalPage(out+'.textContent'),/bukan sumber dokumen independen tambahan/)
  assert.ok(await evalPage("Array.from("+out+".querySelectorAll('a')).some(a=>a.href.startsWith('https://sipd-ri.kemendagri.go.id/assets/media/manual/'))"))
  assert.match(await evalPage(out+'.textContent'),/Halaman fisik 1675/)
  assert.match(await evalPage(out+'.textContent'),/Paritas literal dua parser pada baris terpilih/)
  assert.match(await evalPage(out+'.textContent'),/Perencanaan: mulai 2026/)
  assert.match(await evalPage(out+'.textContent'),/Penganggaran: 2026 dan 2027/)
  assert.match(await evalPage(out+'.textContent'),/Pelaporan: 2027 dan 2028/)
  await evalPage(timeline+'.open=true')
  const form=timeline+".querySelector('form')"
  await evalPage(form+".querySelectorAll('input')[0].value='2025';"+form+".querySelectorAll('input')[1].value='2028';"+form+".querySelectorAll('input')[2].value='2026-12-15';"+form+".requestSubmit()")
  const relation=detail('Relasi kandidat antardokumen dan periode (2)')
  await until('!!('+relation+')','PAIR_REPLAY_RELATIONSHIP')
  await evalPage(relation+'.open=true')
  const text=await evalPage(relation+'.innerText')
  assert.match(text,/Renstra 2026|RENSTRA 2026/)
  assert.match(text,/Renja 2026|RENJA 2026/)
  assert.match(text,/45 Kelompok/)
  assert.match(text,/27 Kelompok/)
  assert.match(text,/Literal berbeda/)
  assert.match(text,/Literal sama/)
  tamper=true
  await evalPage(form+'.requestSubmit()')
  await until(timeline+".innerText.includes('validasi bukti gagal')",'PAIR_REPLAY_TAMPER_REJECTED')
  assert.equal(await evalPage('!!('+relation+')'),false)
  tamper=false
  await evalPage(form+".querySelector('select').value="+JSON.stringify(fixture.additional_archive)+";"+form+".requestSubmit()")
  await until(timeline+".innerText.includes('validasi bukti gagal')",'PAIR_REPLAY_EXTRA_REJECTED')
  assert.equal(additionalRequests,1)
  await evalPage(form+".querySelector('select').selectedIndex=-1;"+form+".requestSubmit()")
  await until('!!('+relation+')','PAIR_REPLAY_RECOVERED')
  assert.equal(timelineRequests,4)
  let positiveThreeSourceReplay=false
  if(fixture.third_archive){
   assert.equal(fixture.third_timeline.relationship_sources.length,3)
   await evalPage(form+".querySelector('select').value="+JSON.stringify(fixture.third_archive)+";"+form+".requestSubmit()")
   await until(timeline+".innerText.includes('3 arsip berbeda sumber lolos telaah komponen literal')",'POSITIVE_THREE_SOURCE_REPLAY')
   const thirdText=await evalPage(timeline+'.innerText')
   assert.match(thirdText,/QA-REAL-RKPD-2026-SELECTED/)
   assert.match(thirdText,/45 Kelompok/)
   assert.match(thirdText,/Kandidat literal arsip yang sedang ditelaah/)
   assert.ok(await evalPage("Array.from("+timeline+".querySelectorAll('a')).some(a=>a.href.endsWith("+JSON.stringify('/'+fixture.third_archive+'/original#page=572')+"))"))
   assert.equal(additionalRequests,2)
   assert.equal(timelineRequests,5)
   positiveThreeSourceReplay=true
  }
  assert.equal(externalRequests,0)
  console.log('PI_REAL_PAIR_BROWSER_REPLAY='+JSON.stringify({state:'PASS',basis:'actual authenticated API responses replayed in isolated browser, not live backend browser login',hierarchy:true,lineage:true,regulatory_transition:true,timeline:true,edges:2,tamper_rejected:true,additional_rejection_replayed:true,recovery:true,positive_three_source_replay:positiveThreeSourceReplay}))
} finally {
  try{ws?.close()}catch{}
  try{spawned?.kill('SIGTERM')}catch{}
  try{rmSync(profile,{recursive:true,force:true})}catch{}
  await new Promise(resolve=>server.close(resolve))
}
