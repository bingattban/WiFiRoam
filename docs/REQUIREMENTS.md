# Wi-Fi Roam — Requirements Specification (Phase 01)

- **Document Version**: 1.1
- **Date**: 2026-12-20
- **Roadmap Coverage**: Phase 01 (Steps 01.1–01.10)
- **Governing Baseline**: `Wi-Fi-Roam-Technical-Specification-v2.3.txt` (A01–A46, including corrected A13)

---


> OD-20261220: Owner-approved requirements, not implementation evidence. This replacement is based on the supplied phase25 snapshot dc4fd10; compare with the exact current repository revision before applying.

## 1. Product Vision & Traffic Path (Step 01.1 | A04)

Wi-Fi Roam (**تجوال واي فاي**) is a centralized cloud authorization, quota accounting, and financial clearing platform that allows independent MikroTik hotspot networks to accept a unified Internet voucher.

- **Control Plane (Cloud)**: Voucher validation, authorization decisions, atomic quota reservation, cumulative usage accounting, session tracking, partner statements, and double-entry financial clearing.
- **Data Plane (Local)**: Every subscriber's Internet traffic exits directly through the participating local network's ISP connection. The cloud server NEVER proxies or carries customer Internet traffic.

```text
DATA PLANE (Local Internet Egress — Zero Cloud Proxy):
  [Subscriber Device] <---> [Partner MikroTik Router (v6/v7)] <---> [Partner Local ISP] <---> [Internet]

CONTROL & ACCOUNTING PLANE (Centralized Cloud):
  [Partner MikroTik Router] <=== Encrypted VPN (WG / IPsec) ===> [FreeRADIUS (rlm_rest)] <---> [Laravel 12 + MariaDB]
```
- **Reference Roaming Flow (10 GB Unified Voucher)**:
  1. Customer buys a 10 GB (`10,000,000,000` bytes) unified voucher (no customer account required).
  2. Connects to **Network A**: consumes 3 GB (`3,000,000,000` bytes) → session closes & reconciles → remaining balance = 7 GB; Network A credited for 3 GB.
  3. Connects to **Network B**: consumes 2 GB (`2,000,000,000` bytes) → session closes & reconciles → remaining balance = 5 GB; Network B credited for 2 GB.
  4. Connects to **Network C**: consumes 5 GB (`5,000,000,000` bytes) → quota exhausted → remaining balance = 0 GB; Network C credited for 5 GB.
  5. Attempts **Network D**: `Access-Reject` (0 GB remaining; zero credit).

---

## 2. Central Administration Functional Requirements (Step 01.2 | A10, A12, A42)

All administrative workspaces (Admin, Finance, Support, Monitor, and restricted Updater) reside in **one modular web application** segmented by server-side RBAC roles:

- **Partner, Network & Router Administration**: Onboard/suspend partners, register multiple networks per partner, manage multiple MikroTik routers (`RouterOS v6` and `v7`) with unique NAS identities, per-device RADIUS secrets, and VPN peer configs; preserve historical ownership on transfer.
- **Catalog & Voucher Administration**: Create versioned packages (data, time, combined, calendar validity, configurable up/down speeds), generate batches, manage lifecycle states, control secure printing/export, and configure funded free/promotional campaigns.
- **Session & Operational Supervision**: Inspect active/historical/unresolved sessions, issue authorized `Disconnect-Request`, monitor router/service health, review fraud/anomaly flags and payout holds, inspect append-only audit logs, and manage backups and verified admin-panel updates.
- **Financial Administration**: Manage versioned tariffs and commission rules, inspect double-entry ledger, review/reconcile/archive monthly partner statements, record partial/full payments, and post linked adjustments/reversals.

### Preliminary Roles Matrix (Step 01.2 | Server-Side RBAC)

| Role | Scope | Networks/Routers | Vouchers/Packages | Sessions/CoA | Ledger/Statements | Backups/Updates |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `super_admin` | Global | Full | Full | Full | Full | Full |
| `operations_admin` | Global | Manage | Manage | Supervise/Disconnect | Read-only | Monitor |
| `finance_admin` | Global | Read-only | Read-only | Read-only | Reconcile/Archive/Pay/Hold | None |
| `support_agent` | Global | Read-only | Lookup | Read-only | None | None |
| `monitor_viewer` | Global | Health read-only | None | Summary read-only | None | Health read-only |
| `updater_admin` | Global | None | None | None | None | Verified updates/backups |
| `partner_owner` | Owned `partner_id` | Read-only | Own usage stats | Own sessions read-only | Own statements read-only | None |
| `sales_agent` | Own agent scope | None | Manage assigned inventory / externally evidenced sales only | None | Own commissions read-only | None |

---

## 3. Partner Functional Requirements (Step 01.3 | A11, A12, A31)

- **Strict Read-Only Access**: Partners can view operational and financial records ONLY for networks they own (including historical periods where they owned a network).
- **Visibility Scope**: Active unified sessions, historical sessions, confirmed usage (bytes & seconds), distinct voucher counts, optional known registered customer counts (strictly separated from guest voucher counts), period-to-date entitlements, monthly statements (with per-network breakdowns), payment status/history, and archived snapshots.
- **Explicit Denials**: Partners MUST NEVER modify balances, tariffs, usage, statements, archives, or system settings; MUST NEVER view other partners' data, admin screens, or live server/router secrets; and MUST NEVER bypass isolation via direct API calls, parameter tampering, or background exports.

---

## 4. Customer & Guest Voucher Requirements (Step 01.4 | Corrected A13, A14, A15)

- **Mandatory Direct Guest Use (A13)**: Any holder MUST be able to authenticate on participating hotspots, activate validity on first successful use, roam across networks, and check remaining data/time/expiry/usage history **without creating an account, registering, or providing phone/email**. Never create hidden or fabricated customer records for guests.
- **Three Credential Modes (A15)**:
  1. Username-only (the voucher code itself is the secret; no empty-password bypass).
  2. Matching username and password (code = secret).
  3. Distinct username and password.
- **Scoped Guest Balance Access (A14)**: Requires valid voucher credentials or a securely established limited voucher session; reveals ONLY that voucher's remaining allowance, expiry, and usage history—never other vouchers or account data.
- **Optional Customer Account**: Customers may voluntarily register and securely claim/associate vouchers without disabling direct voucher login or turning vouchers into registration-only credentials.

---

## 5. Voucher Lifecycle & Promotional Sponsorship (Step 01.5 | A16, A17, A18, A24)

- **Lifecycle States**: `GENERATED` → `AVAILABLE` → `SOLD_ISSUED` → `ACTIVE` → (`EXHAUSTED` | `EXPIRED` | `SUSPENDED` | `CANCELLED`).
- **First-Successful-Use Activation (A18)**: Calendar validity starts atomically **once** upon first verified successful network admission—never on generation, sale, issue, registration, or failed login. Roaming never resets validity.
- **Package Limits (A17)**: Support data-only, time-only, and combined packages with independent calendar validity and configurable upload/download speeds. First exhausted limit or expiry terminates entitlement.
- **Funded Sponsorship (A24, A29)**: Centrally issued free/promotional vouchers and welcome credits MUST have an approved funding source (platform, partner, or approved sponsor) and enforced budget/exposure caps. Local partner free credits stay completely independent in the local router system.

| Lifecycle Transition / Action | Responsible Actor | Cost / Funding Source | Key Guard |
| :--- | :--- | :--- | :--- |
| `DRAFT -> GENERATED` | `super_admin` / `operations_admin` | Prepaid inventory or pre-funded `promotional_budget` | Reject unfunded promo grants (`A24`) |
| `GENERATED -> SOLD` | `sales_agent` / `operations_admin` | Authorized externally evidenced sale + versioned commission (no server checkout) | Creates balanced entry only for a genuine authorized external financial event |
| `SOLD -> ACTIVE` | System (RADIUS `Access-Accept`) | Locked against voucher quota | Immutable `activated_at_utc` set once (`A18`) |
| `ACTIVE -> EXHAUSTED / EXPIRED` | System (Accounting / Clock) | Previously funded | Blocks further `Access-Accept` |
| `SOLD -> REFUNDED` | None (current release) | Customer refunds disabled | Reject for unused and partially used vouchers |
| `ACTIVE -> SUSPENDED / REVOKED` | `super_admin` / `operations_admin` | Audited adjustment if applicable | Mandatory `reason_code` + `audit_logs` |

---

## 6. Roaming, Sessions, Quota & Accounting Requirements (Step 01.6 | A08, A09, A19–A23)

- **Units (A19, A20)**: Integer bytes (`BIGINT UNSIGNED`, `1 GB = 1,000,000,000` bytes, upload + download); connection time in integer seconds distinct from calendar validity.
- **Global Single-Session Invariant (A21)**: At most **one** active or unresolved/uncertain grant per voucher globally across all networks and devices, enforced via MariaDB/InnoDB transactions and row locks.
- **Handover & Outages (A08, A09, A22)**: Network switch requires confirmed closure and safe reconciliation. During cloud/VPN outage, new unified logins fail closed, active sessions remain bounded by local router limits, and local vouchers continue unaffected. Missing `Stop` or router reboot leaves exposure marked `UNRESOLVED`—never blindly released.
- **Cumulative Accounting (A23)**: Separate raw observations from accepted usage; reconstruct 64-bit counters (octets + Gigawords); compute idempotent deltas (`100 -> 150 -> 150(dup) -> 200 = 200 MB`); emit durable billing events via transactional outbox.

---

## 7. Billing, Ledger, Settlement & Archive Requirements (Step 01.7 | A25–A37)

- **Versioned Tariffs & Commissions (A25, A26, A28)**: Configurable shared, network-specific or package-specific per-GB tariffs; one effective version and platform/agent commissions with immutable historical snapshots. Zero hard-coded commercial rates in code.
- **Double-Entry Ledger (A27, A36)**: Append-only balanced debit/credit journal in exact `DECIMAL` arithmetic (no floats), default currency `YER` (configurable), `UTC` storage, `Asia/Aden` accounting timezone (configurable), idempotent event keys, and linked reversal/adjustment entries.
- **Monthly Statements & Archives (A31–A35)**: Independent monthly statement per partner with per-network breakdown; 4-state lifecycle (`OPEN` → `UNDER_REVIEW` → `RECONCILED` → `ARCHIVED`); calendar rollover never auto-closes prior months; independent 3-state payment tracking (`UNPAID`, `PARTIAL`, `PAID`); immutable archived snapshots; linked adjustments for late evidence.
- **Anomaly Review & Holds (A37)**: Explainable anomaly detection flags suspect usage and places payout holds until authorized human review—never invents usage or makes automatic accusations.

---

## 8. Non-Functional Requirements (Step 01.8 | A38–A43, A46)

- **Security & Privacy (A38)**: Server-side RBAC/tenant isolation, TOTP MFA for privileged roles, per-router unique RADIUS secrets & VPN keys, HTTPS/TLS, rate limiting, append-only audit trail with redacted logs, zero secrets in public repo.
- **Localization & Mobile UX (A43)**: Full Arabic (RTL) and English (LTR) UI, Western/English digits `0–9` in both locales (including PDF/Excel/print), mobile-first responsive layout, WCAG 2.2 AA accessibility considerations, lightweight offline-safe captive portal pages.
- **Observability, Backup & Updates (A39–A41)**: Service/router/queue/backup health indicators, automatic encrypted local and Google Drive off-server backups (6h/20 verified snapshots, independently recoverable keys and <=15m binlog shipping) with post-restore event reconciliation before resuming grants/payouts, and restricted admin-panel Updater with artifact checksum/provenance verification and safe rollback.
- **Measured Scalability & Cost (A46)**: Start on one cost-effective Linux VPS + off-server encrypted backup storage; scale only on measured latency/throughput evidence and owner budget approval.

| NFR Area | Verifiable Criterion / Evidence | Pending Decision / Target |
| :--- | :--- | :--- |
| Tenant Isolation (`A41`) | Cross-partner API & CSV export tests return HTTP `403` | Verified in automated suite |
| Secret Hygiene (`A42`) | `git grep` secret scan + `SecretRedactor` unit tests pass | TLS/HSTS & key rotation in Phase 26 |
| Outage Containment (`A09`) | Central outage returns fail-closed reject for new unified logins | Physical MikroTik drill in Phase 28 |
| Backup & Recovery (`A40`) | `backup-mariadb.sh` (`SHA-256`) + `restore-mariadb.sh` isolated drill | Google Drive OAuth, retention, binlogs and actual <=15 min RPO / <=60 min RTO qualification |
| Localization (`A43`) | Arabic RTL default, English LTR toggle, Western digits `0–9`, decimal GB | Verified in Vitest (`FormattersAndPortals.spec.ts`) |
| Performance / Throughput | Benchmark RADIUS auth & interim latency under measured load | Target SLA pending Phase 28 field load measurement |

---

## 9. Release Scope Separation (Step 01.9 | A45)

### Mandatory v1.0.0 Commercial Scope
- Multi-partner, multi-network, multi-router (`RouterOS v6/v7`) inventory and secure VPN/RADIUS connector with local voucher coexistence.
- Direct guest voucher login/status (all 3 credential modes, no mandatory account) + optional voluntary customer account association.
- Package versioning, voucher batches, secure printing/QR, first-use activation, atomic quota engine, global single-session roaming, cumulative 64-bit accounting.
- Funded sales/promotional sponsorship, essential agent inventory, authorized external sale records and commissions (no direct customer purchase), double-entry ledger, versioned tariffs, 4-state monthly partner statements, independent payment tracking, immutable archives & adjustments, anomaly holds.
- Unified bilingual RTL/LTR role-scoped web application (Admin, Partners, Users, Agents, Hotspot, Finance, Support, Monitor), reports/PDF/Excel exports, audit logs, monitoring, encrypted off-server backup/restore, and restricted admin-panel Updater.

### Retained Future Backlog (Post-v1.0.0 — Not Deleted)
- Native iOS/Android mobile applications and PWA offline installable shell.
- Passpoint / Hotspot 2.0 (802.11u) seamless Layer 2/3 roaming.
- Advanced automated electronic payment gateways and self-service online recharge integrations.
- Distributed multi-region / high-availability database and application clustering.
- Advanced marketing automation, interactive partner coverage maps, and extended public website features.

---

## 10. Stable Requirement Identifier Catalog (Step 01.10 | A01)

| REQ ID | Summary | A-Series Link | Primary Module | Target Phase(s) |
| :--- | :--- | :--- | :--- | :--- |
| `REQ-BRAND-001` | Official bilingual identity (`Wi-Fi Roam` / `تجوال واي فاي`) | A02 | Core / Design System | 00, 08, 20, 29 |
| `REQ-ARCH-001` | Modular monolith stack (Laravel/Vue/MariaDB/FreeRADIUS) | A03, A42 | Architecture / Core | 04, 06, 08, 21 |
| `REQ-NET-001` | Local Internet egress; cloud control & accounting only | A04 | Network Connector | 04, 15, 26, 28 |
| `REQ-NET-002` | RouterOS v6 and v7 support without forced upgrade | A05 | Network Connector / RADIUS | 04, 07, 10, 15, 27–28 |
| `REQ-NET-003` | WireGuard (v7) + validated encrypted VPN adapter (v6) | A06 | Network Connector / Security | 04, 10, 15, 26–27 |
| `REQ-NET-004` | Local Hotspot Users / User Manager / FreeRADIUS coexistence | A07 | Network Connector | 07, 10, 15, 27–28 |
| `REQ-NET-005` | Fail-closed new unified logins & local continuity on outage | A08, A09 | Roaming / Quota / Connector | 03, 12–13, 15, 28 |
| `REQ-TENANT-001` | Multi-partner, multi-network, multi-router historical ownership | A10 | Partner / Network Manager | 05, 10 |
| `REQ-TENANT-002` | Strict read-only partner access & cross-tenant isolation | A11, A12 | Authorization / Tenant Scope | 09–23, 28 |
| `REQ-GUEST-001` | Direct guest voucher use & status without registration | A13, A14 | User / Voucher / Hotspot | 09, 11, 15, 21, 28 |
| `REQ-AUTH-001` | Three secure voucher credential modes (no empty-password bypass) | A15 | Voucher Manager / RADIUS | 07, 11, 15, 28 |
| `REQ-VOUCHER-001` | Full voucher lifecycle, batches, printing, QR, and secure export | A16 | Voucher / Sales Manager | 11, 18, 22 |
| `REQ-PKG-001` | Versioned data, time, combined, validity, and speed packages | A17, A28 | Package Manager | 03, 11, 12, 15, 28 |
| `REQ-ACT-001` | Atomic one-time activation on first verified successful use | A18 | Voucher / Session Manager | 03, 11, 13–14, 28 |
| `REQ-QUOTA-001` | Integer bytes (`1 GB = 1e9`), upload+download, 64-bit counters | A19, A20 | Quota / Accounting Engine | 03, 05, 12, 14, 28 |
| `REQ-ROAM-001` | Global single active/unresolved session per voucher | A21 | Quota / Session / Roaming | 03, 05, 12–13, 28 |
| `REQ-RECON-001` | Conservative stale-session & missing-Stop reconciliation | A22 | Session / Accounting Engine | 12–14, 28 |
| `REQ-ACCT-001` | Idempotent cumulative delta processing (duplicate/late/reset) | A23 | Accounting Engine | 14, 15, 28 |
| `REQ-FUND-001` | Funded paid & promotional vouchers; reject unfunded grants | A24, A29 | Rewards / Funding / Ledger | 03, 11, 12, 16, 18 |
| `REQ-BILL-001` | Versioned partner/shared tariffs & configurable commissions | A25, A26, A28, A30 | Billing / Agent Manager | 03, 16–18, 28 |
| `REQ-LEDGER-001` | Balanced double-entry ledger, `DECIMAL`, `YER`/`Asia/Aden`/`UTC` | A27, A36 | Financial Ledger / Core | 03, 08, 16, 19, 23 |
| `REQ-SETTLE-001` | Monthly partner statements (4 states) & separate payment status | A31, A32, A33 | Settlement Manager | 03, 19, 28 |
| `REQ-ARCHV-001` | Immutable archived snapshots, cross-month & late adjustments | A34, A35 | Archive / Settlement | 03, 16, 19 |
| `REQ-FRAUD-001` | Explainable anomaly flags, evidence preservation & payout holds | A37 | Fraud Detection / Settlement | 14, 17, 19, 22–23 |
| `REQ-AUDIT-001` | Append-only redacted audit trail for sensitive actions | A38 | Audit / Security | 08, 09, 16, 19, 24–25 |
| `REQ-OPS-001` | Service/router/accounting monitoring, encrypted backup & restore | A39, A40 | Monitor / Backup Manager | 06, 08, 10, 14, 21, 24, 28 |
| `REQ-UPD-001` | Restricted admin-panel Updater with provenance & safe rollback | A41 | Installer / Updater | 25, 28 |
| `REQ-UI-001` | Arabic/English RTL/LTR, English digits `0-9`, responsive, exports | A43 | Design System / Reports | 08, 20, 22 |
| `REQ-OSS-001` | Lawful open-source reference analysis & provenance tracking | A44 | Reference Analysis | 02, 23 |
| `REQ-SCOPE-001` | Mandatory v1 launch scope & retained post-v1 backlog | A01, A45, A46 | Release Planning / Infra | 01, 21, 23, 26, 29 |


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
