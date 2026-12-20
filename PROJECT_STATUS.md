# Wi-Fi Roam (تجوال واي فاي) — Project Status

- **Repository**: `https://github.com/bingattban/WiFiRoam` (`wifi-roam`)
- **Governance Baseline**: Technical Specification v2.3, Master Development Roadmap v2.3, Mandatory AI Development Rules v2.3, Approved Owner Decisions EN v1.2 (`OD-20261220`, `OD-20261220-HOTSPOT`), HotSpot Page Management Specification EN v1.1 (`LP-01`–`LP-07`), Execution Package EN v1.4.
- **License Status**: Draft Owner-Controlled Source-Available (`All Rights Reserved`, NOT MIT) per ADR-008 — awaiting final owner legal sign-off before release publication.
- **Total Canonical Scope**: 30 Phases (`00`–`29`), 91 Parts, 275 Steps (tracked in `docs/TRACEABILITY_MATRIX.md`).

## Status Breakdown (Honest Classification)
| Classification | Step Count | Scope |
|---|---:|---|
| `COMPLETED_AND_VERIFIED_LOCALLY` | 196 | Phases 00 (governance), 01–14, 16–22 — implemented and verified locally against live MariaDB 10.11.19, PHPStan, Pint, Vitest, ESLint, Prettier, `vue-tsc`, and Vite production build |
| `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` | 42 | Phases 00.01–00.02 (GitHub/LICENSE sign-off), 15 (real `radclient` + 300s interim verified locally; physical MikroTik lab pending), 23 (HotSpot Login Page Management LP-01..LP-07 + Router-Detail integration + RouterOS templates verified locally; physical RouterOS v6/v7 pending), 24 (ADR-013 encrypted MariaDB backup, binlog shipping, Google Drive OAuth & isolated RPO/RTO drill verified locally; live Google OAuth credentials pending), 25 (updater on-disk SHA-256 verification & rollback verified locally; live VPS & GitHub CI pending) |
| `PREPARED_LOCALLY_GATED` | 37 | Phases 26–29 — complete capacity/hardening/deployment/pilot/release runbooks and `infra/cloud/vps-preflight-check.sh` prepared under `docs/phases-26-29/`; gated on VPS provisioning, domain/TLS, physical MikroTik hardware, commercial rates, and owner release sign-off |

## Pending Owner Decisions & External Blockers
1. **Final Legal `LICENSE` & `NOTICE` Sign-Off (ADR-008)**: Review and approve the draft Owner-Controlled Source-Available `LICENSE`.
2. **Commercial Tariff & Commission Rates (ADR-009 / ADR-010)**: Approve initial per-GB partner tariffs, platform commission rules, and agent commission rules (none are hardcoded).
3. **Deferred Package Models Activation (ADR-012)**: `TIME_ONLY` and `DATA_UNLIMITED` remain disabled/fail-closed by default until owner commercial approval.
4. **Google Drive OAuth 2.0 Credentials (ADR-013)**: Provide Google Cloud OAuth Client ID, Client Secret, and Redirect URI (`drive.file` scope) to qualify live external backup uploads.
5. **Cloud VPS, Domain & TLS Provisioning (Phase 26)**: Approve VPS provider, region, static IP, and domain name.
6. **Physical MikroTik RouterOS v6 & v7 Hardware Lab (Phases 15, 23, 27, 28)**: Qualify WireGuard/IKEv2 tunnels, RADIUS 300s interim accounting, CoA Disconnect, and HotSpot Login Page patching on real routers.
7. **GitHub Remote Push & CI/CD Qualification**: Push reconciled codebase to `bingattban/WiFiRoam` and verify green GitHub Actions Linux Core & Linux Release CI on the exact candidate SHA.

## Latest Audit Remediation & Live Verification Evidence (2026-12-20)
- **Fixed Backend Test & Static Analysis Regressions**:
  - Fixed `Tests\Feature\BackupAndRecoveryGoogleDriveTest` (`role_user` pivot insert without nonexistent `created_at`/`updated_at` columns).
  - Fixed PHPStan error in `LoginPageManagementController::partnerStatus()` (removed redundant `array_values` on `non-empty-list<int>`).
- **Fixed Frontend TypeScript, Runtime & Formatting Regressions**:
  - Fixed undefined `refreshStatus()` runtime crash in `BackupAndRecoveryPanel.vue` (`loadStatus()`) and added missing required `id` attributes on OAuth `UiInput` fields.
  - Fixed `LoginPageManagementPanel.vue` release union typing (`approvedReleases` normalized with design name lookup) and added `'VERIFY'` to `handleProfileOperation`.
  - Formatted `src/api/client.ts` and modified Vue components to pass Prettier 100%.
- **Completed LP-01 Router-Detail Login Page Integration & Live Backup Telemetry**:
  - Integrated the **Router Detail — Login Page Management (LP-01)** panel into `MonitorSection.vue` using `fetchRouterLoginPageDetail`, `previewLoginPageProfile`, and `executeLoginPageOperation` (all 9 operations + preview + history).
  - Replaced hardcoded static backup status in `MonitorSection.vue` with live `fetchBackupStatus` telemetry (preserving honest `UNVERIFIED` fallback when no verified snapshot exists).
  - Added Vitest coverage in `LoginPagesAndBackupPanels.spec.ts`.
- **Synchronized `docs/openapi.yaml` (100% Route Parity)**:
  - Updated `docs/openapi.yaml` from 20 operations to all **136** actual Laravel `/api/v1/*` operations across 127 paths.
- **Freshly Executed Local Verification Gates (2026-12-20)**:
  - **PHPUnit (live MariaDB 10.11.19)**: `123/123` tests passed (`1689` assertions, `0` errors/failures).
  - **Larastan / PHPStan**: `0` errors (`104/104` files).
  - **Laravel Pint**: `PASS` (`202` files).
  - **Vitest**: `12/12` test files passed (`34/34` tests).
  - **`vue-tsc --noEmit`**: `0` errors.
  - **ESLint**: `0` errors.
  - **Prettier (`format:check`)**: `PASS` (all files formatted).
  - **Vite Production Build**: `PASS` (`dist/` built cleanly).
  - **Shell Scripts & Templates**: `bash -n` PASS on all scripts; `infra/network/verify-templates.sh` `NETWORK_TEMPLATES_VERIFICATION_PASS`.
  - **Live Encrypted Backup Drill**: `infra/scripts/backup-mariadb.sh` passed against live MariaDB 10.11.19 (`AES-256-CBC-PBKDF2`, SHA-256 verified, Asia/Aden + UTC naming, off-server mirror synced).
- **Honest External Boundary**: Remote GitHub Actions CI, live Google Drive OAuth uploads, VPS provisioning/TLS, physical MikroTik RouterOS v6/v7 lab, pilot testing, and production release remain truthfully pending external resources and owner decisions.
