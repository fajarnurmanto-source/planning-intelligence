const test=require('node:test')
const assert=require('node:assert/strict')
const fs=require('node:fs')
const path=require('node:path')
const vm=require('node:vm')
const root=path.resolve(__dirname,'../..')
const source=fs.readFileSync(path.join(root,'public/development-case-r85.js'),'utf8')
const fixture=JSON.parse(fs.readFileSync(path.join(root,'resources/pi/development-case-r85.json'),'utf8'))
function findCase(x){
 if(!x||typeof x!=='object')return null
 if(Array.isArray(x.nodes)&&Array.isArray(x.edges)&&Array.isArray(x.graphs))return x
 for(const value of Object.values(x)){const found=findCase(value);if(found)return found}
 return null
}
const data=findCase(fixture)
function mount(caseData){
 class El{
  constructor(tag){this.tagName=tag;this.children=[];this.attrs={};this.events={};this.style={};this.value='';this.hidden=false}
  appendChild(child){this.children.push(child);return child}
  replaceChildren(){this.children=[]}
  setAttribute(k,v){this.attrs[k]=String(v)}
  addEventListener(k,fn){this.events[k]=fn}
  focus(){}
  querySelector(){return null}
 }
 const container=new El('div')
 const document={createElement:t=>new El(t),createElementNS:(_,t)=>new El(t),getElementById:()=>container}
 const start=source.indexOf('  const byId ='),end=source.indexOf('  const renderEvidence =')
 vm.runInNewContext(source.slice(start,end)+'\nrenderGraphs(caseData)',{document,window:{},URL,caseData})
 const flat=(e)=>[e,...e.children.flatMap(flat)]
 const get=(cls)=>flat(container).filter(e=>e.className===cls)
 return {container,flat:()=>flat(container),get}
}
test('UPE02 renders only actual group edges and selectable nodes',()=>{
 assert.ok(data)
 const ui=mount(data)
 const group=data.graphs[0]
 const edges=data.edges.filter(e=>group.edge_ids.includes(e.id))
 const ids=new Set(edges.flatMap(e=>[e.from,e.to]))
 const nodes=ui.flat().filter(e=>e.attrs.class==='r85-network-node')
 assert.equal(nodes.length,ids.size)
 assert.equal(ui.flat().filter(e=>e.tagName==='path'&&e.attrs['stroke-dasharray']==='5 3').length,edges.length)
 const chosen=nodes[0]
 const id=data.nodes.find(n=>n.label===chosen.attrs['aria-label']).id
 chosen.events.click()
 assert.equal(ui.get('r85-edge-choice').filter(e=>!e.hidden&&e.attrs['aria-pressed']!==undefined).length,edges.filter(e=>e.from===id||e.to===id).length)
 const reset=ui.get('r85-edge-choice').find(e=>e.textContent==='Tampilkan semua objek')
 reset.events.click()
 assert.equal(ui.flat().filter(e=>e.attrs.class==='r85-network-node').length,ids.size)
})
test('UPE02 filter and zoom preserve candidate evidence references',()=>{
 const ui=mount(data)
 const group=data.graphs[0]
 const edges=data.edges.filter(e=>group.edge_ids.includes(e.id))
 const filter=ui.flat().find(e=>e.attrs['aria-label']==='Filter jenis hubungan')
 filter.value=edges[0].relation;filter.events.change()
 assert.equal(ui.flat().filter(e=>e.tagName==='path'&&e.attrs['stroke-dasharray']==='5 3').length,edges.filter(e=>e.relation===filter.value).length)
 const zoom=ui.flat().find(e=>e.type==='range')
 zoom.value='200';zoom.events.input()
 assert.equal(ui.get('r85-network')[0].style.width,'200%')
 assert.ok(ui.get('r85-graph-source')[0].href)
})
