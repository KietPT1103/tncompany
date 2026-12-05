# Shift product quantities implementation plan

**Goal:** Select products in each store's settings and print their sold quantities for the calendar day on closing slips. Farm can select its five ticket products; unconfigured stores print no extra section.

**Architecture:** Store product selections with their codes and names. Aggregate completed bill items server-side from midnight through closing time in Vietnam local time. Save the result at closing so reprints preserve quantities and configured labels. Support both handover and takeaway slips.

**Tech stack:** PHP/PDO, React/TypeScript, existing HTML receipt printing.

- [x] Add a failing PHP test for selection persistence, cross-store validation, zero quantities, free tickets, cancelled bills, multiple shifts and closing-time cutoff.
- [x] Implement store configuration and server-side quantities/snapshots; run relevant PHP tests.
- [x] Add product selection to the store editor and quantities to both print templates; cover rendering and escaping.
- [x] Run build and relevant regression checks; inspect the final diff.

Decisions: All selected products appear, including zero, so the five ticket counts remain explicit. Calendar-day counts stop at closing time, not future sales. Empty selection disables the section. No hardcoded Farm product names or settings for other stores.
