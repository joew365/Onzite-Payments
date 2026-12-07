# Onzite Payments architecture evaluation brief

## Assignment

Act as an independent software architect reviewing Onzite Payments before a design is approved. Challenge the proposed features, module boundaries, integration contracts, and security model. Recommend concrete changes where they improve reliability, security, maintainability, or the customer and staff experience. Explain what you would keep, change, defer, or remove and why.

Deliver an architecture evaluation for discussion. Product design approval, implementation, provider selection, production credentials, and deployment are outside this review assignment.

## Inputs and scope

- Read the [project brief](../README.md), [Developer Guide](DEVELOPER.md), and [standing review instructions](../AGENTS.md). Distinguish confirmed user requirements from proposals, assumptions, and open decisions. Flag contradictions or stale assumptions explicitly.
- Treat onsite WordPress booking payments as the proposed first release. Use Onzite Golf as the example. Booking is limited to invited, verified, signed-in users. One booking may contain several tee-time slots and one payment may confirm the entire group. Evaluate the design for activity and excursion bookings without introducing unnecessary first-release requirements.
- Evaluate pre-registered SharePoint invoice links as a later use of the shared payment model. Power Automate registers the token, booking reference, amount, and expiry. It receives verified payment events for SharePoint and invoicing. Review the optional one-link full-or-split flow and the separation between overall balance, allocated shares, and payment attempts.
- Use current official WordPress and payment provider documentation. Treat the Botón Pago Redsys reference implementation as diagnostic context for reported timeouts, interrupted statuses, and double-clicks. Propose the new design independently.

## Questions to evaluate

1. **Module boundaries and ownership.** Can Onzite Golf own user eligibility, prices, capacity, holds, and confirmation while Onzite Payments owns checkout, payment state, and provider verification? Identify dependencies that would make either plugin hard to test or change. Assess whether one request model can support both entry points without overbuilding the first release.
2. **Integration contracts.** Compare same-site PHP handoff, WordPress REST routes, and optional Abilities. Recommend the smallest useful public contract for starting checkout, receiving a verified result, and looking up missed results. Explain redirect ownership, data validation, stable IDs, compatibility across releases, and how the requesting plugin catches up after a missed event. Distinguish in-process events from the outgoing Power Automate webhook.
3. **Payment and booking lifecycle.** Walk through double-clicks, overlapping attempts, aborted checkout, provider timeouts, duplicate or out-of-order callbacks, a customer who never returns, and a verified payment after a hold expires. Flag where the proposed flow could double-charge, overbook, lose a payment event, or show the wrong status. Propose state and retry rules, including customer-facing error mapping and staff recovery.
4. **Security.** Assess account and booking authorization, session-bound onsite checkout, emailed bearer tokens, API authentication and scope, token expiry and revocation, provider signature checks, amount verification, and outgoing webhook authentication and destination validation. Review abuse controls before hosted checkout and the provider controls available inside it. Identify sensitive data in logs, URLs, caches, exports, and events. Recommend safeguards proportional to the risk and explain how to verify them.
5. **Provider fit.** Compare Redsys, PAYCOMET, and Revolut on independent transaction lookup, hosted checkout expiry, retries and duplicate-request handling, fraud controls, and recovery after missed notifications. Separate documented capabilities from account-specific settings and commercial terms. Identify checks needing the acquiring bank, provider support, or sandbox evidence.
6. **Later invoice and split-payment flow.** Test the proposal against simultaneous full and share attempts, exact rounding in cents, stale or revised invoices, late confirmations, and a payment already recorded by Power Automate when delivery times out. Assess whether to preserve the same registration contract or extend it explicitly.
7. **Operability and maintenance.** Review admin visibility, secure retry or reconciliation, native WordPress dependencies, upgrade and migration needs, Etch compatibility, and the English-only admin with editable English, Swedish, and German frontend text. Identify the developer documentation, code notes, tests, and handover evidence needed to make changes safely.

## Deliverable

Return a review memo suitable for handing to the design writer. Include:

- **Recommendation and trade-offs.** Give your preferred first-release scope and architecture, and compare credible alternatives where they change the outcome.
- **Prioritized findings.** For each material finding, describe the scenario, impact, proposed change, evidence or assumption, and whether it blocks design approval, production release, or a later feature.
- **Failure walkthroughs.** Show the expected behavior at the boundary between booking and payment for an ambiguous timeout, a paid booking that can no longer be confirmed, and a missed or repeated result.
- **Open decisions and verification.** State what must be decided by the project owner and what an engineer can verify in documentation or sandbox. Propose acceptance tests for the highest-risk cases.
- **Design handoff.** List the recommended changes to carry into the design document, the deferred items, and any remaining disagreement or uncertainty.
