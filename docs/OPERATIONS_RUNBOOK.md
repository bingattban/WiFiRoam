# Wi-Fi Roam | تجوال واي فاي — Operational Troubleshooting & Disaster Recovery Runbook (Phase 24.9)

**Roadmap Coverage**: Steps `24.8`, `24.9`, `24.10` (`A38`, `A39`, `A40`)  
**Updated**: `2026-12-19`  
**Security Rule**: This runbook contains **zero** real passwords, keys, tokens, or production IPs.

---

## 1. Outage Triage & Locating the Failed Service

Follow this top-down sequence to isolate faults quickly:

1. **Check Process Liveness**:
   ```bash
   curl -sS http://127.0.0.1:8080/api/v1/health/live
   ```
   - Failure -> Inspect Nginx (`systemctl status nginx`) and PHP-FPM (`systemctl status php8.2-fpm`).
2. **Check Readiness (MariaDB + Storage)**:
   ```bash
   curl -sS -w "\nHTTP %{http_code}\n" http://127.0.0.1:8080/api/v1/health/ready
   ```
   - `503 degraded` -> Inspect MariaDB (`systemctl status mariadb`, disk space `df -h /var/lib/mysql`).
3. **Inspect Deep Multi-Service Diagnostics & Active Alerts** (Super Admin / Network Ops token):
   - `GET /api/v1/admin/monitoring/health`
   - `GET /api/v1/admin/monitoring/metrics`
4. **Trace Faults by `correlation_id`**:
   - Every error response returns a `correlation_id`. Search structured JSON logs (secrets are redacted automatically):
     ```bash
     grep "<correlation_id>" /var/www/wifi-roam/backend/storage/logs/app-structured-*.log /var/www/wifi-roam/backend/storage/logs/radius-*.log
     ```

---

## 2. Clock & NTP Synchronization Policy

All authoritative database timestamps are stored in **UTC**, while monthly accounting periods align to **`Asia/Aden` (`UTC+03:00`)**. Clock skew breaks RADIUS deduplication, TOTP MFA, session expiry, and month-boundary attribution.

- Verify NTP sync on host:
  ```bash
  timedatectl status
  chronyc tracking
  ```
- **Threshold**: Offset must remain `< 500 ms` (`System clock synchronized: yes`). If offset exceeds `1,000 ms`, halt monthly period closing and resync `chrony` before reconciling sessions.

---

## 3. Strict Recovery Dependency & Restore Order (`24.8` & `24.9`)

**NEVER** restore a database snapshot directly over live traffic or allow FreeRADIUS `Access-Accept` before post-snapshot reconciliation completes.

1. **Quiesce Traffic**: Stop `freeradius`, queue workers, and disable Nginx upstream (`503 Maintenance`).
2. **Verify Host & Clock**: Confirm MariaDB `10.11.x` running and NTP synchronized (`timedatectl status`).
3. **Decrypt Recovery Material Bundle** (only if recovering onto a fresh host):
   - Retrieve `RECOVERY_ENCRYPTION_KEY_FILE` from offline vault, decrypt latest `wifi_roam_recovery_material_*.tar.gz.enc` to restore `/var/www/wifi-roam/backend/.env` (`APP_KEY`), WireGuard keys, and FreeRADIUS `clients.conf` (`chmod 0600`).
4. **Restore Encrypted MariaDB Snapshot** (verifies SHA-256 + AES-256 decryption before import):
   ```bash
   DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=wifi_roam DB_USER=root \
   BACKUP_ENCRYPTION_KEY_FILE=/etc/wifi-roam/backup.key \
   ./infra/scripts/restore-mariadb.sh /mnt/offsite-backups/wifi-roam/wifi_roam_<STAMP>.sql.gz.enc
   ```
5. **Run Mandatory Post-Restore Integrity Check & Open-Session Lock**:
   ```bash
   php artisan wifi-roam:verify-recovery-state --lock-open-sessions
   ```
   - Confirms `0` imbalanced double-entry journals, `0` quota invariant violations, `0` SHA-256 statement archive mismatches, and transitions any pre-restore `ACTIVE` session into conservative `UNCERTAIN` state so spent quota **cannot be revived**.
6. **Reconcile Post-Snapshot Events**:
   - Replay any post-snapshot MariaDB binlogs or FreeRADIUS detail logs idempotently.
   - **Critical Warning**: If post-snapshot accounting evidence is missing for any locked `UNCERTAIN` session, keep that session locked and place affected partner payouts on hold (`billing_anomaly_holds`) until audited — **never guess consumption or release unverified quota**.
7. **Resume Services in Order**:
   - Start `php8.2-fpm` -> `nginx` -> verify `/api/v1/health/ready` (`200 ok`) -> start queue workers -> start `freeradius` -> verify live metrics (`GET /api/v1/admin/monitoring/metrics`).

---

## 4. Operational Alert Matrix (`24.10`)

| Alert Code | Severity | Trigger Condition | Immediate Operator Action |
| :--- | :--- | :--- | :--- |
| `DATABASE_UNAVAILABLE` | `critical` | MariaDB `SELECT 1` fails | Check `mariadb.service`, disk space, and InnoDB error log immediately |
| `BACKUP_NOT_VERIFIED` (`failed`) | `critical` | Backup encryption, checksum, or off-server transfer failed | Inspect backup service logs, verify keyfile & off-server storage, re-run backup |
| `BACKUP_NOT_VERIFIED` (`unknown`/`stale`) | `warning` | No verified encrypted backup within `26h` | Verify `wifi-roam-backup.timer` status and `backup_status.json` |
| `QUEUE_FAILED_JOBS` | `warning` | `failed_jobs > 0` | Inspect `php artisan queue:failed`, fix root cause, retry safely |
| `QUEUE_BACKLOG_HIGH` | `warning` | `pending_jobs >= 50` | Check queue worker supervisor and MariaDB load |
| `UNRESOLVED_UNCERTAIN_SESSIONS` | `warning` | `roaming_sessions.state = 'UNCERTAIN'` > 0 | Review NAS logs/connectivity and reconcile via Admin Session Operations |
| `OPEN_BILLING_ANOMALY_HOLDS` | `warning` | Open `billing_anomaly_holds` > 0 | Finance Admin reviews evidence snapshot before monthly settlement payout |
| `DISK_USAGE_HIGH` | `warning` | Storage volume usage `>= 85%` | Verify `logrotate` execution and prune non-authoritative temp files (never delete DB audit tables) |

---

## HotSpot Login Page Management Recovery & Unreachable Router Runbook (`OD-20261220-HOTSPOT` / `LP-03`–`LP-05`)

> **Hard Safety Rules**: Never run a full-router reset, never overwrite unrelated owner files or local voucher settings, never publish without a verified `ORIGINAL_BASELINE` encrypted snapshot, and never log router credentials or raw voucher secrets.

| Fault Scenario | Observed State / Alert | Operator Action & Safe Sequence |
|---|---|---|
| **Missing consent or unqualified profile/template** | `compatibility_status != QUALIFIED` or `consent_recorded = false` | Keep target excluded from single/fleet publish. Record partner owner consent and qualify a safe anchor (`AFTER_BODY_OPEN`, `BEFORE_FIRST_FORM`, `AFTER_FIRST_FORM`, `BEFORE_BODY_CLOSE`) before enabling. |
| **Shared HotSpot directory across multiple profiles** | Preflight blocks ambiguous multi-profile target | Inspect exact router `persistent_storage_path` with network owner; do not apply blanket file replacement. |
| **Backup or SHA-256 hash verification failure** | Job halted before apply (`BACKUP_VERIFICATION_FAILED`) | Abort publish immediately. Verify encrypted `router_page_snapshots` integrity and independent recovery key availability before retrying. |
| **Unreachable VPN / router timeout** | `deployment_status = UNRECOVERED` or `AWAITING_VERIFICATION` | **Never mark as succeeded.** Flag profile as `NEEDS_INTERVENTION`, verify WireGuard/IKEv2 tunnel health, and coordinate with the network owner rather than blind retries. |
| **Partial bulk deployment** | `partial_batches_24h > 0` (`LOGIN_PAGE_DEPLOYMENT_FAILED`) | Inspect per-target outcomes in `/admin/login-pages` or `/admin/monitor`; retry only verified-failed targets with a new `idempotency_key` after resolving root cause. |
| **External drift detected** | `external_drift_detected = true` (`LOGIN_PAGE_DRIFT_DETECTED`) | Compare observed router HTML hash against last verified manifest. Obtain explicit operator/owner approval before applying `UPDATE`, `RESTORE_PREVIOUS`, or `RESTORE_ORIGINAL` so legitimate owner edits are not blindly overwritten. |
| **Rollback required (`Restore Previous` / `Restore Original`)** | Post-apply regression or owner request | Invoke scoped Connector recovery (`RESTORE_PREVIOUS` or `RESTORE_ORIGINAL`) using immutable `router_page_snapshots` (excluded from the 20-snapshot DB rotation). Verify restored bytes/SHA-256 and confirm original local network login works without impacting active sessions, vouchers, or financial records. |
