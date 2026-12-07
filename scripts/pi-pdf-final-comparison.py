"""Final targeted comparison: signed before/after values, source locators and
bounded multi-page session. No modification of owner PI, no cloud parsing."""
import argparse, hashlib, json, re, time, traceback, os, sys, subprocess
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location("ext",Path(__file__).with_name("pi-pdf-engine-extended.py"))
e=module_from_spec(spec);spec.loader.exec_module(e)
spec2=spec_from_file_location("exp",Path(__file__).with_name("pi-pdf-expenditure-comparison.py"))
x=module_from_spec(spec2);spec2.loader.exec_module(x)
# Reference independently read from JDIH Yogyakarta page 45 (physical).
GOLD=[
("5.3.01","15119783229","11104677229","-4015106000","27"),
("5.3.01.01","15119783229","11104677229","-4015106000","27"),
("5.3.01.01.01","15119783229","11104677229","-4015106000","27"),
("5.3.01.01.01.0001","15119783229","11104677229","-4015106000","27"),
("5.4","1042852220","1042852220","0","0"),
("5.4.02.02","431020360","431020360","0","0"),
("5.4.02.04.02.0001","611831860","611831860","0","0"),
("jumlahbelanja","1911192629407","1912492629407","1300000000","0"),
("totalsurplus/(defisit)","-89189689950","-89189689950","0","0"),
("6.1","143856689950","143856689950","0","0"),
("6.1.01.01.01.0007","3098718303","3098718303","0","0")]
def literal(s):
    s=e.clean(s).replace("−","-")
    neg=s.startswith("(") and s.endswith(")")
    if neg:s=s[1:-1]
    if not re.fullmatch(r"-?(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,00)?",s):return None
    return str(int(("-" if neg else "")+s.removesuffix(",00").replace(".","")))
def score(tables):
    hits={k:[] for k,*_ in GOLD}; header=False
    for t in tables:
        rows=t["rows"]
        for row in rows:
            if len(row)!=6:continue
            h=e.clean(" ".join(row))
            if "sebelumperubahan" in h and "setelahperubahan" in h:header=True
            key=e.clean(row[0]) or e.clean(row[1])
            if key not in hits:continue
            vals=tuple(literal(z) for z in row[2:5])+(e.clean(row[5]).removesuffix("%"),)
            hits[key].append(vals)
    details=[]
    for k,*v in GOLD:
        found=hits[k]
        details.append({"key":k,"match":bool(found) and all(z==tuple(v) for z in found),"expected":v,"observed":found})
    return {"rows_matched":sum(d["match"] for d in details),"rows_expected":len(GOLD),
        "header_detected":header,"details":details,
        "table_shapes":[[len(t["rows"]),max(map(len,t["rows"]),default=0)] for t in tables]}
def conv(engine):
    if engine=="docling":
        from docling.document_converter import DocumentConverter,PdfFormatOption
        from docling.datamodel.base_models import InputFormat
        from docling.datamodel.pipeline_options import PdfPipelineOptions,TableFormerMode
        opt=PdfPipelineOptions(do_ocr=True,do_table_structure=True);opt.table_structure_options.mode=TableFormerMode.ACCURATE
        return DocumentConverter(format_options={InputFormat.PDF:PdfFormatOption(pipeline_options=opt)})
    return None
def main():
    p=argparse.ArgumentParser();p.add_argument("engine");p.add_argument("case");p.add_argument("out",type=Path);a=p.parse_args()
    a.out.mkdir(parents=True,exist_ok=True);r={"engine":a.engine,"case":a.case}
    try:
        e.CASES["amendment"]={"url":"https://jdih.jogjakota.go.id/index.php/pages/download_file/l6SYnQ70k3R3D70k3R3D","pages":[45]}
        e.CASES["session"]={"url":e.m.URL,"pages":list(range(94,106))}
        r["source"]=e.obtain(a.case,a.out)
        if a.case=="session" and r["source"]["sha256"]!=e.m.SHA:raise ValueError("source hash mismatch")
        c=conv(a.engine);start=time.monotonic()
        ts=e.process(a.engine,a.out/"sample.pdf",a.out,c)
        r["seconds"]=round(time.monotonic()-start,2)
        if a.engine in ("mineru","docling") and not ts:
            ts=x.markdown_tables((a.out/"text.txt").read_text(encoding="utf8"))
        if a.case=="amendment":r["score"]=score(ts)
        else:
            r["score"]=e.m.score(ts)
            r["table_count"]=len(ts)
            r["all_pages_input"]=len(r["source"]["pages"])
            # Page provenance exposed by engine output, not inferred from order.
            if a.engine=="docling":
                data=json.loads((a.out/"document.json").read_text(encoding="utf8"))
                r["table_locators"]=[sorted({p["page_no"] for p in t.get("prov",[]) if "page_no" in p}) for t in data.get("tables",[])]
                r["document_pages"]=sorted(int(k) for k in data.get("pages",{}))
        r["state"]="EXECUTED"
    except Exception as exc:
        traceback.print_exc();r.update(state="BLOCKED",error=type(exc).__name__+": "+str(exc)[:300])
    (a.out/"summary.json").write_text(json.dumps(r,ensure_ascii=False,indent=2),encoding="utf8")
    print("PI_FINAL_ENGINE="+json.dumps(r,ensure_ascii=False),flush=True)
if __name__=="__main__":main()
