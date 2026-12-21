# Wi-Fi Roam (تجوال واي فاي) — Pinned Technical Stack & Compatibility Matrix

**Phase:** 06 — Development Environment (Step 06.4)  
**Version:** 1.1.0  
**Date:** 2026-12-20  
**Governing Invariants:** `A03`, `ADR-008` (`OD-20261220`)

---

## 1. Approved Production OS Baseline

- **Production VPS OS Target:** **Ubuntu Server 24.04 LTS** (or another supported compatible LTS release selected during Phase 26 infrastructure preparation; see `infra/scripts/install-ubuntu.sh`).

---

## 2. Verified Pinned Backend Stack (`backend/composer.lock`)

| Component | Package / Runtime | Pinned Version (Verified) | License | Role |
| :--- | :--- | :--- | :--- | :--- |
| **PHP Runtime** | `php` (`php:8.2.37-fpm-bookworm`) | `8.2.37` (CLI/FPM NTS) | PHP-3.01 | Backend execution runtime |
| **Composer** | `composer` | `2.5.5`+ | MIT | PHP dependency manager |
| **Web Framework** | `laravel/framework` | `v12.77.0` | MIT | Modular monolith framework |
| **API Auth** | `laravel/sanctum` | `v4.5.0` | MIT | Token/SPA authentication |
| **Code Style** | `laravel/pint` | `v1.30.7` | MIT | Automated PSR-12 / Laravel style enforcement |
| **Static Analysis** | `larastan/larastan` + `phpstan/phpstan` | `v3.16.0` + `2.4.0` | MIT | Level 5 static type analysis |
| **Test Runner** | `phpunit/phpunit` | `11.5.58` | BSD-3-Clause | Unit & live-MariaDB feature tests |

---

## 3. Verified Pinned Frontend Stack (`frontend/package-lock.json`)

| Component | Package / Runtime | Pinned Version (Verified) | License | Role |
| :--- | :--- | :--- | :--- | :--- |
| **Node.js / npm** | `node` / `npm` | `v18.20.4` / `9.2.0` (LTS) | MIT | Build & test toolchain |
| **UI Framework** | `vue` | `3.5.48` | MIT | Reactive Arabic RTL / English LTR SPA |
| **Language** | `typescript` + `vue-tsc` | `5.9.3` + `2.2.12` | Apache-2.0 / MIT | Strict type checking |
| **CSS Framework** | `tailwindcss` | `3.4.19` | MIT | Utility styling & RTL logical tokens |
| **Bundler** | `vite` | `5.4.21` | MIT | Production asset build |
| **Unit Tests** | `vitest` | `2.1.9` | MIT | Formatter & UI unit testing |
| **State & Routing** | `pinia` + `vue-router` | `2.3.1` + `4.6.5` | MIT | Client store & role-scoped SPA routing |
| **Lint & Format** | `eslint` + `prettier` | `9.39.5` + `3.10.3` | MIT | Automated TypeScript/Vue linting & formatting |

---

## 4. Pinned Infrastructure & Container Images (`docker-compose.yml`, `infra/docker/`)

Security-refresh candidate (2026-12-21): PHP 8.2.37 and Nginx 1.30.9 official images are version-pinned; build/scan qualification is pending on the new commit. Previous local binary evidence does not certify these images.

Zero `:latest` tags are permitted in container definitions.

| Service | Pinned Image Tag | Local Verified Binary | Role & Authoritative Boundary |
| :--- | :--- | :--- | :--- |
| **MariaDB** | `mariadb:10.11.19` | `10.11.19-MariaDB` | **Authoritative** InnoDB store for quotas, sessions, usage, ledger, statements, archives |
| **FreeRADIUS** | `freeradius/freeradius-server:3.2.6-alpine` | `3.2.1` (Phase 07.9 PoC) | Standalone GPL-2.0 AAA daemon integrated over loopback `rlm_rest` (non-authoritative) |
| **PHP-FPM** | `php:8.2.37-fpm-bookworm` (`infra/docker/php/Dockerfile`) | `PHP 8.2.37` | Application runtime with `pdo_mysql`, `bcmath`, `intl`, `mbstring` |
| **Nginx** | `nginx:1.30.9-alpine` | N/A (container/VPS) | Reverse proxy, TLS termination, security headers, rate limits |
| **Valkey (Redis-compatible)** | `valkey/valkey:8.0-alpine` | N/A (optional) | Optional non-authoritative BSD-3-Clause queue/cache broker (replaces RSALv2/SSPLv1 Redis 7.4) |

---

## 5. Clean-Environment Reproducibility Rules

1. **Backend:** Always install from lockfile using `composer install --no-interaction --prefer-dist` (never `composer update` in CI or production).
2. **Frontend:** Always install from lockfile using `npm ci` (never unpinned `npm install` in CI or production).
3. **Compatibility Precedence:** Newest upstream versions are not automatically compatible; any major/minor upgrade requires updating lockfiles, verifying Pint + Larastan + PHPUnit + `vue-tsc` + Vitest + `vite build`, and recording the update in `CHANGELOG.md`.

---

## 6. Licensing & Provenance Governance (`ADR-008` / `Q01`–`Q03`)

- **Wi-Fi Roam Owner-Owned Code (`bingattban/WiFiRoam`):** Owner-controlled source-available code, all rights reserved (`"license": "proprietary"` in `backend/composer.json`, `"private": true` in `frontend/package.json`). **Not an OSI open-source license**; no commercial use, modification, or redistribution of owner-owned code without explicit owner permission, subject to GitHub platform terms and third-party dependency licenses.
- **Third-Party Provenance:** All third-party runtime, container, and library licenses are independently tracked in [`docs/LICENSES.md`](LICENSES.md) and [`NOTICE`](../NOTICE); final owner-approved `LICENSE` and `NOTICE` are mandatory before publishing the qualifying release.
