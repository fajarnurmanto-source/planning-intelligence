# Planning Intelligence — design system and unified shell
31 Desember 2026 · implementation slice requested as FE03. Original frontend roadmap retained unchanged: canonical FE03 study identity, complete searchable catalogue, and independent studies remain pending; this package implements the shared foundation of canonical FE04 ahead of that dependency. No acceptance or milestone is advanced.

## Scope actual
- Three exact file replacements only. Existing Laravel Blade is the only shell; no second dashboard, no new routes, no changes to backend, auth, draft, BPS, DB, Git or roadmap/capsule.
- Global sidebar remains independent of six-stage workspace. Sticky rail and header on desktop; compact responsive menu on mobile with keyboard-operable button, aria-expanded and no-JS fallback. Context preserved by existing route contract, not new persistent identity.
- product.css: single token registry, compatibility rules for existing classes, unified semantic component styles scoped under .pi-design. Typography, palette, spacing, borders, surfaces, focus, disabled, status, cards, table scrolling, numeric alignment and print. Existing graph/meter semantics unchanged.
- integration.js: existing engine/AI/draft code retained; only navigation enhancement appended. No additional network request, credential lookup or persistence.
- Advanced region code available in professional mode only. Guided mode shows the existing human-readable catalogue; no claim catalogue is complete. Existing legacy routes remain linked honestly and secured as before. They are not migrated by this slice.

## Shared component contracts for migration
| Contract | Reuse | State and authorisation |
|---|---|---|
| .app-shell, .rail, .rail-menu, .topbar, .context-bar | shared Laravel shell, one global active area | keep route parameters and policy, no implied new study identity |
| .step-track, .stage-navigation, .guidance | only in workspace | guided/professional state; one active step |
| .panel, .section-heading, .metric-row, .highlight, .narrative-card | content and data cards | only real engine responses, empty state if absent |
| .primary, .secondary, .quiet, native forms | primary and secondary actions | disabled for unavailable actions; existing CSRF and server handlers |
| .empty, .pill, .notice, role=status | status and caution | observed state only; HOLD stays human-readable |
| .table-scroll, .evidence-table, .chart, .bound-bar | numerical evidence | preserve units, provenance, uncertainty and sign |
| .specialist, .links | transitional specialist routes | authorized functions retained; move only after parity |
| .print-notes | print stylesheet | current draft output only |

Legacy migration contract: consult PAGE_MIGRATION_39.csv and ROUTE_TARGET_CONTRACTS_110.csv; for each page identify task, method, middleware, controller/service, context, role, input/output, errors, data source, side effects and parity. Replace UI in existing shell using these components. Do not embed unaudited legacy JS or iframe, strip auth, map POST to GET, duplicate engine or remove old routes. All other 38 pages retained pending migration and parity. M15 five pillars and G01–G08 unchanged; all acceptance pending. No actual browser, accessibility, live-engine, concurrency, independent-study or full migration proof.

## Local evaluation
Log in to existing PI URL /pi/planning after installation. Check sidebar stays constant during six stages; desktop scroll rail/header; mobile expand/collapse; keyboard tab and focus; form errors; role-dependent actions; actual charts, reports and long table labels. Verify professional mode retains manual region fallback. Test actual users, actual viewport widths and data, legacy links and back/reload; document screenshots and task results. No visual acceptance until review.
