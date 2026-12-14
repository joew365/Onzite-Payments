# 15a · Optional staff payment confirmation

Approved scope in [Decisions](../../DECISIONS.md), Administrative email. Standalone v1 only.

Use a separate General form with manage_options, POST and a nonce bound to the current configuration generation. Accept one validated staff mailbox. Blank is off. A change discards outstanding notices and starts at the latest receipt visible at cutover. Saving the same address preserves progress. Keep the address out of public configuration and cron arguments.

One independent WP-Cron task reads committed receipts in primary key order with a shared locking read to wait for lower uncommitted inserts. The unique payment_id maps to exactly one immutable receipt sequence. No provider, event dispatch, delivery or verification changes. Limit each pass to ten notices and check a five-second budget between sends. Use a site-specific nonblocking database advisory lock across settings and dispatch. No financial row locks during mail. A busy settings save fails visibly. Assume a single primary, autocommit, InnoDB and session locks.

Persist the cursor before wp_mail. Record the last uncertain or failed payment for staff. Never retry an ambiguous handoff automatically. This favours duplicate suppression and bounded storage over guaranteed delivery. A crash can lose a notice. A successful handoff cannot prove inbox delivery. A restored cursor needs manual reconciliation before cron resumes. A transactional outbox would improve replay but couples verification to mail storage.

Plain text only. Mark sandbox in subject and body. Include reference, exact EUR amount, merchant order, available authorisation and UTC verification time. Omit payer fields and links. Review trusted mail plugins and reference content before enabling. No incident channel or customer mail.

## Review safeguards

Generic WordPress update_option writes cannot change the mailbox or progress, including equivalent option names. Compare ordinary ASCII names without a database call. For non-ASCII or control characters use the indexed option_name column to resolve collation equivalence against an existing row. Authoritative reads require the exact spelling even if an alias was inserted first. The protected save writes the canonical name. This protects the generic settings path while trusted PHP and database access remain privileged.

Scheduling is best effort. A rejected or throwing staff cron hook must leave a durable save effective and allow unrelated requests to continue. Retry scheduling on init and on saving the same mailbox. Warn administrators when the worker is missing or its schedule cannot be checked. On disable, persist the disabled state before clearing cron. A stale event retries cleanup under the same advisory lock and cannot send. Deactivation attempts cleanup without changing the saved preference.
