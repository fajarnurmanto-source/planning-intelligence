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

def external_entry(argv, root, resolve_project):
    """Recognize only absolute, identifiable entry points in a separate
    Laravel project. Never treat a different port or a PID alone as ownership.
    resolve_project must validate the actual project and path identity."""
    from pathlib import PureWindowsPath
    if len(argv)<2 or PureWindowsPath(argv[0]).name.lower()!="php.exe":
        return None
    entry=PureWindowsPath(argv[1])
    if entry.is_absolute() and entry.name.lower()=="artisan" and len(argv)>=3:
        if argv[2] not in ("serve","queue:work","queue:listen","schedule:work","schedule:run"):
            return None
        return resolve_project(str(entry.parent),str(entry))
    if len(argv)==4 and argv[1]=="-S":
        import re
        if not re.fullmatch(r"(?:127\.0\.0\.1|localhost|\[::1\]|0\.0\.0\.0):[0-9]{1,5}",argv[2],re.I):
            return None
        entry=PureWindowsPath(argv[3])
        if not entry.is_absolute():
            return None
        suffix=("vendor","laravel","framework","src","illuminate","foundation","resources","server.php")
        if tuple(x.lower() for x in entry.parts[-len(suffix):])!=suffix:
            return None
        project=entry.parents[len(suffix)-1]
        return resolve_project(str(project),str(entry))
    return None

def windows_argv(command):
    import ctypes
    from ctypes import wintypes
    shell=ctypes.WinDLL("shell32",use_last_error=True)
    kernel=ctypes.WinDLL("kernel32",use_last_error=True)
    parse=shell.CommandLineToArgvW
    parse.argtypes=[wintypes.LPCWSTR,ctypes.POINTER(ctypes.c_int)]
    parse.restype=ctypes.POINTER(wintypes.LPWSTR)
    free=kernel.LocalFree
    free.argtypes=[ctypes.c_void_p]
    free.restype=ctypes.c_void_p
    count=ctypes.c_int()
    ptr=parse(command,ctypes.byref(count))
    require(bool(ptr),"PROCESS_ARGUMENT_INSPECTION_HOLD")
    try:
        return [ptr[i] for i in range(count.value)]
    finally:
        free(ctypes.cast(ptr,ctypes.c_void_p))

def windows_process_cwd(pid, creation_filetime):
    """Read only the working-directory field of a same-architecture live
    process. Windows PEB layout is an implementation detail: fail closed
    on unsupported architecture, access failure, race, or invalid data.
    No environment, command-line memory, credentials or other data read."""
    import ctypes as ct
    from ctypes import wintypes as wt
    import struct
    if ct.sizeof(ct.c_void_p)!=8:
        return None
    k=ct.WinDLL("kernel32",use_last_error=True)
    nt=ct.WinDLL("ntdll",use_last_error=True)
    k.OpenProcess.argtypes=[wt.DWORD,wt.BOOL,wt.DWORD]
    k.OpenProcess.restype=wt.HANDLE
    k.CloseHandle.argtypes=[wt.HANDLE]
    k.CloseHandle.restype=wt.BOOL
    k.GetProcessTimes.argtypes=[wt.HANDLE,*([ct.POINTER(wt.FILETIME)]*4)]
    k.GetProcessTimes.restype=wt.BOOL
    k.GetExitCodeProcess.argtypes=[wt.HANDLE,ct.POINTER(wt.DWORD)]
    k.GetExitCodeProcess.restype=wt.BOOL
    k.IsWow64Process2.argtypes=[wt.HANDLE,ct.POINTER(ct.c_ushort),ct.POINTER(ct.c_ushort)]
    k.IsWow64Process2.restype=wt.BOOL
    k.ReadProcessMemory.argtypes=[wt.HANDLE,ct.c_void_p,ct.c_void_p,ct.c_size_t,ct.POINTER(ct.c_size_t)]
    k.ReadProcessMemory.restype=wt.BOOL
    nt.NtQueryInformationProcess.argtypes=[wt.HANDLE,ct.c_ulong,ct.c_void_p,ct.c_ulong,ct.POINTER(ct.c_ulong)]
    nt.NtQueryInformationProcess.restype=ct.c_long
    h=k.OpenProcess(0x0410,False,pid) # QUERY_INFORMATION | VM_READ
    if not h:
        return None
    try:
        process_machine=ct.c_ushort()
        native_machine=ct.c_ushort()
        if not k.IsWow64Process2(h,ct.byref(process_machine),ct.byref(native_machine)):
            return None
        # Explicitly support native Windows x64 only.
        if process_machine.value!=0 or native_machine.value!=0x8664:
            return None
        def live_identity():
            times=[wt.FILETIME() for _ in range(4)]
            exitcode=wt.DWORD()
            if not k.GetProcessTimes(h,*[ct.byref(t) for t in times]):
                return False
            stamp=(times[0].dwHighDateTime<<32)|times[0].dwLowDateTime
            # WMI datetime is microsecond precision; FILETIME is 100ns.
            return (stamp//10==creation_filetime//10
                    and k.GetExitCodeProcess(h,ct.byref(exitcode)) and exitcode.value==259)
        def read(address,length):
            if not 0<address<2**63 or not 0<length<=65536:
                raise ValueError("PROCESS_CWD_MEMORY_RANGE_HOLD")
            b=ct.create_string_buffer(length)
            n=ct.c_size_t()
            if not k.ReadProcessMemory(h,address,b,length,ct.byref(n)) or n.value!=length:
                raise ValueError("PROCESS_CWD_READ_HOLD")
            return b.raw
        def cwd():
            # PROCESS_BASIC_INFORMATION on native x64: PEB pointer at +8.
            pbi=ct.create_string_buffer(48)
            returned=ct.c_ulong()
            if nt.NtQueryInformationProcess(h,0,pbi,len(pbi),ct.byref(returned))!=0:
                raise ValueError("PROCESS_CWD_QUERY_HOLD")
            peb=struct.unpack_from("<Q",pbi.raw,8)[0]
            params=struct.unpack("<Q",read(peb+0x20,8))[0]
            # RTL_USER_PROCESS_PARAMETERS.CurrentDirectory.DosPath.
            us=read(params+0x38,16)
            length,maximum,buffer=struct.unpack("<HH4xQ",us)
            if not 0<length<=maximum<=65534 or length%2:
                raise ValueError("PROCESS_CWD_STRING_HOLD")
            value=read(buffer,length).decode("utf-16-le","strict")
            if "\0" in value or not Path(value).is_absolute():
                raise ValueError("PROCESS_CWD_PATH_HOLD")
            return value
        if not live_identity():
            return None
        first=cwd()
        second=cwd()
        return first if first==second and live_identity() else None
    except (OSError,ValueError,UnicodeError,AttributeError):
        return None
    finally:
        k.CloseHandle(h)

def runtime_status(root):
    require(os.name=="nt","OWNER_WINDOWS_REQUIRED")
    code=r"""
$ErrorActionPreference='Stop'
[Console]::OutputEncoding=[Text.UTF8Encoding]::new($false)
$tcp=@(Get-NetTCPConnection -ErrorAction Stop | Where-Object {$_.State -eq 'Listen'})
$php=@(Get-CimInstance Win32_Process -Filter "Name='php.exe' OR Name='php-cgi.exe'" |
    Select-Object ProcessId,ParentProcessId,Name,CommandLine,@{Name='CreationFileTime';Expression={$_.CreationDate.ToUniversalTime().ToFileTimeUtc()}})
ConvertTo-Json -InputObject @{listeners=@($tcp | Select-Object LocalPort,OwningProcess);processes=$php} -Depth 4 -Compress
"""
    result=subprocess.run(["powershell.exe","-NoProfile","-NonInteractive","-Command",code],
                          capture_output=True,timeout=45)
    require(result.returncode==0,"PROCESS_INSPECTION_HOLD")
    snap=json.loads(result.stdout.decode("utf-8-sig"))
    listener_pids={int(x["OwningProcess"]) for x in snap["listeners"] if int(x["LocalPort"])==8820}
    owner=root.resolve(strict=True)
    base=owner.parent.parent
    def resolve_project(project,entry):
        try:
            p=Path(project)
            script=Path(entry)
            if not p.is_absolute() or not script.is_absolute():
                return None
            # No reparse points or alternate spelling accepted without path
            # resolution; external project must be outside PI's installation base.
            if parity.checked_path(p) is None or parity.checked_path(script) is None:
                return None
            p=p.resolve(strict=True)
            script=script.resolve(strict=True)
            if not disjoint(p,base) or p not in script.parents or not script.is_file():
                return None
            if not (p/"artisan").is_file() or not (p/"bootstrap/app.php").is_file():
                return None
            if any(parity.checked_path(p,n) is None for n in ("artisan","bootstrap/app.php")):
                return None
            return str(p)
        except (OSError,ValueError):
            return None
    rows=[]
    for pid in sorted(listener_pids):
        rows.append({"pid":pid,"state":"PI_PORT_8820_LISTENER_HOLD"})
    import re
    for proc in snap["processes"]:
        pid=int(proc["ProcessId"])
        cmd=proc["CommandLine"]
        if not isinstance(cmd,str) or not cmd:
            rows.append({"pid":pid,"state":"UNINSPECTABLE_PHP_HOLD"})
            continue
        normalized=cmd.replace("/","\\").casefold()
        if str(base).casefold() in normalized or re.search(r"(?<!\d)8820(?!\d)",cmd):
            rows.append({"pid":pid,"state":"PI_PATH_OR_PORT_HOLD"})
            continue
        if re.search(r"\bartisan\b|php-cgi|(?:^|\s)-S(?:\s|$)",cmd,re.I):
            argv=windows_argv(cmd)
            project=external_entry(argv,owner,resolve_project)
            cwd=None
            if project is None and len(argv)>=3 and argv[1].lower() in ("artisan",r".\artisan","./artisan") and argv[2] in ("serve","queue:work","queue:listen","schedule:work","schedule:run"):
                stamp=proc.get("CreationFileTime")
                if isinstance(stamp,int):
                    cwd=windows_process_cwd(pid,stamp)
                if cwd is not None:
                    try:
                        p=Path(cwd)
                        if parity.checked_path(p) is not None and not disjoint(p.resolve(strict=True),base):
                            rows.append({"pid":pid,"state":"PI_RELATIVE_WORKER_HOLD","project":str(p)})
                            continue
                        # Relative entrypoint is tied to the observed current
                        # Laravel directory, never inferred from parent PID.
                        project=external_entry([argv[0],str(p/"artisan"),*argv[2:]],owner,resolve_project)
                    except (OSError,ValueError):
                        project=None
            if project is None:
                ports=sorted({int(x["LocalPort"]) for x in snap["listeners"] if int(x["OwningProcess"])==pid})
                argv=windows_argv(cmd)
                declared=[]
                for index,arg in enumerate(argv):
                    match=re.fullmatch(r"--port=([0-9]{1,5})",arg)
                    if match:
                        declared.append(int(match.group(1)))
                    elif arg=="--port" and index+1<len(argv) and re.fullmatch(r"[0-9]{1,5}",argv[index+1]):
                        declared.append(int(argv[index+1]))
                rows.append({"pid":pid,"parent_pid":int(proc["ParentProcessId"]),
                             "state":"UNATTRIBUTED_PHP_WORKER_HOLD",
                             "listener_ports":ports,"declared_artisan_ports":sorted(set(declared)),
                             "relative_cwd_observed":cwd is not None})
            else:
                rows.append({"pid":pid,"state":"EXTERNAL_LARAVEL_ENTRY_OBSERVED","project":project})
    return {"state":"RUNTIME_STOPPED" if not any(x["state"].endswith("_HOLD") for x in rows)
            else "RUNTIME_STOP_OR_PROCESS_INSPECTION_HOLD","processes":rows}

def stopped(root):
    status=runtime_status(root)
    if status["state"]!="RUNTIME_STOPPED":
        print(json.dumps(status),flush=True)
        raise ValueError("RUNTIME_STOP_OR_PROCESS_INSPECTION_HOLD")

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

def historical_match(e, actual):
    h=e.get("historical_predecessor")
    return bool(h and actual is not None and len(actual)==h["observed_bytes"]
                and sha(actual)==h["observed_sha256"]
                and parity.blob_id(actual)==h["observed_raw_git_blob"]
                and h["historical_git_blob"] in parity.variants(actual))

def transaction_classification(e, actual, target, security):
    state=parity.classify(e,actual,target,security)
    if e["path"] not in SECURITY and historical_match(e,actual):
        return "BASELINE_MATCH_REPLACEMENT_CANDIDATE"
    return state

def exact_successor_baseline(e, actual, target):
    return (actual==target or (actual is None and e["baseline_git_blob"] is None)
            or (actual is not None and parity.blob_id(actual)==e["baseline_git_blob"])
            or historical_match(e,actual))

def consolidated_count(scope):
    return {"M03_M04_FROZEN_HOSTED_ONLY":21,"M06_M08_FROZEN_SOURCE_SUCCESSOR":6}.get(scope.get("scope"),13)

def consolidated_diagnosis(scope, entries, pins, root):
    """Read-only fingerprints for the frozen scope; never return file contents."""
    require(scope.get("consolidated_owner_candidate") is True and len(entries)==consolidated_count(scope),
            "CONSOLIDATED_SCOPE_HOLD")
    rows=[]
    for e in entries:
        name=e["path"]
        try:
            actual=parity.read_safe(root,name)
            state=transaction_classification(e,actual,pins[name],scope["security_owner_expected"])
            exact=exact_successor_baseline(e,actual,pins[name])
            if name in SECURITY:
                status=state
                ready=state=="SECURITY_TARGET_AND_RECORDED_MATCH"
            elif exact:
                status=state
                ready=state in ELIGIBLE
            elif state in ("TARGET_MATCH","BASELINE_MATCH_REPLACEMENT_CANDIDATE"):
                status="NORMALIZED_GIT_MATCH_RAW_REVIEW_REQUIRED"
                ready=False
            else:
                status=state
                ready=False
            rows.append({"path":name,"state":status,"classification":state,"ready":ready,
                         "observed_sha256":sha(actual),"observed_bytes":None if actual is None else len(actual),
                         "observed_git_blobs":sorted(parity.variants(actual)),
                         "baseline_git_blob":e["baseline_git_blob"],"target_git_blob":e["target_git_blob"]})
        except (OSError,ValueError):
            rows.append({"path":name,"state":"FILE_ACCESS_OR_PATH_HOLD","ready":False})
    return {"state":"CONSOLIDATED_BASELINE_DIAGNOSIS","scope":len(rows),
            "ready":sum(x["ready"] for x in rows),"entries":rows,"runtime_mutation":"NONE"}

def plan(scope, entries, pins, root):
    before, changes = {}, []
    observed = scope.get("owner_observation") is True
    consolidated = scope.get("consolidated_owner_candidate") is True
    expected_count = consolidated_count(scope) if consolidated else 27 if observed else 50
    require(len(entries) == expected_count and len(pins) == expected_count, "FROZEN_SCOPE_HOLD")
    for e in entries:
        name = e["path"]
        actual = parity.read_safe(root, name)
        state = transaction_classification(e, actual, pins[name], scope["security_owner_expected"])
        if consolidated and name not in SECURITY:
            require(exact_successor_baseline(e,actual,pins[name]), "CONSOLIDATED_EXACT_BASELINE_HOLD")
        if observed:
            # Exactly observed raw bytes (including CRLF) or exact already
            # installed target. Normalized equality alone is not a write permit.
            require((sha(actual)==e["observed_sha256"] and (actual is None or len(actual)==e["observed_bytes"]))
                    or actual==pins[name], "OWNER_OBSERVATION_DRIFT_HOLD")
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
        state = transaction_classification(e, old, pins[name], manifest["security_expected"])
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

def self_test(repo, head, owner_successor=False, consolidated=False):
    require(os.environ.get("GITHUB_ACTIONS") == "true" and os.environ.get("RUNNER_TEMP"),
            "HOSTED_FIXTURE_ONLY")
    # Cross-platform pure entrypoint attribution tests; actual Windows
    # process snapshots remain owner-observed only.
    project=r"D:\Research\OtherApp\laravel"
    artisan=project+r"\artisan"
    router=project+r"\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"
    resolve=lambda p,e: p if p==project and e in (artisan,router) else None
    php=r"C:\tools\php.exe"
    require(external_entry([php,artisan,"queue:work"],None,resolve)==project,"EXTERNAL_ARTISAN_FIXTURE_HOLD")
    require(external_entry([php,"-S","127.0.0.1:8810",router],None,resolve)==project,"EXTERNAL_ROUTER_FIXTURE_HOLD")
    for argv in ([php,"artisan","serve"],[php,artisan,"tinker"],
                 [php,"-S","127.0.0.1:8810","server.php"],[php,r"D:\Research\PI\laravel\artisan","serve"]):
        require(external_entry(argv,None,resolve) is None,"AMBIGUOUS_PROCESS_FIXTURE_HOLD")
    if os.name=="nt":
        # A real child process in a distinct working directory, not a mock
        # memory buffer. Check identity pin and cwd through the native API.
        with tempfile.TemporaryDirectory(prefix="pi cwd ") as cwd:
            child=subprocess.Popen([sys.executable,"-c","import time; time.sleep(60)"],cwd=cwd)
            try:
                query=f"(Get-CimInstance Win32_Process -Filter 'ProcessId={child.pid}').CreationDate.ToUniversalTime().ToFileTimeUtc()"
                stamp=int(subprocess.check_output(["powershell.exe","-NoProfile","-Command",query],timeout=20).strip())
                observed=windows_process_cwd(child.pid,stamp)
                require(observed is not None and Path(observed).resolve()==Path(cwd).resolve(),"WINDOWS_REAL_CWD_FIXTURE_HOLD")
                require(windows_process_cwd(child.pid,stamp+10000000) is None,"WINDOWS_CWD_IDENTITY_FIXTURE_HOLD")
            finally:
                child.terminate()
                child.wait(timeout=10)
    scope, entries, pins = parity.inspect_candidate(repo, head, owner_successor=owner_successor, consolidated=consolidated)
    baseline = {}
    for e in entries:
        name = e["path"]
        if name in SECURITY:
            baseline[name] = pins[name]
        elif e["baseline_git_blob"] is not None:
            baseline[name] = parity.git(repo,"cat-file","blob",e["baseline_git_blob"])
            require(parity.blob_id(baseline[name]) == e["baseline_git_blob"],"FIXTURE_PIN_HOLD")
        if consolidated and e.get("historical_predecessor"):
            h=e["historical_predecessor"]
            raw=parity.git(repo,"cat-file","blob",h["historical_git_blob"]).replace(b"\n",b"\r\n")
            require(historical_match(e,raw),"HISTORICAL_FIXTURE_PIN_HOLD")
            baseline[name]=raw
        if owner_successor and name in baseline:
            b=baseline[name]
            if sha(b)!=e["observed_sha256"]:
                b=b.replace(b"\r\n",b"\n").replace(b"\n",b"\r\n")
            require(sha(b)==e["observed_sha256"] and len(b)==e["observed_bytes"],"OWNER_OBSERVED_FIXTURE_HASH_HOLD")
            baseline[name]=b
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
        if consolidated=="m03-m04":
            require(len(entries)==21 and len(changes)==19,"M03_M04_WRITE_COUNT_HOLD")
            require(consolidated_diagnosis(scope,entries,pins,root)["ready"]==21,"M03_M04_BASELINE_HOLD")
            additions=[e["path"] for e in entries if e["baseline_git_blob"] is None]
            require(len(additions)==1,"M03_M04_ADDITION_SCOPE_HOLD")
            n=additions[0];put(root,n,b"unrecognized local addition",None)
            try:
                plan(scope,entries,pins,root)
                raise AssertionError("M03_M04_ADDITION_DRIFT_ACCEPTED")
            except ValueError as exc:
                require(str(exc)=="CONSOLIDATED_EXACT_BASELINE_HOLD","M03_M04_WRONG_DRIFT_HOLD")
            root.joinpath(*n.split("/")).unlink()
            require(snapshot()==original,"M03_M04_ADDITION_RESTORE_HOLD")
            observed=[e for e in entries if e.get("historical_predecessor")]
            require(len(observed)==3,"M03_M04_OBSERVED_SCOPE_HOLD")
            for e in observed:
                n=e["path"];raw=before[n]
                require(historical_match(e,raw),"M03_M04_OBSERVED_FIXTURE_HOLD")
                altered=raw+b"\r\n"
                put(root,n,altered,raw)
                try:
                    plan(scope,entries,pins,root)
                    raise AssertionError("M03_M04_OBSERVED_DRIFT_ACCEPTED")
                except ValueError as exc:
                    require(str(exc)=="CONSOLIDATED_EXACT_BASELINE_HOLD","M03_M04_OBSERVED_WRONG_HOLD")
                put(root,n,raw,altered)
            require(snapshot()==original,"M03_M04_OBSERVED_RESTORE_HOLD")
            n=next(e["path"] for e in entries if e["path"] not in SECURITY and before[e["path"]] is not None and b"\n" in before[e["path"]] and b"\r\n" not in before[e["path"]])
            raw=before[n];crlf=raw.replace(b"\n",b"\r\n");put(root,n,crlf,raw)
            require(consolidated_diagnosis(scope,entries,pins,root)["ready"]==20,"M03_M04_CRLF_DIAGNOSIS_HOLD")
            try:
                plan(scope,entries,pins,root)
                raise AssertionError("M03_M04_RAW_DRIFT_ACCEPTED")
            except ValueError as exc:
                require(str(exc)=="CONSOLIDATED_EXACT_BASELINE_HOLD","M03_M04_WRONG_RAW_DRIFT_HOLD")
            put(root,n,raw,crlf)
            require(snapshot()==original,"M03_M04_RAW_RESTORE_HOLD")
        elif consolidated=="m06-m08":
            require(len(entries)==6 and len(changes)==4,"M06_M08_WRITE_COUNT_HOLD")
            require(consolidated_diagnosis(scope,entries,pins,root)["ready"]==6,"M06_M08_BASELINE_HOLD")
            n=changes[0];raw=before[n];altered=raw+b"\n"
            put(root,n,altered,raw)
            require(consolidated_diagnosis(scope,entries,pins,root)["ready"]==5,"M06_M08_DRIFT_DIAGNOSIS_HOLD")
            try:
                plan(scope,entries,pins,root)
                raise AssertionError("M06_M08_DRIFT_ACCEPTED")
            except ValueError as exc:
                require(str(exc)=="CONSOLIDATED_EXACT_BASELINE_HOLD","M06_M08_WRONG_DRIFT_HOLD")
            put(root,n,raw,altered)
            require(snapshot()==original,"M06_M08_DRIFT_RESTORE_HOLD")
        elif consolidated:
            require(len(entries)==13 and len(changes)==11,"CONSOLIDATED_WRITE_COUNT_HOLD")
            diag=consolidated_diagnosis(scope,entries,pins,root)
            require(diag["ready"]==13,"CONSOLIDATED_DIAGNOSIS_BASELINE_HOLD")
            historical=[x for x in entries if x.get("historical_predecessor")]
            require(len(historical)==2,"HISTORICAL_FIXTURE_SCOPE_HOLD")
            for h in historical:
                n=h["path"]; raw=before[n]
                require(historical_match(h,raw),"HISTORICAL_FIXTURE_BASELINE_HOLD")
                altered=raw.replace(b"\r\n",b"\n")
                require(altered!=raw and not historical_match(h,altered),"HISTORICAL_RAW_VARIANT_HOLD")
                put(root,n,altered,raw)
                try:
                    plan(scope,entries,pins,root)
                    raise AssertionError("HISTORICAL_RAW_DRIFT_ACCEPTED")
                except ValueError as exc:
                    require(str(exc)=="CONSOLIDATED_EXACT_BASELINE_HOLD","WRONG_HISTORICAL_DRIFT_HOLD")
                put(root,n,raw,altered)
            require(snapshot()==original,"HISTORICAL_FIXTURE_RESTORE_HOLD")
            e=next(x for x in entries if x["path"] not in SECURITY and b"\n" in before[x["path"]] and b"\r\n" not in before[x["path"]])
            n=e["path"]; raw=before[n]; crlf=raw.replace(b"\n",b"\r\n")
            put(root,n,crlf,raw)
            diag=consolidated_diagnosis(scope,entries,pins,root)
            row=next(x for x in diag["entries"] if x["path"]==n)
            require(diag["ready"]==12 and row["state"]=="NORMALIZED_GIT_MATCH_RAW_REVIEW_REQUIRED" and row["observed_sha256"]==sha(crlf),"CONSOLIDATED_CRLF_DIAGNOSIS_HOLD")
            put(root,n,raw,crlf)
            require(snapshot()==original,"CONSOLIDATED_DIAGNOSIS_RESTORE_HOLD")
            name=changes[0]
            exact=before[name]
            altered=exact+b"\n"
            put(root,name,altered,exact)
            try:
                plan(scope,entries,pins,root)
                raise AssertionError("CONSOLIDATED_DRIFT_ACCEPTED")
            except ValueError as exc:
                require(str(exc)=="CONSOLIDATED_EXACT_BASELINE_HOLD","WRONG_CONSOLIDATED_DRIFT_HOLD")
            put(root,name,exact,altered)
            require(snapshot()==original,"CONSOLIDATED_DRIFT_RESTORE_HOLD")
        if owner_successor:
            require(len(changes)==24,"OWNER_OBSERVED_WRITE_COUNT_HOLD")
            html="laravel/public/development-case-r85.html"
            exact=before[html];altered=exact.replace(b"\r\n",b"\n")
            require(exact!=altered,"HISTORICAL_CRLF_FIXTURE_HOLD")
            put(root,html,altered,exact)
            try:
                plan(scope,entries,pins,root)
                raise AssertionError("RAW_DRIFT_ACCEPTED")
            except ValueError as exc:
                require(str(exc)=="OWNER_OBSERVATION_DRIFT_HOLD","WRONG_RAW_DRIFT_HOLD")
            put(root,html,exact,altered)
            require(snapshot()==original,"RAW_DRIFT_FIXTURE_RESTORE_HOLD")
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
    parser.add_argument("--runtime-check",action="store_true")
    parser.add_argument("--diagnose-baseline",action="store_true",help="Read-only consolidated scope fingerprint report")
    parser.add_argument("--owner-successor",action="store_true",
                        help="Explicitly select reconciled 27-path owner receipt, never launcher helper")
    parser.add_argument("--consolidated-successor",action="store_true",help="Frozen 13-path successor; live exact baseline checks required")
    parser.add_argument("--recovery",type=Path)
    action=parser.add_mutually_exclusive_group()
    action.add_argument("--apply",action="store_true")
    action.add_argument("--rollback",action="store_true")
    parser.add_argument("--authorize",default="")
    parser.add_argument("--m03-m04-successor",action="store_true",help="Frozen 21-path successor; exact baseline and explicit authorization required")
    parser.add_argument("--m06-m08-successor",action="store_true",help="Frozen six-path successor, four source writes; exact baseline and explicit authorization required")
    args=parser.parse_args()
    if args.m03_m04_successor or args.m06_m08_successor:
        require(not args.owner_successor and not args.consolidated_successor and not (args.m03_m04_successor and args.m06_m08_successor),"SUCCESSOR_MODE_HOLD")
        args.consolidated_successor="m06-m08" if args.m06_m08_successor else "m03-m04"
    require(not (args.owner_successor and args.consolidated_successor),"SUCCESSOR_MODE_HOLD")
    repo=Path(__file__).resolve().parent.parent
    if args.self_test:
        require(args.owner_root is None and not args.apply and not args.rollback, "FIXTURE_OWNER_SCOPE_HOLD")
        self_test(repo,args.expected_head,args.owner_successor,args.consolidated_successor)
        return
    root=args.owner_root
    require(root is not None,"OWNER_ROOT_REQUIRED")
    require(root.is_absolute() and parity.checked_path(root) is not None and root.is_dir()
            and disjoint(root,repo), "OWNER_ROOT_HOLD")
    require(parity.checked_path(root,"laravel/artisan") is not None,"OWNER_LARAVEL_ROOT_HOLD")
    scope,entries,pins=parity.inspect_candidate(repo,args.expected_head,owner_successor=args.owner_successor, consolidated=args.consolidated_successor)
    if args.owner_successor or args.consolidated_successor:
        require(os.name=="nt" and os.path.normcase(str(root))==os.path.normcase(scope["owner_root"]),
                "OWNER_OBSERVED_ROOT_HOLD")
    if args.diagnose_baseline:
        require(args.consolidated_successor and not args.apply and not args.rollback and not args.runtime_check,"DIAGNOSIS_READ_ONLY_HOLD")
        print(json.dumps(consolidated_diagnosis(scope,entries,pins,root),indent=2))
        return
    if args.runtime_check:
        require(not args.apply and not args.rollback,"RUNTIME_CHECK_READ_ONLY")
        status=runtime_status(root)
        print(json.dumps(status,indent=2))
        if status["state"]!="RUNTIME_STOPPED":
            sys.exit(3)
        return
    if not args.apply and not args.rollback:
        _,changes=plan(scope,entries,pins,root)
        print(json.dumps({"state":"SOURCE_PLAN_READY_READ_ONLY","source_writes":len(changes),
                          "runtime_mutation":"NONE","archive_activation":"SEPARATE_EXISTING_CONFIGURATION"}))
        return
    recovery=args.recovery
    token=("PI_M06_M08_SOURCE_CUTOVER" if args.m06_m08_successor else
           "PI_M03_M04_SOURCE_CUTOVER" if args.m03_m04_successor else
           "PI_DOCUMENT_SUCCESSOR_SOURCE_CUTOVER" if args.owner_successor or args.consolidated_successor else "PI_DOCUMENT_SOURCE_CUTOVER")
    require(args.authorize==token and recovery is not None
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
