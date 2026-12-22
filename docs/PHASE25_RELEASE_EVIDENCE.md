# Wi-Fi Roam | تجوال واي فاي — Alpha Release Candidate Evidence (`v1.0.0-alpha.1`)

**Milestone:** Historical pre-release alpha candidate for Steps `25.1`–`25.10`; canonical Phase 25 acceptance is still gated by Phase 24 and current exact-candidate evidence.  
**Commercial Readiness:** `NO` (explicitly pre-release — does **not** certify production VPS deployment, live Google Drive OAuth recovery, or physical MikroTik field performance).  
**Baseline Repository Commit (PR #1):** `37766c10fbe0fd025273cb3e9fcbc3089bb5c493` (`https://github.com/bingattban/WiFiRoam`)  
**Candidate Status:** `LOCAL_AUDITED_CANDIDATE_AWAITING_OWNER_PUSH_AND_CI_RUN`  
**Machine-Readable Manifest:** `docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json`

---

## 1. Candidate Identity & Verified Artifact Digests

> Historical alpha evidence below relates to the earlier image pins and is not evidence of current Phase 25 completion. The 2026-12-21 security refresh changes PHP/Nginx base images; this document and its original manifest do not certify the new images. Fresh successful Linux CI and release scans are required.

- **Release Tag:** `v1.0.0-alpha.1`
- **Database Schema:** `31` Laravel migrations (latest: `2026_12_20_120000_create_backup_and_recovery_tables.php`).
- **Pinned Container Base Images:** `php:8.2.27-fpm-bookworm`, `node:18.20.4-alpine`, `nginx:1.27.3-alpine`, `mariadb:10.11.19`, `valkey/valkey:8.0-alpine` (BSD-3-Clause), `freeradius/freeradius-server:3.2.6-alpine`.
- **HotSpot Captive-Portal Templates (`OD-20261220-HOTSPOT` / `LP-02`–`LP-04`, zero CDN, zero partner originals/secrets):**
  - `hotspot/v1/README.md`: `4b06ce5f2e48d1deba260f3cd9fc22d055e3bbe4fa166899277fcc140c48c5e2`
  - `hotspot/v1/error.html`: `e263740a9a53cfa85ec16d47757050bc0657af10c0de166ce12a6b5dbc7d3c8c`
  - `hotspot/v1/login.html`: `2f07fab4fa8892b2d1bf2a4c7920746f665bdc73f7be7b98e28b5db10c5b6a8e`
  - `hotspot/v1/logout.html`: `b5e1070abbe603a0c2b43913b67a964c608003f611b09a3774bc9f8c1571cdec`
  - `hotspot/v1/status.html`: `7ff6ea487a3457eb0619b8223a4e5dff9f858bbbab577c58dd5a3536dfafa222`
  - `hotspot/v1/wifi-roam-login.html`: `7912e60c263b63c59f842c7b8bd4058d43e64451e5ca506d37513a0b67271dfa`

## 2. Separate Source, Bundle & Field Qualification Statuses (`LP-04`, `LP-07`)

| Scope | Status | Notes |
| --- | --- | --- |
| Application Source & Page-Management Software Fixtures | `IMPLEMENTED_AND_AUDITED_LOCALLY_PENDING_CI_RERUN` | Audited across Phases `00`–`22`, `24`–`25`; fresh `Linux Core CI` re-run pending push |
| Linux Release Bundle & Docker Images (`.github/workflows/release.yml`) | `PACKAGED_IN_RELEASE_WORKFLOW_PENDING_GITHUB_ACTIONS_RUN` | Gated on `verify-candidate`, Trivy scan, zero-CDN check, and `hotspot-templates.sha256` |
| External Google Drive OAuth 2.0 Backup/Restore (`ADR-013`) | `PENDING_EXTERNAL_QUALIFICATION` | Local AES-256-CBC drill passed; live Google Drive provider & RPO/RTO proof pending test OAuth account |
| Physical MikroTik RouterOS v6 & v7 Field / Connector (`LP-03`, `LP-07`) | `PENDING_PHYSICAL_HARDWARE_QUALIFICATION` | Packaging page templates does **not** equate to router publication or physical verification |

## 3. Canonical Deployment & Safety Controls Verified

- **Root Entry Points:** `compose.yaml`, `Dockerfile`, `.env.example`, `install.sh`, `update.sh`, `backup.sh`, `restore.sh`, `rollback.sh`, `healthcheck.sh` (`+x`, `bash -n` PASS).
- **Root Documentation:** `INSTALL.md`, `DEPLOYMENT.md`, `UPGRADE.md`, `RECOVERY.md`.
- **Network Templates (placeholders only, zero live keys):** `infra/network/` (`NETWORK_TEMPLATES_VERIFICATION_PASS`).
- **Updater & Recovery Controls (`A38`, `A41`, `A42`, `OD-20261220-HOTSPOT`):**
  - Restricted strictly to `super_admin`; zero arbitrary shell or unrestricted Docker access.
  - Enforces SemVer path, independent on-disk SHA-256 inside `trusted_release_dir`, trusted provenance allowlist, concurrency lock, encrypted backup gate, pending outbox drain, and redacted audit.
  - Rejects implicit router login page deployment (`IMPLICIT_LOGIN_PAGE_DEPLOY_FORBIDDEN`, `422`) and rejects device page overwrites during application rollback (`DEVICE_PAGE_ROLLBACK_MUST_BE_SEPARATE`, `422`).
  - Distinguishes `IMAGE_ROLLBACK` from `SCHEMA_RECOVERY`, denies blind rollback on intervening activity (`409`), and enforces `wifi_roam:recovery_grant_hold` in `QuotaRoamingEngine::authorize()` until reconciliation passes.

## 4. Verification Summary

- **2026-12-20 Live MariaDB `10.11.19` Baseline:** Pint `PASS` | PHPStan L5 `0 errors` | PHPUnit `45 files / 123 passed (1689 assertions)` | ESLint/Prettier `0 errors` | `vue-tsc` `0 errors` | Vitest `12 files / 34 passed` | Vite build `PASS` | `verify-templates.sh` `PASS` | `backup-mariadb.sh` `BACKUP_OK (AES-256-CBC-PBKDF2)`.
- **Phases 21–25 Post-Audit Local Checks:** `php -l` `PASS` on all modified services/tests; `bash -n` `PASS` on all 16 scripts; YAML/JSON validation `PASS`; zero-CDN check on `hotspot/v1/*` `PASS`. Full CI re-run on the exact pushed candidate commit remains mandatory before tagging or merging.

## 5. Remaining Owner & External Gates (Do Not Bypass)

1. GitHub remote push, `main` branch protection, and passing live `Linux Core CI` + `Linux Release Pipeline` runs on the exact candidate commit.
2. Owner legal sign-off on `DRAFT` `LICENSE` & `NOTICE` (`ADR-008`).
3. Initial commercial per-GB tariffs & platform/agent commission rates (`ADR-009` / `ADR-010`) and activation policy for deferred `TIME_ONLY` / `DATA_UNLIMITED` packages (`ADR-012`).
4. Live Google Drive OAuth 2.0 test credentials & independent recovery key for RPO/RTO proof (`ADR-013`).
5. Group G (`Phases 26–29`): Cloud VPS/domain/TLS provisioning and physical MikroTik RouterOS v6 & v7 hardware lab qualification + pilot consent.
