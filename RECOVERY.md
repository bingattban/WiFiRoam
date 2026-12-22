# Wi-Fi Roam | تجوال واي فاي — Rollback & Recovery Guide (`RECOVERY.md`)

This runbook defines safe rollback and database recovery coordination for **Wi-Fi Roam | تجوال واي فاي** (Step 25.5; A41). Detailed backup encryption and RPO/RTO procedures also live in `docs/BACKUP_AND_RECOVERY.md` and `docs/OPERATIONS_RUNBOOK.md`.

## 1. Mandatory Distinction: Image Rollback vs. Schema Recovery

| Operation | Database State | Permitted When | Prohibited When |
| --- | --- | --- | --- |
| **Image Rollback** (`IMAGE_ROLLBACK` / `--mode image`) | Preserved as-is (no restore) | Target application image is backward-compatible with current database schema (`--schema-compatible`) | An irreversible or incompatible schema migration has already run (`SCHEMA_INCOMPATIBLE_FOR_IMAGE_ROLLBACK`) |
| **Schema / DB Recovery** (`SCHEMA_RECOVERY` / `--mode schema-recovery`) | Restored from verified AES-256 encrypted backup | Executed under the **Approved Recovery Procedure** (`--approved-recovery`) with Recovery Grant Hold + post-restore reconciliation | Blind rollback when post-backup spent quota (`accepted_usage_records`, `roaming_sessions`) or posted payments (`journal_entries`, `settlement_payments`, `sales_orders`) exist (`ROLLBACK_DENIED_INTERVENING_ACTIVITY`) |

## 2. Application Image Rollback (Schema-Compatible)

```bash
./rollback.sh --mode image --target-tag v1.0.0-alpha.1 --schema-compatible --dry-run
./rollback.sh --mode image --target-tag v1.0.0-alpha.1 --schema-compatible
```

All ledger entries, quota consumption, and payments remain intact.

## 3. Approved Schema / Database Recovery Procedure

The historical rollback entry point below is a snapshot-only operation and does not prove point-in-time recovery. Rehearse recovery first using the authenticated snapshot-to-terminal runner in [the operational runbook](docs/OPERATIONS_RUNBOOK.md#3-strict-recovery-dependency--restore-order-248--249). Do not perform a live schema restore without separate explicit authorization and a reviewed recovery plan. If post-snapshot logs are unavailable, retain the recovery grant hold.

1. **Engage Recovery Grant Hold**: Trigger `POST /api/v1/admin/system/updates/rollback` with `mode: "SCHEMA_RECOVERY"` and `approved_recovery_procedure: true`. New roaming authorizations immediately return `REJECT` (`RECOVERY_RECONCILIATION_REQUIRED`) so spent quota cannot be revived.
2. **Restore Verified Encrypted Backup**:
   ```bash
   ./rollback.sh --mode schema-recovery \
     --target-tag v1.0.0-alpha.1 \
     --backup-file /var/backups/wifi-roam/<backup>.sql.gz.enc \
     --approved-recovery
   ```
3. **Replay verified post-snapshot binary logs before application reconciliation.** Follow the isolated runner and authenticated chain procedure above. Do not blindly replay arbitrary log files. Then lock active sessions and verify invariants:
   ```bash
   php artisan wifi-roam:verify-recovery-state --lock-open-sessions
   ```
   Confirm `RECOVERY_INTEGRITY_PASS` (zero imbalanced journals, zero quota invariant violations, zero archive SHA-256 mismatches).
4. **Release Recovery Grant Hold**: Only after verified replay, independent evidence, complete reconciliation and authorized cutover, call `POST /api/v1/admin/system/updates/reconcile-release-hold` (or click **Verify & Release Hold** in the Admin Operations Portal).
5. **Confirm Service Health**:
   ```bash
   ./healthcheck.sh
   ```

## 4. HotSpot Login Page Rollback Boundary (`OD-20261220-HOTSPOT` / `LP-04`, `LP-05`)

- **Separate Application vs. Device Rollback**: Rolling back the central application image (`IMAGE_ROLLBACK`) or recovering the database (`SCHEMA_RECOVERY`) never writes to routers or overwrites original local HotSpot templates (`device_login_pages_touched: false`). Requests attempting `rollback_router_login_pages=true` or `overwrite_device_login_pages=true` are refused fail-closed (`DEVICE_PAGE_ROLLBACK_MUST_BE_SEPARATE`, HTTP `422`).
- **Per-Router Non-Destructive Recovery**: To roll back a specific router's login page revision or restore its original local template, use the dedicated per-router Login Page Management endpoints (`POST /api/v1/admin/login-pages/profiles/{profileId}/rollback` or `POST /api/v1/admin/login-pages/profiles/{profileId}/restore-original`) with verified snapshot hashes. Isolated router page recovery never modifies financial ledger entries, voucher states, or unrelated router files.
