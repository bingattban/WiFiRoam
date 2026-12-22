# Wi-Fi Roam (تجوال واي فاي) — Project Status

- **Repository**: `https://github.com/bingattban/WiFiRoam` (`wifi-roam`, Owner: `bingattban`, Visibility: `public`)
- **Default Branch & Bootstrap Record (Step 00.6)**: `main` — initial repository bootstrap merged via PR #1 (`37766c10fbe0fd025273cb3e9fcbc3089bb5c493`, under bootstrap exception `05.7`). Live GitHub branch protection & required check bindings (`Linux Core CI` + `Linux Release Pipeline`) are `AWAITING VERIFICATION ON GITHUB` (sandbox has no remote GitHub write/admin credentials).
- **Authoritative Governance Baseline (Exact Versions — Step 00.7)**:
  - Technical Specification: `v2.3`
  - Master Development Roadmap: `v2.3`
  - Mandatory AI Development Rules: `v2.3`
  - Approved Owner Decisions: `EN v1.2` (`OD-20261220`, `OD-20261220-HOTSPOT`, `OD-20261221-RELEASE-ACCESS`, `OD-20261221-STOCK-FUNDING`, `ADR-015`)
  - HotSpot Page Management Specification: `EN v1.1` (`LP-01`–`LP-07`)
  - Execution Package & Detailed Implementation Guide: `EN v1.4`
- **Authorized Delegation Boundary**: Phases `00`–`29` (`30` phases, `91` parts, `275` canonical steps) authorized for local audit, remediation, integration, automated verification, and safe local preparation; NO unauthorized remote GitHub mutations, paid cloud provisioning, live router changes, or commercial launch.
- **License Status**: Draft Owner-Controlled Source-Available (`All Rights Reserved`, NOT MIT) per `ADR-008` — `LICENSE` and `NOTICE` prepared as `DRAFT`, awaiting final owner legal sign-off before qualifying release publication.

## Status Breakdown (Honest Classification — All 275 Canonical Steps)
| Classification | Step Count | Scope |
|---|---:|---|
| `COMPLETED_AND_VERIFIED_LOCALLY` | 196 | Phases `00` (local governance/docs/templates `00.2`, `00.4`, `00.5`, `00.7`), `01`–`14`, `16`–`22` — implemented and verified locally against live MariaDB 10.11.19, PHPStan, Pint, Vitest, ESLint, Prettier, `vue-tsc`, and Vite production build |
| `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` | 42 | Phases `00.1`/`00.3`/`00.6` (GitHub remote verification, `LICENSE`/`NOTICE` sign-off, branch protection), `15` (real `radclient` + 300s interim verified locally; physical MikroTik lab pending), `23` (HotSpot Login Page Management `LP-01`..`LP-07` + Router-Detail integration + RouterOS templates verified locally; physical RouterOS v6/v7 pending), `24` (ADR-013 encrypted MariaDB backup, binlog shipping, Google Drive OAuth adapter with simulated HTTP checks; full isolated application restore and measured RPO/RTO pending, live OAuth credentials pending), `25` (updater on-disk SHA-256 verification & rollback verified locally; live VPS & GitHub CI pending) |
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
| `24` | Monitoring, Backup & Recovery (ADR-013) | 10 | `SOFTWARE_VERIFIED_EXTERNAL_QUALIFICATION_PENDING` | Exact candidate Core/Release passed, actual isolated application snapshot/replay/reconciliation; independent host, Google Drive and RPO/RTO pending |
| `25` | Installer, Updater & Release Packaging | 10 | `SOFTWARE_REQUALIFICATION_IN_PROGRESS` | Production Compose gaps being corrected; actual install, versioned upgrade/rollback and updated artifact verification required |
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

## Draft PR #19 Candidate Inventory & Hardening (2026-12-21; not merged)
- **Backend**: `19` modules, `36` migrations (incl. `voucher_batch_funding_approvals`, partner Email-OTP onboarding, `screen_design_uploads`, and `portal_content_settings`), `51` PHPUnit test files, `157` routes across `148` paths (`100%` matched in `docs/openapi.yaml` via `infra/scripts/verify-openapi-sync.py`).
- **Frontend**: `7` views (root `/` routed to themed `PublicWebsiteView.vue`, unified `PortalSignIn.vue`, `PartnerRegisterView.vue`), `27` components (incl. `VoucherStockPanel`, `PartnerRegistrationsPanel`, `ScreenDesignUploaderPanel` with `OD-20261221` deferred badge on `agent_portal`, and `PortalSettingsAndTermsPanel`), `14` Vitest spec files.
- **Security & Operations Hardening**: Encrypt-then-MAC backups (`infra/scripts/lib-backup-crypto.sh`), zero-CLI-secret `healthcheck.sh` & `RadiusDisconnectAdapter.php`, Fail-Closed production defaults in `config/wifi_roam.php`, proactive `BackupAndRecoveryService` notifications (Google Drive failure / OAuth token / binlog RPO > 15m), SMTP readiness check in `infra/cloud/vps-preflight-check.sh`, and container security refresh (`php:8.2.37-fpm-bookworm`, `nginx:1.30.9-alpine`).

## 2026-12-21 — 9-Track Comprehensive Platform Hardening (implementation under qualification)
The draft imports 9 engineering improvement tracks; remaining qualification is tracked in PR #19. Preserve `OD-20261221-RELEASE-ACCESS`, `OD-20261221-STOCK-FUNDING`, `ADR-009`, `ADR-013`, `ADR-014`, and `ADR-015`:
1. **UI/UX**: Mobile card-stack & skeleton loader in `UiTable.vue`, `Asia/Aden` timestamps, WCAG 2.1 contrast calculator + live hero gradient preview in `PortalSettingsAndTermsPanel.vue`.
2. **MikroTik Integration**: Read-only v6/v7 Terminal diagnostics snippet, 5-point `pre_activation_readiness` checklist, and fleet login-page drift audit.
3. **Server & Infrastructure**: Dual-key `RADIUS_REST_INTERNAL_TOKEN_PREVIOUS` zero-downtime rotation, prioritized `queue` + dedicated `queue-reports` worker (`compose.yaml` === `docker-compose.prod.yml`), and Nginx edge rate limits (`429`).
4. **Account Management**: Active session management (`GET/DELETE /api/v1/auth/sessions`), `internal_review_notes` migration, and partner status email resend.
5. **Voucher Stock & Printing**: Expiring-soon & `ACTIVATED_UNUSED` quick filters, `A4_10_PER_PAGE` / `A4_20_PER_PAGE` print layouts with separate `WR-XXXXXX` serials (secrets hidden in normal inventory views), and `VOUCHER_LOW_APPROVED_STOCK` alert.
6. **Accounting & Settlements**: Al-Omqi Payout Batch Sheet export (ADR-009 2dp Western digits), month-over-month network usage anomaly comparison, and read-only partner holds visibility in `PartnerPortal.vue`.
7. **Security Hardening**: Weekly Encrypt-then-MAC backup verifier (`infra/scripts/verify-backup.sh`), strengthened Nginx CSP + COOP/CORP headers, HTML tag allowlist in `ScreenDesignUploadService.php`, and tightened IP-based anti-SMTP-bombing throttles.
8. **Auth & Captive Portal**: Persistent `localStorage` locale (`ar`/`en`) across all routes, 2-step Forgot Password recovery in `PortalSignIn.vue`, and Arabic/English RADIUS reject-code translation in Zero-CDN `hotspot/v1/wifi-roam-login.html`.
9. **Monitoring & Field Readiness**: 5-indicator `LaunchReadinessCard.vue` (`/api/v1/admin/monitoring/launch-readiness`) and `docs/phases-26-29/PILOT_FIELD_CHECKLIST.md`.

## 2026-12-22 — Recovery evidence correction (Phase 24 / A40 / ADR-013)
- Last prior tested branch head `ed4996d25e22dfb9a78c1e1bd4f69b3b28e83133`: Linux Core PR run 50909262135 and Linux Release PR run 50909262017 passed; disposable MariaDB fixture restored, not the representative full application. Main remains `8648b6aac4b9dc05c932f7e732610ed26dca5842` (PR #18); main branch protection not enabled.
- Recovery preflight now checks authenticated snapshot integrity only, records BLOCKED without RPO/RTO or reconciliation claims, and never reconciles the live DB. Historical PASSED records are unverified; raw history is preserved. Local checkpoint capture is not off-host binlog chain verification. Required actual restore/replay/reconciliation remains open.
- Local snapshot creation writes both SHA-256 and HMAC sidecars; verification requires both. Google Drive upload verifies ciphertext plus both recovery companions independently, records their file IDs in the audit event; unknown historical remote ownership blocks automatic remote deletion, pending a scoped retention implementation. Local retention still runs after verified replacement.
- Focused regressions extended; new exact candidate CI required. No actual Google Drive, VPS, RouterOS or production qualification, and no canonical phase acceptance claimed.


## 2026-12-22 — Step 24.8 application recovery and binlog replay (A40)
- Prior candidate `33d0d98846d23cfee490afdac69c5716a72fccbd`: GitHub Core 50916028018 and Release 50916028068 passed, including 135 PHP tests / 1,982 assertions, actual funded-voucher snapshot restore in two CI schemas, HMAC tamper rejection, and Linux artifact 17487978362. Main remains unchanged.
- This candidate extends the existing CI restore gate with two disposable MariaDB containers/volumes. The shell backup supports opt-in dump-embedded coordinates (`BACKUP_REQUIRE_BINLOG_COORDINATES=true`); the lab captures an ordered encrypted log sequence, removes the source container/volume, restores the snapshot and replays later accounting before recovery locks and financial verification. Exact-candidate CI evidence is required; local source inspection alone does not qualify this test.
- A runner-local mirror outside the database containers is not proof of independent physical host loss, Google Drive transfer, production backup configuration, app-triggered snapshot checkpoint parity, or RPO/RTO. Those gates remain pending; no phase acceptance or merge is claimed.


- Candidate `8e0c40a59f3932fa8644ecae8f161c2ec39851a5`: Core 50918826017 and Release 50918825900 passed; restored actual funded application state after source-container/volume removal, replayed two authenticated log segments and checked later usage/ledger. Artifact 17488182860 published. The next candidate uses the Laravel backup service as the source of the encrypted restore specimen, reports the dump-embedded coordinate and requires the same shell verifier/restore reader to accept it. Exact-candidate checks pending. No off-host/provider/production proof claimed.

## 2026-12-22 — Retained binlog chain and non-overwriting shipment (24.7 / 24.8, A40)
- Prior PR #19 head `c6c913df12dc839597065566ab12aa3a20ad4546`: Core PR 50920932798 and Release PR 50920932975 succeeded; Laravel snapshot coordinate parity, disposable-container restore/replay and recovery lock validated, artifact 17490257230. Main remains `8648b6aac4b9dc05c932f7e732610ed26dca5842`.
- This corrective candidate rejects retained-range gaps and reused source names before sending, preserves conflicting destination files and verifies each object independently, and restricts local pruning to the verified expired prefix absent from the source. The focused existing test reproduced missing-middle acceptance before correction and reproduced single-file overwrite with real rclone 1.60.1 --immutable; both simulated transport and real rclone local backend pass after correction. Existing Core and Release jobs now exercise real rclone local transport with injected faults; the disposable replay fixture stages the closed files after a genuine final rotation.
- Exact candidate CI, signed snapshot-to-terminal chain/remote-account ownership, independent-host/provider evidence, real Google Drive and measured RPO/RTO remain pending. Full range scans/readback require capacity and latency qualification; no commercial activation, main merge or new canonical phase accepted.

## 2026-12-22 — Snapshot-anchored authenticated recovery catalog (24.7 / 24.8, A40)
- Prior PR #19 head `cc05f18e264a54c0d51f60adf3208f46d0618bee`: Core PR 50923895840 / push 50923884508 and Release PR 50923895857 / push 50923884383 succeeded (135 PHP tests / 1,985 assertions; 3 log segments restored); exact head artifact 17490846698. Main unchanged and protection disabled.
- Corrective candidate creates a separately authenticated deterministic snapshot-to-terminal catalog from the encrypted dump coordinate and actual closed range, binds segment names/digests/sizes, transfers and independently reads it back after the logs, verifies against independently recorded terminal and digest before the isolated restore, and holds local pruning while catalog references exist. Focused existing regression verifies valid and relabelled triplets, stale terminal, tampered catalog, immutable retries and local retention hold. No new workflow or canonical step.
- Local simulated MariaDB metadata and actual rclone local storage do not establish real Drive/account or source-host qualification. Candidate CI required for representative real MariaDB replay. Explicit snapshot selection, protected independent terminal/digest collection, provider ownership/retention policy, storage/latency and measured RPO/RTO remain open; no main merge or commercial/phase acceptance.

## 2026-12-22 — Phase 24 software closure / Phase 25 entry
At exact candidate `89a700311bf57de70ce76f811f90cf90613abf42` (PR #19), [Core push](https://github.com/bingattban/WiFiRoam/actions/runs/50949922957), [Core PR](https://github.com/bingattban/WiFiRoam/actions/runs/50949932443), [Release push](https://github.com/bingattban/WiFiRoam/actions/runs/50949922886), and [Release PR](https://github.com/bingattban/WiFiRoam/actions/runs/50949932459) all succeeded. Core recorded 135 PHP tests / 2018 assertions; genuine disposable MariaDB 10.11.19 restore, three authenticated binlog segments, application reconciliation and tamper rejection passed. Composer audit passed after updating CommonMark to 2.11.1. Release artifact ID 17501482478, GitHub artifact ZIP digest `sha256:f3b73208000bec31372383af6447165d356b7dae57e73846890fa16d5f8c0c34` (GitHub metadata, not the inner tar hash).

**Software checklist closed for the tested candidate; external acceptance remains pending.** The owner explicitly directed software closure and progression to Phase 25 while independent Drive/host-loss recovery qualification is deferred. No authorization to merge, publish, use production, waive RPO/RTO, or claim physical RouterOS evidence. Main remains `8648b6aac4b9dc05c932f7e732610ed26dca5842`, protection disabled, PR draft. Phase 25 disposable software work may proceed while the external gate remains pending; do not assert canonical commercial acceptance.

Phase 25.1: corrected reports worker undefined storage volume and mandatory dependency on optional cache, ensured mail worker egress and production radclient availability, protected build context, and added actual disposable Compose smoke gate before packaging. Current candidate requires fresh Core/Release results. Historical alpha tar omitted frontend source; corrected bundle to include source and compiled SPA. No actual versioned upgrade/recovery or installer qualification claimed yet.
