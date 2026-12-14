# Working on Onzite Payments

Read [README.md](README.md) for the project brief and [the approved v1 specification](docs/superpowers/specs/2026-12-07-payment-api-design.md) for current requirements. The owner approved Revision 2 for implementation planning. Treat earlier proposals as background where the approved contract supersedes them.

## Standing review instruction

Start with [the handover guide](docs/START-HERE.md) and [decision register](docs/DECISIONS.md). Respect the standalone v1 feature freeze. Record new decisions, unresolved trade-offs and deferred work with the relevant scope and verification status. Keep the entry-point map and test instructions current when changing either. Preserve historical evidence separately from current behaviour.

Give an independent recommendation on the user's design proposals. Push back when a viable alternative offers a material advantage. Explain the trade-offs in security, reliability, complexity, or maintainability, and identify what evidence could change the recommendation. Treat unresolved choices as open for the user to evaluate.

## Superpowers workflow

Use the [official Superpowers framework](https://github.com/obra/superpowers). Read the installed instructions for each skill you use. This project policy scales the work to the consequences of failure. Leave shared skill files unchanged.

### Choose the level before starting

Use the highest applicable level, even for a one-line edit. Reassess if the scope changes. A task brief can name the level and acceptance check in one sentence.

| Level | Examples | Required process |
|---|---|---|
| **Light** | Documentation corrections, ordinary labels, cosmetic CSS with no change to behaviour, consent, accessibility or financial meaning | Edit directly. Review the diff and verify the result, such as links, rendered layout or keyboard access. No separate design or plan. |
| **Standard** | Bounded behaviour within an approved design, such as a display preference or notification template using approved fields | Use a short plan with acceptance criteria. Write a failing test, implement the smallest fix, run regression checks and review the diff against the design. Reuse an existing plan or record the steps in the task brief. |
| **Critical** | Money, order allocation, concurrent writes, retries, recovery, credentials, permissions, payer data, provider verification, production delivery, schema migrations or financial contract changes | Apply the full workflow below. Require independent security and correctness review, regression evidence and applicable integration checks before sign-off. |

### Apply the workflow proportionally

1. **Requirements and approval.** Reuse approved decisions and plans. For new functionality or a material design change, use brainstorming, record options, trade-offs, security requirements and acceptance criteria in `docs/superpowers/specs/`, and obtain owner approval before coding. Reopen only affected decisions. Verify current official provider documentation when changing provider behaviour. Compare providers only if selection is reopened.
2. **Planning.** For critical work use `superpowers:writing-plans` after approval when a plan is missing or needs revision. Include failure, recovery and sandbox checks. Keep tasks small and ownership clear. Parallelise only independent work. Pause consequential uncertainties for the owner and continue safe unrelated work.
3. **Implementation.** Use `superpowers:test-driven-development` for behaviour changes and `superpowers:systematic-debugging` for unexplained failures. Cover relevant money, matching, signature, state, concurrency and duplicate cases. Never weaken a test to meet a deadline.
4. **Review and verification.** Use the code review skills for implementation review and evaluate findings on their merits. Apply `superpowers:verification-before-completion` at every level. Focused checks guide development. For code changes the integration owner runs both [project suites](docs/START-HERE.md#local-checks-from-a-fresh-checkout) on the combined revision before sign-off. Workers report their own evidence and pending checks. Reuse applicable results only for unchanged inputs. Report failures and unverified boundaries explicitly.
5. **Release.** Local completion and production readiness are separate. Blocked provider checks stay open on the [staging checklist](docs/STAGING-CHECKS.md). No level waives the production approval rules below.

## Implementation policy

**Owner-approved Redsys verification exception (8 December 2026).** A correctly signed server-to-server Redsys `MerchantURL` sale notification is sufficient to mark the payment verified, display the receipt and notify SharePoint without a separate pull lookup. Pin the signature version and credentials to the stored terminal/environment. Match merchant, terminal, merchant order, amount in cents, EUR (Redsys `978`), sale type `Ds_TransactionType = "0"` and success response `0000–0099` to the saved attempt. Commit duplicate-safe evidence before acknowledging Redsys. Browser returns and elapsed time cannot authorize a financial transition. If the callback is missing, keep the attempt unresolved until a bank-supported lookup or audited portal reconciliation establishes the outcome. Require terminal-proven final unpaid closure before creating a replacement order. The independent verification requirement for other providers and all production approval gates remain in force. [Public API specification](docs/superpowers/specs/2026-12-07-payment-api-design.md)

- Review Botón Pago Redsys only for diagnostic context and regression scenarios, including paid transactions shown as interrupted and rapid duplicate submissions. Develop the architecture and code independently using current provider documentation. Do not copy or adapt its code, architecture, or payment flow.
- Apply the one-release-behind policy using the previous stable PHP minor branch and the previous published ECMAScript edition as the working interpretation. Use current security patches on the selected PHP branch. Confirm the exact targets during implementation planning against the official release lists, GridPane and WordPress compatibility, and target browser support. If the preceding release cannot be supported securely, raise the conflict before choosing a different target. [PHP supported versions](https://www.php.net/supported-versions.php) · [ECMAScript editions](https://ecma-international.org/publications-and-standards/standards/ecma-262/)
- Follow the official WordPress developer guidance and coding standards. Prefer native WordPress APIs and minimal runtime dependencies. [Plugin Handbook](https://developer.wordpress.org/plugins/) · [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/) · [WordPress Security Handbook](https://developer.wordpress.org/apis/security/)
- Keep modules focused and dependencies explicit. Add concise PHPDoc, JSDoc, or inline developer notes where contracts, side effects, security decisions, or retry and concurrency behavior need explanation. Update the notes when the behavior changes.
- Use native WordPress REST routes for asynchronous HTTP interfaces and inbound provider callbacks. Skip `admin-ajax.php` handlers.
- Keep the [Developer Guide](docs/DEVELOPER.md) current with implementation changes. Record the current state, decisions, open work, and verification evidence so another developer or agent can resume from the workspace.

## Production approval

Keep the existing live Redsys payment flow in service during development and validation. Obtain explicit user approval before using production credentials, processing live payments, or deploying.

Before requesting production approval, vet the release through security-focused code review, automated checks, and end-to-end testing in the provider sandbox. Verify authorization, input validation and output escaping, secret handling, webhook authentication, the applicable provider verification rule above, duplicate handling, and recovery after timeouts or delayed callbacks. Record verification evidence and resolve any release-blocking findings before deployment.
