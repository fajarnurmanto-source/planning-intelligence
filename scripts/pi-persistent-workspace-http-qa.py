"""Actual authenticated workspace projection on retained real Renstra.
Only isolated GitHub Actions Laravel runtime, never owner storage."""
import hashlib,json,os,re
from pathlib import Path
import requests

ORIGIN="http://127.0.0.1:19893"
PIN="836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD"
def check(ok,why):
    if not ok:raise RuntimeError(why)
def session(viewer=False):
    s=requests.Session()
    s.headers.update({"Accept":"application/json","Origin":ORIGIN,"Referer":ORIGIN+"/login.html"})
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status()
    s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    r=s.post(ORIGIN+"/api/auth/login",json={"username":"r93_ci_viewer" if viewer else "r93_ci_operator",
        "password":"R93-CI-Viewer-Password-Not-A-Secret!" if viewer else "R93-CI-Only-Password-Not-A-User-Secret!"},timeout=20)
    r.raise_for_status();return s
def main():
    check(os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing"
        and os.environ.get("PI_R93_CI_ORIGIN")==ORIGIN,"CI_SCOPE")
    root=Path(os.environ["RUNNER_TEMP"])
    receipt=json.loads((root/"persistent-receipt.json").read_text())
    check(receipt["state"]=="PASS_EXACT_PERSISTENT_PARITY","WORKER_RECEIPT")
    s=session();r=s.get(ORIGIN+"/api/document-evidence/pdf-jobs",timeout=30);r.raise_for_status()
    jobs=r.json()["jobs"]
    check(len(jobs)==1 and jobs[0]["document_id"]=="QA-RENSTRA-FULL-SHARDED" and jobs[0]["completed_pages"]==124
        and jobs[0]["state"]=="READY_TO_ARCHIVE","REAL_JOB_SCOPE")
    job=jobs[0]["job_id"];check(re.fullmatch(r"[A-F0-9]{64}",job) is not None,"JOB_ID")
    base=ORIGIN+"/api/document-evidence/pdf-jobs/"+job
    # Independently compare real HTTP stream to CLI exact parity digest.
    digest=hashlib.sha256();planning=[];held=[];footer=None
    with s.get(base+"/segmented-catalogue",params={"download":1},stream=True,timeout=60) as r:
        r.raise_for_status()
        for raw in r.iter_lines():
            row=json.loads(raw)
            if row.get("schema")=="PI_SEGMENTED_CATALOGUE_STREAM_END_V1":
                check(footer is None,"DUPLICATE_FOOTER");footer=row;continue
            check(footer is None,"TRAILING_ROWS");digest.update(raw+b"\n")
            if row.get("kind")=="DOMAIN_CANDIDATE" and row.get("domain")=="planning":planning.append(row["record"])
            if row.get("kind")=="TABLE_HOLD":held.append(row["hold"])
    check(footer is not None and digest.hexdigest().upper()==footer["stream_sha256"]==receipt["stream_sha256"],"EXPORT_DIGEST")
    check(len(planning)==580 and len(held)==1 and held[0]["page"]==112,"REAL_DOMAIN_COUNTS")
    r=s.get(base+"/segmented-catalogue",params={"query":"lingkungan hidup","limit":12},timeout=30);r.raise_for_status()
    search=r.json();check(search["index_basis"]=="VERIFIED_PERSISTENT_SEGMENTS" and search["match_count"]==432 and search["fts_segments"]==16,"HTTP_INDEX")
    url=ORIGIN+"/api/document-evidence/workspace"
    views={"planning":["targets_and_pagu","nomenclature"],"fiscal":["accounts_and_amendments"],
        "regulatory":["nomenclature"],"control":["planned_targets","budget_candidates","reported_performance"],
        "evaluation":["reported_performance","planned_targets"],
        "superior":["targets_and_pagu","accounts_and_amendments","reported_performance","nomenclature"]}
    snapshot=None
    for view,keys in views.items():
        r=s.get(url,params={"job":job,"workspace":view,"limit":50},timeout=30);r.raise_for_status();w=r.json()
        check(w["schema"]=="PI_PERSISTENT_WORKSPACE_EVIDENCE_V1" and w["workspace"]==view and w["job_id"]==job
            and w["source_sha256"]==PIN and w["completed_pages"]==w["physical_pages"]==124 and w["complete_document_scope"]
            and w["numeric_admission"]==0 and w["production_admission"]=="DENIED","VIEW_SCOPE")
        check(w["table_holds"]==held and w["table_hold_count"]==1 and w["structural_coverage"]=="PARTIAL_REVIEW_REQUIRED","HOLD")
        if snapshot is None:snapshot=w["snapshot_sha256"]
        check(w["snapshot_sha256"]==snapshot and list(w["pagination"])==keys,"SNAPSHOT")
        for key in keys:
            expected=planning if key in ("targets_and_pagu","planned_targets") else []
            check(w["data"][key]==expected[:50] and w["pagination"][key]["match_count"]==len(expected),"VIEW_PARITY")
        if view in ("superior","regulatory"):check(w["identity_state"]=="DEFERRED_TO_ARCHIVED_IDENTITY_REVIEW","IDENTITY_GUARD")
    rows=[]
    for offset in range(0,580,100):
        r=s.get(url,params={"job":job,"workspace":"planning","offset":offset,"limit":100,"snapshot_sha256":snapshot},timeout=30);r.raise_for_status()
        w=r.json();rows.extend(w["data"]["targets_and_pagu"])
    check(rows==planning,"PAGED_PARITY")
    check(s.get(url,params={"job":job,"workspace":"superior","snapshot_sha256":"0"*64},timeout=30).status_code==409,"DRIFT")
    v=session(True)
    check(v.get(url,params={"job":job,"workspace":"superior"},timeout=30).status_code==403,"VIEWER_DENIED")
    out={"state":"PASS","scope":"authenticated HTTP on actual retained observations; not final archive or legal identity","job_id":job,
        "pages":124,"views":list(views),"planning_candidates":580,"search_matches":432,"table_hold_pages":[112],
        "snapshot_sha256":snapshot,"export_digest":footer["stream_sha256"],"viewer_denied":True,"snapshot_drift_rejected":True}
    print("PI_PERSISTENT_WORKSPACE_HTTP="+json.dumps(out),flush=True)
    (root/"persistent-workspace-http.json").write_text(json.dumps(out,indent=2),encoding="utf8")
if __name__=="__main__":main()
