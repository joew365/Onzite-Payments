# Onzite Payments staging acceptance

**All checks pending.** Use synthetic records only. For each check record build, UTC time, reviewer, result and a redacted evidence reference. Exclude personal data, secrets, payment links, cookies and raw payloads. Leave blocked checks open.

## Local prerequisites

Use the [developer record](DEVELOPER.md) for existing local evidence. Confirm it applies to the candidate being staged. Deferred PHP registration changes belong to Suite integration.

- [ ] Obtain PM results for lint, unit and integration suites, clean activation and upgrade. Verify schema 13, 13 InnoDB tables, binary keys and preservation of pending orders, recovery pause and audit history. Disable starts during upgrade. Check each order series against retained attempts and audit minimums. A database rewind needs manual recovery even after a successful upgrade.
- [ ] Intercept outbound mail. Verify a blank staff address produces no email. Enable a test recipient and check for one labelled Sandbox message per new verified payment and no historical sends. Check address replacement, failed handoffs, duplicate callbacks and cron health.
- [ ] In isolated WordPress with fake terminals and intercepted HTTP, verify Sandbox defaults, distinct signing keys, permissions, nonces, confirmation details, Cancel/Escape and stale forms. Switch modes and back with an outstanding order. Reject mismatched starts and accept its late signed callback exactly once using the original credentials.

- [ ] With simulated evidence, reject bad signatures and mismatches. Verify late success after an alert or revocation, duplicate delivery, listener catch-up and type-3 `0900` without another sale.

## Before staging reactivation

- [ ] Obtain John's explicit authorization for the staging build, window and permitted external checks. Coordinate with Portal and Golf owners before reactivation. Agree who pauses callers, checks shared pages and routes, and coordinates rollback. Confirm a recoverable snapshot and inventory outstanding orders, retained keys and queued work.
- [ ] Confirm Sandbox only, a reserved disjoint order prefix and SharePoint Paused. Review the backlog and original destinations before enabling any sender. Keep the existing live flow untouched. Verify the Production delivery constant is absent, its flag is off and the clone has no production endpoints or credentials.

## Synthetic staging checks

- [ ] Exercise the [receiver test cases](POWER-AUTOMATE.md#4-acceptance-checks) with distinct synthetic obligations, intercepted transport or explicitly approved test flows. Verify that staff cannot enable a locked route. Test an intentionally lost HTTP 200 and a duplicate after restore. Check redacted receipts and exactly one posting for each obligation.

- [ ] Before issuing links, probe the public checkout and redirects with invalid `token` and `rt` markers. Require clean redirects, cache bypass, `no-store`, one `Referrer-Policy: no-referrer`, no trackers and no markers in origin, application, WAF or CDN logs or exports.
- [ ] Check authenticated registration, identical replay after interruption, conflicting reuse, token rotation and cross-source denial. Open two invoices in separate tabs. Prefetch creates no order. Mobile cookie loss permits only status with a valid return credential. Double Pay creates one order.
- [ ] Check `[onz_payments]` on plain WordPress and Etch, Sandbox labels through return and receipt, localized EUR totals and merchant details. Exercise keyboard/mobile dialogs, focus, preserved input, full print and no-JavaScript links. Missing required terms block Pay.
- [ ] Verify Required, Optional and Hidden server-side, visible disclosures and stored responses. Changed wording or documents clear consent and invalidate fresh submissions. Check staff-only history and filtered CSV download.
- [ ] Check idle-site worker heartbeats, expired lease recovery and visible outage alerts.

## Genuine Redsys sandbox evidence

- [ ] On the intended terminal, correlate a fresh hosted sale with portal evidence. Before Continue, verify the signed MerchantURL notification against the stored environment, merchant, terminal, order, cents, EUR `978`, type `0` and `0000–0099`. Confirm one receipt and event, then check payer disclosures and source status.
- [ ] Capture final decline, `9915` and `SIS0142` / `9142`. Require proof the whole order cannot charge before retry. Missing callbacks, browser returns and timers cannot release it. Verify lookup or audited portal reconciliation. Compare omitted PayMethods with `C` on eligible and ineligible wallet devices and check card fallback.

## Power Automate test flow

- [ ] Confirm missing/wrong test secrets return 401 before writes. Verify the approved invoice mapping, booking reference, cents divided once by 100 and comment destination. Leave unknown `paid_at` blank for review and keep `verified_at` separate. Test a secret change, reject the retired secret, check isolation between test destinations and confirm that run history hides secrets, including on errors.
- [ ] Enable only the approved sandbox destination. Lose a response after durable acceptance and replay the same event ID and payload. Confirm one SharePoint entry, no duplicate invoice and HTTP 200 recorded as delivered.

## Rollback and production holds

- [ ] On failure pause starts and delivery, notify Portal/Golf and preserve callbacks, evidence and queues. Keep checkout offline during restore. Pause starts again on the restored database. For each affected environment reconcile gaps and advance above every issued order before resuming. If uncertain, stay paused pending a verified unused prefix. Before enabling cron check staff mail settings and progress. Compare restored sales with SharePoint before sending, since a repeated callback can recreate a receipt with fresh IDs.
- [ ] Confirm order ranges and recovery minimums with John. Keep production blocked pending [v1 release gates](superpowers/specs/2026-12-07-payment-api-design.md#review-and-verification-gates), independent security review and a production delivery or reconciliation plan. Production delivery is implemented but locked pending receiver qualification and owner approval. Production credentials, live payments and deployment each need explicit owner approval.

See [11d](superpowers/specs/2026-12-13-checkout-documents-and-redsys-mode.md) and the [Developer Guide](DEVELOPER.md) for detailed checks and recovery procedures.
