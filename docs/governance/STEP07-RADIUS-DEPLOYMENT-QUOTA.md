# Closure 07 — RADIUS deployment and quota (partial candidate)

Base: `930a47422b0f6accf57be97d33ea5ba9c90e8bb3` (#79 merged; candidate Core and Release successful). Original canonical requirements: 07.09, 10.04–10.06, 12.05, 12.02–12.04, 15.01–15.10. Closure plan file 09, R-019–R-021. No roadmap IDs replaced.

| Requirement | Current state | Evidence and remaining work |
|---|---|---|
| R-019 | IN PROGRESS | Serialized generation/database snapshot and rollback; private atomic writes, duplicate normalized stanza detection, idempotent sync preserving prior snapshot, exception-safe restoration. Still requires production lifecycle dispatch, daemon-side candidate validation and verified runtime activation/reload (including rotation and revoke), crash reconciliation, and real wire proof. Manual rollback is a file operation only, not authorization to reactivate revoked NAS. |
| R-020 | IMPLEMENTED, CI pending | Authorization reads/locks the current NAS and locks network and partner state inside the same InnoDB transaction prior to grants, including retries. Shared locks preserve concurrency across different NAS. Existing real-MariaDB worker test extended with network and partner suspension barriers, no reservation or first activation after suspension, and trusted accounting/Stop after suspension. No new lifecycle behavior for existing sessions or automatic CoA is asserted. |
| R-021 | IN PROGRESS | Existing 3+2+5 GB, independent credentials, counter and handover cases retained. Local REST JSON contract and shell syntax checked; actual isolated UDP protocol slice and separate physical RouterOS generations not yet verified. |

## Safety boundary
No device contacted and no production operation performed. The existing production compose setup has an app-written and daemon-read-only volume; a successful config file write or even FreeRADIUS -CX is not proof that the running daemon has loaded the exact revision. Do not install Docker socket access into the app, silently restart a live daemon, or claim runtime activation. File-level rollback remains bounded to handled failures; a durable runtime deployment protocol is outstanding. No CI workflow or test gates modified. This partial candidate must remain unmerged until outstanding coding and acceptance gates are handled or explicitly isolated and accepted.

## References
- MariaDB LOCK IN SHARE MODE: https://mariadb.com/docs/server/reference/sql-statements/data-manipulation/selecting-data/lock-in-share-mode
- FreeRADIUS configuration validation limitations: https://wiki.freeradius.org/guide/FAQ
- Canonical v1.4 source bundle SHA256 manifest checked; closure plan 09.

## Local evidence
- `python3 infra/tests/radius-rest-json-contract.py`: 1 passed.
- `bash -n infra/freeradius/verify_protocol_slice.sh`: passed syntax only.
- `git diff --check`: passed.
- PHP, Composer, MariaDB, Docker and FreeRADIUS are not installed in this executor. PHPUnit/Pint/Larastan/real protocol slice not locally executable; rely on actual GitHub CI results for the exact candidate, not a claim of local success.
