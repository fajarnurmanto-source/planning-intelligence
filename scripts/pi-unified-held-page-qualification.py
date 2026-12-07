"""CI-only alternate engine qualification of the actual held Renstra page.
Do not mutate original observations, archive, engine routing or admission."""
import collections, hashlib, importlib.util, json, os, re, time, unicodedata
from pathlib import Path
import fitz
from docling.document_converter import DocumentConverter,PdfFormatOption
from docling.datamodel.base_models import InputFormat
from docling.datamodel.pipeline_options import PdfPipelineOptions,TableFormerMode
ROOT=Path(os.environ["RUNNER_TEMP"])
PIN="836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD"
def norm(t):
    return re.sub(r"\s+","",unicodedata.normalize("NFC",t)).casefold()
def sha(p):return hashlib.sha256(p.read_bytes()).hexdigest().upper()
def inspect(cells, prior, native):
    occupied=set();rows=cols=0;valid=True;literals=[]
    for c in cells:
        r,x,rs,cs=(c[k] for k in ("r","c","rs","cs"))
        if not all(type(z) is int for z in (r,x,rs,cs)) or min(r,x)<0 or min(rs,cs)<1 or r+rs>10000 or x+cs>200 or len(occupied)+rs*cs>200000:
            valid=False;break
        for y in range(r,r+rs):
            for j in range(x,x+cs):
                if (y,j) in occupied:valid=False
                occupied.add((y,j))
        rows=max(rows,r+rs);cols=max(cols,x+cs)
        if c["text"].strip():literals.append(c["text"])
    # Exact normalized literal containment is an observation, not a geometry or semantic truth test.
    joined=norm(" ".join(literals))
    return {"valid_grid":valid,"rows":rows,"columns":cols,"literal_cells":len(literals),
            "prior_literal_matches":sum(norm(v) in joined for v in prior),
            "prior_literal_total":len(prior),"native_literal_matches":sum(norm(v) in norm(native) for v in literals),
            "numeric_admission":0,"structure_truth":"NOT_INDEPENDENTLY_VERIFIED"}
def main():
    assert os.environ.get("GITHUB_ACTIONS")=="true"
    src=ROOT/"renstra.pdf";assert sha(src)==PIN
    old=json.loads(next((ROOT/"shards").rglob("observations-105.json")).read_text(encoding="utf8"))
    assert old["source_sha256"]==PIN and old["physical_pages"]==124
    bad=next(p for p in old["pages"] if p["page"]==112)["blocks"][0]
    prior=[c["text"] for c in bad["cells"] if c["text"].strip()]
    assert len(prior)==40 and max(c["c"]+c["cs"] for c in bad["cells"])==3835
    out=ROOT/"held-page-receipt";out.mkdir()
    sample=out/"page112.pdf"
    with fitz.open(src) as d,fitz.open() as part:
        assert len(d)==124
        native=d[111].get_text()
        part.insert_pdf(d,from_page=111,to_page=111);part.save(sample)
        d[111].get_pixmap(matrix=fitz.Matrix(1.5,1.5),alpha=False).save(out/"page112.png")
    spec=importlib.util.spec_from_file_location("adapter",Path(__file__).resolve().parents[1]/"laravel/scripts/pi-unified-pdf.py")
    adapter=importlib.util.module_from_spec(spec);spec.loader.exec_module(adapter)
    opt=PdfPipelineOptions(do_ocr=True,do_table_structure=True);opt.table_structure_options.mode=TableFormerMode.ACCURATE
    converter=DocumentConverter(format_options={InputFormat.PDF:PdfFormatOption(pipeline_options=opt)})
    t=time.monotonic();result=adapter.docling(sample,converter);assert set(result)=={0}
    assert sha(src)==PIN
    blocks=result[0];tables=[inspect(b["cells"],prior,native) for b in blocks if b["kind"]=="table"]
    receipt={"state":"ALTERNATE_ENGINE_OBSERVED","source_sha256":PIN,"physical_page":112,"seconds":round(time.monotonic()-t,2),"engine":"docling","tables":tables,"prior_engine_hold_preserved":True,"replacement_authorized":False}
    (out/"alternate-observations.json").write_text(json.dumps({"source_sha256":PIN,"page":112,"engine":"docling","blocks":blocks},ensure_ascii=False),encoding="utf8")
    (out/"summary.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    print("PI_HELD_PAGE_ALTERNATE="+json.dumps(receipt),flush=True)
if __name__=="__main__":main()
