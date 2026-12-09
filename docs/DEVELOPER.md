# Onzite Payments Developer Guide

## Current state

Revision 2 governs the public API. Tasks 1–4 in the owner’s sequence implement registration, authorized checkout, the atomic claim and hosted Redsys handoff. Task 5 adds local verification of signed sandbox sale notifications, durable receipts and events, payer receipts and source catch-up. Project Manager review and a successful public sandbox authorization are pending. [Approved design](superpowers/specs/2026-12-07-payment-api-design.md) · [Implementation plan](superpowers/plans/2026-12-08-payment-api-v1.md)

See the [Suite naming and fresh-install handover](SUITE-NAMING.md) for the current identifier inventory, local verification and staging prerequisites.

## Registration configuration

Use a deployment-managed plugin to provide an array through the `onz_payments_registration_config` filter. Its `sources` map is keyed by source slug. Each binding has `environment` (`sandbox` or `production`), `transport` (`rest` or `php`) and an explicit `operations` list. Add `register`, `status`, or `revoke` to grant each source operation. Add `checkout` to a PHP binding to permit the checkout helper. For REST, set `user_id` to the integer ID of the dedicated WordPress account and use a WordPress Application Password over HTTPS. One account maps to one REST source. For PHP registration, provide an `eligible` callable that accepts the target WordPress user ID and checks membership or entitlement for that source. Call the PHP API outside any transaction owned by the caller. [WordPress REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)

The `environments` map is keyed by environment. Each entry supplies an integer `merchant_limit` in EUR cents. For invoice links it also supplies `active_key`, the ID of the key used for new grants, and `keys`, a map of key IDs to stable protected secrets of at least 32 bytes. Keep secrets in deployment-managed configuration. Install a new key on every worker before making it active. Keep previous IDs and their original key material available while any registration made under them is retained, including closed grants. A missing retained key blocks new token registrations in that environment until restored.

Activation creates the Suite-named InnoDB tables at schema v6. The fresh-install cutover requires an empty Payments installation. The existing upgrade checks on `plugins_loaded` apply to tables under the current prefix. Binary keys scope registration uniqueness to environment, source and caller ID. A replay returns the original receipt even after expiry or grant closure. Invoice registration uses an environment-scoped database lock to check token reuse across key versions and saves the request and its grant in one transaction on a pinned database connection. Under contention, retry a registration 503 with the same terms and token.

Tasks 1 and 2 stored `en` for any primary language outside `en`, `sv` and `de`. The stored value cannot distinguish explicit English from an older fallback. Replay therefore accepts those historical fallback tags against a stored `en` when every other term and the original grant match. This ambiguity applies to any row stored as `en`. Other stored primary tags must match exactly after normalization. The compatibility check leaves stored terms and checkout language intact.

## Task 6 checkout return and safe retry

Both Redsys return fields carry the same `rt` on the configured checkout page. The signed token expires one hour after Pay and binds the site, environment, request, attempt and return purpose. A valid GET exchanges it for a separately signed `__Host-onz-payments-status-<locator>` cookie with the original expiry. The browser redirects to the clean locator. The status cookie alone shows only the attempt outcome and language. Detailed receipts and payer actions require the invoice grant or matching WordPress login. The 75-second pending message has no financial effect. Keep the checkout path and both cookie types in staging cache exclusions and redact the credentials from logs. Redsys limits each hosted return URL to 250 characters. [Redsys return parameters](https://pagosonline.redsys.es/desarrolladores-inicio/integrate-con-nosotros/parametros-de-entrada-y-salida/)

The terminal's optional `final_unpaid_evidence` map defaults to empty. Populate a specific four-digit response only after a recorded test on that merchant, terminal and hosted settings proves the entire order can no longer charge. Its value identifies the evidence record (1–100 ASCII letters, digits, dots, underscores or hyphens). Use a new evidence ID after requalification. Schema v5 snapshots the map on Pay. A matched signed type-0 failure qualifies only when that code has the same proof ID at handoff and notification. The transaction records the signed evidence digest and proof ID and closes the pending attempt. Older orders without a snapshot keep waiting. Cancellation `9915`, timeout `9142` and declines remain unqualified on the dedicated sandbox terminal pending this evidence.

Try again and Abort consume the failed generation under the request lock shared by Pay and verification. Try again rechecks grant, balance, merchant limit and policy. It restores inputs only from the same payer session's most recent closed generation, within one hour of submission. Changed policy terms require fresh acknowledgement. Abort ends checkout and discards access to the draft. The immutable attempt remains available for a late sale. A valid later visit starts with blank inputs. An order is allocated only by a fresh Pay. A matched sale after closure still records its receipt and event. A distinct second capture goes to the existing excess-payment projection.

**Local verification.** The Task 5 baseline passed 67 tests and 630 assertions. Task 6 passed 78 tests and 747 assertions on the disposable WordPress/MariaDB fixture. Local HTTP checks exercised the signed handoff, clean redirect, cookie flags, no-store and no-referrer headers, delayed signed sale, minimal paid status and authorized receipt. Two independent database connections raced Try again against Abort. The suite also covers changed terminal settings, stale forms, changed policy, expired drafts, fresh logins, separate invoice sessions and late captures.

**Spent Pay submissions.** Schema v6 records a SHA-256 digest of the accepted submission key in the attempt transaction. With the grant and payer session still active, replay returns the closed attempt’s unpaid status, a pending status, or the current committed receipt or support status. The replay path runs before allocating an order or charging quotas. For pre-v6 attempts, it checks the original MAC using the stored generation, language, acknowledgement, payer digest and immutable request terms. That fallback requires the original WordPress nonce salt. Local review verification passed 31 focused tests (335 assertions) and the full 82-test suite (792 assertions), including cross-request and cross-session rejection, changed terms, quota and generation checks, both retry decisions and late settlement.

**Remaining sandbox checks.** On the dedicated terminal, exercise hosted OK and KO with and without the original payer cookie, including a mobile return. Confirm the receipt after a callback preceding the return, and pending when the callback is delayed. Capture authenticated cancellation, timeout and decline signals and establish which actually close the whole order. For each proven case, verify localized Try again and Abort, blank inputs in another session, and exactly one replacement order on fresh Pay. The PM's HTTP 200 on order `784900000005` established the Task 5 sale callback, receipt and event before browser return. Task 6 validation on that terminal is still pending.

## Source status, revocation and checkout handoff

| REST path under `/wp-json/onzite-payments/v1` | PHP function |
| --- | --- |
| `POST /requests` with registration terms | `onz_payments_v1_register_request( $source, $terms )` |
| `GET /requests/by-key/{source_request_id}` | `onz_payments_v1_get_request( $source, $source_request_id )` |
| `POST /requests/by-key/{source_request_id}/revoke` with `{}` as JSON | `onz_payments_v1_revoke_request( $source, $source_request_id )` |

Both source status operations read the case-sensitive key within the caller's configured source and environment. Revocation records the first closure time with a conditional update and retains the original terms and grant. Access status becomes `revoked` even if the request has already expired. A pending attempt sets `has_unresolved_attempt=true`. The financial projection gives support and settled receipts priority over waiting. `next_check_at` remains null until reconciliation scheduling exists.

Set the top-level `checkout_url` configuration to an absolute HTTPS checkout page URL on the WordPress home host and port. The helper `onz_payments_v1_checkout_url( $source, $source_request_id )` appends the stored opaque request ID as `r`. It requires an active `wp_user` grant and an exact match to the signed-in WordPress user. The caller must revoke the request if business eligibility changes. The common page rechecks the grant and current user on every display. The submission workflow must reauthorize under the attempt claim lock.

## Common checkout page

1. Publish a WordPress page at `/betala/` with the `[onz_payments]` shortcode and point `checkout_url` to its canonical permalink. In Etch, place the shortcode in the app-frame template's `.app-zone`. The plugin supplies its own centered card, CSS and comment counter. A deployment stylesheet can override the `--onz-payments-*` tokens on `.onz-payments-root`, including `--onz-payments-placeholder` independently of the field border.
2. Set `checkout_merchant.policy_url` to the absolute HTTPS URL of the published cancellation and refund policy. Supply a URL without embedded credentials or HTML escaping. The merchant name, support email, support phone and HTTPS privacy URL are optional. The privacy link defaults to the WordPress privacy policy page when available. Configure the merchant legal name, address and NIF/CIF for the receipt.
3. Use **Settings → Onzite Payments** with `manage_options` to edit the checkout copy. English, Swedish and German ship with complete copy for the implemented views. Select a two- or three-letter code to add a language. Empty fields use the bundled language or English fallback. Keep `{amount}` in a custom Pay label. Registration preserves the requested primary language tag so adding a translation does not change the terms in an idempotent replay. Existing stored language values continue to work.

`src/Checkout/Page.php` sets privacy and cache headers on `template_redirect`, exchanges sensitive query parameters before template output and resolves the view only for the configured WordPress page. `src/Checkout/Access.php` checks the stored source, environment and current grant. A valid invoice token exchanges for an eight-hour, host-only `__Host-onz-payments-<locator>` cookie with `Secure`, `HttpOnly`, `SameSite=Lax` and `Path=/`. Its signature binds the environment, site, locator, original token digest and random session value using the grant's retained key. A browser can hold both invoices' cookies. The locator alone exposes no customer data. A prior authenticated session can see the minimal closed state after revocation or invoice expiry, provided its cookie is still valid. A closed link with no prior session gets the generic access message. A token registered in multiple environments on the same site is ambiguous and the exchange fails closed.

GET reads payment data and can exchange an invoice token for its payer cookie. Pay requires both a configured sandbox terminal and a valid cancellation/refund policy link beside the acknowledgement. The native form posts to the same checkout page and the opening message is localized. Before Pay, contact details and acknowledgements stay in the browser. A valid `rt` exchanges for an attempt-scoped status cookie. The redirect removes all provider parameters. A query override targeting another WordPress page also strips the credential.

On staging, bypass all application, Nginx/FastCGI and CDN page caches for the checkout route and payer cookies. Exclude the page from analytics and third-party tracking. Redact `token`, `rt`, hosted handoff URLs and payer cookies from logs throughout the request path. Check these settings at the edge as well as in WordPress. [WordPress template redirect](https://developer.wordpress.org/reference/hooks/template_redirect/) · [WordPress Settings API](https://developer.wordpress.org/plugins/settings/settings-api/)

## Task 4 hosted Redsys handoff

Configure `environments.sandbox.redsys` through the existing deployment filter. Supply strings for `merchant` (nine digits), `terminal` (one to three digits), `order_prefix` (four reserved digits), `signature_version` (`HMAC_SHA512_V2`), `key_id` and the protected terminal `secret`. Retain each credential under its original ID for later notification verification. Obtain a disjoint prefix for every collector sharing the merchant code, including restored or cloned sites, before pointing a browser at the terminal. The test fixture uses a synthetic configuration. Production handoff is disabled.

`Access` binds the submission MAC to the invoice cookie or logged-in WordPress session, request, generation, amount and displayed terms. The form takes its cancellation/refund link from the acknowledgement snapshot. Set `checkout_merchant.policy_version` when revising a policy in place. `AttemptService::start()` locks the request and grant before reading the current policy configuration. A missing or invalid policy link blocks a fresh claim, including a direct POST from a previously enabled form. The claim also rechecks access, expiry, generation, submitted acknowledgement, EUR amount and merchant limit. An unresolved attempt blocks another handoff. A qualified final failure requires an explicit retry decision and a fresh Pay. Two tabs with different payer cookies cannot take over each other’s order or see each other’s form inputs.

The same transaction inserts the pending attempt in `onz_payments_attempts`, allocates the reserved prefix plus an eight-digit auto-increment sequence and freezes the amount, business reference, locale, provider, terminal, key ID and signature version. The database enforces uniqueness per request/generation and per environment/merchant/order. The sequence stops at 99,999,999. Locally signing the instruction happens before commit so a signing error rolls back the claim. Only a successful commit releases the gateway form. Losing the response after commit leaves the attempt pending.

Start quotas share the transaction. Defaults per ten-minute window are ten starts per request, ten per payer session and 120 per peer IP. Set positive integer overrides in `checkout_limits.request`, `checkout_limits.payer` and `checkout_limits.ip` for the deployment. Keys are HMAC digests. The IP limit uses `REMOTE_ADDR`, so verify the trusted proxy configuration on GridPane. Subsequent successful starts prune expired counter rows. Replays of an existing claim can still read pending status.

The adapter posts the three signed fields to the fixed Redsys sandbox gateway. It sends a type-0 EUR sale and the hosted language. Both browser returns use the same signed status-return URL. The reserved server notification route is `/onzite-payments/v1/redsys/{environment}/{merchant}/{terminal}` under the WordPress REST base. Task 5 implements the receiving handler and verified sale transition. SharePoint delivery remains open. Qualify the route and order namespace on the intended terminal before end-to-end acceptance. [Redsys hosted sale](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-operativa/autorizacion/) · [Redsys signing procedure and test vector](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-operativa/firmar-una-operacion/)

### Task 4 verification

Starting at `891ea0a`, the baseline passed 27 tests and 269 assertions. The initial focused tests then failed on the missing form POST and Redsys signer. Run `.test-runtime/php/php.exe .test-runtime/phpunit.phar --filter CheckoutAttemptTest` for the focused checks or omit the filter for the full suite. The tests exercise separate PHP workers with distinct MariaDB connection IDs for both a same-session race and a forwarded invoice. Each race produced one handoff, one pending response and one stored order. They also cover stale terms and generation, wrong session, expired or revoked grants, the current merchant limit, rollback before handoff, replay, post-revocation status and a synthetic signing vector computed independently with Node crypto. The signer also reproduced the published Redsys signature during local verification.

The policy-link review tests reproduced seven payable misconfigurations and a rendering error on a non-string value at `ef59d89`. After the fix, all eight configurations disabled Pay. Direct submissions and submissions from a previously enabled form produced zero attempts, merchant orders or handoffs. With a valid policy, the test compared the rendered link destination, including its query and fragment, with the acknowledgement stored on the committed attempt. The focused run passed 16 tests and 173 assertions. The full suite passed 43 tests and 443 assertions.

On loopback WordPress, headless Edge submitted the Swedish form with JavaScript and the German form with scripting disabled. Both signed POSTs arrived in the original tab at a locally intercepted gateway. Each invoice reopened as pending. The handoff response carried no-store and a restrictive Content Security Policy. A wrong-page return-token check initially returned 200, then returned a clean 302 after correction. The browser check used synthetic credentials and exercised no bank terminal. Actual Redsys sandbox acceptance, GridPane and Etch remain open.

## Task 5 Redsys verification and receipts

The sandbox `MerchantURL` accepts HTTPS form POSTs on `/wp-json/onzite-payments/v1/redsys/sandbox/{merchant}/{terminal}`. The handler bounds the form body at 32 KiB and verifies the HMAC-SHA512-V2 signature over the exact encoded merchant parameters. The route and stored order select the attempt. Its signature version, merchant, terminal and key ID select the credential. For credential rotation, keep earlier secrets in the terminal’s `retained_keys` map by key ID. When switching merchants or terminals, keep the old terminal configuration under `environments.sandbox.redsys_retained_terminals['{merchant}/{terminal}']`. [Redsys V2 signing and verification](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-operativa/firmar-una-operacion/) · [Redsys redirect notifications](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-tipos-de-integracion/desarrolladores-redireccion/)

A matched sale must carry type `0`, four-digit response `0000–0099`, the stored EUR amount and currency code `978`. A terminal number can be zero-padded. The merchant order is always the exact text on the attempt. In the default mode, the first matched success with a six-character authorization code uses the scoped order and code as the sale identity. A different code on the same order, or a missing code, requires review. If the bank guarantees one sale per order, configure `redsys.sale_identity = single_sale_per_order` to allow a receipt with no optional code. Use `order_authorisation` only with terminal evidence confirming that distinct codes on the same order identify distinct captures across the callback and portal. A code can repeat across orders. Leave unqualified recurring-payment IDs and unzoned provider dates out of the receipt. [Redsys operation parameters](https://pagosonline.redsys.es/desarrolladores-inicio/integrate-con-nosotros/parametros-de-entrada-y-salida/)

Verification locks the request, saves the payment and its event, updates the attempt and records bounded signed-push evidence in one InnoDB transaction. An exact callback replay reuses the saved outcome. A differently encoded replay also meets the financial uniqueness constraint. To read the immutable event, join `onz_payments_events.payment_id` to `onz_payments_payments`, its attempt and request for the v1 fields. The attempt owns the exact merchant order, including leading zeroes, and the restricted payer inputs. The indexed evidence outcomes `review` and `excess_sale` identify cases for finance. An excess sale carries the new payment ID. Type `3` / `0900` records refund evidence and leaves gross collections unchanged. A missing attempt, credential or durable commit returns a non-success status. Quarantined authenticated evidence attached to a known attempt receives 200 after commit.

For a PHP source, configure `sources.<source>.local_action_fields` as an explicit list of v1 event fields including `source` and `event_id`. The post-commit `onz_payments_v1_payment_verified` action receives only listed event fields. The payer email and comment stay outside the action. A disabled or failing listener recovers stable payment and event IDs by its original source key. Source status lists all committed receipts in commit order. Configure `checkout_merchant.name`, `address` and `tax_id` for customer receipt disclosures. An authenticated payer can reopen the checkout to see the merchant, reference, amount, order, verification time in UTC and available authorization code.

Local verification started at `8d50428` with 43 tests and 443 assertions. The initial focused run failed 11 cases on the missing callback and event table. At commit `20f2b34` the focused run passed 20 tests and 152 assertions. The full suite passed 63 tests and 595 assertions on PHP 8.5.13, and all 27 PHP files passed lint. Run `.test-runtime/php/php.exe .test-runtime/phpunit.phar --filter VerificationTest` against the disposable loopback database. Coverage includes an independent V2 known answer, credential rollover, callback races on separate connections, event-write rollback and retry, listener failure and catch-up, late success after expiry or revocation, partial and excess projections and unchanged gross receipts after a refund notification. The review fix below exercises listener failure in a separate worker.

### Asynchronous local action

The callback commits one pending row in `onz_payments_local_actions` for each verified event with a configured PHP destination. That row, the event, receipt and evidence share one transaction. A successful commit releases the bank’s HTTP 200. Only the cron worker invokes the listener. It rechecks the source, transport, environment and current allowlist against the payload authorized at verification. A removed field stays private and adding a field later cannot expand an older payload.

WordPress schedules `onz_payments_dispatch_local_actions` every minute. For dispatch on an idle site, run `wp cron event run --due-now` every minute from the site’s system scheduler with its WordPress path and service account. A worker claims up to ten rows and checks a five-second budget before starting each claim. Listener execution can outlast that budget. Each claim has a unique token. If the worker exits during a listener, the pending action becomes eligible after five minutes. A successful worker retires only its own claim. After three claims, automatic retries stop and the original source key still exposes the receipt and event. Listeners must record the event ID atomically with their business update because a crash after that update can repeat delivery. Events created on schema v3 remain available through source catch-up. [WordPress system scheduling](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/) · [WP-CLI cron runner](https://developer.wordpress.org/cli/commands/cron/event/run/)

At `20f2b34`, the blocked-listener regression observed listener entry before HTTP 200. With the review fix, the callback process returned 200 without entering that listener. A separate cron process exited during delivery. An immediate worker respected the live lease, and after simulated expiry the next worker delivered the same event ID with the narrowed field list. The focused run passed 24 tests and 187 assertions, including atomic queue-write rollback, callback replay, bounded batches and retry exhaustion. The full suite passed 67 tests and 630 assertions on PHP 8.5.13. All 29 PHP files passed lint.

Project Manager verification remains open for staging callback routing, the site’s system cron, a successful public sandbox authorization and the resulting customer receipt. Intended-terminal capture identity, merchant disclosures and production approval remain open. SharePoint delivery and staff reconciliation are later tasks.

## Registration verification

Tested with WordPress 7.1.5, PHP 8.5.13, MariaDB 11.4.10 and PHPUnit 12.5.48. The initial focused test returned 404 for the missing route. The XML-RPC denial regression reproduced WordPress accepting the integration Application Password before the restriction was added. The full suite then passed with 8 tests and 86 assertions.

Use a clean WordPress distribution under `.test-runtime/wp/wordpress` or set `ONZITE_TEST_WP` to its root. Start a disposable MySQL or MariaDB instance on loopback port 34973 and create the empty `onzite_registration_test` database. The harness writes WordPress fixtures and plugin tables with a 31-character prefix to check fresh activation with longer site prefixes. It uses the local database user `root` by default, or accepts `ONZITE_TEST_DB_USER` and `ONZITE_TEST_DB_PASSWORD`. Give the fixture account access to that database. The harness loads the distribution through `wp-settings.php` with its own test configuration. Run with PHP 8.5 and the PHPUnit 12 extensions, including mysqli and mbstring.

```powershell
& .test-runtime/php/php.exe .test-runtime/phpunit.phar --filter RequestsTest
& .test-runtime/php/php.exe .test-runtime/phpunit.phar
```

Native REST dispatch verified 201 for new requests, 200 with the identical receipt at and after expiry, 400 for malformed timestamps or fresh expired requests, and 409 for conflicting terms. Coverage also includes integer EUR cents and the merchant limit, split rejection, transport and account binding, native Application Password authentication, REST and XML-RPC restrictions, replay and token reuse after key rotation and simulated grant closure, and repeat schema installation. The concurrent case releases two independent PHP processes to POST the same terms, then checks that 201 and 200 carry the same receipt and that one request and one grant were saved.

The suite exercises the WordPress dispatcher in-process. HTTP ingress through GridPane and MySQL compatibility remain unverified. Provider sandbox and production release checks belong to later tasks.

## Task 2 verification

The eight test-first cases failed against Task 1 because the routes and PHP functions were absent. The full suite then passed with 16 tests and 181 assertions using the same WordPress, PHP, MariaDB and PHPUnit versions above. PHP syntax and Git whitespace checks passed.

```powershell
& .test-runtime/php/php.exe .test-runtime/phpunit.phar --filter RequestAccessTest
& .test-runtime/php/php.exe .test-runtime/phpunit.phar
```

The suite covers both façades, per-operation permission, REST input validation, equal keys across distinct sources and environments, exact expiry, repeated revocation preserving the first timestamp, and registration replay after revocation. Checkout tests cover same-site URL generation, invalid destinations, missing checkout permission, closed grants, the wrong user, logout and cron with current user ID 0. The sample production environment in the isolation test is a label in the disposable loopback database.

## Task 3 verification

```powershell
& .test-runtime/php/php.exe .test-runtime/phpunit.phar --filter CheckoutAccessTest
& .test-runtime/php/php.exe .test-runtime/phpunit.phar
node --check assets/checkout.js
```

The Task 2 baseline passed with 16 tests and 181 assertions. The test-first checkout suite failed against `a88de29` because the shortcode and checkout classes were absent. With Task 3, the focused suite passed with 9 tests and 67 assertions. The full suite passed with 25 tests and 248 assertions using WordPress 7.1.5, PHP 8.5.13, MariaDB 11.4.10 and PHPUnit 12.5.48. It covers scanner reads, independent invoice cookies, missing and tampered cookies, expiry, revocation, key rotation, ambiguity across environments, the wrong or logged-out WordPress user, escaping, non-submittable fields, copy overrides and replay when an extra language is added.

A separate loopback HTTP check used the standard Twenty Twenty-Five theme with WordPress handling the page. It verified the clean 302, cache and referrer headers, cookie flags, independent invoice views and 403/405 responses. The raw HTML check exercised the shortcode without JavaScript. An overridden WordPress page query initially rendered the checkout on the wrong page. The handler now also verifies the queried page ID against the configured permalink. The translation editor rendered its English text and WordPress Settings nonce under simulated Swedish and German locale selection.

Headless Edge at 390 CSS pixels checked the persistent labels, 16px controls, tap sizes, approved border and independent placeholder color, entered text, type inheritance, live comment count and count on simulated browser field restoration. The approved placeholder default has about 1.75:1 contrast on white. Required and optional information stays in the persistent labels. Etch rendering, actual GridPane TLS and cache bypass, native mobile browser behavior, and the Redsys sandbox remain open.

The Task 3 review regression fixture reproduced a 409 for a replay of `fr-FR` using the terms and token stored under the pre-Task-3 normalization. After the fix, the replay returned 200 with the original receipt before, at and after expiry. Changes to the amount, a distinguishable locale or the bearer grant returned 409. A request storing `fr` under Task 3 rules retained its receipt on replay and returned 409 for both `en` and `es`. The focused run passed with 2 tests and 21 assertions. The full suite passed with 27 tests and 269 assertions on the same local runtime.

## Proposed module boundaries

The owner requires a split-capable data model from the first release and maintainable extension points throughout the plugin. A payment request can own many attempts and verified payments. Full-only checkout is the first collection rule. Keep balance calculations, reservation decisions and valid state changes in the payment workflow. The store enforces their atomicity. WordPress screens and API routes call that workflow, provider adapters handle one attempt at a time, and delivery consumes committed events. A new collection rule should leave the provider adapters and notification sender intact. The [architecture review memo](ARCHITECTURE-REVIEW.md#invoice-and-split-payment-contract) records the data-model example and upgrade expectations.

These are responsibilities for design review. Map them to actual files and entry points as the implementation takes shape.

| Module | Responsibility |
| --- | --- |
| WordPress integration | Register hooks, shortcodes, endpoints, scheduled work, and activation tasks. Wire modules together. |
| Customer interface and translations | Render the form and result states, select the language, and resolve bundled strings and admin overrides. |
| Payment workflow | Validate the payer's submission, create or reuse an attempt, coordinate checkout and verification, and apply valid state transitions. |
| Provider adapters | Build hosted checkout requests, authenticate provider notifications, look up payment results, and translate provider responses into shared payment results. |
| Transactions and reconciliation | Store attempts, enforce uniqueness, apply atomic updates, and revisit unresolved payments. |
| Administration and reporting | Manage settings and translations, enforce staff permissions, and expose transaction history and CSV export. |
| Notifications | Prepare customer and staff messages for verified payment events and record delivery attempts. |

Keep the interface between payment workflow and provider adapters small. Provider identifiers and environment belong to the stored attempt, so pending payments can still be reconciled after a provider change. Keep request handling and rendering separate from payment decisions so tests can exercise those decisions without a WordPress screen.

## Provider integration options under review

| Option | Trade-off |
| --- | --- |
| Bundled adapters registered by the core plugin | One release and installation to vet. Each provider has its own module. Adding a provider requires a new Onzite Payments release. |
| Separate WordPress add-ons registered through a documented hook | Adapters can ship independently. The registration API becomes a public compatibility contract and each add-on needs its own security review and version compatibility checks. |

Confirmed maintenance model: all provider integrations will be maintained and released within Onzite Payments. The proposed implementation is bundled adapters with an internal PHP registry. The providers themselves connect through hosted checkout, server notifications, and provider APIs.

### WordPress API options

- **Custom WordPress REST routes** are the HTTP interface for provider callbacks and any customer or admin interactions that need background requests. Each provider callback uses that provider's signature verification. Give each checkout attempt a server-issued key for duplicate prevention and use a separate unguessable token for any customer status lookup. Staff routes require WordPress capability checks and a REST nonce for cookie-authenticated requests. [Custom REST routes](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/) · [REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)
- **WordPress Abilities API** is an option for narrowly scoped authenticated operations, such as a future automation reading a limited payment status. It requires WordPress 6.9 or later and REST exposure is opt-in. Keep the payment workflow callable directly in PHP and use an ability wrapper only when a defined workflow needs discovery or remote invocation. [Abilities API](https://developer.wordpress.org/apis/abilities-api/) · [Abilities REST endpoints](https://developer.wordpress.org/apis/abilities-api/rest-api-endpoints/)
- **Customer form submission** can use a standard server-rendered POST and hosted checkout handoff. If the UI needs asynchronous behavior, JavaScript calls a REST route.

### Candidate adapter contract

1. **Start checkout.** Given a stored attempt with a stable merchant reference, amount in cents, currency, locale, and callback URLs, return a provider reference when available and a checkout instruction. The instruction must support both redirecting to a hosted URL and submitting signed form fields to a hosted gateway.
2. **Verify the notification.** Authenticate the provider callback and extract the reference needed to identify the attempt. Each adapter handles its own signature format and payload. The core routes callbacks by adapter and configuration and owns the state update.
3. **Reconcile the payment.** Declare active lookup per provider and terminal. For Redsys, the owner-approved matched signed sale is sufficient. When a callback is missing and lookup is unavailable, use audited portal evidence and the same duplicate-safe payment pipeline.

Persist the merchant reference and provider configuration identifier before contacting the provider. Reuse the same local attempt on repeated submissions. After an ambiguous checkout timeout, reconcile before trying to create another provider order, using the provider's duplicate-request support where available. A browser return can trigger a lookup. It carries no authority to mark a payment paid or failed.

### Fit across the candidates

- **Redsys:** Hosted checkout uses a signed form submission and Redsys sends a separate server notification. Confirm supported independent lookup for the specific merchant terminal with the acquiring bank and prove recovery from a missed notification in sandbox. [Redirect integration](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-tipos-de-integracion/desarrolladores-redireccion/) · [Payment operations](https://pagosonline.redsys.es/desarrolladores-inicio/documentacion-operativa/autorizacion/)
- **PAYCOMET:** The form API returns a hosted URL. The notification and operation lookup fit the callback and verification operations. Check lookup permissions and the data returned for each relevant payment state in sandbox. [REST API](https://docs.paycomet.com/en/integracion/rest-docs) · [Notifications](https://docs.paycomet.com/en/inicio/seguimiento)
- **Revolut:** Order creation returns a hosted checkout URL. Signed webhooks and order retrieval fit the callback and verification operations. Check that the selected API version provides the final payment evidence and matching fields needed by the core. [Merchant API](https://developer.revolut.com/docs/api/merchant)

Exercise double submissions, lost browser returns and delayed or repeated notifications. For missing callbacks verify the recovery path supported by the terminal. The revised specification lists the sandbox evidence and final approval gates.

## Payment flow to document during implementation

1. The form submits the request token and customer inputs such as email, language, and acknowledgements. The payment workflow validates the token, takes the reference and amount from the registered request, and creates or reuses an attempt.
2. The selected adapter starts hosted checkout. Persist the references needed to retrieve the result and reconcile ambiguous timeouts.
3. A browser return, authenticated webhook, or reconciliation job can initiate verification. The workflow compares the provider result with the stored attempt before applying a state change.
4. A confirmed transition drives notifications. Document how state updates and notification retries behave when requests overlap or a process stops midway.

During implementation, add file and symbol references for each entry point. Document the transaction schema and migrations, payment states and permitted transitions, provider prerequisites, and recovery steps for payments stuck pending.

## Preconfigured checkout

Every checkout starts from a registered payment request. The URL provides an opaque token, and the server loads the stored business reference, amount in EUR cents, and description. Validate the token when displaying the form and when creating an attempt. Test missing and invalid tokens, expired and revoked links, modified submissions, and reopening an already paid request.

The proposed token is cryptographically random and resolves to a single registered request. Store a token hash in WordPress. Keep the booking reference, amount, and expiry in the registered record. WordPress must use those stored values for checkout and reject a conflicting registration for the same token or request ID. Compare the provider's verified result with the stored attempt before marking it paid. Encoding the reference and amount in the token would require a signature for tamper protection and would duplicate the registered data.

For invoice links, require an explicit expiry timestamp from SharePoint in the authenticated registration request. Validate and normalize the timestamp to UTC and store it with the payment request. Check it before starting a new checkout. Continue reconciling attempts created before expiry, including late provider callbacks. Confirm how the provider checkout session lifetime relates to the registered deadline.

Customers currently receive links in emailed invoices. A future customer area would make invoices and links available after sign-in. Use cryptographically random tokens, support expiry and revocation, and avoid consuming a token on a page view since mail scanners can open links. Rate-limit checkout initiation and allow a new attempt only after the previous attempt has a verified unsuccessful outcome or is safe to replace. Check booking ownership before showing invoice or payment details in the future customer area.

An optional customer comment is separate from the preconfigured description. Treat it as untrusted plain text, set a length limit, and escape it when shown in WordPress admin. Persist it on the WordPress payment record and pass it in the outgoing webhook JSON. Exclude it from provider payloads, notification messages, operational logs, and CSV exports.

### Invoice and tee-time checkout entry points

- **SharePoint collection.** Power Automate saves the token in protected state before registering `source_request_id`, `reference`, amount, currency, expiry and access terms. It sends its link after acknowledgement. Identical replay returns the same request. Investigate conflicting registration; finance handles concurrent bank transfers manually.
- **Website tee times.** On the Book action, the golf booking plugin should validate the selection, create or reuse a pending booking, and calculate the authoritative amount on the server. It then asks the Onzite Payments registration service to create or reuse the payment request and hands the browser off to the shared checkout page. The button may identify the booking or selection. The server verifies that the current visitor is entitled to act on it and owns the final reference, amount, and expiry. Review the booking plugin's hooks and slot lifecycle before choosing how to connect it. Establish who holds the slot during checkout, when to confirm or release it, and how to handle a payment verified after the hold expires.

The proposed checkout configuration selects one published WordPress page containing the payment shortcode. It can be an Etch-built page. Onzite Payments builds links from that page's permalink. Keep payment registration and token handling in one service. SharePoint reaches it through an authenticated REST route, and a same-site booking integration can call it in PHP. Neither entry point writes directly to the payment table. Registration uses a stable source and request ID so repeated Book submissions converge on one request. The stored token hash is used for lookup, and the raw token is given to the browser as part of the checkout handoff.

Both entry points use the shared verification, duplicate handling, and transaction history. Determine how a website tee-time booking obtains the booking ID SharePoint expects before sending its successful-payment event.

### Tee-time booking payments

**Idea to discuss with Onzite Golf before implementation.** Keep these settings in Onzite Golf:

1. **Enable payments.** When enabled, the payment settings become available in admin. When disabled, the existing booking flow applies.
2. **Allow temporary holds.** With payments enabled, this lets customers reserve a slot and pay later. With temporary holds disabled, payment is required to confirm the booking.
3. **Hold duration.** Available when temporary holds are enabled. Sets how long a pay-later reservation lasts, measured from when the preliminary booking is saved.

The booking popup could offer **Book and pay now** and, when enabled, **Hold and pay later**. For pay now, Onzite Golf creates a preliminary booking and hands off to Onzite Payments. For pay later, the booking popup shows the exact deadline before the golfer chooses it. The golfer can return through their customer account or a private booking link to pay before the hold expires.

Onzite Golf owns availability, hold deadlines, and release decisions. Keep the reservation needed during immediate checkout separate from the optional pay-later hold. Onzite Payments enforces the supplied expiry for starting checkout and reports the verified payment result. Discuss release behavior when a payment is unresolved at the deadline, and route verified payments that arrive after release to manual review.

For several tee-time slots booked together, Onzite Golf should hold the selected slots as one booking group and give Onzite Payments the group reference, authoritative total, and shared deadline. Onzite Payments processes one payment request for the group and reports one verified result. Onzite Golf should confirm the group together and store the Onzite payment ID against it. If the full group can no longer be confirmed when payment arrives, record the payment and flag the booking for staff review.

Evaluate the same pattern for activity and excursion bookings. A booking plugin can hold places for a departure or reserve capacity for a group, supply the booking reference, price, and payment deadline, and confirm the reservation after verified payment. Each booking plugin owns its inventory rules, including capacity, booking cutoffs, and whether pay-later holds are offered. The shared payment interface stays independent of whether the reservation is for a tee time, an activity, or an excursion.

### Same-site plugin integration contract

- **Start and hand off checkout.** For a same-site Book action, the booking plugin validates the selection, creates or reuses the pending booking, and delegates the browser response to Onzite Payments. A documented PHP entry point accepts a source identifier, stable source request ID, booking or purchase reference, authoritative amount in integer cents, currency, expiry, and optional description. Onzite Payments registers or reuses the request and performs the next navigation itself. Proceed directly to hosted checkout when all required information is available. Use the shared checkout page when the customer needs to add information or acknowledge terms.
- **REST integration.** An authenticated JSON caller can use the same registration service and receive the next checkout URL for its own client. The invoice registration route continues to acknowledge registration without starting checkout. Use server-authoritative booking and pricing data for either entry point.
- **Publish the verified result.** Onzite Payments handles the provider callback and lookup. After committing the verified paid state, record an event for the originating plugin and expose it through a documented WordPress action. Include the event ID, source identifier, source request ID, payment request ID, Onzite payment ID, provider name, available provider transaction identifiers and authorization code, final status, amount, currency, and payment time. The listener checks the source, matches the stored request, and processes each event ID idempotently.
- **Support recovery.** Keep the committed result available through a documented server-side status lookup. The integration design must cover a listener that is unavailable, reports an error, or finishes after the browser goes away. A listener failure must leave the verified payment recorded and available for reconciliation. Define retry or catch-up behavior and how operators can diagnose failed updates.

Keep the provider callback and the local plugin event separate from customer-facing redirects. A browser return can display the outcome, and the booking plugin can update its records after verified payment even if the customer never returns.

Use the Onzite payment ID as the durable cross-plugin lookup key. Store provider identifiers by their role, such as order ID, payment or transaction ID, and authorization code. Preserve their provider and environment so reconciliation can use the appropriate reference. The requesting plugin stores the Onzite payment ID and available provider references against its own booking or purchase. Keep the booking reference, payment request ID, payment ID, and delivery event ID distinct so separate payments such as a deposit and balance can be linked to one booking.

The REST route and direct same-site PHP integration use the same registration service. An optional WordPress Ability could wrap a permission-controlled operation such as status lookup if a caller needs discovery or remote invocation. Provider notifications use dedicated REST routes, and the final booking update remains asynchronous.

### One link for full or split invoice payments

Power Automate registers the total in cents, currency, expiry, and an optional split count with one opaque token. Store the split count on the payment request. A request without a split count offers full payment only. When splitting is enabled, show the currently available options and exact amounts before handing off to hosted checkout. Calculate shares in integer cents so they sum to the original total. If shares differ by a cent, show the amount assigned to the payer before checkout.

Both options draw against the same balance. At checkout, atomically recheck availability and reserve the amount. An active full checkout temporarily blocks share checkouts. Active share checkouts temporarily block full checkout but can coexist up to the number of unreserved shares. A verified full payment closes the balance. The first verified share permanently closes the original full-payment option. Failed attempts release their reservations. If the outcome is uncertain, reconcile it before releasing the reservation or allowing a conflicting checkout.

Record a unique Onzite payment ID for each verified payment and send one successful-payment event per payment to Power Automate, with a stable event ID for retries. Share payments keep the same booking reference. When the balance is settled, reopening the link shows the result without starting another checkout. This requirement applies to the SharePoint invoice flow. The proposed first onsite release uses one payment per booking group.

## Outgoing payment webhook

SharePoint is the booking system and payment register. Existing Power Automate flows receive incoming HTTP requests and automate invoice creation. Onzite Payments will send verified payment events to a configured flow endpoint. During design, map the business reference to the existing SharePoint booking or invoice fields and agree how the flow handles a reference it cannot match.

The flow maps `reference` to its SharePoint booking, records the payment and creates its tax invoice after payment. Lock the amount/date mapping and optional `customer_comment` destination against a redacted example before build.

The verified paid transition triggers a configurable outgoing webhook. The proposed delivery design is to persist the event alongside the paid transition, then deliver it asynchronously. Keep the event ID stable across retries and show delivery status to authorized staff. A delivery failure leaves the recorded payment paid. The receiving workflow must deduplicate on event ID before creating accounting records or invoices.

Use the versioned payload and per-destination allowlist in the revised specification. HTTP 200 completes WordPress delivery. Sign outbound JSON and keep secrets and comments out of operational logs.

Exercise unmatched references, duplicate callbacks, a lost HTTP 200 after receipt, and separate deposit and balance obligations for the same `reference`. Verify one posting per event and the intended tax invoice outcome.

## Developer notes in code

- Document public contracts, important inputs and outputs, externally visible side effects, and provider-specific assumptions where they are enforced.
- Explain the reason for security-sensitive checks, database constraints, retry behavior, and decisions that would be easy to misread in review.
- Update nearby notes and this guide in the same change when responsibilities or behavior change.

## Handover

Keep enough information here or in linked project documents for a new developer or agent to resume from the workspace:

- Current phase, completed work, active work, blockers, and the next actionable step.
- Approved design decisions and their rationale, unresolved decisions, and production approval status.
- Actual module and entry-point map, PHP and JavaScript targets, local WordPress setup, and sandbox setup with documented configuration names. Keep secret values outside the documentation.
- Commands to run checks, the latest results, known gaps, and any outstanding security review findings.

The [architecture review memo](ARCHITECTURE-REVIEW.md) documents the earlier alternatives. Revision 2 governs v1. Direct checkout integrations such as Golf remain exploratory. Merchant and sandbox evidence, implementation and production approval remain outstanding.
