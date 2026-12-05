"""Read-only Document Intelligence package parity; never stage or deploy.

The existing integrated closure matrix is the sole source of the expected
scope. Exact Git blob identity (and byte-equivalent LF/CRLF variants) is
checked against the candidate checkout and the recorded baseline. Owner
security files use exact SHA-256 and are never automatically replaced.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import stat
import subprocess
import sys
import tempfile

MATRIX = "docs/acceptance/pi-document-intelligence-integrated-closure-v1.json"
HEX40 = re.compile(r"[a-f0-9]{40}\Z")
HEX64 = re.compile(r"[a-f0-9]{64}\Z")
ALLOWED = re.compile(r"(?:laravel/(?:app|config|public|routes|resources/pi)/[A-Za-z0-9_./-]+|laravel/bootstrap/app\.php|laravel/composer\.(?:json|lock)|scripts/pi-raster-(?:grid|cell-ocr)\.py)\Z")
MAX_FILE = 4 * 1024 * 1024


def require(condition, code):
    if not condition:
        raise ValueError(code)


def valid_relative(name):
    return (isinstance(name, str) and ALLOWED.fullmatch(name) is not None
            and all(x not in ("", ".", "..") and not x.startswith(".")
                    for x in name.split("/"))
            and not any(x.lower() in ("vendor", "storage", "database", "secrets", "node_modules")
                        for x in name.split("/")))


def checked_path(root, relative=""):
    """Inspect each ancestor and component without traversing a reparse point."""
    root = Path(root)
    require(root.is_absolute() and ".." not in root.parts, "ROOT_ABSOLUTE_HOLD")
    path = root.joinpath(*PurePosixPath(relative).parts) if relative else root
    for p in [*reversed(path.parents), path]:
        try:
            st = p.lstat()
        except FileNotFoundError:
            return None
        require(not stat.S_ISLNK(st.st_mode)
                and not (getattr(st, "st_file_attributes", 0) & 0x400),
                "REPARSE_HOLD")
        if p != path:
            require(stat.S_ISDIR(st.st_mode), "PARENT_NOT_DIRECTORY_HOLD")
    return path


def read_safe(root, name):
    p = checked_path(root, name)
    if p is None:
        return None
    st = p.lstat()
    require(stat.S_ISREG(st.st_mode) and st.st_size <= MAX_FILE, "FILE_TYPE_OR_SIZE_HOLD")
    # Operator-controlled root; no claim of atomicity against a concurrent writer.
    with p.open("rb") as stream:
        b = stream.read(MAX_FILE + 1)
    require(len(b) <= MAX_FILE, "FILE_LIMIT_HOLD")
    return b


def blob_id(b):
    return hashlib.sha1(b"blob " + str(len(b)).encode() + b"\0" + b,
                        usedforsecurity=False).hexdigest()


def variants(b):
    if b is None:
        return set()
    out = {blob_id(b)}
    # Only strict UTF-8 text; never trim BOM, whitespace or other content.
    if b"\0" not in b:
        try:
            b.decode("utf-8", errors="strict")
            out.add(blob_id(b.replace(b"\r\n", b"\n")))
        except UnicodeError:
            pass
    return out


def git(root, *args):
    env = dict(os.environ, GIT_OPTIONAL_LOCKS="0", GIT_NO_LAZY_FETCH="1")
    return subprocess.check_output(["git", "-C", str(root), *args],
                                   env=env, timeout=20, stderr=subprocess.DEVNULL)


def validate_entries(scope):
    entries = scope["entries"]
    require(isinstance(entries, list) and 1 <= len(entries) <= 200, "SCOPE_LIMIT_HOLD")
    require(scope["counts"]["total"] == len(entries), "SCOPE_COUNT_HOLD")
    names = set()
    for e in entries:
        p = e["path"]
        require(valid_relative(p) and p.lower() not in names, "SCOPE_PATH_HOLD")
        names.add(p.lower())
        require(HEX40.fullmatch(e["target_git_blob"]) is not None
                and (e["baseline_git_blob"] is None or HEX40.fullmatch(e["baseline_git_blob"]) is not None)
                and type(e["target_bytes"]) is int and 0 <= e["target_bytes"] <= MAX_FILE,
                "SCOPE_PIN_HOLD")
    require({"laravel/composer.json", "laravel/composer.lock"} <= names, "SECURITY_SCOPE_HOLD")
    return entries


def classify(e, actual, candidate, security_expected):
    name = e["path"]
    if name in ("laravel/composer.json", "laravel/composer.lock"):
        key = "composer_json_sha256" if name.endswith(".json") else "composer_lock_sha256"
        old = security_expected[key]
        require(HEX64.fullmatch(old) is not None, "OWNER_SECURITY_PIN_HOLD")
        if actual is None:
            return "SECURITY_MISSING_HOLD"
        current = hashlib.sha256(actual).hexdigest()
        # Candidate EOL is not an approved security variant. Exact target only.
        target = hashlib.sha256(candidate).hexdigest()
        if current == target and current == old:
            return "SECURITY_TARGET_AND_RECORDED_MATCH"
        if current == target:
            return "SECURITY_TARGET_MATCH_RECONCILE_OWNER_RECEIPT"
        if current == old:
            return "SECURITY_RECORDED_MATCH_TARGET_DIFFERS_HOLD"
        return "SECURITY_UNRECOGNIZED_HOLD"
    if actual is None:
        return "ADDITION_CANDIDATE" if e["baseline_git_blob"] is None else "BASELINE_MISSING_HOLD"
    ids = variants(actual)
    if e["target_git_blob"] in ids:
        return "TARGET_MATCH"
    if e["baseline_git_blob"] in ids:
        return "BASELINE_MATCH_REPLACEMENT_CANDIDATE"
    return "LOCAL_DRIFT_HOLD"


def inspect_candidate(repo, expected_head):
    require(HEX40.fullmatch(expected_head) is not None, "HEAD_PIN_HOLD")
    require(git(repo, "rev-parse", "HEAD").decode().strip() == expected_head, "HEAD_MISMATCH_HOLD")
    raw = read_safe(repo, MATRIX)
    require(raw is not None and variants(raw) & {git(repo, "rev-parse", "HEAD:" + MATRIX).decode().strip()},
            "MATRIX_PIN_HOLD")
    scope = json.loads(raw)["owner_package_source_scope"]
    entries = validate_entries(scope)
    pins = {}
    for e in entries:
        name = e["path"]
        actual = read_safe(repo, name)
        require(actual is not None, "CANDIDATE_MISSING_HOLD")
        target = git(repo, "rev-parse", "HEAD:" + name).decode().strip()
        require(target == e["target_git_blob"] and target in variants(actual), "CANDIDATE_PIN_HOLD")
        # Recover exact Git bytes (LF or original) for exact security comparison.
        canonical = actual if blob_id(actual) == target else actual.replace(b"\r\n", b"\n")
        require(blob_id(canonical) == target and len(canonical) == e["target_bytes"], "CANDIDATE_SIZE_HOLD")
        pins[name] = canonical
    return scope, entries, pins


def observe(repo, head, root=None):
    scope, entries, pins = inspect_candidate(repo, head)
    base = {"source_head": head, "source_candidate": scope["source_candidate"],
            "scope_count": len(entries), "candidate_pins": "MATCH",
            "production_admission": "DENIED", "numeric_admission": 0,
            "deployment": "NOT_AUTHORIZED", "mode": "READ_ONLY_NON_ATOMIC"}
    if root is None:
        return base | {"state": "CANDIDATE_SCOPE_MATCH", "owner_runtime": "NOT_ACCESSED"}, 0
    require(root.is_absolute() and checked_path(root) is not None and root.is_dir(), "OWNER_ROOT_HOLD")
    require(not (root == repo or root in repo.parents or repo in root.parents),
            "OWNER_CANDIDATE_ROOT_OVERLAP_HOLD")
    require(checked_path(root, "laravel/artisan") is not None, "OWNER_LARAVEL_ROOT_HOLD")
    results = []
    for e in entries:
        name = e["path"]
        try:
            actual = read_safe(root, name)
            state = classify(e, actual, pins[name], scope["security_owner_expected"])
        except (OSError, ValueError):
            state = "FILE_ACCESS_OR_PATH_HOLD"
        results.append({"path": name, "state": state})
    counts = {}
    for r in results:
        counts[r["state"]] = counts.get(r["state"], 0) + 1
    hold = any(x.endswith("_HOLD") or x == "SECURITY_TARGET_MATCH_RECONCILE_OWNER_RECEIPT" for x in counts)
    return base | {"state": "OWNER_PARITY_REVIEW_REQUIRED" if hold else "RECORDED_SCOPE_OBSERVED",
                   "counts": counts, "entries": results,
                   "owner_runtime": "OBSERVED_SOURCE_SCOPE_ONLY",
                   "worker_binding_acl_rights_dr": "NOT_ASSESSED"}, 3 if hold else 0


def self_test():
    a, b = b"baseline\n", b"target\n"
    e = {"path": "laravel/app/Example.php", "baseline_git_blob": blob_id(a), "target_git_blob": blob_id(b)}
    assert classify(e, a.replace(b"\n", b"\r\n"), b, {}) == "BASELINE_MATCH_REPLACEMENT_CANDIDATE"
    assert classify(e, b, b, {}) == "TARGET_MATCH"
    assert classify(e, b"other", b, {}) == "LOCAL_DRIFT_HOLD"
    assert classify(e, None, b, {}) == "BASELINE_MISSING_HOLD"
    e["baseline_git_blob"] = None
    assert classify(e, None, b, {}) == "ADDITION_CANDIDATE"
    e["path"] = "laravel/composer.lock"
    policy = {"composer_lock_sha256": hashlib.sha256(a).hexdigest()}
    assert classify(e, a, b, policy) == "SECURITY_RECORDED_MATCH_TARGET_DIFFERS_HOLD"
    assert classify(e, b, b, policy) == "SECURITY_TARGET_MATCH_RECONCILE_OWNER_RECEIPT"
    assert classify(e, a + b"\n", b, policy) == "SECURITY_UNRECOGNIZED_HOLD"
    assert not valid_relative("laravel/app/../.env") and not valid_relative("laravel/storage/file")
    assert not valid_relative("laravel/app/.env") and not valid_relative("laravel/app/vendor/secret")
    with tempfile.TemporaryDirectory() as tmp:
        p = Path(tmp).resolve()
        assert read_safe(p, "missing") is None
        (p / "test").write_bytes(a)
        assert read_safe(p, "test") == a
        if os.name != "nt":
            (p / "link").symlink_to(p / "test")
            try:
                read_safe(p, "link")
            except ValueError as exc:
                assert str(exc) == "REPARSE_HOLD"
            else:
                raise AssertionError("symlink not held")
    print("PI_PACKAGE_PARITY_SELF_TEST=PASS")


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--expected-head")
    p.add_argument("--owner-root", type=Path, help="Absolute existing directory containing laravel and scripts")
    p.add_argument("--self-test", action="store_true")
    args = p.parse_args()
    if args.self_test:
        self_test()
        return 0
    try:
        require(args.expected_head is not None, "HEAD_PIN_REQUIRED")
        repo = Path(__file__).resolve().parent.parent
        result, code = observe(repo, args.expected_head, args.owner_root)
        print(json.dumps(result, indent=2))
        return code
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError) as exc:
        message = str(exc)
        print(json.dumps({"state": "PREFLIGHT_HOLD",
                          "reason": message if re.fullmatch("[A-Z0-9_]+", message) else "INPUT_OR_IO_HOLD",
                          "deployment": "NOT_AUTHORIZED"}))
        return 2


if __name__ == "__main__":
    sys.exit(main())
