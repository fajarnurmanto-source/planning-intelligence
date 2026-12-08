"""Isolated actual selected-page nomenclature receipt; no full-document claim."""
import hashlib,json,os
from pathlib import Path
import requests

def check(ok,why):
    if not ok:raise RuntimeError(why)
def main():
    check(os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing","CI_SCOPE")
    root=Path(os.environ["RUNNER_TEMP"]).resolve()
    source=root/"nomenclature.pdf"
    pin="3371D4ACD57C4B28D51FC613E6CA36F1DCBD334D41129A4A3D086868AA4A2A65"
    with source.open("rb") as f:check(hashlib.file_digest(f,"sha256").hexdigest().upper()==pin,"SOURCE_PIN")
    origin="http://127.0.0.1:19893"
    s=requests.Session()
    s.headers.update({"Accept":"application/json","Origin":origin,"Referer":origin+"/regulatory-sources-r70b.html"})
    r=s.get(origin+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    r=s.post(origin+"/api/auth/login",json={"username":"r93_ci_operator","password":"R93-CI-Only-Password-Not-A-User-Secret!"},timeout=20);r.raise_for_status()
    r=s.get(origin+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    with source.open("rb") as f:
        r=s.post(origin+"/api/document-evidence",data={"document_id":"QA-nomenclature-selected","extraction_scope":"PDF_NATIVE_TABLES","native_table_pages[]":"112"},
            files={"file":("nomenclature.pdf",f,"application/pdf")},timeout=600)
    check(r.status_code==201,"UPLOAD_"+str(r.status_code));b=r.json()
    check(b["source_sha256"]==pin and b["physical_pages"]==2748 and b["unified_pdf"]["coverage"]["selected_pages"]==[112]
        and not b["unified_pdf"]["coverage"]["complete_document_scope"],"SELECTED_SCOPE")
    u=origin+"/api/document-evidence/"+b["bundle_id"]
    r=s.get(u,params={"replay":1},timeout=60);r.raise_for_status();q=r.json()
    check(q["state"]=="RETAINED_OBSERVATION_REPLAY_MATCH" and q["unified_pdf"]==b["unified_pdf"],"REPLAY")
    (root/"nomenclature-store.json").write_text(json.dumps(b,ensure_ascii=False),encoding="utf8")
    print("PI_NOMENCLATURE_SELECTED_HTTP="+json.dumps({"state":"PASS","physical_pages":2748,"selected_pages":[112],
        "candidates":len(b["unified_pdf"]["domain"]["nomenclature"]),"source_sha256":pin,"replay":q["state"]}),flush=True)
if __name__=="__main__":main()
