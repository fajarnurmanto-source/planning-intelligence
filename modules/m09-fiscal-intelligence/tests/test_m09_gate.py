#!/usr/bin/env python3
"""
Unit tests for PI M09 (Fiscal Intelligence) v2.0 installation package.
Uses Python stdlib unittest only. Leaves zero temporary artifacts behind.
"""

import importlib.util
import sys

sys.dont_write_bytecode = True
import json
import tempfile
import unittest
from pathlib import Path

PKG_ROOT = Path(__file__).resolve().parent.parent
VALIDATOR_PATH = PKG_ROOT / "scripts" / "validate-m09-staging.py"
MANIFEST_PATH = PKG_ROOT / "m09-manifest.json"
RULEPACK_PATH = PKG_ROOT / "rulepack" / "m09-rulepack-v0.2.json"
SCHEMA_PATH = PKG_ROOT / "rulepack" / "m09-staging-schema.json"

spec = importlib.util.spec_from_file_location("validate_m09_staging", VALIDATOR_PATH)
validator = importlib.util.module_from_spec(spec)
spec.loader.exec_module(validator)


def make_staging_dirs(root: Path):
    for sub in ("aggregate", "detail", "cost-units"):
        (root / sub).mkdir(parents=True, exist_ok=True)


def make_record(stage: str, amount: str, tier: str = "detail") -> dict:
    return {
        "fiscal_year": 2026,
        "stage": stage,
        "skpd_code": "1.01.0.00.0.00.01",
        "program_code": "1.01.02",
        "activity_code": "1.01.02.2.01",
        "subactivity_code": "1.01.02.2.01.0001",
        "account_code": "5.1.02.01.01.0024",
        "amount": amount,
        "granularity_tier": tier,
        "source_file": f"sample_{stage.lower()}.csv",
        "reported_at": "2026-12-18",
    }


class TestM09PackageIntegrity(unittest.TestCase):
    def test_manifest_guards_locked(self):
        issues = validator.validate_manifest(MANIFEST_PATH)
        self.assertEqual(issues, [], f"Manifest guard violations: {issues}")

    def test_rulepack_and_schema_valid_json(self):
        rp = json.loads(RULEPACK_PATH.read_text(encoding="utf-8"))
        sc = json.loads(SCHEMA_PATH.read_text(encoding="utf-8"))
        self.assertEqual(rp["frozen_protocol"], "CB22-v1.0")
        self.assertFalse(rp["granularity_policy"]["allow_aggregate_to_detail_substitution"])
        self.assertEqual(len(rp["checks"]), 6)
        self.assertIn("granularity_tier", sc["required"])

    def test_manifest_tamper_fails_closed(self):
        data = json.loads(MANIFEST_PATH.read_text(encoding="utf-8"))
        data["counted_gate"] = "OPEN"
        data["guards"]["numeric_admission"] = 1
        with tempfile.TemporaryDirectory() as tmp:
            p = Path(tmp) / "m09-manifest.json"
            p.write_text(json.dumps(data), encoding="utf-8")
            issues = validator.validate_manifest(p)
            self.assertGreaterEqual(len(issues), 2)

    def test_empty_staging_fails_closed_by_default(self):
        with tempfile.TemporaryDirectory() as tmp:
            staging = Path(tmp) / "staging"
            make_staging_dirs(staging)
            res = validator.validate_staging(staging, allow_empty=False)
            self.assertTrue(any(i["check"] == "CHK-04" for i in res["issues"]))

            res_smoke = validator.validate_staging(staging, allow_empty=True)
            self.assertEqual(res_smoke["issues"], [])
            self.assertTrue(any(w["check"] == "CHK-04" for w in res_smoke["warnings"]))

    def test_valid_compatible_detail_chain_passes_structural_only(self):
        with tempfile.TemporaryDirectory() as tmp:
            staging = Path(tmp) / "staging"
            make_staging_dirs(staging)
            records = [
                make_record("KUA-PPAS", "1000000.00", "detail"),
                make_record("RKA", "950000.00", "detail"),
                make_record("APBD", "950000.00", "detail"),
                make_record("DPA", "950000.00", "detail"),
                make_record("REALISASI", "800000.50", "detail"),
            ]
            (staging / "detail" / "slice.json").write_text(json.dumps(records), encoding="utf-8")
            rc = validator.main([
                "--manifest", str(MANIFEST_PATH),
                "--staging-dir", str(staging),
            ])
            self.assertEqual(rc, 0)

    def test_aggregate_to_detail_substitution_blocked(self):
        with tempfile.TemporaryDirectory() as tmp:
            staging = Path(tmp) / "staging"
            make_staging_dirs(staging)
            bad = [make_record("APBD", "500000.00", "aggregate")]
            (staging / "detail" / "wrong_tier.json").write_text(json.dumps(bad), encoding="utf-8")
            res = validator.validate_staging(staging)
            self.assertTrue(any(i["check"] == "CHK-05" for i in res["issues"]))

    def test_unclassified_root_file_blocked(self):
        with tempfile.TemporaryDirectory() as tmp:
            staging = Path(tmp) / "staging"
            make_staging_dirs(staging)
            (staging / "loose.json").write_text("[]", encoding="utf-8")
            res = validator.validate_staging(staging, allow_empty=True)
            self.assertTrue(any(i["check"] == "CHK-05" for i in res["issues"]))

    def test_dpa_mismatch_and_over_realization_and_ceiling_exceeded(self):
        with tempfile.TemporaryDirectory() as tmp:
            staging = Path(tmp) / "staging"
            make_staging_dirs(staging)
            records = [
                make_record("KUA-PPAS", "1000.00", "detail"),
                make_record("RKA", "1200.00", "detail"),
                make_record("APBD", "1100.00", "detail"),
                make_record("DPA", "1050.00", "detail"),
                make_record("REALISASI", "1060.00", "detail"),
            ]
            (staging / "detail" / "bad_chain.json").write_text(json.dumps(records), encoding="utf-8")
            res = validator.validate_staging(staging)
            checks = {i["check"] for i in res["issues"]}
            self.assertIn("CHK-01", checks)
            self.assertIn("CHK-02", checks)
            self.assertIn("CHK-03", checks)

    def test_csv_semicolon_delimiter_supported(self):
        with tempfile.TemporaryDirectory() as tmp:
            staging = Path(tmp) / "staging"
            make_staging_dirs(staging)
            csv_text = (
                "fiscal_year;stage;skpd_code;program_code;activity_code;subactivity_code;"
                "account_code;amount;granularity_tier;source_file;reported_at\n"
                "2026;APBD;1.01;1.01.02;1.01.02.2.01;1.01.02.2.01.0001;5.1.02;250000.00;aggregate;portal.csv;2026-12-18\n"
                "2026;DPA;1.01;1.01.02;1.01.02.2.01;1.01.02.2.01.0001;5.1.02;250000.00;aggregate;portal.csv;2026-12-18\n"
            )
            (staging / "aggregate" / "portal.csv").write_text(csv_text, encoding="utf-8-sig")
            res = validator.validate_staging(staging)
            self.assertEqual(res["issues"], [])
            self.assertEqual(res["total_records"], 2)

    def test_sha256sums_file_matches_all_entries(self):
        sums_file = PKG_ROOT / "SHA256SUMS.txt"
        self.assertTrue(sums_file.is_file(), "SHA256SUMS.txt missing")
        checked = 0
        for line in sums_file.read_text(encoding="utf-8").splitlines():
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            expected, rel = line.split("  ", 1)
            target = PKG_ROOT / rel
            self.assertTrue(target.is_file(), f"Missing listed file: {rel}")
            actual = validator.sha256_file(target)
            self.assertEqual(actual, expected, f"Checksum mismatch for {rel}")
            checked += 1
        self.assertGreater(checked, 10)


if __name__ == "__main__":
    unittest.main(verbosity=2)
