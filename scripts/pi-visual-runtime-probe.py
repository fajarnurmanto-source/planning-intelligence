"""Read-only engine receipt. No OCR, installation, network, environment or app writes.
Run with the same Python and PATH as the intended extraction worker. Explicit
engine options audit a proposed binding only; they do not reconfigure that worker.
Observed hashes identify bytes, never approve them or establish security/accuracy.
"""
import argparse
import hashlib
import importlib.metadata
import json
import os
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


def executable_pin(path):
    """Record the selected alias and its resolved executable bytes."""
    if not path:
        return {"state": "PATH_UNAVAILABLE_HOLD"}
    try:
        selected = Path(path).absolute()
        result = pin(selected.resolve(strict=True))
        result["selected_path"] = str(selected)
        return result
    except (OSError, RuntimeError, ValueError):
        return {"state": "FILE_UNAVAILABLE_HOLD"}


def same_executable(a, b):
    return (a.get("state") == b.get("state") == "OBSERVED_ONLY"
            and os.path.normcase(a.get("path", "")) == os.path.normcase(b.get("path", ""))
            and a.get("sha256") == b.get("sha256"))


def php_bindings(php, autoload, python_executable, engines):
    """Compare the actual Symfony resolver used by VisualDocumentEvidence.
    No application bootstrap, DB, environment dump or execution of PDFs.
    Native Poppler fallback through installed paths/WSL remains unqualified.
    """
    if not php or not autoload:
        return {"state": "PHP_BINDING_NOT_OBSERVED", "holds": ["php:REQUIRED_CONTEXT_MISSING"]}
    php_pin = executable_pin(php)
    loader = pin(autoload)
    if php_pin["state"] != "OBSERVED_ONLY" or loader["state"] != "OBSERVED_ONLY":
        return {"state": "PHP_BINDING_HOLD", "holds": ["php:PIN_HOLD"]}
    code = r'''
require $argv[1];
$f=new \Symfony\Component\Process\ExecutableFinder;
$out=[];
foreach(["tesseract","pdftoppm","pdfimages","pdftotext","pdfinfo"] as $n)$out[$n]=$f->find($n);
$out["python"]=$f->find("python3")??$f->find("python");
echo json_encode($out,JSON_THROW_ON_ERROR);
'''
    check = run([php_pin["path"], "-r", code, loader["path"]])
    if check["state"] != "PASS":
        return {"state": "PHP_BINDING_HOLD", "holds": ["php:RESOLVER_EXECUTION_HOLD"]}
    try:
        choices = json.loads(check["output"])
        names = {"tesseract", "pdftoppm", "pdfimages", "pdftotext", "pdfinfo", "python"}
        if not isinstance(choices, dict) or set(choices) != names or any(
                value is not None and not isinstance(value, str) for value in choices.values()):
            raise ValueError("unexpected resolver result")
    except (ValueError, TypeError):
        return {"state": "PHP_BINDING_HOLD", "holds": ["php:RESOLVER_OUTPUT_HOLD"]}
    observed = {name: executable_pin(path) for name, path in choices.items()}
    holds = []
    for name in sorted(names):
        expected = executable_pin(python_executable) if name == "python" else engines.get(name, {})
        if expected.get("binding") == "EXPLICIT_AUDIT_ONLY":
            holds.append(name + ":EXPLICIT_OVERRIDE_NOT_WORKER_BINDING")
            continue
        # engine() uses AVAILABLE_UNQUALIFIED to describe version execution;
        # compare the actual selected bytes separately from version status.
        if name != "python":
            if expected.get("state") != "AVAILABLE_UNQUALIFIED":
                holds.append(name + ":ENGINE_UNAVAILABLE_HOLD")
                continue
            expected = expected.get("executable_pin", {})
        if not same_executable(expected, observed[name]):
            holds.append(name + ":PHP_PYTHON_RESOLVER_MISMATCH")
    return {"state": "PHP_PATH_BINDING_MATCH" if not holds else "PHP_BINDING_HOLD",
            "holds": holds, "php": php_pin, "autoload": loader, "resolved": observed,
            "scope": "INVOKING_PHP_CLI_AND_PYTHON_PROCESS_ONLY",
            "native_fallback": "INSTALLED_PATH_AND_WSL_NOT_QUALIFIED"}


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
    pinned = executable_pin(path)
    result = dict(pinned)
    result["executable_pin"] = pinned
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
    for name in ("tesseract", "pdftoppm", "pdfimages", "pdftotext", "pdfinfo"):
        parser.add_argument("--" + name)
    parser.add_argument("--php", help="Actual intended PHP CLI executable")
    parser.add_argument("--autoload", help="Existing application vendor/autoload.php; never bootstrap Laravel")
    parser.add_argument("--require-worker-binding", action="store_true",
                        help="Exit 3 unless all dependency observations and PHP/Python path comparisons pass")
    args = parser.parse_args()
    if bool(args.php) != bool(args.autoload):
        parser.error("--php and --autoload must be supplied together")
    engines = {n: engine(n, getattr(args, n), "--version" if n == "tesseract" else "-v")
               for n in ("tesseract", "pdftoppm", "pdfimages", "pdftotext", "pdfinfo")}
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
    binding = php_bindings(args.php, args.autoload, sys.executable, engines)
    if args.php or args.require_worker_binding:
        holds += binding["holds"]
    print(json.dumps({"schema": "PI_VISUAL_RUNTIME_PROBE_V1", "platform": platform.platform(),
        "python": {"version": platform.python_version(), "executable": executable_pin(sys.executable)},
        "php_binding": binding,
        "engines": engines, "models": models, "tsv_config": tsv_config,
        "adapter_python_selected_on_path": shutil.which("python3") or shutil.which("python"), "packages": packages, "adapters": adapters,
        "state": "DEPENDENCY_HOLD" if holds else "AVAILABLE_UNQUALIFIED", "holds": holds,
        "model_pin_acceptance": "NOT_VERIFIED", "package_security": "NOT_ASSESSED",
        "scope": "INVOKING_PROCESS_ONLY; NOT_PROTECTED_WORKER_OR_OCR_QUALIFICATION",
        "numeric_admission": 0, "production_admission": "DENIED"}, indent=2))
    if args.require_worker_binding and holds:
        sys.exit(3)


if __name__ == "__main__":
    main()
