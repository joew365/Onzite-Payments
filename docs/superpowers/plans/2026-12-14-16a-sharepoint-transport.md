# Task 16a SharePoint transport and worker implementation plan

> **For agentic workers:** Use superpowers:executing-plans for the assigned slice. PM owns independent review and both combined suites.

**Goal:** Allow a protected Production route while preserving isolated Sandbox delivery.

**Architecture:** Share one validation and HTTPS transport path. Bind each lease to one configured environment and check again at disclosure.

**Tech Stack:** PHP 8.5, WordPress HTTP API, WP-Cron, MariaDB and PHPUnit.

**Spec:** [16a design](../specs/2026-12-14-16a-sharepoint-transport.md)

## Global Constraints

Synthetic data only. Private snapshot on loopback port 34984 with mail and HTTP intercepted. No external operations, shared stubs, commits, activation or runtime gate definition.

## Review Focus

- Changed signature query, inactive opposite target or matching opaque ID must block both directions.
- A cloned site or truthy string must fail closed.
- A wrong environment or absent request UUID must stop Production disclosure.
- A gate closing mid-batch must preserve outstanding work.
- A lost response must retry identical bytes and an expired lease must never complete.

### Task 1: Transport

- [x] In `tests/Unit/PowerAutomateTest.php` exercise production-shaped jobs with isolated constants and DNS/HTTP doubles. Expect 200 only on the correct route and zero posts on collisions, bad gates and malformed payloads.
- [x] Run `php phpunit.phar --no-configuration tests/Unit/PowerAutomateTest.php` in the snapshot. Observe Production blocked unconditionally and Sandbox collisions accepted.
- [x] Implement `PowerAutomate::route_allowed(string $environment, string $destination, array $config): bool` in `src/Delivery/PowerAutomate.php`. Use the selected environment for binding, request validation and target lookup. Keep HTTP limits and response handling unchanged.
- [x] Check the requested Production secret floor with one and 31 visible characters refused, 32 accepted. Rerun the same command and expect all cases to pass.

### Task 2: Worker

- [x] In `tests/Integration/DeliveryWorkerTest.php` verify explicit scopes, independent cron work, changed gates, overlapping destinations and retry through intercepted WordPress HTTP.
- [x] Run `php phpunit.phar --filter DeliveryWorkerTest` in the snapshot. Observe the missing Production send and incorrect explicit scoping.
- [x] Implement `Worker::dispatch(?callable $send = null, ?string $environment = null): void` in `src/Delivery/Worker.php`. Scope all SQL by environment, consume Task 1 and call `SharePointConfig::selection_is_current($db, $module, $environment)` from 16b.
- [x] Repeat focused suites, lint owned PHP, check the diff, stop the private database and report evidence to PM. Real flow acceptance, cross-site isolation and independent review remain release gates.

### Task 3: Independent review fixes

- [x] Prove that a second destination with the selected secret can send within each environment. Reject the duplicate in `PowerAutomate::route_allowed` and preserve numeric-string IDs. Repeat the focused unit tests.
- [x] Simulate a staff pause, expired lease and replaced claim in DNS validation. Demonstrate the stale POST, then recheck authority in the default transport just before HTTP. Preserve the two-argument custom sender and defer without consuming attempts. Repeat the focused worker tests, lint and whitespace checks.

## Local evidence on 14 December 2026

The original sender rejected the authorized synthetic Production fixture and accepted a shared Sandbox target. The original worker ignored explicit scope, never claimed the enabled Production job and left that queue pending after cron. Additional tests first demonstrated acceptance of a one-character secret, a malformed opposite destination entry and a UUID with a terminal newline. These failures are covered in the passing runs below.

| Snapshot check | Result |
|---|---|
| PowerAutomateTest, SharePointContractTest and RetryPolicyTest | 61 tests, 548 assertions passed |
| DeliveryWorkerTest | 17 tests, 181 assertions passed |
| PHP syntax for the four owned files and scoped git diff whitespace check | Passed |

Private snapshot used loopback port 34984, disabled outgoing mail and short-circuited HTTP in its bootstrap. Only isolated synthetic tests defined the deployment constant. No shared or temporary application stubs. The tests used the 16c ProductionRecoveryFixture, PM Outbox and fixture, and 16b selection implementation. The database shut down after testing. No external acceptance, deployment, independent review or combined suite result is claimed here.

### Independent review follow-up on 14 December

The earlier snapshot above predates two review fixes. The additional tests first observed a send with a duplicate same-environment secret and intercepted a stale POST after each of a pause, expiry, replacement lease or gate closure during DNS. The revised transport rejects duplicate secrets including inactive IDs. The worker checks the current route, live option, verified row and lease after DNS. No attempt is consumed on loss of authority. Custom test senders still receive exactly two arguments.

The focused rerun passed 62 unit tests with 560 assertions and 22 worker integration tests with 239 assertions. All four PHP files passed lint and the scoped whitespace check passed. The private server on port 34984 shut down. PM retains combined verification.
