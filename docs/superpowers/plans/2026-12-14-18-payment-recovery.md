# Task 18 · Same-link recovery

Critical follow-up to the [approved retry design](../specs/2026-12-14-18-payment-recovery.md). Use synthetic fixtures, reproduce failures before fixes and rerun each focused test.

1. Harden the Redsys terminal proof check across attempt creation, notification and portal reconciliation. Test malformed, changed and missing evidence, conflicting authorization, qualified closure, replay and late sale.
2. Improve the authorized checkout waiting state and safe status refresh in all checkout languages. Check a fresh browser, retry form, pending and paid outcomes, and minimal return-only access.
3. Give authorized payment case investigators bounded evidence and instructions. Test missing and irrelevant observations, isolation and escaping.
4. Add the approved read-only Redsys history result, dropdown and filtered CSV. Test time boundaries, matched codes, receipt precedence, filter and nonce scope, pagination and isolation.
5. Review the combined diff independently. Run full unit and integration suites, syntax and whitespace checks. Record gaps and sandbox checks. Require terminal proof separately for cancellation, timeout and other declines before enabling any retry code. Keep unqualified historical attempts pending.
