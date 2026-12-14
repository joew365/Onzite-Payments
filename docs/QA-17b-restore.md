# 17b · Installation and restore rehearsal

**Local correction verified.** See the [combined results](DEVELOPER.md#current-state) and [operating instructions](DEVELOPER.md#restore-and-recovery-checks). The original results below describe the previous build. Target-site restore rehearsal is still required.

**Original finding.** On 14 December 2026, the local qualification run on `ecce819` passed 17 of 18 focused cases (324 assertions, exit 1). The missing primary key case failed. Fresh installation, intact upgrades and the complete backup rewind with manual recovery passed. No implementation changes were made.

## P1 · A partial restore can leave two counters for one environment

[StandaloneRestoreTest](../tests/Integration/StandaloneRestoreTest.php) compares two schema 12 upgrade fixtures with the same pending Sandbox order `223300000325`, a stale series counter of 1 and a new prefix of `7720`. Only the primary key on `order_series.environment` differs. This models an incomplete restore with a pre-existing series table. A normal schema 12 installation has no such table.

| Condition | Observed result |
|---|---|
| Key intact | Upgrade raised the counter to 326. Pay issued `772000000326` and left 327 next. |
| Primary key missing | Upgrade reported schema 13. Pay issued **`772000000001`**. The expected safe outcomes are refusal before opening checkout or a verified repair that preserves the minimum. |

A separate probe showed two Sandbox rows, 1 and 326, after upgrade. The binary column check still passed. [Schema installation](../src/Storage/Schema.php) creates absent tables and checks engines. Its upsert relies on a unique environment key. Without that key it inserts another row. [Order recovery](../src/Checkout/OrderRecovery.php) reads one counter and checks retained orders under the current merchant and prefix. In this run the low row came first, and advancing only that row affected exactly one row. SQL row order is unspecified. The failure demonstrates a breach of the [cross-prefix minimum](superpowers/specs/2026-12-14-15b-redsys-order-series.md). It does not establish a duplicate full order or a charge.

**Recommendation for PM review.** Keep starts offline if indexes or series rows are incomplete. Verify a unique key on the full environment column alone and exactly one row per expected environment before accepting the restore. Compare each next suffix with all retained orders, audited minimums and independent gap evidence. Prefer rejecting an ambiguous table to selecting or merging rows automatically. Consider a separate implementation change to enforce the key on installation and reject ambiguous state at allocation even when the version already reads 13. Requalify the failing case and the intact control before sign-off.

## Full database rewind

1. Established a synthetic Sandbox range, issued pending order `001200000100` and made a single-transaction logical dump of the entire disposable WordPress database with binary fields preserved.
2. Issued pending orders 101 and 102 and paused starts at 103. Restored the dump offline. A digest over all attempt, recovery audit and series rows matched the backup. The later pause disappeared and the restored site reported open with next suffix **101**.
3. Paused both environments on the restored database. Reinstallation preserved the pause and still reported 101. Pay returned 503. Using the simulated independent record of orders through 102, the recovery action rejected 102 as the next order and accepted 103. Pay stayed blocked and resume without reconciliation failed.
4. Confirmed simulated reconciliation separately, then issued `001200000103`. The two pending mappings were 100 and 103 with internal IDs 1 and 2. Sandbox next was 104. The synthetic Production series remained paused at 1. Paused Sandbox again.

A complete rewind cannot reveal post-backup orders. Keep checkout, workers and outbound delivery isolated before restore. Reapply pauses before traffic, include abandoned and failed starts in the gap review, and stay paused if the range is uncertain. Follow the [rollback checks](STAGING-CHECKS.md#rollback-and-production-holds) and [receiver reconciliation procedure](POWER-AUTOMATE.md#recovery-after-a-wordpress-restore) before reopening.

## Other evidence

| Check | Local result |
|---|---|
| Fresh WordPress activation and reactivation | Clean 31-character site prefix. Native `activate_plugin()` produced schema 13, 13 InnoDB tables, passing binary key checks, Sandbox mode, both series at 1 and one unchanged install revision. |
| Legacy fixtures and reruns | Simulated schema 10, 11 and 12 upgrades exercised pending mappings, preserved pauses and audit, separate series, changed prefixes, a retained audited floor of 510 and repeat installation. |
| Nontransactional partial table | With one missing series row and MyISAM storage the upgrade stopped at version 12. Checkout returned 503. After converting the fixture back to InnoDB, two upgrades and a reinstall preserved all pending and audit fields, kept the pause and restored the missing series. |
| Other safeguards | Missing counter, rolled-back reservation, lock contention, stale forms, invalid ranges, exhaustion without wrap, per-environment recovery, simulated late sale and replay, and case-insensitive key detection passed. |

## Reproduction and limits

Local worker review ended at 12:26 UTC. Used a Git archive under `.test-runtime/task-17b`, PHP 8.5.13, PHPUnit 12.5.48, WordPress 7.1.5 and MariaDB 11.4.10. Only the private bootstrap used `127.0.0.1:34988` and a private data directory. A must-use plugin intercepted HTTP and mail before WordPress installation. Cron was disabled. Two HTTP attempts and one mail attempt were intercepted. The new test passed PHP lint and left zero fixture tables. The server shut down cleanly.

For the focused run, use a disposable [test setup](START-HERE.md#local-checks-from-a-fresh-checkout) with the isolated port, interceptors and synthetic fixtures above. From the snapshot root, with the local PHP and PHPUnit paths assigned, run

```powershell
& $php -d disable_functions=mail -d allow_url_fopen=0 $phpunit --do-not-cache-result --filter 'InstallUpgradeTest|OrderRecoveryTest|SuiteNamingTest|StandaloneRestoreTest|test_health_detects_a_case_insensitive|test_recovery_scope_does_not_change|test_late_production_sale_after_return'
```

The failing dataset is `StandaloneRestoreTest::test_upgrade_cannot_issue_below_retained_cross_prefix_minimum` with `missing primary key`. The native activation and full dump/import were separate local drills. No staging, real credentials, provider, tenant, actual mail transport or target-host restore was exercised. The PM owns combined suites and independent review. All external [acceptance gates](STAGING-CHECKS.md) remain open.
