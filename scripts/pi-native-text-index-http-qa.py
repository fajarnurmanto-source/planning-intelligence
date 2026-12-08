"""Actual 1586-page original, existing authenticated Laravel upload and worker.
CI only. No inference, no table/semantic admission, no owner runtime."""
import hashlib,json,os,subprocess,time
from pathlib import Path
import fitz,requests
ROOT=Path(os.environ["RUNNER_TEMP"]).resolve()
ORIGIN="http://127.0.0.1:19893"
PIN="979E6721F21F1DBA7D393B2BA699A3ABC5FE8A434376168B405457C6B5570E84"
TOTAL=1586
def sha(raw):return hashlib.sha256(raw).hexdigest().upper()
def login(user,password):
    s=requests.Session();s.headers.update({"Accept":"application/json","Origin":ORIGIN,"Referer":ORIGIN+"/login.html"})
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    r=s.post(ORIGIN+"/api/auth/login",json={"username":user,"password":password},timeout=20);r.raise_for_status()
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    return s
def main():
    assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing" and os.environ.get("PI_UNIFIED_NATIVE_TEXT_INDEX")=="true"
    src=ROOT/"source.pdf";assert sha(src.read_bytes())==PIN
    s=login("r93_ci_operator","R93-CI-Only-Password-Not-A-User-Secret!")
    with src.open("rb") as f:
        r=s.post(ORIGIN+"/api/document-evidence",data={"document_id":"QA-NATIVE-FIRST-1586","extraction_scope":"NATIVE_DEFAULT"},files={"file":("perda.pdf",f,"application/pdf")},timeout=45)
    assert r.status_code==202,r.text[:500]
    b=r.json();assert b["physical_pages"]==TOTAL and b["completed_pages"]==0 and b["source_sha256"]==PIN
    url=ORIGIN+"/api/document-evidence/pdf-jobs/"+b["job_id"]
    assert b["native_text_index_state"]=="PENDING"
    assert s.get(url+"/native-text",timeout=15).status_code==409
    t=time.monotonic()
    subprocess.run(["php","-d","memory_limit=128M","artisan","pi:pdf-worker","--once"],cwd="laravel",check=True,timeout=180)
    seconds=time.monotonic()-t
    r=s.get(url,timeout=20);r.raise_for_status();b=r.json()
    assert b["completed_pages"]==0 and b["native_text_index_state"]=="AVAILABLE_UNVERIFIED" and b["worker"]["state"]=="QUEUED",b
    r=s.post(url,json={"action":"pause"},timeout=15);r.raise_for_status();assert r.json()["worker"]["state"]=="PAUSED"
    r=s.get(url+"/native-text",timeout=30);r.raise_for_status();m=r.json()
    assert m["state"]=="VERIFIED_NATIVE_TEXT_CANDIDATE" and m["pages"]==TOTAL and m["nonempty_pages"]==TOTAL
    assert m["numeric_admission"]==0 and m["production_admission"]=="DENIED" and m["selected_page"] is None
    with fitz.open(src) as doc:
        for n in [1,793,1586]:
            r=s.get(url+"/native-text",params={"page":n},timeout=30);r.raise_for_status();p=r.json()["selected_page"]
            assert p["page"]==n and p["text"]==doc[n-1].get_text() and p["text_sha256"]==sha(p["text"].encode("utf8"))
    r=s.get(url+"/native-text",params={"download":1},timeout=30);r.raise_for_status()
    raw=r.content;assert sha(raw)==m["index_sha256"] and len(raw)==m["bytes"]
    assert "native-text-candidate.jsonl" in r.headers["Content-Disposition"]
    rows=raw.splitlines();assert len(rows)==TOTAL+2
    with fitz.open(src) as doc:
        for i,line in enumerate(rows[1:-1],1):
            row=json.loads(line);assert row["page"]==i and row["text"]==doc[i-1].get_text()
    viewer=login("r93_ci_viewer","R93-CI-Viewer-Password-Not-A-Secret!")
    assert viewer.get(url+"/native-text",timeout=15).status_code==403
    # Same tenant, verified job path, only this disposable CI file.
    assert s.get(ORIGIN+"/api/document-evidence/pdf-jobs/"+"A"*64+"/native-text",timeout=15).status_code==409
    assert s.get(url+"/native-text",params={"page":1587},timeout=15).status_code==409
    storage=Path(os.environ["LARAVEL_STORAGE_PATH"]).resolve()
    assert storage.is_relative_to(ROOT)
    paths=list(storage.rglob(".pdf-job-"+b["job_id"]+"/native-text-index/pages.jsonl"))
    assert len(paths)==1 and paths[0].resolve().is_relative_to(storage)
    with paths[0].open("ab") as f:f.write(b"{}\n")
    assert s.get(url+"/native-text",timeout=15).status_code==409
    receipt={"state":"PASS","physical_pages":TOTAL,"native_pages":m["pages"],"exact_page_text_matches":TOTAL,"index_bytes":m["bytes"],"index_sha256":m["index_sha256"],"worker_seconds":round(seconds,3),"structured_pages":0,"viewer_denied":True,"unknown_job_denied":True,"out_of_range_denied":True,"tamper_denied":True,"download_hash_matches":True,"numeric_admission":0,"production_admission":"DENIED","scope":"actual official 1586-page original native lexical stage only; no structured inference"}
    (ROOT/"native-text-index-receipt.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    print("PI_NATIVE_FIRST_REAL_ACCEPTANCE="+json.dumps(receipt),flush=True)
if __name__=="__main__":main()
