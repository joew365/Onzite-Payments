# Contributing to Onzite Payments

**First release.** Replace Botón de Pago at playagolf.se/betala without disrupting invoice links, verified payments or invoicing. Production is disabled in this build. Existing live processing stays in service. No Portal, Golf, WooCommerce or page builder is required to run the plugin.

## Pick up a task

For owner checkpoints and restoring a local copy, see [local Git commands](LOCAL-GIT.md).

1. Read [repository rules](../AGENTS.md), the [release scope](superpowers/plans/2026-12-08-payment-api-v1.md#standalone-v1-release-scope) and [decision register](DECISIONS.md). Run `git status --short --branch` and `git log -3 --oneline`. Preserve other work.
2. Read the relevant part of [API v1](superpowers/specs/2026-12-07-payment-api-design.md) and [checkout and mode design](superpowers/specs/2026-12-13-checkout-documents-and-redsys-mode.md). For deployed names use [Suite naming](SUITE-NAMING.md). Older proposals and dated test notes describe their own snapshots. Escalate a conflict involving money, authority or disclosure before changing behaviour.
3. Pick one bounded change. Identify the owning files and test one observable failure first. Keep unrelated changes separate. Review the diff, run both suites and record any checks that still need a real site or receiver.
4. Update contract text, nearby comments and [Developer Guide](DEVELOPER.md) with the change. Record the decision, reason, affected files, tests and results, open risks and next step. Use synthetic examples only. Never copy credentials, tokens, signed URLs, raw callbacks or customer records into Git or logs.

## Trace a payment

Start at [onzite-payments.php](../onzite-payments.php) for loaded modules, hooks and activation. [Schema.php](../src/Storage/Schema.php) owns tables and upgrade gates. The configured WordPress prefix precedes `onz_payments_`. Use the payment reference for people and the stable identifiers below for joins and retries.

| Question | Entry points under `src/` | Test to start with |
|---|---|---|
| What can Novamira do? | [Operator guide](NOVAMIRA.md), `Admin/TranslationAbilities.php`, `Admin/TranslationService.php`, `Admin/ReportAbilities.php` | `AbilityBoundaryTest`, `TranslationWorkflowTest`, `ReportAbilitiesTest` |
| Who supplied the amount? | `Requests/RestController.php` → `RequestTerms.php` → `RequestService.php`. The invoice flow registers integer EUR cents. An identical source key and terms recover the original registration. | `RequestsTest`, `RequestAccessTest` |
| Who may pay? | `Checkout/Page.php` renders `[onz_payments]`. `Access.php` scopes the payer. `ReturnStatus.php` handles status-only returns. `Documents.php`, `Texts.php`, `Formats.php` and `assets/checkout.*` own presentation. | `CheckoutAccessTest`, `CheckoutSessionIsolationTest`, `CheckoutDisclosureTest`, `DocumentsTest` |
| What stops a second charge? | `Checkout/AttemptService.php` serializes claims. `OrderRecovery.php` and `Providers/Redsys/Mode.php` guard allocation. `Providers/Redsys/Checkout.php` signs one committed handoff. | `CheckoutAttemptTest`, `OrderRecoveryTest`, `RedsysModeTest` |
| What proves a sale? | `Providers/Redsys/Notification.php` authenticates against the stored attempt. `Payments/Verification.php` commits evidence, receipt and eligible event work. Staff decisions enter through `Payments/Reconciliation.php`. | `VerificationTest`, `LateCallbackIsolationTest`, `ReconciliationTest` |
| Paid but missing in SharePoint? | Check `Delivery/Outbox.php`, `SharePointConfig.php`, `Worker.php`, `PowerAutomate.php` and `RetryPolicy.php`. Inspect the stored environment, request ID, event ID, original destination and delivery state before replay. See [flow instructions](POWER-AUTOMATE.md). | `SharePointContractTest`, `DeliveryTest`, `DeliveryWorkerTest`, `DeliveryReplayTest` |
| Where is the staff email? | `Notifications/StaffEmail.php` reads committed receipts under a separate cron job. Check General settings, scheduling and any failed handoff. | `StaffEmailTest` |
| Who handles an incident? | `Admin/History.php`, `PaymentCases.php`, `DeliveryRecovery.php` and `OrderRecoveryPage.php` expose staff actions. `Operations/Monitor.php`, `Health.php` and `Commands.php` report worker and queue health. | `OperationsTest`, `CommandsTest`, `HistoryCsvTest` |
| Where do installed plugins connect? | `api.php` exposes the PHP contract. `Payments/LocalActions.php` dispatches separately from invoice delivery. Explicit booking acknowledgements remain future work. | `RequestAccessTest`, `VerificationTest` |

**Example.** A deposit and balance may share a booking reference. Each has a different `source_request_id` and Payments `request_id`. An attempt has its own `attempt_id` and Redsys `merchant_order`. A verified receipt has a `payment_id`. Replaying delivery reuses its `event_id` and frozen payload. Never initiate another charge to repair delivery.

## Local checks from a fresh checkout

The ignored `.test-runtime/` directory is local tooling. The recorded baseline used PHP 8.5.13, PHPUnit 12.5.48, WordPress 7.1.5 and MariaDB 11.4.10. Use patched versions compatible with [project policy](../AGENTS.md). Confirm PHP has mysqli, OpenSSL, mbstring and PHPUnit's XML extensions. Node is used for JavaScript syntax checks.

1. Place PHP at `.test-runtime/php/php.exe` and the PHPUnit PHAR at `.test-runtime/phpunit.phar`, or substitute your local executables. Unit tests need no WordPress site.
2. For integration tests unpack a clean WordPress distribution under `.test-runtime/wp/wordpress` or set `ONZITE_TEST_WP` to the distribution root. No site credentials or production copy are needed.
3. Start an isolated disposable MariaDB instance bound to `127.0.0.1:34973`. Create an empty database named `onzite_registration_test`. Set `ONZITE_TEST_DB_USER` and `ONZITE_TEST_DB_PASSWORD` in your local session for a test-only account with full rights to that database. [Bootstrap](../tests/bootstrap.php) installs fixtures and tests modify and drop tables. Never share this database between concurrent runs. The verification concurrency test also pins this port.
4. Run from the repository root in PowerShell. Stop on any nonzero exit. Shut down the disposable instance after testing.

```powershell
& .test-runtime/php/php.exe .test-runtime/phpunit.phar --no-configuration tests/Unit
& .test-runtime/php/php.exe .test-runtime/phpunit.phar --filter 'CheckoutReturnTest|LateCallbackIsolationTest'
& .test-runtime/php/php.exe .test-runtime/phpunit.phar
foreach ($file in @(Get-ChildItem src,tests -Recurse -Filter *.php) + @(Get-Item onzite-payments.php)) {
    & .test-runtime/php/php.exe -l $file.FullName
    if ($LASTEXITCODE) { throw $file.FullName }
}
foreach ($file in Get-ChildItem assets -Filter *.js) {
    node --check $file.FullName
    if ($LASTEXITCODE) { throw $file.FullName }
}
git diff --check
```

Default PHPUnit runs integration tests only. A passing local run cannot establish gateway behaviour, browser privacy, cron cadence or Power Automate acceptance. Keep [staging checks](STAGING-CHECKS.md) separate. Before a Redsys retry, confirm staging availability with the Portal and Golf teams and check whether Payments needs reactivation. Production credentials, live payments and deployment each require explicit owner approval.
