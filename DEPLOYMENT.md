# Wi-Fi Roam | تجوال واي فاي — Deployment Guide (`DEPLOYMENT.md`)

This document defines the canonical production deployment structure for **Wi-Fi Roam | تجوال واي فاي** (Step 25.6).

## 1. Canonical Root Deployment Layout

| File | Purpose | Backing Implementation |
| --- | --- | --- |
| `compose.yaml` | Production service orchestration (`app`, `nginx`, `mariadb`, `valkey`, `worker`, `queue-reports`, `scheduler`, `freeradius`) | Aligned with `docker-compose.prod.yml` |
| `Dockerfile` | Multi-stage hardened PHP-FPM `8.2.27-bookworm` backend image (non-root `www-data`, OPcache) | Aligned with `infra/docker/php/Dockerfile` (`infra/docker/nginx/Dockerfile` builds Vue 3 SPA + Nginx `1.27.3-alpine`) |
| `.env.example` | Configuration template without live secrets | Validated by `infra/scripts/validate-env.sh` |
| `./install.sh` | Idempotent Linux host installation entry point | `infra/scripts/install-ubuntu.sh` |
| `./update.sh` | Signed staging (default); explicit `--host-execute --config FILE` processes the approved host queue | `infra/scripts/update-platform.sh`, `infra/scripts/host-updater.py` |
| `./backup.sh` | AES-256-CBC encrypted MariaDB backup with SHA-256 verification and off-server sync | `infra/scripts/backup-mariadb.sh` |
| `./restore.sh` | Authenticated isolated PITR only; no direct snapshot overwrite | `infra/scripts/restore-mariadb-pitr.sh` |
| `./rollback.sh` | Process authorized queue or read-only recovery status; no direct rollback or live schema restore | `infra/scripts/host-updater.py` |
| `./healthcheck.sh` | Non-destructive service health diagnostics (`/api/v1/health/live`, `/api/v1/health/ready`, or `--local-lab`) | `infra/scripts/healthcheck.sh` |

## 2. Network & Service Isolation

- **Database & Cache**: MariaDB `10.11.19` and Valkey `8.0-alpine` (BSD-3-Clause) run on `wifi_roam_internal` (`internal: true`) and are never exposed on public interfaces.
- **Internal RADIUS Gateway (`/api/internal/*`)**: Restricted by Nginx to private/loopback networks and protected by `X-Radius-Internal-Token`.
- **Monitoring Stack**: Optional loopback-only stack in `infra/monitoring/docker-compose.monitoring.yml` (Uptime Kuma + Prometheus). See `docs/MONITORING_ARCHITECTURE.md`.
- **TLS & Reverse Proxy**: Terminate HTTPS at the host reverse proxy or ingress fronting Nginx; never expose plaintext HTTP credentials on public networks.

## 3. Operator entry points

- Run only a verified release on a separately authorized host. No production operation is authorized by this guide.
- `backup.sh` operates on an explicitly configured reachable MariaDB source, with independent encryption key and protected credentials. For the normal Compose installation use the administration backup service; do not publish the private DB port to run a host backup.
- `update.sh --host-execute --config /absolute/private/updater.json` and `rollback.sh --process-approved-queue --config /absolute/private/updater.json` use the same enrolled executor, which claims only an already authorized application request. Either may process an update or compatible image rollback, and an empty queue does not mean an update occurred. Read actual run status in the panel.
- Use `rollback.sh --recovery-status --config /absolute/private/updater.json` for protected read-only recovery state. Never use the old direct rollback mode.
- `restore.sh --isolated-pitr SNAPSHOT ARCHIVE_DIR NEXT_ACTIVE MANIFEST EXPECTED_SHA256` delegates to the authenticated fresh isolated target runner. Follow [RECOVERY.md](RECOVERY.md) and [Operations Runbook](docs/OPERATIONS_RUNBOOK.md) for required independent evidence and target settings. It never authorizes live cutover.

## 4. Verification Commands

```bash
./install.sh --dry-run
# With authorized disposable lab DB credentials only:
./healthcheck.sh --local-lab
# Against the verified local Compose installation:
./healthcheck.sh --url http://127.0.0.1:8080
```
