# Onzite Payments public API v1

**Draft for owner review · 7 December 2026.** This contract covers one hosted provider, EUR, and full payment per request in the first release. The service records multiple attempts and verified payments per request from day one. SharePoint invoices are the first concrete use case. Other WordPress plugins can integrate without adopting an invoice, inventory or booking model. Golf checkout and split collection are later features.

## What integrators can rely on

The caller supplies the amount owed, a stable key for that obligation, a business reference and its expiry. Payments presents the amount, enforces who may start checkout, manages attempts, verifies money received and publishes the result. The caller owns fulfilment. SharePoint is the final payment register for the invoice flow. An HTTP 200 from its Power Automate endpoint completes WordPress delivery.

Use native PHP on the same WordPress installation and authenticated WordPress REST for external registration. Both call the same workflow. A REST-only design adds a network and authentication dependency to every local purchase. A public adapter registry or Abilities wrapper adds a second extension contract before there is a consumer for it. Keep provider adapters internal and ship them with Payments. [Architecture review](../../ARCHITECTURE-REVIEW.md) · [WordPress REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)

## Records and identifiers

| Record | Identity, contents and ownership |
|---|---|
| Payment request | Payments assigns an opaque `request_id`. The unique external key is `(environment, source, source_request_id)`. A deposit and balance can share a booking reference but need different request keys. Store immutable original terms and access binding. |
| Checkout attempt | One request can have many attempts. Each has an opaque `attempt_id`, frozen business reference, amount and currency, payer context, provider, environment, merchant configuration and a persisted merchant order reference. A hosted order can permit multiple card tries. |
| Verified payment | One record per distinct successful provider sale. Assign a stable `payment_id`, link its attempt and request, and enforce uniqueness on the provider's financial transaction identity within its merchant/environment scope. The adapter must document a collision-safe identity for its terminal. |
| Event and delivery | Assign one `event_id` per verified payment event. Record it in the same database transaction as the payment. Track delivery attempts separately per event and destination. Redelivery preserves the event ID. |

Amounts are positive integer EUR cents on input. Never accept floating-point numbers, decimal strings, localized money or an amount supplied by the customer's browser. Draft limit is 1–99,999,999 cents per request, subject to a lower merchant limit. Store and sum using integer types that cover the supported range and excess receipts. Status returns `paid_cents` as the sum of distinct verified receipts, `outstanding_cents = max(total_cents - paid_cents, 0)` and `excess_cents = max(paid_cents - total_cents, 0)`. Pending money can block a new checkout while leaving the debt outstanding.

## Registration and authentication

All REST paths below are relative to `/wp-json/onzite-payments/v1`. Accept JSON over HTTPS. Bind each integration identity to a configured source, environment and permitted operations. Use a dedicated least-privilege WordPress account and revocable Application Password for Power Automate. Enforce the registered route's permission callback and source ownership on every operation. Sandbox and production have distinct identities, provider configurations and destinations. The authenticated context selects the environment and source. Reject attempts to set them in the body.

| Operation | REST for external systems | PHP for installed plugins |
|---|---|---|
| Register or recover registration | `POST /requests` | `onzite_payments_v1_register_request( $source, $terms )` |
| Read by source's original key | `GET /requests/by-key/{source_request_id}` | `onzite_payments_v1_get_request( $source, $source_request_id )` |
| Revoke new checkout starts | `POST /requests/by-key/{source_request_id}/revoke` with an empty JSON object | `onzite_payments_v1_revoke_request( $source, $source_request_id )` |
| Open the customer checkout | Power Automate already holds the token and builds the invoice link | `onzite_payments_v1_checkout_url( $source, $source_request_id )` returns the configured same-site form URL for the authorized current user |
| Receive a verified payment | Outbound event to the configured Power Automate endpoint | WordPress action `onzite_payments_v1_payment_verified` with one event array |

PHP calls return associative arrays matching the REST shapes, or `WP_Error` with the stable code below. The checkout helper returns a URL string or `WP_Error`. Installed plugins are trusted server code. Register a stable source slug in site configuration and check member entitlement before registration/handoff. A source slug is a namespace. A customer presenting one gains no authority. Callers must feature-detect the PHP functions and fail closed for paid purchases if Payments is unavailable.

| Registration field | v1 rules |
|---|---|
| `source_request_id` | Required, case-sensitive, 1–100 ASCII letters, digits, underscores or hyphens. Stable for retries. Store and compare case-sensitively. |
| `business_reference`, `total_cents`, `currency`, `expires_at` | Required. Reference is 1–100 characters of plain text. Currency is `EUR`. Expiry is RFC 3339 with explicit offset, normalized to UTC. A new request must have a future expiry. |
| `access` | Exactly one variant. External invoice source uses `{"type":"invoice_link","token":"…"}`. Source generates 32 cryptographically random bytes encoded as unpadded base64url. Store only a keyed digest under a protected key with a rotation plan. PHP caller uses `{"type":"wp_user","user_id":42}` with an existing eligible account. |
| `booking_id`, `invoice_id`, `invoice_revision` | Strings of 1–100 characters when present. Required for the invoice integration in this draft. Optional for other callers. SharePoint matches its own IDs. |
| `description`, `locale` | Optional plain text up to 250 characters and a supported language tag respectively. Default description is empty and default locale is English. Use bundled English, Swedish and German with approved editable overrides and English fallback. |
| `collection_mode` | Optional, defaults to `full`. Explicit share collection or a `split_count` returns `unsupported_collection_mode` until the feature is supported. Reject unknown input fields so an older deployment cannot silently collect on different terms. |

**Invoice registration example.** The token below illustrates the wire format only. Power Automate generates a fresh secret for a real request and emails the link only after a successful acknowledgement.

```json
{
  "source_request_id": "invoice-2481-r1",
  "business_reference": "INV-2481",
  "booking_id": "B-804",
  "invoice_id": "INV-2481",
  "invoice_revision": "1",
  "total_cents": 10000,
  "currency": "EUR",
  "expires_at": "2027-01-15T17:00:00Z",
  "access": {"type": "invoice_link", "token": "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"},
  "description": "Holiday deposit",
  "locale": "sv"
}
```

Registration returns HTTP 201 on creation and 200 on an identical replay, with the same receipt. Example receipt is `{"request_id":"req_7f2a","source_request_id":"invoice-2481-r1"}`. PHP returns that receipt in both cases. Normalize defaults and timestamps before comparing all immutable terms, including the access binding and token digest. Handle an identical replay even after payment, expiry or revocation. A replay never reopens checkout. Reject a changed payload under the same key or reuse of the token for a different request with HTTP 409. Concurrent identical calls converge on one record under a database uniqueness constraint.

Revocation immediately closes new starts and is idempotent. Return 200 with the status projection below. Reconcile outstanding provider orders even after revocation or expiry. For a corrected invoice, revoke the old key, reconcile any active order and apply earlier receipts in SharePoint before registering a new revision for the outstanding debt. Finance must resolve ambiguous old orders before issuing a replacement collectible link.

## Status, browser handoff and retry

**One collector per debt.** Proposed v1 operating assumption: the source offers a given balance through one active collection channel at a time. Existing live Redsys links can continue serving other debts. Before issuing a new link for the same debt, finance closes the previous route, reconciles payable orders and credits any receipts. If simultaneous bank transfer or another checkout must remain available for the same balance, agree how SharePoint communicates external settlements before onboarding those invoices. Distinct gateway order numbers alone cannot prevent collecting the same debt twice.

Successful source lookup returns HTTP 200. This example shows a completed request. IDs are opaque and illustrative. Clients use the original source key for catch-up even if they missed the registration response or verified event.

```json
{
  "request_id": "req_7f2a",
  "source_request_id": "invoice-2481-r1",
  "business_reference": "INV-2481",
  "currency": "EUR",
  "total_cents": 10000,
  "paid_cents": 10000,
  "outstanding_cents": 0,
  "excess_cents": 0,
  "collection_status": "paid",
  "access_status": "active",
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

Derive `checkout_action` from current records in this order: excess money or mismatched evidence → `contact_support`; settled → `show_receipt`; unresolved active attempt → `wait`; expired/revoked → `closed`; latest attempt definitively failed → `retry_or_abort`; otherwise → `show_form`. For an otherwise authorized payer, an unpaid, active request may start when no order capable of charging remains. Customer access checks precede any rendering. Keep the public-facing projection minimal even when the source API exposes full references.

1. **Open.** Invoice email links to the configured page, for example `/betala?token=<opaque-token>`. Exchange a valid token for a scoped, expiring Secure/HttpOnly session and redirect to the clean permalink. A scanner GET cannot consume a link, reserve funds or initiate checkout. For a local plugin, the helper requires a signed-in user matching the registered payer. Recheck user binding at display, POST and return. A returning customer whose session is lost reopens the original invoice or signs in again.
2. **Submit.** Only explicit Pay submits the form. Display the authoritative amount and collect required contact/acknowledgement, locale and optional plain-text comment (draft maximum 500 characters). Bind a server-issued submission key to the request, customer session and displayed terms. Verify CSRF, expiry, authorization, terms and current balance. Lock the request, atomically claim the amount and save the attempt and merchant reference, then commit before contacting the provider. The first click disables Pay. A double-click, second tab or replay must never start another payable order. Replaying a spent key returns its existing attempt or status even after failure. An authorized different session with an active order sees pending and cannot take over that payer's handoff.
3. **Return.** Both Redsys browser return fields may point to the same status page. Keep provider notifications on a dedicated REST callback. The return and refresh render status and may queue a throttled lookup. Only provider-confirmed evidence changes financial state. Use generic pending text for an unknown result. Apply `no-store`, suppress referrers and third-party tracking on checkout, and redact tokens and hosted URLs from logs.
4. **Try again / Abort.** For a confirmed final failure show both localized buttons. Try again reloads the form with the same payer's saved inputs, fresh submission key and current terms. Reconfirm acknowledgements if terms changed. The new Redsys order number is allocated only on a fresh Pay submission. Abort ends the visit and clears its form draft. Draft default is an in-page acknowledgement with a safe link back to the site. Another authorized visit can use a still-payable invoice. A forwarded invoice never reveals another payer's email or comment.

The public PHP handoff goes through the common page. Form submission, payer sessions and provider redirect instructions are internal to Payments. The adapter supports either a signed form POST or a hosted HTTPS URL on a configured provider origin. Additional plugin-specific checkout experiences can extend the contract once their authorization and UX requirements are agreed.

Bind submission keys to a server-side attempt generation as well as a session. A tab displaying yesterday's form, or a stale tab submitted after the first attempt failed, cannot open another order until it obtains the current generation through Try again. For a WordPress-user request the caller owns subsequent business eligibility changes and must revoke the request if the purchase is withdrawn. The helper issues a link to the configured same-site page carrying an opaque request locator. The locator grants no access by itself.

## Verification, events and SharePoint

The adapter authenticates inbound provider notifications on its dedicated native REST route. Persist a verification job before acknowledging an authenticated signal. The workflow looks up the sale independently and matches environment, merchant/terminal, merchant order, amount, currency and final sale/capture state. A browser cancel, a local timeout, a single missing result, a preauthorisation, and a card decline inside a reusable order all leave uncertainty about payment or safe replacement. Reconcile with backoff and escalate aged attempts to staff. Persist provider configuration identity across credential rotations. A staff retry invokes the same lookup and state rules.

Commit each verified payment and event atomically. Duplicate or out-of-order signals cannot create a second receipt or downgrade a paid sale. A distinct second capture is real money: record it, expose excess, stop new starts and alert finance. A provider mismatch enters staff review without crediting the requested balance.

**Verified event example.** Both transports use the versioned fields below. The optional customer comment belongs only to the intended SharePoint webhook and restricted payment record. Strip it from the local action, emails, logs and CSV exports. A distinct `provider_order_id` may be included when available.

```json
{
  "schema_version": 1,
  "type": "payment.verified",
  "event_id": "evt_6e11",
  "payment_id": "pay_a31d",
  "attempt_id": "att_c10b",
  "request_id": "req_7f2a",
  "source": "sharepoint",
  "source_request_id": "invoice-2481-r1",
  "business_reference": "INV-2481",
  "booking_id": "B-804",
  "invoice_id": "INV-2481",
  "invoice_revision": "1",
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

**SharePoint.** Deliver invoice-source events asynchronously as HTTPS JSON to the configured Power Automate endpoint. Explicit staff configuration and confirmed field mapping are required before enabling delivery for another source. HTTP 200 on receipt marks delivery complete. WordPress stops there. On a missing acknowledgement, 429 or transient server error retry with the same body and event ID, using bounded backoff. For permanent errors or exhausted retries, expose a staff replay action that preserves that ID. A non-200 success code needs contract review. A failed delivery leaves payment verified. The receiver deduplicates by event ID before applying financial effects. Confirm the flow's date mapping and existing-invoice behavior with finance.

Restrict outbound configuration by capability, environment and permitted tenant endpoint. Require TLS, validate the destination on save and send, block private/reserved destinations and redirects, and use the safe WordPress HTTP client. Authenticate the sender via a tenant-restricted OAuth trigger if supported or an agreed authenticated alternative. Keep secrets in deployment-managed configuration. Rate-limit checkout starts by request and payer/session with a secondary IP limit, throttle lookups and bound callback input. Keep staff actions audited and sandbox deliveries isolated. [WordPress safe HTTP POST](https://developer.wordpress.org/reference/functions/wp_safe_remote_post/) · [Power Automate trigger authentication](https://learn.microsoft.com/power-automate/oauth-authentication)

## Errors and compatibility

**Recovery ownership.** After HTTP 200 the Power Automate flow owner handles SharePoint or invoicing failures in that flow. Payments owns investigation of duplicate captures and alerts finance even when the caller has already fulfilled the purchase. A local consumer that needs every later financial receipt must periodically reread its retained source keys, including settled requests, and deduplicate by event ID. A consumer interested only in first fulfilment can stop polling once fulfilled.

REST failures use the WordPress shape `{"code":"request_conflict","message":"Request key already has different terms.","data":{"status":409}}`. PHP errors use the same code. Consumers branch on the code. Customer messages are localized by Payments. Return no token, provider secret or other source's record in an error.

| HTTP | Code | Caller action |
|---|---|---|
| 400 / 422 | `invalid_request` / `unsupported_collection_mode` | Correct invalid data or wait for negotiated feature support. |
| 401 / 403 | `unauthenticated` / `forbidden` | Check identity, source permission or user session. WordPress authentication may reject the request before the route with its own standard code. |
| 404 | `request_not_found` | No accessible request under this source and key. |
| 409 | `request_conflict` | An immutable key/token already identifies different terms. Resolve at the source. |
| 429 / 503 | `rate_limited` / `temporarily_unavailable` | Respect Retry-After when supplied. Replay the same registration key or read status before resuming checkout. |

Additive response fields are compatible in v1. Callers ignore unrecognized response fields. For an unknown status/action they show pending/support and withhold a new checkout. Renaming fields, changing existing money or time semantics, or breaking a callback signature requires a new major REST namespace, PHP entry point or action. Document a migration window before retiring v1. Request extensions that change what may be collected require explicit capability agreement.

## Module boundaries and contract tests

The workflow owns payable amounts, retry decisions and transitions. Storage enforces those decisions with transactions, unique keys and recoverable jobs. The shortcode, REST routes and PHP façade translate inputs and present workflow results. Adapters own provider-specific references, signatures and lookup. Delivery consumes committed events. A future share allocator reserves individual shares under one request lock. It must preserve existing full-payment records and emit one ordinary event per actual payment. For €100 split three ways the allocations are 3,334, 3,333 and 3,333 cents. After the first share settles, outstanding is 6,666 cents. No adapter or SharePoint sender needs share-specific arithmetic.

**Second caller walkthrough.** A membership plugin registers `source_request_id=renewal-491`, business reference `MEM-491`, 4,500 EUR cents, a UTC expiry and access for WordPress user 42. It stores its original key before registration and opens the returned checkout helper URL for that member. It omits invoice and booking fields. On the verified action it renews the membership once. If disabled during payment, it reads `renewal-491` after reactivation and applies the same receipt. The plugin never needs the Redsys key, order allocator or a Golf dependency.

| Acceptance case | Observable result |
|---|---|
| Register invoice concurrently, lose acknowledgement, replay | One request, matching receipts, no provider order until Pay. Alter amount, payer or token under the same key and receive 409. Revoke twice, then replay registration: checkout stays closed. |
| Submit from two tabs or lose the create response | One active attempt and persisted merchant reference. No new order on refresh, retry of the old submission, lookup timeout or late return. Different payer session receives no private details. |
| Fail, retry, abort | Confirm closure in provider sandbox. Two buttons appear. Try again restores only that payer's inputs. Only the next Pay creates a new order. Abort leaves the debt and still-valid invoice link usable. |
| Pay without returning, miss callback, repeat verification | Scheduled lookup recovers by pre-handoff reference. One verified receipt and event. Reject mismatched order, merchant, amount, currency and invalid signature. Confirm no downgrade after later failure signal. |
| Kill worker after commit, repeat notification, disable local listener | Event remains deliverable. Repeating delivery uses the same ID. Local plugin catches up by key and fulfils once. SharePoint 200 stops outbound work. Dropping its acknowledgement produces one posting when replayed. |
| Mixed sources, access and localization | Wrong source cannot read/revoke. Wrong account cannot start. A scanner GET performs no financial write. Verify page, permission and privacy behavior on clean WordPress and Etch/GridPane, with EN/SV/DE, English fallback and English-only plugin admin. |
| Later shares and older consumers | A full-only client continues to work after upgrade. Two distinct verified shares on one request retain separate receipts. Simultaneous full/share starts cannot reserve overlapping funds. Exercise these balance projections with fixtures before enabling shares. |

## Items for approval and verification

* **Owner review.** Approve the four public operations, source access modes, invoice mapping requirements, PHP/REST names, limits, and Abort behavior. Confirm finance's choice of payment date when the provider supplies none, how an existing invoice is posted and the record/PII retention periods.
* **Engineer and acquiring bank.** Select the provider only after verifying merchant terms and terminal support. For Redsys, prove read-only lookup after a lost response, final unsuccessful closure, reference uniqueness and disjoint order numbers alongside the live plugin. Pin supported signature version, notification acknowledgement rules, hosted expiry and retry semantics. The local counter screenshot is diagnostic context. [Redsys parameters](https://pagosonline.redsys.es/desarrolladores-inicio/integrate-con-nosotros/parametros-de-entrada-y-salida/)
* **Implementation and release.** After design approval, document exact schema/migrations, tested compatibility targets, scheduled reconciliation, key rotation, restore procedure and operational thresholds in the Developer Guide. Prove the acceptance cases in automated checks and provider sandbox, complete security review and obtain explicit owner approval for production credentials, live payments and deployment. [Project policy](../../../AGENTS.md)
* **Finance and rollout.** Confirm the one-collector assumption for each invoice, particularly previously emailed links and bank transfers. Agree a named owner for unresolved payment attempts. If the provider cannot distinguish an unseen order from a still-payable order, keep the request pending for investigation and withhold automatic replacement. Resolve that limitation before selecting the terminal.
