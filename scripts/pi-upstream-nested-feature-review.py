"""Bounded immutable upstream QA feature discovery, not official planning evidence."""
import json,subprocess,sys,re,io,zipfile,xml.etree.ElementTree as ET,hashlib
from pathlib import Path
root=Path(sys.argv[1])
commit="009b6501f2356f2e6036b38c756d3ee7a0e0d9b1"
index="https://api.github.com/repos/apache/poi/contents/test-data/document?ref="+commit
prefix="https://raw.githubusercontent.com/apache/poi/"+commit+"/test-data/document/"
r=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","10","--max-time","25","--max-filesize","4000000",index],capture_output=True,timeout=35)
if r.returncode:
    print("PI_UPSTREAM_NESTED_SUMMARY="+json.dumps({"state":"PUBLIC_INDEX_HOLD","attempts":0}));sys.exit(0)
data=json.loads(r.stdout)
if not isinstance(data,list):raise ValueError("PUBLIC_INDEX_SHAPE_HOLD")
names=[x["name"] for x in data if x.get("type")=="file" and re.fullmatch(r"[A-Za-z0-9_.-]{1,100}\.docx",x.get("name","")) and 0<x.get("size",0)<=500000 and x["name"] not in ("deep-table-cell.docx","table_footnotes.docx") and not re.search(r"fuzz|crash|invalid|corrupt|encrypted|ole|macro|bomb",x["name"],re.I)]
names.sort(key=lambda n:("nested" not in n.lower(),"table" not in n.lower(),n.lower()))
observations=[];scanned=0;selected=0;downloaded=0
W="{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
# Feature-first ZIP/XML triage; no Office execution or unbounded unzip.
for n in names[:96]:
    if downloaded>=16000000 or selected>=8:break
    q=subprocess.run(["curl","-fsS","--proto","=https","--connect-timeout","5","--max-time","10","--max-filesize","500000",prefix+n],capture_output=True,timeout=15)
    scanned+=1
    if q.returncode:continue
    downloaded+=len(q.stdout)
    if downloaded>16000000:break
    try:
        with zipfile.ZipFile(io.BytesIO(q.stdout)) as z:
            if len(z.infolist())>4096 or len(set(z.namelist()))!=len(z.namelist()):continue
            if z.getinfo("word/document.xml").file_size>2000000:continue
            raw=z.read("word/document.xml")
            if re.search(rb"<!\s*(DOCTYPE|ENTITY)\b",raw,re.I):continue
            body=ET.fromstring(raw).find(W+"body")
            if body is None:continue
            depths=[]
            def walk(e,depth=0):
                if e.tag==W+"tbl":depth+=1;depths.append(depth)
                if depth>12:return
                for c in e:walk(c,depth)
            walk(body)
            if not depths or max(depths)<2 or max(depths)>12:continue
    except (zipfile.BadZipFile,KeyError,ET.ParseError,RuntimeError,RecursionError):continue
    selected+=1;i=selected
    print("PI_UPSTREAM_NESTED_FEATURE_PREFLIGHT="+json.dumps({"name":n,"max_depth":max(depths),"source_sha256":hashlib.sha256(q.stdout).hexdigest().upper()}),flush=True)
    p=subprocess.run([sys.executable,"scripts/pi-real-structural-office-review.py",str(root),"POI-NESTED-"+str(i),prefix+n],capture_output=True,timeout=85)
    line=next((l for l in p.stdout.decode("utf8",errors="replace").splitlines() if l.startswith("PI_REAL_NESTED_FOOTNOTE_REVIEW=")),None)
    obs=json.loads(line.split("=",1)[1]) if line else {"state":"PROCESS_HOLD","url":prefix+n}
    observations.append(obs)
    print("PI_UPSTREAM_NESTED_REVIEW="+json.dumps(obs),flush=True)
    if obs.get("nested_cells",0)>0 and obs.get("nested_cells")==obs.get("exact_nested_cells") and obs.get("state","").startswith("EXACT_"):break
print("PI_UPSTREAM_NESTED_SUMMARY="+json.dumps({"state":"BOUNDED_EXTERNAL_QA_ONLY","candidate_names":len(names),"scanned":scanned,"downloaded_bytes":downloaded,"feature_selected":selected,"attempts":len(observations),"positive":sum(x.get("nested_cells",0)>0 and x.get("nested_cells")==x.get("exact_nested_cells") and x.get("state","").startswith("EXACT_") for x in observations),"numeric_admission":0,"production_admission":"DENIED"}),flush=True)
