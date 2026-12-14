# Checkout documents and Redsys mode implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver editable Redsys settings with confirmed manual mode changes and reusable multilingual checkout documents.

**Architecture:** Keep environment selection separate from activation. Serialize activation and order claims using the existing recovery lock. Bind the current documents and processor-specific acceptance rule to the server-generated submission key. Booking confirmations own contractual history.

**Tech Stack:** PHP 8.5, WordPress Settings API, InnoDB, native JavaScript dialogs and print CSS.

**Spec:** [Task 11d](../specs/2026-12-13-checkout-documents-and-redsys-mode.md)

## Global constraints

Preserve the shared working tree. No commits, production credentials, live payments, outbound webhooks or deployment. Use isolated loopback MariaDB 34975 with private copies of tests/bootstrap.php and tests/Integration/VerificationTest.php pointing only to that port. Use the private plugin snapshot to run the shared PHP and PHPUnit binaries. Run each focused filter before and after the change. Require a failing assertion first and zero failures afterward.

## Review focus

1. A previously confirmed form cannot activate a different production terminal.
2. Switching modes twice invalidates the first checkout form.
3. A delayed production notification still verifies after returning to Sandbox.
4. An unpublished page cannot silently fall back to older legal terms.
5. Printing a long document includes the last paragraph and excludes checkout identifiers.

### 1. Terminal settings and activation state

- [ ] Extend tests/Integration/RedsysSettingsTest.php. Replace the obsolete production no-form assertion. Assert independent saves, no credential output, nonce and environment isolation, blank timezone preservation and no activation on save. Run PHPUnit --filter RedsysSettingsTest.
- [ ] Update src/Admin/RedsysSettings.php and src/Providers/Redsys/Configuration.php. Keep the existing sandbox option and add onz_payments_redsys_production. Resolve only approved pairs for the selected environment.
- [ ] Add src/Providers/Redsys/Mode.php and an append-only mode audit in src/Storage/Schema.php. Mode::current() returns environment and revision, defaulting to sandbox before any activation. Lock the recovery sentinel before rereading and appending. Update schema tests including tests/Integration/SuiteNamingTest.php.
- [ ] Add the server-confirmed admin action and assets/redsys-mode.js. Wire onzite-payments.php. Reject stale, cross-site, wrong-terminal and unauthorized confirmations. Test cancellation, repeat submission, capability removal and active terminal changes. Run PHPUnit --filter 'RedsysSettings|SuiteNaming'.

### 2. Environment-safe payment lifecycle

- [ ] Add tests/Integration/RedsysModeTest.php for mismatched requests, switch-back, late and duplicate signed sales, wrong credentials, portal review and recovery isolation. Run PHPUnit --filter RedsysModeTest.
- [ ] Update src/Providers/Redsys/Checkout.php, src/Checkout/Access.php and src/Checkout/AttemptService.php. Separate terminal lookup from start permission, bind mode revision to forms, recheck under lock and map only known environments to fixed endpoints.
- [ ] Update src/Checkout/OrderRecovery.php and src/Admin/OrderRecoveryPage.php to key recovery history by environment while preserving the shared allocation counter. Match the attempt environment in src/Providers/Redsys/Notification.php, src/Payments/Verification.php, src/Payments/Reconciliation.php and src/Admin/PaymentCases.php. Keep callback processing independent of active mode.
- [ ] Update src/Admin/HealthPage.php and tests/Integration/OperationsTest.php so overdue orders link to the matching environment's portal review. Keep browsing and activation separate. Use “View production settings” for navigation and “Activate Production” for the confirmed action. Default focus to Cancel. Do not schedule automatic changes.
- [ ] Run PHPUnit --filter 'Redsys|Checkout|Verification|Recovery|Reconciliation|Operations'. Confirm no production event reaches a sandbox receiver.

### 3. Merchant settings, current documents and checkout acceptance

- [ ] Extend tests/Integration/GeneralSettingsTest.php and add tests/Integration/DocumentsTest.php. Exercise old options, missing translations, private and password-protected content, unsupported blocks, stale edits, processor isolation, authorized saves, invalid modes and Required as the upgrade default. Run PHPUnit --filter 'GeneralSettings|Documents'.
- [ ] Update src/Admin/GeneralSettings.php and src/Admin/Settings.php. Add src/Admin/DocumentSettings.php for the language-specific Settings API form, preview, and Required, Optional or Hidden checkbox selection per processor. Preserve legacy values server-side. Add the licence and change the visible tax label.
- [ ] Add src/Checkout/Documents.php to resolve current documents, validate static markup and calculate local content digests. Wire the bootstrap. Validate required sources again at submission. Rerun focused tests.

### 4. Checkout and browser verification

- [ ] Verify email autofill and same-session Try again after a confirmed failure. Check that opening a forwarded link in a different session reveals no prior payer input.

- [ ] Add and test the administrator Sandbox warning bar, environment-specific checkout and receipt indicators, company website, translated Pay amount and document visibility. Check both active modes while browsing the other environment.
- [ ] Test and implement translated document placeholders, insertion at the cursor, preview, missing selections, safe links and keyboard navigation. Verify opening links leaves acceptance and entered values intact. Confirm validation errors preserve the payer's inputs.

- [ ] Test all three checkbox modes with and without JavaScript, forged or missing values, accurate evidence, stale forms, changed wording, independent production confirmation, detached privacy notice, localized footer, changed terms, spent submissions and retry in tests/Integration/CheckoutAccessTest.php and tests/Integration/CheckoutAttemptTest.php. Run PHPUnit --filter Checkout.
- [ ] Update src/Checkout/Access.php, src/Checkout/AttemptService.php, src/Checkout/Page.php, src/Checkout/Texts.php, assets/checkout.js and assets/checkout.css. Bind processor, rule, exact wording, links and local digests to the form. Validate on POST and record the actual choice and UTC time. Restore only prior affirmative acceptance for unchanged terms on same-payer retry. Render accessible dialogs and printable standalone copies with no payment URL or payer data. Preserve old acknowledgement replay.
- [ ] Rerun checkout tests, full integration suite and PHPUnit --no-configuration tests/Unit. Lint changed PHP and JavaScript. Check clean WordPress activation and upgrade, keyboard, mobile, no-JS, long print output and synthetic mode changes in a browser. Stop private services.
- [ ] Record results and open risks in docs/DEVELOPER.md. Before release, review financial transitions and require sandbox signed success, cancellation, timeout, delayed return and disjoint order evidence. Keep real deployment and live payments separate from local tests.
