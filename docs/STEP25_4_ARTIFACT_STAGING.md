# Step 25.4 — authenticated artifact staging (development, not an upgrade)

Current component verifies and stages the actual release archive. The previous update CLI and HTTP path could report success without replacing the application bytes. They are now fail-closed for real execution. Existing test-only policy simulations are retained but are not evidence of a deployed update. Rollback button, HTTP action and legacy host CLI are unavailable until the corresponding executor is qualified. The rollback CLI rejects even dry-run execution with `HOST_ROLLBACK_NOT_QUALIFIED` (exit 78) instead of claiming a successful simulated rollback; reconciliation/hold handling remains separate. The isolated recovery runner is unchanged.

## Trust boundary

The deployment operator must obtain the immutable package from the approved GitHub repository workflow, independently check exact source commit, successful Core/Release checks and digest, and sign an explicit manifest using an independently controlled release-signing key (RSA with SHA-256 or appropriate supported key). No private signing key in GitHub or the application. Only the owner's independently provisioned public key is trusted on the host, owned by the operator and not group/world writable. The key option is for the privileged host operator, never HTTP input.

Manifest schema v1: JSON keys `schema` (1), `repository` (https://github.com/bingattban/WiFiRoam), `version`, `release_tag` (v + version), `source_sha` (40 lowercase hex), `artifact_sha256` (64 lowercase hex), `artifact_size` (actual bytes). Sign the exact manifest bytes. Checksum alone or a caller-supplied issuer is not provenance. No real signature or release publication has been made by this work.

```bash
./update.sh --release-tag v1.0.0-alpha.2 --source-sha APPROVED_40_HEX_SHA --artifact /secure/package.tar.gz --manifest /secure/manifest.json --signature /secure/manifest.sig --trust-key /secure/owner-release.pub --stage-dir /secure/staging --dry-run
```

Use an existing operator-owned mode 0700 staging directory. Replace placeholder SHA with the actual approved source. With `--stage` instead of `--dry-run`, the verified archive and manifest are staged privately without executing code or overwriting an existing release. Stage directories are not live deployments. Archive extraction rejects paths outside release layout, links, duplicate entries, forbidden secret paths, missing components and size overflows; the archive is copied and checked before extraction. Staging reports NOT_APPLIED. Never execute an untrusted staged script.

Pending before step acceptance: narrowly scoped host executor/authorized panel handoff; real fresh pre-update encrypted backup and verification; quiesce new grants, durable accounting coordination, versioned Compose images and actual migration/health/reconciliation; preserve records and rollback boundary. Test with two real versioned packages and injected failure/concurrency. No router page deployment, no production or external qualification.

Sources: https://docs.python.org/3/library/tarfile.html and https://docs.openssl.org/master/man1/openssl-dgst/. CI uses ephemeral test signing keys solely for exercising verification; they are never production release authority.
