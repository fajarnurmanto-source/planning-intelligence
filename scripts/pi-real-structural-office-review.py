"""Actual official DOCX scope benchmark: independent XML tree and explicit note IDs.
No source redistribution. Absence of the requested feature is a scope gap."""
import hashlib,json,pathlib,re,subprocess,sys,zipfile
import xml.etree.ElementTree as ET
root=pathlib.Path(sys.argv[1]);p=root/'bengkulu-actual.docx'
url='https://disperindag.bengkuluprov.go.id/storage/documents/3f5WGVvjf2sMEU4YHUdqEMkWftjvbjQM9tGVptgt.docx'
source_id='BENGKULU-PK-2025'
if len(sys.argv)==4:
    from urllib.parse import urlsplit
    source_id,url=sys.argv[2:4]
    u=urlsplit(url)
    # Fixed upstream regression fixture URLs are a separate QA category.
    # They are not official planning originals or proof of production readiness.
    external={
        'POI-TABLE-FOOTNOTES':'https://raw.githubusercontent.com/apache/poi/009b6501f2356f2e6036b38c756d3ee7a0e0d9b1/test-data/document/table_footnotes.docx',
        'POI-DEEP-TABLE':'https://raw.githubusercontent.com/apache/poi/009b6501f2356f2e6036b38c756d3ee7a0e0d9b1/test-data/document/deep-table-cell.docx'}
    upstream_prefix='https://raw.githubusercontent.com/apache/poi/009b6501f2356f2e6036b38c756d3ee7a0e0d9b1/test-data/document/'
    upstream_allowed=(source_id.startswith('POI-NESTED-') and url.startswith(upstream_prefix)
        and re.fullmatch(r'[A-Za-z0-9_.-]{1,100}\.docx',url[len(upstream_prefix):]) is not None
        and not re.search(r'fuzz|crash|invalid|corrupt|encrypted|ole|macro|bomb',url[len(upstream_prefix):],re.I))
    if not (u.scheme=='https' and u.netloc=='assets.publishing.service.gov.uk' and u.path.lower().endswith('.docx') and not u.query and not u.fragment) and external.get(source_id)!=url and not upstream_allowed:raise ValueError('SOURCE_ALLOWLIST_HOLD')
out={'source_id':source_id,'url':url,'state':'EXTERNAL_SOURCE_HOLD','numeric_admission':0,'production_admission':'DENIED','rights':'PUBLICATION_OBSERVED_REUSE_NOT_ASSESSED'}
if source_id.startswith('POI-'):out['source_category']='EXTERNAL_UPSTREAM_REGRESSION_FIXTURE_NOT_OFFICIAL_ORIGINAL'
W='{http://schemas.openxmlformats.org/wordprocessingml/2006/main}'
def sha(t):return hashlib.sha256(t.encode()).hexdigest().upper()
try:
    r=subprocess.run(['curl','--fail','--silent','--show-error','--proto','=https','--connect-timeout','10','--max-time','45','--max-filesize','16777216','-o',str(p),'--write-out','%{http_code}',url],capture_output=True,timeout=55)
    out['http']=r.stdout.decode(errors='replace')
    if r.returncode or not p.is_file():raise ValueError('EXTERNAL_SOURCE_HOLD')
    pin=hashlib.file_digest(p.open('rb'),'sha256').hexdigest().upper()
    out.update(source_sha256=pin,bytes=p.stat().st_size,source_pin='OBSERVED_THIS_RUN_NOT_PRE_AUTHENTICATED')
    upstream_pins={'POI-TABLE-FOOTNOTES':'69666500A7DD00600DA64CC7676F8939C84DF8804967EC2FC75567FAD41F21A9',
                   'POI-DEEP-TABLE':'31C5BFE1F68C98699CB356891DE2E02FE223F633706D666C430CA79FD2CDF6BB'}
    if source_id in upstream_pins and pin!=upstream_pins[source_id]:raise ValueError('UPSTREAM_SOURCE_DRIFT_HOLD')
    official_pins={'UK-RESTART-4':'32AA1ED051B87CD0DF059904E6C72A81DCC707E3C654779B0E235284BAEAEEBF',
                   'UK-RESTART-5':'5113028D25C70D39DCEE07DAAE013782FD1EB8CCFD759F0B058918B20EFA14F7'}
    if source_id in official_pins:
        if pin!=official_pins[source_id]:raise ValueError('OFFICIAL_SOURCE_DRIFT_HOLD')
        out['source_pin']='PRIOR_OFFICIAL_SELECTED_QA_PIN_MATCH'
    if source_id=='BENGKULU-PK-2025' and pin!='30F4BE77B7CAC0EF64A6264856ED4E930DA32C25E85A874E0530E05B4DAF5AC9':raise ValueError('OBSERVED_SOURCE_DRIFT_HOLD')
    ref={};notes={};nested=[];used=0
    with zipfile.ZipFile(p) as z:
        if len(z.infolist())>4096 or len(set(z.namelist()))!=len(z.namelist()):raise ValueError('ZIP_SCOPE_HOLD')
        def read(name):
            global used
            size=z.getinfo(name).file_size;used+=size
            if not 0<size<=16000000 or used>48000000:raise ValueError('XML_LIMIT_HOLD')
            raw=z.read(name)
            if re.search(rb'<!\s*(DOCTYPE|ENTITY)\b',raw,re.I):raise ValueError('XML_UNSAFE_HOLD')
            return ET.fromstring(raw)
        def walk(p):
            txt=[];ids=[]
            def visit(e):
                if e.tag in (W+'del',W+'txbxContent'):return
                if e.tag==W+'t':txt.append(e.text or '')
                if e.tag==W+'footnoteReference':ids.append(e.attrib[W+'id'])
                for child in e:visit(child)
            visit(p)
            return ''.join(txt),ids
        def put(loc,paras):
            if len(ref)>=25000 or loc in ref:raise ValueError('RECORD_SCOPE_HOLD')
            parts=[walk(p) for p in paras]
            ref[loc]={'sha':sha('\n'.join(x[0] for x in parts)),'ids':[i for x in parts for i in x[1]]}
        def table(t,loc,depth=1):
            if depth>12:raise ValueError('NESTING_SCOPE_HOLD')
            for r,row in enumerate(t.findall(W+'tr'),1):
                for c,cell in enumerate(row.findall(W+'tc'),1):
                    cl=f'{loc}/row={r}/cell={c}'
                    put(cl,cell.findall(W+'p'))
                    if depth>1:nested.append(cl)
                    for i,sub in enumerate(cell.findall(W+'tbl'),1):table(sub,f'{cl}/table={i}',depth+1)
        body=read('word/document.xml').find(W+'body');np=nt=0
        for el in body:
            if el.tag==W+'p':
                np+=1;put(f'word/document.xml#paragraph={np}',[el])
            elif el.tag==W+'tbl':
                nt+=1;table(el,f'word/document.xml#table={nt}')
        for loc,v in ref.items():
            for id in v['ids']:notes.setdefault(id,{'refs':[],'sha':None})['refs'].append(loc)
        if notes and 'word/footnotes.xml' in z.namelist():
            seen=set()
            for n in read('word/footnotes.xml').findall(W+'footnote'):
                id=n.attrib.get(W+'id')
                if id not in notes:continue
                if id in seen:raise ValueError('DUPLICATE_NOTE_HOLD')
                seen.add(id);notes[id]['sha']=sha('\n'.join(walk(x)[0] for x in n.findall(W+'p')))
    out.update(physical_fragments=len(ref),nested_cells=len(nested),explicit_note_ids=len(notes),table_note_references=sum('/cell=' in x for v in notes.values() for x in v['refs']))
    code='require "laravel/vendor/autoload.php"; $r=(new App\\Services\\Pi\\Development\\DocumentEvidenceCatalogue)->read("REAL-NOTES",$argv[1],$argv[2],null,true);echo json_encode($r,JSON_THROW_ON_ERROR);'
    q=subprocess.run(['php','-r',code,str(p),pin],capture_output=True,timeout=45)
    if q.returncode or len(q.stdout)>24000000:
        err=re.search(r'\bPI_[A-Z0-9_]+\b',q.stderr.decode(errors='replace'))
        raise ValueError('PI_ENGINE_HOLD:'+ (err[0] if err else 'UNCLASSIFIED_OR_OUTPUT_LIMIT'))
    d=json.loads(q.stdout)
    got={x['locator']:{'sha':x['text_sha256'],'ids':(x['metadata'] if isinstance(x['metadata'],dict) else {}).get('footnote_reference_ids',[])} for x in d['records']}
    n=d['coverage']['footnote_review']['notes']
    actual={x['id']:{'refs':x['reference_locators'],'sha':x.get('text_sha256')} for x in n}
    out.update(physical_fragments=len(ref),exact_fragments=sum(got.get(k)==v for k,v in ref.items()),nested_cells=len(nested),
        exact_nested_cells=sum(got.get(k)==ref[k] for k in nested),explicit_note_ids=len(notes),exact_note_ids=sum(actual.get(k)==v for k,v in notes.items()),
        table_note_references=sum('/cell=' in x for v in notes.values() for x in v['refs']))
    assert d['source_sha256']==pin and d['numeric_admission']==0 and d['production_admission']=='DENIED'
    assert hashlib.file_digest(p.open('rb'),'sha256').hexdigest().upper()==pin
    if got!=ref or actual!=notes:out['state']='INDEPENDENT_XML_MISMATCH_HOLD'
    elif nested and out['table_note_references']:out['state']='EXACT_NESTED_AND_TABLE_NOTE_SCOPE'
    else:out['state']='EXACT_OBSERVED_XML_SCOPE_FEATURE_ABSENT_OR_PARTIAL'
except (OSError,ValueError,KeyError,AssertionError,subprocess.TimeoutExpired,zipfile.BadZipFile,ET.ParseError) as e:
    out['state']='SCOPE_OR_ACQUISITION_HOLD';out['reason']=str(e)[:160]
finally:
    p.unlink(missing_ok=True)
    print('PI_REAL_NESTED_FOOTNOTE_REVIEW='+json.dumps(out,ensure_ascii=False),flush=True)
