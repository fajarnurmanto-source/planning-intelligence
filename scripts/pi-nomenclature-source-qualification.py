"""Bounded CI-only original acquisition; no owner storage, login, OCR or admission.
Observe the exact public response. A failed source, redirect, non-PDF or
unreadable cover remains a hold. No retry via access-control workarounds."""
import hashlib,json,os,re,subprocess,sys
from pathlib import Path
from urllib.parse import urlsplit

LIMIT=80*1024*1024
HOSTS={"peraturan.bpk.go.id","bappeda.bengkaliskab.go.id","bpkad.padang.go.id","bapperida.jambikota.go.id","dinkes.deliserdangkab.go.id","bpbd.ciamiskab.go.id","prokopim.mahakamulukab.go.id","dinsos.tarakankota.go.id"}
def norm(s):return " ".join(s.upper().split())
def safe(url):
    p=urlsplit(url)
    return p.scheme=="https" and p.hostname in HOSTS and not p.username and not p.password and p.port is None
def run(args,timeout):
    return subprocess.run(args,capture_output=True,timeout=timeout,check=False)
def matches(text,number,year):
    # Restrict to a heading (not a reference appearing inside the body).
    n=r"\s*".join(re.escape(c) for c in number)
    return bool(re.search(r"(?:PERATURAN|KEPUTUSAN)\s+MENTERI\s+DALAM\s+NEGERI(?:\s+REPUBLIK\s+INDONESIA)?\s+NOMOR\s+"+n+r"\s+TAHUN\s+"+str(year)+r"\b",norm(text)[:1800]))
def probe(s,tmp):
    r={"id":s["id"],"instrument_id":s.get("instrument_id",s["id"]),"url":s["url"],"metadata_url":s["metadata_url"],
       "state":"EXTERNAL_SOURCE_HOLD","source_sha256":None,"cover_identity":"NOT_ESTABLISHED",
       "effective_date":None,"applicable_planning_periods":None,"legal_applicability":"NOT_ASSESSED",
       "numeric_admission":0,"production_admission":"DENIED","clause_candidates":[]}
    p=tmp/(s["id"]+".pdf")
    try:
        if not safe(s["url"]) or not safe(s["metadata_url"]):raise ValueError("SOURCE_SCOPE")
        q=run(["curl","--fail","--silent","--show-error","--proto","=https",
               "--connect-timeout","10","--max-time","120","--max-filesize",str(LIMIT),
               "--output",str(p),"--write-out","%{http_code}",s["url"]],125)
        r.update(curl_exit=q.returncode,http=q.stdout.decode("ascii",errors="replace"))
        if q.returncode or r["http"]!="200" or not p.is_file():return r
        with p.open("rb") as f:
            if f.read(5)!=b"%PDF-" or not 0<p.stat().st_size<=LIMIT:
                r["state"]="SOURCE_FORMAT_HOLD";return r
        with p.open("rb") as f:sha=hashlib.file_digest(f,"sha256").hexdigest().upper()
        r.update(source_sha256=sha,bytes=p.stat().st_size)
        if s.get("expected_sha256") and s["expected_sha256"]!=sha:
            r["state"]="SOURCE_CHANGED_HOLD";return r
        q=run(["pdfinfo",str(p)],25)
        m=re.search(rb"(?m)^Pages:\s*(\d+)",q.stdout)
        if q.returncode or not m or not 1<=int(m[1])<=10000:
            r["state"]="PDF_METADATA_HOLD";return r
        pages=int(m[1]);r["physical_pages"]=pages
        r["observed_pages"]=[];cover=False
        for page in range(1,min(8,pages)+1):
            q=run(["pdftotext","-f",str(page),"-l",str(page),"-layout",str(p),"-"],15)
            if q.returncode or len(q.stdout)>262144:continue
            raw=q.stdout.decode("utf-8",errors="replace")
            if "\ufffd" in raw:continue
            digest=hashlib.sha256(raw.encode("utf8")).hexdigest().upper()
            r["observed_pages"].append({"page":page,"text_sha256":digest,"nonempty":bool(raw.strip())})
            if page<=2 and matches(raw,s["number"],s["year"]):cover=True;r["cover_page"]=page
            for line in raw.splitlines():
                line=" ".join(line.split())
                if not line or len(line)>280:continue
                if re.search(r"\b(?:mulai berlaku|berlaku pada tanggal|ditetapkan pada tanggal|diundangkan pada tanggal|tahun anggaran)\b",line,re.I):
                    if len(r["clause_candidates"])<20:r["clause_candidates"].append({"page":page,"text_sha256":digest,"literal":line,"state":"LITERAL_REVIEW_REQUIRED"})
        with p.open("rb") as f:
            if hashlib.file_digest(f,"sha256").hexdigest().upper()!=sha:
                r["state"]="SOURCE_CHANGED_HOLD";return r
        r["cover_identity"]="LITERAL_HEADING_CANDIDATE" if cover else "NOT_ESTABLISHED"
        r["state"]="PDF_BYTES_OBSERVED_COVER_MATCH" if cover else "PDF_BYTES_OBSERVED_IDENTITY_HOLD"
        # Only an exact, already observed PDF with empty native cover text
        # receives a bounded OCR fallback. Never interpret all annex pages.
        if not cover and s.get("ocr_cover_if_native_empty") and s.get("expected_sha256")==sha:
            r["ocr_cover_candidates"]=[]
            for page in [x["page"] for x in r["observed_pages"] if x["page"]<=2 and not x["nonempty"]]:
                prefix=tmp/(s["id"]+"-cover-"+str(page))
                png=prefix.with_suffix(".png")
                try:
                    q=run(["pdftoppm","-f",str(page),"-l",str(page),"-r","180","-png","-singlefile",str(p),str(prefix)],30)
                    if q.returncode or not png.is_file() or png.stat().st_size>16*1024*1024:continue
                    q=run(["tesseract",str(png),"stdout","-l","ind","--psm","3"],45)
                    if q.returncode or len(q.stdout)>65536:continue
                    raw=q.stdout.decode("utf8",errors="replace")
                    hit=matches(raw,s["number"],s["year"])
                    with png.open("rb") as f:image_hash=hashlib.file_digest(f,"sha256").hexdigest().upper()
                    r["ocr_cover_candidates"].append({"page":page,"raster_sha256":image_hash,"ocr_text_sha256":hashlib.sha256(q.stdout).hexdigest().upper(),
                        "heading_match":hit,"basis":"TESSERACT_IND_180_DPI_NOT_VISUALLY_CERTIFIED"})
                    if hit:r["cover_identity"]="OCR_HEADING_CANDIDATE";r["cover_page"]=page;r["state"]="PDF_BYTES_OBSERVED_OCR_HEADING_CANDIDATE";break
                finally:png.unlink(missing_ok=True)
            with p.open("rb") as f:
                if hashlib.file_digest(f,"sha256").hexdigest().upper()!=sha:r["state"]="SOURCE_CHANGED_HOLD"
        return r
    except (OSError,ValueError,subprocess.TimeoutExpired) as e:
        r["state"]="ACQUISITION_OR_INSPECTION_HOLD";r["error_type"]=type(e).__name__;return r
    finally:
        p.unlink(missing_ok=True)
def main():
    if os.environ.get("GITHUB_ACTIONS")!="true" or len(sys.argv)!=2:raise SystemExit(2)
    root=Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    data=json.loads((Path(__file__).resolve().parents[1]/"qualification/nomenclature-version-discovery-20261213/sources.json").read_text())
    rows=[s for s in data["sources"] if s["id"]==sys.argv[1]]
    if len(rows)!=1:raise SystemExit(2)
    # Small built-in negative/positive heading regression; no false match
    # on a document merely citing the target instrument in its body.
    assert matches("KEPUTUSAN MENTERI DALAM NEGERI NOMOR 900.1 - 861 TAHUN 2026","900.1-861",2026)
    assert not matches("Menimbang: Nomor 900.1-861 Tahun 2026","900.1-861",2026)
    assert not matches("KEPUTUSAN MENTERI DALAM NEGERI NOMOR 900.1-861 TAHUN 2025","900.1-861",2026)
    r=probe(rows[0],root)
    print("PI_NOMENCLATURE_ORIGINAL_OBSERVATION="+json.dumps(r,ensure_ascii=False),flush=True)
    (root/"nomenclature-source-receipt.json").write_text(json.dumps(r,ensure_ascii=False,indent=2),encoding="utf8")
    raise SystemExit(0 if r["state"] in ("PDF_BYTES_OBSERVED_COVER_MATCH","PDF_BYTES_OBSERVED_OCR_HEADING_CANDIDATE") else 1)
if __name__=="__main__":main()
