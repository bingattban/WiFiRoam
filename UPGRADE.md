# Wi-Fi Roam | تجوال واي فاي — Upgrade Guide (`UPGRADE.md`)

## Current status: qualified disposable host execution (Steps 25.4–25.5)

The administration-panel updater and host rollback execution require a fresh verified catalog from the independently provisioned host executor; without it, the HTTP API fails closed and the UI hides unqualified actions. Disposable Linux signed-upgrade and image rollback passed PR #23; migration failure containment and authenticated isolated replay passed PRs #24–25. Production cutover remains unqualified. No production update, migration, or image switch may be inferred from cached version values, test-only coordinator results, caller-supplied checksum pairs, or artifact staging.

The host operator can verify and privately stage an authenticated release package. The trusted owner-controlled signing key is provisioned independently of the package, repository and web UI; signing keys and provider credentials are never shipped. Follow [Step 25.4 authenticated artifact staging](docs/STEP25_4_ARTIFACT_STAGING.md) for the exact manifest and CLI arguments. Use only the approved source SHA, independently verified required CI results and a genuinely authenticated artifact.

- `--dry-run` verifies signature, exact artifact bytes and safe archive layout without publishing staged files or deploying.
- `--stage` creates a private, non-overwriting staged release. The result explicitly states `STAGED_NOT_APPLIED`.
- No arbitrary shell or unrestricted Docker access is exposed through web requests.
- Existing backup and recovery procedures remain independently available for authorized isolated drills.

## Required upgrade acceptance gates

1. Narrow authenticated admin-to-host handoff, supported upgrade path, independently trusted artifact and exclusive update lock.
2. Fresh encrypted backup with independent verification, durable accounting coordination and a new-grant hold that survives interruption.
3. Build and activate the actual approved versioned application images without changing persistent volume identity or exposing the Docker socket to the web app.
4. Execute supported migrations and validate actual deployed identity, service readiness, financial and quota invariants and archive integrity.
5. Record redacted audit and observed results; on failure keep grants held and use the qualified rollback/recovery procedure, not an assumed success.

Use a disposable Linux environment with two actual versioned artifacts, representative persistent data, invalid-artifact and concurrent request rejection, and injected execution failures. No production operation or release acceptance is authorized by a staging result.

## HotSpot Login Page Management separation (OD-20261220-HOTSPOT / LP-03, LP-04)

Application updates never implicitly publish or modify router login pages. Preserve desired and verified observed revisions and deployment history. Any router file change remains separately authorized through the Network Connector.

## Host execution candidate — operator provisioning and acceptance boundary

The new, opt-in Linux executor consumes the existing authenticated staging format. The eligible release is selected by the super administrator from a fresh verified host catalog; the web application has no Docker socket, keys, or arbitrary command interface. Host state and immutable local image identities are persisted outside the application. Steps below are for a separately authorized host operator; do not execute on production based on this development change.

1. Independently verify and sign the installed and candidate releases as documented in the staging guide. Put their `release.tar.gz`, `manifest.json`, and `manifest.sig` in private `initial/` and `candidate/` subdirectories of the inbox. Keep the trust public key and existing backup encryption key separately protected. Use mode 0700 for directories and 0600 for regular files. The installed root must be the exact verified extracted initial release, not a mutable checkout.
2. Install the two reviewed scripts `infra/scripts/host-updater.py` and `infra/scripts/verify-release-artifact.py` at `/opt/wifi-roam-host-updater/` owned by root. Create `/etc/wifi-roam/updater.json` (0600), with absolute paths to existing private directories and files, e.g.:

```json
{"state_dir":"/var/lib/wifi-roam-updater","inbox":"/var/lib/wifi-roam-release-inbox","app_env":"/etc/wifi-roam/app.env","db_env":"/etc/wifi-roam/mariadb.env","backup_key":"/etc/wifi-roam/backup.key","trust_key":"/etc/wifi-roam/owner-release.pub","installed_root":"/opt/wifi-roam-installed","compose_project":"wifi-roam"}
```

3. Run `/usr/bin/python3 /opt/wifi-roam-host-updater/host-updater.py --config /etc/wifi-roam/updater.json --enroll` once after a verified installation. Check actual image identity, source bytes, volume identity and readiness. Install the reviewed service/timer units in `infra/systemd/`; only an authorized operator may enable the timer. A stale or absent catalog disables the panel actions.
4. Select the authenticated candidate in System Updates, then confirm. The panel queues a request, not a success. The executor holds new grants, refuses unresolved sessions, drains accounting, verifies the encrypted backup, switches actual images, executes forward migrations and verifies health/reconciliation before recording a result. Existing persistent volumes are reused. Do not use `down -v`, flush quotas, or restore a snapshot over the active database.
5. A compatible previous image set is exposed for rollback only when the migration tree is identical. A schema-changing failure or interrupted process keeps the durable hold and protected execution state for reviewed recovery/replay; no automatic database rewind, blind `migrate:rollback` or hold release is permitted. The staging CLI does not activate releases. On the verified enrolled host, `update.sh --host-execute --config FILE` or `rollback.sh --process-approved-queue --config FILE` delegates to the same approved queue executor. Either command can process an already authorized update or compatible rollback; neither directly selects a target or bypasses the panel. Router pages remain untouched.

The release job contains one disposable end-to-end signed-artifact upgrade/rollback/failure-preservation scenario. Step 25.6 qualifies these root entry points using the same scenario; new candidate CI is required. Production, physical NAS and off-host recovery acceptance remain independent.
