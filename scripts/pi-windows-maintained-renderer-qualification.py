"""Hosted Windows only: qualify maintained Poppler against the existing
independent real reference using exact source/model/wheel pins.
Solver-selected native closure is verified against channel metadata before
offline installation. No owner deployment, no security certification.
"""
import argparse
import hashlib
import gzip
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parent.parent
E = ROOT / "qualification/core-completion-20261205"
POPPLER = "poppler-26.12.0-hc5a853f_0.conda"
QUALIFIED_HEAD = "32c6655258f02cdb07980f84b23f331680c9431d"
QUALIFIED_ZIP_SHA = "df4028a45f988cad3b7c349839817c73aedec653e428f34497956415ef7c2ddb"
QUALIFIED_FILES = {
    "installed-native-inventory.json": "50050e4961ffb6d155251b5c3cc8581100dba21b614b791ac3d3a476ad06673e",
    "native-manifest.json": "a81b21115b80df7ef14239d85c582fce49b7b862bbfacb69053665f5a3907137",
    "native-win64-explicit.lock": "33af4cb078f605f9def095e4fbdf8359674f924a237ed3f03081f15e651400fe",
    "p83.json": "7483fcd7c47139fe59f36fcabde1076205ad3fa29384918125f5e5af03ddf004",
    "receipt.json": "dae0c078ef4576e49cd065f1fa7c3b378f57d360be49ed4716ccd45926a5e6d2",
    "solve.json": "6c018888110738f16293bfde27e2cdfb4a4f36b662960208fe740bf4595c7851",
}

def qualified_reference(path):
    require(path.is_file() and not path.is_symlink() and path.stat().st_size==102575
            and sha(path)==QUALIFIED_ZIP_SHA,"PI_QUALIFIED_ARTIFACT_PIN_HOLD")
    with zipfile.ZipFile(path) as z:
        require(sorted(z.namelist())==sorted(QUALIFIED_FILES)
                and sum(i.file_size for i in z.infolist())<=1024*1024,
                "PI_QUALIFIED_ARTIFACT_SCOPE_HOLD")
        data={n:z.read(n) for n in QUALIFIED_FILES}
    require(all(hashlib.sha256(v).hexdigest()==QUALIFIED_FILES[n] for n,v in data.items()),
            "PI_QUALIFIED_ARTIFACT_FILE_HOLD")
    r=json.loads(data["receipt.json"])
    require(r["source_head"]==QUALIFIED_HEAD and r["state"]=="PASS_MAINTAINED_WINDOWS_SELECTED_OCR"
            and r["native_package_count"]==54 and r["installed_native_count"]==327 and r["exact"]==6,
            "PI_QUALIFIED_RECEIPT_HOLD")
    return data

def require(ok, reason):
    if not ok:
        raise RuntimeError(reason)

def sha(p):
    with p.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()

def read(p):
    return json.loads(p.read_text(encoding="utf-8-sig"))

def save(p, v):
    p.write_text(json.dumps(v, indent=2, ensure_ascii=False), encoding="utf-8")

def run(args, timeout=120, env=None):
    r = subprocess.run([str(x) for x in args], capture_output=True, timeout=timeout,
                       env=env, check=False)
    require(len(r.stdout)+len(r.stderr) <= 32*1024*1024, "PI_CHILD_OUTPUT_LIMIT_HOLD")
    if r.returncode:
        print(r.stderr.decode("utf-8", "replace")[-4000:], flush=True)
        print(r.stdout.decode("utf-8", "replace")[-4000:], flush=True)
        raise RuntimeError("PI_CHILD_EXIT_HOLD:"+str(r.returncode))
    return r.stdout.decode("utf-8", "strict")

def fetch(url, dest, pin, limit):
    require(re.fullmatch(r"[a-fA-F0-9]{64}", pin), "PI_EXPECTED_SHA_HOLD")
    run(["curl.exe", "--fail", "--silent", "--show-error", "--location",
         "--proto", "=https", "--proto-redir", "=https", "--connect-timeout", "15",
         "--max-time", "120", "--max-filesize", str(limit), "-o", dest, url], 140)
    require(0 < dest.stat().st_size <= limit and sha(dest) == pin.lower(), "PI_DOWNLOAD_PIN_HOLD")

def committed_reference():
    path=E/"visual-secure-package/maintained-win64-closure.json.gz"
    require(path.is_file() and not path.is_symlink() and path.stat().st_size==5385
            and sha(path)=="b34186b62be57fbbbb90b74c5a3cd5e95fc48f39c55e2069d75b1a04b557ecb5",
            "PI_COMMITTED_CLOSURE_PIN_HOLD")
    raw=gzip.decompress(path.read_bytes())
    require(len(raw)==10762 and hashlib.sha256(raw).hexdigest()=="a1dd5101926c34955cf89976681a3700e7628a3b4d19897a29a91eb6fc2d226a",
            "PI_COMMITTED_CLOSURE_CONTENT_HOLD")
    v=json.loads(raw)
    require(v["schema"]=="PI_QUALIFIED_NATIVE_CLOSURE_LOCK_V1"
            and v["source_head"]==QUALIFIED_HEAD and v["artifact_id"]==15980990358
            and v["artifact_sha256"]==QUALIFIED_ZIP_SHA and len(v["packages"])==54
            and v["native_inventory_count"]==327
            and v["native_lock_sha256"]==QUALIFIED_FILES["native-win64-explicit.lock"],
            "PI_COMMITTED_CLOSURE_SCOPE_HOLD")
    packages=[dict(zip(v["package_fields"],row,strict=True)) for row in v["packages"]]
    for p in packages:
        p["url"]="https://conda.anaconda.org/conda-forge/"+p["subdir"]+"/"+p["fn"]
    exact_lock=("@EXPLICIT\r\n"+"\r\n".join(p["url"]+"#"+p["md5"] for p in packages)+"\r\n").encode("ascii")
    require(hashlib.sha256(exact_lock).hexdigest()==v["native_lock_sha256"],"PI_COMMITTED_LOCK_RECONSTRUCTION_HOLD")
    return {"packages":packages,"lock":exact_lock,"native_inventory_sha256":v["native_inventory_sha256"]}

def qualify(work, out, receipt, reference=None, committed=None):
    provenance = read(E/"visual-secure-package/micromamba-provenance.json")
    solver = work/"micromamba.exe"
    fetch(provenance["url"], solver, provenance["sha256"], 64*1024*1024)
    cache = work/"solver-root"
    prefix = work/"native"
    env = os.environ.copy()
    env["MAMBA_ROOT_PREFIX"] = str(cache)
    args = [solver, "create", "--no-rc", "-y", "-r", cache, "-p", prefix,
            "--override-channels", "-c", "https://conda.anaconda.org/conda-forge",
            "--strict-channel-priority", "poppler=26.12.0=hc5a853f_0", "tesseract=5.5.5"]
    if committed:
        packages=committed["packages"];linked=packages
        save(out/"committed-lock-metadata.json",{"origin":"EXACT_PRIOR_QUALIFIED_ARCHIVE_PROJECTION_NOT_NEW_SOLVE","packages":packages})
        solved_ok=True
    else:
        solved=json.loads(reference["solve.json"]) if reference else json.loads(run(args+["--dry-run","--json"],300,env))
        save(out/"solve.json",solved)
        packages=solved.get("actions",{}).get("FETCH",[])
        linked=solved.get("actions",{}).get("LINK",[])
        solved_ok=solved.get("success") is True
    require(solved_ok and 0 < len(packages) <= 150
            and {x["name"] for x in linked} == {x["name"] for x in packages}
            and len({x["name"] for x in packages}) == len(packages),
            "PI_SOLVER_CLOSURE_HOLD")
    require(any(x["name"]=="poppler" and x["fn"]==POPPLER for x in packages)
            and any(x["name"]=="tesseract" and x["version"]=="5.5.5" for x in packages),
            "PI_SELECTED_VERSION_HOLD")
    total=0
    for p in packages:
        require(p["subdir"] in ("win-64","noarch")
                and re.fullmatch(r"[A-Za-z0-9_.+-]+\.(conda|tar\.bz2)",p["fn"])
                and p["url"]=="https://conda.anaconda.org/conda-forge/"+p["subdir"]+"/"+p["fn"]
                and re.fullmatch(r"[a-f0-9]{64}",p["sha256"])
                and re.fullmatch(r"[a-f0-9]{32}",p["md5"])
                and isinstance(p["size"],int) and 0<p["size"]<=256*1024*1024,
                "PI_SOLVER_METADATA_HOLD")
        total+=p["size"]
    require(total<=768*1024*1024,"PI_SOLVER_SIZE_HOLD")
    save(out/"native-manifest.json",packages)
    lock=out/"native-win64-explicit.lock"
    if committed:
        lock.write_bytes(committed["lock"])
        receipt["exact_lock_restore"]="NO_NEW_SOLVE"
        receipt["qualified_artifact_sha256"]=QUALIFIED_ZIP_SHA
        receipt["lock_origin"]="REPOSITORY_DURABLE_QUALIFIED_PROJECTION"
    elif reference:
        require(packages==json.loads(reference["native-manifest.json"]),"PI_QUALIFIED_MANIFEST_DRIFT_HOLD")
        lock.write_bytes(reference["native-win64-explicit.lock"])
        require(lock.read_text(encoding="ascii")=="@EXPLICIT\n"+"\n".join(p["url"]+"#"+p["md5"] for p in packages)+"\n",
                "PI_QUALIFIED_LOCK_DRIFT_HOLD")
        receipt["exact_lock_restore"]="NO_NEW_SOLVE"
        receipt["qualified_artifact_sha256"]=QUALIFIED_ZIP_SHA
    else:
        lock.write_text("@EXPLICIT\n"+"\n".join(p["url"]+"#"+p["md5"] for p in packages)+"\n",encoding="ascii")
    base=[solver,"create","--no-rc","-y","-r",cache,"-p",prefix,"--file",lock]
    run(base+["--download-only"],420,env)
    for p in packages:
        candidates=list((cache/"pkgs").rglob(p["fn"]))
        require(len(candidates)==1 and candidates[0].is_file()
                and candidates[0].stat().st_size==p["size"] and sha(candidates[0])==p["sha256"],
                "PI_NATIVE_ARCHIVE_SHA256_HOLD:"+p["name"])
    run(base+["--offline"],240,env)
    installed=[read(p) for p in (prefix/"conda-meta").glob("*.json")]
    require({(p["name"],p["version"],p["build"]) for p in installed}
            =={(p["name"],p["version"],p["build"]) for p in packages},"PI_INSTALLED_CLOSURE_HOLD")
    bin=prefix/"Library/bin"
    tools={n:bin/(n+".exe") for n in ("pdftoppm","pdfinfo","pdftotext","pdfimages","tesseract")}
    require(all(p.is_file() for p in tools.values()),"PI_NATIVE_EXECUTABLE_HOLD")
    env["PATH"]=str(bin)+os.pathsep+str(prefix)+os.pathsep+env["PATH"]
    # Poppler utilities report their versions on stderr.
    versions={}
    for n,p in tools.items():
        r=subprocess.run([str(p),"--version" if n=="tesseract" else "-v"],env=env,capture_output=True,timeout=20)
        v=(r.stdout+r.stderr).decode("utf-8","replace")
        require(r.returncode==0 and ("5.5.5" if n=="tesseract" else "26.12.0") in v,"PI_NATIVE_VERSION_HOLD:"+n)
        versions[n]={"version_output":v[:4096],"sha256":sha(p)}
    receipt["native_versions"]=versions
    native=[{"path":str(p.relative_to(prefix)).replace("\\","/"),"sha256":sha(p),"bytes":p.stat().st_size}
            for p in sorted(prefix.rglob("*")) if p.is_file() and p.suffix.lower() in (".exe",".dll",".pyd")]
    require(0<len(native)<=3000,"PI_NATIVE_INVENTORY_HOLD")
    save(out/"installed-native-inventory.json",native)
    if committed:
        fingerprint=hashlib.sha256(json.dumps(sorted((x["path"],x["sha256"],x["bytes"]) for x in native),
                                                  separators=(",",":"),ensure_ascii=False).encode("utf-8")).hexdigest()
        require(len(native)==327 and fingerprint==committed["native_inventory_sha256"],"PI_QUALIFIED_NATIVE_INVENTORY_DRIFT_HOLD")
        receipt["native_inventory_replay"]="327_OF_327_EXACT"
        receipt["native_inventory_sha256"]=fingerprint
    elif reference:
        original=json.loads(reference["installed-native-inventory.json"])
        require(len(native)==327 and len(original)==327
                and {v["path"]: (v["sha256"],v["bytes"]) for v in native}
                    =={v["path"]: (v["sha256"],v["bytes"]) for v in original},
                "PI_QUALIFIED_NATIVE_INVENTORY_DRIFT_HOLD")
        receipt["native_inventory_replay"]="327_OF_327_EXACT"
    receipt["native_package_count"]=len(packages)
    receipt["installed_native_count"]=len(native)
    receipt["state"]="NATIVE_CLOSURE_VERIFIED_OCR_PENDING"
    save(out/"receipt.json",receipt)
    models=read(E/"windows/qualification.json")
    tessdata=work/"tessdata";(tessdata/"configs").mkdir(parents=True)
    for model in models["models"]:
        fetch(model["source_url"],tessdata/model["name"],model["sha256"],32*1024*1024)
    config=prefix/"Library/share/tessdata/configs/tsv"
    if not config.is_file():
        candidates=list(prefix.rglob("tsv"))
        require(len(candidates)==1,"PI_TSV_CONFIG_LOCATION_HOLD")
        config=candidates[0]
    require(sha(config)=="59d079bb75d8b3d7c839a3564580cb559e362c93a9d70f234e421c0c3e767e04",
            "PI_TSV_CONFIG_PIN_HOLD")
    (tessdata/"configs/tsv").write_bytes(config.read_bytes())
    run([sys.executable,"-I","-B","-m","venv",work/"venv"],120)
    python=work/"venv/Scripts/python.exe"
    pip=[python,"-I","-B","-m","pip","--isolated","--disable-pip-version-check"]
    run(pip+["install","--index-url","https://pypi.org/simple","--only-binary=:all:",
             "--require-hashes","--no-deps","-r",E/"windows/requirements-win-amd64-py314-candidate.lock"],240)
    run(pip+["check"],60)
    env.update({"PI_VISUAL_PYTHON":str(python),"PI_VISUAL_TESSERACT":str(tools["tesseract"]),
                "PI_VISUAL_PDFTOPPM":str(tools["pdftoppm"]),"PI_VISUAL_PDFIMAGES":str(tools["pdfimages"]),
                "TESSDATA_PREFIX":str(tessdata)})
    ref=read(ROOT/"docs/acceptance/pi-gunungkidul-scanned-table-visual-reference-v1.json")
    pdf=work/"official.pdf"
    fetch(ref["source_url"],pdf,ref["source_sha256"],83886080)
    info=run([tools["pdfinfo"],pdf],30,env)
    require(re.search(r"^Pages:\s+148\s*$",info,re.M),"PI_REAL_PAGE_COUNT_HOLD")
    r=json.loads(run(["php",ROOT/"scripts/pi-raster-table.php",pdf,ref["source_sha256"],83,148,"--cell-view"],180,env))
    save(out/"p83.json",r)
    sample=next(x for x in ref["samples"] if x["physical_page"]==83)
    expected=[(x["unit"].casefold(),x["raw"]) for x in sample["selected_target_rows"]]
    pairs=r.get("target_pairs",{}).get("pairs",[])
    actual=[((x.get("unit_raw") or "").casefold(),x.get("raw") or "") for x in pairs]
    receipt.update({"expected":len(expected),"actual":len(actual),
                    "exact":sum(a==b for a,b in zip(actual,expected)),
                    "physical_page":83,"source_sha256":ref["source_sha256"],
                    "word_count":r.get("word_count"),"mapped_words":r.get("mapped_words"),
                    "held_words":r.get("held_words")})
    require(r.get("state")=="POSITION_CANDIDATE" and actual==expected
            and all(x["state"]=="TARGET_POSITION_CANDIDATE" for x in pairs)
            and r["mapped_words"]+r["held_words"]==r["word_count"]
            and sha(pdf)==ref["source_sha256"].lower()
            and r["numeric_admission"]==0 and r["production_admission"]=="DENIED",
            "PI_REAL_SELECTED_OCR_HOLD")
    receipt["state"]="PASS_MAINTAINED_WINDOWS_SELECTED_OCR"
    if reference or committed: receipt["exact_restore_state"]="PASS_EXACT_NATIVE_CLOSURE_AND_SELECTED_OCR"

def main():
    ap=argparse.ArgumentParser(description="Isolated Windows QA only, no owner runtime mutation")
    mode=ap.add_mutually_exclusive_group()
    mode.add_argument("--restore-receipt",type=Path)
    mode.add_argument("--restore-committed-lock",action="store_true")
    mode.add_argument("--verify-committed-lock",action="store_true")
    ap.add_argument("--destination",type=Path,help="Explicit new isolated QA directory, never an existing runtime")
    args=ap.parse_args()
    if args.verify_committed_lock:
        v=committed_reference()
        print(json.dumps({"state":"COMMITTED_EXACT_LOCK_MATCH","packages":len(v["packages"]),
                          "lock_sha256":hashlib.sha256(v["lock"]).hexdigest(),
                          "native_inventory_sha256":v["native_inventory_sha256"],"production_admission":"DENIED"}))
        return
    hosted=os.environ.get("GITHUB_ACTIONS")=="true" and bool(os.environ.get("RUNNER_TEMP"))
    require(os.name=="nt" and sys.version_info[:3]==(3,14,7),"PI_WINDOWS_PYTHON_PIN_HOLD")
    require(hosted or ((args.restore_receipt or args.restore_committed_lock) and args.destination),"PI_EXPLICIT_ISOLATED_RESTORE_REQUIRED")
    reference=qualified_reference(args.restore_receipt) if args.restore_receipt else None
    committed=committed_reference() if args.restore_committed_lock else None
    if args.destination:
        dest=args.destination
        require((reference is not None or committed is not None) and dest.is_absolute() and not dest.exists()
                and dest.parent.is_dir() and not dest.parent.is_symlink()
                and dest.parent.resolve()==dest.parent
                and not dest.is_relative_to(ROOT) and not ROOT.is_relative_to(dest),
                "PI_ISOLATED_DESTINATION_HOLD")
        dest.mkdir()
        out=dest/"receipt";out.mkdir()
        work=dest/"package";work.mkdir()
    else:
        out=Path(os.environ["RUNNER_TEMP"])/"pi-maintained-renderer-receipt";out.mkdir()
        work=None
    receipt={"schema":"PI_MAINTAINED_WINDOWS_RENDERER_QA_V1","source_head":os.environ.get("GITHUB_SHA"),
             "state":"HOLD","target":POPPLER,"known_advisory_version_ranges":"OUTSIDE_TWO_RECORDED_AFFECTED_RANGES",
             "security_approval":"NOT_ASSESSED","owner_runtime":"NOT_RUN",
             "numeric_admission":0,"production_admission":"DENIED"}
    try:
        if work is not None:
            qualify(work,out,receipt,reference,committed)
        else:
            with tempfile.TemporaryDirectory(prefix="pi-maintained-",dir=os.environ["RUNNER_TEMP"]) as d:
                qualify(Path(d),out,receipt,reference,committed)
    except Exception as e:
        receipt["last_stage"]=receipt["state"]
        receipt["state"]="HOLD"
        receipt["reason"]=str(e)[:500]
        raise
    finally:
        save(out/"receipt.json",receipt)
        print("PI_MAINTAINED_RENDERER="+json.dumps(receipt),flush=True)

if __name__=="__main__":
    main()
