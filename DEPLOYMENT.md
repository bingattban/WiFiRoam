# Wi-Fi Roam | تجوال واي فاي — Deployment Guide (`DEPLOYMENT.md`)

This document defines the canonical production deployment structure for **Wi-Fi Roam | تجوال واي فاي** (Step 25.6).

## 1. Canonical Root Deployment Layout

| File | Purpose | Backing Implementation |
| --- | --- | --- |
| `compose.yaml` | Production service orchestration (`app`, `nginx`, `mariadb`, `worker`, `queue-reports`, `scheduler`, `freeradius`; optional `valkey`) | Aligned with `docker-compose.prod.yml` |
| `Dockerfile` | Multi-stage hardened PHP-FPM backend image (non-root `www-data`, OPcache; exact pin in Dockerfile) | Aligned with `infra/docker/php/Dockerfile` (`infra/docker/nginx/Dockerfile` builds Vue 3 SPA + pinned Nginx) |
| `.env.example` | Configuration template without live secrets | Validated by `infra/scripts/validate-env.sh` |
| `./install.sh` | Idempotent Linux host installation entry point | `infra/scripts/install-ubuntu.sh` |
| `./update.sh` | Owner-signed artifact verification and private staging only; execution via separately enrolled host | `infra/scripts/update-platform.sh` |
| `./backup.sh` | AES-256-CBC encrypted MariaDB backup with SHA-256 verification and off-server sync | `infra/scripts/backup-mariadb.sh` |
| `./restore.sh` | Authenticated snapshot restoration to a new database only; never overlays an existing database | `infra/scripts/restore-mariadb.sh` |
| `./rollback.sh` | Fail-closed legacy CLI; qualified compatible image rollback via restricted panel and enrolled host, isolated schema repair per RECOVERY.md | `infra/scripts/rollback-platform.sh` |
| `./healthcheck.sh` | Non-destructive service health diagnostics (`/api/v1/health/live`, `/api/v1/health/ready`, or `--local-lab`) | `infra/scripts/healthcheck.sh` |

## 2. Network & Service Isolation

- **Database & Cache**: MariaDB `10.11.19` and Valkey `8.0-alpine` (BSD-3-Clause) run on `wifi_roam_internal` (`internal: true`) and are never exposed on public interfaces.
- **Internal RADIUS Gateway (`/api/internal/*`)**: Restricted by Nginx to private/loopback networks and protected by `X-Radius-Internal-Token`.
- **Monitoring Stack**: Optional loopback-only stack in `infra/monitoring/docker-compose.monitoring.yml` (Uptime Kuma + Prometheus). See `docs/MONITORING_ARCHITECTURE.md`.
- **TLS & Reverse Proxy**: Terminate HTTPS at the host reverse proxy or ingress fronting Nginx; never expose plaintext HTTP credentials on public networks.

## 3. Safe entry points and verification

```bash
./install.sh --dry-run
./healthcheck.sh --local-lab
# On the authorized isolated installation:
./healthcheck.sh --url http://127.0.0.1:8080
```

The root `restore.sh` enforces new-database creation; it is not the PITR or production cutover procedure. Use the documented authenticated replay runner and independent recovery key for schema repair. Do not run the legacy `rollback.sh` to change live state. Backup/restore CLI parameters and credentials are supplied through protected operator environment, not command-line secrets. The host backup script requires an actual reachable authorized MariaDB endpoint; the standard Compose database is intentionally unpublished. For normal Compose operation use the restricted administration backup service and host updater as documented in [UPGRADE.md](UPGRADE.md) and [RECOVERY.md](RECOVERY.md).

The local health diagnostic requires both PHP and an authenticated query to the specified database; absence of the client or invalid credentials fails. The HTTP diagnostic checks live and ready endpoints and is not provider or recovery certification.
