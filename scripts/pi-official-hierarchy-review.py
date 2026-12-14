"""Pinned municipal hierarchy evidence, independent exact text and physical cells.
A literal label/code observation does not establish the effective national master."""
import hashlib,json,re,subprocess,sys,time
from pathlib import Path
import fitz,pdfplumber
from pdfplumber.utils.exceptions import PdfminerException
root=Path(sys.argv[1])
cases=[
 ("YOG-RENSTRA-ADOPTED","https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf","10FF7F1CF7353B3CF6BDABB9AA3C1BCE62639720DA894877601C2C988010F224",range(1375,1402)),
 ("SALATIGA-KMD3406","https://rkpd.salatiga.go.id/wp-content/uploads/2024/10/Kepmendagri-No-900.1.15.5-3406-Tahun-2024_476_1.pdf","3371D4ACD57C4B28D51FC613E6CA36F1DCBD334D41129A4A3D086868AA4A2A65",None)
]
def norm(t):return " ".join((t or "").split())
def sha(t):return hashlib.sha256(t.encode()).hexdigest().upper()
def digest(p):
    with p.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
patterns={
 "PROGRAM":re.compile(r"(?<!\w)program\s+pengelolaan\s+persampahan(?!\w)",re.I),
 "ACTIVITY":re.compile(r"(?<!\w)pengelolaan\s+sampah(?!\w)",re.I),
 "SUBACTIVITY":re.compile(r"(?<!\w)peningkatan\s+peran\s+serta\s+masyarakat\s+dalam\s+pengelolaan\s+persampahan(?!\w)",re.I)
}
codes={"PROGRAM":"2.11.11","ACTIVITY":"2.11.11.2.01","SUBACTIVITY":"2.11.11.2.01.0004"}
def code_cells(row,li,code):
    # Code may be held in a single cell or in adjacent physical code slots.
    # No carry-forward from previous rows.
    expected=code.split(".")
    for start in range(li):
        for end in range(start+1,min(li,start+6)+1):
            values=[norm(x) for x in row[start:end]]
            if not all(re.fullmatch(r"\d+(?:\.\d+)*",x) for x in values):continue
            if ".".join(values)==code:return list(range(start,end))
    return []
for name,url,pin,scope in cases:
    path=root/(name+"-hierarchy.pdf")
    out={"source":name,"source_url":url,"state":"ACQUISITION_HOLD","national_master_verified":False,"hierarchy_membership":"NOT_VERIFIED","legal_applicability":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"}
    try:
        r=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","100","--max-filesize","160000000","-o",str(path),url],capture_output=True,timeout=110)
        if r.returncode or digest(path)!=pin:raise ValueError("SOURCE_PIN_OR_TRANSPORT_HOLD")
        out["source_sha256"]=pin
        with fitz.open(path) as doc,pdfplumber.open(path) as ref:
            out["physical_pages"]=len(doc);scanned=0;nominated=[];observed=[];started=time.monotonic()
            for n in scope if scope is not None else range(1,len(doc)+1):
                if time.monotonic()-started>90:break
                p=doc[n-1];scanned+=1
                txt=norm(p.get_text("text"))
                if not patterns["SUBACTIVITY"].search(txt) and not patterns["PROGRAM"].search(txt):continue
                nominated.append(n)
                if len(nominated)>=24:break
            out.update(pages_screened=scanned,candidate_pages=nominated)
            for n in nominated:
                p=doc[n-1];rp=ref.pages[n-1]
                if p.rotation:rp.close();continue
                rtables=rp.find_tables()[:12]
                for t in p.find_tables().tables[:12]:
                    hits=[x for x in rtables if max(abs(a-b) for a,b in zip(t.bbox,x.bbox))<=2]
                    if len(hits)!=1:continue
                    rt=hits[0];a=t.extract();b=rt.extract()
                    if len(a)!=len(b) or len(b)>200:continue
                    for ri,row in enumerate(b):
                        if len(row)!=len(a[ri]) or len(row)>100:continue
                        for ci,label in enumerate(row):
                            label=norm(label)
                            for kind,pattern in patterns.items():
                                if not pattern.fullmatch(label) or norm(a[ri][ci])!=label:continue
                                indices=code_cells(row,ci,codes[kind])
                                if not indices:continue
                                pins=[]
                                for k in indices+[ci]:
                                    x=t.rows[ri].cells[k];y=rt.rows[ri].cells[k]
                                    if x is None or y is None or max(abs(u-v) for u,v in zip(x,y))>2 or norm(a[ri][k])!=norm(row[k]):break
                                    pins.append({"column":k+1,"literal":norm(row[k]),"bbox":list(y),"literal_sha256":sha(norm(row[k]))})
                                if len(pins)!=len(indices)+1:continue
                                observed.append({"kind":kind,"code":codes[kind],"page":n,"row":ri+1,"cells":pins,"state":"EXACT_DUAL_PARSER_SELECTED_ROW"})
                rp.close()
            out.update(state="SELECTED_HIERARCHY_LITERAL_REVIEW" if observed else "NO_SELECTED_EXACT_ROW",observations=observed[:32])
        if digest(path)!=pin:raise ValueError("SOURCE_DRIFT_HOLD")
    except (ValueError,OSError,RuntimeError,IndexError,PdfminerException,subprocess.TimeoutExpired) as e:out["reason"]=str(e)[:180]
    finally:
        path.unlink(missing_ok=True)
        print("PI_OFFICIAL_HIERARCHY_REVIEW="+json.dumps(out),flush=True)
