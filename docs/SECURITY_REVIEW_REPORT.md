# Wi-Fi Roam (تجوال واي فاي) — Security & Hardening Review Report

**Phase:** 23 — Hardening & Security Review  
**Date:** 2026-12-19 (UTC)  
**Branch:** `feat/group-f-phases-23-25`  
**Scope:** Software baseline across Groups A–F (Phases 00–25)

---

## 1. Security Controls Verified in Automated Tests (Live MariaDB 10.11.19)

| Control / Invariant | Verification Mechanism | Status |
| :--- | :--- | :--- |
| **Authentication & Token Hygiene (`A13`, `A42`)** | Sanctum bearer tokens on protected routes; direct guest voucher lookup (`/api/v1/public/vouchers/status`) strictly scoped to read-only status fields without requiring a customer account. | `VERIFIED` |
| **Strict Voucher Credential Modes (`A13`)** | `QuotaRoamingEngine::authorize` validates `CODE_ONLY`, `EQUAL_CREDENTIALS`, and `DISTINCT_CREDENTIALS` using `hash_equals` on decrypted verifiers; empty-password bypass rejected for equal/distinct modes. | `VERIFIED` |
| **Internal FreeRADIUS Gateway Auth** | `/api/internal/radius/authorize` and `/api/internal/radius/accounting` enforce `X-Radius-Internal-Token` comparison. | `VERIFIED` |
| **Server-Side Tenant Isolation (`A41`)** | `PartnerScopeController`, `PartnerNetworkController`, `FinanceSettlementController`, and `PlatformServicesController` enforce `User::authorizedPartnerIds()` server-side and reject cross-tenant reads/exports with HTTP `403`. | `VERIFIED` |
| **Secret Redaction & Append-Only Audit (`A42`)** | `SecretRedactor` recursively masks passwords, tokens, and secrets before `AuditLogger` writes to append-only `audit_logs`. | `VERIFIED` |
| **Global Single-Session Concurrency (`A21`, `A22`)** | MariaDB row-level `SELECT ... FOR UPDATE` + STORED generated column `active_guard_voucher_id` with `UNIQUE` index prevents concurrent `ACTIVE`/`UNCERTAIN` sessions across routers and partners. | `VERIFIED` |
| **Financial Integrity (`A24`, `A27`–`A29`, `A32`–`A37`)** | `DECIMAL(18,4)` exact arithmetic (`bcmath`), single-side `CHECK` on `journal_lines`, `SUM(debit) == SUM(credit)` enforcement, `promotional_budgets` `CHECK(reserved + consumed <= total)`, manual 4-state statement lifecycle, SHA-256 `statement_archives`, and mandatory `reason_code` + `explanation_text` on `payout_holds`. | `VERIFIED` |
| **Static Analysis & Code Formatting** | Laravel Pint (`71 PHP files, 0 issues`) + Larastan / PHPStan Level 5 (`No errors`) + `vue-tsc --noEmit` (`PASS`). | `VERIFIED` |

---

## 2. Residual Production Risks & Deferred Hardware Controls (Group G)

These items **cannot** be certified inside the local sandbox and **must** be executed during Group G (Phases 26–29) on the real production VPS and physical MikroTik routers:

1. **TLS Termination & HSTS:** Enable Let's Encrypt / managed TLS certificates on Nginx and bind internal `/api/internal/radius/*` strictly to localhost/private Docker network.
2. **VPN Firewall & Key Rotation:** Deploy real WireGuard (RouterOS v7) and IPsec/IKEv2 (RouterOS v6) keys on the VPS; restrict UDP `1812/1813/3799` exclusively to the VPN tunnel subnet.
3. **Physical MikroTik Field Testing (`A05`–`A07`, `A09`, `A21`–`A22`):** Validate coexistence with existing local Hotspot Users / User Manager / local free credits, CoA/PoD disconnects, and central outage fail-closed behavior on real RouterOS v6 and v7 hardware.
4. **License Selection (`ADR-008`):** Confirm and add the repository `LICENSE` file before public distribution.
5. **Commercial Tariff Values (`ADR-009`–`ADR-012`):** Replace synthetic test tariffs/commissions with owner-approved commercial rates in production configuration.


## 2026-12-29 — Layered V3 import: Gitleaks fingerprint reconciliation

GitHub Core run 52582623786 (job 162703199590) reported 23 `generic-api-key` matches on import commit `c6ad4a7bce73786be3658a46abf2e724779554ea`. The reset repository reintroduced existing test/guide content under a new commit SHA, so prior commit-bound fingerprint exceptions did not match. Each finding was reviewed against the exact source line. Only those specific commit/path/rule/line fingerprints are appended to `.gitleaksignore`; no path-wide, rule-wide, or scanner-wide exemption, and no production credential, test assertion, application code, CI test configuration or secret-scan rule was changed. Keep this import commit in history when merging (merge commit rather than squash/rebase); a new commit containing the same fixture is subject to normal scanning.

| Source | Line | Classification |
|---|---:|---|
| `backend/tests/Feature/FinancialLedgerFoundationTest.php` | 117 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/FinancialLedgerFoundationTest.php` | 160 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/LedgerIdempotencyCorrectionsAndQueriesTest.php` | 117 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/RadiusAccountingDisconnectVpnTest.php` | 23 | Isolated RADIUS test configuration token |
| `backend/tests/Feature/BackupAndRecoveryGoogleDriveTest.php` | 368 | Fixed HMAC key for isolated receipt-signature test |
| `backend/tests/Feature/FinancialLedgerIntegrityAndReconciliationStage06Test.php` | 505 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/FinancialLedgerIntegrityAndReconciliationStage06Test.php` | 522 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/HotspotLoginPageManagementTest.php` | 447 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/Step03AccountLifecycleTest.php` | 257 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/Phase18SalesApiEndpointsTest.php` | 187 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/Phase22Part1NotificationsAndReportsTest.php` | 68 | Deliberately fake secret in notification redaction test payload |
| `backend/tests/Feature/CustomerMultiCardPurchaseTest.php` | 253 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/WalletRechargeEvidenceTest.php` | 343 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/SettlementPaymentsEngineAndImmutableArchivesTest.php` | 226 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/Stage13ReliabilityAndRecoveryTest.php` | 254 | Deliberately fake secret to test redaction |
| `backend/tests/Feature/CustomerWalletAndAccountingTest.php` | 314 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/CustomerWalletAndAccountingTest.php` | 676 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/CustomerWalletAndAccountingTest.php` | 1312 | Test-only idempotency identifier, not authentication material |
| `backend/tests/Feature/CustomerWalletAndAccountingTest.php` | 1614 | Test-only idempotency identifier, not authentication material |
| `docs/governance/execution-v4/WiFiRoam-Complete-Screen-Implementation-Prompt-EN-v4.0.txt` | 384 | Historical prose describing screen or test behavior |
| `docs/governance/Wi-Fi-Roam-Detailed-Implementation-Guide-EN-v1.4.txt` | 8827 | Historical prose describing screen or test behavior |
| `infra/scripts/audit-v4-traceability.py` | 87 | Non-secret owner decision identifiers |
| `infra/freeradius/verify_stage12_customer_roaming.sh` | 25 | Empty process-ID variable in protocol lab script |

The V3 delivery SHA-256 manifest is historical evidence of the delivered ZIP, not a digest of post-import remediation commits. CI on the new head must provide fresh verification.
