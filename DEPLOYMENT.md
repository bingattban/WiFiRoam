# Wi-Fi Roam | تجوال واي فاي — Deployment Guide (`DEPLOYMENT.md`)

This document defines the canonical production deployment structure for **Wi-Fi Roam | تجوال واي فاي** (Step 25.6).

## 1. Canonical Root Deployment Layout

| File | Purpose | Backing Implementation |
| --- | --- | --- |
| `compose.yaml` | Production service orchestration (`app`, `nginx`, `mariadb`, `valkey`, `worker`, `scheduler`) | Aligned with `docker-compose.prod.yml` |
| `Dockerfile` | Multi-stage hardened PHP-FPM `8.2.27-bookworm` backend image (non-root `www-data`, OPcache) | Aligned with `infra/docker/php/Dockerfile` (`infra/docker/nginx/Dockerfile` builds Vue 3 SPA + Nginx `1.27.3-alpine`) |
| `.env.example` | Configuration template without live secrets | Validated by `infra/scripts/validate-env.sh` |
| `./install.sh` | Idempotent Linux host installation entry point | `infra/scripts/install-ubuntu.sh` |
| `./update.sh` | Versioned update coordinator (flock lock, SHA-256 check, encrypted backup gate, healthcheck) | `infra/scripts/update-platform.sh` |
| `./backup.sh` | AES-256-CBC encrypted MariaDB backup with SHA-256 verification and off-server sync | `infra/scripts/backup-mariadb.sh` |
| `./restore.sh` | Verified encrypted MariaDB restoration | `infra/scripts/restore-mariadb.sh` |
| `./rollback.sh` | Safe rollback/recovery coordinator (`image` vs `schema-recovery`) | `infra/scripts/rollback-platform.sh` |
| `./healthcheck.sh` | Non-destructive service health diagnostics (`/api/v1/health/live`, `/api/v1/health/ready`, or `--local-lab`) | `infra/scripts/healthcheck.sh` |

## 2. Network & Service Isolation

- **Database & Cache**: MariaDB `10.11.19` and Valkey `8.0-alpine` (BSD-3-Clause) run on `wifi_roam_internal` (`internal: true`) and are never exposed on public interfaces.
- **Internal RADIUS Gateway (`/api/internal/*`)**: Restricted by Nginx to private/loopback networks and protected by `X-Radius-Internal-Token`.
- **Monitoring Stack**: Optional loopback-only stack in `infra/monitoring/docker-compose.monitoring.yml` (Uptime Kuma + Prometheus). See `docs/MONITORING_ARCHITECTURE.md`.
- **TLS & Reverse Proxy**: Terminate HTTPS at the host reverse proxy or ingress fronting Nginx; never expose plaintext HTTP credentials on public networks.

## 3. Verification Commands

```bash
./install.sh --dry-run
./healthcheck.sh --local-lab
# On live production VPS:
./healthcheck.sh --url http://127.0.0.1:8080
```
