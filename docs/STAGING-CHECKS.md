# Onzite Payments staging acceptance

## RC5 · pending owner installation

- [ ] Confirm RC5 and Sandbox. Read existing Spanish through Novamira without saving. Expect both effective presets to be `es`, with 52 translated strings.
- [ ] Open a fresh synthetic EUR 12.35 Spanish link. Verify 12,35 € in the summary and Pay label and day/month/year with the site timezone. Verify the amount on a sandbox receipt when a successful sale is authorized.
- [ ] Use a disposable language to compare independent editor selections with Novamira readback. Test resetting one preference, stale revisions and preservation of copy. Keep shared languages unchanged. Check desktop, narrow screens and keyboard navigation. Leave existing orders untouched.

## RC4 · sandbox upgrade from RC3

**15 December 2026 · staging, logged-in browser and fresh Novamira session.** Active 1.0.0-rc4, Sandbox banner and order ending 0011 confirmed. History, detail and case show cancellation and retain the evidence warning. Daily summary for 14 December UTC matched the single verified EUR 12.35 payment. Exceptions reported 10 overdue, 1 review and 0 excess sales. History showed 10 pending, including 1 review. Delivery status showed all counters zero and health showed empty queues. This does not exercise a receiver.

Validated, saved and read back 52 Spanish strings. Created one synthetic two-hour invoice RC4-ES-1512 with request-local registration on the staging fixture. No persistent source change. No Redsys submission or new attempt. This did not test external REST authentication. The active Spanish card fit at 320, 390 and 1440 CSS pixels empty and filled. The site header overflowed at 320. CSS 0.4.2, resting and hover colours, keyboard focus, email validity and Required checkbox gating observed. Server validation and screen reader announcement remain open. Spanish uses default English amount and expiry formatting. Both links opened the same sandbox placeholder in a new tab. Test overlays separately with configured local documents. No legal settings changed.

- [x] Check the plugin version and Sandbox banner. Inspect the existing order ending 0011 for Cancelled (9915), Pending and Review evidence. Leave the order unresolved.
- [ ] On the deployed theme, check empty and filled email and comment borders on phones and desktop. Confirm checkout.css version 0.4.2 and check hover and keyboard focus.
- [ ] Check validation in each acknowledgement mode using a disposable sandbox fixture. Only Required should mention the checkbox. Check custom translations for the new `invalid_fields` key. Verify alert announcement with a screen reader.

## Optional abilities · after RC2

**Task 21B · RC3 staging via Novamira, 14 December 2026.** At 20:05 UTC all eight discovered permission callbacks allowed the connected administrator, denied access with manage_options suppressed by a temporary user_has_cap filter inside the same request, and allowed access after removing it. No user roles changed. This does not exercise a second MCP login or hub policy. Disabled synthetic forms rendered on the server with Sandbox labels, two resolved document entries and correct Pay text in English, Swedish and German. A request-local qzx overlay applied the test Pay label while inheriting English email text. Original translation overrides matched after removal. No orders, setting writes or external sends. Actual theme layout, physical phones and the restricted-account MCP connection remain separate checks.

**14 December 2026 · RC3 Sandbox · 19:21–19:22 UTC.** Owner confirmed the eight entries in Novamira. PM verified the same eight via MCP discovery and exercised all eight through Novamira. English, Swedish and German each reported 51/51. Validation left the list unchanged. A temporary unused qzx language saved three overrides, inherited the other 48 and was removed. The first client run expected JSON for the stale write error and still completed cleanup. Repeated with plain-text error handling, confirmed the outdated revision was rejected and read back unchanged values. After cleanup the original language list, effective translation option content, document settings, receipt totals and health counts matched the initial checks.

The UTC daily report for 14 December matched one Sandbox receipt for 1,235 EUR cents. Health matched ten overdue attempts at the 15-minute threshold, one review and zero excess sales. All five SharePoint issue and queue counts were zero. No delivery test performed. Browser rendering, changed permissions and operation with Novamira disabled remain separate checks.

- [ ] Discover all eight `onzite-payments/` operations through Novamira. Verify unauthorized accounts cannot execute them, including after permissions change. Check that the ordinary settings and checkout work with Novamira disabled.
- [ ] On an isolated copy choose an unused test language. Validate the [sample patch](NOVAMIRA.md), verify no change, then save. Check fallback and legal links in a browser. Confirm an outdated revision is rejected. Delete only the newly added, unused test language. Verify unchanged existing translations and document settings.
- [ ] Compare the three Sandbox reports with verified receipts by UTC verification date and Payment Health. Confirm no payer data, external sends or changes to payment or delivery state. Production remains outside this check.

**Partial verification.** Use synthetic records only. For each check record build, UTC time, reviewer, result and a redacted evidence reference. Exclude personal data, secrets, payment links, cookies and raw payloads. Leave blocked checks open.

## Task 18 acceptance · RC2 staging in progress

- [ ] After installing a build containing 21A, verify RC2-CANCEL-1412 in the Sandbox list, Cancelled filter, detail and CSV. Require Pending, Cancelled (9915) and Review evidence together. The case must warn about the authorization conflict and must not invite replacement payment. RC3 still shows the waiting or incomplete label. A read-only staging check confirmed that the signed record carries a Boolean true conflict flag and JSON null normalized authorization.

14 December 2026, Sandbox terminal 040, RC2-CANCEL-1412, order ending 0011. Direct Avbryt before entering card details displayed SIS9915. The 17:37:10 UTC read-only check found a signed 9915 received at 17:36:29 UTC, matching merchant, terminal, type 0, EUR 12.35. Authorization conflict flagged, no normalized authorization, one pending attempt, zero receipts and zero events. The owner’s history screenshot showed Review evidence alongside Awaiting response. That label is misleading for a received response under review. Check the original authorization field in the portal before drawing conclusions. No retry qualification.

- [ ] In history verify RC1-CANCEL-1412 stays Pending with Cancelled (9915) and a link from its detail to the matching Sandbox case. Compare the filtered CSV. Check the original link in a fresh browser while valid and verify Check again sends a GET. Use a fresh fixture if expired.
- [ ] With no response, verify Awaiting response becomes Incomplete at the environment threshold. Check that no order is created. Confirm a subsequent signed sale updates the correct receipt and resolves the pending page.
- [ ] Qualify cancellation and timeout separately on the intended terminal. For a newly qualified fixture verify Abort, reopen the same invoice in another browser, Try again, and submit Pay once. Confirm exactly one replacement order. Never qualify from a screenshot or elapsed time alone.

**RC2 portal comparison.** The SHA-256 digest of the transcribed merchant parameters matched the stored signed notification for order ending 0011. Response 9915 carried exactly six literal plus signs in the authorization field. Order ending 0010 showed an empty string. Neither notification included the optional retry field. RC2 flags a non-empty failure authorization for review and the history query excludes review responses, incorrectly falling back to an age-based label. Preserve the review warning and show the reported cancellation. Confirm placeholder semantics and whole-order closure separately before changing retry rules.

## Sandbox authentication cancellation · 14 December 2026

RC1 exercise, terminal 040, RC1-CANCEL-1412, order ending 0010, EUR 12.35. After the owner cancelled the Visa authentication challenge, the hosted page showed an authentication error and offered another card or method on the same order. At 16:49:00 UTC a read-only Novamira check showed pending, no recorded callback evidence, zero payments and zero events.

**Hosted Avbryt · signed cancellation received.** On the same order the owner then selected Avbryt and saw SIS9915. Before Fortsätt, the 16:50:11 UTC read-only check showed a signed type 0 response 9915 recorded at 16:49:46 UTC, outcome ignored, state pending, no authorization, zero payments and zero events. The fixture had no final-unpaid rule. Confirm the whole order cannot later charge on this terminal before qualifying a retry.

**After Fortsätt · pending safeguard passed.** The owner saw the Swedish pending message with no payment or retry control. At 16:51:27 UTC the PM rechecked all attempts for this request. The only order remained pending with signed 9915, zero payments, zero events and zero deliveries. The message implies no response arrived even though a cancellation was received. Distinguish cancellation awaiting finality from a missing response in future copy. Retry qualification remains open.

**Original link reopened · retry blocked in RC1.** At 16:55:54 UTC the owner still saw the pending page. The unexpired invoice had one pending attempt, signed 9915, zero payments and zero events. The saved rule set was empty and no current 9915 rule existed. Enabling a future rule alone cannot resolve this attempt. Before release, qualify whole-order cancellation, prove an audited resolution path for older pending attempts and retest the same link through Try again and Abort. Verify only a fresh Pay creates a new order.

## Sandbox sale · 14 December 2026

**Paid link reopened · passed.** The owner reopened the original RC1-TEST-1412 link and saw the same Swedish receipt without a Pay option. At 16:45:33 UTC the PM's read-only staging check counted one request, one attempt, one order ending 0009, one verified payment and one event. This exercise did not test simultaneous submissions or a different browser.

RC1 staging exercise (schema 13, deployed archive hash unverified). Owner screenshots and PM read-only Novamira checks for synthetic reference RC1-TEST-1412, order ending 0009, terminal 040. Visa Challenge succeeded for EUR 12.35. Before browser return, the 16:43:00 UTC check found one verified payment and one event from a signed type 0 sale with response 0000, verified at 16:42:25 UTC. The Swedish receipt after Fortsätt matched the reference, amount, order, authorization and verification time. At 16:43:55 UTC the counts remained one each. SharePoint was Off. The terminal timezone was unset and paid_at remained null. Confirm terminal timezone before testing payment time on a new sale. This covers the successful return only. Registration used a scoped fixture. Real caller authentication, portal correlation, delivery and negative paths remain open.

## Local prerequisites

Use the [developer record](DEVELOPER.md) for existing local evidence. Confirm it applies to the candidate being staged. Deferred PHP registration changes belong to Suite integration.

- [ ] Obtain PM results for lint, unit and integration suites, clean activation and upgrade. Verify schema 13, 13 InnoDB tables, binary keys and preservation of pending orders, recovery pause and audit history. Disable starts during upgrade. Check each order series against retained attempts and audit minimums. A database rewind needs manual recovery even after a successful upgrade.
- [ ] On a disposable copy only, repeat the [damaged restore drill](QA-17b-restore.md). Verify failed upgrade preserves the previous version. On current schema, a missing series key or ambiguous rows must block new starts, warn staff and preserve signed late callbacks. Reconcile all affected orders against independent evidence before reopening checkout.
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
- [ ] Verify Required, Optional and Hidden server-side, visible disclosures and stored responses. Changed wording or documents clear consent and invalidate fresh submissions. Check staff-only history and filtered CSV download. Test the enlarged target at each edge on a phone. Opening terms or privacy must never toggle consent. Check placeholder visibility with the actual theme.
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
