# Wi-Fi Roam (تجوال واي فاي) — Testing Strategy, Tooling & Requirement Coverage

**Phase:** 07 — CI and Quality Foundation (Steps 07.5–07.8, Updated through Phase 25)  
**Version:** 2.1.0  
**Date:** 2026-12-20

---

## 1. Protocol & E2E Tooling (Step 07.5)

| Tool | Purpose | Isolated Execution Scope | Current Verification Status |
| :--- | :--- | :--- | :--- |
| **PHPUnit `11.5.58`** | Backend unit & live-MariaDB transactional/locking/security/finance/ops tests | Isolated `wifi_roam_test` DB (`RefreshDatabase`, `127.0.0.1:3307`) | **VERIFIED** (`45` test files, `123 passed / 1689 assertions` on live MariaDB `10.11.19`) |
| **Vitest `2.1.9` + `@vue/test-utils`** | Frontend RTL/LTR, decimal GB/YER formatters, Design System, 4-portal & Updater UI tests | In-memory `happy-dom` | **VERIFIED** (`12` test files, `34 tests passed`) |
| **`radtest` / `radclient` (`freeradius-utils 3.2.1`)** | Real RADIUS packet Auth/Acct protocol proof | Loopback `127.0.0.1:18120/18130` against isolated `wifi_roam_poc` (`infra/poc-radius-07-9/run_poc.sh`) | **VERIFIED** (Phase 07.9 PoC: `docs/POC_RADIUS_07_9_REPORT.md` & Phase 15 slice) |
| **Playwright (Browser E2E)** | Full-stack browser workflows (Admin/Partner/Agent/Guest portals against live Nginx+Laravel+MariaDB) | Isolated Docker Compose / CI stack only; never targets production | **DEFERRED TO DEPLOYED E2E / GROUP G** (no Chromium binaries pre-installed in offline sandbox; no unimplemented E2E pass is claimed) |

---

## 2. Security & Dependency Checks (Step 07.6)

- **Composer Audit:** `composer audit --no-interaction` — **0 advisories** (wired in `.github/workflows/ci.yml`).
- **npm Audit (Production Dependencies):** `npm audit --omit=dev --audit-level=high` — **0 vulnerabilities** (wired in `.github/workflows/ci.yml`).
- **Dependabot:** Configured in `.github/dependabot.yml` for Composer (`backend/`), npm (`frontend/`), and GitHub Actions.
- **Secret Scanning (Gitleaks):** Configured in `.github/workflows/ci.yml` (`gitleaks/gitleaks-action@v2`) plus local `git grep` secret scan and `infra/network/verify-templates.sh` (`NETWORK_TEMPLATES_VERIFICATION_PASS`).
- **Container Image Scanning (Trivy):** Configured in `.github/workflows/release.yml` (`aquasecurity/trivy-action@0.28.0`) running strictly **after** `docker build` of both production `Dockerfile` (`wifi-roam-php:candidate`) and `infra/docker/nginx/Dockerfile` (`wifi-roam-nginx:candidate`).

---

## 3. Reusable Synthetic Fixtures & Order Independence (Step 07.7)

- **Fixture Builder:** `backend/tests/Support/SyntheticRoamingFixtures.php` provides deterministic synthetic partner, network, RouterOS v6/v7 router, and package-version builders without ever using real customer or partner credentials.
- **Database Isolation:** Every feature test uses Laravel `RefreshDatabase` on dedicated `wifi_roam_test` MariaDB database; deterministic timestamps use `Carbon::setTestNow()` / explicit UTC timestamps.

---

## 4. Phase-Specific Testing Policy & Requirement Coverage (Step 07.8)

1. **Extend Before Duplicating:** When a module evolves, extend its existing acceptance suite rather than creating redundant duplicate test files.
2. **Negative Security & Financial Cases Required:** Every feature test covers both the happy path and concrete negative risks (cross-tenant IDOR, empty password on `DISTINCT_CREDENTIALS`, unbalanced journal entry, unfunded promo budget, ordinary customer refund denial & access-only cancellation (`ADR-011`), concurrent session lock, router reboot reused `Acct-Session-Id`, crash-recovery outbox replay, blind rollback denial on intervening activity).

| Phase(s) | Test Suite(s) | Protected Features & Negative Risks | Requirement Links |
| :--- | :--- | :--- | :--- |
| **08** | `CoreValueObjectsTest`, `CoreSettingsAndErrorHandlingTest`, `HealthEndpointTest` | Decimal GB (`1e9`), 64-bit split, `bcmath` money, secret redaction, safe defaults (`YER`, `Asia/Aden`) | `A19`, `A20`, `A27`, `A36`, `A39` |
| **09** | `IdentityAndTenantIsolationTest` | 8-role RBAC seeder, Sanctum login/MFA/redacted audit, cross-tenant `403`, guest voucher without account | `A11`, `A12`, `A13`, `A14`, `A38` |
| **10** | `PartnerNetworkConnectorTest` | Partner/network/v6+v7 router provisioning, non-destructive scripts, v6/v7 flag separation, tenant scoping | `A04`, `A05`, `A06`, `A10`, `A11` |
| **11** | `PackageVoucherFundingTest` | 3 credential modes, unactivated generation, unfunded promo rejection, atomic promo cap reservation | `A13`, `A15`, `A16`, `A17`, `A18`, `A24`, `A29` |
| **12–13** | `QuotaRoamingAccountingRadiusTest`, `SessionStateMachineHandoverRecoveryTest`, `RoamingQueryAndJourneyTest` | Global single-session lock, `3+2+5 GB` roaming, handover, uncertain session lock/reconcile | `A18`, `A20`, `A21`, `A22` |
| **14** | `AccountingIngestionAndCountersTest`, `AccountingIdempotencyAndFinalizationTest`, `AccountingEventsDiagnosticsAndCumulativeExampleTest` | 64-bit Gigawords, `100+50+0+50=200 MB` cumulative delta, duplicate/late/reboot handling, outbox delivery | `A19`, `A22`, `A23` |
| **15** | `RadiusGatewayAndMikrotikMappingTest`, `RadiusAccountingDisconnectVpnTest`, `CoexistenceAndQualificationTest` | FreeRADIUS `rlm_rest` auth/acct, MikroTik v6/v7 attributes, CoA disconnect, local-voucher coexistence | `A05`, `A06`, `A07`, `A08`, `A09`, `A15` |
| **16** | `FinancialLedgerFoundationTest`, `LedgerIdempotencyCorrectionsAndQueriesTest`, `LedgerQualificationAndFundedPathTest` | Chart of accounts, balanced double-entry, idempotency, reversals/adjustments, funded issuance | `A24`, `A27`, `A28`, `A36`, `A38` |
| **17** | `BillingTariffsRatingAndRoundingTest`, `BillingPostingReconciliationAndViewsTest`, `BillingScenarioAndAnomalyHoldTest` | Versioned tariffs, `10 GB / 1000 YER / 20%` fixture, rounding aggregation, anomaly holds | `A25`, `A26`, `A28`, `A29`, `A37` |
| **18** | `AgentInventoryAndSalesLifecycleTest`, `CommissionsRefundsAndRewardsTest`, `SalesPromotionsViewsAndQualificationTest` | Externally evidenced agent sales, commissions, access-only cancellation (zero ordinary customer refunds per `ADR-011`), funded rewards & sponsor attribution | `A16`, `A24`, `A26`, `A29`, `A30` |
| **19** | `FinanceBillingSalesSettlementTest`, `MonthlyPeriodsStatementsAndLifecycleTest`, `SettlementPaymentsEngineAndImmutableArchivesTest`, `Phase19MonthlyCycleAndCorrectionsTest` | `Asia/Aden` periods, 4-state statements, 3-state payments, SHA-256 immutable archives, cross-month & post-archive adjustments | `A31`, `A32`, `A33`, `A34`, `A35`, `A36` |
| **20–21** | `App.spec.ts`, `FormattersAndPortals.spec.ts`, `DesignSystemPart{1,2,3}.spec.ts`, `Phase21Part{1,2,3,4}.spec.ts` | Default Arabic RTL, Western digits `0–9`, Design System, Admin/Partner/Guest/Agent/Finance/Support/Monitor/Website portals | `A02`, `A11`, `A13`, `A42`, `A43`, `A45` |
| **22** | `PlatformServicesTest`, `Phase22Part1NotificationsAndReportsTest`, `Phase22Part2ExportsAndVoucherPrintTest`, `Phase22Part3DiscoveryAndScheduledReportsTest` | Alerts/notifications, authoritative reports, PDF/XLSX/CSV exports, QR voucher print, partner export scope, async jobs | `A12`, `A16`, `A37`, `A43` |
| **24** | `Phase24Part1HealthLogsAndMetricsTest`, `Phase24Part3RecoveryReconciliationTest`, `BackupAndRecoveryGoogleDriveTest` | Deep health, Prometheus metrics, structured JSON logs, Google Drive OAuth `drive.file`, retention cap 20, binlog chain, post-restore reconciliation & invariant verification | `A38`, `A39`, `A40`, `ADR-013` (`Q23`–`Q29`) |
| **25** | `Phase25Part1BootstrapTest`, `Phase25Part2UpdaterAndRollbackTest`, `Phase25Part3UpgradeAndRecoveryQualificationTest`, `SystemUpdaterPanel.spec.ts` | Protected `bootstrap-admin`, scoped updater, SemVer/SHA-256/provenance checks, rollback vs schema recovery, `recovery_grant_hold` | `A38`, `A41`, `A42` |
| **OD-20261220** | `OwnerDecisionsOD20261220Test` | 4-model packages (fail-closed `TIME_ONLY`/`DATA_UNLIMITED`), `300s` interim, zero expiry breakage, no ordinary customer refunds | `ADR-008`–`ADR-012` |
| **LP-01–LP-07** | `LoginPageManagementTest`, `LoginPagesAndBackupPanels.spec.ts` | Central + Router Detail Login Page flows, partner consent & read-only denial, immutable pre-change baseline, desired vs. observed drift, zero quota/accounting mutation | `ADR-014` (`LP-01`–`LP-07`) |
