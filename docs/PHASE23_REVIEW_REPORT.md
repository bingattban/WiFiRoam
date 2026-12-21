# Phase 23 — Security, Quality and Integration Review Report

**Project**: Wi-Fi Roam | تجوال واي فاي  
**Branch**: `feat/group-f-phases-23-25`  
**Base Verified SHA**: `cbe4b7f` (Phase 22 complete)  
**Review Date (UTC)**: `2026-12-21` (updated post-OD-20261220 & OD-20261220-HOTSPOT)

---

## Part 01 — Architecture, Code, Builds, and Database Integrity (`23.1`–`23.3`)

### 23.1 Architecture & Duplication Review
- **Single Source of Truth Verified**:
  - **Double-Entry Financial Ledger**: `journal_entries` has **1** authoritative write site across the entire codebase (`App\Modules\Finance\Services\DoubleEntryLedgerService::postBalancedEntry`).
  - **Quota Ledger & Authoritative Quotas**: `voucher_quotas` mutations are strictly confined to `VoucherGeneratorService` (grant), `QuotaRoamingEngine` (reserve/release/reconcile), `UsageAccountingEngine` (accepted delta consumption), and `SalesRefundAndCancellationService` (refund reversal).
  - **Reporting & Exports**: `AuthoritativeReportService` and `ScopedReportExportService` query strictly from accepted tables (`accepted_usage_records`, `voucher_quotas`, `roaming_sessions`, `sales_orders`, `agent_commission_records`, `partner_entitlements`, `monthly_statements`). Raw accounting packets (`raw_accounting_observations`) are never summed as usage; they are read only for operational `anomaly_flag` counts in `DiscoveryAndAnomalyVisibilityService`.
  - **Anomaly Detection**: Phase 22.8 exposes Phase 17.9 `billing_anomaly_holds` directly without creating a duplicate detection or accounting engine.
- **Post-OD-20261220 / HOTSPOT Re-Verification (2026-12-21)**: Re-confirmed `1` authoritative `journal_entries` write site (`DoubleEntryLedgerService.php`), `0` blanket suppressions across `backend/app/` and `frontend/src/`, and clean separation between `PlatformUpdaterService`/`RollbackRecoveryService` and Login Page Management.
- **Decision**: Zero duplicate engines or conflicting state machines found; no unnecessary refactoring required.

### 23.2 Code, Static Analysis, Frontend Types, Builds & Configuration Review
- **Blanket Suppressions Scan**: `0` occurrences of `@phpstan-ignore`, `eslint-disable`, `@ts-ignore`, or `@ts-nocheck` across `backend/app/` and `frontend/src/`.
- **Secret & Stale Artifact Scan**: `0` tracked `.env`, `.pem`, `.key`, or `.sqlite` files in Git.
- **Backend Quality Gates**:
  - Laravel Pint: `PASS` (`170` files)
  - Larastan / PHPStan (Level 5): `[OK] No errors`
  - PHPUnit (`php artisan test` on live MariaDB `127.0.0.1:3307`): `100 passed (1423 assertions)`
- **Frontend Quality Gates**:
  - Prettier: `PASS`
  - ESLint: `PASS`
  - `vue-tsc --noEmit`: `PASS`
  - Vitest: `9 passed (25 tests)`
  - `vite build`: `1646 modules transformed` (`dist/assets/index-*.js` built cleanly)

### 23.3 Database Integrity, Migrations, Rollbacks & Query Plans (MariaDB)
- **Schema Integrity**: `31` Laravel migrations (all `31` include `down()` and pass `php -l`; latest `2026_12_20_120000_create_backup_and_recovery_tables.php`, expanded from the initial `61`-table / `125`-FK baseline with `OD-20261220` & `OD-20261220-HOTSPOT` tables).
- **Real Defect Found & Fixed**:
  - **Defect `DB-23.3-01`**: `php artisan migrate:rollback --step=5` failed on `2026_12_19_300000_enhance_settlement_payments_and_immutable_archives.php:66` with `SQLSTATE[HY000]: 1553 Cannot drop index 'idx_statement_archives_partner_period': needed in a foreign key constraint`.
  - **Fix**: Reordered `down()` to drop foreign keys (`partner_id`, `accounting_period_id`) before dropping `idx_statement_archives_partner_period`. Verified full `migrate:fresh` → `migrate:rollback --step=6` → `migrate` cycle passes cleanly on live MariaDB.
- **High-Volume Reporting Index Optimization**:
  - Added migration `2026_12_19_350000_add_phase23_high_volume_reporting_indexes.php` adding composite indexes `idx_roaming_sessions_partner_started (partner_id, started_at_utc)` and `idx_sales_orders_agent_sold (agent_id, sold_at_utc)`.
- **Verified MariaDB `EXPLAIN` Plans**:
  - `accepted_usage_records` by `(partner_id, observed_at_utc)`: `range` via `accepted_usage_records_partner_id_observed_at_utc_index`.
  - `partner_entitlements` by `(partner_id, accounting_period_id)`: `ref` via FK/composite index.
  - `roaming_sessions` by `(router_id, acct_session_id)` and `(partner_id, started_at_utc)`: indexed (`ref`/`range`).
  - `notifications` by `(user_id, read_at_utc)`: `ref` + `Using index`.

---

## Part 02 — Security, Roaming/Accounting, and Financial Integrity (`23.4`–`23.6`)

### 23.4 Comprehensive Security Review
- **Authentication, MFA, Rate Limiting & Session Protection**:
  - Verified Laravel Sanctum login, `/me`, logout, token expiry rejection, suspended account blocking, TOTP MFA enforcement, and login brute-force throttling (`IdentityAndTenantIsolationTest`).
  - Failed login audits redact credentials (`sanctum login me logout and redacted failed login audit`).
- **RBAC, Server-Side Tenant Isolation & IDOR Protection**:
  - Verified all 8 seeded roles separate Super Admin, Finance, Network Ops, Support, and Read-Only Partner scopes (`IdentityAndTenantIsolationTest`, `PartnerNetworkConnectorTest`, `BillingPostingReconciliationAndViewsTest`, `Phase19MonthlyCycleAndCorrectionsTest`).
  - Verified strict server-side partner scoping across networks, routers, sessions, statements, payments, archives, exports, and scheduled jobs — cross-tenant reads/mutations are rejected server-side without relying on frontend guards.
- **Secrets, Credentials & Audit Redaction**:
  - Controllers and diagnostics omit `radius_secret_encrypted`, `mfa_secret_encrypted`, `secret_verifier`, and `code_lookup_hash` from API listings, exports, and audit payloads.
  - Device credential rotation and revocation verified (`PartnerNetworkConnectorTest`).
- **API, FreeRADIUS Integration & Private Network Boundaries**:
  - Internal RADIUS endpoints enforce constant-time `hash_equals` verification on `X-Radius-Internal-Token` (`RadiusGatewayController.php`) alongside NAS VPN source IP verification (`RadiusAccountingDisconnectVpnTest`).
  - All `DB::raw`/`selectRaw`/`whereRaw` usages verified to use parameterized bindings with zero raw user-input SQL interpolation.
  - `docker-compose.yml` binds private infrastructure services strictly to `127.0.0.1` (`3306`, `6379`, `8080`, `1812/udp`, `1813/udp`).
- **Login Page Management Security Review (`OD-20261220-HOTSPOT` `LP-01`, `LP-03`, `LP-06`) & Fixes**:
  - Verified `LoginPageManagementController` role checks, VPN-only management scope, `SafeHotspotPatchEngine` strict marker patching, zero generic shell/file proxy exposure, and `AuditLogger` coverage.
  - **Fix `SEC-23.4-LP-01`**: Added `SecretRedactor::redactText()` and applied it to `failure_reason` and `last_error_summary` in `LoginPageManagementService.php` so adapter error strings can never persist inline tokens/passwords.
  - **Fix `SEC-23.4-LP-02`**: Added a strictly sandboxed `<iframe sandbox="" referrerpolicy="no-referrer" :srcdoc="previewHtml">` preview in `LoginPageManagementPanel.vue` (zero script execution, zero same-origin/cookie access).
- **Result**: Zero unresolved critical or high security findings in software/configuration scope. Production TLS/firewall/WireGuard live host hardening remains subject to Group G VPS deployment (`FIELD-PENDING`).

### 23.5 Roaming & Accounting Integrity Review
- **Multi-Network Roaming & Quota Exhaustion (`3 + 2 + 5 = 10 GB` + 4th Network Denial)**:
  - Verified cumulative quota accounting across Networks A, B, and C (`3 GB + 2 GB + 5 GB = 10 GB`) followed by deterministic `Access-Reject` on Network D once remaining quota reaches `0` (`RoamingQueryAndJourneyTest`, `RadiusGatewayAndMikrotikMappingTest`).
- **Idempotency, Counter Resets & Rollover**:
  - Verified duplicate `Access-Request` and duplicate accounting packet deduplication, 64-bit `Acct-Input/Output-Gigawords` rollover, non-negative counter reset handling, and the cumulative `100 -> 50 -> 0 -> 50` sequence with outbox crash recovery (`AccountingIngestionAndCountersTest`, `AccountingIdempotencyAndFinalizationTest`, `AccountingEventsDiagnosticsAndCumulativeExampleTest`).
- **Missing Stop, Unresolved Sessions & Safe Handover**:
  - Verified session state machine transitions, blocking of reopened finalized sessions, conservative quota locking on uncertain/missing-Stop sessions until audited reconciliation, reused `Acct-Session-Id` separation after router reboot, and safe handover requiring verified `Stop` after `Disconnect-ACK` (`QuotaRoamingAccountingRadiusTest`, `SessionStateMachineHandoverRecoveryTest`).
- **Evidence Boundary (Software vs. Physical Field)**:
  - **Software / MariaDB Verified**: All protocol state transitions, MikroTik RouterOS v6/v7 attribute mappings, disconnect ACK/NAK/timeout correlation, and accounting math are verified against live MariaDB (`127.0.0.1:3307`).
  - **Physical Hardware / Live Network (`FIELD-PENDING` — Group G)**: Real MikroTik RB/Hotspot RADIUS UDP packets over WireGuard VPN, real router reboot/packet-loss behavior, and live CoA/Disconnect round-trips require physical hardware and VPS field testing in Phases 26–29.

### 23.6 Financial & Accounting Integrity Review
- **Double-Entry Ledger & Exact Arithmetic**:
  - Verified balanced double-entry journal atomicity, period guards, chart-of-accounts entity validation, exact `DECIMAL(18,4)` arithmetic with zero-drift cumulative small-value rounding, and interrupted-transaction rollback leaving zero partial postings (`FinancialLedgerFoundationTest`, `LedgerIdempotencyCorrectionsAndQueriesTest`, `LedgerQualificationAndFundedPathTest`).
- **Historical Tariffs, Prepaid Obligations & Funded Promotions**:
  - Verified historical tariff version preservation, partner-specific rates, platform commission calculation, unapproved open-plan blocking, prepaid sale-vs-consumption separation, and strict rejection of unfunded or over-budget promotional consumption (`BillingTariffsRatingAndRoundingTest`, `BillingScenarioAndAnomalyHoldTest`, `CommissionsRefundsAndRewardsTest`).
- **Commissions, Refunds, Anomaly Holds & Settlement/Archives**:
  - Verified agent commission versioning, idempotent payouts, linked reversals, active-session refund guards, targeted `billing_anomaly_holds` excluding only affected payables, independent payment statuses, immutable monthly statement archives protected against later usage/rate changes, and idempotent post-archival late adjustments (`MonthlyPeriodsStatementsAndLifecycleTest`, `SettlementPaymentsEngineAndImmutableArchivesTest`, `Phase19MonthlyCycleAndCorrectionsTest`).

- **OD-20261220 Commercial & Accounting Policy Alignment (`ADR-009`–`ADR-012`, `300s Interim-Update`)**: Verified `wifi_roam.php` enforces `interim_update_seconds = 300`, `DECIMAL(18,4)` / 2-decimal YER display, `allow_direct_customer_checkout = false`, `allow_customer_refunds = false`, `recognize_expired_breakage_as_revenue = false`, and `time_only_and_open_plan_enabled = false` (fail-closed by default).

### Part 02 Verification Summary (Live MariaDB `127.0.0.1:3307`)
- Targeted 20-suite security, roaming/accounting, and financial verification run (`php artisan test`): **`66 passed (944 assertions)`** in `2.99s`.

---

## Part 03 — Integrated Workflows, Workload Performance, and License/Provenance Audit (`23.7`–`23.9`)

### 23.7 Integrated Workflow Verification
- **Backend End-to-End MariaDB Integration**:
  - Full PHPUnit suite (`php artisan test` against live MariaDB `10.11.19` on `127.0.0.1:3307`) verifies UI-contract API endpoints across Admin, Partner, Guest, Agent, and Finance portals, FreeRADIUS `authorize`/`accounting` packet handling, scoped reports/exports, and notifications/alerts.
- **Frontend Portal & Component Integration**:
  - Vitest suite (`9` test files, `25` tests) verifies Vue 3 portal routing, RTL Arabic layout, design-system components, Admin/Partner/Guest/Agent/Finance views, and Western numeral formatting.
  - Production SPA bundle (`vite build`) compiles cleanly (`1646 modules transformed`).
- **Login Page Management (`OD-20261220-HOTSPOT` `LP-01`–`LP-07`) Integrated Workflow Evidence Matrix** (reusing Phase 21.11 suites without duplication):
  - `LP-01`–`LP-02` (Design/Preview, Unique Managed Marker, Preserved Local Form): Verified via `SafeHotspotPatchEngine.php`, `LoginPageManagementTest.php`, and `LoginPagesAndBackupPanels.spec.ts` (including `<iframe sandbox="">` preview `SEC-23.4-LP-02`).
  - `LP-03`–`LP-05` (Scoped Approval, Immutable `ORIGINAL_BASELINE` + `PRE_OPERATION`, Rollback & Restore-Original, Drift Protection): Verified in software/MariaDB fixtures; physical RouterOS v6/v7 VPN/file transfer remains `PENDING_PHYSICAL_HARDWARE_QUALIFICATION`.
  - `LP-06`–`LP-07` (RBAC, Secret Redaction, Per-Target Observed Status): Verified including `SecretRedactor::redactText()` (`SEC-23.4-LP-01`) and `MonitorSection.vue` badge/alert parity; live router observation remains `FIELD-PENDING`.
- **Backup & Recovery Staged Gate (`v1.4` / `OD-20261220 [B]/[U]`)**: Backup settings, RBAC, navigation, and `BackupAndRecoveryPanel.vue` / `BackupAndRecoveryController.php` verified locally; live Google Drive OAuth 2.0 upload/download/decryption and RPO/RTO proof remain explicitly gated to Phase 24.10 external qualification (never certified prematurely).
- **Browser Runtime Note**:
  - In the isolated container sandbox, headless Chromium times out under crashpad restrictions (documented sandbox constraint); full live browser E2E click-through against deployed Nginx + PHP-FPM + MariaDB + FreeRADIUS remains part of Group G staging verification (`FIELD-PENDING`).

### 23.8 Representative Synthetic Workload Performance Baseline (`A46`)
- **Test Environment**: PHP `8.2.37` (NTS), MariaDB `10.11.19` (`127.0.0.1:3307`), Node `v18.20.4`, `2` vCPUs, `7.8 GiB` RAM.
- **Synthetic Workload**: `3` partners, `3` networks, `3` MikroTik NAS routers (RouterOS V6 & V7), `50` sold 10 GB vouchers, `50` RADIUS `authorize` requests, `150` RADIUS `accounting` packets (`50` Start + `100` Interim-Update -> `100` `accepted_usage_records`), all `7` authoritative scoped reports, and `20` public discovery requests.
- **Measured Results (Single-Process Laravel HTTP Kernel -> Live MariaDB)**:
  - **RADIUS Authorize (`/api/internal/radius/authorize`, `50/50` HTTP 200)**: `min 2.34 ms`, `p50 3.68 ms`, `p95 4.20 ms`, `p99 5.23 ms`, `max 18.11 ms` (cold start), `273.9 req/s`.
  - **RADIUS Accounting (`/api/internal/radius/accounting`, `150/150` HTTP 200, `150/150` accepted)**: `min 1.60 ms`, `p50 2.12 ms`, `p95 2.60 ms`, `p99 3.97 ms`, `max 6.20 ms`, `464.9 req/s`.
  - **Authoritative Scoped Reports (all `7` types)**: `1.01–1.84 ms` per report, bounded `5–6` SQL queries per report (zero N+1 query patterns).
  - **Public Discovery (`/api/v1/public/discovery`, `20/20` HTTP 200)**: `p50 1.62 ms`, `p95 2.30 ms`, `514.3 req/s`.
  - **Peak PHP Memory**: `34 MB`.
- **Capacity & Bottleneck Observations (No Unsupported Promises)**:
  - Application + InnoDB execution is sub-5 ms at p95 for both RADIUS authorize and accounting on the synthetic dataset, with bounded SQL query counts (`5–6` queries per report).
  - Multi-worker concurrency (`PHP-FPM` + `Nginx`), real `k6` HTTP load, `radperf` UDP throughput, and WireGuard RTT on production VPS hardware are **not** simulated here and remain `FIELD-PENDING` (Group G).

### 23.9 Third-Party Licenses & Provenance Audit (`A44`)
- Audited `backend/composer.lock` (`78` prod + `38` dev packages) and `frontend/package-lock.json` / `node_modules` (`31` prod + `314` dev packages): **zero copyleft-only application dependencies**.
- **Real Defect Found & Fixed (`LIC-23.9-01`)**:
  - `docker-compose.yml` and `docs/TECHNICAL_STACK.md` pinned `redis:7.4-alpine` (RSALv2/SSPLv1 source-available license), conflicting with `docs/LICENSES.md` guidance to prefer BSD-3-Clause Valkey.
  - **Fix**: Replaced `redis:7.4-alpine` with `valkey/valkey:8.0-alpine` (BSD-3-Clause, `valkey-cli ping` healthcheck) in `docker-compose.yml` and `docs/TECHNICAL_STACK.md`, and updated `docs/LICENSES.md` to v2.0 with the complete lockfile-verified register.
- **ADR-008 Draft Alignment (`Q01`–`Q03`)**: Root `LICENSE` and `NOTICE` drafts align with owner-controlled source-available terms (all rights reserved, not an OSI open-source license, preserving third-party notices) and remain clearly marked `DRAFT — PENDING OWNER LEGAL SIGN-OFF BEFORE QUALIFYING RELEASE PUBLICATION`.

---

## Part 04 — Defect Resolution & Remaining Limitations (`23.10`)

### 23.10 Resolved Defects & Final Software Gate Status (`A01`)
- **Resolved in Phase 23**:
  1. **`DB-23.3-01` (Fixed in `1d82061`)**: Fixed MariaDB FK rollback ordering defect in `2026_12_19_300000_enhance_settlement_payments_and_immutable_archives.php` and added composite high-volume reporting indexes (`2026_12_19_350000_add_phase23_high_volume_reporting_indexes.php`).
  2. **`LIC-23.9-01` (Fixed in Part 03/04)**: Replaced RSALv2/SSPLv1 `redis:7.4-alpine` with BSD-3-Clause `valkey/valkey:8.0-alpine` in `docker-compose.yml` and `docs/TECHNICAL_STACK.md`, and published lockfile-verified `docs/LICENSES.md` v2.0.
  3. **`SEC-23.4-LP-01` (Fixed in 23.4 / `OD-20261220-HOTSPOT` `LP-06`)**: Added `SecretRedactor::redactText()` and applied it to `failure_reason` and `last_error_summary` in `LoginPageManagementService.php`.
  4. **`SEC-23.4-LP-02` (Fixed in 23.4 / `OD-20261220-HOTSPOT` `LP-01`/`LP-06`)**: Added strictly sandboxed `<iframe sandbox="" referrerpolicy="no-referrer" :srcdoc="previewHtml">` preview in `LoginPageManagementPanel.vue`.
- **Software Release Blockers**: **0** unresolved material software defects.
- **Explicitly Remaining Pending / Blocked Items (Never Reported as Passed)**:
  - **Group G Field Validation (`FIELD-PENDING / BLOCKED`)**: Physical MikroTik RB/Hotspot v6 & v7 routers, real WireGuard VPN tunnel, live FreeRADIUS UDP/CoA round-trips, real VPS `k6`/`radperf` load tests, TLS/firewall hardening, and live browser E2E against staging VPS.
  - **Owner Decisions (`PENDING OWNER`)**: Commercial/policy decisions `ADR-008`–`ADR-012` (safely disabled by default) and root repository `LICENSE` selection.
  - **Remote Git Push (`AWAITING ONE-TIME PUSH / PR MERGE`)**: Local branch `feat/group-f-phases-23-25` awaits owner push to `https://github.com/bingattban/WiFiRoam`.
