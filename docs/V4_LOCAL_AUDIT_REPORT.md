# WiFiRoam — local v4.0 reconciliation candidate
**Date:** 2026-12-24 (Asia/Aden)  
**Input:** WiFiRoam-Phase29-Verified.zip + WiFiRoam-275-Step-Integrated-Safety-and-Screen-Execution-Prompts-v4.0.zip  
**Delivery:** Source archive for owner review. No GitHub write, push, merge, release, live network connection, cloud provisioning, or production data changes.

## Scope and traceability
The supplied v4.0 execution plan was reconciled structurally against the project: 322 input file checksum entries, all 30 phases, 91 parts, 275 sequential canonical IDs, 184 screen cross-references and 160 safety cross-references. No suggested source inspection path was missing. See [V4_STEP_COVERAGE.tsv](V4_STEP_COVERAGE.tsv) and the audit script. These figures measure reference coverage, not 275 independent functional acceptance tests. Baseline historical classifications (214 locally verified, 24 externally gated, 37 prepared/gated) are preserved only as historical evidence, not certified again. The screen and safety reference maps are included in `docs/governance/execution-v4/`; the original detailed prompts remain in the separate owner-supplied archive.

Highest-risk runtime and UI integration paths were inspected across modules, with targeted remediation and regression tests. This is not a comprehensive independent proof of every v4 deliverable or all individual screen variants.

## Remediation
| Area / relevant execution phases | Root cause / risk | Change |
|---|---|---|
| 09 identity and 10 network access | Recovery replay, overly broad access, sensitive provisioning disclosure | Serialized recovery token handling; scoped queries, protected explicit secret reveal; redacted GET preview; consistent server/UI role gates. |
| 12–15 quota, roaming, accounting, RADIUS | Late records could interfere with a new reservation; inaccurate/malformed counters, stale or untrusted closing evidence, repeated session IDs after NAS reboot | Transactional session and accounting guards, signed bounds/normalization, exact session/router evidence linkage and accepted Stop validation; late confirmed usage recorded without releasing twice; enforce 300-second interim; actual radclient testing and safely escaped REST JSON. |
| 16–19 ledger, billing, settlement | Weak request idempotency comparisons, partner totals could imply network balances not supported by evidence | Bind idempotency to actual request inputs; transactional network allocation storage, exact DECIMAL(18,4) sums, scoped network eligibility and payable checks; expose separate partner/network balances and explicit unknowns. |
| 20–22 interface and reports | Mismatched API calls, stale state, action gating and incorrect finance display; PDF runtime failures | Real API contract wiring, robust request states, router provisioning, network settlement allocations, updated UI roles and bilingual messages, safe per-export Chromium temporary directory and configurable executable. |
| 23 HotSpot | Unsafe patch anchors/newlines, input middleware mutating hashed bytes, partial verification, insufficient status length | Preserve exact file bytes, owned markers and baseline roundtrip, verify both deployed files, fail closed for unqualified transport. Additive schema widening preserves safety states. |
| 24 backups and monitoring | Broken receipt generation, missing token refresh implementation, incomplete alert injection | Correct real binlog receipt script, authenticated snapshot anchor and fail-closed validation; refresh tokens under protection; mandatory notification dependency; protected environment checks and targeted notification/recovery tests. |
| 25 deployment and network isolation | Lateral traffic and stale peer routes, runtime version/CI mismatch | Tighten VPN peer/CoA routing and template checks, align Node 22.24.0 and CI dependencies; keep source/release integrity checks. |

### Binding owner payment decision
New payments MUST identify their actual network(s) and amounts. Historic payments are left unallocated, not split or estimated. The migration adds a child table and does not modify historical ledger/payment rows. Per-network balances for ambiguous statements are unknown (null), distinct from zero, and payment attempts on affected statements fail closed pending review. No automated legacy attribution workflow or new customer checkout/refund is introduced. The migration rejects rollback that would delete recorded attribution; an authorized evidence-preserving migration/recovery is required instead. A further review workflow requires supporting evidence and owner-approved policy.

### Upgrade notes
Back up the existing installation and verify restore **before** applying migrations. Tests use a disposable database and do not certify an in-place upgrade on production data. Review the two additive migrations for payment allocations and HotSpot deployment status; the latter refuses a narrowing rollback that would truncate an existing quarantine status. Use the current OpenAPI contract with the coordinated frontend; clients posting payments now must send allocations and authorized secret reveals use POST. Use the pinned Node version in `.nvmrc`, install from the original lockfiles, and configure PHP/Chromium/fonts and scoped backup DB credentials in the real deployment. Do not use disposable test database credentials in production. Chromium retains its original no-sandbox launch option; production isolation and PDF renderer threat model still require operational security review.

## Verification
| Gate | Actual result | Scope |
|---|---|---|
| PHP 8.2.37 / MariaDB 10.11.19, binlog ON | PASS: 171 tests, 2,416 assertions (49.78s; 0 failures) | Complete project backend suite; real fresh test schema, synthetic data; no production DB |
| PHPStan and Laravel Pint | PASS: 0 errors; formatting passed | Entire backend |
| Composer locked dependency audit | PASS: 0 reported advisories, 0 abandoned | Audit data available at test time, not proof of absence of vulnerabilities |
| Node 22.24.0 / npm 10.9.9, npm ci | PASS | Locked install |
| Vitest | PASS: 40 tests, 13 files | Frontend unit/component tests, not full physical browser end-to-end |
| Vue TypeScript / Prettier / Vite production build | PASS | Actual typecheck, formatting, bundled assets |
| ESLint | PASS exit status; 0 errors, 65 warnings | Existing non-blocking warnings remain |
| npm production dependency audit | PASS: 0 reported vulnerabilities | Production dependencies; npm install emitted deprecation warnings |
| OpenAPI route synchronization | PASS: 132 paths, 142 operations | Route inventory, not per-operation live external testing |
| v4 structural traceability | PASS: 275 matched IDs, 0 missing suggested paths | 322 file checksums / 30 phases / 91 parts |
| FreeRADIUS radclient | PASS: 4 tests | Actual client binary; test responder, not physical hotspot/production daemon |
| Arabic/RTL PDF export | PASS | Actual headless Chromium binary used in suite; no external browser service |
| Backup & notification regression | PASS: targeted 8 tests, 214 assertions; also included in final 171 | Real MariaDB dump, encryption, synthetic OAuth/recovery fixtures, no live Google account |
| RADIUS REST JSON; production environment policy | PASS | Regression script checks |
| Release artifact integrity | PASS: 9 tests | Synthetic signed manifest/artifact and adversarial paths |
| Backup mirror and binlog shipping | PASS | Simulated metadata/transport plus real rclone local backend (not Google Drive); authenticated chain and integrity checks |
| Network template verification / shell syntax | PASS | Static template checks and bash syntax; native nft/nginx parsing skipped |

See `docs/evidence/v4-local/` for retained test output and `V4_CHANGE_MANIFEST.tsv` for the original-versus-final source file inventory and hashes. The source ZIP is not a signed deployment release. The sequence of backend runs was 154/171 passed, 165/171 passed, then 171/171 after repairs; the initial unusable database setup run was not a valid functional result. No failed tests were skipped in the final suite.

The full historical test results in the Phase 29 archive are not new evidence. Local tests used synthetic data, real MariaDB, actual headless Chromium and radclient where identified; mocked RouterOS/Google Drive adapters do not qualify physical or external behavior. Test failures were investigated and repaired rather than skipped. Original lockfiles retained.

## Outstanding / release gates
- Live RouterOS v6/v7, actual HotSpot file transport/install/restore, real roaming under network partitions, CGNAT and VPN topology, actual RADIUS server deployment/CoA, throughput/concurrency and field quota enforcement.
- Physical devices, live Google Drive OAuth/account and restore, isolated production-like full recovery + measured RPO/RTO, live VPS/TLS, external capacity tests and Docker/Compose end-to-end. Static firewall/Nginx checks do not replace native parsers and deployment tests.
- A full independent screen-by-screen visual/accessibility/mobile E2E review against every v4 screen prompt and complete 275-step functional acceptance is not certified by this review. Existing lint warnings and deprecated package notices need maintenance review.
- Owner commercial/legacy attribution evidence, legal license approval and release acceptance. No remote CI or protected-branch verification attempted by request; this is not a signed production release.
- The archive deliberately omits generated dependencies, logs, test database, secrets and build outputs. Install using the documented lockfile workflow.

**Status:** Local remediation candidate; see verification table above. Do not treat the archive as production-qualified until remaining gates have passed.
