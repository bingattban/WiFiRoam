# Wi-Fi Roam | تجوال واي فاي — Operational Troubleshooting & Disaster Recovery Runbook (Phase 24.9)

**Roadmap Coverage**: Steps `24.8`, `24.9`, `24.10` (`A38`, `A39`, `A40`)  
**Updated**: `2026-12-22`  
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

1. **Keep grants held and isolate traffic.** Use the approved recovery plan. Keep RADIUS, queue workers and public ingress disconnected from the lab. Never run this procedure on the live database or a host with active production routing.
2. **Prepare a new disposable MariaDB 10.11.19 server.** Bind it only to loopback on a dedicated, explicitly selected non-default port. Record its independently chosen server ID, original database name, isolated credentials and clock/NTP status. Pull the existing pinned `mariadb:10.11.19` image for the network-disabled binlog reader before recovery. Use a separate lab application config and independent key with restricted permissions; never connect its workers to production. Ensure sufficient protected disk space for both private copies and decoded logs.
3. **Recover the encrypted files and trusted checkpoint evidence.** Obtain the original-named SQL snapshot, SHA-256 and HMAC companions; the complete binlog triplets; catalog and catalog HMAC; and the independently recorded expected next active log filename and catalog digest from the shipping run. Do not derive the expected digest from the recovered copy. Retrieve the independent key through the approved secure channel.
4. **Restore and replay using the isolated runner.** Supply these variables from the isolated environment (no secrets in shell history or source):
   ```bash
   export WR_ISOLATED_RECOVERY_TARGET=true
   export DB_HOST=127.0.0.1
   export DB_PORT DB_NAME DB_USER DB_PASS WR_RECOVERY_TARGET_SERVER_ID
   export BACKUP_ENCRYPTION_KEY_FILE
   bash infra/scripts/restore-mariadb-pitr.sh "$snapshot" "$recovered_binlog_dir" \
     "$expected_next_active" "$manifest" "$expected_manifest_sha256"
   ```
   The runner verifies the authenticated catalog and ciphertext, validates the target server and requires a nonexistent target database. It decodes and verifies the entire ordered log chain using the pinned MariaDB reader before SQL writes. It restores the snapshot, then replays from its authenticated position. A failure quarantines a possibly partial target; do not rerun against that target, release grants, or overwrite it. Use a new disposable target after investigation.
5. **Reconcile only after replay.** With the separate lab Laravel instance explicitly configured to the restored database (verify actual connection identity and disable config cache), execute from its backend directory:
   ```bash
   php artisan wifi-roam:verify-recovery-state --lock-open-sessions
   ```
   Compare actual recovered journal/usage fingerprints, archive hashes and quota totals with independently retained expected evidence; check no duplicate accepted usage or ledger entries. Active sessions become uncertain and reservations remain locked. A successful integrity check does not prove all later RADIUS events exist.
6. **Record evidence and keep grants held.** Preserve redacted operation identity, snapshot/catalog digest, terminal, exact software and database versions, elapsed recovery time and independently observed data-loss window. Reconcile missing/late authenticated RADIUS events through existing idempotent paths; keep unresolved sessions and affected payouts held. A runner `PITR_REPLAY_OK` is isolated data replay, not provider/RPO/RTO acceptance.
7. **Production resumption is a separate approved operation.** Never release the recovery grant hold or resume live traffic based solely on the lab run. An authorized reviewed cutover, independent evidence and actual health checks are required.

The disposable CI exercise `infra/tests/backup-restore-mariadb.sh` uses the same operator runner, an actual MariaDB source and separate target containers, and application-level quota/ledger reconciliation; the runner-local storage does not certify physical host loss or Google Drive.

---

## 4. Operational Alert Matrix (`24.10`)

| Alert Code | Severity | Trigger Condition | Immediate Operator Action |
| :--- | :--- | :--- | :--- |
| `DATABASE_UNAVAILABLE` | `critical` | MariaDB `SELECT 1` fails | Check `mariadb.service`, disk space, and InnoDB error log immediately |
| `BACKUP_NOT_VERIFIED` (`failed`) | `critical` | Backup encryption, checksum, or off-server transfer failed | Inspect backup service logs, verify keyfile & off-server storage, re-run backup |
| `BACKUP_NOT_VERIFIED` (`unknown`/`stale`) | `warning` | No verified encrypted backup within configured `WIFI_ROAM_BACKUP_MAX_AGE_HOURS` (default 8h; full snapshot default 6h; separate binlog RPO target 15m) | Verify the configured scheduler and `backup_status.json`; check external status and authenticated off-host binlog chain separately |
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
