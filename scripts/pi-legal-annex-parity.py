"""Compare selected OPD PDF pages with legally published annexes.
Exact normalized page text under two parsers is evidence of selected-page parity,
never proof of whole-document equivalence, signature validity, or measurement scope."""
import hashlib,json,re,subprocess,sys,time
from pathlib import Path
import fitz,pdfplumber
root=Path(sys.argv[1])
cases=[
 ("RENJA-2026","https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf","4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901",[1,3,50,58,81],"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","42","2026"),
 ("RENSTRA-2025-2029","https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD",[1,81,101,112],"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf","47","2025")]
def digest(p):
    with p.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def norm(s):return " ".join((s or "").split())
def text_hash(s):return hashlib.sha256(norm(s).encode()).hexdigest().upper()
def page_text_state(a,b):
    a,b=norm(a),norm(b)
    if a==b:return "BOTH_TEXT_EMPTY" if not a else "EXACT_NONEMPTY_TEXT"
    return "TEXT_MISMATCH"
def acquire(url,path,cap):
    r=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","120","--max-filesize",str(cap),"-o",str(path),url],capture_output=True,timeout=130)
    if r.returncode or not path.is_file() or path.stat().st_size>cap:raise ValueError("BOUNDED_SOURCE_ACQUISITION_HOLD_CURL_"+str(r.returncode)+"_"+r.stderr.decode(errors="replace")[:110])
def native_text(p):return p.get_text("text",sort=True)
indicator=re.compile(r"jumlah masyarakat,?\s+kelompok masyarakat(?:\s+atau\s+(?:para\s+)?pihak\s+lainnya)?\s+yang terlibat aktif dalam kegiatan pengelolaan sampah berbasis masyarakat",re.I)
def selected_definition_annex_parity(original,legal,pin,legal_pin):
    """Revalidate the existing independently observed definition/formula cells
    against the pinned published annex. Selected scope only; no legal admission."""
    receipt=json.loads(Path("qualification/legal-annex-20261214/yogyakarta-indicator-definition-formula-receipt.json").read_text(encoding="utf-8"))
    out={"state":"SELECTED_DEFINITION_ANNEX_HOLD","original_page":123,"legal_page":1412,
         "observations":[],"indicator_identity":"NOT_ESTABLISHED","measurement_applicability":"NOT_ESTABLISHED",
         "legal_adoption":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"}
    if receipt.get("source_sha256")!=pin or receipt.get("page")!=123 or receipt.get("physical_pages")!=124:
        return out
    if legal_pin!="10FF7F1CF7353B3CF6BDABB9AA3C1BCE62639720DA894877601C2C988010F224":
        return out
    with fitz.open(original) as a,fitz.open(legal) as b,pdfplumber.open(original) as ar,pdfplumber.open(legal) as br:
        if len(a)!=124 or len(b)<1412:return out
        ap,bp=a[122],b[1411]
        aq,bq=ar.pages[122],br.pages[1411]
        if ap.rotation or bp.rotation or abs(aq.width-bq.width)>1 or abs(aq.height-bq.height)>1:return out
        def exact_cells(page,reference):
            result=[]
            for nt in page.find_tables().tables[:12]:
                tables=[t for t in reference.find_tables()[:12] if max(abs(x-y) for x,y in zip(nt.bbox,t.bbox))<=2]
                if len(tables)!=1:continue
                rt=tables[0];nr=nt.extract();rr=rt.extract()
                if len(nr)!=len(rr) or len(rr)>200:continue
                for i,row in enumerate(rr):
                    if len(row)!=len(nr[i]) or len(row)>100:continue
                    for j,v in enumerate(row):
                        value=norm(v)
                        if not value or value!=norm(nr[i][j]):continue
                        x=nt.rows[i].cells[j];y=rt.rows[i].cells[j]
                        if x is None or y is None or max(abs(u-w) for u,w in zip(x,y))>2:continue
                        result.append((i+1,j+1,list(y),text_hash(value)))
            return result
        left=exact_cells(ap,aq);right=exact_cells(bp,bq)
        for observation in receipt.get("observations",[]):
            fields=[("indicator",observation["indicator"]),("definition",observation["definition"]),("formula",observation["formula"])]+[("header",h) for h in observation["headers"]]
            verified=[]
            for kind,cell in fields:
                if text_hash(cell["literal"])!=cell["literal_sha256"]:break
                def matches(c):
                    return c[0]==cell["row"] and c[1]==cell["column"] and c[3]==cell["literal_sha256"] and max(abs(x-y) for x,y in zip(c[2],cell["bbox"]))<=2
                l=[c for c in left if matches(c)];r=[c for c in right if matches(c)]
                if len(l)!=1 or len(r)!=1:break
                verified.append({"kind":kind,"row":cell["row"],"column":cell["column"],"literal_sha256":cell["literal_sha256"],"original_bbox":l[0][2],"legal_bbox":r[0][2]})
            out["observations"].append({"indicator_sha256":observation["indicator"]["literal_sha256"],"expected_cells":len(fields),"exact_cells":verified,"state":"EXACT_SELECTED_ANNEX_CELL_PARITY" if len(verified)==len(fields) else "CELL_PARITY_HOLD"})
        if out["observations"] and all(x["state"]=="EXACT_SELECTED_ANNEX_CELL_PARITY" for x in out["observations"]):
            out["state"]="EXACT_SELECTED_DEFINITION_FORMULA_ANNEX_PARITY"
    return out

def selected_indicator_rows(page,reference):
    """Literal selected row candidates, with geometry; no inherited code/year."""
    results=[]
    for nt in page.find_tables().tables[:12]:
        matches=[t for t in reference.find_tables()[:12] if max(abs(a-b) for a,b in zip(nt.bbox,t.bbox))<=2]
        if len(matches)!=1:continue
        rt=matches[0];a=nt.extract();b=rt.extract()
        if len(a)!=len(b) or len(a)>200:continue
        for i,row in enumerate(b):
            if len(row)!=len(a[i]) or len(row)>100:continue
            for j,label in enumerate(row):
                label=norm(label)
                if not indicator.search(label) or norm(a[i][j])!=label:continue
                box=rt.rows[i].cells[j];nbox=nt.rows[i].cells[j]
                if box is None or nbox is None or max(abs(x-y) for x,y in zip(box,nbox))>2:continue
                cells=[]
                for k,v in enumerate(row):
                    v=norm(v)
                    if not v or norm(a[i][k])!=v:continue
                    rb=rt.rows[i].cells[k];nb=nt.rows[i].cells[k]
                    if rb is None or nb is None or max(abs(x-y) for x,y in zip(rb,nb))>2:continue
                    cells.append({"column":k+1,"literal":v[:300],"literal_sha256":text_hash(v),"bbox":list(rb)})
                results.append({"row":i+1,"indicator_column":j+1,"indicator":label,"exact_observed_cells":cells,"code_year_binding":"NOT_ESTABLISHED","numeric_admission":0})
    return results

def selected_column_edge_review(page,reference,xs):
    """Compare physical vertical strokes independently of reconstructed rows.
    Require actual drawn segments on both sides and overlapping vertical extent.
    This is a column geometry supplement, not an inferred header assignment."""
    def merge(intervals):
        out=[]
        for lo,hi in sorted(intervals):
            if hi-lo<1:continue
            if out and lo<=out[-1][1]+1:out[-1][1]=max(out[-1][1],hi)
            else:out.append([lo,hi])
        return out
    native={x:[] for x in xs};independent={x:[] for x in xs}
    def add(dst,x0,y0,x1,y1):
        if abs(x0-x1)>0.75:return
        for x in xs:
            if abs((x0+x1)/2-x)<=1:dst[x].append((min(y0,y1),max(y0,y1)))
    native_shapes={"stroked":0,"thin_filled_rectangle":0,"thin_filled_path":0}
    for d in page.get_drawings():
        mode=d.get("type")
        if mode not in ("s","fs","f"):continue
        # Spreadsheet PDF writers frequently draw rules as narrow filled
        # rectangles rather than stroked lines. Do not accept broad fills.
        if mode in ("f","fs") and d.get("fill") is not None and d.get("fill_opacity",1)>0:
            rect=d["rect"]
            if 0<rect.width<=2 and rect.height>=1:
                # Restrict to linear / rectangular paths, excluding curves.
                if d["items"] and all(item[0] in ("l","re","qu") for item in d["items"]):
                    center=(rect.x0+rect.x1)/2
                    add(native,center,rect.y0,center,rect.y1)
                    native_shapes["thin_filled_path"]+=1
            for item in d["items"]:
                if item[0]!="re":continue
                rect=item[1]
                if 0<rect.width<=2 and rect.height>=1:
                    center=(rect.x0+rect.x1)/2
                    add(native,center,rect.y0,center,rect.y1)
                    native_shapes["thin_filled_rectangle"]+=1
        if mode not in ("s","fs"):continue
        if d.get("stroke_opacity",1)<=0:continue
        for item in d["items"]:
            if item[0]=="l":
                a,b=item[1:3];add(native,a.x,a.y,b.x,b.y)
                native_shapes["stroked"]+=1
            elif item[0]=="re":
                r=item[1];add(native,r.x0,r.y0,r.x0,r.y1);add(native,r.x1,r.y0,r.x1,r.y1)
                native_shapes["stroked"]+=1
    for e in reference.edges:
        if e.get("orientation")=="v":add(independent,e["x0"],e["top"],e["x1"],e["bottom"])
    def overlap(a,b):
        return merge([(max(x[0],y[0]),min(x[1],y[1])) for x in a for y in b if min(x[1],y[1])>max(x[0],y[0])])
    sides=[overlap(merge(native[x]),merge(independent[x])) for x in xs]
    common=overlap(*sides);height=sum(b-a for a,b in common)
    return {"state":"DUAL_PARSER_SELECTED_AXIS_STROKE_CANDIDATE" if height>=100 else "AXIS_STROKE_HOLD",
        "x_positions":list(xs),"common_y_intervals":common,"common_vertical_extent":round(height,3),
        "native_intervals":[merge(native[x]) for x in xs],"independent_intervals":[merge(independent[x]) for x in xs],
        "native_shape_counts":native_shapes,
        "header_binding":"NOT_ESTABLISHED"}
    
def independent_selected_cell_parity(native_tables,reference_tables):
    """Compare uniquely overlapping rectangles even when whole-table row
    partitions differ. Preserve unmatched and ambiguous cells explicitly."""
    out={"native_tables":len(native_tables),"reference_tables":len(reference_tables),
         "reference_cells":0,"exact_geometry_and_literal":0,"geometry_only":0,
         "unmatched":0,"ambiguous":0,"selected_target_column":[]}
    native=[]
    for ti,t in enumerate(native_tables,1):
        rows=t.extract()
        if not rows or len(rows)>200:continue
        for ri,row in enumerate(rows):
            for ci,v in enumerate(row):
                box=t.rows[ri].cells[ci]
                if box is not None:native.append((box,norm(v),ti,ri+1,ci+1))
    if len(native)>12000:return out|{"state":"CELL_SCOPE_LIMIT_HOLD"}
    for ti,t in enumerate(reference_tables,1):
        rows=t.extract()
        if not rows or len(rows)>200:continue
        for ri,row in enumerate(rows):
            for ci,v in enumerate(row):
                box=t.rows[ri].cells[ci]
                if box is None:continue
                out["reference_cells"]+=1
                if out["reference_cells"]*max(1,len(native))>12000000:return out|{"state":"LOOKUP_LIMIT_HOLD"}
                matches=[n for n in native if max(abs(x-y) for x,y in zip(n[0],box))<=1.5]
                if not matches:out["unmatched"]+=1;continue
                if len(matches)!=1:out["ambiguous"]+=1;continue
                nb,nv,nt,nr,nc=matches[0];literal=norm(v)
                if nv!=literal:out["geometry_only"]+=1;continue
                out["exact_geometry_and_literal"]+=1
                if abs(box[0]-440.2597345)<=1 and abs(box[2]-483.95975775)<=1 and literal:
                    out["selected_target_column"].append({"reference_table":ti,"reference_row":ri+1,"reference_column":ci+1,
                        "native_table":nt,"native_row":nr,"native_column":nc,"bbox":list(box),
                        "literal_sha256":hashlib.sha256(literal.encode()).hexdigest().upper()})
    out["state"]="SELECTED_CELL_PARITY_REVIEW_REQUIRED"
    return out

def filled_rule_grid_review(page,reference):
    """Test the shared native worker rule supplement against independent table
    detection. Keep default reconstruction unchanged, no semantic promotion."""
    from importlib import util
    spec=util.spec_from_file_location("native_grid",Path(__file__).resolve().parents[1]/"laravel/scripts/pi-pdf-native-grid-candidate.py")
    mod=util.module_from_spec(spec);spec.loader.exec_module(mod)
    lines=mod.filled_rule_segments(page)
    out={"state":"NO_EXACT_SELECTED_FILLED_RULE_TABLE","filled_rule_segments":len(lines),"tables":[],"numeric_admission":0,"production_admission":"DENIED"}
    if not lines:return out
    try:
        tables=page.find_tables(add_lines=lines).tables[:12]
        refs=reference.find_tables()[:12]
        out["default_supplement_cell_parity"]=independent_selected_cell_parity(tables,refs)
        # Explicit line-only candidate; compare local cell geometry without
        # assuming the complete row/column partition is identical.
        strict=page.find_tables(strategy="lines_strict",add_lines=lines).tables[:12]
        out["strict_supplement_cell_parity"]=independent_selected_cell_parity(strict,refs)
        for t in tables:
            matching=[r for r in refs if max(abs(a-b) for a,b in zip(t.bbox,r.bbox))<=2]
            if len(matching)!=1:continue
            rt=matching[0];a=t.extract();b=rt.extract()
            if not a or len(a)!=len(b) or len(a)>200 or any(len(x)!=len(y) for x,y in zip(a,b)):continue
            exact=0;physical=0;differences=0
            for i,row in enumerate(a):
                for j,v in enumerate(row):
                    nb=t.rows[i].cells[j];rb=rt.rows[i].cells[j]
                    if nb is None and rb is None:continue
                    physical+=1
                    if nb is None or rb is None or max(abs(x-y) for x,y in zip(nb,rb))>2 or norm(v)!=norm(b[i][j]):
                        differences+=1;continue
                    exact+=1
            out["tables"].append({"bbox":list(rt.bbox),"rows":len(b),"exact_physical_cells":exact,"physical_cells":physical,"differences":differences})
        if any(t["physical_cells"]>0 and t["differences"]==0 for t in out["tables"]):out["state"]="EXACT_SELECTED_FILLED_RULE_TABLE_MATCH"
    except (ValueError,RuntimeError,IndexError) as e:out["reason"]=str(e)[:160]
    return out

def selected_adjacent_code_scope(page,reference):
    """Review the physical code/label row and following indicator row.
    Blank cells and an adjacent row do not establish semantic identity."""
    out={"page":2027,"state":"ADJACENT_CODE_SCOPE_HOLD","rows":[],"code_row":9,"indicator_row":10,
         "code_binding":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"}
    pairs=[]
    for rt in reference.find_tables()[:12]:
        rs=rt.extract()
        if len(rs)<11 or len(rs)>200 or len(rs[9])<21 or norm(rs[9][11])!="27 Kelompok":continue
        native=[t for t in page.find_tables().tables[:12] if max(abs(a-b) for a,b in zip(t.bbox,rt.bbox))<=2]
        if len(native)!=1:continue
        nt=native[0];ns=nt.extract()
        if len(ns)!=len(rs) or any(len(x)!=len(y) for x,y in zip(ns,rs)):continue
        pairs.append((rt,nt,rs,ns))
    if len(pairs)!=1:return out
    rt,nt,rs,ns=pairs[0]
    for i in [7,8,9,10]:
        row={"row":i+1,"cells":[],"unmatched":[],"missing_slots":[]}
        for j in range(len(rs[i])):
            rb=rt.rows[i].cells[j];nb=nt.rows[i].cells[j]
            if rb is None and nb is None:
                row["missing_slots"].append(j+1);continue
            v=norm(rs[i][j])
            if rb is None or nb is None or max(abs(x-y) for x,y in zip(rb,nb))>2 or norm(ns[i][j])!=v:
                row["unmatched"].append(j+1);continue
            row["cells"].append({"column":j+1,"bbox":list(rb),"literal":v,"literal_sha256":text_hash(v)})
        out["rows"].append(row)
    def cell(row,col):
        return next((c for c in out["rows"][row-8]["cells"] if c["column"]==col),None)
    code=[cell(9,j) for j in range(2,7)]
    target=cell(10,12);indicator=cell(10,8)
    if not all(code) or not target or not indicator or [c["literal"] for c in code]!=["2","11","11","2.01","0004"]:return out
    prefix=[cell(10,j) for j in range(2,7)]
    # Record actual physical row boundary and all intervening slots. Require
    # two independent observations of blank prefix cells or explicitly
    # missing merged slots; never silently propagate a code over a boundary.
    out["boundary"]={"code_bottom":code[-1]["bbox"][3],"indicator_top":indicator["bbox"][1],
        "target_top":target["bbox"][1],"code_to_indicator_gap":indicator["bbox"][1]-code[-1]["bbox"][3],
        "following_prefix_slots":[{"column":j,"state":"EXACT_BLANK_CELL" if c and not c["literal"] else "EXACT_NONEMPTY_CELL" if c else "MISSING_OR_UNMATCHED_SLOT"} for j,c in zip(range(2,7),prefix)],
        "physical_merged_code_span":"NOT_ESTABLISHED"}
    if any(r["unmatched"] for r in out["rows"]):return out
    out["state"]="EXACT_SELECTED_ADJACENT_ROWS_REVIEW_REQUIRED"
    return out

def selected_legal_target_geometry(doc,ref):
    """Explicit physical column continuation and adjacent split-code scope.
    Selected evidence only; identical axes are not semantic or legal identity."""
    out={"state":"SELECTED_CONTIGUOUS_COLUMN_REVIEW_REQUIRED","pages":[],"code_cells":[],"code_candidate":None,
         "header_year_role":None,"target_literal":None,"physical_column_continuation":"NOT_ESTABLISHED",
         "numeric_admission":0,"production_admission":"DENIED","semantic_identity":"NOT_ESTABLISHED"}
    target_x=(440.2597345,483.95975775)
    def column_match(box):
        return box is not None and abs(box[0]-target_x[0])<=1 and abs(box[2]-target_x[1])<=1
    for n in range(2019,2028):
        p=doc[n-1];rp=ref.pages[n-1]
        try:
            tables=[]
            for rt in rp.find_tables()[:12]:
                rs=rt.extract()
                if not rs or len(rs)>200:continue
                selected=[(i,j,box) for i,row in enumerate(rt.rows) for j,box in enumerate(row.cells) if column_match(box)]
                if not selected:continue
                ntables=[t for t in p.find_tables().tables[:12] if max(abs(a-b) for a,b in zip(t.bbox,rt.bbox))<=2]
                if len(ntables)!=1:continue
                nt=ntables[0];native=nt.extract()
                if len(native)!=len(rs):continue
                matches=[]
                for i,j,box in selected:
                    if i>=len(native) or j>=len(native[i]) or j>=len(rs[i]):continue
                    nb=nt.rows[i].cells[j]
                    if nb is None or max(abs(a-b) for a,b in zip(nb,box))>2:continue
                    literal=norm(rs[i][j])
                    if not literal or norm(native[i][j])!=literal:continue
                    matches.append({"row":i+1,"column":j+1,"literal":literal,"bbox":list(box)})
                if matches:tables.append((rt,nt,rs,native,matches))
            if len(tables)!=1:
                out["pages"].append({"page":n,"state":"TABLE_SCOPE_HOLD","candidates":len(tables),"independent_axis_review":selected_column_edge_review(p,rp,target_x),"filled_rule_grid_review":filled_rule_grid_review(p,rp)});continue
            rt,nt,rs,native,matches=tables[0]
            cols=sorted({x["column"] for x in matches})
            out["pages"].append({"page":n,"state":"EXACT_SELECTED_COLUMN_CELLS","columns":cols,"exact_cells":len(matches),"table_bbox":list(rt.bbox)})
            if n==2019:
                header=[x for x in matches if x["literal"]=="Target 2026"]
                if len(header)==1:out["header_year_role"]={"page":n,**header[0]}
            if n==2027:
                out["adjacent_code_scope"]=selected_adjacent_code_scope(p,rp)
                target=[x for x in matches if x["literal"]=="27 Kelompok" and x["row"]==10]
                if len(target)==1:out["target_literal"]={"page":n,**target[0]}
                # Code fragments are physically immediately above the known
                # indicator row in the split-row layout. Do not search other rows.
                for i in [8,9]:
                    if i>=len(rs) or len(rs[i])!=len(native[i]):continue
                    values=[];pins=[]
                    for j in range(min(7,len(rs[i]))):
                        literal=norm(rs[i][j])
                        if not re.fullmatch(r"\d+(?:\.\d+)*",literal) or norm(native[i][j])!=literal:continue
                        rb=rt.rows[i].cells[j];nb=nt.rows[i].cells[j]
                        if rb is None or nb is None or max(abs(x-y) for x,y in zip(rb,nb))>2:continue
                        values.append(literal);pins.append({"page":n,"row":i+1,"column":j+1,"literal":literal,"bbox":list(rb)})
                    out["code_cells"].extend(pins)
                    if values==["2","11","11","2.01","0004"]:out["code_candidate"]={"literal":"2.11.11.2.01.0004","references":pins,"binding":"ADJACENT_ROW_REVIEW_REQUIRED"}
        finally:rp.close()
    if len(out["pages"])==9 and all(x["state"]=="EXACT_SELECTED_COLUMN_CELLS" and x["columns"]==[12] for x in out["pages"]) and out["header_year_role"] and out["target_literal"]:
        out["physical_column_continuation"]="EXACT_SELECTED_AXIS_AND_COLUMN_OBSERVATIONS_ALL_NINE_PAGES"
    return out

def selected_legal_target_lineage(doc,ref):
    """Exact selected cells, explicit preceding header candidates, no inferred binding."""
    out={"state":"SELECTED_LEGAL_TARGET_COMPONENT_REVIEW","target_page":2027,"target_row":10,"target_column":12,
         "header_scope":"PRECEDING_CONTIGUOUS_PHYSICAL_PAGES_ONLY","references":[],"code_year_binding":"NOT_ESTABLISHED",
         "numeric_admission":0,"production_admission":"DENIED"}
    for n in range(2019,2028):
        page=doc[n-1];rp=ref.pages[n-1]
        tables=rp.find_tables()[:12]
        for ti,rt in enumerate(tables,1):
            rows=rt.extract()
            if len(rows)>200:continue
            for ri,row in enumerate(rows):
                for ci,v in enumerate(row[:100]):
                    v=norm(v)
                    if not v:continue
                    if n==2027 and ri==9:
                        kind="TARGET_ROW_CELL"
                    elif ri<5 and (re.search(r"\b2026\b|target|indikator|kode|pagu|prakiraan",v,re.I)):
                        kind="HEADER_LITERAL"
                    else:continue
                    box=rt.rows[ri].cells[ci]
                    if box is None or len(v)>500:continue
                    native=norm(page.get_textbox(fitz.Rect(box)))
                    if native!=v:continue
                    out["references"].append({"kind":kind,"page":n,"table":ti,"row":ri+1,"column":ci+1,
                        "literal":v,"bbox":list(box),"literal_sha256":text_hash(v),"basis":"REFERENCE_CELL_NATIVE_TEXT_PARITY"})
                    if len(out["references"])>=160:
                        out["truncated"]=True;rp.close();return out
        rp.close()
    out["truncated"]=False
    return out

def indicator_reference_cells(page,reference):
    """Reference-cell native text check when table shapes differ.
    Does not assert independently discovered geometry, row binding, or code."""
    out=[]
    for ti,table in enumerate(reference.find_tables()[:12],1):
        rows=table.extract()
        for ri,row in enumerate(rows[:200]):
            for ci,label in enumerate(row[:100]):
                label=norm(label)
                if not indicator.search(label):continue
                box=table.rows[ri].cells[ci]
                if box is None:continue
                observed=norm(page.get_textbox(fitz.Rect(box)))
                out.append({"table":ti,"row":ri+1,"column":ci+1,"reference_bbox":list(box),"reference_literal":label,"native_literal":observed[:500],"exact_normalized_text":observed==label,"independent_grid_discovery":False,"row_binding":"NOT_ESTABLISHED","numeric_admission":0})
                if len(out)>=16:return out
    return out

for name,url,pin,pages,legal_url,number,year in cases:
    original=root/(name+"-opd.pdf");legal=root/(name+"-legal.pdf")
    out={"case":name,"original_url":url,"legal_url":legal_url,"state":"ACQUISITION_HOLD","whole_document_identity":"NOT_ESTABLISHED","legal_signature":"NOT_VERIFIED","measurement_scope":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"}
    try:
        acquire(url,original,20*1024*1024)
        if digest(original)!=pin:raise ValueError("OPD_SOURCE_PIN_HOLD")
        out["original_sha256"]=pin
        acquire(legal_url,legal,160*1024*1024)
        legal_pin=digest(legal);out["legal_sha256"]=legal_pin;out["legal_bytes"]=legal.stat().st_size
        legal_pins={"RENSTRA-2025-2029":"10FF7F1CF7353B3CF6BDABB9AA3C1BCE62639720DA894877601C2C988010F224","RENJA-2026":"6594EF5EDC6B439DAC4A5D19735F9B34E911980C5AA33C6B2F5EC7BE85E5938F"}
        if legal_pin!=legal_pins[name]:raise ValueError("LEGAL_SOURCE_PIN_DRIFT_HOLD")
        with fitz.open(original) as d,fitz.open(legal) as ld:
            if not 1<=len(ld)<=12000:raise ValueError("LEGAL_PAGE_SCOPE_HOLD")
            out["legal_physical_pages"]=len(ld)
            title=" ".join(ld[0].get_text().split())
            if not re.search(r"\bNOMOR\s+"+number+r"\s+TAHUN\s+2025\b",title,re.I):raise ValueError("LEGAL_HEADER_LITERAL_HOLD")
            target={i:text_hash(native_text(d[i-1])) for i in pages}
            if len(set(target.values()))!=len(target):raise ValueError("OPD_PAGE_FINGERPRINT_AMBIGUOUS")
            reverse={v:k for k,v in target.items()};hits={i:[] for i in pages};scanned=0;started=time.monotonic();indicator_pages=[];cover_pages=[]
            for i,p in enumerate(ld):
                if time.monotonic()-started>150:break
                literal=native_text(p);h=text_hash(literal);scanned+=1
                if h in reverse:hits[reverse[h]].append(i+1)
                if name=="RENJA-2026":
                    normalized=norm(literal)
                    if indicator.search(normalized) and len(indicator_pages)<80:indicator_pages.append(i+1)
                    if len(normalized)<700 and re.search(r"\bDINAS LINGKUNGAN HIDUP(?: KOTA YOGYAKARTA)?\b",normalized,re.I) and re.search(r"\b(?:RENJA|RENCANA KERJA)\b",normalized,re.I) and "2026" in normalized and len(cover_pages)<20:cover_pages.append(i+1)
            out.update(pages_screened=scanned,complete_scan=scanned==len(ld),native_page_candidates=hits)
        if name=="RENJA-2026":
            out["legal_indicator_discovery"]={"literal_candidate_pages":indicator_pages,"cover_candidate_pages":cover_pages,"complete_scan":out["complete_scan"],"selected_rows":[],"artifact_identity":"NOT_ESTABLISHED"}
            with fitz.open(legal) as ld,pdfplumber.open(legal) as ref:
                for n in indicator_pages[:24]:
                    if ld[n-1].rotation:continue
                    rp=ref.pages[n-1]
                    if not indicator.search(norm(rp.extract_text())):rp.close();continue
                    rows=selected_indicator_rows(ld[n-1],rp)
                    for row in rows:out["legal_indicator_discovery"]["selected_rows"].append({"legal_page":n,**row})
                    rp.close()
                out["legal_indicator_discovery"]["row_pages_checked"]=min(24,len(indicator_pages))
                out["legal_target_lineage"]=selected_legal_target_lineage(ld,ref)
                out["legal_target_geometry"]=selected_legal_target_geometry(ld,ref)
                # Sorted page text can interleave adjacent columns. Nominate
                # possible pages using unordered literal terms, then qualify
                # only exact dual-parser cells in their original coordinates.
                nominated=[];anchors=[]
                scoped=sorted({n for c in cover_pages for n in range(c,min(c+95,len(ld))+1)})
                for n in scoped:
                    text=norm(ld[n-1].get_text("text")).casefold()
                    if all(t in text for t in ("sampah","berbasis","masyarakat")) or re.search(r"2[.\s]+11[.\s]+11[.\s]+2[.\s]+01[.\s]+0004",text):
                        nominated.append(n)
                    if n in cover_pages:
                        p=ref.pages[n-1];other=norm(p.extract_text());p.close()
                        anchors.append({"page":n,"native_literal":text[:700],"independent_literal":other[:700]})
                out["legal_indicator_discovery"].update(cover_literal_anchors=anchors,scoped_pages_examined=len(scoped),unordered_candidate_pages=nominated,unordered_selected_rows=[],reference_cell_review=[])
                for n in nominated[:24]:
                    if ld[n-1].rotation:continue
                    rp=ref.pages[n-1]
                    for row in selected_indicator_rows(ld[n-1],rp):
                        out["legal_indicator_discovery"]["unordered_selected_rows"].append({"legal_page":n,**row})
                    for row in indicator_reference_cells(ld[n-1],rp):
                        out["legal_indicator_discovery"]["reference_cell_review"].append({"legal_page":n,**row})
                    rp.close()

        confirmed=[]
        if name=="RENSTRA-2025-2029" and out["complete_scan"] and all(len(hits[n])==1 and hits[n][0]-n==1289 for n in pages):
            with fitz.open(original) as d,fitz.open(legal) as ld:
                count=len(d);pairs=[];empty=[];different=[]
                if count==124 and 1289+count<=len(ld):
                    for n in range(1,count+1):
                        a=native_text(d[n-1]);b=native_text(ld[n+1288]);state=page_text_state(a,b)
                        if state=="EXACT_NONEMPTY_TEXT":pairs.append(n)
                        elif state=="BOTH_TEXT_EMPTY":empty.append(n)
                        else:different.append({"page":n,"opd_text_sha256":text_hash(a),"legal_text_sha256":text_hash(b),"opd_chars":len(norm(a)),"legal_chars":len(norm(b))})
                    out["contiguous_annex_native_text_review"]={"pages_examined":count,"exact_nonempty_pages":len(pairs),"both_text_empty_pages":empty,"mismatch_pages":[x["page"] for x in different],"mismatch_details":different,"offset":1289,"whole_document_identity":"NOT_ESTABLISHED"}
        with pdfplumber.open(original) as d,pdfplumber.open(legal) as ld:
            for n,targets in hits.items():
                if len(targets)!=1:continue
                a=d.pages[n-1];b=ld.pages[targets[0]-1]
                h1=text_hash(a.extract_text());h2=text_hash(b.extract_text())
                if h1==h2 and h1!=text_hash("") and abs(a.width-b.width)<=1 and abs(a.height-b.height)<=1:
                    confirmed.append({"opd_page":n,"legal_page":targets[0],"native_text_sha256":target[n],"independent_text_sha256":h1,"state":"EXACT_SELECTED_DUAL_PARSER_PAGE_TEXT_PARITY"})
                # Release page caches for this bounded query.
                a.close();b.close()
            # Full interval verification is separately bounded and only
            # follows an exact consistent offset, never a fuzzy page match.
            interval=out.get("contiguous_annex_native_text_review")
            if interval:
                matched=[];mismatched=[];empty=[];examined=0;started=time.monotonic()
                for n in range(1,interval["pages_examined"]+1):
                    if time.monotonic()-started>120:break
                    a=d.pages[n-1];b=ld.pages[n+interval["offset"]-1]
                    at=a.extract_text();bt=b.extract_text();h1=text_hash(at);h2=text_hash(bt)
                    state=page_text_state(at,bt);examined+=1
                    if state=="EXACT_NONEMPTY_TEXT" and abs(a.width-b.width)<=1 and abs(a.height-b.height)<=1:
                        matched.append({"opd_page":n,"legal_page":n+interval["offset"],"independent_text_sha256":h1})
                    elif state=="BOTH_TEXT_EMPTY" and abs(a.width-b.width)<=1 and abs(a.height-b.height)<=1:empty.append(n)
                    else:mismatched.append(n)
                    a.close();b.close()
                out["contiguous_annex_independent_text_review"]={"pages_examined":examined,"expected_pages":interval["pages_examined"],"exact_nonempty_pages":len(matched),"both_text_empty_pages":empty,"mismatch_pages":mismatched,"complete_scope":examined==interval["pages_examined"],"references":matched,"scope":"NORMALIZED_TEXT_AND_PAGE_DIMENSIONS_ONLY","whole_document_identity":"NOT_ESTABLISHED","legal_signature":"NOT_VERIFIED"}
        if name=="RENSTRA-2025-2029" and out.get("contiguous_annex_native_text_review"):
            # Render only the two text-empty pages; pixel parity is not
            # byte identity, signature validation or an authorization claim.
            with fitz.open(original) as d,fitz.open(legal) as ld:
                visual=[]
                for n in out["contiguous_annex_native_text_review"].get("both_text_empty_pages",[])[:4]:
                    a=d[n-1].get_pixmap(matrix=fitz.Matrix(1.5,1.5),colorspace=fitz.csRGB,alpha=False)
                    b=ld[n+1288].get_pixmap(matrix=fitz.Matrix(1.5,1.5),colorspace=fitz.csRGB,alpha=False)
                    ah=hashlib.sha256(a.samples).hexdigest().upper();bh=hashlib.sha256(b.samples).hexdigest().upper()
                    visual.append({"opd_page":n,"legal_page":n+1289,"opd_dimensions":[a.width,a.height],"legal_dimensions":[b.width,b.height],"opd_raster_sha256":ah,"legal_raster_sha256":bh,"exact_rendered_pixels":a.width==b.width and a.height==b.height and ah==bh,"scope":"SINGLE_ENGINE_108_DPI_RGB_RENDER_ONLY"})
                out["text_empty_page_visual_review"]=visual
        if name=="RENSTRA-2025-2029":
            out["selected_definition_annex_parity"]=selected_definition_annex_parity(original,legal,pin,legal_pin)
        if digest(original)!=pin or digest(legal)!=legal_pin:raise ValueError("SOURCE_DRIFT_HOLD")
        out.update(state="SELECTED_ANNEX_PAGE_PARITY" if confirmed else "NO_EXACT_SELECTED_PAGE_PARITY",confirmed=confirmed)
    except (ValueError,OSError,RuntimeError,IndexError,subprocess.TimeoutExpired) as e:out["reason"]=str(e)[:160]
    finally:
        original.unlink(missing_ok=True);legal.unlink(missing_ok=True)
        print("PI_LEGAL_ANNEX_PARITY="+json.dumps(out),flush=True)
