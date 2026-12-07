"""Independent standard-library HTML source reference, frozen before PI predictions.
Only declared explicit cells are compared; no browser layout or numeric conversion.
"""
from html.parser import HTMLParser
from pathlib import Path
import hashlib,json,sys
class Tables(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True);self.tables=[];self.table=None;self.row=None;self.cell=None;self.depth=0
    def handle_starttag(self,tag,attrs):
        if tag=='table':
            self.depth+=1
            if self.depth==1:self.table=[];self.tables.append(self.table)
        if self.depth!=1:return
        if tag=='tr':self.row=[];self.table.append(self.row)
        if tag in ('td','th'):
            self.cell={'text':'','attrs':dict(attrs),'tag':tag};self.row.append(self.cell)
    def handle_endtag(self,tag):
        if tag in ('td','th'):self.cell=None
        if tag=='table':self.depth-=1
    def handle_data(self,data):
        if self.depth==1 and self.cell is not None:self.cell['text']+=data

def compare_jateng(path):
    """Observe a distinct public representation against the frozen scope.
    No write to original, reference, or catalogue. No whole-document equivalence."""
    reference=Path(__file__).parent/'jateng-reference.json'
    frozen=reference.read_bytes()
    ref=json.loads(frozen)
    if ref['source_sha256']!='9DE2E83EBFD8DAB9D13E26C19CC6ABCD6CB20BF6ECBC735ECFE10C6DCB8DC31C' or len(ref['expected'])!=173:
        raise ValueError('PI_JATENG_FROZEN_REFERENCE_HOLD')
    if path.stat().st_size>2097152:raise ValueError('PI_JATENG_SOURCE_LIMIT_HOLD')
    raw=path.read_bytes()
    if len(raw)>2097152:raise ValueError('PI_JATENG_SOURCE_LIMIT_HOLD')
    p=Tables();p.feed(raw.decode('utf-8',errors='strict'));p.close()
    records=[];occupied={}
    if not p.tables:
        # A successful HTTP response is not proof of the selected table's
        # availability. Emit a scoped HOLD, not a PASS or a generic crash.
        # The caller already handles exit 3 and can continue independent work.
        sha=hashlib.sha256(raw).hexdigest().upper()
        out={'schema':'PI_JATENG_INDEPENDENT_SELECTED_REPRESENTATION_V1',
             'source_sha256':sha,'reference_source_sha256':ref['source_sha256'],
             'reference_sha256':hashlib.sha256(frozen).hexdigest().upper(),
             'byte_identity':'MATCH' if sha==ref['source_sha256'] else 'DISTINCT_BYTES',
             'scope':'FIRST_TABLE_FIRST_NINE_PHYSICAL_ROWS',
             'expected':173,'exact':0,'missing':173,'extra':0,'mismatch':0,
             'state':'SELECTED_SCOPE_HOLD','reason':'PI_JATENG_SOURCE_TABLE_HOLD',
             'source_tables_observed':0,'whole_document_equivalence':'NOT_ASSESSED',
             'numeric_admission':0,'production_admission':'DENIED'}
        print(json.dumps(out))
        return 3
    for rn,row in enumerate(p.tables[0][:9],1):
        col=1
        for cell in row:
            while occupied.get(col,0)>=rn:col+=1
            cs=int(cell['attrs'].get('colspan','1'));rs=int(cell['attrs'].get('rowspan','1'))
            if not 1<=cs<=100 or not 1<=rs<=100 or col+cs>1000:raise ValueError('PI_JATENG_SOURCE_SPAN_HOLD')
            for c in range(col,col+cs):
                if occupied.get(c,0)>=rn:raise ValueError('PI_JATENG_SOURCE_OVERLAP_HOLD')
                occupied[c]=rn+rs-1
            records.append({'locator':f'html#table=1/row={rn}/column={col}',
                'text_sha256':hashlib.sha256(cell['text'].encode()).hexdigest().upper(),
                'row_start':rn,'row_end':rn+rs-1,'column_start':col,'column_end':col+cs-1})
            col+=cs
    actual={r['locator']:r for r in records};expected={r['locator']:r for r in ref['expected']}
    if len(actual)!=len(records) or len(expected)!=173:raise ValueError('PI_JATENG_SCOPE_DUPLICATE_HOLD')
    exact=sum(actual.get(k)==v for k,v in expected.items())
    missing=len(expected.keys()-actual.keys());extra=len(actual.keys()-expected.keys());mismatch=173-exact-missing
    sha=hashlib.sha256(raw).hexdigest().upper()
    ok=exact==173 and not missing and not extra and not mismatch
    out={'schema':'PI_JATENG_INDEPENDENT_SELECTED_REPRESENTATION_V1',
         'source_sha256':sha,'reference_source_sha256':ref['source_sha256'],
         'reference_sha256':hashlib.sha256(frozen).hexdigest().upper(),
         'byte_identity':'MATCH' if sha==ref['source_sha256'] else 'DISTINCT_BYTES',
         'scope':'FIRST_TABLE_FIRST_NINE_PHYSICAL_ROWS',
         'expected':173,'exact':exact,'missing':missing,'extra':extra,'mismatch':mismatch,
         'state':'SELECTED_SCOPE_MATCH' if ok else 'SELECTED_SCOPE_HOLD',
         'whole_document_equivalence':'NOT_ASSESSED','numeric_admission':0,'production_admission':'DENIED'}
    print(json.dumps(out))
    return 0 if ok else 3


if __name__=='__main__':
    if len(sys.argv)==3 and sys.argv[1]=='--compare-jateng':
        raise SystemExit(compare_jateng(Path(sys.argv[2])))
    root=Path(sys.argv[1])
    for name in ['jateng','sumedang']:
        path=root/(name+'.html');raw=path.read_bytes();p=Tables();p.feed(raw.decode('utf-8'))
        records=[];occupied={};selected=[]
        # First source table is the declared independent scope; not all later modal tables.
        for rn,row in enumerate(p.tables[0],1):
            col=1
            for cell in row:
                while occupied.get(col,0)>=rn:col+=1
                cs=int(cell['attrs'].get('colspan','1'));rs=int(cell['attrs'].get('rowspan','1'))
                for c in range(col,col+cs):occupied[c]=rn+rs-1
                rec={'locator':f'html#table=1/row={rn}/column={col}','text_sha256':hashlib.sha256(cell['text'].encode()).hexdigest().upper(),
                     'row_start':rn,'row_end':rn+rs-1,'column_start':col,'column_end':col+cs-1}
                if rn<=9:records.append(rec)
                if rn<=4:selected.append([rn,col,cell['text']])
                col+=cs
        ref={'schema':'PI_INDEPENDENT_HTML_SELECTED_REFERENCE_V1','method':'PYTHON_STDLIB_HTMLPARSER_SOURCE_SPANS_BEFORE_PI_PREDICTION',
             'source_sha256':hashlib.sha256(raw).hexdigest().upper(),'bytes':len(raw),'scope':'FIRST_TABLE_FIRST_NINE_PHYSICAL_ROWS',
             'expected':records,'source_tables_observed':len(p.tables),'numeric_admission':0,'production_admission':'DENIED'}
        out=root/(name+'-reference.json');out.write_text(json.dumps(ref,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
        print(name,ref['source_sha256'],len(records),'reference_sha256',hashlib.sha256(out.read_bytes()).hexdigest().upper())
        print(json.dumps(selected,ensure_ascii=False))
