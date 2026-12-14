# Onzite Payments

**New contributor?** Read the [handover and test guide](docs/START-HERE.md), [decision register and deferred work](docs/DECISIONS.md) and [latest verification record](docs/DEVELOPER.md). Production is disabled in this build.

**Status:** The owner approved [public payment API v1, Revision 2](docs/superpowers/specs/2026-12-07-payment-api-design.md) on 8 December 2026. The [implementation plan](docs/superpowers/plans/2026-12-08-payment-api-v1.md) covers the full-payment release. Golf remains a possible later caller.

Onzite Payments is a standalone WordPress plugin for Playa Golf Tours S.L., a Spanish tour operator serving primarily Swedish and Northern European customers. Customers will use it to pay holiday deposits and balances in EUR, sometimes months before arrival. The existing live Redsys setup uses Botón Redsys and stays in service through validation of the new plugin.

## Standalone v1 feature freeze

Approved 14 December 2026. The first release replaces Botón de Pago Redsys at [playagolf.se/betala](https://playagolf.se/betala) while preserving the existing booking, payment registration and invoicing workflow. Keep the current payment flow live until the replacement has passed the [release checks](docs/superpowers/plans/2026-12-08-payment-api-v1.md#standalone-v1-release-scope) and the owner approves cutover.

Limit v1 work to the standalone Redsys and SharePoint flow, multilingual checkout, essential administration and notifications, security, recovery and rollout. Preserve existing extension points. Defer Portal and booking plugin integrations, cross-plugin acknowledgements, advanced dashboards, split payments and additional providers.

## Environment

- WordPress with Etch Builder on GridPane-managed Ubuntu servers with PHP, Nginx, and MySQL or MariaDB.
- Keep runtime dependencies to a minimum. The plugin must run without Advanced Custom Fields (ACF), WooCommerce, a page builder, or a separate server service. Verify that the standard WordPress shortcode works on pages built with Etch.
- Use native WordPress APIs for configuration, administration, and scheduled reconciliation where appropriate. Use registered WordPress post meta for custom fields attached to posts or pages and the Settings API for site-wide plugin settings. Use a dedicated transaction table with database constraints for payment records and duplicate protection, subject to design approval.
- Microsoft 365 SharePoint is the booking system and payment register. Existing Power Automate workflows receive HTTP requests and automate invoice creation.
- See [AGENTS.md](AGENTS.md) for the Superpowers workflow and approval gates.
- See the [Developer Guide](docs/DEVELOPER.md) for the proposed module boundaries, payment flow, and handover record.
- All provider integrations are maintained within Onzite Payments. Redsys is the only provider in v1.

## Product requirements

Implement Onzite Payments from the approved design, current provider documentation, and native WordPress APIs. Use any Botón Pago Redsys review solely to understand reported failures and define regression tests. Follow the [implementation and release policy](AGENTS.md#implementation-policy) for PHP, JavaScript, WordPress standards, and pre-production vetting.

- A configurable shortcode form that displays the registered booking reference and EUR amount, and collects customer email and privacy and terms acknowledgement.
- Provider-hosted checkout and localized success, failure, and pending pages. Launch with editable frontend text in English, Swedish, and German, with English as the default. The plugin's WordPress administration interface is English-only, including its translation editor.
- A shared transaction store, server-side verification, webhook handling, customer and administrator notifications, restricted administration, transaction history, and CSV export.
- Separate sandbox and production configurations. The provider comparison below is background for future releases.

SharePoint registers a deposit and a balance as separate obligations. WordPress enforces the registered amount. Refund management is deferred.

## Preconfigured payment links and customer comments

- Today customers receive the payment link in an emailed invoice. A planned customer area on the new website will also show their invoices and payment links. The customer area itself remains under review.
- The SharePoint invoicing workflow generates the token and payment link. Power Automate sends the token and its payment details to WordPress in one authenticated REST request. WordPress stores the request and acknowledges registration. The invoicing workflow already has the token and can send its own link after successful registration.
- Future Suite integration can add a booking plugin entry point. The booking plugin will own reservations, confirmation and release.
- Use a shared checkout page selected in Onzite Payments settings when customer input is needed. The proposed Book or Pay integration hands the browser request and validated booking details to Onzite Payments, which owns the checkout redirect and reports the verified result to the booking plugin.
- Provide a documented server-side WordPress integration for other plugins to register requests and receive verified payment results. The calling plugin uses the result to update its own booking or purchase.
- Give each recorded payment a stable Onzite payment ID. Retain the provider's transaction identifiers and authorization code when available. Send these references with the verified result so the requesting plugin can store them against its booking or purchase.
- Require a registered payment request before checkout. The payment link supplies only an opaque token. WordPress looks up and enforces the stored reference, amount, and description. Use the same rule for SharePoint invoices and tee-time bookings.
- Treat the link as a bearer credential. A missing, invalid, revoked, or expired token blocks checkout. After confirmed payment, the same request cannot start another charge.
- SharePoint supplies the required expiry timestamp when Power Automate registers an invoice payment request. WordPress enforces that deadline for new checkout attempts. An earlier attempt can still be verified and recorded after expiry if the provider confirms payment.
- Provide a separate optional customer comment. Keep it as plain text in the WordPress payment record and include it in the verified successful-payment webhook JSON. Keep it out of provider requests, notifications, and CSV exports.

## Confirmed payment automation requirements

### Group invoice payments (deferred beyond v1)

The booking system owns the booking fee and final payment, including amounts, deadlines and when to issue each request. Splitting applies within one request. For a split-enabled invoice, SharePoint supplies one link per balance and a share count. Initially offer **Pay in full** or **Pay one share**. After a verified share, offer **Pay one share** or **Pay remaining balance** when available. Show each exact amount before checkout and **Paid in full** at zero. The first onsite booking release uses one payment for the entire booking.

### SharePoint and Power Automate

- Require a business reference, such as a booking ID or invoice reference, before starting checkout. Store it on the payment attempt and carry it into transaction history, CSV export, and the outgoing webhook. A deposit and balance may share a booking ID while retaining distinct payment IDs.
- Authorized staff select a deployment-allowlisted HTTPS destination. Deliver the event after the applicable provider verification rule has been satisfied and the payment committed.
- Deliver the event to Power Automate for SharePoint booking matching, payment registration and subsequent tax invoice creation. The flow acknowledges receipt with HTTP 200.
- The flow derives its booking ID from the caller’s opaque `reference`. Confirm the amount, payment date and optional comment mapping with a redacted sample before building the integration.
- Use the WordPress REST API for inbound provider callbacks and asynchronous plugin requests. A standard form POST remains an option for handing the customer off to hosted checkout.

## Frontend translations

- Authorized staff can define customer-facing plugin text per language in WordPress admin without changing code. Editable text includes form labels, instructions, buttons, acknowledgements, validation messages, and payment status messages.
- Ship complete bundled text in English, Swedish, and German. Allow authorized staff to add languages such as Spanish through the translation editor. Use the bundled text for missing overrides in launch languages and fall back to English when a language is unset or unsupported, or when an added language has no translation for a string.
- Carry the selected language from the payment form through checkout and the return page. Send the matching locale to the provider where supported. The provider controls the wording on its hosted page.
- In sandbox, verify that all three launch languages are usable without configuration, the frontend opens in English when no language is selected, editing a Swedish string changes the Swedish frontend only, and the plugin's admin screens stay in English under each WordPress user locale.

## Provider evaluation

| Candidate | Verified in published documentation | Open for evaluation |
| --- | --- | --- |
| Redsys | Hosted redirect, signed server notifications, sandbox, and checkout in all three launch languages and Spanish. [Redirect](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-tipos-de-integracion/desarrolladores-redireccion/) · [Signatures](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-operativa/firmar-una-operacion/) · [Sandbox](https://pagosonline.redsys.es/desarrolladores-inicio/integrate-con-nosotros/tarjetas-y-entornos-de-prueba/) · [Languages](https://pagosonline.redsys.es/) | Confirm with the acquiring bank whether independent transaction lookup is supported and enabled for the relevant terminals. Use the existing agreement as the commercial baseline. |
| PAYCOMET | Hosted form creation, signed notifications, and order lookup. [REST API](https://docs.paycomet.com/en/integracion/rest-docs) · [Notifications](https://docs.paycomet.com/en/inicio/seguimiento) | Confirm applicable terminal settings, sandbox access, and merchant terms. |
| Revolut Business | Hosted checkout URL, order lookup, and signed webhooks. [Merchant API](https://developer.revolut.com/docs/api/merchant) · [Onboarding](https://developer.revolut.com/docs/guides/merchant/get-started) | Confirm eligibility and conditions for a Spanish tour operator collecting advance payments. |

Compare written merchant terms for Spanish tour operators, advance holiday payments, effective fees for Swedish-issued cards, reserves and guarantees, settlement times, transaction limits, refunds, and chargebacks. Provider selection remains open.

## Proposed architecture and acceptance criteria

Organize the plugin into focused modules with clear interfaces. Keep provider-specific behavior inside adapters, and make payment logic testable independently of WordPress screens and provider responses. Maintain developer notes in the code and update the Developer Guide alongside changes to behavior or structure.

1. **Checkout.** WordPress validates inputs, applies rate limits, and records the payment attempt before handing the customer to hosted checkout. Convert amounts to integer cents and keep credentials server-side with the minimum provider permissions. Card details stay with the payment provider.
2. **Provider adapters.** Each adapter handles checkout initiation, notification authentication and its configured verification capabilities. Persist the provider, environment, merchant configuration and order reference for recovery.
3. **Verification.** Apply the [owner-approved Redsys exception](AGENTS.md#implementation-policy) to matched server notifications. Recover missing callbacks by terminal-supported lookup or audited portal reconciliation. Other providers retain independent verification. Browser returns and timers only report status or prompt reconciliation.
4. **Duplicate prevention.** A double submission cannot create a second checkout for the same attempt. Repeated delivery must reuse the event ID. The receiver deduplicates before posting a payment. Separate deposit and balance payments can share a booking reference.
5. **Operations and privacy.** Restrict transaction history and export to authorized staff, minimize personal data, and keep sandbox and production settings separate. Verify end-to-end status pages, notification delivery, and export in sandbox.
6. **Dependencies and builder compatibility.** Verify that the plugin activates and that the form, settings, translation editor, and sandbox payment flow work on a clean WordPress install without ACF, WooCommerce, or a page builder. Separately verify that the shortcode renders and the sandbox payment flow works on an Etch-built page.

## Release readiness

Use the [staging checklist](docs/STAGING-CHECKS.md) to record acceptance against the intended terminal and receiver. Keep simulations separate from genuine evidence.

Design is approved and implementation planning is complete. Production credentials, live payments and deployment each require explicit owner approval.
