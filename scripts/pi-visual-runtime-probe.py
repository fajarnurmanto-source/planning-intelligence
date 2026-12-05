"""Read-only engine receipt. No OCR, installation, network, environment or app writes.
Run with the same Python and PATH as the intended extraction worker. Explicit
engine options audit a proposed binding only; they do not reconfigure that worker.
Observed hashes identify bytes, never approve them or establish security/accuracy.
"""
import argparse
import hashlib
import importlib.metadata
import json
from pathlib import Path
import platform
import re
import shutil
import subprocess
import sys


def pin(path):
    p = Path(path)
    if not p.is_file() or p.is_symlink():
        return {"state": "FILE_UNAVAILABLE_HOLD"}
    try:
        with p.open("rb") as stream:
            digest = hashlib.file_digest(stream, "sha256").hexdigest().upper()
        return {"state": "OBSERVED_ONLY", "path": str(p.resolve()), "sha256": digest}
    except OSError:
        return {"state": "FILE_UNREADABLE_HOLD"}


def run(argv):
    # No shell; engines are local operator-selected executables. Bound time and
    # retained diagnostic output; do not expose unrelated environment variables.
    try:
        r = subprocess.run(argv, capture_output=True, timeout=10, check=False)
        if len(r.stdout) + len(r.stderr) > 65536:
            return {"state": "OUTPUT_LIMIT_HOLD"}
        return {"state": "PASS" if r.returncode == 0 else "EXECUTION_HOLD",
                "output": (r.stdout + r.stderr).decode("utf-8", errors="replace")}
    except (OSError, subprocess.TimeoutExpired):
        return {"state": "EXECUTION_HOLD"}


def engine(name, explicit, version_flag):
    path = explicit or shutil.which(name)
    if path is None:
        return {"state": "PATH_UNAVAILABLE_HOLD", "binding": "WORKER_PATH"}
    result = pin(path)
    result["binding"] = "EXPLICIT_AUDIT_ONLY" if explicit else "WORKER_PATH"
    if result["state"] != "OBSERVED_ONLY":
        return result
    check = run([path, version_flag])
    result["state"] = "AVAILABLE_UNQUALIFIED" if check["state"] == "PASS" else check["state"]
    result["version"] = check.get("output", "").strip().splitlines()[:1]
    return result


def module(name, distribution):
    # Import in a disposable child: a missing DLL must be detected as well as a
    # missing package. -B prevents bytecode writes to installed package folders.
    script = ("import importlib,json; m=importlib.import_module(" + repr(name) +
              "); print(json.dumps({'version':m.__version__,'path':m.__file__}))")
    check = run([sys.executable, "-B", "-c", script])
    result = {"state": "IMPORT_UNAVAILABLE_HOLD"}
    if check["state"] == "PASS":
        try:
            result = json.loads(check["output"])
            result["state"] = "IMPORTED_UNQUALIFIED"
            result["module_file"] = pin(result.pop("path"))
        except (ValueError, KeyError, TypeError):
            result = {"state": "IMPORT_OUTPUT_HOLD"}
    try:
        result["distribution_version"] = importlib.metadata.version(distribution)
    except importlib.metadata.PackageNotFoundError:
        try:
            result["distribution_version"] = importlib.metadata.version("opencv-python-headless") if name == "cv2" else None
        except importlib.metadata.PackageNotFoundError:
            result["distribution_version"] = None
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("tesseract", "pdftoppm", "pdfimages"):
        parser.add_argument("--" + name)
    args = parser.parse_args()
    engines = {n: engine(n, getattr(args, n), "--version" if n == "tesseract" else "-v")
               for n in ("tesseract", "pdftoppm", "pdfimages")}
    tess = engines["tesseract"]
    models = {}
    tsv_config = {"state": "FILE_UNAVAILABLE_HOLD"}
    if tess["state"] == "AVAILABLE_UNQUALIFIED":
        check = run([tess["path"], "--list-langs"])
        text = check.get("output", "")
        match = re.search(r'List of available languages in "([^"\r\n]+)"', text)
        languages = text.strip().splitlines()[1:]
        tess["languages"] = languages if check["state"] == "PASS" else []
        tess["language_listing_state"] = check["state"]
        if match:
            tsv_config = pin(Path(match[1]) / "configs" / "tsv")
            for lang in ("ind", "eng", "osd"):
                models[lang] = pin(Path(match[1]) / (lang + ".traineddata"))
    packages = {n: module(n, d) for n, d in
                (("cv2", "opencv-python"), ("numpy", "numpy"), ("PIL", "Pillow"))}
    root = Path(__file__).resolve().parent
    adapters = {n: pin(root / n) for n in ("pi-raster-grid.py", "pi-raster-cell-ocr.py")}
    holds = [n + ":" + x["state"] for n, x in engines.items() if x["state"] != "AVAILABLE_UNQUALIFIED"]
    holds += [n + ":" + x["state"] for n, x in packages.items() if n != "PIL" and x["state"] != "IMPORTED_UNQUALIFIED"]
    holds += ["model:" + n for n in ("ind", "eng", "osd") if models.get(n, {}).get("state") != "OBSERVED_ONLY"]
    if tsv_config["state"] != "OBSERVED_ONLY":
        holds.append("tesseract:TSV_CONFIG_UNAVAILABLE_HOLD")
    holds += ["adapter:" + n for n, x in adapters.items() if x["state"] != "OBSERVED_ONLY"]
    print(json.dumps({"schema": "PI_VISUAL_RUNTIME_PROBE_V1", "platform": platform.platform(),
        "python": {"version": platform.python_version(), "executable": pin(sys.executable)},
        "engines": engines, "models": models, "tsv_config": tsv_config,
        "adapter_python_selected_on_path": shutil.which("python3") or shutil.which("python"), "packages": packages, "adapters": adapters,
        "state": "DEPENDENCY_HOLD" if holds else "AVAILABLE_UNQUALIFIED", "holds": holds,
        "model_pin_acceptance": "NOT_VERIFIED", "package_security": "NOT_ASSESSED",
        "scope": "INVOKING_PROCESS_ONLY; NOT_PROTECTED_WORKER_OR_OCR_QUALIFICATION",
        "numeric_admission": 0, "production_admission": "DENIED"}, indent=2))


if __name__ == "__main__":
    main()
