# Wi-Fi Roam (تجوال واي فاي) — Software Architecture Design

**Phase:** 04 — Software Architecture Design (Steps 04.1–04.9)  
**Version:** 1.5.0  
**Date:** 2026-12-23  
**Governance Precedence:** `OD-20261221-STOCK-FUNDING` & `OD-20261221-RELEASE-ACCESS` > `OD-20261220` (`ADR-008`–`ADR-013`) & `OD-20261220-HOTSPOT` (`ADR-014`) > `v2.3` Baseline  
**Related Docs:** [`docs/MODULES.md`](MODULES.md), [`docs/RADIUS.md`](RADIUS.md), [`docs/MIKROTIK.md`](MIKROTIK.md), [`docs/API.md`](API.md), [`docs/SECURITY.md`](SECURITY.md), [`docs/BACKUP_AND_RECOVERY.md`](BACKUP_AND_RECOVERY.md), [`docs/LOGIN_PAGE_MANAGEMENT_SPEC.txt`](LOGIN_PAGE_MANAGEMENT_SPEC.txt)

---

## 1. Architectural Style: Modular Monolith (Step 04.1 | `A03`, `A42`, `LP-01`–`LP-07`, `Q23`–`Q29`)

Wi-Fi Roam is architected as a **single Laravel 12 Modular Monolith** backed by **MariaDB 10.11 (InnoDB)** and one **Vue.js 3 + TypeScript + Tailwind CSS** SPA, integrated with an external standalone **FreeRADIUS 3.2.x** daemon over a private loopback/internal HTTP interface (`rlm_rest`).

**Rationale & Boundary Policy:**
- **ACID Integrity Across Domains:** Quota reservations (`A21`), immutable first-use activation (`A18`), and balanced double-entry ledger postings (`A27`, `A28`) require atomic single-database transactions without distributed two-phase commit fragility.
- **Single-VPS Operational Baseline (`A46`):** Deployable cleanly on a single Linux VPS with Nginx, PHP-FPM, MariaDB, FreeRADIUS, WireGuard/VPN, and supervised queue workers, while preserving strict internal module boundaries (`backend/app/Modules/<ModuleName>`) for future measured horizontal scaling.
- **No Unapproved Microservices or Extra Databases:** Identity, finance, quota, portals, **Login Page Management**, and **Backup & Recovery** share one modular Laravel codebase and one authoritative MariaDB schema via explicit internal service contracts (`docs/MODULES.md`).

### 1.1 Login Page Management & Backup & Recovery Inside the Modular Monolith (v1.4 Staged Consistency)
- **Login Page Management (`LP-01`–`LP-07`, `ADR-014`)**:
  - Lives inside the existing **`Routers`** module as a **single application/domain service** (`LoginPageManagementService` + `SafeHotspotPatchEngine`) using the shared **Network Connector** (`RouterOsConnectorService`) transport over approved VPN and exposed through the existing Admin SPA (`Networks → Login Page Management` 3 tabs + `Router Details → Login Page` tab). **No second router manager or separate portal.**
  - Maintains immutable encrypted pre-change router-file baselines independently of Phase 24 full database backups (`LP-03`), tracks **desired vs. verified observed** router/profile versions (`LP-04`), and fails closed on unconsented or unsupported RouterOS templates/transports (`LP-07`).
- **Backup & Recovery (`Q23`–`Q29`, `ADR-013`)**:
  - Lives inside the existing **`Operations`** module (`BackupAndRecoveryService` + `RecoveryReconciliationService`) with Laravel Scheduler/Queue orchestration, a local encrypted AES-256-CBC snapshot store, independently protected recovery key references (stored outside VPS & GitHub), MariaDB binary-log shipping (`<= 15m`), and a pluggable **Google Drive OAuth 2.0 (`drive.file`) storage adapter**.
  - **Baseline vs. Snapshot Separation**: Router original-page baselines and incremental MariaDB binlogs are protected separately and are **never rotated against the 20-copy full database snapshot cap**.
  - **Staged UI/API Contract**: Exposes validated role-restricted UI/API controls (Phase 21) with explicit fail-closed disabled states until full runner/provider execution and isolated restore proof complete (Phase 24). No production access is assumed during local architecture/software design.

### 1.2 Physical Implementation Mapping, Shared-Service Reuse & Release Boundary (`OD-20261221`, `OD-20261225`, `v3.0 Ch. 02, 31–32, 38, 44–49`)
- **27 Logical Domains -> 19 Physical `backend/app/Modules/*` Directories:** The 27 logical domain modules in `docs/MODULES.md` are consolidated into **19 physical Laravel module directories** (`AccessControl`, `Audit`, `Billing`, `Core`, `Exports`, `Finance`, `Identity`, `Notifications`, `Operations`, `Packages`, `Partners`, `RadiusGateway`, `Roaming`, `Routers`, `Sales`, `Settings`, `Settlement`, `UsageAccounting`, `Vouchers`) to eliminate circular wiring while preserving strict write-ownership boundaries.
- **Zero Duplicate Core Services (`A03`, `v3.0 Ch. 02, 31–32, 38, 44–49`):** Finance (`DoubleEntryLedgerService`, `FundedIssuanceService`), Quota & Roaming (`QuotaRoamingEngine`, `SafeHandoverService`), Identity/RBAC (`TotpMfaService`, `AccessControl`), Network/Hotspot (`RouterOsConnectorService`, `LoginPageManagementService`), Monitoring/Projections (`ServiceHealthService`, `AuthoritativeReportService`, `PartnerStatementProjectionService`, `DiscoveryAndAnomalyVisibilityService`), and Backup (`BackupAndRecoveryService`, `GoogleDriveOAuthAdapter`) are shared single-authority services across all screens and APIs—never duplicated as parallel ledger, router, or incident services.
- **Release Access Boundary (`OD-20261221-RELEASE-ACCESS`, `OD-20261221-STOCK-FUNDING`, `OD-20261225-CUSTOMER-ACCESS`):** Agent sales/registration/allocation/commission writes remain disabled. Customer registration and the existing self-service portal are enabled under OD-20261225, including internal-wallet card purchases and recharge requests for review; recharge is not proof of payment or automatic credit. External payment capture/gateways, external checkout, customer refunds, unused-balance refunds and breakage revenue remain prohibited. Preserve authorized stock-funding controls, zero `sales_orders`/`sold_at`/agent side effects for funded issuance, read-only tenant-scoped Partner visibility, and independent Guest voucher status/router AAA.

---

## 2. High-Level System Topology & Four Layers (Step 04.2 | `A03`)

```text
+-----------------------------------------------------------------------+
|  Single Role-Scoped Web SPA (Admin, Networks/Login Pages, Backup,     |
|  Partner [RO], Guest, approved Customer portal; Agent gated FALSE    |
|  per OD-20261221 — Vue 3 + TS + Tailwind RTL/LTR, Western 0-9)        |
+-----------------------------------+-----------------------------------+
                                    | HTTPS (TLS 1.3)
                                    v
+-----------------------------------------------------------------------+
|  Nginx Reverse Proxy (TLS termination, rate limits, security headers) |
+-----------------------------------+-----------------------------------+
                                    | FastCGI / HTTP
                                    v
+-----------------------------------------------------------------------+
|  Application Layer (Laravel REST API /api/v1 & Internal RADIUS API)   |
|  Auth, TOTP MFA, RBAC, Tenant Guard, Validation, Use-Case Services    |
+-----------------------------------+-----------------------------------+
                                    | DTOs & Domain Service Contracts
                                    v
+-----------------------------------------------------------------------+
|  Domain Layer (27 Wi-Fi Roam Modules — Strict Ownership Boundaries)   |
|  Identity | Partners | Networks | Routers (+Login Pages) | Packages   |
|  Vouchers | Quota | Roaming | Sessions | Accounting | Billing         |
|  Ledger | Settlement | Archives | FraudReview | Operations (+Backup)  |
+-----------------------------------+-----------------------------------+
                                    | Repositories, Adapters & Outbox
                                    v
+-----------------------------------------------------------------------+
|  Infrastructure Layer                                                 |
|  MariaDB 10.11 (Authoritative) | Valkey 8.0 (Optional Queue/Cache)    |
|  FreeRADIUS 3.2.x rlm_rest + CoA | WireGuard (v7) & IKEv2 VPN (v6)    |
|  Encrypted Local Store + Google Drive OAuth 2.0 Adapter + Indep. Key  |
+-----------------------------------+-----------------------------------+
                                    | Encrypted Control Plane Only
                                    v
+-----------------------------------------------------------------------+
|  Independent Partner MikroTik HotSpot Networks (RouterOS v6 & v7)     |
|  (Original Local Page, Local Vouchers, User Manager / RADIUS intact)  |
+-----------------------------------+-----------------------------------+
                                    | 100% Local Internet Egress (A04)
                                    v
                              Local ISP / WAN
```

### Layer Rules
1. **Presentation Layer:** Vue.js 3, TypeScript, Tailwind CSS. Arabic (`ar`, RTL, Western digits `0–9`) default with English (`en`, LTR) support. **Zero business logic, quota math, monetary calculations, or UI-only authorization in Vue** (all role/tenant/gate checks are enforced server-side).
2. **Application Layer:** Thin HTTP controllers, FormRequests, Policies, and Use-Case Orchestrators. Enforces Sanctum auth, TOTP MFA, RBAC, tenant scoping, and idempotency keys—no scattered ad-hoc SQL or quota/ledger math in controllers.
3. **Domain Layer:** Encapsulates all business invariants (`A01`–`A46`, `ADR-008`–`ADR-014`). Modules communicate exclusively via explicit PHP Service Contracts / DTOs and transactional outbox events—**never** by directly mutating another module's database tables.
4. **Infrastructure Layer:** Eloquent/QueryBuilder repositories, MariaDB transactions, FreeRADIUS REST/CoA adapters, VPN tunnel adapters, Network Connector adapters, Valkey/DB queue workers, structured redacted logging, and encrypted local + Google Drive backup storage.

### Concrete End-to-End Layer Flows (Step 04.2)

1. **UI-to-DB Flow (Example: Admin Tariff Version Update or Authorized Stock Funding Attestation per `OD-20261221-STOCK-FUNDING`):**
   - **Presentation (`Vue 3 / TS`):** Submits validated form payload over HTTPS with bearer token and client-generated `Idempotency-Key`; performs zero quota or monetary calculation.
   - **Application (`Laravel API`):** Authenticates actor via Sanctum + MFA where required, enforces server-side RBAC policy and `partner_id` tenant guard, validates DTO via `FormRequest`, and invokes the owning domain service.
   - **Domain (`Tariffs` / `Vouchers` / `Finance (Ledger)`):** Executes business invariants (`ADR-009`–`ADR-012`, `OD-20261221-STOCK-FUNDING`: pristine batch funding attestation with zero `sales_orders`/`sold_at`/agent side effects), computes exact `DECIMAL(18,4)` balanced double-entry postings, and appends an outbox event.
   - **Infrastructure (`MariaDB`):** Commits versioned rows, balanced journal lines, redacted audit log, and `outbox_events` atomically in one InnoDB transaction.

2. **Router Request Flow (Example: Roaming HotSpot Login & Quota Grant):**
   - **Edge NAS (`MikroTik RouterOS v6/v7`):** Serves router-local unified login page (`LP-02`) and forwards `Access-Request` over the encrypted WireGuard/IKEv2 VPN tunnel to FreeRADIUS.
   - **Infrastructure (`FreeRADIUS 3.2.x + rlm_rest`):** Validates NAS shared secret and `Message-Authenticator` (`A38`), then calls Laravel internal loopback endpoint `/internal/radius/authorize`.
   - **Application (`RadiusGateway` Controller):** Verifies internal bearer token, normalizes NAS/voucher attributes, and delegates to AAA domain services.
   - **Domain (`Vouchers` / `Quota` / `Roaming` / `Sessions`):** Locks `voucher_quotas` (`SELECT ... FOR UPDATE`), enforces global single-session invariant (`A21`), computes `safely_available_bytes` / `safely_available_seconds` (`A23`), sets immutable `activated_at_utc` once (`A18`), and returns MikroTik reply limits (`Mikrotik-Total-Limit`, `Session-Timeout`, `Mikrotik-Rate-Limit`, `Acct-Interim-Interval = 300`, signed `Class`).

---

## 3. Data Ownership, Single Source of Truth & External Storage Lifecycle (Step 04.3 | `LP-01`–`LP-07`, `Q23`–`Q29`)

### 3.1 Store & Runtime Authority Matrix

| Store / Component | Role | Authoritative For | Explicitly NOT Authoritative For |
| :--- | :--- | :--- | :--- |
| **MariaDB 10.11 (InnoDB)** | Primary RDBMS | Vouchers, balances, quota reservations, sessions, accepted usage, tariffs, double-entry journals, statements, archives, audit logs; **Login Page** drafts/releases/targets/consents/desired-vs-observed deployments/jobs/baseline refs; **Backup** policies/providers/jobs/snapshot catalog/binlog checkpoints/non-secret key refs/verified quota & status observations | Raw encrypted archive blobs, plaintext recovery keys, ephemeral UI cache |
| **FreeRADIUS 3.2.x** | Standalone Network AAA Daemon | RADIUS packet framing, PAP/CHAP/MS-CHAPv2 verification, NAS shared secrets, CoA/Disconnect transport | Quota grants, balance math, voucher activation, billing, settlements |
| **Valkey 8.0 / Redis-Compatible (Optional)** | Queue Broker & Non-Authoritative Cache | Background job queues, HTTP rate-limit counters, short-lived read-only UI caches | Quota locks, active session uniqueness, monetary balances |
| **Protected Local & Google Drive OAuth Storage** | Encrypted Artifact Storage | Encrypted AES-256-CBC full DB snapshots (cap 20), off-server MariaDB binlogs (`<= 15m`), encrypted immutable router original-page baselines | Mutable database records, billing/usage truth, public/unauthenticated links |
| **Independent Recovery Key Vault (Owner-Held)** | Offline / Off-Host Key Custody | Decryption key material stored strictly outside primary VPS and GitHub | Operational runtime tables or public repository files |
| **MikroTik RouterOS v6/v7** | Edge NAS Enforcement | Local HotSpot enforcement of granted byte/time/speed limits, local Internet egress (`A04`), independent local vouchers (`A07`), router-local unified login assets (`LP-02`) | Central roaming quota, cross-partner accounting, or financial balances |

### 3.2 Ownership & Lifecycle Invariants (`v1.4` Step 04.3)
- **Quota/Accounting/Ledger Sovereignty**: Cache, FreeRADIUS tables, or Login Page actions can **never** independently grant quota, duplicate accounting, or create implicit payments/financial movements.
- **Desired vs. Observed Page State**: MariaDB stores `desired_release_id` separately from `observed_release_id` / `observed_state`, updated only from verified Connector observations.
- **Verified Backup Telemetry**: Provider quota (`used`/`available`) and last-verified local vs. external backup timestamps are populated **strictly from verified observations** (displaying `unknown` when unavailable—never defaults or invented figures).

```text
[MariaDB Authoritative Metadata] ──(non-secret refs, SHA-256, desired/observed, verified status)──┐
                                                                                                 │
[Protected Local Encrypted Store] ──(AES-256-CBC + SHA-256)──► [Google Drive OAuth 2.0 Mirror]   │
  ├── Full DB Snapshots (6h, cap 20 verified; prune oldest ONLY after replacement verified)      │
  ├── Off-Server MariaDB Binlogs (<=15m continuous; tracked separately from 20-copy cap)         │
  └── Router Original-Page Baselines (immutable pre-change backups; independent of Phase 24 DB)  │
                                                                                                 │
[Owner-Held Independent Recovery Key] (Strictly outside primary VPS & GitHub) ◄──────────────────┘
```

### 3.3 Service Data Ownership, Read Projections & Independent Financial Verification (`v3.0 Ch. 28, 35–38, 44–47` | `v4.0 Ch. 51, 58`)

| Domain Data Class | Single Authoritative Owner (Write) | Read-Only Projection / Query Interface | Non-Writable / Anti-Duplication Rule |
| :--- | :--- | :--- | :--- |
| **Usage & Accounting Deltas** | `UsageAccounting` (`UsageAccountingEngine`) -> `raw_accounting_observations`, `accepted_usage_records` | `AccountingDiagnosticsService`, `AuthoritativeReportService` | Neither UI, cache, nor FreeRADIUS may synthesize or alter accepted usage bytes/seconds |
| **Partner Entitlements & Holds** | `Billing` (`UsageBillingService`, `BillingAnomalyHoldService`) -> `partner_entitlements`, `anomaly_flags`, `payout_holds` | `BillingQueryService`, `PartnerStatementProjectionService` | Entitlements derive strictly 1:1 from accepted serving-network usage; holds gate payout without altering historic usage |
| **Statements, Payments & Archives** | `Settlement` (`MonthlySettlementService`, `SettlementEngineService`, `StatementArchiveManagerService`) -> `monthly_statements`, `settlement_payments`, `payment_allocations`, `statement_archives` | `PartnerStatementProjectionService`, `StatementExportService` | Archived snapshots are immutable; post-archive corrections require linked `statement_adjustments` in a later period |
| **Versioned Revisions (Tariffs, Packages, Login Pages)** | `Billing` (`TariffManagerService`), `Packages` (`PackageManagerService`), `Routers` (`LoginPageManagementService`) | Read-only DTOs & `desired_release_id` vs `observed_release_id` views | Effective-dated append-only revisions; future versions never retroactively mutate historical ratings or baselines |
| **Incident & Anomaly Correlation** | `Billing` (`BillingAnomalyHoldService`) + `Operations` (`DiscoveryAndAnomalyVisibilityService`, `ServiceHealthService`) | Unified Admin/Ops read projections | Correlates router health, accounting gaps, and billing anomalies without spawning duplicate incident databases |
| **UI Totals & Dashboard KPIs** | None (computed strictly server-side from authoritative MariaDB tables) | `AuthoritativeReportService`, `OperationsMetricsService`, `LedgerQueryService` | **Zero client-authoritative totals**; Vue renders server-supplied `DECIMAL(18,4)` / 2-decimal `YER` values only |

- **Independent Read-Only Financial Verification (`v4.0 Ch. 51, 58`):**
  - **Owning Services & Interface (Forensically Verified):** `LedgerQueryService` is strictly read-only (`0` DB writes). `BillingReconciliationService` exposes read-only diagnostics while its sweep delegates postings to `UsageBillingService` and marks only `outbox_events` (`NEEDS_REVIEW`). `RecoveryReconciliationService` exposes read-only checks plus the explicit post-restore safety hold (`POST_RESTORE_RECONCILIATION_LOCK`: transitions `ACTIVE` sessions to `UNCERTAIN` and appends `LOCK_UNCERTAIN` to `quota_ledger_entries`, never mutating financial journals).
  - **Trust Boundary & Failure Contract:** Independent verification never holds write privileges to financial tables and never auto-adjusts discrepancies; any variance emits an immutable audit event and blocks settlement/recovery sign-off (`RECONCILIATION_MISMATCH` / `HOLD`) until resolved via an authorized compensating journal entry. Schema, implementation, and live verification are handed off to Phases 05, 16, and 24–25.

---

## 4. Transactional Boundaries & Reliable Handoffs (Step 04.6)

### 4.1 Synchronous Path (Authorization & First-Use Lock)
- Triggered by FreeRADIUS `rlm_rest` `/internal/radius/authorize` (timeout budget `< 1500 ms`).
- Opens a MariaDB transaction:
  1. Validates NAS identity, tenant status, and voucher credentials (`A13`).
  2. Acquires `SELECT ... FOR UPDATE` on `voucher_quotas` row.
  3. Enforces global single-session invariant (`A21`); checks for active/uncertain sessions (`A22`).
  4. Computes `safely_available_bytes` and `safely_available_seconds` (`A23`).
  5. Reserves allowance, creates session record, sets `activated_at_utc` atomically if null (`A18`), and commits.
- **Zero DB Locks Across Network I/O (`v4.0 Ch. 50`):** MariaDB transactions are **never held open across network calls** (CoA UDP, RouterOS Connector SSH/API, or Google Drive HTTPS). If a prior active session exists on another NAS, TX 1 commits/releases before issuing the bounded CoA `Disconnect-Request`; TX 2 then re-locks and either finalizes the handover or transitions the prior session to `UNCERTAIN` with `recovery_grant_hold` (fail-closed for new grants per `A22`).

### 4.2 Durable Asynchronous Path (Transactional Outbox, Retry & Deduplication)
- Every state change requiring downstream side effects (`usage.accepted.v1` -> `FinanceJournalPosting`, `statement.archived.v1` -> `ArchiveChecksumGeneration`, `login_page.job.dispatched.v1` -> `ConnectorWorker`, `backup.snapshot.verified.v1` -> `ExternalMirrorWorker`) writes a row into `outbox_events` **inside the same MariaDB ACID transaction**.
- A supervised worker (`outbox:relay`) claims pending events using `SELECT ... FOR UPDATE SKIP LOCKED` and dispatches replay-safe handlers keyed by `idempotency_key`.
- **Retry & Dead-Letter Discipline:** Transient downstream failures increment `attempts` with bounded exponential backoff (`next_attempt_at_utc`); exhausted retries transition to `DEAD_LETTER` and emit an operations alert without losing the committed business record.
- **Structural Deduplication:** Duplicate delivery after a worker crash or network timeout is harmless because `accepted_usage_records`, `journal_entries`, `partner_entitlements`, and `outbox_events` enforce database-level `UNIQUE(idempotency_key)`.

### 4.3 Transaction, Delivery & Crash-Recovery Diagram (Step 04.6)

```text
[FreeRADIUS Acct Interim/Stop]
        |
        v
+-------------------------------------------------------------------+
| TX 1: UsageAccountingEngine::ingest() (Single MariaDB ACID TX)    |
|  1. Dedup raw observation -> insert raw_accounting_observations   |
|  2. Lock voucher_quotas & quota_reservations (FOR UPDATE)         |
|  3. Insert accepted_usage_records (UNIQUE idempotency_key)        |
|  4. Insert outbox_events (usage.accepted.v1, status=PENDING)      |
|  5. Commit atomically                                             |
+---------------------------------+---------------------------------+
                                  |
              [CRASH AFTER COMMIT BEFORE WORKER DISPATCH]
              -> accepted_usage_records & outbox_events(PENDING)
                 survive intact in MariaDB; ZERO lost movement.
                                  |
                                  v
+-------------------------------------------------------------------+
| TX 2: UsageBillingService::processPendingOutbox() (Worker Sweep)  |
|  1. Poll PENDING usage.accepted.v1 events                         |
|  2. Lock accepted_usage_records (FOR UPDATE)                      |
|  3. Check existing partner_entitlements(accepted_usage_id)        |
|     - If already posted (replay): mark outbox COMPLETED, return   |
|     - Else: post balanced journal_entries (UNIQUE idempotency_key)|
|             insert partner_entitlements, mark outbox COMPLETED    |
|  4. Commit atomically -> ZERO lost or duplicated financial rows   |
+-------------------------------------------------------------------+
```

### 4.4 Backup & Recovery Transactional & Crash-Safe Delivery Handoff (`OD-20261220` | `Q23`–`Q29`, `ADR-013`)

- **Atomic Snapshot Lifecycle & Zero Premature Deletion:**
  1. **Staging (`STAGING`):** `BackupAndRecoveryService` records metadata (`snapshot_name` containing local `Asia/Aden` weekday/date/time + unambiguous UTC timestamp/reference in Western digits `0–9`, non-secret `recovery_key_ref`, `local_state = PENDING`, `external_state = NOT_CONFIGURED | PENDING`) in MariaDB. Incomplete staging artifacts are **never** counted as retained verified snapshots.
  2. **Local Verification (`LOCAL_VERIFIED`):** Full MariaDB dump is automatically encrypted with **AES-256-CBC** (zero per-run password prompt; recovery key held independently by the owner outside the primary VPS and GitHub) and verified via SHA-256. Only **after** the replacement local snapshot reaches `LOCAL_VERIFIED` may an older local snapshot beyond the configured cap (`default 6h / 4 per day`, configurable `1..20`, hard cap `<= 20`) be pruned.
  3. **External Mirroring (`EXTERNAL_VERIFIED`):** An async worker mirrors the encrypted artifact to the linked **Google Drive OAuth 2.0 (`drive.file`)** free-quota destination (no paid storage without explicit owner approval). Only **after** remote upload + integrity verification succeed does `external_state` become `VERIFIED` and may the oldest remote snapshot above the cap be pruned.
  4. **Failure & Degraded States:** If OAuth authorization is missing/revoked, quota is full, or upload/verification fails, the system preserves all valid local copies, does **not** delete any older verified snapshot, surfaces `FAILED` / `DEGRADED` (and `unknown` quota rather than invented numbers), **never** marks a local-only backup as external success, and retries safely. Disconnecting or changing the Google Drive account revokes/invalidates authorization while protecting existing backups (no implicit deletion).
- **Separate Binlog & RPO/RTO Certification Boundary:** MariaDB binary logs are shipped continuously or every `<= 15 minutes` off-server with verified chain checkpoints and are **tracked separately from the 20-snapshot cap**. Targets **`RPO <= 15m`** and **`RTO <= 60m`** remain **uncertified** until a disposable representative restore and post-snapshot reconciliation drill proves them; no further commercial release proceeds without proof.

```text
[Scheduler (6h) / Admin Manual Trigger]
        |
        v
+-----------------------------------------------------------------------+
| TX B1: Create backup_snapshots (STAGING, Aden+UTC name, non-secret    |
|        key ref) + audit_logs + outbox(backup.snapshot.verified.v1)    |
+-----------------------------------+-----------------------------------+
                                    |
                                    v
+-----------------------------------------------------------------------+
| Local Encrypted Dump (AES-256-CBC) + SHA-256 Verify                   |
|  - On failure/crash: STAGING discarded; older verified local KEPT     |
|  - On verify: local_state=VERIFIED -> prune oldest local ONLY if >cap |
+-----------------------------------+-----------------------------------+
                                    |
                                    v
+-----------------------------------------------------------------------+
| Async Google Drive OAuth 2.0 (drive.file) Mirror + Remote Verify      |
|  - On OAuth revoked / quota full / network crash:                     |
|      external_state=FAILED/DEGRADED; local copy preserved;            |
|      older remote snapshot KEPT; safe idempotent retry                |
|  - On remote verify: external_state=VERIFIED -> prune oldest remote   |
|      ONLY after replacement verified (cap <= 20; binlogs separate)    |
+-----------------------------------------------------------------------+
```

### 4.5 Login Page Deployment Transactional Handoff (`LP-03`, `LP-04`, `ADR-014`)
- Creating a single-router or fleet Login Page operation (`add`/`update`/`move`/`hide`/`show`/`remove`/`restore`) commits desired state, per-target job rows (`state = PENDING`), partner-consent verification reference, and an outbox event atomically in MariaDB.
- Before mutating any consented router profile, the Connector worker verifies/captures an immutable encrypted pre-change baseline (`LP-03`); crashes mid-deploy leave the target in `FAILED` or `RECOVERY_REQUIRED` with `observed_version` updated strictly from actual Connector verification—never fabricating `VERIFIED`.

### 4.6 Deterministic Lock Order, Atomic Payment/Funding Allocation & Consistent Read Snapshots (`v3.0 Ch. 36–39, 46–47` | `v4.0 Ch. 50, 51, 58`)
- **Deterministic Lock Ordering (Deadlock Prevention):** Multi-row InnoDB transactions acquire `SELECT ... FOR UPDATE` locks strictly in canonical order: `voucher_batches` -> `vouchers` -> `voucher_quotas` -> `quota_reservations` -> `roaming_sessions` -> `accepted_usage_records` -> `monthly_statements` -> `journal_entries` -> `outbox_events` (ordered by ascending primary key within each table).
- **Atomic Journal & Payment/Stock-Funding Allocation (No Duplicate on Lost Response):** Authorized stock funding (`VoucherBatchFundingService` + `FundedIssuanceService`) and settlement payments (`MonthlySettlementService`: `settlement_payments` + `payment_allocations` + balanced `journal_entries`/`journal_lines` + `outbox_events`) commit atomically in a single MariaDB transaction keyed by `UNIQUE(idempotency_key)`. If the client loses the HTTP response after commit and retries with the same `Idempotency-Key`, the server returns the persisted committed result with **zero duplicate payment or journal posting**.
- **Consistent Read Snapshots & Independent Financial Verification (`v4.0 Ch. 51`):** Read-only reconciliation (`BillingReconciliationService`, `LedgerQueryService`, `RecoveryReconciliationService`) and backup dumps (`mysqldump --single-transaction`) operate on consistent InnoDB MVCC snapshots without holding write locks on live AAA/billing paths; any post-recovery or settlement mismatch raises `RECONCILIATION_MISMATCH` / `HOLD` rather than silently mutating ledger history.

---

## 5. Threat Model & Risk Register — Preventive, Detective & Recovery Controls (Step 04.9)

Critical risks below require verified controls **before the affected module or commercial launch** (zero unsupported capacity or security claims).

| Risk ID / STRIDE | Threat / Failure Vector | Preventive Control | Detective Control & Measurable Indicator | Recovery Control & Verification Gate |
| :--- | :--- | :--- | :--- | :--- |
| **R-01 (Spoofing / Tampering)** | Forged NAS impersonating partner router; spoofed or replayed `Accounting-Stop` inflating payouts | WireGuard (v7) / IPsec (v6) VPN tunnels; unique encrypted per-NAS RADIUS secrets; mandatory `Message-Authenticator` (`A40`); loopback-only `rlm_rest` with `X-Radius-Internal-Token`; cumulative delta dedup (`UNIQUE idempotency_key`) | `raw_accounting_observations` regression/duplicate counters; failed RADIUS auth/secret alert rate (`> 0` unknown NAS IP triggers immediate alert) | Automatic `FraudReview` payout hold (`A31`); append-only linked reversal (`A28`); verified in Phases `07.9`, `14`, `15` |
| **R-02 (Information Disclosure)** | Voucher credential disclosure, brute-force guessing, or secret leakage in logs/UI/repo | HMAC-SHA256 `code_lookup_hash`; strict credential-mode validation (no empty passwords, `A13`); Nginx & RADIUS rate limits; `SecretRedactor` log filter (`A42`); zero secrets in Git | Rate-limit `429` spike metric; secret-scanner CI check (`0` findings); redacted audit log verification | Instant voucher/batch suspension or access-only cancellation (`ADR-011`) + secret rotation; verified in Phases `09`, `11`, `23` |
| **R-03 (Elevation / IDOR)** | Cross-tenant IDOR on exports, archives, or partner views; partner mutation of routers/pages/backups; arbitrary CLI/shell injection | Server-side `TenantScope` guard (never trust client `partner_id`, `A41`); strictly read-only partner roles; mandatory privileged TOTP MFA; typed Connector/Backup contracts with zero arbitrary CLI/shell/Docker APIs | `403 FORBIDDEN_CROSS_TENANT` / `403 MFA_REQUIRED` audit alerts; negative cross-tenant PHPUnit suite (`100%` pass) | Revoke session token / role membership; immutable `audit_logs` forensic trail; verified in Phases `09`, `10`, `22`, `23` |
| **R-04 (Availability / Outage)** | Central VPS, MariaDB, Queue worker, or VPN tunnel outage | Single-VPS hardened baseline (`A46`); fail-closed unified auth (`A09`); local Internet egress (`A04`) & independent local partner vouchers (`A06`/`A07`); transactional `outbox_events` (`FOR UPDATE SKIP LOCKED`) | `/api/v1/health/{live,ready}` probes; `outbox_events` backlog lag (`alert > 60s`); VPN/heartbeat loss timer | Active sessions stay bounded locally on MikroTik; worker restart replays outbox idempotently with zero lost/duplicate finance rows; verified in Phases `14`, `24` |
| **R-05 (Tampering / Integrity)** | Release updater/migration failure or conflict with immutable archived monthly statements | Pre-update verified MariaDB backup + SHA-256 (`infra/scripts/backup-mariadb.sh`); `maintenance_audit_refs`; immutable `statement_archives` (`A34`) | Archive SHA-256 verification endpoint (`/admin/archives/{id}/verify`); post-migration schema & trial-balance check (`debits == credits`) | Scoped updater rollback (`/admin/system/updates/rollback`); post-archive fixes strictly via linked `statement_adjustments` (`A34`); verified in Phases `19`, `25` |
| **R-06 (Supply Chain / External Storage)** | Google Drive OAuth token/CSRF theft, free-quota exhaustion, premature backup deletion, or unconsented HotSpot page overwrite/drift | Narrow `drive.file` OAuth scope; single-use CSRF `state`; encrypted tokens at rest; off-VPS/off-GitHub owner recovery key; verify-before-prune (`<= 20` snapshots, `Q23`–`Q28`); explicit partner consent + immutable pre-change page baseline (`LP-03`) | Separate verified local vs. external backup timestamps; `FAILED`/`DEGRADED` status & `unknown` quota telemetry; Login Page `desired` vs. `observed` drift detection (`LP-04`) | Local verified snapshots preserved on external failure; 1-action Login Page `restore` to pre-change baseline; disposable restore & reconciliation drill before commercial release; verified in Phases `21`, `24`, `27–28` |
| **R-07 (False-Healthy / Stale State / Unqualified Release)** | False-healthy status probes, stale revision overwrites, slow-link partial commits, deferred-portal token replay, or uncertified release promotion (`v3.0 Ch. 32,39,44,47–49` \| `v4.0 Ch. 52,54,57`) | Readiness probes query authenticated live DB/RADIUS/queue state (never static `ok`); optimistic revision guards (`409 CONFLICT`); server-side `OD-20261221` gates default `FALSE` rejecting stale `agent`/`customer` tokens (`403`); least-privilege RBAC (`Ch. 57`) | Scoped diagnostics & incident triage (`Ch. 54`) surfacing `unknown`/`DEGRADED`/`DRIFT_DETECTED` honestly; outbox & binlog lag gauges | Controlled fault injection & disposable DR/reconciliation drills (`Ch. 52`, `RPO <= 15m`, `RTO <= 60m`) before launch; residual risks owned by **Platform Owner** (approvals/keys/tariffs) & **Security/Ops Maintainer** (patching/DR/monitoring) |

---

## 6. Operational Failure Scenarios, Scalability Approach & ADR Governance (Step 04.9)

### 6.1 Operational Failure Matrix
- **VPS / Central MariaDB Down:** New unified logins fail closed (`A09`); active sessions stay bounded by MikroTik local limits; local partner vouchers, local free credits, original local login pages, and local Internet egress continue uninterrupted (`A04`, `A06`, `LP-02`).
- **VPN Tunnel Drop to Partner A:** Partner A loses central roaming auth (fail-closed) while active sessions finish locally; upon VPN recovery, delayed accounting packets reconcile idempotently (`A23`).
- **Queue Worker Crash:** `outbox_events` accumulate safely in MariaDB with zero data loss; worker restart resumes processing idempotently (`UNIQUE idempotency_key`).
- **Google Drive OAuth Revocation / Free-Quota Exhaustion (`Q23`–`Q29`):** Local AES-256-CBC verified snapshots are preserved intact; no older verified snapshot is deleted; status surfaces `FAILED`/`DEGRADED` (and `unknown` quota if unavailable) without marking local-only backups as external success.
- **HotSpot Page Deploy Failure / Drift (`LP-03`, `LP-04`):** Target profile transitions to `FAILED` or `RECOVERY_REQUIRED` without fabricating `VERIFIED`; 1-action `restore` reverts to the verified immutable pre-change baseline while local partner vouchers remain unaffected.
- **Updater / Migration or Archive Conflict:** Release updates run only after verified MariaDB backup + SHA-256 checksum and maintenance-window audit ref (`maintenance_audit_refs`); archived statements (`statement_archives`) are immutable and post-archive corrections are recorded strictly as linked `statement_adjustments` (`A34`).

### 6.2 Scalability Approach & Measurable Triggers (`A38`)
- **No Unsupported Capacity Claims:** Exact concurrent-session and RPS ceilings are **never assumed or claimed** in architecture docs; actual capacity is measured via Phase 23 load testing on target hardware.
- **Stage 1 (v1 Single-VPS Baseline):** Nginx + PHP-FPM + Laravel + MariaDB 10.11 + FreeRADIUS 3.2.x + WireGuard + Supervisor on one hardened Linux VPS (4–8 vCPU, 8–16 GB RAM, NVMe SSD).
- **Stage 2 (Horizontal Growth Path & Measurable Triggers):** Separate MariaDB onto a dedicated primary/replica node, add **Valkey 8.0** (`BSD-3-Clause`, `ADR-008`) for non-authoritative queues/cache, and place stateless Laravel API + FreeRADIUS nodes behind an internal load balancer when sustained telemetry crosses explicit thresholds:
  - `/internal/radius/authorize` `p95` latency `> 300 ms` (or `p99 > 800 ms`) sustained for `> 15 min`
  - Sustained MariaDB CPU `> 70%` or InnoDB row-lock wait spike
  - `outbox_events` processing lag `> 60 s` or failed-job backlog growth
  - Requires **zero** domain architecture rewrite because authoritative state lives exclusively in MariaDB.

### 6.3 Architectural Decisions (ADRs) — Verification Points & Known Limitations
All 14 architectural decisions (`ADR-001`–`ADR-014`) are governed in [`docs/DECISIONS.md`](DECISIONS.md):
- **Core Stack & Licensing (`ADR-001`–`ADR-008`):** Laravel 12 Modular Monolith + MariaDB 10.11 + Vue 3 + Valkey 8.0 + standalone FreeRADIUS 3.2.x; Owner-Controlled Source-Available draft license (`LICENSE` / `NOTICE` pending final owner legal sign-off).
- **Commercial, Packages & Financial Rules (`ADR-009`–`ADR-012`, `OD-20261225-CUSTOMER-ACCESS`):** Commercial tariffs & commissions parameterized via admin DB (never hardcoded); customer card purchases use the internal wallet only, while external payment capture/checkout, customer refunds, and breakage revenue remain prohibited; `DATA_ONLY` & `DATA_AND_TIME` active while `TIME_ONLY` & `DATA_UNLIMITED` remain fail-closed pending commercial activation policy.
- **Backup & Recovery (`ADR-013`, `Q23`–`Q29`):** Target `RPO <= 15m` and `RTO <= 60m` remain **uncertified** until live Google Drive OAuth 2.0 qualification and a disposable representative restore/reconciliation drill prove them (Phase 24).
- **HotSpot Login Page Management (`ADR-014`, `LP-01`–`LP-07`):** Local-first page coexistence, immutable pre-change baselines, and RouterOS v6/v7 delivery remain **pending physical hardware & pilot qualification** in Phases 15 and 27–28.
- **Stock Funding & Release Access Boundaries (`OD-20261221-STOCK-FUNDING`, `OD-20261221-RELEASE-ACCESS`, `OD-20261225-CUSTOMER-ACCESS`):** Active scope includes Admin issuance/print, attested pristine-batch stock funding (zero `sales_orders`/`sold_at`/agent side effects), read-only tenant-scoped Partner visibility, independent Guest voucher auth/status, and approved Customer registration/self-service portal with internal-wallet purchases and recharge requests for review. Agent access and registration/allocation/sales/commission writes remain disabled; recharge requests never automatically credit wallets.
