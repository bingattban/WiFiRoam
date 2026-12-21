# Wi-Fi Roam (تجوال واي فاي) — Architectural & Product Decision Register

**Phase:** 03–05 Governance & Decision Log  
**Version:** 1.3.0  
**Date:** 2026-12-20

This register records all binding architectural, operational, and governance decisions (`ADR-001` through `ADR-014`), distinguishing approved policy from remaining configuration and evidence.

> **Governance Note (`OD-20261220` / `OD-20261220-HOTSPOT`)**: This register records binding owner-approved architectural and business decisions (`ADR-001`–`ADR-014`). Policy approval is distinct from live configuration, physical RouterOS qualification, Google Drive OAuth setup, and production deployment authorization.


---

## Summary Index

| ID | Title | Status | Blocking Scope |
| :--- | :--- | :--- | :--- |
| `ADR-001` | Repository Name (`WiFiRoam`) vs. Technical Slug (`wifi-roam`) | APPROVED | None |
| `ADR-002` | Clean-Room Implementation & GPL Zero-Copy Policy | APPROVED | All code phases |
| `ADR-003` | Modular Monolith in Laravel + Vue.js + MariaDB | APPROVED | Phase 06+ |
| `ADR-004` | FreeRADIUS `rlm_rest` Integration & Synchronous Auth / Durable Accounting | APPROVED | Phase 07.9 PoC |
| `ADR-005` | MariaDB/InnoDB as Single Authoritative Store for Quota & Finance | APPROVED | Phase 05+ |
| `ADR-006` | Transactional Outbox Pattern for Reliable Event Handoffs | APPROVED | Phase 06+ |
| `ADR-007` | RouterOS v7 WireGuard + RouterOS v6 Validated Secure VPN Adapter | APPROVED (v6 transport pending 07.9/15 verification) | Phase 15 |
| `ADR-008` | Repository Software License Selection | **APPROVED POLICY** | License notice and dependency validation before distribution |
| `ADR-009` | Production Partner Tariffs & Currency Rounding Display Precision | **APPROVED POLICY** | Actual values/agreements unset |
| `ADR-010` | Platform & Agent Commission Schedules | **APPROVED POLICY** | Actual values/agreements unset |
| `ADR-011` | Voucher Refund & Expired Prepaid Breakage Policy | **APPROVED — NO REFUND / NO UNUSED-QUOTA BILLING** | Confirm implementation |
| `ADR-012` | Time-Only / Open-Plan Commercial Settlement Formula | **APPROVED — commercial activation deferred** | Verify models and disabled gate |

| `ADR-013` | Encrypted Google Drive backup and recovery | **APPROVED POLICY** | Actual connection, quota and recovery evidence pending |
| `ADR-014` | HotSpot Login Page Management (`OD-20261220-HOTSPOT`, `LP-01`–`LP-07`) | **APPROVED POLICY** | Non-financial page management; physical RouterOS v6/v7 qualification pending |

---

## Detailed Decision Records

### ADR-001: Repository Name (`WiFiRoam`) vs. Technical Slug (`wifi-roam`)
- **Status:** `APPROVED` (Observed from live GitHub repo `https://github.com/bingattban/WiFiRoam` and PR #1)
- **Context:** Technical Specification v2.0 defines the technical slug as `wifi-roam`, while the owner initialized the actual GitHub repository as `bingattban/WiFiRoam` (commit `7e1e63f`, merged via PR #1).
- **Decision:** Keep the live GitHub repository name `WiFiRoam` unchanged (zero unauthorized renames) and use `wifi-roam` as the internal technical/package/service slug (`composer.json`, `package.json`, systemd units, database name).
- **Consequences:** Preserves live GitHub URLs and PR #1 provenance cleanly.

### ADR-002: Clean-Room Implementation & GPL Zero-Copy Policy
- **Status:** `APPROVED` (`docs/LICENSES.md`, `A44`)
- **Context:** Phase 02 verified that PHPNuxBill (`GPL-2.0-or-later`), RADIUSdesk (`GPL-3.0`), OpenWISP RADIUS (`GPL-3.0`), and daloRADIUS (`GPL-2.0`) are copyleft projects, while FreeRADIUS (`GPL-2.0`) runs as an external standalone daemon.
- **Decision:** Zero source code, templates, or SQL snippets will be copied from any GPL-licensed reference project. FreeRADIUS interacts strictly over network/HTTP protocol boundaries (`rlm_rest`, RADIUS UDP/TCP). All Laravel/Vue/MariaDB code is written clean-room.
- **Consequences:** Supports the owner-controlled source-available decision in `ADR-008`; distribution obligations must still be checked.

### ADR-003: Modular Monolith Architecture
- **Status:** `APPROVED` (`B01`–`B05`, Phase 04.1)
- **Context:** The platform targets a single-VPS operational baseline (`A38`) with strict ACID consistency across voucher quotas, sessions, and double-entry financial ledgers.
- **Decision:** Build a Laravel modular monolith organized by clear domain module boundaries (`app/Modules/<ModuleName>`) paired with a Vue.js 3 + TypeScript + Tailwind CSS SPA and MariaDB/InnoDB. Do not split into microservices.
- **Consequences:** Enables single-database ACID transactions across quota locks and ledger postings while maintaining modular separation.

### ADR-004: FreeRADIUS `rlm_rest` Integration
- **Status:** `APPROVED` (Executable verification mandatory in Phase 07.9)
- **Context:** Standard FreeRADIUS `rlm_sql` checks static `radcheck`/`radreply` rows without enforcing complex multi-tenant transactional locks, immutable first-use activation, or single-session handover logic cleanly.
- **Decision:** Use FreeRADIUS `rlm_rest` calling authenticated internal Laravel HTTP endpoints over loopback/private network for `authorize`, `authenticate` (or password retrieval for PAP/CHAP verification), and `accounting`. Pair with RADIUS `Class` attribute correlation tokens and `Message-Authenticator` enforcement.
- **Consequences:** Centralizes all domain invariants in MariaDB-backed Laravel transactions; requires strict latency budgeting and the Phase 07.9 executable PoC with real FreeRADIUS + `radtest`.

### ADR-005: MariaDB/InnoDB as Single Authoritative Store
- **Status:** `APPROVED` (`A21`, `A23`, `A28`, Phase 04.3)
- **Context:** Cache-first quota tracking (e.g., Redis-only counters) risks double-spend or lost accounting on crashes/evictions.
- **Decision:** MariaDB (InnoDB, `READ COMMITTED` / `REPEATABLE READ` with explicit `SELECT ... FOR UPDATE` row locks) is the **sole authoritative source of truth** for voucher balances, reservations, sessions, accepted usage, and financial journals. Redis is optional and strictly non-authoritative (queues, ephemeral caching, rate limiting).
- **Consequences:** Guarantees ACID durability and eliminates split-brain quota drift.

### ADR-006: Transactional Outbox for Reliable Async Handoffs
- **Status:** `APPROVED` (Phase 04.6)
- **Context:** Dispatching async jobs (financial journal postings, CoA disconnect retries, notifications) directly from HTTP controllers risks silent loss or orphan jobs if DB transactions roll back or queue brokers fail.
- **Decision:** Persist domain events inside an `outbox_events` table within the **same MariaDB transaction** as the state mutation. A durable worker relays outbox rows idempotently using unique `idempotency_key` constraints on consumers.
- **Consequences:** Guarantees at-least-once delivery with idempotent processing and zero lost financial postings.

### ADR-007: Dual-Generation RouterOS Transport (v7 WireGuard + v6 Validated Secure VPN)
- **Status:** `APPROVED` (RouterOS v6 adapter selection requires hardware/lab validation in Phase 07.9 / Phase 15)
- **Context:** Participating partner networks run both RouterOS v7 (native WireGuard) and legacy RouterOS v6 (no native WireGuard) (`A05`).
- **Decision:** Abstract NAS transport behind a shared `NetworkTunnelAdapter` interface: WireGuard for RouterOS v7, and a validated encrypted VPN tunnel (IPsec/IKEv2 or L2TP/IPsec — exact choice confirmed on real RouterOS v6 hardware in Phase 15) for RouterOS v6. Both transports carry **control/RADIUS/CoA traffic only**, preserving 100% local Internet egress (`A04`).
- **Consequences:** Protects legacy v6 partners without compromising transport encryption or local egress.

### ADR-008: Owner-controlled source-available code
- **Status:** APPROVED by owner 2026-12-20.
- Public repository `bingattban/WiFiRoam`; owner-developed source is available for inspection; rights reserved. No grant of commercial use, modification or redistribution beyond explicit permissions, subject to GitHub terms and third-party licenses. Do not label this OSI open source. Preserve dependencies' notices and obligations; verify the owner-approved notice and actual distribution before release.

### ADR-009: Production partner tariffs and currency
- **Status:** APPROVED POLICY; actual values unset.
- Default YER; other currencies supported explicitly; no implicit conversion. Display YER to two decimal places; exact decimal/fixed-point ledger and documented rounding.
- Shared, per-network and per-package tariff options configured by administration; select one unambiguous effective version for each accepted usage event. No commercial activation without approved tariff, price and funding.

### ADR-010: Platform and agent commissions
- **Status:** APPROVED POLICY; actual values unset.
- Platform percentage, fixed or both; agreed basis per network/package. Agent percentage, fixed and per-agent/package schedules; liable party per agreement. No hard-coded amounts, duplicated fixed commissions or retroactive recalculation.
- No direct customer purchase, checkout, payment or recharge on this server in current release. Sale-based commission only for authentic, approved externally evidenced sales; no fabricated sale entries. Preserve inventory/issuance and independently evidenced external events.

### ADR-011: Refunds and expired unused allowance
- **Status:** APPROVED, no customer refunds for unused or partially used cards. No refund window or ordinary refund approval permission.
- Unused quota at expiry is not billed, not network payable, not platform usage revenue, not a customer cash balance. Only accepted actual consumption per serving network creates partner usage settlement; expiry never creates a sale or usage event.
- Correct accounting errors with authorized linked reversal/adjustment, not customer refund. Policy is versioned/effective-dated; any future refund enablement requires explicit owner approval and legal/accounting validation.

### ADR-012: Package types and settlement
- **Status:** APPROVED models; commercial time-only and data-unlimited/open activation deferred.
- Support data, time-only, combined and data-unlimited models; configurable upload/download/unlimited speed, quota, connected hours, validity, sale price and settlement tariff; real RouterOS v6/v7 enforcement. Future open-plan compensation is based only on confirmed bytes at each network, not time.
- Configure unified Hotspot interim accounting to 300 seconds (5 minutes), validate actual behavior; Start/Stop and immediate local limit enforcement remain essential. No activation before funding, configured tariffs, reconciliation and qualification.

### ADR-013: External backup and recovery
- **Status:** APPROVED POLICY; implementation and external account/restore evidence pending.
- Google Drive linked by authorized admin later via OAuth 2.0; no paid budget unless separately authorized. Encrypt automatically before transfer, no interactive backup password, retain recovery key independently of primary server and repository. Default one full snapshot every 6 hours; at most 20 verified full snapshots locally and mirrored externally; configurable up to cap. Replace oldest only after successful verification. Name by weekday/date/time Asia/Aden and unique UTC metadata. Preserve MariaDB binary logs off-server within 15 minutes, separately from full snapshots. RPO <=15 min and RTO <=60 min targets require representative restore proof.
- Administration: connect/disconnect/change account, automatic/manual backup, schedule/retention controls, actual quota usage/free capacity, last successful backup local and remote, failures, audits and authorization. No commercial release on unverified recovery.


## OD-20261220-HOTSPOT — Login Page Management (ADR-014 organizational label)

[H] Owner decision OD-20261220-HOTSPOT — Login Page Management. Preserve participating networks' original HotSpot pages, styling, advertisements, existing functions, credentials, local card/HotSpot/User Manager/local RADIUS systems and local Internet egress. Add one standardized Wi-Fi Roam unified-card login button to a verified safe position in the original page; open a separate branded, locally stored unified HotSpot login page on the same router. No replacement of the original local page, required user account, phone app, public Internet before authentication or mandatory central-page dependency. The authorized central Network Connector connects over approved VPN, inventories each device/profile and original files/settings, stores and verifies an encrypted independent pre-change backup, prepares isolated versioned assets and minimal reversible patch, previews exact diff, obtains scoped authorization, stages/uploads and activates only via compatible secure adapters, verifies both actual local and unified login paths and original functionality, then records per-router/profile evidence or safely restores. Support RouterOS v6/v7 only when individually qualified; unsupported custom template, transport, storage or local-auth path blocks publishing. No arbitrary overwrite or production changes without recorded authorization. Add the Login Page Management administrative section with preview, design editing, target selection, publish to one or all qualified authorized networks, deployment verification, installed version, previous release restoration, button removal and original-file/settings restoration. Router detail contains scoped preview, add/update/move/hide/show/remove button, restore original, status and history; both UI entry points use the same service, permissions, events and records. See Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt for binding UI, security, state and acceptance details.
See docs/LOGIN_PAGE_MANAGEMENT_SPEC.txt; do not infer runtime implementation. Existing ADR-008–013 remain.
- **Step `03.11` Non-Financial Boundary (`LP-01`, `LP-02`, `LP-05`)**: Login Page layout and button controls (`Add/Update/Move/Hide/Show/Remove/Restore`) never alter commercial funding, voucher issuance/activation, local voucher accounting, or approved tariffs. `Hide`/`Remove`/`Restore` is strictly page management—not a voucher ban, cancellation, financial transaction, or active session disconnect. Complete network offboarding is a separately authorized administrative process.

## V1.4 approved consistency and execution placement

APPROVED V1.4 CONSISTENCY AND EXECUTION-ENVIRONMENT CLARIFICATION (2026-12-20)
1. The current release has no direct customer purchase, on-server sale/payment capture, checkout, recharge, renewal-for-payment or customer refund (unused or partly used cards); no ordinary refund window or approval role. Authentic authorized externally evidenced sale/inventory/funding records are separate; no fictitious financial event. Authorized cancellation is not a repayment. Linked accounting corrections/reversals remain mandatory. Unused or expired allowance creates no usage billing, network payable, usage revenue or customer cash balance. Only actual confirmed consumption is settled per serving network. Platform and agent commission agreement/basis/version controls remain unchanged.
2. Approved YER two-decimal display, exact internal monetary precision, one effective tariff across common/per-network/per-package options, versioned prices/policies/commissions and no retroactive financial recalculation remain binding. Models for data/time/combined/data-unlimited are supported; time-only and open/data-unlimited commercial activation deferred; future open network settlement on confirmed bytes only. Interim accounting: 300 seconds; local bounded enforcement and prompt Start/Stop/reconciliation remain mandatory.
3. Phase 04 designs existing-module Page Management and Backup & Recovery service/API ownership; Phase 05 designs scoped target/profile, page draft/release/manifest, immutable original baseline, prior/pre-change snapshot, desired vs verified observed deployment/version, job/consent/audit; backup policy/provider/job/catalog/log checkpoint/key reference/status/evidence. Phase 08 shared settings/jobs and Phase 09 RBAC; Phase 10 Connector plus protected router-file baseline and lab fixtures. Final branded router-local assets in 20/21.5. No dependency on the future Phase 24 full database backup to protect an original page in Phase 10. All page actions share one Connector, existing authorization and exact per-profile scope. No page action changes accounting, local login or WAN routing.
4. Backup & Recovery in Phase 21 is a real role-restricted navigation, validated persisted settings and available real status/account action contract; missing runner/provider actions must be disabled with explicit Phase 24 reason, never active fake controls or invented status. Phase 21.11 and 23.7 verify existing available actions and record the only staged backup-specific capability, assigned to 24.5–24.10 (not permission to defer unrelated required functions). Phase 24 completes all backup UI actions, actual local/Google Drive transfer, automatic encryption, manual and automatic jobs, schedule/count, actual quota/unknown state, independent key and verified off-host binary-log chain and recovery; 24.10 is full acceptance. Use a separate disposable Linux recovery environment and authorized free Google Drive test account, no production VPS required. If provider/account/space is unavailable, local independent recovery can prove generic recovery only; actual Drive proof and required acceptance remain blocked/pending, with needed owner access explicitly reported; no substitute fake pass. Production account/destination requalified in 26–28.
5. Defaults: full backup every 6h; maximum 20 verified full snapshots (oldest pruned only after new verified replacement; transient staging not counted); names include Asia/Aden weekday/date/time and unambiguous UTC/unique identifier. Admin may adjust schedule/count within cap and recovery targets. Original router baseline/pre-change records and needed incremental log chain are protected separately, not rotated as the 20 full database snapshots. Automatic encrypted transfer, protected independent recovery key, real quota/status, no implicit deletion on account change, no paid service without separate approval. Off-host binlogs continuously/within 15 minutes; target RPO <=15 min, RTO <=60 min including recovery reconciliation, actual measured proof required. Never claim local-only results as external success.
6. Environment classification: local drafting/implementation/tests may use isolated Linux/Docker/VM and real MariaDB/FreeRADIUS. Preserve owner-directed step-by-step authorization, PR and exact-candidate CI workflow; no unsupported forward progression. Linux Core and Linux Release run concurrently; required Release tests before final package/image, applicable artifact checks then both paths pass on actual candidate SHA before merge; no Windows packages for this Linux project. Phase 24 and 25 software implementation/qualification can be conducted in isolated lab without production VPS; exact CI/Alpha gate still required. Phase 26.1–26.2 sizing/research local; 26.3–26.8 actual authorized VPS/DNS/TLS/security/VPN/provider/monitoring. Phase 27 exact candidate staging and authorized actual router/profile evidence; Phase 28 local preparation/software checks plus actual multi-network device/field/pilot evidence; Phase 29 local planning only until real accepted RC, approved terms and explicit production deployment authorization. No simulation certifies field operation, no unauthorized purchase/deployment/router mutation, and no unperformed test claimed passed. Preserve phase gates and existing special step order 06.4 before 06.1–06.3, 12.5 before 12.2–12.4.
7. The corrections reconcile approved requirements and placement, not new commercial decisions or new roadmap IDs. All active source references are the versions bundled in this release: Technical Specification v2.3, Master Development Roadmap v2.3, Mandatory AI Development Rules v2.3, Owner Decisions EN v1.2, Login Page Management Specification EN v1.1, Detailed Implementation Guide EN v1.4 and execution package EN v1.4. Earlier releases are historical only. All unresolved actual tariff/contract/funding values, provider access/capacity, qualification, legal/application readiness and implementation evidence remain genuinely pending.

## ADR-015 — Owner-Approved Portal Onboarding, Email OTP, Screen Design Uploader & Dynamic Portal Content (2026-12-21)

- **Status**: Accepted (Owner-Approved Additive Extensions Outside Original EN v1.4 Execution Steps)
- **Scope**:
  1. **Themed Root Landing Page (`PublicWebsiteView.vue`)**: Displays the unified Wi-Fi voucher value proposition, partner profit model, public participating network discovery, and direct entry points for guest voucher balance checks (zero mandatory account), sign-in, and network-owner-only registration.
  2. **Network-Owner-Only Self-Registration with Email OTP & Admin Approval Gate (`PartnerRegisterView.vue`, `PartnerRegistrationsPanel.vue`, `LaravelMailOtpGateway`)**: Collects the 9 owner-specified fields (`owner_name`, `network_name`, `coverage_areas`, `username`, `email`, `password` >=6 chars with >=3 English letters, `password_confirmation`, `alomqi_account_number`, `accepted_terms`), verifies email ownership via SMTP OTP, records `accepted_terms_version`, and strictly blocks platform login (`ACCOUNT_PENDING_ADMIN_APPROVAL`) until an authorized administrator approves the request (or provisions an account directly).
  3. **Admin Screen Design Uploader (`ScreenDesignUploaderPanel.vue`, `ScreenDesignUploadService`, `useActiveScreenDesign.ts`)**: Allows authorized admins to drag-and-drop validated ready-made HTML/CSS/JSON design files for 7 target screens (`landing_website`, `login_screen`, `partner_register`, `guest_voucher`, `partner_portal`, `agent_portal`, `hotspot_unified_login`), with automatic security scanning, `/admin*` lockout immunity, and `Zero-CDN` + `$(link-login-only)` + `<form` enforcement plus explicit promotion to `login_page_releases` (`ADR-014`) without mutating routers directly.
  4. **Admin-Editable Partner Terms & Landing Theme (`PortalSettingsAndTermsPanel.vue`, `PortalContentSettingsService`, `portal_content_settings`)**: Persists versioned bilingual partner onboarding terms and root landing theme colors/copy (`hero_from`, `hero_to`, `accent_color`, `hero_title_*`, `hero_subtitle_*`).
- **Architectural & Governance Guardrails**: Does not modify the Modular Monolith topology, subscriber traffic isolation, `FreeRADIUS` non-modification rule, double-entry financial ledger (`A01–A46`), guest zero-account guarantee, or `ADR-008`–`ADR-014`.

### Conflict Resolution Notes (2026-12-21 GitHub Merge)
- **Agent Portal (`OD-20261221-RELEASE-ACCESS`)**: `/agent` remains disabled and redirected to `/guest` (`release_access.agent_sales_enabled = false`, `customer_accounts_enabled = false`); `agent_portal` is retained in `ScreenDesignUploadService::SCREEN_CATALOG` for future release readiness only.
- **Unified Sign-In (`PortalSignIn.vue`)**: Authentication is unified inside `PortalSignIn.vue` (supporting `/login` and embedded `/partner` & `/admin` portals, username/email login, TOTP MFA enrollment, `EnsureReleasePortalAccess` `portal_layer` enforcement, and localized approval-status errors).
- **Fail-Closed Defaults & Stock Funding (`OD-20261221-STOCK-FUNDING`)**: `enforce_privileged_mfa`, `require_ledger_backed_funding`, and `require_disk_artifact_verification` default to `true` in `config/wifi_roam.php` (`false` in `phpunit.xml`), while retaining `VoucherStockController`, `VoucherBatchFundingService`, `VoucherStockPanel.vue`, and `php:8.2.37-fpm-bookworm` / `nginx:1.30.9-alpine`.
