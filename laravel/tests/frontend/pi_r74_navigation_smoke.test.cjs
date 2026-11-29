/* Dependency-free Node.js smoke tests for the shared PI sidebar. */
const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const path = require('node:path')

function mount(pathname, hash, search = '') {
  class El {
    constructor(tag) {
      this.tagName = tag
      this.children = []
      this.dataset = {}
      this.attributes = {}
      this.names = new Set()
      this.classList = {
        add: name => this.names.add(name),
        contains: name => this.names.has(name)
      }
    }
    appendChild(child) { this.children.push(child); child.parentNode=this; return child }
    get isConnected(){return true}
    closest(selector){return selector==='details.pi-app-group'?(this.tagName==='details'?this:this.parentNode?.closest(selector)):null}
    getBoundingClientRect(){return {top:600-sidebar.scrollTop,bottom:640-sidebar.scrollTop}}
    querySelector(selector){return descendants(this).find(el=>el.tagName==='a'&&el.attributes['aria-current']==='page')||null}
    replaceChildren() { this.children = [] }
    setAttribute(name, value) { this.attributes[name] = value }
    addEventListener() {}
    querySelectorAll(selector) {
      return selector === 'details.pi-app-group'
        ? descendants(this).filter(el => el.tagName === 'details' && el.names.has('pi-app-group'))
        : []
    }
  }
  const descendants = root => [root, ...root.children.flatMap(descendants)]
  const sidebar={scrollHeight:1200,clientHeight:400,scrollTop:0,getBoundingClientRect:()=>({top:0,bottom:400})}
  const nav = new El('nav')
  nav.closest=()=>sidebar
  const events = {}
  const location = {pathname, hash, search}
  const document = {
    createElement: tag => new El(tag),
    querySelector: selector => selector === 'nav[data-pi-app-nav]' ? nav : null,
    querySelectorAll: selector => selector === 'nav[data-pi-app-nav]' ? [nav] : [],
    getElementById: () => null,
    addEventListener: (event,cb) => {events[event]=cb}
  }
  const context = {
    document, location, URLSearchParams, Set,
    window: {addEventListener: (event, cb) => {events[event] = cb}},
    requestAnimationFrame: cb => cb(),
    fetch: () => Promise.reject(new Error('Offline navigation smoke test')),
    MutationObserver: class {observe() {}}
  }
  const source = fs.readFileSync(path.resolve(__dirname, '../../public/pi-ia-r69e.js'), 'utf8')
  vm.runInNewContext(source, context, {filename: 'pi-ia-r69e.js'})
  const links = () => descendants(nav).filter(el => el.tagName === 'a')
  const item = label => links().find(el => el.textContent === label)
  return {nav, sidebar, events, location, links, item, groups:()=>descendants(nav).filter(el=>el.tagName==='details')}
}

test('Genealogy and Review have separate direct links', () => {
  const ui = mount('/index.html', '')
  assert.equal(ui.item('Hubungan antar peraturan')?.href, './regulatory-laravel-r70g.html#r74-title')
  assert.equal(ui.item('Meja telaah terpadu')?.href, './regulatory-laravel-r70g.html#r75-title')
})

test('Direct genealogy link activates R74, not R75', () => {
  const ui = mount('/regulatory-laravel-r70g.html', '#r74-title')
  assert.equal(ui.item('Hubungan antar peraturan')?.classList.contains('active'), true)
  assert.equal(ui.item('Meja telaah terpadu')?.classList.contains('active'), false)
})

test('Direct review link activates R75, not R74', () => {
  const ui = mount('/regulatory-laravel-r70g.html', '#r75-title')
  assert.equal(ui.item('Hubungan antar peraturan')?.classList.contains('active'), false)
  assert.equal(ui.item('Meja telaah terpadu')?.classList.contains('active'), true)
})

test('Switching hash updates active item and never duplicates navigation', () => {
  const ui = mount('/regulatory-laravel-r70g.html', '#r75-title')
  assert.equal(typeof ui.events.hashchange, 'function')
  ui.location.hash = '#r74-title'
  ui.events.hashchange()
  assert.equal(ui.item('Hubungan antar peraturan')?.classList.contains('active'), true)
  assert.equal(ui.item('Meja telaah terpadu')?.classList.contains('active'), false)
  assert.equal(ui.links().filter(x => x.textContent === 'Hubungan antar peraturan').length, 1)
  ui.location.hash = '#r75-title'
  ui.events.hashchange()
  assert.equal(ui.item('Hubungan antar peraturan')?.classList.contains('active'), false)
  assert.equal(ui.item('Meja telaah terpadu')?.classList.contains('active'), true)
})

test('Retired R70A-D menu links resolve to honest Laravel equivalents', () => {
  const ui = mount('/index.html', '')
  const html = fs.readFileSync(path.resolve(__dirname, '../../public/regulatory-laravel-r70g.html'), 'utf8')
  const mappings = [
    
    ['Riwayat perubahan peraturan', 'r72-title'],
    ['Sasaran dan ruang lingkup lampiran', 'r70g-documents']
  ]
  for (const [label, anchor] of mappings) {
    const target = ui.item(label)?.href
    assert.equal(target, './regulatory-laravel-r70g.html#' + anchor)
    assert.ok(html.includes('id="' + anchor + '"'), 'Missing target HTML anchor ' + anchor)
  }
  for (const link of ui.links()) {
    assert.ok(!/regulatory-(?:ledger-r70c|scope-r70d)\.html/.test(link.href || ''),
      'Menu still points to retired API page: ' + link.href)
  }
})

test('Every Laravel consolidation menu section has one active state', () => {
  const labels = [
    ['#r72-title', 'Riwayat perubahan peraturan'],
    ['#r70g-documents', 'Sasaran dan ruang lingkup lampiran'],
    ['#r74-title', 'Hubungan antar peraturan'],
    ['#r75-title', 'Meja telaah terpadu']
  ]
  for (const [hash, label] of labels) {
    const ui = mount('/regulatory-laravel-r70g.html', hash)
    const active = ui.links().filter(item => item.classList.contains('active'))
    assert.equal(active.length, 1, 'Expected exactly one active menu at ' + hash)
    assert.equal(active[0].textContent, label)
  }
})

test('New navigation refuses to represent unavailable legacy parity as complete', () => {
  const html = fs.readFileSync(path.resolve(__dirname, '../../public/regulatory-laravel-r70g.html'), 'utf8')
  assert.ok(html.includes('bukan kesetaraan seluruh fungsi legacy'))
  assert.ok(!html.includes('href="./regulatory-scope-r70d.html"'))
  assert.ok(!html.includes('href="./regulatory-ledger-r70c.html"'))
})


test('R78 full-source page is selected from the canonical sidebar', () => {
  const home = mount('/index.html', '')
  assert.equal(home.item('Naskah dan PDF regulasi')?.href, './regulatory-sources-r70b.html')
  const snapshot = mount('/regulatory-sources-r70b.html', '')
  assert.equal(snapshot.item('Naskah dan PDF regulasi')?.classList.contains('active'), true)
  assert.equal(snapshot.links().filter(x => x.classList.contains('active')).length, 1)
})


test('R79 Laravel native trace appears in Regulatory sidebar and has honest caution', () => {
  const home = mount('/index.html', '')
  assert.equal(home.item('Jejak ketentuan')?.href, './regulatory-trace-r70a.html')
  const trace = mount('/regulatory-trace-r70a.html', '')
  assert.equal(trace.item('Jejak ketentuan')?.classList.contains('active'), true)
  assert.equal(trace.links().filter(x => x.classList.contains('active')).length, 1)
  const html = fs.readFileSync(path.resolve(__dirname, '../../public/regulatory-trace-r70a.html'), 'utf8')
  assert.ok(html.includes('kesetaraan parsial'))
  assert.ok(html.includes('belum diverifikasi hash pasalnya'))
})

test('Unified shell selects only one leaf and its parent for every case pane',()=>{
 const cases=[['','Ringkasan kasus','planning'],['#pi-view=ringkasan','Ringkasan kasus','planning'],['#pi-view=kewenangan','Permasalahan & kewenangan','planning'],['#pi-view=rencana','Program & subkegiatan','planning'],['#pi-view=anggaran','Lampiran APBD & rekening','fiscal'],['#pi-view=dokumen','Katalog dokumen','evidence'],['#pi-view=rinci','Rincian hubungan bukti','review'],['#r106-annex-review','Lampiran APBD & rekening','fiscal']]
 for(const [hash,label,group] of cases){
  const ui=mount('/development-case-r85.html',hash)
  assert.deepEqual(ui.links().filter(x=>x.classList.contains('active')).map(x=>x.textContent),[label])
  assert.deepEqual(ui.groups().filter(x=>x.open).map(x=>x.dataset.piApp),[group])
 }
})
test('Settings, review, findings, regulatory landing do not open Superior',()=>{
 for(const [page,hash,label,group] of [
  ['/ai-settings.html','','Pengaturan AI','settings'],
  ['/index.html','#actions-title','Temuan yang perlu ditelaah','evaluation'],
  ['/regulatory-trace-r70a.html','#r84-review-workspace','Meja pemeriksa','review'],
  ['/regulatory-laravel-r70g.html','','Pemeriksaan hukum lanjutan','evidence'],
  ['/regulatory-r69e.html','','Telaah dasar hukum lanjutan','planning']
 ]){
  const ui=mount(page,hash)
  assert.deepEqual(ui.links().filter(x=>x.classList.contains('active')).map(x=>x.textContent),[label])
  assert.deepEqual(ui.groups().filter(x=>x.open).map(x=>x.dataset.piApp),[group])
 }
})
test('History restores the selected case pane and parent',()=>{
 const ui=mount('/development-case-r85.html','#pi-view=anggaran')
 ui.location.hash='#pi-view=dokumen';ui.events.popstate()
 assert.equal(ui.item('Katalog dokumen').attributes['aria-current'],'page')
 assert.deepEqual(ui.groups().filter(x=>x.open).map(x=>x.dataset.piApp),['evidence'])
 ui.location.hash='#pi-view=anggaran';ui.events.pageshow()
 assert.deepEqual(ui.groups().filter(x=>x.open).map(x=>x.dataset.piApp),['fiscal'])
})
test('Unknown pages never pretend to be home',()=>{
 const ui=mount('/unknown.html','')
 assert.equal(ui.links().filter(x=>x.classList.contains('active')).length,0)
 assert.equal(ui.groups().filter(x=>x.open).length,0)
})
test('Each canonical sidebar destination is unique',()=>{
 const ui=mount('/index.html','')
 const hrefs=ui.links().map(x=>x.href)
 assert.equal(new Set(hrefs).size,hrefs.length)
})

test('UX09 active specialized submenu is scrolled into sidebar viewport only',()=>{
 const ui=mount('/development-case-r85.html','#pi-view=anggaran')
 assert.equal(ui.sidebar.scrollTop,252)
 assert.deepEqual(ui.groups().filter(x=>x.open).map(x=>x.dataset.piApp),['fiscal'])
 ui.location.hash='#pi-view=dokumen'
 ui.events['pi:workspace-view']()
 assert.equal(ui.item('Katalog dokumen').attributes['aria-current'],'page')
 assert.deepEqual(ui.groups().filter(x=>x.open).map(x=>x.dataset.piApp),['evidence'])
 const leaf=ui.item('Katalog dokumen')
 ui.events.hashchange()
 assert.equal(ui.item('Katalog dokumen'),leaf)
 assert.equal(ui.sidebar.scrollTop,252)
})
