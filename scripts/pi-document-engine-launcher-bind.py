"""Guarded successor of the existing R74 launcher, not a second launcher.
Only the already observed helper and hidden CMD are replaced. Never stop a
process, change Laravel source, DB, .env, APP_KEY, archives, or old Python.
"""
import argparse, hashlib, json, os, re, uuid, tempfile
from pathlib import Path

BASE=Path(r"D:\Research\PlanningIntelligence")
LAUNCHER=BASE/"PI_UNIFIED_LAUNCHER_R74_20261111"
APP=BASE/"planning-intelligence-v0.0-starter"/"planning-intelligence-v0.0"/"laravel"
SOURCE=Path(__file__).with_name("pi-r74-ensure-runtime.ps1")
EXPECTED={
    "BUKA-PI-HIDDEN.vbs":"9fc0bf471e184d51d074d41661a27d54df077ad783b8616ce05bee55946186f2",
    "BUKA-PI-LARAVEL-HIDDEN.cmd":"4dabaac3f060185771fcc64e5bc92363bd34aef4af5a0cb52d8183b472cb93b1",
    "BUKA-PI-LARAVEL.cmd":"5fa8292f071daa8b0a43ded7172b3b4efb5edfab34066016a43feeae8e0a7a56",
    "PI-R74-RUNTIME.ps1":"8b97d42b84bfe759c63ba8ce707572516529b9fd614e3b2c4ac9faca5015c7f9",
}
HELPER="PI-R74-RUNTIME.ps1"
CMD="BUKA-PI-LARAVEL-HIDDEN.cmd"

def require(ok,reason):
    if not ok: raise RuntimeError(reason)
def digest(data): return hashlib.sha256(data).hexdigest()
# Exact LF and CRLF bytes of canonical Git blob c84e6bff030516724b80c21e80dcbf4fdadc1915.
# This is a closed two-hash equivalence class, not arbitrary normalization.
ADAPTER_EQUIVALENT=frozenset(("54e4bb5667ada3945ba1a739a278703ee991fd1152243378b635d1be00b2a0d4","f6bce141dce3938930d2c9546f642239e48ac7ba28a3e029af59b5a42185e697"))
def adapter_binding(qualified,installed):
    if qualified==installed and re.fullmatch(r"[a-f0-9]{64}",qualified):return "EXACT_BYTES"
    if {qualified,installed}==ADAPTER_EQUIVALENT:return "CANONICAL_LINE_ENDING_PAIR"
    raise RuntimeError("OWNER_ADAPTER_HASH_HOLD qualified="+str(qualified)+" installed="+str(installed))
def safe(p):
    for q in [*reversed(p.parents),p]:
        if q.exists() or q.is_symlink():
            st=q.lstat()
            require(not q.is_symlink() and not getattr(st,"st_file_attributes",0)&0x400,"REPARSE_HOLD")
def read(p):
    safe(p)
    require(p.is_file(),"FILE_MISSING")
    return p.read_bytes()
def write_exclusive(p,data):
    with p.open("xb") as f:
        f.write(data);f.flush();os.fsync(f.fileno())
def replace(p,data,old_hash):
    require(digest(read(p))==old_hash,"PREWRITE_DRIFT_HOLD")
    t=p.with_name(p.name+".candidate-"+uuid.uuid4().hex)
    try:
        write_exclusive(t,data)
        require(digest(read(p))==old_hash,"PREWRITE_DRIFT_HOLD")
        os.replace(t,p)
        require(digest(read(p))==digest(data),"POSTWRITE_HASH_HOLD")
    finally:
        if t.exists():t.unlink()
def patch_cmd(raw,engine):
    # Preserve every byte apart from the single existing Ensure invocation.
    require(not any(c in str(engine) for c in ('"','%','!','\r','\n','&','|','<','>')),"ENGINE_CMD_PATH_HOLD")
    lines=raw.splitlines(keepends=True)
    hits=[i for i,line in enumerate(lines) if b"-Mode Ensure" in line and b"%PI_RUNTIME%" in line and b"powershell" in line.lower()]
    require(len(hits)==1 and lines[hits[0]].count(b"-Mode Ensure")==1,"ORIGINAL_CMD_CHAIN_HOLD")
    line=lines[hits[0]]
    require(b"-EnableDocumentWorker" not in line and b"-IsolatedEngineRoot" not in line,"CMD_ALREADY_BOUND_OR_DRIFT")
    flags=(' -EnableDocumentWorker -EnableSegmentedArchive -IsolatedEngineRoot "'+str(engine)+'"').encode("ascii")
    lines[hits[0]]=line.replace(b"-Mode Ensure",b"-Mode Ensure"+flags,1)
    return b"".join(lines)
def transact(launcher,engine,source,expected,apply=False,inject=False):
    safe(launcher)
    originals={n:read(launcher/n) for n in expected}
    require(all(digest(originals[n])==h for n,h in expected.items()),"ORIGINAL_LAUNCHER_HASH_DRIFT")
    require(CMD.encode("ascii") in originals["BUKA-PI-HIDDEN.vbs"],"VBS_CHAIN_HOLD")
    require(CMD.encode("ascii") in originals["BUKA-PI-LARAVEL.cmd"],"VISIBLE_CMD_CHAIN_HOLD")
    targets={HELPER:source,CMD:patch_cmd(originals[CMD],engine)}
    plan={"state":"LAUNCHER_PLAN_READY_READ_ONLY","source_writes":2,"unchanged_entries":["BUKA-PI-HIDDEN.vbs","BUKA-PI-LARAVEL.cmd"],
          "engine_root":str(engine),"before":expected,"after":{n:digest(b) for n,b in targets.items()},"runtime_mutation":"NONE"}
    if not apply:return plan
    recovery=launcher/("PI_ENGINE_LAUNCHER_RECOVERY_"+uuid.uuid4().hex)
    recovery.mkdir()
    for n,b in originals.items():write_exclusive(recovery/n,b)
    write_exclusive(recovery/"plan.json",json.dumps(plan,indent=2).encode("utf8"))
    changed=[]
    try:
        # Old CMD still works during helper replacement; hidden CMD is last.
        for n in (HELPER,CMD):
            require(all(digest(read(launcher/x))==(digest(targets[x]) if x in changed else expected[x]) for x in expected),"LAUNCHER_TRANSACTION_DRIFT")
            replace(launcher/n,targets[n],expected[n])
            changed.append(n)
            if inject and n==HELPER:raise RuntimeError("FIXTURE_INJECTED")
        require(all(digest(read(launcher/n))==(digest(targets[n]) if n in targets else expected[n]) for n in expected),"FINAL_PARITY_HOLD")
        result=dict(plan,state="LAUNCHER_APPLIED_PENDING_OWNER_RESTART",recovery=str(recovery))
        write_exclusive(recovery/"result.json",json.dumps(result,indent=2).encode("utf8"))
        return result
    except Exception:
        for n in (CMD,HELPER):
            actual=digest(read(launcher/n))
            if actual==digest(targets[n]):replace(launcher/n,originals[n],actual)
            elif actual!=expected[n]:raise RuntimeError("ROLLBACK_UNKNOWN_DRIFT_HOLD")
        require(all(digest(read(launcher/n))==h for n,h in expected.items()),"ROLLBACK_PARITY_HOLD")
        write_exclusive(recovery/"rollback.json",b'{"state":"ROLLBACK_EXACT_ORIGINALS"}')
        raise
def owner(engine,apply):
    require(os.name=="nt","WINDOWS_REQUIRED")
    safe(engine)
    engine=engine.resolve(strict=True)
    require(engine.parent==BASE.resolve(strict=True) and re.fullmatch(r"PI_DOCUMENT_ENGINE_20261209_[a-f0-9]{32}",engine.name),"ENGINE_ROOT_SCOPE_HOLD")
    receipt=json.loads(read(engine/"model-qualification-receipt.json"))
    python=engine/"venv"/"Scripts"/"python.exe"
    require(receipt.get("state")=="LOCAL_PUBLIC_MODEL_QUALIFICATION_PASS","QUALIFICATION_STATE_HOLD")
    require(Path(receipt["root"])==engine and Path(receipt["python"])==python,"QUALIFICATION_PATH_HOLD")
    require(receipt["python_sha256"]==digest(read(python)),"QUALIFICATION_PYTHON_HASH_HOLD")
    require(receipt["provision_receipt_sha256"]==digest(read(engine/"provision-receipt.json")),"QUALIFICATION_PROVISION_HASH_HOLD")
    require(receipt["docling_hf_offline_replay"]=="PASS" and receipt["mineru_model_source"]=="local"
            and receipt["small_backend"]=="onnx" and receipt["vlm_engine"]=="llama-cpp","QUALIFICATION_MODEL_SETTINGS_HOLD")
    installed=digest(read(APP/"scripts"/"pi-unified-pdf.py"))
    binding=adapter_binding(receipt["adapter_sha256"],installed)
    print("PI_OWNER_ADAPTER_BINDING="+binding,flush=True)
    print("PI_OWNER_ADAPTER_SHA256="+installed,flush=True)
    for p in (APP/"artisan",APP/"vendor"/"autoload.php",APP/"public"/"regulatory-genealogy-r74.js",APP/".env"): 
        safe(p);require(p.is_file(),"ORIGINAL_APP_MISSING")
    return transact(LAUNCHER,engine,read(SOURCE),EXPECTED,apply)
def self_test():
    # Real canonical adapter bytes, both checkout representations; reject edits.
    adapter=read(SOURCE.parent.parent/"laravel"/"scripts"/"pi-unified-pdf.py")
    lf=adapter.replace(b"\r\n",b"\n");crlf=lf.replace(b"\n",b"\r\n")
    require({digest(lf),digest(crlf)}==ADAPTER_EQUIVALENT,"CANONICAL_ADAPTER_PAIR_FIXTURE_HOLD")
    require(adapter_binding(digest(crlf),digest(lf))=="CANONICAL_LINE_ENDING_PAIR","PAIR_FIXTURE_HOLD")
    require(adapter_binding(digest(lf),digest(crlf))=="CANONICAL_LINE_ENDING_PAIR","REVERSE_PAIR_FIXTURE_HOLD")
    require(adapter_binding(digest(lf),digest(lf))=="EXACT_BYTES","EXACT_FIXTURE_HOLD")
    try:adapter_binding(digest(lf),digest(lf+b"#changed\n"))
    except RuntimeError as e:require(str(e).startswith("OWNER_ADAPTER_HASH_HOLD"),"PAIR_NEGATIVE_FIXTURE_HOLD")
    else:raise RuntimeError("ADAPTER_DRIFT_ACCEPTED")
    with tempfile.TemporaryDirectory() as tmp:
        p=Path(tmp); engine=p/"engine"; original={
            HELPER:b"old helper\r\n",CMD:b'@echo off\r\npowershell.exe -File "%PI_RUNTIME%" -Mode Ensure >log\r\n',
            "BUKA-PI-HIDDEN.vbs":b"BUKA-PI-LARAVEL-HIDDEN.cmd",
            "BUKA-PI-LARAVEL.cmd":b"call BUKA-PI-LARAVEL-HIDDEN.cmd\r\n"}
        for n,b in original.items():write_exclusive(p/n,b)
        expected={n:digest(b) for n,b in original.items()}; source=b"new helper\n"
        require(transact(p,engine,source,expected)["source_writes"]==2,"PLAN_HOLD")
        require(all(read(p/n)==b for n,b in original.items()),"PLAN_MUTATED")
        try:transact(p,engine,source,expected,True,True)
        except RuntimeError as e:require(str(e)=="FIXTURE_INJECTED","UNEXPECTED_FAILURE")
        else:raise RuntimeError("INJECTION_MISSING")
        require(all(read(p/n)==b for n,b in original.items()),"FIXTURE_ROLLBACK_HOLD")
        result=transact(p,engine,source,expected,True)
        require(result["state"]=="LAUNCHER_APPLIED_PENDING_OWNER_RESTART" and read(p/HELPER)==source
                and b"-EnableDocumentWorker -EnableSegmentedArchive -IsolatedEngineRoot" in read(p/CMD),"APPLY_HOLD")
        require(all(read(p/n)==original[n] for n in expected if n not in (CMD,HELPER)),"UNCHANGED_ENTRY_HOLD")
        try:transact(p,engine,source,expected,True)
        except RuntimeError as e:require(str(e)=="ORIGINAL_LAUNCHER_HASH_DRIFT","DRIFT_CLASS_HOLD")
        else:raise RuntimeError("DRIFT_NOT_REJECTED")
    return {"state":"LAUNCHER_TRANSACTION_FIXTURE_PASS","owner_mutation":False}
def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument("--engine-root",type=Path);p.add_argument("--apply",action="store_true");p.add_argument("--self-test",action="store_true");a=p.parse_args()
    require(a.self_test != bool(a.engine_root),"SELECT_ONE_MODE")
    require(not (a.self_test and a.apply),"SELF_TEST_APPLY_HOLD")
    print(json.dumps(self_test() if a.self_test else owner(a.engine_root,a.apply),indent=2))
if __name__=="__main__":main()
