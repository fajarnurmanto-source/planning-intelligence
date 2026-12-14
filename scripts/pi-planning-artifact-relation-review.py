"""Pinned planning artifact relation and version indicators, not adoption proof."""
import hashlib,json,re,subprocess,sys
from pathlib import Path
import fitz,pdfplumber
p=Path(sys.argv[1])/"renja-relationship.pdf"
url="https://lingkunganhidup.jogjakota.go.id/resources/download/renja-kuning-355.pdf"
pin="4BF584C0C53680AE2DB7543EBC5B3603654951DD4C75ACAB82AA80AACF514901"
patterns={
 "RENSTRA_REFERENCE":r"berpedoman pada Renstra Dinas Lingkungan Hidup Kota Yogyakarta Tahun 2025\s*[-–]\s*2029",
 "RKPD_REFERENCE":r"berpedoman pada RKPD Kota Yogyakarta Tahun 2026",
 "UNFILLED_REGULATION_NUMBER":r"Peraturan Wali\s*Kota Yogyakarta Nomor [.\u2026]{2,}\s*Tahun 2025",
 "UNFILLED_PREFACE_DATE":r"Yogyakarta,\s*[.\u2026]{2,}\s*2025",
 "YEAR_REFERENCE_REVIEW":r"indikator pada Renstra untuk tahun 2025 telah termuat dalam Renja"
}
def digest(t):return hashlib.sha256(t.encode()).hexdigest().upper()
def norm(t):return " ".join(t.split())
out={"source":url,"source_sha256_expected":pin,"state":"ACQUISITION_HOLD","artifact_identity":"NOT_ESTABLISHED","legal_adoption":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"}
try:
    q=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","45","--max-filesize","20971520","-o",str(p),url],capture_output=True,timeout=55)
    if q.returncode:raise ValueError("SOURCE_HOLD")
    with p.open("rb") as f:observed=hashlib.file_digest(f,"sha256").hexdigest().upper()
    if observed!=pin:raise ValueError("SOURCE_PIN_HOLD")
    records=[]
    with fitz.open(p) as d,pdfplumber.open(p) as independent:
        for n in [3,7,8,81]:
            a=d[n-1].get_text("text");b=independent.pages[n-1].extract_text() or ""
            for k,pattern in patterns.items():
                aa=list(re.finditer(pattern,norm(a),re.I));bb=list(re.finditer(pattern,norm(b),re.I))
                if len(aa)!=1 or len(bb)!=1:continue
                if aa[0].group().casefold()!=bb[0].group().casefold():continue
                records.append({"kind":k,"page":n,"literal_sha256":digest(aa[0].group()),"native_text_sha256":digest(a),"independent_text_sha256":digest(b),"state":"DUAL_PARSER_LITERAL_OBSERVED"})
    with p.open("rb") as f:
        if hashlib.file_digest(f,"sha256").hexdigest().upper()!=pin:raise ValueError("SOURCE_DRIFT_HOLD")
    kinds={x["kind"] for x in records}
    out.update(state="PINNED_RELATION_AND_VERSION_REVIEW",source_sha256=pin,references=records,
        stated_artifact_relation="RENSTRA_AND_RKPD_REFERENCES_OBSERVED" if {"RENSTRA_REFERENCE","RKPD_REFERENCE"}<=kinds else "INSUFFICIENT",
        version_warning="UNFILLED_DOCUMENT_FIELDS_OBSERVED" if kinds&{"UNFILLED_REGULATION_NUMBER","UNFILLED_PREFACE_DATE"} else "NO_SELECTED_WARNING_NOT_PROOF_OF_ADOPTION",
        target_year_warning="PRIOR_YEAR_REFERENCE_OBSERVED" if "YEAR_REFERENCE_REVIEW" in kinds else "NOT_ASSESSED")
except (ValueError,OSError,RuntimeError,IndexError,subprocess.TimeoutExpired) as e:out["reason"]=str(e)[:160]
finally:
    p.unlink(missing_ok=True)
    print("PI_PLANNING_ARTIFACT_RELATION_REVIEW="+json.dumps(out),flush=True)
