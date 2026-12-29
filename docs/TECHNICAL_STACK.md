# Wi-Fi Roam (تجوال واي فاي) — Pinned Technical Stack & Compatibility Matrix

**Phase:** 06 — Development Environment (Step 06.4)  
**Version:** 1.3.0 (lockfile reconciliation; image/runtime qualification not rerun)  
**Date:** 2026-12-23  
**Governing Invariants:** `A03`, `ADR-008` (`OD-20261220`), Safety Addendum Ch. 53

---

## 1. Approved Production OS Baseline

- **Production VPS OS Target:** **Ubuntu Server 24.04 LTS** (or another supported compatible LTS release selected during Phase 26 infrastructure preparation; see `infra/scripts/install-ubuntu.sh`).

---

## 2. Verified Pinned Backend Stack (`backend/composer.lock`)

| Component | Package / Runtime | Pinned Version (Verified) | License | Role |
| :--- | :--- | :--- | :--- | :--- |
| **PHP Runtime** | `php` (`php:8.2.37-fpm-bookworm`) | `8.2.37` (CLI/FPM NTS; `pdo_mysql`, `bcmath`, `intl`, `mbstring`, `zip`, `opcache`) | PHP-3.01 | Backend execution runtime |
| **Composer** | `composer` (`composer:2.8.5`) | `2.8.5` | MIT | Pinned PHP dependency manager in `Dockerfile` & `infra/docker/php/Dockerfile` |
| **Web Framework** | `laravel/framework` | `v12.77.0` | MIT | Modular monolith framework |
| **API Auth** | `laravel/sanctum` | `v4.5.0` | MIT | Token/SPA authentication |
| **REPL / CLI** | `laravel/tinker` | `v2.11.1` | MIT | Maintenance/diagnostic REPL |
| **Code Style** | `laravel/pint` | `v1.30.7` | MIT | Automated PSR-12 / Laravel style enforcement |
| **Static Analysis** | `larastan/larastan` + `phpstan/phpstan` | `v3.16.0` + `2.4.0` | MIT | Level 5 static type analysis |
| **Test Runner** | `phpunit/phpunit` | `11.5.58` | BSD-3-Clause | Unit & live-MariaDB feature tests |

---

## 3. Verified Pinned Frontend Stack (`frontend/package-lock.json`)

| Component | Package / Runtime | Pinned Version (Verified) | License | Role |
| :--- | :--- | :--- | :--- | :--- |
| **Node.js / npm** | `node` / `npm` (`node:22.24.0-alpine`) | `v22.24.0` / `10.9.9` (LTS) | MIT | Build & test toolchain (matched in CI, Nginx multi-stage build, and `.devcontainer`) |
| **UI Framework** | `vue` | `3.5.48` | MIT | Reactive Arabic RTL / English LTR SPA |
| **Language** | `typescript` + `vue-tsc` | `5.9.3` + `3.4.5` | Apache-2.0 / MIT | Strict type checking |
| **CSS Framework** | `tailwindcss` | `3.4.19` | MIT | Utility styling & RTL logical tokens |
| **Bundler** | `vite` | `6.4.6` | MIT | Production asset build |
| **Unit Tests** | `vitest` | `4.1.12` | MIT | Formatter & UI unit testing |
| **DOM / Browser test** | `happy-dom` / `playwright-core` | `21.0.4` / `1.66.1` | MIT / Apache-2.0 | DOM simulation and browser regression |
| **State & Routing** | `pinia` + `vue-router` | `4.1.1` + `4.6.5` | MIT | Client store & role-scoped SPA routing |
| **Charts & Icons** | `chart.js` + `lucide-vue-next` | `4.6.4` + `1.0.0` | MIT / ISC | Self-hosted dashboard charts & icons (zero CDN) |
| **Lint & Format** | `eslint` + `prettier` | `9.39.5` + `3.10.3` | MIT | Automated TypeScript/Vue linting & formatting |

---

## 4. Pinned Infrastructure & Container Images (`compose.yaml`, `docker-compose.yml`, `docker-compose.prod.yml`, `infra/docker/`)

Security-refresh candidate (2026-12-21): PHP `8.2.37` and Nginx `1.30.9` official images are version-pinned; build/scan qualification is pending on the new commit. Previous local binary evidence does not certify these images.

Zero `:latest` tags are permitted in container definitions. Root `Dockerfile` and `infra/docker/php/Dockerfile` are maintained in byte-for-byte parity.

| Service | Pinned Image Tag | Local Verified Binary / Scope | Role & Authoritative Boundary |
| :--- | :--- | :--- | :--- |
| **MariaDB** | `mariadb:10.11.19` | `10.11.19-MariaDB` (CI & Compose) | **Authoritative** InnoDB store for quotas, sessions, usage, ledger, statements, archives |
| **FreeRADIUS** | `freeradius/freeradius-server:3.2.6-alpine` | `3.2.1` (Phase 07.9 PoC) + `freeradius-utils` (`radclient`) | Standalone GPL-2.0 AAA daemon integrated over loopback `rlm_rest` (non-authoritative) |
| **PHP-FPM** | `php:8.2.37-fpm-bookworm` + `composer:2.8.5` | `PHP 8.2.36` (sandbox CLI) / `8.2.37` (image) | Application runtime with `pdo_mysql`, `bcmath`, `intl`, `mbstring`, `zip`, `opcache`, `freeradius-utils`, `chromium` |
| **Nginx & Frontend Builder** | `node:22.24.0-alpine` -> `nginx:1.30.9-alpine` | `node v22.24.0` (sandbox CLI) | Multi-stage SPA build, reverse proxy, TLS termination, security headers, rate limits |
| **Valkey (Redis-compatible)** | `valkey/valkey:8.0-alpine` | Container-only (optional) | Optional non-authoritative BSD-3-Clause queue/cache broker (replaces RSALv2/SSPLv1 Redis 7.4) |
| **Dev Container** | `mcr.microsoft.com/devcontainers/php:1-8.2-bookworm` + Node `22.24.0` | GitHub Codespaces / VS Code | Mobile-managed & browser-accessible dev container (`.devcontainer/devcontainer.json`) |

---

## 5. Clean-Environment Reproducibility & Qualification Boundary

1. **Backend:** Always install from lockfile using `composer install --no-interaction --prefer-dist` (never `composer update` in CI or production).
2. **Frontend:** Always install from lockfile using `npm ci` (never unpinned `npm install` in CI or production).
3. **Compatibility Precedence:** Newest upstream versions are not automatically compatible; any major/minor upgrade requires updating lockfiles, verifying Pint + Larastan + PHPUnit + `vue-tsc` + Vitest + `vite build`, and recording the update in `CHANGELOG.md`.
   Routine npm Dependabot **version** updates are limited to patch/minor releases; major frontend migrations require a coordinated lockfile/toolchain PR, especially Vue Router/Vite, TypeScript/typescript-eslint/vue-tsc, ESLint/Vue plugin and Node runtime types. Security updates and existing dependency audit gates remain active. See [Dependabot options reference](https://docs.github.com/en/code-security/reference/supply-chain-security/dependabot-options-reference#update-types-allow).
   Dependabot groups routine patch/minor version updates into one PR per package ecosystem (Composer, npm, GitHub Actions). Security updates remain separate and eligible; frontend major migrations remain coordinated and manually reviewed. All grouped changes require the full Core/Release candidate gates.
   **PHP 8.2 compatibility:** Composer resolves against the qualified PHP `8.2.37` production target (`config.platform.php`); actual runtime requirements are verified by `composer check-platform-reqs` in the existing CI install steps. Pint remains locked at `v1.30.7` with the `~1.30.7` patch-series constraint. PR #97 failed both pipelines because Pint `v1.33.0` requires PHP `^8.3.0`. Dependabot ignores only routine Pint minor/major version updates, not security updates; compatible patch candidates remain eligible for the Composer group. A security fix requiring a newer PHP/Pint series needs a separate compatibility review, not suppression or a platform-check bypass. See [Composer platform config](https://getcomposer.org/doc/06-config.md#platform) and the [Dependabot options reference](https://docs.github.com/en/code-security/reference/supply-chain-security/dependabot-options-reference#ignore).
4. **Qualification Boundary (Safety Addendum Ch. 53):** Pinning software versions, lockfiles, and isolated container definitions establishes a reproducible development/CI baseline only. It does **not** certify container security scans or RouterOS v6/v7 physical hardware capability qualification, which require independent execution in authorized Docker/CI and physical RouterOS environments.

---

## 6. Licensing & Provenance Governance (`ADR-008` / `Q01`–`Q03`)

- **Wi-Fi Roam Owner-Owned Code (`bingattban/WiFiRoam`):** Owner-controlled source-available code, all rights reserved (`"license": "proprietary"` in `backend/composer.json`, `"private": true` in `frontend/package.json`). **Not an OSI open-source license**; no commercial use, modification, or redistribution of owner-owned code without explicit owner permission, subject to GitHub platform terms and third-party dependency licenses.
- **Third-Party Provenance:** All third-party runtime, container, and library licenses are independently tracked in [`docs/LICENSES.md`](LICENSES.md) and [`NOTICE`](../NOTICE); final owner-approved `LICENSE` and `NOTICE` are mandatory before publishing the qualifying release.
