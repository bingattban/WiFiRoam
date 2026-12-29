# Wi-Fi Roam (تجوال واي فاي) — Incremental Database Migration & Seeding Plan

**Phase:** 05 — Database Architecture (Steps 05.8, 05.9 — Updated through Phase 25 + `OD-20261221`, `OD-20261220` & `OD-20261220-HOTSPOT`)  
**Version:** 2.2.0  
**Date:** 2026-12-23

---

## 1. Incremental Migration Discipline & v1.4 Staged Boundary (Steps 05.8 & 05.9)

Per Mandatory AI Development Rules, Step 05.8, and v1.4 Staged Consistency:
- **Zero Premature Empty Tables:** Migrations are sequenced strictly by real module dependency and introduced in the phase that implements and verifies each owning module:
  - **Phases 08–09:** Shared `system_settings`, `audit_logs`, `outbox_events`, RBAC, MFA, and `tenant_memberships`.
  - **Phase 10:** Partner, Network, Router, VPN identity, and **HotSpot Login Page Management** inventory, consent, versioned release, baseline snapshot, and deployment-job persistence (`LP-01`–`LP-07`).
  - **Phases 11–19 & 22–23:** Packages/vouchers (`ADR-012`), quota/sessions/accounting (`A18`–`A23`), double-entry ledger, tariffs, externally evidenced sales (`ADR-010`/`ADR-011`), settlements/archives, notifications/exports, and workload indexes.
  - **Phase 21 -> Phase 24 Backup Boundary:** Backup policy/job/catalog contracts and minimal UI persistence bind in Phase 21 with explicit fail-closed disabled states for unconfigured external actions, while full encrypted snapshot execution, Google Drive OAuth 2.0 (`drive.file`), binlog shipping (`<= 15m`), and disposable restore/reconciliation verification complete in **Phase 24**.
- **Clean-Install & Upgrade Verification:** Verified via `php artisan migrate:fresh` (clean install) and incremental `php artisan migrate` against live **MariaDB `10.11.19`** (`docs/PHASE25_UPGRADE_QUALIFICATION_REPORT.md`).
- **Destructive Change Guard:** Schema changes use forward-only additive migrations; historical financial, audit, and legacy tables are never destructively dropped to preserve upgrade history (for example, `refund_requests` from migration #10 remains dormant with ordinary customer refund endpoints/workflows permanently disabled per `ADR-011`).
- **Rollback Is Not Data Recovery:** Unverified `migrate:rollback` is **never** a data recovery strategy. Pre-upgrade verified AES-256-CBC encrypted MariaDB backups with `SHA-256` checksums (`infra/scripts/backup-mariadb.sh` + verified restore & reconciliation) are the mandatory recovery path.

---

## 2. Implemented Migration Inventory (`33` Migrations / `72` Tables | Dependency-Ordered)

| # | Migration File (`backend/database/migrations/`) | Scope / Phase & Dependency |
| :-: | :--- | :--- |
| 01 | `0001_01_01_000000_create_users_table.php` | Laravel base `users`, `password_reset_tokens`, `sessions` (Phase 06) |
| 02 | `0001_01_01_000001_create_cache_table.php` | Laravel cache store (Phase 06) |
| 03 | `0001_01_01_000002_create_jobs_table.php` | Laravel queue jobs & failed jobs (Phase 06) |
| 04 | `2026_12_19_125750_create_personal_access_tokens_table.php` | Laravel Sanctum API tokens (Phase 09) |
| 05 | `2026_12_19_130000_create_identity_access_and_core_tables.php` | Roles, RBAC, MFA, `tenant_memberships`, `system_settings`, `audit_logs`, `outbox_events` (Phases 08–09) |
| 06 | `2026_12_19_140000_create_partners_networks_routers_tables.php` | `partners`, `networks`, `routers`, `vpn_tunnels`, device credentials/heartbeats (Phase 10; depends on #05) |
| 07 | `2026_12_19_150000_create_packages_vouchers_promotions_tables.php` | `packages`, `package_versions`, `promotional_budgets`, `voucher_batches`, `vouchers`, `voucher_customer_links` (Phase 11; depends on #05, #06) |
| 08 | `2026_12_19_160000_create_quota_sessions_accounting_tables.php` | `voucher_quotas`, `quota_reservations`, `quota_ledger_entries`, `roaming_sessions`, `coa_requests`, `raw_accounting_observations`, `accepted_usage_records` (Phases 12–15; depends on #06, #07) |
| 09 | `2026_12_19_170000_create_financial_ledger_tables.php` | `accounting_periods`, `ledger_accounts`, `journal_entries`, `journal_lines` (Phase 16; depends on #05) |
| 10 | `2026_12_19_180000_create_billing_and_sales_tables.php` | `tariff_versions`, `commission_rule_versions`, `partner_entitlements`, `agents`, `sales_orders` (+ dormant legacy `refund_requests`, disabled per `ADR-011`) (Phases 17–18; depends on #06–#09) |
| 11 | `2026_12_19_190000_create_settlement_and_archive_tables.php` | `monthly_statements`, `payout_holds`, `settlement_payments`, `statement_archives`, `statement_adjustments` (Phase 19; depends on #09, #10) |
| 12 | `2026_12_19_200000_create_notifications_exports_maintenance_tables.php` | `notifications`, `export_jobs`, `maintenance_audit_refs` (Phase 22; depends on #05, #06) |
| 13 | `2026_12_19_210000_create_session_state_transitions_table.php` | Explicit roaming session state-transition audit trail (Phase 13.4; depends on #08) |
| 14 | `2026_12_19_220000_enhance_raw_accounting_observations_table.php` | Counter normalization & ordering metadata (Phase 14.2–14.4; depends on #08) |
| 15 | `2026_12_19_230000_enhance_financial_journal_metadata.php` | Reversal/adjustment references & posting metadata (Phase 16.6; depends on #09) |
| 16 | `2026_12_19_240000_enhance_billing_tariffs_and_entitlements.php` | Historical tariff snapshot & rounding variance columns (Phase 17.1–17.4; depends on #10) |
| 17 | `2026_12_19_250000_add_last_error_to_outbox_events.php` | Durable outbox retry diagnostics (Phase 17.6; depends on #05) |
| 18 | `2026_12_19_260000_create_billing_anomaly_holds_table.php` | Explainable anomaly flags & payout holds (Phase 17.9; depends on #10) |
| 19 | `2026_12_19_270000_enhance_agents_inventory_and_sales.php` | Agent batch inventory & sales lifecycle columns (Phase 18.1–18.3; depends on #10) |
| 20 | `2026_12_19_280000_create_commissions_and_rewards_tables.php` | Commission accruals & funded rewards/sponsor attribution (Phase 18.4–18.7; depends on #10) |
| 21 | `2026_12_19_290000_enhance_statements_network_breakdown_and_reconciliation.php` | Per-network statement breakdown & reconciliation fields (Phase 19.2–19.3; depends on #11) |
| 22 | `2026_12_19_300000_enhance_settlement_payments_and_immutable_archives.php` | Payment allocation & SHA-256 immutable archive snapshots (Phase 19.4–19.6; depends on #11) |
| 23 | `2026_12_19_310000_enhance_statement_adjustments_for_idempotent_late_corrections.php` | Idempotent post-archive & cross-month adjustments (Phase 19.7–19.8; depends on #11) |
| 24 | `2026_12_19_320000_enhance_notifications_and_alert_rules_tables.php` | Threshold/expiry alert rules & delivery retries (Phase 22.1–22.2; depends on #12) |
| 25 | `2026_12_19_330000_enhance_export_jobs_for_scoped_downloads.php` | Partner-scoped PDF/XLSX/CSV export artifacts (Phase 22.5–22.7; depends on #12) |
| 26 | `2026_12_19_340000_enhance_export_jobs_for_background_scheduling.php` | Background scheduled report execution & retention (Phase 22.9; depends on #25) |
| 27 | `2026_12_19_350000_add_phase23_high_volume_reporting_indexes.php` | Composite performance indexes from Phase 23.8 workload review (Phase 23) |
| 28 | `2026_12_19_360000_create_system_update_runs_table.php` | Scoped updater & rollback audit log table (Phase 25.4–25.5; depends on #05) |
| 29 | `2026_12_20_100000_align_packages_and_commissions_with_od_20261220.php` | `ADR-009`–`ADR-012` alignment: `package_model`, `unlimited_speed`, `commercial_activation_approved`, `max_financial_exposure`, `commission_basis`, `liable_party`, `external_source_reference` (depends on #07, #10) |
| 30 | `2026_12_20_110000_create_hotspot_login_page_management_tables.php` | `LP-01`–`LP-07` (`ADR-014`): `login_page_designs`, `login_page_releases`, `router_hotspot_profiles`, `router_page_snapshots`, `login_page_deployment_jobs` (Phases 10 & 21; depends on #05, #06) |
| 31 | `2026_12_20_120000_create_backup_and_recovery_tables.php` | `Q23`–`Q29` (`ADR-013`): `backup_policies`, `backup_provider_connections`, `backup_snapshots`, `backup_binlog_checkpoints`, `backup_recovery_drills` (Phases 21 & 24; depends on #05) |
| 32 | `2026_12_22_000001_create_voucher_batch_funding_approvals_table.php` | `OD-20261221-STOCK-FUNDING`: `voucher_batch_funding_approvals` for verified external stock funding attestation with zero `sales_orders`/`sold_at`/agent side effects (depends on #05, #07, #09) |
| 33 | `2026_12_22_130000_add_backup_remote_catalog.php` | `Q23`–`Q29` (`ADR-013`): external Google Drive verified catalog & scope-hash retention columns on `backup_snapshots` (depends on #31) |

---

## 3. Production-Safe Seeding Strategy (Steps 05.8 & 25.2 | `ADR-009`)

1. **`DatabaseSeeder` -> `RoleAndPermissionSeeder` (Production-Safe, Idempotent):**
   - Seeds the 8 RBAC roles (`super_admin`, `finance_admin`, `network_ops`, `support_agent`, `partner_owner`, `partner_operator`, `sales_agent`, `customer_account`) and safe non-commercial system defaults (`default_currency = YER`, `accounting_timezone = Asia/Aden`, `time_only_and_open_plan_enabled = false`, `promotional_campaigns_enabled = false`).
   - **Zero Hard-Coded Commercial Prices or Secrets (`ADR-009`):** Never seeds fabricated commercial prices, per-GB tariffs, platform/agent commission amounts, static admin passwords, dummy users, NAS secrets, or Google Drive OAuth credentials. Administration configures approved prices, tariffs, funding, and agreements before enabling any commercial package.
2. **Initial Super Admin Bootstrap:** Performed exclusively via `php artisan wifi-roam:bootstrap-admin --email=admin@your-domain.example --username=owner.admin --password-file=/protected/path/admin.pass` (`ProductionBootstrapService`), writing a high-entropy generated password to a `0600` file (never printed to stdout or committed).
3. **Synthetic Test Fixtures:** Strictly isolated to `backend/tests/Support/SyntheticRoamingFixtures.php` inside automated test suites — never executed in production seeding.
