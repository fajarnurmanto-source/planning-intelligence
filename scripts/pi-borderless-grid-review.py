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
    for bad in [[-1,0,600,300],[0,0,0,300]]:
        try:mod.candidate(sample,1,sha,bad)
        except ValueError as e:assert str(e)=="BORDERLESS_CLIP_HOLD"
        else:raise AssertionError("invalid clip accepted")
    settings={"vertical_strategy":"text","horizontal_strategy":"text","min_words_vertical":3,"min_words_horizontal":2}
    with pdfplumber.open(sample) as p:
        tables=p.pages[0].crop((40,40,550,155)).find_tables(settings)
        assert len(tables)==1 and reference_rows(tables[0])==expected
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
                    attempt["state"]="DUAL_TEXT_ALIGNMENT_EXACT_SELECTED_LITERAL_CANDIDATE" if len(exact)==1 else "INDEPENDENT_ALIGNMENT_REVIEW_REQUIRED"
                    if len(exact)==1:
                        actual.append(attempt|{"candidate_rows":len(rows(exact[0])),"reference_text_rows":ref,
                            "semantic_table_identity":"NOT_ESTABLISHED"})
                except ValueError as e:attempt["state"]="HOLD_"+str(e)
                attempts.append(attempt)
            if actual or len(attempts)>=24:break
    result={"state":"SCOPED_CANDIDATE_QUALIFICATION","source_id":source_id,"source_sha256":pin,"synthetic_exact_cells":12,
        "negative_controls":2,"actual_candidates":actual,"attempts":attempts,
        "actual_scope":{"start_page":start,"end_page":min(end,len(pdf.pages)),"maximum_attempts":24},"actual_table_semantics":"NOT_ESTABLISHED",
        "numeric_admission":0,"production_admission":"DENIED","replacement_authorized":False}
    out.write_text(json.dumps(result,ensure_ascii=False,indent=2),encoding="utf8")
    print("PI_BORDERLESS_GRID_REVIEW="+json.dumps({k:v for k,v in result.items() if k!="actual_candidates"}|{"actual_exact_candidates":len(actual)},ensure_ascii=False))
if __name__=="__main__":main()
