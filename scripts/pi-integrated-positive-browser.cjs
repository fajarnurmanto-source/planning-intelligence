// Real Laravel + existing pinned PDF qualification. No owner DB/session/account access.
const fs=require('fs'),path=require('path'),crypto=require('crypto'),net=require('net');
const {spawn,spawnSync}=require('child_process');
const {chromium}=require(process.env.PI_PLAYWRIGHT_MODULE||'../qualification/benchmark-kit/node_modules/playwright-core');
const repo=path.resolve(__dirname,'..'),root=path.join(repo,'qualification/integrated-20261128');
const run=path.join(root,'positive-'+new Date().toISOString().replace(/[:.]/g,'-'));
const runtime=path.join(run,'runtime');fs.mkdirSync(run,{recursive:true});
if(fs.existsSync(path.join(runtime,'qualification.sqlite')))throw Error('PI_INTEGRATED_TEST_DB_EXISTS_HOLD');
for(const p of ['cache','storage/framework/cache/data','storage/framework/sessions','storage/framework/views','storage/logs'])fs.mkdirSync(path.join(runtime,p),{recursive:true});
fs.writeFileSync(path.join(runtime,'qualification.sqlite'),'');
const dataPaths=JSON.parse(fs.readFileSync(path.join(root,'source-paths.json'),'utf8'));
const env={...process.env,...dataPaths,APP_ENV:'testing',APP_DEBUG:'false',APP_KEY:'base64:'+crypto.randomBytes(32).toString('base64'),
 DB_CONNECTION:'sqlite',DB_DATABASE:path.join(runtime,'qualification.sqlite'),DB_URL:'',SESSION_DRIVER:'file',SESSION_COOKIE:'pi_integrated_disposable',
 CACHE_STORE:'file',QUEUE_CONNECTION:'sync',LOG_CHANNEL:'single',LARAVEL_STORAGE_PATH:path.join(runtime,'storage'),
 PI_INTEGRATED_QUALIFICATION_ROOT:root,PI_REGULATORY_AUTO_ANCESTRY_ENABLED:'false',PI_JDIH_BPK_SEARCH_ENABLED:'false',PI_R89_CLOUD_ENABLED:'false'};
for(const n of ['CONFIG','ROUTES','EVENTS','SERVICES','PACKAGES'])env['APP_'+n+'_CACHE']=path.relative(path.join(repo,'laravel'),path.join(runtime,'cache',n.toLowerCase()+'.php')).replace(/\\/g,'/');
const php=process.env.PI_PHP||'php';
function command(args,input){const r=spawnSync(php,args,{cwd:path.join(repo,'laravel'),env,encoding:'utf8',input,windowsHide:true});if(r.status!==0){fs.writeFileSync(path.join(run,'setup-failure.txt'),String(r.stdout||'')+String(r.stderr||''));throw Error('PI_INTEGRATED_SETUP_HOLD_'+(r.status??'SPAWN'));}return r.stdout;}
function checkpoint(name){fs.appendFileSync(path.join(run,'progress.txt'),new Date().toISOString()+' '+name+'\n');}
const password=crypto.randomBytes(32).toString('hex');
command(['artisan','migrate','--force','--no-interaction']);command([path.join(__dirname,'pi-integrated-local-seed.php')],password);
const result={source_tree:spawnSync('git',['rev-parse','HEAD:laravel'],{cwd:repo,encoding:'utf8'}).stdout.trim(),source_hashes:{},schema:'PI_INTEGRATED_ACTUAL_LARAVEL_BROWSER_V1',classification:'ACTUAL_ISOLATED_LARAVEL_WITH_REAL_PINNED_PDFS_DISPOSABLE_AUTH',started_at:new Date().toISOString(),original_8820:'NOT_ACCESSED',provider_requests:0,external_requests:[],api:[],viewports:[],source_paths:dataPaths};
const sha=b=>crypto.createHash('sha256').update(b).digest('hex').toUpperCase();
let server,browser,activePage;
(async()=>{const port=await new Promise(resolve=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});
 const origin='http://127.0.0.1:'+port;env.APP_URL=origin;result.origin=origin;
 const log=fs.openSync(path.join(run,'server.log'),'a');server=spawn(php,['-S','127.0.0.1:'+port,path.join(repo,'laravel/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],{cwd:path.join(repo,'laravel/public'),env,windowsHide:true,stdio:['ignore',log,log]});result.server_pid=server.pid;
 for(let i=0;i<100;i++){if(server.exitCode!==null)throw Error('PI_INTEGRATED_SERVER_EXIT');try{const r=await fetch(origin+'/api/auth/setup-status');if(r.ok)break;}catch{}await new Promise(r=>setTimeout(r,100));if(i===99)throw Error('PI_INTEGRATED_SERVER_NOT_READY');}
 browser=await chromium.launch({channel:'msedge',headless:true,chromiumSandbox:true,args:[]});
 const context=await browser.newContext({viewport:{width:1440,height:1000},acceptDownloads:true});
 await context.route('**/*',route=>{const u=new URL(route.request().url());if(u.origin!==origin){result.external_requests.push(u.origin+u.pathname);return route.abort();}return route.continue();});
 checkpoint('browser-ready');const page=await context.newPage();activePage=page;const errors=[];page.on('pageerror',e=>errors.push(e.message));page.on('response',r=>{const u=new URL(r.url());if(u.pathname.startsWith('/api/'))result.api.push({path:u.pathname,status:r.status(),classification:'BROWSER_HTTP'});else{const f=path.join(repo,'laravel/public',u.pathname);if(fs.existsSync(f)&&fs.statSync(f).isFile())result.source_hashes[u.pathname]=sha(fs.readFileSync(f));}});
 await page.goto(origin+'/login.html');await page.locator('#submit:not([disabled])').waitFor();await page.locator('#username').fill('pi_integrated_fixture');await page.locator('#password').fill(password);await page.locator('#submit').click();await page.waitForURL('**/index.html');result.authentication='PASS_DISPOSABLE_ACCOUNT';checkpoint('authenticated');
 for(const endpoint of ['/api/qa-regulatory-r70b/sources','/api/qa-superior-r106/annex-fiscal-review']){
  const r=await context.request.get(origin+endpoint,{timeout:120000});const body=await r.json();result.api.push({path:endpoint,status:r.status()});checkpoint('api '+endpoint+' '+r.status());fs.writeFileSync(path.join(run,endpoint.includes('r70b')?'evidence-model.json':'fiscal-model.json'),JSON.stringify(body,null,2));
 }
 for(const width of [1440,390]){await page.setViewportSize({width,height:1000});const v={width};
  await page.goto(origin+'/regulatory-sources-r70b.html');await page.waitForFunction(()=>document.querySelector('#r70b-state')?.textContent.match(/hash arsip|belum dapat diperiksa/));
  v.evidence_cards=await page.locator('#r70b-sources article').count();v.evidence_state=await page.locator('#r70b-state').innerText();v.verified=await page.locator('#r70b-verified').innerText();v.evidence_width=await page.evaluate(()=>document.documentElement.scrollWidth);await page.screenshot({path:path.join(run,'evidence-'+width+'.png'),fullPage:true});
  const pdfs=await page.locator('#r70b-sources a[href^="/api/"]').evaluateAll(es=>es.map(a=>a.getAttribute('href')));v.evidence_pdf_links=pdfs.length;checkpoint('evidence '+width+' '+v.evidence_cards);
  if(width===1440){result.evidence_pdf_access=[];for(const href of pdfs){const r=await context.request.get(origin+href);const b=await r.body();result.evidence_pdf_access.push({path:href,status:r.status(),sha256:sha(b),bytes:b.length});}}
  checkpoint('fiscal navigate '+width);await page.goto(origin+'/development-case-r85.html#pi-view=anggaran');await page.locator('#r106-run').click();checkpoint('fiscal clicked '+width);await page.waitForFunction(()=>document.querySelector('#r106-run')?.disabled===false&&!document.querySelector('#r106-status')?.textContent.startsWith('Memeriksa'),null,{timeout:120000});
  v.fiscal_rows=await page.locator('#r106-rows tr').count();v.fiscal_status=await page.locator('#r106-status').innerText();v.fiscal_summary=await page.locator('#r106-summary').innerText();v.fiscal_links=await page.locator('#r106-rows a').evaluateAll(es=>es.map(a=>a.getAttribute('href')));v.fiscal_width=await page.evaluate(()=>document.documentElement.scrollWidth);await page.screenshot({path:path.join(run,'fiscal-'+width+'.png'),fullPage:true});
  checkpoint('fiscal finished '+width+' '+v.fiscal_rows);result.viewports.push(v);
  if(width===1440){
   result.fiscal_pdf_access=[];result.pdf_page_navigation=[];
   for(const href of [...new Set(v.fiscal_links)]){
    const popupPromise=page.waitForEvent('popup',{timeout:15000});
    await page.locator('#r106-rows a').filter({hasText:href.includes('base')?'Naskah awal':'Perubahan III'}).evaluateAll((es,target)=>{const a=es.find(e=>e.getAttribute('href')===target);if(!a)throw Error('PDF_LINK_MISSING');return a.getAttribute('href');},href);
    const index=v.fiscal_links.indexOf(href);await page.locator('#r106-rows a').nth(index).click();
    const popup=await popupPromise;await popup.waitForLoadState('domcontentloaded',{timeout:15000}).catch(()=>{});
    await popup.waitForTimeout(3000);result.pdf_page_navigation.push({expected:href,observed_url:popup.url(),pass:popup.url()===origin+href,viewer:await popup.evaluate(()=>({title:document.title,embeds:Array.from(document.querySelectorAll('embed')).map(e=>({type:e.type,src:e.src})),frames:window.frames.length})).catch(()=>({state:'INTERNAL_VIEWER_NOT_INSPECTABLE'}))});
    await popup.screenshot({path:path.join(run,'pdf-page-'+new URL(origin+href).searchParams.get('source')+'-'+href.split('#page=')[1]+'.png'),timeout:15000}).catch(()=>{});await popup.close();
   }
   for(const source of ['base','change3']){const r=await context.request.get(origin+'/api/qa-superior-r106/annex-pdf?source='+source);const b=await r.body();result.fiscal_pdf_access.push({source,status:r.status(),sha256:sha(b),bytes:b.length});}
   // Deliberate HTTP failure after actual positive path: stale rows must disappear.
   await page.route('**/api/qa-superior-r106/annex-fiscal-review',r=>r.fulfill({status:503,contentType:'application/json',body:'{"status":"ABSTAIN"}'}));
   await page.locator('#r106-run').click();await page.waitForFunction(()=>!document.querySelector('#r106-run').disabled);
   result.fiscal_reload_failure={classification:'SIMULATED_HTTP_AFTER_REAL_SUCCESS',rows:await page.locator('#r106-rows tr').count(),links:await page.locator('#r106-source-links a').count(),status:await page.locator('#r106-status').innerText()};
   await page.unroute('**/api/qa-superior-r106/annex-fiscal-review');
   result.journey=[];
   for(const section of ['dokumen','kewenangan','rencana']){await page.locator('.pi-r108-tabs a[data-view="'+section+'"]').click();result.journey.push({section,hash:new URL(page.url()).hash,case:await page.locator('#r85-case-label').innerText(),guards:await page.locator('#r85-guards').innerText()});}
   await page.locator('#r88-run').click();await page.waitForFunction(()=>document.querySelector('#r88-results')?.children.length>0);await page.locator('#r89-preview').click();await page.waitForFunction(()=>document.querySelector('#r89-status')?.textContent.includes('Pratinjau siap'));
   result.ai_preview={visible:await page.locator('#r89-data').isVisible(),consent:await page.locator('#r89-consent').isChecked(),run_disabled:await page.locator('#r89-run').isDisabled()};
   await page.locator('.pi-r108-tabs a[data-view="rinci"]').click();await page.locator('#r85-graphs details summary').first().click();result.evaluation_boundary={provenance_open:await page.locator('#r85-graphs details[open]').count(),guards:await page.locator('#r85-guards').innerText(),findings:await page.locator('#r85-questions').innerText()};
  }

 }
 await page.getByRole('button',{name:'Keluar',exact:true}).click();await page.waitForURL('**/login.html');result.logout={redirect:'login.html',protected_status:(await context.request.get(origin+'/api/qa-superior-r85/development-case')).status()};result.page_errors=errors;result.success=result.viewports.every(v=>v.evidence_cards===7&&v.fiscal_rows===6&&v.fiscal_links.length===12&&v.evidence_width<=v.width&&v.fiscal_width<=v.width)&&errors.length===0&&result.external_requests.length===0&&result.pdf_page_navigation.every(p=>p.pass)&&result.fiscal_reload_failure.rows===0&&result.fiscal_reload_failure.links===0&&result.ai_preview.consent===false&&result.ai_preview.run_disabled&&result.logout.protected_status===401;
 if(!result.success)process.exitCode=1;
 await context.close();
})().catch(async e=>{result.failure=e.message;if(activePage){result.last_status=await activePage.locator('#r106-status').innerText().catch(()=>null);result.last_rows=await activePage.locator('#r106-rows tr').count().catch(()=>null);await activePage.screenshot({path:path.join(run,'failure.png'),timeout:10000}).catch(()=>{});}process.exitCode=1;}).finally(async()=>{if(browser)await browser.close();if(server)server.kill();result.ended_at=new Date().toISOString();fs.writeFileSync(path.join(run,'receipt.json'),JSON.stringify(result,null,2));console.log(JSON.stringify({directory:run,success:result.success,failure:result.failure,api:result.api,viewports:result.viewports},null,2));});
