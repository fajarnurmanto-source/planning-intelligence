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
      ("YOG-SIM-REALIZATION","https://lingkunganhidup.jogjakota.go.id/resources/download/sim-pelaporan-dlh-2025-256.pdf","CA113A624F743478591DEB46C612CBAB33FEF8EEA745AAAC46A7FB92E3A46BE3",list(range(1,26))),
      ("BLITAR-RENSTRA","https://sakip.blitarkota.go.id/sakip/assets/dokumen/opd/2bc7c12c6aca3211ca4362c339b473ea.pdf","686A88764C1CE987E59B9DAC9E0B1CCD630A9C7329128772DB03DB1B0AAF55F8",list(range(75,118))),
      ("LUMAJANG-LKJ","https://sakip.lumajangkab.go.id/sakip/dlh/2026/lkj-2025-dlh-pokinpdf.pdf","41B13C4DDF9FEDD2F1FB524F7D2B217370BD4A36FA022330B0F1CF4AB52313CB",list(range(1,58))),
      ("BANTUL-LRA-2024","https://dkukmpp.bantulkab.go.id/storage/dkukmpp/document/190/LRA-2024.pdf","F90840438C9A6ED71BA3AB2FDBEC53B6E5ABD02D660416FC331D6BB327AA3B29",[1])
    ]
if "--shifted-profile-scope" in sys.argv:
    sources=[
      ("YOG-EVAL-2024","https://lingkunganhidup.jogjakota.go.id/resources/download/eval-hasil-renja-2024-161.pdf",None,list(range(1,18))),
      ("YOG-RENJA","https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf","4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901",list(range(7,31))),
      ("MAGETAN-LKJ","https://dlh.magetan.go.id/wp-content/uploads/2026/05/LKjIP-DLHP-2025.pdf",None,list(range(110,139))),
      ("SAMARINDA-LKJ","https://dlh.samarindakota.go.id/storage/Unduhan/2026-04/29/37989f54-4383-11f1-aa5d-3868dd9db0eb.pdf",None,list(range(38,61))),
      ("SLEMAN-LKJ","https://ipks.slemankab.go.id/storage/bukti-dukung/user-41/tahun-29/lke-1266/laporan-kinerja-instansi-pemerintah-lkjip-dlh-tahun-2025-5-20260908084015-1Z3E4x.pdf",None,list(range(31,49)))
    ]
def norm(v):return " ".join((v or "").split())
def digest(v):return hashlib.sha256(v.encode()).hexdigest().upper()
def near(a,b,tol=2):return max(abs(x-y) for x,y in zip(a,b))<=tol
roles=re.compile(r"\b(?:indikator|target|realisasi|capaian|pagu|anggaran|kode|program|kegiatan|satuan)\b",re.I)
number=re.compile(r"-?(?:(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d{1,2})?|\d+\.\d{1,2})")

# Header labels must be short and explicit, not merely contain a role
# somewhere inside a long indicator/body sentence.
header_core=re.compile(r"(?:no\.?|nomor|kode|indikator(?: kinerja(?: utama)?| outcome/output)?|satuan|formulasi(?: perhitungan)?|definisi operasional|target(?: tahun(?: 20\d{2})?| kinerja)?|realisasi(?: kinerja)?|capaian(?: kinerja)?|pagu(?: indikatif| anggaran)?|anggaran|baseline(?: 20\d{2})?|lokasi|keterangan|rencana aksi|tujuan|sasaran)",re.I)
def explicit_header(cells):
    labels=[c["literal"] for c in cells]
    if any(len(v)>180 or number.fullmatch(v) or re.match(r"^\d+(?:\.\d+){2,}",v) or re.search(r"\b(?:jumlah|besarnya|terlaksananya|meningkatnya|pelaksanaan)\b",v,re.I) for v in labels):return False
    return len({v.casefold() for v in labels if header_core.fullmatch(v)})>=2

def profile(entry):
    hs=entry["headers"]
    if not hs or hs[0]["row"]>2:return None
    seq=[]
    for h in hs:
        if seq and h["row"]!=seq[-1]["row"]+1:break
        seq.append(h)
    # Never compare different levels of a multirow header against each other.
    return {"rows":seq,"signature":digest(json.dumps([[c["column"],c["literal"]] for h in seq for c in h["cells"]],ensure_ascii=False,separators=(",",":"))),
            "role_signature":[[c["column"],c["literal"].casefold()] for h in seq for c in h["cells"] if header_core.fullmatch(c["literal"])]}

def review(doc,ref,pages):
    out={"pages_examined":0,"tables":[],"repeated_header":[],"shifted_column":[],"alignment_variation":[],"landscape":[],"schema_transition":[]}
    prior=[];seen_profiles=[]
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
                    h={"row":i+1,"fingerprint":sig,"cells":[{"column":j+1,"bbox":box,"literal":v} for j,box,v in selected]}
                    if explicit_header(h["cells"]):headers.append(h)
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
            # Compare complete explicitly labelled header profiles. Require
            # equal column count for schema change. For shift, retain same
            # literal profile with distinct physical axes, even if separated
            # by other pages, without asserting table continuation.
            for b in current:
                bp=profile(b)
                if not bp:continue
                for a,ap in seen_profiles:
                    if a["columns"]!=b["columns"]:continue
                    adjacent=a["page"]==b["page"]-1 or (a["page"]==b["page"] and a["reference_table"]+1==b["reference_table"])
                    if ap["signature"]==bp["signature"]:
                        ac=[c for h in ap["rows"] for c in h["cells"]];bc=[c for h in bp["rows"] for c in h["cells"]]
                        diffs=[max(abs(x["bbox"][v]-y["bbox"][v]) for v in (0,2)) for x,y in zip(ac,bc)]
                        if diffs and max(diffs)>=3 and len(out["shifted_column"])<4:
                            out["shifted_column"].append({"previous_page":a["page"],"page":b["page"],"previous_table":a["reference_table"],"table":b["reference_table"],"previous_profile":ap,"profile":bp,"max_axis_shift":max(diffs),"adjacent":adjacent,"scope":"SAME_EXPLICIT_PROFILE_DIFFERENT_PHYSICAL_AXES","continuation":"NOT_ESTABLISHED"})
                        if adjacent and len(out["repeated_header"])<6:
                            out["repeated_header"].append({"previous_page":a["page"],"page":b["page"],"previous_profile":ap,"profile":bp,"continuation":"NOT_ESTABLISHED"})
                    elif adjacent and ap["role_signature"]!=bp["role_signature"] and len(out["schema_transition"])<4:
                        out["schema_transition"].append({"previous_page":a["page"],"page":b["page"],"previous_table":a["reference_table"],"table":b["reference_table"],"columns":b["columns"],"previous_profile":ap,"profile":bp,"automatic_inheritance":"DENIED","schema_identity":"NOT_ESTABLISHED"})
                if len(seen_profiles)<256:seen_profiles.append((b,bp))
            prior=current
        finally:rp.close()
    if "--shifted-profile-scope" in sys.argv:
        out["selected_header_profiles"]=[{"page":e["page"],"table":e["reference_table"],"columns":e["columns"],"profile":p} for e,p in seen_profiles]
    return out

# Compare only equal full literal signatures at corresponding physical columns
# across independently observed originals. No continuation or equivalence claim.
cross_profiles=[];cross_matches=[]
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
        if "--shifted-profile-scope" in sys.argv:
            for current in out["observations"].pop("selected_header_profiles",[]):
                current.update(source_id=id,source_sha256=observed,source_url=url)
                for previous in cross_profiles:
                    if previous["source_sha256"]==observed or previous["columns"]!=current["columns"]:continue
                    p=previous["profile"];q=current["profile"]
                    if p["signature"]!=q["signature"]:continue
                    pc=[c for h in p["rows"] for c in h["cells"]];qc=[c for h in q["rows"] for c in h["cells"]]
                    if len(pc)<3 or len(pc)!=len(qc):continue
                    shifts=[max(abs(x["bbox"][k]-y["bbox"][k]) for k in (0,2)) for x,y in zip(pc,qc)]
                    if max(shifts)>=3 and len(cross_matches)<8:
                        cross_matches.append({"previous":previous,"current":current,"max_axis_shift":max(shifts),"scope":"INDEPENDENT_ORIGINALS_SAME_EXPLICIT_LITERAL_PROFILE_DIFFERENT_AXES","semantic_identity":"NOT_ESTABLISHED","continuation":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"})
                if len(cross_profiles)<1024:cross_profiles.append(current)
        out["state"]="BOUNDED_SCOPE_OBSERVED"
    except (OSError,ValueError,RuntimeError,IndexError,PdfminerException,subprocess.TimeoutExpired) as e:out.update(state="HOLD",reason=str(e)[:160])
    finally:
        path.unlink(missing_ok=True)
        print("PI_REMAINING_STRUCTURAL_SCOPE="+json.dumps(out,ensure_ascii=False),flush=True)

if "--shifted-profile-scope" in sys.argv:
    print("PI_CROSS_SOURCE_SHIFTED_PROFILE="+json.dumps({"profiles":len(cross_profiles),"matches":cross_matches,"numeric_admission":0,"production_admission":"DENIED"},ensure_ascii=False),flush=True)
