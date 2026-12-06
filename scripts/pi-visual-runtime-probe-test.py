"""Offline controls for the existing visual dependency probe; no owner access."""
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

SPEC = importlib.util.spec_from_file_location("probe", Path(__file__).parent / "pi-visual-runtime-probe.py")
probe = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(probe)


class ProbeBindingTest(unittest.TestCase):
    def test_identical_bytes_at_different_paths_are_not_same_binding(self):
        with tempfile.TemporaryDirectory() as tmp:
            a = Path(tmp) / "a"
            b = Path(tmp) / "b"
            a.write_bytes(b"same")
            b.write_bytes(b"same")
            self.assertTrue(probe.same_executable(probe.executable_pin(a), probe.executable_pin(a)))
            self.assertFalse(probe.same_executable(probe.executable_pin(a), probe.executable_pin(b)))
            self.assertFalse(probe.same_executable({}, {}))

    def test_missing_php_context_is_not_binding_pass(self):
        self.assertEqual("PHP_BINDING_NOT_OBSERVED", probe.php_bindings(None, None, None, {})["state"])

    def test_php_resolver_match_and_negative_controls(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            names = ["tesseract", "pdftoppm", "pdfimages", "pdftotext", "pdfinfo", "python"]
            paths = {n: str(root / n) for n in names}
            for name, path in paths.items():
                Path(path).write_bytes(name.encode())
            php = root / "php"
            autoload = root / "autoload.php"
            php.write_bytes(b"PHP")
            autoload.write_bytes(b"autoload")
            engines = {n: {"state": "AVAILABLE_UNQUALIFIED", "binding": "WORKER_PATH",
                           "executable_pin": probe.executable_pin(paths[n])} for n in names if n != "python"}
            with patch.object(probe, "run", return_value={"state": "PASS", "output": json.dumps(paths)}):
                result = probe.php_bindings(php, autoload, paths["python"], engines)
                self.assertEqual("PHP_PATH_BINDING_MATCH", result["state"])
                Path(paths["pdfinfo"]).write_bytes(b"wrong pdfinfo")
                self.assertIn("pdfinfo:PHP_PYTHON_RESOLVER_MISMATCH",
                              probe.php_bindings(php, autoload, paths["python"], engines)["holds"])
                Path(paths["pdfinfo"]).write_bytes(b"pdfinfo")
                engines["tesseract"]["binding"] = "EXPLICIT_AUDIT_ONLY"
                self.assertIn("tesseract:EXPLICIT_OVERRIDE_NOT_WORKER_BINDING",
                              probe.php_bindings(php, autoload, paths["python"], engines)["holds"])
                engines["tesseract"]["binding"] = "WORKER_PATH"
                Path(paths["pdftoppm"]).write_bytes(b"changed")
                self.assertIn("pdftoppm:PHP_PYTHON_RESOLVER_MISMATCH",
                              probe.php_bindings(php, autoload, paths["python"], engines)["holds"])
            with patch.object(probe, "run", return_value={"state": "PASS", "output": "{}"}):
                self.assertEqual("PHP_BINDING_HOLD", probe.php_bindings(php, autoload, paths["python"], engines)["state"])


if __name__ == "__main__":
    unittest.main()
