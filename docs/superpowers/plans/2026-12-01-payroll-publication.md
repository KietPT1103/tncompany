# Payroll publication and Sheets implementation plan

**Goal:** Implement the payroll workflow agreed in conversation, in the current checkout.
**Architecture:** Separate authenticated administration and public lookup endpoints. Store immutable hourly-only publication snapshots. Use server-side Google service account credentials for narrow Sheets writes and numeric reconciliation.
**Tech Stack:** React, Tailwind, PHP, MySQL, Google Sheets REST API.
**Spec:** User-approved conversation: store + published period + repeated employee code, no password; monthly excluded; Sheets composite keys and two writable hours columns.

## Constraints and review focus
- Preserve leading zeroes, formulas, monthly rows and other stores.
- Reject duplicate codes, duplicate columns, formula errors, missing results and stale reconciliation.
- Public APIs never enumerate employees, monthly entries or unpublished salaries.
- Never send Google credentials to the browser.
- New employees require explicit target/template selection and preview.

## Tasks
- [x] Add tested pure matching/reconciliation/snapshot functions; verify failing tests then implement.
- [x] Add authenticated settings, preview, sync, reconcile, publish/unpublish and public lookup endpoints.
- [x] Add mobile-first public lookup and admin Sheet/publication controls, including template-based new rows.
- [x] Compact payroll filters using available container width.
- [x] Run PHP behavior tests, syntax validation and production build; record limitations and setup.

## Decisions
Work in the existing clean checkout; no branch or deployment mutations. Publish uses server payroll entries, not client-submitted salaries. Reconciliation must match entry/config fingerprints before publishing. Missing Sheet advances remain unknown when no Sheet is configured. Apps API write access is configured with a service account file outside the public web root.

## Verification and limitations
PHP behavior tests cover duplicate source/target codes, monthly exclusion, profile hydration, leading zeroes, numeric/formula validation, inferred advances, salary recomputation, config validation and two-cell-only Sheets writes. Chrome fixture verifies repeated-code validation, leading zeroes, daily shifts, allowance/bonus/advance rendering and no overflow at 390px and 1024px; mobile screenshot visually inspected. Production build passes. Full-project TypeScript check reports existing errors outside this feature (test Node typings/import extensions, payroll estimate, reporting and rich text editor); no feature errors reported. Code review findings (double Sheet read and missing attendance bonus) resolved; pending autosaves are awaited and failed saves block actions.

Google credentials were not supplied; live Sheets and MySQL endpoint integration still require a configured environment and a test payroll/Sheet. See `docs/payroll-sheet-setup.md`. No production data has been synchronized or published.
