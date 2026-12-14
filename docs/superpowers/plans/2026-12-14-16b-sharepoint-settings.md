# Task 16b SharePoint settings implementation plan

> **For agentic workers:** Use superpowers:executing-plans inline. PM owns combined suites and independent review. No further delegation or commits.

**Goal** Allow staff to configure one delivery environment safely while Production sending remains locked by default.

**Architecture** WordPress settings groups isolate writes. SharePointConfig applies the chosen option and checks the live row. Outbox and PowerAutomate remain the source of binding and transport rules.

**Tech stack** PHP, WordPress Settings API, mysqli, PHPUnit, disposable MariaDB on 127.0.0.1 port 34985.

**Spec** [16b design](../specs/2026-12-14-16b-sharepoint-settings.md)

## Global constraints

Use only a private snapshot with synthetic fixtures, intercepted mail and HTTP and simulated DNS. Keep the enabling constant out of runtime. No external calls, live credentials, staging or deployment.

## Review focus

Check cached options after a concurrent database change, missing modules, cross-environment forms, stale gate permissions and protected values in rendered output.

### Task 1 · Selection

- [x] In `tests/Integration/SharePointSettingsTest.php` exercise simultaneous overrides, corrupt or missing bindings, stale rows and an unknown environment. Expect the original sandbox-only implementation to ignore Production.
- [x] Update `src/Delivery/SharePointConfig.php`. Provide `selection_is_current(mysqli $db, array $module, string $environment = 'sandbox'): bool`. Map only the two known options and use the exact environment in target and Outbox checks.
- [x] Run `php.exe phpunit.phar tests/Integration/SharePointSettingsTest.php` in the snapshot. Confirm the new selection checks and sandbox regressions pass.

### Task 2 · Save and render

- [x] Extend the same test file with locked and isolated synthetic unlocked cases. Expect a missing Production form and acceptance of invalid writes before implementation.
- [x] Update `src/Admin/Settings.php` and `src/Admin/SharePointSettings.php` for environment-specific forms and protected saves. Use `PowerAutomate::route_allowed(string $environment, string $destination, array $config): bool` on enabling. Exercise permission, nonce, field, target, DNS and gate failures, pause and emergency Off.
- [x] Repeat focused PHPUnit with real local Task 16a code, lint all owned PHP, review the diff, stop the private DB and report pending combined checks to PM.

## Local evidence · 14 December

The original implementation failed both selection cases, then passed all 11 tests. Four new form and authorization cases failed before the settings changes. Additional regressions reproduced misleading gate notices with missing or mixed destinations and an in-request mutation when a deployment filter returned nested PHP references. The implementation now copies each affected level by value.

The initial focused run passed 15 tests and 196 assertions on PHP 8.5.13. All four PHP files matched the snapshot, passed lint and passed the scoped diff check. The private snapshot redirected test port references to 34985, intercepted WordPress mail and HTTP before fixture installation and used the test class's DNS and URL validation doubles. No temporary route or binding stub was needed. Verified MariaDB shutdown.

### Independent review follow-up

- [x] Reproduce a null delivery error destination from a corrupt option. Preserve the valid opaque ID while keeping the state invalid. Verify a different receiver gets no recovery action and the original receiver can recover. Reject unsafe IDs. Three focused cases passed with 36 assertions.
- [x] Reproduce failed pauses during simulated DNS loss for a staff override and a deployment default. Skip resolution for the same approved receiver only after checking the live selection. Verify stale cache, invalid source, unsafe endpoint, incorrect nonce, changed ID and enabling cannot use the exception. Four focused cases passed with 33 assertions.
- [x] Repeat the settings file in the isolated snapshot. All 20 tests passed with 237 assertions. Owned PHP matched the snapshot and passed lint and the scoped diff check. Confirmed shutdown on port 34985. The PM owns the separate concurrency change to `selection_is_current` and combined regression runs.

The tests exercised rendered HTML and WordPress option filters. Browser submission, real DNS, outbound delivery and receiver behavior remain unverified. PM owns the combined suites and independent security and correctness review.
