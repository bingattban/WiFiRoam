# Wi-Fi Roam (تجوال واي فاي) — Testing Strategy, Tooling & Requirement Coverage

**Phase:** 07 — CI and Quality Foundation (Steps 07.5–07.8, Updated through Phase 25 & `OD-20261225`)  
**Version:** 2.2.0  
**Date:** 2026-12-23  
**Safety & Screen Addenda:** `v3.0` (`Ch. 32, 34–48`), `v4.0` (`Ch. 50–53, 57–58`)

---

## 1. Protocol, Infrastructure & E2E Tooling (Step 07.5)

| Tool / Suite | Purpose | Isolated Execution Scope | Current Verification Status |
| :--- | :--- | :--- | :--- |
| **PHPUnit `11.5.58`** | Backend unit & live-MariaDB transactional, locking, security, finance, RADIUS, and recovery tests | Isolated `wifi_roam_test` DB (`RefreshDatabase`, `127.0.0.1:3307`, zero SQLite) | `46` test files (`2` Unit + `44` Feature), `158` `test_*` methods; executed in CI (`ci.yml` / `release.yml`) on `mariadb:10.11.19` |
| **Vitest `4.1.12` + `@vue/test-utils`** | Frontend RTL/LTR, decimal GB/YER formatters, Design System, Admin/Partner/Guest and approved Customer portal tests, and Updater UI tests | In-memory `happy-dom` | Test inventory is maintained by the current `frontend/src/__tests__` tree; local and CI results must reflect the tested candidate SHA |
| **`radtest` / `radclient` (`freeradius-utils`)** | Real UDP RADIUS Auth/Acct/CoA packet verification | Loopback `127.0.0.1` only (`infra/poc-radius-07-9/run_poc.sh`, `infra/freeradius/verify_protocol_slice.sh`, `Phase15RealRadclientDisconnectTest`) | Wired in CI (`freeradius-utils`) & local PoC (`docs/POC_RADIUS_07_9_REPORT.md`); **lab/simulated transport only — does not certify physical RouterOS v6/v7 hardware (Ch. 53)** |
| **Controlled Fault-Injection & Ops Smoke Scripts (`infra/tests/*`)** | Disposable MariaDB backup/restore, Restic/binlog integrity, signed release staging, Compose smoke, clean/resume installer, and host updater/rollback (`Ch. 52`) | Isolated disposable Linux Docker/MariaDB only; gated by `WR_RUN_DISPOSABLE_*=true` | `9` executable scripts under `infra/tests/`; executed in CI (`ci.yml` / `release.yml`), never against production |
| **Playwright (Browser E2E)** | Full-stack browser workflows against isolated live services; customer access is approved by `OD-20261225`, while agent access/sales remain disabled | Isolated Docker Compose / CI stack only; never targets production | **DEFERRED / NOT RUN** (no Playwright/Chromium E2E suite installed in sandbox or current CI; no unimplemented browser E2E pass is claimed) |

---

## 2. Security, Dependency & Secret Checks (Step 07.6 / Ch. 57)

- **Composer Audit:** `composer audit --no-interaction` (blocking gate in `.github/workflows/ci.yml` & `release.yml`).
- **npm Audit (Production Dependencies):** `npm audit --omit=dev --audit-level=high` (blocking gate in `.github/workflows/ci.yml` & `release.yml`).
- **Dependabot:** Configured in `.github/dependabot.yml` for Composer (`backend/`), npm (`frontend/`), and GitHub Actions.
- **Secret Scanning (Gitleaks + Regex Hygiene):** Configured in `.github/workflows/ci.yml` (`gitleaks/gitleaks-action@v2`) plus `git grep` private-key/PAT check and `infra/network/verify-templates.sh`.
- **Container Image Scanning (Trivy):** Configured in `.github/workflows/release.yml` (`aquasecurity/trivy-action@ed142fd0673e97e23eac54620cfb913e5ce36c25 # v0.36.0`, `severity: HIGH,CRITICAL`, `exit-code: '1'`) running strictly **after** `docker build` of both production `Dockerfile` (`wifi-roam-php:candidate`) and `infra/docker/nginx/Dockerfile` (`wifi-roam-nginx:candidate`).

---

## 3. Reusable Synthetic Fixtures & Order Independence (Step 07.7 / Ch. 50–52)

- **Fixture Builders:** `backend/tests/Support/SyntheticRoamingFixtures.php` and `backend/tests/Support/SimulatedHotspotDeploymentTransport.php` provide deterministic synthetic partner, network, RouterOS v6/v7 router, package-version, and simulated HotSpot transport fixtures without real customer or partner credentials.
- **Database Isolation:** `40` feature test files use Laravel `RefreshDatabase` on dedicated `wifi_roam_test` MariaDB database (`127.0.0.1:3307`); deterministic timestamps use `Carbon::setTestNow()` and explicit UTC timestamps.

---

## 4. Phase-Specific Testing Policy & Requirement Coverage (Step 07.8 / Ch. 52)

1. **Extend Before Duplicating:** When a module evolves, extend its existing acceptance suite rather than creating redundant duplicate test files.
2. **Negative Security, Concurrency & Financial Cases Required:** Every feature test covers both the happy path and concrete negative risks (cross-tenant IDOR, stale agent/customer token rejection per `OD-20261221`, empty password on `DISTINCT_CREDENTIALS`, unbalanced journal entry, unfunded stock/promo rejection, ordinary customer refund denial & access-only cancellation per `ADR-011`, concurrent session lock, router reboot reused `Acct-Session-Id`, poison outbox `DEAD_LETTER` isolation, crash-recovery reconciliation, and blind rollback denial).
3. **Environment Labeling:** Always distinguish `LOCAL_SANDBOX_STATIC`, `CI_DISPOSABLE_MARIADB`, `SYNTHETIC_LAB_RADIUS`, and `EXTERNAL_BLOCKED` (physical RouterOS v6/v7 hardware, live Google Drive OAuth, remote GitHub Actions).

| Phase(s) | Test Suite(s) (Exact Verified Filenames) | Protected Features & Negative Risks | Requirement Links |
| :--- | :--- | :--- | :--- |
| **08** | `CoreValueObjectsTest`, `CoreSettingsAndErrorHandlingTest`, `HealthEndpointTest` | Decimal GB (`1e9`), 64-bit split, `bcmath` money, secret redaction, safe defaults (`YER`, `Asia/Aden`) | `A19`, `A20`, `A27`, `A36`, `A39` |
| **09** | `IdentityAndTenantIsolationTest`, `Phase09AccountRecoveryAndMfaTest`, `ReleasePortalAccessTest` | 8-role RBAC seeder, Sanctum login/MFA/recovery/redacted audit, cross-tenant `403`, guest voucher without account, `OD-20261221` agent/customer gate denial (including stale tokens) | `A11`, `A12`, `A13`, `A14`, `A38`, `OD-20261221` |
| **10** | `PartnerNetworkConnectorTest` | Partner/network/v6+v7 router provisioning, non-destructive scripts, v6/v7 flag separation, tenant scoping | `A04`, `A05`, `A06`, `A10`, `A11` |
| **11** | `PackageVoucherFundingTest` | 3 credential modes, unactivated generation, independent funded stock approval (`OD-20261221-STOCK-FUNDING`), unfunded promo rejection, atomic promo cap reservation | `A13`, `A15`, `A16`, `A17`, `A18`, `A24`, `A29` |
| **12–13** | `QuotaRoamingAccountingRadiusTest`, `SessionStateMachineHandoverRecoveryTest`, `RoamingQueryAndJourneyTest` | Global single-session lock, `3+2+5 GB` roaming, handover, uncertain session lock/reconcile (`Ch. 50`) | `A18`, `A20`, `A21`, `A22` |
| **14** | `AccountingIngestionAndCountersTest`, `AccountingIdempotencyAndFinalizationTest`, `AccountingEventsDiagnosticsAndCumulativeExampleTest` | 64-bit Gigawords, `100+50+0+50=200 MB` cumulative delta, duplicate/late/reboot handling, outbox delivery & dead-letter isolation | `A19`, `A22`, `A23` |
| **15** | `RadiusGatewayAndMikrotikMappingTest`, `RadiusAccountingDisconnectVpnTest`, `CoexistenceAndQualificationTest`, `Phase15RealRadclientDisconnectTest` | FreeRADIUS `rlm_rest` auth/acct, MikroTik v6/v7 attributes, real `radclient` CoA disconnect, local-voucher coexistence | `A05`, `A06`, `A07`, `A08`, `A09`, `A15` |
| **16** | `FinancialLedgerFoundationTest`, `LedgerIdempotencyCorrectionsAndQueriesTest`, `LedgerQualificationAndFundedPathTest` | Chart of accounts, balanced double-entry, idempotency, reversals/adjustments, interrupted transaction rollback (`Ch. 51`) | `A24`, `A27`, `A28`, `A36`, `A38` |
| **17** | `BillingTariffsRatingAndRoundingTest`, `BillingPostingReconciliationAndViewsTest`, `BillingScenarioAndAnomalyHoldTest` | Versioned tariffs, `10 GB / 1000 YER / 20%` fixture, rounding aggregation, anomaly holds | `A25`, `A26`, `A28`, `A29`, `A37` |
| **18** | `AgentInventoryAndSalesLifecycleTest`, `CommissionsRefundsAndRewardsTest`, `SalesPromotionsViewsAndQualificationTest`, `Phase18SalesApiEndpointsTest` | Preserved deferred agent/sales logic (gated `false` at release boundary), access-only cancellation (zero ordinary customer refunds per `ADR-011`), funded rewards & sponsor attribution | `A16`, `A24`, `A26`, `A29`, `A30`, `OD-20261221` |
| **19** | `FinanceBillingSalesSettlementTest`, `MonthlyPeriodsStatementsAndLifecycleTest`, `SettlementPaymentsEngineAndImmutableArchivesTest`, `Phase19MonthlyCycleAndCorrectionsTest` | `Asia/Aden` periods, 4-state statements, 3-state payments, SHA-256 immutable archives, cross-month & post-archive adjustments | `A31`, `A32`, `A33`, `A34`, `A35`, `A36` |
| **20–21** | `App.spec.ts`, `FormattersAndPortals.spec.ts`, `DesignSystem.spec.ts`, `PortalAuthorizationAndNavigation.spec.ts`, `Phase21Part{2,3}.spec.ts` | Default Arabic RTL, Western digits `0–9`, Design System, Admin/Partner/Guest/Finance/Support/Monitor/Website UI | `A02`, `A11`, `A13`, `A42`, `A43`, `A45` |
| **22** | `PlatformServicesTest`, `Phase22Part1NotificationsAndReportsTest`, `Phase22Part2ExportsAndVoucherPrintTest`, `Phase22Part3DiscoveryAndScheduledReportsTest`, `Phase22Integration.spec.ts` | Alerts/notifications, authoritative reports, PDF/XLSX/CSV exports, QR voucher print, partner export scope, async jobs (re-validated against release portal access) | `A12`, `A16`, `A37`, `A43` |
| **24** | `Phase24Part1HealthLogsAndMetricsTest`, `Phase24Part3RecoveryReconciliationTest`, `BackupAndRecoveryGoogleDriveTest` + `infra/tests/backup-*.sh`, `binlog-shipping-integrity.sh` | Deep health, Prometheus metrics, structured JSON logs, Google Drive OAuth `drive.file`, retention cap 20, binlog chain, post-restore reconciliation (`Ch. 52`) | `A38`, `A39`, `A40`, `ADR-013` (`Q23`–`Q29`) |
| **25** | `Phase25Part1BootstrapTest`, `Phase25Part2UpdaterAndRollbackTest`, `Phase25Part3UpgradeAndRecoveryQualificationTest`, `SystemUpdaterPanel.spec.ts` + `infra/tests/production-*.sh`, `host-updater-smoke.sh`, `release-artifact-integrity.py` | Protected `bootstrap-admin`, scoped updater, SemVer/SHA-256/provenance checks, rollback vs schema recovery, `recovery_grant_hold` | `A38`, `A41`, `A42` |
| **OD-20261220** | `Od20261220PolicyAndUpdaterTest` | 4-model packages (fail-closed `TIME_ONLY`/`DATA_UNLIMITED`), `300s` interim, zero expiry breakage, no ordinary customer refunds | `ADR-008`–`ADR-012` |
| **LP-01–LP-07** | `HotspotLoginPageManagementTest`, `LoginPagesAndBackupPanels.spec.ts` | Central + Router Detail Login Page flows, partner consent & read-only denial, immutable pre-change baseline, desired vs. observed drift, zero quota/accounting mutation | `ADR-014` (`LP-01`–`LP-07`) |

## Local browser regression entry point (layered v2)
The existing two Playwright suites use synthetic API responses; they do not certify
live Laravel/MariaDB integration. In the frontend directory on a supported Linux host:
```sh
npm ci
npm run build
npx playwright-core install chromium
npm run test:e2e:mock
```
If using an already installed compatible Chromium, set `PLAYWRIGHT_CHROMIUM_PATH`
to its executable instead. Browser installation requires access to the official CDN.

---

## 5. Domain-Based Test Consolidation & Speed Optimization Directive

When consolidating and optimizing the existing test suite to improve execution speed, apply the following mandatory rules without removing, weakening, bypassing, or degrading any functional coverage, assertion rigor, or execution strictness:

1. **Domain-Based Consolidation (Not Case Merging):**
   - Group fragmented or single-purpose test files that belong to the same functional domain or module into cohesive, well-structured test files.
   - Keep every individual test case/method independent. Never merge unrelated scenarios into a single test function where an early failure could mask subsequent assertions.
   - Preserve every assertion, edge case, negative/security check, and error-path verification verbatim.
2. **Speed Optimization Without Compromising Fidelity:**
   - Reduce repeated environment/bootstrap overhead (database migrations, schema resets, shared fixture setup, and DOM/app initialization) using standard, safe mechanisms such as migration- and engine-keyed test-only schema dumps (only after equivalent clean migration qualification), transactional rollbacks where safe, and lightweight reusable factories/helpers. Do not apply rollback shortcuts to commit, lock, multi-connection, outbox, migration or real external-resource tests.
   - Maximize safe parallel execution by keeping only true concurrency, lock-contention, or shared-system-resource tests in serial/sequential groups (PHPUnit serial group via the existing attribute/annotation); ensure all parallelized tests remain strictly isolated with zero cross-test state leakage.
   - Avoid unnecessary full-stack setup where a faster equivalent provides identical guarantees, while keeping full end-to-end/HTTP/auth/transaction tests intact whenever those layers are the subject under test.
3. **Zero-Regression & Verification Gates (Mandatory):**
   - **Test Count Invariant:** Total executed test cases and assertions after consolidation MUST be equal to or greater than the baseline count. Zero tests may be deleted, commented out, newly skipped, or weakened. Existing conditional environment gates must remain intact and must not be counted as passes; compare equivalent environments with the required external resources.
   - **Isolation Integrity:** Guarantee clean state teardown between tests (database, cache, mocks, global stores, timers) so tests pass consistently in any execution order and under parallel workers.
   - **Before/After Proof:** Record baseline vs. post-optimization test counts, pass/fail status, and total execution time. Do not modify production business logic during test consolidation; keep the change strictly scoped to tests and test infrastructure.

---

Use reproducible before/after evidence on the same runtime, dependency lockfiles, database engine, worker configuration and comparable workloads. Keep default file isolation enabled. See [the relocation map](testing/frontend-test-relocations.tsv) and [current evidence](testing/TEST-CONSOLIDATION-REPORT-AR.md).

## 6. Ongoing Test-Authoring & Maintenance Policy (Every New Step)

When implementing any new feature, bug fix, refactor, or incremental step, follow this disciplined test-maintenance policy that prioritizes updating existing test files over creating fragmented new ones, while preserving maximum test accuracy, isolation, and rigor:

1. **Update Existing Domain Test Files First:**
   - Before creating a new test file, locate the existing test file(s) covering the affected domain, module, component, or contract.
   - Add new test cases, edge cases, regression checks, and updated assertions directly into the corresponding domain test file instead of creating phase-named, ticket-named, or single-case files.
2. **Criteria for Creating a Separate Test File (Only When Truly Warranted):**
   - Create a new test file only when at least one of the following applies:
     - The change introduces a genuinely new domain/module with no existing test suite.
     - The tests require a fundamentally different execution environment or isolation model (e.g., multi-connection concurrency, real external/system binary integration, serial-only execution, or end-to-end browser runtime).
     - Adding to the existing file would exceed reasonable maintainability limits and make the suite overly monolithic—in which case split cleanly by sub-domain, not by step or date.
3. **Non-Negotiable Quality Standards:**
   - Every new or modified behavior must be backed by deterministic, independent test cases covering both happy paths and failure/security/boundary conditions.
   - Never weaken, delete, or skip existing assertions to make new tests pass; if a contract intentionally changes, update only the directly affected assertions and document why.
   - Maintain strict per-test state isolation (fixtures, mocks, database/cache state) and run the full relevant test suite to verify zero regressions and acceptable execution speed before reporting completion.
