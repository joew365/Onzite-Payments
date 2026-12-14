# Onzite Payments public API v1 implementation plan

> **For agentic workers:** Use `superpowers:subagent-driven-development` or `superpowers:executing-plans` to implement the tasks. Track each step with its checkbox.

**Goal.** A SharePoint flow or an installed WordPress plugin can register an obligation, take one full EUR payment, and recover the verified result even after a lost response.

**Architecture.** REST and PHP call one payment workflow. Transactional storage enforces uniqueness and persists payments and events together. The Redsys adapter authenticates provider evidence. Checkout, listeners and Power Automate consume workflow results.

**Tech stack.** Native WordPress, PHP, MySQL/MariaDB transactional tables, a server-rendered shortcode and small browser scripts. Development tooling may use Composer, PHPUnit with the WordPress test library, and WordPress Coding Standards.

**Spec.** Read the [approved Revision 2](../specs/2026-12-07-payment-api-design.md) and [repository policy](../../../AGENTS.md). Public fields, statuses, error codes, permissions and examples in the spec are the contract.

## Standalone v1 release scope

Owner-approved feature freeze, 14 December 2026. Prioritize a controlled replacement at [playagolf.se/betala](https://playagolf.se/betala). Use the [staging checklist](../../STAGING-CHECKS.md) to record evidence. The following gates remain open until verified.

- [ ] Qualify the intended Redsys sandbox terminal for successful, interrupted, declined and delayed payments, duplicate prevention and safe recovery.
- [ ] Complete the production SharePoint delivery design and implementation. Prove the Power Automate test flow records the correct booking and payment once, including after a lost response, without duplicate invoicing. Keep Production disabled pending approval.
- [ ] Review the multilingual checkout, receipts, essential payment administration and notifications with staff. Verify incident handling and recovery without Portal or any booking plugin installed.
- [ ] Complete security review, automated checks and recovery drills. Document installation, outstanding orders, separate order ranges, handling of existing links and callbacks, cutover and rollback before requesting production approval.

Keep existing PHP contracts and regression coverage. Defer new Suite integrations and acknowledgement workflows, advanced dashboard features, split payments and additional providers. Future integration tests below apply to later releases.

## Global constraints

- The repository starts with documentation only. Paths below describe future work. Keep the existing live Redsys flow in service. Keep the reference plugin local and use it only for diagnostic scenarios.
- Target the patched PHP **8.5** branch (8.5.13 on the planning date) and **ECMAScript 2025**. PHP 8.6 and ECMAScript 2026 are the succeeding releases. Confirm current security patches at setup. WordPress lists PHP 8.5 in its compatibility matrix. Verify the actual GridPane site's PHP-FPM and CLI versions, database engine, WordPress/Etch versions and supported browser versions before locking the test matrix. Use progressive enhancement for the Pay button. Raise any secure-support conflict before changing targets. [PHP releases](https://www.php.net/archive/2026.php) · [ECMAScript editions](https://ecma-international.org/publications-and-standards/standards/ecma-262/) · [WordPress compatibility](https://make.wordpress.org/hosting/handbook/compatibility/) · [GridPane PHP selection](https://gridpane.com/kb/change-the-php-version-of-a-gridpane-site/)
- Implement full collection only. Preserve one request to many receipts, integer EUR cents, case-sensitive source keys, independent access grants, and one public verified-payment event. Keep Golf integration and background reminder-email URLs out of v1.
- Use native REST for asynchronous interfaces. No runtime dependency on ACF, WooCommerce or a builder. Test both a clean WordPress page and an Etch page. Ship bundled EN/SV/DE, editable frontend text and English-only plugin admin.
- For each task, run the focused test in red, implement, run it in green, then run the accumulated suite. Add the test command and any redacted sandbox evidence to the Developer Guide. Commit each independently verified slice. Never commit credentials, bearer tokens or raw customer evidence.

## Review focus

- [ ] Before the first Payments release or first suite caller, implement the [Payments suite preparation brief](../specs/2026-12-09-payments-suite-integration-preparation.md). Verify the naming migration on existing requests and pending orders, then publish the tested contract with the Suite lead.

1. A response lost just before expiry must replay after expiry, including after token-key rotation. Exercise the real REST dispatch and database race in Task 1.
2. Logged-out cron and another logged-in member must both fail to obtain a user's checkout URL. Two invoice tabs must retain distinct payer context. Exercise the helper and browser in Task 2.
3. A stale form posted after another tab saw a decline must never mint another payable order. Exercise attempt generations and concurrent claims in Task 3.
4. An audited portal recovery racing a late signed success must produce one receipt. A refund or an inconclusive search must never credit a sale. Exercise competing evidence in Tasks 4 and 6.
5. A lost HTTP 200 after SharePoint acceptance must preserve one posting even when the worker restarts. Exercise both sender and receiver in Task 5.

## File map and execution order

Use the repository root as the plugin directory. `onzite-payments.php` wires activation and native hooks. Place registration and status in `src/Requests/`, payer UI in `src/Checkout/`, Redsys in `src/Providers/Redsys/`, verified receipts in `src/Payments/`, and deliveries in `src/Delivery/`. `src/Storage/Schema.php` owns versioned migrations. Each task below introduces the files it needs. Public PHP functions live in `src/api.php`. Run commands below from the plugin root against a disposable WordPress test database.

### Task 1 — Register, replay, read and revoke

**Files and interfaces.** Create the bootstrap, `src/api.php`, `src/Storage/Schema.php`, `src/Requests/RequestService.php`, `src/Requests/RestController.php`, `tests/Integration/RequestsTest.php` and the development test bootstrap. Implement the spec's PHP register/get/revoke functions and three REST routes. Return the specified receipt or status projection. Keep the request uniqueness key scoped to environment and source.

- [ ] Start `RequestsTest` with native REST dispatch. With a controlled clock, register before expiry → **201**, replay exactly at or after expiry → **200**, same receipt, expired status. Same expired terms with a fresh source key → **400**. Existing key with changed terms → **409**. Malformed RFC 3339 or missing offset → **400**. Run `vendor/bin/phpunit --filter RequestsTest` and observe the missing-route or behavior failure.
- [ ] Configure `args.expires_at.validate_callback` to validate RFC 3339 syntax, valid calendar value and explicit offset only. Normalize the timestamp, look up the caller's key, compare its immutable terms, then apply the future-expiry rule **only when creating**. Resolve concurrent inserts through the unique constraint and reread the winner. Test canonical-equivalent timestamps, identical replay after revocation, conflict after expiry, wrong source/transport, 401/403/404 and 422 for split requests.
- [ ] Create request and grant tables with binary key comparison, unique source/request and protected token-digest lookup. Verify replay and cross-request token reuse for active and closed grants across key rotation. Reject floats, strings, unsupported currencies, amounts outside 1–99,999,999 cents or the merchant limit. Drive two simultaneous registrations through independent connections. Assert one row and one receipt identity. Test fresh installation and repeated schema migration.
- [ ] Run the focused suite and verify that revocation is idempotent and status exposes an empty payments array, gross totals, unresolved flag and nullable next check. Commit registration, schema and test harness together.

### Task 2 — Issue authorized checkout URLs and render the common page

**Files and interfaces.** Extend `src/api.php` with `onz_payments_v1_checkout_url( $source, $source_request_id )`. Create `src/Checkout/Access.php`, `src/Checkout/Page.php`, `src/Checkout/Texts.php`, `src/Admin/Settings.php` and `tests/Integration/CheckoutAccessTest.php`. Consume Task 1's stored grant and request status.

- [ ] Test a `wp_user` grant for user 42. Matching current user → same-site checkout URL. User 43, logout and **cron with current user 0** → `WP_Error`. A valid locator supplied by another user still denies access. Run `vendor/bin/phpunit --filter CheckoutAccessTest` and confirm the failing cases.
- [ ] Compare the actual current user ID to the bound user and enforce source permission synchronously in the helper. Recheck when displaying and submitting. Keep later reminder-email issuance a separate API design decision.
- [ ] Implement the configured shortcode page, invoice-link exchange and request-scoped sessions. A scanner GET causes no financial write. Test two invoice links in separate tabs, cookie loss, abandoned-draft expiry, field escaping, bundled translations and localized overrides with English fallback. Verify English admin under Swedish and German WordPress locales.
- [ ] Set `--onzp-field-border` to `#BDC6BF`, a light grey-green. Give empty email and optional comment fields editable EN/SV/DE placeholders at full opacity using `--onzp-placeholder`, defaulting to `var(--onzp-field-border)`. Keep persistent labels, required/optional wording, errors and entered text in their existing readable colors. Check empty, filled and restored fields on mobile. Placeholder contrast is 1.75:1 on white against the 4.5:1 normal-text criterion. [WCAG text contrast](https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html)
- [ ] Repeat the focused test, exercise the page without JavaScript and verify the configured same-site URL. Commit.

### Task 3 — Claim one attempt and hand it to hosted checkout

**Files and interfaces.** Add `src/Checkout/AttemptService.php`, `src/Providers/ProviderAdapter.php`, `src/Providers/Redsys/Checkout.php`, `assets/checkout.js`, and `tests/Integration/CheckoutAttemptTest.php`. The start operation consumes a stored request, session-bound submission key and form inputs. It produces the current attempt/status or a provider handoff.

- [ ] Run `vendor/bin/phpunit --filter CheckoutAttemptTest` against tests for two simultaneous Pay submissions, a different payer with the same invoice link, a stale submission generation and a lost handoff response. Assert one active claim, one merchant order, zero duplicate starts.
- [ ] Lock the request, recheck access/CSRF/amount/expiry, reserve the payable amount and persist the attempt, amount and configuration before external interaction. Generate disjoint merchant order numbers for the proposed terminal. Keep the browser amount informational. Disable Pay immediately and submit the signed handoff in the same tab.
- [ ] Test verified final failure → **Try again / Abort**. Try again reloads prior inputs for the original payer only and issues a fresh generation. Only a new Pay creates another order. Abort clears the draft. A signed `?rt=` with lost cookies permits minimal read-only status. Clean the URL and require the original grant or fresh matching login before Pay.
- [ ] Verify duplicate-start behavior with independent database connections, then perform a sandbox handoff and check the merchant order matches the stored attempt. Commit.

### Task 4 — Verify sales and publish durable receipts

**Files and interfaces.** Add `src/Providers/Redsys/Notification.php`, `src/Payments/Verification.php`, `src/Payments/ReceiptStore.php` and `tests/Integration/VerificationTest.php`. Consume an attempt and authenticated normalized evidence. Produce the spec's payment projection, one durable event per sale and the post-commit `onz_payments_v1_payment_verified` action for configured PHP destinations.

- [ ] In `VerificationTest` use a version-pinned signature test vector and redacted terminal fixtures. Valid matched type 0 sale with response 0000–0099 → one receipt. Wrong signature or mismatched order, environment, FUC, terminal, amount or currency → zero credits. Test refund type 3/0900, empty lookup and provisional decline. Run `vendor/bin/phpunit --filter VerificationTest` red.
- [ ] Implement the native direct HTTPS callback, signature verification over the received encoded fields, evidence normalization and atomic payment/event persistence. Apply the approved signed-push exception in AGENTS.md. Acknowledge only after durable acceptance. Separate gross receipts from refunds and external transfers. Surface a distinct verified excess capture and retain its ID.
- [ ] Race authenticated callback, redelivery and manual evidence for the same sale. Test one action's missed delivery with a disabled plugin using its own request key on reactivation. Verify deterministic gross/remaining/excess projections with a fixture containing two legitimate future share receipts. Runtime v1 still rejects split registration.
- [ ] Run focused tests; verify a paid sandbox order with no browser return, then replay notifications including an older failure. Expect one receipt, one event and no downgrade. Record the shared financial identity used across portal/callback evidence, including cases with missing optional IDs. Commit.

### Task 5 — Deliver the verified event to SharePoint

**Files and interfaces.** Add `src/Delivery/Outbox.php`, `src/Delivery/PowerAutomate.php` and `tests/Integration/DeliveryTest.php`. Consume Task 4's committed event and per-destination field allowlist. Produce a delivery record and staff-visible outcome.

- [ ] Include the persisted Redsys `merchant_order` in the verified payment event and the SharePoint destination allowlist. Power Automate writes it as text on the payment record alongside the Onzite payment ID. Verify an order with leading zeros survives delivery and storage exactly. Use the environment and merchant or terminal context when reconciling.

- [ ] Before building this integration, obtain the approved redacted payload, booking-list mapping from `reference`, amount units, payment date fallback, comment destination and sender authentication/test vector. Agree how the flow validates and deduplicates `event_id`. Record configuration names only.
- [ ] Run `vendor/bin/phpunit --filter DeliveryTest` against a receiver double that accepts the event then drops its response. Retry must carry the same event ID and body with a fresh signed timestamp. A received **HTTP 200** ends WordPress delivery. Test 202, 429, persistent 4xx, timeout and 5xx according to the spec.
- [ ] Implement leased delivery, bounded backoff, destination validation on save/send, deployment allowlist, authorized staff selection and shared-secret header verification and rotation fixtures. Restrict payer fields by destination. Preserve plain-text JSON comments, protect spreadsheet insertion and keep comments out of CSV/logs/local actions.
- [ ] Repeat against the test Power Automate flow. Check one SharePoint payment and the intended `CustomerInvoices` outcome after dropped acknowledgement and staff replay. Verify protected token reuse after a registration crash and route conflicting 409s to investigation. Commit.

### Task 6 — Reconcile uncertainty and give staff safe recovery

**Files and interfaces.** Add `src/Payments/Reconciliation.php`, `src/Admin/PaymentCases.php`, `src/Operations/Commands.php` and `tests/Integration/RecoveryTest.php`. Consume stored attempts, capability flags and due jobs. Read/update cases via the same verification service as the callback.

- [ ] Test short timer → updated pending message; longer timer → case/alert; manual-only review → unresolved with null `next_check_at`. An empty portal result cannot unlock Pay. Positive audited closure → retry allowed only for a valid grant and payable request. Run `vendor/bin/phpunit --filter RecoveryTest` red.
- [ ] Implement `wp onzite-payments reconcile-attempts`, `deliver-events`, `replay-event <event_id>` and `health`. Add nonce/capability-protected staff reconciliation recording actor, time, reference, financial match and evidence. Keep independent active lookup capability-specific; Redsys remains SOAP-free. Emit deduplicated ops alerts and preserve local visibility during a Power Automate outage.
- [ ] Exercise lease expiry, worker crashes and no-traffic scheduling. In GridPane staging, wire system cron (start with one minute), verify heartbeat, then disable traffic-driven WP-Cron. Test late success after alert, expiry or revocation; keep the order blocked until terminal-proven final closure. Verify two payments across bank transfer/card require finance's manual reconciliation even when WordPress excess is zero.
- [ ] Run focused tests and check `wp onzite-payments health` on staging with both healthy and deliberately stale workers. Verify restore/upgrade with a pending attempt before reopening starts. Commit.
- [ ] Add a restricted, audited operation to advance the next Redsys order number within the configured prefix. Validate the prefix and range, reject decreases, and apply the new minimum atomically against concurrent Pay claims. Preserve prior merchant orders and their attempt mappings. Keep new starts paused after a restore while staff reconcile the gap and establish the highest issued number in that prefix using Redsys/acquirer records and any retained attempt records. SharePoint's verified-payment records corroborate completed sales. If the highest issued number cannot be established, use a verified unused prefix before reopening starts. Test restoring a sequence ending at 100 after 101 and 102 were issued, with 102 still pending. The next issued order must have a suffix of at least 103. Reconcile requests from the restore gap before allowing another charge for those balances.

### Task 7 — Qualify the terminal and review the release

Finance handles any rare duplicate collection after a restore manually, including a refund where needed. SharePoint and bookkeeping retain the accounting history. The v1 restore workflow reconciles the gap manually. A SharePoint history import is outside v1.

**Files.** Update `docs/DEVELOPER.md` with versions, redacted observations, reproducible commands, known gaps and escalation ownership. Add regression tests to the owning suite for discrepancies.

- [ ] Run `vendor/bin/phpunit` and the project's WordPress Coding Standards check. Verify no runtime dependencies on a clean site and test the complete localized flow on Etch/GridPane. Exercise cache exclusions, mobile banking-app return, two tabs, revoked user, scanner visits, leaked-URL prevention and the merchant disclosures on receipts.
- [ ] On the intended sandbox terminal, record paid, cancelled (9915), timeout (SIS0142/9142) and final-decline cases, including whether the old order can still charge. Check disjoint order ranges alongside the old flow, hosted expiry, wallet behavior with `C` versus omission, card fallback, portal-refund callbacks and partial refunds. Leave unsupported capabilities disabled. Keep unresolved money blocked.
- [ ] Complete security-focused code review of the public routes, signature and matching logic, data privacy, critical concurrent writes, outgoing authentication, and staff recovery. Verify worker alert SLA, staff response commitment and backup owner, evidence retention, matching tax invoice and recovery from stale backups. Record pass/fail for each case and fix release blockers.
- [ ] Commit the verification record. Present it for production review. Using production credentials, processing live payments and deploying each require explicit owner approval.

## Future Suite integration tests

These checks belong to the [optional Portal integration](../specs/2026-12-09-payments-suite-integration-preparation.md#optional-portal-discovery). Standalone v1 has no Portal prerequisite.

- [ ] Test Payments alone, Portal first and Portal activated after Payments has settings, receipts and pending orders. Verify discovery on the next request, one registration per request, unchanged records and no manual setup.
- [ ] Test incomplete registration, registration failure, incompatible versions and deactivation of a booking plugin or Portal. Verify accurate dashboard status, native permissions, unaffected standalone operations and retained unacknowledged work.
- [ ] Reactivate Portal and the booking plugin in both orders. Verify that only compatible extensions return, that a missed event catches up and that replay after a lost acknowledgement applies the booking update exactly once.
