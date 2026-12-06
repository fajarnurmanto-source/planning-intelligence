"""M02-M05 owner acceptance: local configuration and scoped receipt checking.
Never starts/stops services, changes accounts, imports a new engine, or enables
automatic workers. No credentials or document content emitted in the receipt.
"""
import argparse
import base64
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

HERE=Path(__file__).resolve().parent
REPO=HERE.parent
spec=importlib.util.spec_from_file_location("cutover",HERE/"pi-document-owner-cutover.py")
cutover=importlib.util.module_from_spec(spec)
spec.loader.exec_module(cutover)
parity=cutover.parity
require=parity.require
KEYS={
    "PI_DOCUMENT_EVIDENCE_ENABLED":"true",
    "PI_DOCUMENT_EVIDENCE_ARCHIVE_QUOTA_BYTES":"42949672960",
    "PI_DOCUMENT_EVIDENCE_BACKUP_QUOTA_BYTES":"42949672960",
    "PI_DOCUMENT_EVIDENCE_WARNING_PERCENT":"80",
}
GOLD="qualification/dlh-planning-20261206/native-raster-qualification-observation.json"
ARCHIVE="qualification/dlh-planning-20261206/native-table-archive-observation.json"

def digest(b):
    return hashlib.sha256(b).hexdigest().upper()

def prepare(raw):
    # Byte-preserving for every unrelated line, including CRLF and BOM.
    require(len(raw)<1024*1024 and b"\x00" not in raw,"ENV_ENCODING_HOLD")
    raw.decode("utf-8-sig","strict")
    newline=b"\r\n" if b"\r\n" in raw else b"\n"
    out=raw
    for key,default in KEYS.items():
        k=key.encode()
        pattern=rb"(?m)^([ \t]*(?:export[ \t]+)?"+k+rb"[ \t]*=[ \t]*)([^\r\n]*)"
        hits=list(re.finditer(pattern,out))
        require(len(hits)<=1,"ENV_DUPLICATE_SETTING_HOLD")
        if not hits:
            if out and not out.endswith(b"\n"):
                out+=newline
            out+=k+b"="+default.encode()+newline
            continue
        m=hits[0]
        # Existing policy values are preserved, except the explicit enable switch.
        value=m.group(2).strip()
        if key=="PI_DOCUMENT_EVIDENCE_ENABLED":
            require(value in (b"true",b"false",b"(true)",b"(false)"),"ENV_ENABLE_COMPLEX_VALUE_HOLD")
            if value!=b"true":
                out=out[:m.start(2)]+b"true"+out[m.end(2):]
    return out

def validate_values(values):
    require(values.get("PI_DOCUMENT_EVIDENCE_ENABLED")=="true","ENV_ENABLE_HOLD")
    for key in list(KEYS)[1:]:
        v=values.get(key)
        require(isinstance(v,str) and re.fullmatch(r"[1-9][0-9]{0,18}",v) is not None
                and int(v)<=9223372036854775807,"ENV_CAPACITY_HOLD")
    require(int(values["PI_DOCUMENT_EVIDENCE_WARNING_PERCENT"])<=99,"ENV_WARNING_HOLD")

def verify_dotenv(php,root,old,new):
    # Reuse installed Laravel dotenv parser; do not boot Laravel or read DB.
    payload=json.dumps([base64.b64encode(x).decode() for x in (old,new)]).encode()
    code=r'''require $argv[1]; $p=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
$a=\Dotenv\Dotenv::parse(base64_decode($p[0],true));$b=\Dotenv\Dotenv::parse(base64_decode($p[1],true));
$keys=["PI_DOCUMENT_EVIDENCE_ENABLED","PI_DOCUMENT_EVIDENCE_ARCHIVE_QUOTA_BYTES","PI_DOCUMENT_EVIDENCE_BACKUP_QUOTA_BYTES","PI_DOCUMENT_EVIDENCE_WARNING_PERCENT"];
$values=[];foreach($keys as $k){$values[$k]=$b[$k]??null;unset($a[$k],$b[$k]);}
ksort($a);ksort($b);if($a!==$b)exit(3);echo json_encode($values,JSON_THROW_ON_ERROR);'''
    proc=subprocess.run([str(php),"-r",code,str(root/"laravel/vendor/autoload.php")],
                        input=payload,capture_output=True,timeout=30)
    require(proc.returncode==0,"ENV_DOTENV_PARSE_OR_UNRELATED_DRIFT_HOLD")
    values=json.loads(proc.stdout)
    validate_values(values)
    return values

def activate(root,recovery,head,php):
    cutover.stopped(root)
    scope,entries,pins=parity.inspect_candidate(REPO,head)
    require(not cutover.plan(scope,entries,pins,root)[1],"SOURCE_CUTOVER_REQUIRED")
    require(parity.checked_path(recovery,"committed.json") is not None,"CUTOVER_RECEIPT_REQUIRED")
    txn=json.loads(parity.read_safe(recovery,"transaction.json"))
    require(txn["head"]==head and txn["owner_root"]==str(root),"CUTOVER_RECEIPT_BINDING_HOLD")
    env=root/"laravel/.env"
    require(parity.checked_path(root,"laravel/.env") is not None,"ENV_PATH_HOLD")
    require(not any(key in os.environ for key in KEYS),"ENV_PROCESS_OVERRIDE_HOLD")
    old=env.read_bytes()
    new=prepare(old)
    values=verify_dotenv(php,root,old,new)
    receipt=recovery/"archive-config.json"
    if receipt.exists():
        prior=json.loads(parity.read_safe(recovery,"archive-config.json"))
        require(prior["after_sha256"]==digest(old) and old==new,"CONFIG_RECEIPT_DRIFT_HOLD")
        return prior
    require(cutover.protected(root)==txn["protected"],"PROTECTED_DRIFT_HOLD")
    if old!=new:
        # .NET ReplaceFile preserves destination security metadata; failure is
        # a HOLD. Backup contains the original secret-bearing .env, so keep
        # recovery private, never upload or print it.
        backup=recovery/"owner-env-before"
        require(parity.checked_path(recovery,"owner-env-before") is None,"ENV_BACKUP_EXISTS_HOLD")
        fd, pending=tempfile.mkstemp(prefix=".pi-archive-config-",dir=env.parent)
        try:
            with os.fdopen(fd,"wb") as f:
                f.write(new);f.flush();os.fsync(f.fileno())
            cutover.stopped(root)
            require(env.read_bytes()==old,"ENV_PREWRITE_DRIFT_HOLD")
            code="[System.IO.File]::Replace($env:PI_PENDING,$env:PI_TARGET,$env:PI_BACKUP,$false)"
            p=subprocess.run(["powershell.exe","-NoProfile","-NonInteractive","-Command",
                              "$ErrorActionPreference='Stop';"+code],
                             env=dict(os.environ,PI_PENDING=pending,PI_TARGET=str(env),PI_BACKUP=str(backup)),
                             capture_output=True,timeout=30)
            require(p.returncode==0,"ENV_REPLACE_HOLD")
            require(env.read_bytes()==new and backup.read_bytes()==old,"ENV_REPLACE_VERIFICATION_HOLD")
        finally:
            if os.path.exists(pending):
                os.unlink(pending)
    now=cutover.protected(root)
    require(all(now[k]==v for k,v in txn["protected"].items() if k!="laravel/.env"),
            "PROTECTED_NON_ENV_DRIFT_HOLD")
    result={"state":"ARCHIVE_LOCAL_CONFIG_READY_RESTART_REQUIRED","changed":old!=new,
            "after_sha256":digest(new),"policy":values,"optional_workers":"UNCHANGED",
            "runtime_acceptance":"NOT_RUN"}
    cutover.record(receipt,result)
    return result

def verify_receipt(receipt,original,gold,archive):
    """Checks actual saved HTTP replay JSON and original download, not an
    independent proof of who ran the HTTP request or of universal accuracy."""
    r=receipt
    g=gold["replay"]["receipt"]
    a=archive["actual"]["receipt"]
    require(r["schema"]=="PI_DOCUMENT_ARCHIVE_RECEIPT_V1" and r["state"]=="REPLAY_MATCH"
            and r["extraction_scope"]=="PDF_NATIVE_TABLES" and r["format"]=="pdf"
            and r["source_sha256"]==g["source_sha256"]==a["source_sha256"]
            and digest(original)==g["source_sha256"],"M02_M05_SOURCE_OR_REPLAY_HOLD")
    require(r["numeric_admission"]==0 and r["production_admission"]=="DENIED"
            and r["minimum_retention_days"]==365
            and r["deletion"]=="NOT_IMPLEMENTED_NO_AUTOMATIC_PURGE"
            and re.fullmatch(r"[A-F0-9]{64}",r["bundle_id"]) is not None,"M05_GATES_HOLD")
    require(r["fragment_count"]>0 and r["catalogue"]["source_sha256"]==g["source_sha256"]
            and r["catalogue"]["fragment_count"]==r["fragment_count"],"M02_CATALOGUE_HOLD")
    require(r["source_policy"]["classification"]=="PUBLIC_OFFICIAL_INTERNAL_USE"
            and r["source_policy"]["physical_pages"]==124,"M02_SOURCE_POLICY_HOLD")
    t=r["native_tables"]
    require(t["selected_pages"]==[101] and len(t["views"])==1,"M03_PAGE_SCOPE_HOLD")
    v=t["views"][0]
    require(v["page"]==101 and v["state"]=="RETAINED_OBSERVATION_REPLAY_MATCH","M03_RETAINED_VIEW_HOLD")
    d=v["result"]
    require(d["source_sha256"]==g["source_sha256"] and d["page"]==101
            and all(d[k]==g["grid"][k] for k in ("rows","columns","physical_cells")),
            "M03_GRID_HOLD")
    fields=("code","year","role","unit_raw","raw","indicator_raw","anchor_row","value_row","column")
    def tuples(rows):
        return sorted(tuple(row[k] for k in fields) for row in rows)
    actual=d["semantic"]["relations"]
    expected=g["relations"]
    require(len(actual)==len(expected)==15 and tuples(actual)==tuples(expected)
            and all(row["numeric_value"] is None for row in actual),"M04_LITERAL_RELATION_HOLD")
    require(d["numeric_admission"]==0 and d["production_admission"]=="DENIED","M04_ADMISSION_HOLD")
    return {"state":"SELECTED_M02_M05_RECEIPT_MATCH","bundle_id":r["bundle_id"],
            "source_sha256":r["source_sha256"],"fragments":r["fragment_count"],
            "M02":"SELECTED_NATIVE_CATALOGUE_AND_FRESH_REPLAY_MATCH",
            "M03":"PAGE_101_GRID_12x15_143_CELLS_MATCH",
            "M04":"15_OF_15_SELECTED_LITERAL_RELATIONS_MATCH",
            "M05":"ORIGINAL_HASH_AND_REPLAY_MATCH","numeric_admission":0,
            "legal_harmonization":"NOT_ASSESSED","production_admission":"DENIED",
            "owner_http_origin":"OWNER_SUPPLIED_RECEIPT_REQUIRES_CONTEXT",
            "scope":"ONE_REPRESENTATIVE_DOCUMENT_NOT_UNIVERSAL_ACCURACY"}

def self_test():
    import copy
    import shutil
    # Fixture tests verify the checker; they are never owner acceptance.
    old=b'APP_KEY=synthetic-only\r\nAPP_DEBUG=false\r\nPI_DOCUMENT_EVIDENCE_ENABLED=false\r\nPI_DOCUMENT_EVIDENCE_ARCHIVE_QUOTA_BYTES=123456\r\n'
    new=prepare(old)
    require(b"APP_KEY=synthetic-only\r\nAPP_DEBUG=false\r\n" in new
            and b"PI_DOCUMENT_EVIDENCE_ARCHIVE_QUOTA_BYTES=123456\r\n" in new
            and prepare(new)==new,"FIXTURE_ENV_PRESERVATION_HOLD")
    php=shutil.which("php")
    require(php is not None,"FIXTURE_PHP_REQUIRED")
    values=verify_dotenv(php,REPO,old,new)
    require(values["PI_DOCUMENT_EVIDENCE_ARCHIVE_QUOTA_BYTES"]=="123456","FIXTURE_CAPACITY_HOLD")
    try:
        verify_dotenv(php,REPO,old,new.replace(b"APP_DEBUG=false",b"APP_DEBUG=true"))
        raise AssertionError("UNRELATED_DRIFT_NOT_HELD")
    except ValueError as exc:
        require(str(exc)=="ENV_DOTENV_PARSE_OR_UNRELATED_DRIFT_HOLD","FIXTURE_DRIFT_REASON_HOLD")
    try:
        prepare(old+b"PI_DOCUMENT_EVIDENCE_ENABLED=true\r\n")
        raise AssertionError("DUPLICATE_NOT_HELD")
    except ValueError as exc:
        require(str(exc)=="ENV_DUPLICATE_SETTING_HOLD","FIXTURE_DUPLICATE_REASON_HOLD")
    gold=json.loads((REPO/GOLD).read_bytes())
    archive=json.loads((REPO/ARCHIVE).read_bytes())
    raw=b"synthetic checker input, not a PDF"
    h=digest(raw)
    g=gold["replay"]["receipt"];g["source_sha256"]=h
    archive["actual"]["receipt"]["source_sha256"]=h
    fixture={"schema":"PI_DOCUMENT_ARCHIVE_RECEIPT_V1","state":"REPLAY_MATCH",
             "extraction_scope":"PDF_NATIVE_TABLES","format":"pdf","source_sha256":h,
             "numeric_admission":0,"production_admission":"DENIED","minimum_retention_days":365,
             "deletion":"NOT_IMPLEMENTED_NO_AUTOMATIC_PURGE","bundle_id":"A"*64,"fragment_count":1,
             "catalogue":{"source_sha256":h,"fragment_count":1},
             "source_policy":{"classification":"PUBLIC_OFFICIAL_INTERNAL_USE","physical_pages":124},
             "native_tables":{"selected_pages":[101],"views":[{"page":101,
              "state":"RETAINED_OBSERVATION_REPLAY_MATCH","result":{"source_sha256":h,"page":101,
              **g["grid"],"semantic":{"relations":g["relations"]},"numeric_admission":0,"production_admission":"DENIED"}}]}}
    require(verify_receipt(fixture,raw,gold,archive)["state"]=="SELECTED_M02_M05_RECEIPT_MATCH",
            "FIXTURE_RECEIPT_HOLD")
    for kind in ("source","grid","semantic","replay","admission"):
        bad=copy.deepcopy(fixture);data=raw
        if kind=="source":data+=b"changed"
        if kind=="grid":bad["native_tables"]["views"][0]["result"]["rows"]+=1
        if kind=="semantic":bad["native_tables"]["views"][0]["result"]["semantic"]["relations"][0]["raw"]="999"
        if kind=="replay":bad["state"]="INTEGRITY_VERIFIED"
        if kind=="admission":bad["numeric_admission"]=1
        try:
            verify_receipt(bad,data,gold,archive)
            raise AssertionError("INVALID_RECEIPT_NOT_HELD")
        except ValueError:
            pass
    print("PI_M02_M05_ACCEPTANCE_HELPER_FIXTURE=PASS; OWNER_RUNTIME=NOT_ACCESSED")

def main():
    p=argparse.ArgumentParser(description=__doc__)
    actions=p.add_subparsers(dest="action",required=True)
    actions.add_parser("self-test")
    config=actions.add_parser("activate")
    config.add_argument("--owner-root",required=True,type=Path)
    config.add_argument("--recovery",required=True,type=Path)
    config.add_argument("--expected-head",required=True)
    config.add_argument("--php",required=True,type=Path)
    config.add_argument("--authorize",required=True)
    verify=actions.add_parser("verify")
    verify.add_argument("--receipt",required=True,type=Path)
    verify.add_argument("--original",required=True,type=Path)
    args=p.parse_args()
    if args.action=="self-test":
        self_test()
        return
    if args.action=="activate":
        require(args.authorize=="PI_LOCAL_ARCHIVE_ACTIVATION","EXPLICIT_CONFIG_AUTHORIZATION_REQUIRED")
        root,recovery=args.owner_root,args.recovery
        require(root.is_absolute() and recovery.is_absolute() and cutover.disjoint(root,REPO)
                and cutover.disjoint(recovery,root) and cutover.disjoint(recovery,REPO)
                and parity.checked_path(root) is not None and parity.checked_path(recovery) is not None
                and args.php.is_absolute() and args.php.is_file(),"PATH_SCOPE_HOLD")
        result=activate(root,recovery,args.expected_head,args.php)
    else:
        require(args.receipt.stat().st_size<=64*1024*1024 and args.original.stat().st_size<=20*1024*1024,
                "RECEIPT_FILE_LIMIT_HOLD")
        result=verify_receipt(json.loads(args.receipt.read_bytes()),args.original.read_bytes(),
                              json.loads((REPO/GOLD).read_bytes()),json.loads((REPO/ARCHIVE).read_bytes()))
    print(json.dumps(result,indent=2))

if __name__=="__main__":
    try:
        main()
    except Exception as exc:
        reason=str(exc)
        print(json.dumps({"state":"M02_M05_ACCEPTANCE_HOLD",
                          "reason":reason if re.fullmatch(r"[A-Z0-9_]+",reason) else "INPUT_OR_RUNTIME_HOLD"}))
        sys.exit(2)
