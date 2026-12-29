# AGENTS.md — Wi-Fi Roam (تجوال واي فاي) Repository Engineering Rules

## Authoritative Governance (Precedence Order)
- Operational charter (subordinate to approved owner decisions and rules): `docs/governance/AI-PROJECT-INSTRUCTIONS.md` (reconciled operational instructions for all AI agents working on this repository).
- Latest identity decision: `docs/governance/OD-20261227-IDENTITY-MIGRATION.md` defines the legacy username transition and approved recovery channels. It does not change financial or other role boundaries.
- Latest owner decision: `docs/governance/OD-20261225-CUSTOMER-ACCESS.md` reopens the existing customer portal and supersedes only the customer restrictions in earlier decisions; agent-sales prohibitions and unrelated controls remain in force.
- Account lifecycle and remediation records: `docs/governance/OD-20261228-STEP03-ACCOUNT-LIFECYCLE.md` and `STEP04-FUNDING-EVIDENCE.md` / `STEP05-SETTLEMENT-DATABASE.md` / `STEP06-RADIUS-SESSION-INTEGRITY.md`; verify current evidence, do not treat these as independent owner decisions.
- `docs/governance/OD-20261221-STOCK-FUNDING.md` defines administrative funded stock approval without a sale.
- `docs/governance/OD-20261221-RELEASE-ACCESS.md` continues to govern partner/agent boundaries and applies to customer access only where not superseded by OD-20261225.
1. `docs/governance/Wi-Fi-Roam-Approved-Owner-Decisions-EN-v1.2.txt` (`OD-20261220`, `OD-20261220-HOTSPOT`)
2. `docs/governance/Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt` (`LP-01`–`LP-07`)
3. `docs/governance/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.3.txt`
4. `docs/governance/Wi-Fi-Roam-Technical-Specification-v2.3.txt`
5. `docs/governance/Wi-Fi-Roam-Master-Development-Roadmap-v2.3.txt`
6. `docs/TRACEABILITY_MATRIX.md` (all 275 canonical steps across Phases 00–29)

## Non-Negotiable Technical & Business Invariants
- **Licensing (ADR-008)**: Owner-Controlled Source-Available (`All Rights Reserved`, NOT MIT). Do not replace `LICENSE` with an OSI license.
- **Layered Modular Monolith Architecture**: Preserve the layered structure (`backend/routes/api/{public,authenticated,internal}/` with `infra/tests/route-contract-integrity.py`, `backend/app/Modules/`, `frontend/src/portals/`, `frontend/src/features/`, `frontend/src/components/`, `frontend/src/api/`). MariaDB/InnoDB is authoritative.
- **Official Brand Identity**: Use exclusively the 30 canonical optimized image assets under `frontend/public/assets/branding/defaults/`, locally hosted Cairo/Tajawal fonts under `frontend/public/assets/fonts/` and approved design tokens (`#0F766E` / `#D97706`). Do not reintroduce legacy `.jpg` branding assets or dead legacy asset references; keep `infra/scripts/verify-vis-gates.py` passing.
- **Accounting & Currency (ADR-009)**: `DECIMAL(18,4)` internal precision; **exactly 2 decimal places** for `YER` display using English digits (`0-9`); zero hardcoded commercial tariffs.
- **Sales & Refunds (ADR-010 / ADR-011; OD-20261225)**: Agent registration, allocation, sales and commission writes remain disabled. The approved customer portal may purchase cards only through its internal wallet and submit recharge requests for review with verified receipt attestation. No external payment gateway, payment capture, direct external checkout, customer/unused-balance refunds or breakage revenue; authorized voucher cancellation is access-state only.
- **Package Models (ADR-012)**: Support `DATA_ONLY`, `TIME_ONLY`, `COMBINED`, `DATA_UNLIMITED` with separate `unlimited_speed` boolean; keep `TIME_ONLY` and `DATA_UNLIMITED` fail-closed by default until owner commercial approval.
- **RADIUS Accounting `[N]`**: `Acct-Interim-Interval = 300` seconds (5 minutes); real RFC 5176 `radclient` Disconnect-Request transport with zero shell interpolation.
- **HotSpot Login Page Management (`LP-01`–`LP-07`)**: Zero raw JS/HTML/CDN injection, immutable encrypted `ORIGINAL_BASELINE` backup before first modification, canary-first rollout, separate desired vs observed state, full original restoration.
- **Backup & Recovery (ADR-013)**: Encrypted AES-256-CBC full backups every 6h (max 20 verified copies, prune oldest ONLY AFTER replacement verified), Asia/Aden + UTC English-digit filenames, MariaDB binlogs shipped <= 15m (RPO <= 15m, RTO <= 60m), narrow-scope Google Drive OAuth 2.0 (`drive.file`), never delete backups on disconnect/account change, never report local-only backup as external success.
- **Truthful Reporting**: Never fabricate test results, CI passes, hardware qualification, or external provider proof. Distinguish mocks/local checks from real integration, VPS, RouterOS, Google Drive, and production evidence.

## Test Maintenance & Consolidation Policy (Mandatory)
Full specification and execution gates live in `docs/TESTING.md` (Sections 5–6). All agents MUST enforce:
1. **Update Existing Domain Test Files First**: When implementing any new feature, bug fix, refactor, or step, add new test cases, edge cases, and regression assertions directly to the existing test file(s) covering the affected domain/module/portal rather than creating phase-named, ticket-named, or single-case files.
2. **Strict Criteria for New Test Files**: Create a separate test file ONLY when introducing a genuinely new domain/module, requiring a fundamentally different execution/isolation model (e.g., multi-connection concurrency, real binary transport, serial-only execution, browser E2E), or splitting an oversized file cleanly by sub-domain (never by step or date).
3. **Domain-Based Consolidation Without Weakening**: When consolidating/optimizing test suites for speed, group fragmented files by domain while keeping every individual test method independent. Never merge unrelated scenarios into one test method, never delete/skip/weaken assertions, preserve strict per-test isolation, and guarantee post-change test counts `>=` baseline with recorded before/after proof.
