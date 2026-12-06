"""Hosted Windows only: qualify maintained Poppler against the existing
independent real reference using exact source/model/wheel pins.
Solver-selected native closure is verified against channel metadata before
offline installation. No owner deployment, no security certification.
"""
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parent.parent
E = ROOT / "qualification/core-completion-20261205"
POPPLER = "poppler-26.12.0-hc5a853f_0.conda"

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

def qualify(work, out, receipt):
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
    solved = json.loads(run(args+["--dry-run", "--json"], 300, env))
    save(out/"solve.json", solved)
    packages = solved.get("actions", {}).get("FETCH", [])
    linked = solved.get("actions", {}).get("LINK", [])
    require(solved.get("success") is True and 0 < len(packages) <= 150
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

def main():
    require(os.environ.get("GITHUB_ACTIONS")=="true" and os.name=="nt"
            and sys.version_info[:2]==(3,14) and os.environ.get("RUNNER_TEMP"),"PI_HOSTED_ONLY")
    out=Path(os.environ["RUNNER_TEMP"])/"pi-maintained-renderer-receipt"
    out.mkdir()
    receipt={"schema":"PI_MAINTAINED_WINDOWS_RENDERER_QA_V1","source_head":os.environ.get("GITHUB_SHA"),
             "state":"HOLD","target":POPPLER,"known_advisory_version_ranges":"OUTSIDE_TWO_RECORDED_AFFECTED_RANGES",
             "security_approval":"NOT_ASSESSED","owner_runtime":"NOT_RUN",
             "numeric_admission":0,"production_admission":"DENIED"}
    try:
        with tempfile.TemporaryDirectory(prefix="pi-maintained-",dir=os.environ["RUNNER_TEMP"]) as d:
            qualify(Path(d),out,receipt)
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
