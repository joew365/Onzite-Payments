# Task 16c · Delivery recovery implementation plan

> **For agentic workers** use superpowers:executing-plans inline. PM owns the combined review and suites. No further delegation or commits.

**Goal** — Keep every recovery action and CLI delivery pass within its selected environment.

**Architecture** — Reuse the locked receipt checks and audit transaction. Pass the selected environment to the shared selection, route and worker interfaces.

**Tech stack** — Native WordPress, WP-CLI, PHP, mysqli, MariaDB and PHPUnit.

**Spec** — [16c delivery recovery](../specs/2026-12-14-16c-delivery-recovery.md).

## Global constraints

Use the isolated synthetic snapshot on loopback port 34986. Block external HTTP and mail. Define the production constant only in isolated test processes. Keep the existing sandbox contracts and preserve concurrent work.

## Review focus

- A stale production form must fail after the gate closes.
- A pause committed outside the object cache must block a pending staff action.
- A changed receipt body must survive refusal untouched.
- A default or inherited CLI invocation must never select production.
- Simultaneous jobs must not cross environment boundaries.

### Task 1: Staff actions

- [x] In `tests/Integration/DeliveryReplayTest.php` exercise production replay, nonce, role, gate, changed bytes, audit and locked paused recovery with an independent selection write. Run PHPUnit with `--filter DeliveryReplayTest` and observe missing production controls or wrong-environment recovery.
- [x] In `src/Admin/History.php` and `src/Admin/DeliveryRecovery.php` carry the environment through the form, nonce, locked query, selection check, audit, update and redirect. Add a trailing `string $environment = 'sandbox'` to replay, replay_cli and recover. Use `PowerAutomate::route_allowed($environment, $destination, $config)` for production and `SharePointConfig::selection_is_current($db, $module, environment: $environment)` for both.
- [x] Repeat the filter and check all cases pass.

### Task 2: Scoped CLI

- [x] In `tests/Integration/CommandsTest.php` exercise explicit and inherited options, mixed pending queues, gated replay and original payloads. Run PHPUnit with `--filter CommandsTest` and observe the rejected explicit option.
- [x] In `src/Operations/Commands.php` register the optional environment on delivery commands only. Validate it and pass it to `Worker::dispatch(environment: $environment)` or `DeliveryRecovery::replay_cli($id, $environment)`.
- [x] Repeat the filter, then run `--filter 'DeliveryReplayTest|DeliveryTest|CommandsTest|SharePointSettingsTest|DeliveryWorkerTest'` in the snapshot. Expect zero failures. Lint changed PHP, review the scoped diff, run `git diff --check` on owned files, stop MariaDB and record evidence for PM.

## Evidence and handoff · 14 December 2026

The original code omitted the production replay form, offered enabled recovery with a closed gate and rejected explicit CLI environments. An intermediate check against the older worker exposed a second issue. PHP silently ignored an extra positional argument and picked up a sandbox job during a production pass. The named environment argument now makes a missing parameter fail closed. Keep the 16a and 16b parameter names stable.

The private snapshot used the real shared interfaces and the new synthetic invoice helper in `tests/Integration/ProductionRecoveryFixture.php`. Only the snapshot changed the test database port and installed blanket mail and HTTP interceptors. CLI transport tests also used local DNS and response doubles. No temporary plugin stubs. The database shut down normally.

- Replay passed 8 tests and 171 assertions, including both successful admin redirects, gate closure and a production pause saved from a second connection.
- CLI passed 9 tests and 693 assertions, including mixed queues and inherited option refusal.
- The five focused classes above passed 76 tests and 1,765 assertions in total. The six owned PHP files passed lint. Scoped whitespace and diff checks passed.

The WP-CLI fixture invokes registered callbacks. A real WP-CLI parser, browser, cron schedule and receiver were outside this check. PM owns the combined suites and independent security and correctness review. Production stays disabled.

### Task 3 · Review fix for a concurrent selection change

- [x] In `tests/Integration/DeliveryTest.php` change the saved option from a second connection after the callback reads its configuration. Verify that Off skips, Paused queues, deletion restores deployment defaults, corrupt selections create only a recovery record and duplicates cannot change the result. Run the new cases against the original implementation to reproduce the stale decisions.
- [x] In `src/Delivery/SharePointConfig.php` retain the deployment default before applying a staff override. Resolve the persisted option using a locking read on the supplied connection, safe decoding and the same selection checks. In `src/Delivery/Outbox.php` use that pinned result before the queue decision. Preserve existing nonce, original destination and selection checks for recovery. No provider, payment approval or worker changes.
- [x] Run focused delivery, recovery, settings and verification tests on private port 34986. Check lint, diff and service shutdown. Defer combined sign-off and independent review to PM.

**Review evidence · 14 December 2026.** The nine initial stale-option cases failed on the previous code. Two additional failures showed that a noncanonical paused option lost its safe destination and that deleting an override during recovery could reroute the event after nonce review. All eleven cases now pass.

When a staff override exists, SharePointConfig keeps the deployment module under the internal `_sharepoint_defaults` key for that environment. `pin_for_enqueue` reads the saved row with `SELECT ... FOR UPDATE` on the receipt connection. Only an absent row restores the default. Corrupt bytes cannot authorize a delivery or silently select Off. Retain a decodable opaque destination for manual recovery. If the selection changed, Outbox checks for an existing delivery error and refuses a changed staff proposal. A new sale follows the locked selection.

The first wider run exposed six settings failures with duplicate fixture secrets. After the settings owner updated the targets and expected snapshot, the final private run passed **149 tests and 2,483 assertions** using `--filter 'DeliveryReplayTest|DeliveryTest|VerificationTest|ReconciliationTest|LateCallbackIsolationTest|CommandsTest|DeliveryWorkerTest|SharePointSettingsTest'`. Verification deliberately exercised an unavailable local listener. The three changed PHP files passed lint and the scoped diff check. Port 34986 shut down normally. No shared stubs, real mail or outbound HTTP. PM retains combined review and full-suite ownership.
