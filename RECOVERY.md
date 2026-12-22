# Wi-Fi Roam | تجوال واي فاي — Rollback & Recovery Guide (`RECOVERY.md`)

This runbook defines the required safe rollback and database recovery boundaries for **Wi-Fi Roam | تجوال واي فاي** (Step 25.5; A41).

**Current qualification status:** Step 25.4 compatible image rollback and readiness-failure reversal passed the real disposable signed-release scenario (PR #23, candidate `638d472631c948719ff8fecbc9ea479b91b51a7d`, [Linux Release evidence](https://github.com/bingattban/WiFiRoam/actions/runs/51048389630), merged `1c1cd9e274efeecf2c3332a00595bb2cc29e3084`). The new Step 25.5 failure-containment candidate is being qualified in the same test. The legacy shell rollback and live schema restoration remain blocked. Independent encrypted backup and isolated replay procedures are in [Backup and Recovery](docs/BACKUP_AND_RECOVERY.md) and [Operations Runbook](docs/OPERATIONS_RUNBOOK.md). No production restore or cutover is qualified.

## 1. Mandatory Distinction: Image Rollback vs. Schema Recovery

| Operation | Database State | Permitted When | Prohibited When |
| --- | --- | --- | --- |
| **Image Rollback** (`IMAGE_ROLLBACK` / `--mode image`) | Preserved as-is (no restore) | Host catalog has independently verified prior images and identical migration history | An irreversible or incompatible schema migration has already run (`SCHEMA_INCOMPATIBLE_FOR_IMAGE_ROLLBACK`) |
| **Schema / DB Recovery** (`SCHEMA_RECOVERY` / `--mode schema-recovery`) | Restored from verified AES-256 encrypted backup | Separate reviewed recovery procedure with authenticated snapshot, replay, grant hold and reconciliation; not a CLI flag or HTTP claim | Blind rollback when post-backup spent quota (`accepted_usage_records`, `roaming_sessions`) or posted payments (`journal_entries`, `settlement_payments`, `sales_orders`) exist (`ROLLBACK_DENIED_INTERVENING_ACTIVITY`) |

## 2. Application Image Rollback (Schema-Compatible)

Use the previous verified release in the restricted administration panel when offered by the enrolled host. The host checks identical migration files, real image IDs, persistent volume IDs, verified encrypted backup and service health. A Compose restart with a caller-provided tag is not evidence of rollback. Missing or incompatible prior images are not selectable.

## 3. Approved Schema / Database Recovery Boundary

Do not use the unqualified rollback CLI or HTTP API as a database restoration procedure. Rehearse independent authenticated backup restoration and point-in-time recovery using the isolated runner in [the operational runbook](docs/OPERATIONS_RUNBOOK.md#3-strict-recovery-dependency--restore-order-248--249). Never perform a live schema restore without separate explicit authorization and a reviewed recovery plan.

- Hold new grants and affected payouts until safe reconciliation; preserve durable accounting and verified post-snapshot binary logs.
- Restore only independently verified encrypted backups and replay the authenticated log chain to the reviewed terminal checkpoint, not arbitrary files.
- Verify existing ledger, quota, active session and archive invariants with the documented recovery-state verifier in the isolated environment.
- The production HTTP hold-release action refuses release: invariant checking alone is not proof of replay or a safe cutover. The host also refuses its ordinary completion receipt for a schema-failure run.
- When schema migration or activation with changed migration history fails, the host preserves the independent run UUID, old/new artifact identity and migration digests, and the encrypted verified snapshot UUID/SHA before any DDL. The executor keeps the operation pending review and stops the admission and worker edge. It makes a best-effort application audit record (`HOST_SCHEMA_RECOVERY_REQUIRED`); missing application receipt does not clear the protected host record.
- The privileged operator obtains read-only evidence using the reviewed host script and its existing private config:

```bash
python3 /opt/wifi-roam-host-updater/host-updater.py --config /etc/wifi-roam/updater.json --recovery-status
```

  A schema failure reports `schema_recovery_required`, verified backup reference, migration identities, and independently observed edge state. Unknown/false edge status is an incident, not success. Do not delete the host state file, flush the database cache, start admission/settlement services, or retry the updater to bypass the hold. No automatic rewind, release or cutover is implemented.
- Preserve the failed database and its binary logs, independently authenticated snapshot triplet, trusted terminal/log manifest and separate host evidence. Rehearse on a fresh isolated database, never the live volumes. Produce a reviewed migration repair or compatible schema plan; replay only the authorized authenticated business events, including all intervening usage, journals, payments and page metadata, through the approved terminal. If any event cannot safely replay against the target schema, retain the hold and resolve it explicitly; do not discard intervening transactions. Check resulting quota bounds and exact consumption, balanced immutable ledgers, archive hashes, page metadata, schema identity and readiness. An invariant pass alone does not prove all events recovered. The protected pre-upgrade backup is not a license to overwrite later data.
- The existing CI scenario extends its actual image rollback with a signed disposable MariaDB migration that commits DDL and synthetic post-backup quota and ledger changes before failing. It must observe the hold, stopped services, retained activity/page records, denied host/API receipts and denied automatic resume. The separate existing authenticated isolated restore/replay scenario remains mandatory. Full schema-changing cutover and independently measured external recovery are not claimed by these tests.

## 4. HotSpot Login Page Rollback Boundary (`OD-20261220-HOTSPOT` / `LP-04`, `LP-05`)

- **Separate Application vs. Device Rollback**: Rolling back the central application image (`IMAGE_ROLLBACK`) or recovering the database (`SCHEMA_RECOVERY`) never writes to routers or overwrites original local HotSpot templates (`device_login_pages_touched: false`). Any application rollback requesting router-page changes must be rejected separately when a qualified host executor becomes available. A compatible host image rollback never writes to router files; schema recovery and router-page rollback remain separate operations.
- **Per-Router Non-Destructive Recovery**: To roll back a specific router's login page revision or restore its original local template, use the dedicated per-router Login Page Management endpoints (`POST /api/v1/admin/login-pages/profiles/{profileId}/rollback` or `POST /api/v1/admin/login-pages/profiles/{profileId}/restore-original`) with verified snapshot hashes. Isolated router page recovery never modifies financial ledger entries, voucher states, or unrelated router files.
