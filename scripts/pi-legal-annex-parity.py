"""Compare selected OPD PDF pages with legally published annexes.
Exact normalized page text under two parsers is evidence of selected-page parity,
never proof of whole-document equivalence, signature validity, or measurement scope."""
import hashlib,json,re,subprocess,sys,time
from pathlib import Path
import fitz,pdfplumber
root=Path(sys.argv[1])
cases=[
 ("RENJA-2026","https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf","4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901",[1,3,50,58,81],"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405042.pdf","42","2026"),
 ("RENSTRA-2025-2029","https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD",[1,81,101,112],"https://jdih.jogjakota.go.id/asset/naskah/2025pw3405047.pdf","47","2025")]
def digest(p):
    with p.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def text_hash(s):return hashlib.sha256(" ".join((s or "").split()).encode()).hexdigest().upper()
def acquire(url,path,cap):
    r=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","120","--max-filesize",str(cap),"-o",str(path),url],capture_output=True,timeout=130)
    if r.returncode or not path.is_file() or path.stat().st_size>cap:raise ValueError("BOUNDED_SOURCE_ACQUISITION_HOLD_CURL_"+str(r.returncode)+"_"+r.stderr.decode(errors="replace")[:110])
def native_text(p):return p.get_text("text",sort=True)
for name,url,pin,pages,legal_url,number,year in cases:
    original=root/(name+"-opd.pdf");legal=root/(name+"-legal.pdf")
    out={"case":name,"original_url":url,"legal_url":legal_url,"state":"ACQUISITION_HOLD","whole_document_identity":"NOT_ESTABLISHED","legal_signature":"NOT_VERIFIED","measurement_scope":"NOT_ESTABLISHED","numeric_admission":0,"production_admission":"DENIED"}
    try:
        acquire(url,original,20*1024*1024)
        if digest(original)!=pin:raise ValueError("OPD_SOURCE_PIN_HOLD")
        out["original_sha256"]=pin
        acquire(legal_url,legal,160*1024*1024)
        legal_pin=digest(legal);out["legal_sha256"]=legal_pin;out["legal_bytes"]=legal.stat().st_size
        if name=="RENSTRA-2025-2029" and legal_pin!="10FF7F1CF7353B3CF6BDABB9AA3C1BCE62639720DA894877601C2C988010F224":raise ValueError("LEGAL_SOURCE_PIN_DRIFT_HOLD")
        with fitz.open(original) as d,fitz.open(legal) as ld:
            if not 1<=len(ld)<=12000:raise ValueError("LEGAL_PAGE_SCOPE_HOLD")
            out["legal_physical_pages"]=len(ld)
            title=" ".join(ld[0].get_text().split())
            if not re.search(r"\bNOMOR\s+"+number+r"\s+TAHUN\s+2025\b",title,re.I):raise ValueError("LEGAL_HEADER_LITERAL_HOLD")
            target={i:text_hash(native_text(d[i-1])) for i in pages}
            if len(set(target.values()))!=len(target):raise ValueError("OPD_PAGE_FINGERPRINT_AMBIGUOUS")
            reverse={v:k for k,v in target.items()};hits={i:[] for i in pages};scanned=0;started=time.monotonic()
            for i,p in enumerate(ld):
                if time.monotonic()-started>150:break
                h=text_hash(native_text(p));scanned+=1
                if h in reverse:hits[reverse[h]].append(i+1)
            out.update(pages_screened=scanned,complete_scan=scanned==len(ld),native_page_candidates=hits)
        confirmed=[]
        if name=="RENSTRA-2025-2029" and out["complete_scan"] and all(len(hits[n])==1 and hits[n][0]-n==1289 for n in pages):
            with fitz.open(original) as d,fitz.open(legal) as ld:
                count=len(d);pairs=[]
                if count==124 and 1289+count<=len(ld):
                    for n in range(1,count+1):
                        h=text_hash(native_text(d[n-1]));other=text_hash(native_text(ld[n+1288]))
                        if h==other and h!=text_hash(""):pairs.append(n)
                    out["contiguous_annex_native_text_review"]={"pages_examined":count,"exact_nonempty_pages":len(pairs),"mismatch_pages":[n for n in range(1,count+1) if n not in pairs],"offset":1289,"whole_document_identity":"NOT_ESTABLISHED"}
        with pdfplumber.open(original) as d,pdfplumber.open(legal) as ld:
            for n,targets in hits.items():
                if len(targets)!=1:continue
                a=d.pages[n-1];b=ld.pages[targets[0]-1]
                h1=text_hash(a.extract_text());h2=text_hash(b.extract_text())
                if h1==h2 and h1!=text_hash("") and abs(a.width-b.width)<=1 and abs(a.height-b.height)<=1:
                    confirmed.append({"opd_page":n,"legal_page":targets[0],"native_text_sha256":target[n],"independent_text_sha256":h1,"state":"EXACT_SELECTED_DUAL_PARSER_PAGE_TEXT_PARITY"})
                # Release page caches for this bounded query.
                a.close();b.close()
            # Full interval verification is separately bounded and only
            # follows an exact consistent offset, never a fuzzy page match.
            interval=out.get("contiguous_annex_native_text_review")
            if interval and interval["exact_nonempty_pages"]==interval["pages_examined"]:
                matched=[];mismatched=[];examined=0;started=time.monotonic()
                for n in range(1,interval["pages_examined"]+1):
                    if time.monotonic()-started>120:break
                    a=d.pages[n-1];b=ld.pages[n+interval["offset"]-1]
                    h1=text_hash(a.extract_text());h2=text_hash(b.extract_text())
                    examined+=1
                    if h1==h2 and h1!=text_hash("") and abs(a.width-b.width)<=1 and abs(a.height-b.height)<=1:
                        matched.append({"opd_page":n,"legal_page":n+interval["offset"],"independent_text_sha256":h1})
                    else:mismatched.append(n)
                    a.close();b.close()
                out["contiguous_annex_independent_text_review"]={"pages_examined":examined,"expected_pages":interval["pages_examined"],"exact_nonempty_pages":len(matched),"mismatch_pages":mismatched,"complete_scope":examined==interval["pages_examined"],"references":matched,"scope":"NORMALIZED_TEXT_AND_PAGE_DIMENSIONS_ONLY","whole_document_identity":"NOT_ESTABLISHED","legal_signature":"NOT_VERIFIED"}
        if digest(original)!=pin or digest(legal)!=legal_pin:raise ValueError("SOURCE_DRIFT_HOLD")
        out.update(state="SELECTED_ANNEX_PAGE_PARITY" if confirmed else "NO_EXACT_SELECTED_PAGE_PARITY",confirmed=confirmed)
    except (ValueError,OSError,RuntimeError,IndexError,subprocess.TimeoutExpired) as e:out["reason"]=str(e)[:160]
    finally:
        original.unlink(missing_ok=True);legal.unlink(missing_ok=True)
        print("PI_LEGAL_ANNEX_PARITY="+json.dumps(out),flush=True)
