# Wi-Fi Roam | تجوال واي فاي

Wi-Fi Roam is a centralized multi-tenant Wi-Fi roaming platform for unified Internet vouchers, usage accounting and financial settlement across participating independent MikroTik hotspot networks. Customer Internet traffic remains local to each network.

## Repository identity

- English name: Wi-Fi Roam
- Arabic name: تجوال واي فاي
- Technical project slug: `wifi-roam`
- Owner: `bingattban`
- Public repository: https://github.com/bingattban/WiFiRoam
- Default branch: `main`
- License status: Draft Owner-Controlled Source-Available (`All Rights Reserved`, NOT MIT) per `ADR-008` — see [LICENSE](LICENSE) and [NOTICE](NOTICE) (pending owner legal sign-off before qualifying release publication).
- Roadmap reference: Phase 00, Step 00.1; requirement A02. Current reachable Git history starts at `3643cdb1e3ff73407197f841b042371703d14dc4` (Reset repository, 2026-12-29). Layered v3 was imported via [PR #81](https://github.com/bingattban/WiFiRoam/pull/81), merged as `e29fa18eff0e749253c48a3ebcf69d7d4a7d8897`. The older archive's PR #1/bootstrap claim is not supported by the current repository history. See [current repository verification](PROJECT_STATUS.md#phase-00-live-repository-reconciliation-2026-12-29).
- Naming note: The original roadmap template referenced the slug `wifi-roam`; the existing GitHub repository owned by `bingattban` is `WiFiRoam` and was inspected and reused rather than replaced.

## Governing References

See [the layered architecture audit](docs/architecture/REORGANIZATION.md) for the current source organization and verification limits.

All engineering work is bound by the latest owner decisions and the owner-approved v2.3 / EN v1.4 governance baseline stored under `docs/governance/` (superseded v2.0 / AR v1.0 documents are archived under `docs/governance/historical/`):

- [OD-20261227-IDENTITY-MIGRATION.md](docs/governance/OD-20261227-IDENTITY-MIGRATION.md) — latest identity and recovery decision.
- [OD-20261225-CUSTOMER-ACCESS.md](docs/governance/OD-20261225-CUSTOMER-ACCESS.md) — customer access supersession; agent restrictions remain.
- Latest Owner Decision: [OD-20261221-STOCK-FUNDING.md](docs/governance/OD-20261221-STOCK-FUNDING.md) — Administrative funded stock approval without a sale (2026-12-21)
- Latest Owner Decision: [OD-20261221-RELEASE-ACCESS.md](docs/governance/OD-20261221-RELEASE-ACCESS.md) — Release access boundaries superseding prior agent/customer portal availability (2026-12-21)
1. [Approved Owner Decisions EN v1.2](docs/governance/Wi-Fi-Roam-Approved-Owner-Decisions-EN-v1.2.txt) (`OD-20261220`, `OD-20261220-HOTSPOT`)
2. [HotSpot Page Management Specification EN v1.1](docs/governance/Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt) (`LP-01`–`LP-07`)
3. [Mandatory AI Development Rules v2.3](docs/governance/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.3.txt) (Rules 01–38, Appendices A–D, C01–C47)
4. [Technical Specification v2.3](docs/governance/Wi-Fi-Roam-Technical-Specification-v2.3.txt) (A01–A46, including corrected A13)
5. [Master Development Roadmap v2.3](docs/governance/Wi-Fi-Roam-Master-Development-Roadmap-v2.3.txt) (Phases 00–29, 91 parts, 275 steps, B01–B35)
6. [Detailed Implementation Guide EN v1.4](docs/governance/Wi-Fi-Roam-Detailed-Implementation-Guide-EN-v1.4.txt) (Explanatory companion; subordinate to the governing documents)

## Project Documentation Map

- [Stitch code-only integration](docs/stitch-source/INTEGRATION_REPORT.md) — live changes, source-only screen inventory, runtime mapping and test limitations.

- [Local v4.0 audit report](docs/V4_LOCAL_AUDIT_REPORT.md) — current remediation and qualification status
- [275-step structural reconciliation](docs/V4_STEP_COVERAGE.tsv) — source inspection mapping (not individual functional certification)

- [PROJECT_STATUS.md](PROJECT_STATUS.md) — Canonical progress, authorization boundaries, evidence, and blockers
- [AGENTS.md](AGENTS.md) — Mandatory workflow and governance instructions for AI coding agents
- [docs/AGENT_ACCESS.md](docs/AGENT_ACCESS.md) — Step 00.3 agent access mechanism, verified capabilities, and blockers
- [ROADMAP.md](ROADMAP.md) — 30-phase overview and milestone index
- [CHANGELOG.md](CHANGELOG.md) — Chronological history of verified changes
- [CONTRIBUTING.md](CONTRIBUTING.md) — Branching, commit conventions, and review rules
- [SECURITY.md](SECURITY.md) — Public/private separation, secret hygiene, and vulnerability reporting
- [LICENSE](LICENSE) & [NOTICE](NOTICE) — Draft owner-controlled source-available license and attribution notice (`ADR-008`)
- [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) — Functional and non-functional requirements (`REQ-*`)
- [docs/TRACEABILITY_MATRIX.md](docs/TRACEABILITY_MATRIX.md) — Full A01–A46 and 275-step canonical traceability
- [docs/REFERENCE_ANALYSIS.md](docs/REFERENCE_ANALYSIS.md) — Open-source reference evaluation and boundaries
- [docs/LICENSES.md](docs/LICENSES.md) — Third-party provenance and license compatibility review
- [docs/BUSINESS_RULES.md](docs/BUSINESS_RULES.md) — Voucher, quota, roaming, accounting, billing, and settlement rules
- [docs/DECISIONS.md](docs/DECISIONS.md) — Architecture and business decision register (ADRs)
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — Modular monolith architecture, layers, transactions, and threat model
- [docs/MODULES.md](docs/MODULES.md) — Logical module boundaries and data ownership
- [docs/RADIUS.md](docs/RADIUS.md) — FreeRADIUS protocol integration and Phase 07.9 PoC specification
- [docs/MIKROTIK.md](docs/MIKROTIK.md) — RouterOS v6/v7 transport, local coexistence, and rollback design
- [docs/API.md](docs/API.md) — Internal domain contracts and REST API conventions
- [docs/openapi.yaml](docs/openapi.yaml) — OpenAPI 3.1 endpoint specification (219 paths, 239 explicit operations; static route parity)
- [docs/SECURITY.md](docs/SECURITY.md) — RBAC, tenant isolation, MFA, and credential handling
- [docs/DATABASE.md](docs/DATABASE.md) — Logical ERD, types, constraints, and Phase 03 invariant checks
- [docs/MIGRATION_PLAN.md](docs/MIGRATION_PLAN.md) — Incremental Laravel migration and seeding schedule
- [docs/COMPATIBILITY_MATRIX.md](docs/COMPATIBILITY_MATRIX.md) — Pinned runtime & dependency versions
- [docs/POC_RADIUS_07_9_REPORT.md](docs/POC_RADIUS_07_9_REPORT.md) — Live FreeRADIUS 3.2.1 + MariaDB 10.11.19 PoC report
- [docs/SECURITY_REVIEW_REPORT.md](docs/SECURITY_REVIEW_REPORT.md) — Phase 23 security & hardening review
- [docs/BACKUP_AND_RECOVERY.md](docs/BACKUP_AND_RECOVERY.md) — Phase 24 MariaDB backup, binlog shipping & Google Drive OAuth runbook
- [docs/DEPLOYMENT_AND_PUSH_GUIDE.md](docs/DEPLOYMENT_AND_PUSH_GUIDE.md) — Phase 25 GitHub push & VPS deployment guide
- [INSTALL.md](INSTALL.md), [DEPLOYMENT.md](DEPLOYMENT.md), [UPGRADE.md](UPGRADE.md), [RECOVERY.md](RECOVERY.md) — Phase 25 installation, deployment, upgrade, and recovery guides
- [docs/OPERATIONS_RUNBOOK.md](docs/OPERATIONS_RUNBOOK.md) & [docs/MONITORING_ARCHITECTURE.md](docs/MONITORING_ARCHITECTURE.md) — Phase 24 monitoring, alerting, and operations runbook
- [docs/SECURE_NETWORK_TEMPLATES.md](docs/SECURE_NETWORK_TEMPLATES.md) — Step 25.7 placeholder-only TLS, nftables, WireGuard (v7), and IKEv2 (v6) templates
- [docs/PHASE23_REVIEW_REPORT.md](docs/PHASE23_REVIEW_REPORT.md), [docs/PHASE24_VERIFICATION_REPORT.md](docs/PHASE24_VERIFICATION_REPORT.md), [docs/PHASE25_UPGRADE_QUALIFICATION_REPORT.md](docs/PHASE25_UPGRADE_QUALIFICATION_REPORT.md) — Group F verification reports
- [docs/PHASE25_RELEASE_EVIDENCE.md](docs/PHASE25_RELEASE_EVIDENCE.md) & [docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json](docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json) — Historical Alpha `v1.0.0-alpha.1` release evidence & manifest
- [docs/phases-26-29/](docs/phases-26-29/PHASE26_CAPACITY_AND_HOSTING.md) — Locally prepared Phase 26–29 capacity, cloud hardening, device deployment, field pilot, and production release runbooks (externally gated)

## Reproducible Local & Mobile-Managed Development (Phase 06: Steps 06.5–06.8)

### Clean-Checkout Reproducible Bootstrap Path (`Step 06.7`)
All commands below target the pinned lockfiles (`backend/composer.lock`, `frontend/package-lock.json`) on Ubuntu 22.04/24.04 LTS (or Dev Container: PHP `8.2`, Composer `2.8.5`, Node `22.24.0`, Docker Compose v2) with zero hidden local files and zero real customer data.

> **Important Compose Precedence Note:** This repository contains both `compose.yaml` (production stack) and `docker-compose.yml` (isolated local development stack). Because Docker Compose v2 prefers `compose.yaml` by default, **always pass `-f docker-compose.yml`** for local development so you never invoke production container definitions by mistake.

```bash
# 1. Clean checkout & pinned dependency install (Step 06.4 / 06.1 / 06.2)
git clone https://github.com/bingattban/WiFiRoam.git && cd WiFiRoam
(cd backend && composer install --no-interaction --prefer-dist)
(cd frontend && npm ci)

# 2. Isolated local dev environment initialization (Step 06.5 — never copy production .env.example for local dev)
cp backend/.env.example backend/.env
chmod 0600 backend/.env
# Set a synthetic local-only DB_PASSWORD matching docker-compose.yml (DB_DATABASE=wifi_roam_dev, DB_USERNAME=wifi_roam)
sed -i 's/^DB_PASSWORD=$/DB_PASSWORD=change_me_local_only/' backend/.env
(cd backend && php artisan key:generate)

# 3. Frontend type-check & static asset build (required before mounting ./frontend/dist into dev Nginx)
(cd frontend && npm run typecheck && npm run build)

# 4. Boot isolated local services on 127.0.0.1 only (Step 06.3)
docker compose --env-file backend/.env -f docker-compose.yml up -d --build

# 5. Run incremental migrations & production-safe non-commercial seeds (Step 05.8)
docker compose --env-file backend/.env -f docker-compose.yml exec app php artisan migrate --force
docker compose --env-file backend/.env -f docker-compose.yml exec app php artisan db:seed --force

# 6. Verify health & synthetic test suites (zero production data)
curl -fsS http://127.0.0.1:8080/api/v1/health
(cd backend && ./vendor/bin/phpunit)
(cd frontend && npm test)

# 7. Stop isolated services (preserves mariadb_dev_data; add -v only to wipe disposable dev DB)
docker compose --env-file backend/.env -f docker-compose.yml down
```

**Common Failure Diagnosis:**
- **Compose asks for `/etc/wifi-roam/mariadb.env` or `RADIUS_REST_INTERNAL_TOKEN`:** You omitted `-f docker-compose.yml`, causing Docker Compose v2 to load production `compose.yaml`.
- **Nginx returns 403/404 on `/`:** Run `(cd frontend && npm run build)` first so `./frontend/dist` is populated before starting `nginx` (or run `npm run dev` on port `5173`, which proxies `/api` to `http://127.0.0.1:8080`).
- **Port conflict (`3306`, `6379`, `8080`, `1812/udp`, `1813/udp`):** Stop any conflicting host service before booting the isolated Compose stack.
- **Health endpoint returns `503` (`degraded`):** Verify `mariadb` is healthy (`docker compose -f docker-compose.yml ps`) and `DB_PASSWORD` in `backend/.env` matches the MariaDB container password.

- **Detailed Guides:** See [INSTALL.md](INSTALL.md), [docs/TECHNICAL_STACK.md](docs/TECHNICAL_STACK.md), and [infra/freeradius/README.md](infra/freeradius/README.md).
- **Mobile-Managed Workflow (`Step 06.6`):**
  - **GitHub.dev:** Browser-based code/doc review and lightweight edits from mobile/tablet (**does not execute** PHP, MariaDB, or Docker services).
  - **GitHub Codespaces / Dev Containers (`.devcontainer/devcontainer.json`) & GitHub Actions (`workflow_dispatch`):** Full Linux terminal, lockfile install, and automated CI verification without purchasing a paid VPS (do not consume paid Codespaces hours without explicit owner approval).

## Current Status

Core software implementation across **Phases 00–25** is verified locally against live MariaDB 10.11.19, PHPStan, Pint, Vitest, ESLint, Prettier, `vue-tsc`, Vite build, and encrypted backup drills, and local preparation artifacts for **Phases 26–29** are ready under `docs/phases-26-29/` and `infra/cloud/`. The restored development main has successful GitHub Core and Release runs; new candidates require independent checks. See the [pilot readiness audit](docs/architecture/PILOT-READINESS-AUDIT-2026-12-30.md) for remaining software and operational gates. Final `LICENSE`/`NOTICE` sign-off (`ADR-008`), approved trial tariffs/commissions (`ADR-009`/`ADR-010`), live Google Drive OAuth and recovery (`ADR-013`), VPS/TLS provisioning, and physical MikroTik RouterOS v6/v7 qualification remain pending. Passing CI does not authorize a pilot or production release. See [PROJECT_STATUS.md](PROJECT_STATUS.md) for verified evidence and exact blockers.
