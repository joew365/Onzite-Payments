# Working on Onzite Payments

Read [README.md](README.md) for the project brief and [the approved v1 specification](docs/superpowers/specs/2026-12-07-payment-api-design.md) for current requirements. The owner approved Revision 2 for implementation planning. Treat earlier proposals as background where the approved contract supersedes them.

## Standing review instruction

Start with [the handover guide](docs/START-HERE.md) and [decision register](docs/DECISIONS.md). Respect the standalone v1 feature freeze. Record new decisions, unresolved trade-offs and deferred work with the relevant scope and verification status. Keep the entry-point map and test instructions current when changing either. Preserve historical evidence separately from current behaviour.

Give an independent recommendation on the user's design proposals. Push back when a viable alternative offers a material advantage. Explain the trade-offs in security, reliability, complexity, or maintainability, and identify what evidence could change the recommendation. Treat unresolved choices as open for the user to evaluate.

## Superpowers workflow

Use the [official Superpowers framework](https://github.com/obra/superpowers) and read the installed skill instructions when applying them. This file records how to use the framework for this project.

1. **Brainstorming and requirements.** Explore the WordPress payment flow and compare Redsys, PAYCOMET, and Revolut. Verify current official provider documentation before implementation. Agree with the user on the provider scope, the source of the payable amount, the architecture, and testable acceptance criteria.
2. **Design approval.** Record the chosen approach, trade-offs, security requirements, and unresolved dependencies. Put the design in `docs/superpowers/specs/` once the approach is agreed. Obtain the user's design approval before scaffolding or writing implementation code.
3. **Implementation planning.** Apply `superpowers:writing-plans` after design approval. Break the work into reviewable steps with explicit sandbox verification.
4. **Test-driven development.** Apply `superpowers:test-driven-development` during implementation. Cover money parsing, order matching, signature checks, payment state transitions, and duplicate handling as the related behaviors are implemented.
5. **Debugging and review.** Apply `superpowers:systematic-debugging` to investigate failing tests or unexpected behavior. Use the code review skills to check the implementation against the approved design and resolve findings on their merits.
6. **Verification.** Apply `superpowers:verification-before-completion`. Run the relevant automated checks and verify the agreed acceptance criteria in the provider sandbox before reporting readiness.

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
