# Standalone SharePoint delivery implementation plan

> **For agentic workers:** Use superpowers:executing-plans for each assigned slice. Keep separate file ownership and use isolated test databases.

**Goal:** Prepare the production path for verified invoice events without authorising any actual production send.

**Architecture:** Keep the existing transactional outbox and revalidate the stored environment and destination after claim. The environment is independent of the current checkout mode. Deployment controls the endpoint, credentials and production gate. Staff select only approved IDs.

**Tech stack:** PHP 8.5, WordPress HTTP and Settings APIs, InnoDB, WP-Cron and WP-CLI.

**Spec:** [Owner amendment to API v1](../specs/2026-12-07-payment-api-design.md#verification-events-and-sharepoint) and [15c receiver controls](../specs/2026-12-14-15c-sharepoint-production.md#durable-receipt-and-financial-effects).

## Global constraints

No live credentials or calls. Only synthetic configuration and intercepted HTTP. Keep the Redsys production gate closed. Use separate endpoints, opaque destination IDs and random header secrets. Production requires both a protected deployment constant and an explicit enabled flag with a matching HTTPS site origin. No default opt-in.

## Review focus

Reject shared routes or secrets, stale environment selections, cross-environment replay and expired leases. Keep obligations distinguishable even with identical business references and amounts. Preserve failed delivery evidence. HTTP 200 confirms durable receipt. No delivery action changes a payment.

## Steps

- [x] PM — in `tests/Unit/SharePointContractTest.php` demonstrate that a production binding missing `request_id` is accepted incorrectly. Require that field in `src/Delivery/Outbox.php` while keeping the existing sandbox minimum. Test missing and valid fields and validate the production JSON example against a separate schema.
- [x] 16a — guard `PowerAutomate::route_allowed(string $environment, string $destination, array $config): bool` and `Worker::dispatch(?callable $send = null, ?string $environment = null): void`. Test with intercepted HTTP, a closed gate and overlapping route configurations.
- [x] 16b — scope SharePoint settings, staff capability checks, nonce and `SharePointConfig::selection_is_current` to each environment. Verify stale configuration never authorises delivery.
- [x] 16c — bind replay, recovery, history and CLI to the original environment. Verify wrong-environment requests and unauthorised replay cannot alter queued work.
- [x] PM — review combined files, run both suites and syntax checks, update flow instructions and record external acceptance gates. Require independent security review before sign-off.

**Combined local verification · 14 December 2026.** Schema 13 passed 308 integration tests (4,383 assertions) and 62 unit tests (560 assertions). All 82 PHP files passed lint. JavaScript syntax, whitespace and local documentation links passed. The production example passed schema validation. Missing request ID, unexpected fields and the wrong environment failed as intended. Independent re-review cleared all five findings covering credential reuse, pre-send authority, concurrent settings changes, corrupt destinations and emergency pause. The listener failure test logs intentional failures. The loopback database shutdown warns about its passwordless test account.

HTTP was intercepted. Real Power Automate acceptance, browser saves, WP-CLI invocation, restore rehearsal, deployment isolation and Redsys qualification remain open. No production authorization.
