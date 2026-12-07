"""Actual local worker qualification: browser-independent HTTP intake,
checkpoint, pause/restart, final archive and single-file export. CI only."""
import hashlib,json,os,subprocess,time,sys
from pathlib import Path
import requests
import fitz
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location("journey",Path(__file__).with_name("pi-unified-http-journey.py"))
j=module_from_spec(spec);spec.loader.exec_module(j)
ROOT=j.ROOT; ORIGIN=j.ORIGIN
def main():
    assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing"
    src,_,_=j.obtain("planning");f=ROOT/"worker-sample.pdf"
    with fitz.open(src) as doc,fitz.open() as d:
        d.insert_pdf(doc,from_page=92,to_page=100);d.save(f)
    pin=j.sha(f.read_bytes());s=requests.Session()
    s.headers.update({"Accept":"application/json","Origin":ORIGIN,"Referer":ORIGIN+"/regulatory-sources-r70b.html"})
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    r=s.post(ORIGIN+"/api/auth/login",json={"username":"r93_ci_operator","password":"R93-CI-Only-Password-Not-A-User-Secret!"},timeout=20);r.raise_for_status()
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    with f.open("rb") as file:
        r=s.post(ORIGIN+"/api/document-evidence",data={"document_id":"QA-LOCAL-WORKER","extraction_scope":"NATIVE_DEFAULT"},files={"file":(f.name,file,"application/pdf")},timeout=15)
    assert r.status_code==202,r.text[:500];b=r.json();id=b["job_id"];url=ORIGIN+"/api/document-evidence/pdf-jobs/"+id
    assert b["completed_pages"]==0 and b["worker"]["state"]=="QUEUED" and b["source_sha256"]==pin
    def read():
        r=s.get(url,timeout=10);r.raise_for_status();return r.json()
    def action(a):
        r=s.post(url,json={"action":a},timeout=10);r.raise_for_status();return r.json()
    def tick():
        return subprocess.Popen(["php","artisan","pi:pdf-worker","--once"],cwd="laravel")
    def finish(p):
        try:assert p.wait(timeout=1815)==0
        finally:
            if p.poll() is None:p.kill()
    assert action("pause")["worker"]["state"]=="PAUSED";finish(tick());assert read()["completed_pages"]==0
    assert action("resume")["worker"]["state"]=="QUEUED"
    p=tick();observed_active=False
    try:
        for _ in range(100):
            if p.poll() is not None:break
            b=read()
            if b.get("worker",{}).get("state")=="RUNNING":
                observed_active=True;break
            time.sleep(.5)
        assert observed_active,"No active worker observed"
        b=action("pause");assert b["worker"]["state"]=="PAUSE_REQUESTED"
        # API responsiveness while the independent process is running.
        assert read()["worker"]["state"] in ("PAUSE_REQUESTED","PAUSED")
        finish(p)
    finally:
        if p.poll() is None:p.kill()
    b=read();assert b["completed_pages"]==8 and b["worker"]["state"]=="PAUSED",b
    finish(tick());assert read()["completed_pages"]==8
    print("PI_LOCAL_WORKER_CHECKPOINT="+json.dumps({"pages":8,"pause_at_boundary":True,"http_responsive_during_inference":True}),flush=True)
    assert action("resume")["worker"]["state"]=="QUEUED"
    # New processes recover same job. No HTTP calls to advance extraction.
    finish(tick());b=read();assert b["completed_pages"]==9
    finish(tick());b=read();assert b["schema"]=="PI_DOCUMENT_ARCHIVE_RECEIPT_V1",str(b)[:500]
    bundle=b["bundle_id"];v=b["unified_pdf"]
    assert v["coverage"]["selected_pages"]==list(range(1,10));j.check_domain("planning",v["domain"])
    last=[t for t in v["coverage"]["tables"] if t["page"]==9 and t["columns"]==15]
    assert len(last)==1 and last[0]["continues_prev"] is True
    r=s.get(ORIGIN+"/api/document-evidence/"+bundle+"/result",timeout=20);r.raise_for_status()
    assert j.sha(r.content)==bundle and r.json()["catalogue"]==b["catalogue"]
    assert "document.json" in r.headers["Content-Disposition"]
    r=s.get(ORIGIN+"/api/document-evidence/"+bundle+"/original",timeout=20);r.raise_for_status();assert j.sha(r.content)==pin
    r=s.get(ORIGIN+"/api/document-evidence/"+bundle+"?replay=1",timeout=30);r.raise_for_status();assert r.json()["state"]=="RETAINED_OBSERVATION_REPLAY_MATCH"
    receipt={"state":"PASS","pages":9,"checkpoint":8,"pause_after_active_batch":True,"worker_restart":True,"http_responsive":True,"export_hash_matches_bundle":True,"original_hash_matches":True,"replay":"PASS","planning_matches":30,"source_sha256":pin,"bundle_id":bundle}
    out=ROOT/"worker-receipt";out.mkdir();(out/"summary.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    (out/"store.json").write_text(json.dumps(b,ensure_ascii=False),encoding="utf8")
    print("PI_LOCAL_WORKER_ACCEPTANCE="+json.dumps(receipt),flush=True)
if __name__=="__main__":main()
