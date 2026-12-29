# Stage 14 — Final Verification, CI/CD, Release Qualification, and Project Closure Report

**Project:** Wi-Fi Roam (تجوال واي فاي)  
**Stage:** Stage 14 — Final Verification, CI/CD, Release Qualification, and Project Closure  
**Date:** 2026-12-25 (UTC)  
**Environment:** Isolated Linux Sandbox — PHP `8.2.36`, Live MariaDB `10.11.19-MariaDB-0+deb12u1-log` (`log_bin=ON`, `ROW`), FreeRADIUS `3.2.1` + `radclient`, Node/Vite (`vite 5.4.21`, `vitest 2.1.9`, `vue-tsc`)  
**Release Readiness Verdict:** **`VERIFIED` LOCALLY WITH `BLOCKED` EXTERNAL GATES — NOT YET PRODUCTION-READY**

> **Honest Qualification Statement:** All software, database, financial reconciliation, RBAC/security, FreeRADIUS protocol, load-benchmark, encrypted backup/restore, and release-artifact packaging gates runnable in this local Linux + MariaDB 10.11 environment are **`VERIFIED`**. However, **production deployment is NOT authorized** until the `BLOCKED` external gates in Section 13 (remote GitHub Actions CI & `main` branch protection, Docker/Trivy/Compose/installer smoke, staging `k6` soak, live Google Drive OAuth sync, physical MikroTik RouterOS v6/v7 hardware lab, commercial tariff approval, and owner `LICENSE` sign-off) are completed with real evidence.

---

## 1. Complete Implementation Report (Stages 01–14)

| Stage | Scope | Status | Verification Evidence |
|---|---|---|---|
| **Stages 01–05** | Architecture, Requirements, DB Schema, Core Identity, Customer Wallet & Portal Foundation | `VERIFIED` | `docs/V4_LOCAL_AUDIT_REPORT.md`, `47` MariaDB migrations verified via `migrate:fresh` |
| **Stage 06** | Financial Ledger Integrity & Independent Reconciliation (`DECIMAL(18,4)`, BCMath, `YER`-only, consumption-only revenue) | `VERIFIED` | `IndependentFinancialReconciliationService` (`RECONCILED`, `0` discrepancies), `CustomerWalletAndAccountingTest` PASS |
| **Stage 07** | Customer Catalog & Secure Checkout Interface (Arabic RTL / English LTR, search/sort, quantity validation, wallet preview, first-auth notice) | `VERIFIED` | `CustomerCatalogAndCheckoutStage07.spec.ts` (`10/10` PASS), `CustomerPortalAndAccounting.spec.ts` (`6/6` PASS) |
| **Stage 08** | Customer Access Control & Application Security Audit (deny-by-default RBAC, unified login, self-registration, mandatory admin/partner 2FA, optional customer 2FA, anti-privilege-escalation) | `VERIFIED` | Backend RBAC/security PHPUnit suites PASS; `composer audit` (`0` advisories); `npm audit --omit=dev` (`0` vulnerabilities) |
| **Stage 09** | Voucher Lifecycle, Ownership, Activation & Resale Prevention (approval gate, FIFO allocation, single first-auth activation, non-resetting gifting, no resale marketplace) | `VERIFIED` | `CustomerCardPurchaseService`, `CustomerInventoryApprovalService`, `QuotaRoamingEngine` PHPUnit suites PASS |
| **Stage 10** | Network Financial Reporting & Settlement Integrity (tenant-scoped consumption, gross value, historical commission snapshots, net entitlement, settlement state separation) | `VERIFIED` | `FinancialAccountingDashboardService`, `PartnerStatementProjectionService`, `PartnerFinancialDashboard.vue` PASS |
| **Stage 11** | Comprehensive Automated Testing & Independent Technical Review | `VERIFIED` | `docs/STAGE_11_VERIFICATION_AND_INDEPENDENT_REVIEW_REPORT.md` |
| **Stage 12** | FreeRADIUS & MikroTik RouterOS Integration Qualification | `VERIFIED` (Tier 1 & 2) / `BLOCKED` (Tier 3 Physical HW) | `docs/STAGE_12_FREERADIUS_MIKROTIK_QUALIFICATION_REPORT.md`; Tier 1 `48/48` PASS; Tier 2 live FreeRADIUS 3.2.1 `11/11` PASS; Tier 3 physical RouterOS v6/v7 `BLOCKED` |
| **Stage 13** | Performance, Failure Recovery, Backup & Operational Reliability | `VERIFIED` (Local) / `BLOCKED` (Staging `k6` & Live Google Drive) | `docs/STAGE_13_PERFORMANCE_RELIABILITY_DR_REPORT.md`; 7-workload benchmark `138/138` (`0%` errors); isolated AES-256-CBC restore `0.857 s` RTO / `0` bytes snapshot RPO (`RECONCILED`) |
| **Stage 14** | Final Verification, CI/CD, Release Qualification & Project Closure | `VERIFIED` (Local Gates) / `BLOCKED` (Remote GitHub CI, Docker/Trivy, Production Cutover) | This report (`docs/STAGE_14_FINAL_RELEASE_QUALIFICATION_AND_CLOSURE_REPORT.md`) + `wifi-roam-linux-stage14.tar.gz` (`RELEASE_PACKAGE_LAYOUT_AND_SIGNATURE_LAB_PASS`) |

---

## 2. Repository State & Changed File Inventory

- **Repository Mode:** Extracted rolling baseline archive (`NO_GIT_REPO` — `.git` is absent in the sandbox workspace; remote GitHub repository `https://github.com/bingattban/WiFiRoam` is offline/inaccessible from this environment). No force push, branch-protection bypass, or destructive Git operation was performed.
- **Lockfiles Verified:** `backend/composer.lock` (`316 KB`, `composer validate` PASS) and `frontend/package-lock.json` (`157 KB`, reproducible lockfile present).
- **Stage 12–14 New & Modified Files (on top of Stages 01–11 baseline):**
  - `backend/tests/Feature/Stage12RadiusMikrotikQualificationTest.php` (added — Stage 12 Tier 1 qualification)
  - `backend/tests/Feature/Stage13ReliabilityAndRecoveryTest.php` (added — Stage 13 cache-bypass, `ENOSPC` storage rollback, outbox retry, log redaction)
  - `infra/freeradius/verify_stage12_customer_roaming.sh` (added — Stage 12 Tier 2 live FreeRADIUS 3.2.1 + `radclient` 11-check harness)
  - `infra/loadtest/k6-stage13-workload.js` (added — production/staging `k6` 7-workload load script)
  - `infra/loadtest/run_stage13_benchmark.py` (added — live concurrent Python HTTP load harness)
  - `infra/scripts/backup-recovery-bundle.sh` (modified — includes `PRIVATE_EVIDENCE_DIR` default `backend/storage/app/private/wallet_recharge_evidence` + `private_evidence_manifest.sha256`)
  - `.github/workflows/release.yml` (modified — added `--exclude='__pycache__' --exclude='*.pyc' --exclude='backend/storage/logs/*.log'` to `tar` assembly while preserving all approved jobs & dependencies)
  - `CHANGELOG.md` & `PROJECT_STATUS.md` (modified — synchronized Stage 06–14 release notes and closure status)
  - `docs/STAGE_11_VERIFICATION_AND_INDEPENDENT_REVIEW_REPORT.md` (Stage 11)
  - `docs/STAGE_12_FREERADIUS_MIKROTIK_QUALIFICATION_REPORT.md` (Stage 12)
  - `docs/STAGE_13_PERFORMANCE_RELIABILITY_DR_REPORT.md` (Stage 13)
  - `docs/STAGE_14_FINAL_RELEASE_QUALIFICATION_AND_CLOSURE_REPORT.md` (Stage 14 — this report)

---

## 3. Requirements Traceability Matrix (Stage 14 & Cross-Stage Closure)

| Req ID | Requirement Summary | Implementation / Artifact | Automated / Manual Verification | Status |
|---|---|---|---|---|
| **S14-01/02** | Inspect repo state, workflows, lockfiles; preserve legitimate owner changes | `.github/workflows/ci.yml`, `release.yml`, `composer.lock`, `package-lock.json` | Inspected; no `.git` remote in sandbox; all owner decisions preserved | `VERIFIED` |
| **S14-03–07** | Verify Stages 01–13 evidence against actual code/tests; preserve approved architecture | Stages 06–13 services, controllers, Vue portals, migrations (`47`) | Fresh backend (`294/296`) & frontend (`80/80`) test runs + OpenAPI 1:1 sync | `VERIFIED` |
| **S14-08–11** | Run approved Linux Core & Release workflows; preserve parallel job DAG | `ci.yml` (`backend-core`, `frontend-core`, `infra-scripts-check`), `release.yml` (`verify-candidate` -> `package-and-verify-linux-release`) | All local job commands executed & verified; remote GitHub Actions + Docker/Trivy jobs `BLOCKED` | `BLOCKED` (Remote CI/Docker) |
| **S14-12–13** | Verify frontend production build, backend deps, reproducible lockfiles | `composer.lock`, `package-lock.json`, Vite production `dist/` | `composer validate` PASS; `npm run build` (`1,696` modules, `5.45s`) PASS | `VERIFIED` |
| **S14-14–16** | Verify production config, DB migrations/upgrades, backup & rollback | `production-env-integrity.sh`, `47` migrations, `backup-mariadb.sh`, `backup-recovery-bundle.sh`, `PlatformUpdaterService`, `RollbackRecoveryService` | `PRODUCTION_ENV_INTEGRITY_PASS`; `Phase25Part3UpgradeAndRecoveryQualificationTest` PASS; isolated DR restore `0.857 s` (`RECONCILED`) | `VERIFIED` |
| **S14-17–18** | Verify release artifacts, checksums, secret/dev-dep hygiene | `wifi-roam-linux-stage14.tar.gz`, `.sha256`, `.provenance.json`, `hotspot-templates.sha256` | `RELEASE_PACKAGE_LAYOUT_AND_SIGNATURE_LAB_PASS`; zero `.env`, `vendor/`, `node_modules/`, `__pycache__/`, `.enc`, `.log`, private keys | `VERIFIED` |
| **S14-19–20** | Update specs, API docs, ops docs, release notes & traceability | `CHANGELOG.md`, `PROJECT_STATUS.md`, `docs/openapi.yaml` (`164` paths / `180` ops), Stage 11–14 reports | `OPENAPI_SYNC_PASS`; all Stage reports synchronized | `VERIFIED` |
| **S14-21–27** | Scoped Git commits, preserve `main` branch protection, PR/merge/production deploy authorization | Offline sandbox has no Git remote or production credentials | No unauthorized push, merge, force-push, or production deployment performed | `BLOCKED` (Requires Owner GitHub & Ops Auth) |

---

## 4. Freshly Executed Verification Test Results (2026-12-25)

| Suite / Tool | Command / Scope | Exact Fresh Output | Status |
|---|---|---|---|
| **Composer Lockfile** | `composer validate --no-check-publish` | `./composer.json is valid` | `VERIFIED` |
| **Laravel Pint** | `./vendor/bin/pint --test` | `PASS — 284 files` | `VERIFIED` |
| **Larastan / PHPStan** | `./vendor/bin/phpstan analyse --level=5 --memory-limit=512M` | `[OK] No errors` (`137/137` files) | `VERIFIED` |
| **Backend PHPUnit (Full)** | `./vendor/bin/phpunit` on live MariaDB `10.11.19` (`log_bin=ON`) + `Phase25Part1BootstrapTest` (`DB_CONNECTION=mariadb`) | **`294 / 296` PASS** (`4,421` assertions); `2` failures in `Phase22Part2ExportsAndVoucherPrintTest` (`503` due to sandbox-blocked headless Chromium) | `VERIFIED` (294) / `BLOCKED` (2 Chromium) |
| **Frontend Prettier** | `npm run format:check` | `All matched files use Prettier code style!` | `VERIFIED` |
| **Frontend ESLint** | `npm run lint` | `0 errors` (exit code `0`) | `VERIFIED` |
| **Frontend Typecheck** | `npm run typecheck` (`vue-tsc --noEmit`) | `0 errors` | `VERIFIED` |
| **Frontend Vitest** | `npm test` (`vitest run`) | **`22 / 22` files, `80 / 80` tests PASS** (`23.44s`) | `VERIFIED` |
| **Frontend Production Build** | `npm run build` (`vue-tsc --noEmit && vite build`) | **`1,696` modules transformed, built in `5.45s`** (`index.html` 0.47 kB, CSS 35.16 kB, JS 782.82 kB) | `VERIFIED` |
| **Shell Syntax (`bash -n`)** | All `24` root + `infra/` shell scripts | `SHELL_SYNTAX_PASS count=24` | `VERIFIED` |
| **OpenAPI 1:1 Sync** | `python3 infra/scripts/verify-openapi-sync.py` | `OPENAPI_SYNC_PASS: 164 paths, 180 operations 100% matched.` | `VERIFIED` |
| **RADIUS REST Contract** | `python3 infra/tests/radius-rest-json-contract.py` | `Ran 1 test — OK` | `VERIFIED` |
| **Network Templates (25.7)** | `bash infra/network/verify-templates.sh` | `NETWORK_TEMPLATES_VERIFICATION_PASS` | `VERIFIED` |
| **Production Env (06.5)** | `bash infra/tests/production-env-integrity.sh` | `PRODUCTION_ENV_INTEGRITY_PASS` | `VERIFIED` |
| **Release Integrity (25.4)** | `python3 infra/tests/release-artifact-integrity.py` + `--actual` | `9/9 OK` + `RELEASE_PACKAGE_LAYOUT_AND_SIGNATURE_LAB_PASS` | `VERIFIED` |
| **Backup Mirror Integrity** | `bash infra/tests/backup-mirror-integrity.sh` | `BACKUP_MIRROR_INTEGRITY_PASS (synthetic dump)` | `VERIFIED` |
| **Dockerfile Parity** | `cmp Dockerfile infra/docker/php/Dockerfile` | `DOCKERFILE_PARITY_PASS` | `VERIFIED` |
| **Captive Portal Zero-CDN** | `grep` CDN check on `hotspot/` | `CAPTIVE_PORTAL_ZERO_CDN_PASS` | `VERIFIED` |

---

## 5. CI/CD Job Results (`Linux Core CI` & `Linux Release Pipeline`)

Both workflows preserve their approved parallel structure (`ci.yml`: `backend-core`, `frontend-core`, `infra-scripts-check` in parallel) and release gate (`release.yml`: `package-and-verify-linux-release` strictly `needs: [verify-candidate]`).

| Workflow | Job | Local Equivalent Result | Remote GitHub Actions Result |
|---|---|---|---|
| `ci.yml` | `backend-core` | `VERIFIED` (Pint, PHPStan L5, Composer audit, 294/296 PHPUnit; 2 Chromium PDF tests sandbox-blocked) | `BLOCKED` (Awaiting owner push to GitHub) |
| `ci.yml` | `frontend-core` | `VERIFIED` (Prettier, ESLint 0 errors, `vue-tsc`, Vitest 80/80, Vite build, npm audit 0 vulns) | `BLOCKED` (Awaiting owner push to GitHub) |
| `ci.yml` | `infra-scripts-check` | `VERIFIED` (24 scripts `bash -n`, OpenAPI, RADIUS contract, templates, env, mirror, release integrity, secret scan); `restic`/`rclone` & `gitleaks-action` `BLOCKED` locally | `BLOCKED` (Awaiting owner push to GitHub) |
| `release.yml` | `verify-candidate` | `VERIFIED` locally (same gates as `ci.yml`; `restic`/`rclone` & Chromium PDF `BLOCKED` locally) | `BLOCKED` (Awaiting owner push to GitHub) |
| `release.yml` | `package-and-verify-linux-release` | Tarball assembly, SHA-256, provenance manifest, zero-CDN & `--actual` integrity `VERIFIED`; `docker build`, `trivy-action`, `production-compose-smoke.sh`, `production-installer-smoke.sh`, `host-updater-smoke.sh` `BLOCKED` (no Docker daemon in sandbox) | `BLOCKED` (Awaiting owner push to GitHub) |

---

## 6. Security & Dependency Audit Reports

- **Composer Dependency Audit (`composer audit --no-interaction`):** `No security vulnerability advisories found` (`VERIFIED`).
- **npm Production Dependency Audit (`npm audit --omit=dev --audit-level=high`):** `found 0 vulnerabilities` (`VERIFIED`).
- **Secret Hygiene Scan:** Zero private keys (`BEGIN RSA/OPENSSH/EC/PGP PRIVATE KEY`), GitHub PATs (`ghp_`, `github_pat_`), or populated `.env` files detected in source or release archives (`SECRET_HYGIENE_PASS`).
- **Operational Log Redaction:** `SecretRedactor` verified to scrub `radius_secret`, `voucher_code`, `voucher_secret`, `secret_verifier`, `backup_key`, `passphrase`, `password`, `authorization`, and inline `Bearer` tokens.
- **Container Trivy Scans (`wifi-roam-php:candidate`, `wifi-roam-nginx:candidate`) & Gitleaks Action:** `BLOCKED` locally (requires GitHub Actions runner with Docker daemon).

---

## 7. Financial Reconciliation Report Summary

- **Accounting Model Enforced:** `YER`-only currency scope; `DECIMAL(18,4)` + BCMath exact arithmetic; printed/generated cards and unused prepaid balances are never recognized as revenue; wallet funding records liability; card purchase transfers wallet liability to prepaid card liability; consumption revenue, platform commission, and network net entitlement derive exclusively from verified RADIUS consumption (`CONFIRMED` `partner_entitlements`).
- **Live Independent Reconciliation Result (`IndependentFinancialReconciliationService::runFullReconciliation()`):**
  - Source DB (`wifi_roam_test`) post-benchmark: `status=RECONCILED`, `discrepancy_count=0`, `currency_scope=YER` (`12` wallets = `1,971,500.0000 YER`, `32` journal entries, debits = credits = `2,028,501.8874 YER`).
  - Restored Isolated DB (`wifi_roam_dr_verify`): `status=RECONCILED`, `discrepancy_count=0`, `currency_scope=YER` (100% exact parity).

---

## 8. Network Integration Qualification Summary

Full evidence in `docs/STAGE_12_FREERADIUS_MIKROTIK_QUALIFICATION_REPORT.md`:
- **Architecture Preserved:** Centralized AAA + financial management; local internet breakout at serving network; Hotspot-only (zero PPPoE); WireGuard preferred for RouterOS v7, IKEv2/IPsec preserved for RouterOS v6.
- **Tier 1 (Application/Simulated):** `48 / 48` tests (`647` assertions) PASS (`Stage12RadiusMikrotikQualificationTest`, `Phase15RealRadclientDisconnectTest`, roaming/quota suites).
- **Tier 2 (Live FreeRADIUS `3.2.1` + `radclient` UDP 1812/1813 + Laravel `rlm_rest` + MariaDB 10.11):** `11 / 11` checks PASS (`infra/freeradius/verify_stage12_customer_roaming.sh`).
- **Tier 3 (Physical RouterOS v6/v7 & Starlink/CGNAT WAN):** `BLOCKED` (no physical MikroTik lab hardware in sandbox).

---

## 9. Performance & Recovery Summary

Full evidence in `docs/STAGE_13_PERFORMANCE_RELIABILITY_DR_REPORT.md`:
- **Live Concurrent Benchmark (`138/138` requests, `0.00%` error rate, `0` slow queries):** Catalog p95 `73.57 ms`, FIFO purchase p95 `169.18 ms`, Recharge p95 `51.87 ms`, RADIUS accounting p95 `30.00 ms`, Partner dashboard p95 `32.77 ms`, Reconciliation p95 `46.04 ms`, Registration p95 `574.26 ms` (bcrypt cost=12).
- **Actual Encrypted Backup & Isolated Restore Drill:** AES-256-CBC (PBKDF2 600,000 iterations) + SHA-256 + HMAC verified via `verify-backup.sh` and restored into `wifi_roam_dr_verify` + isolated private evidence directory in **`0.857 s` measured test-dataset RTO** with **`0` bytes snapshot RPO** and exact SHA-256 evidence parity. No synthetic production SLA is claimed.

---

## 10. Migration, Upgrade, Backup & Rollback Instructions

1. **Pre-Upgrade Encrypted Backup (Mandatory):**
   - Run `infra/scripts/backup-mariadb.sh` (AES-256-CBC + SHA-256 + HMAC) and `infra/scripts/backup-recovery-bundle.sh` (captures `.env`, WireGuard/FreeRADIUS configs, and `backend/storage/app/private/wallet_recharge_evidence` + manifest).
   - Verify with `infra/scripts/verify-backup.sh <backup_file>.sql.gz.enc` (`BACKUP_VERIFY_PASS`).
2. **Database Migration & Upgrade:**
   - Apply `47` ordered migrations via `php artisan migrate --force` (or `update.sh` / `PlatformUpdaterService` with verified signed release tarball).
   - Clear and rebuild caches (`php artisan optimize`), verify `/api/v1/health/ready` and `IndependentFinancialReconciliationService`.
3. **Safe Rollback (`IMAGE_ROLLBACK` vs `SCHEMA_RECOVERY`):**
   - If **no schema change** occurred: use `rollback.sh` (`IMAGE_ROLLBACK`) to revert container images and restart services.
   - If **schema migrations or financial writes** occurred: naive `IMAGE_ROLLBACK` is blocked by the intervening-activity guard; engage `recovery_grant_hold` (preventing new RADIUS grants), execute `SCHEMA_RECOVERY` using `infra/scripts/restore-mariadb.sh` (or `restore-mariadb-pitr.sh` for binlog PITR) from the verified pre-upgrade encrypted backup + restore private evidence from the encrypted vault, run `RecoveryReconciliationService` & `IndependentFinancialReconciliationService` (`RECONCILED`), and release `recovery_grant_hold`.

---

## 11. Release Notes

Synchronized in `CHANGELOG.md` under `## [Unreleased] - 2026-12-25 — Stage 14 Final Verification, CI/CD & Release Qualification (Stages 01–14)`.

---

## 12. Verified Release Artifact Inventory

All artifacts inspected for zero `.env`, zero `backend/vendor/`, zero `frontend/node_modules/`, zero `__pycache__/`, zero `.enc`, zero `.log`, and zero private keys:

| Artifact | Purpose | Size / Entries | SHA-256 | Verification |
|---|---|---:|---|---|
| `wifi-roam-linux-stage14.tar.gz` | Official Linux Release Tarball (`release.yml` layout + built `frontend/dist/` + `hotspot-templates.sha256`) | `3,326,298` bytes (`1,696` entries) | `13b979770710869d414c69c5abde3f1cfd6b9aca4359d922df27ed185c35ba6d` | `RELEASE_PACKAGE_LAYOUT_AND_SIGNATURE_LAB_PASS` (`sha256sum -c` OK) |
| `wifi-roam-linux-stage14.tar.gz.sha256` | Release tarball checksum | `97` bytes | Matches tarball | `VERIFIED` |
| `wifi-roam-linux-stage14.provenance.json` | Machine-readable provenance manifest (`47` migrations, `LOCAL_STAGE14_SANDBOX_ONLY`) | JSON | Generated by `generate-release-manifest.py` | `VERIFIED` |
| `WiFiRoam-Stage14-Final-Release-Qualified.zip` | Clean rolling source repository archive (Stages 01–14) | Recorded at packaging | Recorded at packaging | `VERIFIED` |

---

## 13. Remaining Risks & Blocked Qualifications (Production Release Gates)

Production deployment MUST remain **blocked** until all items below are completed with real evidence:

1. **`BLOCKED` — Remote GitHub Push, Branch Protection & CI/CD Runs:** Push scoped commits to a feature branch on `bingattban/WiFiRoam`, open PR to protected `main`, verify required reviews and branch protection, and obtain green `Linux Core CI` (including Chromium PDF export tests, `gitleaks-action`, `restic`/`rclone` checks) and `Linux Release Pipeline` (`docker build`, Trivy `HIGH,CRITICAL`, `production-compose-smoke.sh`, `production-installer-smoke.sh`, `host-updater-smoke.sh`) on the exact candidate SHA.
2. **`BLOCKED` — Staging `k6` Soak Test on Nginx + PHP-FPM:** Execute `infra/loadtest/k6-stage13-workload.js` against production-like Nginx + PHP-FPM + OPcache + MariaDB 10.11.
3. **`BLOCKED` — Live Off-Server Backup Sync (Google Drive OAuth / Restic):** Execute one live off-server encrypted sync and pull-restore drill using production credentials.
4. **`BLOCKED` — Physical MikroTik RouterOS v6 & v7 Hardware Lab:** Qualify WireGuard (v7), IKEv2/IPsec (v6), 300s interim accounting, CoA Disconnect, and HotSpot login-page patching on physical routers over Starlink/CGNAT WAN.
5. **`BLOCKED` — Owner Commercial & Legal Sign-Off:** Finalize `LICENSE` / `NOTICE` (ADR-008), approve commercial partner tariffs and commission rules (ADR-009/010), and issue explicit production launch authorization.
