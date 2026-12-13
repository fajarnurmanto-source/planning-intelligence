"""Real daemon-driven Windows acceptance, using the existing CI launcher.
No manual worker ticks, no owner runtime, no synthetic extraction."""
import json,os,time
from pathlib import Path
import requests,fitz
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location("journey",Path(__file__).with_name("pi-unified-http-journey.py"))
j=module_from_spec(spec);spec.loader.exec_module(j)
def main():
    assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("RUNNER_OS")=="Windows" and os.environ.get("APP_ENV")=="testing"
    src,_,_=j.obtain("planning");f=j.ROOT/"windows-worker-sample.pdf"
    with fitz.open(src) as d,fitz.open() as part:
        part.insert_pdf(d,from_page=69,to_page=83);part.save(f)
    pin=j.sha(f.read_bytes());s=requests.Session()
    s.headers.update({"Accept":"application/json","Origin":j.ORIGIN,"Referer":j.ORIGIN+"/regulatory-sources-r70b.html"})
    def request(method,path,**kw):
        r=s.request(method,j.ORIGIN+path,timeout=20,**kw)
        if not r.ok:
            # Only emit controlled machine-readable classification, never the
            # response body, document bytes, session token or credentials.
            try: payload=r.json()
            except ValueError: payload={}
            code=payload.get("code") if isinstance(payload,dict) else None
            allowed={"PDF_METADATA_INVALID","PDF_METADATA_ENGINE_UNAVAILABLE","DOCUMENT_STORAGE_FULL",
                     "DOCUMENT_STORAGE_BUSY","DOCUMENT_STORAGE_NOT_CONFIGURED","DOCUMENT_ARCHIVE_UNAVAILABLE",
                     "PDF_JOB_RETRY_REQUIRED"}
            print("PI_CI_HTTP_FAILURE="+json.dumps({"method":method,"status":r.status_code,
                  "code":code if isinstance(code,str) and code in allowed else "UNCLASSIFIED"}),flush=True)
        r.raise_for_status();return r
    cap=request("GET","/api/auth/setup-status").json()
    assert cap["document_worker_enabled"] and not cap["needs_setup"]
    s.headers["X-CSRF-TOKEN"]=cap["csrf"]
    request("POST","/api/auth/login",json={"username":"r93_ci_operator","password":"R93-CI-Only-Password-Not-A-User-Secret!"})
    s.headers["X-CSRF-TOKEN"]=request("GET","/api/auth/setup-status").json()["csrf"]
    with f.open("rb") as file:
        r=request("POST","/api/document-evidence",data={"document_id":"QA-WINDOWS-REAL-WORKER","extraction_scope":"NATIVE_DEFAULT"},files={"file":(f.name,file,"application/pdf")})
    assert r.status_code==202
    b=r.json();assert b["physical_pages"]==15 and b["source_sha256"]==pin
    path="/api/document-evidence/pdf-jobs/"+b["job_id"];active=False;paused=False;checkpoints=[];t=time.monotonic()
    deadline=t+720
    while time.monotonic()<deadline:
        b=request("GET",path).json()
        if b["schema"] in ("PI_DOCUMENT_ARCHIVE_RECEIPT_V1","PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1"):break
        assert b["schema"]=="PI_PDF_JOB_V1",("UNEXPECTED_JOB_SCHEMA",b.get("schema"))
        w=b["worker"];assert w["state"]!="RETRY_REQUIRED",w.get("error")
        active=active or w["state"]=="RUNNING"
        n=b["completed_pages"]
        if n and (not checkpoints or n>checkpoints[-1]):
            checkpoints.append(n);print("PI_WINDOWS_REAL_CHECKPOINT="+str(n),flush=True)
        if active and not paused and w["state"]=="RUNNING" and n==0:
            request("POST",path,json={"action":"pause"});paused=True
        if paused and w["state"]=="PAUSED":
            assert 0<n<15
            request("POST",path,json={"action":"resume"});paused="RESUMED"
        time.sleep(3)
    else:raise TimeoutError("WINDOWS_WORKER_QUALIFICATION_TIMEOUT")
    assert active and paused=="RESUMED" and checkpoints
    assert b["numeric_admission"]==0 and b["production_admission"]=="DENIED"
    assert b["physical_pages"]==15 and b["source_sha256"]==pin
    doc="/api/document-evidence/"+b["bundle_id"]
    assert j.sha(request("GET",doc+"/original").content)==pin
    result=request("GET",doc+"/result")
    replay=request("GET",doc+"?replay=1").json()
    if b["schema"]=="PI_INDEPENDENT_SEGMENTED_ARCHIVE_RECEIPT_V1":
        assert b["completed_pages"]==15 and b["complete_document_scope"] is True
        assert b["replay_state"]=="BACKING_PINS_VERIFIED" and replay["replay_state"]=="EXACT_PERSISTED_AND_DERIVED_STREAM_MATCH"
        assert replay["bundle_id"]==b["bundle_id"] and replay["catalogue_receipt"]==b["catalogue_receipt"]
        receipt=b["catalogue_receipt"];raw=result.content;lines=raw.splitlines(keepends=True)
        assert "segmented-catalogue.jsonl" in result.headers["Content-Disposition"]
        assert len(raw)==receipt["stream_bytes"] and len(lines)==receipt["line_count"]
        assert j.sha(raw)==receipt["export_sha256"] and j.sha(b"".join(lines[:-1]))==receipt["stream_sha256"]
        assert all(line.endswith(b"\n") for line in lines)
        header=json.loads(lines[0]);footer=json.loads(lines[-1]);snap=header["snapshot"]
        assert header["schema"]=="PI_SEGMENTED_CATALOGUE_STREAM_V1" and snap["source_sha256"]==pin
        assert snap["completed_pages"]==15 and snap["complete_document_scope"]
        assert footer["schema"]=="PI_SEGMENTED_CATALOGUE_STREAM_END_V1" and footer["completed_pages"]==15
        assert footer["stream_sha256"]==receipt["stream_sha256"] and footer["counts"]==receipt["counts"]==b["counts"]
        counts={k:0 for k in ("fragments","tables","table_holds","planning","fiscal","performance","nomenclature")}
        evidence={};domains=[];segments=[]
        for line in lines[1:-1]:
            row=json.loads(line);kind=row["kind"]
            if kind=="SEGMENT":segments.append(row["segment"])
            elif kind=="FRAGMENT":
                counts["fragments"]+=1;record=row["record"];evidence[record["evidence_id"]]=record["locator"]
            elif kind=="DOMAIN_CANDIDATE":
                counts[row["domain"]]+=1;domains.append(row["record"])
            elif kind in ("TABLE","TABLE_HOLD"):counts[{"TABLE":"tables","TABLE_HOLD":"table_holds"}[kind]]+=1
            else:raise AssertionError(("UNKNOWN_STREAM_ROW",kind))
        assert segments==snap["segments"] and counts==footer["counts"] and counts["planning"]>0
        assert all(evidence.get(r["evidence_id"])==r["locator"] and "pdf#page=" in r["locator"] for r in domains)
        planning=counts["planning"]
        replay_state=replay["replay_state"]
    else:
        v=b["unified_pdf"];assert v["coverage"]["selected_pages"]==list(range(1,16)) and v["domain"]["planning"]
        assert j.sha(result.content)==b["bundle_id"]
        assert replay["state"]=="RETAINED_OBSERVATION_REPLAY_MATCH" and replay["unified_pdf"]==v
        planning=len(v["domain"]["planning"]);replay_state=replay["state"]
    out=j.ROOT/"windows-inference-receipt";out.mkdir()
    receipt={"state":"PASS","scope":"actual Windows daemon on derived original pages70-84","pages":15,"checkpoints":checkpoints,"pause_resume":True,"http_responsive":True,"original_and_export_hashes":True,"replay":"PASS","planning_candidates":planning,"archive_schema":b["schema"],"replay_state":replay_state,"seconds":round(time.monotonic()-t,2)}
    (out/"summary.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    print("PI_WINDOWS_REAL_INFERENCE="+json.dumps(receipt),flush=True)
if __name__=="__main__":main()

