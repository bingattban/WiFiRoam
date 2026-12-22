# Wi-Fi Roam | تجوال واي فاي — Upgrade Guide (`UPGRADE.md`)

## Current status: artifact verification and staging only (Step 25.4)

The administration-panel updater and host rollback execution are **not qualified**. The real update API fails closed with HTTP 503 (`HOST_UPDATER_NOT_QUALIFIED`); the UI hides unqualified actions. No production update, migration, or image switch may be inferred from cached version values, test-only coordinator results, caller-supplied checksum pairs, or artifact staging.

The host operator can verify and privately stage an authenticated release package. The trusted owner-controlled signing key is provisioned independently of the package, repository and web UI; signing keys and provider credentials are never shipped. Follow [Step 25.4 authenticated artifact staging](docs/STEP25_4_ARTIFACT_STAGING.md) for the exact manifest and CLI arguments. Use only the approved source SHA, independently verified required CI results and a genuinely authenticated artifact.

- `--dry-run` verifies signature, exact artifact bytes and safe archive layout without publishing staged files or deploying.
- `--stage` creates a private, non-overwriting staged release. The result explicitly states `STAGED_NOT_APPLIED`.
- No arbitrary shell or unrestricted Docker access is exposed through web requests.
- Existing backup and recovery procedures remain independently available for authorized isolated drills.

## Requirements before real upgrade activation

1. Narrow authenticated admin-to-host handoff, supported upgrade path, independently trusted artifact and exclusive update lock.
2. Fresh encrypted backup with independent verification, durable accounting coordination and a new-grant hold that survives interruption.
3. Build and activate the actual approved versioned application images without changing persistent volume identity or exposing the Docker socket to the web app.
4. Execute supported migrations and validate actual deployed identity, service readiness, financial and quota invariants and archive integrity.
5. Record redacted audit and observed results; on failure keep grants held and use the qualified rollback/recovery procedure, not an assumed success.

Use a disposable Linux environment with two actual versioned artifacts, representative persistent data, invalid-artifact and concurrent request rejection, and injected execution failures. No production operation or release acceptance is authorized by a staging result.

## HotSpot Login Page Management separation (OD-20261220-HOTSPOT / LP-03, LP-04)

Application updates never implicitly publish or modify router login pages. Preserve desired and verified observed revisions and deployment history. Any router file change remains separately authorized through the Network Connector.
