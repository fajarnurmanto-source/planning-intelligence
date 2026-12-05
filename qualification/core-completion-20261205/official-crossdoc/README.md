# Official cross-document selected-scope qualification

The frozen reference was authored from rendered original Renja physical page 7,
item 14, and RPJPD physical page 1 before running the relation engine for this
pair. It expects one explicit citation of Peraturan Daerah Kota Yogyakarta
4/2024. This is a relevant planning-document legal-foundation citation, not a
claim that all relations or the legal applicability are independently verified.

The source is the established 141-page official Renja corpus. The 184-page
target reuses the existing local official original and was independently
downloaded from its public JDIH URL; the bytes match exactly. Source URLs,
original hashes, page counts and rendered-page hashes are in
`frozen-reference.json`. No full source PDFs or extracted catalogues are stored
in Git.

Run from `laravel` using the existing installed dependencies, with the original
PDFs available locally:

```powershell
$env:PI_CROSSDOC_SOURCE='absolute/path/to/renja.pdf'
$env:PI_CROSSDOC_TARGET='absolute/path/to/rpjpd.pdf'
php -d memory_limit=768M vendor/bin/phpunit -c phpunit.xml ../qualification/core-completion-20261205/official-crossdoc/OfficialCrossDocumentQualificationTest.php --do-not-cache-result
```

The helper checks the frozen byte pins before processing, uses a new temporary
private disk, an unsaved test user and an in-memory database configuration,
uploads copied original bytes through the authenticated archive HTTP endpoint,
then selects the target through the existing `reference_targets[]` API. It
checks missing-target, foreign-tenant and tampered-target controls and source
preservation. `http-receipt.json` is emitted only after all checks pass. The
temporary private archive is retained as QA evidence, including its deliberately
tampered target; it is not an operational or disaster-recovery archive.

The completed Windows run passed 1 test / 25 assertions in 3254 ms. It read all
9479 source and 7969 target native fragments (17448 total), produced nine
relations, and matched the single independently selected citation exactly at
`pdf#page=7/line=33`. The remaining relations are not independently scored.

The 768 MiB memory limit is process-only qualification configuration: the first
128 MiB run exhausted PHP memory while encoding the complete actual catalogue.
No protected runtime configuration was changed. Intermediate attempts exposed
a Windows test-fixture artifact: `UploadedFile::fake()` retains an open tmpfile
handle, leaving deleted upload entries pending during quota enumeration. Closed
temporary copies with `UploadedFile(test=true)` reproduce actual upload file
lifecycle and pass existing quota checks. No production quota checks were
weakened; no failed attempt is credited as acceptance.

All original bytes, local-processing rights boundaries, numeric admission zero,
legal-effect assessment and production admission DENIED remain in force.
