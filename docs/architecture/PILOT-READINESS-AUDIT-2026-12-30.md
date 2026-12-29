# Pilot readiness audit — 2026-12-30 (Asia/Aden)

**Development base:** `0d550e3cd288e67a69a4f84099c3816577bbbf8d` (PR #101).
Base push [Core](https://github.com/bingattban/WiFiRoam/actions/runs/52617053868) and [Release](https://github.com/bingattban/WiFiRoam/actions/runs/52617053763) reported success. The active [main ruleset](https://github.com/bingattban/WiFiRoam/rules/30819325) requires PRs and status checks. These historical results are not verification of this change.

The 30 phases, 275 canonical steps plus 8 supplements (283 execution steps), previous 45-item closure register, owner decisions, existing layered architecture, identity, accounting and financial invariants remain the basis. Two reference archives were checked for ZIP integrity and their indexes reviewed; no archived test result is counted as a fresh result. This is a targeted risk-based source and repository audit, not a claim that every function or every one of 283 steps has an independent runtime acceptance test.

## Confirmed findings addressed in this candidate

| Priority | Scope | Source-level finding and correction | Qualification |
|---|---|---|---|
| P0 | R-008 / account reactivation | Security-suspended customers could be reactivated with an ordinary reason alone, including by downgrading to administrative suspension. Require authorized ownership-review attestation and evidence reference under the existing status permission; audit the review, reset the identifier and pair throttles without resetting the IP spray protection, preserve wallets, vouchers and revoked sessions. UI does not substitute for server enforcement. | Software tests on candidate required; staff must actually review proof. |
| P0 | R-019 / client config | RADIUS secret staging and backup writes occurred before best-effort chmod, and parser startup exceptions/timeouts could retain failed candidate. Owner-private exclusive file creation, atomic replacement, fail-closed rollback for parser errors; never echo parser output containing credentials. | Does not activate or reload actual daemon; synchronization concurrency, daemon identity and credential lifecycle require further work. |
| P0 | R-020 / grant race | A network/partner suspension after initial lookup could leave a stale active decision; router update could race credential revocation. Recheck exact router identity and lock current parent rows through grant commit, reject reassignment, avoid overwriting revoked state. Existing quota lock ordering and final accounting remain intact. | Deterministic stale-read regression; independent-worker race qualification still required. |
| P1 | R-026 / diagnostics | A staff request could claim a VPN handshake or future timestamp and manufacture ONLINE. Manual contact is an audited assertion only. Store server-time receipt from an admitted RADIUS request with matched source IP; old unverified handshake values are not trusted, and RADIUS receipt never proves actual VPN or subscriber connectivity. Rotation/revocation clears stale contact. | Synthetic internal gateway regression; verified VPN collector and field recovery still open. |
| P0 | R-023 / original HotSpot evidence | Self-supplied JSON with consistent hashes could create QUALIFIED and ORIGINAL_BASELINE. Reject caller discovery; use only injected server connector, require server discovery marker before mutation, and conservatively require legacy requalification without deleting snapshots. Tests use labeled connector fixtures, not claims of physical success. | Production discovery/deployment binding and real device readback remain blocked. |
| P0 | R-032 / backup monitoring | Unsigned fallback status JSON could falsely clear backup alerts; DB status alone could be VERIFIED without matching hashes/timestamps. Treat fallback as informational; require fresh retained local snapshot metadata and matching external digest, provider/file reference and nonfuture verification timestamps for green. | Synthetic metadata regression, not real storage retrieval proof. |
| P0 | 25.4 / release completeness and confidentiality | Signed but incomplete artifact passed without mandatory recovery, deployment and RADIUS files; runtime credentials could enter release/image build context. Require nonempty critical files and executable entrypoints, reject runtime secrets/overrides in package and exclude from tar/Docker build context. | Existing signature/archive tests extended; actual built package and installer/updater required in Release CI. |

## Prior closure register — reconciled at group level

| Items | Evidence / remaining status |
|---|---|
| R-001–003 | Credential mutation and MFA/metrics controls exist in identity services and Step01 tests; current candidate CI required; no claim of exhaustive concurrent security assessment. |
| R-004–006 | Rollout controls remain staged off until live SMTP, approved terms and sign-off; R-006 previously closed not required by owner decision. |
| R-007–009 | Existing lifecycle and recovery paths; reactivation correction above; actual proof process and delivery qualification remain. |
| R-010–012 | Receipt attestation, canonical request replay hash, wallet concurrency tests documented in STEP04; real account/payment acceptance not inferred. |
| R-013–015 | STEP05 records settlement replay and linked late usage; reconciliation, historical upgrade and production-scale benchmarks remain distinct. No changes to tariff, commission or historical allocations. |
| R-016–018 | STEP06 records durable disconnect and wire identities; code exists, real device results not established. |
| R-019–021 | Config durability and grant fencing addressed in candidate; actual per-NAS daemon reload/revocation and protocol/device quota qualification still required. |
| R-022–024 | Real production discovery/deployment interface remains unbound; spoofed caller qualification blocked, but trusted live readback, durable pre-IO job and whole-file inverse restore must still be completed. |
| R-025–027 | Existing configuration review is not transport execution; operator contact no longer claims verified status; actual readback, rollback and recovery collector are open. |
| R-028–030 | 239 ordered route declarations / 219 OpenAPI paths match; 446 reference variants link to live files, not proof of every control. 109 frontend tests, typecheck and build pass locally; no actual full browser-to-Laravel/MariaDB E2E here. 825 baseline formatting warnings, >500 KB main chunk remain. |
| R-031–033 | Backup green gate tightened; roles/capabilities and independent alert delivery still need end-to-end qualification. |
| R-034–036 | Existing protected CI and source/route/visual gates kept intact. Full independent runtime access review, vulnerability analysis, and current traceability acceptance remain; historical results not rewritten. |
| R-037–039 | Controlled staging VPS/TLS, restart/outage monitoring and realistic load benchmarks required. |
| R-040–042 | Live approved SMTP, independently restorable off-host Drive backup and actual RouterOS v6/v7 hardware/CGNAT required. |
| R-043–045 | Owner-approved trial tariff/commission, terms and consent, named pilot networks, stop conditions and final release authorization remain; no public launch. |

## Local checks and limits

- Vitest 109/109, 20 files; TypeScript typecheck, Prettier, ESLint (0 errors; existing warnings), Vite production build.
- Python route and traceability test groups (4 each), OpenAPI 239 operations, Stitch 446 mappings, VIS 30 canonical assets and 35 contrast pairs, RADIUS JSON contract, signed package 10 test methods, production-env checks, shell syntax and static network templates.
- Backup mirror, Restic and binlog fixture checks are local/simulated; not an external recovery certification.
- PHP 8.2 grammar parser checked source files; native PHP, Composer, MariaDB, Docker and FreeRADIUS are not installed in the local review environment. No claim of PHP runtime, Pint, Larastan, container scan, live UDP or full browser E2E success here. All existing GitHub quality and package gates remain mandatory and must run afresh on this PR.
- No production server, router, credentials, merchant payment, legal approval or pilot participants were used. No production or public trial is approved by this audit.

**Verdict:** Development correction candidate only; **NO-GO for actual multi-network pilot** until the unresolved P0 software integration, exact candidate CI, isolated staging and external/owner gates are evidenced. Preserve the existing branch protection; merge only a verified compatible code correction, not a release.
