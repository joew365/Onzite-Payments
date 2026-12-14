# 15b · Independent Redsys order series

The [owner decision](../../DECISIONS.md) replaces only the global external sequence in [11d](2026-12-13-checkout-documents-and-redsys-mode.md). Production stays disabled. Keep the four-digit prefix and eight decimal digits from 00000001 through 99999999, compatible with the [Redsys order field](https://pagosonline.redsys.es/desarrolladores-inicio/integrate-con-nosotros/parametros-de-entrada-y-salida/). Confirm bank uniqueness scope and reserve disjoint ranges alongside other collectors before cutover.

## Allocation

Keep the attempts table's shared auto-increment primary key for history and CSV. Add two InnoDB rows keyed by environment for the next external suffix. This avoids scanning all historical orders under the lock on each Pay and retains the high-water mark if an attempt disappears. Updating the audit log on every Pay would mix staff decisions with ordinary starts.

Seed each series at install or upgrade above the largest retained suffix in that environment, across merchants, prefixes, terminals and all outcomes. Honour all existing audited minimums, including earlier decisions made under the shared allocator. A fresh environment starts at one. Reinstallation may raise a minimum and must never lower it. Preserve all old identifiers, evidence, approval bindings, pauses and attempt mappings.

Pay and staff retain the permanent recovery lock through commit. Recheck the selected environment's counter, audited floor and greatest retained order in the current merchant and prefix across terminals. An advance stays paused and a separate reconciled resume is required. Commit the reservation and attempt together before handoff. A rollback exposes no order. Missing state, storage errors or a suffix beyond 99999999 block new starts. Neither exhaustion nor an advance consumes numbers in the other series.

## Recovery and acceptance

Keep starts offline for upgrade, rollback or restore. Never mix allocator versions. A complete database rewind cannot reveal later issued orders. Pause each affected environment on the restored site, consult independent provider evidence including failed, pending and abandoned starts, and reconcile the gap before resuming. Use a verified unused prefix if the prior range cannot be established. Neither SharePoint nor a receipt email covers all orders. Keep exhausted environments blocked for operations review.

Prove independent issuance and recovery, internal ordering above the suffix limit, retry and concurrency safety, retained legacy audit and pending orders, rollback, exhaustion and isolated late callbacks with synthetic data. Independent review, combined regressions, target database upgrade and provider sandbox trials remain release gates.
