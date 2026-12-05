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
