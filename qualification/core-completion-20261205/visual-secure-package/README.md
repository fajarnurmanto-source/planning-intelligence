# Isolated visual package candidate — 5 December 2026

Actual selected OCR functional PASS; release **EXTERNAL_PACKAGE_SECURITY_HOLD**. No production/runtime/launcher/environment/ACL change. Workspace package is QA only, not a selected permanent production location. Binaries and solver cache are ignored; evidence, lock, manifests and license texts retained.

Tesseract **5.5.5** supersedes proposed 5.5.4: official November 26 release fixes nine additional security advisories. Official micromamba 2.10.0 executable downloaded from mamba-org release, SHA256 matched GitHub asset digest. Mature libmamba strict conda-forge solver installed 31 packages including Tesseract, Leptonica 1.87.0, complete declared codec/library dependencies, UCRT and VC runtime. No custom dependency resolver or source build. Native package metadata, exact URL+MD5 explicit lock and independent SHA256 manifest retained. Package/legal attribution includes GPL libarchive; deployment/distribution licensing must be reviewed for the actual delivery form.

Candidate existing locked PyPI wheels OpenCV Headless4.14.0.94 and NumPy2.5.5 installed with require-hashes into a new isolated Python3.14.7 venv. No Pillow runtime. Existing official tessdata_fast models at commit87416418657359cb625c412a48b6e1d6d41c29bd plus TSV config copied only after hash validation. All three model pins and TSV match. Inventory captures261 native executable/DLL files,36 Python native files,561 retained renderer distribution files,4 model/config files,62 license files, wheel SHA256 and adapter identities. Solver dependency closure is not a claim that every optional DLL load path or every codec is security certified.

Actual pinned Gunungkidul original p83,148pages: **6/6 independent selected unit/value tuples exact**,216 whole-page words,103 mapped,113 held. Changed OCR differs from old207word result; selected scope retained. Numeric admission0, production DENIED, indicator/year and whole-page accuracy remain unassessed. p81/Kukar unsupported scope untouched. Raw actual output and receipt retained. Explicit absolute Python/Tesseract/renderer binding used without python3 executable copies or inherited PATH selection. Binding tests4/4,5assertions PASS. Initial sandbox-token PHP readability/test-bootstrap failure retained in work history; actual tests run with the standard host token, no permission/ACL change.

## Source binding

VisualDocumentEvidence constructor remains optional and backward compatible; an optional engine map supports python,tesseract,pdftoppm,pdfimages. Subprocess-only PI_VISUAL_PYTHON, PI_VISUAL_TESSERACT, PI_VISUAL_PDFTOPPM, PI_VISUAL_PDFIMAGES also supported. Configured paths must be absolute existing regular files and never silently fall back when invalid. Windows Microsoft/WindowsApps App Execution Alias paths rejected. Default Windows fallback prefers python; POSIX retains python3 first. Explicit binding bypasses PHP ExecutableFinder's suffix/PATH mismatch. No deployment values or permanent configuration written.

## Security hold

Existing Poppler26.09 is retained **only for the exact known pinned QA benchmark**, not approved for processing arbitrary documents. Current public advisory review identifies CVE-2026-107705 password processing overflow and CVE-2026-131846 Splash rendering overflow requiring assessment. Upstream26.12 released December3. Official oschwartz10612 Windows publisher latest still26.09.0-0; actual conda-forge solver request poppler>=26.12 failed unsupported request. Failed solver receipt and official release metadata retained. No ad-hoc DLL patch, custom build or unsafe renderer promotion. Next executable action: obtain maintained Windows package carrying the required upstream fixes and mature closure, verify affected advisories/builds, rerun only renderer-affected pinned OCR, then complete protected package acceptance. No claim that26.12 fixes every current Poppler advisory without verification.

Primary sources inspected:

- https://github.com/tesseract-ocr/tesseract/releases/tag/5.5.5
- https://github.com/tesseract-ocr/tesseract/security/advisories
- https://github.com/mamba-org/micromamba-releases/releases/tag/2.10.0-0
- https://anaconda.org/channels/conda-forge/packages/tesseract
- https://github.com/opencv/opencv/wiki/OpenCV-Change-Logs
- https://github.com/numpy/numpy/releases
- https://poppler.pages.freedesktop.org/poppler-web-page/releases.html
- https://github.com/oschwartz10612/poppler-windows/releases/latest
- https://access.redhat.com/security/cve/cve-2026-107705
- https://www.suse.com/security/cve/CVE-2026-131846.html

Search absence is not proof of no vulnerabilities. No exhaustive advisory certification, production readiness or security clearance asserted.

## Reproduction

Use scripts/pi-secure-visual-package-restore.ps1 with a new explicit QA Destination, existing Python3.14.7 executable, verified micromamba executable and pinned model directory. It restores native exact explicit lock without solving new versions, installs only existing hash-locked runtime wheels and verifies model/config pins. It never selects production location or binds an unapproved renderer. Fresh Python venvs must be created at their final QA location, not moved as relocatable artifacts. Inventory with scripts/pi-secure-visual-package-inventory.py under candidate Python; --package points to the candidate and --poppler points to the full approved-or-QA-only renderer distribution.

The restore script was executed against a new isolated destination:31 archives verified with SHA256 before package linking/hooks, offline native restore, hash-locked wheels and pinned models. Restored261 native files and4 model/config files exactly match the original candidate inventory. Tesseract5.5.5, imports and pip check PASS. Receipt: `restore-validation.json`; renderer deliberately not restored/approved. This reproduces the OCR candidate, not a full security clearance.
