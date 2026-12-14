# Onzite Payments v1 — review brief for Golf and Portal

Please review the contract below and flag anything that would make it hard for Golf or Portal to integrate later. Both plugins are still at release-candidate stage. We’re asking for design feedback now and will start integration after their stable releases.

## Who owns what

- **Golf** owns the booking, price, eligibility, availability, cancellation, and fulfilment.
- **Payments** owns the checkout, payment attempts, verification, and authoritative receipt. V1 supports one full EUR payment per request. Split collection and refund history are future work.
- **Portal** is the proposed place for customers to find their bookings and receipts. We’d like feedback on how to present those records and check access in My Page.

## Same-site WordPress contract

**Required before cancellation (14 December 2026).** Golf must warn the booker before cancelling a service or releasing a reserved spot. Include the booking reference, reason, exact deadline with time zone, corrective steps and a staff contact. Allow enough time to reach staff and record the notice outcome. Hold automatic release if notice fails, the response window is insufficient or a support case is open. For non-payment, check Payments independently at the deadline and again before release. A missing notification or uncertain result cannot justify cancellation. See the [full rule and tests](superpowers/specs/2026-12-07-payment-api-design.md#advance-notice-before-cancellation).

Golf and Portal can use the server-side PHP API on the same WordPress installation. Each calling source must be configured for its permitted operations.

| Operation | Contract |
|---|---|
| Register a payment request | `onz_payments_v1_register_request($source, $terms)` returns `request_id` and `source_request_id`, or `WP_Error`. |
| Open checkout | `onz_payments_v1_checkout_url($source, $source_request_id)` returns a same-site URL or `WP_Error`. Call it while the authorized payer is signed in. Payments checks that login again at checkout. |
| Read status and receipts | `onz_payments_v1_get_request($source, $source_request_id)` returns collection and access status, amounts owed and paid, unresolved-attempt status, and all verified receipts in commit order, or `WP_Error`. This is also the recovery path if a listener misses an event. |
| Revoke checkout access | `onz_payments_v1_revoke_request($source, $source_request_id)` closes new checkout starts and returns current status or `WP_Error`. Repeated calls are safe. An earlier order may still settle after revocation or expiry. |
| Receive payment confirmation | `onz_payments_v1_payment_verified` is an asynchronous WordPress action that receives one event array after the verified payment commits. |

A registration supplies `source_request_id` (a stable key for the specific amount owed), `reference` (the booking reference), `total_cents` (a positive integer calculated server-side), `currency` (`EUR`), `expires_at` (RFC 3339 with an explicit offset), and `access` with `type` set to `wp_user` and the payer’s WordPress `user_id`. `description` and `locale` are optional.

For example, Golf could register `golf-491-balance` for booking `GOLF-491`, with `total_cents` of `4500` and the signed-in customer as payer. Repeating the same key with the same terms returns the same registration receipt, even after expiry or revocation. Changed terms under that key return `request_conflict`. Save the original key and terms so a timeout can be retried safely.

The verified event has `schema_version` `1` and type `payment.verified`. Agree a field allowlist for the local consumer that includes `source`, `source_request_id`, `request_id`, `event_id`, `payment_id`, `amount_cents`, and `currency`. Match the event to the saved request and expected amount before updating the booking. Delivery can repeat, so save the consumed `event_id` in the same transaction as the booking update. A browser return can display status. Fulfilment uses a committed verified receipt. If Payments is unavailable or an earlier attempt could still charge, keep the purchase pending.

## Questions for Golf

1. **Amount and reference.** Where is the authoritative price calculated? Which booking reference and payment request key can Golf persist across retries? How would you identify a corrected price or a second amount owed on the same booking?
2. **Payer.** Is the person who clicks Pay already signed in under the WordPress account that should be authorized to pay? Can an organiser pay for a group under that account?
3. **Availability and late payment.** What notice period and staffed contact channel will Golf use? How will Golf record notice, pause cancellation when contacted and catch a payment made during the notice period? If payment is verified after release, what should the customer see and who handles the case?
4. **Confirmation and recovery.** Which Golf record should a verified event update? Can Golf save the event ID atomically with that update and recover missed events by looking up its saved request keys?

## Questions for Portal

1. **Identity and access.** Can Portal use the same WordPress user ID throughout the booking and checkout journey? What should an organiser see in My Page, and what should guests see?
2. **Bookings and receipts.** Does it fit for Golf to supply booking details and Payments to supply the payer’s receipt? What information or navigation would Portal need from each?
3. **Plugin readiness.** How should Portal discover a compatible Payments API, and what should My Page show while Payments is unavailable or a payment is pending?

Please send back any blockers, missing fields or states, and assumptions that differ from your release candidates. A short example of a normal booking and one awkward case would be enough to make the feedback actionable.

[Full Onzite Payments Public API v1, Revision 2](superpowers/specs/2026-12-07-payment-api-design.md)
