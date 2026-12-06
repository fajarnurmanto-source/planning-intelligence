'use strict'
const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path')
const read=n=>fs.readFileSync(path.join(__dirname,'../../public',n),'utf8')
// Keep the historical real receipt immutable. Extend only the in-memory
// fixture with synthetic, non-admitted fields for the current UI contract.
const fixture=()=>{
 const d=JSON.parse(fs.readFileSync(path.join(__dirname,'../../../docs/evidence/r88-20261121/crosswalk-real-engine-output.json'),'utf8'))
 Object.assign(d.filters,{target_year:2027,target_code:d.filters.code,draft_action:'CONTINUE'})
 Object.assign(d.continuity,{comparison_code:d.filters.code,continuity_asserted:false,planning_document_evidence:{status:'ABSTAIN_NO_SCOPED_PLANNING_OBSERVATION',numeric_comparison:'BLOCKED',actual_results_asserted:false,annual_plan_adoption_asserted:false,observations:[]}})
 d.annual_guidance={target_year:2027,as_of:d.filters.as_of,production_admission:'DENIED',numeric_comparison:'BLOCKED',revalidation_token:'A'.repeat(64),groups:[{artifact:'RKPD',status:'PENDING_TARGET_YEAR_GUIDANCE',requirements:[]},{artifact:'APBD',status:'PENDING_TARGET_YEAR_GUIDANCE',requirements:[]}]}
 d.draft_review={schema:'PI_R88_DRAFT_CHANGE_PREFLIGHT_V1',action:'CONTINUE',status:'PRELIMINARY_REVIEW_ONLY',context:{...d.filters},checks:[{id:'MANDATORY',status:'HOLD_MANDATORY_ASSESSMENT',detail:'Synthetic UI control; no legal verdict.'}],warnings:[],guidance_revalidation_token:d.annual_guidance.revalidation_token,ready_for_adoption:false,persisted:false,official_adoption:false,numeric_comparison:'BLOCKED',production_admission:'DENIED',legal_harmonization:'NOT_ASSESSED'}
 return d
}
function setup(fetch){
 const ids={},exports=[]
 const TestURL=class extends URL{static createObjectURL(blob){exports.push(blob);return 'blob:fixture'}static revokeObjectURL(){}}
 function el(tag){return {tag,textContent:'',children:[],disabled:false,hidden:false,checked:false,value:'',events:{},dataset:{},appendChild(n){this.children.push(n)},replaceChildren(){this.children=[]},setAttribute(k,v){this[k]=v},addEventListener(k,fn){this.events[k]=fn},click(){}}}
 for(const id of ['r88-controls','r88-run','r88-results','r88-context','r88-status','r88-export','r89-preview','r89-run','r89-consent','r89-data','r89-results','r89-status','r89-provider','r88-draft-title','r88-draft-indicator','r88-draft-target','r88-draft-unit','r88-draft-location','r88-draft-reason','r88-draft-save','r88-draft-open','r88-draft-status','r88-draft-artifact','r88-draft-rpjmd_period','r88-draft-evaluation_year','r88-draft-rkpd_year','r88-draft-screen','r88-draft-screen-results','r88-collection-add','r88-collection-check','r88-collection-save','r88-collection-open','r88-collection-status','r88-collection-results'])ids[id]=el(id)
 const filters={year:'2026',as_of:'2026-11-21',code:'2.11.11.2.01.0004',target_year:'',target_code:'',draft_action:'CONTINUE'}
 ids['r89-provider'].value='gemini'
 const fields=Object.fromEntries(Object.keys(filters).map(name=>[name,{get value(){return filters[name]},set value(v){filters[name]=v},disabled:false}]))
 ids['r88-controls'].elements=[...Object.values(fields),ids['r88-run'],ids['r88-export']]
 ids['r88-controls'].elements.namedItem=name=>fields[name]
 vm.runInNewContext(read('regulatory-planning-r88.js'),{window:{},document:{getElementById:id=>ids[id],createElement:el},URL:TestURL,Blob,AbortSignal,setTimeout:()=>0,URLSearchParams,FormData:class{constructor(){return Object.entries(filters)}},fetch,location:{href:'http://127.0.0.1:8820/'}})
 return {ids,filters,fields,saveCollection:async()=>{ids['r88-collection-save'].events.click();return JSON.parse(await exports.at(-1).text())},openCollection:async raw=>{ids['r88-collection-open'].files=[new Blob([raw])];await ids['r88-collection-open'].events.change()},saveDraft:async()=>{ids['r88-draft-save'].events.click();return JSON.parse(await exports.at(-1).text())},openDraft:async raw=>{ids['r88-draft-open'].files=[new Blob([raw])];await ids['r88-draft-open'].events.change()},exportData:async()=>{ids['r88-export'].events.click();return JSON.parse(await exports.at(-1).text())},run:()=>ids['r89-run'].events.click(),submit:()=>ids['r88-controls'].events.submit({preventDefault(){},currentTarget:ids['r88-controls']}),change:()=>ids['r88-controls'].events.change(),preview:()=>ids['r89-preview'].events.click(),providerChange:()=>ids['r89-provider'].events.change()}
}
const response=data=>({ok:true,json:async()=>data})
test('F3 historical receipt with current synthetic contract renders context and gaps; input invalidates all results',async()=>{
 const u=setup(async()=>response(fixture()))
 await u.submit()
 assert.match(u.ids['r88-status'].textContent,/Jejak tersedia/)
 assert.match(u.ids['r88-context'].textContent,/2026/)
 assert.equal(u.ids['r88-export'].disabled,false)
 assert.equal(u.ids['r89-preview'].disabled,false)
 assert.ok(u.ids['r88-results'].children.some(n=>n.className==='pi-crosswalk-gaps'))
 u.filters.year='2027';u.change()
 assert.equal(u.ids['r88-results'].children.length,0)
 for(const id of ['r88-export','r89-preview','r89-consent','r89-run'])assert.equal(u.ids[id].disabled,true,id)
 assert.equal(u.ids['r89-data'].hidden,true)
})
test('F3 late crosswalk response cannot overwrite changed filters',async()=>{
 let complete
 const u=setup(()=>new Promise(r=>complete=r))
 const pending=u.submit();u.filters.year='2027';u.change();complete(response(fixture()));await pending
 assert.equal(u.ids['r88-results'].children.length,0);assert.equal(u.ids['r88-export'].disabled,true)
 assert.match(u.ids['r88-status'].textContent,/Pilihan berubah/)
})
test('F3 rejects wrong context, equivalent definitions, duplicate relation and premature admission',async()=>{
 for(const mutate of [d=>d.filters.year=2027,d=>d.filters.code='2.11.11.2.01.9999',d=>d.filters.as_of='2026-11-22',d=>d.continuity.equivalence_asserted=true,d=>d.relations.push(d.relations[0]),d=>d.interpretation.substantive_alignment='PASS',d=>d.hierarchy[0].national_master_verified=true,d=>d.operational_definitions[0].relation='EQUIVALENT',d=>d.draft_review.ready_for_adoption=true,d=>d.draft_review.guidance_revalidation_token='B'.repeat(64),d=>d.annual_guidance.target_year=2028,d=>d.continuity.continuity_asserted=true]){
  const d=fixture();mutate(d);const u=setup(async()=>response(d));await u.submit()
  assert.equal(u.ids['r88-results'].children.length,0);assert.equal(u.ids['r88-export'].disabled,true);assert.equal(u.ids['r89-preview'].disabled,true)
 }
})
test('F3 provider change while preview is pending cannot enable obsolete consent',async()=>{
 let complete
 const u=setup(async url=>url.includes('planning-crosswalk')?response(fixture()):new Promise(r=>complete=r))
 await u.submit()
 const pending=u.preview()
 u.ids['r89-provider'].value='groq';u.providerChange()
 complete(response({}));await pending
 assert.equal(u.ids['r89-consent'].disabled,true);assert.equal(u.ids['r89-run'].disabled,true);assert.equal(u.ids['r89-data'].hidden,true)
})

function previewPayload(){
 const d=fixture()
 return {schema:'PI_R89_EVIDENCE_BOUND_SEMANTIC_ANALYSIS_V1',tenant_id:d.tenant_id,source_registry_sha256:d.source_registry_sha256,definitions_registry_sha256:d.definitions_registry_sha256,semantic_reasoning:{gates:{production_admission:'DENIED'}},preview:{status:'READY_FOR_EXPLICIT_CLOUD_APPROVAL',sha256:'A'.repeat(64),context:{fixture:true}}}
}
test('F3 explicit approval survives locked form fields, single simulated POST only',async()=>{
 let posts=0
 const p=previewPayload(),u=setup(async(url,options)=>{
  if(url.includes('planning-crosswalk'))return response(fixture())
  if(url.includes('semantic-preview'))return response(p)
  if(url.includes('/api/auth/session'))return response({csrf:'fixture-csrf'})
  posts++;assert.ok(Object.values(u.fields).every(f=>f.disabled))
  assert.equal(options.method,'POST');assert.equal(options.headers['X-CSRF-TOKEN'],'fixture-csrf')
  const body=JSON.parse(options.body);assert.equal(body.approved_context_sha256,p.preview.sha256);assert.equal(body.year,2026);assert.equal(body.provider,'gemini');assert.equal(body.consent,true)
  return response({...p,context_sha256:p.preview.sha256,semantic_reasoning:{status:'ABSTAIN',provider_execution:'SIMULATED',legal_validation_status:'NOT_ASSESSED',gates:{equivalence_asserted:false,relation_promotion:'NOT_PERFORMED',numeric_comparison:'BLOCKED',production_admission:'DENIED'},candidates:[]}})
 })
 await u.submit();await u.preview()
 assert.equal(u.ids['r89-consent'].disabled,false)
 await u.run();assert.equal(posts,0)
 u.ids['r89-consent'].checked=true;u.ids['r89-consent'].events.change()
 await u.run();assert.equal(posts,1)
 assert.ok(Object.values(u.fields).every(f=>!f.disabled))
 assert.equal(u.ids['r89-consent'].checked,false);assert.equal(u.ids['r89-run'].disabled,true)
 await u.run();assert.equal(posts,1)
})
test('F3 context mutation during session check prevents simulated POST',async()=>{
 let complete,posts=0
 const u=setup(async url=>{
  if(url.includes('planning-crosswalk'))return response(fixture())
  if(url.includes('semantic-preview'))return response(previewPayload())
  if(url.includes('/api/auth/session'))return new Promise(r=>complete=r)
  posts++;throw Error('Unexpected POST')
 })
 await u.submit();await u.preview()
 u.ids['r89-consent'].checked=true;u.ids['r89-consent'].events.change()
 const pending=u.run()
 await new Promise(r=>setImmediate(r))
 u.filters.year='2027';u.change();complete(response({csrf:'fixture-csrf'}));await pending
 assert.equal(posts,0);assert.equal(u.ids['r89-consent'].checked,false);assert.equal(u.ids['r88-export'].disabled,true)
})

function semanticPayload(p,extra={}){
 return {...p,provider:'gemini',model:'fake-model',context_sha256:p.preview.sha256,semantic_reasoning:{status:'ABSTAIN',provider_execution:'SIMULATED',legal_validation_status:'NOT_ASSESSED',gates:{equivalence_asserted:false,relation_promotion:'NOT_PERFORMED',numeric_comparison:'BLOCKED',production_admission:'DENIED'},candidates:[]},...extra}
}
function approve(u){u.ids['r89-consent'].checked=true;u.ids['r89-consent'].events.change()}

test('R89 provider invalidation clears prior semantic supplement from export as well as visible result',async()=>{
 const p=previewPayload(),u=setup(async url=>{
  if(url.includes('planning-crosswalk'))return response(fixture())
  if(url.includes('semantic-preview'))return response(p)
  if(url.includes('/api/auth/session'))return response({csrf:'fixture-csrf'})
  return response(semanticPayload(p))
 })
 await u.submit();await u.preview();approve(u);await u.run()
 assert.ok((await u.exportData()).semantic_reasoning)
 u.ids['r89-provider'].value='groq';u.providerChange()
 const exported=await u.exportData()
 assert.equal(Object.hasOwn(exported,'semantic_reasoning'),false)
 assert.equal(Object.hasOwn(exported,'semantic_analysis'),false)
 assert.equal(u.ids['r89-consent'].checked,false)
})

test('R89 concurrent duplicate and changed context after POST do not reuse approval or publish stale result',async()=>{
 let complete,posts=0
 const p=previewPayload(),u=setup(async url=>{
  if(url.includes('planning-crosswalk'))return response(fixture())
  if(url.includes('semantic-preview'))return response(p)
  if(url.includes('/api/auth/session'))return response({csrf:'fixture-csrf'})
  posts++;return new Promise(r=>complete=r)
 })
 await u.submit();await u.preview();approve(u)
 const first=u.run();await new Promise(r=>setImmediate(r));await u.run()
 assert.equal(posts,1)
 u.filters.as_of='2026-11-22';u.change();complete(response(semanticPayload(p)));await first
 assert.equal(u.ids['r89-results'].children.length,0)
 assert.equal(u.ids['r89-consent'].checked,false)
 assert.equal(u.ids['r89-run'].disabled,true)
 assert.equal(u.ids['r88-export'].disabled,true)
 assert.match(u.ids['r89-status'].textContent,/Konteks berubah setelah/)
})

test('R89 malformed preview hash never enables consent or sends semantic POST',async()=>{
 let posts=0;const p=previewPayload();p.preview.sha256='NOT-A-HASH'
 const u=setup(async url=>{
  if(url.includes('planning-crosswalk'))return response(fixture())
  if(url.includes('semantic-preview'))return response(p)
  posts++;throw Error('Unexpected request')
 })
 await u.submit();await u.preview();approve(u);await u.run()
 assert.equal(posts,0);assert.equal(u.ids['r89-data'].hidden,true);assert.equal(u.ids['r89-run'].disabled,true)
})

test('R89 oversized context recovery is explicit and no second request follows a consumed approval',async()=>{
 let posts=0;const p=previewPayload(),u=setup(async url=>{
  if(url.includes('planning-crosswalk'))return response(fixture())
  if(url.includes('semantic-preview'))return response(p)
  if(url.includes('/api/auth/session'))return response({csrf:'fixture-csrf'})
  posts++;return response(semanticPayload(p,{provider_recovery:{failure_class:'LOCAL_AI_CONTEXT_TOO_LARGE'}}))
 })
 await u.submit();await u.preview();approve(u);await u.run();await u.run()
 assert.equal(posts,1)
 const text=JSON.stringify(u.ids['r89-results'].children)
 assert.match(text,/Konteks bukti melebihi batas/)
 assert.match(text,/Tidak ada pemanggilan ulang otomatis/)
 assert.equal(u.ids['r89-consent'].checked,false)
})

test('R89 changed response context hash cannot publish or export a semantic supplement',async()=>{
 const p=previewPayload(),u=setup(async url=>{
  if(url.includes('planning-crosswalk'))return response(fixture())
  if(url.includes('semantic-preview'))return response(p)
  if(url.includes('/api/auth/session'))return response({csrf:'fixture-csrf'})
  return response(semanticPayload(p,{context_sha256:'B'.repeat(64)}))
 })
 await u.submit();await u.preview();approve(u);await u.run()
 assert.equal(u.ids['r89-results'].children.length,0)
 assert.match(u.ids['r89-status'].textContent,/ABSTAIN/)
 assert.equal(Object.hasOwn(await u.exportData(),'semantic_analysis'),false)
 assert.equal(u.ids['r89-consent'].checked,false)
})

test('R88 proposed STOP context is exported but never enables reference-only cloud preview',async()=>{
 const d=fixture()
 d.filters.draft_action='STOP';d.draft_review.action='STOP';d.draft_review.context={...d.filters}
 d.draft_review.warnings=[{id:'STOP_EXISTING_PLANNED_CONTINUATION',detail:'Synthetic negative/positive UI control only.'}]
 let requests=0
 const u=setup(async url=>{
  requests++;assert.equal(new URL(url,'https://example.invalid').searchParams.get('draft_action'),'STOP')
  return response(d)
 })
 u.filters.draft_action='STOP';await u.submit()
 assert.equal(u.ids['r88-export'].disabled,false);assert.equal(u.ids['r89-preview'].disabled,true)
 assert.ok(u.ids['r88-results'].children.some(n=>n.id==='r88-draft-preflight'))
 assert.equal((await u.exportData()).draft_review.ready_for_adoption,false)
 await u.preview();assert.equal(requests,1)
 u.filters.target_year='2028';u.change()
 assert.equal(u.ids['r88-export'].disabled,true);assert.equal(u.ids['r88-results'].children.length,0)
})


test('portable proposal save/reopen revalidates server evidence and never imports approval',async()=>{
 let requests=0
 const u=setup(async()=>{requests++;return response(fixture())})
 u.ids['r88-draft-title'].value='Usulan QA';u.ids['r88-draft-reason'].value='Alasan pengujian'
 const draft=await u.saveDraft()
 assert.equal(draft.evidence,null);assert.equal(draft.ready_for_adoption,false)
 await u.submit()
 const reviewed=await u.saveDraft()
 assert.equal(reviewed.evidence_state,'PRELIMINARY_CONTEXT_REVIEW_SNAPSHOT')
 assert.equal(reviewed.proposal_substance_assessed,false)
 assert.equal(requests,1)
 u.ids['r88-draft-title'].value='Ubah sementara'
 await u.openDraft(JSON.stringify(reviewed))
 assert.equal(requests,2);assert.equal(u.ids['r88-draft-title'].value,'Usulan QA')
 assert.match(u.ids['r88-draft-status'].textContent,/snapshot cocok/)
 reviewed.evidence.review.ready_for_adoption=true
 await u.openDraft(JSON.stringify(reviewed))
 assert.equal(requests,3);assert.match(u.ids['r88-draft-status'].textContent,/snapshot berbeda/)
 assert.equal((await u.exportData()).draft_review.ready_for_adoption,false)
 reviewed.ready_for_adoption=true
 await u.openDraft(JSON.stringify(reviewed))
 assert.equal(requests,3);assert.match(u.ids['r88-draft-status'].textContent,/tidak valid/)
})
test('portable proposal reopens without inventing source evidence when fresh fetch fails',async()=>{
 let available=true
 const u=setup(async()=>available?response(fixture()):{ok:false})
 u.ids['r88-draft-title'].value='Usulan QA';u.ids['r88-draft-reason'].value='Alasan pengujian'
 await u.submit();const draft=await u.saveDraft()
 available=false;await u.openDraft(JSON.stringify(draft))
 assert.equal(u.ids['r88-draft-title'].value,'Usulan QA')
 assert.equal(u.ids['r88-results'].children.length,0);assert.equal(u.ids['r88-export'].disabled,true)
 assert.match(u.ids['r88-draft-status'].textContent,/belum berhasil/)
 const held=await u.saveDraft();assert.equal(held.evidence,null)
})


test('declared content screen binds selected guidance to exact year/version and does not promote lexical matches',async()=>{
 const d=fixture(),code=d.filters.code
 d.continuity.planning_document_evidence={status:'PLANNED_CONTINUATION_OBSERVED_REVIEW_REQUIRED',numeric_comparison:'BLOCKED',actual_results_asserted:false,annual_plan_adoption_asserted:false,observations:[{jurisdiction_id:'ID-DIY-YOG',code,observed_on:'2026-11-21',artifact_stage:'UNVERIFIED_PUBLIC_COPY',indicator_role:'PLANNED_OUTPUT',source_sha256:null,indicator_label_summary:'QA kelompok aktif',unit:'Kelompok',periods:[{year:2026,target_literal:'45'},{year:2027,target_literal:'45'}],document_label:'Synthetic QA',organization_label:'QA',scope_note:'Synthetic only',locator:'QA p1',source_url:'https://lingkunganhidup.jogjakota.go.id/qa',evidence_state:'SYNTHETIC_QA'}]}
 d.annual_guidance.groups[0]={artifact:'RKPD',status:'EVIDENCE_AVAILABLE_REVIEW_REQUIRED',requirements:[{regulation_version_id:'REG-PMD14-2026',source_sha256:'6175D5DFDEAFF3BEBBC16D32B1A8B3612624B733459C72647535BF08388778CB',target_year:2027,locator:'Pasal 2 ayat (1)',physical_page:4,status:'SELECTED_PROVISION_CANDIDATE_NOT_LEGAL_ADMISSION',summary:'Synthetic UI control'}]}
 const u=setup(async()=>response(d))
 for(const [k,v] of Object.entries({title:'QA',reason:'QA',artifact:'RKPD',rpjmd_period:'2025–2029',evaluation_year:'2026',indicator:'QA kelompok aktif',unit:'Orang',target:'50',location:'QA'}))u.ids['r88-draft-'+k].value=v
 await u.submit()
 const saved=await u.saveDraft(),rows=Object.fromEntries(saved.content_screening.rows.map(x=>[x.id,x.status]))
 assert.equal(rows.RPJMD_REFERENCE,'LITERAL_MATCH_REVIEW_REQUIRED')
 assert.equal(rows.EVALUATION_REFERENCE_YEAR,'LITERAL_DIFFERENCE_REVIEW_REQUIRED')
 assert.equal(rows.INDICATOR_TEXT,'LITERAL_MATCH_REVIEW_REQUIRED')
 assert.equal(rows.UNIT_TEXT,'LITERAL_DIFFERENCE_REVIEW_REQUIRED')
 assert.equal(rows.TARGET_LITERAL,'LITERAL_DIFFERENCE_REVIEW_REQUIRED')
 assert.equal(saved.content_screening.numeric_comparison,'BLOCKED')
 assert.equal(saved.content_screening.ready_for_adoption,false)
 u.ids['r88-draft-screen'].events.click();assert.ok(u.ids['r88-draft-screen-results'].children.length>0)
 u.ids['r88-draft-unit'].events.input();assert.equal(u.ids['r88-draft-screen-results'].children.length,0)
 d.annual_guidance.groups[0].requirements[0].source_sha256='B'.repeat(64)
 await u.submit()
 const changed=await u.saveDraft()
 assert.ok(changed.content_screening.rows.some(x=>x.id==='RKPD_REFERENCE'&&x.status==='HOLD_GUIDANCE_EVIDENCE'))
 assert.ok(!changed.content_screening.rows.some(x=>x.id==='EVALUATION_REFERENCE_YEAR'))
 delete saved.proposal.artifact;delete saved.proposal.rpjmd_period;delete saved.proposal.evaluation_year;delete saved.proposal.rkpd_year
 await u.openDraft(JSON.stringify(saved))
 assert.equal(u.ids['r88-draft-artifact'].value,'')
})

test('collection isolates held source and discards imported reviews',async()=>{
 let requests=0
 const u=setup(async url=>{requests++;return new URL(url,'https://example.invalid').searchParams.get('draft_action')==='STOP'?{ok:false,status:503}:response(fixture())})
 for(const [k,v] of Object.entries({title:'QA A',reason:'QA reason',artifact:'RKPD'}))u.ids['r88-draft-'+k].value=v
 u.ids['r88-collection-add'].events.click()
 u.filters.draft_action='STOP';u.ids['r88-collection-add'].events.click()
 await u.ids['r88-collection-check'].events.click()
 const saved=await u.saveCollection()
 assert.equal(requests,2);assert.equal(saved.items.length,2)
 assert.equal(saved.items[0].review.status,'REVIEWED_PRELIMINARY');assert.equal(saved.items[1].review.status,'HOLD_SOURCE')
 assert.equal(saved.findings[0].id,'STOP_AND_ACTIVE_OBJECT');assert.equal(saved.ready_for_adoption,false)
 u.filters.target_year='2028';u.ids['r88-collection-add'].events.click();assert.equal((await u.saveCollection()).items.length,2)
 const v=setup(async()=>{throw Error('No fetch on import')})
 saved.items[0].review.evidence.review.ready_for_adoption=true
 await v.openCollection(JSON.stringify(saved))
 const reopened=await v.saveCollection();assert.equal(reopened.items.length,2);assert.ok(reopened.items.every(x=>x.review===null))
})
test('collection stops on rate limit without losing proposals',async()=>{
 let requests=0;const u=setup(async()=>{requests++;return {ok:false,status:429}})
 for(const [k,v] of Object.entries({title:'QA',reason:'QA reason',artifact:'RENJA'}))u.ids['r88-draft-'+k].value=v
 u.ids['r88-collection-add'].events.click();u.ids['r88-collection-add'].events.click()
 await u.ids['r88-collection-check'].events.click()
 const saved=await u.saveCollection()
 assert.equal(requests,1);assert.equal(saved.items.length,2);assert.equal(saved.items[1].review,null)
 assert.equal(saved.findings[0].id,'REPEATED_TARGET_CODE')
})
