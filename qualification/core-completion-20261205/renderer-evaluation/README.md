# Bounded alternate renderer evaluation — 5 December 2026 WIB

Decision: **NOT ADOPTED — SELECTED_SCOPE_REGRESSION_HOLD**. This is disposable QA, not a second application renderer. Application engines were unchanged.

pypdfium2 5.15.2 Windows AMD64 was installed in a fresh isolated venv with exact PyPI SHA256, alongside the qualified locked OpenCV 4.14.0.94 / NumPy 2.5.5 wheels. No Pillow, source build, global installation or owner configuration change. The wheel includes PDFium 159.0.8149.0. Upstream describes permissive licensing; deployment license/security clearance is not asserted here.

The same hash-pinned official 148-page Gunungkidul PDF, physical page 83, was rendered at maximum 3,200 pixels through the existing PDFium API and NumPy bitmap, saved with OpenCV. Original SHA remains unchanged; raster SHA and dimensions are in render-receipt.json. A repeated render during a failed helper argument-check attempt produced the identical raster SHA; rendering duration is not used as a performance comparison. The unchanged Laravel visual/grid/target-pair engines processed this raster once with Tesseract 5.5.5 and pinned models.

Result: seven emitted target pairs; only **1/6 independently selected ordered unit/raw tuples exact**, 219 whole-page words, 116 mapped and 103 held. This regresses against the qualified Poppler pinned-QA result of 6/6, 216 words, 103 mapped and 113 held. This is a bounded interaction between rendering and the existing grid/OCR engine, not general PDFium accuracy. No reference-guided tuning, row shifts, dropping the extra candidate or denominator change. No end-to-end PDF application integration is claimed: QA PNG provenance remains separate from its explicit original-PDF/page/render receipt.

Upstream warns against untrusted input without isolation. A fresh wheel/import or absence of wrapper advisories does not certify bundled PDFium/codecs or the protected worker. No runtime renderer was replaced or promoted; security HOLD was not waived. Poppler remains QA-only pending a maintained verified fix or actually qualified replacement. Do not build a parallel production renderer from this failed candidate.

Reproduce rendering with this isolated Python environment: `render.py --source <existing-pinned-original.pdf>`. Use existing `scripts/pi-raster-table.php` on the PNG and SHA with `--cell-view`, qualified explicit OCR/grid paths and pinned models; compare the existing independent reference. Raw output and selected receipt retain the failed scope.

Sources: [release](https://github.com/pypdfium2-team/pypdfium2/releases/tag/5.15.2), [wheel](https://pypi.org/project/pypdfium2/5.15.2/), [upstream isolation warning](https://pypdfium2.readthedocs.io/en/stable/changelog.html), [API](https://pypdfium2.readthedocs.io/en/stable/python_api.html).

Numeric admission 0; legal NOT_ASSESSED; production DENIED. No owner mutation.
