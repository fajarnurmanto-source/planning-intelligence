"""Bounded official structural observations for T08/T13/T14/T18/T22.
Compare physical cells independently; schema and alignment observations never
establish continuation semantics, numeric admission or whole-document parity."""
import hashlib,json,re,subprocess,sys
from pathlib import Path
import fitz,pdfplumber
from pdfplumber.utils.exceptions import PdfminerException

root=Path(sys.argv[1])
sources=[
 ("RENJA","https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf","4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901",list(range(46,63))),
 ("RENSTRA","https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD",list(range(90,118))),
 ("DIY-DLHK","https://dlhk.jogjaprov.go.id/wp-content/uploads/2023/10/Renja-DLHK-2023_compressed_compressed.pdf","863F66C6A2F72A8B72063768F4CB53BC81B8FE820B3074254EF249516AA5517B",list(range(67,77))),
 ("KALTARA","https://e-sakip.kaltaraprov.go.id/storage/file/sakip/191-renstra-2026%2820260228130746%29.pdf","53D91A2965AA1500510E4D3369A8D0F661833518D3E49ABCBF5552CA6C70B11F",list(range(100,113)))
]
# Distinct report/evaluation layouts, rather than rescanning the same
# planning annexes. A newly discovered source is pinned for the duration
# of its run and cannot be treated as a previously retained version.
if "--distinct-report-scope" in sys.argv:
    sources=[
      ("YOG-SIM-REALIZATION","https://lingkunganhidup.jogjakota.go.id/resources/download/sim-pelaporan-dlh-2025-256.pdf",None,list(range(1,18))),
      ("BLITAR-RENSTRA","https://sakip.blitarkota.go.id/sakip/assets/dokumen/opd/2bc7c12c6aca3211ca4362c339b473ea.pdf","686A88764C1CE987E59B9DAC9E0B1CCD630A9C7329128772DB03DB1B0AAF55F8",list(range(90,106))),
      ("LUMAJANG-LKJ","https://sakip.lumajangkab.go.id/sakip/dlh/2026/lkj-2025-dlh-pokinpdf.pdf","41B13C4DDF9FEDD2F1FB524F7D2B217370BD4A36FA022330B0F1CF4AB52313CB",list(range(35,58))),
      ("BANTUL-LRA-2024","https://dkukmpp.bantulkab.go.id/storage/dkukmpp/document/190/LRA-2024.pdf","F90840438C9A6ED71BA3AB2FDBEC53B6E5ABD02D660416FC331D6BB327AA3B29",[1])
    ]
def norm(v):return " ".join((v or "").split())
def digest(v):return hashlib.sha256(v.encode()).hexdigest().upper()
def near(a,b,tol=2):return max(abs(x-y) for x,y in zip(a,b))<=tol
roles=re.compile(r"\b(?:indikator|target|realisasi|capaian|pagu|anggaran|kode|program|kegiatan|satuan)\b",re.I)
number=re.compile(r"-?(?:(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d{1,2})?|\d+\.\d{1,2})")

def review(doc,ref,pages):
    out={"pages_examined":0,"tables":[],"repeated_header":[],"shifted_column":[],"alignment_variation":[],"landscape":[],"schema_transition":[]}
    prior=[]
    for n in pages:
        if not 1<=n<=len(doc):continue
        p=doc[n-1];rp=ref.pages[n-1]
        try:
            out["pages_examined"]+=1
            if p.rotation:continue
            native=p.find_tables().tables[:12];independent=rp.find_tables()[:12]
            current=[]
            for ti,t in enumerate(native,1):
                candidates=[(i,q) for i,q in enumerate(independent,1) if near(t.bbox,q.bbox)]
                if len(candidates)!=1:continue
                ri,q=candidates[0];a=t.extract();b=q.extract()
                if not a or not b or max(len(a),len(b))>200 or max(sum(map(len,a)),sum(map(len,b)))>12000:continue
                # Independently located cells may match even when partitions differ.
                # Retain one-to-one matches; do not equate a partial table with a full one.
                nc=[(i,j,box,norm(v)) for i,row in enumerate(a) for j,v in enumerate(row) if (box:=t.rows[i].cells[j]) is not None]
                rc=[(i,j,box,norm(v)) for i,row in enumerate(b) for j,v in enumerate(row) if (box:=q.rows[i].cells[j]) is not None]
                if len(nc)*len(rc)>3000000:continue
                exact=[];missing=0;used=set()
                for i,j,rb,v in rc:
                    hits=[(k,x) for k,x in enumerate(nc) if near(x[2],rb) and x[3]==v]
                    if len(hits)!=1 or hits[0][0] in used:missing+=1;continue
                    used.add(hits[0][0]);exact.append((i,j,rb,v))
                if not exact:continue
                full_match=missing==0 and len(used)==len(nc) and len(a)==len(b) and all(len(x)==len(y) for x,y in zip(a,b))
                # A header observation requires explicit labels and exact
                # physical cells, not arbitrary equal blank or numeric rows.
                headers=[]
                for i,row in enumerate(b[:4]):
                    text=" ".join(norm(v) for v in row)
                    if len(set(x.lower() for x in roles.findall(text)))<2:continue
                    selected=[(j,list(box),v) for r,j,box,v in exact if r==i and v]
                    if len(selected)<2 or len(selected)!=sum(bool(norm(v)) for v in row):continue
                    sig=digest(json.dumps([(j,v) for j,_,v in selected],ensure_ascii=False,separators=(",",":")))
                    headers.append({"row":i+1,"fingerprint":sig,"cells":[{"column":j+1,"bbox":box,"literal":v} for j,box,v in selected]})
                entry={"page":n,"native_table":ti,"reference_table":ri,"bbox":list(q.bbox),"columns":len(b[0]),"exact_cells":len(exact),"reference_cells":len(rc),"unmatched_reference_cells":missing,"whole_partition_match":full_match,"headers":headers}
                current.append(entry);out["tables"].append({k:v for k,v in entry.items() if k!="headers"})
                if full_match and p.rect.width>p.rect.height and rp.width>rp.height and abs(p.rect.width-rp.width)<=2 and abs(p.rect.height-rp.height)<=2 and len(out["landscape"])<4:
                    out["landscape"].append({"page":n,"table":ti,"page_dimensions":[p.rect.width,p.rect.height],"reference_dimensions":[rp.width,rp.height],"rotation":p.rotation,"exact_cells":len(exact),"scope":"NATIVE_LANDSCAPE_PAGE_NOT_ROTATED_PAGE"})
                # Alignment: compare tight word/glyph extents for a single
                # literal within the same independently observed cell.
                words=p.get_text("words")
                chars=rp.chars
                align={}
                for i,j,box,v in exact:
                    if i<1 or not number.fullmatch(v) or len(v)<2 or len(v)>30:continue
                    def inside(b):return box[0]<=((b[0]+b[2])/2)<=box[2] and box[1]<=((b[1]+b[3])/2)<=box[3]
                    nw=[w for w in words if inside(w[:4])]
                    rc=[c for c in chars if c["text"].strip() and inside((c["x0"],c["top"],c["x1"],c["bottom"]))]
                    if len(nw)!=1 or nw[0][4]!=v or not rc or "".join(c["text"] for c in sorted(rc,key=lambda c:c["x0"]))!=v:continue
                    nb=nw[0][:4];rb=[min(c["x0"] for c in rc),min(c["top"] for c in rc),max(c["x1"] for c in rc),max(c["bottom"] for c in rc)]
                    if abs(nb[0]-rb[0])>2 or abs(nb[2]-rb[2])>2:continue
                    def mode(b):
                        left=b[0]-box[0];right=box[2]-b[2]
                        if left<0 or right<0 or left+right<6:return None
                        if abs(left-right)<=2:return "CENTER"
                        if right<=5 and left-right>=5:return "RIGHT"
                        if left<=5 and right-left>=5:return "LEFT"
                        return None
                    m=mode(nb)
                    if m and m==mode(rb):
                        align.setdefault(j,{}).setdefault(m,{"row":i+1,"column":j+1,"literal_sha256":digest(v),"cell_bbox":list(box),"native_text_bbox":list(nb),"reference_text_bbox":rb,"alignment":m})
                # Use equal physical x extents, not a parser's column index alone.
                for j,variants in align.items():
                    if len(variants)>=2:
                        values=list(variants.values())
                        if any(max(abs(v["cell_bbox"][k]-values[0]["cell_bbox"][k]) for k in (0,2))>2 for v in values):continue
                    if len(variants)>=2 and len(out["alignment_variation"])<4:
                        out["alignment_variation"].append({"page":n,"table":ti,"column":j+1,"cells":list(variants.values()),"scope":"PHYSICAL_ALIGNMENT_ONLY"})
            for a in prior:
                for b in current:
                    if a["page"]!=n-1:continue
                    for h in a["headers"]:
                        for k in b["headers"]:
                            if h["fingerprint"]==k["fingerprint"]:
                                if len(out["repeated_header"])<6:out["repeated_header"].append({"previous_page":a["page"],"page":n,"previous_table":a["native_table"],"table":b["native_table"],"header":k,"previous_header":h,"continuation":"NOT_ESTABLISHED"})
                                diffs=[max(abs(c["bbox"][v]-d["bbox"][v]) for v in (0,2)) for c,d in zip(h["cells"],k["cells"])]
                                if diffs and max(diffs)>=3 and len(out["shifted_column"])<4:
                                    out["shifted_column"].append({"previous_page":a["page"],"page":n,"header":k,"previous_header":h,"max_axis_shift":max(diffs),"scope":"SAME_LITERAL_HEADER_DIFFERENT_PHYSICAL_AXES"})
                            elif a["columns"]==b["columns"] and len(out["schema_transition"])<4:
                                # Only compare equal-sized explicit header rows
                                # whose distinct role sequences are observed.
                                x=[tuple(roles.findall(c["literal"].lower())) for c in h["cells"]];y=[tuple(roles.findall(c["literal"].lower())) for c in k["cells"]]
                                if x!=y and len(x)>=2 and len(y)>=2:
                                    out["schema_transition"].append({"previous_page":a["page"],"page":n,"columns":b["columns"],"previous_header":h,"header":k,"automatic_inheritance":"DENIED","schema_identity":"NOT_ESTABLISHED"})
            prior=current
        finally:rp.close()
    return out

for id,url,pin,pages in sources:
    path=root/(id+"-remaining.pdf");out={"source_id":id,"source_url":url,"source_sha256":pin,"numeric_admission":0,"production_admission":"DENIED"}
    try:
        q=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","8","--max-time","45","--max-filesize","40000000","-o",str(path),url],capture_output=True,timeout=55)
        if q.returncode:raise ValueError("ACQUISITION_HOLD")
        observed=hashlib.file_digest(path.open("rb"),"sha256").hexdigest().upper()
        if pin and observed!=pin:raise ValueError("SOURCE_DRIFT_HOLD")
        out["source_sha256"]=observed
        out["source_pin"]="PREVIOUSLY_PINNED" if pin else "OBSERVED_THIS_RUN"
        with fitz.open(path) as doc,pdfplumber.open(path) as ref:
            out["observations"]=review(doc,ref,pages)
        if hashlib.file_digest(path.open("rb"),"sha256").hexdigest().upper()!=observed:raise ValueError("SOURCE_DRIFT_HOLD")
        out["state"]="BOUNDED_SCOPE_OBSERVED"
    except (OSError,ValueError,RuntimeError,IndexError,PdfminerException,subprocess.TimeoutExpired) as e:out.update(state="HOLD",reason=str(e)[:160])
    finally:
        path.unlink(missing_ok=True)
        print("PI_REMAINING_STRUCTURAL_SCOPE="+json.dumps(out,ensure_ascii=False),flush=True)
