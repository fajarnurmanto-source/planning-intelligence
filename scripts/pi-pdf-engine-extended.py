"""Second round: real government fiscal annex, split nomenclature codes, original scan.
Compare outputs as emitted by engines; only normalization for scoring, no repair.
"""
import argparse, hashlib, importlib.metadata, json, re, subprocess, time, traceback, zipfile
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location("phase1",Path(__file__).with_name("pi-pdf-engine-comparison.py"))
m=module_from_spec(spec);spec.loader.exec_module(m)
import fitz
CASES={
"apbd":{"url":"https://jdih.kukarkab.go.id/storage/Peraturan/2026-02/19/2025pb6402051.pdf","pages":[28,29],"cols":3,
"gold":[["4.1","1.092.133.134.000,00"],["4.1.01","364.451.980.000,00"],["4.1.01.09.001.00001","2.500.000.000,00"],["4.1.01.12.001.00001","2.000.000.000,00"],["4.1.01.13.001.00001","300.000.000,00"],["4.1.01.15.001.00001","8.000.000.000,00"],["4.1.01.16.001.00001","116.801.980.000,00"],["4.1.01.19","123.350.000.000,00"],["4.1.01.19.001.00002","40.000.000.000,00"],["4.1.01.19.002.00001","81.000.000.000,00"],["4.1.02.01.001.00001","40.501.894.000,00"],["4.1.02.01.001.00005","442.340.931.700,00"],["4.1.02.01.005.00002","0,00"],["4.1.02.01.005.00003","800.000.000,00"]]},
"nomenclature":{"url":"https://rkpd.salatiga.go.id/wp-content/uploads/2024/10/Kepmendagri-No-900.1.15.5-3406-Tahun-2024_476_1.pdf","pages":[112],"cols":9,
"gold":[["1.01.06.1.01.0005","Penyediaan dan Pendistribusian Buku Cerita Rakyat Daerah Penunjang Literasi Kewenangan Provinsi","Buku"],["1.01.06.1.01.0006","Peningkatan Apresiasi Siswa Terhadap Bahasa dan Sastra Daerah Kewenangan Provinsi",None]]},
"scan":{"url":"https://e-gov.gunungkidulkab.go.id/uploads/2026/137_kecamatan%20rongkop/69cb7e50bc0d7Laporan_Kinerja.pdf","pages":[63],"cols":5,
"gold":[["1.1","Dokumen","8"],["1.2","Dokumen","2"],["1.3","Dokumen","15"],["1.4","Dokumen","4"],["1.5","Dokumen","1"],["1.6","Dokumen","6"]]}
}
def clean(s):return re.sub(r"\s+","",str(s or "")).casefold()
def money(s):
    # Preserve precision; remove only Indonesian grouping and exactly zero cent suffix.
    s=clean(s).removeprefix("rp").removeprefix(".")
    if not re.fullmatch(r"(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,00)?",s):return None
    return s.removesuffix(",00").replace(".","")
def assess(case,tables):
    spec=CASES[case]; matches=[]; widths=[]; allrows=[]
    for t in tables:
        widths.append([len(t["rows"]),max(map(len,t["rows"]),default=0),t.get("physical_cells")])
        allrows.extend(r for r in t["rows"] if len(r)==spec["cols"])
    for g in spec["gold"]:
        code=g[0];hits=[]
        for r in allrows:
            if case=="apbd":
                if clean(r[0])==code:hits.append(money(r[2])==money(g[1]))
            elif case=="nomenclature":
                if ".".join(clean(c) for c in r[:5])==code:
                    hits.append(clean(r[5])==clean(g[1]) and (g[2] is None or clean(r[8])==clean(g[2])))
            elif clean(r[0])==code:
                hits.append(clean(r[3])==clean(g[1]) and clean(r[4])==g[2])
        matches.append({"code":code,"matched":bool(hits) and all(hits),"occurrences":len(hits)})
    return {"matched":sum(x["matched"] for x in matches),"expected":len(matches),"details":matches,"table_shapes":widths}
def obtain(case,out):
    s=CASES[case];src=out/"source.pdf"
    subprocess.run(["curl","-fL","--retry","1","--max-time","120","--max-filesize","250000000","-o",str(src),s["url"]],check=True)
    if src.read_bytes()[:5]!=b"%PDF-":raise ValueError("source is not PDF")
    sha=hashlib.file_digest(src.open("rb"),"sha256").hexdigest().upper()
    d=fitz.open(src);sample=fitz.open();observations=[]
    for n in s["pages"]:
        p=d[n-1];observations.append({"page":n,"native_chars":len(p.get_text().strip()),"images":len(p.get_images())})
        sample.insert_pdf(d,from_page=n-1,to_page=n-1)
        p.get_pixmap(dpi=150,alpha=False).save(out/f"source-page-{n}.png")
    sample.save(out/"sample.pdf");sample.close();d.close();src.unlink()
    return {"sha256":sha,"url":s["url"],"pages":observations,"sample_sha256":hashlib.sha256((out/"sample.pdf").read_bytes()).hexdigest().upper()}
def process(engine,f,dest,conv):
    ts=[];text=""
    if engine=="pymupdf":
        with fitz.open(f) as doc:
            for p in doc:
                text+=p.get_text()
                for t in p.find_tables(strategy="lines_strict").tables:ts.append(m.matrix(t.extract(),len(t.cells)))
    elif engine=="docling":
        d=conv.convert(f).document
        text=d.export_to_markdown()
        for t in d.tables:ts+=m.html_tables(t.export_to_html(doc=d))
        (dest/"document.json").write_text(json.dumps(d.export_to_dict(),ensure_ascii=False),encoding="utf8")
    elif engine=="mineru":
        z=dest/"result.zip"
        subprocess.run(["mineru-kit","parse",str(f),"-o",str(z),"--format","zip","--tier","standard"],check=True,timeout=600)
        with zipfile.ZipFile(z) as zz:
            text="\n".join(zz.read(n).decode("utf8") for n in zz.namelist() if n.endswith(".md"))
            ts=m.html_tables(text)
            if not ts:
                def walk(node):
                    if isinstance(node,dict):
                        for k,v in node.items():
                            if k in ("table_body","html") and isinstance(v,str) and "<table" in v:ts.extend(m.html_tables(v))
                            else:walk(v)
                    elif isinstance(node,list):
                        for v in node:walk(v)
                for n in zz.namelist():
                    if n.endswith("content_list.json"):walk(json.loads(zz.read(n)))
    elif engine=="paddle-vl":
        pages=list(conv.predict(str(f)))
        for i,p in enumerate(pages):
            p.save_to_json(save_path=dest/f"p{i}.json")
            p.save_to_markdown(save_path=dest/f"p{i}.md")
            p.save_to_html(save_path=dest/f"p{i}.html")
        for h in dest.rglob("*.html"):ts+=m.html_tables(h.read_text(encoding="utf8"))
        text="\n".join(p.read_text(encoding="utf8") for p in dest.rglob("*.md"))
    (dest/"tables.json").write_text(json.dumps(ts,ensure_ascii=False),encoding="utf8")
    (dest/"text.txt").write_text(text,encoding="utf8")
    return ts
def main():
    p=argparse.ArgumentParser();p.add_argument("engine");p.add_argument("case");p.add_argument("out",type=Path);a=p.parse_args()
    a.out.mkdir(parents=True,exist_ok=True)
    result={"engine":a.engine,"case":a.case,"state":"NOT_RUN"}
    try:
        result["source"]=obtain(a.case,a.out)
        conv=None
        if a.engine=="docling":
            from docling.document_converter import DocumentConverter,PdfFormatOption
            from docling.datamodel.base_models import InputFormat
            from docling.datamodel.pipeline_options import PdfPipelineOptions,TableFormerMode
            options=PdfPipelineOptions(do_ocr=True,do_table_structure=True);options.table_structure_options.mode=TableFormerMode.ACCURATE
            conv=DocumentConverter(format_options={InputFormat.PDF:PdfFormatOption(pipeline_options=options)})
        elif a.engine=="paddle-vl":
            from paddleocr import PaddleOCRVL
            conv=PaddleOCRVL(pipeline_version="v1.8",device="cpu")
        t=time.monotonic();tables=process(a.engine,a.out/"sample.pdf",a.out,conv)
        result.update(state="EXECUTED",seconds=round(time.monotonic()-t,2),score=assess(a.case,tables))
    except Exception as e:
        traceback.print_exc();result.update(state="BLOCKED",error=type(e).__name__+": "+str(e)[:350])
    (a.out/"summary.json").write_text(json.dumps(result,ensure_ascii=False,indent=2),encoding="utf8")
    print("PI_ENGINE_EXTENDED="+json.dumps(result,ensure_ascii=False),flush=True)
if __name__=="__main__":main()
