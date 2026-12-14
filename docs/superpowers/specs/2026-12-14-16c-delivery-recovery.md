# Task 16c · SharePoint recovery and CLI

Critical local implementation under the [14 December amendment](2026-12-07-payment-api-design.md#verification-events-and-sharepoint) and [15c recovery controls](2026-12-14-15c-sharepoint-production.md#production-separation-and-recovery). Production stays disabled. The sender owns HTTPS and the dedicated shared secret. HMAC and OAuth remain deferred.

## Staff recovery

History shows only records for the selected environment. Bind each POST to that environment, the event, the reviewed binding and a WordPress nonce. Require `manage_options` and current schema. Reject malformed or missing environment input. A redirect returns to the same environment. Never derive authority from the current Redsys mode.

Replay requires an unlocked failure, verified invoice, matching source, enabled original destination, unchanged authorized bytes and current staff selection on the locked connection. Apply the protected production route gate both before offering and when processing replay. A stale page cannot authorize replay after a lock or pause. Preserve the existing failure-specific nonce and atomic audit, recording the actual environment. Only retry metadata changes. The worker owns delivery.

An unqueued configuration error has no frozen body yet. Pin the verified invoice and current selection to the explicit environment before creating the original event's first delivery. Allow paused preparation while production is locked. Require the gate for enabled production recovery. No automatic backfill.

## WP-CLI

`deliver-events` runs one scoped worker pass. `replay-event <event_id>` queues one audited failure and retains the explicit capable `--user=<ID or login>` requirement. Both default to sandbox and accept `--environment=sandbox` or `--environment=production`. Require the production flag on the actual invocation to avoid an inherited default changing old scripts. This excludes implicit production aliases. Reject other options and values. Health and reconciliation keep their existing scope. No endpoint, credentials, payer data or body in output.

## Acceptance

Synthetic tests must show refusal without authority, on environment mismatch, stale selection, changed payload or closed gate. Successful replay records exactly one audit and preserves the event, destination and payload. Simultaneous pending jobs must stay independent across CLI passes. No live credentials, mail, outbound requests or deployments. Combined suites, independent review and receiver qualification remain separate gates.
