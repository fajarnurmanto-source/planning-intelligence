# Private document archive: operational acceptance gates

Status: NOT READY FOR PROTECTED OWNER CUTOVER. Storage feature defaults disabled. Source development and hosted QA only.

## Verified scope
- Work checkpoint exact CI Windows/Linux 272 tests, 1977 assertions each.
- Archive hardening: Linux 273 tests/1984 assertions; Windows 273 tests/1977 assertions, POSIX-only test skipped. Real raster replay/tamper run47470943746 successful.
- Real browser original Metro: run47471659555 PASS; HTTP preflight, authenticated upload, 8954 fragments, original SHA, replay, logical backup/restore, cross-site CSRF, public-path and viewer controls, mobile. Earlier run47471167822 HTTP500 at setup-status. Isolated hosted QA only.
- No legal/numeric/production admission.

## Mandatory owner gates before enabling
| Gate | Required evidence |
|---|---|
| Root and ACL | Dedicated private storage, not a web/public link or shared writable directory. Windows NTFS ACL verified for only the runtime service identity and explicitly authorized backup operators; deny untrusted write and reparse/junction changes. POSIX chmod is not Windows ACL evidence. |
| Rights and malware | Record local processing authority and rights review. Untrusted original remains quarantined from execution; verify approved malware scanning/handling policy and safe download. Public GET and checkbox do not certify rights or malware safety. |
| Capacity and staging | Set per-tenant capacity and alert thresholds; bounded request size/rate is not a total quota. Inspect orphan stage directories and interrupted writes under controlled maintenance; never automatically delete preserved evidence. |
| Retention | Owner records retention schedule, legal holds, exceptions and reviewer responsibility. 365-day minimum is local default, not statutory retention approval. No automatic deletion. |
| Backup | Same-disk logical copy is not disaster recovery. Approve separate protected backup destination, encryption/access policy, inventory, recovery point and restore drill. |
| Recovery | Demonstrate exact source + catalogue hashes on independent restored media; preserve conflicting/corrupt existing targets for forensic review. |
| Deployment | Explicit owner approval, current dependency/security manifest, backup/rollback, isolated staging, account/DB/config/launcher preservation, feature stays disabled until approval. |
| Browser | Hosted Metro workflow47471659555 PASS for authenticated upload, raw download SHA, replay, backup/restore, unauthorized access, CSRF and viewport; owner operational browser still OPEN. |

No source rights, full corpus accuracy, fiscal or legal authorization inferred. Narrative and generic cross-document semantics remain open.

## Read-only visual dependency binding preflight
Use the existing `scripts/pi-visual-runtime-probe.py` with the intended worker Python and the actual PHP CLI executable and existing `vendor/autoload.php`:

```powershell
& $WorkerPython -B $PinnedProbePath --php $WorkerPhp --autoload $ExistingAutoload --require-worker-binding
```

Require exact observed PHP/Symfony `ExecutableFinder` paths and hashes to match the Python process choices for tesseract, pdftoppm, pdfimages, pdftotext and Python, with no explicit executable override. Exit 3 retains a dependency HOLD. The probe must be executed under the intended worker identity and PATH; an interactive shell is not automatically equivalent. No installation, Laravel bootstrap, database write or OCR execution. `PHP_PATH_BINDING_MATCH` is an observation only, not a signed approval, DLL/package security audit, full model pin acceptance or protected runtime proof. Native WinGet/Scoop/WSL fallback remains unqualified by this comparison. Existing archive gates and explicit protected cutover authorization remain mandatory.

## Capacity source implementation (qualification pending)
Archive HTTP writes require explicit `PI_DOCUMENT_EVIDENCE_ARCHIVE_QUOTA_BYTES`, `PI_DOCUMENT_EVIDENCE_BACKUP_QUOTA_BYTES`, and `PI_DOCUMENT_EVIDENCE_WARNING_PERCENT` policy. Each tenant's active and logical backup namespace is separately bounded by a nonblocking application write lock, complete bounded file inventory including staging/upload/forensic bytes, reservation before temporary and permanent copies, and disk free-space check. Missing policy, incomplete scan, link, busy lock or insufficient quota is HOLD; existing evidence remains readable and no automatic purge occurs. Warning is reported in the write receipt; persistent monitoring and OS-level quota/ACL, off-disk DR, retention and malware/rights policy remain owner gates. Test quotas are disposable QA settings only. Reuse real Metro and attempt exact pinned Sumedang HTML in the same isolated browser test; external change/unavailability remains HOLD, not HTML PASS.

## HTML archive scope (source candidate)
The existing native lexical DOM route remains the default. The explicit `HTML_TABLES` request uses the qualified selected-supported-table route, retains table HOLDs and the original file, records extraction scope in the immutable manifest, and replays that scope. Non-table content is not catalogued in this view. The API rejects the mode for other formats. No full-document completeness or semantic/legal admission is inferred. Prior archive capacity controls passed SEC47482883168; exact new browser/CI qualification pending.

## Hosted HTML roundtrip and operational capacity observation
Exact source 1b6c45bc browser run47483229125 SUCCESS: Sumedang selected HTML tables 14534 fragments, original SHA, replay, backup/restore and safe download; Metro8954 and auth/CSRF/viewer/mobile PASS. SEC47483229297 failed fourth upload request (429, real 3/min budget); preserve throttle and separate invalid-input test. New read-only operator capacity observation reuses the existing archive inventory and quota checks without creating a lock or data. Invoke `php scripts/pi-archive-capacity-readonly.php <existing-absolute-tenant-root> <approved-quota-bytes> <approved-warning-percent>` from an exact candidate with existing vendor autoload. Repeat separately for active and backup roots. Exit 2 HOLD, exit 3 over-limit, exit 0 observation (may be WARNING). No persistent scheduling, no atomic guarantee, no proof of ACL or independent DR. UI displays warning after successful archive write. Exact new qualification pending; no production policy selected.

## Latest exact-source qualification
97afccbc SEC47483745897 PASS Linux287/2098 Windows287/2091 (one POSIX skip); real browser47483745954 PASS Metro8954 and Sumedang14534; durable47483745832 PASS. Read-only capacity observation is qualified in hosted controls. Canonical Integrated Closure Matrix now contains a source-only delta census against recorded pre-M01 and explicitly applied M01 overlay. It is not a protected deployment allowlist or actual Windows parity receipt. Confirm actual runtime files, composer security pins, worker paths, ACL and approved storage/DR policy before any staging/cutover.

## Package parity preflight (source candidate)
Use the canonical 48-file scope in Integrated Closure Matrix with `python -B scripts/pi-document-package-parity-readonly.py --expected-head <exact-checkout-commit>` for candidate validation; add `--owner-root <absolute-existing-root-containing-laravel-and-scripts>` only for read-only owner observation. No runtime start, stop, installation, copying, staging, or environment/DB/credential reading. Git blob pins validate source content; only strict UTF-8 LF/CRLF equivalence is allowed. Composer files compare exact SHA-256 separately against prior owner receipt and candidate; divergence is HOLD or requires reconciliation, never automatic replacement. Exit 0 candidate match or observed scope, 2 preflight error, 3 owner drift/security HOLD. This does not authorize a deployment or certify worker PATH, ACL, source rights, malware handling, storage policy or off-disk recovery. Actual owner context remains OPEN. Prior security source ref could not be fetched; target lock is Laravel13.44.1 and Symfony http-foundation/http-kernel/mailer/routing8.1.12; verify exact owner bytes before any protected dependency change.

## Hosted exact-source staging rehearsal
The existing parity utility passed source-pin and offline controls on Linux/Windows (47484772008). Explicit `--hosted-rehearsal` is restricted to GitHub Actions RUNNER_TEMP, with no owner-root argument. It stages exact candidate bytes for the source delta, reconstructs recorded historical source from locally available exact Git blobs, simulates write failure after first/middle/final file, checks restoration of original files and removal of fixture additions, and verifies protected synthetic environment/database/vendor/launcher/archive sentinels. Composer files remain observation-only; compare exact candidate SHA-256 with recorded owner receipt, not assumed current owner bytes. New CI pending; does not exercise actual owner Windows process, crash/power-loss recovery, service restart, full application staging or deploy authorization.

## Exact source overlay qualification and interruption rehearsal
Both Linux and Windows run47485235093 passed exact 35-file source staging (419635 bytes) and rollback after writes1/17/35 with seven synthetic protected objects; candidate Composer hashes exactly match recorded owner acceptance hashes. Current owner remains unobserved. New hosted-only child process interruption controls persist intent and staged bytes, terminate with os._exit before replace/after replace/after APPLIED, validate journal, backup and entire fixture inventory before recovery, and verify exact original inventory after recovery. Qualification pending. This is not a real power-loss or live-process cutover/recovery tool, and does not authorize any owner mutation. Jateng original pinned selected structure173/173 and semantics44/44 (16 expected holds) qualified run47485396709; no general semantic certification.

## Consolidated read-only owner preflight
Qualified source 55d4477a passed Linux/Windows regression 291 tests, real Renja 2/2 internal references and browser original/replay/backup/restore on Metro and Sumedang. Use a separate exact checkout (not runtime) of the latest qualified package, existing `pi-document-package-parity-readonly.py --expected-head <exact-sha> --owner-root <actual-parent-containing-laravel>` and existing `pi-visual-runtime-probe.py --php <listener-php> --autoload <owner-laravel/vendor/autoload.php> --require-worker-binding` with the intended Python/PATH. Record exit codes and HOLD reasons, do not install or change PATH. Candidate adapter pins are not deployed adapter proof; source parity observes existing owner adapter paths. No actual owner service identity/ACL or storage policy proof. Observe listener 8820 and private storage volume headroom, do not create archive directories, enable storage or read secrets. Do not deploy until exact scope reconciled and explicit authorization. Existing preflight is read-only, no rollback required.
