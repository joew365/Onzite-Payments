# Staff email implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** Send optional asynchronous verified payment confirmations to one administrator.

**Architecture:** A private site option holds configuration and progress. A dedicated cron hook polls immutable receipts.

**Tech Stack:** WordPress, PHP 8.5, mysqli, InnoDB, PHPUnit.

**Spec:** [15a](../specs/2026-12-14-15a-staff-email.md)

## Global constraints

Critical. Assigned inline implementation, no commits or delegation. Private snapshot on loopback 34982 only with intercepted mail. PM owns combined suites and independent review.

## Review focus

Wrong authority or stale form, recipient rotation, duplicate callbacks, out-of-order commits and ambiguous handoffs.

### Task 1 · Protect the setting

- [x] Add tests/Integration/StaffEmailTest.php for blank, invalid, unauthorised and stale submissions. Run PHPUnit --filter StaffEmailTest and observe missing form.
- [x] Add src/Notifications/StaffEmail.php with hooks(string $plugin), render() and save(array $post) returning bool. Wire onzite-payments.php and src/Admin/GeneralSettings.php. Confirm protected settings tests pass.

### Task 2 · Deliver independently

- [x] Extend the same test for signed synthetic sales, duplicate notifications, change boundaries, failed mail and blocked sequence. Observe missing mail.
- [x] Add StaffEmail::dispatch() and cron lifecycle in the same class. Use the same lock as save. Check the focused suite, PHP lint and diff. Shut down the private server.
- [ ] Hand off for combined checks, independent security review and later controlled staging checks with a mail sink.

## Worker evidence · 14 December 2026

The form test first failed on the missing nonce. The worker tests then failed on zero messages. Further red checks reproduced stale re-enabling, an enclosing transaction, generic option retargeting and an unsettled tail at cutover. The final private run of StaffEmailTest, GeneralSettingsTest and SuiteNamingTest passed 18 tests with 246 assertions. This included an uncommitted lower insert followed by a committed higher sale, rollback, competing session and bounded backlog. Mail was intercepted and PHP mail disabled. PHP lint passed for all four PHP files. The tracked diff passed whitespace checks.

The private unit snapshot initially lacked both sandbox JSON fixtures in docs, causing 14 errors in PowerAutomateTest and SharePointContractTest. Adding the unchanged fixtures yielded 53 tests and 398 assertions passing. The private MariaDB server on 34982 was stopped. No shared database, gateway or real mail was used.

PM to run the combined suites and independent review. Qualify cron, mail filters, advisory locks, transaction isolation guard and recipient rotation on the target database with a controlled mail sink before enabling. The five-second budget cannot interrupt an individual blocking query or mail call.

### Task 3 · Independent review follow-up

- [x] Reproduce recipient replacement and cursor rewind in StaffEmailTest using uppercase, mixed-case padded and accented keys. All three redirected two messages before the fix. MariaDB confirmed utf8mb4_unicode_520_ci equates case, trailing spaces and accents. WordPress trims padding before update.
- [x] Protect generic updates in StaffEmail.php and require exact keys on authoritative reads. The three alias cases plus canonical update passed 4 tests and 26 assertions. EXPLAIN confirmed a single indexed lookup for equivalent Unicode spellings.
- [x] Reproduce a missing warning, false save failures, stale scheduling and an exception escaping init. Guard scheduling, inspection and cleanup independently. Rejection, exception, recovery and signed synthetic callback checks passed 5 tests and 55 assertions.
- [x] Rerun StaffEmailTest, GeneralSettingsTest and SuiteNamingTest against the same isolated 15a snapshot. Passed 26 tests and 322 assertions. Intercepted mail only, PHP mail disabled. Stopped the private MariaDB server and checked port 34982 was no longer listening. Combined revision and target-site verification remain with the PM.
