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
- Roadmap reference: Phase 00, Step 00.1 (merged via PR #1, `37766c10fbe0fd025273cb3e9fcbc3089bb5c493`); requirement A02.
- Naming note: The original roadmap template referenced the slug `wifi-roam`; the existing GitHub repository owned by `bingattban` is `WiFiRoam` and was inspected and reused rather than replaced.

## Governing References

All engineering work is bound by the owner-approved v2.3 / EN v1.4 governance baseline stored under `docs/governance/` (superseded v2.0 / AR v1.0 documents are archived under `docs/governance/historical/`):

1. [Approved Owner Decisions EN v1.2](docs/governance/Wi-Fi-Roam-Approved-Owner-Decisions-EN-v1.2.txt) (`OD-20261220`, `OD-20261220-HOTSPOT`)
2. [HotSpot Page Management Specification EN v1.1](docs/governance/Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt) (`LP-01`–`LP-07`)
3. [Mandatory AI Development Rules v2.3](docs/governance/Wi-Fi-Roam-Mandatory-AI-Development-Rules-v2.3.txt) (Rules 01–38, Appendices A–D, C01–C47)
4. [Technical Specification v2.3](docs/governance/Wi-Fi-Roam-Technical-Specification-v2.3.txt) (A01–A46, including corrected A13)
5. [Master Development Roadmap v2.3](docs/governance/Wi-Fi-Roam-Master-Development-Roadmap-v2.3.txt) (Phases 00–29, 91 parts, 275 steps, B01–B35)
6. [Detailed Implementation Guide EN v1.4](docs/governance/Wi-Fi-Roam-Detailed-Implementation-Guide-EN-v1.4.txt) (Explanatory companion; subordinate to the governing documents)

## Project Documentation Map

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
- [docs/openapi.yaml](docs/openapi.yaml) — OpenAPI 3.1 endpoint specification (136 operations, 100% parity with Laravel)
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
All commands below are validated against the pinned lockfiles (`backend/composer.lock`, `frontend/package-lock.json`) with zero hidden local files and zero real customer data:

```bash
# 1. Checkout & pinned dependencies
git clone https://github.com/bingattban/WiFiRoam.git && cd WiFiRoam
(cd backend && composer install --no-interaction --prefer-dist)
(cd frontend && npm ci)

# 2. Secret-free environment initialization (Step 06.5)
cp .env.example .env
cp backend/.env.example backend/.env
(cd backend && php artisan key:generate)

# 3. Frontend type-check & production asset build (Step 06.2)
(cd frontend && npm run typecheck && npm run build)

# 4. Boot isolated local services on 127.0.0.1 only (Step 06.3)
docker compose up -d --build

# 5. Run incremental migrations & production-safe non-commercial seeds (Step 05.8)
(cd backend && php artisan migrate --force && php artisan db:seed --force)

# 6. Verify health & synthetic test suites (zero production data)
curl -fsS http://127.0.0.1:8080/api/v1/health
(cd backend && ./vendor/bin/phpunit)
(cd frontend && npm test)

# 7. Stop isolated services (preserves mariadb_dev_data; add -v only to wipe disposable dev DB)
docker compose down
```

- **Detailed Guides:** See [INSTALL.md](INSTALL.md), [docs/TECHNICAL_STACK.md](docs/TECHNICAL_STACK.md), and [infra/freeradius/README.md](infra/freeradius/README.md).
- **Mobile-Managed Workflow (`Step 06.6`):**
  - **GitHub.dev:** Browser-based code/doc review and lightweight edits from mobile/tablet (**does not execute** PHP, MariaDB, or Docker services).
  - **GitHub Codespaces / Dev Containers (`.devcontainer/devcontainer.json`) & GitHub Actions:** Full Linux terminal, lockfile install, and automated CI verification without purchasing a paid VPS (do not consume paid Codespaces hours without explicit owner approval).

## Current Status

Core software implementation across **Phases 00–25** is verified locally against live MariaDB 10.11.19, PHPStan, Pint, Vitest, ESLint, Prettier, `vue-tsc`, Vite build, and encrypted backup drills, and local preparation artifacts for **Phases 26–29** are ready under `docs/phases-26-29/` and `infra/cloud/`. Remote GitHub push/CI, final `LICENSE`/`NOTICE` sign-off (`ADR-008`), commercial tariffs/commissions (`ADR-009`/`ADR-010`), live Google Drive OAuth credentials (`ADR-013`), VPS/TLS provisioning, and physical MikroTik RouterOS v6/v7 qualification remain pending owner action. See [PROJECT_STATUS.md](PROJECT_STATUS.md) for verified evidence and exact blockers.
