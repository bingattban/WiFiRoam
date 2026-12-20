# Wi-Fi Roam (تجوال واي فاي) — Module Boundaries & Ownership Map

**Phase:** 04 — Software Architecture Design (Steps 04.1, 04.3)  
**Version:** 1.0.0  
**Date:** 2026-12-19

This document defines the **27 logical modules** of the Wi-Fi Roam modular monolith (`app/Modules/<ModuleName>`), their single-responsibility boundaries, authoritative database tables, and allowed inter-module callers.

## Module Dependency Rules
1. **Write Ownership:** Only the owning module may `INSERT`, `UPDATE`, or `DELETE` its authoritative tables.
2. **Cross-Module Interaction:** Other modules must invoke explicit PHP Service Contracts (`Contracts/<ServiceInterface>.php`) or consume domain events from `outbox_events`.
3. **No Cyclic Dependencies:** Core foundation modules (`Identity`, `Audit`, `Settings`) never depend on downstream commercial/network modules.

---

## Complete 27-Module Registry

| # | Module | Domain Layer | Primary Responsibility | Authoritative Tables | Allowed Direct Callers |
| :--- | :--- | :--- | :--- | :--- | :--- |
| 01 | `Identity` | Core | Users, optional customer accounts, TOTP MFA, session tokens | `users`, `customer_profiles`, `mfa_credentials` | All API/Auth layers |
| 02 | `AccessControl` | Core | 8-role RBAC matrix, permissions, server-side tenant guards | `roles`, `permissions`, `role_user`, `tenant_memberships` | All HTTP/Job/Export layers |
| 03 | `Settings` | Core | Platform configuration (`YER`, `Asia/Aden`, feature flags, thresholds) | `system_settings` | All modules (read-only contract) |
| 04 | `Audit` | Core | Append-only redacted audit trail for security & financial actions | `audit_logs` | All modules (append-only contract) |
| 05 | `Partners` | Network | Partner organizations, profiles, status, operator memberships | `partners`, `partner_operators` | `Networks`, `Billing`, `Settlement`, `Reporting` |
| 06 | `Networks` | Network | Hotspot networks, sites, coexistence profiles, local egress metadata | `networks` | `Routers`, `RadiusGateway`, `Sessions`, `Reporting` |
| 07 | `Routers` | Network | MikroTik RouterOS v6/v7 devices, NAS identities, shared secrets | `routers`, `nas_clients` | `VpnTunnels`, `RadiusGateway`, `CoaControl` |
| 08 | `VpnTunnels` | Infra | WireGuard (v7) & validated encrypted VPN (v6) tunnel lifecycle | `vpn_tunnels`, `vpn_peers` | `Routers`, `NetworkHealth` |
| 09 | `Packages` | Product | Immutable versioned data/time/speed/validity package definitions | `packages`, `package_versions` | `Vouchers`, `Sales`, `Tariffs` |
| 10 | `Vouchers` | Product | Batch generation, 3 credential modes, guest lookup, lifecycle states | `voucher_batches`, `vouchers`, `voucher_customer_links` | `Sales`, `Quota`, `RadiusGateway`, `CustomerPortal` |
| 11 | `Promotions` | Product | Sponsored free/promo budgets, atomic exposure caps (`A24`) | `promotional_budgets`, `promotional_reservations` | `Vouchers`, `Sales`, `Ledger` |
| 12 | `Agents` | Sales | Sales agents, sub-distributors, credit/cash limits | `agents`, `agent_assignments` | `Sales`, `Commissions`, `Settlement` |
| 13 | `Sales` | Sales | Voucher sales orders, channel tracking, refund requests | `sales_orders`, `sale_items`, `refund_requests` | `Vouchers`, `Commissions`, `Ledger` |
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
| 27 | `Operations` | Ops | Health monitoring, notifications, backup/update audit refs, reporting exports | `notifications`, `export_jobs`, `maintenance_audit_refs`, `outbox_events` | Admin/Partner/Agent APIs, CLI workers |
