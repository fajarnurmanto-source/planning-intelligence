"""Bounded CI-only original acquisition; no owner storage, login, OCR or admission.
Observe the exact public response. A failed source, redirect, non-PDF or
unreadable cover remains a hold. No retry via access-control workarounds."""
import hashlib,json,os,re,subprocess,sys
from pathlib import Path
from urllib.parse import urlsplit

LIMIT=80*1024*1024
HOSTS={"sipd-ri.kemendagri.go.id","bappelitbangda.bulukumbakab.go.id","peraturan.bpk.go.id","bappeda.bengkaliskab.go.id","bpkad.padang.go.id","bapperida.jambikota.go.id","dinkes.deliserdangkab.go.id","bpbd.ciamiskab.go.id","prokopim.mahakamulukab.go.id","dinsos.tarakankota.go.id"}
def norm(s):return " ".join(s.upper().split())
def safe(url):
    p=urlsplit(url)
    return p.scheme=="https" and p.hostname in HOSTS and not p.username and not p.password and p.port is None
def run(args,timeout):
    return subprocess.run(args,capture_output=True,timeout=timeout,check=False)
def matches(text,number,year):
    # Restrict to a heading (not a reference appearing inside the body).
    # Printed en/em dash and Unicode minus are punctuation variants of the
    # literal instrument-number separator, not fuzzy digit substitutions.
    n=r"\s*".join(r"[-\u2010\u2011\u2012\u2013\u2014\u2212]" if c=="-" else re.escape(c) for c in number)
    return bool(re.search(r"(?:PERATURAN|KEPUTUSAN)\s+MENTERI\s+DALAM\s+NEGERI(?:\s+REPUBLIK\s+INDONESIA)?\s+NOMOR\s+"+n+r"\s+TAHUN\s+"+str(year)+r"\b",norm(text)[:1800]))
def clause_candidates(raw,page,digest,basis,raster_sha256=None):
    # Capture bounded verbatim line windows, not inferred effective dates.
    lines=raw.splitlines()
    result=[]
    pattern=r"\b(?:mulai berlaku|berlaku pada tanggal|ditetapkan pada tanggal|diundangkan pada tanggal|tahun anggaran|ketentuan peralihan|sejak tanggal|pada saat keputusan)\b"
    for i,line in enumerate(lines):
        window=" ".join(" ".join(lines[i:i+3]).split())
        if not window or len(window)>600 or not re.search(pattern,window,re.I):continue
        if not re.search(pattern," ".join(lines[i:i+2]),re.I):continue
        candidate={"page":page,"text_sha256":digest,"literal":window,"line_start":i+1,"line_end":min(i+3,len(lines)),
                   "basis":basis,"state":"LITERAL_REVIEW_REQUIRED"}
        if raster_sha256:candidate["raster_sha256"]=raster_sha256
        result.append(candidate)
        if len(result)>=12:break
    return result

def probe(s,tmp):
    r={"id":s["id"],"instrument_id":s.get("instrument_id",s["id"]),"url":s["url"],"metadata_url":s["metadata_url"],
       "state":"EXTERNAL_SOURCE_HOLD","source_sha256":None,"cover_identity":"NOT_ESTABLISHED",
       "effective_date":None,"applicable_planning_periods":None,"legal_applicability":"NOT_ASSESSED",
       "numeric_admission":0,"production_admission":"DENIED","clause_candidates":[]}
    p=tmp/(s["id"]+".pdf")
    try:
        # Explicit exact public-copy exception, not a government-domain or
        # authenticated original claim. No redirects or access workarounds.
        public_copy=(s.get("id")=="KMD-861-2026-WAMENA-PUBLIC-COPY"
                     and s.get("instrument_id")=="KMD-861-2026"
                     and s["url"]=="https://samsatwamena.id/download.php?id=19"
                     and s["metadata_url"]=="https://samsatwamena.id/?page=peraturan"
                     and s.get("source_provenance")=="PUBLIC_COPY_NOT_AUTHENTICATED")
        if not public_copy and (not safe(s["url"]) or not safe(s["metadata_url"])):raise ValueError("SOURCE_SCOPE")
        if public_copy:r.update(source_provenance="PUBLIC_COPY_NOT_AUTHENTICATED",primary_text_verified=False,annex_code_membership="NOT_VERIFIED")
        if s.get("id")=="KMD-861-2026-SIPD":
            r.update(source_provenance="MINISTRY_DOMAIN_REFERRAL_CANDIDATE",
                     primary_text_verified=False,annex_code_membership="NOT_VERIFIED",
                     compared_public_copy_sha256="B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD")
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
        if "compared_public_copy_sha256" in r:
            r["exact_public_copy_byte_match"]=sha==r["compared_public_copy_sha256"]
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
            r["clause_candidates"].extend(clause_candidates(raw,page,digest,"NATIVE_PDF_TEXT")[:max(0,20-len(r["clause_candidates"]))])
        with p.open("rb") as f:
            if hashlib.file_digest(f,"sha256").hexdigest().upper()!=sha:
                r["state"]="SOURCE_CHANGED_HOLD";return r
        r["cover_identity"]="LITERAL_HEADING_CANDIDATE" if cover else "NOT_ESTABLISHED"
        r["state"]="PDF_BYTES_OBSERVED_COVER_MATCH" if cover else "PDF_BYTES_OBSERVED_IDENTITY_HOLD"
        # Only an exact, already observed PDF with empty native cover text
        # receives a bounded OCR fallback. Never interpret all annex pages.
        if not cover and s.get("ocr_cover_if_native_empty") and s.get("expected_sha256")==sha:
            r["ocr_cover_candidates"]=[]
            for page in [x["page"] for x in r["observed_pages"] if x["page"]<=(5 if public_copy else 4) and not x["nonempty"]]:
                prefix=tmp/(s["id"]+"-cover-"+str(page))
                png=prefix.with_suffix(".png")
                try:
                    q=run(["pdftoppm","-f",str(page),"-l",str(page),"-r","180","-png","-singlefile",str(p),str(prefix)],30)
                    if q.returncode or not png.is_file() or png.stat().st_size>16*1024*1024:continue
                    q=run(["tesseract",str(png),"stdout","-l","ind","--psm","3"],45)
                    if q.returncode or len(q.stdout)>65536:continue
                    raw=q.stdout.decode("utf8",errors="replace")
                    if "\ufffd" in raw:continue
                    hit=page<=2 and matches(raw,s["number"],s["year"])
                    with png.open("rb") as f:image_hash=hashlib.file_digest(f,"sha256").hexdigest().upper()
                    r["ocr_cover_candidates"].append({"page":page,"raster_sha256":image_hash,"ocr_text_sha256":hashlib.sha256(q.stdout).hexdigest().upper(),
                        "heading_match":hit,"basis":"TESSERACT_IND_180_DPI_NOT_VISUALLY_CERTIFIED"})
                    r["clause_candidates"].extend(clause_candidates(raw,page,hashlib.sha256(q.stdout).hexdigest().upper(),"OCR_NOT_VISUALLY_CERTIFIED",image_hash)[:max(0,20-len(r["clause_candidates"]))])
                    if public_copy:
                        # Preserve limited OCR diagnostics rather than relaxing the
                        # heading matcher or treating a body mention as identity.
                        if page<=2:
                            r.setdefault("public_copy_heading_diagnostics",[]).append({
                                "page":page,"basis":"TESSERACT_IND_180_DPI_PSM3",
                                "literal_prefix":" ".join(raw.split())[:600],
                                "raster_sha256":image_hash,
                                "ocr_text_sha256":hashlib.sha256(q.stdout).hexdigest().upper(),
                                "heading_match":hit})
                            if not hit:
                                alt=run(["tesseract",str(png),"stdout","-l","ind","--psm","6"],45)
                                if not alt.returncode and len(alt.stdout)<=65536:
                                    alt_text=alt.stdout.decode("utf8",errors="replace")
                                    if "\ufffd" not in alt_text:
                                        alt_hit=matches(alt_text,s["number"],s["year"])
                                        r["public_copy_heading_diagnostics"].append({
                                            "page":page,"basis":"TESSERACT_IND_180_DPI_PSM6",
                                            "literal_prefix":" ".join(alt_text.split())[:600],
                                            "raster_sha256":image_hash,
                                            "ocr_text_sha256":hashlib.sha256(alt.stdout).hexdigest().upper(),
                                            "heading_match":alt_hit})
                                        if alt_hit:
                                            r["cover_identity"]="OCR_HEADING_CANDIDATE";r["cover_page"]=page
                                            r["state"]="PDF_BYTES_OBSERVED_OCR_HEADING_CANDIDATE"
                        if page in (4,5):
                            role_pattern=r"penonaktifan|perencanaan|penganggaran|pelaporan|penyajian laporan|ditetapkan|7\s+Mei\s+2026"
                            lines=raw.splitlines()
                            for i,line in enumerate(lines):
                                if not re.search(role_pattern,line,re.I):continue
                                literal=" ".join(" ".join(lines[max(0,i-1):i+3]).split())
                                if not literal or len(literal)>600:continue
                                items=r.setdefault("public_copy_transition_diagnostics",[])
                                if len(items)>=24:break
                                if any(x["page"]==page and x["literal"]==literal for x in items):continue
                                items.append({"page":page,"literal":literal,"line_start":max(0,i-1)+1,
                                    "line_end":min(i+3,len(lines)),"raster_sha256":image_hash,
                                    "ocr_text_sha256":hashlib.sha256(q.stdout).hexdigest().upper(),
                                    "state":"LITERAL_REVIEW_REQUIRED"})
                    if hit and r["cover_identity"]!="OCR_HEADING_CANDIDATE":
                        r["cover_identity"]="OCR_HEADING_CANDIDATE";r["cover_page"]=page;r["state"]="PDF_BYTES_OBSERVED_OCR_HEADING_CANDIDATE"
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
    assert matches("SALINAN KEPUTUSAN MENTERI DALAM NEGERI NOMOR 900.1 — 861 TAHUN 2026","900.1-861",2026)
    assert not matches("KEPUTUSAN MENTERI DALAM NEGERI NOMOR 900.1 — 681 TAHUN 2026","900.1-861",2026)
    assert not matches("KEPUTUSAN MENTERI DALAM NEGERI NOMOR 900.1 / 861 TAHUN 2026","900.1-861",2026)
    assert not matches("Menimbang: Nomor 900.1 — 861 Tahun 2026","900.1-861",2026)
    assert not matches("Menimbang: Nomor 900.1-861 Tahun 2026","900.1-861",2026)
    assert not matches("KEPUTUSAN MENTERI DALAM NEGERI NOMOR 900.1-861 TAHUN 2025","900.1-861",2026)
    sample=clause_candidates("Keputusan ini mulai\nberlaku pada tanggal ditetapkan.\nDitetapkan di Jakarta",3,"A"*64,"OCR_NOT_VISUALLY_CERTIFIED","B"*64)
    assert sample and sample[0]["page"]==3 and sample[0]["raster_sha256"]=="B"*64
    assert not clause_candidates("Daftar kode kegiatan",5,"A"*64,"NATIVE_PDF_TEXT")
    r=probe(rows[0],root)
    print("PI_NOMENCLATURE_ORIGINAL_OBSERVATION="+json.dumps(r,ensure_ascii=False),flush=True)
    (root/"nomenclature-source-receipt.json").write_text(json.dumps(r,ensure_ascii=False,indent=2),encoding="utf8")
    raise SystemExit(0 if r["state"] in ("PDF_BYTES_OBSERVED_COVER_MATCH","PDF_BYTES_OBSERVED_OCR_HEADING_CANDIDATE") else 1)
if __name__=="__main__":main()
