# Wi-Fi Roam — Disposable Early FreeRADIUS Laboratory (Phase 06.8 & 07.9)

This directory is mounted read-only into the isolated development `freeradius` container (`/etc/raddb/wifi-roam:ro`) in `docker-compose.yml`.

## 1. Isolated Lab Topology & Ports (Zero Production Access)
- **Docker Network:** `wifi_roam_dev` (isolated local bridge; never connected to production networks or real partner routers).
- **Loopback-Only Host Bindings:**
  - FreeRADIUS Auth/Acct: `127.0.0.1:1812/udp`, `127.0.0.1:1813/udp`
  - Nginx / Laravel API: `127.0.0.1:8080`
  - MariaDB (`wifi_roam_dev`): `127.0.0.1:3306`
  - Valkey (optional cache/queue): `127.0.0.1:6379`
- **Synthetic NAS Client (`clients.conf`):** `dev_loopback_nas` (`127.0.0.1`) authenticated via environment variable `$ENV{RADIUS_DEV_NAS_SECRET}`. Never commit real production NAS shared secrets or partner VPN keys here.

## 2. Executable PoC & Optional MikroTik CHR Status
- **Verified Local PoC (Phase 07.9):** For the standalone executable FreeRADIUS 3.2.x + `rlm_rest` + MariaDB 10.11.19 proof-of-concept, see `infra/poc-radius-07-9/freeradius_conf/radiusd.conf` and `docs/POC_RADIUS_07_9_REPORT.md`.
- **Optional MikroTik CHR v6/v7 Lab:** Not assumed present or licensed in the default local/CI container environment. When an isolated CHR VM is available, attach it only to a private lab bridge; physical RouterOS v6/v7 hardware qualification remains explicitly gated to Phases `15` and `27–28`.

## 3. Initial Operational Contracts Boundary (Phases 06.8 -> 24–25)
- **Health Checks:** `GET /api/v1/health`, `/api/v1/health/live`, `/api/v1/health/ready` (secret-free readiness/liveness responses).
- **Backup & Recovery Contract (`OD-20261220` | `Q23`–`Q28`):** Local encrypted AES-256-CBC snapshots (default `6h`, cap `<= 20`) + optional Google Drive OAuth 2.0 (`drive.file`, free quota only, no password capture) + separate `<= 15m` MariaDB binlogs + owner-held off-VPS/off-GitHub recovery key (`docs/BACKUP_AND_RECOVERY.md`; `RPO <= 15m` / `RTO <= 60m` remain uncertified until Phase 24 disposable restore proof).
- **Scoped Updater Contract:** `/api/v1/admin/system/updates/*` (implemented and verified in Phase 25).

## 4. Disposable Cleanup & Qualification Boundary (Safety Addendum Ch. 53)
- **Disposable Reset:** Stop and wipe the disposable lab database volume with `docker compose --env-file backend/.env -f docker-compose.yml down -v` (never run `-v` against production `compose.yaml`).
- **Lab vs. Physical RouterOS Boundary:** Synthetic `radclient` / `dev_loopback_nas` testing validates FreeRADIUS <-> Laravel protocol contracts only and does **not** certify physical MikroTik RouterOS v6 or v7 hardware capability qualification.
