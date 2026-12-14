"""Bounded independent operational-definition evidence, not an OPD crosswalk."""
import hashlib,json,re,subprocess,sys
from pathlib import Path
import fitz,pdfplumber
from pdfplumber.utils.exceptions import PdfminerException
root=Path(sys.argv[1])
sources=[
 ("YOG-RENSTRA","https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD",list(range(117,125)),"YOGYAKARTA"),
 ("LUMAJANG-LKJ","https://sakip.lumajangkab.go.id/sakip/dlh/2026/lkj-2025-dlh-pokinpdf.pdf",None,[52,53,54],"LUMAJANG"),
 ("BLITAR-RENSTRA","https://sakip.blitarkota.go.id/sakip/assets/dokumen/opd/2bc7c12c6aca3211ca4362c339b473ea.pdf",None,[98,99,100],"BLITAR")]
def norm(s):return " ".join((s or "").split())
def sha(s):return hashlib.sha256(s.encode()).hexdigest().upper()
def review(native,independent):
    a=native.extract();b=independent.extract()
    if not a or len(a)!=len(b) or len(a)>200:return []
    if any(len(x)!=len(y) for x,y in zip(a,b)):return []
    out=[]
    for hi,row in enumerate(b[:5]):
        for ci,cell in enumerate(row):
            if not re.fullmatch(r"(?:formulasi perhitungan\s*/\s*)?definisi operasional",norm(cell),re.I):continue
            if norm(a[hi][ci])!=norm(cell):continue
            for ri in range(hi+1,len(b)):
                if ci>=len(b[ri]):continue
                definition=norm(b[ri][ci])
                if not 12<=len(definition)<=1000 or definition!=norm(a[ri][ci]):continue
                for li,label in enumerate(b[ri][:ci]):
                    label=norm(label)
                    if not re.match(r"jumlah masyarakat,?\s+kelompok masyarakat\b",label,re.I):continue
                    if not re.search(r"pengelolaan sampah berbasis masyarakat",label,re.I) or label!=norm(a[ri][li]):continue
                    boxes=[]
                    for r,c in [(hi,ci),(ri,li),(ri,ci)]:
                        x=native.rows[r].cells[c];y=independent.rows[r].cells[c]
                        if x is None or y is None or max(abs(u-v) for u,v in zip(x,y))>2:break
                        boxes.append(list(y))
                    if len(boxes)!=3:continue
                    out.append({"header_row":hi+1,"row":ri+1,"indicator_column":li+1,"definition_column":ci+1,"indicator":label,"definition":definition,"definition_sha256":sha(definition),"physical_boxes":boxes})
    return out
for name,url,pin,pages,jurisdiction in sources:
    p=root/(name+"-definition.pdf")
    out={"source":name,"url":url,"jurisdiction":jurisdiction,"state":"ACQUISITION_HOLD","definition_binding":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"}
    try:
        r=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","60","--max-filesize","20971520","-o",str(p),url],capture_output=True,timeout=70)
        if r.returncode or not p.is_file():raise ValueError("SOURCE_HOLD")
        with p.open("rb") as f:observed=hashlib.file_digest(f,"sha256").hexdigest().upper()
        if pin and pin!=observed:raise ValueError("SOURCE_PIN_HOLD")
        out.update(source_sha256=observed,source_pin="PREVIOUSLY_PINNED" if pin else "OBSERVED_THIS_RUN")
        matches=[]
        with fitz.open(p) as d,pdfplumber.open(p) as ref:
            out["physical_pages"]=len(d)
            for n in pages:
                if not 1<=n<=len(d) or d[n-1].rotation:continue
                for t in d[n-1].find_tables().tables[:12]:
                    refs=[x for x in ref.pages[n-1].find_tables() if max(abs(u-v) for u,v in zip(t.bbox,x.bbox))<=2]
                    if len(refs)!=1:continue
                    matches.extend({"page":n,**m} for m in review(t,refs[0]))
        with p.open("rb") as f:
            if hashlib.file_digest(f,"sha256").hexdigest().upper()!=observed:raise ValueError("SOURCE_DRIFT")
        out.update(state="EXACT_SELECTED_DEFINITION_CELL_CANDIDATE" if matches else "NO_SELECTED_DEFINITION_CELL_MATCH",references=matches,selected_pages=pages)
    except PdfminerException as e:out.update(state='INDEPENDENT_PDF_PARSER_HOLD',reason=str(e)[:160])
    except (OSError,ValueError,RuntimeError,IndexError,subprocess.TimeoutExpired) as e:out["reason"]=str(e)[:160]
    finally:
        p.unlink(missing_ok=True)
        print("PI_OPERATIONAL_DEFINITION_REVIEW="+json.dumps(out,ensure_ascii=False),flush=True)
