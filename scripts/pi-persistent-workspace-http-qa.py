"""Actual authenticated workspace projection on retained real Renstra.
Only isolated GitHub Actions Laravel runtime, never owner storage."""
import hashlib,json,os,re,time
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
    archive_mode=any(os.environ.get(k)=="true" for k in ("PI_INDEPENDENT_ARCHIVE_HTTP_QA","PI_LARGE_PDF_INTAKE_QA"))
    for attempt in range(2):
        r=s.post(ORIGIN+"/api/auth/login",json={"username":"r93_ci_viewer" if viewer else ("r93_ci_archive_operator" if archive_mode else "r93_ci_operator"),
            "password":"R93-CI-Viewer-Password-Not-A-Secret!" if viewer else "R93-CI-Only-Password-Not-A-User-Secret!"},timeout=20)
        if r.status_code!=429 or attempt==1:break
        retry=r.headers.get("Retry-After","")
        check(re.fullmatch(r"[0-9]{1,2}",retry) is not None and 0<=int(retry)<=65,"QA_LOGIN_RETRY_BOUND")
        time.sleep(int(retry)+1)
    r.raise_for_status()
    # Login regenerates Laravel's session and CSRF token. Reacquire the
    # authenticated token before exercising existing mutating endpoints.
    r=s.get(ORIGIN+"/api/auth/session",timeout=15);r.raise_for_status()
    check(r.json()["status"]=="AUTHENTICATED","AUTHENTICATED_SESSION")
    s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    return s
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

def independent_main():
    check(os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing"
        and os.environ.get("PI_R93_CI_ORIGIN")==ORIGIN,"CI_SCOPE")
    root=Path(os.environ["RUNNER_TEMP"]).resolve()
    storage=Path(os.environ["LARAVEL_STORAGE_PATH"]).resolve()
    check(storage.is_relative_to(root),"ISOLATED_STORAGE")
    p=json.loads((root/"persistent-completed-maintenance.json").read_text())
    a=p["independent_archive"]
    check(a["state"]=="PASS_ACTUAL_RETAINED_CANDIDATE","INDEPENDENT_RECEIPT")
    archive=a["archive_id"]
    check(re.fullmatch(r"[A-F0-9]{64}",archive) is not None,"ARCHIVE_ID")
    base=ORIGIN+"/api/document-evidence/"+archive
    s=session()
    r=s.get(base,timeout=30);r.raise_for_status();meta=r.json()
    check(meta["schema"]=="PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1" and meta["bundle_id"]==archive
        and meta["source_sha256"]==PIN and meta["physical_pages"]==124 and meta["counts"]["planning"]==580
        and meta["numeric_admission"]==0 and meta["production_admission"]=="DENIED","ARCHIVE_SCOPE")
    tenant=storage/"app"/"private"/"document-evidence"/hashlib.sha256(b"ID-DIY-YOG").hexdigest()
    job=tenant/(".pdf-job-"+meta["job_id"]);hidden=tenant/".retained-http-independent-job"
    check(job.is_dir() and not job.is_symlink() and not hidden.exists() and job.resolve().is_relative_to(storage),"FIXTURE_JOB")
    job.rename(hidden)
    try:
        r=s.get(ORIGIN+"/api/document-evidence/pdf-jobs",timeout=30);r.raise_for_status();inventory=r.json()
        check(not inventory["jobs"] and any(x["archive_id"]==archive for x in inventory["independent_archives"]),"INDEPENDENT_DISCOVERY")
        digest=hashlib.sha256()
        with s.get(base+"/original",stream=True,timeout=30) as r:
            r.raise_for_status()
            for part in r.iter_content(1024*1024):digest.update(part)
        check(digest.hexdigest().upper()==PIN,"ORIGINAL_HASH")
        digest=hashlib.sha256();planning=[];held=[];footer=None;fragments={}
        with s.get(base+"/result",stream=True,timeout=60) as r:
            r.raise_for_status()
            for raw in r.iter_lines():
                row=json.loads(raw);digest.update(raw+b"\n")
                if row.get("schema")=="PI_SEGMENTED_CATALOGUE_STREAM_END_V1":footer=row
                elif row.get("kind")=="DOMAIN_CANDIDATE" and row.get("domain")=="planning":planning.append(row["record"])
                elif row.get("kind")=="TABLE_HOLD":held.append(row["hold"])
                elif row.get("kind")=="FRAGMENT" and row["record"]["kind"]=="pdf_engine_table_row":fragments[row["record"]["locator"]]=row["record"]
        check(footer and digest.hexdigest().upper()==meta["catalogue_receipt"]["export_sha256"]
            and len(planning)==580 and len(held)==1 and held[0]["page"]==112,"ARCHIVE_EXPORT")
        r=s.get(base+"/search",params={"query":"lingkungan hidup","limit":12},timeout=30);r.raise_for_status()
        check(r.json()["match_count"]==432,"ARCHIVE_SEARCH")
        views=["planning","fiscal","regulatory","control","evaluation","superior"]
        url=ORIGIN+"/api/document-evidence/workspace";snapshot=None
        for view in views:
            r=s.get(url,params={"archive":archive,"workspace":view,"limit":50},timeout=30);r.raise_for_status();v=r.json()
            check(v["archive_id"]==archive and v["state"]=="INDEPENDENT_SEGMENTED_EVIDENCE_CANDIDATES"
                and v["table_holds"]==held and v["numeric_admission"]==0,"ARCHIVE_VIEW")
            if snapshot is None:snapshot=v["snapshot_sha256"]
            check(v["snapshot_sha256"]==snapshot,"ARCHIVE_SNAPSHOT")
        rows=[]
        for offset in range(0,580,100):
            r=s.get(url,params={"archive":archive,"workspace":"planning","offset":offset,"limit":100,"snapshot_sha256":snapshot},timeout=30);r.raise_for_status()
            rows.extend(r.json()["data"]["targets_and_pagu"])
        check(rows==planning,"ARCHIVE_PAGED_PARITY")
        first=planning[0]
        filters=[
            ({"planning_year":first["year"],"planning_role":first["role"]},lambda x:x["year"]==first["year"] and x["role"]==first["role"]),
            ({"planning_code":first["code"],"planning_indicator":first["indicator"][:35]},lambda x:x["code"]==first["code"] and first["indicator"][:35].lower() in x["indicator"].lower()),
            ({"planning_locator":first["locator"]},lambda x:x["locator"]==first["locator"]),
            ({"planning_indicator":"__NO_MATCH_PI_QA__"},lambda x:False),
        ]
        for criteria,predicate in filters:
            expected=[x for x in planning if predicate(x)];actual=[];offset=0
            while True:
                # Retain small-page coverage for exact row focus, avoid consuming
                # the shared 30/minute user budget with broad QA pagination.
                params={"archive":archive,"workspace":"planning","limit":7 if "planning_locator" in criteria else 100,"offset":offset,"snapshot_sha256":snapshot,**criteria}
                rr=s.get(url,params=params,timeout=30);rr.raise_for_status();b=rr.json();p=b["pagination"]["targets_and_pagu"]
                check(p["match_count"]==len(expected) and b["numeric_admission"]==0 and b["semantic_verification"]=="NOT_PERFORMED","FILTER_SCOPE")
                actual.extend(b["data"]["targets_and_pagu"])
                if "planning_locator" in criteria:
                    review=b["source_row_review"];fragment=fragments[criteria["planning_locator"]]
                    check(review["schema"]=="PI_PLANNING_SOURCE_ROW_REVIEW_V1" and review["cells"]==fragment["metadata"]["cells"]
                        and review["text_sha256"]==fragment["text_sha256"] and review["semantic_verification"]=="NOT_PERFORMED"
                        and review["numeric_admission"]==0 and review["production_admission"]=="DENIED","FOCUS_ROW_PINS")
                    check(len(review["checks"])==len(b["data"]["targets_and_pagu"]),"FOCUS_ROW_COUNTS")
                    for audit,candidate in zip(review["checks"],b["data"]["targets_and_pagu"]):
                        check(audit["column"]==candidate["column"] and audit["raw"]==candidate["raw"]
                            and audit["literal_state"]==("MATCH_PINNED_ROW_CELL" if review["cells"][candidate["column"]-1]==candidate["raw"] else "CELL_LITERAL_REVIEW_REQUIRED")
                            and audit["semantic_relation"]=="NOT_VERIFIED","FOCUS_ROW_LITERAL")
                else:check(b["source_row_review"] is None,"NO_UNFOCUSED_ROW_DISCLOSURE")
                if p["next_offset"] is None:break
                check(p["next_offset"]>offset,"FILTER_PROGRESS");offset=p["next_offset"]
            check(actual==expected,"FILTER_EXACT_PARITY")
        check(s.get(url,params={"archive":archive,"workspace":"planning","planning_year":9999},timeout=30).status_code==422,"FILTER_INVALID_YEAR")
        print("PI_OWNER_ARCHIVE_CANDIDATE_FILTER=PASS_RETAINED_REAL_FIXTURE_NOT_OWNER_RUNTIME",flush=True)
        viewer=session(True)
        check(viewer.get(url,params={"archive":archive,"workspace":"superior"},timeout=30).status_code==403,"ARCHIVE_VIEWER")
        check(viewer.get(base+"/search",params={"query":"test"},timeout=30).status_code==403,"ARCHIVE_SEARCH_VIEWER")
        r=s.get(base+"/native-grid",params={"page":112},timeout=60);r.raise_for_status();grid=r.json()
        check(grid["schema"]=="PI_NATIVE_GRID_SUPPLEMENT_V1" and grid["bundle_id"]==archive and grid["source_sha256"]==PIN
            and grid["state"]=="CANDIDATE_REVIEW_REQUIRED" and not grid["replacement_authorized"]
            and grid["numeric_admission"]==0 and grid["production_admission"]=="DENIED","HELD_GRID_SCOPE")
        g=grid["observation"]["tables"][0]
        check(g["rows"]==22 and g["columns"]==50 and len(g["cells"])==1041 and g["assigned_words"]==2185,"HELD_GRID_GEOMETRY")
        check(s.get(base+"/native-grid",params={"page":101},timeout=30).status_code==409,"UNHELD_GRID_REJECTED")
        print("PI_INDEPENDENT_NATIVE_GRID="+json.dumps({"state":"PASS_CANDIDATE_REVIEW_REQUIRED","page":112,"rows":22,"columns":50,
            "cells":1041,"native_words":2185,"replacement_authorized":False}),flush=True)
        # Backup and restore through existing admin endpoints; original never
        # deleted. Temporarily rename only isolated, already-verified fixture.
        r=s.post(base+"/backup",timeout=60);r.raise_for_status();check(r.json()["archive_id"]==archive,"HTTP_BACKUP")
        src=tenant/(".segmented-archive-"+archive);saved=tenant/".retained-http-independent-archive"
        check(src.is_dir() and not src.is_symlink() and not saved.exists(),"HTTP_RESTORE_SCOPE")
        src.rename(saved)
        try:
            r=s.post(base+"/restore",timeout=60);r.raise_for_status();check(r.json()["archive_id"]==archive,"HTTP_RESTORE")
            r=s.get(base,params={"replay":1},timeout=60);r.raise_for_status()
            check(r.json()["replay_state"]=="EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH","HTTP_RESTORE_REPLAY")
        finally:
            if not src.exists():saved.rename(src)
        out={"state":"PASS","archive_id":archive,"views":views,"pages":124,"planning_candidates":580,
            "search_matches":432,"original_hash_exact":True,"export_hash_exact":True,"backup_restore":True,
            "live_job_absent_during_http":True,"snapshot_sha256":snapshot}
        print("PI_REAL_INDEPENDENT_ARCHIVE_HTTP="+json.dumps(out),flush=True)
        (root/"independent-archive-http.json").write_text(json.dumps(out,indent=2),encoding="utf8")
    finally:
        check(not job.exists(),"UNEXPECTED_LIVE_JOB_RECREATED")
        hidden.rename(job)

def large_intake_main():
    check(os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing"
        and os.environ.get("PI_R93_CI_ORIGIN")==ORIGIN,"CI_SCOPE")
    root=Path(os.environ["RUNNER_TEMP"]).resolve();storage=Path(os.environ["LARAVEL_STORAGE_PATH"]).resolve()
    check(storage.is_relative_to(root),"ISOLATED_STORAGE")
    s=session();r=s.get(ORIGIN+"/api/document-evidence/resources",timeout=30);r.raise_for_status()
    check(r.json()["large_pdf_upload_limit_bytes"]==64*1024*1024,"ACTUAL_HTTP_LIMIT")
    # Controlled valid PDF with one blank physical page and a large comment
    # stream; no real-document semantic or inference claim.
    pdf=root/"pi-large-controlled-upload.pdf";length=24*1024*1024
    offsets=[0]
    with pdf.open("wb") as f:
        f.write(b"%PDF-1.4\n")
        for i,obj in enumerate([b"<< /Type /Catalog /Pages 2 0 R >>",
                b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
                b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources << >> /Contents 4 0 R >>"],1):
            offsets.append(f.tell());f.write(f"{i} 0 obj\n".encode()+obj+b"\nendobj\n")
        offsets.append(f.tell());f.write(f"4 0 obj\n<< /Length {length} >>\nstream\n".encode())
        block=b"%"+b" "*1022+b"\n"
        for _ in range(length//len(block)):f.write(block)
        f.write(b"\nendstream\nendobj\n");xref=f.tell()
        f.write(b"xref\n0 5\n0000000000 65535 f \n")
        for off in offsets[1:]:f.write(f"{off:010d} 00000 n \n".encode())
        f.write(f"trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n".encode())
    with pdf.open("rb") as f:sha=hashlib.file_digest(f,"sha256").hexdigest().upper()
    with pdf.open("rb") as f:
        r=s.post(ORIGIN+"/api/document-evidence",data={"document_id":"QA-LARGE-HTTP-INTAKE","extraction_scope":"NATIVE_DEFAULT"},
            files={"file":(pdf.name,f,"application/pdf")},timeout=90)
    check(r.status_code==202,"LARGE_HTTP_STATUS_"+str(r.status_code))
    v=r.json();check(v["physical_pages"]==1 and v["completed_pages"]==0 and v["source_sha256"]==sha,"LARGE_METADATA")
    jid=v["job_id"];check(re.fullmatch(r"[A-F0-9]{64}",jid) is not None,"LARGE_JOB_ID")
    folder=storage/"app"/"private"/"document-evidence"/hashlib.sha256(b"ID-DIY-YOG").hexdigest()/(".pdf-job-"+jid)
    meta=json.loads((folder/"job.json").read_text())
    with (folder/"source.pdf").open("rb") as f:stored=hashlib.file_digest(f,"sha256").hexdigest().upper()
    check(meta["segmented_finalization_required"] is True and stored==sha and not (folder/"finalize.json").exists(),"LARGE_DURABLE_INTENT")
    with pdf.open("rb") as f:
        rejected=s.post(ORIGIN+"/api/document-evidence",data={"document_id":"QA-LARGE-SELECTED","extraction_scope":"PDF_NATIVE_TABLES","native_table_pages[]":1},
            files={"file":(pdf.name,f,"application/pdf")},timeout=90)
    check(rejected.status_code==422,"LARGE_SELECTED_SCOPE_REJECTION")
    out={"state":"PASS_CONTROLLED_HTTP_INTAKE","bytes":pdf.stat().st_size,"physical_pages":1,"job_id":jid,
        "actual_http_limit":64*1024*1024,"stored_hash_exact":True,"segmented_required":True,"selected_scope_rejected":True,
        "scope":"controlled PDF transport, metadata and retained source; no inference"}
    print("PI_LARGE_PDF_HTTP_INTAKE="+json.dumps(out),flush=True)
    (root/"large-pdf-http-intake.json").write_text(json.dumps(out,indent=2),encoding="utf8")
    real=root/"renstra.pdf"
    with real.open("rb") as f:
        r=s.post(ORIGIN+"/api/document-evidence",data={"document_id":"QA-SPARSE-HTTP-INTAKE","extraction_scope":"PDF_UNIFIED_SELECTED","native_table_pages[]":[112,101]},
            files={"file":(real.name,f,"application/pdf")},timeout=90)
    check(r.status_code==202,"SPARSE_HTTP_STATUS_"+str(r.status_code))
    v=r.json();check(v["physical_pages"]==124 and v["selected_pages"]==[101,112] and v["target_pages"]==2
        and v["completed_pages"]==0 and not v["complete_document_scope"] and v["source_sha256"]==PIN,"SPARSE_HTTP_SCOPE")
    print("PI_SPARSE_HTTP_INTAKE="+json.dumps({"state":"PASS_ACTUAL_PDF_SELECTED_TRANSPORT","physical_pages":124,
        "selected_pages":[101,112],"job_id":v["job_id"],"source_sha256":PIN,"scope":"retained source and explicit job scheduling, no inference"}),flush=True)

if __name__=="__main__":
    if os.environ.get("PI_INDEPENDENT_ARCHIVE_HTTP_QA")=="true":independent_main()
    elif os.environ.get("PI_LARGE_PDF_INTAKE_QA")=="true":large_intake_main()
    else:main()

