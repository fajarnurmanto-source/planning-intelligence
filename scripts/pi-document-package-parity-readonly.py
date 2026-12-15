"""Read-only Document Intelligence package parity; no owner staging or deployment.
An explicit hosted-CI-only rehearsal stages exact source bytes and tests rollback
inside a new disposable runner directory, never in an owner path.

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
import zipfile

MATRIX = "docs/acceptance/pi-document-intelligence-integrated-closure-v1.json"
HEX40 = re.compile(r"[a-f0-9]{40}\Z")
HEX64 = re.compile(r"[a-f0-9]{64}\Z")
ALLOWED = re.compile(r"(?:laravel/(?:app|config|public|routes|resources/pi)/[A-Za-z0-9_./-]+|laravel/bootstrap/app\.php|laravel/composer\.(?:json|lock)|scripts/pi-raster-(?:grid|cell-ocr)\.py)\Z")
MAX_FILE = 4 * 1024 * 1024
SUCCESSOR_ADAPTERS = frozenset("laravel/scripts/" + x for x in (
    "pi-pdf-native-grid-candidate.py", "pi-pdf-native-text-index.py",
    "pi-pdf-window.py", "pi-unified-pdf.py"))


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


def validate_entries(scope, successor=False):
    entries = scope["entries"]
    require(isinstance(entries, list) and 1 <= len(entries) <= 200, "SCOPE_LIMIT_HOLD")
    require(scope["counts"]["total"] == len(entries), "SCOPE_COUNT_HOLD")
    names = set()
    for e in entries:
        p = e["path"]
        require((valid_relative(p) or (successor and p in SUCCESSOR_ADAPTERS)) and p.lower() not in names, "SCOPE_PATH_HOLD")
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


def consolidated_scope(repo, head, policy):
    """Derive exact pins from a frozen, reviewed source interval, not owner bytes."""
    base=policy["baseline_reference"]
    source=policy["source_candidate"]
    require(HEX40.fullmatch(base) and HEX40.fullmatch(source), "CONSOLIDATED_REF_HOLD")
    require(git(repo,"merge-base",base,source).decode().strip()==base, "CONSOLIDATED_ANCESTRY_HOLD")
    require(git(repo,"merge-base",source,head).decode().strip()==source, "CONSOLIDATED_ANCESTRY_HOLD")
    paths=policy["product_paths"]
    require(len(paths)==11 and len(set(paths))==11 and all(valid_relative(n) for n in paths), "CONSOLIDATED_PATH_HOLD")
    security={"laravel/composer.json","laravel/composer.lock"}
    changed=git(repo,"diff","--name-only",base,source,"--","laravel/app","laravel/public","laravel/resources","laravel/config","laravel/routes","laravel/database","laravel/bootstrap","laravel/scripts","laravel/composer.json","laravel/composer.lock").decode().splitlines()
    require(set(changed)==set(paths), "CONSOLIDATED_DIFF_SCOPE_HOLD")
    entries=[]
    for name in sorted(set(paths)|security):
        old=git(repo,"rev-parse",base+":"+name).decode().strip()
        target=git(repo,"rev-parse",source+":"+name).decode().strip()
        require(git(repo,"rev-parse",head+":"+name).decode().strip()==target,"CONSOLIDATED_TARGET_DRIFT_HOLD")
        b=git(repo,"cat-file","blob",target)
        require(blob_id(b)==target and len(b)<=MAX_FILE,"CONSOLIDATED_BLOB_HOLD")
        if name in security:
            key="composer_json_sha256" if name.endswith(".json") else "composer_lock_sha256"
            require(old==target and hashlib.sha256(b).hexdigest()==policy["security_owner_expected"][key],"CONSOLIDATED_SECURITY_HOLD")
        else:
            require(old!=target,"CONSOLIDATED_UNCHANGED_PATH_HOLD")
        entries.append({"path":name,"baseline_reference":base,"baseline_git_blob":old,"target_git_blob":target,"target_bytes":len(b)})
    historical=policy.get("observed_historical_predecessors",{})
    if historical:
        require(set(historical)=={"laravel/app/Services/Pi/Taxonomy/AffairFirstNomenclature.php","laravel/resources/pi/affairs-nomenclature-seed-r87.json"},"HISTORICAL_SCOPE_HOLD")
        for e in entries:
            name=e["path"]
            if name not in historical:continue
            h=historical[name]
            old=h["historical_git_blob"]
            require(HEX40.fullmatch(old) and HEX40.fullmatch(h["observed_raw_git_blob"]) and HEX64.fullmatch(h["observed_sha256"]),"HISTORICAL_PIN_HOLD")
            # Only a blob in the actual recorded predecessor's path history
            # qualifies. A loose object from another branch is insufficient.
            commits=git(repo,"log","--format=%H","--max-count=128",base,"--",name).decode().splitlines()
            refs=[ref for ref in commits if git(repo,"ls-tree",ref,"--",name).decode().split("\t")[0].endswith(" "+old)]
            require(bool(refs),"HISTORICAL_ANCESTRY_HOLD")
            b=git(repo,"cat-file","blob",old)
            require(blob_id(b)==old and b"\r" not in b and b"\0" not in b,"HISTORICAL_TEXT_HOLD")
            b.decode("utf8",errors="strict")
            raw=b.replace(b"\n",b"\r\n")
            require(len(raw)==h["observed_bytes"] and blob_id(raw)==h["observed_raw_git_blob"]
                    and hashlib.sha256(raw).hexdigest()==h["observed_sha256"],"HISTORICAL_RAW_RECONSTRUCTION_HOLD")
            e["historical_predecessor"]={**h,"historical_reference":refs[0]}
    return {**policy,"counts":{"total":len(entries)},"entries":entries}


def m03_m04_scope(repo, head, security_expected):
    """Frozen successor of the actual December 13 owner cutover.
    Reuse existing hosted rehearsal/export; never mutate an owner root."""
    base="4b239c06d340909a56793ce823d799c5ddbbdbdf"
    source="3dd77b4703f785a1c0b836bc9cc9dc644f8788ba"
    paths=["laravel/app/Http/Controllers/Api/DocumentEvidenceArchiveController.php","laravel/app/Services/Pi/Development/DocumentEvidenceCatalogue.php","laravel/app/Services/Pi/Development/DocumentEvidenceReplay.php","laravel/app/Services/Pi/Development/DocumentStructureProfile.php","laravel/app/Services/Pi/Development/FiscalRecordReconstruction.php","laravel/app/Services/Pi/Development/HtmlTableFootnoteReview.php","laravel/app/Services/Pi/Development/MultilineFiscalTableReconstructor.php","laravel/app/Services/Pi/Development/NativeGridCandidateContract.php","laravel/app/Services/Pi/Development/OfficeDocumentEvidence.php","laravel/app/Services/Pi/Development/PlanningColumnRecovery.php","laravel/app/Services/Pi/Development/UnifiedPdfJob.php","laravel/app/Services/Pi/Development/UnifiedPdfPersistentCatalogue.php","laravel/app/Services/Pi/Development/UnifiedWorkspaceEvidence.php","laravel/app/Services/Pi/Taxonomy/AffairFirstNomenclature.php","laravel/public/document-evidence-archive.js","laravel/public/unified-workspace-evidence.js","laravel/resources/pi/affairs-nomenclature-seed-r87.json","laravel/routes/web.php","laravel/scripts/pi-pdf-native-grid-candidate.py"]
    security={"laravel/composer.json","laravel/composer.lock"}
    require(git(repo,"merge-base",base,source).decode().strip()==base
            and git(repo,"merge-base",source,head).decode().strip()==source,"M03_M04_ANCESTRY_HOLD")
    changed=git(repo,"diff","--name-only",base,source,"--","laravel/app","laravel/public","laravel/resources","laravel/config","laravel/routes","laravel/database","laravel/bootstrap","laravel/scripts","laravel/composer.json","laravel/composer.lock").decode().splitlines()
    require(set(changed)==set(paths) and len(changed)==len(paths),"M03_M04_DIFF_SCOPE_HOLD")
    entries=[]
    for name in sorted(set(paths)|security):
        require(valid_relative(name) or name in SUCCESSOR_ADAPTERS,"M03_M04_PATH_HOLD")
        old_tree=git(repo,"ls-tree",base,"--",name).decode().strip()
        old=old_tree.split("\t")[0].split()[-1] if old_tree else None
        target=git(repo,"rev-parse",source+":"+name).decode().strip()
        require(git(repo,"rev-parse",head+":"+name).decode().strip()==target,"M03_M04_TARGET_DRIFT_HOLD")
        b=git(repo,"cat-file","blob",target)
        require(blob_id(b)==target and len(b)<=MAX_FILE,"M03_M04_BLOB_HOLD")
        if name in security:
            key="composer_json_sha256" if name.endswith(".json") else "composer_lock_sha256"
            require(old==target and hashlib.sha256(b).hexdigest()==security_expected[key],"M03_M04_SECURITY_HOLD")
        else:
            require(old!=target,"M03_M04_UNCHANGED_PATH_HOLD")
        entries.append({"path":name,"baseline_reference":base,"baseline_git_blob":old,"target_git_blob":target,"target_bytes":len(b)})
    # Actual owner read-only observation 2026-12-14: exact raw CRLF pins.
    observed=[["DocumentStructureProfile.php","b44cdd0dad22980a8449655bc174933dbdec4c74","936689f43564edc89ebc19deb793dfb27f0273d3","9378ade0a88b728ef0d826f32b87f332df4c5a69d77e0ef5d821c95710957bae",5292],["FiscalRecordReconstruction.php","ce3eed1128e94c8b9cc37d9f3978564b0fe2aea5","282cf479fd9107d0f643b3c87b166df45733ff15","fa49250980871af4682dc8684ae8cbda33421037efdcddca1de790702e6f99ce",6046],["MultilineFiscalTableReconstructor.php","b43a210cd814df758a8f4f354d9b7736a7343c5f","f28891227166fbd34f9a374a76fc026c484dbf52","28ad8cd2f28d857f0991169354cd58f2ffd2d5ba1af430cf618ccc618f14631d",8057]]
    for name,old,raw_blob,raw_sha,size in observed:
        full="laravel/app/Services/Pi/Development/"+name
        matches=[e for e in entries if e["path"]==full]
        require(len(matches)==1 and matches[0]["baseline_git_blob"]==old,"M03_M04_OBSERVED_BASELINE_HOLD")
        b=git(repo,"cat-file","blob",old)
        require(blob_id(b)==old and b"\r" not in b and b"\0" not in b,"M03_M04_OBSERVED_TEXT_HOLD")
        b.decode("utf8",errors="strict")
        raw=b.replace(b"\n",b"\r\n")
        require(len(raw)==size and blob_id(raw)==raw_blob and hashlib.sha256(raw).hexdigest()==raw_sha,"M03_M04_OBSERVED_RAW_PIN_HOLD")
        matches[0]["historical_predecessor"]={"historical_git_blob":old,"observed_raw_git_blob":raw_blob,"observed_sha256":raw_sha,"observed_bytes":size,"historical_reference":base}
    return {"source_candidate":source,"baseline_reference":base,"product_paths":paths,
            "security_owner_expected":security_expected,"counts":{"total":len(entries)},"entries":entries,
            "deployment":"NOT_AUTHORIZED","scope":"M03_M04_FROZEN_HOSTED_ONLY"}


def m06_m08_scope(repo, head, security_expected):
    """Exact four-file successor of the owner-accepted M03/M04 product."""
    manifest_path="qualification/m06-m08-successor-20261215/source-scope-ministry-candidate.json"
    raw=read_safe(repo,manifest_path)
    require(raw is not None and git(repo,"rev-parse",head+":"+manifest_path).decode().strip() in variants(raw),
            "M06_M08_MANIFEST_PIN_HOLD")
    m=json.loads(raw)
    base="3dd77b4703f785a1c0b836bc9cc9dc644f8788ba"
    source="7fb7936b1af6df199041e0a4d00f0e1fbe5a2d3d"
    paths={"laravel/app/Services/Pi/Development/UnifiedWorkspaceEvidence.php",
           "laravel/app/Services/Pi/Taxonomy/AffairFirstNomenclature.php",
           "laravel/public/unified-workspace-evidence.js",
           "laravel/resources/pi/affairs-nomenclature-seed-r87.json"}
    security={"laravel/composer.json","laravel/composer.lock"}
    require(m["schema"]=="PI_M06_M08_SUCCESSOR_SCOPE_CANDIDATE_V1"
            and m["baseline_reference"]==base and m["source_candidate"]==source
            and m["deployment"]=="NOT_AUTHORIZED" and m["numeric_admission"]==0
            and m["production_admission"]=="DENIED","M06_M08_MANIFEST_SCOPE_HOLD")
    require(git(repo,"merge-base",base,source).decode().strip()==base
            and git(repo,"merge-base",source,head).decode().strip()==source,"M06_M08_ANCESTRY_HOLD")
    changed=git(repo,"diff","--name-only",base,source,"--","laravel/app","laravel/public","laravel/resources",
        "laravel/config","laravel/routes","laravel/database","laravel/bootstrap","laravel/scripts",
        "laravel/composer.json","laravel/composer.lock").decode().splitlines()
    require(set(changed)==paths and len(changed)==4,"M06_M08_DIFF_SCOPE_HOLD")
    require(len(m["entries"])==6 and {e["path"] for e in m["entries"]}==paths|security,"M06_M08_ENTRY_SCOPE_HOLD")
    entries=[]
    for e in sorted(m["entries"],key=lambda x:x["path"]):
        name=e["path"]
        old=git(repo,"rev-parse",base+":"+name).decode().strip()
        target=git(repo,"rev-parse",source+":"+name).decode().strip()
        require(old==e["baseline_git_blob"] and target==e["target_git_blob"]
                and git(repo,"rev-parse",head+":"+name).decode().strip()==target,"M06_M08_TARGET_PIN_HOLD")
        b=git(repo,"cat-file","blob",target)
        require(blob_id(b)==target and len(b)<=MAX_FILE,"M06_M08_BLOB_HOLD")
        if name in security:
            key="composer_json_sha256" if name.endswith(".json") else "composer_lock_sha256"
            require(old==target and hashlib.sha256(b).hexdigest()==security_expected[key],"M06_M08_SECURITY_HOLD")
        else:
            require(old!=target,"M06_M08_UNCHANGED_PATH_HOLD")
        entries.append({"path":name,"baseline_reference":base,"baseline_git_blob":old,
                        "target_git_blob":target,"target_bytes":len(b)})
    return {"source_candidate":source,"baseline_reference":base,"product_paths":sorted(paths),
            "security_owner_expected":security_expected,"counts":{"total":6},"entries":entries,
            "deployment":"NOT_AUTHORIZED","scope":"M06_M08_FROZEN_SOURCE_SUCCESSOR"}


def inspect_candidate(repo, expected_head, successor=False, owner_successor=False, consolidated=False):
    require(HEX40.fullmatch(expected_head) is not None, "HEAD_PIN_HOLD")
    require(git(repo, "rev-parse", "HEAD").decode().strip() == expected_head, "HEAD_MISMATCH_HOLD")
    raw = read_safe(repo, MATRIX)
    require(raw is not None and variants(raw) & {git(repo, "rev-parse", "HEAD:" + MATRIX).decode().strip()},
            "MATRIX_PIN_HOLD")
    matrix = json.loads(raw)
    census = matrix.get("latest_unified_pdf_receipts", {}).get("sparse_selected_archive", {}).get("owner_census", {})
    require(sum(bool(x) for x in (successor,owner_successor,consolidated))<=1, "SUCCESSOR_MODE_HOLD")
    scope = (census["owner_observed_scope"] if owner_successor else
             census["hosted_rehearsal_scope"] if successor else matrix["owner_package_source_scope"])
    if consolidated:
        security=census["consolidated_successor_policy"]["security_owner_expected"]
        scope=(m03_m04_scope(repo,expected_head,security) if consolidated=="m03-m04" else
               m06_m08_scope(repo,expected_head,security) if consolidated=="m06-m08" else
               consolidated_scope(repo,expected_head,census["consolidated_successor_policy"]))
        scope["consolidated_owner_candidate"]=True
        scope["owner_root"]=census["owner_observed_scope"]["owner_root"]
    entries = validate_entries(scope, successor or owner_successor or consolidated=="m03-m04")
    if owner_successor:
        require(scope.get("owner_observation") is True and len(entries) == 27, "OWNER_OBSERVED_SCOPE_HOLD")
        for e in entries:
            observed = e["observed_sha256"]
            require((observed is None and e["baseline_git_blob"] is None and e["observed_bytes"] is None)
                    or (isinstance(observed,str) and HEX64.fullmatch(observed) is not None
                        and e["baseline_git_blob"] is not None and type(e["observed_bytes"]) is int
                        and 0 <= e["observed_bytes"] <= MAX_FILE), "OWNER_OBSERVED_PIN_HOLD")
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
        row = {"path": name, "state": state}
        if state == "LOCAL_DRIFT_HOLD" and actual is not None:
            # Fingerprint only, never return owner file contents or silently
            # accept an historical variant as an approved predecessor.
            row["observed_sha256"] = hashlib.sha256(actual).hexdigest()
            row["observed_git_blobs"] = sorted(variants(actual))
            row["observed_bytes"] = len(actual)
        results.append(row)
    counts = {}
    for r in results:
        counts[r["state"]] = counts.get(r["state"], 0) + 1
    hold = any(x.endswith("_HOLD") or x == "SECURITY_TARGET_MATCH_RECONCILE_OWNER_RECEIPT" for x in counts)
    return base | {"state": "OWNER_PARITY_REVIEW_REQUIRED" if hold else "RECORDED_SCOPE_OBSERVED",
                   "counts": counts, "entries": results,
                   "owner_runtime": "OBSERVED_SOURCE_SCOPE_ONLY",
                   "worker_binding_acl_rights_dr": "NOT_ASSESSED"}, 3 if hold else 0


def rehearsal(repo, head, successor=False, consolidated=False):
    require(os.environ.get("GITHUB_ACTIONS") == "true"
            and os.environ.get("RUNNER_TEMP"), "HOSTED_REHEARSAL_ONLY_HOLD")
    tmp = Path(os.environ["RUNNER_TEMP"]).resolve(strict=True)
    require(tmp.is_dir() and tmp != repo and tmp not in repo.parents and repo not in tmp.parents,
            "HOSTED_REHEARSAL_ROOT_HOLD")
    require(checked_path(tmp) is not None, "HOSTED_REHEARSAL_ROOT_HOLD")
    scope, entries, pins = inspect_candidate(repo, head, successor, consolidated=consolidated)
    security = {"laravel/composer.json", "laravel/composer.lock"}
    # Resolve exact Git baseline bytes; never synthesize missing historical source.
    # Composer security entries are observed only, not part of the write plan.
    before = {}
    planned = []
    for e in entries:
        name = e["path"]
        if name in security:
            before[name] = pins[name]  # disposable protected sentinel, not owner bytes
            continue
        base = e["baseline_git_blob"]
        if base is not None:
            b = git(repo, "cat-file", "blob", base)
            require(len(b) <= MAX_FILE and blob_id(b) == base, "HISTORICAL_BASELINE_PIN_HOLD")
            # Verify the recorded ref actually points to that exact blob.
            ref = e["baseline_reference"]
            require(HEX40.fullmatch(ref) is not None
                    and git(repo, "rev-parse", ref + ":" + name).decode().strip() == base,
                    "HISTORICAL_BASELINE_REF_HOLD")
            before[name] = b
        else:
            ref = e["baseline_reference"]
            require(HEX40.fullmatch(ref) is not None, "HISTORICAL_BASELINE_REF_HOLD")
            # The ref must be locally available; distinguish absent path from
            # missing commit or repository object.
            require(git(repo, "rev-parse", ref + "^{commit}").decode().strip() == ref,
                    "HISTORICAL_BASELINE_REF_HOLD")
            tree = git(repo, "ls-tree", ref, "--", name)
            require(not tree, "HISTORICAL_ADDITION_CONFLICT_HOLD")
        if base != e["target_git_blob"]:
            planned.append(name)
    # Dependency sources and adapters before routes. No Composer write.
    planned.sort(key=lambda n: (n.startswith("laravel/routes/"), n))
    require(planned and not security.intersection(planned), "REHEARSAL_PLAN_HOLD")
    protected = {
        "laravel/.env": b"SYNTHETIC_TEST_ONLY\n",
        "laravel/database/database.sqlite": b"SYNTHETIC_DATABASE_SENTINEL",
        "laravel/vendor/composer/installed.php": b"SYNTHETIC_VENDOR_SENTINEL",
        "launcher/BUKA-PI-HIDDEN.vbs": b"SYNTHETIC_LAUNCHER_SENTINEL",
        "laravel/storage/app/private/retained.bin": b"SYNTHETIC_RETAINED_EVIDENCE",
    }
    require(not (set(protected) & set(pins)), "PROTECTED_SCOPE_HOLD")
    before.update(protected)

    def sha(b):
        return hashlib.sha256(b).hexdigest()

    def inventory(root):
        actual = {}
        for p in root.rglob("*"):
            require(checked_path(root, p.relative_to(root).as_posix()) is not None,
                    "REHEARSAL_INVENTORY_PATH_HOLD")
            if p.is_file():
                actual[p.relative_to(root).as_posix()] = sha(p.read_bytes())
        return actual

    def put(root, name, data):
        p = root.joinpath(*PurePosixPath(name).parts)
        p.parent.mkdir(parents=True, exist_ok=True)
        # All roots here are freshly created, isolated runner fixtures.
        require(checked_path(root, p.parent.relative_to(root).as_posix()) is not None,
                "REHEARSAL_PARENT_HOLD")
        require(not p.exists() or checked_path(root, name) is not None,
                "REHEARSAL_TARGET_HOLD")
        temp = p.with_name(p.name + ".pi-pending")
        with temp.open("xb") as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temp, p)
        require(sha(p.read_bytes()) == sha(data), "REHEARSAL_WRITE_PIN_HOLD")

    initial = {n: sha(b) for n, b in before.items()}
    wanted = initial | {n: sha(pins[n]) for n in planned}
    failures = sorted({1, max(1, len(planned)//2), len(planned)})
    with tempfile.TemporaryDirectory(prefix="pi-doc-package-", dir=tmp) as temp:
        work = Path(temp)
        stage = work / "stage"
        stage.mkdir()
        # Stage the actual exact payload; immutable manifest is the existing
        # canonical scope, not a second deployment ledger.
        for name in planned:
            put(stage, name, pins[name])
        require(inventory(stage) == {n: sha(pins[n]) for n in planned},
                "REHEARSAL_STAGE_PIN_HOLD")
        for fault in [*failures, 0]:
            live = work / ("fixture-" + str(fault))
            backup = work / ("backup-" + str(fault))
            live.mkdir()
            backup.mkdir()
            for name, data in before.items():
                put(live, name, data)
            require(inventory(live) == initial, "REHEARSAL_FIXTURE_PIN_HOLD")
            applied = []
            try:
                for name in planned:
                    data = read_safe(stage, name)
                    require(data is not None and data == pins[name], "REHEARSAL_STAGE_DRIFT_HOLD")
                    old = read_safe(live, name)
                    require(old == before.get(name), "REHEARSAL_BASELINE_DRIFT_HOLD")
                    if old is not None:
                        put(backup, name, old)
                    # Track intent before replacement so an unexpected error is
                    # also rolled back within this disposable fixture.
                    applied.append(name)
                    put(live, name, data)
                    if fault and len(applied) == fault:
                        raise InterruptedError("REHEARSAL_INJECTED_FAILURE")
                require(fault == 0 and inventory(live) == wanted, "REHEARSAL_APPLIED_SCOPE_HOLD")
            except Exception as exc:
                for name in reversed(applied):
                    p = live.joinpath(*PurePosixPath(name).parts)
                    if name in before:
                        b = read_safe(backup, name)
                        require(b == before[name], "REHEARSAL_BACKUP_PIN_HOLD")
                        put(live, name, b)
                    elif p.exists():
                        require(read_safe(live, name) == pins[name], "REHEARSAL_ROLLBACK_CONFLICT_HOLD")
                        p.unlink()
                require(inventory(live) == initial, "REHEARSAL_ROLLBACK_SCOPE_HOLD")
                if not isinstance(exc, InterruptedError) or str(exc) != "REHEARSAL_INJECTED_FAILURE":
                    raise

        # Actual child-process exit with no exception handler or finally block.
        # The child has no owner path; journal and backup exist outside the
        # disposable live fixture, and recovery validates the entire scope
        # before restoring any file. This is not power-loss durability proof.
        child_code = r"""
import hashlib,json,os,sys
from pathlib import Path
work=Path(sys.argv[1])
plan=json.loads(sys.argv[2])
fault=int(sys.argv[3])
phase=sys.argv[4]
stage=work/'stage'
live=work/'live'
journal=work/'intent.jsonl'
def mark(index,name,state):
    with journal.open('ab') as f:
        f.write((json.dumps([index,name,state],separators=(',',':'))+'\n').encode())
        f.flush()
        os.fsync(f.fileno())
for index,name in enumerate(plan,1):
    target=live.joinpath(*name.split('/'))
    data=stage.joinpath(*name.split('/')).read_bytes()
    target.parent.mkdir(parents=True,exist_ok=True)
    mark(index,name,'INTENT')
    pending=target.with_name(target.name+'.pi-pending')
    with pending.open('xb') as f:
        f.write(data)
        f.flush()
        os.fsync(f.fileno())
    if index==fault and phase=='BEFORE_REPLACE':
        os._exit(73)
    os.replace(pending,target)
    if index==fault and phase=='AFTER_REPLACE':
        os._exit(73)
    mark(index,name,'APPLIED')
    if index==fault and phase=='AFTER_APPLIED':
        os._exit(73)
raise RuntimeError('INJECTED_EXIT_NOT_REACHED')
"""
        interruption_results = []
        for fault, phase in [(failures[0], "BEFORE_REPLACE"),
                             (failures[1], "AFTER_REPLACE"),
                             (failures[-1], "AFTER_APPLIED")]:
            crash = work / ("crash-" + phase)
            crash.mkdir()
            live = crash / "live"
            backup = crash / "backup"
            payload = crash / "stage"
            live.mkdir(); backup.mkdir(); payload.mkdir()
            for name, data in before.items():
                put(live, name, data)
            for name in planned:
                put(payload, name, pins[name])
                if name in before:
                    put(backup, name, before[name])
            require(inventory(live) == initial, "INTERRUPTION_FIXTURE_HOLD")
            require(inventory(backup) == {n: initial[n] for n in planned if n in before},
                    "INTERRUPTION_BACKUP_PIN_HOLD")
            require(inventory(payload) == {n: sha(pins[n]) for n in planned},
                    "INTERRUPTION_PAYLOAD_PIN_HOLD")
            result = subprocess.run([sys.executable, "-B", "-c", child_code,
                                     str(crash), json.dumps(planned), str(fault), phase],
                                    capture_output=True, timeout=60)
            require(result.returncode == 73, "INTERRUPTION_CHILD_EXIT_HOLD")
            journal = read_safe(crash, "intent.jsonl")
            require(journal is not None and journal.endswith(b"\n"), "INTERRUPTION_JOURNAL_HOLD")
            events = [json.loads(line) for line in journal.splitlines()]
            expected = []
            for index, name in enumerate(planned[:fault], 1):
                expected.append([index, name, "INTENT"])
                if index < fault or phase == "AFTER_APPLIED":
                    expected.append([index, name, "APPLIED"])
            require(events == expected, "INTERRUPTION_JOURNAL_SEQUENCE_HOLD")
            # Derive recovery scope from persisted intents; an intent with no
            # APPLIED may have either original or exact staged bytes.
            intents = [event[1] for event in events if event[2] == "INTENT"]
            expected_live = dict(initial)
            for name in intents[:-1]:
                expected_live[name] = sha(pins[name])
            last = intents[-1]
            pending_name = last + ".pi-pending"
            if phase == "BEFORE_REPLACE":
                expected_live[pending_name] = sha(pins[last])
            else:
                expected_live[last] = sha(pins[last])
            require(inventory(live) == expected_live, "INTERRUPTION_LIVE_DRIFT_HOLD")
            require(inventory(backup) == {n: initial[n] for n in planned if n in before},
                    "INTERRUPTION_BACKUP_DRIFT_HOLD")
            # Do not begin restore if any protected, pending or source byte
            # differs. All checks above precede this restoration loop.
            for name in reversed(intents):
                if name in before:
                    data = read_safe(backup, name)
                    require(data == before[name], "INTERRUPTION_RESTORE_PIN_HOLD")
                    pending = live.joinpath(*PurePosixPath(name + ".pi-pending").parts)
                    if pending.exists():
                        require(read_safe(live, name + ".pi-pending") == pins[name],
                                "INTERRUPTION_PENDING_PIN_HOLD")
                        pending.unlink()
                    put(live, name, data)
                else:
                    for suffix in ("", ".pi-pending"):
                        p = live.joinpath(*PurePosixPath(name + suffix).parts)
                        if p.exists():
                            require(read_safe(live, name + suffix) == pins[name],
                                    "INTERRUPTION_ADDITION_PIN_HOLD")
                            p.unlink()
            require(inventory(live) == initial, "INTERRUPTION_ROLLBACK_SCOPE_HOLD")
            interruption_results.append({"after_intent": fault, "phase": phase,
                                         "child_exit": 73, "restored": "EXACT_INITIAL_INVENTORY"})
        # Security target hash is observable without reading the owner lock.
        security_result = {}
        for name in sorted(security):
            key = "composer_json_sha256" if name.endswith(".json") else "composer_lock_sha256"
            target = sha(pins[name])
            recorded = scope["security_owner_expected"][key]
            security_result[name] = {
                "target_sha256": target, "recorded_owner_sha256": recorded,
                "state": "RECORDED_HASH_MATCH" if target == recorded else "RECORDED_HASH_DIFFERS_HOLD",
                "owner_current": "NOT_OBSERVED", "mutation": "NONE",
            }
    return {
        "state": "HOSTED_SOURCE_STAGING_ROLLBACK_PASS", "source_head": head,
        "source_candidate": scope["source_candidate"], "scope_count": len(entries),
        "staged_files": len(planned), "staged_bytes": sum(len(pins[n]) for n in planned),
        "rollback_after_writes": failures, "protected_sentinels": len(protected) + len(security),
        "security": security_result, "scope": "EXACT_GIT_SOURCE_OVERLAY_DISPOSABLE_FIXTURE_ONLY",
        "owner_runtime": "NOT_ACCESSED", "owner_staging": "NOT_PERFORMED",
        "process_interruption_recovery": "PASS_DISPOSABLE_CHILD_EXIT_ONLY",
        "interruption_recovery_cases": interruption_results,
        "power_loss_and_owner_crash_recovery": "NOT_ASSESSED",
        "deployment": "NOT_AUTHORIZED", "numeric_admission": 0, "production_admission": "DENIED",
    }


def export_package(repo, head, destination, successor=False, consolidated=False):
    """Export exact source bytes, no owner access. Composer entries are
    verification-only. The manifest is a derived transport receipt, not
    deployment authorization or a second canonical scope.
    """
    scope, entries, pins = inspect_candidate(repo, head, successor, consolidated=consolidated)
    dest = Path(destination)
    require(dest.is_absolute() and dest.suffix.lower() == ".zip"
            and checked_path(dest.parent) is not None and dest.parent.is_dir()
            and checked_path(dest) is None and not (repo == dest.parent or repo in dest.parents),
            "EXPORT_DESTINATION_HOLD")
    security = {"laravel/composer.json", "laravel/composer.lock"}
    rows = []
    for e in entries:
        name = e["path"]
        mode = "VERIFY_ONLY" if name in security else "SOURCE_OVERLAY_IF_BASELINE_MATCHES"
        rows.append({"path": name, "mode": mode,
                     "baseline_git_blob": e["baseline_git_blob"],
                     "baseline_reference": e["baseline_reference"],
                     "target_git_blob": e["target_git_blob"],
                     "target_bytes": len(pins[name]),
                     "target_sha256": hashlib.sha256(pins[name]).hexdigest()})
    manifest = {"schema": "PI_DOCUMENT_SOURCE_PACKAGE_V1", "head": head,
                "source_candidate": scope["source_candidate"], "scope_count": len(rows),
                "canonical_matrix_git_blob": git(repo, "rev-parse", "HEAD:" + MATRIX).decode().strip(),
                "security_owner_expected": scope["security_owner_expected"],
                "entries": rows, "deployment": "NOT_AUTHORIZED",
                "owner_runtime": "NOT_ACCESSED", "production_admission": "DENIED"}
    raw = (json.dumps(manifest, indent=2, sort_keys=True) + "\n").encode("utf-8")
    expected = {"manifest.json": raw}
    expected.update({"payload/" + n: b for n, b in pins.items() if n not in security})
    # Exclusive new path, deterministic member order and timestamps.
    with dest.open("xb") as f:
        with zipfile.ZipFile(f, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as z:
            for n, b in sorted(expected.items()):
                info = zipfile.ZipInfo(n, (1980, 1, 1, 0, 0, 0))
                info.compress_type = zipfile.ZIP_DEFLATED
                info.external_attr = 0o100600 << 16
                z.writestr(info, b)
        f.flush()
        os.fsync(f.fileno())
    # Verify the transport artifact itself, not merely its inputs.
    with zipfile.ZipFile(dest) as z:
        require(sorted(z.namelist()) == sorted(expected) and z.testzip() is None,
                "EXPORT_ZIP_SCOPE_HOLD")
        for n, b in expected.items():
            require(z.read(n) == b, "EXPORT_ZIP_MEMBER_HOLD")
    with dest.open("rb") as f:
        digest = hashlib.file_digest(f, "sha256").hexdigest()
    return {"state": "EXACT_SOURCE_PACKAGE_EXPORTED", "head": head,
            "scope_count": len(rows), "payload_files": len(expected)-1,
            "verification_only": sorted(security), "zip_sha256": digest,
            "manifest_sha256": hashlib.sha256(raw).hexdigest(), "bytes": dest.stat().st_size,
            "owner_runtime": "NOT_ACCESSED", "deployment": "NOT_AUTHORIZED",
            "production_admission": "DENIED"}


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
    p.add_argument("--export-package", type=Path, help="Explicit new ZIP outside candidate checkout; no owner access")
    p.add_argument("--successor-hosted", action="store_true",
                   help="Use pinned successor scope only for disposable hosted rehearsal/export")
    p.add_argument("--hosted-rehearsal", action="store_true",
                   help="Exact source staging and rollback in disposable hosted CI only")
    p.add_argument("--consolidated-hosted", action="store_true", help="Frozen consolidated product scope, hosted rehearsal/export only")
    p.add_argument("--m03-m04-hosted", action="store_true", help="Frozen M03 M04 successor hosted rehearsal/export only")
    args = p.parse_args()
    if args.m03_m04_hosted:
        if args.consolidated_hosted or args.successor_hosted:p.error("choose one scope")
        args.consolidated_hosted="m03-m04"
    if args.self_test:
        self_test()
        return 0
    try:
        require(args.expected_head is not None, "HEAD_PIN_REQUIRED")
        repo = Path(__file__).resolve().parent.parent
        if args.successor_hosted or args.consolidated_hosted:
            require(os.environ.get("GITHUB_ACTIONS") == "true" and args.owner_root is None
                    and (args.hosted_rehearsal or args.export_package), "SUCCESSOR_HOSTED_ONLY_HOLD")
        if args.export_package:
            require(args.owner_root is None and not args.hosted_rehearsal, "EXPORT_OWNER_SCOPE_FORBIDDEN")
            result, code = export_package(repo, args.expected_head, args.export_package, args.successor_hosted, args.consolidated_hosted), 0
        elif args.hosted_rehearsal:
            require(args.owner_root is None, "REHEARSAL_OWNER_ROOT_FORBIDDEN")
            result, code = rehearsal(repo, args.expected_head, args.successor_hosted, args.consolidated_hosted), 0
        else:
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
