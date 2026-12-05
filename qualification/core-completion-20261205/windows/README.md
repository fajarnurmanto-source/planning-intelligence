# Windows visual qualification — 5 December 2026

Source checkpoint f67e20f7b2de4f640c74629b3e22f873cefddf04; existing extractor/adapters unchanged. New source is a standard-library read-only runtime probe plus optional PI_RASTER_FIXTURE_FONT in the existing fixture (Linux default unchanged). No new OCR engine, application settings, account, DB, APP_KEY, launcher, service, OS package, global Python package or installed model was changed.

## Observed Windows worker binding

`probe-worker-path.json` records current command environment: Tesseract absent from PATH; Python 3.14.7 has Pillow 12.3.0 but no cv2/NumPy. `probe-explicit-installed-tesseract.json` records existing Program Files Tesseract 5.5.3.20260724 with eng/osd only; ind missing. Default PATH pdftoppm is Codex-bundled Poppler 26.11.0, while pdfimages is WinGet Poppler 26.09.0. These are direct host probes, not evidence of the protected PHP worker process environment.

## Isolated Windows proof

Disposable QA directory: `%TEMP%\pi-document-windows-qa-20261205`. Exact PyPI wheel hashes verified against public PyPI JSON metadata; requirements lock restricts Windows amd64/Python 3.14. Retained existing OpenCV 4.10 implementation (headless 4.10.0.84 binary); NumPy 2.3.5 supplies a Python 3.14 wheel; Pillow 12.3.0 matches existing host. No source build or global install. Official tessdata_fast commit 87416418657359cb625c412a48b6e1d6d41c29bd models were downloaded into QA only and hashed. Observed model identity is not a security approval. Probe includes model/config/executable/adapter identities.

Actual existing PHP extractor outputs are retained. Regular 9/9 physical cells and 4/4 role/year/unit relations PASS; merged 10/10 physical cells and 4/4 relations PASS. Official original Gunungkidul SHA BA65A1F5700187720A7F0712C1AD072168ED61DD81FA42B091410416C124C3CF, p83 selected unit/value tuples 6/6 PASS. Whole-page 207 words, 99 mapped, 108 held; alternate crop words **144** on Windows versus accepted Linux 145. Different renderer/OCR binaries may change other lexemes; this is selected-scope agreement, not byte-exact cross-OS or whole-page accuracy. Indicator binding/year remains unassessed. The original PDF is retained only in disposable QA, not committed.

Existing GitHub raster run 47466883119 / job 145505777200 is completed SUCCESS at b0938e6e. Actual log confirmed regular9/9, merged10/10, p83 6/6 and p81 2/8 HOLD, Kukar 472 words retained/grid HOLD. Accepted Windows/Linux regression 270 tests/1951 assertions, Metro raw/semantic and previous replay evidence are unchanged and were not rerun.

## Reproduction prerequisites

Invoke `python -B scripts/pi-visual-runtime-probe.py` under the exact intended worker environment; optional explicit engine paths are audit only and do not reconfigure the worker. Capability availability never means production acceptance. The probe never installs or fetches anything.

To reproduce isolated QA: create a temp venv using existing Python3.14.7; install `requirements-win-amd64-py314.lock` with pip `--require-hashes --only-binary=:all: --no-deps`. Add only this subprocess environment's venv Scripts and installed Tesseract folder to PATH; set this subprocess TESSDATA_PREFIX to QA tessdata containing all three pinned models **and configs/tsv**. Existing adapter chooses python3 before python: create a QA-local `venv\Scripts\python3.exe` copy of the venv's python.exe so it selects these packages (do not change system aliases). Use PI_RASTER_FIXTURE_FONT=C:\Windows\Fonts\DejaVuSans.ttf for the existing fixture, then existing scripts/pi-raster-table.php. No persistent environment changes.

The first isolated extraction correctly stopped PI_VISUAL_TSV_HEADER_HOLD: models-only TESSDATA_PREFIX lacked configs/tsv, and Tesseract exited0 with plain text. Copying the existing installed configs/tsv (tessedit_create_tsv 1) into QA fixed the prerequisite without weakening parsing. A temp venv alone also does not override the python3 Windows alias. Both conditions are explicit package preparation prerequisites.

## License and security scope

OpenCV core Apache2; opencv-python packaging MIT, bundled third-party notices retained from wheel; NumPy BSD3 and bundled notices; Pillow MIT-CMU; tessdata Apache2 (official LICENSE retained). Headless CPU processing avoids GUI services and paid APIs; existing morphology API exercised on Python3.14/Windows x64. No PHP replacement was warranted. Retained wheel licenses are evidence, not an assessment of every transitive binary. Vulnerability/package provenance review, full Tesseract DLL/Poppler distribution pinning and supported production deployment packaging are OPEN. This QA uses an older OpenCV version to preserve qualified implementation; release security policy must independently approve or upgrade it and requalify affected behavior.

## Terminal holds and release prerequisites

Protected original 8820 worker remains untouched and NOT QUALIFIED. Global installed Tesseract still lacks Indonesian and PATH binding; global Python still lacks cv2/NumPy. The working QA environment is not production deployment. Owner-approved package installation/binding, exact supported engine+DLL+model manifest, security assessment, runtime access/retention/backup/recovery acceptance, protected deployment backup/rollback, and authenticated owner acceptance remain prerequisites. Preserve p81 and other unresolved semantic HOLDs. Numeric admission0, production DENIED. No canonical milestone closure is asserted.
