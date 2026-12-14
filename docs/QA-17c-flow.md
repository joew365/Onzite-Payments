# Task 17c · Standalone SharePoint workflow simulation

**Local pass on 14 December 2026.** The [focused integration test](../tests/Integration/StandaloneSharePointTest.php) passed on `ecce819a3e53de8d5a3a7a56028668fa538923b2` plus this test. PHPUnit reported 3 tests and 286 assertions. PHP lint passed. Two obligations with the same reference and amount produced **two simulated payments and two simulated invoices**, one pair for each registered request.

## What the run established

| Scenario | Observed result |
|---|---|
| Lost registration response | The simulated caller retained the original key, terms and token, ignored the first 201 and recovered the identical receipt with 200. Changed cents on the same key returned 409 and `request_conflict`. Replay after payment still returned the original receipt. Source status showed one receipt, paid in full, zero outstanding and `show_receipt`. |
| Equal deposit and balance | Both used the same reference and 123445 EUR cents. The balance arrived first. Distinct request, order, payment and event IDs survived registration, checkout and delivery. A second connection saw the verified sale and pending event before dispatch. Repeating each signed callback returned 200 without another receipt or job. |
| Lost 200 after acceptance | The model committed the inbox record before simulating a timeout. The worker recorded status 0 and scheduled a retry. Processing stopped after posting the payment. The identical retry received 200, preserved Processing and allowed invoicing to resume without a second payment. Further identical deliveries left both completed obligations unchanged. |
| Outage before acceptance | A simulated 503 left no new inbox record. Both this and the lost response scheduled a 60-second delay. An immediate worker run sent nothing. Advancing only the due time allowed the original event and exact body to succeed on attempt two. |
| Conflicting duplicate | The interceptor changed cents under an accepted event ID after capturing the original sender bytes. The model returned 409 and retained the original item. WordPress stopped retries and still reported the payment as paid. After removing the injected fault, an administrator used the event-bound form nonce to requeue the original delivery. The audit recorded the actor and 409. The subsequent 200 produced no extra posting. |
| Mapping and review | Exact decimal conversion produced EUR 1234.45 and EUR 0.01. The payload preserved leading zeros, blank and multiline Swedish comments, nullable authorization and the fixture terminal's signed date converted to UTC. Unknown payment time stayed null. The model recorded that payment and held invoicing for review. A recreated sale with fresh event and payment IDs, and a separate unknown request, went to Review without another posting. |
| Receiver rejection | Missing, empty or incorrect secrets returned 401. Wrong environment, omitted request ID, selected invalid fields and extra keys returned 400. The inbox stayed empty for these probes. |

## Test boundary and reproduction

The test uses the WordPress REST routes with a fixture identity, token-based checkout, independently signed synthetic Redsys notifications, the real Sandbox queue, worker, HTTP sender and staff replay logic. It intercepts HTTP at `pre_http_request`, stubs DNS and URL validation in isolated PHP processes and intercepts mail. The [Sandbox schema](payment-verified.sandbox.schema.json) permits `request_id` as an optional field. This destination requires it to distinguish equal obligations. The synthetic terminal alone uses Europe/Madrid.

The receiver model saves immutable bytes in an event-keyed InnoDB inbox. Another connection must read the same bytes before the model returns 200. A sequential processor matches the saved request ID, reference, cents and currency against the in-memory registration map. Separate payment and invoice rows enforce uniqueness within this single destination and terminal. The test resumes from saved effects. It compares exact bytes for duplicate delivery and exercises selected validation rules. It does not emulate Power Automate JSON normalization, a complete schema validator, simultaneous list writes, a server crash or a database restore.

For a focused rerun, follow the [disposable environment instructions](START-HERE.md#local-checks-from-a-fresh-checkout) with an isolated snapshot. This run used `.test-runtime/task-17c/plugin`, PHP 8.5.13, PHPUnit 12.5.48, WordPress 7.1.5 and MariaDB 11.4.10. Only the snapshot bootstrap selected `127.0.0.1:34989` and installed HTTP and mail guards before WordPress installation. With the test WordPress path and disposable database environment set, run from that snapshot.

```powershell
& ../../php/php.exe -l tests/Integration/StandaloneSharePointTest.php
& ../../php/php.exe ../../phpunit.phar --do-not-cache-result --testdox tests/Integration/StandaloneSharePointTest.php
```

The test file matched the workspace copy. No model tables remained. The private database under `.test-runtime/task-17c/data` shut down cleanly. The PM owns both combined suites and independent release review.

## Remaining release checks in priority order

1. **Prove durable acceptance in the tenant.** WordPress stops at HTTP 200. Verify that every 200 follows a confirmed inbox write or an identical saved item. Exercise concurrent duplicates, lost responses, 409 and 503, and interrupted invoicing against the [actual test flow](POWER-AUTOMATE.md#4-acceptance-checks).
2. **Prove obligation matching and restore handling.** Persist the registration receipt before issuing a link. Require `request_id` in the test destination. Verify booking and invoice mapping, unknown dates, and staff review of an existing order or obligation with fresh IDs.
3. **Qualify the external boundaries.** Authentication over HTTP, TLS and DNS, secret rotation, run-history privacy, scheduling, genuine Redsys evidence and real SharePoint writes remain open on the [staging checklist](STAGING-CHECKS.md). No tenant, provider or staging access occurred. Production remains locked.
