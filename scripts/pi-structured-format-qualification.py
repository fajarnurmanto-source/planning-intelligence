"""Bounded public-source format qualification using independent stdlib parsers.
Selected raw byte-derived reference; no semantic or numeric certification."""
import csv, io, json, hashlib, pathlib, subprocess, sys, xml.dom.minidom as dom, re
from urllib.parse import quote
root=pathlib.Path(sys.argv[1])
sources=[
('csv','https://data.acehbaratkab.go.id/dataset/19104495-f6a3-4409-8a3b-765e2b6e852a/resource/0d4af186-c106-44d6-a6b2-e214cae4ccee/download/data-dan-informasi-dibagipakaikan.csv'),
('tsv','https://data.acehbaratkab.go.id/datastore/dump/0d4af186-c106-44d6-a6b2-e214cae4ccee?format=tsv'),
('json','https://api.worldbank.org/v2/country/IDN/indicator/SP.POP.TOTL?date=2023:2024&format=json'),
('xml','https://api.worldbank.org/v2/country/IDN/indicator/SP.POP.TOTL?date=2023:2024')]
class Num(str):pass
def pairs(items):
    out={}
    for k,v in items:
        if k in out:raise ValueError('duplicate key')
        out[k]=v
    return out
def reference(fmt,raw):
    s=raw.decode('utf-8-sig','strict')
    out={}
    if fmt in ('csv','tsv'):
        rows=list(csv.reader(io.StringIO(s,newline=''),delimiter=',' if fmt=='csv' else '\t',strict=True))
        assert len(rows)>=2 and len(rows[0])>=2
        return {f'{fmt}#row={i+1}/column={j+1}':v for i,r in enumerate(rows) for j,v in enumerate(r)}
    if fmt=='json':
        data=json.loads(s,parse_int=Num,parse_float=Num,object_pairs_hook=pairs)
        assert isinstance(data,list) and len(data)==2 and isinstance(data[1],list) and len(data[1])==2
        def walk(x,p):
            if isinstance(x,dict) and x:
                for k,v in x.items():walk(v,p+'/'+k.replace('~','~0').replace('/','~1'))
            elif isinstance(x,list) and x:
                for k,v in enumerate(x):walk(v,p+'/'+str(k))
            else:out[p]='{}' if x=={} else '[]' if x==[] else 'null' if x is None else 'true' if x is True else 'false' if x is False else str(x)
        walk(data,'json#');return out
    assert not re.search(r'<!\s*(DOCTYPE|ENTITY)\b',s,re.I)
    d=dom.parseString(raw);el=d.documentElement
    assert el.localName=='data' and len(d.getElementsByTagNameNS('*','value'))==2
    def walk(el,p):
        for a in el.attributes.values():
            if a.namespaceURI!='http://www.w3.org/2000/xmlns/':out[p+'/@'+quote(a.nodeName,safe='')]=a.value
        for i,c in enumerate(el.childNodes,1):
            if c.nodeType==c.ELEMENT_NODE:walk(c,p+'/'+quote(c.nodeName,safe='')+'['+str(i)+']')
            elif c.nodeType in (c.TEXT_NODE,c.CDATA_SECTION_NODE):out[p+'/text()['+str(i)+']']=c.nodeValue
            elif c.nodeType!=c.COMMENT_NODE:raise ValueError('unsupported XML node')
        if not el.childNodes:out[p]=''
    walk(el,'xml#/'+quote(el.nodeName,safe='')+'[1]');return out
results=[]
for fmt,url in sources:
    path=root/('pi-format.'+fmt)
    r={'format':fmt,'url':url,'state':'EXTERNAL_SOURCE_HOLD','numeric_admission':0,'production_admission':'DENIED'}
    try:
        q=subprocess.run(['curl','--fail','--silent','--show-error','--proto','=https','--connect-timeout','10','--max-time','35','--max-filesize','2000000','-o',str(path),'--write-out','%{http_code}',url],capture_output=True,timeout=45)
        r.update(http=q.stdout.decode(),curl_exit=q.returncode)
        if q.returncode:continue
        raw=path.read_bytes();sha=hashlib.sha256(raw).hexdigest().upper();r.update(sha256=sha,bytes=len(raw),state='INDEPENDENT_REFERENCE_HOLD')
        exp=reference(fmt,raw);r.update(expected=len(exp),state='ENGINE_HOLD')
        q=subprocess.run(['php','-r',r'require "laravel/vendor/autoload.php";try{$p=$argv[1];$sha=$argv[2];$fmt=$argv[3];$r=in_array($fmt,["csv","tsv"],true)?(new App\Services\Pi\Development\DocumentEvidenceCatalogue)->read("PUBLIC-FORMAT",$p,$sha):(new App\Services\Pi\Development\UniversalStructuredAcquisition)->acquire("PUBLIC-FORMAT",$p,$sha);echo json_encode($r,JSON_THROW_ON_ERROR);}catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(1);}',str(path),sha,fmt],capture_output=True,timeout=40)
        if q.returncode:r['engine_error']=q.stderr.decode()[:160];continue
        a=json.loads(q.stdout);assert a['source_sha256']==sha and a['numeric_admission']==0 and a['production_admission']=='DENIED'
        rec=a.get('records',[]);actual={v['locator']:v['text'] for v in rec}
        exact=sum(actual.get(k)==v for k,v in exp.items())
        r.update(actual=len(rec),exact=exact,missing=len(exp.keys()-actual.keys()),extra=len(actual.keys()-exp.keys()),state='EXACT_RAW_SCOPE_PASS' if actual==exp and len(rec)==len(actual) else 'EXACT_SCOPE_HOLD')
    except (OSError,ValueError,AssertionError,KeyError,subprocess.TimeoutExpired) as e:r['diagnostic']=type(e).__name__
    finally:
        path.unlink(missing_ok=True)
        results.append(r);print('PI_REAL_FORMAT='+json.dumps(r),flush=True)
print('PI_REAL_FORMAT_SUMMARY='+json.dumps({'passed':[x['format'] for x in results if x['state']=='EXACT_RAW_SCOPE_PASS'],'held':[x['format'] for x in results if x['state']!='EXACT_RAW_SCOPE_PASS']}),flush=True)
if any(x['state'] not in ('EXACT_RAW_SCOPE_PASS','EXTERNAL_SOURCE_HOLD') for x in results):sys.exit(1)
