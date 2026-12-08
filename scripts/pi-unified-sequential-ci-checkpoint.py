"""CI-only sequential full-original qualification with portable committed checkpoints.
Never import user archives, secrets, DBs, or arbitrary paths. No production import API."""
import hashlib,json,os,re,shutil,subprocess,time
from pathlib import Path
import requests
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location("journey",Path(__file__).with_name("pi-unified-http-journey.py"))
j=module_from_spec(spec);spec.loader.exec_module(j)
ROOT=j.ROOT.resolve()
PIN=j.SOURCES["planning"][1]
DOC="QA-RENSTRA-SEQUENTIAL-ADAPTIVE"
def sha(p):return j.sha(p.read_bytes())
def guard():
    assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing"
    assert os.environ.get("DB_CONNECTION")=="sqlite"
    for k in ("DB_DATABASE","LARAVEL_STORAGE_PATH"):
        assert Path(os.environ[k]).resolve().is_relative_to(ROOT)
def session():
    s=requests.Session();s.headers.update({"Accept":"application/json","Origin":j.ORIGIN,"Referer":j.ORIGIN+"/regulatory-sources-r70b.html"})
    def call(method,path,**kw):
        r=s.request(method,j.ORIGIN+path,timeout=45,**kw);r.raise_for_status();return r
    s.headers["X-CSRF-TOKEN"]=call("GET","/api/auth/setup-status").json()["csrf"]
    call("POST","/api/auth/login",json={"username":"r93_ci_operator","password":"R93-CI-Only-Password-Not-A-User-Secret!"})
    s.headers["X-CSRF-TOKEN"]=call("GET","/api/auth/setup-status").json()["csrf"]
    return call
def verify_batches(folder,job,manifest=None):
    assert not folder.is_symlink() and folder.is_dir()
    files=sorted(folder.glob("batch-*.json"),key=lambda p:int(p.stem.split("-")[1]))
    expected=1;versions={};entries=[];total=0
    for p in files:
        assert re.fullmatch(r"batch-[1-9]\d*\.json",p.name) and p.is_file() and not p.is_symlink()
        size=p.stat().st_size;total+=size
        assert 0<size<=24*1024**2 and total<=128*1024**2
        d=json.loads(p.read_text(encoding="utf8"));n=int(p.stem.split("-")[1]);pages=d["selected_pages"]
        assert d["schema"]=="PI_UNIFIED_PDF_V1" and d["source_sha256"]==PIN and d["physical_pages"]==124
        assert n==expected and pages==list(range(n,pages[-1]+1)) and len(pages)<=16 and pages[-1]<=124
        assert [x["page"] for x in d["pages"]]==pages
        for k,v in d["engines"].items():
            assert k not in versions or versions[k]==v
            versions[k]=v
        expected=pages[-1]+1
        entries.append({"file":p.name,"sha256":sha(p),"bytes":size,"start":n,"end":pages[-1]})
    result={"schema":"PI_CI_ADAPTIVE_CHECKPOINT_V1","job_id":job,"document_id":DOC,"source_sha256":PIN,"physical_pages":124,"completed_pages":expected-1,"batch_policy":"ADAPTIVE_V1","batches":entries,"engines":versions}
    if manifest is not None:assert result==manifest,"Checkpoint manifest/scope mismatch"
    return result
def main():
    guard();src,_,_=j.obtain("planning");assert sha(src)==PIN
    call=session()
    with src.open("rb") as f:
        r=call("POST","/api/document-evidence",data={"document_id":DOC,"extraction_scope":"NATIVE_DEFAULT"},files={"file":("renstra.pdf",f,"application/pdf")})
    assert r.status_code==202
    b=r.json();job=b["job_id"];url="/api/document-evidence/pdf-jobs/"+job
    assert re.fullmatch(r"[A-F0-9]{64}",job) and b["completed_pages"]==0 and b["physical_pages"]==124
    candidates=list(Path(os.environ["LARAVEL_STORAGE_PATH"]).resolve().rglob(".pdf-job-"+job))
    assert len(candidates)==1
    folder=candidates[0];assert folder.resolve().is_relative_to(ROOT) and not folder.is_symlink()
    meta=json.loads((folder/"job.json").read_text(encoding="utf8"))
    assert meta["batch_policy"]=="ADAPTIVE_V1" and meta["source_sha256"]==PIN and sha(folder/"source.pdf")==PIN
    incoming=ROOT/"prior-checkpoint"
    expected_prior=os.environ.get("PI_CI_PREDECESSOR_MANIFEST_SHA256","")
    expected_pages=os.environ.get("PI_CI_PREDECESSOR_PAGES","")
    if expected_prior:
        assert re.fullmatch(r"[A-F0-9]{64}",expected_prior)
        assert incoming.is_dir() and not incoming.is_symlink(),"Pinned predecessor unavailable"
        assert sha(incoming/"manifest.json")==expected_prior,"Pinned predecessor manifest mismatch"
    if incoming.exists():
        m=json.loads((incoming/"manifest.json").read_text(encoding="utf8"));verify_batches(incoming,job,m)
        if expected_pages:assert m["completed_pages"]==int(expected_pages),"Predecessor page mismatch"
        assert m["completed_pages"]>0 and not list(folder.glob("batch-*.json"))
        assert set(p.name for p in incoming.iterdir())=={"manifest.json",*(v["file"] for v in m["batches"])}
        for v in m["batches"]:
            dst=folder/v["file"]
            with dst.open("xb") as f:f.write((incoming/v["file"]).read_bytes())
            assert sha(dst)==v["sha256"]
        start=m["completed_pages"]
        assert call("GET",url).json()["completed_pages"]==start
        print("PI_SEQUENTIAL_RESUMED="+json.dumps({"job_id":job,"completed_pages":start,"batches":len(m["batches"])}),flush=True)
    else:
        assert not expected_prior and not expected_pages,"Refusing to restart pinned predecessor"
        start=0
    out=ROOT/"sequential-checkpoint";out.mkdir()
    def save():
        m=verify_batches(folder,job)
        for v in m["batches"]:
            dest=out/v["file"]
            if dest.exists():assert sha(dest)==v["sha256"]
            else:shutil.copyfile(folder/v["file"],dest)
        tmp=out/"manifest.tmp";tmp.write_text(json.dumps(m,indent=2),encoding="utf8");tmp.replace(out/"manifest.json")
        return m
    budget=int(os.environ.get("PI_CI_SESSION_SECONDS","1200"))
    max_ticks=int(os.environ.get("PI_CI_MAX_TICKS","3"))
    assert 1<=max_ticks<=32 and 60<=budget<=2400
    t=time.monotonic();m=save();ticks=0
    while ticks<max_ticks and time.monotonic()-t<budget:
        # One independent CLI process per committed batch, same durable queue.
        # A session stops before starting another batch; max single worker
        # timeout is accounted for separately in workflow timeout.
        previous=m["completed_pages"]
        p=subprocess.Popen(["php","-d","memory_limit=512M","artisan","pi:pdf-worker","--once"],cwd="laravel")
        try:
            while p.poll() is None:
                b=call("GET",url).json()
                if b.get("worker",{}).get("state")=="RETRY_REQUIRED":raise RuntimeError("WORKER_RETRY_REQUIRED")
                time.sleep(5)
            assert p.returncode==0
        finally:
            if p.poll() is None:p.terminate();p.wait(timeout=30)
            m=save()
        ticks+=1;b=call("GET",url).json()
        if b["schema"]=="PI_DOCUMENT_ARCHIVE_RECEIPT_V1":
            bundle=b["bundle_id"];path="/api/document-evidence/"+bundle
            assert m["completed_pages"]==124 and b["physical_pages"]==124
            assert j.sha(call("GET",path+"/original").content)==PIN
            assert j.sha(call("GET",path+"/result").content)==bundle
            assert call("GET",path+"?replay=1").json()["state"]=="RETAINED_OBSERVATION_REPLAY_MATCH"
            j.check_domain("full",b["unified_pdf"]["domain"])
            receipt={"state":"PASS","bundle_id":bundle,"pages":124,"prior_pages":start,"ticks":ticks,"scope":"adaptive actual sequential checkpoint sessions, not one uninterrupted machine","table_holds":b["unified_pdf"]["coverage"].get("table_holds",[])}
            final=ROOT/"sequential-final-receipt";final.mkdir()
            (final/"summary.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
            (final/"store.json").write_text(json.dumps(b,ensure_ascii=False),encoding="utf8")
            print("PI_SEQUENTIAL_FULL_ACCEPTANCE="+json.dumps(receipt),flush=True)
            return
        assert b["completed_pages"]==m["completed_pages"]>previous,(previous,b)
        print("PI_SEQUENTIAL_COMMITTED="+json.dumps({"completed_pages":m["completed_pages"],"prior":previous,"ticks":ticks}),flush=True)
    assert m["completed_pages"]>start
    print("PI_SEQUENTIAL_SESSION="+json.dumps({"state":"CHECKPOINT_RETAINED","prior_pages":start,"completed_pages":m["completed_pages"],"ticks":ticks,"seconds":round(time.monotonic()-t,2)}),flush=True)
if __name__=="__main__":main()
