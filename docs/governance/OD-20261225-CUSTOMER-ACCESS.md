# OD-20261225 — Reopen the Customer Portal

Owner decision, 2026-12-25 (Asia/Aden). Explicitly supersedes the customer-account deferral and customer-portal access provisions of `OD-20261221-RELEASE-ACCESS` and the customer access/payment deferral in `OD-20261221-STOCK-FUNDING`. All unrelated provisions in those decisions remain in force.

- Reopen customer-account registration, authentication, and the existing customer self-service portal, including profile/security operations, wallet and transaction views, recharge-request submission/tracking, card catalog and purchase through the customer's internal wallet, and purchase history. The existing customer routes and UI are authorized for use; this is not merely a future-feature test opt-in.
- Customer card purchases continue to use the existing authoritative wallet/ledger flow and exact `DECIMAL(18,4)` monetary precision. A recharge request records a request for review; it is not proof of payment or an automatic wallet credit. Any approval/funding must continue through authorized administrative controls with actual funding evidence and the existing audit/ledger requirements.
- This decision does not authorize external payment-gateway integration, server-side payment capture, direct checkout against an external payment method, customer refunds, unused-balance refunds, breakage revenue, changes to consumption-based revenue recognition, or retroactive accounting changes. Existing prohibitions and financial controls remain binding.
- Sales-agent access, registration, allocation, sales and commission writes remain disabled. The customer decision does not enable an agent route or role.
- Preserve customer data, existing feature code, RADIUS/roaming/accounting behavior, and all other role boundaries. No production deployment or security/financial acceptance is implied by this source decision; release evidence, security review, and the established CI/release gates are still required.

Approval was explicitly given by the repository owner in the 2026-12-25 conversation: “Open the full portal, including wallet recharge requests and card purchases, under a new decision superseding both previous decisions.”
