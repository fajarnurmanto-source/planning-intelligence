"""Hosted Windows candidate package qualification. No protected owner paths.
Uses the existing raster-grid adapter unchanged. Geometry-only fixture:
no OCR, semantic, native dependency security or production approval.
"""
import hashlib
import importlib.metadata as metadata
import json
import os
from pathlib import Path
import platform
import struct
import subprocess
import sys
import tempfile
import zlib

ROOT=Path(__file__).resolve().parent.parent
LOCK=ROOT/"qualification/core-completion-20261205/windows/requirements-win-amd64-py314-candidate.lock"
PINS={
    "opencv_python_headless-4.14.0.94-cp37-abi3-win_amd64.whl":
        "cbed65415b8f6a9541c705afe3e64795840524d0ff3bc58f507826284a1dc64b",
    "numpy-2.5.5-cp314-cp314-win_amd64.whl":
        "20145b11776d2f7570cd61351b156a51d3a341822282095baa819d87272bc710",
}
def need(condition,reason):
    if not condition: raise RuntimeError(reason)
def digest(p):
    with p.open("rb") as f: return hashlib.file_digest(f,"sha256").hexdigest()
def child(args,timeout=120):
    r=subprocess.run([str(a) for a in args],capture_output=True,timeout=timeout,check=False)
    need(len(r.stdout)+len(r.stderr)<=4*1024*1024,"PI_VISUAL_CANDIDATE_OUTPUT_LIMIT")
    if r.returncode:
        print(r.stdout.decode("utf-8","replace")[-4000:])
        print(r.stderr.decode("utf-8","replace")[-4000:])
        raise RuntimeError("PI_VISUAL_CANDIDATE_CHILD_HOLD:"+str(r.returncode))
    return r.stdout.decode("utf-8","strict")
def png(path,merged=False):
    # Independent authored closed table with long physical segments; no
    # reliance on OpenCV to generate the image under test. Same dimensions
    # and axis layout as the existing selected geometry QA fixture.
    w,h=1600,(1050 if merged else 850)
    xs=[50,550,1050,1550]
    ys=[60,250,440,700,970] if merged else [70,300,530,760]
    pixels=[bytearray(b"\xff"*w) for _ in range(h)]
    def horizontal(y,a,b):
        for yy in range(y-2,y+3):pixels[yy][a-2:b+3]=b"\0"*(b-a+5)
    def vertical(x,a,b):
        for yy in range(a-2,b+3):pixels[yy][x-2:x+3]=b"\0"*5
    for i,x in enumerate(xs):vertical(x,ys[1] if merged and i==2 else ys[0],ys[-1])
    for i,y in enumerate(ys):horizontal(y,xs[1] if merged and i==1 else xs[0],xs[-1])
    def chunk(kind,data):
        return struct.pack(">I",len(data))+kind+data+struct.pack(">I",zlib.crc32(kind+data)&0xffffffff)
    path.write_bytes(b"\x89PNG\r\n\x1a\n"+chunk(b"IHDR",struct.pack(">IIBBBBB",w,h,8,0,0,0,0))
        +chunk(b"IDAT",zlib.compress(b"".join(b"\0"+r for r in pixels)))+chunk(b"IEND",b""))
    return xs,ys

def qualify(work):
    wheelhouse=work/"wheelhouse";wheelhouse.mkdir()
    # Keep the runner's Python and previously accepted owner QA immutable.
    child([sys.executable,"-I","-B","-m","venv",work/"venv"],180)
    py=work/"venv/Scripts/python.exe"
    pip=[py,"-I","-B","-m","pip","--isolated","--disable-pip-version-check","--no-cache-dir"]
    child(pip+["download","--index-url","https://pypi.org/simple","--only-binary=:all:",
               "--require-hashes","--no-deps","--timeout","30","--retries","1",
               "--dest",wheelhouse,"-r",LOCK],240)
    found={p.name:digest(p) for p in wheelhouse.iterdir() if p.is_file()}
    need(found==PINS,"PI_VISUAL_CANDIDATE_WHEEL_PIN_HOLD")
    child(pip+["install","--no-index","--find-links",wheelhouse,"--only-binary=:all:",
               "--require-hashes","--no-deps","-r",LOCK],180)
    child(pip+["check"],60)
    # Capture installed native libraries and declared license files for later
    # patch/SBOM review; these hashes are observations, not security approval.
    observation=child([py,"-I","-B","-c",'''import cv2,numpy as np,importlib.metadata as m,json,hashlib,pathlib,sys
from pathlib import Path
root=Path(sys.prefix).resolve()
def inspect(name):
    d=m.distribution(name); native=[];licenses=[]
    for entry in d.files or []:
        p=Path(d.locate_file(entry)).resolve()
        if not p.is_relative_to(root) or not p.is_file(): continue
        n=str(p.relative_to(root)).replace("\\\\","/")
        if p.suffix.lower() in (".dll",".pyd",".exe"):
            with p.open("rb") as f: native.append({"path":n,"sha256":hashlib.file_digest(f,"sha256").hexdigest(),"bytes":p.stat().st_size})
        if "license" in p.name.lower() or "notice" in p.name.lower():licenses.append(n)
    return {"version":d.version,"requires":d.requires or [],"native":native,"licenses":licenses}
print(json.dumps({"cv2":cv2.__version__,"numpy":np.__version__,"opencv":inspect("opencv-python-headless"),"numpy_distribution":inspect("numpy"),"build":cv2.getBuildInformation(),"installed":sorted(d.metadata["Name"].lower() for d in m.distributions())}))'''],60)
    obs=json.loads(observation)
    need(obs["opencv"]["version"]=="4.14.0.94" and obs["cv2"]=="4.14.0","PI_VISUAL_CANDIDATE_OPENCV_VERSION_HOLD")
    need(obs["numpy"]=="2.5.5" and obs["numpy_distribution"]["version"]=="2.5.5","PI_VISUAL_CANDIDATE_NUMPY_VERSION_HOLD")
    need(set(obs["installed"])=={"numpy","opencv-python-headless","pip"},"PI_VISUAL_CANDIDATE_EXTRA_PACKAGE_HOLD")
    need(obs["opencv"]["native"] and obs["numpy_distribution"]["native"],"PI_VISUAL_CANDIDATE_NATIVE_INVENTORY_HOLD")
    # The existing adapter is the implementation under test; expected
    # rectangle partitions come from the authored fixture, not its output.
    cases=[]
    adapter=ROOT/"scripts/pi-raster-grid.py"
    for merged in (False,True):
        name="merged" if merged else "regular"
        source=work/(name+".png");dest=work/(name+"-cleaned.png")
        xs,ys=png(source,merged)
        sha=digest(source).upper()
        r=json.loads(child([py,"-I","-B",adapter,source,sha,dest],45))
        expected={(row,row,col,col) for row in range(1,len(ys)) for col in range(1,len(xs))}
        if merged:
            expected.difference_update({(1,1,1,1),(2,2,1,1),(1,1,2,2),(1,1,3,3)})
            expected.update({(1,2,1,1),(1,1,2,3)})
        actual={(z["row"],z["row_end"],z["column"],z["column_end"]) for z in r.get("cell_rectangles",[])}
        need(r["state"]=="CLOSED_RECTANGULAR_GRID_CANDIDATE" and actual==expected
             and len(r["cell_rectangles"])==len(expected),"PI_VISUAL_CANDIDATE_GRID_HOLD:"+name)
        need(len(r["x_edges"])==len(xs) and len(r["y_edges"])==len(ys)
             and all(abs(a-b)<=3 for a,b in zip(r["x_edges"],xs))
             and all(abs(a-b)<=3 for a,b in zip(r["y_edges"],ys)),"PI_VISUAL_CANDIDATE_COORDINATE_HOLD:"+name)
        need(r["raster_sha256"]==sha and digest(source).upper()==sha
             and r["ocr_input_raster_sha256"]==digest(dest).upper()
             and r["removed_rule_pixels"]>0,"PI_VISUAL_CANDIDATE_DERIVATIVE_HOLD")
        bad=work/(name+"-bad.png")
        hold=json.loads(child([py,"-I","-B",adapter,source,"0"*64,bad],30))
        need(hold["state"]=="GRID_RASTER_PIN_HOLD" and not bad.exists(),"PI_VISUAL_CANDIDATE_TAMPER_HOLD")
        cases.append({"name":name,"rectangles_expected":len(expected),"rectangles_exact":len(actual),"coordinate_tolerance_pixels":3,"source_unchanged":True,"tampered_pin":"HOLD"})
    result={"schema":"PI_WINDOWS_VISUAL_PACKAGE_CANDIDATE_V1","source_head":os.environ.get("GITHUB_SHA"),
        "state":"PINNED_WHEELS_AND_GRID_COMPATIBILITY_PASS","scope":"HOSTED_WINDOWS_GEOMETRY_ONLY",
        "python":platform.python_version(),"wheels":found,"packages":obs,"geometry":cases,
        "native_security":"NOT_ASSESSED","tesseract_and_poppler":"NOT_QUALIFIED_BY_THIS_JOB",
        "actual_ocr_and_semantics":"NOT_ASSESSED","owner_worker":"NOT_ASSESSED","numeric_admission":0,
        "production_admission":"DENIED"}
    output=Path(os.environ["RUNNER_TEMP"])/"pi-visual-package-candidate.json"
    need(not output.exists(),"PI_VISUAL_CANDIDATE_RECEIPT_EXISTS")
    output.write_text(json.dumps(result,indent=2),encoding="utf-8")
    print("PI_WINDOWS_VISUAL_PACKAGE_CANDIDATE="+json.dumps({k:v for k,v in result.items() if k!="packages"}))
    print("PI_WINDOWS_VISUAL_NATIVE_INVENTORY="+json.dumps({"opencv":len(obs["opencv"]["native"]),"numpy":len(obs["numpy_distribution"]["native"]),"license_files":len(obs["opencv"]["licenses"])+len(obs["numpy_distribution"]["licenses"])}))

def main():
    need(os.environ.get("GITHUB_ACTIONS")=="true" and os.name=="nt" and os.environ.get("RUNNER_TEMP"),"PI_VISUAL_CANDIDATE_HOSTED_ONLY")
    need(sys.version_info[:2]==(3,14) and struct.calcsize("P")==8 and platform.machine().upper() in ("AMD64","X86_64"),"PI_VISUAL_CANDIDATE_PLATFORM_HOLD")
    with tempfile.TemporaryDirectory(prefix="pi-visual-package-",dir=os.environ["RUNNER_TEMP"]) as directory:
        qualify(Path(directory))

if __name__=="__main__":main()
