# Wi-Fi Roam (تجوال واي فاي) — Remediation Working Register & Baseline Audit (File 001)

- **Audit Date**: `2026-12-22`
- **Source Baseline**: `WiFiRoam-main.zip` (SHA-256: `594f7ed68f2c9b58d56122845a64f8c0a1d5d210fe325261a05c6f1cb91ed28b`)
- **Governance Precedence**: `OD-20261221-STOCK-FUNDING.md` & `OD-20261221-RELEASE-ACCESS.md` > `Wi-Fi-Roam-Approved-Owner-Decisions-EN-v1.2.txt` > `Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt` > `v2.3` Rules / Tech Spec / Roadmap > `EN v1.4` Detailed Guide > `docs/TRACEABILITY_MATRIX.md`.
- **Canonical Structure Preserved**: `30` phases (`00`–`29`), `91` parts, `275` canonical steps (zero renumbering).

## 1. Repository Baseline Inventory
| Layer | Verified Count / Version | Lockfile / Parity Status |
|---|---|---|
| Backend (`backend/`) | `241` files (`207` PHP files, `19` domain modules, `33` migrations, `47` test files) | `composer.lock` pinned (`laravel/framework v12.77.0`, `laravel/sanctum v4.5.0`) |
| Frontend (`frontend/`) | `63` files (`6` views, `12` Vitest spec files) | `package-lock.json` v3 pinned (`vue 3.5.48`, `typescript 5.9.3`, `vite 5.4.21`) |
| API Contract | `132` paths / `141` operations (`backend/routes/api.php` ↔ `docs/openapi.yaml`) | `OPENAPI_SYNC_PASS` (100% matched) |
| HotSpot (`hotspot/v1/`) | `6` Zero-CDN files | `6/6` SHA-256 match `RELEASE_MANIFEST_v1.0.0-alpha.1.json` |
| Infra (`infra/` + root) | `59` infra files, `31` bash scripts (`bash -n` PASS) | `Dockerfile === infra/docker/php/Dockerfile`; `compose.yaml === docker-compose.prod.yml` |
| Licensing (`ADR-008`) | `LICENSE` & `NOTICE` (`DRAFT`, Owner-Controlled Source-Available) | `OWNER_DECISION_REQUIRED` (legal sign-off before qualifying release) |

## 2. Risk-Ranked Findings (File 001 Scope: Phases 00–08, 23.1–23.3, 23.9–23.10)
| ID | Severity | Classification | Finding & Location | Status |
|---|---|---|---|---|
| `F001-01` | High | `CONFIRMED_DEFECT` | Stale status aggregates in `docs/TRACEABILITY_MATRIX.md` & `PROJECT_STATUS.md` (`196`/`42`/`37` header vs `142`/`37`/`36`/`23`/`37` rows). | Remediated locally (`215`/`23`/`37` = `275`) |
| `F001-02` | High | `CONFIRMED_DEFECT` | Stale migration (`31` vs `33`) and OpenAPI route (`139` vs `132 paths / 141 ops`) counts in `docs/TRACEABILITY_MATRIX.md` & `docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json`. | Remediated locally |
| `F001-03` | Medium | `CONFIRMED_DEFECT` | Latest owner decisions (`OD-20261221-RELEASE-ACCESS`, `OD-20261221-STOCK-FUNDING`) omitted from `PROJECT_STATUS.md` and `docs/TRACEABILITY_MATRIX.md` governance headers. | Remediated locally |
| `F001-04` | High | `EXTERNAL_QUALIFICATION_BLOCKED` | Remote GitHub state (`main` SHA, branch protection, PR `#19`/`#26`/`#28`, 5-job `Linux Core CI` + `Linux Release Pipeline`) cannot be queried or triggered from offline sandbox. | Blocked — requires owner push & GitHub Actions run |
| `F001-05` | High | `VERIFICATION_REQUIRED` | Runtime PHPUnit/Larastan/Pint/Vitest/vue-tsc/ESLint/Docker smoke suites not executable in offline sandbox without `vendor/`, `node_modules/`, MariaDB, or Docker daemon. | Deferred to `Linux Core CI` + `Linux Release Pipeline` |
| `F001-06` | High | `OWNER_DECISION_REQUIRED` | `LICENSE`/`NOTICE` remain `DRAFT` (`ADR-008`); commercial tariffs & commission rates unset (`ADR-009`/`ADR-010`); `TIME_ONLY`/`DATA_UNLIMITED` remain fail-closed (`ADR-012`). | Pending owner sign-off |

## 3. Dependency-Aware Remediation Work Plan (5-Step-Max Phase-Local Batches)
1. **Batch 001 (Completed Locally — `SOFTWARE_PASS_EXTERNAL_PENDING`)**: Phases `00`–`08`, `23.1`–`23.3`, `23.9`–`23.10` baseline, lockfiles (`06.4` before `06.1`–`06.3`), traceability reconciliation, and secret/template hygiene.
2. **Batch 002 (Next Eligible)**: `002-Identity-Tenant-Isolation-and-API-Security.txt` — Phases `09.1`–`09.5`, `09.6`–`09.9`, `23.4`, `23.7` (RBAC, MFA, tenant isolation, `OD-20261221-RELEASE-ACCESS` enforcement, guest voucher security).
3. **Batches 003–007 (Core AAA & Roaming)**: `003` Routers/Credentials -> `004` Vouchers/QR -> `005` Quota Atomicity (`12.5` strictly before `12.2`–`12.4`) -> `006` Accounting Idempotency -> `007` FreeRADIUS Per-NAS & Protocol Integration.
4. **Batches 008–014 (Finance, HotSpot LP, Exports, Metrics & QA)**: `008` Ledger/Billing -> `009` Settlements/Archives -> `010`–`011` HotSpot Discovery/Baseline/Deploy/Restore -> `012` Arabic PDF/Excel/Print -> `013` Metrics/Alerts -> `014` Cross-Cutting Forensic QA.
5. **Batches 015–022 (Backup/Recovery & Release Packaging)**: `015`–`018` Phase 24 (`ADR-013` backup, binlogs, Google Drive OAuth, PITR) -> `019`–`022` Phase 25 (`25.1`–`25.10` installer, updater, network templates, release evidence).
6. **Batches 023–032 (External/Hardware/Commercial Gated)**: Phases `26`–`29` and final `032` Go/No-Go acceptance (strictly gated on VPS, live Google Drive OAuth, physical MikroTik RouterOS v6/v7 lab, and owner commercial/legal approval).

## 4. File 002 — Role/Tenant Matrix & Identity/API Security Audit (Phases 09.1–09.9, 08, 23.4, 23.7)

### Role & Portal Layer Matrix (`OD-20261221-RELEASE-ACCESS` Enforced)
| Role | Portal Layer | Tenant Scope | Allowed Surfaces | Explicitly Denied |
|---|---|---|---|---|
| `super_admin` | `ADMINISTRATION` | `GLOBAL` | All approved admin surfaces (Identity, Partners/Routers, Packages/Stock, Finance, Operations, Login Pages, Backups, Updater) | Deferred agent POS / customer account routes (`403 FEATURE_DEFERRED`); self-suspension/demotion (`422`) |
| `finance_admin` | `ADMINISTRATION` | `GLOBAL` (read) + Finance write | Ledger, Tariffs, Billing, Anomaly Holds, Monthly Statements/Settlements/Archives, Stock Funding Approval | Identity CRUD, Router/Login-Page/Backup/Updater mutations (`403`) |
| `network_ops` | `ADMINISTRATION` | `GLOBAL` | Partners/Networks/Routers, Login Pages (`LP-01`–`LP-07`), Backups (`ADR-013`), Maintenance, Session Ops | Identity CRUD, Finance Ledger/Settlement mutations, Updater (`403`) |
| `support_agent` | `ADMINISTRATION` | `GLOBAL` (read/support) | Support diagnostics, scoped session inspection, non-secret voucher status | Finance, Identity, Login Pages, Backups, Updater (`403`) |
| `partner_owner` / `partner_operator` | `PARTNER_READ_ONLY` | `authorizedPartnerIds()` (`ACTIVE` `tenant_memberships`) | Own `/partner/*`, `/partners/{own}/summary`, scoped `/reports/*`, read-only exports, own account security (`/auth/me`, `/auth/password`, `/auth/mfa/*`, `/auth/logout`) | Cross-tenant IDs (`403 FORBIDDEN_TENANT_SCOPE`), all admin routes & write mutations (`403 FORBIDDEN`) |
| `sales_agent` / `customer_account` | `null` (Deferred) | None | None (existing tokens blocked by `EnsureReleasePortalAccess`) | Login & all API routes (`403 PORTAL_ACCESS_DISABLED`) |
| Anonymous Guest | Public | Voucher-credential scoped | `/api/v1/public/vouchers/status` (`throttle:30,1`, 3 modes, zero account), `/api/v1/public/discovery`, `/api/v1/health{,/live,/ready}` | All authenticated routes (`401`), account enumeration |

### File 002 Findings & Remediations
| ID | Severity | Classification | Finding & Location | Status |
|---|---|---|---|---|
| `F002-01` | High | `CONFIRMED_DEFECT` | `AuthController::enrollMfa()` allowed silently overwriting `mfa_secret_encrypted` and setting `mfa_enabled = false` on already MFA-enabled accounts. | Fixed (`409 MFA_ALREADY_ENABLED` + audit) + regression test added |
| `F002-02` | High | `CONFIRMED_DEFECT` | `IdentityAdminController::updateUser()` allowed `super_admin` self-suspension/demotion and did not synchronize `tenant_memberships` on Admin↔Partner role transitions. | Fixed (`422 SELF_ADMIN_MODIFICATION_FORBIDDEN` + `tenant_memberships` sync) + regression test added |
| `F002-03` | Medium | `CONFIRMED_DEFECT` | `AuthController::login()` and `IdentityAdminController::storeUser()` lacked `strtolower(trim(...))` email normalization unlike `requestRecovery()`/`resetPassword()`. | Fixed |
| `F002-04` | Medium | `CONFIRMED_DEFECT` | `SecretRedactor` lacked explicit `totp_code` and `provisioning_secret` redaction keys/regex patterns. | Fixed & verified with direct PHP 8.2 assertions |

## File 003 — Router Inventory & Per-Device Credentials (`10.1`–`10.8`, `15.6`, `LP-01`/`LP-03`)

**Phase-Local Batches**:
- Batch 3A (`10.1`–`10.5`): Partner/network/router inventory guards, unique per-NAS identities, encrypted secret handling, protected redacted-by-default preview vs explicit audited secret delivery.
- Batch 3B (`10.6`–`10.8`, `15.6`, `LP-01`/`LP-03`): Complete RouterOS v7 WireGuard & v6 IPsec/IKEv2 generation + rollback, CLI injection & reserved VPN IP validation, global CoA listener firewall restriction & operator review metadata, per-NAS FreeRADIUS client stanza coordinated with File 007.

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F003-01` | `backend/app/Modules/Routers/Services/RouterOsConnectorService.php` | `CONFIRMED_DEFECT` (Fixed) | V7 WireGuard omitted `endpoint-address`/`public-key`; V6 IPsec omitted `proposal`, `peer`, `identity`, and full rollback; `<unified-hotspot-profile>` was emitted as an active command; `/radius incoming` had no firewall restriction or review flag; no IPv4 / reserved-IP (`10.250.0.1`) or RouterOS CLI injection guard. Fixed with strict validation, complete V7/V6 + 5-command V6 rollback, `missing_inputs`/`configuration_ready`, `/ip firewall filter` CoA guard, and `requires_operator_review=true`. |
| `F003-02` | `backend/app/Modules/Partners/Http/Controllers/PartnerNetworkController.php` | `CONFIRMED_DEFECT` (Fixed) | `connectorScript()` exposed plaintext `radius_secret` on ordinary previews without auditing delivery, did not resolve `router_hotspot_profiles.profile_name`, and did not map `InvalidArgumentException` to `422`. `storeRouter()` did not reject reserved IP `10.250.0.1` or CLI-unsafe `nas_identifier`. Fixed: redacted by default (`include_secret=false`), explicit `?include_secret=1` audited via `router.connector_script_delivered`, verified profile lookup, `422 RESERVED_VPN_IP`, and strict regex on `nas_identifier`. |
| `F003-03` | `infra/freeradius/prod/clients.conf` | `CONFIRMED_DEFECT` (Coordinated with File 007) | Production `clients.conf` still uses a single shared subnet secret (`WIFI_ROAM_RADIUS_CLIENT_SECRET`). Added deterministic per-NAS `RouterOsConnectorService::renderFreeRadiusClientStanza()` (`ipaddr = <nas_vpn_ip>/32`, per-NAS secret, V7 `require_message_authenticator=yes` / V6 `no`) ready for central `clients.d` provisioning in File 007. |
| `F003-04` | Physical RouterOS v6.49.x / v7.15+ hardware lab | `EXTERNAL_QUALIFICATION_BLOCKED` | `physical_hardware_verified` remains `false`; live WireGuard/IPsec/CoA/HotSpot profile execution deferred to Tasks 10–11, 20, and Phases 27–28 with explicit owner authorization. |

**Local Verification (2026-12-22)**:
- `php -l` on `RouterOsConnectorService.php`, `PartnerNetworkController.php`, `PartnerNetworkConnectorTest.php`: `PASS` (`0` errors).
- Direct PHP 8.2 assertions on `RouterOsConnectorService::generateScripts()` & `renderFreeRadiusClientStanza()` (V7 preview/ready, V6 full IKEv2 + 5-command rollback, reserved IP, CLI injection, V6+WIREGUARD, missing realm prefix, secret redaction vs explicit delivery): `ROUTER_OS_CONNECTOR_ASSERTIONS_PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (full PHPUnit/CI execution pending push; central FreeRADIUS `clients.d` cutover coordinated with File 007; physical RouterOS v6/v7 lab blocked pending hardware authorization).

## File 004 — Voucher Credentials & Secure QR (`11.2`–`11.8`, `22.6`, `23.4`)

**Phase-Local Batches**:
- Batch 4A (`11.2`–`11.6`): Voucher credential modes (`CODE_ONLY`, `EQUAL_CREDENTIALS`, `DISTINCT_CREDENTIALS`), encrypted `secret_verifier`, no-store headers on batch creation (`PackageVoucherController::storeVoucherBatch()`).
- Batch 4B (`11.7`–`11.8`, `22.6`, `23.4`): Safe non-URL offline QR payload (`WIFIROAM:V1;...`), ISO/IEC 18004 4-module quiet zone, confidential print/download `Cache-Control: no-store` + `Referrer-Policy: no-referrer` headers, fail-closed `agent_sales_enabled` enforcement in `VoucherPrintService`.

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F004-01` | `backend/app/Modules/Exports/Services/VoucherPrintService.php` | `CONFIRMED_DEFECT` (Fixed) | Previously embedded plaintext voucher `username` and `password` inside HTTP/HTTPS URL query strings (`https://hotspot.wifiroam.local/login?username=...&password=...`) and hardcoded an unverified default hotspot hostname. Replaced with `VoucherPrintService::buildSafeQrPayload()` generating offline non-URL `WIFIROAM:V1;M=CODE|EQUAL|DISTINCT;U=<user>[;P=<pass>]` strings (zero URLs, zero query strings, zero Referer/history/proxy leakage), upgraded `quietZone` to ISO/IEC 18004 standard `4`, added `<meta name="referrer" content="no-referrer">` in print HTML, and added `qr_payload_format: OFFLINE_NON_URL_V1` + `contains_url_credentials: false`. |
| `F004-02` | `backend/app/Modules/Exports/Http/Controllers/ExportsPrintController.php` & `PackageVoucherController.php` | `CONFIRMED_DEFECT` (Fixed) | Confidential responses returning plaintext voucher credentials (`printVouchers`, `storeVoucherBatch`) and scoped downloads (`downloadExport`) lacked `Cache-Control: no-store, no-cache, must-revalidate, private`, `Pragma: no-cache`, `Expires: 0`, and `Referrer-Policy: no-referrer`. Added all headers to all 3 endpoints. |
| `F004-03` | `backend/app/Modules/Exports/Services/VoucherPrintService.php` | `CONFIRMED_DEFECT` (Fixed) | Direct service calls by `sales_agent` did not re-check `config('wifi_roam.release_access.agent_sales_enabled', false)` (defense-in-depth for `OD-20261221-RELEASE-ACCESS`). Added explicit fail-closed guard inside `renderBatchPrint()`. |
| `F004-04` | Router-local captive-portal QR auto-fill UX | `OWNER_DECISION_REQUIRED` | If the owner later requests a clickable router-local portal URL in QR codes instead of offline `WIFIROAM:V1` data strings, an explicit owner decision and physical RouterOS login-page qualification (partner-specific DNS + POST/fragment-only handling) are required. |

**Local Verification (2026-12-22)**:
- `php -l` on `VoucherPrintService.php`, `ExportsPrintController.php`, `PackageVoucherController.php`, `Phase22Part2ExportsAndVoucherPrintTest.php`: `PASS` (`0` errors).
- Direct PHP 8.2 assertions + **real `pyzbar` & `zbarimg` ISO/IEC 18004 QR decoding** across all 3 credential modes (`CODE_ONLY`, `EQUAL_CREDENTIALS`, `DISTINCT_CREDENTIALS`): `PHP_QR_PAYLOAD_ASSERTIONS_PASS`, `QR_DECODE_VERIFIED` (3/3 exact byte match).
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `grep -rn "hotspot.wifiroam.local" backend/app/`: `0` matches (`ZERO_UNVERIFIED_HOTSPOT_HOSTNAME_IN_APP`).
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (full PHPUnit/CI execution pending push; optional future router-local portal QR shortcut remains `OWNER_DECISION_REQUIRED`).

## File 005 — Quota Atomicity & Global Grant (`12.1`–`12.9`, `13.1`–`13.6`, `23.5`)

**Phase-Local Batches**:
- Batch 5A (`12.5` prerequisite -> `12.1`–`12.4`): MariaDB authoritative lock invariant (`UNIQUE(active_guard_voucher_id)` + canonical InnoDB lock order `vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions`), `uncertain_seconds_locked` exhaustion guard.
- Batch 5B (`12.6`–`12.9`, `13.1`–`13.6`, `23.5`): Authenticated DB-backed termination evidence requirement on `reconcileUncertainSession()` & `adminReconcile()`, rejection of unverified manual quota release (`UNVERIFIED_TERMINATION_EVIDENCE`), conservative full-forfeit path (zero release), octet/second/version monotonicity.

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F005-01` | `backend/app/Modules/Roaming/Services/QuotaRoamingEngine.php` & `SessionOperationsController.php` | `CONFIRMED_DEFECT` (Fixed) | Previously accepted manually typed `confirmed_additional_bytes` / `confirmed_additional_seconds` to release locked `UNCERTAIN` reservations with zero verified termination evidence. Fixed: `reconcileUncertainSession()` now requires DB-backed evidence tied to `(session, router, acct_session_id)` (`COA_DISCONNECT_ACK`, `VERIFIED_STOP_OBSERVATION`, or `DEVICE_RETURN_ABSENCE`) before releasing any unused quota, or explicit `CONSERVATIVE_FULL_FORFEIT` (releasing `0` bytes / `0` seconds). Rejects unverified manual release with `409 UNVERIFIED_TERMINATION_EVIDENCE` and keeps the session locked in `UNCERTAIN`. |
| `F005-02` | `backend/app/Modules/Roaming/Services/QuotaRoamingEngine.php` | `CONFIRMED_DEFECT` (Fixed) | `markSessionUncertain()` and `reconcileUncertainSession()` acquired InnoDB row locks in reverse order (`roaming_sessions -> quota_reservations -> voucher_quotas`) compared to `authorize()` (`vouchers -> voucher_quotas -> quota_reservations`), creating deadlock risk under concurrent load. Standardized all three methods on canonical lock order `vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions`. |
| `F005-03` | `backend/app/Modules/Roaming/Services/QuotaRoamingEngine.php` | `CONFIRMED_DEFECT` (Fixed) | `authorize()` checked only `uncertain_bytes_locked > 0` (omitting `uncertain_seconds_locked > 0`) before marking `EXHAUSTED`; `reconcileUncertainSession()` omitted `last_accepted_octets` update and `voucher_quotas.version` increment, and clamped negative inputs instead of rejecting them. Fixed all four defects. |

**Local Verification (2026-12-22)**:
- `php -l` on all 6 modified PHP files: `PASS` (`0` errors).
- Static invariant check on `QuotaRoamingEngine.php` (canonical lock order across `authorize`, `markSessionUncertain`, `reconcileUncertainSession` + `UNVERIFIED_TERMINATION_EVIDENCE` + `CONSERVATIVE_FULL_FORFEIT` + `uncertain_seconds_locked`): `CANONICAL_LOCK_ORDER_AND_EVIDENCE_INVARIANTS_PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (full MariaDB 10.11.19 PHPUnit concurrency/deadlock suite & 5-job GitHub CI execution pending push; coordinated with File 006 for authenticated late usage reconciliation).

## File 006 — Accounting Idempotency & Late Usage (`14.1`–`14.9`, `13.6`–`13.8`, `17.2`, `17.6`)

**Phase-Local Batches**:
- Batch 6A (`14.1`–`14.5`): Authenticated 64-bit counter ingestion, dedup hash idempotency, canonical InnoDB lock order (`vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions`) matching `QuotaRoamingEngine`, monotonic `voucher_quotas.version` increments.
- Batch 6B (`14.6`–`14.9`, `13.6`–`13.8`, `17.2`, `17.6`): Verified late-after-close processing distinguishing duplicate/zero-byte late packets (`LATE_AFTER_CLOSE`) from valid monotonic late additional usage (`LATE_CORRECTION_ACCEPTED` -> `accepted_usage_records` + `quota_ledger_entries` + transactional `outbox_events` with `late_correction: true`) and exhausted-quota overages (`LATE_OVERAGE_QUARANTINED`), without reopening closed sessions or double-releasing reservations.

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F006-01` | `backend/app/Modules/UsageAccounting/Services/UsageAccountingEngine.php` | `CONFIRMED_DEFECT` (Fixed) | Previously discarded ALL late-after-close packets as `LATE_AFTER_CLOSE` (`delta_bytes = 0`, `deduplicated = true`), even when an authenticated late packet carried strictly higher monotonic octets (`reportedTotal > last_accepted_octets`). Fixed: duplicate/older/zero-byte late packets remain `LATE_AFTER_CLOSE` (preserving existing tests), while valid monotonic late additional usage is processed through `accepted_usage_records`, `quota_ledger_entries`, and transactional `outbox_events` (`LATE_CORRECTION_ACCEPTED` / `LATE_AFTER_CLOSE_CORRECTION`) without reopening the closed session or double-releasing the reservation; overage beyond `total_bytes_granted` is explicitly quarantined (`LATE_OVERAGE_QUARANTINED`). |
| `F006-02` | `backend/app/Modules/UsageAccounting/Services/UsageAccountingEngine.php` | `CONFIRMED_DEFECT` (Fixed) | Previously locked `roaming_sessions` BEFORE `voucher_quotas` and `quota_reservations` (reverse of `QuotaRoamingEngine`'s canonical lock order) and omitted `voucher_quotas.version` increments. Standardized on canonical lock order `vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions` and monotonic `version` updates across all mutation branches. |
| `F006-03` | `backend/app/Modules/UsageAccounting/Services/AccountingDiagnosticsService.php` | `CONFIRMED_DEFECT` (Fixed) | Added `LATE_CORRECTION_ACCEPTED` and `LATE_OVERAGE_QUARANTINED` to diagnostics anomaly visibility without automatic financial approval. |

**Local Verification (2026-12-22)**:
- `php -l` on `UsageAccountingEngine.php`, `AccountingDiagnosticsService.php`, `AccountingEventsDiagnosticsAndCumulativeExampleTest.php`: `PASS` (`0` errors).
- Canonical lock-order & late-usage outbox invariant check: `USAGE_ACCOUNTING_F006_INVARIANTS_PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (full MariaDB 10.11.19 PHPUnit suite & 5-job GitHub CI pending push).

---

### File 007 — FreeRADIUS Per-NAS & Protocol Integration (`2026-12-22`)
- **Canonical Scope**: `15.1`–`15.10`, `10.4`–`10.6`, `23.4`–`23.5` (split into 2 phase-local batches: Phase 15 `15.1`–`15.5` + `15.6`–`15.10`, and Phase 10/23 alignment `10.4`–`10.6`, `23.4`–`23.5`).
- **Touched Files**:
  - `infra/freeradius/prod/clients.conf`
  - `docker-compose.prod.yml`
  - `backend/config/wifi_roam.php`
  - `backend/app/Modules/RadiusGateway/Services/FreeRadiusClientSyncService.php` (new)
  - `backend/app/Modules/RadiusGateway/Services/RadiusDisconnectAdapter.php`
  - `backend/app/Modules/RadiusGateway/Http/Controllers/RadiusGatewayController.php`
  - `backend/routes/console.php`
  - `backend/tests/Feature/Phase15RealRadclientDisconnectTest.php`
  - `backend/tests/Feature/RadiusGatewayAndMikrotikMappingTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F007-01` | `infra/freeradius/prod/clients.conf`, `docker-compose.prod.yml` | `CONFIRMED_DEFECT` (Fixed) | Production `clients.conf` bound the entire `$ENV{WIFI_ROAM_WG_SUBNET}` to a single shared secret (`WIFI_ROAM_RADIUS_CLIENT_SECRET`), contradicting per-router `radius_secret_encrypted` isolation and enabling cross-NAS impersonation. Removed `client wireguard_routers` and `WIFI_ROAM_WG_SUBNET`; switched to `$INCLUDE /etc/raddb/clients.d/` backed by a dedicated runtime Docker volume (`freeradius_clients_d`, rw on `app`, ro on `freeradius`, outside Git). Preserved `client localhost_health` (`127.0.0.1`, `require_message_authenticator = yes`). |
| `F007-02` | `backend/app/Modules/RadiusGateway/Http/Controllers/RadiusGatewayController.php`, `backend/app/Modules/RadiusGateway/Services/RadiusDisconnectAdapter.php` | `CONFIRMED_DEFECT` (Fixed) | (1) `RadiusGatewayController` allowed callers to omit `nas_src_ip` even in production and did not validate IP syntax; hardened with fail-closed `NAS_SOURCE_IP_REQUIRED` (when `wifi_roam.radius.require_nas_source_ip=true` or `app()->isProduction()`) and unconditional `INVALID_NAS_SOURCE_IP` rejection on both `authorize` and `accounting`. (2) `RadiusDisconnectAdapter::sendViaRadclient()` previously passed the per-NAS RADIUS shared secret as a CLI argument to `radclient` (leaking it to `/proc/<pid>/cmdline`); refactored to write the secret to an ephemeral `0600` temp file passed via `radclient -S <file>`, zero-wiped and unlinked in `finally`. |
| `F007-03` | `backend/app/Modules/RadiusGateway/Services/FreeRadiusClientSyncService.php`, `backend/routes/console.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Added `FreeRadiusClientSyncService` + `php artisan wifi-roam:sync-freeradius-clients [--validate] [--rollback]` to render active-only `/32` per-NAS stanzas (excluding `REVOKED`/`SUSPENDED`/inactive routers, networks, and partners), reject duplicate VPN IPs or NAS-Identifiers, enforce `0600` permissions, stage via hidden dotfile + atomic `rename()`, persist `0600` rollback backup in sibling `backups/` dir (never inside `clients.d/`), support automatic rollback on failed `freeradius -CX`, and record secret-free audit metadata. |
| `F007-04` | FreeRADIUS 3.2.6-alpine container & physical MikroTik RouterOS v6/v7 lab | `EXTERNAL_QUALIFICATION_BLOCKED` | Live `radiusd` + `radclient` protocol execution (`infra/freeradius/verify_protocol_slice.sh`) and physical RouterOS v6.49.x / v7.15+ hardware qualification cannot run in this offline sandbox (no Docker daemon, no `freeradius`/`radclient` binaries, no physical routers). Preserved as explicitly pending disposable Linux CI & Phases 27–28 hardware lab. |

**Local Verification (2026-12-22)**:
- `php -l` on all 7 modified/added PHP files: `PASS` (`0` errors).
- Direct PHP 8.2 execution assertions on `FreeRadiusClientSyncService` & `infra/freeradius/prod/clients.conf`: `FREERADIUS_PER_NAS_SYNC_ASSERTIONS_PASS` (active `/32` rendering, revoked exclusion, `0600` perms, duplicate IP rejection, secret-free return metadata, rotation + `0600` backup + exact atomic rollback).
- `bash -n` on `verify_protocol_slice.sh`, `install-ubuntu.sh`, `production-compose-smoke.sh`: `PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (live FreeRADIUS 3.2.6-alpine runtime, full MariaDB 10.11.19 PHPUnit suite, 5-job GitHub CI, and physical RouterOS v6/v7 lab pending).

---

### File 008 — Ledger, Billing & Anomaly Holds (`2026-12-22`)
- **Canonical Scope**: `16.1`–`16.9`, `17.1`–`17.9`, `23.6` (phase-local batches: Phase 16 `16.1`–`16.5`, `16.6`–`16.9`; Phase 17 `17.1`–`17.5`, `17.6`–`17.9`; Phase 23 `23.6`).
- **Touched Files**:
  - `backend/app/Modules/Billing/Services/BillingAnomalyHoldService.php`
  - `backend/app/Modules/Billing/Http/Controllers/BillingController.php`
  - `backend/app/Modules/Billing/Services/BillingRoundingAggregatorService.php`
  - `backend/app/Modules/Finance/Services/JournalCorrectionService.php`
  - `backend/app/Modules/Billing/Services/BillingQueryService.php`
  - `backend/tests/Feature/BillingScenarioAndAnomalyHoldTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F008-01` | `backend/app/Modules/Billing/Services/BillingAnomalyHoldService.php`, `BillingController.php` | `CONFIRMED_DEFECT` (Fixed) | `releaseHold()` previously locked `billing_anomaly_holds` without locking `partner_entitlements` or sibling holds and unconditionally set `partner_entitlements.status = 'CONFIRMED'` even when another `ACTIVE_HOLD` remained on the same entitlement; also opposite lock ordering (`billing_anomaly_holds -> partner_entitlements` vs `partner_entitlements -> billing_anomaly_holds`) risked InnoDB deadlocks, and `resolveHoldWithCorrection()` used per-hold idempotency keys (`je:anomaly-hold-correction:{holdId}`) risking double-reversals across overlapping holds. Fixed: standardized canonical InnoDB lock order `partner_entitlements -> billing_anomaly_holds (ORDER BY id ASC)` across all 3 mutating methods; `releaseHold()` restores `CONFIRMED` ONLY when `remaining_active_holds === 0` and entitlement is not `REVERSED`; `resolveHoldWithCorrection()` uses per-entitlement idempotency key `je:anomaly-hold-correction:entitlement:{entitlementId}` and supersedes sibling `ACTIVE_HOLD` rows against the same reversal entry; `BillingController::releaseAnomalyHold()` returns `entitlement_status` and `remaining_active_holds`. |
| `F008-02` | `backend/app/Modules/Billing/Services/BillingRoundingAggregatorService.php` | `CONFIRMED_DEFECT` (Fixed) | Cumulative byte, time, and commission high-watermark queries included `REVERSED` entitlements, which could distort subsequent cumulative rounding after a hold correction. Added `->where('status', '!=', 'REVERSED')` across all 3 cumulative queries. |
| `F008-03` | `backend/app/Modules/Finance/Services/JournalCorrectionService.php` | `CONFIRMED_DEFECT` (Fixed) | `reverse()` checked `$alreadyReversed` outside a transaction without `lockForUpdate()` on the original `journal_entries` row, leaving a concurrent double-reversal race across distinct idempotency keys. Wrapped in `DB::transaction()` with `lockForUpdate()` on both idempotency lookup and original entry. |
| `F008-04` | `backend/app/Modules/Billing/Services/BillingQueryService.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Added grouped `active_hold_count` per entitlement plus `held_total_net` and `reversed_total_net` summary totals for finance dashboards. |
| `F008-05` | `UsageBillingService.php`, `DoubleEntryLedgerService.php`, `TariffManagerService.php` | `VERIFIED_AND_COMPLETE` (Locally) | Confirmed `DECIMAL(18,4)` bcmath precision, `ROUND_HALF_UP`, balanced double-entry enforcement, funding/budget exposure blocks (`UNFUNDED_COMMERCIAL_VOUCHER`, `PROMO_BUDGET_EXPOSURE_EXCEEDED`), immutable effective-dated tariff/commission versions, and zero revenue from unused quota. Commercial rates remain unhardcoded (`OWNER_DECISION_REQUIRED` for live tariff/commission approval per `ADR-009`/`ADR-010`). |

**Local Verification (2026-12-22)**:
- `php -l` on all 6 modified PHP files: `PASS` (`0` errors).
- Static invariant check (`BILLING_LEDGER_F008_INVARIANTS_PASS`): canonical lock order in all 3 hold methods, `remainingActiveHolds === 0` guard, per-entitlement reversal key, `REVERSED` exclusion across all 3 rounding queries, transactional `lockForUpdate()` in `JournalCorrectionService::reverse()`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (full MariaDB 10.11.19 PHPUnit concurrency suite & 5-job GitHub CI pending push; commercial tariff/commission rates remain `OWNER_DECISION_REQUIRED`).


---

### File 009 — Settlement, Statements & Immutable Archives (`2026-12-22`)
- **Canonical Scope**: `19.1`–`19.10`, `17.9`, `23.6` (phase-local batches: Phase 19 `19.1`–`19.5`, `19.6`–`19.10`; Phase 17 `17.9`; Phase 23 `23.6`).
- **Touched Files**:
  - `backend/app/Modules/Settlement/Services/SettlementEngineService.php`
  - `backend/app/Modules/Settlement/Http/Controllers/FinanceSettlementController.php`
  - `backend/app/Modules/Settlement/Services/MonthlySettlementService.php`
  - `backend/tests/Feature/SettlementPaymentsEngineAndImmutableArchivesTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F009-01` | `backend/app/Modules/Settlement/Services/SettlementEngineService.php`, `FinanceSettlementController.php` | `CONFIRMED_DEFECT` (Fixed) | `allocateApprovedPayment()` previously trusted stored `monthly_statements.gross_entitlement_amount` without locking or re-validating live `partner_entitlements` and `billing_anomaly_holds`; a post-statement anomaly hold or entitlement reversal would not stop paying out stale or newly held amounts, and concurrent duplicate `idempotency_key` races could fail on unique-key collision. Fixed: enforced canonical InnoDB lock order (`monthly_statements -> partner_entitlements -> billing_anomaly_holds -> payout_holds -> settlement_payments`), recomputed live eligible `CONFIRMED` entitlements excluding active anomaly holds, rejected stale statements fail-closed (`STALE_STATEMENT_TOTALS`), added optional optimistic `expected_snapshot_hash` guard (`STALE_STATEMENT_VERSION`) on `allocateApprovedPayment()` and `FinanceSettlementController::recordPayment()`, and added `lockForUpdate()` plus `UniqueConstraintViolationException` / SQLSTATE `1062` duplicate-key recovery on `idempotency_key`. |
| `F009-02` | `backend/app/Modules/Settlement/Services/SettlementEngineService.php` | `CONFIRMED_DEFECT` (Fixed) | `calculatePayableSummary()` previously summed `billing_anomaly_holds.held_net_partner_amount` across hold rows, double-counting overlapping `ACTIVE_HOLD` records on the same `partner_entitlement_id`, and did not expose statement staleness. Fixed: deduplicated anomaly hold totals per `partner_entitlement_id` (`unresolved_anomaly_entitlements_count`), computed `live_confirmed_entitlement_amount` and `statement_is_stale`, and capped `effectiveGross` when live confirmed entitlements dropped below stored gross. |
| `F009-03` | `backend/app/Modules/Settlement/Services/MonthlySettlementService.php` | `CONFIRMED_DEFECT` (Fixed) | `placeHold()` updated `holds_amount` and `net_payable_amount` without re-deriving `payment_status` when an `OPEN` statement already carried a partial advance `paid_amount > 0`. Fixed by re-deriving `payment_status` via `$this->engine->derivePaymentStatus($newNet, (string) $statement->paid_amount)`. |
| `F009-04` | `StatementArchiveManagerService.php`, `PartnerStatementProjectionService.php` | `VERIFIED_AND_COMPLETE` (Locally) | Confirmed immutable SHA-256 archive creation backed by MariaDB `BEFORE UPDATE`/`BEFORE DELETE` triggers (`IMMUTABLE_ARCHIVE`), strict partner tenant isolation (`403 FORBIDDEN_TENANT_SCOPE`), and linked append-only `postLateAdjustment()` into `OPEN` periods without mutating archived statements. |

**Local Verification (2026-12-22)**:
- `php -l` on all 4 modified PHP files: `PASS` (`0` errors).
- Static invariant check (`SETTLEMENT_F009_INVARIANTS_PASS`): canonical lock order `monthly_statements -> partner_entitlements -> billing_anomaly_holds -> payout_holds -> settlement_payments`, `STALE_STATEMENT_TOTALS` & `STALE_STATEMENT_VERSION` guards, `1062`/unique-constraint idempotency recovery, per-entitlement deduplication in `calculatePayableSummary()`, and `payment_status` re-derivation in `placeHold()`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (full MariaDB 10.11.19 PHPUnit suite including `IMMUTABLE_ARCHIVE` trigger verification & 5-job GitHub CI pending push).


---

### File 010 — Hotspot Discovery & Original Baseline (`2026-12-22`)
- **Canonical Scope**: `LP-01`, `LP-03`, `LP-06`; `10.3`–`10.8`; `23.4`, `23.7`, `23.10` (phase-local batches: Phase 10 `10.3`–`10.7`, `10.8`; Phase 23 `23.4`, `23.7`, `23.10`; Hotspot `LP-01`, `LP-03`, `LP-06`).
- **Touched Files**:
  - `backend/app/Modules/Routers/Contracts/HotspotDiscoveryTransportInterface.php` (new)
  - `backend/app/Modules/Routers/Services/RouterOsHotspotDiscoveryService.php` (new)
  - `backend/app/Modules/Routers/Services/LoginPageManagementService.php`
  - `backend/app/Modules/Routers/Http/Controllers/LoginPageManagementController.php`
  - `backend/tests/Feature/HotspotLoginPageManagementTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F010-01` | `backend/app/Modules/Routers/Services/LoginPageManagementService.php` | `CONFIRMED_DEFECT` (Fixed) | `registerOrQualifyProfile()` previously defaulted `compatibility_status` to `QUALIFIED`, fabricated `routeros_version` (`6.49.17`/`7.16.2`) and `persistent_storage_path` (`flash/hotspot`), accepted caller-asserted `QUALIFIED` status without observed discovery, and accepted `DEFAULT_SAMPLE_ORIGINAL_HTML` as an `ORIGINAL_BASELINE` (and fell back to sample HTML in `previewForProfile()`). Fixed: removed all fictional defaults and sample fallbacks; compatibility is derived strictly from observed RouterOS version & generation (`UNQUALIFIED`/`UNSUPPORTED` fail-closed), caller-forged `QUALIFIED` is rejected (`FORGED_COMPATIBILITY_REJECTED`), and built-in sample or already-patched HTML is rejected (`SAMPLE_HTML_REJECTED_AS_BASELINE`, `MODIFIED_BASELINE_REJECTED`). |
| `F010-02` | `HotspotDiscoveryTransportInterface.php`, `RouterOsHotspotDiscoveryService.php`, `LoginPageManagementService.php`, `LoginPageManagementController.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Added read-only discovery contract (`HotspotDiscoveryTransportInterface`), strict router-local storage path & relative file path validator (`UNSAFE_ROUTER_STORAGE_PATH`), active router & partner/network scope enforcement (`403 UNAUTHORIZED_ROUTER_SCOPE`), complete original file enumeration (`enumeration_complete === true`, non-empty `files`, mandatory `login.html`), per-file and canonical manifest SHA-256 verification (`BASELINE_HASH_MISMATCH`), duplicate baseline idempotency vs conflict rejection (`409 DUPLICATE_ORIGINAL_BASELINE_CONFLICT`), and safe quarantine/requalification (`quarantineUntrustworthyBaseline()`) preserving historical snapshot records. |
| `F010-03` | `RouterOsHotspotDiscoveryService.php`, `LoginPageManagementService.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Replaced `APP_KEY`-only baseline encryption with separate recovery-key `AES-256-GCM` authenticated encryption (`WIFIROAM_BASELINE_AES256GCM_V1`) using `BACKUP_ENCRYPTION_KEY_FILE`/`BACKUP_ENCRYPTION_KEY` (fail-closed `RECOVERY_KEY_UNAVAILABLE` in production when absent), AAD-bound to `profile_id|router_id|partner_id|snapshot_kind`, storing full file manifest + observed router identity/version/scope/timestamp, and performing immediate encrypted read-back + decryption + SHA-256 verification (`verifyBaselineSnapshot()`) before setting `verified_at_utc`. |
| `F010-04` | Physical MikroTik RouterOS v6/v7 HotSpot read-only discovery transport | `EXTERNAL_QUALIFICATION_BLOCKED` | Live RouterOS v6.49.x / v7.15+ device discovery cannot execute in this offline sandbox (no physical hardware lab). Simulated read-only transport is labeled (`LABELED_SIMULATED_TEST_TRANSPORT`) and restricted to automated tests; physical device qualification remains pending Phases 27–28 hardware lab. |

**Local Verification (2026-12-22)**:
- `php -l` on all 5 created/modified PHP files: `PASS` (`0` errors).
- Direct PHP 8.2 runtime assertions (`HOTSPOT_DISCOVERY_F010_ASSERTIONS_PASS`): `18/18 PASS` covering unsafe paths, version/generation compatibility, sample & patched HTML rejection, absent `login.html`, incomplete listing, SHA-256 mismatch, valid manifest digest, separate-key AES-256-GCM encryption/read-back decryption, AAD scope mismatch, ciphertext tamper detection, and production missing-key rejection.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (full MariaDB 10.11.19 PHPUnit suite, 5-job GitHub CI, and physical MikroTik RouterOS v6/v7 lab pending).


---

### File 011 — Hotspot Staging, Deployment, Verification & Restore (`2026-12-22`)
- **Canonical Scope**: `LP-02`–`LP-07`; `23.7`, `23.10`; `25.4`–`25.5` (phase-local batches: Hotspot `LP-02`–`LP-06`, `LP-07`; Phase 23 `23.7`, `23.10`; Phase 25 `25.4`–`25.5`).
- **Touched Files**:
  - `backend/app/Modules/Routers/Contracts/HotspotDeploymentTransportInterface.php` (new)
  - `backend/tests/Support/SimulatedHotspotDeploymentTransport.php` (new, test-only)
  - `backend/app/Modules/Routers/Services/LoginPageManagementService.php`
  - `backend/app/Modules/Routers/Http/Controllers/LoginPageManagementController.php`
  - `backend/app/Modules/Routers/Services/SafeHotspotPatchEngine.php`
  - `backend/tests/Feature/HotspotLoginPageManagementTest.php`
  - `frontend/src/api/client.ts`
  - `frontend/src/components/admin/LoginPageManagementPanel.vue`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F011-01` | `LoginPageManagementController.php`, `LoginPageManagementService.php`, `frontend/src/api/client.ts`, `LoginPageManagementPanel.vue` | `CONFIRMED_DEFECT` (Fixed) | Production API endpoints (`executeOperation` and `publishBatch`) accepted caller-supplied `verified_on_device` and `simulate_verification_failure` booleans, enabling spoofed `INSTALLED_AND_VERIFIED` / `RESTORED_AND_VERIFIED` promotion without real router read-back. Fixed: removed all production trust and frontend usage of those flags; both controller and service now explicitly reject `verified_on_device` and `simulate_verification_failure` with `422 SPOOFED_VERIFICATION_REJECTED`. |
| `F011-02` | `HotspotDeploymentTransportInterface.php`, `LoginPageManagementService.php`, `tests/Support/SimulatedHotspotDeploymentTransport.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Implemented shared authorized deployment transport contract (`stageAssets` -> `activateStagedAssets` -> `readBackVerify` -> `rollbackStagedOrRestore`) with labeled test-only simulator kept strictly under `backend/tests/Support/`. When no live transport is bound, operations remain `AWAITING_VERIFICATION` without promoting observed state; on staging failure, activation failure, read-back timeout, or read-back SHA-256 mismatch, last verified `observed_release_id` and `observed_content_hash` are strictly preserved and automatic rollback is triggered. |
| `F011-03` | `LoginPageManagementService.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Hardened `executeOperation()` with active router authorization (`403 UNAUTHORIZED_ROUTER_SCOPE`), optimistic concurrency stale-job guard (`409 STALE_JOB_CONFLICT` on `expected_observed_content_hash` / `expected_observed_release_id`), `lockForUpdate()` + SQLSTATE `1062` idempotency race recovery, and `app_updater_decoupled: true` manifest isolation. Hardened `publishBatch()` to enforce true canary-first rollout gating (`HALTED_CANARY_FAILED` halts all remaining targets immediately if target 0 fails or is blocked). |
| `F011-04` | `backend/app/Modules/Routers/Services/SafeHotspotPatchEngine.php` | `CONFIRMED_DEFECT` (Fixed) | `removeManagedButton()` replaced matched managed blocks with `"\n"` instead of `""`, causing extra newline drift on repeated `ADD`/`UPDATE` and preventing exact byte-for-byte restoration on `REMOVE`. Fixed to strip cleanly to `""` so repeated patches are byte-idempotent and `removeManagedButton()` restores exact original bytes. |
| `F011-05` | Physical MikroTik RouterOS v6/v7 staging, activation, and read-back qualification | `EXTERNAL_QUALIFICATION_BLOCKED` | Live RouterOS v6.49.x / v7.15+ hardware deployment & restore verification cannot run in this offline sandbox. Software contract & labeled test simulator verified locally; physical RouterOS v6/v7 field qualification remains pending Phases 27–28 hardware lab. |

**Local Verification (2026-12-22)**:
- `php -l` on all 6 created/modified PHP files: `PASS` (`0` errors).
- Direct PHP 8.2 runtime assertions (`HOTSPOT_DEPLOYMENT_F011_ASSERTIONS_PASS`): `10/10 PASS` (bilingual Arabic/English zero-CDN unified page, byte-idempotent reversible patch & exact-byte removal, interrupted staging transfer, stage->activate->read-back exact SHA-256, corrupted read-back hash detection & exact-hash restore, spoofed verification rejection, stale-job guard, canary-first halt, updater decoupling, and zero `verified_on_device` in frontend).
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (MariaDB 10.11.19 PHPUnit, Frontend Vitest/vue-tsc/build, 5-job GitHub CI, and physical MikroTik RouterOS v6/v7 hardware lab pending).


---

### File 012 — Arabic PDF, Excel & Print Fidelity (`2026-12-22`)
- **Canonical Scope**: `20`–`22`; `22.3`, `22.5`–`22.7`; `23.7` (phase-local batches: Phase 22 `22.3`, `22.5`–`22.7`; Phase 23 `23.7`).
- **Touched Files**:
  - `backend/app/Modules/Exports/Services/ArabicRtlPdfRenderer.php`
  - `backend/app/Modules/Exports/Services/OoxmlSpreadsheetWriter.php`
  - `backend/app/Modules/Exports/Services/StatementExportService.php`
  - `backend/app/Modules/Exports/Services/ScopedReportExportService.php`
  - `backend/app/Modules/Exports/Services/BackgroundReportSchedulerService.php`
  - `backend/app/Modules/Exports/Http/Controllers/ExportsPrintController.php`
  - `infra/docker/php/Dockerfile`
  - `backend/tests/Feature/Phase22Part2ExportsAndVoucherPrintTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F012-01` | `ArabicRtlPdfRenderer.php`, `ExportsPrintController.php`, `infra/docker/php/Dockerfile` | `CONFIRMED_DEFECT` (Fixed) | `ArabicRtlPdfRenderer::buildMinimalFallbackPdf()` stripped all non-ASCII (Arabic) characters, truncated output to 120 ASCII chars on 1 page with Helvetica, and returned HTTP 200/201 success; additionally `infra/docker/php/Dockerfile` lacked `chromium` and Arabic fonts (`fonts-noto-core`, `fonts-dejavu-core`). Fixed: removed `buildMinimalFallbackPdf()` entirely; `htmlToPdf()` now requires real headless Chromium (`--disable-background-networking --disable-extensions --disable-sync --disable-default-apps`, `0600` temp files) and fails explicitly with `PDF_RENDERER_UNAVAILABLE` / `PDF_RENDERING_FAILED` mapped to HTTP `503` in `ExportsPrintController`; added multi-page CSS (`thead { display: table-header-group; }`, `tr { break-inside: avoid; }`, `unicode-bidi: isolate` on LTR numbers/Western digits 0–9); documented licensed font provenance (`Noto Sans Arabic` / `Noto Naskh Arabic` / `Noto Kufi Arabic` under SIL OFL 1.1; `DejaVu Sans` under Bitstream Vera License) and installed `chromium fonts-noto-core fonts-dejavu-core` in `infra/docker/php/Dockerfile`. |
| `F012-02` | `ScopedReportExportService.php`, `BackgroundReportSchedulerService.php` | `CONFIRMED_DEFECT` (Fixed) | Both export services hardcoded `['page' => 1, 'per_page' => 100]`, silently truncating rows 101+ on large datasets while keeping full report totals. Fixed by paginating through all pages (up to 10,000 rows) so PDF and Excel exports contain complete authorized rows matching exact authoritative sums. |
| `F012-03` | `OoxmlSpreadsheetWriter.php`, `StatementExportService.php` | `CONFIRMED_DEFECT` (Fixed) | Text cells in `.xlsx` and CSV exports did not neutralize leading spreadsheet formula characters (`=`, `+`, `-`, `@`, TAB, CR), and CSV output lacked RFC 4180 quoting. Added `sanitizeSpreadsheetText()` in `OoxmlSpreadsheetWriter` (preserving genuine numeric cells such as `-45.2500` while prefixing formula-like text with `'`), `0600` temp file permissions, and RFC 4180 + formula-neutralizing `escapeCsvField()` in `StatementExportService`. |
| `F012-04` | Live Chromium binary PDF rendering & `pdftotext` read-back | `EXTERNAL_QUALIFICATION_BLOCKED` | In this offline gVisor sandbox, `/usr/bin/chromium` exits without writing PDF due to container sandbox/zygote restrictions (`net_error -202`), whereas real Chromium + `fonts-noto-core` + `fonts-dejavu-core` are installed in `infra/docker/php/Dockerfile` and run in standard Linux CI (`Backend Core` / `Build & Verify Linux Release Artifact`). |

**Local Verification (2026-12-22)**:
- `php -l` on all 7 modified PHP files: `PASS` (`0` errors).
- Direct PHP 8.2 assertions (`EXPORTS_PDF_EXCEL_F012_ASSERTIONS_PASS`): `22/22 PASS` covering Arabic RTL HTML structure, licensed Noto Sans Arabic font stack, multi-page CSS pagination, BiDi LTR numeric isolation, 75-row preservation, real 120-row `.xlsx` ZIP/XML read-back (`rightToLeft="1"`, formula neutralization for `=`, `+`, `@`, `-text`, preserved negative numeric `<v>-45.2500</v>`, Arabic UTF-8), lossy fallback removal, HTTP `503` mapping, multi-page export loops, CSV escaping, and Dockerfile font/Chromium packages.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (standard Linux CI execution of live Chromium multi-page Arabic PDF rendering + `pdftotext` read-back, MariaDB 10.11.19 PHPUnit, and 5-job GitHub CI pending push).

---

### File 013 — Operational Metrics & Alerts (`2026-12-22`)
- **Canonical Scope**: `22.1`–`22.2`, `22.8`–`22.9`; `24.1`–`24.4` (phase-local batches: Phase 22 `22.1`–`22.2`, `22.8`–`22.9`; Phase 24 `24.1`–`24.4`).
- **Touched Files**:
  - `backend/app/Modules/Billing/Services/BillingAnomalyHoldService.php`
  - `backend/app/Modules/Notifications/Services/NotificationService.php`
  - `backend/app/Modules/Operations/Services/ServiceHealthService.php`
  - `backend/app/Modules/Operations/Services/BackupAndRecoveryService.php`
  - `backend/app/Modules/Operations/Services/OperationsMetricsService.php`
  - `backend/tests/Feature/Phase24Part1HealthLogsAndMetricsTest.php`
  - `frontend/src/api/client.ts`
  - `frontend/src/components/monitor/MonitorSection.vue`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F013-01` | `OperationsMetricsService.php`, `BillingAnomalyHoldService.php` | `CONFIRMED_DEFECT` (Fixed) | `OperationsMetricsService::collectAccountingProcessing()` queried `billing_anomaly_holds` for `['OPEN', 'HELD']` instead of `ACTIVE_HOLD`, always returning `0` for active anomaly holds; `collectLoginPageIndicators()` also missed `STAGING`, `RESTORE_PENDING`, `HALTED_CANARY_FAILED`, and `QUARANTINED`. Added shared `STATUS_ACTIVE_HOLD` / `STATUS_RELEASED` / `STATUS_REVERSED_CONFIRMED` constants in `BillingAnomalyHoldService`, updated `OperationsMetricsService` to query `ACTIVE_HOLD`, `quota_reservations` (`ACTIVE`/`UNCERTAIN`), `outbox_events` (`PENDING`/`FAILED`), and `ServiceHealthService::probeFreeRadiusBoundary()` (now public). |
| `F013-02` | `BackupAndRecoveryService.php`, `OperationsMetricsService.php` | `CONFIRMED_DEFECT` (Fixed) | `BackupAndRecoveryService::computeBinlogRpoStatus()` returned `breach_detected=false` with zero alerts on `NO_CHECKPOINTS_YET`, `OFF_HOST_CHAIN_UNVERIFIED`, and `UNKNOWN`, and `writeHealthStatusMarker()` wrote `status='ok'` / `last_success_utc` while `OperationsMetricsService` expected `status='success'` / `completed_at_utc` / `encrypted`. Aligned the status marker schema (`0600`), added DB-backed `backup_snapshots` + `backup_binlog_checkpoints` inspection with separate `local_status`/`external_status` and timestamps, marked missing/unverified/broken binlog states with `alert_required=true`, and preserved `rpo_rto_certified=false` / `rpo_rto_verified_by_restore_drill=false` (never claiming RPO/RTO achieved without measured representative restore). |
| `F013-03` | `OperationsMetricsService.php`, `BackupAndRecoveryService.php`, `NotificationService.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Expanded bounded, deduplicated bilingual (`message` + `message_ar`, `dedup_key`) alerts covering DB unavailability, RADIUS gateway degradation/silent active routers, unresolved grants/uncertain sessions, accounting/outbox failures & delays, `ACTIVE_HOLD` financial anomalies, queue failures/backlog/staleness, login-page deployment/verification/drift/baseline errors, disk warning/critical thresholds, and local/off-host backup + binlog chain risks. Added optional `dedupKey` deduplication and `SecretRedactor::redactText()` sanitization to `NotificationService::send()`, plus new Prometheus gauges. |
| `F013-04` | `frontend/src/api/client.ts`, `frontend/src/components/monitor/MonitorSection.vue` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Wired `fetchAdminOperationsMetrics()` into `MonitorSection.vue` to render active bilingual operational alerts and `Binlog RPO` state while keeping existing `data-testid` contracts intact. |

**Local Verification (2026-12-22)**:
- `php -l` on all 6 modified PHP files: `PASS` (`0` errors).
- Direct PHP 8.2 assertions (`OPS_METRICS_ALERTS_F013_ASSERTIONS_PASS`): `17/17 PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (MariaDB 10.11.19 PHPUnit, Frontend Vitest/vue-tsc/build, 5-job GitHub CI, and measured representative isolated restore drill for RPO/RTO pending).

---

### File 014 — Cross-Cutting Forensic Audit & Independent QA (`2026-12-22`)
- **Canonical Scope**: `00`–`23`; `23.1`–`23.10` (independent cross-cutting forensic re-audit across architecture, security, RBAC/tenant isolation, deferred-portal boundaries, logging, RTL, lockfiles/licenses, scripts, and templates).
- **Touched Files**:
  - `backend/app/Modules/Core/Services/ProductionBootstrapService.php`
  - `backend/tests/Feature/Phase25Part1BootstrapTest.php`
  - `.env.example`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F014-01` | `ProductionBootstrapService.php`, `Phase25Part1BootstrapTest.php` | `CONFIRMED_DEFECT` (Fixed) | `validateEnvironmentConfig()` checked only `APP_KEY`, `APP_DEBUG`, `RADIUS_REST_INTERNAL_TOKEN`, and `DB_CONNECTION`, omitting fail-closed enforcement of source-controlled governance invariants (`OD-20261221-RELEASE-ACCESS`: `agent_sales_enabled=false`, `customer_accounts_enabled=false`; `ADR-010/011`: no direct checkout, no customer refunds, no breakage revenue; `ADR-013`: max 20 copies, binlog <= 15m). Added fail-closed checks + `auditProductionHardeningWarnings()` for production MFA/NAS-IP/ledger-funding/binlog/scrape-token flags + regression test. |
| `F014-02` | `.env.example` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Root `.env.example` lacked `WIFI_ROAM_RADIUS_REQUIRE_NAS_SOURCE_IP=true` (File 007), `WIFI_ROAM_DISK_CRITICAL_PERCENT=95.0`, and `WIFI_ROAM_OUTBOX_AGE_WARN_SECONDS=300` (File 013). Added all three hardened defaults. |
| `F014-03` | Full Repository (`backend/`, `frontend/`, `infra/`) | `VERIFIED_AND_COMPLETE` (Static/Hygiene) | Independent forensic sweep verified: `216/216` PHP files `php -l PASS` (`0` errors); `25/25` `infra/**/*.sh` `bash -n PASS` (`0` errors); `verify-openapi-sync.py` (`132` paths, `141` operations 100% matched); `infra/network/verify-templates.sh` (`NETWORK_TEMPLATES_VERIFICATION_PASS`); `0` XSS sinks (`v-html`/`innerHTML`/`eval`) in `frontend/src/`; `0` `env()` calls in `backend/app/`; `0` live secrets/private keys; `0` `TODO`/`FIXME`/`PLACEHOLDER`/`MOCK` stubs in production code; `composer.lock` (`78` prod packages, `0` AGPL/incompatible) & `package-lock.json` (`346` packages); `frontend/index.html` `<html lang="ar" dir="rtl">`. |
| `F014-04` | Full CI, MariaDB 10.11.19 PHPUnit, Frontend Vitest/Build & Synthetic Load Benchmark | `EXTERNAL_QUALIFICATION_BLOCKED` | Full PHPUnit/Larastan/Pint, Vitest/`vue-tsc`/ESLint/`vite build`, synthetic concurrency benchmark, and 5-job GitHub CI (`Backend Core`, `Frontend Core`, `Linux Scripts/Network Templates/Secret Hygiene`, `Verify Candidate`, `Build & Verify Linux Release Artifact`) require standard Linux CI with `vendor/`, `node_modules/`, and MariaDB 10.11.19. |

**Local Verification (2026-12-22)**:
- Full-repo `php -l`: `216/216 PASS` (`0` errors).
- Full-repo `bash -n` on `infra/**/*.sh`: `25/25 PASS` (`0` errors).
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (5-job GitHub CI, MariaDB 10.11.19 PHPUnit, Frontend Vitest/build, and synthetic concurrency load run pending).

---

### File 015 — Encrypted Backup Key Provisioning & Retention (`2026-12-22`)
- **Canonical Scope**: `24.5`–`24.7`; `ADR-013` (single phase-local batch: Phase 24 `24.5`–`24.7`).
- **Touched Files**:
  - `docker-compose.prod.yml`
  - `infra/systemd/wifi-roam-backup.service`
  - `infra/scripts/backup-mariadb.sh` (mode `0755` + protected lock path + world-readable key rejection)
  - `infra/scripts/migrate-with-binlog.sh` (mode `0755`)
  - `backend/app/Modules/Operations/Services/BackupAndRecoveryService.php`
  - `backend/tests/Feature/BackupAndRecoveryGoogleDriveTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F015-01` | `docker-compose.prod.yml` | `CONFIRMED_DEFECT` (Fixed) | Production Compose did not mount the protected backup encryption key file into `app` or `scheduler`. Added least-privilege read-only bind mount `${WIFI_ROAM_BACKUP_KEY_FILE:-/etc/wifi-roam/backup.key}:/etc/wifi-roam/backup.key:ro` strictly on `app` and `scheduler` (not on `worker`, `queue-reports`, `nginx`, `freeradius`, or `mariadb`), documenting `root:33` (`www-data`) `0440`/`0640` host permissions and designating `scheduler` as the single authoritative backup scheduler in Compose deployments. |
| `F015-02` | `infra/systemd/wifi-roam-backup.service`, `infra/scripts/backup-mariadb.sh` | `CONFIRMED_DEFECT` (Fixed) | `infra/scripts/backup-mariadb.sh` had mode `0644` (non-executable) while `wifi-roam-backup.service` invoked it directly; `backup-mariadb.sh` also defaulted `LOCK_FILE` to world-writable `/tmp/wifi_roam_backup.lock`. Fixed executable mode (`0755`), updated `ExecStart=/usr/bin/env bash /var/www/wifi-roam/infra/scripts/backup-mariadb.sh`, added `UMask=0077`, `PrivateTmp=true`, and `ConditionPathExists=!/run/wifi-roam/docker-scheduler.active` single-authority guard, and moved default `LOCK_FILE` to `${BACKUP_DIR}/.wifi_roam_backup.lock`. |
| `F015-03` | `BackupAndRecoveryService.php`, `infra/scripts/backup-mariadb.sh`, `BackupAndRecoveryGoogleDriveTest.php` | `CONFIRMED_DEFECT` (Fixed) | Configured `BACKUP_ENCRYPTION_KEY_FILE` previously fell through when missing/unreadable in PHP and accepted world-readable (`0644`) key files in both PHP and Bash. Enforced fail-closed rejection (`BACKUP_ENCRYPTION_KEY_FILE_UNREADABLE`, `BACKUP_ENCRYPTION_KEY_FILE_INSECURE_PERMISSIONS`, `BACKUP_ENCRYPTION_KEY_FILE_EMPTY`; Bash `insecure_world_readable_key_file`) and added regression test in `BackupAndRecoveryGoogleDriveTest.php`. |
| `F015-04` | Disposable Production Compose & Live MariaDB Dump/Retention Qualification | `EXTERNAL_QUALIFICATION_BLOCKED` | Full `docker compose -f docker-compose.prod.yml` end-to-end backup run with live MariaDB 10.11.19 `mariadb-dump` and PHPUnit suite requires Docker daemon / standard Linux CI (`Backend Core` / `Build & Verify Linux Release Artifact`). |

**Local Verification (2026-12-22)**:
- `php -l` on modified PHP files: `PASS` (`2/2`, `0` errors).
- `bash -n` on `backup-mariadb.sh`, `lib-backup-crypto.sh`, `verify-backup.sh`: `PASS` (`0` errors).
- Live sandbox crypto & script execution (`BACKUP_KEY_PROVISIONING_F015_LIVE_PASS`): `5/5 PASS` (executable `0755` script, missing key fail-closed, world-readable `0644` key fail-closed, real OpenSSL `aes-256-cbc -pbkdf2 -iter 600000` + `lib-backup-crypto.sh` HMAC-SHA256 round-trip, wrong-key rejection, and tampered-ciphertext rejection).
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (disposable production-equivalent Docker Compose run, MariaDB 10.11.19 PHPUnit, and 5-job GitHub CI pending).

---

### File 016 — Binlog Shipping & Authenticated Host Receipts (`2026-12-22`)
- **Canonical Scope**: `24.5`–`24.10`; `24.3`; `ADR-013` (phase-local batch: Phase 24 `24.3`, `24.5`–`24.10`).
- **Touched Files**:
  - `infra/scripts/ship-mariadb-binlogs.sh`
  - `infra/systemd/wifi-roam-binlog.service`
  - `backend/app/Modules/Operations/Services/BackupAndRecoveryService.php`
  - `backend/routes/console.php`
  - `backend/tests/Feature/BackupAndRecoveryGoogleDriveTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F016-01` | `BackupAndRecoveryService.php`, `backend/routes/console.php`, `infra/scripts/ship-mariadb-binlogs.sh` | `CONFIRMED_DEFECT` (Fixed) | Application `shipBinlogCheckpoint()` only recorded local `SHOW MASTER STATUS` JSON coordinates (`LOCAL_ONLY`, `chain_valid=false`) while host `ship-mariadb-binlogs.sh` had no authenticated receipt channel into the application. Implemented domain-separated HMAC-SHA256 (`wifi-roam:binlog-host-receipt-v1\0`) host receipt emission in `ship-mariadb-binlogs.sh` (only after verified off-host readback), narrow CLI ingestion command `php artisan wifi-roam:ingest-binlog-receipt` (zero UI shell/Docker exposure), and `BackupAndRecoveryService::ingestHostBinlogReceipt()` validating schema, UUID anti-replay/idempotency, `remote_sha256 === manifest_sha256`, HMAC-SHA256 signature, freshness (`<= 30m`, not future), and monotonic sequence progression. |
| `F016-02` | `infra/scripts/ship-mariadb-binlogs.sh`, `infra/systemd/wifi-roam-binlog.service`, `BackupAndRecoveryService.php` | `CONFIRMED_DEFECT` (Fixed) | Moved `ship-mariadb-binlogs.sh` default `LOCK_FILE` out of `/tmp` into `${BINLOG_ARCHIVE_DIR}/.wifi_roam_binlog_ship.lock`, rejected world-readable (`0644`) `BACKUP_ENCRYPTION_KEY_FILE`, set `0600` on local checkpoint manifest files, hardened `wifi-roam-binlog.service` with `/usr/bin/env bash`, `ProtectHome=true`, `PrivateTmp=true`, and added full acceptance tests in `BackupAndRecoveryGoogleDriveTest.php` (also fixing `verifySnapshot` -> `verifySnapshotIntegrity` call). |
| `F016-03` | Live Disposable MariaDB Binlog Rotation & Off-Host Shipping Timing Qualification | `EXTERNAL_QUALIFICATION_BLOCKED` | Real MariaDB 10.11.19 `FLUSH BINARY LOGS` rotation, `rclone` off-host readback, and RPO timing measurement require live MariaDB + remote destination in standard Linux CI / staging VPS. |

**Local Verification (2026-12-22)**:
- `php -l` on all 3 modified PHP files: `PASS` (`0` errors).
- `bash -n infra/scripts/ship-mariadb-binlogs.sh`: `PASS` (`0` errors).
- Cross-language Python->PHP HMAC-SHA256 receipt parity test (`BINLOG_RECEIPT_F016_PYTHON_TO_PHP_HMAC_PARITY_PASS`): `PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (disposable MariaDB 10.11.19 binlog rotation, PHPUnit suite, and 5-job GitHub CI pending).

---

### File 017 — Google Drive OAuth & Verified Recovery Retrieval (`2026-12-22`)
- **Canonical Scope**: `24.5`–`24.10`; `ADR-013`; Owner Decisions `Q23`–`Q29` (phase-local batch: Phase 24 `24.5`–`24.10`).
- **Touched Files**:
  - `backend/app/Modules/Operations/Services/GoogleDriveOAuthAdapter.php`
  - `backend/app/Modules/Operations/Services/BackupAndRecoveryService.php`
  - `backend/routes/console.php`
  - `backend/tests/Feature/BackupAndRecoveryGoogleDriveTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F017-01` | `GoogleDriveOAuthAdapter.php`, `BackupAndRecoveryService.php`, `backend/routes/console.php` | `CONFIRMED_DEFECT` (Fixed) | `GoogleDriveOAuthAdapter` had upload/metadata/delete/revoke paths but no independent encrypted download/retrieval workflow. Added `GoogleDriveOAuthAdapter::downloadEncryptedFile()` (`alt=media`, atomic `0600` temp-file write, strict SHA-256 verification), `BackupAndRecoveryService::retrieveVerifiedExternalSnapshot()` (isolated `0700` staging directory, full `.enc` + `.sha256` + `.hmac` triplet download, SHA-256 + domain-separated HMAC-SHA256 + OpenSSL AES-256-CBC/PBKDF2 + `gzip -t` verification, automatic staging cleanup & audit logging on failure), and narrow CLI `php artisan wifi-roam:retrieve-external-backup`. |
| `F017-02` | `GoogleDriveOAuthAdapter.php` | `CONFIRMED_DEFECT` (Fixed) | Added fail-closed narrow scope enforcement (`GOOGLE_DRIVE_SCOPE_MUST_BE_NARROW_DRIVE_FILE` strictly enforcing `https://www.googleapis.com/auth/drive.file`), explicit `GOOGLE_DRIVE_QUOTA_EXCEEDED` (HTTP 403 `storageQuotaExceeded`) and `GOOGLE_DRIVE_UNAUTHORIZED_TOKEN` (HTTP 401) classification, and full acceptance tests in `BackupAndRecoveryGoogleDriveTest.php`. |
| `F017-03` | Live Authorized Google Drive Free Test Account Upload/Download/Decrypt Proof | `EXTERNAL_QUALIFICATION_BLOCKED` | Live OAuth 2.0 upload + independent download + decryption against a separately authorized free test Google Drive account cannot run in this offline sandbox without authorized OAuth credentials and internet egress. Software boundaries & HTTP-faked end-to-end retrieval + real OpenSSL decryption are implemented and verified locally; live provider proof remains blocked pending authorized test account execution. |

**Local Verification (2026-12-22)**:
- `php -l` on all 4 modified PHP files: `PASS` (`0` errors).
- Direct PHP 8.2 assertions (`GDRIVE_RETRIEVAL_F017_ASSERTIONS_PASS`): `7/7 PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (MariaDB 10.11.19 PHPUnit, 5-job GitHub CI, and live authorized Google Drive test account proof pending).

---

### File 018 — Isolated PITR Reconciliation & RPO/RTO (`2026-12-22`)
- **Canonical Scope**: `24.8`–`24.10`; `25.5`; `ADR-013` (phase-local batches: Phase 24 `24.8`–`24.10`; Phase 25 `25.5`).
- **Touched Files**:
  - `infra/scripts/restore-mariadb-pitr.sh`
  - `backend/app/Modules/Operations/Services/RecoveryReconciliationService.php`
  - `backend/app/Modules/Operations/Services/BackupAndRecoveryService.php`
  - `backend/routes/console.php`
  - `docs/BACKUP_AND_RECOVERY.md`
  - `backend/tests/Feature/Phase24Part3RecoveryReconciliationTest.php`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F018-01` | `BackupAndRecoveryService.php`, `backend/routes/console.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Preserved `runIsolatedRecoveryDrill()` as `PREFLIGHT_ONLY`/`BLOCKED` (UI preflight never releases safety holds or fabricates RPO/RTO). Added `BackupAndRecoveryService::ingestIsolatedRecoveryDrillReceipt()` and narrow CLI `php artisan wifi-roam:ingest-recovery-drill-receipt` validating schema `wifi-roam.recovery-drill-receipt.v1`, UUID anti-replay/conflict, domain-separated HMAC-SHA256 (`wifi-roam:recovery-drill-receipt-v1\0`), `isolated_target_verified=true`, `database_restored=true`, `binlogs_replayed=true`, `reconciliation_passed=true`, strict RPO `<=900s` & RTO `<=3600s` grading, and `safety_hold_released=false`. Updated `getStatus()` so only HMAC-authenticated isolated drill rows surface real measured RPO/RTO while preflight/legacy rows remain `UNVERIFIED_LEGACY`/`null`. |
| `F018-02` | `infra/scripts/restore-mariadb-pitr.sh`, `docs/BACKUP_AND_RECOVERY.md` | `CONFIRMED_DEFECT` (Fixed) | Added fail-closed world-readable permission rejection on `BACKUP_ENCRYPTION_KEY_FILE`, elapsed RTO measurement (`START_EPOCH` -> `END_EPOCH`), optional `0600` HMAC-SHA256 authenticated `wifi-roam.recovery-drill-receipt.v1` emission via `WR_RECOVERY_RECEIPT_OUT`, and documented the isolated PITR lab, receipt import, safety-hold boundary, and abort/rollback runbook in `docs/BACKUP_AND_RECOVERY.md`. |
| `F018-03` | `RecoveryReconciliationService.php`, `Phase24Part3RecoveryReconciliationTest.php` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Extended `verifyAndReconcile()` to also verify `partner_entitlements` (non-negative `gross_amount`/`billable_bytes` & zero orphaned `journal_entry_id`) and `router_page_snapshots` `ORIGINAL_BASELINE` integrity (non-empty `encrypted_payload`, 64-hex `payload_sha256`, non-empty `key_ref`, `immutable_protected=true`) alongside existing ledger, quota, statement archive, and `ACTIVE`->`UNCERTAIN` session lock checks. Added focused File 018 acceptance tests. |
| `F018-04` | Live Isolated MariaDB `10.11.19` Source-Loss PITR & Measured RPO/RTO Proof | `EXTERNAL_QUALIFICATION_BLOCKED` | Live disposable MariaDB `10.11.19` source-loss PITR execution, measured source-loss RPO (`<=15m`) & RTO (`<=60m`), live Google Drive retrieval, MariaDB PHPUnit, and 5-job GitHub CI cannot run in this offline sandbox (no MariaDB/Docker daemon, no internet/GitHub remote). Software verification, script hardening, and cross-language Python->PHP HMAC parity passed locally; live RPO/RTO qualification remains blocked until executed on an isolated Linux/Docker host. |

**Local Verification (2026-12-22)**:
- `php -l` on all 4 modified PHP files: `PASS` (`0` errors).
- `bash -n infra/scripts/restore-mariadb-pitr.sh`: `BASH_SYNTAX_OK` (`0755`).
- Live world-readable key rejection on `restore-mariadb-pitr.sh`: `WORLD_READABLE_KEY_REJECTED_OK`.
- Live Python -> PHP HMAC-SHA256 drill receipt parity: `PITR_RECEIPT_F018_PYTHON_TO_PHP_HMAC_PARITY_PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (isolated MariaDB `10.11.19` source-loss PITR drill, measured RPO/RTO proof, live Google Drive retrieval, PHPUnit suite, and 5-job GitHub CI pending).

---

### File 019 — Preserve & Reverify Installer/Updater (`25.1`–`25.6`) (`2026-12-22`)
- **Canonical Scope**: `25.1`–`25.6`; `A41`; `LP-03`–`LP-05` (split into phase-local batches: Phase 25 Batch 1 `25.1`–`25.5`, Batch 2 `25.6`).
- **Touched Files**:
  - `Dockerfile`
  - `compose.yaml`
  - `infra/scripts/install-ubuntu.sh`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F019-01` | `Dockerfile` vs `infra/docker/php/Dockerfile` | `CONFIRMED_DEFECT` (Fixed) | Root `Dockerfile` had drifted behind `infra/docker/php/Dockerfile` after File 012 (missing `chromium fonts-noto-core fonts-dejavu-core`), which would fail `.github/workflows/release.yml:114` (`cmp Dockerfile infra/docker/php/Dockerfile`). Synced root `Dockerfile` identically to `infra/docker/php/Dockerfile` (`cmp` PASS). |
| `F019-02` | `compose.yaml` vs `docker-compose.prod.yml` | `CONFIRMED_DEFECT` (Fixed) | Root `compose.yaml` had drifted behind `docker-compose.prod.yml` after Files 007 and 015 (missing `freeradius_clients_d` volume and read-only `WIFI_ROAM_BACKUP_KEY_FILE` mount on `app`/`scheduler`, while retaining removed `WIFI_ROAM_WG_SUBNET`), which would fail `infra/scripts/install-ubuntu.sh:46` (`cmp compose.yaml docker-compose.prod.yml`). Synced root `compose.yaml` identically to `docker-compose.prod.yml` (`cmp` PASS). |
| `F019-03` | `infra/scripts/install-ubuntu.sh` | `CONFIRMED_DEFECT` (Fixed) | `install-ubuntu.sh` did not export `WIFI_ROAM_BACKUP_KEY_FILE` or provision a protected `$SECRETS_DIR/backup.key` regular file before Compose startup, risking Docker auto-creating `/etc/wifi-roam/backup.key` as an empty directory on fresh hosts. Added `BACKUP_KEY_FILE` path/symlink validation, export `WIFI_ROAM_BACKUP_KEY_FILE`, and atomic `0640` (`root:33`) / `0600` key generation on clean install. |
| `F019-04` | Root CLI wrappers (`install.sh`, `backup.sh`, `restore.sh`, `update.sh`, `rollback.sh`, `healthcheck.sh`), `host-updater.py`, `verify-release-artifact.py`, and Live Docker Engine Qualification | `VERIFIED_AND_COMPLETE` (local CLI/static) / `EXTERNAL_QUALIFICATION_BLOCKED` (live Docker Compose startup, clean/repeat/resume install, compatible image rollback, 5-job GitHub CI) | Verified `0755` executable modes, `bash -n` on all 19 root+infra shell scripts, `py_compile` on all 4 infra Python scripts, zero `down -v`/`volume rm` destructive commands, live root CLI malformed-argument & direct-overwrite/rollback refusal (`exit 2`/`78`), and unsigned release artifact rejection (`exit 2`). Live Docker Engine Compose startup, repeat/collision/resume install, compatible image rollback, and 5-job GitHub CI remain blocked in this offline sandbox without a Docker daemon or GitHub remote. |

**Local Verification (2026-12-22)**:
- `cmp Dockerfile infra/docker/php/Dockerfile`: `DOCKERFILE_PARITY_OK`.
- `cmp compose.yaml docker-compose.prod.yml`: `COMPOSE_PARITY_OK`.
- `bash -n` across all 19 root + `infra/scripts/*.sh` scripts & `py_compile` across all 4 `infra/scripts/*.py`: `PASS`.
- Root CLI guard & unsigned artifact tests: `BACKUP_CLI_GUARD_OK`, `RESTORE_CLI_GUARD_OK`, `ROLLBACK_CLI_GUARD_OK`, `UPDATE_CLI_GUARD_OK`, `UNSIGNED_ARTIFACT_REJECTED_OK (rc=2)`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (disposable Ubuntu Docker Engine Compose install/repeat/rollback qualification and 5-job GitHub CI pending).

---

### File 020 — Network Templates & Linux Native Qualification (`2026-12-22`)
- **Canonical Scope**: `25.7`; `15.6`, `15.9`; `LP-03`/`LP-07` (phase-local batches: Phase 25 `25.7`, Phase 15 `15.6`/`15.9`).
- **Touched Files**:
  - `infra/network/vpn/strongswan-ikev2-server.conf.template` (new)
  - `infra/network/firewall/nftables-wifi-roam.conf.template`
  - `infra/network/vpn/mikrotik-v7-wireguard.rsc.template`
  - `infra/network/vpn/mikrotik-v6-ikev2-ipsec.rsc.template`
  - `infra/network/verify-templates.sh`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F020-01` | `infra/network/vpn/strongswan-ikev2-server.conf.template` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Central Linux IKEv2 server gateway profile for RouterOS v6 NAS devices was missing. Added `strongswan-ikev2-server.conf.template` (`swanctl.conf` format, IKEv2 `aes256-sha256-modp2048`, FQDN mutual identity, per-router `<ROUTER_IPSEC_PSK>`, strict `/32` selectors `10.250.0.1/32` <-> `<ROUTER_TUNNEL_IP>/32`, zero default-route hijacking). |
| `F020-02` | `infra/network/firewall/nftables-wifi-roam.conf.template` | `CONFIRMED_DEFECT` (Fixed) | Added IKEv2/IPsec WAN ingress (`udp { 500, 4500 }` + `esp`), IPsec-verified RADIUS ingress (`meta ipsec exists udp dport { 1812, 1813 }` in `input` & `forward`), and scoped CoA/Disconnect UDP `3799` egress (`oifname "<VPN_IFACE>"` / `meta ipsec exists` accept, `oifname "<WAN_IFACE>"` drop) while preserving zero public exposure of DB/Valkey/RADIUS/Monitoring across IPv4/IPv6. |
| `F020-03` | `mikrotik-v7-wireguard.rsc.template`, `mikrotik-v6-ikev2-ipsec.rsc.template` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Added `br-wifiroam-lo` `/32` loopback bridge + `srcnat` IPsec NAT-bypass rule + `remote-id=fqdn:<SERVER_FQDN_ID>` to RouterOS v6 template; added `wifi-roam-managed:` scoped comments, `place-before=0` CoA rule ordering, and exact non-destructive `SCOPED ROLLBACK` command blocks to both v6 and v7 templates (preserving existing local Hotspot users, profiles, queues, and default routes). |
| `F020-04` | `infra/network/verify-templates.sh` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Expanded verifier to cover all 6 templates, enforce zero live secrets, balanced braces across Nginx/nftables/strongSwan, strict `/32` scope (fail if `0.0.0.0/0` or `::/0` appears in non-comment VPN config), CoA egress scoping, rollback markers, synthetic placeholder rendering check, and native `nft -c -f` / `nginx -t` execution whenever binaries are present in Linux CI. |
| `F020-05` | Native `nginx -t`, `nft --check`, Isolated Namespace Packet-Flow Tests, Physical RouterOS v6/v7 Lab & Authorized VPS Validation | `EXTERNAL_QUALIFICATION_BLOCKED` | `nginx`, `nft`, `wg`, and `swanctl` binaries and privileged Linux network namespaces are not installed in this offline sandbox; physical MikroTik v6/v7 lab and authorized VPS validation remain separate Group G gates. Template static/synthetic checks pass locally; native parser, isolated packet-flow, and 5-job GitHub CI qualification remain pending external Linux CI / lab execution. |

**Local Verification (2026-12-22)**:
- `bash -n infra/network/verify-templates.sh`: `PASS` (`0755`).
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS` (`6/6` templates, zero secrets, balanced braces, firewall & CoA egress invariants, v6/v7/strongSwan parity, zero `0.0.0.0/0`, synthetic nftables placeholder check PASS; native `nft`/`nginx` skipped due to missing binaries in offline sandbox).
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (Linux CI native `nginx -t` / `nft --check`, isolated packet-flow checks, 5-job GitHub CI, and physical RouterOS v6/v7 / VPS validation pending).

---

### File 021 — Versioned Upgrade & Real Recovery Qualification (`2026-12-22`)
- **Canonical Scope**: `25.8`; `24.10`; `A41`; `LP-03`–`LP-05` (phase-local batches: Phase 25 `25.8`, Phase 24 `24.10`).
- **Touched Files**:
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`
  (Zero unnecessary production code churn; existing `HostUpdateCoordinator.php`, `PlatformUpdaterService.php`, `host-updater.py`, and `verify-release-artifact.py` verified against current source.)

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F021-01` | `PlatformUpdaterService.php`, `HostUpdateCoordinator.php`, `infra/scripts/host-updater.py`, `infra/scripts/verify-release-artifact.py`, `Phase25Part3UpgradeAndRecoveryQualificationTest.php` | `VERIFIED_AND_COMPLETE` (Software & Cryptographic Staging) | Confirmed `currentVersion()` rejects cached version in non-test environments; `executeUpdate()` fails closed (`503 HOST_UPDATER_NOT_QUALIFIED`) so caller-supplied checksum pairs never authorize host execution; `HostUpdateCoordinator` enforces `super_admin`, blocks `DEVICE_PAGE_MUTATION_FORBIDDEN` (`422`), enforces `CONCURRENT_UPDATE_LOCKED` (`409`) and `RECOVERY_GRANT_HOLD_ACTIVE` (`409`), separates `IMAGE_ROLLBACK` from schema recovery (`422`), and drains active/uncertain sessions + outbox before pre-upgrade encrypted backup. Executed 5 live OpenSSL RSA-2048 cryptographic staging tests against `verify-release-artifact.py` (`RELEASE_ARTIFACT_F021_LIVE_TESTS_PASS` 5/5). |
| `F021-02` | Live Disposable Ubuntu/Docker Multi-Version Upgrade Lab, Real DDL Failure Injection, Live MariaDB `10.11.19` PITR, Live Google Drive Test Account Retrieval & 5-Job GitHub CI | `EXTERNAL_QUALIFICATION_BLOCKED` | Installing two real signed versioned artifacts in a disposable Docker Engine lab, seeding representative data, executing panel-triggered upgrade + real DDL/service-readiness failure injection + compatible image rollback vs isolated PITR recovery, retrieving encrypted backups from a live authorized Google Drive test account, and running the 5-job GitHub CI pipeline require Docker Engine, MariaDB `10.11.19`, authorized Google Drive OAuth credentials, and GitHub Actions. Step `25.8` is NOT certified and accepted Alpha is NOT packaged from local checks alone. |

**Local Verification (2026-12-22)**:
- Live OpenSSL RSA-2048 `verify-release-artifact.py` suite (`RELEASE_ARTIFACT_F021_LIVE_TESTS_PASS`): `5/5 PASS` (`--dry-run`, `--stage`, duplicate stage rejection, tampered signature rejection, tampered archive bytes rejection).
- `python3 -m py_compile infra/scripts/host-updater.py infra/scripts/verify-release-artifact.py`: `PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (Step `25.8` & `24.10` live disposable multi-version Docker lab, DDL failure injection, live Google Drive retrieval, and 5-job GitHub CI explicitly `EXTERNAL_QUALIFICATION_BLOCKED`).

---

### File 022 — Alpha Packaging, Provenance & Release Evidence (`2026-12-22`)
- **Canonical Scope**: `25.9`–`25.10`; `A41`; `LP-02`–`LP-04`, `LP-07` (phase-local batch: Phase 25 `25.9`–`25.10`).
- **Touched Files**:
  - `infra/scripts/generate-release-manifest.py` (new)
  - `.github/workflows/release.yml`
  - `infra/scripts/verify-release.sh`
  - `docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json`

| Finding ID | Location | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F022-01` | `docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json` | `CONFIRMED_DEFECT` (Fixed) | Migration count was already corrected to `33`, but `container_images_pinned.php_fpm_base` was stale (`php:8.2.27-fpm-bookworm` vs actual `php:8.2.37-fpm-bookworm`), `freeradius_base` was omitted, and `signing_authority` did not distinguish ephemeral CI/lab keys from owner-controlled signing. Corrected all three fields. |
| `F022-02` | `infra/scripts/generate-release-manifest.py`, `.github/workflows/release.yml` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Verified `.github/workflows/release.yml` already gates `package-and-verify-linux-release` behind `verify-candidate` (`needs: [verify-candidate]`), Trivy scans, Compose/installer smoke tests, and `release-artifact-integrity.py`. Added deterministic `infra/scripts/generate-release-manifest.py` computing exact `migration_files_count` (`33`) + per-file SHA-256 checksums, `hotspot/v1` hashes, live pinned container tags + built Docker image IDs, Dockerfile/Compose parity booleans, explicit `signing_authority: EPHEMERAL_CI_LAB_ONLY`, and `external_qualification_status` (`false`), and wired it into `.github/workflows/release.yml` artifact upload. |
| `F022-03` | `infra/scripts/verify-release.sh` | `INCOMPLETE_IMPLEMENTATION` (Fixed) | Added `python3 infra/scripts/verify-openapi-sync.py` to `verify-release.sh` so local release verification enforces OpenAPI `132 paths / 141 ops` contract parity alongside Pint/PHPStan/PHPUnit/Vitest/templates. |
| `F022-04` | Official Signed Alpha Tag/Publication, 5-Job GitHub CI Packaging & Owner Release Signing Authority | `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` | Accepted Alpha packaging & publication remain strictly blocked pending Step `25.8` live disposable upgrade/recovery qualification, fresh 5-job GitHub CI run on the exact candidate SHA, and owner-controlled release signing key authorization. No Alpha tag or accepted release was issued. |

**Local Verification (2026-12-22)**:
- `python3 -m py_compile infra/scripts/generate-release-manifest.py`: `PASS` (`0755`).
- Live provenance manifest generation & assertions (`PROVENANCE_MANIFEST_F022_ASSERTIONS_PASS`): `10/10 PASS` (`33` migrations + checksums, `php:8.2.37-fpm-bookworm`, `mariadb:10.11.19`, `freeradius:3.2.6-alpine`, Dockerfile/Compose parity `true`, `owner_release_signed: false`, `commercial_readiness: false`).
- `bash -n infra/scripts/verify-release.sh`: `PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS: 132 paths, 141 operations 100% matched`.
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Decision**: `SOFTWARE_PASS_EXTERNAL_PENDING` (candidate packaging/provenance tooling verified locally; official Alpha tag/publication blocked pending Step `25.8`, 5-job GitHub CI, and owner signing authority).

---

### File 023 — Phase 26 Batch 1: Capacity, Hosting, TLS & Hardening (`2026-12-22`)
- **Canonical Scope**: `26.1`–`26.5` (single 5-step phase-local batch in Phase 26).
- **Touched Files**:
  - `infra/cloud/vps-preflight-check.sh`
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F023-01` | `26.1`–`26.2` | `VERIFIED_AND_COMPLETE` (Preparation) / `OWNER_DECISION_REQUIRED` (Provider & Budget Selection) | Verified `docs/phases-26-29/PHASE26_CAPACITY_AND_HOSTING.md` grounds Tier 1–3 sizing in Phase `23.8` synthetic baselines (`4.20 ms` authorize p95, `2.60 ms` acct p95, `300s` Interim-Update cadence, 20-snapshot + `<=15m` binlog storage growth, scaling triggers) and separates measured vs assumed metrics. Dated live VPS quotes, Yemen/GCC partner RTT/loss probes, and budget approval remain `OWNER_DECISION_REQUIRED` — zero paid actions executed. |
| `F023-02` | `26.3`–`26.5` | `CONFIRMED_DEFECT` (Fixed in Preflight Script) | `infra/cloud/vps-preflight-check.sh` previously checked bare-metal binaries and `ufw` instead of Wi-Fi Roam's Docker-native stack and `nftables`. Upgraded it (read-only) to verify Docker Engine + Compose, `openssl`/`nft`/`nginx`/`certbot`, UTC timezone + NTP sync, `nftables` `inet wifi_roam_filter`, SSH `PermitRootLogin no` + `PasswordAuthentication no`, zero public wildcard listeners (`0.0.0.0`/`[::]`) on `3306/6379/1812/1813/3799/9090/3001`, and protected `/etc/wifi-roam/backup.key` permissions. |
| `F023-03` | `26.3`–`26.5` | `OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED` | Provisioning one authorized VPS (`26.3`), configuring owner-controlled DNS + Let's Encrypt HTTPS + `certbot renew --dry-run` (`26.4`), and executing live host SSH/nftables hardening + anti-lockout rollback + WAN port-scan verification (`26.5`) require explicit owner budget/domain/host authorization and a live VPS. Zero external provisioning or domain/TLS changes were executed. |

**Local Verification (2026-12-22)**:
- `bash -n infra/cloud/vps-preflight-check.sh`: `PASS` (`0755`).
- Read-only execution of `infra/cloud/vps-preflight-check.sh` on sandbox: executed cleanly with zero host mutations and honest `WARN` markers for unprovisioned VPS-only binaries/firewall.
- **Decision**: `OWNER_DECISION_REQUIRED` (with `SOFTWARE_PASS_EXTERNAL_PENDING` on local preparation tooling; Steps `26.3`–`26.5` live VPS/DNS/TLS/hardening blocked pending explicit owner authorization).

---

### File 024 — Phase 26 Batch 2: Secure VPN, Protected Config & Monitoring (`2026-12-22`)
- **Canonical Scope**: `26.6`–`26.8` (single 3-step phase-local batch completing Phase 26 preparation).
- **Touched Files**:
  - `infra/monitoring/docker-compose.monitoring.yml`
  - `infra/monitoring/prometheus.yml`
  - `infra/monitoring/alerts.yml` (new)
  - `infra/scripts/validate-env.sh`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F024-01` | `26.8` | `CONFIRMED_DEFECT` (Fixed) | `infra/monitoring/docker-compose.monitoring.yml` attached monitoring containers to `wifi_roam_dev` instead of production `wifi_roam_edge`, omitted the `/etc/prometheus/metrics_token:ro` mount required by `prometheus.yml`, and lacked Prometheus alert rules. Fixed network alignment to `wifi_roam_edge`, mounted read-only `WIFI_ROAM_METRICS_TOKEN_FILE` and `alerts.yml`, and created `infra/monitoring/alerts.yml` with 5 operational alert rules wired to `OperationsMetricsService` gauges while keeping UIs strictly bound to `127.0.0.1`. |
| `F024-02` | `26.7` | `CONFIRMED_DEFECT` (Fixed) | `infra/scripts/validate-env.sh` did not reject symlinks or world-readable `.env` secret files (`0644`). Hardened `validate-env.sh` fail-closed against symlinks and world-readable permissions without printing any secret value. |
| `F024-03` | `26.6`–`26.8` | `OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED` | Live VPS activation of WireGuard v7 + strongSwan IKEv2 v6 gateways (`26.6`), live production `.env`/per-NAS secret injection & owner Google Drive OAuth linking (`26.7`), and live Prometheus/Uptime Kuma monitoring + Yemen/GCC network RTT probes + service-failure alert drill (`26.8`) cannot run without an owner-authorized VPS (`26.3`–`26.5`). Phase 26 material acceptance remains blocked pending owner provisioning approval. |

**Local Verification (2026-12-22)**:
- `bash -n infra/scripts/validate-env.sh` + live tests: `1_WORLD_READABLE_ENV_REJECTED_OK`, `2_SYMLINK_ENV_REJECTED_OK`, `3_PROTECTED_ENV_VALIDATED_OK` (zero secret leakage).
- YAML & invariant validation on `infra/monitoring/*`: `MONITORING_OVERLAY_F024_YAML_PASS`.
- **Decision**: `OWNER_DECISION_REQUIRED` (with `SOFTWARE_PASS_EXTERNAL_PENDING` on local monitoring/env-validation tooling; live Phase 26.6–26.8 host activation blocked pending Phase 26.3–26.5 VPS provisioning).

---

### File 025 — Phase 27 Batch 1: Deploy, Initialize, Inventory & Pilot Routers (`2026-12-22`)
- **Canonical Scope**: `27.1`–`27.5` (single 5-step phase-local batch in Phase 27).
- **Touched Files**:
  - `docs/phases-26-29/PHASE27_DEPLOYMENT_AND_DEVICE_INTEGRATION.md`
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F025-01` | `27.2`, `27.4` | `CONFIRMED_DEFECT` (Fixed in Runbook) | Reconciled `PHASE27_DEPLOYMENT_AND_DEVICE_INTEGRATION.md` against remediated Files `007`, `015`, and `020`: added `wifi-roam:sync-freeradius-clients --validate` for per-NAS `/32` `clients.d`, aligned single-backup-scheduler guard (Docker `scheduler` vs host `wifi-roam-backup.timer` mutex), and paired `strongswan-ikev2-server.conf.template` with RouterOS v6 IKEv2 staging. |
| `F025-02` | `27.1`–`27.5` | `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` | Live server deployment of an approved signed release artifact (`27.1`), live initialization & MFA/backup/RADIUS activation (`27.2`), pilot partner network & router inventory registration (`27.3`), scoped device configuration after encrypted baseline backup (`27.4`), and live 300s Interim-Update / CoA 3799 verification on physical MikroTik RouterOS v6/v7 routers (`27.5`) are blocked pending Phase 26 VPS completion, approved Alpha release artifact, and explicit pilot partner consent. Zero live routers or servers were modified. |

**Local Verification (2026-12-22)**:
- Verified `PHASE27_DEPLOYMENT_AND_DEVICE_INTEGRATION.md` consistency with `infra/docker/nginx/Dockerfile` (`nginx:1.30.9-alpine`), `Dockerfile` (`php:8.2.37-fpm-bookworm`), `compose.yaml`, `wifi-roam-backup.service`, and `infra/network/vpn/strongswan-ikev2-server.conf.template`.
- **Decision**: `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` (runbook reconciled locally; live deployment and physical pilot router work `27.1`–`27.5` blocked pending Phase 26 host, accepted release artifact, and pilot consent).

---

### File 026 — Phase 27 Batch 2: Coexistence, Topology & Device Proof (`2026-12-22`)
- **Canonical Scope**: `27.6`–`27.9`; `LP-07` (single 4-step phase-local batch completing Phase 27 audit).
- **Touched Files**:
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F026-01` | `27.6` (`LP-07`) | `VERIFIED_AND_COMPLETE` (Software & Local Captive-Portal Assets) | Verified all 6 `hotspot/v1/*` assets match `docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json` SHA-256 digests (`HOTSPOT_V1_PARITY_AND_COEXISTENCE_ASSETS_OK`), contain zero external CDN links (`HOTSPOT_ZERO_CDN_OK`), preserve `dir="rtl"` Arabic UI and return link to local `login.html`, and pair with File 010/011 AES-256-GCM baseline backup, byte-idempotent managed button injection/removal, and read-back verification. |
| `F026-02` | `27.6`–`27.9` | `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` | Physical MikroTik RouterOS v6 (IKEv2/IPsec) and v7 (WireGuard) coexistence testing (Local HotSpot Users / User Manager / Local FreeRADIUS + central outage fail-closed behavior), multi-network independent roaming topology (`27.7`), live device Auth/Acct/300s Interim/CoA 3799 packet captures (`27.8`), and per-model/version field compatibility matrix (`27.9`) require physical authorized pilot routers and a live Phase 26/27.1–27.5 server. Zero simulated hardware claims or blanket device certifications were issued. |

**Local Verification (2026-12-22)**:
- `hotspot/v1/*` zero-CDN & SHA-256 manifest parity check: `HOTSPOT_ZERO_CDN_OK`, `HOTSPOT_V1_PARITY_AND_COEXISTENCE_ASSETS_OK` (`6/6` files).
- `PHASE27_DEPLOYMENT_AND_DEVICE_INTEGRATION.md` sections `27.6`–`27.9` verified to keep all physical devices labeled `PENDING_PHYSICAL` / `NOT_RUN` with explicit no-blanket-support rules.
- **Decision**: `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` (local captive-portal assets & software coexistence controls verified; physical RouterOS v6/v7 field proof `27.6`–`27.9` strictly blocked pending authorized pilot hardware and live server).

---

### File 027 — Phase 28 Batch 1: Roaming, Concurrency & Outages (`2026-12-22`)
- **Canonical Scope**: `28.1`–`28.5` (single 5-step phase-local batch in Phase 28).
- **Touched Files**:
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F027-01` | `28.1`–`28.5` | `VERIFIED_AND_COMPLETE` (Runbook & Software Prerequisites) | Confirmed `docs/phases-26-29/PHASE28_FIELD_TESTING_AND_PILOT_RUNBOOK.md` accurately specifies the `3+2+5 GB` + `D` denial multi-network roaming test (`28.1`), RouterOS v6/v7 `Mikrotik-Total-Limit`/Gigawords/speed/time enforcement & `ADR-012` fail-closed checks (`28.2`), concurrent single-active-grant/first-use-only/CoA 3799 verification (`28.3`), outage/VPN-loss/reboot/missing-Stop/replayed-Interim reconciliation (`28.4`), and 5-step physical HotSpot coexistence & original-restore acceptance (`28.5`) with zero false physical claims. Underlying software engines were remediated in Files `005`–`007` and `010`–`011`. |
| `F027-02` | `28.1`–`28.5` | `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` | Live physical field execution across authorized independent participating networks (`A`/`B`/`C`/`D`), real RouterOS v6 & v7 local quota cutoff / >4 GiB rollover / CoA 3799 measurements, real outage/reboot/packet-loss tests, and physical HotSpot local/unified coexistence cannot execute in an offline sandbox without live Phase 26/27 infrastructure and consented pilot hardware. Zero synthetic-only results are claimed as physical field pass. |

**Local Verification (2026-12-22)**:
- Audited `PHASE28_FIELD_TESTING_AND_PILOT_RUNBOOK.md` lines 1–160: all physical test matrices remain honestly marked `PENDING_PHYSICAL_LAB` / `PENDING_PHYSICAL_PILOT` with explicit `ISOLATED_TOPOLOGY_NOT_PHYSICAL_PASS` guard.
- **Decision**: `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` (Steps `28.1`–`28.5` physical field testing strictly pending authorized pilot topology and live Phase 26/27 server).

---

### File 028 — Phase 28 Batch 2: Finance, Load, Recovery & Limited Pilot (`2026-12-22`)
- **Canonical Scope**: `28.6`–`28.10`; `A11`, `A12`, `A25`, `A26`, `A31`, `A33`, `A40`, `A41`, `ADR-009`–`ADR-013`, `LP-03`–`LP-07` (single 5-step phase-local batch in Phase 28).
- **Touched Files**:
  - `docs/phases-26-29/PHASE28_FIELD_TESTING_AND_PILOT_RUNBOOK.md`
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F028-01` | `28.9`, `28.10` | `CONFIRMED_DEFECT` (Fixed in Runbook) | Reconciled `PHASE28_FIELD_TESTING_AND_PILOT_RUNBOOK.md` Section `3.1` (`28.9`) with the remediated Files `013`/`016`–`018`/`021`/`024` controls: added Prometheus `infra/monitoring/alerts.yml` alert verification, `wifi-roam:ingest-binlog-receipt`, `wifi-roam:retrieve-external-backup`, `restore-mariadb-pitr.sh` (`WR_RECOVERY_RECEIPT_OUT`), `wifi-roam:ingest-recovery-drill-receipt` (`RPO <= 900s`, `RTO <= 3600s`, `safety_hold_released=false`), and signed `host-updater.py` (`IMAGE_ROLLBACK` vs schema recovery). Added the structured Pilot Risk, Incident & Blocked-Gate Register (`P28-GATE-FINANCE` through `P28-GATE-PILOT`) under Section `3.2`. |
| `F028-02` | `28.6`, `28.7` | `VERIFIED_AND_COMPLETE` (Software Prerequisites) / `OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED` | Confirmed `28.6` (`A25`, `A26`, `ADR-009`–`ADR-012`) and `28.7` (`A11`, `A12`, `A31`, `A33`) software invariants were remediated in Files `006`, `008`, `009`, and `012` (exact `DECIMAL(18,4)` / `YER` 2-decimal display, overlapping `ACTIVE_HOLD` protection, immutable `SHA-256` archives, `403` cross-partner isolation, fail-closed Arabic RTL Chromium PDF & formula-safe XLSX/CSV). Live reconciliation & two-partner settlement verification remain blocked pending approved commercial/trial tariff rates (`OWNER_DECISION_REQUIRED`) and live Phase 26/27 deployment. |
| `F028-03` | `28.8`, `28.9`, `28.10` | `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` | Representative VPS workload measurement (`28.8` against `23.8`/`26.1` baselines — no invented pass limits), live monitoring/updater/Google Drive `drive.file`/isolated PITR `RPO <= 15m` & `RTO <= 60m` recovery drill (`28.9`), and owner-authorized limited pilot with explicit consent, duration, support, stop conditions, and canary rollout (`28.10`) cannot execute in an offline sandbox without Phase 26 VPS, live Google Drive OAuth, independent owner key, and explicit owner pilot authorization. Zero pilot traffic, commercial rates, or paid services were assumed or initiated. |

**Local Verification (2026-12-22)**:
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS` (`132` paths, `141` operations 100% matched).
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- Cross-reference check of all 4 Artisan CLI commands in `PHASE28_FIELD_TESTING_AND_PILOT_RUNBOOK.md` against `backend/routes/console.php`, `infra/monitoring/alerts.yml`, `restore-mariadb-pitr.sh`, and `host-updater.py`: `PHASE28_BATCH2_F028_VERIFICATION_PASS`.
- **Not Run in Local Sandbox**: Live VPS load testing, live MariaDB/Docker/Chromium PHPUnit & 5-job GitHub CI, live Google Drive OAuth isolated PITR RPO/RTO measurement, and authorized limited field pilot.
- **Decision**: `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` (runbook and risk/blocked-gate register reconciled locally; live Steps `28.6`–`28.10` strictly pending owner authorization, commercial/trial rates, live VPS/Google Drive, and consented pilot networks).
- **Next Eligible File**: `029-Phase-28-Batch-3-Field-Fixes-Beta-and-RC.txt` (audit/preparation only; Beta/RC sign-off remains gated on actual Phase 26–28 field & CI execution).

---

### File 029 — Phase 28 Batch 3: Field Fixes, Beta & Release Candidate Gate (`2026-12-22`)
- **Canonical Scope**: `28.11`–`28.12`; `OD-20261220 [B]`, `LP-01`–`LP-07` (single 2-step phase-local batch completing Phase 28 audit).
- **Touched Files**:
  - `docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json`
  - `docs/COMPATIBILITY_MATRIX.md`
  - `infra/scripts/generate-release-manifest.py`
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F029-01` | `28.12` | `CONFIRMED_DEFECT` (Fixed) | `docs/RELEASE_MANIFEST_v1.0.0-alpha.1.json` still listed stale `nginx:1.27.3-alpine` while `infra/docker/nginx/Dockerfile:10` pins `nginx:1.30.9-alpine`, `docs/COMPATIBILITY_MATRIX.md` omitted the Nginx runtime container pin, and `infra/scripts/generate-release-manifest.py` extracted only the first `FROM` (`node:18.20.4-alpine`) without recording `nginx_runtime_base` or supporting prior-manifest migration comparison. Fixed all three and added `--prior-manifest` append-only migration compatibility verification (`added_migrations`, `removed_migrations`, `modified_migrations`, `append_only_compatible`) to `generate-release-manifest.py`. |
| `F029-02` | `28.11`, `28.12` | `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` | No real field defect register exists yet because live Steps `28.1`–`28.10` are blocked on Phase 26 VPS, live Google Drive OAuth, physical MikroTik RouterOS v6/v7 lab, and owner pilot authorization. Accordingly, **no Beta or Release Candidate (RC) tag/artifact is certified or published**, and prerelease readiness is explicitly separated from stable commercial release approval (`commercial_readiness: false`, `owner_release_signed: false`). |

**Local Verification (2026-12-22)**:
- `python3 -m py_compile infra/scripts/generate-release-manifest.py`: `PASS`.
- Live manifest generation & `--prior-manifest` compatibility test (append-only pass + tampered historical migration detection + `nginx:1.30.9-alpine` runtime pin verification): `RELEASE_MANIFEST_F029_PRIOR_DIFF_AND_NGINX_PIN_PASS`.
- `python3 infra/scripts/verify-openapi-sync.py`: `OPENAPI_SYNC_PASS` (`132` paths, `141` operations 100% matched).
- `BASH_ENV= bash infra/network/verify-templates.sh`: `NETWORK_TEMPLATES_VERIFICATION_PASS`.
- **Not Run in Local Sandbox**: Real field issue reproduction/retest on physical RouterOS v6/v7 hardware, live 5-job GitHub Actions Core + Release CI on an exact candidate SHA, and owner-signed Beta/RC publication.
- **Decision**: `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` (provenance & prior-manifest migration comparison tooling fixed and verified locally; Beta/RC publication and Phase 28 acceptance strictly blocked pending real Phase 26–28 field gates, 5-job CI, and owner sign-off).
- **Next Eligible File**: `030-Phase-29-Batch-1-Stable-Deployment-Commercial-Operations.txt` (audit/preparation only; stable deployment and commercial launch remain strictly blocked).

---

### File 030 — Phase 29 Batch 1: Stable Deployment & Commercial Operations (`2026-12-22`)
- **Canonical Scope**: `29.1`–`29.5`; `A01`, `A28`, `ADR-008`–`ADR-013`, `OD-20261220 [B]/[U]/[V]`, `LP-01`–`LP-07` (single 5-step phase-local batch in Phase 29).
- **Touched Files**:
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F030-01` | `29.1`–`29.5` | `VERIFIED_AND_COMPLETE` (Runbooks & Legal Drafts) | Verified `docs/phases-26-29/PHASE29_PRODUCTION_RELEASE_AND_MAINTENANCE.md` (`29.1`–`29.5`), `LICENSE`, `NOTICE`, and `docs/OPERATIONS_RUNBOOK.md`: `29.1` enforces all 6 mandatory release gates and records explicit `NO-GO (PREPARED_LOCALLY_GATED)`; `LICENSE`/`NOTICE` remain labeled `DRAFT — PENDING OWNER LEGAL SIGN-OFF` (`ADR-008`); `29.2` requires immutable artifact SHA-256 verification and pre-deployment encrypted backup; `29.3` keeps `TIME_ONLY`/`DATA_UNLIMITED` disabled/fail-closed (`ADR-012`), zero direct customer checkout/refunds (`ADR-010`/`ADR-011`), and no hard-coded commercial tariffs; `29.4`–`29.5` define partner agreements, privacy/7-year archive retention, and ongoing operations/DR governance without claiming legal approval or executing paid actions. |
| `F030-02` | `29.1`–`29.5` | `OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED` (`NO-GO`) | **Formal `29.1` Release Gate Verdict: `NO-GO`**. All 6 mandatory stable release gates remain unmet: (1) GitHub remote push, protected `main`, and 5-job Core+Release CI on the exact candidate SHA; (2) owner legal sign-off on `LICENSE`/`NOTICE`; (3) physical MikroTik RouterOS v6/v7 field & coexistence qualification (`27`–`28`); (4) physical `LP-01`–`LP-07` proof; (5) live Google Drive `drive.file` + independent owner key + isolated `RPO <= 15m` / `RTO <= 60m` recovery proof; (6) owner-approved commercial tariffs, commissions, funding sources, privacy/partner agreements, and written `GO` authorization. Zero production deployment, commercial rate entry, or deferred-model activation was executed. |

**Local Verification (2026-12-22)**:
- Audited `PHASE29_PRODUCTION_RELEASE_AND_MAINTENANCE.md` (`29.1`–`29.5`), `LICENSE`, and `NOTICE`: zero premature `GO`, zero live secrets, zero hard-coded commercial prices, and deferred models (`TIME_ONLY`/`DATA_UNLIMITED`) remain fail-closed.
- **Not Run in Local Sandbox**: Stable production deployment, live commercial configuration, and live 5-job GitHub CI / owner-signed `v1.0.0` publication.
- **Decision**: **`NO-GO` (`OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED`)** — Phase 29 stable deployment and commercial launch are explicitly blocked until all 6 Step `29.1` gates pass with verified evidence and written owner approval.
- **Next Eligible File**: `031-Phase-29-Batch-2-Public-Records-and-Maintenance.txt` (audit/preparation only; public production handover remains blocked until `29.1`–`29.5` execute).

---

### File 031 — Phase 29 Batch 2: Public Records & Post-Release Maintenance (`2026-12-22`)
- **Canonical Scope**: `29.6`–`29.8`; `A02`, `A45`, `A46`, `ADR-010`–`ADR-012`, `OD-20261220 [B]/[V]`, `LP-04`, `LP-07` (single 3-step phase-local batch completing Phase 29 audit).
- **Touched Files**:
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

| Finding ID | Step(s) | Classification | Summary & Resolution |
| :--- | :--- | :--- | :--- |
| `F031-01` | `29.6`–`29.8` | `VERIFIED_AND_COMPLETE` (Software Views & Runbook Governance) | Verified `frontend/src/views/PublicWebsiteView.vue`, `frontend/src/views/GuestVoucherPortal.vue`, `docs/phases-26-29/PHASE29_PRODUCTION_RELEASE_AND_MAINTENANCE.md` (`29.6`–`29.8`), and `docs/OPERATIONS_RUNBOOK.md`: zero online checkout/payment/recharge/refund forms, zero `v-html` XSS sinks, zero leaked secrets or private partner records, non-secret production handover inventory strictly marked `PENDING_STABLE_RELEASE`, and post-release maintenance/backlog (`29.8`) gated on `SEPARATE_OWNER_APPROVAL` and `DEFERRED_FAIL_CLOSED`. |
| `F031-02` | `29.6`–`29.8` | `OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED` (`NO-GO`) | Actual bilingual service-information publication (`29.6`), population of observed live production environment records (`29.7`), and commencement of post-release maintenance cadence (`29.8`) remain strictly blocked because Step `29.1`–`29.5` are `NO-GO` pending owner approval, 5-job CI, legal sign-off, live VPS/Google Drive, and physical MikroTik v6/v7 field qualification. |

**Local Verification (2026-12-22)**:
- Static & secret hygiene audit on `PublicWebsiteView.vue`, `GuestVoucherPortal.vue`, `PHASE29_PRODUCTION_RELEASE_AND_MAINTENANCE.md`, and `OPERATIONS_RUNBOOK.md`: `PHASE29_BATCH2_F031_PUBLIC_RECORDS_AND_MAINTENANCE_PASS`.
- **Not Run in Local Sandbox**: Public production website publication, live observed production environment inventory population, and post-launch DR/maintenance drills.
- **Decision**: **`NO-GO` (`OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED`)** — Phase 29 Batch 2 audit complete; publication and production handover records remain strictly gated behind `29.1`–`29.5`.
- **Next Eligible File**: `032-Final-Independent-Acceptance-and-Handover.txt` (final independent forensic consolidation, full-repo verification, honest acceptance verdict, and complete updated project ZIP delivery).

---

### File 032 — Final Independent Acceptance & Handover (`2026-12-22`)
- **Canonical Scope**: All Phases `00`–`29` (`30` phases, `91` parts, `275` canonical steps preserved without renumbering); `23.10` & `29` final acceptance.
- **Touched Files**:
  - `docs/REMEDIATION_WORKING_REGISTER.md`
  - `PROJECT_STATUS.md`

#### 1. Recomputed 275-Step Evidence Breakdown (Verified Against `docs/TRACEABILITY_MATRIX.md`)
| Classification | Exact Step Count | Scope & Meaning |
| :--- | ---: | :--- |
| `COMPLETED_AND_VERIFIED_LOCALLY` | **215** | Phases `00` (`00.2/00.4/00.5/00.7`), `01`–`14`, `16`–`22` — software implementation & remediations (`001`–`014`) locally verified; full live MariaDB PHPUnit / Larastan / Pint / Vitest / 5-job GitHub CI rerun required on pushed candidate SHA. |
| `IMPLEMENTED_PENDING_EXTERNAL_QUALIFICATION` | **23** | Phases `00.1/00.3/00.6` (GitHub remote/protection & `LICENSE`/`NOTICE` sign-off), `15` (FreeRADIUS per-NAS + physical MikroTik lab), `23` (`LP-01`–`LP-07` physical v6/v7), `24` (`ADR-013` live Google Drive `drive.file` & isolated `RPO<=15m`/`RTO<=60m`), `25` (live Ubuntu Docker upgrade/rollback & owner-signed Alpha). |
| `PREPARED_LOCALLY_GATED` | **37** | Phases `26`–`29` — cloud capacity/hardening/VPN/monitoring, live deployment, physical coexistence/roaming/finance/load/pilot field testing, and stable `v1.0.0` production release/handover. |
| **Total Canonical Steps** | **275** | **0 steps renumbered, skipped, or falsely promoted.** |

#### 2. Independent Fresh End-to-End Local Verification (`2026-12-22`)
- `php -l` across all PHP files: **`PASS` (`216/216`, 0 errors)**.
- `bash -n` across all shell scripts: **`PASS` (`31/31`, 0 errors)**.
- `python3 -m py_compile` across all `infra/**/*.py` scripts: **`PASS` (`6/6`, 0 errors)**.
- `cmp Dockerfile infra/docker/php/Dockerfile` & `cmp compose.yaml docker-compose.prod.yml`: **`PASS` (exact byte parity)**.
- `python3 infra/scripts/verify-openapi-sync.py`: **`OPENAPI_SYNC_PASS` (`132` paths, `141` operations 100% matched)**.
- `BASH_ENV= bash infra/network/verify-templates.sh`: **`NETWORK_TEMPLATES_VERIFICATION_PASS` (`6/6` templates, zero secrets, zero `0.0.0.0/0`)**.
- `python3 infra/tests/release-artifact-integrity.py`: **`OK` (`9/9` tests passed)**.
- `BASH_ENV= bash infra/tests/backup-mirror-integrity.sh`: **`BACKUP_MIRROR_INTEGRITY_PASS (synthetic dump)`**.
- Final independent security & invariant audit: **`FINAL_INDEPENDENT_ACCEPTANCE_AUDIT_F032_PASS`** (`33` migrations, `6/6` `hotspot/v1/*` SHA-256 & zero-CDN match, `0` `v-html` XSS sinks, `0` `env()` calls in `backend/app/`, `0` committed `.env`/secrets, `php:8.2.37-fpm-bookworm` & `nginx:1.30.9-alpine` aligned, and all critical remediations from Files `002`–`029` verified in place).

#### 3. External / Owner Gates Still Open (Cannot Be Waived)
1. **GitHub Remote Push, Protected `main` & 5-Job CI (`00.3`, `00.6`, `25.8`–`25.10`)**: Push reconciled codebase to a dedicated PR branch on `bingattban/WiFiRoam` and verify fresh green runs on the exact candidate SHA for all 5 required jobs (`Backend Core`, `Frontend Core`, `Linux Scripts/Network Templates/Secret Hygiene`, `Verify Candidate`, `Build & Verify Linux Release Artifact`), including live MariaDB `10.11.19` PHPUnit, Chromium Arabic PDF rendering, and native `nginx -t` / `nft -c`.
2. **Owner Legal & Release Signing (`ADR-008`, `25.10`, `29.1`)**: Final legal sign-off on `LICENSE` and `NOTICE` (currently `DRAFT`) and owner-controlled release signing key (`OWNER_CONTROLLED_RELEASE_KEY`).
3. **Live Google Drive OAuth (`drive.file`) & Isolated PITR RPO/RTO Proof (`ADR-013`, `24.7`–`24.10`, `28.9`)**: Live Google Cloud OAuth credentials, independent owner recovery key outside VPS/GitHub, and isolated recovery drill proving `RPO <= 900s` (`15m`) & `RTO <= 3600s` (`60m`).
4. **Cloud VPS, Domain, TLS & Monitoring Provisioning (`26.3`–`26.8`)**: Owner approval of VPS provider, static IP, domain, TLS, WireGuard/strongSwan VPN, and monitoring activation.
5. **Physical MikroTik RouterOS v6 & v7 Lab & Authorized Pilot (`15`, `23`, `27`, `28`)**: Physical hardware proof for `3+2+5 GB` + `D` denial, local quota/speed/time/>4 GiB cutoffs, CoA `UDP/3799`, `LP-01`–`LP-07` coexistence/restore, representative VPS workload (`28.8`), and consented limited pilot (`28.10`).
6. **Commercial Rates, Privacy & Written `GO` (`ADR-009`–`ADR-012`, `29.1`–`29.6`)**: Owner-approved per-GB tariffs, commissions, funding sources, partner agreements, privacy notice, and written stable release authorization (deferred `TIME_ONLY` / `DATA_UNLIMITED` remain fail-closed).

#### 4. Final Independent Verdict
- **Software Remediation Package (`Files 001–032`)**: **`SOFTWARE_PASS_EXTERNAL_PENDING`** (all confirmed local software, security, concurrency, accounting, settlement, HotSpot, PDF/XLSX, backup/binlog/PITR, installer/updater, network template, monitoring, and provenance defects remediated and locally verified).
- **Production / Stable Commercial Release (`Phase 29.1`)**: **`NO-GO`** (`OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED`) until all 6 external/owner gates above pass with fresh independent evidence on the exact pushed candidate SHA.
- **Next Authorized Action**: Push the packaged remediated tree to a dedicated branch/PR on `https://github.com/bingattban/WiFiRoam.git` to execute the 5-job GitHub Actions `Linux Core CI` + `Linux Release Pipeline` on the exact candidate SHA, then proceed through owner legal/VPS/Google Drive/MikroTik lab approvals in dependency order.
