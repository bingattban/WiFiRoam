# Payment evidence scanning — local remediation (013)

Production intentionally fails closed if malware scanning is disabled, unavailable, busy, stale, or unsuccessful. Laravel defaults to scanning in production. Pending or historic evidence whose original or independently appended scan proof is not CLEAN cannot be downloaded or used for a new approval in production. Already-approved idempotent replays remain unchanged. No financial records or historical evidence may be deleted or marked CLEAN manually.

The PHP image contains ClamAV and freshclam; the production app service mounts the named signature volume read-only. This is not a deployed or qualified scanner. Before enabling the wallet evidence route in a pilot, operations must provision, verify and maintain the signature database. Keep its write access limited to an isolated scanner-update process with no wallet credentials. Determine the actual volume and app image from the approved Compose project, not from a guessed production name. Use the approved release image with **no application env file** and an isolated update container, mounting only the signature volume read-write and passing freshclam as entrypoint. Validate owner/permissions and that the non-root app can read the database. Do not mount application storage or customer attachments into the updater.

## Runtime safeguards

- Each actual scan must supply a verifiable ClamAV database version and UTC build date no more than seven days old, using the same scanner as the file scan. Unknown output, missing signatures, invalid/future time or expiry blocks acceptance. Confirm real supported `clamscan --version` output on the release image before pilot.
- The command-line scan uses supported Bookworm options to alert on encrypted, broken and over-limit files, with 5 MiB file/20 MiB expanded scan ceilings, 10-second scanner limit and 15-second process timeout. Source: https://manpages.debian.org/bookworm/clamav/clamscan.1.en.html. FreshClam signature maintenance: https://docs.clamav.net/manual/Usage/SignatureManagement.html.
- One shared cache lock (60-second expiry) bounds simultaneous malware scan processes. Production requires an approved shared database/Redis/Memcached cache store, not per-process array cache. Busy scanners fail closed with a retry message; no fallback to skipped scan. Initial evidence scanning now occurs before the wallet/recharge transaction; DB identity/active state is rechecked during persistence. The verified byte batch is single-use. Rollback compensation removes files only when the DB confirms their metadata did not commit; an ambiguous commit retains private bytes for recovery. The stored bytes are SHA-256 checked before/after inspection.
- Max 5 MiB/file, up to 10 files per request (application defaults to 5), 64 MiB total HTTP/PHP payload for the two upload routes. PHP admits one sentinel eleventh multipart file solely so the application can reject requests exceeding ten rather than silently truncating them. Other request limits remain unchanged. Monitor signature age, update failures, scan latency, CPU/RAM and lock contention. A dedicated authenticated daemon may be necessary at high volumes; do not remove the cap without load proof.

## Recovery of existing unscanned attachments

The new migration adds `customer_wallet_recharge_evidence_rescans` with a unique evidence FK and checksum. This clean receipt can only be created by the actual scanner on the original verified bytes. The original evidence status, SHA-256, storage path, financial approval and balance remain immutable; failures are audited. The original status and rescan UTC time are visible in evidence listing metadata.

In an isolated/test environment first, authorized release operators with existing protected server-shell access can execute one explicit UUID per change record:

```sh
php artisan wifi-roam:rescan-recharge-evidence '<existing-evidence-uuid>' --change-reference='<approved-change-reference>'
```

This is an operational CLI, not a public/customer/admin HTTP action. The host audit trail identifies the operator; app audit records a system-operator action and change reference without inventing a user identity. Use only a nonsecret ID in the change reference. An already clean proof is idempotent; an invalid, deleted, oversized, tampered or infected file is not released. On failure, retain the original attachment for investigation; do not change status manually, do not bypass or create a financial record. The migration rollback refuses removal after a clean rescan receipt exists.

Actual qualification still required: Compose build; real ClamAV database, genuine EICAR fixture in an isolated test; fresh/stale DB behavior; scanner concurrency and timeout; real Nginx/PHP multipart requests; DB migration, storage/financial consistency, backup/restore and legacy rescan tests on real MariaDB 10.11.19. The unit/feature fixtures exercise subprocess status protocol but cannot certify malware detection. No live signatures or server changes have been made.
