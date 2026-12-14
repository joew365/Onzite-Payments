# Task 20 · Aggregate reporting

Use the [reporting contract](../specs/2026-12-14-20-reporting-abilities.md). Critical due to administrator access and financial data.

1. Reproduce missing reports through the WordPress registry. Cover invalid inputs, capability checks, schema mismatch and disclosure.
2. Register the three read-only reports, reuse health metrics and add the UTC receipt aggregation. Test UTC boundaries, day with no payments, multiple receipts, unrelated events, both environments and missing data.
3. Check Novamira discovery metadata, schemas and errors. Review the combined changes independently. Run the combined suites and record pending staging checks before handoff.
