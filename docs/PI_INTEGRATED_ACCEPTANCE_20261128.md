# PI integrated acceptance — 28 November 2026

Starting PR80 HEAD34841163ad3a570217624f538876f888e9a1f535; current product freeze9c18fbf1c6f2d4f9412d53d6c150f89a878e8252, Laravel tree0db38b726ed42e38e13abd24b79ec6f2d8ce2b7d. Final packaging/CI SHA is resolved by the commit containing the completed qualification receipt; do not deploy a moving branch. PR78 historical2996b3b2 and PR79 historicaleda7b03b remain draft/unmerged; no separate merge repeated.

## Reconciliation and actual defects

Source audit reproduced34Core paths+41PXT paths,72unique/3overlaps; starting candidate preserved31/31Core-only and38/38PXT-only blobs. Eight document/HRIA/budget engine blobs remain exactly identical to PR78. Historical96page/1119page/RF05/HRIA evidence is retained, not rerun or renamed as fresh accuracy. Consumed48pageholdout remains consumed;17/48routing match and partial6/14legalarticle candidate overlap are still limits.

Fixed integration failures through existing engines/contracts: directR100 andR70B catalogues now consume shared validated model/session and match authenticated tenant, rather than relying on a shell guard they bypassed. R89 invalidation now removes stale semantic supplement from export; oversize context has a specific message. Contract tests cover late context/provider changes, malformedSHA, duplicate clicks, before/afterPOST mutations, explicitconsent/CSRF and budget holds, fakeHTTP only.

Actual isolated positive test found a backend rate-limit collision: unprefixed numeric throttles shared one authenticated user key. SevenR100reads caused the firstR106request to return429 (RED evidence). Each authenticated limited endpoint now has a stable route prefix, same counts/window; login5/min unchanged. Test verifies three R106requests admitted, fourth429/Retry-After, unrelated catalogue unaffected and another user independent. The actual source remains read-only and fails closed; no rate limiter disabled.

## Test results and browser evidence

Full local backend245/245tests,2234assertions; full JavaScript126/126PASS. Deterministic regulatory bundle CHECK_PASS, six direct references. Focused R88/R89backend29tests/212assertionsPASS using fakeHTTP/in-memoryDB. Residual16/16actual product browser interceptionPASS at1440/390, zero external requests/pageexceptions,25assetSHA hashes unchanged during test. All failure samples retained.

A separate real Laravel server used a fresh disposable SQLite database, synthetic disposable account and isolated storage/cache/session/key; no owner credential/cookie/account/database was imported. Existing local data paths were read-only and pinned PDFs reused. Laravel authentication/CSRF/login/dashboard ran normally. Actual API responses and rendered UI demonstrated7cataloguecards,7byte-verifiedPDFs and7authorized PDFHTTP200s, including expected vs verified hash distinction and provenance. No source count was fabricated.

Fiscal actual response renders6candidate accounts and12rowPDF links on1440/390, document width equals viewport. Model/source rows, columns, excerpts and hashes pass the strict existing pilot guard. PDF links were clicked and visibly opened physical384/385/561 in Edge; initial immediate screenshots were gray before paint, then bounded3second wait and actual viewer screenshots were inspected. Physicalpage selectors show384/1155,385/1155,561/1596. Two servedPDFbytehashes match pins. AI-assisted visual inspection of all six rows/amount columns matches the target subactivity .0004, including continuation on385 and wrapped code suffixes on561. Page384 also contains prior-subactivity rows with the same codes and different amounts; they were not misattributed. This is a bounded AI-assisted visual comparison, not blind/human-certified gold or fiscal admission.

A deliberate503 after actual fiscal success cleared all rows/links/summary (SIMULATED_HTTP_AFTER_REAL_SUCCESS). The actual journey continued through document/regulatory-authority/planning tabs, realR88crosswalk and preview without consent/provider call, raw graph provenance, visible evaluation/decision boundaries, then logout. Protected case endpoint returned401 after logout. All provider-route requests counted from browser trace:0; no paidAPI, model/provider switch, source download or disabled security.

Existing integrated CI baseline remains historical4/4 at34841163. New source needs exact-commit4workflow results plus Windows transaction fixture before readiness is granted. Nonblocking RF04 network acquisition failures, if any, are not local corpus failures and must not be claimed as acquisition success.

## Protected release

Exact manifest contains40runtime source paths:32replacements/8additions, excluding tests, scripts, workflows, docs, receipts, dependencies, database, config, APP_KEY, vault, accounts, session storage and launcher. Includes reviewed loginHTML/JS and route namespaces explicitly. ManifestSHA3918A73855020E70F6641614BF4ECE23D19F613665FB7984EDA281C9C6044AB5; immutable producttree pinned above, exact ExpectedCommit and manifestSHA required by the existing executor's newIntegratedCandidate profile. The manifest is committed with bytes preserved acrossWindows checkout.

Preview-first, path/symlink safety, Gitblob+installed predecessor hashes, protected files, dependency/migration census, original listener, pre/postTinker, backup, rollback, HTTPauth and servedasset checks remain. Five local committed-manifest controlsPASS;32/32 predecessor bytes reconstructed and40/40candidateblobpinsPASS. Full transaction/rollback fixture and clean pinned owner read-only preview are pending finalCI/packaging. No Apply performed; original8820 last observed PID5704, actual identity is checked again by executor. PriorIntegrated56/Gemini6/R106Diagnostic1 not reapplied.

See PI_INTEGRATED_PROTECTED_RELEASE_20261128.md. Only a separate owner instruction naming exact releasecommit, manifestSHA and40file scope may authorize Apply. Original owner-authenticated newUI/diagnostic acceptance remains NOT_TESTED. Isolated synthetic-account success is not owner acceptance.

## Boundaries and remaining work

Machine receipt docs/acceptance/pi-integrated-qualification-20261128.json; residualmatrix *residual*; raw qualification/integrated-20261128 with snapshots/screenshots/failed attempts and visual checks. No finalreviewer decision, outcome/realisasi, laterPerwal13/15,RKA,DPA,fundingchain or effectivefiscalbudget has been invented. Evaluation and Superior still expose missing evidence rather than a completedF5/F6 decisionworkflow. Original verbatim designcritiques remain unavailable; no reconstructed quote substituted.

Acceptance for continued development, protected release readiness, actual owner acceptance, substantive intelligence and commercial readiness remain separate. Candidate acceptance is pending finalCI/preview closure. Provisional14/40=35% unchanged; G1–G7OPEN. LEGAL_HARMONIZATION/LEGAL_EFFECT=NOT_ASSESSED; NUMERIC_COMPARISON=BLOCKED; FISCAL_ADMISSION=ZERO; REVIEW_DECISION=NO_ACTIVE_DECISION; RELATION_PROMOTION=NOT_PERFORMED; PRODUCTION_ADMISSION=DENIED; COMMERCIAL_READY=NOT_PROVEN.
