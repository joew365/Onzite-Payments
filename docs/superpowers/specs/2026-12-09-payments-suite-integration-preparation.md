# Onzite Payments — pre-release implementation brief

**For the Payments project lead · 9 December 2026**

> **14 December status.** Sections 1–2 preserve the original proposal. The owner selected a [fresh install under the Suite names](../../SUITE-NAMING.md). The legacy naming migration is superseded. Preserve upgrade support for installations already using the current names. Suite contract publication belongs to the later onsite integration.

Schedule one pre-release work item: adopt the suite names, migrate existing Payments installations safely, and publish the tested public contract. Complete it before the first Payments release or before a suite plugin starts calling the API, whichever comes first. The current branch implements the earlier names under approved Public API v1 Revision 2. This brief describes the change to deliver. Existing checkout and verification work can proceed independently. [Approved design](2026-12-07-payment-api-design.md) · [Implementation plan](../plans/2026-12-08-payment-api-v1.md)

## 1. Agree and implement the naming revision (historical)

Record the pre-release naming revision against the approved design. Confirm whether any deployment configuration, external caller or test listener already consumes the old names. Coordinate its cutover or provide a bounded compatibility path where needed. Keep the existing function arguments, return shapes, authorisation checks, error codes, money semantics and event identities.

| Kind | Current name | Target name |
|---|---|---|
| Register | `onzite_payments_v1_register_request` | `onz_payments_v1_register_request` |
| Read status and receipts | `onzite_payments_v1_get_request` | `onz_payments_v1_get_request` |
| Revoke new starts | `onzite_payments_v1_revoke_request` | `onz_payments_v1_revoke_request` |
| Open checkout as the bound user | `onzite_payments_v1_checkout_url` | `onz_payments_v1_checkout_url` |
| Post-commit action, one event array | `onzite_payments_v1_payment_verified` | `onz_payments_v1_payment_verified` |
| Deployment configuration filter | `onzite_payments_registration_config` | `onz_payments_registration_config` |

Apply suite blueprint §8 by identifier type. PHP uses the `Onzite\Payments\` namespace. Functions, hooks, options, tables, transients and plugin-defined capabilities use the full `onz_payments_` prefix. WordPress supplies the site table prefix. The slug and text domain are `onzite-payments`, the REST namespace is `onzite-payments/v1`, and CSS/JS names use `onz-payments-`. The existing REST namespace already conforms. Check the actual callback URL, shortcode embedded in published pages, scheduled jobs, settings, deployment filter, browser state, styles and site overrides before changing names that an installation may already use. Record the affected names and compatibility decisions.

## 2. Migrate and prove continuity (superseded)

Start from the existing schema and activation/upgrade path in `src/Storage/Schema.php` (schema v6 in the reviewed branch). Detect installations using the old schema-version option before treating a site as a fresh install. Preserve requests, access grants, attempts, merchant order sequence, limits, receipts, evidence, events and queued local actions, including their identifiers and relationships. Carry over settings and scheduled work. Coordinate workers, writes and configuration during the cutover so a retry or interrupted upgrade can resume safely. Preserve the stored terminal configuration and key references needed to verify a pre-upgrade order.

| Acceptance case | Evidence the lead should record |
|---|---|
| Fresh install and populated upgrade | New names work on a clean site. Upgrade a disposable copy with pending and settled requests, a revoked grant and a queued event. Compare IDs, balances, grants, settings, queue and next order sequence. Exercise interruption and rerun. |
| Existing customer returns | An issued checkout link and an in-flight browser return reach the correct request with their original access restrictions. A logged-out or wrong user cannot open another user's checkout. |
| Pending Redsys sale crosses the upgrade | Start a sandbox order before upgrade. Process its correctly matched signed sale afterward through its original callback URL. Replay the notification. Observe one payment and one event with the original order reference. An unresolved order continues to block replacement. |
| Missed or repeated local action | Dispatch a pre-upgrade queued event after upgrade. The intended listener receives the permitted fields and stable event ID. A listener that missed it retrieves the same receipt by its original source key and applies it once. |
| Contract behaviour | Exercise all four renamed PHP functions and the verified action. Check identical registration replay, conflicting terms, repeated revocation, source isolation and the existing REST registration/status routes. Confirm the next new Pay allocates a unique merchant order. |

Follow the project's test-first workflow and run the relevant automated suite and sandbox checks. Record redacted evidence, migration/recovery instructions and remaining release gates in the Developer Guide. Production credentials, live payments and deployment each require separate owner approval. [Developer Guide](../../DEVELOPER.md) · [Project policy](../../../AGENTS.md)

## 3. Publish one consumer contract

Coordinate publication with the Suite lead. Use the suite convention of binding text in `onzite-suite/contracts/docs/payments.md` and a short index in `contracts/payments/README.md`. Identify the contract version separately from the plugin release. Publish the exact tested signatures, access context, field allowlists, stable IDs, error and status semantics, retry rules and missed-event catch-up example. Cross-link the same revision from the Payments design, developer guide and onsite integration brief. Existing public keys and meanings are stable within the published major version.

Include the [mandatory advance notice and cancellation checks](2026-12-07-payment-api-design.md#advance-notice-before-cancellation) in the binding Suite Payments contract. Ask each booking plugin lead to demonstrate the booker notification, staffed response window, independent status lookup and cancellation hold.

**Completion evidence:** the Suite lead can trace the published names to the tested Payments build, and the Payments lead can show the populated-upgrade and sandbox results above. Keep the existing public status lookup as the starting point for onsite recovery.

## Optional Portal discovery

Approved 14 December 2026 for future implementation. Payments must work independently in either installation order. Keep checkout, callbacks, receipts, history, recovery, configured standalone delivery and the dashboard's own payment data available without Portal. Use native WordPress capabilities for Payments administration. Portal access groups do not grant dashboard access.

On each WordPress request, attach the registration listener when Payments loads. During `onz_portal_register`, register `payments` with its plugin and contract versions. Wait for `onz_portal_registration_complete` before using the parts list. A null result from `onz_portal_parts()` means discovery is incomplete. Use Portal as the sole Suite registry. Enable only compatible, authorised extensions through the versioned PHP contract. Discovery alone grants no access to payment or booking data.

When Portal is activated later, connect on the next request without reinstalling Payments, migrating data, resetting settings or asking staff to reconnect. If Portal is absent, continue standalone. If registration fails or a previously connected part becomes unavailable or incompatible, show the affected status to administrators. Keep unrelated integrations operational. Never infer that a plugin was uninstalled from an incomplete registry.

The dashboard shows integration health and can add booking summaries and authorised links. Keep booking actions in the originating plugin. Preserve payment history, pending notifications and outstanding acknowledgements during an outage. A missing listener cannot count as successful recording. On reconnection, recheck compatibility and permissions, reconcile outstanding work by stable event ID and prevent duplicate booking updates.

## At the first onsite integration

The following items belong to the future onsite design. They are recorded here so the pre-release work does not acquire a dependency on Golf, Rentals, Activities or Portal.

- **Portal and booking ownership.** Payments runs standalone. When integrating with Portal, listen for `onz_portal_register` and register the Payments part and contract version with `onz_portal_register_part()`. Suite callers discover compatibility after registration completes. The signed-in organiser may pay for several guests in one request. The booking plugin owns price, availability, cancellation and fulfilment. It links its record to the original request key and applies each verified event once.
- **Walkthrough when a caller is ready.** Use one real booking and follow a missed event and a payment received after cancellation. Payments already reports receipts, balance, checkout action and whether an earlier order could still charge. Check whether the caller needs any extra information before specifying another helper. Agree holds per plugin at that time. Golf currently books without a hold timer.
- **My Page and refunds.** Payments owns the receipt. Each booking plugin supplies its booking information through Portal's My Page section mechanism. Design authorised payer access to the receipt. Staff issue refunds manually in Redsys, then use a future **Record refund** action in Payments admin to attach the amount, effective date and Redsys reference to the original payment. Record the staff actor, prevent duplicate entries and support partial refunds. Preserve the original sale and gross collection history. The booking plugin handles any cancellation.

The agreed customer display for a completed refund is:

> Paid €90 (2026-11-05). Refunded €90 (2026-11-12).

The admin action and My Page refund history are future functionality. The current branch's receipt and gross totals are described in [Public API v1](2026-12-07-payment-api-design.md). The [onsite integration brief](../../ONSITE-PLUGIN-INTEGRATION-BRIEF.md) gives the caller's perspective.
