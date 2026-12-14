# Proposal for using Superpowers in proportion to risk

**For the project lead or development agent reviewing this proposal**

Please assess whether this approach fits your project. The aim is to spend less time repeating planning and more time verifying changes where a mistake would matter. If adopted, record the policy in your project's `AGENTS.md` or equivalent. Keep shared Superpowers skill files unchanged.

## Choose the process by asking what could go wrong

| Level | When to use it | What the developer should deliver |
|---|---|---|
| **Light** | A typo, broken documentation link or cosmetic change with no behavioural consequence | Make the edit, inspect the diff and check the result directly. A separate design document adds little here. |
| **Standard** | A bounded change within an approved design, such as a saved display preference | State the expected outcome and a failure case. Use a short plan, write a failing test, implement, run regression checks and review the result. The task brief can hold the plan. |
| **Critical** | A mistake could expose data, grant access, lose records, duplicate a payment or disrupt a live integration | Use the full applicable workflow. Confirm design approval, document the plan and recovery path, test failures and retries, obtain independent review and verify the combined change in the relevant environment. |

Choose the highest applicable level. Size is a poor proxy for risk. Changing the colour of an ordinary heading may be Light. Changing one line that hides a payment warning or bypasses an access check is Critical. Escalate as soon as the impact changes.

## Reuse work without losing assurance

- Read the approved design and relevant code first. Reopen a decision only when evidence, requirements or assumptions have changed. Explain what changed and why it matters.
- Use brainstorming for genuinely open design choices. Obtain approval for material changes before implementation. Keep approved decisions distinct from ideas under consideration.
- Use test-driven development for behaviour changes. Investigate unexpected failures systematically. Preserve the failing case as a regression test when practical.
- Give each parallel task a clear owner, file boundary and acceptance check. Name the person or agent responsible for the combined run. Avoid duplicate full runs on identical inputs when project rules allow shared evidence.
- Pause work that depends on a consequential unresolved choice. Give the owner the evidence, options and recommendation. Continue independent work where safe.
- Verify before claiming completion. Distinguish local tests, simulated integrations, genuine external checks and production approval. A blocked external check remains open.
- Update the relevant code notes and handover record with the change. Keep one authoritative decision history and link to it from task briefs.

## Example task brief

> **Standard · Remember the operator's list filter.** Use the approved user preference design. Verify that the filter survives a reload, another operator cannot inherit it and a deleted option falls back safely. Stop for review if the change affects which records an operator is authorised to see. The integration lead owns the combined test run.

## Feedback requested

1. Which changes in your project should always be Critical, even when small?
2. Which existing design, test or review requirements must remain mandatory?
3. Who verifies the combined revision, and where should they record unresolved checks?

If you adopt this, try it on a small batch. Compare time spent planning and reviewing, repeated test runs, rework and defects discovered after sign-off. Adjust the examples and thresholds using that evidence. Keep security, privacy and release safeguards in force throughout.
