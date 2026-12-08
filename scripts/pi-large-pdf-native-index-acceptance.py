"""Real authenticated local-worker native-index acceptance on a 1,586-page Perda.
No structural inference or synthetic observation import. CI only."""
import hashlib,importlib.util,json,os,subprocess,time
from pathlib import Path
import fitz
import requests
spec=importlib.util.spec_from_file_location("sequential",Path(__file__).with_name("pi-unified-sequential-ci-checkpoint.py"))
j=importlib.util.module_from_spec(spec);spec.loader.exec_module(j)
ROOT=Path(os.environ["RUNNER_TEMP"]).resolve()
PIN="979E6721F21F1DBA7D393B2BA699A3ABC5FE8A434376168B405457C6B5570E84"
TOTAL=1586
def require(ok,code):
    if not ok:raise RuntimeError(code)
def digest(p):
    with p.open("rb") as f:return hashlib.file_digest(f,"sha256").hexdigest().upper()
def main():
    j.guard()
    source=ROOT/"source.pdf";require(digest(source)==PIN,"SOURCE_PIN")
    call=j.session()
    with source.open("rb") as f:
        r=call("POST","/api/document-evidence",data={"document_id":"QA-PERDA-LARGE-NATIVE-INDEX","extraction_scope":"NATIVE_DEFAULT"},files={"file":("perda.pdf",f,"application/pdf")})
    require(r.status_code==202,"INTAKE_STATUS")
    b=r.json();job=b["job_id"];url="/api/document-evidence/pdf-jobs/"+job;index=url+"/native-text"
    require(b["source_sha256"]==PIN and b["physical_pages"]==TOTAL and b["completed_pages"]==0 and b["native_text_index_state"]=="PENDING","INITIAL_SCOPE")
    start=time.monotonic()
    p=subprocess.run(["php","-d","memory_limit=128M","artisan","pi:pdf-worker","--once"],cwd="laravel",timeout=180,check=True)
    seconds=round(time.monotonic()-start,3)
    b=call("GET",url).json()
    require(b["completed_pages"]==0 and b["native_text_index_state"]=="AVAILABLE_UNVERIFIED","NATIVE_STAGE_NOT_SEPARATE")
    summary=call("GET",index).json()
    require(summary["state"]=="VERIFIED_NATIVE_TEXT_CANDIDATE" and summary["pages"]==TOTAL and summary["nonempty_pages"]==TOTAL and summary["source_sha256"]==PIN and summary["numeric_admission"]==0 and summary["production_admission"]=="DENIED","SUMMARY")
    selected=[1,793,1586]
    with fitz.open(source) as doc:
        for n in selected:
            data=call("GET",index,params={"page":n}).json()
            row=data["selected_page"]
            require(data["index_sha256"]==summary["index_sha256"] and row["page"]==n and row["locator"]=="pdf#page="+str(n) and row["text"]==doc[n-1].get_text(),"SELECTED_PAGE")
    exported=ROOT/"native-index-export.jsonl"
    with call("GET",index,params={"download":1},stream=True) as r:
        require("native-text-candidate.jsonl" in r.headers["Content-Disposition"],"DOWNLOAD_NAME")
        with exported.open("wb") as f:
            for chunk in r.iter_content(65536):f.write(chunk)
    require(digest(exported)==summary["index_sha256"] and exported.stat().st_size==summary["bytes"],"DOWNLOAD_HASH")
    # Independently replay every native text page against the exact PDF;
    # this is lexical equivalence with the selected engine, not semantic truth.
    with exported.open(encoding="utf8") as f,fitz.open(source) as doc:
        header=json.loads(f.readline());require(header["source_sha256"]==PIN and header["physical_pages"]==TOTAL,"EXPORT_HEADER")
        for n in range(1,TOTAL+1):
            row=json.loads(f.readline());text=doc[n-1].get_text()
            require(row["page"]==n and row["text"]==text and row["text_sha256"]==hashlib.sha256(text.encode("utf8")).hexdigest().upper(),"EXPORT_PAGE")
        tail=json.loads(f.readline());require(tail["pages"]==TOTAL and tail["nonempty_pages"]==TOTAL and not f.read(1),"EXPORT_END")
    b=call("POST",url,json={"action":"pause"}).json()
    require(b["worker"]["state"]=="PAUSED" and b["completed_pages"]==0,"PAUSE_SCOPE")
    subprocess.run(["php","artisan","pi:pdf-worker","--once"],cwd="laravel",timeout=30,check=True)
    require(call("GET",index).json()["index_sha256"]==summary["index_sha256"],"REOPEN_HASH")
    # Same-tenant authorized path only. Missing/foreign identifiers indistinguishable.
    foreign="A"*64
    s=requests.Session()
    s.headers.update({"Accept":"application/json","Origin":j.j.ORIGIN,"Referer":j.j.ORIGIN+"/login.html"})
    r=s.get(j.j.ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    r=s.post(j.j.ORIGIN+"/api/auth/login",json={"username":"r93_ci_viewer","password":"R93-CI-Viewer-Password-Not-A-Secret!"},timeout=20);r.raise_for_status()
    require(s.get(j.j.ORIGIN+index,timeout=20).status_code==403,"VIEWER_SCOPE")
    receipt={"state":"PASS_NATIVE_LEXICAL_ONLY","scope":"real upload, actual Laravel worker native-first stage, verified full streamed JSONL export and selected page reads; no structural inference","physical_pages":TOTAL,"native_pages":summary["pages"],"nonempty_pages":summary["nonempty_pages"],"structural_completed_pages":0,"worker_seconds":seconds,"index_bytes":summary["bytes"],"index_sha256":summary["index_sha256"],"source_sha256":PIN,"selected_pages":selected,"all_page_text_exact_engine_replay":True,"pause_and_reopen":True,"viewer_denied":True,"numeric_admission":0,"production_admission":"DENIED"}
    out=ROOT/"native-index-receipt";out.mkdir();(out/"summary.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    print("PI_LARGE_NATIVE_INDEX_ACCEPTANCE="+json.dumps(receipt),flush=True)
if __name__=="__main__":main()
