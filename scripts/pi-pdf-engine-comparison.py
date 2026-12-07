"""Disposable comparison of document engines; no PI/runtime changes."""
import argparse, hashlib, importlib.metadata as md, json, os, re, subprocess, time, traceback, zipfile
from pathlib import Path
from html.parser import HTMLParser

URL="https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf"
SHA="836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD"
# Frozen from actual page 101 visual source: code, indicator value, year-specific pagu.
GOLD={
"2.11.11.2.01.0004":("45","Kelompok",["1.404.846.250","1.433.420.823","1.469.801.043","1.507.998.813","1.556.381.718"]),
"2.11.11.2.01.0008":("1","Dokumen",["24.480.000","24.977.923","25.611.863","26.277.474","27.120.565"]),
"2.11.11.2.01.0011":("1","Dokumen",["365.211.500","372.639.902","382.097.503","392.027.603","404.605.487"])}
def norm(s):return re.sub(r"\s+","",str(s or ""))
def number(s):return norm(s).replace(".","").replace(",","")
class Tables(HTMLParser):
    def __init__(self):super().__init__(convert_charrefs=True);self.tables=[];self.grid=None;self.r=-1;self.cell=None;self.spans=0
    def handle_starttag(self,t,attrs):
        a=dict(attrs)
        if t=="table" and self.grid is None:self.grid={};self.r=-1;self.spans=0
        elif self.grid is not None and t=="tr":self.r+=1;self.c=0
        elif self.grid is not None and self.r>=0 and t in ("td","th"):
            while (self.r,self.c) in self.grid:self.c+=1
            self.cell=[self.r,self.c,max(1,min(100,int(a.get("rowspan") or 1))),max(1,min(100,int(a.get("colspan") or 1))),""]
        elif self.cell is not None and t=="br":self.cell[4]+=" "
    def handle_data(self,d):
        if self.cell is not None:self.cell[4]+=d
    def handle_endtag(self,t):
        if t in ("td","th") and self.cell is not None:
            r,c,rs,cs,s=self.cell
            # Expand spans for column alignment; count original physical cells.
            for y in range(r,r+rs):
                for x in range(c,c+cs):self.grid[y,x]=s.strip()
            self.c=c+cs;self.spans+=1;self.cell=None
        if t=="table" and self.grid is not None:
            if self.grid:
                rows=max(k[0] for k in self.grid)+1;cols=max(k[1] for k in self.grid)+1
                self.tables.append({"rows":[[self.grid.get((r,c),"") for c in range(cols)] for r in range(rows)],"physical_cells":self.spans})
            self.grid=None
def html_tables(text):
    p=Tables();p.feed(text);return p.tables
def matrix(rows,physical=None):
    return {"rows":[[str(c or "") for c in row] for row in rows],"physical_cells":physical}
def score(tables):
    # Validate fixed target/pagu column locations and year headers, not just tokens.
    best=None
    for table in tables:
        rows=table["rows"]; width=max(map(len,rows),default=0)
        padded=[r+[""]*(width-len(r)) for r in rows]
        code_count=target_count=pagu_count=unit_count=header_count=0;details=[]
        if width==15:
            header_count=sum(any(str(y) in norm(r[3+2*i]) or str(y) in norm(r[4+2*i]) for r in padded[:4]) for i,y in enumerate(range(2026,2031)))
        for code,(value,unit,budgets) in GOLD.items():
            indices=[i for i,r in enumerate(padded) if r and code in norm(r[0])]
            if not indices:continue
            code_count+=1
            i=indices[0]
            block=padded[i:i+2]
            indicator_rows=[r for r in block if len(r)>1 and unit.lower() in r[1].lower()]
            unit_count+=bool(indicator_rows)
            if width==15 and header_count==5:
                for j,b in enumerate(budgets):
                    target=any(norm(r[3+2*j])==value for r in indicator_rows)
                    budget=any(number(r[4+2*j])==number(b) for r in block)
                    target_count+=target;pagu_count+=budget
                    details.append({"code":code,"year":2026+j,"target_match":target,"pagu_match":budget})
        result={"rows":len(rows),"columns":width,"physical_cells":table.get("physical_cells"),"year_headers":header_count,"codes":code_count,"units":unit_count,"targets":target_count,"budgets":pagu_count,"details":details}
        key=(target_count+pagu_count,code_count,header_count,unit_count)
        if best is None or key>best[0]:best=(key,result)
    return best[1] if best else {"rows":0,"columns":0,"physical_cells":None,"year_headers":0,"codes":0,"units":0,"targets":0,"budgets":0,"details":[]}
def prepare(out):
    import fitz
    src=out/"original.pdf"
    subprocess.run(["curl","-fL","--retry","1","--max-time","90","-o",str(src),URL],check=True)
    if hashlib.sha256(src.read_bytes()).hexdigest().upper()!=SHA:raise ValueError("SOURCE_HASH_MISMATCH")
    d=fitz.open(src)
    if len(d)!=124:raise ValueError("SOURCE_PAGE_COUNT_MISMATCH")
    for label,a,b in [("native",100,100),("adjacent",99,101)]:
        p=fitz.open();p.insert_pdf(d,from_page=a,to_page=b);p.save(out/(label+".pdf"));p.close()
    p=fitz.open();page=d[100];pix=page.get_pixmap(dpi=220,alpha=False)
    p.new_page(width=page.rect.width,height=page.rect.height).insert_image(page.rect,stream=pix.tobytes("png"))
    p.save(out/"raster.pdf");p.close();d.close()
    src.unlink() # keep only selected derived inputs in disposable result folder
def run_engine(engine,out):
    import fitz
    if engine=="docling":
        from docling.document_converter import DocumentConverter,PdfFormatOption
        from docling.datamodel.base_models import InputFormat
        from docling.datamodel.pipeline_options import PdfPipelineOptions,TableFormerMode
        options=PdfPipelineOptions(do_ocr=True,do_table_structure=True)
        options.table_structure_options.mode=TableFormerMode.ACCURATE
        conv=DocumentConverter(format_options={InputFormat.PDF:PdfFormatOption(pipeline_options=options)})
    if engine=="paddle-vl":
        from paddleocr import PaddleOCRVL
        conv=PaddleOCRVL(pipeline_version="v1.8",device="cpu")
    results={}
    for case in ("native","raster","adjacent"):
        f=out/(case+".pdf");dest=out/case;dest.mkdir(exist_ok=True)
        start=time.monotonic()
        try:
            ts=[];text=""
            if engine=="pymupdf":
                with fitz.open(f) as doc:
                    for p in doc:
                        text+=p.get_text()
                        for t in p.find_tables().tables:ts.append(matrix(t.extract(),len(t.cells)))
            elif engine=="pdfplumber":
                import pdfplumber
                with pdfplumber.open(f) as doc:
                    for p in doc.pages:
                        text+=p.extract_text() or ""
                        for t in p.find_tables():ts.append(matrix(t.extract(),len(t.cells)))
            elif engine=="poppler":
                text=subprocess.check_output(["pdftotext","-layout",str(f),"-"],text=True)
            elif engine=="docling":
                r=conv.convert(f);doc=r.document
                text=doc.export_to_markdown()
                for t in doc.tables:ts+=html_tables(t.export_to_html(doc=doc))
                (dest/"document.json").write_text(json.dumps(doc.export_to_dict(),ensure_ascii=False),encoding="utf8")
            elif engine=="paddle-vl":
                pages=list(conv.predict(str(f)))
                for i,p in enumerate(pages):
                    p.save_to_json(save_path=dest/f"p{i}.json")
                    p.save_to_markdown(save_path=dest/f"p{i}.md")
                    p.save_to_html(save_path=dest/f"p{i}.html")
                for h in dest.rglob("*.html"):ts+=html_tables(h.read_text(encoding="utf8"))
                text="\n".join(p.read_text(encoding="utf8") for p in dest.rglob("*.md"))
                if case=="adjacent":
                    merged=conv.restructure_pages(pages,merge_tables=True,relevel_titles=True)
                    for i,p in enumerate(merged):p.save_to_json(save_path=dest/f"merged{i}.json")
            elif engine=="mineru":
                z=dest/"result.zip"
                subprocess.run(["mineru-kit","parse",str(f),"-o",str(z),"--format","zip","--tier","standard"],check=True,timeout=480)
                with zipfile.ZipFile(z) as zz:
                    text="\n".join(zz.read(n).decode("utf8") for n in zz.namelist() if n.endswith(".md"))
                    # Markdown from MinerU may contain HTML table elements.
                    ts=html_tables(text)
                    if not ts:
                        def walk(node):
                            if isinstance(node,dict):
                                for k,v in node.items():
                                    if k in ("table_body","html") and isinstance(v,str) and "<table" in v:ts.extend(html_tables(v))
                                    else:walk(v)
                            elif isinstance(node,list):
                                for v in node:walk(v)
                        for n in zz.namelist():
                            if n.endswith("content_list.json"):walk(json.loads(zz.read(n)))
            (dest/"text.txt").write_text(text,encoding="utf8")
            (dest/"tables.json").write_text(json.dumps(ts,ensure_ascii=False),encoding="utf8")
            results[case]={"state":"EXECUTED","elapsed_s":round(time.monotonic()-start,2),"table_count":len(ts),"raw_codes_present":sum(c in norm(text) for c in GOLD),"score":score(ts)}
            if case=="adjacent":
                results[case]["continuity_status"]="RAW_OUTPUT_RETAINED_NOT_SCORED"
        except Exception as exc:
            traceback.print_exc()
            results[case]={"state":"EXECUTION_FAILED","error":type(exc).__name__+": "+str(exc)[:300],"elapsed_s":round(time.monotonic()-start,2)}
        print("PI_ENGINE_CASE="+json.dumps({"engine":engine,"case":case,**results[case]},ensure_ascii=False),flush=True)
    return results
def main():
    p=argparse.ArgumentParser();p.add_argument("engine",choices=["poppler","pymupdf","pdfplumber","docling","paddle-vl","mineru"]);p.add_argument("out",type=Path);args=p.parse_args()
    args.out.mkdir(parents=True,exist_ok=True)
    start=time.monotonic();result={"engine":args.engine,"source_sha256":SHA,"scope":"native physical101, derived raster101, physical100-102; no owner runtime; no universal accuracy"}
    try:
        prepare(args.out)
        result["versions"]={k:md.version(k) for k in ["PyMuPDF","pdfplumber","docling","paddleocr","paddlepaddle","mineru"] if k.lower() in {d.metadata["Name"].lower() for d in md.distributions()}}
        result["cases"]=run_engine(args.engine,args.out)
        result["state"]="COMPLETED" if all(v["state"]=="EXECUTED" for v in result["cases"].values()) else "PARTIAL"
    except Exception as exc:
        traceback.print_exc();result.update(state="BLOCKED",error=type(exc).__name__+": "+str(exc)[:300])
    result["elapsed_total_s"]=round(time.monotonic()-start,2)
    if os.name!='nt':
        import resource
        result["python_peak_rss_mib"]=round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss/1024,1)
    (args.out/"summary.json").write_text(json.dumps(result,ensure_ascii=False,indent=2),encoding="utf8")
    print("PI_ENGINE_SUMMARY="+json.dumps(result,ensure_ascii=False),flush=True)
if __name__=="__main__":main()
