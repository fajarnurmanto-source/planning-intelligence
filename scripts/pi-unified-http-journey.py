"""Real authenticated HTTP journey against isolated Laravel, real PDF files.
No fake engine output and no owner runtime. Explicit selected-page coverage.
"""
import hashlib,json,os,sys,time
from pathlib import Path
import requests
import fitz
ROOT=Path(os.environ["RUNNER_TEMP"])
ORIGIN="http://127.0.0.1:19893"
assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing"
SOURCES={
"planning":("https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf","836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD",[101]),
"fiscal":("https://jdih.kukarkab.go.id/storage/Peraturan/2026-02/19/2025pb6402051.pdf","32C9CAD02B2AE49DCE72DBF851C59C2E97451410D1731303885F7BE835B064D9",[311,312]),
"amendment":("https://jdih.jogjakota.go.id/index.php/pages/download_file/l6SYnQ70k3R3D70k3R3D","CCAA8C1B169EA7188DA37D0322E27BA59944F33FC3C2D2068003B23CADE5536E",[45]),
"scan":("https://e-gov.gunungkidulkab.go.id/uploads/2026/137_kecamatan%20rongkop/69cb7e50bc0d7Laporan_Kinerja.pdf","3EE20D0F794E0D6FB496580C0CB33EEE57BBE7868555C2684B1963BF083566A3",[63])}
GOLD={"2.11.11.2.01.0004":("45",["1.404.846.250","1.433.420.823","1.469.801.043","1.507.998.813","1.556.381.718"]),"2.11.11.2.01.0008":("1",["24.480.000","24.977.923","25.611.863","26.277.474","27.120.565"]),"2.11.11.2.01.0011":("1",["365.211.500","372.639.902","382.097.503","392.027.603","404.605.487"])}
def sha(b):return hashlib.sha256(b).hexdigest().upper()
def obtain(case):
    url,pin,pages=SOURCES[case];f=ROOT/(case+".pdf")
    if not f.exists():
        r=requests.get(url,timeout=120);r.raise_for_status();f.write_bytes(r.content)
    assert sha(f.read_bytes())==pin,case+" source drift"
    return f,pin,pages
def check_domain(case,domain):
    if case in ("planning","full","mixed","batch"):
        observed={(r["code"],r["year"],r["role"],r["raw"].replace(" ","")) for r in domain["planning"]}
        expected={(code,2026+j,role,val) for code,(target,pagu) in GOLD.items() for j in range(5) for role,val in [("TARGET",target),("PAGU",pagu[j])]}
        assert expected<=observed,("missing planning",sorted(expected-observed))
    if case in ("scan","mixed"):
        expected={("1."+str(i),"Dokumen",v) for i,v in enumerate(["8","2","15","4","1","6"],1)}
        actual={(r["code"],r["unit"],r["raw"]) for r in domain["performance"]}
        assert expected<=actual,("missing performance",sorted(expected-actual))
    if case in ("amendment","mixed"):
        rows=domain["fiscal"]
        assert any(r.get("kind")=="AMENDMENT" and r["code"]=="5.3.01" and r["before"]=="15.119.783.229" and r["after"]=="11.104.677.229" and r["change"]=="(4.015.106.000)" for r in rows), "missing signed amendment"
    if case=="fiscal":
        rows=domain["fiscal"]
        gold=[("0002","4.814.762"),("0003","0"),("0004","225.340"),("0005","45.900"),("0009","98.000"),("0010","0")]
        for suffix,value in gold:
            assert any(r.get("kind")=="ACCOUNT" and r["code"]=="5.1.02.01.001.00026" and r.get("subactivity")=="1.05.01.2.06."+suffix and r["amount"].replace(",00","")==value for r in rows),(suffix,value)
def main():
    mode=sys.argv[1];out=ROOT/"pi-unified-receipts";out.mkdir(exist_ok=True)
    s=requests.Session();s.headers.update({"Accept":"application/json","Origin":ORIGIN,"Referer":ORIGIN+"/regulatory-sources-r70b.html"})
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    r=s.post(ORIGIN+"/api/auth/login",json={"username":"r93_ci_operator","password":"R93-CI-Only-Password-Not-A-User-Secret!"},timeout=20);r.raise_for_status()
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    print("PI_UNIFIED_HTTP_LOGIN=PASS",flush=True)
    for case in {"native":["planning","fiscal","amendment"],"scan":["scan","mixed"],"full":["full"],"batch":["batch"],"supplement":["amendment"]}[mode]:
        if case=="batch":
            src,_,_=obtain("planning");f=ROOT/"batch.pdf";d=fitz.open()
            with fitz.open(src) as doc:d.insert_pdf(doc,from_page=93,to_page=104)
            d.save(f);d.close();pin=sha(f.read_bytes());pages=[]
        elif case=="mixed":
            f=ROOT/"mixed.pdf";d=fitz.open()
            for k in ["planning","scan","amendment"]:
                src,_,pages=obtain(k)
                with fitz.open(src) as doc:d.insert_pdf(doc,from_page=pages[0]-1,to_page=pages[0]-1)
            d.save(f);d.close();pin=sha(f.read_bytes());pages=[]
        else:
            f,pin,pages=obtain("planning" if case=="full" else case)
            if case=="full":pages=[]
        form=[("document_id","QA-"+case),("extraction_scope","PDF_NATIVE_TABLES" if pages else "NATIVE_DEFAULT")]
        form.extend(("native_table_pages[]",str(p)) for p in pages)
        print("PI_UNIFIED_HTTP_START="+case,flush=True);t=time.monotonic()
        with f.open("rb") as file:
            r=s.post(ORIGIN+"/api/document-evidence",data=form,files={"file":(f.name,file,"application/pdf")},timeout=1800)
        print("PI_UNIFIED_HTTP_UPLOAD="+case+":"+str(r.status_code),flush=True)
        if case in ("full","batch"):
            assert r.status_code==202,r.text[:500]
            b=r.json();job=b["job_id"];job_url=ORIGIN+"/api/document-evidence/pdf-jobs/"+job
            assert b["completed_pages"]==0 and b["source_sha256"]==pin
            while b["schema"]=="PI_PDF_JOB_V1":
                prior=b["completed_pages"];r=s.post(job_url,timeout=1800);r.raise_for_status();b=r.json()
                if b["schema"]=="PI_PDF_JOB_V1":
                    assert b["completed_pages"]>prior
                    reopened=s.get(job_url,timeout=60);reopened.raise_for_status();assert reopened.json()["completed_pages"]==b["completed_pages"]
                    print("PI_PDF_BATCH_COMMITTED="+json.dumps({"case":case,"done":b["completed_pages"],"physical":b["physical_pages"]}),flush=True)
            assert b["schema"]=="PI_DOCUMENT_ARCHIVE_RECEIPT_V1"
            repeat=s.post(job_url,timeout=120);repeat.raise_for_status();assert repeat.json()["bundle_id"]==b["bundle_id"]
        else:
            if r.status_code!=201:raise AssertionError(r.text[:500])
            b=r.json()
        (out/(case+"-store.json")).write_text(json.dumps(b,ensure_ascii=False),encoding="utf8")
        assert b["source_sha256"]==pin and b["extraction_scope"]=="PDF_UNIFIED"
        v=b["unified_pdf"];cv=v["coverage"]
        assert cv["selected_pages"]==(pages or list(range(1,b["physical_pages"]+1)))
        assert set(cv["engines"])==({"mineru","docling"} if case=="mixed" else {"docling"} if case=="scan" else set(cv["engines"]) if case in ("full","batch") else {"mineru"})
        assert b["catalogue"]["records"]
        id=b["bundle_id"];url=ORIGIN+"/api/document-evidence/"+id
        reopened=s.get(url,timeout=120);reopened.raise_for_status();assert reopened.json()["bundle_id"]==id
        replay=s.get(url+"?replay=1",timeout=120);replay.raise_for_status();q=replay.json()
        (out/(case+"-replay.json")).write_text(json.dumps(q,ensure_ascii=False),encoding="utf8")
        assert q["state"]=="RETAINED_OBSERVATION_REPLAY_MATCH" and q["unified_pdf"]==v
        original=s.get(url+"/original",timeout=120);original.raise_for_status();assert sha(original.content)==pin
        check_domain(case,v["domain"])
        if mode=='supplement':assert all(r['kind']=='AMENDMENT' for r in v['domain']['fiscal']), 'AMENDMENT_DUPLICATE_CLASSIFICATION'
        assert all("pdf#page=" in r["locator"] and len(r["evidence_id"])==64 for group in ("planning","fiscal","performance") for r in v["domain"][group])
        receipt={"case":case,"bundle_id":id,"source_sha256":pin,"physical_pages":b["physical_pages"],"selected_pages":cv["selected_pages"],"engines":cv["engines"],"tables":len(cv["tables"]),"fragments":b["fragment_count"],"domain_counts":{k:len(v["domain"][k]) for k in ("planning","fiscal","performance")},"seconds":round(time.monotonic()-t,2),"original_hash":"MATCH","replay":"RETAINED_OBSERVATION_REPLAY_MATCH","domain_check":"PASS","advisories":cv["resource_advisories"],"scope":"isolated real HTTP; mixed is a derived fixture; not fresh model rerun"}
        print("PI_UNIFIED_JOURNEY="+json.dumps(receipt),flush=True)
        (out/(case+"-summary.json")).write_text(json.dumps(receipt,indent=2),encoding="utf8")
if __name__=="__main__":main()
