# Phase 27: Live Server Deployment, FreeRADIUS Activation & MikroTik Device Integration

> **Status**: `PREPARED_LOCALLY_GATED` — All scripts (`infra/scripts/install-ubuntu.sh`, `backup-mariadb.sh`, `ship-mariadb-binlogs.sh`, `infra/network/` RouterOS v6/v7 templates, `hotspot/v1/wifi-roam-login.html`) are implemented and syntax/template-verified locally. Live VPS execution and physical MikroTik RouterOS v6/v7 hardware qualification remain gated on external infrastructure.

## 1. Central Platform Deployment Sequence (Steps 27.1–27.4)
1. Validate environment variables with `bash infra/scripts/validate-env.sh`.
2. Run idempotent installer `sudo bash infra/scripts/install-ubuntu.sh`.
3. Run `php artisan migrate --force` and verify `/api/v1/health/ready` returns `200 OK`.
4. Verify FreeRADIUS 3.2.11 (`freeradius -CX`) loads `rlm_sql` and `rlm_rest` with `X-Radius-Internal-Token` and `Acct-Interim-Interval = 300`.
5. Configure systemd timers:
   - `backup-mariadb.sh` every **6 hours** (4/day, max 20 verified copies, ADR-013).
   - `ship-mariadb-binlogs.sh` every **<= 15 minutes** (RPO <= 15m, excluded from 20 full-snapshot cap).
6. Connect optional Google Drive backup destination via Admin Panel → **Backup & Recovery** → OAuth 2.0 (`drive.file` scope).

## 2. MikroTik RouterOS v7 & v6 Onboarding (Steps 27.5–27.9)
- **RouterOS v7 (WireGuard)**: Generate per-router connector script via `GET /api/v1/admin/routers/{routerId}/connector-script`, verify WireGuard handshake, test RADIUS `Access-Request` + `Accounting-Start/Interim(300s)/Stop` + RFC 5176 `Disconnect-Request` (`UDP/3799`).
- **RouterOS v6 (IKEv2)**: Apply `infra/network/routeros-v6/` template, verify IPsec tunnel establishment, RADIUS accounting, and CoA Disconnect-ACK.
- **HotSpot Login Page Management (LP-01..LP-07)**:
  1. Qualify target HotSpot profile (`POST /api/v1/admin/login-pages/profiles/qualify`) — automatically captures immutable encrypted `ORIGINAL_BASELINE` backup.
  2. Preview diff (`POST /api/v1/admin/login-pages/profiles/{profileId}/preview`) confirming local login form preservation and zero external CDN/JS.
  3. Deploy to single canary router first, verify observed release tag + return link to `login.html`, then roll out to remaining qualified profiles.
  4. Verify `RESTORE_PREVIOUS` and `RESTORE_ORIGINAL` recover byte-identical original router files.
