# Onzite Payments in Novamira

These are optional WordPress abilities. Use a WordPress account with `manage_options` and check which abilities are enabled for that connection. Discover them under `onzite-payments/`. No separate Payments REST route, MCP server or Portal installation is required. A site without a compatible Abilities API keeps its normal admin screens.

## Translate checkout

Start with a request like this one.

> Read the Swedish checkout strings and draft Norwegian Bokmål (nb). Preserve placeholders exactly. Show me the missing keys and any changes to the acceptance wording before saving. Leave the legal documents alone.

1. Use `list-languages` to see coverage. Use `get-translations` with `{"language":"sv"}` to read the effective source. For an existing target, read its strings before changing anything.
2. Send the proposed target patch to `validate-translations`. Supply a lowercase two- or three-letter language code. Use plain text. Keep exactly one `{amount}` in Pay. Preserve legal link placeholders and have the wording reviewed. Validation does not publish changes.

   ```json
   {
     "language": "nb",
     "strings": {
       "pay": "Betal {amount}",
       "retry": "Prøv igjen",
       "abort": "Avbryt"
     }
   }
   ```

3. Check `missing` before publishing. This short example intentionally leaves translations missing. Custom languages inherit English copy. Empty strings clear individual overrides. Omitted keys remain untouched.
4. To publish, call `save-translations` with the same patch plus the target `revision` returned by validation. A saved language can affect existing payment links. If another edit has changed the revision, re-read and compare before validating again. Read back the target and check the checkout in a browser.
5. To remove an unused custom language, first read its latest revision. Pass `language`, that `revision` and `confirm` equal to the exact language code to `delete-language`. Never delete a language simply to replace its translations.

Checkout copy does not translate legal documents or change the Redsys hosted page. Review **Settings → Onzite Payments → Legal & Information** separately. The current handoff requests Swedish, German or Spanish for sv, de or es and English for other codes.

## Choose checkout formats (RC5)

In **Settings → Onzite Payments → Translations**, choose a language, then select **Amount format** and **Date format**. The language default works for existing Spanish translations without re-saving. These settings apply to both environments and affect existing links. The expiry uses the WordPress timezone. The receipt verification timestamp stays in UTC.

| Preset | EUR example | Expiry example |
|---|---|---|
| `en` | €1,234.56 | 15 Dec 2026, 14:30 CET |
| `sv` | 1 234,56 € | 2026-12-15 14:30 CET |
| `de` | 1.234,56 € | 15.12.2026 14:30 CET |
| `es` | 1.234,56 € | 15/12/2026 14:30 CET |

`get-translations` returns the effective `formats` alongside `strings`. The two settings do not count as translations. Languages without a preset default to `en`. Use the same validate, save with revision, and readback sequence as for text. For example, validate this standalone format patch for an installed language.

```json
{
  "language": "es",
  "formats": { "amount_format": "es", "date_format": "sv" }
}
```

Send at least one nonempty map. A single patch may contain both `strings` and `formats`. Omit a setting to preserve it or send `""` to restore the language default. To avoid creating an untranslated language, send the initial copy together with its preferences. Re-read after a conflict. A format selection never changes EUR cents, the payment deadline or the gateway language.

## Read operational reports

Always supply `environment` as `sandbox` or `production`. Reports contain aggregate figures only. The examples below use Sandbox.

| Ability | Input | Interpretation |
|---|---|---|
| `daily-summary` | `{"environment":"sandbox","date":"2026-12-14"}` | Gross receipts verified on that UTC date, grouped by currency. Divide EUR cents by 100 for display. A delayed verification can fall on a different day from the payment. This is not a settlement or net refund report. |
| `payment-exceptions` | `{"environment":"sandbox"}` | Pending attempts past the review threshold, attempts flagged for review and excess sales. Counts can overlap. Use payment history for the investigation. |
| `delivery-status` | `{"environment":"sandbox"}` | Current SharePoint queue and failure counts. Blocked deliveries are included in queued. A zero queue does not prove that SharePoint recorded each payment. |

These reports cannot charge, retry or refund a payment, change payment evidence, resend a delivery or send mail. They do not monitor the site in the background.
