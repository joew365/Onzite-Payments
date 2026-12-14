# Same-link recovery for standalone checkout

## Admin history

Keep the attempt state visible alongside a separate Redsys result column and filter. Include the same result in the filtered CSV. Use the matched sale response, including leading zeros, when available. Show cancellation (9915), timeout (9142), approval and known declines separately. Unknown codes must remain neutral. A receipt takes precedence over subsequent failure reports. Never reuse a different receipt's response.

For pending orders without a result show Awaiting response until the existing environment overdue threshold (default 15 minutes), then Incomplete. This says nothing about abandonment or permission to pay again. Preserve review warnings and avoid showing unrelated operations as sale results.

## Checkout

The original authorized invoice link must work in a new browser while eligible. A confirmed whole-order failure offers Try again and Abort. Try again opens the form. Only a fresh Pay can reserve a new order. Abort leaves the link usable. A verified sale takes precedence. Expiry, revocation, amount checks, acknowledgement and duplicate protection still apply.

Keep the v1 proof requirement for callbacks and audited portal checks. A failure code must be qualified for this terminal both when starting and when resolving the attempt. Reject malformed proof maps and conflicting authorizations. Do not infer finality from a browser return, authentication cancellation, silence, age or a subsequent settings change.

While unresolved, explain how to check again or reach staff without starting another payment. Give staff a way to distinguish reported cancellations and timeouts from missing evidence. Keep return-only status minimal. No new financial states, storage, scheduled releases or provider settings.
