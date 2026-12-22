# Wi-Fi Roam (تجوال واي فاي) — Project Status

- **Repository**: `https://github.com/bingattban/WiFiRoam` (`wifi-roam`, Owner: `bingattban`, Visibility: `public`)
- **Default Branch & Bootstrap Record (Step 00.6)**: `main` — initial repository bootstrap merged via PR #1 (`37766c10fbe0fd025273cb3e9fcbc3089bb5c493`, under bootstrap exception `05.7`). Live GitHub branch protection & required check bindings (`Linux Core CI` + `Linux Release Pipeline`) are `AWAITING VERIFICATION ON GITHUB` (sandbox has no remote GitHub write/admin credentials).
- **Authoritative Governance Baseline (Exact Versions — Step 00.7)**:
  - Technical Specification: `v2.3`
  - Master Development Roadmap: `v2.3`
  - Mandatory AI Development Rules: `v2.3`
  - Approved Owner Decisions: `EN v1.2` (`OD-20261220`, `OD-20261220-HOTSPOT`)
  - HotSpot Page Management Specification: `EN v1.1` (`LP-01`–`LP-07`)
  - Execution Package & Detailed Implementation Guide: `EN v1.4`
- **Authorized Delegation Boundary**: Phases `00`–`29` (`30` phases, `91` parts, `275` canonical steps) authorized for local audit, remediation, integration, automated verification, and safe local preparation; NO unauthorized remote GitHub mutations, paid cloud provisioning, live router changes, or commercial launch.
- **License Status**: Draft Owner-Controlled Source-Available (`All Rights Reserved`, NOT MIT) per `ADR-008` — `LICENSE` and `NOTICE` prepared as `DRAFT`, awaiting final owner legal sign-off before qualifying release publication.

## Status Breakdown (Honest Classification — All 275 Canonical Steps)
| Classification | Step Count | Scope |
|---|---:|---|
| `COMPLETED_AND_VERIFIED_LOCALLY` | 196 | Phases `00` (local governance/docs/templates `00.2`, `00.4`, `00.5`, `00.7`), `01`–`14`, `16`–`22` — implemented and verified locally against live MariaDB 10.11.19, PHPStan, Pint, Vitest, ESLint, Prettier, `vue-tsc`, and Vite production build |
| `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` | 42 | Phases `00.1`/`00.3`/`00.6` (GitHub remote verification, `LICENSE`/`NOTICE` sign-off, branch protection), `15` (real `radclient` + 300s interim verified locally; physical MikroTik lab pending), `23` (HotSpot Login Page Management `LP-01`..`LP-07` + Router-Detail integration + RouterOS templates verified locally; physical RouterOS v6/v7 pending), `24` (ADR-013 encrypted MariaDB backup, binlog shipping, Google Drive OAuth & isolated RPO/RTO drill verified locally; live Google OAuth credentials pending), `25` (updater on-disk SHA-256 verification & rollback verified locally; live VPS & GitHub CI pending) |
| `PREPARED_LOCALLY_GATED` | 37 | Phases `26`–`29` — complete capacity/hardening/deployment/pilot/release runbooks and `infra/cloud/vps-preflight-check.sh` prepared under `docs/phases-26-29/`; gated on VPS provisioning, domain/TLS, physical MikroTik hardware, commercial rates, and owner release sign-off |

## Phase-by-Phase Register (`00`–`29`, Traceable to `docs/TRACEABILITY_MATRIX.md`)
| Phase | Name | Steps | Current Status | Key Dependency / Gate |
|---|---|---:|---|---|
| `00` | Repository Foundation | 7 | `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` (`00.2/00.4/00.5/00.7` local PASS; `00.1/00.3/00.6` GitHub/LICENSE pending) | Owner `LICENSE`/`NOTICE` sign-off + GitHub push/protection |
| `01`–`05` | Requirements, Reference Analysis, Business Rules, Architecture, Database Design | 45 | `COMPLETED_AND_VERIFIED_LOCALLY` | Governed by v2.3 / EN v1.4 |
| `06`–`09` | Dev Environment, CI & RADIUS Proof, Shared Core, Identity & Security | 35 | `COMPLETED_AND_VERIFIED_LOCALLY` (remote GitHub Actions CI `AWAITING PUSH`) | `06.4` pinned lockfiles; MariaDB 10.11.19 live |
| `10`–`14` | Partners/Networks, Packages/Vouchers, Quota Engine, Roaming/Sessions, Accounting | 42 | `COMPLETED_AND_VERIFIED_LOCALLY` | `12.5` InnoDB locking before `12.2`–`12.4`; 300s interim |
| `15` | FreeRADIUS & MikroTik Integration | 10 | `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` | Real `radclient` PASS locally; physical v6/v7 pending |
| `16`–`19` | Financial Ledger, Billing, External Sales/Agents/Rewards, Settlement & Archive | 37 | `COMPLETED_AND_VERIFIED_LOCALLY` | `ADR-009`/`010`/`011` enforced; commercial rates pending owner |
| `20`–`22` | Design System, Dashboards & Portals, Notifications/Reports/Exports | 28 | `COMPLETED_AND_VERIFIED_LOCALLY` | Vue 3/TS + LP-01 Router Detail + live Backup status PASS |
| `23` | Security, Quality & Integration Review (incl. LP-01..07) | 10 | `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` | Software PASS; physical RouterOS v6/v7 qualification pending |
| `24` | Monitoring, Backup & Recovery (ADR-013) | 10 | `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` | Local encrypted drill PASS; live Google Drive OAuth pending |
| `25` | Installer, Updater & Release Packaging | 10 | `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` | Local SHA-256 updater/rollback PASS; GitHub Release CI pending |
| `26`–`29` | Cloud Infrastructure, Deployment, Field Testing & Pilot, Production Release | 37 | `PREPARED_LOCALLY_GATED` | VPS/TLS, physical MikroTik lab, pilot consent, owner launch sign-off |

## Pending Owner Decisions & External Blockers
1. **Final Legal `LICENSE` & `NOTICE` Sign-Off (ADR-008)**: Review and approve the draft Owner-Controlled Source-Available `LICENSE` and `NOTICE`.
2. **Commercial Tariff & Commission Rates (ADR-009 / ADR-010)**: Approve initial per-GB partner tariffs, platform commission rules, and agent commission rules (none are hardcoded).
3. **Deferred Package Models Activation (ADR-012)**: `TIME_ONLY` and `DATA_UNLIMITED` remain disabled/fail-closed by default until owner commercial approval.
4. **Google Drive OAuth 2.0 Credentials (ADR-013)**: Provide Google Cloud OAuth Client ID, Client Secret, and Redirect URI (`drive.file` scope) to qualify live external backup uploads.
5. **Cloud VPS, Domain & TLS Provisioning (Phase 26)**: Approve VPS provider, region, static IP, and domain name.
6. **Physical MikroTik RouterOS v6 & v7 Hardware Lab (Phases 15, 23, 27, 28)**: Qualify WireGuard/IKEv2 tunnels, RADIUS 300s interim accounting, CoA Disconnect, and HotSpot Login Page patching on real routers.
7. **GitHub Remote Push, Branch Protection & CI/CD Qualification (Steps 00.3, 00.6, 25.10)**: Push reconciled codebase to `bingattban/WiFiRoam`, verify `main` branch protection, and confirm green GitHub Actions `Linux Core CI` + `Linux Release Pipeline` on the exact candidate SHA.

## Freshly Executed Local Verification Gates (2026-12-20)
- **PHPUnit (live MariaDB 10.11.19)**: `123/123` tests passed (`1689` assertions, `0` errors/failures).
- **Larastan / PHPStan**: `0` errors (`104/104` files).
- **Laravel Pint**: `PASS` (`202` files).
- **Vitest**: `12/12` test files passed (`34/34` tests).
- **`vue-tsc --noEmit`**: `0` errors; **ESLint**: `0` errors; **Prettier**: `PASS`; **Vite Build**: `PASS`.
- **Shell Scripts & Templates**: `bash -n` PASS on all scripts; `infra/network/verify-templates.sh` `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Live Encrypted Backup Drill**: `infra/scripts/backup-mariadb.sh` passed against live MariaDB 10.11.19 (`AES-256-CBC-PBKDF2`, SHA-256 verified, Asia/Aden + UTC naming, off-server mirror synced).
- **Secret Hygiene Scan (Step 00.5)**: Zero leaked private keys, live tokens, or populated `.env` secrets in source.

## 2026-12-22 scoped integration candidate (Phase 24 / Step 25.1)

- Prior broad draft PR #19 remains unchanged; this candidate extracts the presently software-verified recovery and production Compose scope, excluding new onboarding, design, updater and installer changes.
- Phase 24: external Google Drive account, off-host RPO/RTO, and operational acceptance remain pending. The owner authorized software progress before external qualification. Step 25.1: require fresh Linux Core and Release on this candidate; prior runs on 0b7554f are not transferable to this exact diff.
- Phase 25.2–25.10: do not infer qualification from historical alpha evidence. Protected bootstrap, real install, upgrade and rollback require explicit verification.
- Merge only following strict protected required status checks and current-base verification. No commercial or production authorization.

## 2026-12-22 protected integration evidence

- PR #20 merged as `4764b03cf6ca2d9df23c19cdc83df6e2bf0dd826`; five configured required checks passed, main Core 50958834358 and Release 50958834361 succeeded. Phase 24 software recovery and Step 25.1 Compose integrated; external provider, representative off-host RPO/RTO and device qualification pending.
- PR #21 merged as `98991dfa0258051b544b82095fcdd0b41af2afa0`; exact candidate `2652eb115f4d844c277976fbeb3f650bf4b37dbf`, repeated Core 50959665969 and Release 50959665966 passed, no protection bypass. Main post-merge workflows 50960724477/50960724451 started. Step 25.2 integrated; installation acceptance remains separate.
- PR #22 initial candidate `3617fcf4eba2e2b39117f7a95b75e6dc3e30f8c7`, Core 50959705190 passed (135 tests/1961 assertions); Release 50959705300 demonstrated real clean install and deterministic repeat, but failed interruption diagnostic assertion. The installer now explicitly reports service startup failure and test checks the stage and recovery; fresh exact-candidate qualification required. Do not claim full Step 25.3 completion. Broad draft #19 remains unmerged.

## 2026-12-22 installer integration and updater development

- PR #22 merged as `b0fb3bb4cb4f93488f3bb49227180d70bd63c70b`, exact candidate `5533fae06dceeac6cc264e6e427c8e85ef2d70ef`; Linux Core 50961022020 and Release 50961022003 passed. Actual clean install, repeat, HTTP port collision rejection and explicit resume passed. Main workflows 50962645844/50962645797 started. No external provider qualification.
- Step 25.4 development: independently signed artifact verification and private staging only, fail-closed old live updater/rollback path. Real host executor, fresh verified backup, actual image switch/migrations/recovery acceptance pending. No Phase 25 completion.

## 2026-12-22 Step 25.4 candidate CI correction

- PR #23 candidate `f56214a6e160ba07f1b52273a4de4f8ee0594a55`: PR Core 50963454165 and Release 50963454160 failed before packaging. Core script/template/secret checks, including signed staging, passed; Larastan found an unreachable migration branch after the unit-test-only guard, and Prettier rejected the updater panel formatting.
- Remove the unreachable production migration path from the test-only coordinator and its redundant zero exit-code comparison; preserve the fail-closed host qualification guard and reconciliation. Normalize the shortened status badge to the existing Prettier format. Require fresh Core and Release on the corrected exact candidate. Step 25.4 stays in development until actual narrow host execution and upgrade qualification are evidenced.

- Correction candidate `9a7d4d0827dfecdfccb945a71d74e3a43f10fb7a`: all three PR Core jobs (50965406519) passed, including Larastan, PHPUnit, Prettier, frontend build and signed artifact staging; Release 50965406550 was still verifying before packaging at review. Those results are not transferable to the next commit.
- Safety review: the old host rollback CLI could report a Compose restart as image rollback or call snapshot restore without qualified replay/recovery. Blocked all CLI execution until Step 25.5 qualification (exit 78), leaving the independent isolated recovery runner intact; corrected UPGRADE.md, RECOVERY.md and staging instructions. One existing-suite boundary test exercised image/schema requests including dry-run; local PASS. Fresh required CI remains mandatory.

## Step 25.4 host execution candidate (2026-12-22)
- New host queue, signed release catalog, actual Compose activation and encrypted pre-update backup; compatible image rollback without rewinding MariaDB. Durable hold on unresolved/unsafe state.
- Release qualification: one disposable signed-package HTTP-to-host upgrade/rollback/failed-readiness scenario with real persistent quota and ledger checks. Pending candidate CI; no claimed production or phase acceptance.
- Sources: Docker Compose `up` and `run` official CLI references (https://docs.docker.com/reference/cli/docker/compose/up/ and https://docs.docker.com/reference/cli/docker/compose/run/), approved Step 25.4 and existing backup/recovery contracts.


## Step 25.5 — migration failure containment candidate (2026-12-22)

- Step 25.4 exact candidate `638d472631c948719ff8fecbc9ea479b91b51a7d` merged as `1c1cd9e274efeecf2c3332a00595bb2cc29e3084` (#23). Core PR/push and Release PR/push passed; actual upgrade, compatible image rollback, readiness failure and quota/ledger preservation: [PR Release 51048389630](https://github.com/bingattban/WiFiRoam/actions/runs/51048389630), artifact 17544375249. This is disposable Linux evidence, not production qualification.
- Step 25.5 candidate retains independent recovery identity and phase before DDL, explicitly blocks host/API release after a schema failure, verifies edge shutdown and provides read-only host recovery status. It preserves the failed database and all post-backup data. No schema rewind or operator bypass. Extend the existing host smoke scenario for migration failure with real committed disposable changes and page metadata; keep the existing authenticated isolated snapshot/replay gate. CI results pending on the exact candidate, no claim of real external or schema cutover qualification.
- Sources: approved 25.5 (A41, LP-04/LP-05); [Docker Compose ps](https://docs.docker.com/reference/cli/docker/compose/ps/); [MariaDB implicit commits](https://mariadb.com/docs/server/reference/sql-statements/transactions/sql-statements-that-cause-an-implicit-commit). Recovery procedure: RECOVERY.md.

## Step 25.5 — authenticated schema recovery candidate (2026-12-22)

- PR #24 merged as `64e7e675d2fa063037293fc42992b7c917095a06` (tested head `f851cdfce9efc68a9b70285b6edc6817a2e97103`, integration tree `e178a036fa9dc7ac79690e528d795cd40ca1c136`). Core PR 51057998629/push 51057956570 and Release PR 51057998672/push 51057956796 passed; release job 157649044290 demonstrated retained post-backup quota/ledger and page records, denied grants/resume and stopped edge after real non-atomic DDL failure. Prior main Core 51056530594/Release 51056530698 passed.
- Recovery extension: fresh production Compose keeps durable ROW/FULL binlogs with no unverified automatic expiry, installer provisions distinct scoped dump credentials, snapshot verification returns the authenticated checkpoint, and the host prohibits schema change without durable log settings and valid checkpoint. Existing installation upgrades requiring schema changes are blocked until recovery prerequisites are configured and verified.
- Reuse the existing signed-host smoke scenario to archive actual closed failure logs, restore the exact pre-migration snapshot and replay to a separate disposable server, verify financial/page fingerprints and recovery hold, then remove only the known empty lab DDL marker and reconcile again. CI pending on this exact candidate; no live cutover, provider, off-host shipment or RPO/RTO qualification claimed.
- Sources: Step 25.5 (A41/LP-04/LP-05); MariaDB [row binlog events](https://mariadb.com/docs/server/server-management/server-monitoring-logs/binary-log/row-binlog-events), [mariadbd options](https://mariadb.com/docs/server/server-management/starting-and-stopping-mariadb/mariadbd-options), [mariadb-binlog](https://mariadb.com/docs/server/clients-and-utilities/logging-tools/mariadb-binlog/using-mariadb-binlog); existing authenticated PITR runner.

### Step 25.5 / PR #25 — binlog-enabled trigger DDL correction

- Candidate `2991a3031722741c6d73f3c6c993d22474e2a5ee`: both Core runs 51063666188 and 51063718621 passed; Release candidate verification passed, but both Release package jobs (51063666202 and 51063718608) failed at actual production Compose boot, not recovery replay. MariaDB returned SQLSTATE HY000 / 1419 for `DROP TRIGGER IF EXISTS trg_statement_archives_no_update` with binary logging enabled and the intentionally non-SUPER application identity. Main base `64e7e675d2fa063037293fc42992b7c917095a06` passed Core 51062206739 and Release 51062206882.
- Correct installation and schema-changing signed host activation with a bounded trigger-DDL policy window while the admission/worker edge is stopped. Durable ROW/FULL binlogging remains enabled; root authenticates only inside the DB container via socket, no SUPER grant or persistent trust flag. Restore and verify the closed policy in shell EXIT/Python finally; if interrupted, the next host invocation closes the flagged window without resuming DDL. The new Compose test uses the same installer helper and checks both immutable archive triggers and the closed policy. The existing host recovery test checks the failure hold, closed policy and trigger definer parity in the isolated target, using a newly generated scoped target application identity rather than root for app reconciliation. Verification pending on the corrected candidate; no live cutover.
- Official references: [MariaDB error 1419](https://mariadb.com/docs/server/reference/error-codes/mariadb-error-codes-1400-to-1499/e1419), [binary logging of stored routines](https://mariadb.com/docs/server/server-usage/stored-routines/binary-logging-of-stored-routines).

### Step 25.5 / PR #25 — normalized binlog policy gate

- Corrected candidate `2ff33472ec7cc46921a6d0c18f07e0422744aef0`: Core PR 51066938005/push 51066926713 passed, both Release verify-candidate jobs passed, but package jobs 157679355360/157679405472 (runs 51066937902/51066926669) stopped at production Compose boot immediately after MariaDB became healthy and before migration output. No 1419 trace or recovery execution on this candidate; the old silent CLI-string assertion made the actual observed variable value unavailable.
- Replace string concatenation/equality of mixed MariaDB system-variable types with named `information_schema.GLOBAL_VARIABLES` queries and normalized ON/OFF or 1/0 values. Require all four actual durable binlog settings and verify the trigger policy independently after each SET. Preserve strict fail-closed migration window, installer, and host recovery boundaries. Diagnostic output is restricted to four non-secret server variables or stage codes; use the existing Compose and host smoke checks rather than a new suite. Fresh exact-SHA Linux verification pending.
- Source: MariaDB [Replication and Binary Log System Variables](https://mariadb.com/docs/server/ha-and-performance/standard-replication/replication-and-binary-log-system-variables) and `GLOBAL_VARIABLES` metadata (MariaDB 10.11).


## Step 25.6 — canonical deployment entry point preparation (2026-12-22)

- PR #25 merged `65d66e6c72e619f7abef32a10e529b56a13abf0c` from `3902b09fbed6c0a6b0ad1b97b7680ce412284da2`. Core PR 51073484442/push 51073470352 and Release PR 51073484438/push 51073469891 passed. Artifact 17553987954; Release job 157702349040 recorded authenticated replay and isolated repair, with the source retained and grant hold unchanged. Main tree matches candidate; post-merge Core 51078067878 and Release 51078067648 require confirmation.
- Step 25.6 preparation: root restore delegates only to strict authenticated isolated PITR, root update/rollback explicitly delegate to the enrolled authorized host queue, and local healthcheck requires an authenticated query instead of a skippable ping. CLI backup rejects unexpected arguments. Existing disposable release and backup/restore tests are extended to execute the root entry points, without new production authorization. Fresh exact-candidate CI and actual lab proof pending; no production cutover, external provider or off-host RPO/RTO claim.
- References: approved Step 25.6, MariaDB [dump](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump) and [restore guide](https://mariadb.com/docs/server/mariadb-quickstart-guides/mariadb-restore-guide), existing signed host and authenticated recovery runner.


## Step 25.6 merge / Step 25.7 template remediation (2026-12-22)
- PR #26 passed exact candidate `f5005de8433fc47a0e4cfb9b66a2f25a0cad5abb` ([Core](https://github.com/bingattban/WiFiRoam/actions/runs/51079299266), [Release](https://github.com/bingattban/WiFiRoam/actions/runs/51079299284)); merged `dd3b3bd6de76a7b37460e9a508cf2aaa9e8e6aaa`. Main post-merge verification required separately.
- Step 25.7 development: exact Compose bridge forwarding, private post-DNAT RADIUS ingress, bounded CoA egress, consistent tunnel host placeholders and no global router listener/firewall mutation by template import. Direct TLS edge protects collection and internal paths. Static assertions only until actual required CI and lab evidence; v6 central gateway/per-NAS client qualification remains open. No live network change.
