"""CI-only bounded public RKPD source/locator discovery; never admit a target."""
import hashlib
import json
import os
import re
import subprocess
from pathlib import Path

URL = "https://jdih.jogjakota.go.id/asset/naskah/2025pw3405034.pdf"
METADATA = "https://jdih.jogjakota.go.id/home/produk_hukum/detail/3758"
LIMIT = 160 * 1024 * 1024
CODE = re.compile(r"(?<!\d)2\s*\.?\s*11\s*\.?\s*11\s*\.?\s*2\s*\.?\s*01\s*\.?\s*0004(?!\d)")
LABEL = re.compile(r"peningkatan\s+peran\s+serta\s+masyarakat\s+dalam\s+pengelolaan\s+persampahan", re.I)
INDICATOR = re.compile(r"jumlah\s+masyarakat[,\s]+kelompok\s+masyarakat\s+atau\s+para\s+pihak\s+lainnya", re.I)

def run(args, timeout):
    return subprocess.run(args, capture_output=True, check=False, timeout=timeout)

def main():
    if os.environ.get("GITHUB_ACTIONS") != "true":
        raise SystemExit(2)
    root = Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    pdf = root / "pi-rkpd-2026-source.pdf"
    receipt = {
        "schema": "PI_THIRD_PLANNING_SOURCE_LOCATOR_REVIEW_V1", "artifact_type": "RKPD",
        "source_url": URL, "metadata_url": METADATA, "target_year": 2026,
        "target_code": "2.11.11.2.01.0004", "state": "EXTERNAL_SOURCE_HOLD",
        "source_sha256": None, "physical_pages": None, "pages_scanned": 0,
        "candidate_pages": [], "scan_complete": False, "semantic_identity": "NOT_ESTABLISHED",
        "target_binding": "NOT_VERIFIED", "legal_applicability": "NOT_ASSESSED",
        "numeric_admission": 0, "production_admission": "DENIED"
    }
    try:
        q = run(["curl","--fail","--silent","--show-error","--proto","=https",
                 "--connect-timeout","15","--max-time","120","--max-filesize",str(LIMIT),
                 "--output",str(pdf),"--write-out","%{http_code}",URL],125)
        receipt.update(curl_exit=q.returncode,http=q.stdout.decode("ascii",errors="replace"))
        if q.returncode or receipt["http"] != "200" or not pdf.is_file():
            return
        with pdf.open("rb") as f:
            if f.read(5) != b"%PDF-" or not 0 < pdf.stat().st_size <= LIMIT:
                receipt["state"]="SOURCE_FORMAT_HOLD"
                return
            f.seek(0)
            receipt["source_sha256"]=hashlib.file_digest(f,"sha256").hexdigest().upper()
        receipt["bytes"]=pdf.stat().st_size
        q=run(["pdfinfo",str(pdf)],30)
        m=re.search(rb"(?m)^Pages:\s*(\d+)",q.stdout)
        if q.returncode or not m or not 1<=int(m[1])<=10000:
            receipt["state"]="PDF_METADATA_HOLD"
            return
        pages=int(m[1]);receipt["physical_pages"]=pages
        receipt["state"]="PDF_BYTES_OBSERVED_LOCATOR_REVIEW_REQUIRED"
        # Scan native text in small independent ranges; never OCR the whole PDF.
        # A hit is a page locator, not a bound row, a final value or proof of absence.
        for first in range(1,min(pages,2500)+1,25):
            last=min(first+24,pages,2500)
            q=run(["pdftotext","-f",str(first),"-l",str(last),"-layout",str(pdf),"-"],30)
            if q.returncode or len(q.stdout)>8*1024*1024:
                receipt["state"]="NATIVE_RANGE_SCAN_HOLD"
                break
            parts=q.stdout.split(b"\f")
            if parts and parts[-1]==b"":parts.pop()
            if len(parts)!=last-first+1:
                receipt["state"]="PAGE_BOUNDARY_HOLD"
                break
            for page,raw in enumerate(parts,first):
                text=raw.decode("utf8",errors="replace")
                normalized=" ".join(text.split())
                code=bool(CODE.search(normalized))
                label=bool(LABEL.search(normalized))
                indicator=bool(INDICATOR.search(normalized))
                receipt["pages_scanned"]+=1
                if (code or label or indicator) and len(receipt["candidate_pages"])<40:
                    receipt["candidate_pages"].append({"page":page,"code_literal_candidate":code,
                        "label_literal_candidate":label,"indicator_literal_candidate":indicator,
                        "native_text_sha256":hashlib.sha256(raw).hexdigest().upper(),
                        "state":"PAGE_LOCATOR_REVIEW_REQUIRED"})
        receipt["scan_complete"]=receipt["pages_scanned"]==pages
        with pdf.open("rb") as f:
            if hashlib.file_digest(f,"sha256").hexdigest().upper()!=receipt["source_sha256"]:
                receipt["state"]="SOURCE_CHANGED_HOLD"
                receipt["candidate_pages"]=[]
                receipt["scan_complete"]=False
    except (OSError,ValueError,subprocess.TimeoutExpired) as e:
        receipt["state"]="ACQUISITION_OR_INSPECTION_HOLD"
        receipt["error_type"]=type(e).__name__
    finally:
        pdf.unlink(missing_ok=True)
        (root/"pi-rkpd-2026-locator-receipt.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
        print("PI_RKPD_LOCATOR_RECEIPT="+json.dumps(receipt),flush=True)

if __name__=="__main__":
    assert CODE.search("2 11 11 2.01 0004")
    assert CODE.search("2.11.11.2.01.0004")
    assert not CODE.search("2.11.11.2.01.0005")
    main()
