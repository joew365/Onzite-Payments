# Onzite Payments public API v1

**Revision 2 · Approved by the owner on 8 December 2026 for implementation planning.** This contract covers one hosted provider, EUR and full payment per request in v1. The data model supports multiple attempts and verified payments from launch. SharePoint is the first consumer. Golf checkout and split collection are later features.

**Pre-release naming update, 9 December 2026.** The owner approved the Suite names below for a fresh Payments install. Revision 2 governs the behavior. See the [Payments naming handover](../../SUITE-NAMING.md) for installer identifiers and verification.

## What integrators can rely on

The caller supplies the amount owed, a stable key for that obligation, a business reference and its expiry. Payments presents the amount, enforces who may start checkout, manages attempts, verifies money received and publishes the result. The caller owns fulfilment. SharePoint is the final payment register for the invoice flow. An HTTP 200 from its Power Automate endpoint completes WordPress delivery.

Use native PHP on the same WordPress installation and authenticated WordPress REST for external registration. Both call the same workflow. A REST-only design adds a network and authentication dependency to every local purchase. A public adapter registry or Abilities wrapper adds a second extension contract before there is a consumer for it. Keep provider adapters internal and ship them with Payments. [Architecture review](../../ARCHITECTURE-REVIEW.md) · [WordPress REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)

## Records and identifiers

| Record | Identity, contents and ownership |
|---|---|
| Payment request | Payments assigns an opaque `request_id`. The unique external key is `(environment, source, source_request_id)`. A deposit and balance can share a booking reference but need different request keys. Store immutable original terms and a non-unique caller-defined `reference`. Display and echo the reference unchanged. |
| Access grant | Store bindings in the `request_access_grants` child table keyed by `request_id`. Registration creates one grant in v1. A token grant records its digest and `token_key_id`. Future grants identify who may open the request. Separate allocations and reservations govern which cents may be collected, including several payers using one shared link. |
| Checkout attempt | One request can have many attempts. Each has an opaque `attempt_id`, frozen business reference, amount and currency, payer context, provider, environment, merchant configuration and a persisted merchant order reference. A hosted order can permit multiple card tries. |
| Verified payment | One record per distinct successful provider sale. Assign a stable `payment_id`, link its attempt and request, and enforce uniqueness on the provider's financial transaction identity within its merchant/environment scope. Use an identity shared by callback, lookup and portal evidence, or bank-guaranteed single sale per order. Hold ambiguous matches for staff review before crediting. |
| Event and delivery | Assign one `event_id` per verified payment event. Record it in the same database transaction as the payment. Track delivery attempts separately per event and destination. Redelivery preserves the event ID. |

Amounts are positive integer EUR cents on input. Never accept floating-point numbers, decimal strings, localized money or an amount supplied by the customer's browser. Draft limit is 1–99,999,999 cents per request, subject to a lower merchant limit. Store and sum using integer types that cover the supported range and excess receipts. Status returns `paid_cents` as the gross sum of distinct verified collections recorded by Payments, `outstanding_cents = max(total_cents - paid_cents, 0)` and `excess_cents = max(paid_cents - total_cents, 0)`. Portal refunds and external bank transfers are outside these v1 sums. Reserve additive `refunded_cents`, `net_paid_cents` and `payment.refunded` for a later version. Pending money can block a new checkout while leaving the debt outstanding.

## Registration and authentication

All REST paths below are relative to `/wp-json/onzite-payments/v1`. Accept JSON over HTTPS. Bind each integration identity to a configured source, environment and permitted operations. Use a dedicated least-privilege WordPress account and revocable Application Password for Power Automate. Enforce the registered route's permission callback and source ownership on every operation. Sandbox and production have distinct identities, provider configurations and destinations. The authenticated context selects the environment and source. Reject attempts to set them in the body.

Deployment binds each source to its allowed transports, operations, destination(s), event channel and explicit field allowlist per destination. Enforce these declarations in both façades. A PHP call cannot operate as a REST-only source. Limit the integration identity to its permitted plugin routes and disable its access to unrelated core REST routes and XML-RPC. Use separate deployment-managed secrets and identity bindings per environment.

| Operation | REST for external systems | PHP for installed plugins |
|---|---|---|
| Register or recover registration | `POST /requests` | `onz_payments_v1_register_request( $source, $terms )` |
| Read by source's original key | `GET /requests/by-key/{source_request_id}` | `onz_payments_v1_get_request( $source, $source_request_id )` |
| Revoke new checkout starts | `POST /requests/by-key/{source_request_id}/revoke` with an empty JSON object | `onz_payments_v1_revoke_request( $source, $source_request_id )` |
| Open the customer checkout | Power Automate already holds the token and builds the invoice link | `onz_payments_v1_checkout_url( $source, $source_request_id )` returns the configured same-site form URL for the authorized current user |
| Receive a verified payment | Outbound event to the configured Power Automate endpoint | WordPress action `onz_payments_v1_payment_verified` with one event array |

PHP calls return associative arrays matching the REST shapes, or `WP_Error` with the stable code below. The checkout helper returns a URL string or `WP_Error`. Installed plugins are trusted server code. Register a stable source slug in site configuration and check member entitlement before registration/handoff. A source slug is a namespace. A customer presenting one gains no authority. Callers must feature-detect the PHP functions and fail closed for paid purchases if Payments is unavailable.

| Registration field | v1 rules |
|---|---|
| `source_request_id` | Required, case-sensitive, 1–100 ASCII letters, digits, underscores or hyphens. Stable for retries. Store and compare case-sensitively. |
| `reference`, `total_cents`, `currency`, `expires_at` | Required. The non-unique reference is 1–100 characters of plain text. Currency is `EUR`. Expiry is RFC 3339 with explicit offset, normalized to UTC. A new request must have a future expiry. |
| `access` | Exactly one variant. External invoice source uses `{"type":"invoice_link","token":"…"}`. Source generates 32 cryptographically random bytes encoded as unpadded base64url. Store only a keyed digest under a protected key identified by `token_key_id`. Retain digest lookup and comparison capability across key versions for the full lifetime of retained registrations, including closed grants. Check reuse across those versions. Replaying a closed registration returns its original receipt and cannot restore access. PHP caller uses `{"type":"wp_user","user_id":42}` with an existing eligible account. |
| `description`, `locale` | Optional plain text up to 250 characters and a supported language tag respectively. Normalize regional forms such as `sv_SE` and `sv-SE` to `sv`. Default description is empty and default locale is English. Use bundled English, Swedish and German with approved editable overrides and English fallback. |
| `collection_mode` | Optional, defaults to `full`. Explicit share collection or a `split_count` returns `unsupported_collection_mode` until the feature is supported. Reject unknown input fields so an older deployment cannot silently collect on different terms. |

**Invoice registration example.** The token below illustrates the wire format only. Power Automate generates a fresh secret for a real request and emails the link only after a successful acknowledgement. Save the raw token in protected workflow state before POST and reuse it after a timeout or crash. Investigate a 409 before issuing any new key. SharePoint derives booking list ID `1234` from `SM26-1234` and creates the tax invoice in `CustomerInvoices` after payment. Payments treats the reference as opaque.

```json
{
  "source_request_id": "SM26-1234-deposit",
  "reference": "SM26-1234",
  "total_cents": 10000,
  "currency": "EUR",
  "expires_at": "2026-12-14T10:00:00Z",
  "access": {"type": "invoice_link", "token": "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"},
  "description": "Holiday deposit",
  "locale": "sv"
}
```

Registration returns HTTP 201 on creation and 200 on an identical replay, with the same receipt. Example receipt is `{"request_id":"req_7f2a","source_request_id":"SM26-1234-deposit"}`. PHP returns that receipt in both cases. Normalize defaults and timestamps before comparing all immutable terms, including the access binding and token digest. Handle an identical replay even after payment, expiry or revocation. A replay never reopens checkout. Reject a changed payload under the same key or reuse of the token for a different request with HTTP 409. Concurrent identical calls converge on one record under a database uniqueness constraint.

Revocation immediately closes new starts and is idempotent. Return 200 with the status projection below. Reconcile outstanding provider orders even after revocation or expiry. For a corrected invoice, revoke the old key, reconcile any active order and apply earlier receipts in SharePoint before registering a new revision for the outstanding debt. Finance must resolve ambiguous old orders before issuing a replacement collectible link.

## Status, browser handoff and retry

**Bank transfers and existing links.** SharePoint normally issues short-lived payment links (typically seven days or less). Finance manually matches concurrent bank transfers in SharePoint or bank reconciliation and arranges a manual portal refund for a duplicate card payment where appropriate. A transfer plus one card sale can leave `excess_cents` at zero in WordPress. Link expiry limits new starts; an earlier order can settle later. V1 requires no automated transfer-to-WordPress revocation flow. Keep existing live Redsys service available, with disjoint merchant order numbers for the new integration.

Successful source lookup returns HTTP 200. This example shows a completed request. IDs are opaque and illustrative. Clients use the original source key for catch-up even if they missed the registration response or verified event.

```json
{
  "request_id": "req_7f2a",
  "source_request_id": "SM26-1234-deposit",
  "reference": "SM26-1234",
  "currency": "EUR",
  "total_cents": 10000,
  "paid_cents": 10000,
  "outstanding_cents": 0,
  "excess_cents": 0,
  "collection_status": "paid",
  "access_status": "active",
  "has_unresolved_attempt": false,
  "next_check_at": null,
  "checkout_action": "show_receipt",
  "payments": [{
    "payment_id": "pay_a31d",
    "attempt_id": "att_c10b",
    "event_id": "evt_6e11",
    "amount_cents": 10000,
    "paid_at": "2026-12-07T10:12:30Z",
    "verified_at": "2026-12-07T10:12:34Z",
    "provider": "redsys",
    "environment": "sandbox",
    "merchant_order": "772000000001",
    "provider_transaction_id": null,
    "authorization_code": null
  }]
}
```

`collection_status` is `unpaid`, `partially_paid`, `paid` or `overpaid`. `access_status` is independently `active`, `expired` or `revoked` (revocation takes precedence). `payments` always contains all verified receipts for that request, in commit order. `paid_at` is the provider's payment time when known and reliably normalized to UTC, otherwise null. `verified_at` is required. `provider_transaction_id` and `authorization_code` may be null. Preserve any distinct provider order ID in an optional `provider_order_id` field. Source status deliberately excludes payer form inputs and raw provider payloads.

Both GET status and POST revoke return `has_unresolved_attempt` and `next_check_at`. The boolean remains true while any existing attempt could still charge, including after grant revocation or request expiry. The timestamp is the next scheduled reconciliation in RFC 3339 UTC, or null when no check is scheduled, including manual-only review. It conveys no promise of provider expiry. A settled request with another unresolved order can show its receipt while staff track the outstanding risk.

Derive `checkout_action` from current records in this order: excess money or mismatched evidence → `contact_support`; settled → `show_receipt`; unresolved active attempt → `wait`; expired/revoked → `closed`; latest attempt definitively failed → `retry_or_abort`; otherwise → `show_form`. For an otherwise authorized payer, an unpaid, active request may start when no order capable of charging remains. Customer access checks precede any rendering. Keep the public-facing projection minimal even when the source API exposes full references.

1. **Open.** Exchange `/betala?token=<secret>` for an expiring grant-bound cookie (`SameSite=Lax; Secure; HttpOnly`), then redirect to `/betala?r=<request_locator>`. Scope payer state and drafts by locator and session so two invoices in separate tabs cannot replace each other. The locator alone grants no access. Keep scanner GETs stateless or defer session writes to POST. GET cannot reserve, consume a token, or count against checkout-start limits. For a PHP user grant, recheck the signed-in payer at display, submit and return.
2. **Submit.** Only explicit Pay submits the form. Display the authoritative amount and collect required contact/acknowledgement, locale and optional plain-text comment (draft maximum 500 characters). Bind a server-issued submission key to the request, customer session and displayed terms. Verify CSRF, expiry, authorization, terms and current balance. Lock the request, atomically claim the amount and save the attempt and merchant reference, then commit before contacting the provider. The first click disables Pay. A double-click, second tab or replay must never start another payable order. Replaying a spent key returns its existing attempt or status even after failure. An authorized different session with an active order sees pending and cannot take over that payer's handoff.
3. **Return.** Submit to the hosted gateway in the same tab, including on mobile. Both Redsys browser returns lead to `/betala?rt=<return_token>` within the gateway's URL limit. Bind this short-lived signed token to the attempt, environment and status-only purpose. Exchange it for scoped status context and promptly redirect to `/betala?r=<request_locator>`. With the original payer session, show its authorized result/actions. Without it, show minimal status with blank personal fields; require the original invoice link or fresh WP login matching the user grant before another Pay. Neither return URL proves payment. Bypass WP, Nginx/FastCGI and CDN caches for checkout/return routes and payer cookies (`DONOTCACHEPAGE` plus deployment exclusions). Send `no-store` and no-referrer, suppress third-party trackers, and redact tokens and hosted URLs in every logging layer.
4. **Try again / Abort.** For a confirmed final failure show both localized buttons. Try again reloads the form with the same payer's saved inputs, fresh submission key and current terms. Reconfirm acknowledgements if terms changed. The new Redsys order number is allocated only on a fresh Pay submission. Abort ends the visit and clears its form draft. Draft default is an in-page acknowledgement with a safe link back to the site. Another authorized visit can use a still-payable invoice. A forwarded invoice never reveals another payer's email or comment. Show the receipt from committed WordPress payment state even if the flow is still posting to SharePoint. Include the customer reference, merchant legal identity, address and NIF/CIF, order number, timestamp, amount and available authorization code. Present and record the applicable cancellation/refund policy acknowledgement at checkout. Verify exact disclosures with the bank.

The public PHP handoff goes through the common page. Form submission, payer sessions and provider redirect instructions are internal to Payments. The adapter supports either a signed form POST or a hosted HTTPS URL on a configured provider origin. Additional plugin-specific checkout experiences can extend the contract once their authorization and UX requirements are agreed.

Bind submission keys to a server-side attempt generation as well as a session. A tab displaying yesterday's form, or a stale tab submitted after the first attempt failed, cannot open another order until it obtains the current generation through Try again. For a WordPress-user request the caller owns subsequent business eligibility changes and must revoke the request if the purchase is withdrawn. The helper issues a link to the configured same-site page carrying an opaque request locator. The locator grants no access by itself.

## Verification, events and SharePoint

The internal `ProviderAdapter` maps authenticated evidence to normalized outcomes: `SaleVerified`, `AttemptFailed` (terminal-proven unpaid closure), `RefundObserved` and `IgnoredNotification`. Inconclusive evidence leaves the attempt pending; a mismatch is surfaced to staff. Persist the outcome and its evidence source so finance can distinguish a signed push, a supported lookup and an audited portal decision. A transport receipt by itself never triggers fulfilment.

**Owner-approved Redsys exception.** A correctly signed server-to-server `MerchantURL` sale notification is sufficient to verify the payment, display the receipt and enqueue the SharePoint event without a separate pull lookup. Route the direct HTTPS POST to the environment/terminal's native REST callback. Pin the signature version and key to that configuration. Compute the expected version-specific signature over the exact received `Ds_MerchantParameters` encoded field, perform the prescribed Base64/URL-safe handling, and compare the signatures in constant time. Never use reserialized JSON as signature input. Match merchant code, terminal, merchant order, integer amount in cents and currency `978` (EUR) against the precommitted attempt. Require `Ds_TransactionType = "0"` and a well-formed sale response in `0000–0099`. Quarantine authenticated mismatches for staff. Browser returns have no financial authority. [Redsys signatures](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-operativa/firmar-una-operacion/) · [Operation parameters](https://pagosonline.redsys.es/desarrolladores-inicio/integrate-con-nosotros/parametros-de-entrada-y-salida/)

Acknowledge Redsys promptly with HTTP 200 after committing a duplicate-safe financial result/event or a durable authenticated inbox record from which processing can resume. A crash before durable acceptance must leave delivery retryable. Bound input size. Persist minimum reconciliation evidence (source, operation, merchant/order, amount, outcome, timestamps, evidence digest). Discard raw payload after validated durable processing by default. If temporarily retained for replay or diagnosis, restrict and encrypt it and set a documented deletion deadline before staging. Test that the callback bypasses redirects, bot challenges, page caches and maintenance pages while retaining signature verification.

**Lookup and recovery.** Keep Redsys SOAP-free. Expose `supportsActiveLookup()` per configured provider/merchant/terminal only when the acquirer confirms a supported, tested interface. Other providers retain independent verification per project policy. When a Redsys callback is missing, use proven lookup if enabled. Otherwise route to a capability-restricted staff review in the bank portal. Record actor, time, Redsys reference, matching financial details, evidence and decision. A confirmed sale enters the same idempotent pipeline as a callback. Only positive evidence of final unpaid closure permits a replacement. An empty portal result keeps the case unresolved.

**Retry evidence.** Leave `Número de intentos por pedido` at its existing default. One hosted card decline can leave the order payable. Treat `9915` (user cancellation), `SIS0142` / wire response `9142` (timeout), or a final decline as closure only after a recorded sandbox/terminal test proves the authenticated signal closes the entire order for that configuration. Until then keep waiting. A short timer (about 60–90 seconds) updates the pending message; a configurable longer timer triggers reconciliation or an alert. Neither timer releases money or allocates another order. Process a late matched success after either timer, staff escalation, revocation or expiry.

**Other operation types.** Classify authenticated operations by transaction type and response together. Recognize a refund outcome for type `3` and success code `0900` (numeric 900); never apply it as a sale, change v1 gross totals, or publish another sale event. Record minimal audit evidence when received. Automated portal refund observation is deferred until the target terminal demonstrates notification delivery, sale correlation and distinct identities for partial refunds versus replays.

Commit each verified payment and event atomically. Duplicate or out-of-order signals cannot create a second receipt or downgrade a paid sale. A distinct second capture is real money: record it, expose excess, stop new starts and alert finance. A provider mismatch enters staff review without crediting the requested balance.

**Verified event example.** Both transports use the versioned fields below. Each destination receives its declared allowlisted fields. The optional `customer_comment` belongs only to the intended SharePoint webhook and restricted payment record. Strip it from the local action, emails, logs and CSV exports. A distinct `provider_order_id` may be included when available.

```json
{
  "schema_version": 1,
  "type": "payment.verified",
  "event_id": "evt_6e11",
  "payment_id": "pay_a31d",
  "attempt_id": "att_c10b",
  "request_id": "req_7f2a",
  "source": "sharepoint",
  "source_request_id": "SM26-1234-deposit",
  "reference": "SM26-1234",
  "amount_cents": 10000,
  "currency": "EUR",
  "paid_at": "2026-12-07T10:12:30Z",
  "verified_at": "2026-12-07T10:12:34Z",
  "provider": "redsys",
  "environment": "sandbox",
  "merchant_order": "772000000001",
  "provider_transaction_id": null,
  "authorization_code": null
}
```

**Local plugin.** Fire the WordPress action after commit. A listener checks its source, matches the original request, then records its consumed event ID and business update atomically. Delivery may repeat and a disabled listener may miss it. On reactivation and on schedule, the plugin reads its outstanding requests by source key and processes any unseen payment/event IDs. Compare amount and outstanding balance before marking a purchase fulfilled. Retain the source key, payments and event IDs for the agreed reconciliation period.

#### Advance notice before cancellation

Owner requirement added 14 December 2026 for every booking plugin consuming this API. The booking plugin owns advance notice to the **booker**, even when someone else pays. Before it cancels any booked service or releases a reservation in a way that loses the service, it must give the booker a meaningful opportunity to contact staff and resolve the issue.

- Define the notice period and contact channel for each service. Allow time when staff are reachable. Give the service, booking reference, reason, exact cancellation deadline with time zone, steps to keep the booking and a direct way to reach staff. For apparent non-payment, explain what to do if the booker believes payment was already made.
- Record the booking reference, notice time, channel, send outcome, deadline and any staff hold or resolution. A queued notice alone does not establish that it was sent. If notice fails, the response window is too short or a reported problem remains open, hold automatic cancellation and release for staff review. Retrying a job must not shorten the response window.
- For non-payment, independently read Payments at the payment deadline and again immediately before cancellation or release. Check all relevant requests, including superseded orders. Apply unseen verified receipts once. Close any remaining opportunity to start payment on the withdrawn request and check the returned status before releasing inventory. A missed notification, expired link or elapsed deadline alone cannot establish non-payment.
- A settled obligation prevents cancellation for non-payment. If status is unavailable, an attempt can still charge or receipts conflict, hold automatic cancellation and release, retry the lookup and alert staff. Only proceed automatically for confirmed non-payment once the notice window has elapsed and no staff hold remains.

**Consumer acceptance check.** Simulate a missed payment notification followed by payment during the notice period. The final lookup must preserve the booking and apply the receipt once. Also test a failed notice, an open support case, an unavailable status lookup and an unresolved order. Each must prevent automatic release. Verify that a genuinely unpaid booking can be released under the service policy after timely notice and the final check.

**SharePoint.** Deliver invoice-source events asynchronously as HTTPS JSON to the configured Power Automate endpoint. Explicit staff configuration and confirmed field mapping are required before enabling delivery for another source. Power Automate validates receipt and returns HTTP 200. This marks delivery complete. WordPress stops there. On a missing acknowledgement, 429 or transient server error retry with the same body and event ID, using bounded backoff. For permanent errors or exhausted retries, expose a staff replay action that preserves that ID. A non-200 success code needs contract review. A failed delivery leaves payment verified. The receiver deduplicates by event ID before applying financial effects. Power Automate owns booking matching, recording the payment and subsequent tax invoice creation. A closed browser cannot interrupt those server-side steps. Production requires the registered `request_id` alongside the full reference. Use the [receiver guide](../../POWER-AUTOMATE.md) for the separate Sandbox and Production schemas.

**Owner amendment, 14 December 2026 — initial SharePoint delivery.** Deployment allowlists the tenant's HTTPS webhook destinations. Authorized staff select an approved destination for the source/environment. Validate on save and send; reject redirects, private/reserved destinations and unexpected ports. Use a dedicated, high-entropy secret per environment and destination in `X-Onzite-Webhook-Secret` over verified HTTPS. Keep the endpoint and secret in protected configuration. The flow checks a single nonempty matching value before any business action, rejects absent or invalid credentials with HTTP 401 and never writes on failed authentication. Suppress sensitive trigger and action data in logs and run history. Do not reuse WordPress, Microsoft or Redsys credentials.

Anyone who obtains the endpoint and secret could submit invented events. Validate the environment, schema and registered obligation. Enforce duplicate-safe processing and acknowledge only durable acceptance with HTTP 200. Test isolation, rejection, rotation, duplicate delivery and lost responses before live approval. Pause and rotate immediately on suspected exposure. Review HMAC and tenant-restricted OAuth after launch. These are deferred for this outbound flow only. Redsys signature verification and inbound registration authentication remain mandatory.

Rate-limit checkout starts by request and payer/session with a secondary IP limit. Keep `customer_comment` unchanged as plain-text JSON, escape it on display, and neutralize spreadsheet formulas at spreadsheet insertion or export. Continue excluding comments from payment CSV exports. Purge abandoned drafts on a short documented TTL. [WordPress safe HTTP POST](https://developer.wordpress.org/reference/functions/wp_safe_remote_post/)

## Errors and compatibility

**Recovery ownership.** After HTTP 200 the Power Automate flow owner handles SharePoint or invoicing failures in that flow. Payments owns investigation of duplicate captures and alerts finance even when the caller has already fulfilled the purchase. A local consumer that needs every later financial receipt must periodically reread its retained source keys, including settled requests, and deduplicate by event ID. A consumer interested only in first fulfilment can stop polling once fulfilled.

REST failures use the WordPress shape `{"code":"request_conflict","message":"Request key already has different terms.","data":{"status":409}}`. PHP errors use the same code. Consumers branch on the code. Customer messages are localized by Payments. Return no token, provider secret or other source's record in an error.

| HTTP | Code | Caller action |
|---|---|---|
| 400 | `invalid_request` | Correct invalid or missing input fields. |
| 422 | `unsupported_collection_mode` | Use a supported collection mode; v1 offers full payment only. |
| 401 / 403 | `unauthenticated` / `forbidden` | Check identity, source permission or user session. WordPress authentication may reject the request before the route with its own standard code. |
| 404 | `request_not_found` | No accessible request under this source and key. |
| 409 | `request_conflict` | An immutable key/token already identifies different terms. Resolve at the source. |
| 429 / 503 | `rate_limited` / `temporarily_unavailable` | Respect Retry-After when supplied. Replay the same registration key or read status before resuming checkout. |

Additive response fields are compatible in v1. Callers ignore unrecognized response fields. For an unknown status/action they show pending/support and withhold a new checkout. Renaming fields, changing existing money or time semantics, or breaking a callback signature requires a new major REST namespace, PHP entry point or action. Document a migration window before retiring v1. Request extensions that change what may be collected require explicit capability agreement.

## Module boundaries and contract tests

The workflow owns payable amounts, retry decisions and transitions. Storage enforces those decisions with transactions, unique keys and recoverable jobs. The shortcode, REST routes and PHP façade translate inputs and present workflow results. Adapters own provider-specific references, signatures and lookup. Delivery consumes committed events.

**Future split collection (outside v1).** The booking system sets the booking fee and final payment schedule and registers each obligation separately. Within one split-enabled request, the allocator reserves one share or all unpaid shares under the same request lock. For €100 split three ways the shares are 3,334, 3,333 and 3,333 cents. After the first settles, **Pay remaining balance** can collect 6,666 cents in one payment only when neither remaining share is reserved. Preserve existing full-payment records and emit one ordinary event per actual payment. No adapter or SharePoint sender needs share-specific arithmetic.

**Second caller walkthrough.** A membership plugin registers `source_request_id=renewal-491`, `reference=MEM-491`, 4,500 EUR cents, a UTC expiry and access for WordPress user 42. It stores its original key before registration and opens the returned checkout helper URL for that member. On the verified action it renews the membership once. If disabled during payment, it reads `renewal-491` after reactivation and applies the same receipt. The plugin never needs the Redsys key, order allocator or a Golf dependency.

| Acceptance case | Observable result |
|---|---|
| Register invoice concurrently, lose acknowledgement, replay | One request, matching receipts, no provider order until Pay. Alter amount, payer or token under the same key and receive 409. Revoke twice, then replay registration: checkout stays closed. |
| Submit from two tabs or lose the create response | One active attempt and persisted merchant reference. No new order on refresh, retry of the old submission, lookup timeout or late return. Different payer session receives no private details. |
| Fail, retry, abort | Confirm closure in provider sandbox. Two buttons appear. Try again restores only that payer's inputs. Only the next Pay creates a new order. Abort leaves the debt and still-valid invoice link usable. |
| Pay without returning, miss callback, repeat verification | A valid matched Redsys sale produces one receipt and event even if the browser disappears. Suppress the notification and recover via terminal-supported lookup or audited portal evidence. Race that recovery against a late notification. Reject invalid signatures and quarantine mismatches. An empty search, provisional decline and both timers leave retries blocked. |
| Revoke with an order still payable | GET and revoke return `has_unresolved_attempt=true` even after access closes. `next_check_at` is null for a manual-only case. A late verified sale is recorded exactly once. A type-3 refund/0900 leaves the gross receipts and sale event count unchanged. |
| Bank transfer and card pay the same obligation | The card produces one verified payment. WordPress can report zero excess. Finance identifies the external transfer during reconciliation and records any portal refund in its register. |
| Kill worker after commit, repeat notification, disable local listener | Event remains deliverable. Repeating delivery uses the same ID. Local plugin catches up by key and fulfils once. SharePoint 200 stops outbound work. Dropping its acknowledgement produces one posting when replayed. |
| Mixed sources, access and localization | Wrong source cannot read/revoke. Wrong account cannot start. A scanner GET performs no financial write. Verify page, permission and privacy behavior on clean WordPress and Etch/GridPane, with EN/SV/DE, English fallback and English-only plugin admin. |
| Later shares and older consumers | A full-only client continues to work after upgrade. Two distinct verified shares on one request retain separate receipts. Simultaneous full/share starts cannot reserve overlapping funds. Exercise these balance projections with fixtures before enabling shares. |

## WordPress operations and terminal settings

Use binary/case-sensitive collations for source keys and opaque IDs (for example `ascii_bin`). Enforce uniqueness and serialize request claims in transactional tables. PHP consumers must call the façade outside any caller-owned `$wpdb` transaction. Allocate a unique Redsys merchant order under the stored environment/merchant configuration before handoff. Request a dedicated terminal and reserve a disjoint four-digit numeric prefix in the 12-character order namespace across collectors sharing the merchant code. Verify uniqueness scope with the bank and test coexistence and database restore.

Configure a system/GridPane cron worker and set `DISABLE_WP_CRON=true` after wiring and verifying it. Start with a one-minute cadence and tune to the recovery target. Lease jobs with `worker_id` and `locked_until`; a lease expiry/crash can cause redelivery. Support `wp onzite-payments deliver-events`, `replay-event <event_id>`, `reconcile-attempts` and `health`. Health reports stale worker heartbeat, backlog, failed deliveries and required database collations. Show cases locally and send bounded, deduplicated `payment.attention_required` alerts to a restricted operations destination for excess captures, mismatched evidence, suspicious signature failures, overdue attempts and exhausted deliveries. Keep this operational alert separate from the public verified-payment event.

Configure allowed Redsys payment methods per environment. Verify `Ds_Merchant_PayMethods=C` versus omission on the actual terminal before labeling either setting or treating it as a wallet kill switch. Test eligible Apple Pay/Google Pay devices, ineligible devices, other enabled methods and manual card fallback on hosted checkout. Confirm activation/onboarding with the acquirer. Keep wallet choice within the hosted page; the same approved type-0 verification applies to matching wallet sales. [Apple Pay redirect](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-otros-metodos-de-pago/otros-metodos-de-pago-apple-pay/) · [Google Pay redirect](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-otros-metodos-de-pago/otros-metodos-de-pago-google-pay/)

## Review and verification gates

* **Before SharePoint build.** Obtain a redacted working Power Automate payload. Confirm `reference` → booking list ID, integer cents conversion, payment date choice when `paid_at` is null, `customer_comment` destination, sender authentication and receiver deduplication by `event_id`. Exercise token replay after a simulated crash and a lost 200 after acceptance. Additional contact, acknowledgement or Redsys EMV3DS email fields require a named business purpose and destination before enabling transmission.
* **Before sandbox acceptance.** Capture signed success, final decline, `9915` and `SIS0142` / `9142` on the intended terminal. Demonstrate which orders can no longer charge. Prove sale identity across signed push, portal and any supported lookup, including missing optional identifiers. Test token-key rotation with active and closed grants, identical replay and attempted cross-request reuse. Verify disjoint order ranges, lookup entitlement or manual portal procedure, both wallet configurations, receipt disclosures and callback routing. Test refund `0900` handling; record portal refund callback and partial-refund evidence before enabling future automation. Exercise two invoices in separate tabs, mobile cookie loss and status-only return, scanner prefetch, late success after an alert, webhook signature verification, lease expiry and recovery with no site traffic.
* **Before production.** Name the escalation owner and backup, set the maximum time to alert and the staff response commitment, test local visibility during a Power Automate outage, and agree reconciliation, raw-evidence, PII and draft retention. Record bank terms, terminal evidence, automated checks, security review, schema/restore tests and exact compatibility targets in the Developer Guide. Continue operating the existing live flow during validation. Production credentials, live payments and deployment each require explicit owner approval. [Project policy](../../../AGENTS.md)
* **Design approval.** The owner approved Revision 2 for implementation planning on 8 December 2026. The [implementation plan](../plans/2026-12-08-payment-api-v1.md) carries the REST expiry-validation order and the synchronous checkout helper’s current-user test. External field mappings, merchant entitlements and sandbox outcomes remain unverified.
