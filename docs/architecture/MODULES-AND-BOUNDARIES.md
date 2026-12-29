# Module inventory and intended data boundaries

Baseline: main commit 930a47422b0f6accf57be97d33ea5ba9c90e8bb3, clean ZIP. Static inventory of literal PHP imports and DB::table calls, not a runtime dependency graph. Data owners below are proposed primary maintainers of existing tables, not an assertion that all cross-module writes already obey ownership. No migrations, table names, business services or RBAC implementations have been changed.

## Backend modules — observed imports

| Module | PHP files | Direct App Modules imports |
|---|---:|---|
| AccessControl | 1 | Audit, Core |
| Audit | 2 | Core |
| Billing | 7 | Audit, Core, Finance, Vouchers |
| Branding | 4 | Audit, Core |
| Core | 11 | — |
| Customers | 11 | Audit, Core, Finance, Identity, Notifications, Packages, Vouchers |
| Exports | 10 | Audit, Core, Operations |
| Finance | 10 | Core, Sales |
| Identity | 17 | Audit, Core, Vouchers |
| Notifications | 1 | Core |
| Onboarding | 3 | Audit, Core, Identity |
| Operations | 19 | Audit, Billing, Core, Customers, Exports, Identity, Notifications, Vouchers |
| Packages | 1 | Audit, Settings |
| Partners | 3 | Audit, Core, Routers |
| RadiusGateway | 5 | Audit, Core, Roaming, Routers, UsageAccounting |
| Roaming | 6 | Audit, Operations, RadiusGateway, Vouchers |
| Routers | 11 | Audit, Core |
| Sales | 8 | Audit, Core, Finance, Vouchers |
| Settings | 2 | Audit, Core |
| Settlement | 7 | Audit, Billing, Core, Finance |
| UsageAccounting | 4 | Audit, Roaming |
| Vouchers | 7 | Audit, Core, Finance, Packages, Roaming, Settings |

## Proposed primary data owner (all literal Schema::create tables)

| Module | Tables |
|---|---|
| Identity | users, password_reset_tokens, sessions, personal_access_tokens, email_verification_tokens, account_phone_claims, account_recovery_reviews, user_legal_acceptances, roles, permissions, role_permission, role_user |
| AccessControl | tenant_memberships |
| Core | cache, cache_locks, jobs, job_batches, failed_jobs, outbox_events |
| Audit | audit_logs, maintenance_audit_refs |
| Settings | system_settings, user_display_preferences |
| Partners | partners, networks, partner_support_tickets |
| Routers | routers, vpn_tunnels, login_page_designs, login_page_releases, router_hotspot_profiles, router_page_snapshots, login_page_deployment_jobs, router_configuration_revisions, router_recovery_reviews |
| Packages | packages, package_versions |
| Vouchers | voucher_batches, vouchers, voucher_customer_links, voucher_batch_funding_approvals, voucher_gift_transfers |
| Roaming | voucher_quotas, quota_reservations, roaming_sessions, quota_ledger_entries, session_state_transitions |
| RadiusGateway | coa_requests |
| UsageAccounting | raw_accounting_observations, accepted_usage_records |
| Finance | accounting_periods, ledger_accounts, journal_entries, journal_lines |
| Billing | tariff_versions, commission_rule_versions, partner_entitlements, billing_anomaly_holds |
| Sales | agents, sales_orders, refund_requests, promotional_budgets, agent_voucher_inventory, agent_commission_records, promotional_campaigns, reward_issuances |
| Settlement | monthly_statements, payout_holds, settlement_payments, statement_archives, statement_adjustments, monthly_statement_network_lines, settlement_payment_allocations |
| Notifications | notifications, notification_alert_rules |
| Exports | export_jobs |
| Operations | system_update_runs, backup_policies, backup_provider_connections, backup_snapshots, backup_binlog_checkpoints, backup_recovery_drills |
| Onboarding | public_legal_versions, partner_applications, public_sales_locations, partner_change_requests |
| Customers | customer_profiles, customer_wallets, customer_wallet_transactions, customer_wallet_recharge_requests, customer_card_purchases, customer_account_modification_requests, customer_purchase_orders, customer_wallet_recharge_evidences, customer_wallet_recharge_state_history, wallet_funding_evidence_registry, wallet_funding_duplicate_flags |
| Branding | branding_revisions, branding_asset_overrides |

## Observed cross-boundary table access (literal DB::table calls)

These are reads or writes and include legitimate atomic work. Classify each use and add integration tests before extracting repositories or domain services. Never split a wallet, quota or ledger transaction across external services.

| Module | Foreign-owned tables accessed |
|---|---|
| AccessControl | — |
| Audit | — |
| Billing | accepted_usage_records (UsageAccounting), accounting_periods (Finance), audit_logs (Audit), journal_lines (Finance), monthly_statements (Settlement), networks (Partners), outbox_events (Core), package_versions (Packages), partners (Partners), promotional_budgets (Sales), raw_accounting_observations (UsageAccounting), roaming_sessions (Roaming), statement_adjustments (Settlement), voucher_batches (Vouchers), vouchers (Vouchers) |
| Branding | audit_logs (Audit), system_settings (Settings) |
| Core | role_user (Identity), roles (Identity), users (Identity) |
| Customers | accepted_usage_records (UsageAccounting), account_recovery_reviews (Identity), audit_logs (Audit), billing_anomaly_holds (Billing), email_verification_tokens (Identity), journal_entries (Finance), journal_lines (Finance), ledger_accounts (Finance), networks (Partners), notifications (Notifications), outbox_events (Core), package_versions (Packages), packages (Packages), partner_entitlements (Billing), partners (Partners), password_reset_tokens (Identity), quota_reservations (Roaming), raw_accounting_observations (UsageAccounting), roaming_sessions (Roaming), role_user (Identity), roles (Identity), sessions (Identity), tariff_versions (Billing), users (Identity), voucher_customer_links (Vouchers), voucher_gift_transfers (Vouchers), voucher_quotas (Roaming), vouchers (Vouchers) |
| Exports | agents (Sales), monthly_statements (Settlement), voucher_batches (Vouchers), vouchers (Vouchers) |
| Finance | accepted_usage_records (UsageAccounting), audit_logs (Audit), commission_rule_versions (Billing), customer_card_purchases (Customers), customer_purchase_orders (Customers), customer_wallet_transactions (Customers), customer_wallets (Customers), monthly_statements (Settlement), networks (Partners), package_versions (Packages), partner_entitlements (Billing), partners (Partners), promotional_budgets (Sales), sales_orders (Sales), settlement_payment_allocations (Settlement), settlement_payments (Settlement), tariff_versions (Billing), voucher_batches (Vouchers), vouchers (Vouchers) |
| Identity | customer_profiles (Customers), public_legal_versions (Onboarding), tenant_memberships (AccessControl), voucher_quotas (Roaming), vouchers (Vouchers) |
| Notifications | — |
| Onboarding | networks (Partners), partners (Partners) |
| Operations | accepted_usage_records (UsageAccounting), agent_commission_records (Sales), agents (Sales), audit_logs (Audit), billing_anomaly_holds (Billing), coa_requests (RadiusGateway), customer_card_purchases (Customers), customer_wallet_recharge_evidences (Customers), failed_jobs (Core), jobs (Core), journal_entries (Finance), journal_lines (Finance), login_page_deployment_jobs (Routers), maintenance_audit_refs (Audit), monthly_statements (Settlement), networks (Partners), notification_alert_rules (Notifications), notifications (Notifications), outbox_events (Core), partner_entitlements (Billing), quota_ledger_entries (Roaming), quota_reservations (Roaming), raw_accounting_observations (UsageAccounting), refund_requests (Sales), roaming_sessions (Roaming), router_hotspot_profiles (Routers), router_page_snapshots (Routers), routers (Routers), sales_orders (Sales), settlement_payments (Settlement), statement_archives (Settlement), users (Identity), voucher_customer_links (Vouchers), voucher_quotas (Roaming), vouchers (Vouchers) |
| Packages | — |
| Partners | commission_rule_versions (Billing), router_hotspot_profiles (Routers), routers (Routers), tariff_versions (Billing), tenant_memberships (AccessControl), users (Identity), vpn_tunnels (Routers) |
| RadiusGateway | roaming_sessions (Roaming), routers (Routers) |
| Roaming | coa_requests (RadiusGateway), networks (Partners), package_versions (Packages), raw_accounting_observations (UsageAccounting), routers (Routers), vouchers (Vouchers) |
| Routers | networks (Partners), package_versions (Packages), public_sales_locations (Onboarding) |
| Sales | commission_rule_versions (Billing), customer_card_purchases (Customers), journal_entries (Finance), package_versions (Packages), packages (Packages), partner_entitlements (Billing), partners (Partners), roaming_sessions (Roaming), role_user (Identity), roles (Identity), users (Identity), voucher_batch_funding_approvals (Vouchers), voucher_batches (Vouchers), voucher_quotas (Roaming), vouchers (Vouchers) |
| Settings | backup_policies (Operations), backup_provider_connections (Operations) |
| Settlement | accepted_usage_records (UsageAccounting), accounting_periods (Finance), billing_anomaly_holds (Billing), journal_lines (Finance), partner_entitlements (Billing), partners (Partners), roaming_sessions (Roaming) |
| UsageAccounting | networks (Partners), outbox_events (Core), quota_ledger_entries (Roaming), quota_reservations (Roaming), roaming_sessions (Roaming), routers (Routers), voucher_quotas (Roaming), vouchers (Vouchers) |
| Vouchers | agent_voucher_inventory (Sales), coa_requests (RadiusGateway), customer_card_purchases (Customers), journal_entries (Finance), package_versions (Packages), packages (Packages), promotional_budgets (Sales), quota_reservations (Roaming), roaming_sessions (Roaming), sales_orders (Sales), tariff_versions (Billing), voucher_quotas (Roaming) |

## Contract and transaction boundaries

- Identity and AccessControl: authentication and authorization middleware remain applied in backend/routes/api.php. Public, authenticated and internal RADIUS groups are assembled explicitly; internal routes use the existing gateway protection.
- CustomerCardPurchaseService: preserve existing atomic stock allocation, wallet debit and ledger posting; no separate database or new payment flow.
- QuotaRoamingEngine and UsageAccountingEngine: keep quota, session and accounting state within existing transaction boundaries.
- UsageBillingService, DoubleEntryLedgerService and Settlement services: retain versioned tariffs, exact decimal accounting, idempotency and settlement linkage.
- Existing bidirectional coupling (for example Roaming/RadiusGateway and Finance/Sales) is recorded; service extraction and ownership enforcement need native PHP, MariaDB/concurrency tests and separate review. Do not treat this map as enforcement.
- Frontend imports are grouped by portal or shared feature; all server checks remain authoritative. Agent remains disabled by existing routing and authorization.
- api-route-contract.json records method, full path, controller, action, ordered guards, chained modifiers and declaration order for all 239 explicit routes. It is an intentional reviewed snapshot; update only following approved API changes. New OpenAPI entries for the 42 previously omitted customer operations document routing, security and path parameters; payload and response schemas are not fully qualified.
