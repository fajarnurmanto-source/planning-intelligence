"""Provision candidate local PDF engines, never mutate existing PI or launcher.
Authorized owner action: a new isolated Windows x64 directory, public package
downloads, import/version checks only. No private document inference or billing.
"""
import argparse, hashlib, importlib, io, json, os, platform, re, shutil
import subprocess, sys, tarfile, tempfile, urllib.request, uuid
from pathlib import Path, PurePosixPath

BASE = Path(r"D:\Research\PlanningIntelligence")
ASSET = {"url":"https://github.com/astral-sh/python-build-standalone/releases/download/20261201/cpython-3.11.18%2B20261201-x86_64-pc-windows-msvc-install_only.tar.gz","sha256":"d43c7fd5ee3382cc92cdc4f7de18d075f9d8354565a7d47b2ca8d83ae0750e0d","bytes":49086960}
LOCK = Path(__file__).with_name("pi-document-engine-windows-py311-observed.txt")
CPU = ["torch==2.15.0+cpu","torchvision==0.29.2+cpu"]
MIN_FREE = 20 * 1024**3

def require(ok, reason):
    if not ok:
        raise RuntimeError(reason)

def file_sha(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f,"sha256").hexdigest()

def safe_path(p):
    for item in [*reversed(p.parents),p]:
        if item.exists():
            st=item.lstat()
            require(not item.is_symlink() and not getattr(st,"st_file_attributes",0)&0x400,
                    "REPARSE_HOLD")

def lock_lines():
    pins=[l.strip() for l in LOCK.read_text(encoding="utf-8").splitlines()
          if l.strip() and not l.startswith("#")]
    require(len(pins)>100 and len(pins)<250,"LOCK_SIZE_HOLD")
    require(all(re.fullmatch(r"[a-z0-9-]+==[A-Za-z0-9.+!_-]+",p) for p in pins),"LOCK_FORMAT_HOLD")
    require(len({p.split("==")[0] for p in pins})==len(pins),"LOCK_DUPLICATE_HOLD")
    require(set(["pymupdf==2.2","mineru==4.3.0","docling==2.156.0","psutil==7.2.2"])<=set(pins),"LOCK_CORE_HOLD")
    require(not any(p.split("==")[0] in ("torch","torchvision") for p in pins),"CPU_LOCK_HOLD")
    return pins

def extract_archive(source,target):
    # Strictly confined, regular files/directories only, bounded uncompressed size.
    with tarfile.open(source,"r:gz") as tf:
        members=tf.getmembers()
        require(0<len(members)<30000,"ARCHIVE_MEMBER_COUNT_HOLD")
        require(sum(m.size for m in members)<1024**3,"ARCHIVE_SIZE_HOLD")
        seen=set()
        for m in members:
            p=PurePosixPath(m.name)
            require(p.parts and p.parts[0]=="python" and not p.is_absolute()
                    and all(x not in ("",".","..") and ":" not in x and "\\" not in x
                            and not x.endswith((" ",".")) for x in p.parts)
                    and (m.isdir() or m.isfile()),"ARCHIVE_PATH_OR_TYPE_HOLD")
            key=str(p).casefold()
            require(key not in seen,"ARCHIVE_DUPLICATE_HOLD")
            seen.add(key)
        tf.extractall(target,members=members,filter="data")

def download(path):
    with urllib.request.urlopen(ASSET["url"],timeout=60) as response, path.open("xb") as f:
        n=0
        while True:
            chunk=response.read(1024*1024)
            if not chunk: break
            n+=len(chunk)
            require(n<=ASSET["bytes"],"DOWNLOAD_SIZE_HOLD")
            f.write(chunk)
    require(n==ASSET["bytes"] and file_sha(path)==ASSET["sha256"],"PYTHON_RELEASE_HASH_HOLD")

def child_env(root):
    # Do not consume user pip configuration, credentials, or a custom package index.
    e={k:v for k,v in os.environ.items() if not (k.upper().startswith(("PIP_","PYTHON","UV_","HF_","HUGGINGFACE","MODELSCOPE","MINERU","DOCLING","OPENAI","ANTHROPIC","GOOGLE_API","AZURE_OPENAI")) or any(t in k.upper() for t in ("TOKEN","PASSWORD","SECRET","API_KEY")))}
    e.update(PIP_CONFIG_FILE=os.devnull,PIP_DISABLE_PIP_VERSION_CHECK="1",
             PIP_NO_INPUT="1",PYTHONDONTWRITEBYTECODE="1",
             PIP_CACHE_DIR=str(root/"cache"/"pip"),
             TEMP=str(root/"temp"),TMP=str(root/"temp"),TMPDIR=str(root/"temp"),
             MINERU_HOME=str(root/"cache"/"mineru"),
             HF_HOME=str(root/"cache"/"huggingface"),MODELSCOPE_CACHE=str(root/"cache"/"modelscope"),
             XDG_CACHE_HOME=str(root/"cache"),TORCH_HOME=str(root/"cache"/"torch"),
             HF_HUB_DISABLE_TELEMETRY="1",MINERU_TELEMETRY_DISABLED="1",
             CUDA_VISIBLE_DEVICES="",OMP_NUM_THREADS="4",MKL_NUM_THREADS="4")
    return e

def run(argv,root,env,timeout=2400,capture=False):
    # No shell; absolute isolated Python executable. Keep ordinary pip progress visible.
    p=subprocess.run([str(a) for a in argv],cwd=root,env=env,timeout=timeout,
                     check=True,stdout=subprocess.PIPE if capture else None,
                     stderr=None,text=True,encoding="utf-8",errors="replace")
    return p.stdout if capture else None

def record(path,data):
    with path.open("x",encoding="utf-8") as f:
        json.dump(data,f,indent=2,sort_keys=True); f.write("\n")

def provision(hosted=False):
    require(os.name=="nt" and platform.machine().lower() in ("amd64","x86_64"),"WINDOWS_X64_REQUIRED")
    base=BASE
    if hosted:
        require(os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("RUNNER_OS")=="Windows"
                and os.environ.get("RUNNER_TEMP"),"HOSTED_FIXTURE_ONLY_HOLD")
        base=Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
        require(not (base==BASE or BASE in base.parents or base in BASE.parents),"HOSTED_OWNER_SCOPE_HOLD")
    safe_path(base)
    require(base.is_dir(),"BASE_NOT_FOUND")
    require(shutil.disk_usage(base).free>=MIN_FREE,"DISK_HEADROOM_HOLD")
    pins=lock_lines()
    root=base/("PI_DOCUMENT_ENGINE_20261209_"+uuid.uuid4().hex)
    root.mkdir()
    (root/"cache").mkdir()
    (root/"temp").mkdir()
    print("PI_ENGINE_ROOT="+str(root),flush=True)
    env=child_env(root)
    download(root/"python-release.tar.gz")
    extract_archive(root/"python-release.tar.gz",root)
    python=root/"python"/"python.exe"
    require(python.is_file(),"PYTHON_EXECUTABLE_HOLD")
    version=run([python,"-I","-B","-c","import sys;print(sys.version.split()[0])"],root,env,60,True).strip()
    require(version=="3.11.18","PYTHON_VERSION_HOLD")
    run([python,"-I","-B","-m","venv",root/"venv"],root,env,300)
    v=root/"venv"/"Scripts"/"python.exe"
    require(v.is_file(),"VENV_EXECUTABLE_HOLD")
    local_lock=root/"observed-pypi.txt"
    local_lock.write_text("\n".join(pins)+"\n",encoding="ascii")
    pip=[v,"-I","-B","-m","pip","--disable-pip-version-check","--no-input"]
    # Only the source build observed in the qualified run (jieba) is permitted.
    # No package outside the pinned observed list is implicitly installed at runtime.
    run(pip+["install","--index-url","https://pypi.org/simple",
             "--no-deps","--only-binary=:all:","--no-binary=jieba",
             "--report",root/"pypi-install-report.json","-r",local_lock],root,env)
    run(pip+["install","--index-url","https://download.pytorch.org/whl/cpu",
             "--no-deps","--only-binary=:all:","--report",root/"cpu-install-report.json",*CPU],root,env)
    run(pip+["check"],root,env,120)
    probe=r"""
import json,sys,importlib.metadata as md,fitz,psutil,torch,torchvision
from docling.document_converter import DocumentConverter, PdfFormatOption
from docling.datamodel.pipeline_options import PdfPipelineOptions,TableFormerMode
from pathlib import Path
print(json.dumps(dict(python=sys.version.split()[0],pymupdf=md.version('pymupdf'),
mineru=md.version('mineru'),docling=md.version('docling'),psutil=md.version('psutil'),
torch=md.version('torch'),torchvision=md.version('torchvision'),cpu_only=torch.version.cuda is None,
mineru_entrypoint=(Path(sys.executable).parent/'mineru-kit.exe').is_file())))
"""
    # Imports only. No real or private document is submitted to an engine.
    result=run([v,"-I","-B","-c",probe],root,env,300,True)
    metadata=json.loads(result.splitlines()[-1])
    require(metadata["python"]=="3.11.18" and metadata["pymupdf"]=="2.2"
            and metadata["mineru"]=="4.3.0" and metadata["docling"]=="2.156.0"
            and metadata["torch"]=="2.15.0+cpu" and metadata["torchvision"]=="0.29.2+cpu"
            and metadata["cpu_only"] and metadata["mineru_entrypoint"],"ENGINE_IMPORT_OR_PIN_HOLD")
    freeze=run(pip+["freeze","--all"],root,env,120,True)
    (root/"installed-freeze.txt").write_text(freeze,encoding="utf-8")
    receipt={"state":"ISOLATED_ENGINE_IMPORT_PASS_PENDING_MODEL_AND_INFERENCE_ACCEPTANCE",
             "root":str(root),"python":str(v),"python_release_sha256":ASSET["sha256"],
             "observed_version_lock_sha256":file_sha(local_lock),"metadata":metadata,
             "pip_check":"PASS","launcher":"NOT_CHANGED","existing_runtime":"NOT_CHANGED",
             "database_env_archives":"NOT_ACCESSED","model_inference":"NOT_PERFORMED",
             "production_admission":"DENIED","scope":"HOSTED_DISPOSABLE_WINDOWS" if hosted else "OWNER_ISOLATED_CANDIDATE"}
    record(root/"provision-receipt.json",receipt)
    print(json.dumps(receipt,indent=2),flush=True)

def self_test():
    pins=lock_lines()
    with tempfile.TemporaryDirectory() as d:
        p=Path(d); out=p/"out";out.mkdir()
        for name,kind,ok in [("python/test.txt",tarfile.REGTYPE,True),
                             ("python/../../escape.txt",tarfile.REGTYPE,False),
                             ("python/link",tarfile.SYMTYPE,False)]:
            f=p/"test.tar.gz"
            with tarfile.open(f,"w:gz") as tf:
                i=tarfile.TarInfo(name);i.type=kind
                if kind==tarfile.REGTYPE:
                    i.size=1;tf.addfile(i,io.BytesIO(b"x"))
                else:
                    i.linkname="outside";tf.addfile(i)
            try:extract_archive(f,out);actual=True
            except (RuntimeError,tarfile.FilterError):actual=False
            require(actual==ok,"ARCHIVE_FIXTURE_HOLD")
        require((out/"python/test.txt").read_bytes()==b"x" and not (p/"escape.txt").exists(),"ARCHIVE_FIXTURE_CONTENT_HOLD")
        e=child_env(p)
        require(e["PIP_CONFIG_FILE"]==os.devnull and e["CUDA_VISIBLE_DEVICES"]=="","ENV_FIXTURE_HOLD")
        require(all(p in Path(e[name]).parents for name in ("PIP_CACHE_DIR","TEMP","TMP","MINERU_HOME","HF_HOME","TORCH_HOME")),"CACHE_SCOPE_FIXTURE_HOLD")
    print(json.dumps({"state":"PROVISION_GUARD_SELF_TEST_PASS","pypi_pins":len(pins),"cpu_pins":len(CPU),"downloads":False,"owner_mutation":False}))

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    action=parser.add_mutually_exclusive_group(required=True)
    action.add_argument("--self-test",action="store_true")
    action.add_argument("--provision",action="store_true")
    action.add_argument("--hosted-provision",action="store_true")
    a=parser.parse_args()
    if a.self_test:self_test()
    else:provision(hosted=a.hosted_provision)

if __name__=="__main__":
    try:main()
    except Exception as e:
        print(json.dumps({"state":"ENGINE_PROVISION_HOLD","reason":type(e).__name__,"launcher":"NOT_CHANGED"}),flush=True)
        raise
