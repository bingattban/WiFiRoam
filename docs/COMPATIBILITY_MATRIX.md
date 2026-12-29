# Wi-Fi Roam (تجوال واي فاي) — Verified Compatibility Matrix

**Phase:** 06 — Development Environment (Step 06.4)  
**Date Verified:** 2026-12-23 (Updated for Steps 06.4 & 07.10)

| Component | Pinned / Verified Version | License | Verification Status |
| :--- | :--- | :--- | :--- |
| **PHP** | `8.2.37` (CLI/FPM, `pdo_mysql`, `bcmath`, `intl`, `mbstring`, `curl`, `xml`, `zip`) | PHP-3.01 | Verified in local build & PHPUnit |
| **Composer** | `2.8.5` (`composer:2.8.5` in `Dockerfile`; `backend/composer.lock` pinned) | MIT | Verified |
| **Laravel Framework** | `12.77.0` (`laravel/sanctum` `4.5.0`) | MIT | Verified |
| **PHPUnit** | `11.5.58` | BSD-3-Clause | Verified against real MariaDB |
| **Larastan / PHPStan** | `3.16.0` / `2.4.0` | MIT | Verified |
| **Laravel Pint** | `1.30.7` | MIT | Verified |
| **Node.js / npm** | `22.24.0` / `npm 10.9.9` (LTS pinned in Dockerfile & CI) (`frontend/package-lock.json` pinned) | MIT | Verified |
| **Vue.js / TypeScript / Vite** | `Vue 3.5.48`, `TypeScript 5.9.3`, `Tailwind CSS 3.4.19`, `Vite 5.4.21`, `Vitest 2.1.9` | MIT | Verified in `npm run build` & `npm test` |
| **MariaDB** | `10.11.19` (InnoDB, `utf8mb4_unicode_ci`, strict SQL mode) | GPL-2.0 (external daemon) | Verified live in local tests & Phase 07.9 PoC |
| **FreeRADIUS** | `3.2.1` (`freeradius`, `freeradius-rest`, `freeradius-utils`) | GPL-2.0 (external daemon) | Verified live in Phase 07.9 PoC |
| **Valkey (Optional Cache/Queue)** | `valkey/valkey:8.0-alpine` (replaces RSALv2/SSPLv1 Redis) | BSD-3-Clause | Pinned in `compose.yaml`, `docker-compose.yml`, `docker-compose.prod.yml` |
| **Target Production OS** | Ubuntu Server `24.04 LTS` (or compatible Debian 12+ LTS) | — | Planned for Phase 26 |
| **MikroTik RouterOS** | `v7` (WireGuard) & `v6` (validated encrypted VPN adapter) | Proprietary | **Device-dependent — software/protocol slice verified in Phase 15 (`docs/PHASE_15_PHYSICAL_QUALIFICATION_MATRIX.md`); physical hardware pending Group G (Phases 27–28)** |


## Container Image Pin Alignment (Verified Phase 25 Audit)

| Component | Production Container Pin | Notes |
| :--- | :--- | :--- |
| **PHP-FPM Runtime** | `php:8.2.37-fpm-bookworm` | Pinned in `Dockerfile` and `infra/docker/php/Dockerfile` (PHP 8.2 security patch line; refreshed image pending CI qualification) |
| **FreeRADIUS** | `freeradius/freeradius-server:3.2.6-alpine` | Pinned in `compose.yaml`, `docker-compose.yml`, and `docker-compose.prod.yml` (3.2.x line) |
| **Frontend Build / CI** | `node:22.24.0-alpine` | Pinned across `infra/docker/nginx/Dockerfile`, `.devcontainer/devcontainer.json`, `.github/workflows/{ci,release}.yml` (`frontend/package.json` uses Vite 5 + Tailwind 3) |
| **Nginx Edge / SPA Runtime** | `nginx:1.30.9-alpine` | Pinned in `infra/docker/nginx/Dockerfile` (`production` stage) |

> **Licensing Notice (`ADR-008`):** Owner-owned Wi-Fi Roam code (`bingattban/WiFiRoam`) is owner-controlled source-available (all rights reserved; not an OSI open-source license). Third-party licenses above are preserved in `NOTICE` and `docs/LICENSES.md` (final `LICENSE`/`NOTICE` pending owner legal sign-off before qualifying release publication).

## Phase 07.10 PoC Resolution & Device Qualification Gates (`ADR-004`–`ADR-006`, `ADR-014`, `OD-20261220 [N]`)

| Protocol / Device Capability | Software / Lab Gate (Phases 07.9 & 15) | Physical Hardware Gate (Phases 27–28 / Ch. 53) | Governing Reference |
| :--- | :--- | :--- | :--- |
| **64-bit Quota (> 4 GiB)** | Verified in `MikrotikAttributeMapper` & PoC `F1d` (`Mikrotik-Total-Limit` + `Gigawords`) | `PENDING PHYSICAL HARDWARE` (v6 & v7 >4 GiB cutoff) | `ADR-005`, `A19` |
| **Single Global Session Lock** | Verified in MariaDB `UNIQUE(active_guard_voucher_id)` & `FOR UPDATE` (`F2`, PHPUnit) | `PENDING PHYSICAL HARDWARE` (multi-router handover pilot) | `ADR-004`, `A21` |
| **300s Interim Accounting & Replay** | Verified in `poc_rest_server.php`, `MikrotikAttributeMapper`, `UsageAccounting` (`F3`, PHPUnit) | `PENDING PHYSICAL HARDWARE` (live v6/v7 300s cadence) | `OD-20261220 [N]`, `A23` |
| **VPN Transport & CoA UDP 3799** | Verified in `infra/network/vpn/*.template` & `Phase15RealRadclientDisconnectTest` | `PENDING PHYSICAL HARDWARE` (WireGuard v7 & IKEv2 v6 + CoA) | `ADR-006`, `A05`, `A06` |
| **Local Coexistence & Router-Local Unified Page** | Verified in `hotspot/v1/*`, `HotspotLoginPageManagementTest`, `LoginPagesAndBackupPanels.spec.ts` | `PENDING PHYSICAL HARDWARE` (v6/v7 coexistence, outage & rollback) | `ADR-014`, `LP-01`–`LP-07`, `A07` |
