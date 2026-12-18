"""Experimental local PDF adapter for the PI archive route.
One run per consecutive native/scan group. Preserve physical page locators.
No external inference endpoint, no source edits, no numeric repair.
"""
import argparse, hashlib, importlib.metadata as md, json, os, re, subprocess, tempfile, zipfile, time, sys, shutil
from pathlib import Path
from html.parser import HTMLParser
import fitz
import psutil

class Grid(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True);self.row=-1;self.col=0;self.cell=None;self.cells=[];self.occupied=set()
    def handle_starttag(self,t,attrs):
        a=dict(attrs)
        if t=="tr":self.row+=1;self.col=0
        elif t in ("td","th") and self.row>=0:
            while (self.row,self.col) in self.occupied:self.col+=1
            rs=int(a.get("rowspan",1));cs=int(a.get("colspan",1))
            if min(rs,cs)<1 or max(rs,cs)>10000:raise ValueError("Invalid span")
            self.cell={"r":self.row,"c":self.col,"rs":rs,"cs":cs,"text":""}
        elif t=="br" and self.cell:self.cell["text"]+=" "
    def handle_data(self,d):
        if self.cell is not None:self.cell["text"]+=d
    def handle_endtag(self,t):
        if t in ("td","th") and self.cell is not None:
            a=self.cell;a["text"]=a["text"].strip()
            for r in range(a["r"],a["r"]+a["rs"]):
                for c in range(a["c"],a["c"]+a["cs"]):
                    if (r,c) in self.occupied:raise ValueError("Overlapping cells")
                    self.occupied.add((r,c))
            self.cells.append(a);self.col+=a["cs"];self.cell=None
def parse_table(raw):
    g=Grid();g.feed(raw)
    if g.cells:return g.cells
    # Some MinerU tables are emitted as Markdown rather than HTML.
    cells=[];r=0
    for line in raw.splitlines():
        if not line.strip().startswith("|"):continue
        values=line.strip().strip("|").split("|")
        if all(re.fullmatch(r"\s*:?-{2,}:?\s*",v) for v in values):continue
        for c,v in enumerate(values):cells.append(dict(r=r,c=c,rs=1,cs=1,text=v.strip()))
        r+=1
    if not cells:raise ValueError("Unrecognized engine table representation")
    return cells

def mineru_command():
    # A Windows virtual environment selected by PI_UNIFIED_PYTHON may
    # not be activated in the launcher PATH. Prefer its own entry point.
    parent=Path(sys.executable).parent
    name="mineru-kit.exe" if os.name=="nt" else "mineru-kit"
    for candidate in (parent/name,parent/"Scripts"/name):
        if candidate.is_file():return str(candidate)
    found=shutil.which("mineru-kit")
    if found:return found
    raise RuntimeError("PI_MINERU_ENTRYPOINT_UNAVAILABLE")

def mineru(path,tmp):
    z=tmp/"result.zip"
    subprocess.run([mineru_command(),"parse",str(path),"-o",str(z),"--format","zip","--tier","standard"],check=True,timeout=1800)
    with zipfile.ZipFile(z) as archive:
        matches=[n for n in archive.namelist() if n.endswith("structured_content.json")]
        if len(matches)!=1:raise ValueError("MinerU structured output missing")
        data=json.loads(archive.read(matches[0]))
    out={}
    for p in data["pages"]:
        blocks=[]
        for b in p["blocks"]:
            typ=b["type"];content=b.get("content","")
            if typ=="table":
                blocks.append(dict(kind="table",bbox=b.get("bbox"),coordinate_space="NORMALIZED_PAGE",continues_prev=bool(b.get("continues_prev")),cells=parse_table(content)))
            elif isinstance(content,str) and content.strip():
                blocks.append(dict(kind=typ,text=content,bbox=b.get("bbox"),coordinate_space="NORMALIZED_PAGE"))
        out[p["page_idx"]]=blocks
    return out

def docling(path,converter):
    d=converter.convert(path).document;out={i-1:[] for i in d.pages}
    for item,_level in d.iterate_items():
        v=item.model_dump(mode="json")
        if not v.get("prov"):continue
        # Items with multi-page provenance retain all original source pages.
        for p in v["prov"]:
            b=dict(kind=v.get("label","text"),bbox=p.get("bbox"),coordinate_space="DOCLING_PAGE",continues_prev=False)
            if "data" in v and "table_cells" in v["data"]:
                b["kind"]="table";b["cells"]=[dict(r=c["start_row_offset_idx"],c=c["start_col_offset_idx"],rs=c["row_span"],cs=c["col_span"],text=c["text"]) for c in v["data"]["table_cells"]]
            elif isinstance(v.get("text"),str) and v["text"].strip():b["text"]=v["text"]
            else:continue
            out[p["page_no"]-1].append(b)
    return out

def source_digest(path):
    with path.open("rb") as source:
        return hashlib.file_digest(source,"sha256").hexdigest().upper()

def main():
    p=argparse.ArgumentParser();p.add_argument("source",type=Path);p.add_argument("out",type=Path);p.add_argument("--pages",type=int,nargs="*");a=p.parse_args()
    sha=source_digest(a.source)
    doc=fitz.open(a.source);n=len(doc)
    selected=a.pages or list(range(1,n+1))
    if selected!=sorted(set(selected)) or min(selected)<1 or max(selected)>n:raise ValueError("Invalid page selection")
    groups=[];profiles=[]
    for i in selected:
        page=doc[i-1];native=len(page.get_text().strip())
        # Blank pages remain on native route; image-only and sparse image pages use OCR.
        images=len(page.get_images());engine="docling" if native<40 and images else "mineru"
        profiles.append({"page":i,"native_chars":native,"images":images,"engine":engine})
        if not groups or groups[-1][0]!=engine or groups[-1][1][-1]+1!=i:groups.append((engine,[i]))
        else:groups[-1][1].append(i)
    print('PI_PDF_ROUTE='+json.dumps(profiles,separators=(',',':')),flush=True)
    available=psutil.virtual_memory().available
    notices=[]
    if available<4*1024**3:notices.append("RAM_LOW_CLOSE_OTHER_APPLICATIONS_IF_PARSING_SLOW")
    pages=[];versions={};converter=None
    with tempfile.TemporaryDirectory(prefix="pi-unified-") as scratch:
        for j,(engine,nums) in enumerate(groups):
            tmp=Path(scratch)/str(j);tmp.mkdir();sample=tmp/"input.pdf"
            if nums==list(range(1,n+1)):sample=a.source
            else:
                part=fitz.open();part.insert_pdf(doc,from_page=nums[0]-1,to_page=nums[-1]-1);part.save(sample);part.close()
            started=time.monotonic()
            print('PI_PDF_GROUP_START='+json.dumps({'engine':engine,'pages':nums,'available_ram_bytes':psutil.virtual_memory().available}),flush=True)
            if engine=="mineru":
                versions[engine]=md.version("mineru");blocks=mineru(sample,tmp)
            else:
                if converter is None:
                    from docling.document_converter import DocumentConverter,PdfFormatOption
                    from docling.datamodel.base_models import InputFormat
                    from docling.datamodel.pipeline_options import PdfPipelineOptions,TableFormerMode
                    opt=PdfPipelineOptions(do_ocr=True,do_table_structure=True);opt.table_structure_options.mode=TableFormerMode.ACCURATE
                    converter=DocumentConverter(format_options={InputFormat.PDF:PdfFormatOption(pipeline_options=opt)})
                versions[engine]=md.version("docling");blocks=docling(sample,converter)
            if set(blocks)!=set(range(len(nums))):raise ValueError("Engine page coverage mismatch")
            print('PI_PDF_GROUP_DONE='+json.dumps({'engine':engine,'pages':nums,'seconds':round(time.monotonic()-started,2),'blocks':sum(len(b) for b in blocks.values())}),flush=True)
            for i,physical in enumerate(nums):
                pages.append({"page":physical,"engine":engine,"blocks":blocks[i]})
    doc.close()
    if source_digest(a.source)!=sha:raise ValueError("Source changed")
    result={"schema":"PI_UNIFIED_PDF_V1","source_sha256":sha,"physical_pages":n,"selected_pages":selected,"engines":versions,"pages":pages,"resource_advisories":notices}
    a.out.write_text(json.dumps(result,ensure_ascii=False,separators=(",",":")),encoding="utf8")
if __name__=="__main__":main()
