# Standalone 1.0.0-rc1 security review · 14 December 2026

**Conditional go for isolated, synthetic Sandbox testing. Hold live use.** Three independent code reviews covered the working tree including the Task 17 corrections on top of `ecce819`. This is a local engineering review of controls and regression evidence. It does not certify the hosted site, real terminal, networks, receiver, bank configuration, or compliance.

## What was checked

| Area | Evidence and scope |
|---|---|
| Payment authority | [Notification](../src/Providers/Redsys/Notification.php) checks signed data with the selected terminal and environment, type, currency, amount, order and result. [Verification](../src/Payments/Verification.php) saves the receipt, evidence and events transactionally. Browser returns cannot settle an order. [AttemptService](../src/Checkout/AttemptService.php) uses request locks and submission generation. |
| Payer and administrator access | [REST controller](../src/Requests/RestController.php) restricts source and operations and checks Application Password identity. [Access](../src/Checkout/Access.php) and [ReturnStatus](../src/Checkout/ReturnStatus.php) separate payer authority from minimal status. Reviewed administrator capability and nonce checks, output handling, CSV and disclosure flows. Compare [WordPress REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/) and [nonce guidance](https://developer.wordpress.org/apis/security/nonces/). |
| Restore and operations | [Schema](../src/Storage/Schema.php) and [OrderRecovery](../src/Checkout/OrderRecovery.php) check independent order counters. Rehearsed damaged indexes, missing allocator history, invalid storage, late callbacks, duplicate delivery, pause and recovery. These checks do not prove the financial ledger is complete. |
| Delivery | [Worker](../src/Delivery/Worker.php) rechecks authorization, frozen event and lease before POST. [PowerAutomate](../src/Delivery/PowerAutomate.php) restricts target, transport and credentials. Only 200 completes delivery. [StaffEmail](../src/Notifications/StaffEmail.php) claims separately and excludes comments. [Simulation](QA-17c-flow.md) uses local doubles. |

## Findings and conditions

The following are open findings from code review. No exploitation or live payment was attempted. Use [the test guide](RC1-SANDBOX.md) for staging safeguards.

| Priority | Finding | Required resolution and proof |
|---|---|---|
| High | Callback and staff reconciliation read configured and saved final-unpaid evidence without both enforcing map types. Malformed configuration could authorize retry prematurely. | Leave evidence absent or empty. Before enabling automatic closure, require a shared strict validator for both maps and proof IDs. Test malformed values, missing proof and terminal-qualified closure in both paths. |
| High | Reactivation checks allocator tables but can recreate missing financial tables. Restored evidence may outlive its receipt or event. | Test only with a clean or independently reconciled database. Before live use, reject incomplete current-schema financial storage and check verified attempt, payment, evidence and event consistency. Rehearse missing tables and rows without recharging. |
| High | [Page routing](../src/Checkout/Page.php) can return early when the selected page is unavailable, skipping old-route protection. | Keep test routes published and isolated with no analytics or query logging. Preserve recognized paths and strip credentials on unavailable routes. Test renamed, unpublished and missing pages through WordPress and the edge. |
| Required before launch | [Documents](../src/Checkout/Documents.php) can omit missing default privacy information while Pay remains available. | Manually verify visible policy links in the test. Require working privacy information for fresh starts in all acknowledgement modes. Exercise stale forms, receipts and returns. |
| Required before launch | [Request replay](../src/Requests/RequestService.php) permits an English record to match an unsupported locale under legacy rules. This compatibility exception also affects recent records. | Keep locale unchanged on retries. Distinguish legacy records or explicitly document and approve the exception. Compare conflicting and identical replays. No change to amount or access was identified. |
| Required before live delivery | Different IDs in one environment can identify one workflow under different credentials. Local operations summaries do not establish independently monitored escalation. | Keep delivery isolated. Enforce unique receivers during provisioning or in code. Prove mapping, credential rotation and exactly-once financial effects in the real flow. Agree alert owner, backup, response timing and test a scheduler outage. |

The local test installer now suppresses WordPress welcome mail during initial setup. For RC testing, intercept all mail and exclude production credentials and destinations independently of the checkout lock. The private plugin header declares an [Update URI](https://developer.wordpress.org/plugins/plugin-basics/header-requirements/) to identify its source. It does not install a GitHub updater.

## Package verification

Artifact `dist/onzite-payments-1.0.0-rc1.zip` · SHA-256 `751abe698ebe9daed5fa7b857021906bce945b17bc1c7089c025fae3024d2bb1`.

The matching workspace passed 342 integration tests (5,015 assertions), 62 unit tests (560 assertions), lint for 85 PHP files, JavaScript syntax and diff checks. The listener failure test logs expected errors. The isolated local database shutdown warned about the passwordless test account.

Build from the reviewed working tree with PowerShell 7 using [Build-Standalone.ps1](../tools/Build-Standalone.ps1). Archive any existing build first. The ZIP contains one `onzite-payments/` folder, plugin bootstrap, PHP sources and five CSS/JS assets. No tests, configuration files, documentation, reference plugins or Git history are included.

All 48 extracted files matched their local counterparts by SHA-256. A fresh disposable WordPress 7.1.5 installation on PHP 8.5.13 and MariaDB 11.4.10 activated the extracted plugin and reactivated it with the original recovery sentinel intact. Verified schema 13, 13 InnoDB tables, both initial counters, Sandbox mode, locked production checkout, absent production delivery opt-in, shortcode and REST registration. The upload UI, target WordPress version, actual mobile devices, real Redsys authentication and Power Automate acceptance remain [open](STAGING-CHECKS.md).
