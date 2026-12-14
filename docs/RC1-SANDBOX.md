# Onzite Payments 1.0.0-rc1 · First Sandbox test

This ZIP is for isolated WordPress testing. It contains the plugin, admin screens and checkout assets. Keep the existing live payment page in service. No Golf, Portal, Etch, WooCommerce or live SharePoint connection is needed.

## Before activation

1. Obtain John's explicit authorization for the staging build, window and external checks. Coordinate a test window on staging.onzite.golf with the Portal and Golf testers. Payments was last reported deactivated. Record the current version and take a fresh backup. Keep the previous ZIP and a rollback window. Preserve existing pending payments, delivery queues and audit records. Do not uninstall or reset the counters to start over. Verify the restore is complete, including attempts, payments, evidence and events. If records may be missing, stop and use an isolated clean copy.
2. Check PHP 8.5 with mysqli, OpenSSL and mbstring, HTTPS, InnoDB and working WordPress REST routes. Keep outbound mail intercepted. Remove any copied production credentials, endpoints and production delivery switches from staging. Disable any real receiver before allowing cron to run.
3. Use **Plugins → Add Plugin → Upload Plugin** with the ZIP. Replace the existing plugin if prompted and activate only for the agreed window. Confirm the yellow **SANDBOX** bar, then open **Tools → Onzite payment health**. Investigate storage warnings before issuing orders.

## Configure the checkout

1. Publish one HTTPS page with the shortcode `[onz_payments]`. Select it under **Settings → Onzite Payments → General**. Fill in the merchant and support details. Keep staff email blank for this check. Review **Legal & Information**, translations and the acknowledgement setting. Confirm that the cancellation, refund and privacy information is accessible.
2. Under **Redsys**, verify Sandbox merchant `263100000` and terminal 40 against the current test account. Confirm the test signing key and a reserved four-digit order prefix are provisioned outside the ZIP. Do not reuse the previous `7849` series after a restore without checking every issued order. Use only a confirmed terminal timezone. Leave `final_unpaid_evidence` absent or an empty array. If SharePoint is provisioned, select **Paused** for a dedicated Sandbox destination before issuing any link. Verify no real endpoints exist. On a clean isolated site without the module, no SharePoint events will be saved.
3. Exclude checkout routes from caches, analytics and recording tools. With dummy query values first, verify clean redirects, no-store, no-referrer and log redaction at every layer. Verify the exact Sandbox notification route is reachable without an interactive challenge. Keep signature verification enabled. Verify visible terms, cancellation and privacy links before Pay. Keep the checkout and all outstanding link paths published, unchanged and protected during the test.

## Create one test payment

The bare page has no payable amount. Use a fresh registered invoice link. If the restored site lacks its registration setup, the deployment administrator must supply the `onz_payments_registration_config` filter, Sandbox REST source with dedicated user and register/status permission, merchant limit, active invoice key ID and protected key, plus the test terminal configuration. See the [Developer Guide](DEVELOPER.md). Never paste keys into page content.

1. The test caller stores a new unique source request ID and a token made from 32 random bytes encoded as unpadded base64url. Register a synthetic invoice with `POST /wp-json/onzite-payments/v1/requests` using the dedicated WordPress Application Password over HTTPS. Include a nonblank `reference` such as `RC1-TEST-01`, plus a future RFC 3339 expiry, `total_cents` of 1235, EUR and invoice_link access. Save the returned request ID. A lost response requires replaying the identical request with the same token.
2. Before a hosted attempt, obtain fresh confirmation that the Redsys simulator is available. The previous failure was attributed to the simulator. No retest is implied by this build. Open the selected checkout page with `?token=<stored-token>` privately. Expect €12.35 and a clean redirect. Use an official Redsys Sandbox card only. Verify a single order in payment history. If the simulator still returns SIS0754 or 9754, stop and retain the order number and redacted result. Do not keep creating attempts.
3. On success check for one verified payment before pressing Continue, then confirm the receipt after return. A browser return or an HTTP 200 on its own does not prove a sale. Leave unresolved attempts for reconciliation. Never retry a pending charge manually.
4. Record the redacted outcome, reconcile all outstanding orders, then return staging to its agreed state. Do not deactivate the callback handler with orders still awaiting notification. For rollback, stop new starts first and follow the [restore procedure](DEVELOPER.md#restore-and-recovery-checks).

The [staging checklist](STAGING-CHECKS.md) covers the remaining provider and receiver tests. Passing this smoke test does not authorize live payments.
