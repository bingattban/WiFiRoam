# Wi-Fi Roam — Requirements Specification (Phase 01)

- **Document Version**: 1.3
- **Date**: 2026-12-23
- **Roadmap Coverage**: Phase 01 (Steps 01.1–01.11)
- **Governing Baseline**: `OD-20261225-CUSTOMER-ACCESS.md` (customer scope only), `OD-20261221-STOCK-FUNDING.md`, and `OD-20261221-RELEASE-ACCESS.md` (all remaining scope) > `Approved-Owner-Decisions-EN-v1.2.txt` (`OD-20261220`, `OD-20261220-HOTSPOT`) > `Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt` (`LP-01`–`LP-07`) > `Wi-Fi-Roam-Technical-Specification-v2.3.txt` (`A01`–`A46`, including corrected `A13`)

---

> **Governance Note (`OD-20261220` / `OD-20261220-HOTSPOT`)**: This document defines owner-approved requirements and acceptance boundaries for Phase 01. It is requirements specification work, not standalone proof of physical router qualification or production deployment authorization.

## 1. Product Vision & Traffic Path (Step 01.1 | A04)

Wi-Fi Roam (**تجوال واي فاي**) is a centralized cloud authorization, quota accounting, and financial clearing platform that enables independent MikroTik HotSpot networks to accept a single unified Internet voucher. A customer **obtains a unified voucher externally** (through authorized physical points of sale, partner outlets, or sales agents—never via direct online purchase on this server) and uses its **single centralized remaining data allowance, connection time, and calendar validity** across any participating independent network.

- **Single Central Balance Invariant**: A 10 GB unified voucher represents **one central 10 GB (`10,000,000,000` bytes) balance shared across all participating networks**—never 10 GB per network.
- **Data Plane (Local Internet Egress — Zero Cloud Proxy)**: Every subscriber's Internet traffic exits directly through the local participating network's MikroTik router and local ISP connection. **The central cloud server is NOT a subscriber Internet gateway** and never proxies or carries customer Internet traffic.
- **Control, Authentication & Accounting Plane (Centralized Cloud)**: Voucher validation, RADIUS authorization decisions, atomic quota reservation, cumulative usage accounting, session tracking, partner statements, and double-entry financial clearing run centrally over an encrypted management VPN.

```text
DATA PLANE (Local Internet Egress — Zero Cloud Proxy):
  [Subscriber Device] <---> [Partner MikroTik Router (v6/v7)] <---> [Partner Local ISP] <---> [Internet]

CONTROL, AUTHENTICATION & ACCOUNTING PLANE (Separate Cloud Path):
  [Partner MikroTik Router] <=== Encrypted VPN (WireGuard v7 / IKEv2 v6) ===> [FreeRADIUS (rlm_rest)] <---> [Laravel 12 + MariaDB]
```

### Reference Roaming Use Case (10 GB Unified Voucher)
1. A customer externally obtains a unified **10 GB** (`10,000,000,000` bytes) voucher (no customer account or phone app required).
2. Connects to **Network A**: authenticates against the central server, browses via Network A's local ISP, consumes **3 GB** (`3,000,000,000` bytes) → session closes & reconciles → central remaining balance = **7 GB**; Network A earns entitlement for **3 GB**.
3. Roams and connects to **Network B**: uses the same voucher, consumes **2 GB** (`2,000,000,000` bytes) via Network B's local ISP → session closes & reconciles → central remaining balance = **5 GB**; Network B earns entitlement for **2 GB**.
4. Roams and connects to **Network C**: consumes the final **5 GB** (`5,000,000,000` bytes) → central remaining balance = **0 GB** (voucher transitions to `EXHAUSTED`); Network C earns entitlement for **5 GB**.
5. Attempts to connect at **Network D**: central authorization returns **`Access-Reject`** (`0 GB` remaining; zero credit to Network D).

> **Current Release Boundary Note (`OD-20261225-CUSTOMER-ACCESS` / `OD-20261221-RELEASE-ACCESS` / `OD-20261221-STOCK-FUNDING`)**: Unified vouchers are issued/printed by authorized administration and funded via verified stock-funding attestation. Customer registration and the existing self-service portal, including internal-wallet card purchases and recharge requests for review, are approved. Recharge requests are not payment proof or automatic wallet credits. External payment capture/gateways, external checkout, customer refunds and breakage revenue remain prohibited. Agent registration, allocation, sales, commission writes and agent access remain disabled.

### Failure Paths & Non-Interference Guarantees (Step 01.1 | A04)
- **Central Server or Management VPN Unreachable**: New unified-voucher logins fail closed (`Access-Reject` / timeout) with zero unfunded grant issued; each partner router's **independent local vouchers**, **original local login page**, and **local ISP Internet egress** continue operating without interruption.
- **Exhausted / Expired / Unfunded Voucher**: Central FreeRADIUS + Laravel authorization returns `Access-Reject` immediately; no local data-plane session is opened and zero serving-network entitlement is created.
- **Active or Unresolved Grant on Another Network**: Attempting concurrent login while a prior grant is `ACTIVE` or `UNRESOLVED` fails closed (`Access-Reject`) until the prior session is closed and reconciled.
- **Zero Cloud Subscriber Traffic**: Under all normal and failure conditions, the management VPN (`WireGuard v7` / `IKEv2 v6`) carries control/RADIUS/Connector traffic only—never subscriber Internet packets.

---

## 2. Central Administration Functional Requirements (Step 01.2 | A10, A12, A42, Q23–Q29, LP-01)

All administrative workspaces (Administration, Finance, Support, Monitoring, Backup & Recovery, Login Page Management, and restricted Updater) reside in **one modular bilingual web application** segmented strictly by **server-side RBAC roles and permissions**. Having a UI navigation item never grants authorization on its own; every API endpoint and action enforces server-side policy checks.

### 2.1 Central Administration Functional Inventory
1. **Operators & Role Administration**: Manage central operator accounts, enforce mandatory TOTP MFA for privileged roles, assign least-privilege RBAC roles, and audit every role or credential change.
2. **Partner & Network Administration**: Onboard, verify, suspend, or transfer partner organizations; register multiple independent networks per partner while preserving historical network ownership for financial attribution.
3. **Router & Connector Administration**: Register multiple MikroTik routers (`RouterOS v6` and `v7`) per network with unique NAS identities, per-device RADIUS secrets, encrypted VPN peer configs, compatibility checks, and per-router HotSpot profile inventory.
4. **User & Guest Support Administration**: Support direct guest vouchers via scoped lookup (without creating fabricated customer records) and administer optional registered customer accounts and their voluntary voucher associations.
5. **Package Administration**: Create and version data-only, time-only, combined, and data-unlimited packages with independent calendar validity, configurable upload/download speeds, and policy flags (keeping `time-only` and `data-unlimited` commercial activation fail-closed until explicitly approved).
6. **Voucher & Batch Administration**: Generate voucher batches across all three credential modes, manage lifecycle states (`GENERATED`, `AVAILABLE`, `SOLD_ISSUED`, `ACTIVE`, `EXHAUSTED`, `EXPIRED`, `SUSPENDED`, `CANCELLED`), control secure printing/QR/CSV export, and audit revocations with mandatory reason codes.
7. **Session Supervision & CoA**: Inspect active, historical, and `UNRESOLVED`/`UNCERTAIN` sessions, issue authorized RADIUS `Disconnect-Request` (PoD/CoA), and run conservative reconciliation without blind quota release.
8. **System Settings**: Configure versioned platform defaults (`YER` with 2 displayed decimals, `Asia/Aden` accounting timezone, `UTC` storage, `300`-second interim accounting interval, stale-session thresholds, and feature flags) with full audit trails.
9. **Stock Funding Attestation, Issuance & Sales Boundaries (`OD-20261221`, `OD-20261225`)**: Record authorized stock-funding attestations (`voucher_stock_fundings`: atomic balanced cash/deferred liability, idempotent, zero `sales_orders`/`sold_at`/agent side effects), manage voucher printing, and enforce pre-funded `promotional_budget` caps (fail-closed). Customer portal access and internal-wallet card purchases are approved by `OD-20261225`; agent registration/allocation/sales/commission writes and agent portal access remain disabled.
10. **Finances, Tariffs, Statements & Reporting**: Configure versioned shared/per-network/per-package tariffs and platform/agent commissions (no hardcoded commercial rates), inspect the append-only double-entry ledger, review/reconcile/archive 4-state monthly partner statements, record 3-state payments (`UNPAID`/`PARTIAL`/`PAID`), post linked adjustments/reversals, manage anomaly payout holds, and generate operational/financial PDF & Excel reports.
11. **Monitoring & Audit Logs**: Monitor service, router, queue, accounting, and backup health indicators, and inspect append-only redacted audit logs.
12. **Backup & Recovery (`OD-20261220` | `Q23–Q29`)**:
    - Dedicated role-restricted **Backup & Recovery** section in the existing administration SPA (no arbitrary shell or Docker API exposure).
    - **Google Drive OAuth 2.0** primary optional external destination using narrow scopes (`drive.file`), with connect, disconnect, and change-account actions that protect existing backups (no implicit deletion on disconnect/change, no password capture, tokens encrypted at rest, no secrets in repo/logs/UI, no public links).
    - Automatic and manual backups with automatic pre-transfer encryption (no per-run password prompt) and recovery key material stored independently of the primary VPS and GitHub.
    - Default **6-hour** full backup schedule (`4/day`) and **20** verified full snapshots cap (configurable by admin within cap and recovery targets); oldest verified snapshot pruned **only after** the new replacement is verified at destination; incomplete staging artifacts never count toward the 20 retained snapshots.
    - Snapshot naming includes local `Asia/Aden` weekday/date/time plus unambiguous `UTC` timestamp/unique identifier using Western/English digits `0–9`.
    - Display real provider used/available quota (or explicit `unknown` when unavailable—never invented figures), separate last-verified local vs. external timestamps/status (never mark local-only as external success), pending/failed/degraded states, and audited actions.
    - Free storage quota only unless owner explicitly approves paid storage; safe failure preserving valid local copies when external quota/auth/upload fails.
    - Continuous or `<= 15`-minute off-server MariaDB binary-log shipping with verified chain and recovery checkpoint (tracked separately from the 20 full snapshots) targeting **RPO `<= 15` minutes** and **RTO `<= 60` minutes** including post-restore accounting reconciliation (certified only by a verified isolated recovery drill).
13. **Verified Platform Updates**: Restricted admin-panel Updater verifying artifact checksums/provenance with safe rollback and zero unverified deployments.

### 2.2 Login Page Management — Central Admin & Per-Router Inventory (`OD-20261220-HOTSPOT` | `LP-01`)

Login Page Management is integrated directly into the existing central administration SPA—**not** as a separate application or duplicate portal—and shares one centralized service, Connector, server-side RBAC policy, event log, and per-router/profile audit store.

- **Navigation & Route Sketch**:
  - **Networks** navigation group → **`Login Page Management`** (`/admin/networks/login-pages`) with three tabs:
    1. **Design** (`design`): Preview, edit branded router-local unified login page assets/copy/button placement template, save draft, and approve versioned release.
    2. **Publish to Networks** (`publish`): Select qualified, consented target `(network_id, router_id, hotspot_profile_id)`, preview exact diff, publish to one router/profile or an authorized fleet, and run post-publish verification.
    3. **Versions & Recovery** (`versions`): View installed vs. desired version per router/profile, restore previous approved release, remove unified button, or restore immutable original router HotSpot files/settings.
  - **Router Details** screen (`/admin/networks/:networkId/routers/:routerId`) → **`Login Page`** tab: Scoped to that exact router and selected `hotspot_profile_id`, offering `Preview`, `Add Button`, `Update`, `Move Button`, `Hide Button`, `Show Button`, `Remove Button`, `Restore Original Page`, live deployment status, and per-router deployment history.

#### Login Page Management Action, Target, Permission & Result Matrix (`LP-01`)

| Action | UI Entry Point | Exact Scope / Target | Required Server-Side Permission | Required Result & Audit Artifact |
| :--- | :--- | :--- | :--- | :--- |
| Preview design / exact diff | Design tab & Router Details → Login Page | Draft/Release + `(router_id, hotspot_profile_id)` | `login_pages.view` | Renders read-only preview & minimal reversible patch diff; zero router mutation |
| Edit & save draft | Design tab | `login_page_draft_id` | `login_pages.design.edit` | Saves validated versioned draft; immutable audit event |
| Approve release version | Design tab | `login_page_release_id` | `login_pages.release.approve` | Freezes checksummed release manifest eligible for publishing |
| Target selection & compatibility check | Publish to Networks tab | Qualified consented `(router_id, hotspot_profile_id)` set | `login_pages.publish` | Blocks unqualified/unconsented/unsupported routers fail-closed |
| Publish (one or fleet) | Publish to Networks tab | 1 or N consented `(router_id, hotspot_profile_id)` | `login_pages.publish` | Verifies pre-change encrypted baseline backup, uploads isolated assets, patches button, verifies local + unified paths, records observed version |
| Verify deployment | Publish tab & Router Details → Login Page | `(router_id, hotspot_profile_id)` | `login_pages.verify` | Confirms observed files, checksums, button presence, and local/unified paths |
| Add / Update / Move / Hide / Show button | Router Details → Login Page tab | Single `(router_id, hotspot_profile_id)` | `login_pages.router.operate` | Applies minimal reversible button operation via shared Connector service; updates observed state & history |
| Remove button | Versions & Recovery tab & Router Details → Login Page | Single `(router_id, hotspot_profile_id)` | `login_pages.router.operate` | Removes unified-login button cleanly while keeping original page & local auth intact |
| Restore previous release | Versions & Recovery tab | Single `(router_id, hotspot_profile_id)` + prior `release_id` | `login_pages.recover` | Rolls back unified assets to verified prior release and re-verifies |
| Restore original page | Versions & Recovery tab & Router Details → Login Page | Single `(router_id, hotspot_profile_id)` | `login_pages.recover` | Restores immutable pre-change original HotSpot files & settings; verifies original local login |

### 2.3 Preliminary Roles Matrix (Step 01.2 | Server-Side RBAC)

| Role | Scope | Operators / Settings | Networks / Routers | Login Page Mgmt (`LP-01`) | Vouchers / Packages / Users | Sessions / CoA | Ledger / Statements / Reports | Backups / Updates |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `super_admin` | Global | Full (MFA) | Full | Full (Design/Approve/Publish/Recover) | Full | Full | Full | Full (MFA) |
| `operations_admin` | Global | Read-only | Manage | Design / Publish / Verify / Router Ops | Manage | Supervise / Disconnect | Read-only | Monitor only |
| `finance_admin` | Global | None | Read-only | None | Read-only | Read-only | Reconcile / Archive / Pay / Hold / Export | None |
| `support_agent` | Global | None | Read-only | View status only | Scoped Lookup | Read-only | None | None |
| `monitor_viewer` | Global | None | Health read-only | Health/version read-only | None | Summary read-only | None | Health read-only |
| `updater_admin` | Global | None | None | None | None | None | None | Verified updates & backups (MFA) |
| `partner_owner` | Owned `partner_id` | None | Own networks/routers read-only | Non-sensitive deployment status read-only | Own usage stats only | Own sessions read-only | Own statements/payments/archives read-only | None |
| `sales_agent` *(DEFERRED — Disabled by default per `OD-20261221-RELEASE-ACCESS`)* | Own `agent_id` (gated `false`) | None | None | None | Deferred (blocked by default) | None | Deferred (blocked by default) | None |


### 2.4 Admin Capability-to-Endpoint, Mutation/Audit & Screen Inventory (Step 01.2 | v4.0 Screen Map Ch. 02, 09, 17–27, 44–49)

| Admin Capability / Screen Domain | Authoritative Backend Entry Point(s) | Access Type | Primary Affected Data & Audit Record | Release Scope |
| :--- | :--- | :--- | :--- | :--- |
| **Operators, Roles & MFA** (Ch. 24, 48) | `GET/POST/PATCH /api/v1/admin/users`, `GET /api/v1/admin/roles`, `POST /api/v1/auth/mfa/*` | Read + State-changing (MFA) | `users`, `roles`, `user_roles` + `audit_logs` | First Release |
| **Partners, Networks & Routers** (Ch. 18–20, 44) | `GET/POST/PATCH /api/v1/admin/{partners,networks,routers}`, `/routers/{id}/{connector-script,credentials/*,diagnostics}` | Read + State-changing | `partners`, `networks`, `routers`, `device_credentials` + `audit_logs` | First Release |
| **Login Page Management & Router Login Tab** (`LP-01`, Ch. 20) | `GET /api/v1/admin/login-pages`, `POST .../designs`, `.../approve`, `.../profiles/{id}/{preview,operations}`, `.../publish-batch`, `GET /api/v1/admin/routers/{id}/login-page` | Read + State-changing | `login_page_designs`, `login_page_releases`, `router_login_page_profiles`, `login_page_operations` + immutable audit & baseline backup | First Release (field-gated) |
| **Packages, Vouchers, Print & Stock Funding** (Ch. 11–13) | `GET/POST/PATCH /api/v1/admin/{packages,voucher-batches,vouchers}`, `GET /api/v1/admin/voucher-stock`, `POST /api/v1/admin/voucher-batches/{id}/funding-approval`, `POST /api/v1/vouchers/print` | Read + State-changing | `packages`, `package_versions`, `voucher_batches`, `vouchers`, `voucher_stock_fundings`, `journal_entries` + `audit_logs` | First Release (`TIME_ONLY`/`DATA_UNLIMITED` fail-closed) |
| **Operations Center, Sessions, CoA & Diagnostics** (Ch. 02, 21–22, 44–45) | `GET /api/v1/admin/sessions{,/stats}`, `POST /api/v1/admin/sessions/{id}/{disconnect,reconcile}`, `GET /api/v1/admin/accounting/diagnostics`, `GET /api/v1/operations/anomalies`, `GET /api/v1/admin/monitoring/{health,metrics}` | Read + State-changing | `sessions`, `accounting_events`, `quota_reservations`, `coa_requests` + `audit_logs` | First Release |
| **Ledger, Tariffs, Statements, Running Balance & Archives** (Ch. 14–15, 23, 46) | `GET /api/v1/admin/ledger/{accounts,trial-balance,entries}`, `POST .../entries/{id}/{reverse,adjust}`, `GET/POST /api/v1/admin/billing/{tariffs,entitlements,holds}`, `POST /api/v1/admin/statements/{id}/{transition,payments,adjustments}`, `GET /api/v1/admin/archives*` | Read + State-changing | `ledger_accounts`, `journal_entries`, `journal_lines`, `tariff_rules`, `partner_statements`, `statement_payments`, `statement_archives` + `audit_logs` | First Release (rates pending owner) |
| **Backup & Recovery (`Q23–Q29`) & Readiness** (Ch. 25–27, 47, 49) | `GET /api/v1/admin/backups/status`, `PUT /api/v1/admin/backups/policy`, `POST /api/v1/admin/backups/{google-drive/oauth/*,snapshots,binlogs/ship,snapshots/{id}/verify,snapshots/{id}/recovery-drill}` | Read + State-changing (MFA) | `backup_policies`, `backup_snapshots`, `backup_oauth_connections`, `binlog_shipments` + `audit_logs` | First Release (OAuth & drill field-gated) |
| **Verified Platform Updater** (Ch. 26–27) | `GET /api/v1/admin/system/updates/status`, `POST /api/v1/admin/system/updates/{apply,rollback,reconcile-release-hold}` | Read + State-changing (MFA) | `platform_update_runs` + `audit_logs` | First Release (CI/VPS field-gated) |
| **Agent Sales & Allocations** (Ch. 09, 17, 34) | `/api/v1/agent/sales/*`, `/api/v1/admin/sales/*` | Gated `false` (`HTTP 403`) | Preserved schema/routes; agent registration, allocation, sales, and commission writes disabled | **Deferred Extension (`OD-20261221`)** |
| **Customer Registration & Self-Service Portal** (`OD-20261225`) | `/api/v1/customer/*`, customer auth routes | Customer role and authenticated routes | Registration, wallet/transactions, internal-wallet card purchases, recharge requests/tracking, and purchase history; no external payment capture or customer refunds | **Approved customer scope; production launch remains subject to release gates** |

---

## 3. Partner Functional Requirements (Step 01.3 | A11, A12, A31, LP-01, LP-02)

Partner organizations operate independent MikroTik HotSpot networks that accept unified Wi-Fi Roam vouchers alongside their own local vouchers.

### 3.1 Partner Use Cases & Visible Fields (Strict Read-Only & Tenant-Scoped)
- **Owned Networks & Multi-Network Ownership**: One partner (`partner_id`) may own multiple independent networks and multiple routers across those networks, and views aggregated plus per-network breakdowns strictly for periods during which they owned each network.
- **Visible Operational Fields**: Owned network list, owned router health/status (no RADIUS secrets, VPN private keys, or router admin credentials), active unified sessions, historical sessions, confirmed usage (bytes & connected seconds), distinct voucher counts, optional known registered customer counts (strictly separated from guest voucher counts), and approved **non-sensitive Login Page deployment status** (e.g., `INSTALLED`, version label, last verified timestamp).
- **Visible Financial Fields**: Period-to-date provisional and confirmed entitlements, monthly partner statements (`OPEN`, `UNDER_REVIEW`, `RECONCILED`, `ARCHIVED`) with per-network breakdowns, independent payment status (`UNPAID`, `PARTIAL`, `PAID`) and payment history, linked adjustments, and immutable archived statement exports.

### 3.2 Multi-Network Tenant Isolation Example & Allowed vs. Denied Scenarios
Consider two independent partners:
- **Partner Alpha (`partner_id = P-101`)** owns `NET-101A` (`RTR-101-1`, `RTR-101-2`) and `NET-101B` (`RTR-101-3`).
- **Partner Beta (`partner_id = P-202`)** owns `NET-202A` (`RTR-202-1`).

| Scenario | Actor | Target | Expected Outcome |
| :--- | :--- | :--- | :--- |
| View combined & per-network usage across `NET-101A` and `NET-101B` | `P-101` | Own networks | **ALLOWED** (read-only) |
| Export own archived monthly statement (PDF/Excel/CSV) | `P-101` | `P-101` statement | **ALLOWED** (read-only) |
| View non-sensitive Login Page deployment status on `RTR-101-1` | `P-101` | Own router | **ALLOWED** (read-only, zero credentials) |
| Change own password, enroll/confirm own MFA, or log out own session | `P-101` (`partner_owner` / `partner_operator`) | Own user security profile | **ALLOWED** (own security self-service only; zero business-data mutation) |
| Request API `/api/v1/partner/statements/{beta_stmt_id}` or tamper `?partner_id=P-202` | `P-101` | `P-202` data | **DENIED (`HTTP 403`)** + audit log |
| Export another partner's statement or session CSV via background export job | `P-101` | `P-202` export | **DENIED (`HTTP 403`)** — tenant scope enforced in job & query |
| Modify balances, tariffs, usage, statements, archives, or system settings | `P-101` | Any record | **DENIED (`HTTP 403`)** — partner portal is strictly read-only |
| Publish/edit HotSpot login page or view router admin/VPN/RADIUS credentials | `P-101` | Own or any router | **DENIED (`HTTP 403`)** — central authorized Connector only |

### 3.3 Protected Local Assets & Scoped Onboarding Consent (`OD-20261220-HOTSPOT` | `LP-01`, `LP-02`)
- **Protected Partner Assets**: Every participating network owner's **existing original HotSpot login page** (branding, layout, advertisements, scripts), **local vouchers**, **local Hotspot Users / User Manager / local RADIUS authentication**, and **local Internet egress** are formally designated as **protected assets**.
- **Scoped One-Time Onboarding Consent**: A participating owner grants explicit scoped onboarding permission **once** with an exact scope `(partner_id, network_id, router_id, hotspot_profile_id)`. Joining Wi-Fi Roam **never** implies unrestricted remote router administration.
- **Consent Revocation / Scope Change**: If a partner withdraws consent or narrows scope, all future automated Login Page operations on the excluded router/profile are **immediately blocked** (fail-closed) while preserving the ability to restore the immutable original baseline if authorized.
- **Zero Manual HTML Editing by Owner**: Approved automation requires **no manual HTML/CSS editing** by the network owner.


### 3.4 Partner Role Parity (`partner_owner` & `partner_operator`), Security Self-Service & Screen Map (Step 01.3 | v4.0 Screen Map Ch. 07–08, 35–39, 45–46, 49)
- **Role Projection Parity**: Both `partner_owner` and `partner_operator` resolve to the **same tenant-scoped (`partner_id`) read-only business projections** across owned networks, routers, active/historical sessions, own-network timeline, confirmed usage, running balance, monthly statements, payments, and immutable archives—strictly bounded to historical network ownership windows.
- **Permitted Own Security Self-Service vs. Blocked Business Mutation**: Both roles may execute **only** their own account security actions (`POST /api/v1/auth/password`, `POST /api/v1/auth/mfa/enroll`, `POST /api/v1/auth/mfa/confirm`, `POST /api/v1/auth/logout`). All business-data writes (tariffs, vouchers, balances, statements, payments, router configs, Login Page publishing) remain **strictly blocked (`HTTP 403`)**.
- **Authoritative Partner Read-Only Endpoints & Screen Views**:
  - **Partner Overview, Networks & Routers** (Ch. 07–08, 35, 45): `GET /api/v1/partners/{partnerId}/summary`, `GET /api/v1/partner/networks{,/{networkId}}`, `GET /api/v1/partner/routers`, `GET /api/v1/partner/login-pages/status`.
  - **Own-Network Timeline, Sessions & Accounting Metrics** (Ch. 36–37, 45): `GET /api/v1/partner/sessions{,/stats}`, `GET /api/v1/partner/accounting/metrics`.
  - **Running Balance, Entitlements, Statements, Payments & Archives** (Ch. 38–39, 46, 49): `GET /api/v1/partner/billing/entitlements`, `GET /api/v1/partner/statements{,/{statementId},/{statementId}/payments}`, `GET /api/v1/partner/archives{,/{archiveId}}`, `POST /api/v1/exports/statements` (tenant-scoped).

---

## 4. Customer & Guest Voucher Requirements (Step 01.4 | Corrected A13, A14, A15, LP-02)

### 4.1 Direct Account-Free Voucher Use & Self-Service Requirements
- **Mandatory Direct Guest Use (`A13`)**: Any voucher holder MUST be able to authenticate on any participating HotSpot, trigger immutable first-use validity activation, roam across participating networks, and check **remaining data, remaining connection time, calendar validity/expiry, and usage history** **without creating an account, registering, installing a mobile app, or providing phone/email**. The system MUST NEVER create hidden or fabricated customer records for guest voucher holders.
- **Three Supported Credential Modes (`A15`)**:
  1. **Username-only (`CODE_ONLY`)**: The voucher code itself acts as the secret credential; no empty-password bypass is ever permitted for non-code-only vouchers.
  2. **Matching username and password (`EQUAL_CREDENTIALS`)**: `username == password == voucher_code`, strictly validated.
  3. **Distinct username and password (`DISTINCT_CREDENTIALS`)**: Separate `username` and `password`, both required and validated.
- **Scoped Guest Balance & Status Access (`A14`)**: Requires valid voucher credentials or a securely established limited voucher session; reveals **only** that single voucher's remaining data/time allowance, expiry, and usage history—never other vouchers or personal account data.
- **Customer Account & Self-Service Portal (`OD-20261225-CUSTOMER-ACCESS`)**: Customer registration/authentication and the existing full self-service portal are approved, including wallet and transaction views, recharge requests/tracking, internal-wallet card purchases, and purchase history. Recharge requests are not payment proof or automatic wallet credits. These account features remain optional and MUST NEVER block or disable direct account-free voucher login.

### 4.2 Customer Purchase, Recharge & Financial Exclusions (`OD-20261225-CUSTOMER-ACCESS`)
- **Authorized Customer Actions**: Authenticated customers may view wallet/transactions and purchase cards through the existing internal wallet; they may submit and track recharge requests for administrative review. A recharge request is not payment proof and must never automatically credit a wallet. Preserve `DECIMAL(18,4)` precision and the authoritative ledger flow.
- **Still Prohibited**: External payment gateways or capture, checkout against an external payment method, customer refunds (including unused-balance refunds), and breakage revenue. No feature here changes consumption-based revenue recognition or authorizes retroactive accounting changes.
- **Separate External Voucher Acquisition**: Authorized physical points of sale, partner outlets, and any separately authorized external sales records remain distinct from customer portal purchases. Do not generate fictitious sales or agent side effects.

### 4.3 Approved Guest HotSpot Flow & Negative / Outage Requirements (`OD-20261220-HOTSPOT` | `LP-02`)

```text
[1. Connect to Participating Wi-Fi]
        │
        ▼
[2. Original Network Local HotSpot Login Page] ──(Local Voucher / Local Auth)──► [Local ISP Internet — Unchanged & Independent]
        │
        │ (Optional single standardized button: "الدخول بكرت تجوال واي فاي")
        ▼
[3. Uniform Separate Router-Local Unified Login Page] ◄──(Return link back to Original Local Page)
        │  (Supports CODE_ONLY, EQUAL_CREDENTIALS, DISTINCT_CREDENTIALS; no account/app/purchase)
        ▼
[4. Central Unified Authentication over Encrypted VPN]
        │
        ├── Success ──► [Active Connection via Local ISP + Scoped Status/Remaining Balance]
        └── Failure / Outage ──► [Clear Bilingual Error; Local Login Path Remains 100% Unaffected]
```

- **Local-First Independence**: The centralized server or unified login page is **never** required to load before normal local authentication. No public Internet access is required prior to authentication because the unified login page is hosted locally on the router.
- **Negative, Outage & Error Handling**:
  - **Central Server / VPN Unreachable**: New unified voucher logins fail closed with a clear bilingual error message and a one-tap return link to the original local login page; existing local vouchers and local login continue working unaffected.
  - **Empty or Malformed Credentials**: Rejected client- and server-side before RADIUS/DB write; never triggers empty-password bypass on `EQUAL_CREDENTIALS` or `DISTINCT_CREDENTIALS` vouchers.
  - **Invalid, Exhausted, Expired, Suspended, or Active-Elsewhere Voucher**: Returns a clear bilingual diagnostic message without activating an unused voucher, without resetting validity, and without leaking any other voucher's information.
  - **Unsupported Router / Unqualified Device**: Router-local unified login page is never deployed to unqualified/unconsented devices; fallback stays 100% on the partner's original local login page.
- **Separate Guest Flows & Low-Bandwidth Screen Requirements (v4.0 Screen Map Ch. 03–06, 45, 48)**:
  - **Flow A — Router-Local Unified Login (`hotspot/v1/`)**: Ultra-lightweight, zero-CDN, low-bandwidth router-hosted RTL/LTR page with return link to the original local page and optional qualified QR entry (never requiring an app or account).
  - **Flow B — Standalone Guest Voucher Status (`POST /api/v1/public/vouchers/status`)**: Separate rate-limited self-service endpoint returning only that single voucher's remaining data/time, calendar validity/expiry, and **masked own-voucher usage history** (zero cross-voucher leakage, zero account creation).

---

## 5. Voucher Lifecycle & Promotional Sponsorship (Step 01.5 | A16, A17, A18, A24, ADR-010, ADR-011, ADR-012)

- **Lifecycle States**: `DRAFT` → `GENERATED` → `FUNDING_REVIEW` *(unfunded/pending attestation — fail-closed)* → `AVAILABLE` (`APPROVED_FUNDED_STOCK` via `OD-20261221-STOCK-FUNDING`, or deferred `SOLD_ISSUED` only if future external-sale release is approved) → `ACTIVE` → (`EXHAUSTED` | `EXPIRED` | `SUSPENDED` | `CANCELLED`).
- **First-Successful-Use Activation (`A18`)**: Calendar validity (`activated_at_utc`, `expires_at_utc`) starts atomically **once** upon first verified successful network admission—never on generation, issuance, externally evidenced sale recording, account association, or failed login. Roaming never resets or extends validity.
- **Four Package Models & Speed Controls (`A17`, `ADR-012` / `Q19–Q22`)**:
  - Code and schema support all four models: **`DATA_ONLY`**, **`TIME_ONLY`**, **`COMBINED`**, and **`DATA_UNLIMITED` (open)**, each with separate configurable download speed, upload speed, or unlimited speed, data limit (or none), connected-time seconds, independent calendar validity, price, and settlement tariff enforced on RouterOS v6/v7.
  - **`TIME_ONLY` and `DATA_UNLIMITED` commercial activation is explicitly deferred** (disabled by default, fail-closed at issuance/authorization) until funded limits, confirmed-byte settlement, and device qualification are approved.
  - For future open/data-unlimited plans, each serving network is compensated **strictly by confirmed data volume (bytes)**—never by duration or hypothetical allowance. Unlimited speed is never unlimited data or unbounded financial exposure.
  - Whichever configured limit reaches zero first, or calendar expiry, terminates entitlement immediately.
- **External Recording vs. Direct Commerce (`ADR-010`, `ADR-011`)**: This release has **no direct customer purchase, checkout, payment, recharge, or customer refund** (neither unused nor partially used cards; no refund window or ordinary refund-approval role). Authentic externally evidenced sale/inventory records are administratively separate and never fabricate on-server customer sales.
- **Funded Sponsorship (`A24`, `A29`)**: Centrally issued free/promotional vouchers and welcome credits MUST reference an approved pre-funded `promotional_budget` (platform, partner, or approved sponsor) with atomic exposure caps; unfunded grants fail closed. Local partner free credits stay completely independent in the local router system.

### 5.1 Voucher Lifecycle & Promotions Function Table

| Lifecycle Transition / Function | Responsible Actor | Cost / Funding Source | Key Guard & Audit Requirement |
| :--- | :--- | :--- | :--- |
| `DRAFT -> GENERATED` (Batch + Printing/QR/Export) | `super_admin` / `operations_admin` | Prepaid inventory or pre-funded `promotional_budget` | Reject unfunded promo grants (`A24`); audit secure print/CSV/QR export; bind immutable `package_version_id` |
| `GENERATED / FUNDING_REVIEW -> AVAILABLE` (Authorized Stock Funding Attestation — Active Release `OD-20261221-STOCK-FUNDING`) | `super_admin` / `finance_admin` | Independent funded evidence (`voucher_stock_fundings`), atomic balanced cash/deferred liability | One pristine batch per attestation, idempotent key, **zero `sales_orders`/`sold_at`/agent side effects**; unfunded batches stay fail-closed |
| `GENERATED -> SOLD_ISSUED` (Deferred External Agent Sale — Disabled by Default `OD-20261221-RELEASE-ACCESS`) | Deferred (`sales_agent` gated `false`) | Future authorized external sale event only (zero on-server checkout) | Preserved in schema/code only; sale-based commission disabled until explicit approved code release (`ADR-010`) |
| `SOLD_ISSUED -> ACTIVE` (First Verified Admission) | System (RADIUS `Access-Accept`) | Locked against voucher quota | Immutable `activated_at_utc` set atomically once (`A18`); rejected logins never activate |
| `ACTIVE -> EXHAUSTED / EXPIRED` | System (Accounting / Clock) | Previously funded | Blocks further `Access-Accept`; unused expired bytes/time are **not billable**, create **no** partner payables, usage revenue, cash receipts, or customer cash balance (`ADR-011`) |
| `SOLD_ISSUED / ACTIVE -> SUSPENDED / CANCELLED` | `super_admin` / `operations_admin` | Audited linked adjustment if erroneous record | Mandatory `reason_code` + append-only `audit_logs`; cancellation is **not** a customer refund |
| `SOLD_ISSUED / ACTIVE -> REFUNDED` | None (disabled in current release) | Customer refunds disabled (`ADR-011`) | Reject for unused and partially used vouchers; future change requires versioned policy + accounting/legal approval |

### 5.2 Required Lifecycle Verification Scenarios (Step 01.5 Acceptance)
1. **Sold Unused Voucher**: Remains `SOLD_ISSUED` with `activated_at_utc = NULL`; cannot be refunded; generates zero usage payables or usage revenue prior to confirmed consumption.
2. **Expired or Cancelled Voucher**: Unused remaining allowance at expiry or cancellation is excluded from usage billing, partner payables, platform usage revenue, and breakage-to-revenue assumptions; linked accounting reversals apply only to genuine erroneous records.
3. **Funded Free / Promotional Voucher**: Issued only when `promotional_budget` covers maximum liability; when consumed on Partner B's network, Partner B earns its confirmed-byte entitlement funded from the sponsor's reserve.
4. **Approved Funded Stock Batch (`OD-20261221-STOCK-FUNDING`)**: Attesting a pristine batch transitions it from `FUNDING_REVIEW` to `AVAILABLE` with a balanced cash/deferred-liability journal entry and zero `sales_orders`/`sold_at`/agent writes; unattested batches fail closed at RADIUS authorization.

### 5.3 Single Voucher Timeline & Non-Mutating Events (v4.0 Screen Map Ch. 11–13, 34, 45)
- **Unified Append-Only Timeline**: Every voucher traces `Batch Generation` → `Print/Export Audit` → `Stock Funding Attestation` → `First-Use Activation (activated_at_utc)` → `Quota Reservation / 300s Interim Consumption / Stop` → `Exhausted or Expired` → `Archived Statement Reference` in one continuous audit timeline without inventing sales or deleting historical evidence.
- **Events That NEVER Activate or Mutate Entitlement**: Generation, printing/QR export, stock funding attestation, guest status lookup, failed/rejected login, and roaming handover never set or reset `activated_at_utc`, never fabricate `sales_orders`/`sold_at`, and never convert unused quota into billable usage.

---

## 6. Roaming, Sessions, Quota & Accounting Requirements (Step 01.6 | A08, A09, A19–A23, OD-20261220)

- **Units (`A19`, `A20`)**: Integer bytes (`BIGINT UNSIGNED`, `1 GB = 1,000,000,000` decimal bytes, upload + download combined via 64-bit `Octets + Gigawords * 2^32`); connection time in integer seconds distinct from wall-clock calendar validity.
- **Global Single-Session Invariant (`A21`)**: At most **one** active or unresolved (`ACTIVE` / `UNCERTAIN`) grant per voucher globally across all participating networks, routers, and devices, enforced inside MariaDB/InnoDB transactions with row-level locks.
- **300-Second Interim-Update Clarification (`OD-20261220`)**: RADIUS `Interim-Update` is configured and qualified at **300 seconds (5 minutes)** on every supported RouterOS v6/v7 unified HotSpot integration. **A 5-minute reporting interval is NOT the local enforcement interval and NEVER grants permission to overrun the reserved quota**—the router enforces locally granted byte/time limits immediately while Start/Stop packets are processed promptly.
- **Single-Connection Lifecycle Contract**:
  1. **Reservation (`Access-Request`)**: Lock voucher row → reject if exhausted, expired, suspended, or holding another `ACTIVE`/`UNCERTAIN` session → atomically reserve bounded quota (`Safely Available`) → return `Access-Accept` with MikroTik byte/time/speed limits.
  2. **Confirmation (`Accounting-Start`)**: Bind `acct_session_id` / `acct_unique_session_id`; ensure `activated_at_utc` is set once on first verified admission.
  3. **Cumulative Updates (`Accounting-Interim-Update` @ 300s)**: Persist immutable raw observation; reconstruct 64-bit upload+download counters; compute idempotent delta `max(0, reported - last_accepted)` (example: `100 -> 150 -> 150(dup) -> 200 = 200 MB`); attribute per serving network; emit durable outbox billing event.
  4. **Closure (`Accounting-Stop`)**: Reconcile final cumulative delta, mark session `CLOSED_VERIFIED`, release strictly unused portion of reservation back to `Safely Available`.
  5. **Unknown-Usage Reconciliation (`A22`)**: Missing `Stop`, stale interim timeout, or router reboot transitions the session to `UNCERTAIN`; outstanding reserved exposure stays **locked** and is **never reissued** until late accounting arrives or conservative reconciliation settles it.
- **Handover, Outage & Negative Verification Scenarios**:
  - **Network Transfer / Handover**: Allowed **only after** the prior session on Network A is cleanly closed (`Disconnect-ACK` / `Accounting-Stop`) and reconciled; never permits simultaneous sessions across Network A and B.
  - **Missing `Stop` / Router Restart**: Locks uncertain exposure (`UNCERTAIN`); rejects new concurrent login until reconciled; never blindly frees reserved quota.
  - **Repeated / Duplicate Requests**: Deduplicated by `(nas_id, acct_unique_session_id, cumulative_signature)` with zero double-debit.
  - **Central Cloud / VPN Outage (`A08`, `A09`)**: New unified logins fail closed (`Access-Reject`); active unified sessions continue strictly within their already-granted local MikroTik limits; independent local partner vouchers and local Internet egress remain 100% unaffected.


### 6.1 Session State Transition, Evidence & Diagnostic Visibility Table (Step 01.6 | v4.0 Screen Map Ch. 21, 40–41, 44–45)

| State / Transition | Triggering Source Event | Persisted Evidence & Quota Effect | Diagnostic Visibility & Transition Link |
| :--- | :--- | :--- | :--- |
| `NONE -> RESERVED` | RADIUS `Access-Request` (`/api/internal/radius/authorize`) | Row-locked voucher check; atomic `quota_reservations` row (`Safely Available` reduced by bounded grant); `Access-Accept` limits | `GET /api/v1/admin/sessions`, `GET /api/v1/admin/accounting/diagnostics` |
| `RESERVED -> ACTIVE` | RADIUS `Accounting-Start` (`/api/internal/radius/accounting`) | Binds `acct_session_id` & `acct_unique_session_id`; sets immutable `activated_at_utc` once on first admission | Live session row linked to voucher timeline & serving `(partner_id, network_id, router_id)` |
| `ACTIVE -> ACTIVE` (Delta) | RADIUS `Interim-Update` (`300s`) | Immutable `accounting_events` observation; 64-bit cumulative delta `max(0, reported - last_accepted)`; durable billing outbox event | Per-interim delta log; duplicate `(nas_id, acct_unique_session_id, cumulative_signature)` ignored with zero double-debit |
| `ACTIVE -> STALE -> UNCERTAIN` | Missed `Interim-Update` beyond threshold / missing `Stop` / router reboot | Outstanding reserved exposure stays **locked** (`recovery_grant_hold`); **never reissued** to concurrent logins (`Access-Reject`) | Surfaced in `GET /api/v1/operations/anomalies` & `GET /api/v1/admin/sessions?status=UNCERTAIN` with explicit unresolved-grant badge |
| `ACTIVE -> CLOSED_VERIFIED` | RADIUS `Accounting-Stop` (or verified `Disconnect-ACK` + `Stop`) | Final cumulative delta persisted; strictly unused reservation released back to `Safely Available`; voucher eligible for next handover | Linked to final session summary & serving-network billing entitlement |
| `UNCERTAIN -> RECONCILED` | Late verified `Accounting-Stop` or authorized `POST /api/v1/admin/sessions/{id}/reconcile` | Conservative reconciliation settles confirmed usage and releases only verified unconsumed exposure; full `audit_logs` record | Audited operator transition linked from anomaly/diagnostic view; **independent local partner HotSpot sessions are never mixed with unified sessions** |

---

## 7. Billing, Ledger, Settlement & Archive Requirements (Step 01.7 | A25–A37, ADR-009, ADR-010, ADR-011)

### 7.1 End-to-End Financial Journey
```text
[Legitimate Funded Issue / Authorized Externally Evidenced Sale / Funded Promo Reserve]
        │  (Never infer sale from issue; zero on-server customer checkout/payment)
        ▼
[Confirmed Accepted Consumption per Serving Network (64-bit bytes)]
        │  (Unused expired allowance = 0 usage billing, 0 payable, 0 breakage revenue)
        ▼
[Versioned Effective Tariff & Commission Evaluation (Historical Versions Immutable)]
        │  (Shared / per-network / per-package per-GB tariff; no hardcoded prices)
        ▼
[Balanced Append-Only Double-Entry Ledger (DECIMAL(18,4), YER default / 2 displayed decimals)]
        │  (Every movement has verified source; zero implicit FX; no duplicate fixed fees per interim)
        ▼
[4-State Monthly Partner Statement (OPEN -> UNDER_REVIEW -> RECONCILED -> ARCHIVED, No Auto-Close)]
        │  (Independent 3-State Payment Tracking: UNPAID / PARTIAL / PAID; Anomaly Payout Holds)
        ▼
[Immutable Archived Snapshot + Linked Adjustments/Reversals in Current OPEN Period]
```

### 7.2 Core Accounting, Tariff, Commission & Settlement Invariants
- **Currency & Precision (`ADR-009` / `Q04–Q07`, `A27`, `A36`)**: Default currency `YER` displayed to **exactly 2 decimal places** with Western/English digits `0–9`; future currencies configurable without implicit FX conversion; internal storage in exact `DECIMAL(18,4)` (zero floats); `UTC` timestamps with `Asia/Aden` accounting period boundaries (configurable).
- **Versioned Tariffs (`ADR-009`, `A25`, `A28`)**: Supports shared, per-network, and per-package per-GB tariffs with **one unambiguous effective version** per accepted usage event. Zero hardcoded or fabricated commercial prices; administration must configure approved prices, tariffs, funding, and partner agreements before enabling a commercial package.
- **Platform & Agent Commissions (`ADR-010` / `Q08–Q12`, `A26`)**:
  - Platform commission supports **percent, fixed, or combined** structures on the agreed basis per package/network (sale or confirmed use where applicable).
  - Agent commission supports **percent, fixed, or agent/package-specific** versioned rules with liable party recorded per agreement.
  - Prohibited: hardcoded amounts, duplicate fixed fees per interim report, unsupported negative margins, or unfunded grants. Sale-based commission remains disabled until an actual authorized externally evidenced sale event with funding exists.
- **No Refunds & No Unused-Allowance Billing (`ADR-011` / `Q13–Q18`)**: No customer refund for unused or partially used vouchers, no refund window, no ordinary refund-approval role. Unused bytes/time at expiry generate zero usage billing, zero partner payables, zero platform usage revenue, and zero customer cash balance. Linked accounting corrections/reversals fix erroneous financial records and are never customer refunds.
- **Monthly Statements, Payments, Archives & Holds (`A31–A35`, `A37`)**: Independent monthly statement per partner with per-network breakdowns; 4-state lifecycle (`OPEN` → `UNDER_REVIEW` → `RECONCILED` → `ARCHIVED`, never auto-closed by calendar rollover); separate 3-state payment status (`UNPAID`, `PARTIAL`, `PAID`); immutable archived snapshots; late evidence posted as linked adjustments; explainable anomaly flags place payout holds pending authorized human review.


### 7.3 Funding-to-Settlement Trace, Idempotency & Running Balance Separation (Step 01.7 | `OD-20261221-STOCK-FUNDING` | v4.0 Screen Map Ch. 14–15, 35–39, 46)
- **Stock Funding to Deferred Liability (`OD-20261221-STOCK-FUNDING`)**: Approved stock-funding attestation (`voucher_stock_fundings`) posts an atomic balanced double-entry journal (`Debit Cash/Funding Clearing` / `Credit Deferred Voucher Liability`) keyed by a unique `idempotency_key` for one pristine batch, with zero `sales_orders`, `sold_at`, or agent commission side effects.
- **Idempotency & Zero Repeated Settlement**: Every funding attestation, accepted usage delta (`accounting_event_id`), journal entry, statement allocation, and payment record carries a deterministic idempotency key so replayed events never double-post or re-settle confirmed usage.
- **Three Strictly Separated Financial Projections (Ch. 14–15, 35–39, 46)**:
  1. **Confirmed Usage Entitlements**: Derived strictly from authenticated 64-bit consumed bytes per serving network multiplied by the single effective versioned tariff (`DECIMAL(18,4)`).
  2. **Monthly Statement Allocations**: Per-network breakdown inside the partner's 4-state monthly statement (`OPEN` → `UNDER_REVIEW` → `RECONCILED` → `ARCHIVED`), surfacing reconciliation exceptions and anomaly payout holds explicitly.
  3. **Actual Payment Allocations & Running Balance**: Independent 3-state payment records (`UNPAID` / `PARTIAL` / `PAID`) allocated in exact currency (`YER` 2dp display) against statements to compute the partner's running balance—**never** reverse-computing or guessing "paid bytes" from monetary payments.
- **Linked Reversals Only**: Erroneous posted entries are corrected exclusively via append-only linked reversing/adjusting entries in the current `OPEN` period; archived snapshots and historical tariffs remain immutable.

---

## 8. Non-Functional Requirements, Verification Criteria & Risks (Step 01.8 | A38–A43, A46, ADR-008, Q23–Q28)

Every non-functional requirement below specifies a **verifiable acceptance criterion or required measurement** (never vague adjectives such as "fast" or "secure") alongside its explicit pending decision or risk boundary.

| NFR Area | Verifiable Criterion / Measurement Required | Current Evidence / Identified Risk & Pending Decision |
| :--- | :--- | :--- |
| **Security & Privacy (`A38`)** | Server-side RBAC/Policies on 100% of endpoints; TOTP MFA enforced for privileged roles; unique per-router RADIUS secrets & VPN keys; HTTPS/TLS; rate limiting; append-only redacted audit logs; `git grep` secret scan = `0` hits; `SecretRedactor` unit tests pass. | Automated RBAC/redaction tests pass locally; TLS/HSTS, firewall hardening, and production key rotation pending Phase 26 VPS deployment. |
| **Tenant Isolation (`A11`, `A12`, `A41`)** | Cross-partner API read/write, parameter tampering, and background CSV/PDF export tests return HTTP `403` and leak `0` rows from other `partner_id` scopes. | Verified in automated feature test suite (`TenantIsolationTest`); re-verified in multi-partner staging (Phase 28). |
| **Repository Governance & Provenance (`ADR-008` / `Q01–Q03`)** | Public GitHub repo `bingattban/WiFiRoam` under Owner-Controlled Source-Available terms (all rights reserved; NOT OSI open-source); independent third-party license/provenance verification; zero secrets in git history. | Draft `LICENSE` and `NOTICE` prepared; **pending owner legal sign-off** before publishing qualifying release. |
| **Availability & Outage Containment (`A08`, `A09`)** | Simulated central cloud/VPN outage returns fail-closed reject for new unified logins while active sessions honor local MikroTik limits and local partner vouchers authenticate with `0%` disruption. | Fail-closed core logic verified in PHPUnit; physical RouterOS v6 & v7 outage containment drill pending Phase 28 hardware lab. |
| **Backup, Binlogs & Recovery (`A40`, `Q23–Q28`)** | Automatic AES-256-CBC encrypted local + Google Drive OAuth 2.0 (`drive.file`) backups every 6h (cap 20 verified snapshots, prune oldest only after verified replacement), Asia/Aden + UTC naming, independent recovery key, off-server binlogs `<= 15m`, verified `SHA-256`, full isolated restore + post-restore accounting reconciliation proving **RPO `<= 15m`** and **RTO `<= 60m`**. | Local encrypted backup script verified on MariaDB `10.11.19`; **Google Drive OAuth credentials, free test account, off-host binlog shipping & disposable restore timing proof pending** (Phase 24/26/28). Risk: no paid storage without owner approval; never claim local-only as external success. |
| **Performance, Workloads & Measured Scalability (`A46`)** | Measure real p50/p95/p99 latency and throughput for RADIUS `Access-Request`, 300s `Interim-Update` bursts, and ledger settlement queries under representative concurrent session loads on target VPS before locking formal SLAs (no guessed SLAs). Start on single cost-effective Linux VPS + off-server encrypted backup; scale only on measured evidence. | Target SLA intentionally deferred until Phase 26/28 benchmark measurements on actual VPS & pilot routers; budget-gated scaling requires owner approval. |
| **Localization & Mobile Accessibility (`A43`)** | Arabic (`RTL`) default + English (`LTR`) toggle; Western/English digits `0–9` across UI, PDF, Excel, print, and backup filenames; decimal GB (`1e9`); mobile-first responsive layout (`360px+`); WCAG 2.2 AA contrast, keyboard/focus navigation, and semantic labels; lightweight offline-safe router-local captive portal pages. | Verified in Vitest (`FormattersAndPortals.spec.ts`) & Vite build; real-device mobile captive-portal rendering verified in Phase 27/28. |
| **Incremental Deployment & Safe Updates (`A41`)** | Restricted admin-panel Updater verifies release artifact `SHA-256` checksum and provenance before applying; supports documented rollback; no unverified CI/release candidate deployed to production. | Updater & manifest verification tested locally; live GitHub Actions CI (`Linux Core CI` + `Linux Release Pipeline`) and staging rollback drill pending Phases 25/27/29. |
| **RouterOS v6/v7 Compatibility & Connector Gate (`LP-01`–`LP-07`)** | Pre-change compatibility probe verifies exact RouterOS version, HotSpot profile, free flash space, encrypted immutable original baseline backup, read-back SHA-256 verification, and full original-page restore on real RouterOS v6 & v7 devices; unqualified targets fail closed. | Local contract & template checks pass; **physical MikroTik RouterOS v6 & v7 hardware lab qualification is `EXTERNAL_BLOCKED` / `NOT RUN`** (simulated tests never certify hardware readiness). |
| **Secure Diagnostics, Incident Correlation, Readiness & Scope Gates (`Ch. 22–27, 32, 44, 47–49`)** | `/api/v1/health/{live,ready}` probes distinguish liveness vs. DB/queue readiness; diagnostic & anomaly views correlate `request_id`/`session_id`/`router_id` with redacted payloads (`0` secrets); reconnect/retry uses bounded backoff; deferred feature gates (`OD-20261221`) enforce `HTTP 403` when `false`; optional UX preferences (RTL/LTR, theme) remain non-blocking and client-scoped. | Verified in automated backend/frontend test suites locally; live VPS alert/probe verification and production log-retention checks pending Phase 26/27 deployment. |

---

## 9. Release Scope Separation, Compatibility & Field-Evidence Gate (Step 01.9 | A45, OD-20261220, LP-01–LP-07)

The roadmap strictly preserves all **30 original canonical phases (`00`–`29`)** without renumbering or silent feature deletion. Material deletion or deferral requires explicit owner approval.

### 9.1 Release Scope Matrix (Mandatory v1.0.0 vs. Deferred / Excluded vs. Retained Future Backlog)

| Domain / Capability | Release Disposition | Dependencies & Explicit Gate |
| :--- | :--- | :--- |
| Multi-partner, multi-network, multi-router (`RouterOS v6/v7`) inventory, VPN/RADIUS Connector & local voucher coexistence | **Mandatory v1.0.0** | Software verified locally; physical RouterOS v6/v7 lab & pilot evidence required (Phases 15, 27–28) |
| **Login Page Management (`LP-01`–`LP-07`)**: Admin Networks section (3 tabs), Router Details `Login Page` tab, router-local unified entry page, safe Connector lifecycle (immutable pre-change backup, one/fleet publish, observed version, reversible widget controls & recovery) | **Mandatory v1.0.0** (not cosmetic placeholders) | Software verified locally; real RouterOS v6/v7 template/transport/local-auth compatibility qualification required (Phases 23, 27–28) |
| Direct guest voucher login & status (`POST /api/v1/public/vouchers/status`, all 3 credential modes, no account/app) | **Mandatory v1.0.0** | Automated tests pass; physical captive-portal verification in Phases 27–28 |
| Package versioning (`DATA_ONLY` & `COMBINED` active when configured), voucher batches, printing/QR, authorized stock-funding attestation (`OD-20261221-STOCK-FUNDING`), first-use activation, atomic quota engine, global single-session roaming, 300s cumulative 64-bit accounting | **Mandatory v1.0.0** | `DATA_ONLY` & `COMBINED` require owner-approved tariffs/funding; `TIME_ONLY` & `DATA_UNLIMITED` models supported in code but **commercial activation deferred (`Fail-closed`, `ADR-012`)** |
| Funded promotional sponsorship, double-entry ledger (`YER` 2-dec / `DECIMAL(18,4)`), 4-state monthly statements, 3-state payments, immutable archives, anomaly holds | **Mandatory v1.0.0** | **Direct customer purchase, checkout, payment, recharge, renewal-for-payment, and customer refunds are EXPLICITLY EXCLUDED** (`ADR-010`, `ADR-011`) |
| Unified bilingual RTL/LTR role-scoped SPA (Admin, Partner Read-Only, Guest Status, Hotspot, Finance, Support, Monitor), PDF/Excel exports, audit logs, monitoring, restricted admin-panel Updater | **Mandatory v1.0.0** | Live GitHub Actions `Linux Core CI` + `Linux Release Pipeline` on candidate SHA required (Phases 25, 29) |
| Agent registration/allocation/sales/commission writes and Agent portal | **Deferred / Gated `false` (`OD-20261221-RELEASE-ACCESS`)** | Existing code/schema preserved; agent access remains denied; customer approval does not change agent gates |
| Customer registration and self-service portal | **Approved (`OD-20261225-CUSTOMER-ACCESS`)** | Customer access, internal-wallet card purchases, and recharge requests for review are authorized; external payment capture/checkout, refunds, and breakage revenue remain prohibited |
| **Backup & Recovery (`Q23–Q28`)**: Role-restricted Backup UI, automatic AES-256-CBC local + Google Drive OAuth 2.0 (`drive.file`), 6h/20-copy cap, independent key, off-server binlogs `<= 15m` | **Mandatory v1.0.0** (Staged: Phase 21 UI contract → Phase 24 full execution & acceptance) | Requires owner Google Drive OAuth test credentials & disposable recovery drill proving `RPO <= 15m` / `RTO <= 60m` before commercial release |
| Native iOS/Android apps, PWA installable shell, Passpoint / Hotspot 2.0 (`802.11u`), advanced electronic payment gateways & online recharge, distributed multi-region HA clustering, advanced marketing/coverage maps | **Retained Future Backlog (Post-v1.0.0)** | Explicitly retained (never deleted); must not block essential v1.0.0 launch |

### 9.2 Qualification Separation & Compatibility Gate (`LP-07`)
1. **Software Completion** (local Linux/MariaDB/FreeRADIUS/Vitest/PHPUnit/CI) ≠ **Lab Qualification** ≠ **Real Device / Production Approval**.
2. **Unsupported Combinations Fail Closed**: Any router presenting an unsupported custom HotSpot template, transport adapter, storage layout, or local authentication path receives an explicit **`BLOCKED`** or **`DEFERRED`** compatibility status—**never** a pass.
3. **No Unauthorized Commercial Rollout**: Physical qualification is planned in Phases 27–28 rather than claimed early; production rollout in Phase 29 requires accepted RC, owner legal/commercial sign-offs, and explicit deployment authorization.
4. **Unresolved Owner Values & Enhancement Authority (v4.0 Screen Map Ch. 31, 43, 49)**: Final legal `LICENSE`/`NOTICE` (`ADR-008`), commercial tariffs/commissions (`ADR-009`/`ADR-010`), Google Drive OAuth credentials (`ADR-013`), VPS/domain/TLS, and physical RouterOS v6/v7 lab hardware remain explicit `OWNER_DECISION_REQUIRED` / `EXTERNAL_BLOCKED` gates—never hardcoded or assumed.

---

## 10. Stable Requirement Identifier Catalog & Staged Mapping (Step 01.10 | A01, ADR-008, Q29, LP-01–LP-07)

Policy requirements are separated from UI/service implementation so each distinct behavior carries one stable, searchable identifier without duplicate or orphan IDs. Original `A/B/C` requirement and canonical step numbering (`00.1`–`29.10`) remain strictly unchanged.

### 10.1 Core Requirement Identifier Catalog (`REQ-*`)

| REQ ID | Summary | A-Series Link | Primary Module | Target Phase(s) |
| :--- | :--- | :--- | :--- | :--- |
| `REQ-BRAND-001` | Official bilingual identity (`Wi-Fi Roam` / `تجوال واي فاي`) & source-available governance (`ADR-008`) | A02 | Core / Design System | 00, 08, 20, 29 |
| `REQ-ARCH-001` | Modular monolith stack (Laravel/Vue/MariaDB/FreeRADIUS) | A03, A42 | Architecture / Core | 04, 06, 08, 21 |
| `REQ-NET-001` | Local Internet egress; cloud control & accounting only | A04 | Network Connector | 04, 15, 26, 28 |
| `REQ-NET-002` | RouterOS v6 and v7 support without forced upgrade | A05 | Network Connector / RADIUS | 04, 07, 10, 15, 27–28 |
| `REQ-NET-003` | WireGuard (v7) + validated encrypted VPN adapter (v6) | A06 | Network Connector / Security | 04, 10, 15, 26–27 |
| `REQ-NET-004` | Local Hotspot Users / User Manager / FreeRADIUS coexistence | A07 | Network Connector | 07, 10, 15, 27–28 |
| `REQ-NET-005` | Fail-closed new unified logins & local continuity on outage | A08, A09 | Roaming / Quota / Connector | 03, 12–13, 15, 28 |
| `REQ-TENANT-001` | Multi-partner, multi-network, multi-router historical ownership | A10 | Partner / Network Manager | 05, 10 |
| `REQ-TENANT-002` | Strict read-only partner access & cross-tenant isolation (`REQ-SECURITY-001`) | A11, A12 | Authorization / Tenant Scope | 09–23, 28 |
| `REQ-GUEST-001` | Direct guest voucher use & status without registration | A13, A14 | User / Voucher / Hotspot | 09, 11, 15, 21, 28 |
| `REQ-AUTH-001` | Centralized authentication & three secure voucher credential modes | A15 | Voucher Manager / RADIUS | 07, 11, 15, 28 |
| `REQ-VOUCHER-001` | Unified voucher creation, lifecycle, batches, printing, QR & secure export | A16 | Voucher / Sales Manager | 11, 18, 22 |
| `REQ-PKG-001` | Versioned data, time, combined, open (`ADR-012`), validity & speed packages | A17, A28 | Package Manager | 03, 11, 12, 15, 28 |
| `REQ-ACT-001` | Atomic one-time activation on first verified successful use | A18 | Voucher / Session Manager | 03, 11, 13–14, 28 |
| `REQ-QUOTA-001` | Data allowance protection (`1 GB = 1e9`), upload+download, 64-bit counters | A19, A20 | Quota / Accounting Engine | 03, 05, 12, 14, 28 |
| `REQ-ROAM-001` | Cross-network voucher usage; global single active/uncertain session | A21 | Quota / Session / Roaming | 03, 05, 12–13, 28 |
| `REQ-RECON-001` | Conservative stale-session & missing-Stop reconciliation | A22 | Session / Accounting Engine | 12–14, 28 |
| `REQ-ACCT-001` | Idempotent 300s cumulative delta processing (duplicate/late/reset) | A23 | Accounting Engine | 14, 15, 28 |
| `REQ-FUND-001` | Funded paid & promotional vouchers; reject unfunded grants | A24, A29 | Rewards / Funding / Ledger | 03, 11, 12, 16, 18 |
| `REQ-BILL-001` | Network usage-based financial entitlement (`REQ-BILLING-001`), tariffs & commissions | A25, A26, A28, A30 | Billing / Agent Manager | 03, 16–18, 28 |
| `REQ-LEDGER-001` | Balanced double-entry ledger, `DECIMAL(18,4)`, `YER` (2-dec)/`Asia/Aden`/`UTC` | A27, A36 | Financial Ledger / Core | 03, 08, 16, 19, 23 |
| `REQ-SETTLE-001` | Monthly partner statements (4 states) & separate 3-state payment status | A31, A32, A33 | Settlement Manager | 03, 19, 28 |
| `REQ-ARCHV-001` | Immutable archived snapshots (`REQ-ARCHIVE-001`), cross-month & late adjustments | A34, A35 | Archive / Settlement | 03, 16, 19 |
| `REQ-FRAUD-001` | Explainable anomaly flags, evidence preservation & payout holds | A37 | Fraud Detection / Settlement | 14, 17, 19, 22–23 |
| `REQ-AUDIT-001` | Append-only redacted audit trail for sensitive actions | A38 | Audit / Security | 08, 09, 16, 19, 24–25 |
| `REQ-OPS-001` | Service/router/accounting monitoring, encrypted local & Google Drive backup/restore | A39, A40 | Monitor / Backup Manager | 04–06, 08–10, 14, 21, 24, 26–28 |
| `REQ-UPD-001` | Restricted admin-panel Updater with provenance & safe rollback | A41 | Installer / Updater | 25, 28 |
| `REQ-UI-001` | Arabic/English RTL/LTR, English digits `0-9`, WCAG 2.2 AA responsive, exports | A43 | Design System / Reports | 08, 20, 22 |
| `REQ-OSS-001` | Lawful open-source reference analysis & provenance tracking | A44 | Reference Analysis | 02, 23 |
| `REQ-SCOPE-001` | Mandatory v1 launch scope & retained post-v1 backlog | A01, A45, A46 | Release Planning / Infra | 01, 21, 23, 26, 29 |

### 10.2 Supplemental Requirement ID Register (`LP-01`–`LP-07` | `OD-20261220-HOTSPOT`)

| Supplemental ID | Scope & Behavior | Primary Module(s) | Implementing Canonical Steps | Evidence Type & Final Gate |
| :--- | :--- | :--- | :--- | :--- |
| `LP-01` | Admin navigation (`Networks → Login Page Management` 3 tabs) & Router Details `Login Page` tab sharing one service & server-side RBAC | Routers / Admin SPA / Auth | `01.2`, `04.2`, `05.1`, `08.1`, `09.4`, `20.1–20.8`, `21.1`, `21.10`, `21.11` | Software (`Vitest`, `PHPUnit`) + Staging UI review (`23`, `27`) |
| `LP-02` | Router-local unified entry page, original local HotSpot page & local auth preservation, optional single button, zero account/app/central-page dependency | Network Connector / Hotspot Assets | `01.3`, `01.4`, `10.5`, `15.7`, `20.4`, `21.5`, `27.6`, `28.5` | Software + Lab fixtures (`10`, `15`) + Physical RouterOS v6/v7 field proof (`27–28`) |
| `LP-03` | Safe authorized Connector over VPN, inventory, immutable encrypted pre-change original baseline backup (independent of Phase 24 DB backup), fail-closed unsupported adapters | Network Connector / Security | `04.7`, `05.1`, `10.5`, `23.7`, `24.5`, `27.6` | Software + Connector lab (`10.5`) + Real router baseline backup/restore (`27–28`) |
| `LP-04` | Deployment lifecycle (one or fleet), desired vs. verified observed version/state tracking, post-publish local+unified verification, job & consent audit | Routers / Connector / Audit | `04.2`, `05.1`, `08.6`, `10.5`, `21.1`, `21.10`, `23.7`, `27.6`, `28.5` | Software (`PHPUnit`) + Multi-router pilot evidence (`27–28`) |
| `LP-05` | Reversible button operations (`Add`, `Update`, `Move`, `Hide`, `Show`, `Remove`) & recovery (`Restore Previous Release`, `Restore Original Page`) with exact per-profile scope | Routers / Connector / Admin SPA | `01.2`, `10.5`, `21.1`, `21.5`, `21.10`, `23.7`, `24.8`, `27.6`, `28.5` | Software (`PHPUnit`, `Vitest`) + Physical router rollback & restore proof (`27–28`) |
| `LP-06` | Design editor, versioned drafts/approved releases, checksummed manifests, and exact diff preview prior to mutation | Routers / Design System / Admin SPA | `04.2`, `05.1`, `20.1–20.8`, `21.1`, `21.5`, `23.7` | Software (`PHPUnit`, `Vitest`, `vue-tsc`) |
| `LP-07` | Qualifying evidence gate separating software completion, lab fixtures, and individual RouterOS v6/v7 physical device qualification; unsupported targets marked `BLOCKED`/`DEFERRED` | QA / Release / Field Qualification | `01.9`, `01.11`, `23.7`, `25.10`, `27.6`, `28.5`, `29.1` | Independent QA (`23`, `25`) + Physical RouterOS v6/v7 pilot sign-off (`27–29`) |

### 10.3 Staged v1.4 Consistency Mapping (`LP-01–LP-07`, `Q23–Q29`, `ADR-010/011`)

| Governance Stream | Architecture / Data (`04–05`) | Shared Core / RBAC / Connector (`08–10`) | Staged UI & Engines (`11–21`) | Verification, Backup & Release (`23–29`) | Evidence Distinction |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **`LP-01`–`LP-07`** | `04.2`, `04.7` (service/API ownership); `05.1` (target/profile, draft/release, immutable baseline, observed state, consent/audit) | `08.1`, `08.6` (shared settings/jobs); `09.4` (RBAC); `10.5` (Connector + protected router baseline, no Phase 24 DB backup dependency) | `15.7` (coexistence); `20.1–20.8` (shared UI design); `21.1`, `21.5`, `21.10`, `21.11` (final branded router-local assets & dual UI entry points) | `23.7` (QA); `24.8` (recovery); `25.10` (RC); `27.6`, `28.5`, `29.1` (physical RouterOS v6/v7 pilot & release) | Local/Software verified; Device/Field proof **pending Phases 27–28** |
| **`Q23–Q29` (Backup & Recovery)** | `04.2` (Backup service/API ownership); `05.1` (policy, provider, job, catalog, binlog checkpoint, key ref, status, evidence) | `08.6` (shared jobs/audit); `09.4` (MFA/RBAC restricted access) | `21.1`, `21.8`, `21.11` (staged role-restricted UI contract, validated settings, explicit disabled state where runner/provider pending) | `24.5–24.10` (full Google Drive OAuth, automatic encryption, 6h/20 cap, binlogs `<=15m`, isolated recovery drill proving `RPO<=15m`/`RTO<=60m`); `26–28` (production requalification) | Local script verified; Provider (Google Drive OAuth) & Disposable Restore RPO/RTO proof **pending Phase 24/26/28** |
| **`ADR-010` / `ADR-011` (No Refunds & External-Only Sales)** | `03.1`, `03.6`, `03.11` (business rules: no direct purchase/refund/unused-expiry billing) | `11.3–11.8` (voucher lifecycle & funded promo guards) | `16.4`, `16.6`, `17.1`, `18.2–18.7`, `19.4–19.7`, `21.3` (ledger, commissions, external sales, linked reversals, guest UI without checkout/recharge/refund) | `29.1`, `29.8` (release gate confirming commercial policy & zero unapproved rates) | Software verified; Real commercial tariffs/agreements **pending owner decision** |
| **`OD-20261221` Release Access & Stock Funding, as amended by `OD-20261225` for customer scope only** | `01.2`, `01.4`, `01.5`, `01.7`, `01.9` (release boundary & stock-funding attestation) | `09.4`, `11.3–11.8` (agent gates remain `false`; pristine-batch attestation) | `16.9`, `18.1–18.8`, `21.1–21.4` (`voucher_stock_fundings` balanced cash/deferred liability; zero `sales_orders`/`sold_at`/agent writes; customer gates enabled only under the later decision) | `23.7`, `29.1` (regression gates for applicable agent restrictions, customer access and zero side effects) | Software verified locally; live CI & commercial/release gates remain pending |

- **Subordinate Screen-Chapter Trace Labels (v4.0 Screen Map `Ch. 28, 31, 42–43, 49`)**: Screen chapters map strictly as subordinate trace labels onto existing `REQ-*` and `LP-01–LP-07` IDs (`Ch. 02, 17–27, 44–49` → `REQ-OPS-001`, `REQ-AUDIT-001`, `REQ-UPD-001`, `LP-01..07`; `Ch. 03–06, 45, 48` → `REQ-GUEST-001`, `REQ-AUTH-001`, `LP-02`; `Ch. 07–08, 35–39, 45–46` → `REQ-TENANT-002`, `REQ-SETTLE-001`, `REQ-ARCHV-001`; `Ch. 11–15, 34` → `REQ-VOUCHER-001`, `REQ-FUND-001`, `REQ-BILL-001`, `REQ-LEDGER-001`; `Ch. 21, 40–41` → `REQ-QUOTA-001`, `REQ-ROAM-001`, `REQ-RECON-001`, `REQ-ACCT-001`). **Zero new canonical step or requirement IDs introduced.**

---

### 10.4 Material Conflicts Surfaced & Reconciled (Phase 01 Acceptance Gate)

| Conflict Area | Earlier / Ambiguous Assumption | Binding Owner Resolution & Traceability |
| :--- | :--- | :--- |
| **Direct Guest Access (`A13`)** | Earlier draft implied customer registration before voucher use | **Reconciled (`Corrected A13`, §4)**: Mandatory direct account-free voucher login & status in all 3 credential modes; accounts strictly optional; zero fabricated guest records |
| **Licensing & Repository Terms (`ADR-008`)** | Generic OSS/MIT assumptions in early templates | **Reconciled (`ADR-008`, §8)**: Public GitHub `bingattban/WiFiRoam` under Owner-Controlled Source-Available terms (NOT OSI); draft `LICENSE`/`NOTICE` pending owner legal sign-off |
| **Direct Customer Purchase & Refunds (`ADR-010`, `ADR-011`)** | Early generic commerce wording ("customer buys" / refund window) | **Reconciled (`ADR-010`, `ADR-011`, §4–§7)**: Direct customer purchase, checkout, payment, recharge, renewal-for-payment, and customer refunds are **excluded**; unused expired allowance creates zero usage billing/payables/revenue; linked accounting reversals preserved |
| **Time-Only & Data-Unlimited Plans (`ADR-012`)** | Unbounded time/open plan activation risk | **Reconciled (`ADR-012`, §5, §9)**: Supported in code/schema, **commercial activation deferred (`Fail-closed`)**; future open plans settled strictly by confirmed bytes |
| **Backup & Recovery Placement (`Q23–Q29`)** | Single-phase vs. staged UI/execution placement | **Reconciled (`v1.4` §2, §8, §10.3)**: Staged Phase 21 role-restricted UI contract → Phase 24 full Google Drive OAuth, automatic encryption, 6h/20 cap, binlogs `<=15m`, and disposable restore proving `RPO<=15m`/`RTO<=60m` |
| **HotSpot Page Management (`OD-20261220-HOTSPOT`)** | Risk of replacing partner original HotSpot page or adding a separate portal | **Reconciled (`LP-01`–`LP-07`, §2–§4, §9)**: Integrated into existing `Networks` nav + Router Details tab; original local page/auth protected; router-local unified page; immutable pre-change backup independent of Phase 24 DB backup |
| **Release Access & Stock Funding (`OD-20261221`)** | Earlier v2.3/v1.2 text included active agent sales & customer portals in v1 | **Reconciled (`OD-20261221-RELEASE-ACCESS` & `OD-20261221-STOCK-FUNDING`, §2, §4, §5, §7, §9)**: Admin issuance/print + authorized stock-funding attestation active; agent/customer portals & writes disabled by default (`false`, preserved as deferred code) |

---

## OD-20261220 — Mandatory acceptance amendments
- Public source-available project with reserved owner rights and preserved third-party permissions; no assumption of OSI classification.
- Commercial tariffs and commissions versioned and admin-configured, YER default (two displayed decimals), optional other currencies, exact accounting. No direct customer purchase, checkout, payment or recharge. No ordinary customer refund. Unused expired allowance excluded from usage accounting and network compensation.
- Configure 300-second interim reporting and test real RouterOS v6/v7 local quota enforcement, handoff, cumulative deduplication and Start/Stop. Data/time/combined/open supported in code; time-only/open production activation deferred; future open settlement by confirmed bytes.
- Add admin Google Drive connect/disconnect/change, manual/automatic backup, schedule and retention settings, real total/free quota, last verified success. Automatically encrypted, separate recovery key, 6-hour snapshots capped at 20; newest verified before deleting oldest. Preserve independent binlogs <=15 minutes. No paid budget. Verified isolated recovery and accounting reconciliation required to demonstrate <=15m RPO / <=60m RTO.
- Owner decision record and amended sources govern any earlier generic examples; qualification and actual commercial values remain pending.


## OD-20261220-HOTSPOT — Login Page Management (ADR-014 organizational label)

[H] Owner decision OD-20261220-HOTSPOT — Login Page Management. Preserve participating networks' original HotSpot pages, styling, advertisements, existing functions, credentials, local card/HotSpot/User Manager/local RADIUS systems and local Internet egress. Add one standardized Wi-Fi Roam unified-card login button to a verified safe position in the original page; open a separate branded, locally stored unified HotSpot login page on the same router. No replacement of the original local page, required user account, phone app, public Internet before authentication or mandatory central-page dependency. The authorized central Network Connector connects over approved VPN, inventories each device/profile and original files/settings, stores and verifies an encrypted independent pre-change backup, prepares isolated versioned assets and minimal reversible patch, previews exact diff, obtains scoped authorization, stages/uploads and activates only via compatible secure adapters, verifies both actual local and unified login paths and original functionality, then records per-router/profile evidence or safely restores. Support RouterOS v6/v7 only when individually qualified; unsupported custom template, transport, storage or local-auth path blocks publishing. No arbitrary overwrite or production changes without recorded authorization. Add the Login Page Management administrative section with preview, design editing, target selection, publish to one or all qualified authorized networks, deployment verification, installed version, previous release restoration, button removal and original-file/settings restoration. Router detail contains scoped preview, add/update/move/hide/show/remove button, restore original, status and history; both UI entry points use the same service, permissions, events and records. See Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt for binding UI, security, state and acceptance details.
See docs/LOGIN_PAGE_MANAGEMENT_SPEC.txt; do not infer runtime implementation. Existing ADR-008–013 remain.

## V1.4 approved consistency and execution placement

APPROVED V1.4 CONSISTENCY AND EXECUTION-ENVIRONMENT CLARIFICATION (2026-12-20)
1. The current release has no direct customer purchase, on-server sale/payment capture, checkout, recharge, renewal-for-payment or customer refund (unused or partly used cards); no ordinary refund window or approval role. Authentic authorized externally evidenced sale/inventory/funding records are separate; no fictitious financial event. Authorized cancellation is not a repayment. Linked accounting corrections/reversals remain mandatory. Unused or expired allowance creates no usage billing, network payable, usage revenue or customer cash balance. Only actual confirmed consumption is settled per serving network. Platform and agent commission agreement/basis/version controls remain unchanged.
2. Approved YER two-decimal display, exact internal monetary precision, one effective tariff across common/per-network/per-package options, versioned prices/policies/commissions and no retroactive financial recalculation remain binding. Models for data/time/combined/data-unlimited are supported; time-only and open/data-unlimited commercial activation deferred; future open network settlement on confirmed bytes only. Interim accounting: 300 seconds; local bounded enforcement and prompt Start/Stop/reconciliation remain mandatory.
3. Phase 04 designs existing-module Page Management and Backup & Recovery service/API ownership; Phase 05 designs scoped target/profile, page draft/release/manifest, immutable original baseline, prior/pre-change snapshot, desired vs verified observed deployment/version, job/consent/audit; backup policy/provider/job/catalog/log checkpoint/key reference/status/evidence. Phase 08 shared settings/jobs and Phase 09 RBAC; Phase 10 Connector plus protected router-file baseline and lab fixtures. Final branded router-local assets in 20/21.5. No dependency on the future Phase 24 full database backup to protect an original page in Phase 10. All page actions share one Connector, existing authorization and exact per-profile scope. No page action changes accounting, local login or WAN routing.
4. Backup & Recovery in Phase 21 is a real role-restricted navigation, validated persisted settings and available real status/account action contract; missing runner/provider actions must be disabled with explicit Phase 24 reason, never active fake controls or invented status. Phase 21.11 and 23.7 verify existing available actions and record the only staged backup-specific capability, assigned to 24.5–24.10 (not permission to defer unrelated required functions). Phase 24 completes all backup UI actions, actual local/Google Drive transfer, automatic encryption, manual and automatic jobs, schedule/count, actual quota/unknown state, independent key and verified off-host binary-log chain and recovery; 24.10 is full acceptance. Use a separate disposable Linux recovery environment and authorized free Google Drive test account, no production VPS required. If provider/account/space is unavailable, local independent recovery can prove generic recovery only; actual Drive proof and required acceptance remain blocked/pending, with needed owner access explicitly reported; no substitute fake pass. Production account/destination requalified in 26–28.
5. Defaults: full backup every 6h; maximum 20 verified full snapshots (oldest pruned only after new verified replacement; transient staging not counted); names include Asia/Aden weekday/date/time and unambiguous UTC/unique identifier. Admin may adjust schedule/count within cap and recovery targets. Original router baseline/pre-change records and needed incremental log chain are protected separately, not rotated as the 20 full database snapshots. Automatic encrypted transfer, protected independent recovery key, real quota/status, no implicit deletion on account change, no paid service without separate approval. Off-host binlogs continuously/within 15 minutes; target RPO <=15 min, RTO <=60 min including recovery reconciliation, actual measured proof required. Never claim local-only results as external success.
6. Environment classification: local drafting/implementation/tests may use isolated Linux/Docker/VM and real MariaDB/FreeRADIUS. Preserve owner-directed step-by-step authorization, PR and exact-candidate CI workflow; no unsupported forward progression. Linux Core and Linux Release run concurrently; required Release tests before final package/image, applicable artifact checks then both paths pass on actual candidate SHA before merge; no Windows packages for this Linux project. Phase 24 and 25 software implementation/qualification can be conducted in isolated lab without production VPS; exact CI/Alpha gate still required. Phase 26.1–26.2 sizing/research local; 26.3–26.8 actual authorized VPS/DNS/TLS/security/VPN/provider/monitoring. Phase 27 exact candidate staging and authorized actual router/profile evidence; Phase 28 local preparation/software checks plus actual multi-network device/field/pilot evidence; Phase 29 local planning only until real accepted RC, approved terms and explicit production deployment authorization. No simulation certifies field operation, no unauthorized purchase/deployment/router mutation, and no unperformed test claimed passed. Preserve phase gates and existing special step order 06.4 before 06.1–06.3, 12.5 before 12.2–12.4.
7. The corrections reconcile approved requirements and placement, not new commercial decisions or new roadmap IDs. All active source references are the versions bundled in this release: Technical Specification v2.3, Master Development Roadmap v2.3, Mandatory AI Development Rules v2.3, Owner Decisions EN v1.2, Login Page Management Specification EN v1.1, Detailed Implementation Guide EN v1.4 and execution package EN v1.4. Earlier releases are historical only. All unresolved actual tariff/contract/funding values, provider access/capacity, qualification, legal/application readiness and implementation evidence remain genuinely pending.
