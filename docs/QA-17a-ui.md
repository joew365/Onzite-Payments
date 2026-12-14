# Task 17a · Checkout and admin usability

14 December 2026 · Standalone v1 · `ecce819a3e53de8d5a3a7a56028668fa538923b2`

**Local verdict — pass with findings.** No blocking layout, keyboard or fallback defect surfaced in the sampled paths. Prioritize input visibility and acknowledgement usability before sign-off. This review changes no implementation or design. The [staging checks](STAGING-CHECKS.md) remain open.

## Browser evidence

Windows headless Microsoft Edge (reported Edg/159.0.0.0), CSS viewports 320 × 568, 390 × 844 and 1440 × 900, scale factor 1, desktop engine at narrow widths. Each width covered 25 checkout renders and nine admin pages. All 102 measurements had document scroll width equal to client width. This measures page overflow only.

The isolated archive used WordPress 7.1.5, intercepted HTTP and mail, and a private MariaDB on 127.0.0.1 port 34987. PHP rendered synthetic views through `Page::render` in a minimal HTML shell and admin page hooks with WordPress header, footer and local assets. A synthetic local terms fragment exercised the standalone document renderer. Edge intercepted requests from a fresh profile and supplied local files or errors. No external site, gateway or tenant was used. The database and browser were stopped.

### Reproduction and observations

1. Render active, invalid with prefilled fields, pending, final unpaid with retry/abort, and receipt for each of en, sv, de, es and fr. Use a sandbox invoice for 123456 cents, override English email with “Contact email”, Swedish comment with “Meddelande” and Spanish comment with “Mensaje”. Leave French unconfigured. Active, invalid and receipt views showed €1,234.56, 1 234,56 € and 1.234,56 € for EN, SV and DE. Receipts labelled verification in UTC. The invalid fixtures showed 8 / 500 for “Restored”. All five French views matched English visible text and used `lang=en`. Spanish retained `lang=es` with “Mensaje (optional)” and “Contact email (required)”. Swedish and German retained their bundled email labels.
2. At 320 × 568 on German checkout, Tab to email and comment, enter synthetic values including ÄÖ, Tab to required acceptance and press Space. Pay changed from disabled to enabled. Tab to terms, Enter to open, then Tab from Schließen to the frame's print button. Escape inside the frame closed the dialog and returned focus to terms. Tab reached cancellation and then Pay. Both field values remained and the counter read 2 / 500. On Swedish final unpaid, two Tabs reached the two action buttons. With scripts disabled on Swedish checkout the local link retained a new-tab target, Pay remained enabled and the empty form failed native validity. No navigation or submission was tested in that check.
3. Open History, General, Legal & Information, Redsys, Payment delivery, Translations (es), Cases, Health and Order recovery. Plugin headings were English in the English WordPress fixture. At 320, focus Language code and Tab through Edit language to Paid. All 49 translation inputs resolved a description ID. The email default showed the edited English value. Production activation was blocked in the fixture.
4. At 320, start immediately before each scrollable table and Tab once. History and Payment delivery focused their scroll containers (920 px content in 283 px). Cases focused its first order link (569 px table content in 281 px). Four Right arrows moved each region by 160 px. At 390 these regions also scrolled internally. At 1440 none needed horizontal scrolling.

Ignored local evidence under `.test-runtime/task-17a/` includes the renderer scripts, `qa.mjs`, `extra.mjs`, `results.txt`, `extra.txt`, `verify.mjs` and 38 PNGs under `screens/`. See particularly `active-de320.png`, `dialog.png`, `cases320.png` and `cases-arrow.png`. The assertions in `node verify.mjs` check the saved matrix, fallback, amounts and restored counters. Keyboard observations come from the separate event traces. Keep synthetic admin HTML and the disposable database local.

## Prioritized findings

| Priority | Observed in Edge | Recommendation for owner review |
|---|---|---|
| Medium | Empty Swedish email at 320 used RGB 189/198/191 on white, approximately 1.75 to 1. German hints were also faint. Labels remained readable. | Revisit the [planned low-contrast placeholder](superpowers/plans/2026-12-08-payment-api-v1.md) and field outline together. Darker hints would improve legibility while retaining persistent labels. |
| Medium | Required acceptance measured 18 × 18 CSS px. Its wording names it through ARIA but has no native label association. Keyboard Space worked. | Enlarge the clickable area and keep document links independent so reading terms cannot change consent. Verify with touch on real devices. |
| Low | Spanish fallback produced mixed-language labels under one Spanish language attribute. The requested English inheritance worked. | Review completeness before enabling another language. Check spoken pronunciation of inherited text with assistive technology. |

## Static review only

- [Page.php](../src/Checkout/Page.php#L278) renders a general alert without identifying the invalid control. The visible counter is hidden from assistive technology. Consider field-specific error associations and an accessible character limit. A synthetic invalid view cannot establish announcement or focus after a real POST.
- [Disclosure.php](../src/Checkout/Disclosure.php#L52) separates checkbox wording from link activation. [Checkout CSS](../assets/checkout.css#L171) sets a minimum height on the surrounding grid while sizing the input separately. This explains the measured target.
- [Texts.php](../src/Checkout/Texts.php#L166) resolves missing launch strings from bundled copy and custom languages from effective English. [Settings.php](../src/Admin/Settings.php#L37) removes blank overrides and requires one amount token for Pay. [RequestTerms.php](../src/Requests/RequestTerms.php) normalizes regional tags upstream. These save and registration paths were not exercised in the browser.

## Remaining qualification

Repeat on plain WordPress and Etch with real shortcode routing, Swedish and German WordPress locales, actual merchant documents, native mobile browsers, touch, zoom and screen readers. Check full printing, no-script navigation, validation and saved translations after POST, pending updates, actual retry and return, and authorized admin actions including confirmation focus when available. No provider, payment, delivery, production or accessibility conformance sign-off. Combined suites remain with the integration owner.
