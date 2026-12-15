# Task 21b · Local ability compatibility

**14 December 2026 · RC3 `4865703` · Local checks passed.** No material defect found in the exercised paths. No production code changes. See [operator guide](NOVAMIRA.md) and [separate staging evidence](STAGING-CHECKS.md).

## WordPress permissions

[AbilityCompatibilityTest](../tests/Integration/AbilityCompatibilityTest.php) discovers the eight MCP-public WordPress objects once as administrator. It reuses each object with identical valid input through the following checks, including current revisions for both writes.

| Caller or change | Result for all eight |
|---|---|
| Anonymous or ordinary Editor | Execution returned `ability_invalid_permissions`. |
| Editor granted `manage_options`, then stripped of it after a successful permission check | Execution returned `ability_invalid_permissions`. |
| Capability removed in `wp_before_execute_ability`, after core authorised execution | Plugin returned `forbidden`. |
| Administrator using core's Abilities REST run route via internal dispatch | HTTP 404 with `rest_ability_not_found`. Denied calls left the translation option unchanged. |
| Administrator via the registry | All five translation operations and all three Sandbox reports succeeded. The temporary language was removed. Original copy and document settings matched. |

A separate WordPress 7.1.5 check restricted one operation at a time through `wp_ability_permission_result` after administrator discovery. All eight were denied individually. An unrelated read succeeded each time and removing the restriction restored permission. This exercises WordPress policy only.

## Settings and checkout without Novamira

The private WordPress fixture loaded Payments through the integration bootstrap with no active site plugins or must-use plugins. The [Norwegian sample](NOVAMIRA.md#translate-checkout) validated without writing. Saving added three strings and left 48 inherited. A different Pay label submitted at the old revision returned `translation_conflict` with unchanged readback.

The ordinary registered Settings handlers accepted nonce-bearing updates through WordPress `update_option`. The translation editor added **Betaling** while retaining **Betal {amount}**. General settings selected the published checkout page and Norwegian default. The anonymous settings render was empty. A WordPress page query, template redirect and actual shortcode rendered the translated title with the inherited English link prompt and no payment form.

Headless Edge 159.0.4402.55 passed **24 offline DOM checks** on WordPress-rendered HTML with RC3 CSS and checkout JavaScript. The browser read the settings controls and prompt. Separate synthetic active views exercised **Betal €12.35**, English email fallback, Swedish and German amount labels, English for unknown and removed languages, and required acknowledgement disabling, enabling and disabling Pay. Terms and cancellation pointed to the same synthetic policy URL. Privacy had a distinct destination. All three links opened in a new tab by markup with `noopener noreferrer`. No links were followed or forms submitted. Edge's DOM dump was empty even on a control page, so the in-page assertion count was verified by screenshot.

Restored English before deleting only the temporary Norwegian language. Original language list, effective overrides and document settings matched. Requests, attempts, payments and events stayed empty. No mail, external site or provider actions.

## Evidence and limits

Private Git archive plus the new test under `.test-runtime/task-35012`. PHP 8.5.13, PHPUnit 12.5.48 and MariaDB 11.4.10. Only the private bootstrap and VerificationTest port constants changed. Verified loopback `127.0.0.1:35012` and private datadir before testing. The disposable passwordless database client warned about disabled certificate verification. MariaDB shut down and the port was free.

**16 tests, 649 assertions passed.** To repeat the focused group with an [isolated integration harness](START-HERE.md#local-checks-from-a-fresh-checkout), use PHPUnit with the following filter.

```text
--filter 'AbilityBoundaryTest|AbilityCompatibilityTest|TranslationRegistryTest|TranslationWorkflowTest|test_reports_require_manage_options_and_are_read_only_and_hidden_from_rest|test_only_expected_fields_and_real_utc_dates_are_accepted|test_schemas_require_every_output_and_forbid_extra_fields'
```

Keep the Novamira checks open for real connection identity, restricted discovery and execution, cached tool calls after revocation, and disabling an installed adapter. This run covered absence from startup. Deployed browser saves through options.php, authenticated payer access, theme rendering, document destinations, populated report reconciliation and combined release verification were outside this slice. PM owns staging, combined suites and review.
