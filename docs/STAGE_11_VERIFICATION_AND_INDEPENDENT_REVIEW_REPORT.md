# Wi-Fi Roam — Stage 11 Comprehensive Automated Testing & Independent Technical Review Report

**Date:** 2026-12-25 (UTC)  
**Scope:** Complete repository verification across Stages 01–10 (Customer Accounts, Internal Wallets, FIFO Single/Multi-Card Purchasing, Payment Evidence, Funding Deduplication, Concurrency & Transaction Integrity, Financial Ledger & Reconciliation, Customer Catalog/Checkout UI, Access Control & Application Security, Voucher Lifecycle & Resale Prevention, and Network Financial Reporting & Settlements).  
**Overall Verdict:** **PASS WITH BLOCKED ENVIRONMENT / HARDWARE GATES** (All applicable automated software quality gates pass on fresh execution; 5 High/Medium defects uncovered during Stage 11 testing and independent review were root-cause fixed and covered by new regression tests; unavailable CLI tools and sandbox-restricted headless Chromium/field gates are explicitly marked `BLOCKED` / `UNVERIFIED`).

---

## 1. Requirements Traceability Matrix (Stages 01–10)

| Stage | Approved Requirement Scope | Primary Implementation Files | Automated Test Suites (Real MariaDB vs. Mocked) | Status |
| :--- | :--- | :--- | :--- | :--- |
| **Stage 01** | Deterministic FIFO single-card customer purchasing from existing approved inventory (no on-demand generation), server-side YER pricing | `backend/app/Modules/Customers/Services/CustomerCardPurchaseService.php`, `backend/app/Modules/Vouchers/Services/CustomerInventoryApprovalService.php`, `backend/database/migrations/2026_12_25_000001_*`, `2026_12_25_000002_*` | `CustomerCardPurchaseFifoInventoryTest.php` (8 tests, MariaDB), `CustomerCardPurchaseConcurrencyTest.php` (1 parallel MariaDB worker test) | **VERIFIED** |
| **Stage 02** | Atomic multi-card customer purchasing (`customer_purchase_orders`, `customer_purchase_order_items`), quantity bounds, DECIMAL(18,4) BCMath YER totals, all-or-nothing rollback | `CustomerCardPurchaseService.php`, `backend/database/migrations/2026_12_25_000003_create_customer_purchase_orders_table.php` | `CustomerMultiCardPurchaseTest.php` (7 tests, MariaDB), `CustomerMultiCardRollbackTest.php` (3 tests, MariaDB), `CustomerMultiCardConcurrencyTest.php` (2 parallel MariaDB worker tests) | **VERIFIED** |
| **Stage 03** | Secure manual wallet recharge evidence workflow (Cash, Bank, Remittance, E-Wallet), private storage, server MIME/magic-byte/PDF validation, controlled download | `backend/app/Modules/Customers/Services/RechargeEvidenceService.php`, `CustomerWalletService.php`, `backend/database/migrations/2026_12_25_000004_create_wallet_recharge_evidence_tables.php` | `WalletRechargeEvidenceTest.php` (6 tests, MariaDB) | **VERIFIED** (UI upload helper tracked in Risk Register #M5) |
| **Stage 04** | Prevent duplicate wallet funding & financial evidence reuse across requests/customers, normalized provider funding identity, DB uniqueness, compensating reversals | `backend/app/Modules/Customers/Services/FundingEvidenceRegistryService.php`, `FundingReconciliationService.php`, `CustomerWalletService.php`, `backend/database/migrations/2026_12_25_000005_create_wallet_funding_evidence_registry_tables.php` | `WalletFundingDeduplicationTest.php` (8 tests, MariaDB), `WalletFundingConcurrencyAndRollbackTest.php` (3 parallel MariaDB worker + trigger rollback tests) | **VERIFIED** |
| **Stage 05** | Concurrency, race condition & transaction integrity verification (InnoDB lock ordering, deadlock recovery, mid-TX connection loss, outbox crash/restart, commit-then-timeout idempotency) | `CustomerCardPurchaseService.php`, `CustomerWalletService.php`, `DoubleEntryLedgerService.php` (hardened in Stage 11 for `REPEATABLE READ` current-read `sharedLock()`), `QuotaRoamingEngine.php`, `MonthlySettlementService.php` | `ConcurrencyAndTransactionIntegrityStage05Test.php` (10 parallel MariaDB worker / `KILL` / deadlock tests) | **VERIFIED** |
| **Stage 06** | Financial ledger integrity & independent read-only reconciliation (liability vs. consumption revenue, BCMath YER, immutable journals, legacy unassigned payments) | `DoubleEntryLedgerService.php`, `IndependentFinancialReconciliationService.php` (fixed in Stage 11 for `CUSTOMER_WALLET_RECHARGE_APPROVAL` and Stage 10 payment statuses), `UsageBillingService.php` | `FinancialLedgerIntegrityAndReconciliationStage06Test.php` (8 tests, MariaDB), `Stage11IndependentReviewRegressionTest.php` (4 tests, MariaDB) | **VERIFIED** |
| **Stage 07** | Complete customer catalog & secure checkout interface (Arabic/English, RTL/LTR, BigInt decimal money math, validated quantity, live price/stock revalidation, idempotent retry) | `frontend/src/views/CustomerPortal.vue`, `frontend/src/components/customer/CustomerCheckoutDialog.vue`, `frontend/src/utils/decimalMoney.ts`, `frontend/src/api/customerPortal.ts` | `CustomerCatalogAndCheckoutStage07.spec.ts` (10 Vitest tests, mocked `fetch`), `CustomerPortalAndAccounting.spec.ts` (6 Vitest tests, mocked `fetch`), `frontend/e2e/customer-checkout.e2e.mjs` (Playwright — **BLOCKED** in sandbox) | **VERIFIED (Unit/Component)** / **BLOCKED (Live E2E)** |
| **Stage 08** | Customer access control & application security audit (deny-by-default, RBAC, mandatory admin/partner 2FA, optional customer 2FA, anti-privilege-escalation, IDOR/BOLA, rate limiting, session revocation) | `backend/routes/api.php`, `backend/routes/customer_portal_auth.php`, `EnsureReleasePortalAccess.php`, `EnsureMfaNotPending.php`, `AuthController.php`, `CustomerAuthController.php`, `User.php` (fixed `general_manager` in Stage 11) | `Stage08CustomerAccessControlSecurityAuditTest.php` (13 tests, MariaDB), `Stage11IndependentReviewRegressionTest.php` (test 04) | **VERIFIED** |
| **Stage 09** | Voucher lifecycle, ownership, first-auth activation, continuous validity, exhaustion/expiry/revocation, CoA consistency, resale prevention & approved non-commercial gifting | `VoucherLifecycleService.php`, `QuotaRoamingEngine.php`, `CustomerCardPurchaseService.php`, `backend/database/migrations/2026_12_25_200000_create_voucher_gift_transfers_table.php` | `Stage09VoucherLifecycleAndResalePreventionTest.php` (15 tests, including parallel MariaDB first-auth worker test) | **VERIFIED** |
| **Stage 10** | Network financial reporting & settlement integrity (per-network consumption, commission rules, immutable snapshots, partial/explicit allocation, 6-state payment lifecycle, partner isolation) | `SettlementEngineService.php`, `MonthlySettlementService.php`, `PartnerStatementProjectionService.php` (fixed in Stage 11), `AdminCustomerController.php`, `FinanceSettlementController.php`, `PartnerFinancialDashboard.vue`, `backend/database/migrations/2026_12_25_210000_add_status_and_evidence_to_settlement_payments.php` | `Stage10NetworkFinancialReportingAndSettlementTest.php` (12 tests, MariaDB), `Stage11IndependentReviewRegressionTest.php` (test 02) | **VERIFIED** |

---

## 2. Test Execution Report (Real Integration vs. Mocked Breakdown)

### 2.1 Backend Automated Test Suite (Live MariaDB 10.11 InnoDB on `127.0.0.1:3307`, `log_bin=ON`)

| Test Scope | Execution Method | Tests | Assertions | Result | Notes |
| :--- | :--- | :---: | :---: | :--- | :--- |
| **Full Backend Suite (Pre-Stage 11 Regression Addition)** | `./vendor/bin/phpunit --testdox` (64 test files, real MariaDB) | 285 | 4,342 | **283 PASS / 2 BLOCKED** | Only 2 failures: `Phase22Part2ExportsAndVoucherPrintTest` Chromium PDF tests return `503 PDF_RENDERER_UNAVAILABLE` (fail-closed per File 012) because sandbox policy denies launching `/usr/bin/chromium`. |
| **Stage 11 Targeted + Regression Verification Run** | `./vendor/bin/phpunit` across `Stage11IndependentReviewRegressionTest`, `Stage06`, `Stage10`, `Stage08`, `Stage05`, `CustomerWalletAndAccountingTest` | 56 | 916 | **56 PASS (100%)** | Zero skips, zero failures, zero errors. Includes 10 parallel `proc_open` MariaDB concurrency tests + 4 new Stage 11 regression tests. |
| **Total Active Backend Suite** | 65 test files (61 Feature + 4 Unit) | **289** | **4,358+** | **287 PASS / 2 BLOCKED** | Zero `Mockery` / `createMock` stubs across all 13 Stage 01–11 feature test suites; all financial, inventory, RBAC, and concurrency tests execute against live MariaDB InnoDB. |

### 2.2 Frontend Automated Test Suite & Production Build

| Gate | Command | Result | Details |
| :--- | :--- | :--- | :--- |
| **TypeScript / Vue Type Check** | `npm run typecheck` (`vue-tsc --noEmit`) | **PASS** | 0 errors |
| **ESLint (Errors Gate)** | `./node_modules/.bin/eslint . --quiet` | **PASS** | 0 errors (fixed 4 `no-undef` errors in `frontend/e2e/customer-checkout.e2e.mjs`; 752 legacy formatting warnings remain in pre-existing Stitch `.vue` components) |
| **Prettier Format Check** | `./node_modules/.bin/prettier --check "src/**/*.{ts,tsx,vue,js,mjs,css}" "e2e/**/*.{js,mjs,ts}"` | **PASS** | 100% of matched files conform to Prettier code style |
| **Vitest Component & Unit Suite** | `npm run test` (`vitest run`) | **PASS** | **22/22 test files, 80/80 tests passed** (26.13s). *Note: Frontend tests mock `fetch`; they do not exercise live backend HTTP endpoints.* |
| **Production Bundle Build** | `npm run build` (`vue-tsc --noEmit && vite build`) | **PASS** | 1,696 modules transformed in 6.40s (`dist/assets/index-*.js`: 782.82 kB / 239.23 kB gzip; single-chunk warning logged in Risk Register #M7) |
| **Playwright Live E2E** | `frontend/e2e/customer-checkout.e2e.mjs` | **BLOCKED / UNVERIFIED** | Playwright browser runtime is not installed in the sandbox VM, and the current E2E script intercepts `/api/v1/**` via `page.route()` rather than hitting a live backend. |

---

## 3. Static Analysis & API Contract Report

| Tool | Command | Result | Details |
| :--- | :--- | :--- | :--- |
| **Laravel Pint** | `./vendor/bin/pint --test` | **PASS** | 282 PHP files checked, 0 style issues |
| **PHPStan / Larastan (Level 5)** | `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` | **PASS** | `[OK] No errors` across all backend source files |
| **OpenAPI Contract Sync** | `python3 infra/scripts/verify-openapi-sync.py` | **PASS** | `OPENAPI_SYNC_PASS: 164 paths, 180 operations 100% matched` (after adding missing `POST /api/v1/admin/settlement-payments/{paymentId}/status` discovered during Stage 11) |
| **Semgrep / Gitleaks / Trivy / Desloppify** | Not installed in sandbox | **BLOCKED / UNVERIFIED** | Not installed per Stage 11 Requirement 17 (do not install incompatible/unnecessary dependencies). Replaced partially by offline lockfile audits and static source hygiene scan; full SAST/secret/container scans must run in GitHub CI. |

---

## 4. Security Findings & Dependency Audit Report

### 4.1 Dependency Audits (Lockfiles Preserved Untouched)
- **`composer audit --locked --no-interaction`**: **PASS** — `No security vulnerability advisories found` (`composer.lock` preserved untouched).
- **`npm audit --omit=dev`**: **PASS** — `found 0 vulnerabilities` (`package-lock.json` preserved untouched).
- **Static Source Hygiene Scan** (436 source/config files scanned, excluding `.env`): **PASS** — 0 private keys, 0 AWS/GitHub tokens, 0 `APP_DEBUG=true` in production configs (the single pattern match is the negative test fixture `infra/tests/production-env-integrity.sh`).

### 4.2 Security Controls Verified
- **Deny-by-default portal segmentation** (`EnsureReleasePortalAccess`, `EnsureMfaNotPending`, `auth:sanctum`).
- **Strict customer & partner tenant isolation** verified across wallet, purchase, evidence download, and settlement dashboards (`Stage08CustomerAccessControlSecurityAuditTest` 13/13 PASS, `Stage10NetworkFinancialReportingAndSettlementTest` 12/12 PASS).
- **Private evidence storage** with binary `finfo` MIME validation, `getimagesizefromstring()`, SHA-256 integrity verification on download, `X-Content-Type-Options: nosniff`, and `Cache-Control: private, no-store`.
- **RBAC defect fixed in Stage 11**: Added `general_manager` to `User::ADMINISTRATION_ROLES` and `frontend/src/stores/sessionStore.ts` so `general_manager`-only accounts are not locked out with `403 PORTAL_ACCESS_DISABLED` when executing settlements.

---

## 5. Database Migration Verification Report (Live MariaDB 10.11)

| Verification Step | Command | Result | Evidence |
| :--- | :--- | :--- | :--- |
| **Clean Database Migration** | `php artisan migrate:fresh --force` | **PASS** | All **47 / 47** migrations applied cleanly on fresh MariaDB 10.11 InnoDB database. |
| **Stage 01–10 Rollback Safety** | `php artisan migrate:rollback --step=8 --force` | **PASS** | All **8 / 8** Stage 01–10 migrations (`2026_12_25_000001` through `2026_12_25_210000`) rolled back cleanly after fixing MariaDB Error 1553 (`idx_settlement_payments_stmt_status` FK backing index preservation in `2026_12_25_210000`). |
| **Upgrade / Reapply Compatibility** | `php artisan migrate --force` + `migrate:status` | **PASS** | All **8 / 8** migrations reapplied cleanly into Batch `[2]`; 47/47 migrations in `Ran` state. |

---

## 6. Root-Cause Fixes & Regression Test Evidence (Stage 11)

Every defect found during Stage 11 automated testing and independent review was fixed at its root cause without weakening assertions:

1. **InnoDB `REPEATABLE READ` Snapshot Visibility Bug (`DoubleEntryLedgerService.php`)**:
   - *Symptom*: Under 6 concurrent purchase workers (`ConcurrencyAndTransactionIntegrityStage05Test::test_01`), workers 2–6 failed with `Ledger account not found: 3` after Worker 1 created a new `ledger_accounts` row, because `ensureAccount()` read with `sharedLock()` (current read) while `postEntry()` read `ledger_accounts` with a plain snapshot `SELECT`.
   - *Fix*: Switched `ledger_accounts`, `accounting_periods`, and duplicate-key `journal_entries` reads inside `postEntry()` to `->sharedLock()->first()` (InnoDB current read).
   - *Verification*: `ConcurrencyAndTransactionIntegrityStage05Test` 10/10 PASS deterministically.
2. **MariaDB FK Backing Index Rollback Failure (`2026_12_25_210000_add_status_and_evidence_to_settlement_payments.php`)**:
   - *Symptom*: `migrate:rollback` failed with MariaDB Error `1553 Cannot drop index 'idx_settlement_payments_stmt_status': needed in a foreign key constraint`.
   - *Fix*: Ensure standalone index `settlement_payments_monthly_statement_id_foreign` exists on `monthly_statement_id` before dropping the composite index in `down()`.
   - *Verification*: `CustomerWalletAndAccountingTest::test_customer_wallet_migration_can_rollback_and_reapply_cleanly` PASS + 8-step `migrate:rollback` / `migrate` PASS.
3. **Unauthorized Revenue Check Event-Type Mismatch (`IndependentFinancialReconciliationService.php`)**:
   - *Symptom*: `NON_REVENUE_EVENT_TYPES` checked `'WALLET_RECHARGE_APPROVED'` instead of `'CUSTOMER_WALLET_RECHARGE_APPROVAL'`, blinding unauthorized revenue detection on recharge approvals.
   - *Fix*: Added `'CUSTOMER_WALLET_RECHARGE_APPROVAL'` to `NON_REVENUE_EVENT_TYPES`.
   - *Verification*: `Stage11IndependentReviewRegressionTest::test_01` PASS.
4. **Stage 10 Payment Lifecycle Reconciliation & Projection Drift (`IndependentFinancialReconciliationService.php`, `PartnerStatementProjectionService.php`)**:
   - *Symptom*: Both services summed all `settlement_payments` regardless of `payment_status`, causing false-positive mismatches/overpayments/orphans whenever `PENDING`, `FAILED`, `CANCELLED`, or `REVERSED` payments existed.
   - *Fix*: Restricted paid totals and legacy-unassigned checks to `EXECUTED`/`MATCHED`, skipped `journal_entry_id` checks on `PENDING`/`FAILED`/`CANCELLED`, and added `reversal_journal_entry_id` verification on `REVERSED`.
   - *Verification*: `Stage11IndependentReviewRegressionTest::test_02` PASS.
5. **Double-Reversal Guard Missing (`DoubleEntryLedgerService.php`)**:
   - *Symptom*: `reverseEntry()` allowed reversing the same journal entry twice if called with two different idempotency keys.
   - *Fix*: Wrapped `reverseEntry()` in a transaction locking the original entry and checking `reverses_journal_entry_id` (allowing exact idempotent replay with the same key, rejecting distinct keys with `DomainException`).
   - *Verification*: `Stage11IndependentReviewRegressionTest::test_03` PASS.
6. **`general_manager` Portal Layer Lockout (`User.php`, `frontend/src/stores/sessionStore.ts`)**:
   - *Symptom*: `general_manager` was authorized for settlement execution but omitted from `ADMINISTRATION_ROLES` and `CENTRAL_ADMIN_ROLES`, causing `403 PORTAL_ACCESS_DISABLED`.
   - *Fix*: Added `'general_manager'` to both constants.
   - *Verification*: `Stage11IndependentReviewRegressionTest::test_04` PASS + Frontend `vitest`/`typecheck`/`build` PASS.
7. **OpenAPI Spec Drift (`docs/openapi.yaml`), ESLint Errors (`frontend/e2e/customer-checkout.e2e.mjs`), & Test Teardown Pollution (`ConcurrencyAndTransactionIntegrityStage05Test.php`)**:
   - Added `/api/v1/admin/settlement-payments/{paymentId}/status` (`OPENAPI_SYNC_PASS: 164 paths, 180 operations`).
   - Added `import process from 'node:process';` (ESLint 0 errors) and Prettier-formatted 16 frontend files (Prettier PASS).
   - Added `voucher_customer_links` and `voucher_ownership_transfers` to Stage 05 `tearDown()` truncate list.

---

## 7. Self-Review vs. Independent Technical Review (Explicit Separation)

### 7.1 Self-Review (Execution & Gate Verification)
Performed by the primary implementation agent via direct execution of PHPUnit, Pint, PHPStan, Vitest, ESLint, Prettier, `vue-tsc`, `vite build`, MariaDB migration rollback/reapply, OpenAPI sync, and `composer`/`npm` audits. Caught the `REPEATABLE READ` snapshot visibility bug, MariaDB Error 1553 rollback failure, Stage 05 test teardown pollution, OpenAPI contract drift, and ESLint/Prettier issues.

### 7.2 Independent Technical Review (Two Separate Read-Only Review Tracks)
Conducted independently by two read-only reviewers without modifying files:
- **Independent Track A — Backend Financial Integrity, Concurrency & Migrations**:
  - *Verdict*: **Conditional Pass** — Praised disciplined InnoDB `lockForUpdate` canonical lock ordering, BCMath `DECIMAL(18,4)` arithmetic, DB-level constraints, and real `proc_open` MariaDB concurrency tests; identified 2 High bugs (`NON_REVENUE_EVENT_TYPES` mismatch, `reconcileSettlements()` ignoring `payment_status`) and 2 Medium bugs (`PartnerStatementProjectionService` ignoring `payment_status`, `reverseEntry()` missing double-reversal guard) — **all 4 fixed and regression-tested in Stage 11** — plus architectural/scalability debts recorded in Section 8.
- **Independent Track B — Security Boundaries, RBAC & Frontend Architecture**:
  - *Verdict*: **Conditional Pass** — Praised deny-by-default portal isolation, strict customer/partner tenant scoping, private evidence storage + magic-byte/SHA-256 checks, and `BigInt` decimal money math; identified 1 High RBAC bug (`general_manager` missing from `ADMINISTRATION_ROLES`/`CENTRAL_ADMIN_ROLES` — **fixed and regression-tested in Stage 11**) plus deployment security, UI completeness, bundle splitting, and E2E gaps recorded in Section 8.

---

## 8. Remaining Risk Register (Unresolved Debts & Blocked Gates)

| ID | Severity | Area | Finding & Exact Location | Status / Recommended Next Action |
| :--- | :--- | :--- | :--- | :--- |
| **R-01** | **High** | Security / Deployment | `config/wifi_roam.php:12` defaults `enforce_privileged_mfa` to `false` (env-driven so legacy non-MFA test suites pass). | **OPEN (Config Gate)**: Enforce `WIFI_ROAM_ENFORCE_PRIVILEGED_MFA=true` in production `.env` and add it to `ProductionEnvValidator` fail-closed checks. |
| **R-02** | **Blocked** | PDF / Print Gate | 2 Chromium PDF tests in `Phase22Part2ExportsAndVoucherPrintTest` return `503 PDF_RENDERER_UNAVAILABLE` because sandbox VM denies executing `/usr/bin/chromium`. | **BLOCKED (Sandbox Policy)**: Run full `Phase22Part2ExportsAndVoucherPrintTest` in Docker/CI host with Chromium enabled. |
| **R-03** | **Blocked** | SAST / E2E / Hardware | `semgrep`, `gitleaks`, `trivy`, `playwright`, `desloppify` are not installed in sandbox; physical MikroTik RB1100AHx4 / RouterOS v6/v7 & live FreeRADIUS hardware are external field gates. | **BLOCKED / UNVERIFIED**: Execute in GitHub CI pipeline and field staging environment before production cutover. |
| **R-04** | **Medium** | Security / Uploads | `config/wifi_roam.php:106` defaults `malware_scanner_enabled` to `false`; `RechargeEvidenceService.php:605` scans first 64 KiB for script signatures; PDF check omits `/OpenAction`/`/AA`/`/EmbeddedFile`. | **OPEN**: Enable ClamAV in production with fail-closed policy and expand stream/PDF active-content scanning. |
| **R-05** | **Medium** | Security / Audit | `AuthController.php:44,81,163,323` and `IdentityAdminController.php:136` pass raw secret fields into `AuditLogger` relying on `SecretRedactor`. | **OPEN**: Strip raw secrets at call sites before calling `AuditLogger` and add `payment_reference` to `SecretRedactor::redactText()`. |
| **R-06** | **Medium** | Frontend UX | `frontend/src/api/customerPortal.ts` and `CustomerPortal.vue` recharge form submit JSON only; Stage 03 multipart evidence upload/download UI is not yet wired into the customer portal tab. | **OPEN**: Wire multipart evidence upload and blob download helpers into the Customer Portal recharge tab. |
| **R-07** | **Medium** | E2E Testing | `frontend/e2e/customer-checkout.e2e.mjs` stubs all `/api/v1/**` calls with `page.route()`, providing zero live browser-to-backend integration verification. | **OPEN**: Add a CI Playwright job targeting a real ephemeral Laravel + MariaDB stack without `page.route()` stubs. |
| **R-08** | **Medium** | Performance / Scalability | `IndependentFinancialReconciliationService.php` and `FundingReconciliationService.php` load full tables into PHP memory via `->get()`; `CustomerCardPurchaseService::listAvailableCards()` has an N+1 query loop; `frontend` ships a single 782 kB JS bundle (`App.vue` eager imports) and oversized SFCs (`CustomerPortal.vue` 1,641 LOC). | **OPEN**: Migrate reconcilers to SQL aggregation / `chunkById()`, add Vite route-level lazy loading (`() => import(...)`), and split monolithic SFCs/services (`CustomerWalletService` 1,357 LOC, `CustomerCardPurchaseService` 1,269 LOC). |
| **R-09** | **Medium** | Concurrency / Observability | `UsageBillingService.php:348-367` swallows `Throwable` in `processPendingOutbox()` without logging; `CustomerWalletService::submitRechargeRequest()` runs duplicate pre-checks outside `DB::transaction()`; `IndependentFinancialReconciliationService.php:625` checks `delta_bytes > 0` without `delta_seconds > 0` for `TIME_ONLY_APPROVED`. | **OPEN**: Persist `last_error` + structured logs on outbox failures; move pre-check inside wallet-locked transaction; include `delta_seconds > 0` in reconciliation. |
| **R-10** | **Low** | Maintainability / Hygiene | Inconsistent password min lengths (`min:8` vs `min:10` vs `min:12`); inline `t(ar, en)` bypassing `src/i18n/messages.ts`; `2026_12_25_200000_create_voucher_gift_transfers_table.php` uses `cascadeOnDelete()` instead of `restrictOnDelete()` and shares a timestamp prefix with the MFA migration; 752 legacy ESLint formatting warnings in pre-existing Stitch `.vue` views. | **OPEN**: Standardize password policy, consolidate i18n keys, switch gift transfer FK to `restrictOnDelete()` in next migration, and gradually clean legacy Stitch lint warnings. |

---

## 9. Changed File Inventory (Stage 11)

| File | Change Type | Purpose |
| :--- | :--- | :--- |
| `backend/app/Modules/Finance/Services/DoubleEntryLedgerService.php` | Modified | Fixed InnoDB `REPEATABLE READ` snapshot visibility (`sharedLock()` current reads in `postEntry()`) and added transactional double-reversal guard in `reverseEntry()`. |
| `backend/app/Modules/Finance/Services/IndependentFinancialReconciliationService.php` | Modified | Added `CUSTOMER_WALLET_RECHARGE_APPROVAL` to `NON_REVENUE_EVENT_TYPES`; aligned `reconcileSettlements()` with Stage 10 `payment_status` lifecycle (`EXECUTED`/`MATCHED`/`REVERSED`/`PENDING`/`FAILED`/`CANCELLED`). |
| `backend/app/Modules/Settlement/Services/PartnerStatementProjectionService.php` | Modified | Restricted `settlement_payments` paid sum to `payment_status IN ('EXECUTED', 'MATCHED')`. |
| `backend/app/Models/User.php` | Modified | Added `'general_manager'` to `User::ADMINISTRATION_ROLES`. |
| `backend/database/migrations/2026_12_25_210000_add_status_and_evidence_to_settlement_payments.php` | Modified | Preserved standalone `monthly_statement_id` FK backing index in `down()` to eliminate MariaDB Error 1553 on rollback. |
| `backend/tests/Feature/ConcurrencyAndTransactionIntegrityStage05Test.php` | Modified | Added `voucher_customer_links` and `voucher_ownership_transfers` to `tearDown()` truncation list to prevent cross-test pollution. |
| `backend/tests/Feature/Stage11IndependentReviewRegressionTest.php` | Added | 4 new MariaDB regression tests covering all confirmed High/Medium independent review defects. |
| `frontend/src/stores/sessionStore.ts` | Modified | Added `'general_manager'` to `CENTRAL_ADMIN_ROLES`. |
| `frontend/e2e/customer-checkout.e2e.mjs` | Modified | Added `import process from 'node:process';` (resolves all 4 ESLint `no-undef` errors) + Prettier formatting. |
| `frontend/src/**` (15 files) | Formatted | Applied Prettier formatting across Stage 07/10 frontend files so `prettier --check` passes 100%. |
| `docs/openapi.yaml` | Modified | Added `POST /api/v1/admin/settlement-payments/{paymentId}/status` (`OPENAPI_SYNC_PASS: 164 paths, 180 operations`). |
| `docs/STAGE_11_VERIFICATION_AND_INDEPENDENT_REVIEW_REPORT.md` | Added | Complete Stage 11 QA & Independent Technical Review Report. |
