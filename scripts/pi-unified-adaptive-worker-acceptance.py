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
        d.insert_pdf(doc,from_page=69,to_page=83);d.save(f)
    pin=j.sha(f.read_bytes());s=requests.Session()
    total=15;windows=[];start=1
    while start<=total:
        plan=json.loads(subprocess.check_output([sys.executable,"laravel/scripts/pi-pdf-window.py",str(f),str(start)]));end=plan["pages"][-1];windows.append(end);start=end+1
    assert len(windows)>1 and windows[0]!=8,windows
    s.headers.update({"Accept":"application/json","Origin":ORIGIN,"Referer":ORIGIN+"/regulatory-sources-r70b.html"})
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    r=s.post(ORIGIN+"/api/auth/login",json={"username":"r93_ci_operator","password":"R93-CI-Only-Password-Not-A-User-Secret!"},timeout=20);r.raise_for_status()
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    with f.open("rb") as file:
        r=s.post(ORIGIN+"/api/document-evidence",data={"document_id":"QA-ADAPTIVE-LOCAL-WORKER","extraction_scope":"NATIVE_DEFAULT"},files={"file":(f.name,file,"application/pdf")},timeout=15)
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
    b=read();assert b["completed_pages"]==windows[0] and b["worker"]["state"]=="PAUSED",b
    finish(tick());assert read()["completed_pages"]==windows[0]
    print("PI_LOCAL_WORKER_CHECKPOINT="+json.dumps({"pages":windows[0],"pause_at_boundary":True,"http_responsive_during_inference":True}),flush=True)
    assert action("resume")["worker"]["state"]=="QUEUED"
    # New processes recover same job. No HTTP calls to advance extraction.
    for end in windows[1:]:
        finish(tick());b=read();assert b["completed_pages"]==end,b
    finish(tick());b=read();assert b["schema"]=="PI_DOCUMENT_ARCHIVE_RECEIPT_V1",str(b)[:500]
    bundle=b["bundle_id"];v=b["unified_pdf"]
    assert v["coverage"]["selected_pages"]==list(range(1,total+1)) and v["coverage"]["complete_document_scope"]
    assert v["domain"]["planning"],"Expected actual planning table candidates"
    locators={x["evidence_id"]:x["locator"] for x in b["catalogue"]["records"]}
    assert all(locators.get(x["evidence_id"])==x["locator"] for x in v["domain"]["planning"])
    r=s.get(ORIGIN+"/api/document-evidence/"+bundle+"/result",timeout=20);r.raise_for_status()
    assert j.sha(r.content)==bundle and r.json()["catalogue"]==b["catalogue"]
    assert "document.json" in r.headers["Content-Disposition"]
    r=s.get(ORIGIN+"/api/document-evidence/"+bundle+"/original",timeout=20);r.raise_for_status();assert j.sha(r.content)==pin
    r=s.get(ORIGIN+"/api/document-evidence/"+bundle+"?replay=1",timeout=30);r.raise_for_status();assert r.json()["state"]=="RETAINED_OBSERVATION_REPLAY_MATCH"
    receipt={"state":"PASS","pages":total,"checkpoint":windows[0],"windows":windows,"pause_after_active_batch":True,"worker_restart":True,"http_responsive":True,"export_hash_matches_bundle":True,"original_hash_matches":True,"replay":"PASS","planning_candidates":len(v["domain"]["planning"]),"source_sha256":pin,"bundle_id":bundle}
    out=ROOT/"worker-receipt";out.mkdir();(out/"summary.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    (out/"store.json").write_text(json.dumps(b,ensure_ascii=False),encoding="utf8")
    print("PI_ADAPTIVE_WORKER_ACCEPTANCE="+json.dumps(receipt),flush=True)
if __name__=="__main__":main()
