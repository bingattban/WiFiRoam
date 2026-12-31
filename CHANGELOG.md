## [Unreleased] — Post-029 Surgical Software Gap Closure (2026-12-31, Local Offline Candidate)

- **Step `013` HotSpot Lease Fencing:** Wired active `lease_owner`, `lease_expires_at_utc`, `fencing_generation`, and `phase_checkpoint` transitions with `STALE_JOB_CONFLICT` fencing in `LoginPageManagementService.php`.
- **Step `018` Scoped & Chunked Reconciliation:** Extended keyset chunking to wallet, card purchase, and settlement reconciliation in `IndependentFinancialReconciliationService.php`; wired `runScopedReconciliation` to `LedgerAdminController::independentReconciliation` and read-only `wifi-roam:reconcile-financials`.
- **Steps `006`–`008` Host Reconciler Units & Durable Job:** Added hardened `systemd` service/timer units for `freeradius-reconciler` and `vpn-peer-reconciler`; added `ReconcileTrustedDeviceReturnJob` (`ShouldQueue` + `DurableJobContract`) wired via `--async` in `wifi-roam:ingest-trusted-device-return`.
- **Step `023` Expanded Real-Stack Browser E2E:** Expanded `frontend/e2e/real-stack-acceptance.e2e.mjs` across Guest, Auth, Website, Customer, Partner, and Admin live browser screens with zero mocking and revoked-token `401` checks.

## [Unreleased] - 2026-12-31 — Completion Execution Hardening & Independent Audit (Prompts 001–029)

### Added & Fixed
- **Routers, VPN, FreeRADIUS, CoA & HotSpot (Steps 004–014, 027):** Added unified `RouterAdmissionPolicy`, idempotent RouterOS v6/v7 conflict guards & exact inverse rollback, host FreeRADIUS & VPN `/32` peer reconcilers, HMAC-signed trusted device return (`wifi-roam:ingest-trusted-device-return`), wire-level PAP-only FreeRADIUS enforcement, canonical AB-BA lock-order fix in `SessionLifecycleRecoveryService`, default-off `RouterOsHotspotDeploymentTransport` (`discovery_enabled`/`deployment_enabled`/`deployment_field_qualified` all `false`), lease-fenced HotSpot crash recovery (`2026_12_31_000001`), bounded canary & stop-on-failure (`HotspotRolloutPolicy`), and Step 027 physical lab plan.
- **Wallet, ClamAV, Billing, Reconciliation, Exports & Identity (Steps 015–020):** Closed `FundedIssuanceService` promo-grant and `BillingAnomalyHoldService` cross-entitlement idempotency conflicts; added isolated non-root `clamav-updater` & freshness checker (`<=7d` UTC) identically to `compose.yaml` & `docker-compose.prod.yml`; upgraded `IndependentFinancialReconciliationService` with historical-source statement re-derivation & keyset chunking; fixed `ReportExportTabularMapper` nullable `journal_entry_id` & leading-newline formula neutralization; enriched `IdentityReadiness::rolloutChecklist()` & registered `wifi-roam:identity-rollout-preflight` (staged flags OFF, `R-006 CLOSED_NOT_REQUIRED`).
- **Portals, Security, E2E, Scalability, Monitoring, Capacity & Go/No-Go (Steps 021–029):** Fixed `UiDialog.vue` duplicate ARIA IDs via Vue 3.5 `useId()`; hardened `SecurityHeadersMiddleware` (`no-store, private` on unauthenticated auth/voucher/internal endpoints) & `SecretRedactor` (`recovery_code`); added zero-mock real-stack Playwright E2E harness (`test:e2e:real` + `run-real-browser-e2e.sh`), additive worker-polling composite indexes (`2026_12_31_000002`), `6` missing Prometheus operational alert rules (`11/11` matched to `OperationsMetricsService`), read-only post-load MariaDB invariant verifier (`verify_post_load_invariants.py`), and `docs/FINAL_AUDIT_AND_OWNER_GO_NO_GO_029.md`.

## [Unreleased] - 2026-12-29 — CI compatibility and PDF rendering reliability

### Fixed
- Steps 07.1 / 07.7: Start both Linux pipelines together for each complete PR candidate and avoid duplicate feature/docs branch-push runs. Keep the same 15 required job contexts, all test commands, main verification, manual dispatch, Release tags and the test-before-package dependency graph. Batch related authorized changes without advancing unapproved roadmap steps.
- Phase 00.01–00.07: reconcile stale repository/bootstrap, access, protection and progress records against the actual current Git lineage and active main ruleset. Keep the original roadmap, owner decisions, license draft, required CI gates and application code unchanged; fresh candidate CI and separate owner merge authorization remain mandatory.
- Steps 06.4 / 07.6: Combine newly opened dev-only lockfile patch candidates #91–#95: node-releases 2.0.71, vue-component-type-helpers 3.4.5, fast-deep-equal 3.1.5, @isaacs/nonrecursive-glob-match 1.1.13 (actual lock version), electron-to-chromium 1.5.515. Package manifest, major versions and application code remain unchanged; integrated Core/Release qualification is required.
- Steps 06.4 / 07.6: Integrate previously qualified CI-action updates (#82 actions/cache v6, #83 actions/download-artifact v8, #84 Docker build-push-action v7.4.0) in a single candidate. Group routine minor/patch version updates per Composer, npm and GitHub Actions ecosystem; keep security updates eligible and independent, and preserve frontend major-migration review.
- Steps 06.4 / 07.6: Restrict routine npm version updates to compatible-major patch/minor candidates while retaining security updates and all Core/Release checks. Major toolchain migrations require coordinated review; no manifest or lockfile changes.
- Step 22.5 / visual voucher print: Retry a failed Chromium invocation once within the existing 30-second budget using a fresh private workspace. Record only safe failure categories/exit status (not document contents or credentials), and still fail closed if no valid PDF is produced. Extend the existing exports domain test with transient real-Chromium recovery and persistent failure cases.

- Steps 06.4 / 07.6: Reject incompatible Pint update #97 (requires PHP 8.3). Retain all existing package versions, constrain Pint to the qualified 1.30 patch series, resolve Composer for PHP 8.2.37, and validate lock freshness plus real platform requirements in existing CI install steps. Keep Dependabot groups and security updates; no PHP upgrade or dependency-audit bypass.

## [Unreleased] - 2026-12-25 — Stage 14 Final Verification, CI/CD & Release Qualification (Stages 01–14)

### Added & Verified
- **Financial Ledger Integrity & Independent Reconciliation (Stage 06)**: Verified consumption-only accounting (`DECIMAL(18,4)` / BCMath, `YER`-only), liability-to-card transfer on purchase, and `IndependentFinancialReconciliationService` (`status=RECONCILED`, `0` discrepancies).
- **Customer Catalog & Secure Checkout (Stage 07)**: Completed bilingual Arabic RTL / English LTR catalog search, sorting, validated quantity selection, authoritative server pricing, pre/post wallet balance preview, first-auth validity notice, and confirmation dialog (`CustomerCatalogAndCheckoutStage07.spec.ts` 10/10 PASS).
- **Customer Access Control & Application Security (Stage 08)**: Enforced deny-by-default server-side RBAC, unified username/password login, self-registration without mandatory email/phone verification, mandatory 2FA for admins/partner owners, optional 2FA for customers, and anti-privilege-escalation protections.
- **Voucher Lifecycle, Ownership, Activation & Resale Prevention (Stage 09)**: Enforced server-side state machine, approval-gated customer inventory, FIFO allocation, single-activation on first authorized RADIUS auth, approved non-resetting gifting, and commercial resale prevention.
- **Network Financial Reporting & Settlement Integrity (Stage 10)**: Verified tenant-scoped partner consumption, gross value, historical commission snapshots (percentage/fixed/compound), net entitlement, and settlement state separation.
- **QA, FreeRADIUS & MikroTik Qualification (Stages 11–12)**: Verified `Stage12RadiusMikrotikQualificationTest` + `Phase15RealRadclientDisconnectTest` (`48/48` Tier 1 tests PASS) and live FreeRADIUS 3.2.1 + `radclient` UDP 1812/1813 (`infra/freeradius/verify_stage12_customer_roaming.sh` 11/11 PASS; physical RouterOS v6/v7 hardware explicitly `BLOCKED`).
- **Performance, Failure Recovery, Backup & DR (Stage 13)**: Added `infra/loadtest/k6-stage13-workload.js`, `infra/loadtest/run_stage13_benchmark.py` (`138/138` requests, `0.00%` error rate across 7 concurrent workloads on live MariaDB 10.11), `Stage13ReliabilityAndRecoveryTest.php`, and updated `infra/scripts/backup-recovery-bundle.sh` to include `backend/storage/app/private/wallet_recharge_evidence` with SHA-256 manifest. Verified actual AES-256-CBC encrypted DB + vault backup and isolated restore into `wifi_roam_dr_verify` (`0.857 s` test-dataset RTO, `0` bytes snapshot RPO, `RECONCILED` with `0` discrepancies).
- **Final Release Qualification (Stage 14)**: Freshly verified Backend Core (Pint 284 files PASS, Larastan L5 0 errors, PHPUnit 294/296 PASS with 2 sandbox Chromium-blocked PDF tests, `composer audit` 0 advisories), Frontend Core (Prettier PASS, ESLint 0 errors, `vue-tsc` 0 errors, Vitest 22/22 / 80/80 PASS, Vite build 1,696 modules PASS, `npm audit --omit=dev` 0 vulnerabilities), Infra/Contract gates (24 shell scripts `bash -n`, OpenAPI 164 paths/180 ops 100% matched, Step 25.4/25.7/06.5/backup-mirror PASS), and Linux release tarball + provenance manifest integrity. Remote GitHub CI, Docker/Trivy/Compose smoke, live Google Drive OAuth, and physical MikroTik hardware remain `BLOCKED` pending owner/staging execution.

## [Unreleased] — Customer Accounts, Restricted Wallets & Consumption Accounting Hardening (v3)
- **Backend Security & Rate Limiting**: Added rate-limiting middleware (`throttle:30,1` on card purchases; `throttle:15,1` on wallet recharge and account modification requests) in `backend/routes/customer_portal_auth.php`.
- **Frontend Customer Portal Completeness (`CustomerPortal.vue`)**: Wired `GET /api/v1/customer/cards/{packageId}` (Card Details view) and `GET /api/v1/customer/purchases/{purchaseId}` (Purchased Card Details view with copy-code action), added explicit Purchase Failure state with direct Recharge CTA, added Wallet Transaction direction filters (`ALL`/`CREDIT`/`DEBIT`), displayed approved recharge amounts/timestamps in recharge history, and aligned password change validation with the backend 12-character minimum policy.
- **Frontend Admin Controls (`CustomerManagementPanel.vue`)**: Replaced hardcoded review notes and amounts with editable per-request `approved_amount` and `review_notes` inputs for wallet recharge approvals/rejections (requiring rejection reason) and editable `review_notes` for customer modification reviews.
- **Automated Verification & Documentation**: Expanded `CustomerWalletAndAccountingTest.php` to 10 tests (198 assertions) and `CustomerPortalAndAccounting.spec.ts` to 6 tests (70/70 frontend tests passing); synchronized `docs/DATABASE.md`, `docs/API.md`, `docs/BUSINESS_RULES.md`, `docs/TRACEABILITY_MATRIX.md`, and `PROJECT_STATUS.md`.

# Changelog

## [Unreleased] - 2026-12-25 — Customer Accounts, Restricted Wallets, Atomic Card Purchasing & Consumption-Only Financial Accounting

### Added
- **Restricted Customer Layer**: Public customer self-registration (`POST /api/v1/auth/customer/register`) from the login page without mandatory email or phone verification, strictly isolated on the backend (`CUSTOMER` portal layer & `EnsureReleasePortalAccess` allowlist) while keeping existing roaming-card authentication optional and independent.
- **Customer Restricted Internal Wallet & Recharge Workflow**:
  - Database schema (`2026_12_25_000001_create_customer_wallets_and_purchases_tables.php`) creating `customer_profiles`, `customer_wallets`, `customer_wallet_transactions`, `customer_wallet_recharge_requests`, `customer_card_purchases`, and `customer_account_modification_requests`.
  - Controlled administrative wallet funding (`POST /api/v1/admin/customers/{id}/wallet/fund`) and idempotent recharge-request approval/rejection (`CustomerWalletService`) with pessimistic locking (`lockForUpdate()`), unique idempotency keys, immutable ledger entries, and zero negative balances or self-credits/withdrawals/transfers.
- **Atomic Internet Card Purchasing**:
  - Server-side authoritative pricing (`package_versions.list_price`), pessimistic wallet row locking, idempotency enforcement, atomic voucher generation/assignment, and ledger-backed FreeRADIUS roaming eligibility (`CustomerCardPurchaseService`, `FundingEligibilityService`).
- **Consumption-Only Financial Accounting & Settlement Integrity**:
  - Strict accounting separation between non-revenue prepaid liabilities (wallet funding, card purchases, generated/unused card nominal values) and consumption-recognized service revenue (`CONFIRMED` `partner_entitlements`).
  - Authoritative Platform Accounting Dashboard (`GET /api/v1/admin/finance/accounting-dashboard`) and Network Owner Financial Dashboard (`GET /api/v1/partner/financial-dashboard`) via `FinancialAccountingDashboardService`, exposing actual consumption, recognized consumption value, commission rules & amounts, net earned, settled amounts, and unpaid outstanding balances (excluding completed settlements and supporting partial settlements).
  - Fixed `BillingQueryService::queryEntitlements()` and enhanced `PartnerStatementProjectionService::computeForPartnerPeriod()` for consumption-only network summaries and gross/commission visibility.
- **Frontend (Vue 3 + TypeScript + Arabic RTL / English LTR)**:
  - Public customer sign-in & self-registration tabs in `PortalSignIn.vue` and `/customer` portal routing in `App.vue`, `PortalNav.vue`, `router/index.ts`, and `sessionStore.ts`.
  - New `CustomerPortal.vue`, `CustomerManagementPanel.vue` (`/admin/customers`), `ConsumptionAccountingDashboard.vue` (Finance tab), `PartnerFinancialDashboard.vue` (Partner Portal), and typed `api/customerPortal.ts`.
- **Post-Audit Defect Remediation & Hardening (2026-12-25)**:
  - Unified `customer_accounts_enabled` default to `true` across `User.php`, `EnsureReleasePortalAccess.php`, and `config/wifi_roam.php`.
  - Fixed customer portal recharge payment method options in `CustomerPortal.vue` to match backend `CustomerWalletService::ALLOWED_PAYMENT_METHODS` (`BANK_TRANSFER`, `CASH`, `EXCHANGE_OFFICE`, `MOBILE_WALLET_AGENT`, `OTHER`), added missing `requested_email` input, and aligned transaction reference rendering.
  - Fixed admin customer status & detail API/UI contracts (`CustomerAccountService::getCustomerProfile()`, `AdminCustomerController::indexCustomers()` & `showCustomer()`, `CustomerManagementPanel.vue`) to expose `status`, `currency_code`, `purchases_count`, `pending_recharge_requests_count`, `transactions`, and full wallet/recharge/modification `audit_events`.
  - Enhanced `FinancialAccountingDashboardService::getPartnerFinancialDashboard()`, `PartnerFinancialDashboard.vue`, `ConsumptionAccountingDashboard.vue`, and `customerPortal.ts` with `YYYY-MM` period filtering, `statement_status`/`payment_status`/`payment_id` contract alignment, and legacy unallocated settlement warning banners.
- **Automated Verification**:
  - Backend: `CustomerWalletAndAccountingTest.php` (7/7 tests, 159 assertions — including mid-transaction InnoDB atomic purchase rollback, duplicate RADIUS Stop idempotency, historical commission immutability, and multi-network same-owner settlement separation), OpenAPI sync (`161 paths, 177 operations 100% matched`), Laravel Pint (`254 files PASS`), and PHPStan Level 5 (`0 errors`).
  - Frontend: `CustomerPortalAndAccounting.spec.ts` (4/4 tests; full Vitest suite 21/21 files, 68/68 tests), `vue-tsc --noEmit`, `vite build`, and ESLint (`0 errors`).

## [Unreleased — container security refresh] - 2026-12-21

- Replaced PHP 8.2.27 with 8.2.37 FPM on Debian Bookworm in both Dockerfiles; refresh Debian packages before extension installation.
- Replaced obsolete Nginx 1.27.3 Alpine with official stable Nginx 1.30.9 Alpine in the web image and local development stack; refresh Alpine packages. No framework, database, Node or application logic changes.
- Force base-image pull for release builds; assert production PHP Dockerfiles match. The Trivy gate remains mandatory. New images require fresh CI build and scan qualification; no production or vulnerability-free claim is made.

## [Unreleased — Audited & Reconciled to v2.3 / EN v1.4] - 2026-12-20

### Governance & Licensing (ADR-008)
- Archived superseded `v2.0` / `AR v1.0` specifications to `docs/governance/historical/` and installed authoritative `v2.3`, `EN v1.2` (`OD-20261220`), `EN v1.1` (`LP-01`–`LP-07`), and `EN v1.4` governance documents in `docs/governance/` and `docs/`.
- Replaced root `LICENSE` with clearly marked `DRAFT` Owner-Controlled Source-Available License (`All Rights Reserved`, NOT MIT) pending owner sign-off, and updated `backend/composer.json` license to `proprietary`.
- Removed 15 stale test export artifacts from `backend/storage/app/private/exports/` and added `.gitignore` placeholders for `storage/framework/{views,sessions}` and `storage/logs`.

### Core Backend & RADIUS Alignment (OD-20261220)
- **Accounting `[N]`**: Standardized `Acct-Interim-Interval = 300` seconds (5 minutes) in `config/wifi_roam.php` and `MikrotikAttributeMapper`.
- **Real RFC 5176 CoA/Disconnect**: Implemented `RadiusDisconnectAdapter::sendViaRadclient()` using Symfony `Process` with zero shell interpolation, secret redaction, and ACK/NAK/timeout parsing.
- **ADR-011 No Ordinary Customer Refund**: Disabled `approveFullRefund`/`approvePartialRefund` fail-closed (`CUSTOMER_REFUND_DISABLED_BY_POLICY`), removed `POST /api/v1/admin/sales/orders/{salesOrderId}/refund`, and exposed `POST /api/v1/admin/sales/vouchers/{voucherId}/cancel` for access-state-only cancellation.
- **ADR-012 Package Models**: Added additive migration and `PackageManagerService` support for `DATA_ONLY`, `TIME_ONLY`, `COMBINED`, and `DATA_UNLIMITED` with separate `unlimited_speed` boolean and fail-closed default for deferred models.
- **Step 25.4 Updater Hardening**: Added independent on-disk artifact SHA-256 verification inside `trusted_release_dir`, on-disk backup verification, and migration execution in `PlatformUpdaterService`.

### HotSpot Login Page Management (OD-20261220-HOTSPOT / LP-01..LP-07)
- Added additive schema (`hotspot_login_page_designs`, `hotspot_login_page_profiles`, `hotspot_login_page_backups`, `hotspot_login_page_operations`).
- Implemented `SafeHotspotPatchEngine`, `LoginPageManagementService`, `LoginPageManagementController`, standalone zero-CDN `hotspot/v1/wifi-roam-login.html`, API routes, and Vue 3 `LoginPageManagementPanel.vue`.

### Backup & Recovery + Google Drive OAuth (ADR-013)
- Added additive schema (`backup_policies`, `backup_provider_connections`, `backup_snapshots`, `backup_binlog_checkpoints`, `backup_recovery_drills`).
- Implemented `GoogleDriveOAuthAdapter` (`drive.file` scope, zero password capture, unknown quota handling, non-destructive disconnect), `BackupAndRecoveryService` (AES-256-CBC `mariadb-dump`, Asia/Aden + UTC English-digit naming, post-verify pruning capped at 20, binlog checkpoints, isolated RPO/RTO recovery drills), `BackupAndRecoveryController`, `infra/scripts/ship-mariadb-binlogs.sh`, updated `infra/scripts/backup-mariadb.sh`, and Vue 3 `BackupAndRecoveryPanel.vue`.

### Frontend & Formatting (ADR-009)
- Updated `formatMoney()` to format `YER` to **exactly 2 decimal places** with Western digits (`0-9`) using zero-float BigInt half-up rounding.
- Mounted `/admin/login-pages` and `/admin/backups` in Vue Router and `AdminOperationsPortal.vue` with bilingual Arabic/English support.

### Phases 26–29 Preparation
- Added complete preparation runbooks under `docs/phases-26-29/`, `infra/cloud/vps-preflight-check.sh`, updated `docs/openapi.yaml`, and generated the full 275-step `docs/TRACEABILITY_MATRIX.md`.

### Post-Audit Remediation & Owner Decisions Alignment (2026-12-20)
- **RBAC Unification (Owner Decision)**: Bound `LoginPageManagementController` and `BackupAndRecoveryController` to `super_admin` and `network_ops` (matching `RoleAndPermissionSeeder.php`), removing non-existent `network_admin`, `ops_admin`, and `operations_admin` checks; added `network_ops` coverage to `HotspotLoginPageManagementTest` and `BackupAndRecoveryGoogleDriveTest`.
- **API Contract & Multi-Partner Isolation Fixes**: Standardized `BackupAndRecoveryController` on `ApiResponse::ok()` / `ApiResponse::error()`, updated `LoginPageManagementService::listProfiles()` and `partnerStatus()` to support multi-partner owners (`whereIn`), and fixed `previewProfile()` to accept both JSON body and query parameters.
- **Frontend SPA Integration**: Aligned `frontend/src/api/client.ts` and `LoginPageManagementPanel.vue` with actual backend contracts (`releases`, `publishBatch`, `preview`, `MOVE` operation, exact LP-02 button text `الدخول بكرت تجوال واي فاي`), wired `completeGoogleDriveOAuth` in `BackupAndRecoveryPanel.vue`, wired read-only partner login-page status (`GET /api/v1/partner/login-pages/status`) in `PartnerPortal.vue`, and added client wrappers for `qualifyLoginPageProfile`, `fetchRouterLoginPageDetail`, and `cancelVoucherAccess`.
- **Governance Link Reconciliation**: Updated active governance pointers in `README.md`, `CONTRIBUTING.md`, `ROADMAP.md`, and `docs/PROJECT_SPEC.md` from archived `v2.0`/`AR-v1.0` paths to authoritative `v2.3`/`EN v1.4` paths.
