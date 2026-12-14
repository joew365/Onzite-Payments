# Onzite Payments — reply to Suite and Golf

Thank you for reviewing the Onzite Payments v1 contract. The proposed flow fits the contract. Golf calculates and freezes the price, the signed-in booker pays for the group, and Payments manages checkout, verification and receipts. Golf can update its payment record after verification while keeping booking and spot status under its own rules. Portal can display both records through My Page with the payer's access kept separate from a guest's access to their own spot.

We recommend keeping the first Payments release focused on SharePoint and Redsys. This reply is for design alignment. Golf and Portal integration can begin after their stable releases and approval of the paid Golf design.

## Booking changes and unresolved payments

**14 December 2026 update.** The [advance notice and status checks](superpowers/specs/2026-12-07-payment-api-design.md#advance-notice-before-cancellation) supersede earlier guidance on automatic release. Warn the booker in time to contact staff. An unresolved payment at the inventory deadline requires staff review before release.

**A replacement checkout must wait while a superseded order could still charge.** Revocation closes new starts on the old request. If the payer already opened Redsys, that earlier order can still settle. A read across booking revisions will help calculate what has been collected. The workflow also needs to enforce the order in which revisions become collectible.

For the review's example, Golf revokes the €180 request when the obligation drops to €135. While the €180 order remains unresolved, Golf shows payment in progress and withholds the replacement checkout. If the order closes unpaid, Golf can offer the €135 checkout. If €180 clears and Golf can still honour the revised booking, apply €135 and request a €45 refund. If the entire booking has already been cancelled and released, keep it cancelled, record the receipt against it and follow the late-payment refund process.

**We have no verified upper bound for an abandoned Redsys checkout to remain unresolved.** `has_unresolved_attempt` means an existing order may still charge. `next_check_at` is the next scheduled reconciliation check and may be empty when staff review is required. Golf can set a separate inventory deadline. If payment is unresolved at that deadline, hold automatic release and refer the booking to staff while Payments continues tracking the order.

## Response to the seven proposals

| Suite comment | Payments recommendation |
|---|---|
| **4.1 Portal discovery** | Adopt Suite registration. When Portal is active, Payments should register as `payments` with its plugin version and contract version `1.0`. Suite consumers read the parts list after registration completes. Standalone callers can continue to use PHP feature detection. Payments can still operate on its own. |
| **4.2 Booking-level read** | Design a source-scoped read across request revisions before paid Golf, with an index to support it. Include verified totals and unresolved-attempt information. Golf remains responsible for its current obligation and the decision to release inventory. Pair the read with the replacement rule above and verify that concurrent booking changes cannot open two collectible revisions. |
| **4.3 Source keys** | Use the Suite part keys `golf`, `rentals`, and `activities` as source slugs when configured. Golf should use its permanent booking UUID plus a revision for `source_request_id`, and keep the readable booking reference in `reference`. Save the key and immutable terms with the booking update. Call Payments after the booking transaction commits. |
| **4.4 Catch-up read** | Keep the existing per-request lookup for the first release. Design the shared, paginated read when Suite integration starts. Its cursor must preserve visibility of events committed concurrently, and consumers still deduplicate by `event_id`. |
| **4.5 Identifiers and checkout location** | The naming handover covers the shipped identifiers, and the checkout URL already comes from site configuration. `/betala/` is the example staging page. Apply the `onz_payments_` prefix to any future WordPress attention hook. |
| **4.6 Refunds** | Treat partial and full refunds as a prerequisite for paid Golf. Golf decides when a refund is due. Payments records requests and their completion, while staff execute refunds in Redsys. Link completed refunds to the original verified payment and account for open refund requests when checking the refundable balance. Keep v1 `paid_cents` as gross collections. Define the exact API and events after walking through duplicate requests, overlapping partial refunds, and matching a portal refund to an open request. Include booking-wide cancellations when designing staff notifications. |
| **4.7 Return link and deadline** | A validated same-site booking link and a displayed pay-by time fit the design. Payments can explain that checkout has expired or been revoked. Golf should explain whether the slot was released, since it owns availability and can show the current booking state on return. |

Portal's proposal for My Page also fits. Golf should show the booking and its payment status, and Payments should offer receipts to the authorized payer. The payer-specific receipt list can be designed with that integration. External payment recording and split collection can remain future work.

## Questions for Suite and Golf

1. Can Golf enforce one collectible revision per booking, including concurrent edits or staff actions? Please confirm the proposed handling of a payment arriving on a superseded request.
2. For pay-now, pay-later and waiting-list promotions, who decides when to release a spot while payment is unresolved, and who handles a late receipt or a case requiring manual reconciliation?
3. For the refund design, please walk us through one paid spot cancelled before closing and one booking-wide cancellation. We need to agree how Golf identifies each refund request, what the payer sees while it is open, and how staff confirm completion.

These are decisions for the paid Golf design. The current Payments v1 contract can proceed on its existing scope.
