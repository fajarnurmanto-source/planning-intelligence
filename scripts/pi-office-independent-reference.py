"""Independent standard-library XML inventory; no formulas or network. Selected supported physical cells only."""
import hashlib, json, pathlib, re, sys, zipfile
import xml.etree.ElementTree as ET
from posixpath import normpath
path=pathlib.Path(sys.argv[1])
kind=path.suffix.lower()
W="{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
S="{http://schemas.openxmlformats.org/spreadsheetml/2006/main}"
R="{http://schemas.openxmlformats.org/officeDocument/2006/relationships}"
P="{http://schemas.openxmlformats.org/package/2006/relationships}"
records={}
def put(loc,text):
    if loc in records or len(records)>=25000 or len(text.encode())>65536:
        raise ValueError("reference limit or duplicate")
    records[loc]=hashlib.sha256(text.encode()).hexdigest().upper()
with zipfile.ZipFile(path) as z:
    entries=z.infolist()
    if len(entries)>4096 or len({x.filename for x in entries})!=len(entries):
        raise ValueError("package limit")
    used=0
    def read(part):
        global used
        size=z.getinfo(part).file_size
        used+=size
        if size<1 or size>16000000 or used>48000000:
            raise ValueError("XML bound")
        data=z.read(part)
        if re.search(rb"<!\s*(DOCTYPE|ENTITY)\b",data,re.I):
            raise ValueError("unsafe XML")
        return ET.fromstring(data)
    if kind==".docx":
        def ptext(node):
            def visit(el):
                if el.tag in (W+"del",W+"txbxContent"): return ""
                if el.tag==W+"t": return el.text or ""
                return "".join(visit(c) for c in el)
            return visit(node)
        def table(node,prefix,depth=1):
            if depth>12: raise ValueError("table depth")
            for i,row in enumerate(node.findall(W+"tr"),1):
                for j,cell in enumerate(row.findall(W+"tc"),1):
                    loc=f"{prefix}/row={i}/cell={j}"
                    put(loc,"\n".join(ptext(p) for p in cell.findall(W+"p")))
                    for k,t in enumerate(cell.findall(W+"tbl"),1):
                        table(t,f"{loc}/table={k}",depth+1)
        body=read("word/document.xml").find(W+"body")
        p=t=0
        for el in body:
            if el.tag==W+"p":
                p+=1;put(f"word/document.xml#paragraph={p}",ptext(el))
            elif el.tag==W+"tbl":
                t+=1;table(el,f"word/document.xml#table={t}")
    elif kind==".xlsx":
        rels={e.attrib["Id"]:e.attrib for e in read("xl/_rels/workbook.xml.rels").findall(P+"Relationship")}
        def rich(el):
            if el is None: return ""
            return "".join(c.text or "" for n in el for c in ([n] if n.tag==S+"t" else n.findall(S+"t") if n.tag==S+"r" else []))
        strings=[]
        if "xl/sharedStrings.xml" in z.namelist():
            strings=[rich(el) for el in read("xl/sharedStrings.xml").findall(S+"si")]
        merges={}
        for sh in read("xl/workbook.xml").find(S+"sheets"):
            rel=rels[sh.attrib[R+"id"]]
            target=rel["Target"]
            if rel.get("TargetMode","Internal")!="Internal" or not re.fullmatch(r"(?:/xl/)?worksheets/[A-Za-z0-9_-]+\.xml",target):
                raise ValueError("unsupported sheet target")
            part=target[1:] if target.startswith("/") else "xl/"+target
            root=read(part)
            merges[sh.attrib["name"]]=[m.attrib["ref"] for m in root.findall(S+"mergeCells/"+S+"mergeCell")]
            for cell in root.findall(S+"sheetData/"+S+"row/"+S+"c"):
                value=cell.findtext(S+"v",""); typ=cell.get("t","n")
                if typ=="s": value=strings[int(value)]
                elif typ=="inlineStr": value=rich(cell.find(S+"is"))
                put(part+"#"+cell.attrib["r"],value)
    else: raise ValueError("unsupported format")
print(json.dumps({"schema":"PI_OFFICE_INDEPENDENT_XML_REFERENCE_V1","sha256":hashlib.file_digest(path.open("rb"),"sha256").hexdigest().upper(),"records":records,"merged_ranges":merges if kind==".xlsx" else {}},ensure_ascii=False))
