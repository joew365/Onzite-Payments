# Read-only reporting through Novamira

Follow-up to the translation abilities. Provide three administrator-only aggregate reports. Use the same onzite-payments namespace, WordPress abilities category, MCP metadata and permission checks as translations. No REST routes, settings changes, raw evidence, identifiers, payment links, transaction lists, remote queries or email. Keep inter-plugin calls on the approved PHP contracts.

Every input requires environment (sandbox or production). Echo it in every result. Reject missing or unknown values, extra input, unavailable storage and requests without manage_options. Use native typed output schemas. Counts are integers. No partial totals or fake zeros on database failure.

* daily-summary requires date (real YYYY-MM-DD in UTC). Report the UTC verification day with field verified_date_utc and totals as a list of currency, payment_count, gross_cents. Join each committed receipt to its own attempt exactly once. Include distinct verified excess sales. Never infer payment time, subtract observed refunds, count attempts as receipts or read delivery status as a sale. Empty list for an empty day. Use an inclusive start and exclusive next midnight.
* payment-exceptions returns overdue_minutes, overdue, review, excess_sale from the current health snapshot. Categories overlap and are not additive. Review indicates evidence, not a confirmed dispute.
* delivery-status returns queued, failed, blocked, configuration and delivery_backlog for SharePoint from the same health logic. Queued includes blocked. Configuration counts unresolved delivery errors. This cannot prove a downstream booking was updated.

Prefer the existing health snapshot to independent interpretations of operational states. Expose only selected counts. Never schedule a scan, reconcile a payment, queue a delivery or send a notification while reading a report.
