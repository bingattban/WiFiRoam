# Wi-Fi Roam (تجوال واي فاي) — Security, RBAC & Tenant Isolation Design

**Phase:** 04 — Software Architecture Design (Steps 04.4, 04.9)  
**Version:** 1.0.0  
**Date:** 2026-12-19  
**Governing Invariants:** `A13`, `A40`, `A41`, `A42`, `A43`

---

## 1. Eight-Role RBAC Matrix (`A41`)

All endpoints and domain services enforce **deny-by-default** authorization.

| # | Role | Scope | Primary Permissions | MFA Requirement |
| :--- | :--- | :--- | :--- | :--- |
| 1 | `super_admin` | Global | Full platform governance, tariffs, statement archiving, system settings, role assignment | **Mandatory TOTP** |
| 2 | `finance_admin` | Global | Ledger inspection, tariff drafting, statement review/reconciliation, payment recording, payout holds | **Mandatory TOTP** |
| 3 | `network_ops` | Global | Partner router onboarding, VPN tunnels, NAS secrets, CoA diagnostics, health monitoring | **Mandatory TOTP** |
| 4 | `support_agent` | Global (Read + Limited Action) | Voucher lookup, session troubleshooting, suspension requests (no tariff/ledger mutation) | Recommended / Configurable |
| 5 | `partner_owner` | **Strict `partner_id` Tenant** | Manage own networks/routers/operators, view own usage, entitlements, statements, exports | Recommended / Configurable |
| 6 | `partner_operator` | **Strict `partner_id` Tenant** | View own networks, active sessions, usage reports (read-only finance) | Optional |
| 7 | `sales_agent` | **Strict `agent_id` Scope** | Sell assigned voucher batches, view own sales & commissions, request refunds | Optional |
| 8 | `customer_account` | **Strict `user_id` Scope** | Optional voluntary account (`A13`): bind/view own vouchers & usage history | Optional |
| — | `guest_voucher` | Unauthenticated Voucher | Direct hotspot login (`A13`) + rate-limited public voucher balance check (no account required) | N/A |

---

## 2. Server-Side Tenant Isolation (`A41`)

Tenant isolation is **never** trusted to frontend query parameters (`partner_id` in request bodies/query strings is ignored for non-global roles and overwritten from the authenticated user's verified `tenant_memberships` record):
1. **HTTP Layer:** Middleware resolves `TenantContext` from authenticated user membership; cross-tenant route model bindings return `403 Forbidden` (or `404` to prevent resource enumeration).
2. **Domain & Query Layer:** Repository methods for partner/agent data require an explicit `TenantScope` value object (`partner_id` or `GlobalScope` verified against role).
3. **Async Jobs & Exports:** Export jobs (`export_jobs`) persist the requesting actor's `tenant_scope` at creation time and re-validate permissions before writing or serving download files.
4. **Automated Security Tests:** Every tenant-scoped endpoint must have negative cross-tenant isolation tests proving Partner A cannot read, mutate, or export Partner B's networks, usage, or statements.

### 2.1 IDOR Threat Cases & Boundary Verification (Step 04.4)

| Boundary / Attack Surface | IDOR Threat Case | Server-Side Control | Verified Code Enforcement |
| :--- | :--- | :--- | :--- |
| **CSV / Excel Exports** | Partner A calls `POST /api/v1/exports/statements` with `partner_id=<Partner B>` | Reject cross-tenant `partner_id` (`403 FORBIDDEN_CROSS_TENANT`) and scope query by `authorizedPartnerIds()` | `PlatformServicesController::exportStatements`, `StatementExportService::exportMonthlyStatementsCsv` |
| **Archived Statement Links** | Partner A requests Partner B's `statement_id` or archive download URL by guessing sequential IDs | Authorize statement ownership against `tenant_memberships` before returning metadata or signed snapshot; audit every access | `FinanceSettlementController`, `MonthlySettlementService`, `statement_archives` SHA-256 verification |
| **Voucher Batch Exports** | Sales Agent or Partner attempts to export another tenant's/agent's voucher batch or raw secrets | Restrict batch generation/export to authorized global roles (`super_admin` / `finance_admin`); hash lookup codes (`code_lookup_hash`) | `VoucherGeneratorService`, `RoleAndPermissionSeeder` |
| **Unauthorized Writes & Mutations** | Partner operator attempts to create networks, edit tariffs, approve refunds, or trigger maintenance actions for another tenant or globally | Deny-by-default role check + `hasGlobalTenantAccess()` / `authorizedPartnerIds()` server-side guard; never trust client `partner_id` | `PartnerScopeController`, `PartnerNetworkController`, `PlatformServicesController::recordMaintenanceAction` |

---

## 3. Credential Storage, Transport & Secret Hygiene (`A40`, `A42`)

- **User Passwords:** Argon2id (`PASSWORD_ARGON2ID`).
- **TOTP MFA Secrets & Recovery Codes:** Encrypted at rest using Laravel authenticated encryption (`APP_KEY` / AES-256-GCM); recovery codes stored hashed.
- **NAS RADIUS Shared Secrets & VPN Private Keys:** Encrypted at rest; never logged, never returned in list APIs after initial reveal/provisioning.
- **Voucher Credentials (`A13`):**
  - Stored with an indexed lookup hash (`code_lookup_hash`, HMAC-SHA256 with server pepper) for fast O(1) lookup without exposing raw codes in query logs.
  - Password verifier storage aligns with the verified Phase 07.9 FreeRADIUS auth mode (Argon2id/bcrypt hash for PAP-only mode; authenticated encryption if CHAP compatibility is required on partner MikroTiks).
- **Transport:** HTTPS (TLS 1.3) for all web/API traffic; WireGuard/IPsec VPN for all NAS RADIUS/CoA traffic; `Message-Authenticator` mandatory on RADIUS.

---

## 4. Append-Only Redacted Audit Logging (`A42`)

Every sensitive action writes an immutable row to `audit_logs` within the same database transaction (or guaranteed outbox):
- **Audited Events:** Authentication failures, MFA changes, role/tenant membership changes, NAS/VPN secret rotation, package/tariff version creation, voucher suspension/revocation/refund, manual uncertain-session reconciliation, statement state transitions (`UNDER_REVIEW` -> `RECONCILED` -> `ARCHIVED`), payment postings, fraud/payout holds, and maintenance/backup/restore events.
- **Redaction Guarantee:** A centralized log sanitizer strips `password`, `secret`, `token`, `authorization`, `voucher_secret`, `private_key`, and `cookie` fields before writing to `audit_logs` or application log files.
- **Immutability:** Application DB user has `INSERT` and `SELECT` only on `audit_logs` (no `UPDATE` or `DELETE`).
