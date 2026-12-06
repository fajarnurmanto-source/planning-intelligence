"""Apply the existing exact Document Intelligence source scope only.

Default is read-only. Windows owner apply/rollback requires an explicitly
stopped runtime, the exact candidate head, and a separate private recovery
directory. No DB, .env, vendor, launcher, storage or Composer mutation.
"""
import argparse
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile

spec = importlib.util.spec_from_file_location(
    "pi_parity", Path(__file__).with_name("pi-document-package-parity-readonly.py"))
parity = importlib.util.module_from_spec(spec)
spec.loader.exec_module(parity)
require = parity.require
SECURITY = {"laravel/composer.json", "laravel/composer.lock"}
ELIGIBLE = {"TARGET_MATCH", "BASELINE_MATCH_REPLACEMENT_CANDIDATE", "ADDITION_CANDIDATE"}
def sha(data):
    return None if data is None else hashlib.sha256(data).hexdigest()

def disjoint(a, b):
    return a != b and a not in b.parents and b not in a.parents

def stopped(root):
    require(os.name == "nt", "OWNER_WINDOWS_REQUIRED")
    # No automatic termination. Reject listener or a potentially related
    # worker. A relative Artisan worker cannot be safely attributed.
    code = r"""
$ErrorActionPreference='Stop'
if (@(Get-NetTCPConnection -State Listen | Where-Object LocalPort -eq 8820).Count) {exit 3}
foreach($p in @(Get-CimInstance Win32_Process -Filter "Name='php.exe' OR Name='php-cgi.exe'")) {
    if (!$p.CommandLine) {exit 4}
    if ($p.CommandLine.IndexOf($env:PI_CUTOVER_ROOT,[StringComparison]::OrdinalIgnoreCase) -ge 0 -or
        $p.CommandLine -match '(^|\D)8820(\D|$)|\bartisan\b|php-cgi') {exit 5}
}
exit 0
"""
    result = subprocess.run(["powershell.exe", "-NoProfile", "-NonInteractive", "-Command", code],
                            env=dict(os.environ, PI_CUTOVER_ROOT=str(root)),
                            capture_output=True, timeout=45)
    require(result.returncode == 0, "RUNTIME_STOP_OR_PROCESS_INSPECTION_HOLD")

def put(root, name, data, expected):
    target = root.joinpath(*name.split("/"))
    require(parity.read_safe(root, name) == expected, "PRE_WRITE_DRIFT_HOLD")
    require(parity.checked_path(root, name) is not None or not target.exists(), "TARGET_PATH_HOLD")
    target.parent.mkdir(parents=True, exist_ok=True)
    require(parity.checked_path(root, target.parent.relative_to(root).as_posix()) is not None,
            "PARENT_PATH_HOLD")
    # Same-directory exclusive temp and atomic replacement; no broad delete.
    fd, temp = tempfile.mkstemp(prefix=".pi-cutover-", dir=target.parent)
    try:
        with os.fdopen(fd, "wb") as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        require(parity.read_safe(root, name) == expected, "PRE_REPLACE_DRIFT_HOLD")
        os.replace(temp, target)
        require(parity.read_safe(root, name) == data, "WRITE_VERIFICATION_HOLD")
    finally:
        if os.path.exists(temp):
            os.unlink(temp)

def protected(root):
    # Read-only streaming; .env contents and account data never returned.
    out = {}
    for name in ("laravel/.env", "laravel/database/database.sqlite",
                 "laravel/vendor/composer/installed.php", *sorted(SECURITY)):
        path = parity.checked_path(root, name)
        require(path is not None and path.is_file(), "PROTECTED_SENTINEL_MISSING")
        with path.open("rb") as stream:
            out[name] = hashlib.file_digest(stream, "sha256").hexdigest()
    for suffix in ("-wal", "-shm", "-journal"):
        require(parity.checked_path(root, "laravel/database/database.sqlite"+suffix) is None,
                "SQLITE_SIDECAR_HOLD")
    require(parity.checked_path(root, "laravel/bootstrap/cache/config.php") is None,
            "CACHED_CONFIG_HOLD")
    return out

def plan(scope, entries, pins, root):
    before, changes = {}, []
    require(len(entries) == 50 and len(pins) == 50, "FROZEN_SCOPE_HOLD")
    for e in entries:
        name = e["path"]
        actual = parity.read_safe(root, name)
        state = parity.classify(e, actual, pins[name], scope["security_owner_expected"])
        if name in SECURITY:
            require(state == "SECURITY_TARGET_AND_RECORDED_MATCH", "SECURITY_PIN_HOLD")
        else:
            require(state in ELIGIBLE, "OWNER_SOURCE_DRIFT_HOLD")
            if state != "TARGET_MATCH":
                changes.append(name)
        before[name] = actual
    changes.sort(key=lambda n: (n.startswith("laravel/routes/"), n))
    return before, changes

def record(path, value):
    with path.open("xb") as stream:
        stream.write((json.dumps(value, sort_keys=True)+"\n").encode())
        stream.flush()
        os.fsync(stream.fileno())

def rollback(root, recovery, head, entries, pins, stop_check):
    raw = parity.read_safe(recovery,"transaction.json")
    require(raw is not None and parity.checked_path(recovery,"backup") is not None,"RECOVERY_MANIFEST_HOLD")
    manifest = json.loads(raw)
    require(manifest["schema"] == "PI_DOCUMENT_CUTOVER_V1" and manifest["head"] == head
            and manifest["owner_root"] == str(root), "RECOVERY_BINDING_HOLD")
    changes = manifest["changes"]
    names = {e["path"] for e in entries} - SECURITY
    require(isinstance(changes,list) and len(set(changes)) == len(changes)
            and set(changes) <= names, "RECOVERY_SCOPE_HOLD")
    require(protected(root) == manifest["protected"], "PROTECTED_DRIFT_HOLD")
    originals, current = {}, {}
    # Validate all files before restoring any. Only exact original or candidate
    # bytes may be changed; unrelated edits are never overwritten.
    for e in entries:
        name = e["path"]
        actual = parity.read_safe(root, name)
        current[name] = actual
        old_sha = manifest["before"][name]
        if name not in changes:
            require(sha(actual) == old_sha, "RECOVERY_UNCHANGED_DRIFT_HOLD")
            continue
        old = parity.read_safe(recovery/"backup", name)
        require(sha(old) == old_sha, "RECOVERY_BACKUP_PIN_HOLD")
        state = parity.classify(e, old, pins[name], manifest["security_expected"])
        require(state in ELIGIBLE, "RECOVERY_BASELINE_HOLD")
        require(actual == old or actual == pins[name], "RECOVERY_TARGET_DRIFT_HOLD")
        originals[name] = old
    stop_check()
    for name in reversed(changes):
        actual, old = current[name], originals[name]
        if actual == old:
            continue
        if old is None:
            require(parity.read_safe(root,name) == pins[name], "RECOVERY_ADDITION_DRIFT_HOLD")
            root.joinpath(*name.split("/")).unlink()
        else:
            put(root,name,old,actual)
    require(all(sha(parity.read_safe(root,n)) == h for n,h in manifest["before"].items()),
            "RECOVERY_FINAL_PIN_HOLD")
    require(protected(root) == manifest["protected"], "RECOVERY_PROTECTED_HOLD")
    marker = recovery/"rolled-back.json"
    if not marker.exists():
        record(marker, {"state":"SOURCE_ROLLBACK_PASS","head":head})
    return {"state":"SOURCE_ROLLBACK_PASS","source_files":len(changes)}

def apply(scope, entries, pins, root, recovery, head, stop_check, fault=0):
    stop_check()
    sentinels = protected(root)
    before, changes = plan(scope, entries, pins, root)
    require(not recovery.exists(), "RECOVERY_ALREADY_EXISTS_HOLD")
    recovery.mkdir()
    backup = recovery/"backup"
    backup.mkdir()
    for name in changes:
        if before[name] is not None:
            put(backup,name,before[name],None)
    manifest = {"schema":"PI_DOCUMENT_CUTOVER_V1","head":head,"owner_root":str(root),
                "changes":changes,"before":{n:sha(b) for n,b in before.items()},
                "security_expected":scope["security_owner_expected"],"protected":sentinels}
    record(recovery/"transaction.json",manifest)
    require(protected(root) == sentinels, "PROTECTED_PREWRITE_DRIFT_HOLD")
    stop_check()
    try:
        for count,name in enumerate(changes,1):
            put(root,name,pins[name],before[name])
            if count == fault:
                raise InterruptedError("FIXTURE_FAILURE")
        require(all(e["target_git_blob"] in parity.variants(parity.read_safe(root,e["path"]))
                    for e in entries), "FINAL_SOURCE_PIN_HOLD")
        require(protected(root) == sentinels, "PROTECTED_FINAL_DRIFT_HOLD")
        stop_check()
        record(recovery/"committed.json", {"state":"SOURCE_APPLIED_PENDING_FUNCTIONAL_ACCEPTANCE","head":head})
    except Exception:
        rollback(root,recovery,head,entries,pins,stop_check)
        raise
    return {"state":"SOURCE_APPLIED_PENDING_FUNCTIONAL_ACCEPTANCE","source_writes":len(changes),
            "recovery":str(recovery),"archive_activation":"SEPARATE_EXISTING_CONFIGURATION",
            "runtime_restart":"OWNER_REQUIRED","production_admission":"DENIED"}

def self_test(repo, head):
    require(os.environ.get("GITHUB_ACTIONS") == "true" and os.environ.get("RUNNER_TEMP"),
            "HOSTED_FIXTURE_ONLY")
    scope, entries, pins = parity.inspect_candidate(repo, head)
    baseline = {}
    for e in entries:
        name = e["path"]
        if name in SECURITY:
            baseline[name] = pins[name]
        elif e["baseline_git_blob"] is not None:
            baseline[name] = parity.git(repo,"cat-file","blob",e["baseline_git_blob"])
            require(parity.blob_id(baseline[name]) == e["baseline_git_blob"],"FIXTURE_PIN_HOLD")
    baseline.update({"laravel/.env":b"SYNTHETIC_ONLY\n", "laravel/database/database.sqlite":b"DB_FIXTURE",
                     "laravel/vendor/composer/installed.php":b"VENDOR_FIXTURE","laravel/artisan":b"ARTISAN"})
    tmp = Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    require(disjoint(tmp,repo),"FIXTURE_ROOT_HOLD")
    with tempfile.TemporaryDirectory(prefix="pi-document-cutover-",dir=tmp) as d:
        work=Path(d)
        root=work/"owner"
        root.mkdir()
        for n,b in baseline.items():
            put(root,n,b,None)
        def snapshot():
            return {p.relative_to(root).as_posix():sha(p.read_bytes()) for p in root.rglob("*") if p.is_file()}
        original=snapshot()
        stop=lambda:None
        before,changes=plan(scope,entries,pins,root)
        require(bool(changes),"FIXTURE_EMPTY_PLAN")
        for fault in (1,max(1,len(changes)//2),len(changes)):
            recovery=work/("fault-"+str(fault))
            # The frozen scope has >2 writes, so each boundary is distinct.
            try:
                apply(scope,entries,pins,root,recovery,head,stop,fault)
                raise AssertionError("FAULT_NOT_REACHED")
            except InterruptedError:
                require(snapshot()==original,"FIXTURE_ROLLBACK_DRIFT")
        recovery=work/"success"
        result=apply(scope,entries,pins,root,recovery,head,stop)
        require(result["source_writes"]==len(changes),"FIXTURE_WRITE_COUNT")
        require(all(parity.read_safe(root,n)==pins[n] for n in changes),"FIXTURE_TARGET_HOLD")
        require(plan(scope,entries,pins,root)[1]==[],"FIXTURE_IDEMPOTENCE_HOLD")
        # Refuse an unknown edit before performing any rollback writes.
        name=changes[-1]
        put(root,name,b"unrecognized edit",pins[name])
        drift=snapshot()
        try:
            rollback(root,recovery,head,entries,pins,stop)
            raise AssertionError("DRIFT_NOT_HELD")
        except ValueError as exc:
            require(str(exc)=="RECOVERY_TARGET_DRIFT_HOLD","WRONG_DRIFT_HOLD")
        require(snapshot()==drift,"DRIFT_MUTATED")
        put(root,name,pins[name],b"unrecognized edit")
        rollback(root,recovery,head,entries,pins,stop)
        require(snapshot()==original,"FIXTURE_EXACT_RESTORE_HOLD")
        # Prepared transaction can also be rolled back idempotently.
        rollback(root,recovery,head,entries,pins,stop)
        require(snapshot()==original,"FIXTURE_REPEAT_RESTORE_HOLD")
    print(json.dumps({"state":"HOSTED_CUTOVER_TRANSACTION_PASS","scope":len(entries),
                      "writes":len(changes),"rollback_boundaries":[1,max(1,len(changes)//2),len(changes)],
                      "unknown_drift_refused":True,"owner_runtime":"NOT_ACCESSED"}))

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--expected-head",required=True)
    parser.add_argument("--owner-root",type=Path)
    parser.add_argument("--self-test",action="store_true")
    parser.add_argument("--recovery",type=Path)
    action=parser.add_mutually_exclusive_group()
    action.add_argument("--apply",action="store_true")
    action.add_argument("--rollback",action="store_true")
    parser.add_argument("--authorize",default="")
    args=parser.parse_args()
    repo=Path(__file__).resolve().parent.parent
    if args.self_test:
        require(args.owner_root is None and not args.apply and not args.rollback, "FIXTURE_OWNER_SCOPE_HOLD")
        self_test(repo,args.expected_head)
        return
    root=args.owner_root
    require(root is not None,"OWNER_ROOT_REQUIRED")
    require(root.is_absolute() and parity.checked_path(root) is not None and root.is_dir()
            and disjoint(root,repo), "OWNER_ROOT_HOLD")
    require(parity.checked_path(root,"laravel/artisan") is not None,"OWNER_LARAVEL_ROOT_HOLD")
    scope,entries,pins=parity.inspect_candidate(repo,args.expected_head)
    if not args.apply and not args.rollback:
        _,changes=plan(scope,entries,pins,root)
        print(json.dumps({"state":"SOURCE_PLAN_READY_READ_ONLY","source_writes":len(changes),
                          "runtime_mutation":"NONE","archive_activation":"SEPARATE_EXISTING_CONFIGURATION"}))
        return
    recovery=args.recovery
    require(args.authorize=="PI_DOCUMENT_SOURCE_CUTOVER" and recovery is not None
            and recovery.is_absolute() and disjoint(recovery,root) and disjoint(recovery,repo)
            and parity.checked_path(recovery.parent) is not None, "EXPLICIT_AUTHORIZATION_OR_RECOVERY_HOLD")
    stopped(root)
    if args.rollback:
        require(parity.checked_path(recovery) is not None
                and parity.checked_path(recovery,"transaction.json") is not None,"RECOVERY_PATH_HOLD")
        result=rollback(root,recovery,args.expected_head,entries,pins,lambda:stopped(root))
    else:
        require(parity.checked_path(recovery) is None,"RECOVERY_PATH_EXISTS_HOLD")
        result=apply(scope,entries,pins,root,recovery,args.expected_head,lambda:stopped(root))
    print(json.dumps(result,indent=2))

if __name__=="__main__":
    try:
        main()
    except Exception as exc:
        # No credentials, file contents or arbitrary exception text in receipt.
        reason=str(exc)
        print(json.dumps({"state":"CUTOVER_HOLD",
                          "reason":reason if reason.isascii() and reason.replace("_","").isalnum() else "IO_OR_TRANSACTION_HOLD"}))
        sys.exit(2)
