# M06–M08 protected source successor — owner acceptance

> **Superseded for new owner actions.** The commands below remain a historical runbook for the prior qualified product c7f468c. The updated Ministry-provenance product 7fb7936b1af6df199041e0a4d00f0e1fbe5a2d3d is now the active successor candidate, frozen in qualification/m06-m08-successor-20261215/source-scope-ministry-candidate.json. Do not apply either package from this historical guide; a new exact-tool-head runbook follows complete qualification. No owner baseline or deployment authorization inferred.

Frozen product: c7f468c797fc7546ff57a5375d95ac3a8c200b0a.
Qualified transaction tool: 63e7e21a9dc35b11729b88c13be5e7a55d6643cc.
Previous owner-accepted product: 3dd77b4703f785a1c0b836bc9cc9dc644f8788ba.

Hosted qualification: product regressions 6/6; actual three-original API + browser replay 49442955512 PASS; source rehearsal 49443190352 Windows/Linux PASS; full transaction 49447229095 Windows/Linux PASS (four writes, faults after 1/2/4, exact restoration, drift refusal and repeated rollback).
No automatic legal or numeric admission. This is a source-only package; authentication of 861/2026 and legal applicability remain separately held. No owner runtime observation or deployment authorization is inferred.

## First owner gate — read-only, no stop required

In a **separate existing Git checkout**, not the installed PI directory, obtain the exact qualified transaction commit (do not overwrite a dirty checkout). From that checkout's root run:

```powershell
git rev-parse HEAD
py -3 scripts/pi-document-owner-cutover.py --expected-head 63e7e21a9dc35b11729b88c13be5e7a55d6643cc --m06-m08-successor --owner-root 'D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0' --diagnose-baseline
```

Expected state CONSOLIDATED_BASELINE_DIAGNOSIS, scope=6, ready=6, runtime_mutation=NONE. Four product entries must match exact installed baseline or target; two Composer entries must match protected security hashes. If not ready, retain the receipt and reconcile raw drift; do not normalize or overwrite owner files to force a match. This command is read-only and does not inspect private file contents in output.

## Subsequent owner gates

After read-only baseline success, require separate explicit authorization, owner-controlled runtime stop (port 8820 and workers verified), private recovery directory outside both checkout and installation root, exact frozen source-only transaction, restart through existing launcher, live authenticated browser acceptance. Do not automatically apply or roll back from this guide. The existing tool's dedicated M06–M08 mode enforces its separate authorization token and runtime stop. If acceptance fails, use the verified recovery procedure rather than replacing unrelated components.

Representative live acceptance: open actual Renstra row and Renja comparator; review hierarchy/version lineage and annex 861 row, select 2025–2028 and verify historical graph; independently add exact RKPD archive pages 570–573 if available and verify current literal candidates (45/27/45) with PDF links, not historical-registry promotion. A missing third local archive is not evidence of product failure; qualify its actual intake separately. Preserve legal/semantic/numeric abstention. Retain owner-reported observations separately from hosted browser replay.

Do not close M06–M08 based solely on the hosted receipt. Preserve independent milestone requirements, the legal authority hold, and the existing source-only scope.
