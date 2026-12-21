# Wi-Fi Roam | تجوال واي فاي — Upgrade Guide (`UPGRADE.md`)

This guide covers versioned platform upgrades via the **Administration-Panel Updater** and the CLI coordinator `./update.sh` (Step 25.4; A38, A41, A42).

## 1. Security Model

- The administration-panel updater (`POST /api/v1/admin/system/updates/apply`) is restricted strictly to `super_admin`.
- **No arbitrary shell execution or unrestricted Docker daemon access** is exposed to web requests.
- Every update request must supply:
  1. Valid semantic `target_version` and `release_tag` (downgrades are rejected; use `RECOVERY.md`).
  2. Matching 64-hex `artifact_sha256` and `expected_sha256`.
  3. A `provenance_issuer` present in `WIFI_ROAM_UPDATER_TRUSTED_ISSUERS`.
  4. A verified, AES-256 encrypted pre-update backup manifest (`encrypted=true`, `verified=true`, valid `sha256`).

## 2. Pre-Update & Execution Sequence

1. **Concurrency Lock**: Overlapping updates are blocked immediately (`CONCURRENT_UPDATE_LOCKED`, HTTP `409` / CLI exit `3`).
2. **Encrypted Backup Gate**: Run `./backup.sh` and confirm `backup_status.json` reports `"status": "ok"` and `"encrypted": true`.
3. **Durable Pending Accounting**: Pending `outbox_events` are drained via `php artisan wifi-roam:outbox-relay` prior to migration.
4. **Apply Release**:
   ```bash
   ./update.sh --release-tag v1.0.0-alpha.2 --expected-sha256 <64-hex> --dry-run
   ./update.sh --release-tag v1.0.0-alpha.2 --expected-sha256 <64-hex>
   ```
5. **Post-Update Verification**: `./healthcheck.sh` and `RecoveryReconciliationService` confirm database readiness, balanced double-entry ledger, quota invariants, and archive SHA-256 integrity.
6. **Redacted Audit**: Every accepted or rejected run is recorded in `system_update_runs` and `audit_logs` with all secrets redacted via `SecretRedactor`.

## 3. Failure Handling

If a migration or post-update health check fails:
- Persistent financial and quota records are **never** dropped or truncated.
- A **Recovery Grant Hold** is engaged automatically on migration failure, blocking new roaming quota grants (`RECOVERY_RECONCILIATION_REQUIRED`) until reconciliation passes.
- Follow `RECOVERY.md` before resuming traffic.

## 4. HotSpot Login Page Management Separation (`OD-20261220-HOTSPOT` / `LP-03`, `LP-04`)

- **Independent Lifecycle**: Application updates and MikroTik router HotSpot login page deployments are strictly separated.
- **No Implicit Device Writes**: `PlatformUpdaterService` and `./update.sh` never push or mutate router login page files automatically; requests containing `auto_deploy_login_pages=true` or `publish_device_pages=true` are rejected fail-closed (`IMPLICIT_LOGIN_PAGE_DEPLOY_FORBIDDEN`, HTTP `422`).
- **Preserved Per-Target Metadata**: Active `hotspot_login_page_profiles` (desired vs. observed revisions) and pending `hotspot_page_deployment_jobs` are preserved unchanged across application updates.
- **Production Artifact Verification**: Set `WIFI_ROAM_UPDATER_REQUIRE_DISK_ARTIFACT=true` in production `.env` so the updater independently computes SHA-256 over the actual release artifact bytes inside `WIFI_ROAM_UPDATER_RELEASE_DIR`.
