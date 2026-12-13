"""Scoped text-alignment candidate qualification. No automatic table semantics."""
import importlib.util,json,sys,os
from pathlib import Path
import fitz,pdfplumber

spec=importlib.util.spec_from_file_location("native_grid",Path(__file__).resolve().parents[1]/"laravel/scripts/pi-pdf-native-grid-candidate.py")
mod=importlib.util.module_from_spec(spec);spec.loader.exec_module(mod)

def rows(table):
    grouped={}
    for c in table["cells"]:
        if c["words"]:
            grouped.setdefault(c["r"],[]).append((c["c"]," ".join(w["text"] for w in c["words"])))
    return [[v for _,v in sorted(items)] for _,items in sorted(grouped.items())]

def norm(x):return " ".join((x or "").split())
def reference_rows(t):
    return [[norm(x) for x in row if norm(x)] for row in t.extract() if any(norm(x) for x in row)]

def selected_cell_parity(table, page):
    """Independent native word observation inside reference-parser rectangles.
    This is a cell text check, NOT independent discovery of the grid."""
    refs=table.extract()
    words=page.get_text("words")
    if len(words)>50000 or len(table.cells)>10000 or len(words)*len(table.cells)>30000000:
        return {"state":"CELL_PARITY_BUDGET_HOLD"}
    if len(refs)!=len(table.rows) or any(len(row)!=len(refs[i]) for i,row in enumerate([r.cells for r in table.rows])):
        return {"state":"CELL_PARITY_SHAPE_HOLD"}
    records=[];ambiguous=0;assigned=set()
    for ri,row in enumerate(table.rows):
        for ci,box in enumerate(row.cells):
            if box is None:
                if norm(refs[ri][ci]):return {"state":"CELL_PARITY_MISSING_RECT_HOLD"}
                continue
            x0,y0,x1,y1=box
            inside=[]
            for wi,w in enumerate(words):
                x=(w[0]+w[2])/2;y=(w[1]+w[3])/2
                if not(x0<=x<x1 and y0<=y<y1):continue
                if wi in assigned:ambiguous+=1
                assigned.add(wi)
                inside.append(w)
            # Physical line/word order within the selected cell; no joining
            # across cells and no lexical rewriting except whitespace.
            inside.sort(key=lambda w:(w[5],w[6],w[7]))
            native=norm(" ".join(w[4] for w in inside))
            expected=norm(refs[ri][ci])
            if expected or native:
                records.append({"row":ri+1,"column":ci+1,"bbox":list(box),
                    "exact":native==expected,"native_word_count":len(inside),
                    "boundary_crossings":sum(w[0]<x0-1 or w[1]<y0-1 or w[2]>x1+1 or w[3]>y1+1 for w in inside)})
    matched=sum(x["exact"] for x in records)
    crossings=sum(x["boundary_crossings"] for x in records)
    return {"state":"REFERENCE_GRID_NATIVE_CELL_TEXT_PARITY" if records and matched==len(records) and not ambiguous and not crossings else "REFERENCE_GRID_CELL_TEXT_REVIEW_REQUIRED",
        "nonempty_cells":len(records),"exact_cells":matched,"ambiguous_words":ambiguous,
        "boundary_crossings":crossings,"independent_grid_discovery":False,"records":records[:200]}

def main():
    source=Path(sys.argv[1]);out=Path(sys.argv[2])
    # A second official source is admitted only against a previously observed
    # exact byte pin, not against a self-declared hash supplied by the PDF.
    pins={"RENSTRA":"836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD",
          "RENJA":"4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901",
          "PERWAL-37-2023":"61B52344D4B9DCA63EBFA817E02A77C1CCE73FA65A9ECB332C186DB31CD3D433"}
    source_id=os.environ.get("PI_BORDERLESS_SOURCE_ID","RENSTRA")
    if source_id not in pins:raise ValueError("BORDERLESS_SOURCE_ID_HOLD")
    pin=pins[source_id]
    if mod.sha(source)!=pin:raise ValueError("BORDERLESS_SOURCE_PIN_HOLD")
    sample=out.parent/"borderless-synthetic.pdf"
    expected=[["Name","Target","Unit"],["Alpha","100","kg"],["Beta","200","kg"],["Gamma","300","kg"]]
    with fitz.open() as d:
        p=d.new_page(width=600,height=300)
        for i,row in enumerate(expected):
            for x,v in zip([60,220,380],row):p.insert_text((x,60+22*i),v,fontsize=11)
        d.save(sample)
    sha=mod.sha(sample);fixture=mod.candidate(sample,1,sha,[40,40,550,155])
    assert fixture["schema"]=="PI_NATIVE_BORDERLESS_GRID_CANDIDATE_V1"
    assert len(fixture["tables"])==1
    assert rows(fixture["tables"][0])==expected,rows(fixture["tables"][0])
    gutters=mod.candidate(sample,1,sha,[40,40,550,155],True)
    assert gutters["strategy"]=="WHITESPACE_GUTTERS_ONLY"
    assert len(gutters["tables"])==1 and rows(gutters["tables"][0])==expected
    assert not gutters["tables"][0]["warnings"] and not gutters["replacement_authorized"] and gutters["numeric_admission"]==0

    for bad in [[-1,0,600,300],[0,0,0,300]]:
        try:mod.candidate(sample,1,sha,bad)
        except ValueError as e:assert str(e)=="BORDERLESS_CLIP_HOLD"
        else:raise AssertionError("invalid clip accepted")
    settings={"vertical_strategy":"text","horizontal_strategy":"text","min_words_vertical":3,"min_words_horizontal":2}
    with pdfplumber.open(sample) as p:
        tables=p.pages[0].crop((40,40,550,155)).find_tables(settings)
        assert len(tables)==1 and reference_rows(tables[0])==expected
        with fitz.open(sample) as native:
            control=selected_cell_parity(tables[0],native[0])
            assert control["exact_cells"]==12 and not control["independent_grid_discovery"]
    actual=[];attempts=[]
    # Independent text-table finder nominates bounded rectangles, without
    # asserting they really are tables. Preserve all failed attempts.
    with pdfplumber.open(source) as pdf,fitz.open(source) as doc:
        start=int(os.environ.get("PI_BORDERLESS_START_PAGE","1"))
        end=int(os.environ.get("PI_BORDERLESS_END_PAGE","20"))
        if not 1<=start<=end or end-start>39:raise ValueError("BORDERLESS_PAGE_SCOPE_HOLD")
        for n in range(start,min(end,len(pdf.pages))+1):
            p=pdf.pages[n-1];fp=doc[n-1]
            if fp.rotation!=0:continue
            for t in p.find_tables(settings)[:3]:
                if len(attempts)>=24:break
                ref=reference_rows(t)
                if len(ref)<3 or max(map(len,ref),default=0)<2:continue
                box=t.bbox
                # Rule absence is a measured diagnostic of extracted long
                # horizontal/vertical edges, not proof of visual appearance.
                long_rules=0
                for e in p.edges:
                    x0,top,x1,bottom=e["x0"],e["top"],e["x1"],e["bottom"]
                    if x1<box[0] or x0>box[2] or bottom<box[1] or top>box[3]:continue
                    if (abs(bottom-top)<=1 and x1-x0>=20) or (abs(x1-x0)<=1 and bottom-top>=20):long_rules+=1
                if long_rules:continue
                clip=[max(0,box[0]-2),max(0,box[1]-2),min(fp.rect.width,box[2]+2),min(fp.rect.height,box[3]+2)]
                attempt={"page":n,"clip":clip,"reference_rows":len(ref),"long_rule_edges":long_rules}
                try:
                    c=mod.candidate(source,n,pin,clip)
                    exact=[x for x in c["tables"] if rows(x)==ref]
                    # Compare ordered physical nonempty cells independently;
                    # do not treat flattened token equality as table parity.
                    diagnostics=[]
                    for x in c["tables"]:
                        nr=rows(x)
                        pairs=list(zip(nr,ref))
                        diagnostics.append({"native_rows":len(nr),"reference_rows":len(ref),
                            "native_nonempty_cells":sum(map(len,nr)),
                            "reference_nonempty_cells":sum(map(len,ref)),
                            "same_position_rows":sum(a==b for a,b in pairs),
                            "same_position_cells":sum(u==v for a,b in pairs for u,v in zip(a,b)),
                            "row_width_mismatches":sum(len(a)!=len(b) for a,b in pairs),
                            "boundary_warnings":len(x["warnings"]),
                            "ordered_word_stream_equal":" ".join(v for row in nr for v in row)==" ".join(v for row in ref for v in row)})
                    attempt["alignment_diagnostics"]=diagnostics
                    parity=selected_cell_parity(t,fp)
                    attempt["reference_grid_native_cell_review"]={k:v for k,v in parity.items() if k!="records"}
                    attempt["state"]="DUAL_TEXT_ALIGNMENT_EXACT_SELECTED_LITERAL_CANDIDATE" if len(exact)==1 else "INDEPENDENT_ALIGNMENT_REVIEW_REQUIRED"
                    if len(exact)==1:
                        actual.append(attempt|{"candidate_rows":len(rows(exact[0])),"reference_text_rows":ref,
                            "semantic_table_identity":"NOT_ESTABLISHED"})
                except ValueError as e:attempt["state"]="HOLD_"+str(e)
                try:
                    gutter=mod.candidate(source,n,pin,clip,True)
                    g=gutter["tables"][0]
                    attempt["gutter_review"]={"state":"GUTTER_EXACT_REFERENCE_LITERAL" if rows(g)==ref and not g["warnings"] else "GUTTER_REFERENCE_REVIEW_REQUIRED",
                        "rows":g["rows"],"columns":g["columns"],"warnings":len(g["warnings"])}
                except ValueError as e:attempt["gutter_review"]={"state":str(e)}
                attempts.append(attempt)
            if actual or len(attempts)>=24:break
    result={"state":"SCOPED_CANDIDATE_QUALIFICATION","source_id":source_id,"source_sha256":pin,"synthetic_exact_cells":12,
        "negative_controls":2,"actual_candidates":actual,"attempts":attempts,
        "actual_scope":{"start_page":start,"end_page":min(end,len(pdf.pages)),"maximum_attempts":24},"actual_table_semantics":"NOT_ESTABLISHED",
        "numeric_admission":0,"production_admission":"DENIED","replacement_authorized":False}
    out.write_text(json.dumps(result,ensure_ascii=False,indent=2),encoding="utf8")
    print("PI_BORDERLESS_GRID_REVIEW="+json.dumps({k:v for k,v in result.items() if k!="actual_candidates"}|{"actual_exact_candidates":len(actual)},ensure_ascii=False))
if __name__=="__main__":main()
