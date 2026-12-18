#!/usr/bin/env python3
"""
PI M09 (Fiscal Intelligence) Fail-Closed Staging & Rulepack Validator.
- Standard library only (zero external packages, zero paid APIs, offline/local-first).
- Uses exact Decimal arithmetic (never floats).
- Never modifies staging data, Laravel files, database, APP_KEY, or historical closures.
- Does NOT perform numeric admission (always reports numeric_admission: 0, counted_gate: CLOSED).

Exit codes:
  0 = Structural/reconciliation checks passed (STILL UNADMITTED; counted_gate remains CLOSED)
  1 = Runtime or CLI usage error
  2 = Fail-closed policy, schema, granularity, or reconciliation violation
"""

from __future__ import annotations

import argparse
import csv
import datetime as dt
import hashlib
import json
import re
import sys
from collections import defaultdict
from decimal import Decimal, InvalidOperation
from pathlib import Path

VALID_STAGES = ("KUA-PPAS", "RKA", "APBD", "DPA", "REALISASI")
REQUIRED_FIELDS = (
    "fiscal_year",
    "stage",
    "skpd_code",
    "program_code",
    "activity_code",
    "subactivity_code",
    "account_code",
    "amount",
    "granularity_tier",
    "source_file",
    "reported_at",
)
TIER_DIRS = {
    "aggregate": "aggregate",
    "detail": "detail",
    "cost-units": "cost-units",
}
AMOUNT_RE = re.compile(r"^[0-9]+(\.[0-9]{1,2})?$")
SHA256_RE = re.compile(r"^[a-f0-9]{64}$")
DATE_RE = re.compile(r"^\d{4}-\d{2}-\d{2}")


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(65536), b""):
            h.update(chunk)
    return h.hexdigest().lower()


def validate_manifest(manifest_path: Path) -> list[dict]:
    issues = []
    if not manifest_path.is_file():
        issues.append({"check": "CHK-06", "severity": "ERROR", "message": f"Manifest missing: {manifest_path}"})
        return issues

    try:
        data = json.loads(manifest_path.read_text(encoding="utf-8-sig"))
    except Exception as exc:
        issues.append({"check": "CHK-06", "severity": "ERROR", "message": f"Invalid manifest JSON: {exc}"})
        return issues

    guards = data.get("guards", {})
    expected_top = {
        "module": "M09",
        "status": "BLOCKED",
        "operational_status": "OPERATIONAL_HOLD",
        "frozen_protocol": "CB22-v1.0",
        "canonical_config_ref": "CB22_9",
        "counted_gate": "CLOSED",
    }
    for k, exp in expected_top.items():
        if data.get(k) != exp:
            issues.append({
                "check": "CHK-06",
                "severity": "ERROR",
                "message": f"Manifest field '{k}' must be {exp!r}, got {data.get(k)!r}",
            })

    expected_guards = {
        "numeric_admission": 0,
        "production_admission": "DENIED",
        "legal_applicability": "NOT_ASSESSED",
        "allow_db_migration": False,
        "allow_db_reset": False,
        "allow_app_key_mutation": False,
        "allow_credential_mutation": False,
        "allow_scheduler": False,
        "allow_paid_apis": False,
        "allow_destructive_git": False,
        "allow_retroactive_authorization": False,
        "allow_historical_artifact_mutation": False,
        "allow_aggregate_to_detail_substitution": False,
        "fail_closed": True,
    }
    for k, exp in expected_guards.items():
        if guards.get(k) != exp:
            issues.append({
                "check": "CHK-06",
                "severity": "ERROR",
                "message": f"Guard '{k}' must be {exp!r}, got {guards.get(k)!r}",
            })
    return issues


def load_records_from_file(path: Path) -> list[dict]:
    suffix = path.suffix.lower()
    if suffix == ".json":
        payload = json.loads(path.read_text(encoding="utf-8-sig"))
        if isinstance(payload, list):
            return payload
        if isinstance(payload, dict) and isinstance(payload.get("records"), list):
            return payload["records"]
        if isinstance(payload, dict):
            return [payload]
        raise ValueError(f"Unsupported JSON structure in {path}")
    if suffix == ".csv":
        text = path.read_text(encoding="utf-8-sig")
        if not text.strip():
            return []
        first_line = text.splitlines()[0]
        delimiter = ";" if first_line.count(";") > first_line.count(",") else ","
        reader = csv.DictReader(text.splitlines(), delimiter=delimiter)
        return [dict(row) for row in reader]
    return []


def validate_staging(staging_dir: Path, allow_empty: bool = False) -> dict:
    issues: list[dict] = []
    warnings: list[dict] = []
    checked_files: list[dict] = []
    # grouped[(tier, fiscal_year, skpd, program, activity, subactivity, account)][stage] = Decimal sum
    grouped: dict[tuple, dict[str, Decimal]] = defaultdict(lambda: defaultdict(Decimal))
    total_records = 0

    if not staging_dir.is_dir():
        issues.append({"check": "CHK-05", "severity": "ERROR", "message": f"Staging directory missing: {staging_dir}"})
        return {
            "total_files": 0,
            "total_records": 0,
            "checked_files": checked_files,
            "issues": issues,
            "warnings": warnings,
            "reconciled_keys": 0,
        }

    # Warn/fail on loose data files placed directly in staging root (bypasses tier isolation)
    for item in sorted(staging_dir.iterdir()):
        if item.is_file() and item.suffix.lower() in (".csv", ".json"):
            issues.append({
                "check": "CHK-05",
                "severity": "ERROR",
                "message": f"Unclassified file in staging root (must be in aggregate/, detail/, or cost-units/): {item.name}",
            })

    for folder_name, expected_tier in TIER_DIRS.items():
        tier_path = staging_dir / folder_name
        if not tier_path.is_dir():
            issues.append({"check": "CHK-05", "severity": "ERROR", "message": f"Missing tier folder: {tier_path}"})
            continue

        data_files = sorted(
            p for p in tier_path.rglob("*")
            if p.is_file() and p.suffix.lower() in (".csv", ".json")
        )
        for fpath in data_files:
            file_hash = sha256_file(fpath)
            try:
                records = load_records_from_file(fpath)
            except Exception as exc:
                issues.append({
                    "check": "CHK-04",
                    "severity": "ERROR",
                    "message": f"Failed to parse {fpath.name}: {exc}",
                })
                continue

            checked_files.append({
                "path": str(fpath.relative_to(staging_dir)).replace("\\", "/"),
                "expected_tier": expected_tier,
                "sha256": file_hash,
                "record_count": len(records),
            })

            for idx, rec in enumerate(records, start=1):
                total_records += 1
                ref = f"{fpath.name}#row{idx}"

                if not isinstance(rec, dict):
                    issues.append({"check": "CHK-04", "severity": "ERROR", "message": f"{ref}: record is not an object"})
                    continue

                # CHK-04: required non-empty fields
                missing = [
                    k for k in REQUIRED_FIELDS
                    if rec.get(k) is None or str(rec.get(k)).strip() == ""
                ]
                if missing:
                    issues.append({
                        "check": "CHK-04",
                        "severity": "ERROR",
                        "message": f"{ref}: missing required field(s): {', '.join(missing)}",
                    })
                    continue

                # Optional sha256 format check
                src_sha = rec.get("source_sha256")
                if src_sha is not None and str(src_sha).strip() != "":
                    if not SHA256_RE.match(str(src_sha).strip().lower()):
                        issues.append({
                            "check": "CHK-04",
                            "severity": "ERROR",
                            "message": f"{ref}: invalid source_sha256 format",
                        })

                # fiscal_year check
                try:
                    fy = int(str(rec["fiscal_year"]).strip())
                    if not (2000 <= fy <= 2100):
                        raise ValueError("out of range")
                except ValueError:
                    issues.append({
                        "check": "CHK-04",
                        "severity": "ERROR",
                        "message": f"{ref}: invalid fiscal_year {rec['fiscal_year']!r}",
                    })
                    continue

                # reported_at check
                rep = str(rec["reported_at"]).strip()
                if not DATE_RE.match(rep):
                    issues.append({
                        "check": "CHK-04",
                        "severity": "ERROR",
                        "message": f"{ref}: reported_at must start with YYYY-MM-DD, got {rep!r}",
                    })

                # stage check
                stage = str(rec["stage"]).strip().upper()
                if stage not in VALID_STAGES:
                    issues.append({
                        "check": "CHK-04",
                        "severity": "ERROR",
                        "message": f"{ref}: invalid stage {stage!r}; expected one of {VALID_STAGES}",
                    })
                    continue

                # CHK-05: strict tier isolation (no aggregate-to-detail substitution)
                declared_tier = str(rec["granularity_tier"]).strip().lower()
                if declared_tier != expected_tier:
                    issues.append({
                        "check": "CHK-05",
                        "severity": "ERROR",
                        "message": (
                            f"{ref}: tier mismatch/substitution blocked — file is under '{folder_name}/' "
                            f"(expects '{expected_tier}') but record declares '{declared_tier}'"
                        ),
                    })
                    continue

                # exact decimal amount
                amt_raw = str(rec["amount"]).strip()
                if not AMOUNT_RE.match(amt_raw):
                    issues.append({
                        "check": "CHK-04",
                        "severity": "ERROR",
                        "message": f"{ref}: invalid non-negative decimal amount {amt_raw!r} (no thousands separators)",
                    })
                    continue
                try:
                    amt = Decimal(amt_raw)
                except InvalidOperation:
                    issues.append({"check": "CHK-04", "severity": "ERROR", "message": f"{ref}: unparseable amount {amt_raw!r}"})
                    continue

                if declared_tier in ("aggregate", "detail"):
                    key = (
                        declared_tier,
                        fy,
                        str(rec["skpd_code"]).strip(),
                        str(rec["program_code"]).strip(),
                        str(rec["activity_code"]).strip(),
                        str(rec["subactivity_code"]).strip(),
                        str(rec["account_code"]).strip(),
                    )
                    grouped[key][stage] += amt

    if total_records == 0:
        msg = "No staging CSV/JSON records found (fresh/unpopulated staging)."
        if allow_empty:
            warnings.append({"check": "CHK-04", "severity": "WARN", "message": msg})
        else:
            issues.append({"check": "CHK-04", "severity": "ERROR", "message": msg + " Fail-closed."})

    # Reconciliation checks CHK-01, CHK-02, CHK-03 strictly within identical (tier, fiscal_year, codes...)
    for key, stages in sorted(grouped.items()):
        key_label = "/".join(str(x) for x in key)

        # CHK-01: Ceiling Consistency (KUA-PPAS -> RKA -> APBD)
        if "KUA-PPAS" in stages and "RKA" in stages:
            if stages["RKA"] > stages["KUA-PPAS"]:
                issues.append({
                    "check": "CHK-01",
                    "severity": "ERROR",
                    "message": f"{key_label}: RKA ({stages['RKA']}) exceeds KUA-PPAS ceiling ({stages['KUA-PPAS']})",
                })
        if "KUA-PPAS" in stages and "APBD" in stages:
            if stages["APBD"] > stages["KUA-PPAS"]:
                issues.append({
                    "check": "CHK-01",
                    "severity": "ERROR",
                    "message": f"{key_label}: APBD ({stages['APBD']}) exceeds KUA-PPAS ceiling ({stages['KUA-PPAS']})",
                })
        if "RKA" in stages and "APBD" in stages and stages["APBD"] != stages["RKA"]:
            warnings.append({
                "check": "CHK-01",
                "severity": "WARN",
                "message": f"{key_label}: APBD ({stages['APBD']}) differs from RKA ({stages['RKA']}); confirm documented amendment",
            })

        # CHK-02: Appropriation Alignment (APBD -> DPA)
        if "APBD" in stages and "DPA" in stages:
            if stages["DPA"] != stages["APBD"]:
                issues.append({
                    "check": "CHK-02",
                    "severity": "ERROR",
                    "message": f"{key_label}: DPA ({stages['DPA']}) does not match APBD ({stages['APBD']})",
                })

        # CHK-03: Realization Variance (DPA -> REALISASI)
        if "DPA" in stages and "REALISASI" in stages:
            variance = stages["REALISASI"] - stages["DPA"]
            if variance > Decimal("0"):
                issues.append({
                    "check": "CHK-03",
                    "severity": "ERROR",
                    "message": f"{key_label}: REALISASI ({stages['REALISASI']}) exceeds DPA ({stages['DPA']}) by {variance}",
                })

    return {
        "total_files": len(checked_files),
        "total_records": total_records,
        "reconciled_keys": len(grouped),
        "checked_files": checked_files,
        "issues": issues,
        "warnings": warnings,
    }


def main(argv=None) -> int:
    parser = argparse.ArgumentParser(description="PI M09 fail-closed staging and manifest validator")
    parser.add_argument("--manifest", required=True, help="Path to m09-manifest.json")
    parser.add_argument("--staging-dir", required=True, help="Path to M09 staging directory")
    parser.add_argument("--allow-empty", action="store_true", help="Allow empty staging directory for install smoke check")
    parser.add_argument("--output-json", help="Optional path to write deterministic JSON validation report")
    args = parser.parse_args(argv)

    try:
        manifest_path = Path(args.manifest)
        staging_dir = Path(args.staging_dir)
        manifest_issues = validate_manifest(manifest_path)
        staging_result = validate_staging(staging_dir, allow_empty=args.allow_empty)
    except Exception as exc:
        print(f"[ERROR] Validator runtime failure: {exc}", file=sys.stderr)
        return 1

    all_issues = manifest_issues + staging_result["issues"]
    passed = len(all_issues) == 0

    report = {
        "module": "M09",
        "validator": "validate-m09-staging.py",
        "timestamp_utc": dt.datetime.now(dt.timezone.utc).isoformat(),
        "status": "PASS_UNADMITTED" if passed else "FAIL_CLOSED",
        "qualified": False,  # Qualification requires full source checklist + independent review
        "numeric_admission": 0,
        "production_admission": "DENIED",
        "operational_status": "OPERATIONAL_HOLD",
        "counted_gate": "CLOSED",
        "frozen_protocol": "CB22-v1.0",
        "summary": {
            "total_files": staging_result["total_files"],
            "total_records": staging_result["total_records"],
            "reconciled_keys": staging_result["reconciled_keys"],
            "error_count": len(all_issues),
            "warning_count": len(staging_result["warnings"]),
        },
        "checked_files": staging_result["checked_files"],
        "issues": all_issues,
        "warnings": staging_result["warnings"],
    }

    encoded = json.dumps(report, indent=2, ensure_ascii=False)
    if args.output_json:
        out_path = Path(args.output_json)
        out_path.parent.mkdir(parents=True, exist_ok=True)
        out_path.write_text(encoded + "\n", encoding="utf-8")

    print(encoded)
    return 0 if passed else 2


if __name__ == "__main__":
    raise SystemExit(main())
