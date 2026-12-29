# Wi-Fi Roam (تجوال واي فاي) — Module Boundaries & Ownership Map

**Phase:** 04 — Software Architecture Design (Steps 04.1, 04.3)  
**Version:** 1.3.0  
**Date:** 2026-12-23  
**Governance Precedence:** `OD-20261221-STOCK-FUNDING` & `OD-20261221-RELEASE-ACCESS` > `OD-20261220` / `OD-20261220-HOTSPOT` > `v2.3`

This document defines the **27 logical domain modules** of the Wi-Fi Roam modular monolith, their single-responsibility boundaries, authoritative database tables, and allowed inter-module callers. In the physical Laravel codebase (`backend/app/Modules/`), these 27 logical domains are organized into **19 physical directories** (`AccessControl`, `Audit`, `Billing`, `Core`, `Exports`, `Finance`, `Identity`, `Notifications`, `Operations`, `Packages`, `Partners`, `RadiusGateway`, `Roaming`, `Routers`, `Sales`, `Settings`, `Settlement`, `UsageAccounting`, `Vouchers`) so that shared projections, `RouterOsConnectorService`, `ServiceHealthService`, `QuotaRoamingEngine`, and `DoubleEntryLedgerService` remain single-authority services with zero duplicate copies.

## Module Dependency Rules
1. **Write Ownership:** Only the owning module may `INSERT`, `UPDATE`, or `DELETE` its authoritative tables.
2. **Cross-Module Interaction:** Other modules must invoke explicit PHP Service Contracts (`Contracts/<ServiceInterface>.php`) or consume domain events from `outbox_events`.
3. **No Cyclic Dependencies:** Core foundation modules (`Identity`, `Audit`, `Settings`) never depend on downstream commercial/network modules.

---

## Complete 27-Module Registry

| # | Module | Domain Layer | Primary Responsibility | Authoritative Tables | Allowed Direct Callers |
| :--- | :--- | :--- | :--- | :--- | :--- |
| 01 | `Identity` | Core | Users, deferred customer accounts (`customer_portal_and_registration_enabled = FALSE` by default per `OD-20261221-RELEASE-ACCESS`), TOTP MFA, session tokens | `users`, `customer_profiles`, `mfa_credentials` | All API/Auth layers |
| 02 | `AccessControl` | Core | 8-role RBAC matrix, permissions, server-side tenant guards | `roles`, `permissions`, `role_user`, `tenant_memberships` | All HTTP/Job/Export layers |
| 03 | `Settings` | Core | Platform configuration (`YER`, `Asia/Aden`, feature flags, thresholds) | `system_settings` | All modules (read-only contract) |
| 04 | `Audit` | Core | Append-only redacted audit trail for security & financial actions | `audit_logs` | All modules (append-only contract) |
| 05 | `Partners` | Network | Partner organizations, profiles, status, operator memberships | `partners`, `partner_operators` | `Networks`, `Billing`, `Settlement`, `Reporting` |
| 06 | `Networks` | Network | Hotspot networks, sites, coexistence profiles, local egress metadata | `networks` | `Routers`, `RadiusGateway`, `Sessions`, `Reporting` |
| 07 | `Routers` | Network | MikroTik RouterOS v6/v7 devices, NAS identities, shared secrets, **Login Page Management & Connector (`LP-01`–`LP-07`)** | `routers`, `nas_clients`, `hotspot_profiles`, `login_page_drafts`, `login_page_releases`, `router_login_page_baselines`, `router_login_page_deployments`, `router_login_page_jobs`, `partner_page_consents` | `VpnTunnels`, `RadiusGateway`, `CoaControl`, Admin SPA |
| 08 | `VpnTunnels` | Infra | WireGuard (v7) & validated encrypted VPN (v6) tunnel lifecycle | `vpn_tunnels`, `vpn_peers` | `Routers`, `NetworkHealth` |
| 09 | `Packages` | Product | Immutable versioned data/time/speed/validity package definitions | `packages`, `package_versions` | `Vouchers`, `Sales`, `Tariffs` |
| 10 | `Vouchers` | Product | Batch generation, authorized stock funding attestation (`OD-20261221-STOCK-FUNDING`, zero `sales_orders`/`sold_at`/agent side effects), 3 credential modes, guest lookup, lifecycle states | `voucher_batches`, `vouchers`, `voucher_customer_links` | `Finance`, `Quota`, `RadiusGateway`, `Exports` (deferred: `Sales`, `CustomerPortal`) |
| 11 | `Promotions` | Product | Sponsored free/promo budgets, atomic exposure caps (`A24`) | `promotional_budgets`, `promotional_reservations` | `Vouchers`, `Sales`, `Ledger` |
| 12 | `Agents` | Sales (Deferred) | Preserved deferred sales agent domain (`agent_portal_and_sales_enabled = FALSE` by default per `OD-20261221-RELEASE-ACCESS`; zero active writes/tokens) | `agents`, `agent_assignments` | Deferred (`Sales`, `Commissions`, `Settlement`) |
| 13 | `Sales` | Sales (Deferred / Gated) | Preserved externally evidenced sales schema (**zero on-server customer checkout/refunds**, `ADR-010`/`ADR-011`; active release uses `Vouchers` + `Finance` stock funding attestation with zero `sales_orders`/`sold_at` side effects per `OD-20261221-STOCK-FUNDING`) | `sales_orders`, `sale_items` | Deferred (`Vouchers`, `Commissions`, `Ledger`) |
| 14 | `Quota` | AAA Core | Authoritative byte/second balances, row-locked reservations, quota ledger | `voucher_quotas`, `quota_reservations`, `quota_ledger_entries` | `RadiusGateway`, `Roaming`, `UsageAccounting` |
| 15 | `Sessions` | AAA Core | Active/closed/uncertain session state, NAS/session identifiers | `roaming_sessions` | `RadiusGateway`, `Roaming`, `UsageAccounting`, `CoaControl` |
| 16 | `Roaming` | AAA Core | Global single-session handover orchestration & stale reconciliation | `session_handovers` | `RadiusGateway`, `Sessions`, `Quota` |
| 17 | `RadiusGateway` | Infra/AAA | FreeRADIUS `rlm_rest` HTTP endpoints, `Class` token signing, reply mapping | `radius_auth_logs` | FreeRADIUS daemon (internal loopback only) |
| 18 | `CoaControl` | Infra/AAA | RADIUS `Disconnect-Request` (PoD/CoA) dispatch & acknowledgement tracking | `coa_requests` | `Roaming`, `Vouchers` (suspend/revoke) |
| 19 | `UsageAccounting` | AAA Core | Raw RADIUS accounting ingestion, dedup, cumulative delta acceptance | `raw_accounting_observations`, `accepted_usage_records` | `RadiusGateway`, `Quota`, `Billing` |
| 20 | `Tariffs` | Finance | Immutable versioned partner tariffs & agent commission rules (`A29`) | `tariff_versions`, `commission_rule_versions` | `Billing`, `Commissions` |
| 21 | `Ledger` | Finance | Double-entry chart of accounts, balanced journals, idempotent postings | `ledger_accounts`, `journal_entries`, `journal_lines` | `Sales`, `Billing`, `Settlement`, `Promotions`, `Adjustments` |
| 22 | `Billing` | Finance | Usage-to-entitlement rating, provisional vs. confirmed accruals | `partner_entitlements` | `UsageAccounting` (via outbox), `Settlement` |
| 23 | `Commissions` | Finance | Platform fee & agent commission calculation and reversal | `commission_entries` | `Sales`, `Billing`, `Ledger` |
| 24 | `Settlement` | Finance | Monthly periods (`Asia/Aden`), 4-state statements, 3-state payments | `accounting_periods`, `monthly_statements`, `settlement_payments`, `payment_allocations` | `Billing`, `Archives`, `FraudReview` |
| 25 | `Archives` | Finance | Immutable statement snapshots, SHA-256 checksums, linked adjustments | `statement_archives`, `statement_adjustments` | `Settlement`, `Reporting` |
| 26 | `FraudReview` | Risk | Explainable anomaly detection, payout holds, operator review workflow | `anomaly_flags`, `payout_holds` | `UsageAccounting`, `Settlement`, `Audit` |
| 27 | `Operations` | Ops | Health monitoring, notifications, **Backup & Recovery + Google Drive OAuth adapter (`Q23–Q29`)**, updater audit refs, reporting exports | `notifications`, `export_jobs`, `maintenance_audit_refs`, `outbox_events`, `backup_policies`, `backup_providers`, `backup_jobs`, `backup_snapshots`, `binlog_checkpoints`, `recovery_key_refs` | Admin/Partner/Agent APIs, CLI workers |
