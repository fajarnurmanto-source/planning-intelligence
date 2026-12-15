"""CI-only signature-presence inspection and selected annex context on exact Ministry PDF.
No certificate-trust validation, legal applicability or deactivation decision.
"""
import hashlib,json,os,re,subprocess
from pathlib import Path
URL="https://sipd-ri.kemendagri.go.id/assets/media/manual/Kepmendagri%20No%20900.1-861%20Tahun%202026%20tentang%20Perubahan%20Keempat%20Kepmendagri%20050-5889%20Tahun%202021.pdf"
PIN="B27725B155A97797549059329FD9E0D46A4EA0578A89B58DBEEF72E2595C0CAD"
def run(args,t):
    return subprocess.run(args,capture_output=True,check=False,timeout=t,env=dict(os.environ,LC_ALL="C"))
def digest(p):
    with p.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def main():
    if os.environ.get("GITHUB_ACTIONS")!="true":raise SystemExit(2)
    root=Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    p=root/"pi-861-ministry-authority.pdf"
    r={"schema":"PI_861_MINISTRY_AUTHORITY_CONTEXT_V1","source_url":URL,"source_sha256":None,
        "state":"EXTERNAL_SOURCE_HOLD","signature_presence":"NOT_ASSESSED","signature_authentication":"NOT_PERFORMED",
        "certificate_trust_validation":"NOT_PERFORMED","selected_annex_context":[],
        "deactivation_status":"NOT_VERIFIED","legal_applicability":"NOT_ASSESSED","numeric_admission":0,"production_admission":"DENIED"}
    try:
        q=run(["curl","--fail","--silent","--show-error","--proto","=https","--connect-timeout","15","--max-time","120","--max-filesize",str(20*1024*1024),"--output",str(p),"--write-out","%{http_code}",URL],125)
        r.update(http=q.stdout.decode("ascii",errors="replace"),curl_exit=q.returncode)
        if q.returncode or r["http"]!="200" or not p.is_file():return
        r["source_sha256"]=digest(p)
        if r["source_sha256"]!=PIN:r["state"]="SOURCE_CHANGED_HOLD";return
        # No network certificate checks; presence/cryptographic tool result only.
        q=run(["pdfsig","-nocert",str(p)],45)
        out=(q.stdout+q.stderr).decode("utf8",errors="replace")
        r["pdfsig_exit"]=q.returncode
        r["pdfsig_output_sha256"]=hashlib.sha256(out.encode("utf8")).hexdigest().upper()
        if re.search(r"does not contain any signatures",out,re.I):
            r["signature_presence"]="NO_EMBEDDED_SIGNATURE_REPORTED_BY_PDFSIG"
        elif re.search(r"(?m)^Signature #\d+:",out):
            r["signature_presence"]="EMBEDDED_SIGNATURE_REPORTED_REVIEW_REQUIRED"
            r["reported_signature_count"]=len(re.findall(r"(?m)^Signature #\d+:",out))
            r["reported_validation_lines"]=[x.strip()[:200] for x in out.splitlines() if "Signature Validation:" in x][:10]
        else:r["signature_presence"]="PARSER_RESULT_HOLD"
        # Keep headings/nearby status context, not full annex or inferred membership.
        for page in (6,7,8,1674,1675,1676,2683,2684):
            q=run(["pdftotext","-f",str(page),"-l",str(page),"-layout",str(p),"-"],30)
            if q.returncode or len(q.stdout)>262144:continue
            raw=q.stdout.decode("utf8",errors="replace")
            lines=raw.splitlines()
            matches=[]
            for i,line in enumerate(lines):
                if not re.search(r"lampiran|nomenklatur urusan|penonaktifan|nonaktif|dinonaktifkan|dihapus|sub kegiatan",line,re.I):continue
                literal=" ".join(line.split())
                if literal and len(literal)<=400 and len(matches)<12:matches.append({"line":i+1,"literal":literal})
            r["selected_annex_context"].append({"page":page,"text_sha256":hashlib.sha256(q.stdout).hexdigest().upper(),
                "nonempty":bool(raw.strip()),"heading_candidates":matches})
        r["state"]="MINISTRY_EXACT_BYTES_AUTHORITY_CONTEXT_REVIEW_REQUIRED"
        if digest(p)!=PIN:r["state"]="SOURCE_CHANGED_HOLD";r["selected_annex_context"]=[]
    except (OSError,ValueError,subprocess.TimeoutExpired) as e:
        r["state"]="ACQUISITION_OR_INSPECTION_HOLD";r["error_type"]=type(e).__name__
    finally:
        p.unlink(missing_ok=True)
        (root/"pi-861-ministry-authority-context.json").write_text(json.dumps(r,ensure_ascii=False,indent=2),encoding="utf8")
        print("PI_861_MINISTRY_AUTHORITY_CONTEXT="+json.dumps(r,ensure_ascii=False),flush=True)
if __name__=="__main__":main()
