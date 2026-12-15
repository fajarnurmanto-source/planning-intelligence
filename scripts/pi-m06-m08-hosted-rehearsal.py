"""Hosted-only exact four-file successor rehearsal. No owner access or deployment."""
import hashlib,importlib.util,json,os,tempfile
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]
MANIFEST="qualification/m06-m08-successor-20261215/source-scope-ministry-candidate.json"
spec=importlib.util.spec_from_file_location("cutover",ROOT/"scripts/pi-document-owner-cutover.py")
cutover=importlib.util.module_from_spec(spec)
spec.loader.exec_module(cutover)
parity=cutover.parity
require=cutover.require
PRODUCT={
 "laravel/app/Services/Pi/Development/UnifiedWorkspaceEvidence.php",
 "laravel/app/Services/Pi/Taxonomy/AffairFirstNomenclature.php",
 "laravel/public/unified-workspace-evidence.js",
 "laravel/resources/pi/affairs-nomenclature-seed-r87.json",
}
SECURITY={"laravel/composer.json","laravel/composer.lock"}

def main():
    require(os.environ.get("GITHUB_ACTIONS")=="true","CI_ONLY_HOLD")
    temp=Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    require(temp!=ROOT and temp not in ROOT.parents and ROOT not in temp.parents,"RUNNER_ROOT_HOLD")
    manifest=json.loads((ROOT/MANIFEST).read_text(encoding="utf8"))
    require(manifest["schema"]=="PI_M06_M08_SUCCESSOR_SCOPE_CANDIDATE_V1"
        and manifest["state"]=="SOURCE_SCOPE_CANDIDATE_NOT_DEPLOYABLE"
        and manifest["deployment"]=="NOT_AUTHORIZED" and manifest["numeric_admission"]==0
        and manifest["production_admission"]=="DENIED","MANIFEST_SCOPE_HOLD")
    base,source=manifest["baseline_reference"],manifest["source_candidate"]
    require(base=="3dd77b4703f785a1c0b836bc9cc9dc644f8788ba"
        and source=="7fb7936b1af6df199041e0a4d00f0e1fbe5a2d3d","FROZEN_REF_HOLD")
    head=parity.git(ROOT,"rev-parse","HEAD").decode().strip()
    require(parity.git(ROOT,"merge-base",base,source).decode().strip()==base
        and parity.git(ROOT,"merge-base",source,head).decode().strip()==source,"ANCESTRY_HOLD")
    paths=parity.git(ROOT,"diff","--name-only",base,source,"--",
        "laravel/app","laravel/public","laravel/resources","laravel/config","laravel/routes",
        "laravel/database","laravel/bootstrap","laravel/scripts","laravel/composer.json",
        "laravel/composer.lock").decode().splitlines()
    require(set(paths)==PRODUCT and len(paths)==4,"PRODUCT_SCOPE_HOLD")
    entries=manifest["entries"]
    require(len(entries)==6 and {e["path"] for e in entries}==PRODUCT|SECURITY,"ENTRY_SCOPE_HOLD")
    baseline={};target={}
    for e in entries:
        name=e["path"]
        require(parity.valid_relative(name),"PATH_HOLD")
        for ref,key,store in [(base,"baseline_git_blob",baseline),(source,"target_git_blob",target)]:
            actual=parity.git(ROOT,"rev-parse",ref+":"+name).decode().strip()
            require(actual==e[key],"GIT_PIN_HOLD")
            data=parity.git(ROOT,"cat-file","blob",actual)
            require(parity.blob_id(data)==actual and len(data)<=parity.MAX_FILE,"BLOB_HOLD")
            store[name]=data
        require(parity.git(ROOT,"rev-parse",head+":"+name).decode().strip()==e["target_git_blob"],"TARGET_DRIFT_HOLD")
        require((baseline[name]==target[name])==(name in SECURITY),"SECURITY_OR_PRODUCT_DIFF_HOLD")
    with tempfile.TemporaryDirectory(prefix="pi-m06-m08-rehearsal-",dir=temp) as folder:
        sandbox=Path(folder).resolve(strict=True)
        require(temp in sandbox.parents,"SANDBOX_HOLD")
        # Only synthetic protected sentinels, not owner account or runtime data.
        for name,data in {**baseline,"laravel/.env":b"CI_ONLY=1\n",
            "laravel/database/database.sqlite":b"SYNTHETIC_DATABASE_SENTINEL",
            "laravel/vendor/composer/installed.php":b"<?php /* CI sentinel */"}.items():
            p=sandbox/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
        security_before=cutover.protected(sandbox)
        changed=[]
        drift_rejected=False
        try:
            first=sorted(PRODUCT)[0]
            try:cutover.put(sandbox,first,target[first],b"deliberately wrong expected bytes")
            except ValueError as e:
                require(str(e)=="PRE_WRITE_DRIFT_HOLD","UNEXPECTED_DRIFT_ERROR")
                drift_rejected=True
            require(drift_rejected and parity.read_safe(sandbox,first)==baseline[first],"DRIFT_NEGATIVE_HOLD")
            for name in sorted(PRODUCT):
                cutover.put(sandbox,name,target[name],baseline[name]);changed.append(name)
            require(all(parity.read_safe(sandbox,n)==target[n] for n in PRODUCT),"APPLIED_PIN_HOLD")
            require(cutover.protected(sandbox)==security_before,"PROTECTED_WRITE_HOLD")
        finally:
            for name in reversed(changed):
                cutover.put(sandbox,name,baseline[name],target[name])
        require(len(changed)==4 and all(parity.read_safe(sandbox,n)==baseline[n] for n in baseline),"ROLLBACK_HOLD")
        require(cutover.protected(sandbox)==security_before,"PROTECTED_ROLLBACK_HOLD")
    receipt={"schema":"PI_M06_M08_HOSTED_REHEARSAL_V1","state":"HOSTED_SOURCE_REHEARSAL_PASS",
        "source_candidate":source,"baseline_reference":base,"source_writes":4,"rollback_writes":4,
        "protected_composer_unchanged":True,"synthetic_protected_sentinels_unchanged":True,
        "drift_rejected":True,"owner_runtime":"NOT_ACCESSED","deployment":"NOT_AUTHORIZED",
        "numeric_admission":0,"production_admission":"DENIED"}
    (temp/"pi-m06-m08-hosted-rehearsal.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    print("PI_M06_M08_HOSTED_REHEARSAL="+json.dumps(receipt),flush=True)
if __name__=="__main__":main()
