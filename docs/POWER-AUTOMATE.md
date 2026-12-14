# Power Automate · Onzite Payments

Use a test SharePoint site and synthetic payments. The walkthrough below starts with the 13 required Sandbox fields. The list and column names are suggestions. WordPress finishes delivery when the flow durably accepts an event. SharePoint then owns processing and recovery.

## Production contract for isolated testing

Use a separate test flow and list with the [14-field production schema](payment-verified.production.schema.json) and [synthetic example](payment-verified.production.example.json). In steps 2 and 3 require `environment = production` and a UUIDv4 `request_id`. Five additional fields remain optional. Keep the two flows, destination IDs, trigger URLs and random header secrets separate. Treat trigger URLs as secrets. Never send the synthetic example to a live flow.

When registering an invoice, save the returned `request_id` against the exact amount due before sending the payment link. Register the booking fee and final payment separately. Match incoming payments to that saved request in the same environment. Check the reference, currency and amount. Route an unknown, ambiguous or inconsistent match to Review without posting or invoicing. Two obligations can have identical references and amounts.

In a test list, exercise both obligations with different request, event, payment and order IDs. Deliver in reverse order and repeat each event. Expect two correctly matched payments and no duplicate postings. Reject a missing request ID and the opposite environment. Keep real delivery off until the tests below pass and John approves deployment.

### Recovery after a WordPress restore

Keep delivery paused and isolate outbound traffic until reconciliation finishes. A callback replay after a database rewind can create **new** payment and event IDs for a sale already in SharePoint. Compare the original registered obligation and merchant order against SharePoint and Redsys records for the same environment and terminal. If the order or obligation already has a posting with different IDs, hold the new item for staff review. Never create another payment or invoice automatically. Test this case with synthetic IDs before approval.

## 1. Prepare the inbox

Create a restricted list called **PaymentInbox**. Use **Title** for the event ID and enable **Enforce unique values** on it. Add **Payload** (multiple lines, plain text, append disabled) and **Status** (choice, default Pending, plus Processing, Complete and Review). Keep the original payload immutable. The unique column prevents two simultaneous deliveries from creating two work items. [Microsoft guidance on unique columns](https://support.microsoft.com/en-us/sharepoint/lists/data-and-lists/create-list-relationships-by-using-lookup-columns)

## 2. Receive the event

1. Create a test flow with **When an HTTP request is received**. Paste [the trigger schema](payment-verified.sandbox.schema.json) into **Request Body JSON Schema**. Use [the sample event](payment-verified.sandbox.example.json) as a POST body for testing. Send JSON over HTTPS.
2. Check the incoming `X-Onzite-Webhook-Secret` header against a protected, nonempty test secret before any list action. Reject missing or incorrect credentials with 401. Protect trigger and action inputs and outputs in run history. Use separate endpoints and secrets for Sandbox and Production. Never reuse a test secret. [Microsoft guidance on securing flow data](https://learn.microsoft.com/en-us/power-automate/guidance/coding-guidelines/use-secure-inputs-outputs-triggers)
3. Check all 13 required keys, version 1, type `payment.verified`, environment `sandbox`, EUR, integer cents from 1 through 99999999, UUIDv4 IDs, a 12-digit order string and a nonblank reference. Validate UTC calendar dates ending in `Z` for `verified_at` and any non-null `paid_at`. Reject invalid data with 400. Confirm that the trigger enforces the schema in your tenant or add explicit validation.
4. Use **Create item** with Title set to `triggerBody()?['event_id']`, Payload set to `string(triggerBody())`, and Status set to Pending. After a successful write, use **Response** with HTTP 200. Leave **Asynchronous response** off because it returns 202. [Microsoft response settings](https://learn.microsoft.com/power-automate/guidance/coding-guidelines/asychronous-flow-pattern)
5. Add a recovery branch using **Configure run after** for a failed or timed-out create. Look up the exact event ID. If the stored payload matches the retry, return 200 and leave processing status alone. If the same ID carries changed data, alert staff and return 409. If storage cannot be confirmed, return 503 so WordPress can retry. Compare stored JSON fields including nulls and the original comment. A matching booking reference alone is insufficient.

The sample uses only the required fields. The schema also describes six optional fields. Before saving, reject any fields outside the destination's configured allowlist. For the sample configuration, reject all six. If enabled, check `source` against the bound invoice source, `source_request_id` against the source key format, `request_id` and `attempt_id` as UUIDv4, `provider` as `redsys` and `provider_transaction_id` as text (including `""`) or null.

## 3. Process saved events

Use a separate scheduled flow with one run at a time and sequential processing. Pick up Pending items and flag stale Processing items for recovery. Set Processing before posting. Parse the saved Payload using the same schema. Keep a unique Onzite payment ID on the payment list and a unique originating event ID on the invoice record for this flow. On restart, reconcile existing records before resuming the missing step. Mark Complete only after both steps succeed. Route conflicts and unmatched bookings to Review.

| Input | SharePoint mapping |
|---|---|
| `reference` | Preserve the full value. Choose the booking lookup in the flow. Different payments may share a booking. |
| `amount_cents`, `currency` | Divide once by 100 for the EUR currency column. Name the Parse JSON action `Parse_payment` and use `div(body('Parse_payment')?['amount_cents'], 100.0)`. The sample becomes 1234.45. |
| `paid_at`, `verified_at` | Keep both keys. When `paid_at` is null, leave the payment date blank, retain the receipt and flag it for review before invoicing. Never substitute the required audit time `verified_at`. Neither timestamp accepts `""`. |
| `merchant_order`, `authorization_code` | Store as text so leading zeros survive. The authorization key is required and accepts text, `""` or null. Leave the column blank for either empty value and preserve the original JSON for duplicate checks. |
| `customer_comment` | Store on the internal payment record as plain text. An empty string is valid. Omit from the invoice. |
| `event_id`, `payment_id` | Preserve both IDs for duplicate checks and recovery. |
| `schema_version`, `type`, `environment` | Validate before accepting. Keep sandbox records isolated. |

## 4. Acceptance checks

- Send the sample twice concurrently and again after ignoring the first response. Expect one inbox row, one payment and one intended invoice. Each identical accepted delivery returns 200.
- Change the amount under the same event ID. Expect 409 and staff review. Test a storage outage before acceptance and expect a retryable failure.
- Interrupt processing after creating the payment and before invoicing. Resume from the saved item and verify one payment and one invoice.
- For fresh test IDs, check that one cent becomes 0.01 EUR and the sample becomes 1234.45 EUR. Try null payment time, null and empty authorization codes, a blank comment and a multiline Swedish comment. Confirm leading zeros and the payment-date review path.
- Reject a missing comment, a null comment, an empty payment timestamp, a missing payment timestamp key, a null verification time, out-of-range cents and fields outside the configured allowlist.
- Verify that missing or incorrect secrets and a production event cannot write to the sandbox list.

Before enabling real delivery, confirm mapping, recovery ownership and the [production authentication requirements](superpowers/specs/2026-12-07-payment-api-design.md#verification-events-and-sharepoint). Verify rotation with synthetic secrets, rejection of the old value and isolation in both directions. Inspect run history for disclosure on both successful and failed runs. Keep production disabled pending separate approval.
