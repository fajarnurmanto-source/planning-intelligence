"""Isolated full-document qualification, sharded extraction with durable
batch artifacts. Same adapter, same eight-page/one-overlap scope as PI.
No production runtime or external inference; original hash pinned."""
import argparse, hashlib, json, os, subprocess, sys, time
from pathlib import Path
import fitz
PIN="836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD"
def main():
    p=argparse.ArgumentParser();p.add_argument("source",type=Path);p.add_argument("start",type=int);p.add_argument("end",type=int);p.add_argument("out",type=Path);a=p.parse_args()
    assert os.environ.get("GITHUB_ACTIONS")=="true"
    assert hashlib.sha256(a.source.read_bytes()).hexdigest().upper()==PIN
    with fitz.open(a.source) as d:assert len(d)==124
    assert a.start in range(1,125,8) and a.end==min(124,a.end) and (a.end%8==0 or a.end==124)
    a.out.mkdir(parents=True,exist_ok=True)
    script=Path(__file__).resolve().parents[1]/"laravel/scripts/pi-unified-pdf.py"
    for start in range(a.start,a.end+1,8):
        end=min(start+7,124);first=max(1,start-1);nums=list(range(first,end+1))
        target=a.out/f"observations-{start}.json";temp=target.with_suffix(".tmp")
        t=time.monotonic()
        subprocess.run([sys.executable,str(script),str(a.source),str(temp),"--pages",*map(str,nums)],check=True,timeout=1810)
        o=json.loads(temp.read_text(encoding="utf8"))
        assert o["schema"]=="PI_UNIFIED_PDF_V1" and o["source_sha256"]==PIN and o["physical_pages"]==124
        assert o["selected_pages"]==nums and [v["page"] for v in o["pages"]]==nums
        temp.replace(target)
        print("PI_SHARD_BATCH="+json.dumps({"start":start,"end":end,"overlap":first<start,"seconds":round(time.monotonic()-t,2),"sha256":hashlib.sha256(target.read_bytes()).hexdigest().upper(),"bytes":target.stat().st_size}),flush=True)
if __name__=="__main__":main()
