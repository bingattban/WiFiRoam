# Wi-Fi Roam | تجوال واي فاي — Alpha Release Candidate Evidence (`v1.0.0-alpha.1`)

**Milestone:** Phase 25 Complete (`25.1`–`25.10`) — **Pre-Release Alpha Candidate**  
**Commercial Readiness:** `NO` (explicitly pre-release — does **not** certify production VPS deployment or physical MikroTik field performance).  
**Verified Source Commit:** `b61a17ce284a1483c157d4dfe4255e5e4d3fc4a3` on branch `feat/group-f-phases-23-25`  
**Machine-Readable Manifest:** `docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json`

---

## 1. Candidate Identity & Build Digests

- **Release Tag:** `v1.0.0-alpha.1`
- **Database Schema:** `28` migrations (latest: `2026_12_19_360000_create_system_update_runs_table.php`), `62` tables, `126` foreign keys, `61` unique constraints.
- **Pinned Base Images:** `php:8.2.27-fpm-bookworm`, `node:18.20.4-alpine`, `nginx:1.27.3-alpine`, `mariadb:10.11.19`, `valkey/valkey:8.0-alpine` (BSD-3-Clause).
- **Frontend Production Bundle (`dist/`, 1,648 Vite modules):**
  - `index.html`: `d7b9d556933e449c3c085a451740abdf6cfd74398e5d48029875ee7b83fd54e7`
  - `assets/index-C09WiU65.css`: `041549bb23aab0305b63f2c2623e8e5483859334be497381b03a1eace719d505`
  - `assets/index-Djnet9Yq.js`: `b57aedd5f6846a5a6ea316537a8bee3ec7b1fe3ec965e91d88ec5aa483396fda`

## 2. Canonical Deployment & Safety Controls Verified

- **Root Entry Points:** `compose.yaml`, `Dockerfile`, `.env.example`, `install.sh`, `update.sh`, `backup.sh`, `restore.sh`, `rollback.sh`, `healthcheck.sh`.
- **Root Documentation:** `INSTALL.md`, `DEPLOYMENT.md`, `UPGRADE.md`, `RECOVERY.md`.
- **Network Templates (placeholders only, zero live keys):** `infra/network/` (`NETWORK_TEMPLATES_VERIFICATION_PASS`).
- **Updater & Recovery Controls (A38, A41, A42):**
  - Restricted strictly to `super_admin`; zero arbitrary shell or unrestricted Docker access.
  - Enforces SemVer path, matching SHA-256 checksum, trusted provenance allowlist, concurrency lock, encrypted backup gate, and redacted audit.
  - Distinguishes `IMAGE_ROLLBACK` from `SCHEMA_RECOVERY`, denies blind rollback on intervening activity (`409`), and enforces `wifi_roam:recovery_grant_hold` in `QuotaRoamingEngine::authorize()` until reconciliation passes.

## 3. Automated Verification Summary

- **Backend (live MariaDB `10.11.19`):** Pint `PASS (186 files)` | Larastan L5 `[OK] No errors (97/97)` | PHPUnit **`113 passed (1580 assertions)`** (`3.95s`).
- **Frontend:** ESLint/Prettier `0 errors` | `vue-tsc --noEmit` `0 errors` | Vitest **`10 files / 27 tests passed`** | `vite build` `PASS (1648 modules)`.
- **Shell & Network Checks:** `ALL_SHELL_SYNTAX_OK`, `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Disposable Clean-Install & Restore Drill:** Migrate/Seed `750 ms` | Encrypted Backup `689 ms` | Isolated Restore `761 ms` | `RECOVERY_INTEGRITY_PASS`.

## 4. Remaining Field / Owner Gates (Do Not Bypass)

1. **Group G (Phases 26–29 — `FIELD-PENDING`):** Real cloud VPS provisioning, live HTTPS/nftables/VPN cutover, full `docker compose` stack boot, and physical MikroTik RB/Hotspot roaming qualification.
2. **Owner Decisions (`PENDING OWNER`):** Commercial ADRs (`ADR-008`–`ADR-012`), off-server backup provider/RPO tier, root repository `LICENSE`, and one-time push/PR merge of `feat/group-f-phases-23-25`.
