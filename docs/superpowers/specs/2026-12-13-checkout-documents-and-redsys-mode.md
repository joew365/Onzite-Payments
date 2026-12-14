# Checkout documents and Redsys mode

13 December 2026 · Task 11d · Supplement to [v1 Revision 2](2026-12-07-payment-api-design.md). The owner requested both changes together. Review the mode semantics below before implementing the extension to live routing.

## Redsys

Default new installations and upgrades to Sandbox. Provide editable Sandbox and Production settings with separate options, allowlists, nonces and validation. Keep credentials and key IDs in protected deployment configuration. List only approved merchant and terminal pairs, their reserved prefixes, omit or C and the confirmed IANA timezone. Put confirmation before Save. Leave unknown timezones blank. Never copy a selection between environments.

Show the active checkout mode prominently. Viewing or saving production settings cannot switch mode. Require a deliberate administrator action and accessible confirmation dialog identifying the site, merchant, terminal and prefix. Warn that customers can be charged real money. Cancel and Escape leave mode unchanged. Recheck manage_options, POST, nonce, schema, current selection and mode revision on the server. Bind the confirmation to those exact details and invalidate stale confirmations. Audit actor, UTC time, previous and new mode and public terminal identity. Require fresh confirmation for a changed active production selection. Provide a clear return to Sandbox.

The mode controls new Redsys starts only. Source credentials still determine request environment. Never move an invoice between environments or fall back to another terminal. Refuse mismatched starts and stale forms, including after a switch back. Serialize the final mode check with order allocation and mode changes. Preserve existing pending attempts, statuses, receipts and callbacks across switches. Verify both environments using the stored attempt, pinned credentials and exact v1 match rules. Under the [15b decision](../../DECISIONS.md), keep the internal attempt sequence global and allocate external orders independently by environment. Isolate recovery approval and portal evidence by environment. Switching back cannot cancel an order already handed to the bank.

Use the [official Redsys redirect endpoints](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-operativa/autorizacion/). Production becomes selectable without a code change when valid deployment configuration exists. Do not use production credentials, deploy, initiate real transactions or turn on production webhooks during development. The active mode does not change SharePoint delivery. Its current worker is sandbox-only. Document this prominently and require a separate production delivery or reconciliation plan before launch.

## Documents

General retains checkout page, default language, legal name, address, Tax ID / VAT (tax_id), support email and phone. Add optional licence or registration number. Use those fields for a localized merchant footer, including a company link, and preserve receipt identity. Move document editing to Legal & Information. Keep old policy and privacy URLs and versions usable during transition, including when saving unrelated settings.

Configure per checkout language. Terms and conditions covers payment, cancellation and refunds. Allow General information to be selected alongside the terms. Keep privacy separate with the native WordPress default and an override. Include About the company and optional Additional information. Use Translations for labels and acknowledgement copy. Allow a published, public, password-free post, page or public custom post selected by type and title, or an external HTTPS link. Provide preview and edit links to the current documents. Missing required terms or selected contractual content must block new attempts at display and submission. A broken selection must never silently change terms.

Use safe static Gutenberg content only, with headings, paragraphs, lists, tables, links, emphasis and safe images. Reject unsupported content that could silently omit terms. Avoid dynamic callbacks, form markup, scripts, trackers, shortcodes and builder templates. Use native accessible dialogs, a standalone view of the current document, and native browser Print / Save as PDF for the full selected document alone. Preserve the form and focus. Keep working links without JavaScript. External documents open separately. No PDF converter, page builder dependency or external service.

The booking confirmation process owns the applicable contract and its history across deposits and balances. Payments displays current documents and retains checkout evidence. This requires no document library or changes to registration payloads.

## Checkout acceptance

In Legal & Information, let administrators set the acceptance checkbox per payment processor, starting with Redsys. Offer Required (default on install and upgrade), Optional and Hidden. Keep the existing wording editable by language through Translations, with a preview for the selected processor. Support processor-specific wording with the existing translation as the default. Keep the privacy notice and required document links available in every mode. Changing the checkbox affects only checkout acknowledgement. It cannot change the separate administrator confirmation for activating Production.

Require manage_options and a valid nonce to save. Validate the mode against the three choices. Resolve the processor and rule on the server. Render visible checkboxes unchecked on a fresh checkout. Required blocks Pay until checked, Optional accepts either choice, and Hidden omits the control and ignores submitted checkbox values. Enforce the rule on the server even without JavaScript. Bind processor, mode, language, displayed wording, document links and local content digests to the submission key. On change, redisplay current information and clear any prior check before a fresh attempt. Preserve spent-key replay and existing attempts.

Record the effective rule, processor, language, displayed wording and links, UTC submission time and actual response (accepted, unchecked or not shown) on the attempt. A retry may restore a checked box only for the same payer with identical information and prior affirmative acceptance. Historical records retain the evidence originally captured.

## Checkout and admin presentation

Show an amber, high-contrast top bar across WordPress admin for payment administrators while Sandbox is active. Label it “Onzite Payments · SANDBOX · Test payments only”. Use the active mode even when viewing the other environment's settings. Keep the current mode explicit on Payments screens. Mark sandbox checkout and receipts using their own environment, including late returns after a switch. Check mobile layout, keyboard access and admin toolbar offsets.

Add a configurable company website to the merchant footer. Let administrators translate the Pay button using an {amount} placeholder for the server-calculated localized total and currency. Preserve entered form values through validation errors and dialog use.

Offer {terms}, {cancellation_policy}, {privacy}, {general_info}, {company} and {additional_info} in the acceptance editor. Provide insertion at the cursor, a live preview, translated link labels and a warning for missing selections. Terms, cancellation and privacy links default to visible. General information, company and additional information are optional. Multiple labels may use the same document. Preserve required disclosures when the checkbox is hidden or the text omits a link.

Render only recognized placeholders as safe links. Escape other text and reject unknown tokens on save. Opening a document must never toggle the checkbox or submit checkout. Keep privacy informational. Bind the rendered wording, labels and destinations to acknowledgement evidence.

## Checkout form recovery

Use browser autofill for email. Keep unsent input on the checkout page without plugin-managed draft storage. Leaving the page may require re-entering the comment. After a confirmed failure, Try again restores the submitted email and comment from the existing attempt only for the same authorized payer session.

## Verification

Use synthetic terminals, isolated WordPress and intercepted outbound HTTP. Exercise activation, cancellation, stale confirmations, account permission changes, mode switches with pending orders, signed late and duplicate callbacks, recovery, multilingual settings, historical evidence, unsafe content, invalidated forms, keyboard navigation and multi-page print. Keep provider sandbox qualification, independent security review and explicit production approvals in force.
