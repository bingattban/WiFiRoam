# Wi-Fi Roam (تجوال واي فاي) — Incremental Database Migration & Seeding Plan

**Phase:** 05 — Database Architecture (Steps 05.8, 05.9 — Updated through Phase 25)  
**Version:** 2.0.0  
**Date:** 2026-12-20

---

## 1. Incremental Migration Discipline (Step 05.8 & 05.9)

Per Mandatory AI Development Rules and Step 05.9:
- **Zero Premature Empty Tables:** Migrations were introduced incrementally in the phase that implemented and tested each owning module.
- **Clean-Install & Upgrade Verification:** Verified via `php artisan migrate:fresh` (clean install) and incremental `php artisan migrate` against live **MariaDB `10.11.19`** (`docs/PHASE25_UPGRADE_QUALIFICATION_REPORT.md`).
- **Destructive Change Guard:** Schema changes use forward-only additive migrations; financial and audit tables never drop columns holding historical accounting data.
- **Rollback Is Not Data Recovery:** Pre-upgrade verified AES-256-CBC encrypted MariaDB backups with `SHA-256` checksums (`backup.sh` / `restore.sh` + `wifi-roam:verify-recovery-state`) are the mandatory recovery path.

---

## 2. Implemented Migration Inventory (`28` Migrations | `62` Tables | `126` FKs | `61` Unique Constraints)

| # | Migration File (`backend/database/migrations/`) | Scope / Phase |
| :-: | :--- | :--- |
| 01 | `0001_01_01_000000_create_users_table.php` | Laravel base `users`, `password_reset_tokens`, `sessions` (Phase 06) |
| 02 | `0001_01_01_000001_create_cache_table.php` | Laravel cache store (Phase 06) |
| 03 | `0001_01_01_000002_create_jobs_table.php` | Laravel queue jobs & failed jobs (Phase 06) |
| 04 | `2026_12_19_125750_create_personal_access_tokens_table.php` | Laravel Sanctum API tokens (Phase 09) |
| 05 | `2026_12_19_130000_create_identity_access_and_core_tables.php` | Roles, RBAC, MFA, tenant memberships, `system_settings`, `audit_logs`, `outbox_events` (Phases 08–09) |
| 06 | `2026_12_19_140000_create_partners_networks_routers_tables.php` | `partners`, `networks`, `routers`, `vpn_tunnels`, device credentials/heartbeats (Phase 10) |
| 07 | `2026_12_19_150000_create_packages_vouchers_promotions_tables.php` | `packages`, `package_versions`, `promotional_budgets`, `voucher_batches`, `vouchers`, `voucher_customer_links` (Phase 11) |
| 08 | `2026_12_19_160000_create_quota_sessions_accounting_tables.php` | `voucher_quotas`, `quota_reservations`, `quota_ledger_entries`, `roaming_sessions`, `session_handovers`, `radius_auth_logs`, `coa_requests`, `raw_accounting_observations`, `accepted_usage_records` (Phases 12–15) |
| 09 | `2026_12_19_170000_create_financial_ledger_tables.php` | `accounting_periods`, `ledger_accounts`, `journal_entries`, `journal_lines` (Phase 16) |
| 10 | `2026_12_19_180000_create_billing_and_sales_tables.php` | `tariff_versions`, `commission_rule_versions`, `partner_entitlements`, `agents`, `sales_orders`, `sale_items`, `refund_requests` (Phases 17–18) |
| 11 | `2026_12_19_190000_create_settlement_and_archive_tables.php` | `monthly_statements`, `settlement_payments`, `payment_allocations`, `statement_archives`, `statement_adjustments` (Phase 19) |
| 12 | `2026_12_19_200000_create_notifications_exports_maintenance_tables.php` | `notifications`, `export_jobs`, `maintenance_audit_refs` (Phase 22) |
| 13 | `2026_12_19_210000_create_session_state_transitions_table.php` | Explicit roaming session state-transition audit trail (Phase 13.4) |
| 14 | `2026_12_19_220000_enhance_raw_accounting_observations_table.php` | Counter normalization & ordering metadata (Phase 14.2–14.4) |
| 15 | `2026_12_19_230000_enhance_financial_journal_metadata.php` | Reversal/adjustment references & posting metadata (Phase 16.6) |
| 16 | `2026_12_19_240000_enhance_billing_tariffs_and_entitlements.php` | Historical tariff snapshot & rounding variance columns (Phase 17.1–17.4) |
| 17 | `2026_12_19_250000_add_last_error_to_outbox_events.php` | Durable outbox retry diagnostics (Phase 17.6) |
| 18 | `2026_12_19_260000_create_billing_anomaly_holds_table.php` | Explainable anomaly flags & payout holds (Phase 17.9) |
| 19 | `2026_12_19_270000_enhance_agents_inventory_and_sales.php` | Agent batch inventory & sales lifecycle columns (Phase 18.1–18.3) |
| 20 | `2026_12_19_280000_create_commissions_and_rewards_tables.php` | Commission accruals & funded rewards/sponsor attribution (Phase 18.4–18.7) |
| 21 | `2026_12_19_290000_enhance_statements_network_breakdown_and_reconciliation.php` | Per-network statement breakdown & reconciliation fields (Phase 19.2–19.3) |
| 22 | `2026_12_19_300000_enhance_settlement_payments_and_immutable_archives.php` | Payment allocation & SHA-256 immutable archive snapshots (Phase 19.4–19.6) |
| 23 | `2026_12_19_310000_enhance_statement_adjustments_for_idempotent_late_corrections.php` | Idempotent post-archive & cross-month adjustments (Phase 19.7–19.8) |
| 24 | `2026_12_19_320000_enhance_notifications_and_alert_rules_tables.php` | Threshold/expiry alert rules & delivery retries (Phase 22.1–22.2) |
| 25 | `2026_12_19_330000_enhance_export_jobs_for_scoped_downloads.php` | Partner-scoped PDF/XLSX/CSV export artifacts (Phase 22.5–22.7) |
| 26 | `2026_12_19_340000_enhance_export_jobs_for_background_scheduling.php` | Background scheduled report execution & retention (Phase 22.9) |
| 27 | `2026_12_19_350000_add_phase23_high_volume_reporting_indexes.php` | Composite performance indexes from Phase 23.8 workload review (Phase 23) |
| 28 | `2026_12_19_360000_create_system_update_runs_table.php` | Scoped updater & rollback audit log table (Phase 25.4–25.5) |

---

## 3. Production-Safe Seeding Strategy (Step 05.8 & 25.2)

1. **`DatabaseSeeder` -> `RoleAndPermissionSeeder` (Production-Safe, Idempotent):**
   - Seeds the 8 RBAC roles (`super_admin`, `finance_admin`, `network_ops`, `support_agent`, `partner_owner`, `partner_operator`, `sales_agent`, `customer_account`) and safe system defaults (`default_currency = YER`, `accounting_timezone = Asia/Aden`, `time_only_and_open_plan_enabled = false`, `promotional_campaigns_enabled = false`).
   - **Never** seeds static admin passwords, dummy users, real partner tariffs, or NAS secrets.
2. **Initial Super Admin Bootstrap:** Performed exclusively via `php artisan wifi-roam:bootstrap-admin` (`ProductionBootstrapService`), writing a high-entropy generated password to a `0600` file (never printed to stdout or committed).
3. **Synthetic Test Fixtures:** Strictly isolated to `backend/tests/Support/SyntheticRoamingFixtures.php` inside automated test suites.
