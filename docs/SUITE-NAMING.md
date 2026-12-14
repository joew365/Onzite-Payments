# Payments Suite naming and fresh-install cutover

The owner approved these pre-release names on 9 December 2026 for a fresh Payments install. They implement the Suite blueprint §8 naming convention on the reviewed Task 6 baseline `aa7963f`. The [Public API v1 Revision 2](superpowers/specs/2026-12-07-payment-api-design.md) still governs signatures, permissions, amounts, retries and event delivery. This is the Payments handover for PM review.

| Surface | Names in this build |
|---|---|
| PHP | `Onzite\Payments` namespace. The global functions are `onz_payments_v1_register_request( $source, $terms )`, `onz_payments_v1_get_request( $source, $source_request_id )`, `onz_payments_v1_revoke_request( $source, $source_request_id )` and `onz_payments_v1_checkout_url( $source, $source_request_id )`. |
| Local event | `onz_payments_v1_payment_verified` receives one allowlisted event array after commit. Consumers continue to deduplicate by `event_id`. |
| Configuration and scheduling | The deployment filter is `onz_payments_registration_config`. The internal clock filter is `onz_payments_registration_time`. WordPress schedules `onz_payments_dispatch_local_actions` on `onz_payments_every_minute`. |
| Settings | `onz_payments_schema_version`, `onz_payments_checkout_texts` and Settings API group `onz_payments_settings`. The settings page slug is `onzite-payments` and uses WordPress's `manage_options` capability. |
| Storage | WordPress site prefix followed by `onz_payments_requests`, `onz_payments_access_grants`, `onz_payments_attempts`, `onz_payments_start_limits`, `onz_payments_payments`, `onz_payments_events`, `onz_payments_local_actions`, `onz_payments_deliveries`, `onz_payments_delivery_errors` and `onz_payments_evidence`. The registration advisory lock uses the `onz_payments_` prefix. There are no Payments-defined roles, capabilities or transients. |
| REST | `onzite-payments/v1` with `POST /requests`, `GET /requests/by-key/{source_request_id}`, `POST /requests/by-key/{source_request_id}/revoke` and `POST /redsys/sandbox/{merchant}/{terminal}`. The plugin slug and text domain are `onzite-payments`. |
| Checkout page | Place `[onz_payments]` at the configured checkout permalink. |
| Assets | Both enqueue handles are `onz-payments-checkout`. Files are `assets/checkout.css` (0.2.1) and `assets/checkout.js` (0.3.1). Checkout classes, generated IDs and admin DOM IDs use `onz-payments-`. Override `--onz-payments-*` tokens on `.onz-payments-root`. The handoff form ID is `onz-payments-handoff`. The JavaScript reads `data-onz-payments-opening` and `data-onz-payments-pending-message`. |
| Browser state | Payer cookie `__Host-onz-payments-<locator>`, minimal return cookie `__Host-onz-payments-status-<locator>`, and signing contexts `onz-payments-checkout-v1` and `onz-payments-status-v1`. There is no browser web storage. Query parameters `token`, `r` and `rt`, checkout form fields and Redsys fields retain their existing meanings. |

## Local verification

Use the [disposable WordPress and MariaDB setup](DEVELOPER.md#registration-verification) on loopback. Provision an empty `onzite_registration_test` database and confirm that it contains zero tables. The harness installs WordPress with the 31-character `onzite_payments_install_review_` site prefix and fires the plugin activation hook. Run both commands from the repository root.

```powershell
& .test-runtime/php/php.exe .test-runtime/phpunit.phar
node --check assets/checkout.js
```

The reviewed baseline passed 82 tests and 792 assertions. The new `SuiteNamingTest` failed on the missing named schema option before the rename. On an empty database, the renamed build passed 83 tests and 826 assertions on WordPress 7.1.5, PHP 8.5.13, MariaDB 11.4.10 and PHPUnit 12.5.48. PHP lint passed. The full suite exercises the four PHP functions, native REST request and notification routes, shortcode registration, checkout and retry regressions, and a matched signed test sale. The configured local listener received one allowlisted event after commit with the same event ID as the receipt. Notification replay did not produce a second delivery, and the previous action did not fire.

Independent review reproduced an activation failure on the renamed build with a 25-character site prefix. InnoDB generated a foreign-key name from the full table name. The fix uses `onz_payments_access_grants` and explicit compact constraint names derived from the WordPress site prefix. A fresh install with a 31-character prefix passed the activation check (1 test, 33 assertions) and the full suite (83 tests, 827 assertions).

A separate local Edge run rendered the published shortcode, exercised the Swedish opening state and comment counter, and submitted the German checkout with JavaScript disabled. Both checkouts produced one signed same-tab handoff and showed pending on revisit. The browser intercepted the Redsys POST locally. Intended-terminal and staging verification are pending.

## Prerequisites for the next staging sandbox run

1. Confirm the restored snapshot has no prior Payments attempts or queued Payments work. The previous staging runs used the old shortcode, deployment filter and cron hook. Local source and document search across the adjacent Suite checkouts found no separate code caller. Confirm the restored site's actual configuration before installing.
2. Coordinate the deployment-managed filter and the published Etch checkout shortcode with activation. Check any site CSS overrides, script handles, and cookie-based cache or log rules for the old names. Purge stale checkout asset caches. Old browser state cannot authorize a checkout on the fresh installation.
3. Confirm GridPane runs due WordPress events and that the new hook is scheduled and executes. Change any explicit hook target to `onz_payments_dispatch_local_actions`. Verify that the existing Redsys callback URL accepts direct HTTPS POSTs.
4. Reserve a fresh, verified-unused four-digit order prefix for the intended sandbox merchant before the first Pay. Verify it against Redsys records and other collectors for that merchant. Redsys retains orders across the WordPress restore, and a fresh attempts table restarts the local sequence.

## Fresh staging verification

On 2026-12-09, staging had Portal `2.0.0-rc.2` active and no Payments tables before the approved fresh installation of `df40407`. Activation created all eight renamed InnoDB tables at schema v6 with zero attempts, events and queued local actions. Portal stayed active. The installed schema file matched the release archive's SHA-256 digest. The new shortcode and PHP checkout helper were registered. The sandbox callback accepted a direct diagnostic POST through Cloudflare and returned the expected HTTP 400 for its malformed form body.

A staging-host-only fixture uses `onz_payments_registration_config` and leaves the Redsys gateway unconfigured. On the published Etch `/betala/` page, the synthetic invoice returned HTTP 302 to a clean locator, set the renamed Secure, HttpOnly, SameSite=Lax payer cookie and displayed its reference and amount on HTTP 200. An anonymous request with the locator alone did not reveal the reference. Pay stayed disabled. Both responses used `no-store`. The public responses still emitted conflicting referrer policies, and the OpenLiteSpeed access log still retained the synthetic token. Checkout privacy remains a release check. [Installation privacy requirements](DEVELOPER.md#checkout-privacy-installation-requirements)

GridPane's five-minute system scheduler logged a successful invocation of `onz_payments_dispatch_local_actions`. The fresh queue was empty during this check.

The owner supplied the sandbox portal order history for terminal `040`. All displayed orders used prefix `7849`. Prefix `7850` was reserved for this dedicated staging setup and configured for fresh orders. Redsys received order `785000000001` for EUR 12.35 with its documented Visa challenge test card and returned `SIS0754`. The signed callback reached WordPress and received HTTP 200. WordPress recorded response `9754` as ignored, kept the attempt pending and created zero receipts and events. The hosted failure return redirected to the clean checkout URL. A fresh public HTTP client using the same actual return without a payer cookie received only the secure status cookie, saw pending, and had no payer details or actions. The successful hosted return remains open pending sandbox authentication. [Redsys test cards](https://pagosonline.redsys.es/desarrolladores-inicio/integrate-con-nosotros/tarjetas-y-entornos-de-prueba/)

Suite contract publication and cross-repository updates remain separate work. The project production approval gates still apply.

Redsys support attributed the authentication failure to a temporary error in its test simulator. A fresh same-card retest at 21:57 CET on 2026-12-09 still returned `SIS0754` for order `785000000002`. WordPress accepted the signed `9754` callback with HTTP 200, left the attempt pending, and recorded zero receipts and events. Hosted approval remains blocked by the simulator result.
