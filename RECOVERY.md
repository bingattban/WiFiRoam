# Wi-Fi Roam | تجوال واي فاي — Rollback & Recovery Guide (`RECOVERY.md`)

This runbook defines the required safe rollback and database recovery boundaries for **Wi-Fi Roam | تجوال واي فاي** (Step 25.5; A41).

**Current qualification status:** Host image and schema rollback are not qualified. The panel/API and `./rollback.sh` reject execution; they neither apply images nor restore databases. No dry-run success is claimed by the blocked coordinator. The existing authenticated backup and isolated snapshot-to-terminal recovery runner are separate. Detailed backup encryption and RPO/RTO procedures also live in `docs/BACKUP_AND_RECOVERY.md` and `docs/OPERATIONS_RUNBOOK.md`.

## 1. Mandatory Distinction: Image Rollback vs. Schema Recovery

| Operation | Database State | Permitted When | Prohibited When |
| --- | --- | --- | --- |
| **Image Rollback** (`IMAGE_ROLLBACK` / `--mode image`) | Preserved as-is (no restore) | Target application image is backward-compatible with current database schema (`--schema-compatible`) | An irreversible or incompatible schema migration has already run (`SCHEMA_INCOMPATIBLE_FOR_IMAGE_ROLLBACK`) |
| **Schema / DB Recovery** (`SCHEMA_RECOVERY` / `--mode schema-recovery`) | Restored from verified AES-256 encrypted backup | Executed under the **Approved Recovery Procedure** (`--approved-recovery`) with Recovery Grant Hold + post-restore reconciliation | Blind rollback when post-backup spent quota (`accepted_usage_records`, `roaming_sessions`) or posted payments (`journal_entries`, `settlement_payments`, `sales_orders`) exist (`ROLLBACK_DENIED_INTERVENING_ACTIVITY`) |

## 2. Application Image Rollback (Schema-Compatible)

Pending Step 25.5 qualification. A real rollback must activate the verified prior application image, preserve the current schema/data only if the prior image is demonstrably compatible, and verify resulting image identity and service health. A Compose restart with a caller-provided tag is not evidence of rollback.

## 3. Approved Schema / Database Recovery Boundary

Do not use the unqualified rollback CLI or HTTP API as a database restoration procedure. Rehearse independent authenticated backup restoration and point-in-time recovery using the isolated runner in [the operational runbook](docs/OPERATIONS_RUNBOOK.md#3-strict-recovery-dependency--restore-order-248--249). Never perform a live schema restore without separate explicit authorization and a reviewed recovery plan.

- Hold new grants and affected payouts until safe reconciliation; preserve durable accounting and verified post-snapshot binary logs.
- Restore only independently verified encrypted backups and replay the authenticated log chain to the reviewed terminal checkpoint, not arbitrary files.
- Verify existing ledger, quota, active session and archive invariants with the documented recovery-state verifier in the isolated environment.
- The separate restricted hold-release action is not evidence that a host restore, log replay, or cutover occurred; do not release an operational hold before independent evidence and authorized cutover.
- Actual Step 25.5 host execution, interruption recovery and data-preservation proof remain pending.

## 4. HotSpot Login Page Rollback Boundary (`OD-20261220-HOTSPOT` / `LP-04`, `LP-05`)

- **Separate Application vs. Device Rollback**: Rolling back the central application image (`IMAGE_ROLLBACK`) or recovering the database (`SCHEMA_RECOVERY`) never writes to routers or overwrites original local HotSpot templates (`device_login_pages_touched: false`). Any application rollback requesting router-page changes must be rejected separately when a qualified host executor becomes available. The currently unqualified host API rejects all rollback requests before execution.
- **Per-Router Non-Destructive Recovery**: To roll back a specific router's login page revision or restore its original local template, use the dedicated per-router Login Page Management endpoints (`POST /api/v1/admin/login-pages/profiles/{profileId}/rollback` or `POST /api/v1/admin/login-pages/profiles/{profileId}/restore-original`) with verified snapshot hashes. Isolated router page recovery never modifies financial ledger entries, voucher states, or unrelated router files.
