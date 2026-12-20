# Phase 26 (Part 2): Cloud Server Provisioning & OS Security Hardening

> **Status**: `PREPARED_LOCALLY_GATED` — Hardening runbook and `infra/cloud/vps-preflight-check.sh` are ready for execution on the target Ubuntu 24.04 LTS VPS once provisioned by the owner.

## 1. Base OS & Access Hardening (Steps 26.6–26.7)
- Target OS: **Ubuntu 24.04 LTS** (minimal server image).
- Create non-root operations user (`deploy`) with SSH Ed25519 key authentication only.
- Disable SSH `PasswordAuthentication` and `PermitRootLogin` (`/etc/ssh/sshd_config.d/99-wifi-roam-hardening.conf`).
- Enable `unattended-upgrades` for security patches and `chrony`/`systemd-timesyncd` (UTC system clock; `Asia/Aden` accounting timezone in application config).

## 2. Firewall & Network Exposure Policy (Step 26.8)
Enforce default-deny inbound firewall (`ufw` / `nftables`):
- **Allow Public**: `TCP/80` (ACME/HTTPS redirect), `TCP/443` (HTTPS TLS 1.3), `UDP/51820` (WireGuard v7 routers), `UDP/500,4500` (IKEv2 v6 routers), `TCP/<custom-ssh>` (restricted admin IP if static).
- **Allow Tunnel Interface ONLY (`wg0` / `ipsec0`)**: `UDP/1812` (RADIUS Auth), `UDP/1813` (RADIUS Acct).
- **Loopback ONLY (`127.0.0.1`)**: MariaDB (`3306`), Redis (`6379`), PHP-FPM, Laravel internal `rlm_rest` webhook, Prometheus metrics scrape.
- **Fail2ban**: Protect SSH and Nginx rate-limited auth endpoints.

## 3. MariaDB, FreeRADIUS & Backup Key Preparation (Steps 26.9–26.10)
- Configure MariaDB 10.11+ with `log_bin=ON`, `binlog_format=ROW`, `expire_logs_days=7`, `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1` (required for ADR-013 RPO <= 15m).
- Store backup encryption key outside the database and outside Google Drive (`/etc/wifi-roam/backup.key`, `chmod 0400 root:root`, with offline owner vault copy).
- Execute `sudo bash infra/cloud/vps-preflight-check.sh` before Phase 27 deployment.
