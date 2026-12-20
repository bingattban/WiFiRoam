# Wi-Fi Roam (تجوال واي فاي) — Software Architecture Design

**Phase:** 04 — Software Architecture Design (Steps 04.1–04.9)  
**Version:** 1.0.0  
**Date:** 2026-12-19  
**Related Docs:** [`docs/MODULES.md`](MODULES.md), [`docs/RADIUS.md`](RADIUS.md), [`docs/MIKROTIK.md`](MIKROTIK.md), [`docs/API.md`](API.md), [`docs/SECURITY.md`](SECURITY.md)

---

## 1. Architectural Style: Modular Monolith (Step 04.1)

Wi-Fi Roam is architected as a **Laravel Modular Monolith** backed by **MariaDB (InnoDB)** and a **Vue.js 3 + TypeScript + Tailwind CSS** SPA, integrated with an external **FreeRADIUS 3.2.x** daemon over a private loopback/internal HTTP interface (`rlm_rest`).

**Rationale & Boundary Policy:**
- **ACID Integrity Across Domains:** Quota reservations (`A21`), immutable first-use activation (`A18`), and balanced double-entry ledger postings (`A28`) require atomic single-database transactions without distributed two-phase commit fragility.
- **Single-VPS Operational Baseline (`A38`):** Deployable cleanly on a single Linux VPS with Nginx, PHP-FPM, MariaDB, FreeRADIUS, WireGuard/VPN, and supervised queue workers, while preserving clean internal module boundaries (`app/Modules/<ModuleName>`) for future horizontal scaling.
- **No Unapproved Microservices or Extra Databases:** Finance, quota, identity, and portal interfaces share one modular Laravel codebase and one authoritative MariaDB schema via internal service contracts (`docs/MODULES.md`). Separate microservices or additional authoritative databases are prohibited without an approved ADR.

---

## 2. High-Level System Topology & Four Layers (Step 04.2)

```text
+-----------------------------------------------------------------------+
|  Admin / Partner / Agent / Customer / Guest Portal Interfaces         |
|  (Vue.js 3 + TypeScript + Tailwind CSS — Arabic RTL & English LTR)    |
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
|  Auth, RBAC, Tenant Guard, Request Validation, Use-Case Orchestration |
+-----------------------------------+-----------------------------------+
                                    | DTOs & Domain Commands
                                    v
+-----------------------------------------------------------------------+
|  Domain Layer (27 Wi-Fi Roam Modules — Strict Ownership Boundaries)   |
|  Identity | Partners | Networks | Packages | Vouchers | Quota         |
|  Roaming | Sessions | Accounting | Billing | Settlement | Archives    |
+-----------------------------------+-----------------------------------+
                                    | Repositories & Outbox
                                    v
+-----------------------------------------------------------------------+
|  Infrastructure Layer                                                 |
|  MariaDB (Authoritative) | Redis (Optional Queue/Cache) | Storage     |
|  FreeRADIUS rlm_rest + CoA Client | WireGuard & RouterOS v6 VPN       |
+-----------------------------------+-----------------------------------+
                                    | Encrypted Control Plane Only
                                    v
+-----------------------------------------------------------------------+
|  Independent Partner MikroTik Hotspot Networks (RouterOS v6 & v7)     |
|  (Local Hotspot Users / User Manager / Local FreeRADIUS preserved)    |
+-----------------------------------+-----------------------------------+
                                    | 100% Local Internet Egress (A04)
                                    v
                              Local ISP / WAN
```

### Layer Rules
1. **Presentation Layer:** Vue.js 3, TypeScript, Tailwind CSS. Arabic (`ar`, RTL, Western digits `0–9`) default with English (`en`, LTR) support. Zero business logic or authoritative quota/financial math in the browser.
2. **Application Layer:** Thin HTTP controllers, FormRequests, Policies, and Use-Case Orchestrators. Enforces authentication, RBAC, tenant scoping, and idempotency keys.
3. **Domain Layer:** Encapsulates all business invariants (`A01`–`A46`). Modules communicate exclusively via explicit PHP Service Contracts / DTOs and transactional outbox events — **never** by directly querying another module's database tables for writes.
4. **Infrastructure Layer:** Eloquent/QueryBuilder repositories, MariaDB transactions, FreeRADIUS REST/CoA adapters, VPN tunnel adapters, queue workers, structured logging, and encrypted backup/archive storage.

### Concrete End-to-End Layer Flows (Step 04.2)

1. **UI-to-DB Flow (Example: Partner/Agent Voucher Sale or Admin Tariff Update):**
   - **Presentation (`Vue 3 / TS`):** Submits validated form payload over HTTPS with bearer token and client-generated `Idempotency-Key`; performs zero quota or monetary calculation.
   - **Application (`Laravel API`):** Authenticates actor via Sanctum, enforces RBAC policy and server-side `partner_id` tenant guard, validates DTO via `FormRequest`, and invokes the owning domain service.
   - **Domain (`Sales` / `Vouchers` / `Ledger`):** Executes business invariants (`A11`–`A19`, `A28`), calculates immutable integer minor-unit amounts, and emits an outbox event.
   - **Infrastructure (`MariaDB`):** Commits state rows, balanced double-entry journal lines, audit log, and `outbox_events` atomically in one InnoDB transaction.

2. **Router Request Flow (Example: Roaming Hotspot Login & Quota Grant):**
   - **Edge NAS (`MikroTik RouterOS v6/v7`):** Forwards captive-portal `Access-Request` over the encrypted WireGuard/IPsec VPN tunnel to FreeRADIUS.
   - **Infrastructure (`FreeRADIUS 3.2.x + rlm_rest`):** Validates NAS shared secret and `Message-Authenticator` (`A40`), then calls Laravel internal loopback endpoint `/internal/radius/authorize`.
   - **Application (`RadiusGateway` Controller):** Verifies internal bearer token, normalizes NAS/voucher attributes, and delegates to the AAA domain services.
   - **Domain (`Vouchers` / `Quota` / `Roaming` / `Sessions`):** Locks `voucher_quotas` (`SELECT ... FOR UPDATE`), enforces single-session invariant (`A21`), computes `safely_available_bytes` / `safely_available_seconds` (`A23`), activates first use (`A18`), and returns exact MikroTik reply limits (`Mikrotik-Total-Limit`, `Session-Timeout`, `Mikrotik-Rate-Limit`, signed `Class`).

---

## 3. Data Ownership & Single Source of Truth (Step 04.3)

| Store / Component | Role | Authoritative For | Explicitly NOT Authoritative For |
| :--- | :--- | :--- | :--- |
| **MariaDB (InnoDB)** | Primary RDBMS | Vouchers, balances, quota reservations, sessions, accepted usage, tariffs, double-entry journals, statements, archives, audit logs | Ephemeral UI session cache |
| **FreeRADIUS 3.2.x** | Network AAA Daemon | RADIUS packet framing, PAP/CHAP/MS-CHAPv2 verification, NAS shared secrets, CoA/Disconnect transport | Quota math, voucher activation, billing, settlements |
| **Redis (Optional)** | Queue Broker & Non-Authoritative Cache | Job queues, HTTP rate-limit counters, short-lived read-only UI caches | Quota locks, active session uniqueness, financial balances |
| **MikroTik RouterOS** | Edge NAS Enforcement | Local hotspot enforcement of granted byte/time/speed limits, local Internet egress, independent local vouchers | Central roaming quota or cross-partner accounting |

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
- If a prior active session exists on another NAS, triggers synchronous bounded CoA `Disconnect-Request` (or rejects safely if prior NAS is unreachable, transitioning prior session to `UNCERTAIN` per `A22`).

### 4.2 Durable Asynchronous Path (Transactional Outbox)
- Every state change requiring downstream side effects (e.g., `UsageAccepted` -> `FinanceJournalPosting`, `StatementArchived` -> `ArchiveChecksumGeneration`, `FraudAnomalyDetected` -> `PayoutHoldCreation`) writes a row into `outbox_events` **inside the same DB transaction**.
- A supervised worker (`outbox:relay`) polls/processes uncommitted events with `FOR UPDATE SKIP LOCKED`, dispatching idempotent handlers keyed by `idempotency_key`.
- Duplicate delivery is structurally harmless because financial journal postings and accepted usage records enforce database-level `UNIQUE(idempotency_key)`.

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

---

## 5. Threat Model — STRIDE Summary (Step 04.9)

| Threat Category | Concrete Attack Vector | Mitigation |
| :--- | :--- | :--- |
| **Spoofing** | Rogue NAS impersonating a partner router; forged RADIUS packets | Encrypted WireGuard / IPsec VPN tunnels; per-NAS unique RADIUS shared secrets; mandatory `Message-Authenticator` (`A40`); internal `rlm_rest` bound to loopback with bearer secret |
| **Tampering** | Replayed or fabricated `Accounting-Stop` to inflate partner payouts; altering archived statements | Cumulative delta idempotency (`A23`); regression anomaly detection; append-only financial journal & immutable SHA-256 archived statement snapshots (`A34`) |
| **Repudiation** | Admin denying tariff edit, voucher revocation, or statement reconciliation | Append-only `audit_logs` capturing actor, role, IP, correlation ID, before/after state, and mandatory reason code (`A42`) |
| **Information Disclosure** | Cross-tenant data leak via partner report/export or IDOR; secret leakage in logs | Server-side `partner_id` tenant scoping across HTTP, queries, jobs, and exports (`A41`); secret redaction filter in logger (`A42`); zero credentials in repo |
| **Denial of Service** | Brute-force voucher guessing on captive portal; accounting flood | Rate limiting at Nginx & RADIUS layer; Fail2Ban/throttling; fail-closed authorization (`A09`); bounded DB connection pool |
| **Elevation of Privilege** | Partner operator accessing Super Admin tariff/ledger endpoints; empty-password bypass | Deny-by-default RBAC policies (`docs/SECURITY.md`); TOTP MFA for admins/finance; strict credential-mode validation prohibiting empty passwords (`A13`) |

---

## 6. Operational Failure Scenarios & Scalability Baseline (Step 04.9)

### 6.1 Failure Matrix
- **VPS / Central DB Down:** New unified logins fail closed (`A09`); active sessions stay bounded by MikroTik local limits; local partner vouchers and local Internet egress continue uninterrupted (`A04`, `A06`).
- **VPN Tunnel Drop to Partner A:** Partner A loses central roaming auth (fail-closed) while active sessions finish locally; when VPN recovers, delayed accounting packets reconcile idempotently (`A23`).
- **Queue Worker Crash:** `outbox_events` accumulate safely in MariaDB with zero data loss; worker restart resumes processing idempotently.
- **Updater / Migration or Archive Conflict:** Release updates run only after verified MariaDB backup + SHA-256 checksum (`infra/scripts/backup-mariadb.sh`) and maintenance-window audit ref (`maintenance_audit_refs`); archived statements (`statement_archives`) are immutable and post-archive corrections are recorded strictly as linked `statement_adjustments` (`A34`), preventing silent overwrites during upgrades.

### 6.2 Scalability Approach (`A38`)
- **Stage 1 (v1 Single-VPS Baseline):** Nginx + PHP-FPM + Laravel + MariaDB + FreeRADIUS + WireGuard + Supervisor on one hardened Linux VPS (4–8 vCPU, 8–16 GB RAM, NVMe SSD). Exact concurrency ceiling is measured via load testing rather than assumed.
- **Stage 2 (Horizontal Growth Path & Measurable Triggers):** Separate MariaDB onto a dedicated primary/replica node, add Redis for non-authoritative queues/cache, and place stateless Laravel API + FreeRADIUS nodes behind an internal load balancer when sustained indicators cross thresholds (e.g., `/internal/radius/authorize` p95 latency > `300 ms`, sustained DB CPU > `70%`, or `outbox_events` backlog lag > `60 s`) — requiring **zero** domain architecture rewrite because authoritative state lives exclusively in MariaDB.
