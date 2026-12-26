# Wi-Fi Roam | تجوال واي فاي — Encrypted Backup, Recovery Material & Retention Policy (Phase 24)

**Roadmap Coverage**: Steps `24.5`, `24.6`, `24.7` (`A40`)  
**Updated**: `2026-12-20`

---


> OD-20261220: Owner-approved requirements, not implementation evidence. This replacement is based on the supplied phase25 snapshot dc4fd10; compare with the exact current repository revision before applying.

## 1. Recovery Material Inventory & Secret Separation (`24.6`)

All secret recovery material is stored **outside** the Git repository and **separately** from database backup archives (`chmod 0600`, root-only on host + offline encrypted copy held by the owner):

| Asset | Purpose | Storage Location (Host) | Rotation & Access Rule |
| :--- | :--- | :--- | :--- |
| **`APP_KEY`** (`backend/.env`) | Decrypts `routers.radius_secret_encrypted` and `users.mfa_secret_encrypted` | `/var/www/wifi-roam/backend/.env` + encrypted recovery vault | Never commit to Git; offline copy required to recover DB encrypted fields |
| **`BACKUP_ENCRYPTION_KEY_FILE`** | AES-256-CBC PBKDF2 keyfile for `backup-mariadb.sh` / `restore-mariadb.sh` | `/etc/wifi-roam/backup.key` (`0600`) + owner offline vault | Stored independently from `BACKUP_DIR` and off-server target |
| **`RECOVERY_ENCRYPTION_KEY_FILE`** | Separate keyfile for `backup-recovery-bundle.sh` | `/etc/wifi-roam/recovery-vault.key` (`0600`) | Never stored inside the DB backup directory |
| **WireGuard & FreeRADIUS Secrets** | VPN tunnel private keys, `clients.conf`, `RADIUS_REST_INTERNAL_TOKEN` | `/etc/wireguard/wg0.conf`, `/etc/freeradius/3.0/clients.conf` | Rotated per device/incident; backed up via `backup-recovery-bundle.sh` |
| **Monitoring Scrape Token** | `WIFI_ROAM_METRICS_SCRAPE_TOKEN` | `/etc/prometheus/metrics_token` (`0600`) | Loopback-only Prometheus scraping |
| **Deployment Metadata** | Git SHA, PHP/MariaDB versions, migration state | Captured in `deployment_metadata.txt` inside recovery bundle | Ensures exact schema/runtime parity during DR |

---

## 2. Legacy encrypted database backup procedure — baseline to migrate (not Drive implementation)

`infra/scripts/backup-mariadb.sh` enforces:
1. **Overlap Lock**: `flock -n` prevents overlapping runs.
2. **Transactional Consistency**: `mariadb-dump --single-transaction --quick --routines --triggers --events --hex-blob`.
3. **Mandatory Encryption**: Streams directly into `openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt` (`.sql.gz.enc`). Fails closed if key material is missing.
4. **Post-Write Integrity Verification**: Verifies `.sha256` digest AND runs `openssl enc -d ... | gzip -t` before reporting success.
5. **Independent Off-Server Sync**: Pushes encrypted archive + checksum to `RESTIC_REPOSITORY` (S3/B2/SFTP) or `OFF_SERVER_BACKUP_DIR`. Any transfer or verification failure writes `"status": "failed"` to `storage/app/backup_status.json` and exits non-zero — triggering a `critical` alert in `OperationsMetricsService`.

```bash
DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=wifi_roam DB_USER=wifi_roam_backup \
BACKUP_DIR=/var/backups/wifi-roam/db \
OFF_SERVER_BACKUP_DIR=/mnt/offsite-backups/wifi-roam \
BACKUP_ENCRYPTION_KEY_FILE=/etc/wifi-roam/backup.key \
BACKUP_STATUS_FILE=/var/www/wifi-roam/backend/storage/app/backup_status.json \
./backup.sh
```

---

## 3. Approved Google Drive schedule, retention and recovery policy (`24.7`)

- **Default schedule**: full snapshot every 6 hours, configurable by authorized admin; avoid overlaps, preserve intended schedule and record actual success.
- **Retention**: no more than 20 verified full snapshots (same snapshot IDs local and mirrored external); settings configurable up to 20. Never remove oldest valid copy before replacement is verified at the applicable destination; staging failures do not count as successful snapshots. Retry and alert if capacity is insufficient. Names include weekday/date/time Asia/Aden plus unique UTC metadata.
- **Off-server**: Google Drive connected later with OAuth 2.0, least privileges, protected tokens and safe account replacement/revocation; no paid subscription or upgrades without owner permission. Keep encrypted archives with integrity verification. Separate keys independently available to owner after server loss. No interactive password each run.
- **Incremental recovery**: continuous or <=15-minute independent MariaDB binlog shipment; verify chain and checkpoint and preserve required logs for retained full backups. Logs are not full snapshots counted toward 20.
- **Operational evidence**: target RPO <=15 min and RTO <=60 min; prove by representative isolated full recovery, keys/router configuration and financial reconciliation. No false green on local-only success, missing connection, full quota or failed upload.
- **Admin UI**: link, disconnect/change Google account; automatic and manual backup; schedule; retention count up to 20; actual used and free storage; date/time of last successful verified backup (both local and off-server); pending/failure status, permissions, MFA and audit. Protect credentials, callback and state; never expose shell or Docker API.
- Existing daily timer, legacy retention variables, provider adapter and 26h threshold described in the historical baseline must be changed in code; this document by itself does not change them.

---

## 4. Authenticated isolated recovery command

Only use the root `restore.sh --isolated-pitr SNAPSHOT ARCHIVE_DIR NEXT_ACTIVE MANIFEST EXPECTED_SHA256` with the independently verified snapshot and log chain, explicit fresh isolated target, and independent recovery checkpoint described in [Operations Runbook](OPERATIONS_RUNBOOK.md). The direct snapshot-overwrite entry point is not supported. Recovery must include reconciliation and retain the grant hold; no automatic live cutover or Google Drive recovery is claimed.

## OD-20261220-HOTSPOT — Login Page Management (ADR-014 organizational label)

[H] Owner decision OD-20261220-HOTSPOT — Login Page Management. Preserve participating networks' original HotSpot pages, styling, advertisements, existing functions, credentials, local card/HotSpot/User Manager/local RADIUS systems and local Internet egress. Add one standardized Wi-Fi Roam unified-card login button to a verified safe position in the original page; open a separate branded, locally stored unified HotSpot login page on the same router. No replacement of the original local page, required user account, phone app, public Internet before authentication or mandatory central-page dependency. The authorized central Network Connector connects over approved VPN, inventories each device/profile and original files/settings, stores and verifies an encrypted independent pre-change backup, prepares isolated versioned assets and minimal reversible patch, previews exact diff, obtains scoped authorization, stages/uploads and activates only via compatible secure adapters, verifies both actual local and unified login paths and original functionality, then records per-router/profile evidence or safely restores. Support RouterOS v6/v7 only when individually qualified; unsupported custom template, transport, storage or local-auth path blocks publishing. No arbitrary overwrite or production changes without recorded authorization. Add the Login Page Management administrative section with preview, design editing, target selection, publish to one or all qualified authorized networks, deployment verification, installed version, previous release restoration, button removal and original-file/settings restoration. Router detail contains scoped preview, add/update/move/hide/show/remove button, restore original, status and history; both UI entry points use the same service, permissions, events and records. See Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt for binding UI, security, state and acceptance details.
See docs/LOGIN_PAGE_MANAGEMENT_SPEC.txt; do not infer runtime implementation. Existing ADR-008–013 remain.

Original router page baseline and relevant config snapshot must remain encrypted, independently restorable, and not pruned by the DB 20-full-snapshot cap while needed. Restore only scoped files/settings; verify local login and guard external drift.

## V1.4 approved consistency and execution placement

APPROVED V1.4 CONSISTENCY AND EXECUTION-ENVIRONMENT CLARIFICATION (2026-12-20)
1. The current release has no direct customer purchase, on-server sale/payment capture, checkout, recharge, renewal-for-payment or customer refund (unused or partly used cards); no ordinary refund window or approval role. Authentic authorized externally evidenced sale/inventory/funding records are separate; no fictitious financial event. Authorized cancellation is not a repayment. Linked accounting corrections/reversals remain mandatory. Unused or expired allowance creates no usage billing, network payable, usage revenue or customer cash balance. Only actual confirmed consumption is settled per serving network. Platform and agent commission agreement/basis/version controls remain unchanged.
2. Approved YER two-decimal display, exact internal monetary precision, one effective tariff across common/per-network/per-package options, versioned prices/policies/commissions and no retroactive financial recalculation remain binding. Models for data/time/combined/data-unlimited are supported; time-only and open/data-unlimited commercial activation deferred; future open network settlement on confirmed bytes only. Interim accounting: 300 seconds; local bounded enforcement and prompt Start/Stop/reconciliation remain mandatory.
3. Phase 04 designs existing-module Page Management and Backup & Recovery service/API ownership; Phase 05 designs scoped target/profile, page draft/release/manifest, immutable original baseline, prior/pre-change snapshot, desired vs verified observed deployment/version, job/consent/audit; backup policy/provider/job/catalog/log checkpoint/key reference/status/evidence. Phase 08 shared settings/jobs and Phase 09 RBAC; Phase 10 Connector plus protected router-file baseline and lab fixtures. Final branded router-local assets in 20/21.5. No dependency on the future Phase 24 full database backup to protect an original page in Phase 10. All page actions share one Connector, existing authorization and exact per-profile scope. No page action changes accounting, local login or WAN routing.
4. Backup & Recovery in Phase 21 is a real role-restricted navigation, validated persisted settings and available real status/account action contract; missing runner/provider actions must be disabled with explicit Phase 24 reason, never active fake controls or invented status. Phase 21.11 and 23.7 verify existing available actions and record the only staged backup-specific capability, assigned to 24.5–24.10 (not permission to defer unrelated required functions). Phase 24 completes all backup UI actions, actual local/Google Drive transfer, automatic encryption, manual and automatic jobs, schedule/count, actual quota/unknown state, independent key and verified off-host binary-log chain and recovery; 24.10 is full acceptance. Use a separate disposable Linux recovery environment and authorized free Google Drive test account, no production VPS required. If provider/account/space is unavailable, local independent recovery can prove generic recovery only; actual Drive proof and required acceptance remain blocked/pending, with needed owner access explicitly reported; no substitute fake pass. Production account/destination requalified in 26–28.
5. Defaults: full backup every 6h; maximum 20 verified full snapshots (oldest pruned only after new verified replacement; transient staging not counted); names include Asia/Aden weekday/date/time and unambiguous UTC/unique identifier. Admin may adjust schedule/count within cap and recovery targets. Original router baseline/pre-change records and needed incremental log chain are protected separately, not rotated as the 20 full database snapshots. Automatic encrypted transfer, protected independent recovery key, real quota/status, no implicit deletion on account change, no paid service without separate approval. Off-host binlogs continuously/within 15 minutes; target RPO <=15 min, RTO <=60 min including recovery reconciliation, actual measured proof required. Never claim local-only results as external success.
6. Environment classification: local drafting/implementation/tests may use isolated Linux/Docker/VM and real MariaDB/FreeRADIUS. Preserve owner-directed step-by-step authorization, PR and exact-candidate CI workflow; no unsupported forward progression. Linux Core and Linux Release run concurrently; required Release tests before final package/image, applicable artifact checks then both paths pass on actual candidate SHA before merge; no Windows packages for this Linux project. Phase 24 and 25 software implementation/qualification can be conducted in isolated lab without production VPS; exact CI/Alpha gate still required. Phase 26.1–26.2 sizing/research local; 26.3–26.8 actual authorized VPS/DNS/TLS/security/VPN/provider/monitoring. Phase 27 exact candidate staging and authorized actual router/profile evidence; Phase 28 local preparation/software checks plus actual multi-network device/field/pilot evidence; Phase 29 local planning only until real accepted RC, approved terms and explicit production deployment authorization. No simulation certifies field operation, no unauthorized purchase/deployment/router mutation, and no unperformed test claimed passed. Preserve phase gates and existing special step order 06.4 before 06.1–06.3, 12.5 before 12.2–12.4.
7. The corrections reconcile approved requirements and placement, not new commercial decisions or new roadmap IDs. All active source references are the versions bundled in this release: Technical Specification v2.3, Master Development Roadmap v2.3, Mandatory AI Development Rules v2.3, Owner Decisions EN v1.2, Login Page Management Specification EN v1.1, Detailed Implementation Guide EN v1.4 and execution package EN v1.4. Earlier releases are historical only. All unresolved actual tariff/contract/funding values, provider access/capacity, qualification, legal/application readiness and implementation evidence remain genuinely pending.


## Step 24.8 — Replay-capable snapshot coordinate
- The shell runner and Laravel manual/scheduled snapshot service accept `BACKUP_REQUIRE_BINLOG_COORDINATES=true`. Enable this in a qualified environment with MariaDB binary logging active and an authorized backup account with the required dump/replication/flush privileges. Do not grant extra privileges to an unqualified live system. The option uses `--single-transaction --master-data=2` to embed the coordinate in the encrypted dump, not a later independent query.
- With the option enabled, an absent, malformed or ambiguous coordinate must prevent local snapshot success/external upload. Legacy snapshot-only archives remain independently integrity-verifiable and expose a null checkpoint. The API returns/audits `snapshot_binlog_checkpoint` from authenticated content; this is NOT proof of shipment or successful replay.
- CI reuses the application-created snapshot for the isolated MariaDB replay exercise. The shell verifier/restore reader must accept its SHA-256/HMAC/ciphertext triplet and the extracted coordinate must match Laravel's report. The local mirror and separate CI containers are not an independent host-loss or actual Google Drive test. Production-equivalent binlog configuration, dedicated backup-user privileges, independent key/storage/chain and actual provider qualification are still required.

### Retained binlog chain preflight (24.7 / 24.8)
- Before any transfer or retention, the shipper validates SHA-256/HMAC of the retained sequence, rejects missing/duplicate sequence numbers and requires its last segment to immediately precede the observed active log. When the original closed log is still available, its decrypted content hash must match; a filename reused after a database reset is not automatically trusted.
- Remote transfers use rclone `copyto --ignore-existing` followed by independent readback of each exact object before proceeding to its companions. A conflicting object is preserved and requires investigation rather than overwrite. The installed rclone 1.60.1 local-backend test showed `copyto --immutable` alone can overwrite a single existing destination. Only a verified expired local prefix no longer present in the source may be pruned; remote objects remain untouched.
- The reported `retained_first_sequence` / `retained_last_sequence` describe only the retained range at preflight time. They are not a signed snapshot-to-terminal chain or a remote-account identity. `off_server_synced=true` refers to successful readback at the configured destination; provider identity, independent host, snapshot anchor, authenticated chain catalog, capacity and <=15-minute shipping latency must still be independently qualified. No RPO/RTO or live Drive acceptance is implied.
- Sources: MariaDB [binary log overview](https://mariadb.com/docs/server/server-management/server-monitoring-logs/binary-log/overview-of-the-binary-log), [RESET MASTER](https://mariadb.com/docs/server/reference/sql-statements/administrative-sql-statements/replication-statements/reset-master); rclone [copyto](https://rclone.org/commands/rclone_copyto/) and [global transfer flags](https://rclone.org/flags/). Runtime behavior tested on the local backend, not on a live Google Drive account.

### Authenticated snapshot-to-terminal catalog (24.7 / 24.8)
- For a qualified shipping run, set `BINLOG_RECOVERY_SNAPSHOT` to an authenticated full `.sql.gz.enc` snapshot with both companions and dump-embedded coordinates. The shipper uses the observed active filename after rotation to delimit the closed range. `recovery-binlog-chain.py create` authenticates the snapshot, obtains its original coordinate, rejects missing/duplicate or ambiguously named segments and a mismatched snapshot/terminal log prefix, checks each encrypted digest/HMAC, gzip and binary-log header, and binds every original name, ciphertext digest and plaintext length to the snapshot digest and terminal in a deterministic JSON catalog. The catalog has a separately domain-derived HMAC; retries cannot replace different catalog content.
- When a destination is configured, the catalog and HMAC are transferred with non-overwriting copy/readback only after all segment triplets verify. A conflict fails the job and preserves existing evidence. `BINLOG_CHAIN_MANIFEST` records the filename, SHA-256 and observed next active filename; retain this terminal and digest independently of the backup copies, with authorized and protected operational evidence. Do not infer freshness from an old valid catalog. Catalog readback is not verification of a separate snapshot provider or independently qualified account.
- Before a recovery database is created or modified, obtain the original-named snapshot and complete catalog/log files from recovery storage and confirm their trusted expected terminal and SHA-256. On an isolated host with the independent backup key, run:

```bash
python3 infra/scripts/recovery-binlog-chain.py verify \
  "$snapshot" "$recovered_binlog_dir" "$expected_next_active" \
  "$manifest" "$expected_manifest_sha256"
```

  The verifier never connects to MariaDB or writes plaintext; it verifies the catalog HMAC and recomputes the catalog from the actual recovered files, resisting substitution of valid but relabelled triplets and stale terminal selection. Then replay only the catalog sequence from the authenticated snapshot position with matching MariaDB's `mariadb-binlog --verify-binlog-checksum` in isolation, reconcile quota/ledger/session state, and keep grants held if any evidence is missing.
- Local binlog pruning is held whenever any anchored catalog exists until all retained snapshot references and applicable destination/account are reconciled; later unanchored runs must not silently prune the catalog inputs. Monitor local capacity and investigate `local_prune_held=true`; this is an intentional safety hold, not a completed retention policy. No remote files are deleted. Catalog authenticity does not prove physical source identity of historical segments before creation, event-level MariaDB replay, independent host/account availability, or RPO/RTO/latency. Full repeated scans of retained input still require representative measurement.
- Official references: [MariaDB binary log coordinates and dump](https://mariadb.com/docs/server/server-management/install-and-upgrade-mariadb/migrating-to-mariadb/migrating-to-mariadb-from-sql-server/mariadb-replication-overview-for-sql-server-users), [point-in-time recovery](https://mariadb.com/docs/server/server-usage/backup-and-restore/mariadb-backup/point-in-time-recovery-pitr-mariadb-backup), [mariadb-binlog options](https://mariadb.com/docs/server/clients-and-utilities/logging-tools/mariadb-binlog/mariadb-binlog-options).

### Scheduled application snapshots and account-scoped Drive rotation (24.5–24.10)

- The existing Laravel scheduler evaluates the administration policy every five minutes and runs the full encrypted backup when due (default six hours). Manual creation, policy updates, OAuth connection changes, token refresh and rotation share a cache lock; use the existing shared database/Valkey cache, never a process-local production cache. Scheduled snapshots are audited as system activity, not impersonation. Failed local attempts are throttled for 15 minutes; upload failure preserves the local snapshot, is reported separately and the next due backup retries external transfer. No access token is printed. The provider's encrypted refresh token is used when the access token expires or is close to expiry. Reauthorization replaces the locally held old grant and disconnect revokes the stored refresh token where possible.
- For the Docker deployment, use the application scheduler for the policy-managed snapshot stream. Ensure the independent key is readable by the application and scheduler through the operator's protected secret configuration; enable dump coordinates in a qualified environment. Both services need provider HTTPS egress. The standalone host full-backup timer is an alternative for separate host-managed backup deployments (or a deliberately separate emergency mirror); do not enable overlapping full-backup schedules against the same storage stream. No existing host timer is changed by this patch.
- A remote full snapshot counts as checksum-verified only when all three distinct ciphertext/checksum/HMAC objects match the uploaded bytes. When the provider can also establish the stable account permission ID, actual parent, owner, name and digest from file metadata, a scoped catalog is stored. Rotation uses only that catalog; it re-observes every retained replacement and the excess triplet before deletion. Legacy, unscoped, moved, altered or inaccessible objects are not deleted. A partial removal is marked degraded; operators must inspect and resolve it, not assume it is recoverable. No quota-based preemptive deletion. Separate accounts/folders remain independent; rotation never deletes copies solely because of changing accounts.
- An optional host `wifi-roam-binlog.timer` invokes the existing encrypted shipper every five minutes, using the authorized `/etc/wifi-roam/backup.env`, MariaDB log source, protected rclone configuration and independently authenticated snapshot anchor. It is not installed or activated by the repository change. Confirm the service's worst-case duration and off-host readback in the lab; its cadence alone is not RPO proof. The protected independent terminal/catalog evidence, log pruning hold and capacity checks remain applicable.
- Official references consulted: [Google OAuth web-server token refresh](https://developers.google.com/identity/protocols/oauth2/web-server), [Google Drive account identity](https://developers.google.com/workspace/drive/api/guides/user-info), [Drive files resource](https://developers.google.com/workspace/drive/api/reference/rest/v3/files).
- Verification: extend the existing ADR-013 feature scenario with scheduling, token renewal, verified account-scoped retention, failed upload preservation and account change/disconnect. The mocked HTTP transport does not establish actual provider qualification; the existing disposable MariaDB recovery scenario remains mandatory. Actual independent provider access/capacity, protected off-host terminal evidence, authenticated replay and representative measured RPO/RTO, and router baseline restore remain phase-gate conditions. No production access or activation is authorized by this implementation.

## Isolated PITR Recovery Evidence Import & Safety-Hold Runbook (File 018 / Steps 24.8-24.10, 25.5)

1. **Preflight vs. Isolated Restore Boundary**:
   - The web UI drill trigger (`runIsolatedRecoveryDrill`) executes **preflight snapshot integrity verification only** (`environment_type=PREFLIGHT_ONLY`, `status=BLOCKED`, `measured_rpo_seconds=null`, `measured_rto_seconds=null`).
   - UI preflight or manually entered flags **never** release authorization/payout safety holds and **never** establish RPO/RTO compliance.
2. **Isolated Lab Execution (`infra/scripts/restore-mariadb-pitr.sh`)**:
   - Run exclusively against a fresh, disposable loopback MariaDB `10.11.19` lab (`WR_ISOLATED_RECOVERY_TARGET=true`, `DB_HOST=127.0.0.1`, `DB_PORT!=3306`, unique `WR_RECOVERY_TARGET_SERVER_ID`, non-world-readable `BACKUP_ENCRYPTION_KEY_FILE`).
   - Run post-restore reconciliation against the isolated database before releasing traffic:
     ```bash
     php artisan wifi-roam:verify-recovery-state --lock-open-sessions
     ```
     This checks double-entry `journal_entries`/`journal_lines`, `voucher_quotas`, immutable `statement_archives` SHA-256 parity, `partner_entitlements` non-negative & journal-reference invariants, `router_page_snapshots` `ORIGINAL_BASELINE` metadata/immutability, and locks open `ACTIVE` sessions/reservations into `UNCERTAIN`.
3. **Authenticated Recovery Receipt Import**:
   - Setting `WR_RECOVERY_RECEIPT_OUT=/var/lib/wifi-roam/recovery-drill-receipt.json` emits a `0600` HMAC-SHA256 authenticated `wifi-roam.recovery-drill-receipt.v1` JSON receipt using domain-separated key `SHA-256("wifi-roam:recovery-drill-receipt-v1\0" || backup_key)`.
   - Import the receipt into the control plane via:
     ```bash
     php artisan wifi-roam:ingest-recovery-drill-receipt /var/lib/wifi-roam/recovery-drill-receipt.json
     ```
   - Ingestion verifies schema, UUID anti-replay, HMAC-SHA256, `database_restored=true`, `binlogs_replayed=true`, `reconciliation_passed=true`, and grades RPO `<= 900s` (15 min) and RTO `<= 3600s` (60 min).
   - `safety_hold_released` remains `false`; production cutover and payout/authorization release require separate operator review and explicit sign-off.
4. **Failure, Abort, and Rollback Response**:
   - On any manifest digest mismatch, broken binlog chain, wrong independent key, world-readable key file, target server ID mismatch, existing database collision, or failed reconciliation invariant: **abort immediately**.
   - Keep the failed production source untouched and read-only for forensic preservation; destroy only the disposable isolated lab container/volume; never force-overwrite a live schema or release `UNCERTAIN` session locks until post-snapshot RADIUS accounting evidence is reconciled.
