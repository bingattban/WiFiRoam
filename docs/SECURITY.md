# Wi-Fi Roam (تجوال واي فاي) — Security, RBAC & Tenant Isolation Design

**Phase:** 04 — Software Architecture Design (Steps 04.4, 04.9)  
**Version:** 1.3.0  
**Date:** 2026-12-23  
**Governing Invariants:** `OD-20261221-RELEASE-ACCESS`, `OD-20261221-STOCK-FUNDING`, `A13`, `A40`, `A41`, `A42`, `A43`, `ADR-011`, `ADR-013` (`Q23`–`Q29`), `ADR-014` (`LP-01`–`LP-07`), `v3.0 Ch. 02, 25, 32, 45, 49`, `v4.0 Ch. 57`

---

## 1. Eight-Role RBAC Matrix & Identity Sources (`A41`, Step 04.4)

All HTTP endpoints, domain services, queued jobs, reports, exports, and storage access enforce **deny-by-default** server-side authorization.

| # | Role | Identity Source | Scope | Primary Permissions | MFA Requirement |
| :--- | :--- | :--- | :--- | :--- | :--- |
| 1 | `super_admin` | Sanctum Bearer Token + TOTP MFA | Global | Full platform governance, tariffs, statement archiving, Login Page design/approval/publish/restore, Backup & Recovery OAuth/policy/manual-run/restore, system updates, role assignment | **Mandatory TOTP** |
| 2 | `finance_admin` | Sanctum Bearer Token + TOTP MFA | Global | Ledger inspection, tariff drafting, statement review/reconciliation, payment recording, payout holds, exceptional linked reversals/adjustments (no ordinary customer refunds per `ADR-011`) | **Mandatory TOTP** |
| 3 | `network_ops` | Sanctum Bearer Token + TOTP MFA | Global | Partner router onboarding, VPN tunnels, NAS secrets, CoA diagnostics, health monitoring, Login Page management (`design`/`preview`/`publish`/`verify`/`restore` on consented routers), Backup & Recovery status/manual run/verify (restricted restore requires `super_admin`) | **Mandatory TOTP** |
| 4 | `support_agent` | Sanctum Bearer Token (+ TOTP) | Global (Read + Limited Action) | Voucher lookup, session troubleshooting, access-only suspension/cancellation requests (no tariff/ledger/page/backup mutation) | Recommended / Configurable |
| 5 | `partner_owner` | Sanctum Bearer Token (+ TOTP) | **Strict `partner_id` Tenant (Read-Only)** | Strictly read-only visibility into own networks, routers, Login Page status (`GET /partner/login-pages/status`), usage, entitlements, statements, archives, and scoped exports (**own account security self-service allowed** — password/MFA/session); **zero write/mutation authority** over routers, login pages, finance, or backups | Recommended / Configurable |
| 6 | `partner_operator` | Sanctum Bearer Token | **Strict `partner_id` Tenant (Read-Only)** | Strictly read-only visibility into own networks, routers, active sessions, and usage reports (**own account security self-service allowed**; zero operational/finance/page/backup mutations) | Optional |
| 7 | `sales_agent` | Sanctum Bearer Token (**Deferred / Gated `FALSE`**) | **Deferred (`agent_portal_and_sales_enabled = FALSE` per `OD-20261221-RELEASE-ACCESS`)** | Preserved deferred role/schema only; **all agent login, registration, allocation, sales, commission writes, and previously issued/stale tokens are rejected server-side (`403`)** until an explicit approved future code release | N/A (Disabled by Default) |
| 8 | `customer_account` | Sanctum Bearer Token | **Enabled per `OD-20261225-CUSTOMER-ACCESS`** | Customer registration/authentication and self-service portal are authorized, including internal-wallet card purchases and recharge-request submission/tracking. Recharge requests do not prove payment or automatically credit the wallet. No external payment gateway/capture, external checkout, refunds, unused-balance refunds or breakage revenue. | Standard customer role boundary; no admin/partner/agent privilege |
| — | `guest_voucher` | Unauthenticated Voucher Code | Unauthenticated Public Scope | Direct router-local HotSpot login (`A13`, `LP-02`) + rate-limited public voucher balance check (`POST /api/v1/public/vouchers/status`); strictly isolated from all authenticated/admin surfaces | N/A |

---

## 2. Server-Side Tenant Isolation & Queued Job Re-Validation (`A41`)

Tenant isolation is **never** trusted to client-supplied parameters (`partner_id`, `router_id`, `agent_id`, or `tenant_id` in request bodies/query strings are ignored or rejected for non-global roles and resolved strictly from the authenticated actor's verified `tenant_memberships` record):
1. **HTTP Layer:** Middleware (`EnsureMfaNotPending`, `TenantContext`) resolves verified membership and role permissions; cross-tenant route bindings return `403 Forbidden` (or `404` to prevent resource enumeration).
2. **Domain & Query Layer:** Repository and service methods for partner/agent data require an explicit `TenantScope` value object (`partner_id` or verified `GlobalScope`).
3. **Background Jobs, Reports & Exports:** Queued jobs (`export_jobs`, `login_page_deployment_jobs`, `backup_snapshots`) persist the requesting actor ID, role, target scope, and correlation ID at enqueue time and **re-validate actor authority, target scope, and router consent at execution time** before dispatching to storage or the Network Connector.
4. **Storage & Download Boundaries:** Export files, archived statements, encrypted router baselines, and encrypted DB snapshots are never exposed via public URLs; every download or restore request validates server-side ownership, role, and SHA-256 integrity.
5. **Guest vs. Admin Isolation:** Public/guest endpoints (`/api/v1/public/*`, router-local HotSpot login assets) have zero access to admin session state, internal RADIUS endpoints, or privileged tokens.

---

## 3. Login Page Management (`LP-01`–`LP-07`, `ADR-014`) & Backup & Recovery (`Q23`–`Q29`, `ADR-013`) Action Matrices (v1.4 Step 04.4)

### 3.1 Login Page Management Action & Consent Matrix

| Action | Allowed Roles | Privileged MFA | Mandatory Server-Side Target & Consent Checks | Partner / Guest Access |
| :--- | :--- | :--- | :--- | :--- |
| **View Overview / Router Detail Status** | `super_admin`, `network_ops` | Required | Global scope; never returns raw NAS credentials or arbitrary command shells | `partner_owner`/`partner_operator`: read-only own status via `GET /partner/login-pages/status`; `guest`: **Denied** |
| **Design Draft (`saveDesignDraft`)** | `super_admin`, `network_ops` | Required | Schema-validated template fields only; zero raw executable scripts or financial/payment fields (`LP-05`) | **Denied** |
| **Approve Release (`approveRelease`)** | `super_admin` | Required | Enforces immutable version snapshot before production publish; audited with actor + reason | **Denied** |
| **Qualify Profile & Record Partner Consent (`qualifyProfile`)** | `super_admin`, `network_ops` | Required | Records explicit scoped partner consent (`consent_status`, `consent_recorded_at_utc`), RouterOS v6/v7 version & HotSpot profile target; fails closed without valid consent | **Denied** (partners cannot self-mutate) |
| **Preview / Diff (`previewProfile`)** | `super_admin`, `network_ops` | Required | Server-side rendered diff against target profile's observed state; zero router mutation | **Denied** |
| **Publish / Add / Update / Move / Hide / Show / Remove (`executeOperation`, `publishBatch`)** | `super_admin`, `network_ops` | Required | Verifies approved release, explicit partner consent, qualified RouterOS profile, immutable pre-change baseline capture (`LP-03`), and **re-checks target scope & consent inside queued jobs** before Connector execution | **Denied** |
| **Verify Observed Version & Drift Check** | `super_admin`, `network_ops` | Required | Updates `observed_release_id` / `observed_state` strictly from verified Connector probe; never fabricates verified state | Read-only status summary only for own partner routers |
| **Restore Original Pre-Change Baseline** | `super_admin`, `network_ops` | Required | Restores verified immutable pre-change baseline (`LP-03`) for consented target router/profile; audited | **Denied** |

### 3.2 Backup & Recovery Action & External Credential Trust Boundaries

| Action | Allowed Roles | Privileged MFA | Trust Boundary & Least-Privilege Controls | Partner / Guest Access |
| :--- | :--- | :--- | :--- | :--- |
| **View Backup Status & Verified Telemetry** | `super_admin`, `network_ops` | Required | Displays separate verified local vs. external timestamps/status and provider quota (`unknown` when unavailable); masks OAuth account identifiers | **Denied** |
| **Link / Change / Disconnect Google Drive OAuth 2.0** | `super_admin` | Required | Narrow scope **`drive.file`** only; CSRF-bound OAuth `state` + verified `redirect_uri`; **zero password capture**; tokens encrypted at rest; disconnect/account change revokes/invalidates authorization while **protecting existing backups (no implicit deletion)** | **Denied** |
| **Configure Policy (Schedule & Retention)** | `super_admin` | Required | Enforces default `6h` interval and hard retention cap `<= 20` verified full snapshots; binlogs tracked separately; no paid storage activation without explicit owner approval | **Denied** |
| **Manual Backup Run / Binlog Ship / Integrity Verify** | `super_admin`, `network_ops` | Required | Automatic AES-256-CBC encryption before external transfer (no per-run password prompt); SHA-256 verification; re-validates scope in queued job; never exposes arbitrary shell or Docker APIs | **Denied** |
| **Restricted Restore / Recovery Drill** | `super_admin` | Required | Restricted to audited disposable/authorized recovery workflows with SHA-256 + post-restore reconciliation proof; requires owner-held independent recovery key outside primary VPS & GitHub | **Denied** |

---

## 4. IDOR Threat Cases & Boundary Verification (Step 04.4)

| Boundary / Attack Surface | Threat / IDOR Case | Server-Side Control | Verified Code Enforcement |
| :--- | :--- | :--- | :--- |
| **CSV / Excel Exports** | Partner A calls `POST /api/v1/exports/statements` or `/exports/reports/{type}` with `partner_id=<Partner B>` | Reject cross-tenant `partner_id` (`403 FORBIDDEN_CROSS_TENANT`) and scope query strictly by `authorizedPartnerIds()` | `PlatformServicesController::exportStatements`, `ExportsPrintController`, `DiscoveryAndAsyncExportsController` |
| **Archived Statement Links** | Partner A guesses sequential `statement_id` or `archive_id` to download Partner B's immutable archive | Authorize ownership against `tenant_memberships` before returning metadata or snapshot; verify SHA-256; audit access | `FinanceSettlementController`, `MonthlySettlementService`, `statement_archives` |
| **Voucher Batch Exports & Printing** | Sales Agent or Partner attempts to export/print another tenant's or unassigned agent's voucher batch or raw secrets | Restrict batch generation/export to authorized global roles (`super_admin`, `finance_admin`); hash lookup codes (`code_lookup_hash`) | `PackageVoucherController`, `ExportsPrintController::printVouchers`, `VoucherGeneratorService` |
| **Unauthorized Writes & Mutations** | Partner owner/operator attempts to create/edit networks, routers, tariffs, cancel vouchers, or run maintenance actions | Deny-by-default RBAC + `hasGlobalTenantAccess()` server-side guard; partner roles strictly read-only; no ordinary refund endpoint (`ADR-011`) | `PartnerScopeController`, `PartnerNetworkController`, `SalesController::cancelVoucher`, `PlatformServicesController::recordMaintenanceAction` |
| **Login Page Direct API & Queued Target Tampering** | Partner calls `POST /api/v1/admin/login-pages/profiles/{id}/operations`, or a queued batch targets an unconsented/unqualified router or cross-router profile | Privileged MFA + global role guard (`super_admin`/`network_ops`) on HTTP; queued job re-validates router consent, qualification, and baseline existence prior to Connector dispatch | `LoginPageManagementController`, `LoginPageManagementService` |
| **Backup OAuth, Credential & Restore Abuse** | Non-privileged user or partner calls `/api/v1/admin/backups/*`, replays OAuth `state`, or attempts to inspect tokens/recovery keys via logs or UI | Strict `super_admin` (and read/run `network_ops`) MFA guard; single-use OAuth `state`; encrypted token storage; `SecretRedactor` strips tokens/keys; independent recovery key kept off-VPS & off-GitHub | `BackupAndRecoveryController`, `BackupAndRecoveryService`, `SecretRedactor` |
| **Guest / Admin Boundary Confusion** | Unauthenticated HotSpot guest sends crafted headers or calls admin/partner routes from captive portal context | Strict Sanctum + `EnsureMfaNotPending` middleware on all non-public routes; `/api/v1/public/*` strictly rate-limited and read-only | `routes/api.php`, `GuestVoucherContractController`, `EnsureMfaNotPending` |
| **Agent Access & Customer Authorization (`OD-20261221-RELEASE-ACCESS`, `OD-20261225-CUSTOMER-ACCESS`)** | Agent or customer presents an authenticated token to protected portal routes | Server-side role checks remain enforced. Agent registration/access and sales/allocation/commission writes remain disabled; approved customer registration and customer portal access are enabled. Customer requests never authorize external payment or automatic recharge credit. | `EnsureReleasePortalAccess.php`, `User.php`, `config/wifi_roam.php`, `ProductionBootstrapService.php` |
| **Drilldowns, Scoped Diagnostics & Masked History (`v3.0 Ch. 02, 25, 32, 45, 49` \| `v4.0 Ch. 57`)** | Partner or support role calls direct diagnostic/drilldown APIs for another tenant's router/session/incident or attempts to read unmasked voucher secrets/history | Deny-by-default least-privilege RBAC + `TenantScope` rejects direct cross-tenant API access (`403`/`404`); `SecretRedactor` & masked history projections strip voucher secrets/tokens | `ScopedQueryFilterService`, `DiscoveryAndAnomalyVisibilityService`, `SecretRedactor` |

---

## 5. Credential Storage, Transport & Secret Hygiene (`A40`, `A42`, `ADR-013`)

- **User Passwords:** Argon2id (`PASSWORD_ARGON2ID`).
- **TOTP MFA Secrets & Recovery Codes:** Encrypted at rest using Laravel authenticated encryption (`APP_KEY` / AES-256-GCM); recovery codes stored hashed.
- **NAS RADIUS Shared Secrets & VPN Private Keys:** Encrypted at rest; never logged, never returned in list APIs after initial provisioning/rotation.
- **Google Drive OAuth 2.0 Credentials & Tokens (`ADR-013`):** Narrow scope `drive.file` only; client secret and refresh/access tokens encrypted at rest; never committed to Git, never returned in API/UI responses, and explicitly revoked/invalidated on disconnect or account change.
- **Independent Backup Recovery Key (`Q23`–`Q28`):** Encryption key material for AES-256-CBC full snapshots is held independently by the owner **strictly outside the primary VPS and GitHub**; MariaDB stores only non-secret key identifiers/checksums.
- **Voucher Credentials (`A13`):** Indexed HMAC-SHA256 lookup hash (`code_lookup_hash`) with server pepper; verifier mode aligned with FreeRADIUS auth requirements (no empty passwords permitted).
- **Transport:** HTTPS (TLS 1.3) for all web/API traffic; WireGuard (v7) / IKEv2 IPsec (v6) VPN for all NAS RADIUS, CoA, and Network Connector traffic; mandatory `Message-Authenticator` on RADIUS (`A40`).

---

## 6. Append-Only Redacted Audit Logging (`A42`)

Every security-sensitive and operational mutation writes an immutable row to `audit_logs` within the same database transaction (or guaranteed outbox):
- **Audited Events:** Authentication failures, MFA enrollment/changes, role/tenant membership changes, NAS/VPN secret rotation/revocation, package/tariff version publication, voucher suspension/access-only cancellation (`ADR-011`), manual uncertain-session reconciliation, statement transitions (`UNDER_REVIEW` -> `RECONCILED` -> `ARCHIVED`), payment postings, fraud/payout holds, **Login Page design/approval/consent/publish/verify/restore operations (`LP-01`–`LP-07`)**, **Backup & Recovery OAuth link/change/disconnect, policy updates, manual runs, verifications, and restore drills (`Q23`–`Q29`)**, and scoped system updater actions.
- **Redaction Guarantee:** `SecretRedactor` strips `password`, `secret`, `token`, `access_token`, `refresh_token`, `client_secret`, `authorization`, `voucher_secret`, `private_key`, `recovery_key`, and `cookie` fields before persisting to `audit_logs` or application logs.
- **Immutability:** Application DB user has `INSERT` and `SELECT` only on `audit_logs` (no `UPDATE` or `DELETE`).
