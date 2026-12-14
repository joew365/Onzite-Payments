# 15b · Independent Redsys order series implementation plan

> **For agentic workers** — Use superpowers:executing-plans inline. PM owns separate independent review and both combined suites.

**Goal** — Isolate external suffixes and audited floors while preserving shared internal ordering.

**Architecture** — Seed two durable environment rows and reserve under the existing recovery lock in the attempt transaction. Keep provider matching unchanged.

**Tech stack** — WordPress, PHP 8.5, InnoDB, PHPUnit.

**Spec** — [15b design](../specs/2026-12-14-15b-redsys-order-series.md)

## Global constraints

Work in a private synthetic snapshot on 127.0.0.1 port 34983 with mail suppressed. Keep Production disabled. No commits, staging or remote calls. Use the private PHP and PHPUnit paths with the filters below.

## Review focus

1. A historical high suffix under another prefix must survive upgrade and reinstall.
2. An audited minimum must remain effective before and after the first subsequent Pay.
3. Internal IDs above 99999999 must still allow Pay in a free series.
4. Two different requests arriving together must get distinct orders. A rollback must expose neither a counter advance nor a handoff.
5. Same-number callbacks must stay bound to the correct environment.

### Task 1: Persist each environment's next suffix

- [x] In `tests/Integration/OrderRecoveryTest.php` simulate schema 12, mixed legacy prefixes, a pause and repeat installation. Check the larger existing suffix survives a reinstallation with fewer mappings. Update the version and table checks in `SuiteNamingTest.php` and schema fixture cleanup lists. Extend the schema 11 fixture in `InstallUpgradeTest.php`.
- [x] Run `--filter 'InstallUpgradeTest|SuiteNamingTest|test_schema_12_upgrade'` and confirm missing series storage.
- [x] In `src/Storage/Schema.php` install schema 13 with InnoDB `order_series(environment, next_suffix)`, seeding each series without decreasing existing values or changing audit and attempt rows. Rerun the filter and expect green.

### Task 2: Reserve, recover and report by environment

- [x] In `tests/Integration/{OrderRecoveryTest,RedsysModeTest,CheckoutAttemptTest}.php` exercise the five review cases, missing state, restore through 103, retained mappings, isolated exhaustion and concurrent starts.
- [x] Run `--filter 'OrderRecoveryTest|RedsysModeTest|CheckoutAttemptTest'` and confirm failures from the global allocator.
- [x] In `src/Checkout/OrderRecovery.php` use the series, retained mapping and audit minimum for review and transactional `reserve(mysqli, array, string): ?int`. In `src/Checkout/AttemptService.php` omit the internal key on INSERT. In `src/Admin/OrderRecoveryPage.php` explain independent ranges and restore evidence.
- [x] Rerun both filters plus CSV, late callback and settings checks. Expect green. Lint changed PHP, inspect the diff, stop the private server and hand evidence to the PM. Defer real sandbox, coexistence and restore drills to the release checklist.

## Review and verification

- [x] In `tests/Integration/OperationsTest.php`, change the series environment to a case-insensitive varchar and verify health fails. The check initially returned healthy. Added the binary key to `src/Operations/Health.php` and reran the regression.
- [x] Exercise an audited schema 12 minimum of 510 with only order 1 retained. After a counter rewind, the next Pay still issued 510. Confirm a quota rejection leaves the stored counter unchanged and a late signed sale leaves the same-number Sandbox attempt pending.

The isolated 15b snapshot passed 257 integration tests with 3,440 assertions, 53 unit tests with 398 assertions, lint on 14 changed PHP files and the scoped diff check. The first unit run lacked the two sandbox JSON fixtures in the private copy. Restoring those files resolved the setup errors. The loopback server shut down. Combined review and suite evidence belong in the PM handover. No live or provider tests ran.
