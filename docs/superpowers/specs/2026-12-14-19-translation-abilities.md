# Checkout translation abilities

John approved five WordPress abilities for Novamira. Use native hooks and MCP discovery, no REST exposure or runtime dependency on Novamira or Portal. Require manage_options for every operation. This keeps the integration optional and avoids arbitrary option writes. Inter-plugin payment APIs stay unchanged.

Use the prefix `onzite-payments/` and object inputs. Language codes are two or three lowercase ASCII letters. Only existing checkout copy keys can be supplied. Keep legal sources, document content, payment records and configuration out of the results. English, Swedish and German stay installed.

| Operation | Input | Success result |
|---|---|---|
| list-languages | none | languages array with language, bundled, translated, total |
| get-translations | language | language, strings (effective map), missing (fallback key list), revision |
| validate-translations | language, strings | language, missing, revision for the current snapshot before saving |
| save-translations | language, strings, revision | language, missing, revision after saving |
| delete-language | language, revision, confirm equal to the language | language, deleted true |

Save applies a nonempty patch. An empty string clears one override. Use strict plain text, bounded values, existing Pay and acknowledgement token rules. Validation never writes. Return a WP_Error on invalid input or stale revision. Re-read before retrying. Protect other languages, the default language, document-linked languages and languages referenced by stored requests or attempts from deletion. Reject unsafe deletes on unavailable storage. Missing optional processor copy can inherit the generic acknowledgement. Avoid enumerating installation data or option contents. Human review of legal wording stays necessary.

Reporting is covered separately in the [follow-up reporting contract](2026-12-14-20-reporting-abilities.md).
