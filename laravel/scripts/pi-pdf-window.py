"""Choose a bounded next PDF window from cheap page observations.
No model inference. Thresholds are conservative heuristics, not accuracy claims."""
import argparse,json
from pathlib import Path
import fitz

def limit(native,images,drawings):
    if native>=12000 or images>=30:return 1
    if native<40 and images:return 2
    if images>=6 or (images>=2 and drawings>=250):return 4
    if drawings>=20:return 8
    return 16

def choose(profiles,start,n):
    end=start-1;cap=16
    for i,p in enumerate(profiles,start):
        if i>n or i>=start+cap:break
        new=limit(p["native_chars"],p["images"],p["drawings"])
        # Never pull an exceptionally complex page into a prior group.
        if i>start and (new==1 or i-start>=new):break
        cap=min(cap,new);end=i
        if i+1>=start+cap:break
    return list(range(max(1,start-1),max(start,end)+1))

def main():
    p=argparse.ArgumentParser();p.add_argument("source",type=Path);p.add_argument("start",type=int);a=p.parse_args()
    with fitz.open(a.source) as doc:
        n=len(doc)
        if not 1<=a.start<=n:raise ValueError("Invalid start")
        def profiles():
            for i in range(a.start,min(n,a.start+15)+1):
                page=doc[i-1]
                native=len(page.get_text().strip());images=len(page.get_images())
                # Drawing count cannot change the limit for these routes.
                drawings=0 if native>=12000 or images>=30 or (native<40 and images) or images>=6 else len(page.get_drawings())
                yield dict(native_chars=native,images=images,drawings=drawings)
        print(json.dumps({"schema":"PI_PDF_WINDOW_V1","physical_pages":n,"pages":choose(profiles(),a.start,n)},separators=(",",":")))
if __name__=="__main__":main()
