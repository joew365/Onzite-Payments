# Task 16a · SharePoint transport and worker

Critical local implementation under the [14 December amendment](2026-12-07-payment-api-design.md#verification-events-and-sharepoint) and [Task 16](../plans/2026-12-14-16-sharepoint-delivery.md). Production is disabled in this build. Separate approval and receiver qualification are outstanding.

## Route and authority

Production requires at least 32 visible ASCII characters. Generate 32 random bytes and encode as hex. The length check cannot prove entropy. Sandbox keeps its existing visible ASCII rule.

Reuse the sandbox HTTPS sender, request limits, status handling and leased worker. A second sender would duplicate validation and retry policy. Keep the dedicated shared header secret in deployment configuration. Exposure of the URL and credential would allow forged events. Rotate on suspicion, reconcile before replay and revisit HMAC and tenant-restricted OAuth after launch.

Require a true boolean `production_sharepoint_enabled`, a separately deployed true boolean `ONZ_PAYMENTS_PRODUCTION_SHAREPOINT` and an HTTPS `production_sharepoint_origin` matching the origin of `home_url('/')`. Compare host case-insensitively and include effective port. A site may live in a subdirectory. A configured origin cannot contain a subdirectory, credentials, query or fragment. A clone retaining all three inputs still needs operational isolation. Keep the constant out of plugin code and out of copies of production configuration.

Compare the selected route with all opposite-environment destinations, including inactive ones. Reject shared IDs, secrets and endpoints even if the query, default port or host case changes. Compare normalized paths conservatively, without changing the URL sent. A query-only distinction is insufficient. Deployment must separately verify aliases, receiver ownership, secret entropy, DNS and egress controls. No DNS at claim time.

## Acceptance and recovery

The selected secret must also be unique across IDs in its own environment, including inactive entries. After DNS validation the worker must still hold the same unexpired lease and live staff authorization. Loss of either defers the send without consuming an attempt. A check cannot recall an HTTP request already in flight.

Cron visits both environments independently. Explicit dispatch touches only the selected environment. Check production before each claim and recheck after claim and in the sender. Bind leases, reads and completion to the same environment and original destination. Revalidate the source, verified attempt, invoice grant, current selection and exact serialized fields. Require a production request UUID. Checkout mode cannot move an event. A closed gate leaves work available for requalification.

Transmit only the frozen bytes. Retain the two-minute lease, ten-second timeout, no redirects, verified TLS, 4096-byte response limit and HTTP 200 acknowledgement. A lost acknowledgement permits an identical retry. Only the current unexpired claim may record the outcome. Receiver deduplication and restore reconciliation remain mandatory. No change to payment state, setup, replay controls or delivery budgets in this slice.
