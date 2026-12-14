# Restore safeguards and checkout usability implementation plan

> **For agentic workers:** Use superpowers:executing-plans on the assigned slice. PM coordinates independent review and verification.

**Goal:** Stop new order allocation on corrupted series storage, warn administrators and improve checkout legibility and touch access.

**Architecture:** Keep schema 13, share a read-only series integrity check between checkout and administration and keep allocation separate from callback processing. Use checkout-scoped styling and native controls.

**Tech stack:** WordPress, InnoDB, PHP, PHPUnit, CSS and local Edge.

John approved these fixes after [the restore drill](../../QA-17b-restore.md) and [the UI review](../../QA-17a-ui.md). Preserve independent order series and the existing [recovery design](../specs/2026-12-14-15b-redsys-order-series.md). No automatic index repair, merging or resetting counters. A complete rewind still needs reconciliation.

- [x] 17d · Reproduce the failing StandaloneRestoreTest. Extend it for a damaged current installation and a late signed payment. Validate the full unique environment key before seeding in Storage/Schema.php. Expose Schema::order_series_valid(mysqli $db): bool for current storage. Reject unsafe series in Checkout/OrderRecovery.php under the transaction lock. Re-run the intact and damaged controls. Keep the existing outdated-schema callback refusal until safe upgrade.
- [x] 17e · Add failing administrator tests for a missing key and healthy control. Reuse the read-only check for the warning and health signal. Verify permission checks, no sensitive data, actionable recovery instructions, and removal on recovery.
- [x] 17f · Reproduce faint placeholders and small consent targets. Adjust checkout styles and markup only, preserving labels, document links, consent semantics and existing palette. Test narrow and desktop layouts, keyboard, touch-sized target, and independent overlay activation.
- [x] PM · Check the diff against the approved scope, obtain independent review, run both suites and syntax checks, and record remaining real-site checks. Keep deployment locked.
