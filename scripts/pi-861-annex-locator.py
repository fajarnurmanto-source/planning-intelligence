"""CI-only locator review of exact observed public-copy annex, not legal membership."""
import hashlib,json,os,re,subprocess
from pathlib import Path

URL="https://samsatwamena.id/download.php?id=19"
PIN="B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD"
CODE=re.compile(r"(?<![\d.])2\s*\.?\s*11\s*\.?\s*11\s*\.?\s*2\s*\.?\s*01\s*\.?\s*0004(?![\d.])")
LABEL=re.compile(r"peningkatan\s+peran\s+serta\s+masyarakat\s+dalam\s+pengelolaan\s+persampahan",re.I)
STATUS=re.compile(r"\b(?:penonaktifan|nonaktif|dinonaktifkan|dihapus|perubahan|pemutakhiran)\b",re.I)
def run(args,timeout):
    return subprocess.run(args,capture_output=True,check=False,timeout=timeout)
def digest(path):
    with path.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def main():
    if os.environ.get("GITHUB_ACTIONS")!="true":raise SystemExit(2)
    root=Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    pdf=root/"pi-861-annex-public-copy.pdf"
    r={"schema":"PI_861_PUBLIC_COPY_ANNEX_LOCATOR_V1","instrument_id":"KMD-861-2026","source_url":URL,
       "source_sha256":None,"source_provenance":"PUBLIC_COPY_NOT_AUTHENTICATED","target_code":"2.11.11.2.01.0004",
       "physical_pages":None,"pages_scanned":0,"empty_native_pages":0,"candidate_page_count":0,
       "candidates":[],"scan_complete":False,"candidate_list_truncated":False,"state":"EXTERNAL_SOURCE_HOLD",
       "annex_code_membership":"NOT_VERIFIED","deactivation_status":"NOT_VERIFIED",
       "primary_text_verified":False,"legal_applicability":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"}
    try:
        q=run(["curl","--fail","--silent","--show-error","--proto","=https","--connect-timeout","15",
               "--max-time","120","--max-filesize",str(20*1024*1024),"--output",str(pdf),"--write-out","%{http_code}",URL],125)
        r.update(curl_exit=q.returncode,http=q.stdout.decode("ascii",errors="replace"))
        if q.returncode or r["http"]!="200" or not pdf.is_file():return
        with pdf.open("rb") as f:
            if f.read(5)!=b"%PDF-" or not 0<pdf.stat().st_size<=20*1024*1024:
                r["state"]="SOURCE_FORMAT_HOLD";return
        r["source_sha256"]=digest(pdf)
        if r["source_sha256"]!=PIN:r["state"]="SOURCE_CHANGED_HOLD";return
        q=run(["pdfinfo",str(pdf)],30)
        m=re.search(rb"(?m)^Pages:\s*(\d+)",q.stdout)
        if q.returncode or not m or int(m[1])!=2684:r["state"]="PDF_METADATA_HOLD";return
        r["physical_pages"]=2684
        r["state"]="EXACT_PUBLIC_COPY_NATIVE_LOCATOR_REVIEW_REQUIRED"
        for first in range(6,2685,32):
            last=min(first+31,2684)
            q=run(["pdftotext","-f",str(first),"-l",str(last),"-layout",str(pdf),"-"],30)
            if q.returncode or len(q.stdout)>8*1024*1024:r["state"]="NATIVE_RANGE_SCAN_HOLD";break
            parts=q.stdout.split(b"\f")
            if parts and parts[-1]==b"":parts.pop()
            if len(parts)!=last-first+1:r["state"]="PAGE_BOUNDARY_HOLD";break
            for page,raw in enumerate(parts,first):
                r["pages_scanned"]+=1
                text=raw.decode("utf8",errors="replace")
                norm=" ".join(text.split())
                if not norm:r["empty_native_pages"]+=1;continue
                code=bool(CODE.search(norm));label=bool(LABEL.search(norm))
                if not(code or label):continue
                r["candidate_page_count"]+=1
                if len(r["candidates"])>=32:r["candidate_list_truncated"]=True;continue
                lines=text.splitlines()
                windows=[]
                for i,line in enumerate(lines):
                    window=" ".join(" ".join(lines[max(0,i-1):i+3]).split())
                    if not (CODE.search(window) or LABEL.search(window)):continue
                    if len(window)>1000 or len(windows)>=8:continue
                    if any(x["literal"]==window for x in windows):continue
                    windows.append({"line_start":max(0,i-1)+1,"line_end":min(i+3,len(lines)),
                                    "literal":window,"status_word_candidate":bool(STATUS.search(window))})
                r["candidates"].append({"page":page,"code_literal_candidate":code,"label_literal_candidate":label,
                    "native_text_sha256":hashlib.sha256(raw).hexdigest().upper(),"windows":windows,
                    "state":"PAGE_LOCATOR_ONLY_NOT_ANNEX_ROW_BINDING"})
        r["scan_complete"]=r["pages_scanned"]==2679
        if digest(pdf)!=PIN:
            r["state"]="SOURCE_CHANGED_HOLD";r["scan_complete"]=False;r["candidates"]=[]
    except (OSError,ValueError,subprocess.TimeoutExpired) as e:
        r["state"]="ACQUISITION_OR_INSPECTION_HOLD";r["error_type"]=type(e).__name__
    finally:
        pdf.unlink(missing_ok=True)
        (root/"pi-861-annex-locator.json").write_text(json.dumps(r,ensure_ascii=False,indent=2),encoding="utf8")
        print("PI_861_ANNEX_LOCATOR="+json.dumps(r,ensure_ascii=False),flush=True)
if __name__=="__main__":
    assert CODE.search("2.11.11.2.01.0004")
    assert not CODE.search("2.11.11.2.01.0005")
    main()
