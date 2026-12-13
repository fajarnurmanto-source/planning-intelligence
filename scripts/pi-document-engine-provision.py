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
        if item.exists() or item.is_symlink():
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

def reusable_release(root):
    """Only reuse a complete archive matching the independently pinned release."""
    archive=root/"python-release.tar.gz"
    safe_path(archive)
    if archive.is_file() and archive.stat().st_size==ASSET["bytes"] and file_sha(archive)==ASSET["sha256"]:
        return archive
    return None

def recovery_source(base,value):
    root=Path(value).absolute()
    safe_path(root)
    root=root.resolve(strict=True)
    require(root.is_dir() and root.parent==base and re.fullmatch(r"PI_DOCUMENT_ENGINE_20261209_[a-f0-9]{32}",root.name),"RECOVERY_ROOT_SCOPE_HOLD")
    for sibling in base.glob("PI_DOCUMENT_ENGINE_20261209_*"):
        if not re.fullmatch(r"PI_DOCUMENT_ENGINE_20261209_[a-f0-9]{32}",sibling.name):continue
        safe_path(sibling)
        receipt=sibling/"provision-receipt.json"
        safe_path(receipt)
        require(not receipt.exists(),"EXISTING_PROVISION_RECEIPT_REUSE_OR_REVIEW_REQUIRED")
    return root,reusable_release(root)

def provision(hosted=False,recover=None):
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
    previous,archive=recovery_source(base.resolve(strict=True),recover) if recover else (None,None)
    root=base/("PI_DOCUMENT_ENGINE_20261209_"+uuid.uuid4().hex)
    root.mkdir()
    (root/"cache").mkdir()
    (root/"temp").mkdir()
    print("PI_ENGINE_ROOT="+str(root),flush=True)
    env=child_env(root)
    asset=root/"python-release.tar.gz"
    print("PI_ENGINE_PHASE=PYTHON_RELEASE",flush=True)
    if archive is not None:
        with archive.open("rb") as source,asset.open("xb") as destination:
            shutil.copyfileobj(source,destination,1024*1024)
        require(asset.stat().st_size==ASSET["bytes"] and file_sha(asset)==ASSET["sha256"],"RECOVERY_RELEASE_HASH_HOLD")
        print("PI_ENGINE_RELEASE=REUSED_EXACT_PIN",flush=True)
    else:
        download(asset)
    print("PI_ENGINE_PHASE=EXTRACT",flush=True)
    extract_archive(asset,root)
    python=root/"python"/"python.exe"
    require(python.is_file(),"PYTHON_EXECUTABLE_HOLD")
    version=run([python,"-I","-B","-c","import sys;print(sys.version.split()[0])"],root,env,60,True).strip()
    require(version=="3.11.18","PYTHON_VERSION_HOLD")
    print("PI_ENGINE_PHASE=VENV",flush=True)
    run([python,"-I","-B","-m","venv",root/"venv"],root,env,300)
    v=root/"venv"/"Scripts"/"python.exe"
    require(v.is_file(),"VENV_EXECUTABLE_HOLD")
    local_lock=root/"observed-pypi.txt"
    local_lock.write_text("\n".join(pins)+"\n",encoding="ascii")
    pip=[v,"-I","-B","-m","pip","--disable-pip-version-check","--no-input"]
    # Only the source build observed in the qualified run (jieba) is permitted.
    # No package outside the pinned observed list is implicitly installed at runtime.
    print("PI_ENGINE_PHASE=PYPI_PINNED_INSTALL",flush=True)
    run(pip+["install","--index-url","https://pypi.org/simple",
             "--no-deps","--only-binary=:all:","--no-binary=jieba",
             "--report",root/"pypi-install-report.json","-r",local_lock],root,env)
    print("PI_ENGINE_PHASE=CPU_PINNED_INSTALL",flush=True)
    run(pip+["install","--index-url","https://download.pytorch.org/whl/cpu",
             "--no-deps","--only-binary=:all:","--report",root/"cpu-install-report.json",*CPU],root,env)
    print("PI_ENGINE_PHASE=DEPENDENCY_AND_IMPORT_CHECK",flush=True)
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
    receipt["python_sha256"]=file_sha(v)
    if previous is not None:
        receipt["recovery"]={"preserved_incomplete_root":str(previous),"release_reused":archive is not None,"old_files_mutated":False}
    record(root/"provision-receipt.json",receipt)
    print(json.dumps(receipt,indent=2),flush=True)

# Public, hash-pinned model warmup using the existing PI adapter.
PUBLIC_SAMPLES = (
    ("native", "https://lingkunganhidup.jogjakota.go.id/resources/download/narasi-renstra-kuning-354.pdf",
     "836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD",101,"mineru"),
    ("scan", "https://e-gov.gunungkidulkab.go.id/uploads/2026/137_kecamatan%20rongkop/69cb7e50bc0d7Laporan_Kinerja.pdf",
     "3EE20D0F794E0D6FB496580C0CB33EEE57BBE7868555C2684B1963BF083566A3",63,"docling"),
)

def qualify(value):
    require(os.name=="nt","WINDOWS_REQUIRED")
    root=Path(value).absolute()
    safe_path(root)
    root=root.resolve(strict=True)
    base=BASE.resolve()
    if os.environ.get("GITHUB_ACTIONS")=="true":
        require(os.environ.get("RUNNER_OS")=="Windows" and os.environ.get("RUNNER_TEMP"),"HOSTED_FIXTURE_ONLY_HOLD")
        base=Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    require(root.parent==base and re.fullmatch(r"PI_DOCUMENT_ENGINE_20261209_[a-f0-9]{32}",root.name),"ENGINE_ROOT_SCOPE_HOLD")
    v=root/"venv"/"Scripts"/"python.exe"
    receipt_path=root/"provision-receipt.json"
    for part in (v,receipt_path,root/"cache",root/"temp"):
        safe_path(part)
    receipt=json.loads(receipt_path.read_text(encoding="utf8"))
    require(receipt["state"]=="ISOLATED_ENGINE_IMPORT_PASS_PENDING_MODEL_AND_INFERENCE_ACCEPTANCE"
            and Path(receipt["root"])==root and Path(receipt["python"])==v
            and receipt["pip_check"]=="PASS" and receipt["python_release_sha256"]==ASSET["sha256"]
            and receipt.get("python_sha256")==file_sha(v),"ENGINE_PROVISION_RECEIPT_HOLD")
    prior=root/"model-qualification-receipt.json"
    require(not prior.exists(),"QUALIFICATION_ALREADY_RECORDED")
    evidence=root/("public-qualification-"+uuid.uuid4().hex)
    evidence.mkdir()
    env=child_env(root)
    env.update(MINERU_MODEL_SMALL_BACKEND="onnx",MINERU_MODEL_VLM_ENGINE="llama-cpp")
    cli=v.parent/"mineru-kit.exe"
    require(cli.is_file(),"MINERU_ENTRYPOINT_HOLD")
    run([cli,"models","download","--tier","standard","--small-backend","onnx","--vlm-engine","llama-cpp","--source","huggingface"],root,env,1800)
    env["MINERU_MODEL_SOURCE"]="local"
    run([cli,"models","verify","--tier","standard","--small-backend","onnx","--vlm-engine","llama-cpp"],root,env,180)
    adapter=Path(__file__).resolve().parent.parent/"laravel"/"scripts"/"pi-unified-pdf.py"
    require(adapter.is_file(),"EXISTING_ADAPTER_MISSING")
    results=[]
    for case,url,pin,page,engine in PUBLIC_SAMPLES:
        pdf=evidence/(case+".pdf")
        with urllib.request.urlopen(url,timeout=120) as r,pdf.open("xb") as f:
            total=0
            while True:
                b=r.read(1024*1024)
                if not b:break
                total+=len(b)
                require(total<=64*1024**2,"PUBLIC_PDF_SIZE_HOLD")
                f.write(b)
        require(file_sha(pdf).upper()==pin,"PUBLIC_PDF_HASH_HOLD")
        out=evidence/(case+".json")
        run([v,"-I","-B",adapter,pdf,out,"--pages",page],root,env,900)
        def inspect(result):
            data=json.loads(result.read_text(encoding="utf8"))
            require(data["schema"]=="PI_UNIFIED_PDF_V1" and data["source_sha256"]==pin
                    and data["selected_pages"]==[page] and len(data["pages"])==1
                    and data["pages"][0]["page"]==page and data["pages"][0]["engine"]==engine
                    and bool(data["pages"][0]["blocks"]),"PUBLIC_INFERENCE_HOLD")
            return data
        data=inspect(out)
        if engine=="docling":
            offline=dict(env,HF_HUB_OFFLINE="1",TRANSFORMERS_OFFLINE="1")
            replay=evidence/(case+"-offline.json")
            run([v,"-I","-B",adapter,pdf,replay,"--pages",page],root,offline,900)
            inspect(replay)
        results.append({"case":case,"source_sha256":pin,"page":page,"engine":engine,"blocks":len(data["pages"][0]["blocks"]),"output_sha256":file_sha(out)})
    record(prior,{"state":"LOCAL_PUBLIC_MODEL_QUALIFICATION_PASS","root":str(root),"python":str(v),
             "python_sha256":file_sha(v),"provision_receipt_sha256":file_sha(receipt_path),
             "adapter_sha256":file_sha(adapter),"results":results,
             "mineru_model_source":"local","small_backend":"onnx","vlm_engine":"llama-cpp",
             "docling_hf_offline_replay":"PASS","network_isolation":"MODEL_OFFLINE_SETTINGS_NOT_FIREWALL",
             "launcher":"NOT_CHANGED","existing_runtime":"NOT_CHANGED","production_admission":"DENIED"})
    print(prior.read_text(encoding="utf8"),flush=True)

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
        base=p/"recovery";base.mkdir()
        old=base/("PI_DOCUMENT_ENGINE_20261209_"+"a"*32);old.mkdir()
        preserved=old/"python-release.tar.gz";preserved.write_bytes(b"incomplete")
        require(recovery_source(base.resolve(),old)==(old.resolve(),None),"RECOVERY_PARTIAL_FIXTURE_HOLD")
        require(preserved.read_bytes()==b"incomplete","RECOVERY_MUTATION_FIXTURE_HOLD")
        # A completed sibling must prevent creation of another candidate.
        sibling=base/("PI_DOCUMENT_ENGINE_20261209_"+"b"*32);sibling.mkdir()
        (sibling/"provision-receipt.json").write_text("{}",encoding="utf8")
        try:recovery_source(base.resolve(),old)
        except RuntimeError as e:require(str(e)=="EXISTING_PROVISION_RECEIPT_REUSE_OR_REVIEW_REQUIRED","RECOVERY_GUARD_FIXTURE_HOLD")
        else:raise RuntimeError("RECOVERY_COMPLETED_SIBLING_NOT_REJECTED")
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
    action.add_argument("--qualify",metavar="ENGINE_ROOT")
    action.add_argument("--recover",metavar="INCOMPLETE_ENGINE_ROOT")
    a=parser.parse_args()
    if a.self_test:self_test()
    elif a.qualify:qualify(a.qualify)
    else:provision(hosted=a.hosted_provision,recover=a.recover)

if __name__=="__main__":
    try:main()
    except Exception as e:
        print(json.dumps({"state":"ENGINE_PROVISION_HOLD","reason":type(e).__name__,"launcher":"NOT_CHANGED"}),flush=True)
        raise
