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

## Actual owner preflight observation
Owner-supplied PowerShell at55d4477a observed 47/48 known source states, exact Composer hashes match, one unknown NativePdfAnnexIntelligence.php drift (actual hash not yet reported). R107 prior deployed reference1f0620fb Git blob3208874fc086596802fdc8421080f29e43e20e52, recorded predecessor3652edf8b72ed90b45e5f15f9810c3691b5e326e, current target94c7cb9a8b9c59157785e36346a6c3b57e260bc2. Do not overwrite unknown local changes. No listener at8820; visual probe exit2 because PHP argument missing, not dependency qualification. If listener absent, separately observe historical approved PHP CLI path with existing autoload (not proof of actual worker identity), no start/restart. Fingerprint only, no secrets or file contents. Latest runtime source ee1234c6 regression47490033012 PASS292 tests both OS, staging/rollback PASS; browser workflow47490032993 SUCCESS, detailed receipt unavailable. Owner acceptance still OPEN.

## Owner predecessor reconciliation
Owner SHA256 4721CEA65C4F66097B5991D289C92D5F28542AF3BAB89A8D1841C0CA8BB0B043 matches exact CRLF rendering of accepted R107 source 1f0620fbf0c2571a6b8aa13fe5a719c0ca8da24b (Git blob 3208874fc086596802fdc8421080f29e43e20e52). Corrected only the historical predecessor in the existing canonical source census, not the target or owner's file. Prior 47/48 receipt plus exact hash identifies all 48 known source states (21 additions,14 replacements,11 target matches,2 security matches). Recheck current bytes before writes. The previous multiline Python -c fingerprint failed after SHA256 was printed; no further fingerprint needed. Corrected historical rehearsal pending CI. CLI visual dependency observation and actual worker, ACL, rights and off-disk DR remain open; no deployment authorized.

## Owner CLI dependency receipt
Owner CLI exit3: actual PHP/Autoload observed; Poppler26.09.0 pdftoppm/pdfimages/pdftotext resolve same bytes. Python3.14.7 available but PHP resolver missing; WindowsApps python3 alias; Tesseract not on PATH, cv2/NumPy unavailable, Pillow12.3.0 imported; models/config not observed. Prior isolated Windows QA pins in existing qualification directory are reuse candidates only. Check existing venv/python3, Tesseract and model/config hashes before scoped invocation. Restore process PATH/TESSDATA_PREFIX, no global changes, install or restart. Prior renderer26.11 differs from observed consistent WinGet26.09, so affected raster scope needs requalification with final binding. Temporary QA cannot itself be permanent protected worker; full security and operational approval remain OPEN. No protected mutation.

## Owner isolated QA binding and focused qualification
Owner isolated CLI probe exit0, no holds, all PHP path resolution matches, existing file pins match, models/config and package imports observed; environment restored. Regression47491388725 PASS293 tests both OS and corrected historical R107 predecessor staging/rollback. Synthetic cross-document HTTP unique/ambiguous/foreign/missing/tampered controls PASS. Existing raster CLI gains explicit QA-only --qa-autoload= path to reuse existing vendor dependencies while forcing App classes from candidate source, no Laravel bootstrap. New scripts/pi-windows-raster-qa.ps1 checks pinned existing environment and original p83 selected reference with WinGet26.09 renderer. Not executed/qualified yet, no installation or source download, no protected mutation. Actual protected worker/security and operational policies still open.

## Owner raster acceptance and dependency security gate
Owner e92c55c3 real p83 selected reference6/6, 207 words99 mapped108 held, pinned original SHA, Poppler26.09.0, raw raster7B8017D585A796377E1FA3863BC40AF253C441A8C72C711DF2BB65E76390D4A6; environment restored and no protected runtime mutation. Hosted raster47492134584 SUCCESS. Preserve this functional receipt. Public upstream review 5 Dec 2026 identifies OpenCV CVE-2025-53644 and CVE-2026-135290, Tesseract GHSA-96jm-jc65-f968 (crafted traineddata), Pillow DHI-dfrz-3ysd-cuer-ynrl (bundled OpenJPEG). Exact package patch status, applicability and full dependency security remain OPEN; do not promote temporary QA to untrusted production worker. Existing adapters use cv2/NumPy, Pillow generates QA fixtures. Preserve QA lock, resolve supported binary-only approved candidate, review native dependencies, restrict traineddata/config to pinned immutable model files, least privilege and quarantine. Requalify only affected scope after actual package change. Full security review and actual owner storage ACL/rights/retention/independent recovery policies still required. No deployment authorized.

## Candidate binary package preparation
Public PyPI file metadata pins two Windows AMD64 Python3.14 candidate wheels (OpenCV headless4.14.0.94, NumPy2.5.5); no Pillow required for the existing runtime grid adapter. Existing QA lock and successful p83 receipt retained. New hosted-only workflow uses disposable venv, requires exact binary hashes, no dependency resolution, offline installation, pip check, native library/license inventory, regular/merged independent geometry and tamper HOLD with existing adapter. Does not certify security, actual OCR, Tesseract, Poppler or protected worker. Tesseract5.5.4 upstream security patch available, conda-forge Windows build identified but full native dependency closure not established; no acquisition or activation. No owner mutation. Do not approve protected deployment solely on candidate compatibility.

## Consolidated operational observations (source candidate)
New `scripts/pi-archive-owner-operational-preflight.ps1 -OwnerLaravel <actual-existing-root> [-IndependentBackupRoot <owner-selected-existing-or-planned-local-directory>]` is read-only. Reports default private archive/logical backup path status and ACL on nearest existing ancestor only if root absent; refuses reparse points, classifies ACL principals without names/SIDs, reports actual listener-owner observation (no start), filesystem/free-space/disk association, optional separate backup root overlap and same-disk HOLD, and Defender status without scanning. Does not read .env, config cache, credentials, database, archive contents; creates no directories, modifies no ACL or policy. Distinct disk numbers do not prove independent DR; no effective-access, malware, rights, retention, quota, encryption or recovery approval. Source candidate not executed or independently Windows-qualified. Keep feature disabled pending explicit owner policy and protected acceptance. Existing successful CLI and raster receipts retained.


## Integrated source qualification and owner decision package — 5 December 2026 WIB

The actual read-only preflight is saved at `qualification/core-completion-20261205/operations/owner-preflight.json`. Port8820 had no listener; worker identity cannot be inferred from the interactive account. No service start/restart was performed. Source-default archive and backup roots were absent; only their existing ancestor ACL was observed (inheritance enabled, four broad allow entries). Effective worker access remains NOT_ASSESSED. D: was NTFS with222887104512 bytes free. A separate volume observation found C: disk1 versus D: disk0; these are different physical disk numbers on the same machine, not independent disaster recovery. No backup root was selected. Defender antivirus/realtime was enabled with signature age0 days; no document file scan was executed. No encryption/recovery acceptance was performed. Live configuration and database were not read or changed.

Source now supports an explicitly configured **local** filesystem disk for backup via `PI_DOCUMENT_EVIDENCE_BACKUP_DISK`, defaulting to existing local storage. The same original/catalogue hash verification, tenant namespace, private-root and restore guards apply. Missing/remote/invalid disks HOLD without network fallback. A new admin-only `GET /api/document-evidence/capacity` reuses archive and backup quota accounting, never creates missing namespaces, and does not delete anything. It reports configured filesystem copy only, never physical independence or encryption. Windows consolidated regression:300tests,299passed,2188assertions,onePOSIXskip; frontend138/138 retained. The actual official cross-document HTTP test passed1test/25assertions, source9479+target7969fragments, selected1/1, remaining8 relations unscored. Initial128MiB memory exhaustion was resolved only for the QA process with768MiB; protected memory configuration unchanged. Windows open tmpfile fake-upload fixture artifact was fixed with closed upload files, not by weakening production quota validation.

The following recommendations are a single **unapproved** owner policy package; they do not authorize any protected action:

| Decision | Recommended requirement and evidence before activation |
|---|---|
| Worker and private roots | Owner confirms intended service identity and permission to observe the running worker. Dedicated private NTFS root outside public/shared-write paths; least-privilege worker plus authorized backup operators, no inherited broad write, reparse-point prevention and actual effective-access check. Do not choose or modify the permanent root/ACL without approval. |
| Tenant capacity | Approve archive/backup byte limits and warning percent based on expected documents, revisions, temporary2-copy headroom, forensic stages and disk reserve. No safe tenant allocation can be derived solely from free D: space. Existing no-auto-purge and evidence-preservation behavior retained; capacity HOLD must remain visible. |
| Retention and holds | Owner supplies applicable JRA/retention authority, hold/release responsibility and evidence preservation rules.365days is existing local minimum, not an approved statutory schedule. No automated deletion or implied expiry; conflicting/restored evidence preserved. |
| Malware and privacy | Reuse existing Microsoft Defender under an approved file-scanning/handling policy rather than install a second engine. Quarantine and deny processing until successful explicit scan receipt bound to original SHA; detection, timeout, unavailable engine or ambiguous result HOLD. Record engine/signature/time/result without document contents or secrets. Approve cloud/sample submission and exclusion/remediation/privacy policy before any real scan; enabled realtime protection is not a scan receipt. No scanner adapter or successful scan is claimed in this package. |
| Independent recovery | Owner chooses an authorized independent encrypted destination/offline or offsite recovery policy, approved operators and key custody. A separate local disk can reduce single-disk exposure but not machine/site compromise. Demonstrate original/catalogue hash match from approved independent recovery point, inventory and restore drill. No destination/key/encryption changes performed. |
| Release and activation | Resolve known renderer security HOLD first, then exact source/dependency/security manifest, protected backup/staging/rollback and explicit approval. Hosted success does not authorize owner runtime writes, config/launcher change, archive activation or merge. |

Secure OCR candidate Tesseract5.5.5,OpenCV4.14.0.94,NumPy2.5.5 and pinned models passed actual selectedp83 6/6 with216words103mapped113held.31 native archives have SHA256 provenance, native/library/model/license inventory retained. Poppler26.09 is QA-only with **EXTERNAL_PACKAGE_SECURITY_HOLD**. Upstream26.12 is available but inspected Windows publisher remains26.09; conda-forge latest inspected26.11 and MSYS2 package index26.10 do not establish required fixes. No ad-hoc build or unsafe replacement is approved. See `qualification/core-completion-20261205/visual-secure-package/README.md`.

M02–M05 remain PARTIAL; NOT_READY_FOR_PROTECTED_OWNER_CUTOVER. Numeric0, legal NOT_ASSESSED, fiscal BLOCKED, production DENIED; no reviewer decision created.


## Package verification receipts

SEC47530905125: Linux300tests/2195assertions and Windows300tests/2188assertions (one POSIX skip), frontend138/138, exact48-file source scope and35-write staging/rollback/interrupted-child recovery PASS. Browser47531806741 verifies actual Seccomp-BPF/process isolation before the existing Metro/Sumedang workflow. The owner source census was directly observed read-only48/48, not merely inferred from earlier receipts; no unknown drift or protected writes. See qualification/core-completion-20261205/operations/ci-receipt.json and owner-parity.json. Fresh OCR package restore verifies31 archives before hooks,261 native files and4 model/config hashes; upstream notices remain exact.

A brief ready-made PDFium5.15.2 alternative test regressed the existing p83 selected tuple scope to1/6 with7 output pairs, versus retained6/6 Poppler QA. It is not integrated or approved; no evidence tuning or parallel production implementation. See qualification/core-completion-20261205/renderer-evaluation/. Security hold remains, not a request to approve an unsafe renderer. PR81 is draft, not merge-ready.


Latest responsive fix: native file/select controls caused an observed390→455px mobile expansion. Existing scoped CSS fixes intrinsic control sizing and evidence hash wrapping without hiding overflow. This adds one existing CSS replacement to the canonical package:49 files,36 expected source writes; original48-file receipts retained. Actual read-only owner49/49 reconciliation and current SEC47532495773 Linux/Windows staging/rollback/interrupted-child recovery PASS. R8847532499504 actual desktop/mobile PASS. Historical release safety47532117806 PASS with later product-tree rejection; production contract and November manifest remain immutable. PR81 stays draft and protected acceptance remains denied pending renderer security and approved owner operational controls.

Latest correction7f91d875: a real negative test proved the Laravel adapter constructor could create its filesystem root during capacity observation. Read-only mode now builds an on-demand adapter with Laravel lazy_root_creation; the registered disk/configuration is unchanged. Windows301tests/2190assertions onePOSIXskip PASS. Current source CI pending at checkpoint; previous49-file hosted receipts remain historical, not automatic proof of this new source.

## Post-handoff archive read-only completion
Final Work/Codex b4c6e7eb regression47533518977 PASS301 tests both OS, Linux2197/Windows2190 assertions, hosted staging rollback PASS; all five PR81 checks success at observation, draft unmerged. Source extension: existing archive root helper defaults read-only for show/original/capacity and copy sources, always uses existing Laravel lazy-root adapter; checks prospective path and existing ancestor against public/alias scope before mkdir, explicit write creation only after capacity policy; backup/restore verify source before creating destination then copy independently verifies. Added missing root/namespace, unapproved quota and public path controls. New CI pending; no OS-level effective ACL certification, no owner mutation. Public renderer recheck 5 Dec: Poppler26.12 signed source available, no verified fixed Windows package located; Debian/Ubuntu second-CVE status not established. Security HOLD remains, no WSL or ad hoc build. Existing actual qualification receipts retained.


6 Dec actual observation: maintained Linux backport47535012576 passed6/6 selected OCR pairs with exact prior derivative hash. Windows Docker CLI is installed but daemon is not running;8820 has no observed listener. No daemon or PI runtime startup was attempted. Full native security, protected Windows worker, effective NTFS ACL, approved retention/quota/scan and independent encrypted recovery remain OPEN. Independent annual-guidance/search changes do not expand or activate the49-file protected archive package.


## 6 December: consolidated M02–M05 closure path after maintained Windows qualification

Hosted run 47632848850 job 146029125103 PASS on Poppler26.12.0/Tesseract5.5.5, 54 SHA-verified archive packages and 327 installed native files. Actual Gunungkidul p83 6/6 selected reference; 19/19 selected geometry separately. The two known Poppler CVE ranges that blocked 26.09 are excluded by 26.12; not a full security audit or runtime approval. Existing exact product candidate 9b37a8d0 passed all ten workflows and unchanged source pins passed seven workflows at 32c66552. Hosted backup/restore for native windows and isolated scheduled advancement through page80 verified. No need to expand corpus or replace renderer.

Preserve original qualification ZIP artifact15980990358 (run47632848850) before expiry 2027-01-05T09:25:26Z. SHA256 df4028a45f988cad3b7c349839817c73aedec653e428f34497956415ef7c2ddb. No new dependency solve. From an isolated candidate checkout with locked vendor dependencies and Python3.14.7, explicit NEW QA destination only:

```powershell
# Define $ReceiptZip, $IsolatedQaDestination, $CandidateRoot and $WorkerPython
# using the actual existing local paths; never target the active runtime.
& $WorkerPython -I -B (Join-Path $CandidateRoot 'scripts/pi-windows-maintained-renderer-qualification.py') --restore-receipt $ReceiptZip --destination $IsolatedQaDestination
if ($LASTEXITCODE -ne 0) { throw 'PI_EXACT_RESTORE_HOLD' }
```

Restore requires exact prior ZIP/member hashes and package archive digests; compare all327 installed files, selected real OCR; source candidate code and owner runtime untouched. Hosted exact replay pending. This is not deployment. Verify real worker binding and actual Windows ACL before approval.

One consolidated owner acceptance sequence, do not perform protected writes from a read-only preflight:
1. Actual owner root + candidate HEAD parity, using existing read-only utility. No unknown drift, Composer exact match and verified baseline.
2. Actual worker executable paths and hashes, dependency security review, immutable trusted model files, restricted process/ACL and malware handling; use the existing visual runtime probe and explicit worker binding as applicable.
3. Observe existing private archive paths and actual service identity; approve per-tenant quota and warning, retention/JRA/legal holds, scanning and privacy handling, separate encrypted backup media with independent recovery. Public official internal use does not waive security or privacy. Existing owner operational preflight is read-only. Do not invent an independent medium or policy.
4. Explicit protected cutover approval after exact CI, backup of real protected objects, staging, rollback and drift stop; preserve DB, accounts, APP_KEY, env/config, cache, launcher, evidence archives and all existing data. No merge or deployment implied by this document.
5. Actual owner runtime/browser acceptance: representative official PDF native/hybrid/OCR and structured Office/HTML, table and selected semantic evidence, negative HOLD/tenant controls, original+catalogue+native-window series hashes, independent restore. Record actual receipts and close only satisfied canonical M02/M03/M04/M05. Do not use hosted QA or same-disk logical restore as physical DR or production proof.

Remaining owner-side conditions are materially distinct from renderer availability, which is functionally cleared. No fake closure, numeric/legal/admission promotion.


## Exact restore PASS and consolidated owner preflight

Run47633524740 job146031274944 restored the exact 54 native packages and matched all327 installed native hashes/sizes, with the same real p83 selected6/6. All7 workflows PASS at d09c72a8. Durable compressed lock projection derived from the verified original artifact is now checked into the repository. No solving or expiring artifact required when using the new mode; targeted hosted replay pending. Original ZIP remains valid and should be retained.

```powershell
# Separate exact candidate checkout; Python3.14.7 and locked PHP vendor already present.
& $WorkerPython -I -B (Join-Path $CandidateRoot 'scripts/pi-windows-maintained-renderer-qualification.py') --verify-committed-lock
# Optional isolated restore only, explicit new destination; no live runtime writes.
& $WorkerPython -I -B (Join-Path $CandidateRoot 'scripts/pi-windows-maintained-renderer-qualification.py') --restore-committed-lock --destination $IsolatedQaDestination
# One read-only observation; variables must refer to actual owner paths and exact candidate SHA.
& (Join-Path $CandidateRoot 'scripts/pi-m02-m05-owner-preflight.ps1') -ExpectedHead $ExactCandidateHead -OwnerRoot $OwnerRoot -WorkerPython $WorkerPython -WorkerPhp $WorkerPhp -IndependentBackupRoot $ApprovedIndependentBackupRoot
```

If no backup root selected, omit the last parameter. OwnerRoot contains laravel and scripts, not the laravel directory itself. Invoke in the intended worker environment; no forced PATH. Exit3 observation HOLD, exit0 observations collected only, not security clearance or authorization. The receipt includes local executable paths; review before sharing. Actual service identity, approved storage policy, effective ACL, physical independent encrypted restore and cutover authorization still necessary. No owner execution claimed. No milestone closed from hosted evidence alone.


## Durable closure verified and source transport

Hosted run47635482573 passed exact repository durable lock restore and real selected OCR, without original artifact or solver. Native inventory327/327 exact. Consolidated preflight parsed successfully; owner observation still required. New --export-package option in existing parity utility exports 48 exact source files and 2 Composer verify-only entries in manifest, no protected data. The Windows regression retains ZIP + receipt. This is a source transport, not an apply script or approval. Actual owner drift/backup/rollback, worker/ACL/isolation and storage policies must be established before cutover. No additional renderer search or dependency solving is needed.

```powershell
# Exact checked-out candidate; choose a new ZIP outside repo and active runtime.
& $WorkerPython -B (Join-Path $CandidateRoot 'scripts/pi-document-package-parity-readonly.py') --expected-head $ExactCandidateHead --export-package $NewSourceZip
```

Use previously documented consolidated preflight against actual owner paths. Source staging, independent backup and real runtime acceptance are distinct from hosted qualification. No promotion from these receipts alone.

## Immutable scan renewal and durable retry — 6 December 2026

Functionalbcd08008 regression47647585607 PASS (Linux365/2742, Windows365/2702 with2 explicit skips;144frontend). Real ClamAV renewal47646665980 and durable retry migration/cache eviction/resume47647438761 PASS for the official Yogyakarta bounded native-prefix/windows branch. Original qualification ID/timestamp and native/sparse predecessor hashes remain unchanged; hash-linked scan sidecars participate in logical copy/restore and quota. Reusing a recent scan invokes no native/OCR extraction. Sparse-specific real renewal and full-document visual acceptance are not newly qualified.

Existing scanner options retain official signatures, age limit7days, encrypted/limit alerts and bounded single-file execution; continuation scan lifetime is24hours. [ClamAV documents FreshClam as the official signature updater](https://docs.clamav.net/manual/Usage/SignatureManagement.html); no owner updater, global installation or security-policy change was performed. Renewal stays opt-in and uses the existing approved same-tenant scanner binding.

Retry intent is private archive operational data, protected by atomic/fsynced writes and process locks outside Laravel cache, with one-way legacy import. Controls prove cache eviction, service-object reconstruction, cooldown, exhaustion and malformed/status-injection HOLD; a newly killed/restarted independent PHP process or power-loss test is not claimed. Per-document logical copy includes document/native/scan evidence, not every operational retry file: independent recovery must preserve and qualify the whole approved private namespace.

Readonly committed861863cd owner preflight OBSERVATION_HOLD:50 source entries,22 additions20 replacements6 target2 security matches,0 unknown drift. Invoking-shell engine/model hashes do not establish the intended worker environment. Scanner tools were not found on invoking-shell PATH; global absence is not inferred. Actual service identity/isolation/effective ACL, approved quota/retention/privacy/scanner policy and independent encrypted recovery/cutover remain open. Source runtime8820 PID14052 was not changed. No milestone or production admission is closed by these bounded results.
