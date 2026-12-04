# Daily revenue Sheets and POS fixes

> **For agentic workers:** Use superpowers:executing-plans to implement this plan inline.

**Goal:** Configure one revenue Sheet per store/month, synchronize closed business days, allow zero opening cash for takeaway, and repair mobile bills.

**Architecture:** Reuse the server Google service account transport. Persist store/month destinations and synchronization status. Recalculate daily values from server bills, vouchers and closed shifts, keyed by takeaway business date where available. Write B:F only against an existing unique date in column A; preserve G and summaries. Trigger synchronization after committed final shift closure, with manual month retry from an admin configuration page.

**Tech Stack:** React, TypeScript, PHP/PDO, Google Sheets API.

## Constraints and decisions
- User authorized implementation on 2026-12-05. No live Sheet write or deployment during development.
- Columns A:G: Date, Doanh thu máy, Chuyển khoản, Chi, Thu, Tiền dư, Tiền bàn giao.
- Proposed interpretation: Tiền dư is actual closing cash minus expected closing cash, signed so shortages remain visible.
- Internal shift transfers must not count as external income/expenses or surplus twice.
- Each destination is unique to a store/month. Only admins configure or manually sync.
- No new dependencies. Google failure must not undo a committed close.
- Sandbox denied worktree creation; implement in current directory and leave changes uncommitted.

## Review focus
- Zero allowed only for takeaway; empty, negative and nonfinite values rejected everywhere.
- Overnight shifts must use cycle date, including month/year boundaries.
- Duplicate/missing dates fail visibly without writing a guessed row.
- Repeated synchronization replaces values; another store cannot share the same tab.
- Mobile 320/390px controls remain visible and usable.

## Tasks
- [x] 1. Add zero-opening regression, verify failure, implement shared validation and POS input/button policy; run existing shift tests.
- [x] 2. Add revenue Sheet config/date/aggregation/write tests, verify failure, implement schema, admin API, post-close trigger and retry worker. Test transfers, overnight dates, incomplete days, invalid destinations and Google failures.
- [x] 3. Add admin settings page, route/navigation, status/retry controls and setup instructions. Verify build and API authorization.
- [x] 4. Repair bills action layout, mobile list scrolling and date filter width; check responsive layout in headless browser.
- [x] 5. Review diff, run relevant regressions and production build; report setup requirements and any unavailable live verification.

## Implementation decisions and verification

- Inline implementation; sandbox denied worktree branch creation because `.git` is read-only. Changes left uncommitted in the supplied workspace.
- Closed shifts enqueue after commit; cron worker handles Google requests so network delays do not block POS. Manual month sync is also available. Server setup is documented in `docs/revenue-sheet-setup.md`.
- Independent review identified unassigned admin transactions, disappearing corrected dates, and disabling during Google outages. Added regression cases and fixed all three.
- Unassigned transactions use calendar date and adjust expected daily cash. Counts are visible to the admin. Previously exported dates are reconciled when shifts move away, preserving remaining unassigned transactions or writing zeros if no sources remain. New orphan-only days wait for closing.
- PHP regression run: 11 entry-point scripts passed (opening policy, Sheets domain/storage/API, shift endpoints, takeaway endpoints/policy, cash transfers, revenue cashflow, closing history, payroll integration).
- Node: 16 tests passed across opening policy, bill date ranges, pagination/actions and business-day handling.
- Browser: bills at 320/390/768/1440px; settings at 320/390/1280px. All checks passed; screenshots inspected.
- `php -l` on all seven changed/new production PHP files and `git diff --check` passed.
- `npm run build` passed, including SSR/prerender. Existing chunk-size/dynamic-import and unused React import warnings remain.
- No production deployment, real Google Sheet write, live MySQL synchronization or cron installation performed in this development workspace.
