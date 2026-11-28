# PI integrated protected release plan — 28 November 2026

This is a reviewed candidate source package, not authorization to deploy. The original runtime remains on its accepted Integrated56 + Gemini6 + R106Diagnostic1 releases. No previous cutover is repeated.

The source observation is 9c18fbf1c6f2d4f9412d53d6c150f89a878e8252. Product Laravel tree: 0db38b726ed42e38e13abd24b79ec6f2d8ce2b7d. The final deployment commit may include later scripts/documentation/manifest commits only if this immutable tree remains identical. The executor still requires that exact final commit and a clean pinned checkout.

## Exact scope

Manifest: docs/acceptance/pi-integrated-release-manifest-20261128.json.

Raw SHA256: 3918A73855020E70F6641614BF4ECE23D19F613665FB7984EDA281C9C6044AB5.

Forty runtime files:32 replacements and8 additions. These comprise existing intelligence/authenticated metadata services, shared UI design/brand/glossary and pages, R106 evidence UI, deterministic regulatory bundles, and the endpoint-specific rate-limit route correction. Login HTML/JS are explicitly part of this newly reviewed source scope; previous approvals for56/6/1 files do not authorize this package. Read the manifest's exact paths before approval.

Tests, scripts, workflows, documentation and receipts remain repository artifacts and are not copied to the original Laravel runtime. Databases, migrations, .env, APP_KEY, existing configuration, accounts, vault, provider credentials, dependencies, launcher, shortcut, port and local-only source assets are excluded. AppServiceProvider and all other permanent executor-protected paths remain immutable. Login leaves the historical protected-code list only when its exact paths are explicitly allowlisted in this profile.

## Integrity and preview

The committed manifest is bound to its raw SHA, exact candidate commit, immutable Laravel tree and per-file Git blob SHA. Existing owner files must match their recorded exact prior byte digest or the already-applied candidate bytes; unknown drift is held. Known CRLF/mixed historical predecessor bytes are independently reconstructable from accepted49d07c95/450cf0b2/4c7adadc Git sources. New staging bytes and served assets are separately checked against the actual pinned checkout bytes; Git blob and Windows checkout line-ending identities are not conflated. Manifest raw bytes are preserved by an exact -text attribute.

The existing executor is scripts/pi-apr-integrated-cutover.ps1, profile IntegratedCandidate, with CandidateRepo, ExpectedCommit and ReleaseManifestSha256. Omitting Apply performs read-only preview. A clean pinned checkout is required; do not remove unrelated local evidence or reset the development checkout to satisfy that check. Use an isolated pinned candidate checkout instead.

Preview must verify actual listener/PHP identity, protected prerequisites, dependency/migration identity, SQLite metadata minimum, required source contracts and prewrite Tinker. Original runtime source, authentication/account data and provider configuration are not repaired or mutated by preview. Apply additionally refuses cached original route/config state and rechecks the existing process identity.

## Transaction and rollback

Only after explicit owner approval of the final commit, manifest SHA and40 paths may Apply be used. The transaction backs up every replacement and emits SOURCE_MANIFEST.json under the existing launcher backup directory. Additions are staged before route registrations. Each staged/installed byte digest is verified, as are protected files, launcher, pre/post Tinker, listener identity, authentication/CSRF, anonymous protected routes and served public assets.

Any failure after writes invokes the existing guarded source rollback: restore verified original replacement bytes, remove only newly added allowlisted files whose digests still match this transaction, reject concurrent unknown edits and retain all evidence/backups. Never restore or overwrite a database/configuration/account/session to roll back source. If an unknown concurrent edit is detected, hold for manual recovery; do not force overwrite it.

After a successful cutover, any later requested rollback needs an explicit instruction naming this exact backup. Before restoration, verify backup manifest/digests, the same allowlist and current source hashes against the just-applied release; stop on drift. Restore only those source files and repeat Tinker, auth, served assets and protected-file checks. Do not use a generic Git reset, clean or database restoration as a rollback mechanism.

The dedicated Windows fixture exercises failure after additions and after the first replacement, exact restoration of32 predecessor byte pins, all40 applied file hashes, protected-file integrity, repeated-apply idempotence, source drift and manifest tampering. Its CI result must be tied to the final published commit. Local helper controls and source-byte reconstruction are preparation evidence, not a substitute for that transaction result or owner-authenticated runtime acceptance.

Actual candidate Apply and owner-authenticated new UI acceptance remain separate from isolated qualification. No Apply was performed by this workstream. Governance remains: legal effects/harmonization NOT_ASSESSED, numeric comparison BLOCKED, fiscal admission ZERO, reviewer decision NO_ACTIVE_DECISION and production admission DENIED.
