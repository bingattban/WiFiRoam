# Wi-Fi Roam (تجوال واي فاي) — Logical Database Architecture

**Phase:** 05 — Database Architecture (Steps 05.1–05.7, 05.9)  
**Version:** 1.0.0  
**Date:** 2026-12-19  
**Engine:** MariaDB 10.11+ / 11.x (InnoDB, `utf8mb4_unicode_ci`, strict SQL mode `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`)

---

## 1. Core Data-Type & Integrity Standards (Steps 05.2, 05.3)

| Data Kind | MariaDB Column Type | Rule / Invariant |
| :--- | :--- | :--- |
| Primary Keys | `BIGINT UNSIGNED AUTO_INCREMENT` + external `CHAR(36)` / `BINARY(16)` UUIDv7 where exposed | Never expose sequential financial/voucher IDs externally |
| Data Quantities & 64-Bit Counters | `BIGINT UNSIGNED` | Integer bytes only (`1 GB = 1,000,000,000` bytes, `A19`); never `FLOAT`/`DOUBLE` |
| Connected Time & Durations | `INT UNSIGNED` | Integer seconds (`A20`) |
| Monetary Values | `DECIMAL(18,4)` | Exact fixed-point arithmetic (`A27`); always paired with `currency_code CHAR(3)` (`YER` default, `A25`) |
| Timestamps | `DATETIME(6)` (stored strictly in `UTC`) | Accounting period cutoffs computed in configurable timezone (`Asia/Aden`, `A26`) and stored as UTC bounds |
| Foreign Keys | `ON DELETE RESTRICT` (default) | Destructive cascades (`ON DELETE CASCADE`) are **prohibited** on financial, voucher, session, usage, and audit tables |
| Tenant Ownership | Explicit `partner_id BIGINT UNSIGNED` indexed on all partner-scoped tables | Enforces server-side tenant isolation (`A41`) |

---

## 2. Logical Entity Relationship Overview (12 Domains — Step 05.1)

```text
[Identity] users <----(0..1 optional)---- [Products] vouchers ----> package_versions ----> packages
    |                                          |                         ^
    +--> tenant_memberships                    +--> voucher_quotas       | (immutable snapshot)
              |                                |       |                 |
              v                                |       +--> quota_reservations (UNIQUE active/uncertain per voucher)
[Partners] partners ---> networks ---> routers |       +--> quota_ledger_entries
              |             |             |    |
              |             |             v    v
              |             |      [Sessions] roaming_sessions ----> [Usage] raw_accounting_observations
              |             |             |                                         |
              |             +-------------+-----------------------------------------+--> accepted_usage_records
              |                                                                               |
              +--> [Finance] tariff_versions <------------------------------------------------+
              |                   |                                                           |
              |                   v                                                           v
              +--> partner_entitlements ----> journal_entries (balanced) <---- [Sales] sales_orders / promotional_budgets
              |                                      |
              v                                      v
[Settlement] monthly_statements (4-state) ----> journal_lines (SUM debit == SUM credit)
              |           |
              |           +--> settlement_payments + payment_allocations (3-state independent)
              v
[Archive]    statement_archives (immutable SHA-256) <---- statement_adjustments (linked, never mutates archive)
[System]     system_settings | audit_logs | outbox_events | anomaly_flags | payout_holds | maintenance_audit_refs
```

---

## 3. Domain-by-Domain Table Specifications (Steps 05.1–05.7)

### Domain 1: Identity & Access Control
- `users`: `id`, `uuid`, `name`, `email (UNIQUE, nullable)`, `phone (nullable)`, `password_hash`, `status`, `mfa_enabled`, `mfa_secret_encrypted`, `created_at_utc`, `updated_at_utc`.
- `roles`, `permissions`, `role_permission`, `role_user`: Implements the 8-role RBAC matrix (`docs/SECURITY.md`).
- `tenant_memberships`: `id`, `user_id`, `partner_id (nullable)`, `agent_id (nullable)`, `role_id`, `status`.
- `voucher_customer_links`: `id`, `voucher_id (UNIQUE)`, `customer_user_id (FK -> users.id)`, `linked_at_utc`. **Strictly optional** (`A13`): direct guest vouchers have **zero** row here and never require a fabricated user.

### Domain 2: Partners & Domain 3: Networks / Routers
- `partners`: `id`, `uuid`, `legal_name`, `display_name_ar`, `display_name_en`, `status`, `default_currency CHAR(3)`, `created_at_utc`.
- `networks`: `id`, `partner_id (FK)`, `name`, `coexistence_mode` (`LOCAL_HOTSPOT_USERS`, `LOCAL_USER_MANAGER`, `LOCAL_FREERADIUS`, `HYBRID`), `radius_realm_prefix`, `status`.
- `routers`: `id`, `partner_id (FK)`, `network_id (FK)`, `nas_identifier (UNIQUE)`, `nas_vpn_ip (UNIQUE)`, `routeros_generation` (`V6`, `V7`), `vpn_transport_type` (`WIREGUARD`, `IPSEC_IKEV2`, `L2TP_IPSEC`), `radius_secret_encrypted`, `coa_port SMALLINT UNSIGNED DEFAULT 3799`, `status`.
- `vpn_tunnels`: `id`, `router_id (UNIQUE FK)`, `public_key`, `tunnel_subnet_ip`, `handshake_last_seen_utc`, `status`.

### Domain 4: Products (Versioned Packages & Vouchers)
- `packages`: `id`, `code (UNIQUE)`, `name_ar`, `name_en`, `status`.
- `package_versions`: `id`, `package_id (FK)`, `version_number INT UNSIGNED`, `data_limit_bytes BIGINT UNSIGNED NULL`, `time_limit_seconds INT UNSIGNED NULL`, `validity_duration_seconds INT UNSIGNED NOT NULL`, `rate_limit_up_kbps INT UNSIGNED`, `rate_limit_down_kbps INT UNSIGNED`, `credential_mode` (`CODE_ONLY`, `EQUAL_CREDENTIALS`, `DISTINCT_CREDENTIALS`), `list_price DECIMAL(18,4)`, `currency_code CHAR(3)`, `is_open_plan BOOLEAN DEFAULT FALSE`, `effective_from_utc`, `effective_to_utc NULL`, `UNIQUE(package_id, version_number)`.
- `voucher_batches`: `id`, `package_version_id (FK)`, `funding_type` (`COMMERCIAL_PREPAID`, `PROMO_PLATFORM`, `PROMO_PARTNER`), `promotional_budget_id (FK NULL)`, `quantity INT UNSIGNED`, `created_by_user_id`, `created_at_utc`.
- `vouchers`: `id`, `uuid`, `batch_id (FK)`, `package_version_id (FK)`, `code_lookup_hash CHAR(64) UNIQUE`, `username_display`, `secret_verifier`, `credential_mode`, `status` (`DRAFT`, `GENERATED`, `SOLD`, `ACTIVE`, `EXHAUSTED`, `EXPIRED`, `SUSPENDED`, `REVOKED`, `REFUNDED`), `sold_at_utc NULL`, `activated_at_utc NULL`, `expires_at_utc NULL`, `INDEX(status, expires_at_utc)`.
  - **Immutable First-Use Guard (`A18`):** Application service + DB trigger/check prevents updating `activated_at_utc` once non-null.

### Domain 5: Sales, Agents & Promotional Funding
- `agents`: `id`, `user_id (FK)`, `partner_id (FK NULL)`, `display_name`, `status`, `credit_limit DECIMAL(18,4) NULL`, `currency_code CHAR(3)`.
- `promotional_budgets`: `id`, `sponsor_type` (`PLATFORM`, `PARTNER`), `sponsor_partner_id (FK NULL)`, `name`, `total_budget_amount DECIMAL(18,4)`, `reserved_amount DECIMAL(18,4)`, `consumed_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `max_exposure_cap DECIMAL(18,4)`, `status`, `CHECK(reserved_amount + consumed_amount <= total_budget_amount)`.
- `sales_orders` & `sale_items`: `id`, `idempotency_key (UNIQUE)`, `agent_id (FK NULL)`, `voucher_id (UNIQUE FK)`, `gross_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `commission_rule_version_id (FK NULL)`, `journal_entry_id (FK)`, `sold_at_utc`.
- `refund_requests`: `id`, `sale_item_id (FK)`, `voucher_id (FK)`, `status`, `reason_code`, `reversal_journal_entry_id (FK NULL)`, `approved_by_user_id (FK NULL)`.

### Domain 6: Quota & Domain 7: Sessions (Steps 05.4)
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
- `quota_ledger_entries`: Append-only audit of every `GRANT`, `RESERVE`, `CONSUME_DELTA`, `LOCK_UNCERTAIN`, `RELEASE`, `RECONCILE` byte/second movement.

### Domain 8: Usage Accounting (Step 05.5)
- `raw_accounting_observations`: `id`, `dedup_hash CHAR(64) UNIQUE` (hash of `router_id + acct_unique_session_id + status_type + input_octets_64 + output_octets_64 + session_time + event_timestamp`), `router_id`, `roaming_session_id (FK NULL)`, `status_type`, `input_octets_64 BIGINT UNSIGNED`, `output_octets_64 BIGINT UNSIGNED`, `session_time_seconds INT UNSIGNED`, `raw_payload_json`, `received_at_utc`.
- `accepted_usage_records`: `id`, `idempotency_key (UNIQUE)`, `raw_observation_id (UNIQUE FK)`, `roaming_session_id (FK)`, `voucher_id (FK)`, `partner_id (FK)`, `network_id (FK)`, `router_id (FK)`, `delta_bytes BIGINT UNSIGNED NOT NULL`, `delta_seconds INT UNSIGNED NOT NULL`, `tariff_version_id (FK)`, `accounting_period_id (FK)`, `observed_at_utc`, `entitlement_id (FK NULL)`, `INDEX(partner_id, accounting_period_id)`.

### Domain 9: Finance, Domain 10: Settlement & Domain 11: Archives (Step 05.6)
- `tariff_versions`: `id`, `partner_id (FK NULL)`, `package_id (FK NULL)`, `version_number`, `rate_per_gb DECIMAL(18,4)`, `currency_code CHAR(3)`, `effective_from_utc`, `effective_to_utc NULL`, `approved_by_user_id`, `UNIQUE(partner_id, package_id, version_number)`.
- `commission_rule_versions`: `id`, `scope_type` (`PLATFORM_FEE`, `AGENT_COMMISSION`), `agent_id (FK NULL)`, `rate_percent DECIMAL(7,4)`, `fixed_amount DECIMAL(18,4) DEFAULT 0`, `currency_code CHAR(3)`, `effective_from_utc`, `effective_to_utc NULL`.
- `ledger_accounts`: `id`, `code (UNIQUE)`, `account_type` (`ASSET`, `LIABILITY`, `EQUITY`, `REVENUE`, `EXPENSE`), `owner_type` (`PLATFORM`, `PARTNER`, `AGENT`), `owner_id BIGINT UNSIGNED NULL`, `currency_code CHAR(3)`.
- `journal_entries`: `id`, `entry_uuid (UNIQUE)`, `idempotency_key (UNIQUE)`, `event_type`, `reference_type`, `reference_id`, `accounting_period_id (FK)`, `currency_code CHAR(3)`, `description`, `reverses_journal_entry_id (FK NULL)`, `posted_at_utc`, `created_by_user_id NULL`.
- `journal_lines`: `id`, `journal_entry_id (FK)`, `ledger_account_id (FK)`, `debit_amount DECIMAL(18,4) DEFAULT 0`, `credit_amount DECIMAL(18,4) DEFAULT 0`, `CHECK((debit_amount > 0 AND credit_amount = 0) OR (credit_amount > 0 AND debit_amount = 0))`.
- `partner_entitlements`: `id`, `idempotency_key (UNIQUE)`, `partner_id (FK)`, `accepted_usage_id (UNIQUE FK)`, `tariff_version_id (FK)`, `accounting_period_id (FK)`, `billable_bytes BIGINT UNSIGNED`, `gross_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `journal_entry_id (FK)`, `status` (`CONFIRMED`, `ADJUSTED`).
- `accounting_periods`: `id`, `period_code CHAR(7) UNIQUE` (e.g. `2026-12`), `timezone VARCHAR(64)` (`Asia/Aden`), `period_start_utc DATETIME(6)`, `period_end_utc DATETIME(6)`, `status` (`OPEN`, `CLOSED`).
- `monthly_statements`: `id`, `statement_uuid (UNIQUE)`, `partner_id (FK)`, `accounting_period_id (FK)`, `lifecycle_status` (`OPEN`, `UNDER_REVIEW`, `RECONCILED`, `ARCHIVED`), `payment_status` (`UNPAID`, `PARTIAL`, `PAID`), `total_confirmed_bytes BIGINT UNSIGNED`, `gross_entitlement_amount DECIMAL(18,4)`, `adjustments_amount DECIMAL(18,4)`, `holds_amount DECIMAL(18,4)`, `net_payable_amount DECIMAL(18,4)`, `paid_amount DECIMAL(18,4) DEFAULT 0`, `currency_code CHAR(3)`, `reconciled_by_user_id NULL`, `archived_at_utc NULL`, `UNIQUE(partner_id, accounting_period_id)`.
- `settlement_payments` & `payment_allocations`: Independent payment tracking (`A36`) with `idempotency_key (UNIQUE)`, `payment_reference`, `amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `journal_entry_id (FK)`, `paid_at_utc`.
- `statement_archives`: `id`, `monthly_statement_id (UNIQUE FK)`, `snapshot_json LONGTEXT`, `snapshot_sha256 CHAR(64)`, `archived_by_user_id`, `archived_at_utc`. (Append-only; never updated.)
- `statement_adjustments`: `id`, `origin_statement_id (FK)`, `target_open_period_id (FK)`, `reason_code`, `delta_amount DECIMAL(18,4)`, `currency_code CHAR(3)`, `journal_entry_id (FK)`, `created_by_user_id`, `created_at_utc`.

### Domain 12: System, Outbox, Fraud Review & FreeRADIUS Boundary (Step 05.7)
- `system_settings`: `key (PK)`, `value_json`, `updated_by_user_id`, `updated_at_utc`.
- `audit_logs`: Append-only (`id`, `correlation_id`, `actor_user_id NULL`, `actor_role`, `partner_id NULL`, `action`, `target_type`, `target_id`, `reason_code NULL`, `before_redacted_json`, `after_redacted_json`, `ip_address`, `created_at_utc`).
- `outbox_events`: `id`, `event_uuid (UNIQUE)`, `event_type`, `idempotency_key (UNIQUE)`, `payload_json`, `status` (`PENDING`, `PROCESSING`, `COMPLETED`, `FAILED`), `attempts TINYINT UNSIGNED`, `available_at_utc`, `processed_at_utc NULL`.
- `anomaly_flags` & `payout_holds`: `id`, `partner_id (FK)`, `monthly_statement_id (FK NULL)`, `reason_code`, `explanation_text`, `held_amount DECIMAL(18,4)`, `status` (`ACTIVE`, `RELEASED`, `CONFIRMED_FRAUD`), `reviewed_by_user_id NULL`.
- `notifications`, `export_jobs`, `maintenance_audit_refs`.
- **FreeRADIUS SQL Boundary:** Because FreeRADIUS integrates via `rlm_rest` (`ADR-004`), standard FreeRADIUS SQL tables (`radcheck`, `radreply`, `radacct`) are **not** used as authoritative application stores. If FreeRADIUS SQL diagnostics are enabled later, they live in an isolated non-authoritative schema (`freeradius_diag`) with zero foreign keys into `wifi_roam`.

#### Data Retention Dictionary (Step 05.7)
| Data Class | Representative Tables | Retention Policy | Deletion / Purge Rule |
| :--- | :--- | :--- | :--- |
| **Financial Ledger & Statements** | `journal_entries`, `journal_lines`, `partner_entitlements`, `monthly_statements`, `settlement_payments`, `statement_archives`, `statement_adjustments` | Permanent / statutory archive (minimum 7 years or owner-approved policy) | **Never deleted or modified**; corrections use linked reversals/adjustments (`A28`, `A34`) |
| **Security & Operations Audit** | `audit_logs`, `maintenance_audit_refs`, `payout_holds` | Append-only long-term retention (minimum 3–7 years) | **Never modified**; archival/pruning requires explicit owner approval & backup checksum |
| **Accepted Usage & Quotas** | `accepted_usage_records`, `voucher_quotas`, `quota_ledger_entries`, `roaming_sessions` | Retained alongside linked financial periods & statements | Protected by `ON DELETE RESTRICT` while referenced by entitlements/statements |
| **Raw Telemetry & Outbox** | `raw_accounting_observations`, `outbox_events` (`COMPLETED`), `export_jobs` | Configurable operational retention window (requires owner approval before pruning) | Only `COMPLETED`/reconciled operational rows may be archived off-table after verified backup |

---

## 4. Phase 03 Invariant Validation Matrix (Step 05.9)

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
| **Independent 3-State Payment Status (`A36`)** | Separate `monthly_statements.payment_status` + `settlement_payments` / `payment_allocations` | Yes |
| **Explainable Fraud/Payout Holds (`A37`)** | `anomaly_flags` + `payout_holds` requiring non-null `reason_code` & `explanation_text` | Yes |
