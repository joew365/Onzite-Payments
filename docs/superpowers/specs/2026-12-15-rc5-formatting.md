# RC5 checkout display preferences

The owner approved per-language amount and date settings in WordPress and Novamira. Use independent named presets instead of editable PHP patterns. Keep EUR cents authoritative, expiry in the site timezone, verified UTC evidence unchanged and production disabled. No payment workflow or schema changes.

Store optional flat keys `amount_format` and `date_format` in the existing language row, using the existing administrator permission, validation and revision-controlled save. Preserve translation counts and copy. No new endpoint. An optional `formats` object accompanies or replaces `strings` on validate/save. Read effective formats with get-translations. Omission preserves, empty value resets. Reject unknown keys and values. Same-language concurrent changes conflict.

Amount presets en, sv and de retain their existing behaviour. es uses dot grouping and decimal comma with a nonbreaking space before the euro symbol. Date presets en, sv, de retain existing expiry formats. es uses day/month/year. Use each recognized language's own defaults and en for other languages, independent of overrides in English. A preset changes presentation only.

## Verification plan

1. Cover formatting and page output, translation API validation and admin saves with regression tests before implementation.
2. Implement the shared preset resolver, admin controls and Novamira schema. Check existing Spanish records with no explicit formats and text-only patches.
3. Review the combined diff independently, run both suites and verify the sandbox archive. Recheck a Spanish link and admin readback on staging after owner installation. Roll back using RC4 and preserve the options backup.
