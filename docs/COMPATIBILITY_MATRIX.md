# Wi-Fi Roam (تجوال واي فاي) — Verified Compatibility Matrix

**Phase:** 06 — Development Environment (Step 06.4)  
**Date Verified:** 2026-12-20

| Component | Pinned / Verified Version | License | Verification Status |
| :--- | :--- | :--- | :--- |
| **PHP** | `8.2.37` (CLI/FPM, `pdo_mysql`, `bcmath`, `intl`, `mbstring`, `curl`, `xml`, `zip`) | PHP-3.01 | Verified in local build & PHPUnit |
| **Composer** | `2.5.5+` (`backend/composer.lock` pinned) | MIT | Verified |
| **Laravel Framework** | `12.77.0` (`laravel/sanctum` `4.5.0`) | MIT | Verified |
| **PHPUnit** | `11.5.58` | BSD-3-Clause | Verified against real MariaDB |
| **Larastan / PHPStan** | `3.16.0` / `2.4.0` | MIT | Verified |
| **Laravel Pint** | `1.30.7` | MIT | Verified |
| **Node.js / npm** | `18.20.4` / `npm 9.2.0` (LTS pinned in Dockerfile & CI) (`frontend/package-lock.json` pinned) | MIT | Verified |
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
| **Frontend Build / CI** | `node:18.20.4-alpine` | Pinned across `infra/docker/nginx/Dockerfile`, `.devcontainer/devcontainer.json`, `.github/workflows/{ci,release}.yml` (`frontend/package.json` uses Vite 5 + Tailwind 3) |

> **Licensing Notice (`ADR-008`):** Owner-owned Wi-Fi Roam code (`bingattban/WiFiRoam`) is owner-controlled source-available (all rights reserved; not an OSI open-source license). Third-party licenses above are preserved in `NOTICE` and `docs/LICENSES.md` (final `LICENSE`/`NOTICE` pending owner legal sign-off before qualifying release publication).
