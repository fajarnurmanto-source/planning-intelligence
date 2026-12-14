"""Bounded actual source structural review. Exact source hashes mandatory.
Independent references are extracted by a different parser, not human gold.
No numeric admission, source mutation, or claim of universal accuracy."""
import hashlib,json,pathlib,re,subprocess,sys,os
from decimal import Decimal
import fitz,pdfplumber
root=pathlib.Path(sys.argv[1])
sources=[
 ('RENSTRA','https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf','836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD',[81,101,112]),
 ('RENJA','https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf','4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901',list(range(50,59))),
 ('APBD-CHANGE3','https://peraturan.bpk.go.id/Download/414066/perwalkot%20No.12%20thn%202026.pdf','4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA',[561])]
def sha(p):
    with p.open('rb') as f:return hashlib.file_digest(f,'sha256').hexdigest().upper()
def php(code,*args):
    p=subprocess.run(['php','-d','memory_limit=256M','-r','require "laravel/vendor/autoload.php"; '+code,'--',*map(str,args)],capture_output=True,timeout=60)
    if p.returncode or len(p.stdout)>24_000_000:raise ValueError('PHP_SERVICE_HOLD')
    return json.loads(p.stdout)
def norm(v):return ' '.join((v or '').split())
def rows(t):return [[norm(x) for x in r] for r in t]
money=re.compile(r'-?\d{1,3}(?:\.\d{3})*,\d{2}\Z')
total=re.compile(r'(?:jumlah|subtotal|total)(?:\s+[\w ()./-]{1,120})?\Z',re.I)
def cents(x):return int(Decimal(x.replace('.','').replace(',','.'))*100)
def selected_subtotals(path,pin,doc,pdf,pages,explicit_intervals=None):
    examined=0;matches=[];holds=[];reason_counts={}
    def rejected(reason):reason_counts[reason]=reason_counts.get(reason,0)+1
    def finish():return matches,holds,examined,reason_counts
    for n in pages:
        if not 1<=n<=len(doc):continue
        fp=doc[n-1];pp=pdf.pages[n-1]
        if fp.rotation!=0:continue
        fts=fp.find_tables().tables
        pts=pp.find_tables()
        for table in fts:
            if examined>=24:return finish()
            examined+=1
            ref=[p for p in pts if max(abs(a-b) for a,b in zip(p.bbox,table.bbox))<=2]
            if len(ref)!=1:rejected('REFERENCE_TABLE_GEOMETRY');continue
            native=rows(table.extract());independent=rows(ref[0].extract())
            if not native or len(native)!=len(independent) or len(native)>200 or len(native[0])>100:rejected('TABLE_SHAPE');continue
            if len({len(r) for r in native+independent})!=1:rejected('ROW_WIDTH');continue
            # Qualify only the selected amount and label anchors. Merges
            # elsewhere in a table do not invalidate a local row interval.
            # Derive spans from actual cell geometry on both parsers.
            xs=sorted({round(x,2) for c in table.cells for x in (c[0],c[2])})
            ys=sorted({round(y,2) for c in table.cells for y in (c[1],c[3])})
            if len(xs)!=len(native[0])+1 or len(ys)!=len(native)+1:rejected('GRID_EDGE_COUNT');continue
            anchors=[];valid=True
            for i,row in enumerate(table.rows):
                for j,c in enumerate(row.cells):
                    if c is None:
                        if native[i][j]:valid=False
                        continue
                    x0,y0,x1,y1=map(lambda v:round(v,2),c)
                    if xs[j]!=x0 or ys[i]!=y0:valid=False;continue
                    rs=ys.index(y1)-i;cs=xs.index(x1)-j
                    if rs<1 or cs<1:valid=False;continue
                    anchors.append({'r':i,'c':j,'rs':rs,'cs':cs,'text':native[i][j]})
            if not valid:rejected('GRID_ANCHOR');continue
            amap={(a['r'],a['c']):a for a in anchors}

            literal_totals=0
            for ri in range(2,len(native)):
                for col in range(1,len(native[ri])):
                    label=next((x for x in reversed(native[ri][:col]) if x),'')
                    if not total.fullmatch(label) or not money.fullmatch(native[ri][col]):continue
                    literal_totals+=1
                    start=ri
                    if explicit_intervals is not None:
                        spec=explicit_intervals.get(label.casefold())
                        if spec is None:continue
                        start=ri-len(spec)
                        if start<0 or [next((x for x in reversed(native[j][:col]) if x),'').casefold() for j in range(start,ri)]!=spec:
                            rejected('EXPLICIT_INTERVAL_LABELS');continue
                    while explicit_intervals is None and start>0 and ri-start<20:
                        prev=native[start-1];pl=next((x for x in reversed(prev[:col]) if x),'')
                        if not pl or total.fullmatch(pl) or not money.fullmatch(prev[col]):break
                        start-=1
                    if ri-start<2:rejected('COMPONENT_INTERVAL');continue
                    # Require exact selected row labels/amounts and their physical
                    # cell rectangles, not unrelated prose elsewhere in the table.
                    if any(native[j][:col+1]!=independent[j][:col+1] for j in range(start,ri+1)):rejected('PREFIX_LITERAL_PARITY');continue
                    required=[(j,k) for j in range(start,ri+1) for k in range(col+1) if native[j][k]]
                    if any((j,k) not in amap or amap[j,k]['rs']!=1 or
                           (k==col and amap[j,k]['cs']!=1) or
                           (k<col and k+amap[j,k]['cs']>col) or
                           table.rows[j].cells[k] is None or ref[0].rows[j].cells[k] is None or
                           max(abs(a-b) for a,b in zip(table.rows[j].cells[k],ref[0].rows[j].cells[k]))>2
                           for j,k in required):rejected('SELECTED_CELL_GEOMETRY');continue
                    expected=cents(independent[ri][col])-sum(cents(r[col]) for r in independent[start:ri])
                    data={'source_sha256':pin,'physical_pages':len(doc),'selected_pages':[n],'engines':{'pymupdf':'1.26.7'},'resource_advisories':[],
                          'pages':[{'page':n,'engine':'pymupdf','blocks':[{'kind':'table','continues_prev':False,'cells':anchors}]}]}
                    work=path.with_suffix('.subtotal-input.json');work.write_text(json.dumps(data),encoding='utf8')
                    try:
                        result=php('$d=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);$c=(new App\\Services\\Pi\\Development\\UnifiedPdfEvidence)->catalogue("ACTUAL-SUBTOTAL",$d);$r=(new App\\Services\\Pi\\Development\\FiscalRecordReconstruction)->reviewSubtotal($c,$argv[2],(int)$argv[3],(int)$argv[4],(int)$argv[5]);echo json_encode($r,JSON_THROW_ON_ERROR);',work,f'pdf#page={n}/block=1',start+1,ri,col+1)
                    finally:work.unlink(missing_ok=True)
                    obs={'page':n,'bbox':list(table.bbox),'first':start+1,'last':ri,'subtotal_row':ri+1,'column':col+1,'component_count':ri-start,'expected_difference_minor_units':expected,'state':result['state'],'parser_literal_scope':'EXACT_SELECTED_DUAL_PARSER_PREFIX_CELLS_AND_GEOMETRY','hierarchy_verified':False}
                    if result['difference_minor_units']==expected and result['numeric_admission']==0 and result['production_admission']=='DENIED':
                        matches.append(obs)
                        if len(matches)>=3:return finish()
                    else:holds.append(obs);rejected(result.get('reason','ENGINE_DIFFERENCE'))
            if not literal_totals:rejected('NO_LITERAL_TOTAL_WITH_DECIMAL_AMOUNT')
    return finish()
def fiscal(path,pin,doc):
    # Page 561 is the pre-existing R103 reviewed physical-page reference.
    p=root/'fiscal-page.txt'
    try:
        q=subprocess.run(['pdftotext','-f','561','-l','561','-layout',str(path),str(p)],capture_output=True,timeout=45)
        if q.returncode:raise ValueError('POPPLER_SCOPE_HOLD')
        result=php('$r=(new App\\Services\\Pi\\Development\\MultilineFiscalTableReconstructor)->reconstruct(file_get_contents($argv[1]),1,true);echo json_encode($r,JSON_THROW_ON_ERROR);',p)
        # The independent extractor must contain a complete literal token:
        # whitespace-compaction of arbitrary fragments is never evidence.
        native=doc[560].get_text('text')
        codes=[];amounts=[]
        for r in result['records']:
            c=r['account_code_candidate']
            if c and len(r['code_fragment'].split('.')[-1])==3:
                codes.append({'literal_sha256':hashlib.sha256(c.encode()).hexdigest().upper(),'independent_complete_token':bool(re.search(r'(?<![\d.])'+re.escape(c)+r'(?![\d.])',native))})
            for a in r.get('split_amount_candidates',[]):
                raw=a['joined_literal_candidate']
                amounts.append({'literal_sha256':hashlib.sha256(raw.encode()).hexdigest().upper(),'independent_complete_token':bool(re.search(r'(?<![\d.,])'+re.escape(raw)+r'(?![\d.,])',native))})
        # Both native text streams can split a code. A second, independent
        # physical cell can corroborate a join without cross-column guessing.
        # Compare a unique code cell AND three exact amount lexemes on its row.
        cell_refs={}
        with pdfplumber.open(path) as independent:
            pp=independent.pages[560]
            for ti,t in enumerate(pp.find_tables(),1):
                if ti>10:break
                for ri,row in enumerate(t.extract(),1):
                    for ci,cell in enumerate(row,1):
                        if not isinstance(cell,str):continue
                        m=re.fullmatch(r'\s*(\d(?:\.\d+){4}\.\d{3})\s+(\d{2})\s*',cell)
                        if not m:continue
                        code=m[1]+m[2]
                        tokens=[norm(v) for v in row[ci:] if money.fullmatch(norm(v))]
                        if len(tokens)!=3:continue
                        cell_refs.setdefault(code,[]).append({'table':ti,'row':ri,'column':ci,'raw_code_parts':[m[1],m[2]],'money_tokens':tokens})
        joined=[]
        for r in result['records']:
            code=r['account_code_candidate']
            if not code or len(r['code_fragment'].split('.')[-1])!=3:continue
            matching=[x for x in cell_refs.get(code,[]) if x['money_tokens']==r['money_tokens']]
            if len(matching)==1 and len(cell_refs[code])==1:
                x=matching[0]
                joined.append({'code_sha256':hashlib.sha256(code.encode()).hexdigest().upper(),'physical_page':561,
                    'independent_table':x['table'],'independent_row':x['row'],'independent_column':x['column'],
                    'poppler_line':r['line'],'exact_three_amount_lexemes':True,'scope':'SAME_PHYSICAL_CELL_CODE_JOIN_AND_ROW_LITERAL_MATCH'})
        return {'physical_page':561,'fragment_count':result['fragment_count'],'split_code_candidates':len(codes),'independent_literal_code_hits':sum(x['independent_complete_token'] for x in codes),'split_amount_candidates':len(amounts),'independent_literal_amount_hits':sum(x['independent_complete_token'] for x in amounts),'binding':'NOT_ESTABLISHED_TOKEN_MATCH_NOT_ROW_IDENTITY','independent_split_cell_candidates':sum(map(len,cell_refs.values())),'independent_same_cell_and_row_literal_matches':joined}
    finally:p.unlink(missing_ok=True)
def split_amount_scope(path,pin,doc):
    # The official 1596-page source is sampled at contiguous physical pages
    # around the previously reviewed fiscal page. No bulk extraction or inference.
    start=int(os.environ.get('PI_SPLIT_START_PAGE','574'));end=int(os.environ.get('PI_SPLIT_END_PAGE','597'))
    if not 1<=start<=end<=len(doc) or end-start>23:raise ValueError('SPLIT_AMOUNT_SCOPE_HOLD')
    selected=list(range(start,end+1));txt=root/'split-amount-window.txt'
    try:
        q=subprocess.run(['pdftotext','-f',str(selected[0]),'-l',str(selected[-1]),'-layout',str(path),str(txt)],capture_output=True,timeout=45)
        if q.returncode:raise ValueError('POPPLER_WINDOW_HOLD')
        result=php('$r=(new App\\Services\\Pi\\Development\\MultilineFiscalTableReconstructor)->reconstruct(file_get_contents($argv[1]),(int)$argv[2],true);echo json_encode($r,JSON_THROW_ON_ERROR);',txt,len(selected))
        candidates=[];refs=0
        with pdfplumber.open(path) as independent:
            for r in result['records']:
                if not r.get('split_amount_candidates'):continue
                n=selected[r['page']-1]
                for a in r['split_amount_candidates']:
                    if len(candidates)>=64:raise ValueError('CANDIDATE_SCOPE_LIMIT')
                    first,second=a['raw_parts']
                    # An independently observed same physical cell must
                    # contain precisely the two fragments, no intervening digits.
                    matches=[]
                    for ti,t in enumerate(independent.pages[n-1].find_tables(),1):
                        for ri,row in enumerate(t.extract(),1):
                            for ci,cell in enumerate(row,1):
                                if isinstance(cell,str) and re.fullmatch(r'\s*'+re.escape(first)+r'\s+'+re.escape(second)+r'\s*',cell):
                                    matches.append({'table':ti,'row':ri,'column':ci})
                    candidates.append({'page':n,'first_line':a['first_line'],'second_line':a['second_line'],
                        'joined_literal_sha256':hashlib.sha256(a['joined_literal_candidate'].encode()).hexdigest().upper(),
                        'independent_matching_cells':matches,'state':'UNIQUE_SAME_CELL_LITERAL_CANDIDATE' if len(matches)==1 else 'INDEPENDENT_CELL_SCOPE_HOLD'})
                    refs+=len(matches)==1
        # Search physical cells independently of Poppler account-line chunks.
        # Both parser observations must agree on exact split fragments and cell geometry.
        physical=[];tables_examined=0
        with pdfplumber.open(path) as independent:
            for n in selected:
                if doc[n-1].rotation!=0:continue
                pt=independent.pages[n-1].find_tables()
                for nt in doc[n-1].find_tables().tables:
                    if tables_examined>=40:break
                    tables_examined+=1
                    same=[t for t in pt if max(abs(a-b) for a,b in zip(nt.bbox,t.bbox))<=2]
                    if len(same)!=1:continue
                    a=nt.extract();b=same[0].extract()
                    if len(a)!=len(b):continue
                    for ri,row in enumerate(b):
                        if len(row)!=len(a[ri]):continue
                        for ci,raw in enumerate(row):
                            if not isinstance(raw,str) or not re.fullmatch(r'\s*-?\d{1,3}(?:\.\d{3})*,[ \t]*\r?\n[ \t]*\d{2}[ \t]*',raw):continue
                            other=a[ri][ci]
                            if not isinstance(other,str) or norm(raw)!=norm(other):continue
                            box=same[0].rows[ri].cells[ci];nbox=nt.rows[ri].cells[ci]
                            if box is None or nbox is None or max(abs(x-y) for x,y in zip(box,nbox))>2:continue
                            check=php('$r=(new App\\Services\\Pi\\Development\\MultilineFiscalTableReconstructor)->reviewSplitCellLiteral($argv[1]);echo json_encode($r,JSON_THROW_ON_ERROR);',raw)
                            if check['state']!='SPLIT_CELL_LITERAL_REVIEW_REQUIRED' or check['numeric_admission']!=0 or check['production_admission']!='DENIED':continue
                            physical.append({'page':n,'row':ri+1,'column':ci+1,'bbox':list(box),'raw_sha256':check['raw_sha256'],'state':check['state']})
                            if len(physical)>=32:break
                        if len(physical)>=32:break
                    if len(physical)>=32:break
                if tables_examined>=40 or len(physical)>=32:break
        return {'physical_cell_tables_examined':tables_examined,'physical_cell_split_candidates':physical,'selected_physical_pages':selected,'account_fragments':result['fragment_count'],'split_amount_candidates':len(candidates),'unique_independent_same_cell_matches':refs,'observations':candidates,'row_binding':'NOT_ESTABLISHED','numeric_admission':0}
    finally:txt.unlink(missing_ok=True)
def split_amount_feature_first(path,pin,doc):
    """Screen the pinned original for a visible split shape before table extraction.
    Never join based on proximity alone. Dual-parser same-cell literal evidence is mandatory."""
    first=re.compile(r"-?\d{1,3}(?:\.\d{3})*,\Z")
    second=re.compile(r"\d{2}\Z")
    literal=re.compile(r"[ \t]*-?\d{1,3}(?:\.\d{3})*,[ \t]*\r?\n[ \t]*\d{2}[ \t]*\Z")
    nominated=[];scanned=0;raw_pairs=0;exact=[];checked=0
    for i in range(min(len(doc),1600)):
        page=doc[i];scanned+=1
        if page.rotation:continue
        words=page.get_text("words")
        if len(words)>15000:continue
        prefixes=[w for w in words if first.fullmatch(w[4])]
        if not prefixes:continue
        suffixes=[w for w in words if second.fullmatch(w[4])]
        nearby=[(a,b) for a in prefixes for b in suffixes
                if 0<=b[1]-a[1]<=32 and b[1]-a[1]>=2 and b[0]<=a[2]+12 and b[2]>=a[0]-12]
        if nearby:
            raw_pairs+=len(nearby);nominated.append(i+1)
        if len(nominated)>=24:break
    with pdfplumber.open(path) as independent:
        for n in nominated:
            refs=independent.pages[n-1].find_tables()
            for nt in doc[n-1].find_tables().tables[:12]:
                checked+=1
                matches=[t for t in refs if max(abs(a-b) for a,b in zip(nt.bbox,t.bbox))<=2]
                if len(matches)!=1:continue
                pt=matches[0];a=nt.extract();b=pt.extract()
                if len(a)!=len(b):continue
                for ri,row in enumerate(b):
                    if len(row)!=len(a[ri]):continue
                    for ci,raw in enumerate(row):
                        if not isinstance(raw,str) or not literal.fullmatch(raw):continue
                        other=a[ri][ci]
                        if not isinstance(other,str) or not literal.fullmatch(other) or norm(raw)!=norm(other):continue
                        box=pt.rows[ri].cells[ci];nbox=nt.rows[ri].cells[ci]
                        if box is None or nbox is None or max(abs(x-y) for x,y in zip(box,nbox))>2:continue
                        check=php('$r=(new App\\Services\\Pi\\Development\\MultilineFiscalTableReconstructor)->reviewSplitCellLiteral($argv[1]);echo json_encode($r,JSON_THROW_ON_ERROR);',raw)
                        if check['state']!='SPLIT_CELL_LITERAL_REVIEW_REQUIRED' or check['numeric_admission']!=0 or check['production_admission']!='DENIED':continue
                        exact.append({"page":n,"row":ri+1,"column":ci+1,"bbox":list(box),"raw_sha256":check["raw_sha256"],"state":"EXACT_DUAL_PARSER_SPLIT_CELL_CANDIDATE"})
                        if len(exact)>=8:break
                    if len(exact)>=8:break
                if len(exact)>=8:break
            if len(exact)>=8:break
    return {"pages_screened":scanned,"maximum_pages":1600,"nominated_pages":nominated,"raw_proximity_pairs":raw_pairs,"tables_checked":checked,"exact_physical_candidates":exact,"row_binding":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"}

def split_integer_renja_review(path,pin,doc):
    """The retained Renja anomaly '3 0' is a distinct split-number case.
    Require two independently detected cell rectangles before reporting any
    candidate. Never infer a numeric value from a text-space difference."""
    if pin!="4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901":raise ValueError("RENJA_SOURCE_PIN_HOLD")
    out=[];examined=0;paired=0;missing=0
    pattern=re.compile(r"\A3[ \t\r\n]+0\Z")
    with pdfplumber.open(path) as ref:
        for i in range(len(doc)):
            page=doc[i]
            if page.rotation:continue
            # Include both raw spaced and compact literals; table/cell geometry
            # below, not page text order, supplies the reference.
            text=page.get_text("text")
            if not re.search(r"(?<!\d)3\s*0(?!\d)",text):continue
            for nt in page.find_tables().tables[:12]:
                a=nt.extract()
                for ri,row in enumerate(a):
                    for ci,v in enumerate(row):
                        if not isinstance(v,str) or not pattern.fullmatch(v.strip()):continue
                        examined+=1
                        if examined>32:raise ValueError("SPLIT_INTEGER_SCOPE_LIMIT")
                        nb=nt.rows[ri].cells[ci]
                        if nb is None:missing+=1;continue
                        matches=[]
                        for t in ref.pages[i].find_tables()[:12]:
                            for rj,r in enumerate(t.extract()):
                                for cj,w in enumerate(r):
                                    rb=t.rows[rj].cells[cj]
                                    if rb is None or not isinstance(w,str):continue
                                    if max(abs(x-y) for x,y in zip(nb,rb))<=2:
                                        matches.append((rj,cj,w))
                        if len(matches)!=1:missing+=1;continue
                        rj,cj,w=matches[0];paired+=1
                        state="INDEPENDENT_COMPACT_LITERAL_REVIEW_REQUIRED" if w.strip()=="30" else ("BOTH_PARSERS_RETAIN_SPLIT_LITERAL" if pattern.fullmatch(w.strip()) else "INDEPENDENT_LITERAL_DIFFERENCE_HOLD")
                        out.append({"page":i+1,"native_row":ri+1,"native_column":ci+1,"reference_row":rj+1,"reference_column":cj+1,"bbox":list(nb),"native_raw_sha256":hashlib.sha256(v.encode()).hexdigest().upper(),"independent_raw_sha256":hashlib.sha256(w.encode()).hexdigest().upper(),"state":state})
    return {"scope":"PINNED_RENJA_3_SPACE_0_NATIVE_CELL_SCREEN","pages_screened":len(doc),"native_split_cells":examined,"unique_geometry_matches":paired,"geometry_holds":missing,"observations":out,"numeric_admission":0,"production_admission":"DENIED","row_binding":"NOT_ESTABLISHED"}

def exact_layout_scope(doc,pdf,pages):
    """Independent same-page table separation and explicit blank/zero/dash.
    A blank is recorded only for a physical nonmerged cell with no overlapping
    native or reference glyphs; it is never interpreted as numeric zero."""
    import itertools
    out={"pages_examined":0,"multiple_table_pages":[],"selected_missingness":{"BLANK":None,"ZERO":None,"DASH":None},
         "scope":"SELECTED_INDEPENDENT_PHYSICAL_CELLS_AND_TABLE_BOUNDARIES","numeric_admission":0,"production_admission":"DENIED"}
    for n in pages:
        if not 1<=n<=len(doc):continue
        p=doc[n-1];rp=pdf.pages[n-1]
        if p.rotation:continue
        out["pages_examined"]+=1
        try:
            nt=p.find_tables().tables[:12];rt=rp.find_tables()[:12]
            matched=[]
            for t in nt:
                refs=[(i,x) for i,x in enumerate(rt) if max(abs(a-b) for a,b in zip(t.bbox,x.bbox))<=2]
                if len(refs)!=1:continue
                i,q=refs[0];a=t.extract();b=q.extract()
                if len(a)!=len(b) or len(a)>200 or not a or any(len(x)!=len(y) for x,y in zip(a,b)):continue
                if sum(map(len,a))>12000:continue
                exact=0;physical=0
                for ri,row in enumerate(a):
                    for ci,v in enumerate(row):
                        rb=q.rows[ri].cells[ci];nb=t.rows[ri].cells[ci]
                        if rb is None or nb is None:continue
                        physical+=1
                        if max(abs(x-y) for x,y in zip(rb,nb))>2 or norm(v)!=norm(b[ri][ci]):continue
                        exact+=1;literal=norm(v)
                        kind="BLANK" if literal=="" else "ZERO" if literal in ("0","0,00","0.00") else "DASH" if literal in ("-","–","—") else None
                        if kind is None or out["selected_missingness"][kind] is not None or ri==0:continue
                        # Establish exact single logical slot (not a merged
                        # anchor) using both grid edge sets.
                        def one_slot(table,box):
                            xs=sorted({round(z,2) for c in table.cells for z in (c[0],c[2])})
                            ys=sorted({round(z,2) for c in table.cells for z in (c[1],c[3])})
                            x0,y0,x1,y1=map(lambda v:round(v,2),box)
                            return xs.index(x1)-xs.index(x0)==1 and ys.index(y1)-ys.index(y0)==1
                        if not one_slot(t,nb) or not one_slot(q,rb):continue
                        if kind=="BLANK":
                            def intersect(g,box):return min(g[2],box[2])-max(g[0],box[0])>0.1 and min(g[3],box[3])-max(g[1],box[1])>0.1
                            if any(intersect(w[:4],nb) for w in p.get_text("words")):continue
                            if any(intersect((c["x0"],c["top"],c["x1"],c["bottom"]),rb) for c in rp.chars):continue
                        out["selected_missingness"][kind]={"page":n,"row":ri+1,"column":ci+1,"bbox":list(rb),"literal":literal,"state":"EXACT_PHYSICAL_LITERAL_ONLY","semantic_value":"NOT_ESTABLISHED"}
                if exact and physical==exact:matched.append({"reference_index":i,"bbox":list(q.bbox),"exact_physical_cells":exact})
            if len(matched)>=2 and len({x["reference_index"] for x in matched})==len(matched):
                def disjoint(a,b):
                    a=a["bbox"];b=b["bbox"]
                    return a[2]<=b[0] or b[2]<=a[0] or a[3]<=b[1] or b[3]<=a[1]
                if all(disjoint(a,b) for a,b in itertools.combinations(matched,2)):
                    out["multiple_table_pages"].append({"page":n,"independent_tables":matched,"state":"EXACT_DISJOINT_SELECTED_TABLES","all_page_tables_matched":len(matched)==len(nt)==len(rt)})
        finally:rp.close()
    return out

def annex(path,pin,doc):
    p=root/'annex-prefix.txt';n=min(64,len(doc))
    try:
        q=subprocess.run(['pdftotext','-f','1','-l',str(n),'-layout',str(path),str(p)],capture_output=True,timeout=45)
        if q.returncode:raise ValueError('POPPLER_PREFIX_HOLD')
        result=php('$d=(new App\\Services\\Pi\\Development\\FullDocumentInventory)->inventory(file_get_contents($argv[1]),(int)$argv[2]);$r=(new App\\Services\\Pi\\Development\\DocumentStructureProfile)->profile(["source_sha256"=>$argv[3]]+$d,true);echo json_encode($r,JSON_THROW_ON_ERROR);',p,n,pin)
        candidates=result['annex_context_review'];supported=[]
        for x in candidates:
            header=x['heading_reference']['page'];page=x['page']
            first=doc[header-1].get_text('text');current=doc[page-1].get_text('text')
            if re.search(r'^\s*LAMPIRAN(?:\s+[IVXLCDM\d]+)?\s*$',first,re.M|re.I) and not re.search(r'^\s*LAMPIRAN(?:\s+[IVXLCDM\d]+)?\s*$',current,re.M|re.I):
                supported.append({'heading_page':header,'page':page,'independent_heading_presence_and_absence':True})
        return {'selected_prefix_pages':n,'profile_candidates':len(candidates),'independent_heading_scope_matches':supported,'legal_membership':'NOT_ESTABLISHED'}
    finally:p.unlink(missing_ok=True)
# A separate official municipal edition, not a bypass of the BPK refusal.
# Treat new bytes as a distinct observed source, not the pinned BPK edition.
sources.append(('APBD-CHANGE3-JDIH','https://jdih.jogjakota.go.id/asset/naskah/2026pw3405012.pdf',None,[561]+list(range(42,65))+list(range(574,598))))
sources.append(('BANTUL-LRA-2024','https://dkukmpp.bantulkab.go.id/storage/dkukmpp/document/190/LRA-2024.pdf','F90840438C9A6ED71BA3AB2FDBEC53B6E5ABD02D660416FC331D6BB327AA3B29',[1]))
intervals={'jumlah pendapatan asli daerah':['retribusi daerah','lain-lain pad yang sah'],
           'jumlah belanja operasi':['belanja pegawai','belanja barang dan jasa','belanja hibah'],
           'jumlah belanja modal':['belanja modal peralatan dan mesin','belanja modal gedung dan bangunan']}
for name,url,pin,pages in sources:
    p=root/(name+'.pdf')
    out={'source_id':name,'source_sha256_expected':pin,'state':'EXTERNAL_SOURCE_HOLD','numeric_admission':0,'production_admission':'DENIED'}
    try:
        r=subprocess.run(['curl','--fail','--silent','--show-error','--proto','=https','--connect-timeout','10','--max-time','60','--max-filesize','20971520','-o',str(p),'--write-out','%{http_code}',url],capture_output=True,timeout=70)
        out['http']=r.stdout.decode(errors='replace')
        if r.returncode or not p.is_file():raise ValueError('EXTERNAL_SOURCE_HOLD')
        actual=sha(p);out['source_sha256_observed']=actual
        if pin is not None and actual!=pin:raise ValueError('SOURCE_PIN_HOLD')
        if pin is None:
            pin=actual;out['pin_basis']='DISTINCT_OFFICIAL_LRA_OBSERVED_BYTES' if name=='BANTUL-LRA-2024' else 'EXACT_BPK_OWNER_BYTE_PIN_MATCH_VIA_OFFICIAL_MUNICIPAL_PUBLICATION' if pin=='4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA' else 'DISTINCT_OFFICIAL_MUNICIPAL_OBSERVED_BYTES_NOT_BPK_IDENTITY'
        out['state']='PINNED_SOURCE_OBSERVED' if 'pin_basis' not in out or out['pin_basis'].startswith('EXACT_BPK') else 'DISTINCT_OFFICIAL_SOURCE_OBSERVED'
        with fitz.open(p) as d,pdfplumber.open(p) as pdf:
            out['physical_pages']=len(d)
            if name=='APBD-CHANGE3-JDIH' and pin!='4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA':pages=list(range(1,min(12,len(d))+1));out['selected_scope']='INDEPENDENT_FIRST_PAGES_NOT_BPK_PAGE_REFERENCE'
            for label,fn in [('subtotal',lambda:selected_subtotals(p,pin,d,pdf,pages,intervals if name=='BANTUL-LRA-2024' else None)),('annex',lambda:annex(p,pin,d))]+([('layout_scope',lambda:exact_layout_scope(d,pdf,list(range(95,113)) if name=='RENSTRA' else pages))] if name in ('RENSTRA','RENJA','BANTUL-LRA-2024') else [])+([('fiscal',lambda:fiscal(p,pin,d)),('split_amount_window',lambda:split_amount_scope(p,pin,d)),('split_amount_feature_first',lambda:split_amount_feature_first(p,pin,d))] if pin=='4E5194E6987468E30406911B277BACCA73506B3BF93BE413C0C19784AE3825EA' else [])+([('split_integer_renja',lambda:split_integer_renja_review(p,pin,d))] if name=='RENJA' else []):
                try:
                    v=fn()
                    out[label]={'exact_selected_checks':v[0],'holds':v[1],'tables_examined':v[2],'rejection_counts':v[3]} if label=='subtotal' else v
                except (ValueError,KeyError,IndexError,RuntimeError,subprocess.TimeoutExpired) as e:out[label]={'state':'METHOD_SCOPE_HOLD','reason':str(e)[:160]}
        if sha(p)!=pin:raise ValueError('SOURCE_DRIFT_HOLD')
    except (ValueError,OSError,RuntimeError,subprocess.TimeoutExpired) as e:out['state']='ACQUISITION_OR_SCOPE_HOLD';out['reason']=str(e)[:160]
    finally:
        p.unlink(missing_ok=True)
        print('PI_REAL_STRUCTURAL_PDF_REVIEW='+json.dumps(out,ensure_ascii=False),flush=True)
