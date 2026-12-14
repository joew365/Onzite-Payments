# Onzite Payments — integration brief for onzite.golf plugins

Prepared for the Golf, Rentals, Activities and Portal project leads on 9 December 2026.

Onzite Payments will provide shared payment services for signed-in customers booking tee times, equipment rentals and activities on onzite.golf. Each booking plugin owns its prices, customer eligibility, availability and fulfilment. Payments handles checkout, verifies the payment and retains the payment record and receipt. The approved v1 contract supports EUR and full payment per request. [Approved Public API v1, Revision 2](superpowers/specs/2026-12-07-payment-api-design.md)

## Optional Portal integration

Payments can be installed before Portal. When Portal is activated, Payments must register automatically on the next request. Discover compatible Suite parts only after registration completes. If a part disappears, keep its outstanding work pending and preserve access to Payments records. Reconnect without manual setup and reconcile by event ID. The dashboard uses native WordPress permissions. Portal groups do not confer Payments access. See the [approved discovery rules](superpowers/specs/2026-12-09-payments-suite-integration-preparation.md#optional-portal-discovery) for the planned integration.

## How a plugin requests payment

The examples use the current `onz_payments_v1_*` PHP functions and action. The REST namespace remains `onzite-payments/v1`. Publish the tested signatures and contract version with the Suite lead before integration. See the [decision register](DECISIONS.md) for deferred acknowledgement and eligibility changes.

For an activity booking costing €45, the Activities plugin would follow this sequence.

1. **Prepare the booking.** Check that the signed-in organiser can book the selected places, calculate the total for everyone covered from authoritative server data and apply the plugin's availability rules. One request can cover the organiser and several guests. Save a stable payment request key such as `activity-491-balance` alongside booking reference `ACT-491`.

2. **Register the request.** Call `onz_payments_v1_register_request( $source, $terms )`. Required terms include `source_request_id`, `reference`, integer `total_cents` of `4500`, `currency` of `EUR`, a future `expires_at`, and `access` containing `type=wp_user` and the customer's `user_id`. The expiry uses RFC 3339 with an explicit UTC offset. Optional fields include `description` and `locale`. Deployment configuration binds the source to its environment, allowed operations and eligibility check. Call the PHP API outside a transaction owned by the booking plugin.

   Success returns an array containing `request_id` and `source_request_id`. Repeating the same key and identical terms returns the same receipt, including after payment, expiry or revocation. A replay preserves the existing access state. The current PHP implementation still requires payer eligibility before lookup, so replay after eligibility withdrawal remains pending. Changed terms under that key return `WP_Error` with `request_conflict`. Save the original terms so a timeout can be retried safely. The unique request key is scoped to the environment, source and case-sensitive `source_request_id`. Several obligations can share a booking reference while having distinct request keys.

3. **Open checkout.** Recheck booking eligibility and call `onz_payments_v1_checkout_url( $source, $source_request_id )` in the bound customer's signed-in session. It returns the configured same-site checkout URL string or `WP_Error`. The opaque locator in that URL grants access through the bound WordPress login. Payments checks the user again, collects the required contact details and acknowledgements, and starts hosted checkout after the customer selects Pay.

4. **Apply the verified result.** Listen for `onz_payments_v1_payment_verified`, which receives one event array asynchronously after the payment commits. Agree an explicit field allowlist including `source`, `source_request_id`, `request_id`, `event_id`, `payment_id`, `amount_cents` and `currency`. Other contract fields include `schema_version`, `type` (`payment.verified`), `attempt_id`, `verified_at`, nullable `paid_at`, provider, environment, merchant order and available provider identifiers. Match the original booking and amount, then save the consumed event ID atomically with the booking's paid-state update. Delivery may repeat.

For the future suite integration, Payments registers its part and contract version through `onz_portal_register_part()` on `onz_portal_register`. Onsite callers use Portal's parts list after registration completes to check compatibility. Keep payment-required purchases pending if Payments is unavailable. Payments also operates standalone. The PHP calls are trusted server operations controlled by the configured source permissions. The checkout helper additionally requires the bound customer to be signed in. Status lookup and revocation can run during background catch-up work. [Current public PHP functions](../src/api.php) · [Registration and event contract](superpowers/specs/2026-12-07-payment-api-design.md)

## Booking confirmation and recovery

**Mandatory for Golf, Rentals, Activities and every other booking plugin (14 December 2026).** Warn the booker before cancelling any service or releasing their reservation. Give the reason, booking reference, exact deadline and time zone, how to keep the booking and a staff contact reachable during the notice period. Record the notice and outcome. Hold automatic cancellation if the notice fails, time is insufficient or a reported issue is unresolved. For non-payment, independently check Payments at the payment deadline and immediately before release. Missing or inconclusive status requires staff review. See the [advance notice requirement and acceptance tests](superpowers/specs/2026-12-07-payment-api-design.md#advance-notice-before-cancellation).

The booking plugin decides when to hold, confirm or release inventory. It can mark the booking paid after sufficient verified payment, and confirm fulfilment when the reserved equipment, places or tee time can still be honoured. Confirmation depends on committed, verified receipts and the booking plugin's availability rules.

A disabled or failing listener catches up through `onz_payments_v1_get_request( $source, $source_request_id )`. This returns a status array or `WP_Error`. The array includes all verified receipts in commit order, `total_cents`, `paid_cents`, `outstanding_cents`, `excess_cents`, access status and unresolved-attempt information. Process unseen payment/event IDs through the same fulfilment logic. A plugin that needs to see later distinct captures should also revisit settled requests.

`collection_status` can be `unpaid`, `partially_paid`, `paid` or `overpaid`. Independently, `access_status` can be `active`, `expired` or `revoked`. `checkout_action` guides the next step through `show_form`, `wait`, `retry_or_abort`, `closed`, `show_receipt` or `contact_support`. Unknown values should lead to pending/support handling. A `has_unresolved_attempt` value of `true` means an existing order could still charge. A null `next_check_at` can indicate manual review is required.

When business eligibility is withdrawn, call `onz_payments_v1_revoke_request( $source, $source_request_id )`. It is idempotent and returns the status array or `WP_Error`. Revocation and expiry close new checkout starts. An earlier order may still settle, so unresolved attempts need reconciliation before a replacement request is issued. Positive evidence of final unpaid closure is required before replacing an order that could still charge. A verified payment arriving after inventory release requires an agreed staff resolution process. [Status and recovery contract](superpowers/specs/2026-12-07-payment-api-design.md)

## Receipts and the portal

The recommended arrangement is for Payments to retain the authoritative payment record and receipt. Each booking plugin stores its booking-to-payment relationship, original request key and consumed event IDs. Provider and environment references should be retained when supplied for reconciliation.

Portal already offers `onz_portal_register_profile_section()` for **My Page**. Each booking plugin can supply its booking information. Payments should supply receipt history for the authorised payer. A guest's permission to view their own place is separate from permission to view the organiser's payment. Receipt navigation and the Golf checkout experience still need design work.

**Agreed future refund display on My Page**

> Paid €90 (2026-11-05). Refunded €90 (2026-11-12).

Staff complete the refund in Redsys, then use **Record refund** in Payments admin to attach the refunded amount, effective refund date and Redsys reference to the original payment. Payments records which staff member entered it and prevents duplicate recording. My Page shows the original payment and each recorded refund with its own amount and date, including a partial refund. The booking plugin owns any booking change or cancellation. The current v1 receipt reports gross collections. The admin action and refund history are future additions.

## Current readiness

The reviewed branch implements the public PHP functions, authorized checkout, sandbox Redsys handoff, verified receipts, source lookup and queued local actions. The Developer Guide records passing local tests and successful staging sandbox payment verification. The staging run established callback processing, receipt creation and event persistence. Same-site plugin fulfilment remains to be demonstrated end to end.

Each onsite plugin's inventory policies, portal integration and intended-terminal safe-retry behaviour still require validation. Split collection remains future work. The current implementation accepts full-payment requests. Production use requires explicit owner approval. These statements summarize the recorded branch evidence as of 9 December 2026. [Developer Guide](DEVELOPER.md)

## Decisions for each plugin lead

- Document the notice period, staffed contact channel, cancellation hold and audit record for each service. Demonstrate how a booker who already paid can reach staff before losing the reservation.

- Identify the authoritative amount, stable request key and booking reference.
- Define which signed-in user may pay and what triggers revocation.
- Describe what happens if payment arrives after cancellation or release. Agree any hold policy when the individual plugin integrates. Golf currently books without a hold timer.
- Support duplicate-safe fulfilment and scheduled receipt catch-up, including the retention period for source keys and event IDs.
- Agree the allowed local event fields and the staff route for mismatches, excess payments and failed fulfilment.
- Identify the booking details and receipt access needed in My Page.

Source links refer to files in the Onzite Payments repository. The brief can be shared independently, with the approved specification supplied alongside it when a receiving project needs the complete contract.
