"""Bounded immutable upstream QA feature discovery, not official planning evidence."""
import json,subprocess,sys,re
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
names=[x["name"] for x in data if x.get("type")=="file" and re.fullmatch(r"[A-Za-z0-9_.-]{1,100}\.docx",x.get("name","")) and "table" in x["name"].lower() and 0<x.get("size",0)<=2000000 and x["name"] not in ("deep-table-cell.docx","table_footnotes.docx")]
names.sort(key=lambda n:("nested" not in n.lower(),n.lower()))
observations=[]
for i,n in enumerate(names[:16],1):
    p=subprocess.run([sys.executable,"scripts/pi-real-structural-office-review.py",str(root),"POI-NESTED-"+str(i),prefix+n],capture_output=True,timeout=85)
    line=next((l for l in p.stdout.decode("utf8",errors="replace").splitlines() if l.startswith("PI_REAL_NESTED_FOOTNOTE_REVIEW=")),None)
    obs=json.loads(line.split("=",1)[1]) if line else {"state":"PROCESS_HOLD","url":prefix+n}
    observations.append(obs)
    print("PI_UPSTREAM_NESTED_REVIEW="+json.dumps(obs),flush=True)
    if obs.get("nested_cells",0)>0 and obs.get("nested_cells")==obs.get("exact_nested_cells") and obs.get("state","").startswith("EXACT_"):break
print("PI_UPSTREAM_NESTED_SUMMARY="+json.dumps({"state":"BOUNDED_EXTERNAL_QA_ONLY","candidate_names":len(names),"attempts":len(observations),"positive":sum(x.get("nested_cells",0)>0 and x.get("nested_cells")==x.get("exact_nested_cells") and x.get("state","").startswith("EXACT_") for x in observations),"numeric_admission":0,"production_admission":"DENIED"}),flush=True)
