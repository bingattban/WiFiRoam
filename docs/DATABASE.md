# Wi-Fi Roam (تجوال واي فاي) — Logical Database Architecture

**Phase:** 05 — Database Architecture (Steps 05.1–05.7, 05.9)  
**Version:** 1.5.0  
**Date:** 2026-12-23  
**Engine:** MariaDB 10.11+ / 11.x (InnoDB, `utf8mb4_unicode_ci`, strict SQL mode `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`)  
**Governing Decisions:** `OD-20261221-STOCK-FUNDING`, `OD-20261221-RELEASE-ACCESS` > `OD-20261220` (`ADR-009`–`ADR-013`), `OD-20261220-HOTSPOT` (`ADR-014`, `LP-01`–`LP-07`) > `A10`, `A13`, `A18`–`A37`, `A41` | **Actual Schema:** 33 migrations, 72 tables

---

## 1. Core Data Types, Quantities, Overflow & Rounding Rules (Step 05.3 | `A19`, `ADR-009`, `ADR-012`)

### 1.1 MariaDB Column Type Standards
| Data Kind | MariaDB Column Type | Rule / Invariant & Overflow Guard |
| :--- | :--- | :--- |
| Primary Keys | `BIGINT UNSIGNED AUTO_INCREMENT` + external `CHAR(36)` UUID where exposed | Never expose sequential financial/voucher IDs externally |
| Data Quantities & 64-Bit Counters | `BIGINT UNSIGNED` | Integer bytes only (`1 GB = 1,000,000,000` bytes, `A19`; `10 GB = 10,000,000,000` bytes). Supports up to `18,446,744,073,709,551,615` bytes — eliminates 32-bit `4 GiB` wraparound by assembling `Gigawords * 2^32 + Octets`. Never `FLOAT`/`DOUBLE`; nonnegative enforced via `UNSIGNED` + `CHECK` |
| Connected Time & Durations | `INT UNSIGNED` | Integer seconds (`A20`, up to ~136 years); nonnegative enforced |
| Monetary Values | `DECIMAL(18,4)` | Exact fixed-point arithmetic (`A27`, `ADR-009`); always paired with `currency_code CHAR(3)` (`YER` default, no implicit FX). Service layer computes with `bcmath`/exact decimal arithmetic, displays `YER` to **exact 2 decimal places** with Western digits `0–9`, and retains 4 decimal places internally (e.g., `300 × 0.0033 = 0.9900 YER` with zero float drift) |
| Timestamps & Period Bounds | `DATETIME(6)` / `TIMESTAMP` (stored strictly in **`UTC`**) | Monthly accounting cutoffs computed in configurable timezone (`Asia/Aden`, UTC+3, `A26`) and persisted as exact UTC `[period_start_utc, period_end_utc)` bounds. Backup filenames include local `Asia/Aden` weekday/date/time + UTC reference in Western digits `0–9` |
| Historical Versions | Immutable version tables (`package_versions`, `tariff_versions`, `commission_rule_versions`, `login_page_releases`) | Referenced by FK from vouchers, accepted usage, entitlements, and deployment jobs so historical rates/configs are never retroactively overwritten |
| Foreign Keys & Safe Deletion | `ON DELETE RESTRICT` (default) | Destructive cascades (`ON DELETE CASCADE`) are **strictly prohibited** on financial, voucher, session, usage, archive, baseline snapshot, and audit history |
| Tenant Ownership | Explicit `partner_id BIGINT UNSIGNED` indexed on all partner-scoped tables | Enforces server-side tenant isolation (`A41`) |

### 1.2 Four-Model Package Schema Matrix (`ADR-012` / `Q19`–`Q22`)
`package_versions` models all four package types with configurable speed (`rate_limit_up_kbps`, `rate_limit_down_kbps`, `unlimited_speed`), `data_limit_bytes`, `time_limit_seconds`, `validity_duration_seconds`, `list_price`, `currency_code`, `commercial_activation_approved`, and `max_financial_exposure`:

| `package_model` | `data_limit_bytes` | `time_limit_seconds` | Default Activation (`commercial_activation_approved`) | Settlement & Fail-Closed Rule |
| :--- | :--- | :--- | :--- | :--- |
| `DATA_ONLY` | `> 0` (Required) | `NULL` | Configurable (requires approved price/tariff/funding) | Settled strictly on confirmed consumed bytes per serving network |
| `DATA_AND_TIME` | `> 0` (Required) | `> 0` (Required) | Configurable (requires approved price/tariff/funding) | Enforces both byte cap and connected-seconds cap; settled strictly on confirmed consumed bytes |
| `TIME_ONLY` | `NULL` | `> 0` (Required) | **`FALSE` (Deferred — Fail Closed)** | Disabled by default at issuance & authorization until funded limits, actual-byte settlement, and device qualification are approved |
| `DATA_UNLIMITED` | `NULL` (`is_open_plan = TRUE`) | `NULL` or `> 0` | **`FALSE` (Deferred — Fail Closed)** | Disabled by default; when later approved, **compensated strictly by confirmed data volume** (never duration or hypothetical allowance); `unlimited_speed` is never unlimited data or financial exposure |

---

## 2. Logical Entity Relationship Overview (14 Domains — Step 05.1 | `A10`, `LP-01`–`LP-07`, `Q23`–`Q29`)

```text
[Identity] users <----(0..1 optional)---- [Products] vouchers ----> package_versions ----> packages
    |                                          |                         ^
    +--> tenant_memberships                    +--> voucher_quotas       | (immutable snapshot)
              |                                |       |                 |
              v                                |       +--> quota_reservations (UNIQUE active/uncertain per voucher)
[Partners] partners ---> networks ---> routers |       +--> quota_ledger_entries
              |             |             |    |
              |             |             +--> [Login Pages LP-01..LP-07]
              |             |             |      router_hotspot_profiles (UNIQUE router_id + profile_name)
              |             |             |        ├── desired_release_id / observed_release_id -> login_page_releases -> login_page_designs
              |             |             |        ├── router_page_snapshots (immutable ORIGINAL_BASELINE / PRE_OPERATION; independent of DB backups)
              |             |             |        └── login_page_deployment_jobs (UNIQUE idempotency_key, per-target outcome & audit)
              |             |             v    v
              |             |      [Sessions] roaming_sessions ----> [Usage] raw_accounting_observations
              |             |             |                                         |
              |             +-------------+-----------------------------------------+--> accepted_usage_records
              |                                                                               |
              +--> [Finance] tariff_versions <------------------------------------------------+
              |                   |                                                           |
              |                   v                                                           v
              +--> partner_entitlements ----> journal_entries (balanced) <---- voucher_batch_funding_approvals (active stock funding) / [Deferred Sales] sales_orders / promotional_budgets
              |                                      |
              v                                      v
[Settlement] monthly_statements (4-state) ----> journal_lines (SUM debit == SUM credit)
              |           |
              |           +--> settlement_payments (3-state independent) + monthly_statement_network_lines
              v
[Archive]    statement_archives (immutable SHA-256) <---- statement_adjustments (linked, never mutates archive)
[Backup Q23..Q29] backup_policies (6h / cap 1..20) | backup_provider_connections (encrypted OAuth, no plaintext)
                  backup_snapshots (separate local/external verified) | backup_binlog_checkpoints (separate from cap 20)
                  backup_recovery_drills (RPO/RTO & reconciliation evidence)
[System]     system_settings | audit_logs | outbox_events | coa_requests | billing_anomaly_holds | payout_holds | notifications | notification_alert_rules | export_jobs | maintenance_audit_refs | system_update_runs
```

---

## 3. Domain-by-Domain Table Specifications (Steps 05.1–05.7)

### Domain 1: Identity & Access Control
- `users`: `id`, `uuid`, `name`, `email (UNIQUE, nullable)`, `phone (nullable)`, `password_hash`, `status`, `mfa_enabled`, `mfa_secret_encrypted`, `created_at_utc`, `updated_at_utc`.
- `roles`, `permissions`, `role_permission`, `role_user`: Implements the 8-role RBAC matrix (`docs/SECURITY.md`).
- `tenant_memberships`: `id`, `user_id`, `partner_id (nullable)`, `agent_id (nullable)`, `role_id`, `status`.
- `voucher_customer_links`: `id`, `voucher_id (UNIQUE)`, `customer_user_id (FK -> users.id)`, `linked_at_utc`. **Strictly optional** (`A13`): direct guest vouchers have **zero** row here and never require a fabricated user.
- **Auth & Framework Session Tables:** `personal_access_tokens` (Laravel Sanctum API tokens), `password_reset_tokens`, `sessions`.

### Domain 2: Partners & Domain 3: Networks / Routers
- `partners`: `id`, `uuid`, `legal_name`, `display_name_ar`, `display_name_en`, `status`, `default_currency CHAR(3)`, `created_at_utc`.
- `networks`: `id`, `partner_id (FK)`, `name`, `coexistence_mode` (`LOCAL_HOTSPOT_USERS`, `LOCAL_USER_MANAGER`, `LOCAL_FREERADIUS`, `HYBRID`), `radius_realm_prefix`, `status`.
- `routers`: `id`, `partner_id (FK)`, `network_id (FK)`, `nas_identifier (UNIQUE)`, `nas_vpn_ip (UNIQUE)`, `routeros_generation` (`V6`, `V7`), `vpn_transport_type` (`WIREGUARD`, `IPSEC_IKEV2`, `L2TP_IPSEC`), `radius_secret_encrypted`, `coa_port SMALLINT UNSIGNED DEFAULT 3799`, `status`.
- `vpn_tunnels`: `id`, `router_id (UNIQUE FK)`, `public_key`, `tunnel_subnet_ip`, `handshake_last_seen_utc`, `status`.

### Domain 4: Products (Versioned Packages & Vouchers)
- `packages`: `id`, `code (UNIQUE)`, `name_ar`, `name_en`, `status`.
- `package_versions`: `id`, `package_id (FK)`, `version_number INT UNSIGNED`, `package_model VARCHAR(32) DEFAULT 'DATA_ONLY'` (`DATA_ONLY`, `TIME_ONLY`, `DATA_AND_TIME`, `DATA_UNLIMITED`), `data_limit_bytes BIGINT UNSIGNED NULL`, `time_limit_seconds INT UNSIGNED NULL`, `validity_duration_seconds INT UNSIGNED NOT NULL`, `rate_limit_up_kbps INT UNSIGNED`, `rate_limit_down_kbps INT UNSIGNED`, `unlimited_speed BOOLEAN DEFAULT FALSE`, `credential_mode` (`CODE_ONLY`, `EQUAL_CREDENTIALS`, `DISTINCT_CREDENTIALS`), `list_price DECIMAL(18,4)`, `currency_code CHAR(3)`, `is_open_plan BOOLEAN DEFAULT FALSE`, `commercial_activation_approved BOOLEAN DEFAULT FALSE`, `max_financial_exposure DECIMAL(18,4) NULL`, `effective_from_utc`, `effective_to_utc NULL`, `UNIQUE(package_id, version_number)`.
- `voucher_batches`: `id`, `package_version_id (FK)`, `funding_type` (`COMMERCIAL_PREPAID`, `PROMO_PLATFORM`, `PROMO_PARTNER`), `promotional_budget_id (FK NULL)`, `quantity INT UNSIGNED`, `created_by_user_id`, `created_at_utc`.
- `voucher_batch_funding_approvals` (`OD-20261221-STOCK-FUNDING`): `id`, `batch_id (UNIQUE FK -> voucher_batches.id, RESTRICT)`, `external_reference VARCHAR(128) UNIQUE`, `per_voucher_amount DECIMAL(18,4)`, `total_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `journal_entry_id (UNIQUE FK -> journal_entries.id, RESTRICT)`, `approved_by_user_id (FK -> users.id)`, `approved_at_utc DATETIME(6)`. Records administrator stock funding attestation for one pristine batch with atomic cash/deferred-liability journal and **zero** `sales_orders`/`sold_at`/agent side effects.
- `vouchers`: `id`, `uuid`, `batch_id (FK)`, `package_version_id (FK)`, `code_lookup_hash CHAR(64) UNIQUE`, `username_display`, `secret_verifier`, `credential_mode`, `status` (`DRAFT`, `GENERATED`, `SOLD`, `ACTIVE`, `EXHAUSTED`, `EXPIRED`, `SUSPENDED`, `REVOKED`), `sold_at_utc NULL`, `activated_at_utc NULL`, `expires_at_utc NULL`, `INDEX(status, expires_at_utc)`. *(Ordinary customer `REFUNDED` status intentionally excluded per `ADR-011`.)*
  - **Immutable First-Use Guard (`A18`):** Application service + DB guard prevents updating `activated_at_utc` once non-null.

### Domain 5: Promotional Funding & Preserved Commercial Schema (`ADR-010`, `ADR-011`, `OD-20261221-RELEASE-ACCESS`, `OD-20261225-CUSTOMER-ACCESS`)
- `promotional_budgets`: `id`, `sponsor_type` (`PLATFORM`, `PARTNER`), `sponsor_partner_id (FK NULL)`, `name`, `total_budget_amount DECIMAL(18,4)`, `reserved_amount DECIMAL(18,4)`, `consumed_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `max_exposure_cap DECIMAL(18,4)`, `status`, `CHECK(reserved_amount + consumed_amount <= total_budget_amount)`.
- **Preserved Commercial Schema (agent sales remain disabled; customer wallet purchases are authorized under `OD-20261225-CUSTOMER-ACCESS`; zero external checkout/refund writes):**
  - `agents`: `id`, `user_id (FK)`, `partner_id (FK NULL)`, `display_name`, `status`, `credit_limit DECIMAL(18,4) NULL`, `currency_code CHAR(3)`.
  - `agent_voucher_inventory`: per-agent allocated voucher inventory tracking (`agent_id`, `voucher_id`, status/timestamps).
  - `agent_commission_records`: per-sale/usage agent commission records linked to `commission_rule_versions` and `journal_entries`.
  - `sales_orders`: `id`, `idempotency_key (UNIQUE)`, `external_source_reference VARCHAR(128) UNIQUE NULL` (requires authorized external evidence per `ADR-010`), `agent_id (FK NULL)`, `voucher_id (UNIQUE FK)`, `gross_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `commission_rule_version_id (FK NULL)`, `journal_entry_id (FK)`, `sold_at_utc`.
  - `refund_requests`: retained dormant schema table; ordinary customer refund workflows remain strictly disabled (`ADR-011`) and erroneous financial records use linked `journal_entries.reverses_journal_entry_id`.
  - `promotional_campaigns` & `reward_issuances`: preserved campaign and reward issuance tables linked to funded `promotional_budgets`.

### Domain 6: Quota & Domain 7: Sessions (Step 05.4)
- `voucher_quotas`: `voucher_id (PK, FK -> vouchers.id)`, `total_bytes_granted BIGINT UNSIGNED`, `confirmed_bytes_consumed BIGINT UNSIGNED DEFAULT 0`, `active_bytes_reserved BIGINT UNSIGNED DEFAULT 0`, `uncertain_bytes_locked BIGINT UNSIGNED DEFAULT 0`, `total_seconds_granted INT UNSIGNED`, `confirmed_seconds_consumed INT UNSIGNED DEFAULT 0`, `active_seconds_reserved INT UNSIGNED DEFAULT 0`, `uncertain_seconds_locked INT UNSIGNED DEFAULT 0`, `version INT UNSIGNED DEFAULT 1`, `CHECK(confirmed_bytes_consumed + active_bytes_reserved + uncertain_bytes_locked <= total_bytes_granted)`.
- `quota_reservations`:
  - `id`, `reservation_uuid (UNIQUE)`, `voucher_id (FK)`, `router_id (FK)`, `partner_id (FK)`, `session_id (FK NULL)`, `reserved_bytes BIGINT UNSIGNED`, `reserved_seconds INT UNSIGNED`, `state` (`ACTIVE`, `UNCERTAIN`, `RELEASED_VERIFIED`, `RECONCILED_CONSERVATIVE`), `created_at_utc`, `closed_at_utc NULL`.
  - **Global Single-Session Relational Guard (`A21`, `A22`):**
    ```sql
    active_guard_voucher_id BIGINT UNSIGNED AS (
      IF(state IN ('ACTIVE', 'UNCERTAIN'), voucher_id, NULL)
    ) STORED,
    UNIQUE KEY uq_quota_reservations_single_global_active (active_guard_voucher_id)
    ```
    In MariaDB, multiple `NULL` values are permitted in a `UNIQUE` index, while any two `ACTIVE` or `UNCERTAIN` rows for the same `voucher_id` collide atomically at the database engine level.
- `roaming_sessions`: `id`, `session_uuid (UNIQUE)`, `voucher_id (FK)`, `reservation_id (UNIQUE FK)`, `partner_id (FK)`, `network_id (FK)`, `router_id (FK)`, `nas_identifier`, `acct_session_id`, `acct_unique_session_id`, `class_token`, `calling_station_id`, `state` (`ACTIVE`, `UNCERTAIN`, `CLOSED_VERIFIED`, `CLOSED_RECONCILED`), `last_accepted_input_octets BIGINT UNSIGNED DEFAULT 0`, `last_accepted_output_octets BIGINT UNSIGNED DEFAULT 0`, `last_accepted_session_seconds INT UNSIGNED DEFAULT 0`, `started_at_utc`, `last_interim_at_utc NULL`, `stopped_at_utc NULL`, `terminate_cause NULL`, `INDEX(router_id, acct_unique_session_id)`.
- `session_state_transitions`: Append-only transition audit (`roaming_session_id`, `from_state`, `to_state`, `reason_code`, `correlation_id`, `transitioned_at_utc`).
- `quota_ledger_entries`: Append-only audit of every `GRANT`, `RESERVE`, `CONSUME_DELTA`, `LOCK_UNCERTAIN`, `RELEASE`, `RECONCILE` byte/second movement.
- `coa_requests`: Tracks RFC 5176 `Disconnect-Request` / `CoA-Request` dispatch attempts (`roaming_session_id`, `router_id`, `idempotency_key`, outcome `ACK`/`NAK`/`TIMEOUT`, timestamps) outside DB transactions.
- **Concurrent Devices & Reboot/Reused `Acct-Session-Id` Disambiguation (Step 05.4):**
  - Session identity combines trusted `router_id` + `acct_session_id` + `acct_unique_session_id` + signed `class_token` (`wfr:<reservation_uuid>:<hmac>`) + `started_at_utc` (restart epoch). If a MikroTik reboots and reuses a sequential `Acct-Session-Id`, the new session binds to a distinct `reservation_uuid` and `session_uuid`, ensuring **unrelated session counters are never merged**.
  - Two concurrent devices attempting login on the same voucher collide atomically on `uq_quota_reservations_single_global_active` inside the `voucher_quotas` `SELECT ... FOR UPDATE` lock.

### Domain 8: Usage Accounting (Step 05.5)
- `raw_accounting_observations`: `id`, `dedup_hash CHAR(64) UNIQUE` (hash of `router_id + acct_unique_session_id + status_type + input_octets_64 + output_octets_64 + session_time + event_timestamp`), `router_id`, `roaming_session_id (FK NULL)`, `status_type`, `input_octets_64 BIGINT UNSIGNED`, `output_octets_64 BIGINT UNSIGNED`, `session_time_seconds INT UNSIGNED`, `raw_payload_json`, `received_at_utc`.
- `accepted_usage_records`: `id`, `idempotency_key (UNIQUE)`, `raw_observation_id (UNIQUE FK)`, `roaming_session_id (FK)`, `voucher_id (FK)`, `partner_id (FK)`, `network_id (FK)`, `router_id (FK)`, `delta_bytes BIGINT UNSIGNED NOT NULL`, `delta_seconds INT UNSIGNED NOT NULL`, `tariff_version_id (FK)`, `accounting_period_id (FK)`, `observed_at_utc`, `entitlement_id (FK NULL)`, `INDEX(partner_id, accounting_period_id)`.
- **Usage-to-Entitlement Invariants (Step 05.5 | `ADR-009`, `ADR-010`, `ADR-011`, `Q29`):**
  - **Measurement vs. Finance Separation:** Network measurement (`raw_accounting_observations` -> `accepted_usage_records`) is structurally decoupled from financial posting (`partner_entitlements` -> `journal_entries`), linked 1-to-1 via `UNIQUE(accepted_usage_id)` and `UNIQUE(idempotency_key)` so duplicate accounting packets can **never** create a second accepted usage event or duplicate entitlement.
  - **Immutable Historical Attribution:** `partner_id`, `network_id`, `router_id`, `tariff_version_id`, and `accounting_period_id` are snapshotted at acceptance time; later router/network ownership reassignment or newer tariff versions **never** alter historical attribution or recalculate past journals.
  - **Commercial & Expiry Boundaries (`ADR-009`–`ADR-011`):** One unambiguous effective `tariff_version_id` resolves per accepted usage event (shared, per-network, or per-package per-GB; zero hardcoded prices); fixed commissions are guarded against duplicate charging per `300s` interim report; sale-based commission remains disabled without an authorized external sale event (`external_source_reference`); unused bytes/time at voucher expiry are **never** converted into accepted usage, partner payables, platform usage revenue, or presumed breakage revenue.

### Domain 9: Finance, Domain 10: Settlement & Domain 11: Archives (Step 05.6)
- `tariff_versions`: `id`, `partner_id (FK NULL)`, `package_id (FK NULL)`, `version_number`, `rate_per_gb DECIMAL(18,4)`, `currency_code CHAR(3)`, `effective_from_utc`, `effective_to_utc NULL`, `approved_by_user_id`, `UNIQUE(partner_id, package_id, version_number)`.
- `commission_rule_versions`: `id`, `scope_type` (`PLATFORM_FEE`, `AGENT_COMMISSION`), `commission_basis` (`CONFIRMED_USAGE`, `EXTERNAL_SALE`), `liable_party` (`PLATFORM`, `PARTNER`, `AGENT`), `agent_id (FK NULL)`, `partner_id (FK NULL)`, `package_id (FK NULL)`, `rate_percent DECIMAL(7,4)`, `fixed_amount DECIMAL(18,4) DEFAULT 0`, `currency_code CHAR(3)`, `effective_from_utc`, `effective_to_utc NULL`.
- `ledger_accounts`: `id`, `code (UNIQUE)`, `account_type` (`ASSET`, `LIABILITY`, `EQUITY`, `REVENUE`, `EXPENSE`), `owner_type` (`PLATFORM`, `PARTNER`, `AGENT`), `owner_id BIGINT UNSIGNED NULL`, `currency_code CHAR(3)`.
- `journal_entries`: `id`, `entry_uuid (UNIQUE)`, `idempotency_key (UNIQUE)`, `event_type`, `reference_type`, `reference_id`, `accounting_period_id (FK)`, `currency_code CHAR(3)`, `description`, `reverses_journal_entry_id (FK NULL)`, `posted_at_utc`, `created_by_user_id NULL`.
- `journal_lines`: `id`, `journal_entry_id (FK)`, `ledger_account_id (FK)`, `debit_amount DECIMAL(18,4) DEFAULT 0`, `credit_amount DECIMAL(18,4) DEFAULT 0`, `CHECK((debit_amount > 0 AND credit_amount = 0) OR (credit_amount > 0 AND debit_amount = 0))`.
- `partner_entitlements`: `id`, `idempotency_key (UNIQUE)`, `partner_id (FK)`, `accepted_usage_id (UNIQUE FK)`, `tariff_version_id (FK)`, `accounting_period_id (FK)`, `billable_bytes BIGINT UNSIGNED`, `gross_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `journal_entry_id (FK)`, `status` (`CONFIRMED`, `ADJUSTED`).
- `accounting_periods`: `id`, `period_code CHAR(7) UNIQUE` (e.g. `2026-12`), `timezone VARCHAR(64)` (`Asia/Aden`), `period_start_utc DATETIME(6)`, `period_end_utc DATETIME(6)`, `status` (`OPEN`, `CLOSED`).
- `monthly_statements`: `id`, `statement_uuid (UNIQUE)`, `partner_id (FK)`, `accounting_period_id (FK)`, `lifecycle_status` (`OPEN`, `UNDER_REVIEW`, `RECONCILED`, `ARCHIVED`), `payment_status` (`UNPAID`, `PARTIAL`, `PAID`), `total_confirmed_bytes BIGINT UNSIGNED`, `gross_entitlement_amount DECIMAL(18,4)`, `adjustments_amount DECIMAL(18,4)`, `holds_amount DECIMAL(18,4)`, `net_payable_amount DECIMAL(18,4)`, `paid_amount DECIMAL(18,4) DEFAULT 0`, `currency_code CHAR(3)`, `reconciled_by_user_id NULL`, `archived_at_utc NULL`, `UNIQUE(partner_id, accounting_period_id)`.
- `monthly_statement_network_lines`: Per-network breakdown lines (`monthly_statement_id`, `network_id`, confirmed bytes, gross/net amounts) supporting multi-network partner statements (`A11`).
- `settlement_payments`: Independent payment & partial-payout tracking (`A36`) with `idempotency_key (UNIQUE)`, `payment_reference`, `amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `journal_entry_id (FK)`, `paid_at_utc`.
- `settlement_payment_allocations`: Explicit network-level attribution for NEW payments only; FK `settlement_payment_id`, FK `network_id` (both restrict deletion), positive `DECIMAL(18,4)` amount, unique (payment, network). Service transaction validates exact sum, scope, remaining network due and immutable request identity. Existing payments have no fabricated allocation records. The migration does not backfill; rollback refuses to remove recorded allocations. Historic ambiguous balances remain pending evidence-based review.

- `statement_archives`: `id`, `monthly_statement_id (UNIQUE FK)`, `snapshot_json LONGTEXT`, `snapshot_sha256 CHAR(64)`, `archived_by_user_id`, `archived_at_utc`. (Append-only; never updated.)
- `statement_adjustments`: `id`, `origin_statement_id (FK)`, `target_open_period_id (FK)`, `reason_code`, `delta_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `journal_entry_id (FK)`, `created_by_user_id`, `created_at_utc`.
- **Financial ERD & Balancing / Correction Invariants (Step 05.6 | `A27`–`A36`, `ADR-010`, `ADR-011`):**
  ```text
  accepted_usage_records (1) ──► (1) partner_entitlements ──► (1) journal_entries (idempotency_key UNIQUE)
                                        │                              │ (1:N, SUM debit == SUM credit)
                                        ▼                              ▼
                              monthly_statements (per partner + period + network breakdown)
                               ├── lifecycle_status: OPEN -> UNDER_REVIEW -> RECONCILED -> ARCHIVED
                               ├── payment_status:   UNPAID -> PARTIAL -> PAID (via settlement_payments)
                               ├── (1:1) statement_archives (immutable snapshot_json + snapshot_sha256)
                               └── (1:N) statement_adjustments (linked post-archive corrections in next OPEN period)
  ```
  - **Strict Append-Only Ledger:** Posted `journal_entries`, `journal_lines`, and `statement_archives` are **never deleted or mutated**. Erroneous financial postings are corrected exclusively through linked reversal entries (`reverses_journal_entry_id`) or post-archive `statement_adjustments` (distinct from prohibited ordinary customer refunds per `ADR-011`).
  - **Partial Payments & Per-Network Detail:** `monthly_statements` preserves per-network usage/entitlement breakdown for multi-network partners (`A11`) and tracks partial settlements independently through `settlement_payments` without reopening an `ARCHIVED` statement (`A36`).

### Domain 12: HotSpot Login Page Management (`LP-01`–`LP-07`, `ADR-014` — v1.4 Step 05.1)
- `login_page_designs`: `id`, `slug (UNIQUE)`, `name_ar`, `name_en`, `button_label_ar`, `button_label_en`, `layout_variant`, `design_tokens_json`, `strings_json`, `status` (`DRAFT`, `ARCHIVED`), `created_by_user_id`, `updated_by_user_id`.
- `login_page_releases`: `id`, `design_id (FK)`, `version_number INT UNSIGNED`, `release_tag (UNIQUE)`, `rendered_unified_page_html MEDIUMTEXT`, `rendered_button_snippet_html TEXT`, `design_tokens_json`, `content_sha256 CHAR(64)`, `status` (`APPROVED`), `approved_by_user_id`, `approved_at_utc`, `UNIQUE(design_id, version_number)`. (Immutable once approved.)
- `router_hotspot_profiles`: `id`, `partner_id (FK)`, `network_id (FK)`, `router_id (FK)`, `profile_name`, `routeros_version`, `persistent_storage_path`, `local_auth_mode`, `consent_recorded BOOLEAN DEFAULT FALSE`, `consent_actor_ref NULL`, `consent_recorded_at_utc NULL`, `compatibility_status`, `placement_anchor`, `button_visible BOOLEAN DEFAULT TRUE`, `original_baseline_snapshot_id NULL`, `pre_operation_snapshot_id NULL`, `desired_release_id (FK NULL)`, `observed_release_id (FK NULL)`, `observed_content_hash CHAR(64) NULL`, `observed_installed_path NULL`, `deployment_status`, `external_drift_detected BOOLEAN DEFAULT FALSE`, `last_verified_at_utc NULL`, `last_error_summary NULL`, `UNIQUE(router_id, profile_name)`, `INDEX(partner_id, network_id)`.
- `router_page_snapshots`: `id`, `snapshot_uuid (UNIQUE)`, `router_hotspot_profile_id (FK)`, `snapshot_kind` (`ORIGINAL_BASELINE`, `PRE_OPERATION`), `encrypted_payload LONGTEXT`, `payload_sha256 CHAR(64)`, `key_ref VARCHAR(128)` (non-secret reference), `affected_files_json`, `immutable_protected BOOLEAN DEFAULT TRUE`, `captured_by_user_id`, `captured_at_utc`, `verified_at_utc NULL`, `INDEX(router_hotspot_profile_id, snapshot_kind)`. **Protected independently of Phase 24 full DB snapshots — never rotated against the 20-copy DB cap.**
- `login_page_deployment_jobs`: `id`, `job_uuid (UNIQUE)`, `idempotency_key (UNIQUE)`, `batch_uuid (INDEX, NULL)`, `router_hotspot_profile_id (FK)`, `operation_type` (`ADD`, `UPDATE`, `MOVE`, `HIDE`, `SHOW`, `REMOVE`, `RESTORE`), `target_release_id (FK NULL)`, `previous_release_id (FK NULL)`, `placement_anchor NULL`, `status`, `diff_preview MEDIUMTEXT NULL`, `target_manifest_json NULL`, `observed_outcome_json NULL`, `failure_reason NULL`, `actor_user_id`, `approved_by_user_id NULL`, `started_at_utc`, `completed_at_utc NULL`, `INDEX(router_hotspot_profile_id, created_at)`.

### Domain 13: Backup & Recovery (`Q23`–`Q29`, `ADR-013` — v1.4 Step 05.1)
- `backup_policies`: `id`, `auto_enabled BOOLEAN DEFAULT TRUE`, `interval_hours SMALLINT UNSIGNED DEFAULT 6`, `max_retained_snapshots SMALLINT UNSIGNED DEFAULT 20` (constrained `1..20`), `naming_timezone VARCHAR(64) DEFAULT 'Asia/Aden'`, `binlog_shipping_interval_minutes SMALLINT UNSIGNED DEFAULT 15`, `encryption_cipher VARCHAR(64) DEFAULT 'aes-256-cbc-pbkdf2'`, `independent_key_ref VARCHAR(191) NULL` (non-secret reference; key held strictly outside primary VPS & GitHub), `rpo_target_minutes SMALLINT UNSIGNED DEFAULT 15`, `rto_target_minutes SMALLINT UNSIGNED DEFAULT 60`, `updated_by_user_id`.
- `backup_provider_connections`: `id`, `provider VARCHAR(32) UNIQUE DEFAULT 'google_drive'`, `status` (`DISCONNECTED`, `PENDING_OAUTH`, `CONNECTED`, `DEGRADED`, `REVOKED`), `oauth_state_hash CHAR(64) NULL`, `oauth_state_expires_at_utc NULL`, `account_email_masked NULL`, `folder_id NULL`, `encrypted_access_token TEXT NULL`, `encrypted_refresh_token TEXT NULL` (zero plaintext tokens), `token_expires_at_utc NULL`, `quota_used_bytes BIGINT UNSIGNED NULL`, `quota_available_bytes BIGINT UNSIGNED NULL` (`NULL` renders as `unknown` — never invented), `quota_observed_at_utc NULL`, `last_error NULL`, `connected_by_user_id`, `connected_at_utc NULL`, `disconnected_at_utc NULL`.
- `backup_snapshots`: `id`, `snapshot_uuid (UNIQUE)`, `scope` (`FULL_DATABASE`), `filename` (contains `Asia/Aden` weekday/date/time + UTC ref in Western digits `0–9`), `local_path NULL`, `local_sha256 CHAR(64) NULL`, `local_status` (`PENDING`, `VERIFIED`, `FAILED`), `local_verified_at_utc NULL`, `external_provider NULL`, `external_file_id NULL`, `external_sha256 CHAR(64) NULL`, `external_status` (`NOT_CONFIGURED`, `PENDING`, `VERIFIED`, `FAILED`, `DEGRADED`), `external_verified_at_utc NULL`, `encryption_cipher`, `key_ref NULL`, `size_bytes BIGINT UNSIGNED DEFAULT 0`, `is_retained BOOLEAN DEFAULT TRUE`, `pruned_at_utc NULL`, `trigger_source` (`MANUAL`, `SCHEDULED`), `initiated_by_user_id NULL`, `failure_reason NULL`, `started_at_utc`, `completed_at_utc NULL`, `INDEX(is_retained, local_status, created_at)`.
- `backup_binlog_checkpoints`: `id`, `checkpoint_uuid (UNIQUE)`, `binlog_file`, `binlog_position BIGINT UNSIGNED`, `gtid_position NULL`, `local_path NULL`, `sha256 CHAR(64)`, `external_status` (`LOCAL_ONLY`, `VERIFIED`, `FAILED`), `external_ref NULL`, `chain_valid BOOLEAN DEFAULT TRUE`, `shipped_at_utc`, `verified_at_utc NULL`, `INDEX(binlog_file, binlog_position)`. **Tracked independently as incremental recovery material — never counted against the 20-snapshot cap.**
- `backup_recovery_drills`: `id`, `drill_uuid (UNIQUE)`, `backup_snapshot_id (FK NULL)`, `environment_type` (`ISOLATED_LOCAL`, `EXTERNAL_DRIVE`), `status` (`RUNNING`, `PASSED`, `FAILED`), `measured_rpo_seconds INT UNSIGNED NULL`, `measured_rto_seconds INT UNSIGNED NULL`, `reconciliation_passed BOOLEAN DEFAULT FALSE`, `evidence_json NULL`, `executed_by_user_id`, `started_at_utc`, `completed_at_utc NULL`.

### Domain 14: System, Outbox, Fraud Review & FreeRADIUS Boundary (Step 05.7)
- `system_settings`: `key (PK)`, `value_json`, `updated_by_user_id`, `updated_at_utc`.
- `audit_logs`: Append-only (`id`, `correlation_id`, `actor_user_id NULL`, `actor_role`, `partner_id NULL`, `action`, `target_type`, `target_id`, `reason_code NULL`, `before_redacted_json`, `after_redacted_json`, `ip_address`, `created_at_utc`).
- `outbox_events`: `id`, `event_uuid (UNIQUE)`, `event_type`, `idempotency_key (UNIQUE)`, `payload_json`, `status` (`PENDING`, `COMPLETED`, `NEEDS_REVIEW`, `DEAD_LETTER`), `attempts TINYINT UNSIGNED`, `available_at_utc`, `processed_at_utc NULL`.
- `billing_anomaly_holds`, `payout_holds`, `notifications`, `notification_alert_rules`, `export_jobs`, `maintenance_audit_refs`, `system_update_runs`.
- **Laravel Queue & Cache Tables:** `jobs`, `job_batches`, `failed_jobs`, `cache`, `cache_locks`.
- **FreeRADIUS SQL Boundary:** Because FreeRADIUS integrates via `rlm_rest` (`ADR-004`), standard FreeRADIUS SQL tables (`radcheck`, `radreply`, `radacct`) are **not** used as authoritative application stores.

---

## 4. Constraint Dictionary, Index Plan & Failure-State Mapping (Step 05.2 | v1.4)

| Domain / Table | Key & Uniqueness Constraints | Supporting Indexes & Query Patterns | Safe Deletion & Failure-State Rule |
| :--- | :--- | :--- | :--- |
| **NAS Identity (`routers`)** | `UNIQUE(nas_identifier)`, `UNIQUE(nas_vpn_ip)`, FK `partner_id`, FK `network_id` | `INDEX(partner_id, network_id, status)` | `ON DELETE RESTRICT` while referenced by sessions/usage; prevents duplicate NAS spoofing |
| **Vouchers & Quotas (`vouchers`, `voucher_quotas`, `quota_reservations`)** | `UNIQUE(code_lookup_hash)`, `UNIQUE(active_guard_voucher_id)` (MariaDB STORED guard), `CHECK(confirmed + active + uncertain <= total)` | `INDEX(status, expires_at_utc)`, `INDEX(router_id, acct_unique_session_id)` | `ON DELETE RESTRICT`; guarantees at most 1 global `ACTIVE`/`UNCERTAIN` reservation per voucher |
| **Financial Ledger & Usage (`raw_accounting_observations`, `accepted_usage_records`, `journal_entries`, `monthly_statements`)** | `UNIQUE(dedup_hash)`, `UNIQUE(idempotency_key)`, `UNIQUE(partner_id, accounting_period_id)`, `CHECK` on balanced non-zero debit/credit lines | `INDEX(partner_id, accounting_period_id)`, `INDEX(accounting_period_id, posted_at_utc)` | **Zero cascading deletion** on financial history; duplicate events fail safely as idempotent no-ops |
| **Login Page Targets & Jobs (`router_hotspot_profiles`, `login_page_releases`, `login_page_deployment_jobs`, `router_page_snapshots`)** | `UNIQUE(router_id, profile_name)`, `UNIQUE(design_id, version_number)`, `UNIQUE(release_tag)`, `UNIQUE(job_uuid)`, `UNIQUE(idempotency_key)`, immutable `content_sha256` & `payload_sha256` | `INDEX(partner_id, network_id)`, `INDEX(router_hotspot_profile_id, snapshot_kind)`, `INDEX(router_hotspot_profile_id, created_at)` | Deduplicates publish retries via `idempotency_key`; `immutable_protected = TRUE` blocks deletion of `ORIGINAL_BASELINE`; failed deploy transitions to `FAILED` / `RECOVERY_REQUIRED` without mutating `observed_release_id` |
| **Backup Policy, Snapshots & Binlogs (`backup_policies`, `backup_provider_connections`, `backup_snapshots`, `backup_binlog_checkpoints`)** | `UNIQUE(provider)`, `UNIQUE(snapshot_uuid)`, `UNIQUE(checkpoint_uuid)`, `max_retained_snapshots` `1..20` (default `20`), `interval_hours` default `6`, `binlog <= 15m` | `INDEX(is_retained, local_status, created_at)`, `INDEX(binlog_file, binlog_position)` | Never deletes an older verified snapshot before replacement is `VERIFIED` at the applicable destination; never deletes the only verified recovery chain; incomplete `PENDING`/`FAILED` snapshots never count against cap 20 |

### 4.1 Data Retention Dictionary (Step 05.7)
| Data Class | Representative Tables | Retention Policy | Deletion / Purge Rule |
| :--- | :--- | :--- | :--- |
| **Financial Ledger & Statements** | `journal_entries`, `journal_lines`, `partner_entitlements`, `monthly_statements`, `settlement_payments`, `statement_archives`, `statement_adjustments` | Permanent / statutory archive (minimum 7 years or owner-approved policy) | **Never deleted or modified**; corrections use linked reversals/adjustments (`A28`, `A34`) |
| **Security & Operations Audit** | `audit_logs`, `maintenance_audit_refs`, `payout_holds` | Append-only long-term retention (minimum 3–7 years) | **Never modified**; archival/pruning requires explicit owner approval & backup checksum |
| **Router Original Page Baselines** | `router_page_snapshots` (`ORIGINAL_BASELINE`) | Retained for lifetime of managed profile + audit window | **Never rotated against the 20-snapshot DB cap**; `immutable_protected = TRUE` |
| **Encrypted Full DB Snapshots & Binlogs** | `backup_snapshots`, `backup_binlog_checkpoints`, `backup_recovery_drills` | Up to `20` verified full snapshots (default `6h`) + continuous `<= 15m` binlog chain | Prune oldest full snapshot **only after** replacement is `VERIFIED` at that destination; binlogs tracked separately |
| **Accepted Usage & Quotas** | `accepted_usage_records`, `voucher_quotas`, `quota_ledger_entries`, `roaming_sessions` | Retained alongside linked financial periods & statements | Protected by `ON DELETE RESTRICT` while referenced by entitlements/statements |
| **Raw Telemetry & Outbox** | `raw_accounting_observations`, `outbox_events` (`COMPLETED`), `export_jobs` | Configurable operational retention window (requires owner approval before pruning) | Only `COMPLETED`/reconciled operational rows may be archived off-table after verified backup |

---

### 4.2 Tenant-Scoped Access, Audit Provenance & FreeRADIUS SQL Boundary (Step 05.7 | `v1.4`)
- **Tenant-Scoped Queries & Jobs:** All partner/network/router queries, reports, exports, and Login Page target/history queries filter server-side by verified `tenant_memberships.partner_id`; privileged mutations (`Login Page` & `Backup & Recovery`) require `super_admin`/`network_ops` + TOTP MFA and re-verify scope in queued jobs.
- **Audit Provenance for Both New Domains:** Every Login Page event (consent, design, approve, publish, drift detected, restore) and Backup event (OAuth link/change/revoke, policy update, snapshot verify, binlog ship, recovery drill) writes an immutable `audit_logs` entry recording actor, role, authorization ref, immutable version/SHA-256 hash, outcome, and **masked account identifiers (`account_email_masked`)** — never exposing OAuth tokens, recovery keys, or NAS secrets in logs or exports.
- **Irreplaceable Original Protection:** `router_page_snapshots` (`ORIGINAL_BASELINE` & verified `PRE_OPERATION`) and `backup_binlog_checkpoints` are protected independently of the 20-copy full DB snapshot retention window — **zero retention job may delete an irreplaceable original baseline or the only verified recovery chain**.
- **FreeRADIUS SQL Boundary:** Standard FreeRADIUS SQL tables (`radcheck`, `radreply`, `radacct`) are **never** used as an authoritative quota, balance, or billing store; FreeRADIUS communicates strictly via `rlm_rest` (`ADR-004`).

---

## 5. Phase 03 & v1.4 Full Model Validation Matrix (Step 05.9)

| Phase 03 Invariant | Enforcing Schema Mechanism | Verified? |
| :--- | :--- | :--- |
| **Immutable First-Use (`A18`)** | `vouchers.activated_at_utc` nullable at issue/sale; set once inside `voucher_quotas` row lock; overwrite blocked by domain + DB guard | Yes |
| **Global Active/Uncertain Reservation (`A21`, `A22`)** | `quota_reservations.active_guard_voucher_id` STORED generated column + `UNIQUE` index + `SELECT ... FOR UPDATE` | Yes |
| **Identity-Free Guest Usage (`A13`)** | `voucher_customer_links` is optional 0..1 relation; `vouchers` has zero NOT NULL `user_id` FK | Yes |
| **64-Bit Integer Bytes & Seconds (`A19`, `A20`)** | `BIGINT UNSIGNED` bytes (`1 GB = 1,000,000,000`), `INT UNSIGNED` seconds; zero floats | Yes |
| **Cumulative Delta Idempotency (`A23`)** | `raw_accounting_observations.dedup_hash UNIQUE` + `accepted_usage_records.idempotency_key UNIQUE` | Yes |
| **Atomic Promotional Funding (`A24`)** | `promotional_budgets` CHECK constraint `reserved + consumed <= total` locked via `FOR UPDATE` | Yes |
| **Historical Ownership & Tariff Snapshots (`A29`)** | Immutable `package_versions`, `tariff_versions`, `commission_rule_versions` referenced by FK on vouchers & usage | Yes |
| **Idempotent Balanced Ledger (`A27`, `A28`)** | `DECIMAL(18,4)` + `journal_entries.idempotency_key UNIQUE` + transaction-level `SUM(debit) == SUM(credit)` check | Yes |
| **4-State Statements, Immutable Archives & Linked Adjustments (`A32`–`A35`)** | `monthly_statements.lifecycle_status` + append-only `statement_archives` (SHA-256) + `statement_adjustments` | Yes |
| **Independent 3-State Payment Status (`A36`)** | Separate `monthly_statements.payment_status` + `settlement_payments` | Yes |
| **Explainable Fraud/Payout Holds (`A37`)** | `billing_anomaly_holds` + `payout_holds` requiring non-null `reason_code` & `explanation_text` | Yes |
| **Four-Model Packages & Fail-Closed Open/Time Plans (`ADR-012`)** | `package_versions.package_model` + `commercial_activation_approved DEFAULT FALSE` + `max_financial_exposure` | Yes |
| **Login Page Consent, Baseline & Desired vs. Observed (`LP-01`–`LP-07`, `ADR-014`)** | `router_hotspot_profiles` (`UNIQUE(router_id, profile_name)`, `consent_recorded`, `desired_release_id` vs `observed_release_id`) + `router_page_snapshots` (`immutable_protected`) + `login_page_deployment_jobs` (`UNIQUE idempotency_key`) | Yes |
| **Backup Separation, Cap 20 & Encrypted OAuth (`Q23`–`Q29`, `ADR-013`)** | `backup_policies` (`6h`, `1..20`), `backup_provider_connections` (encrypted tokens only, nullable quota), `backup_snapshots` (separate local/external status), `backup_binlog_checkpoints` (independent of cap 20) | Yes |
| **OAuth Account Change/Revoke & Job Failure Preservation (`Q23`–`Q29`)** | `backup_provider_connections` revokes/invalidates tokens without deleting existing snapshots; failed external mirrors preserve `local_status = VERIFIED` copies and never prune older verified snapshots | Yes |
| **Independent Off-VPS Recovery Key (`Q23`–`Q28`)** | `backup_policies.independent_key_ref` & `backup_snapshots.key_ref` store non-secret references only; decryption key held independently by owner outside primary VPS & GitHub | Yes |
| **Zero Page-to-Quota / Accounting Coupling (`LP-05`, `ADR-014`)** | Login Page tables have zero FK write path or service mutation into `voucher_quotas`, `accepted_usage_records`, or `journal_entries` | Yes |

### 5.1 Deferred Implementation & Qualification Boundary (Step 05.9)
- Logical schema, constraints, and local MariaDB `10.11+` migrations (`docs/MIGRATION_PLAN.md`, 33 migrations / 72 tables) are validated locally against all approved Phase 03, `OD-20261220`, and `OD-20261220-HOTSPOT` invariants with **zero reliance on unapproved commercial prices/tariffs**.
- Live Google Drive OAuth 2.0 mirroring, disposable representative restore/reconciliation (`RPO <= 15m`, `RTO <= 60m` certification), and physical MikroTik RouterOS v6/v7 qualification remain explicitly pending external credentials and hardware lab phases (`Phases 15, 24, 27–28`).

---

## Customer Accounts, Restricted Wallets & Card Purchasing Schema

Added by migration `2026_12_25_000001_create_customer_wallets_and_purchases_tables.php` (MariaDB InnoDB, `DECIMAL(18,4)` monetary precision, `YER` default currency):

1. **`customer_profiles`** (`user_id` unique FK -> `users.id`, `phone`, `address`, `notes`) — stores optional customer contact metadata separately from privileged staff/partner accounts.
2. **`customer_wallets`** (`user_id` unique FK -> `users.id`, `currency_code`, `balance DECIMAL(18,4) CHECK (balance >= 0)`, `status` `ACTIVE|FROZEN|CLOSED`) — one restricted internal wallet per customer, strictly limited to internet card purchases.
3. **`customer_wallet_transactions`** (`wallet_id`, `user_id`, `idempotency_key` unique, `transaction_type`, `direction` `CREDIT|DEBIT`, `amount DECIMAL(18,4) CHECK (amount > 0)`, `balance_before`, `balance_after CHECK (balance_after >= 0)`, `journal_entry_id`, `actor_user_id`) — immutable ledger-linked wallet audit trail.
4. **`customer_wallet_recharge_requests`** (`user_id`, `wallet_id`, `requested_amount CHECK (requested_amount > 0)`, `approved_amount`, `payment_method`, `payment_reference`, `status` `PENDING|APPROVED|REJECTED`, `reviewed_by_user_id`, `reviewed_at_utc`, unique `wallet_transaction_id`, unique `journal_entry_id`, unique `approval_idempotency_key`) — controlled recharge approval workflow preventing duplicate credits.
5. **`customer_card_purchases`** (`user_id`, `wallet_id`, `package_id`, `package_version_id`, unique `voucher_id`, `price_amount`, unique `idempotency_key`, unique `wallet_transaction_id`, unique `journal_entry_id`, `status`, `purchased_at_utc`) — atomic card purchase ledger.
6. **`customer_account_modification_requests`** (`user_id`, `requested_name`, `requested_email`, `requested_phone`, `requested_address`, `reason`, `status` `PENDING|APPROVED|REJECTED`, `reviewed_by_user_id`, `reviewed_at_utc`, `review_notes`) — controlled account profile change workflow.
