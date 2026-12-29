# Wi-Fi Roam (تجوال واي فاي) — Business and Operational Rules

**Phase:** 03 — Business and Operational Rules Design (Steps 03.1–03.12)  
**Version:** 1.4.0  
**Date:** 2026-12-23  
**Governing Authority:** `docs/governance/OD-20261221-STOCK-FUNDING.md`, `docs/governance/OD-20261221-RELEASE-ACCESS.md`, `Approved-Owner-Decisions-EN-v1.2.txt` (`OD-20261220`), `Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt` (`OD-20261220-HOTSPOT`), and `docs/governance/Wi-Fi-Roam-Technical-Specification-v2.3.txt` (`A01`–`A46`)

This document defines the product, operational, quota, roaming, outage, and financial rules of **Wi-Fi Roam (تجوال واي فاي)**. Every invariant is anchored to the approved `A01`–`A46` baseline and `OD-20261220` / `OD-20261220-HOTSPOT` decisions. Where actual commercial numbers are not yet supplied by the project owner, this document defines the **exact behavioral semantics and safe disabled defaults** while marking commercial values explicitly as `UNSET (OWNER DECISION REQUIRED)`.

> **Illustrative Fixture Notice:** Any numeric rate, price, or commission percentage shown in worked examples below (e.g., `10 GB`, `1,000 YER`, `20%`) is a **synthetic non-commercial illustration** for formula verification only and is **never** an authorized tariff or commercial commitment.

---

## 1. Voucher Lifecycle, Package Terms & Direct Access (Step 03.1 | `A17`, `A18`, `ADR-011`, `ADR-012`)

### 1.1 Voucher State Machine (`A13`, `A14`, `A16`, `A17`, `A18`, `ADR-011`)

| State | Entry Trigger | Can Authenticate? | Allowed Next States |
| :--- | :--- | :--- | :--- |
| `DRAFT` | Batch staged prior to approval | No | `GENERATED`, `CANCELLED` |
| `GENERATED` | Batch finalized & funded/authorized (immutable `package_version_id` bound) | No (until issued/recorded as `SOLD_ISSUED`) | `AVAILABLE`, `SOLD_ISSUED`, `CANCELLED` |
| `AVAILABLE` | Released to authorized inventory (`FUNDING_REVIEW` pending independent funded attestation; agent pool allocation deferred & gated `false` per `OD-20261221-RELEASE-ACCESS`) | No (until authorized funded release / `SOLD_ISSUED`) | `SOLD_ISSUED`, `CANCELLED` |
| `SOLD_ISSUED` | Authorized stock funding attestation (`APPROVED_FUNDED_STOCK` per `OD-20261221-STOCK-FUNDING`: one pristine batch, atomic cash/deferred liability, idempotency, zero `sales_orders`/`sold_at`/agent side effects) or funded promotional issue (`A24`); zero on-server customer checkout | **Yes** (triggers first-use activation on verified admission) | `ACTIVE`, `SUSPENDED`, `CANCELLED` |
| `ACTIVE` | First **verified successful** network admission (`A18`) | **Yes** (subject to remaining quota, validity & single-session lock) | `EXHAUSTED`, `EXPIRED`, `SUSPENDED`, `CANCELLED` |
| `EXHAUSTED` | Remaining data bytes `= 0` OR remaining connected seconds `= 0` | No | Terminal / Archived |
| `EXPIRED` | `now_utc >= expires_at_utc` (`activated_at_utc + validity_duration_seconds`) | No | Terminal / Archived |
| `SUSPENDED` | Administrative hold or explainable fraud/anomaly hold (`A37`) | No | `SOLD_ISSUED`, `ACTIVE`, `CANCELLED` |
| `CANCELLED` (`REVOKED`) | Administrative access/state revocation (mandatory `reason_code` + `audit_logs`); **never a cash repayment** | No | Terminal |
| `REFUNDED` | **DISABLED IN CURRENT RELEASE (`ADR-011`)** — no customer refund for unused or partially used vouchers, no refund window, no ordinary refund-approval role | No | Disabled (future activation requires explicit policy, accounting & legal approval) |

### 1.2 Immutable First-Use Activation (`A18`)
- `activated_at_utc` is `NULL` at generation, issuance, externally evidenced sale recording, and optional account association.
- `activated_at_utc` is set **atomically once** on the first verified successful network admission (`Access-Accept` paired with confirmed session start/admission).
- Rejected logins, invalid credentials, suspended vouchers, or network timeouts **never** set `activated_at_utc`.
- Roaming across participating partner networks **never** resets, extends, or alters `activated_at_utc` or `expires_at_utc`.
- Once `activated_at_utc` is non-null, database and domain invariants forbid overwriting it.

### 1.3 Direct Voucher Login & Credential Modes (`Corrected A13`, `A15`)
- **No Mandatory Customer Account or App:** Any holder can authenticate and consume a unified voucher directly on any participating HotSpot without registering an account, installing a phone app, or providing phone/email.
- **Optional Voluntary Association & Customer Self-Service (`OD-20261225-CUSTOMER-ACCESS`):** Customer registration and the existing self-service portal are authorized. Voluntary voucher association must never be required for direct guest voucher login/status, and unlinking an account must not block guest use.
- **Three Supported Credential Modes** (configured per package/batch):
  1. `CODE_ONLY` (Username-only): Voucher code acts as the secret credential; no empty-password bypass is ever permitted for non-code-only vouchers.
  2. `EQUAL_CREDENTIALS`: `username == password == voucher_code`, validated strictly against the stored credential hash/verifier.
  3. `DISTINCT_CREDENTIALS`: Separate `username` and `password`, both required and validated.

### 1.4 Four Package Models, Speed Profiles & Deferred Activation (`A17`, `ADR-012` / `Q19–Q22`)
Each immutable `package_version` specifies `package_type`, `data_limit_bytes` (`BIGINT UNSIGNED`, nullable), `time_limit_seconds` (`INT UNSIGNED`, nullable), `validity_duration_seconds` (`INT UNSIGNED`), separate `rate_limit_down_kbps`, `rate_limit_up_kbps`, or `speed_unlimited` flag, price, and settlement tariff:

| Package Model | Data Limit | Connected Time Limit | Speed Profile | Commercial Activation Status (`ADR-012`) | Settlement Basis |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `DATA_ONLY` | Required (`> 0` bytes) | Optional / None | Configured down/up or unlimited | **Eligible** when price, tariff & funding configured | Confirmed consumed bytes per serving network |
| `COMBINED` | Required (`> 0` bytes) | Required (`> 0` sec) | Configured down/up or unlimited | **Eligible** when data-capped & configured | Confirmed consumed bytes per serving network (first exhausted limit stops access) |
| `TIME_ONLY` | None (`NULL`) | Required (`> 0` sec) | Configured down/up or unlimited | **EXPLICITLY DEFERRED (`FAIL-CLOSED` by default)** | Blocked until funded limits, confirmed-byte settlement & device qualification approved |
| `DATA_UNLIMITED` (Open) | None (`NULL`) | Optional | Configured down/up or unlimited | **EXPLICITLY DEFERRED (`FAIL-CLOSED` by default)** | Future open plans settle **strictly by confirmed data volume (bytes)**—never duration or hypothetical allowance |

- **Speed vs. Exposure Invariant**: `Unlimited speed` never implies unlimited data or unbounded financial exposure.
- **Expiry & Cancellation Invariant (`ADR-011`)**: Unused bytes/time at expiry or cancellation are **not billable**, create **zero** partner payables, platform usage revenue, cash receipts, or customer cash balance, and never trigger breakage-to-revenue assumptions.

---

## 2. Data & Time Measurement Model (Step 03.2 | `A19`, `A20`, `OD-20261220`)

- **Integer Bytes (`A19`):** All data allowances, reservations, and consumption records are stored strictly as unsigned 64-bit integers (`BIGINT UNSIGNED`) in bytes. Floating-point byte arithmetic is prohibited.
- **Decimal Gigabyte Definition (`A19`):**
  $$1\text{ GB} = 1{,}000{,}000{,}000\text{ bytes} \qquad (1\text{ MB} = 1{,}000{,}000\text{ bytes})$$
  (Decimal SI gigabyte; never `1,073,741,824` GiB in billing, quotas, or display. Display MB/GB values are derived from stored integer bytes using Western/English digits `0–9`.)
- **Total Traffic Counting (`A19`):** Billable and quota-deducted traffic equals `input_octets_64 + output_octets_64` (upload + download combined), assembled from standard 32-bit RADIUS `Acct-Input-Octets + Acct-Input-Gigawords * 2^32` and `Acct-Output-Octets + Acct-Output-Gigawords * 2^32`.
- **Time Measurement (`A20`):**
  - **Connected Time:** Stored as integer `seconds` (`INT UNSIGNED`), accumulating verified session durations (`Acct-Session-Time`).
  - **Calendar Validity & Timezone Presentation:** Elapsed wall-clock duration from `activated_at_utc` to `expires_at_utc` stored and evaluated strictly in `UTC`, with user-facing timestamps rendered in `Asia/Aden` (`UTC+03:00`) using Western digits `0–9`. Disconnecting pauses connected-time consumption but **does not** pause calendar validity.
- **Step `03.2` Verification Examples**:
  1. **Exact Decimal Byte Sum**: `3 GB` (`3,000,000,000` bytes on Network A) `+ 2 GB` (`2,000,000,000` bytes on Network B) `+ 5 GB` (`5,000,000,000` bytes on Network C) `= 10,000,000,000 bytes` (`10.00 GB` exact; remaining `0 bytes`).
  2. **Connected Time vs. Calendar Validity**: A voucher with `7,200 s` (`2 h`) connected time and `86,400 s` (`24 h`) calendar validity activates on first admission at `2026-12-20 10:00:00 UTC` (`expires_at_utc = 2026-12-21 10:00:00 UTC`). If the user connects for `1,800 s` (`30 min`) and disconnects, remaining connected time remains `5,400 s` (`90 min`), while calendar expiry stays fixed at `2026-12-21 10:00:00 UTC`. If the user does not reconnect before `10:00:00 UTC` the next day, the voucher transitions to `EXPIRED` with zero billing of the unused `5,400 s`.
  3. **64-Bit Counter Rollover & Display-Without-Rounding Boundary**: A `10 GB` (`10,000,000,000` bytes) allowance exceeds the 32-bit unsigned ceiling (`4,294,967,295` bytes) and is encoded as `Mikrotik-Total-Limit-Gigawords = 2` (`8,589,934,592` bytes) + `Mikrotik-Total-Limit = 1,410,065,408` bytes (`2 * 2^32 + 1,410,065,408 = 10,000,000,000` exact). Display conversion (e.g., `1,234,567,890 bytes -> 1.23 GB`) is presentation-only and **never** rounds or mutates the authoritative `BIGINT UNSIGNED` remaining quota.

---

## 3. Global Single-Concurrent-Session & Roaming Handover (Step 03.3 | `A21`, `OD-20261220`)

### 3.1 Single-Session Invariant (`A21`)
- At any instant, a voucher may hold **at most one** active or unresolved (`PENDING_GRANT`, `ACTIVE`, `CLOSING_COA`, or `UNCERTAIN`) global session reservation across **all** participating partner networks, routers, and client devices.
- Enforcement occurs inside a MariaDB/InnoDB transaction using row-level locking (`SELECT ... FOR UPDATE` on the voucher quota row) paired with a unique relational constraint on active/unresolved reservations (**never** relying solely on a Redis/Valkey or in-memory cache lock).
- **No Second Session Rule**: Changing routers, changing networks, or presenting valid credentials **never** authorizes a second concurrent session while an existing grant is active or unresolved.

### 3.2 Reservation & Session State Model

| Session State | Meaning | Quota Status | Allows New Grant? |
| :--- | :--- | :--- | :--- |
| `PENDING_GRANT` | `Access-Accept` issued; awaiting `Accounting-Start` | `Active Reserved` locked | **No** |
| `ACTIVE` | `Accounting-Start` confirmed; receiving `300s` cumulative `Interim-Update`s | `Active Reserved` locked; confirmed deltas deducted | **No** (must trigger verified handover first) |
| `CLOSING_COA` | `Disconnect-Request` (RFC 5176) sent to prior NAS during handover | `Active Reserved` locked | **No** (awaiting `Disconnect-ACK` / `Stop`) |
| `CLOSED_VERIFIED` | Confirmed `Accounting-Stop` reconciled; unused reservation released | `Released` back to `Safely Available` | **Yes** (if remaining quota & validity > 0) |
| `UNCERTAIN` | Prior NAS unreachable, CoA timeout, router reboot, or missing `Stop` | `Uncertain Locked` (**never released on timeout**) | **No** (reject until late `Stop` or conservative reconciliation) |

### 3.3 Handover & Concurrent Denial Matrix (`A21`, `A22`)
1. **Clean Prior Stop (`Network A -> Network B`)**: Network A delivered verified `Accounting-Stop` → session `CLOSED_VERIFIED`, unused reserved quota released → Network B immediately acquires a fresh reservation.
2. **Active Prior Session Handover**: Core issues RFC 5176 `Disconnect-Request` to Network A's NAS → only upon verified `Disconnect-ACK` + `Accounting-Stop` reconciliation is the prior session marked `CLOSED_VERIFIED` and Network B authorized.
3. **Unconfirmed / Timed-Out Termination (`A22`)**: If Network A does not respond (timeout, VPN drop, router reboot), the prior session transitions to `UNCERTAIN`. **Quota is NEVER released solely because a central connection timed out.** New login on Network B receives `Access-Reject` (`ACTIVE_OR_UNCERTAIN_SESSION_LOCKED`).

---

## 4. Authoritative Central Quota & Cumulative Accounting (Step 03.4 | `A23`, `ADR-011`, `OD-20261220`)

### 4.1 Quota Accounting Invariant (`A23`)
For any voucher at any point in time, all quantities are maintained in exact `BIGINT UNSIGNED` bytes:
$$\text{Total Granted} = \text{Confirmed Consumed} + \text{Active Reserved} + \text{Uncertain Locked} + \text{Safely Available}$$
- **Released Allowance**: When a session closes cleanly (`CLOSED_VERIFIED`), `Released = Active Reserved - Session Confirmed Consumed` moves strictly back into `Safely Available`.
- Only `Safely Available` bytes/seconds may be granted to a new authorization. `Uncertain Locked` quota is strictly segregated from `Safely Available` quota until reconciled.

### 4.2 Idempotent Cumulative Delta Accounting & 300-Second Interim Rule (`A23`, `OD-20261220`)
Unified MikroTik HotSpot accounting uses a qualified **300-second (5-minute)** `Interim-Update` on RouterOS v6/v7. **The 5-minute report interval is NOT the local enforcement interval and NEVER permits overrunning the reserved quota**—the router enforces locally granted limits immediately, while `Start`/`Stop` packets are processed promptly.
- **Raw Observation vs. Accepted Usage**: Every raw RADIUS accounting packet is persisted as an immutable observation (`accounting_observations`) keyed by its deduplication signature before computing accepted usage (`accepted_usage_records`).
- Accepted usage computes `delta = max(0, reported_cumulative_octets - last_accepted_cumulative_octets)` per `(nas_id, acct_unique_session_id)`.
- **Worked Cumulative Acceptance Example (`A23` / Step `03.4` Gate)**:
  1. Interim #1 reports `100 MB` → accepted delta `+100 MB` (cumulative accepted: `100 MB`).
  2. Interim #2 reports `150 MB` → accepted delta `+50 MB` (cumulative accepted: `150 MB`).
  3. Duplicate Interim #2 arrives reporting `150 MB` → accepted delta `0 MB` (idempotent ignore; cumulative accepted: `150 MB`).
  4. Stop reports `200 MB` → accepted delta `+50 MB` (cumulative accepted: **`200 MB` total — NOT `600 MB`**; session `CLOSED_VERIFIED`; unused reservation released).
- **Delayed, Out-of-Order & Counter-Regression Observations**: A packet with a lower cumulative counter than already accepted for the same `acct_unique_session_id` is logged as `ANOMALY_REGRESSION` with `delta = 0` and flagged for audit without subtracting confirmed usage or inventing quantities.
- **Missing `Stop` / Stale Session**: If interim updates cease beyond `stale_session_threshold_seconds`, the session transitions to `UNCERTAIN` rather than releasing quota optimistically. Unused expired allowance never converts into billable usage (`ADR-011`).
- **Zero-Use, Overflow, Ordering & Immutable Tariff Context**: Zero-byte sessions (`0` accepted octets) post `delta = 0` with zero billing; 32-bit counter rollover uses 64-bit `Gigawords` assembly (`§2`); each `accepted_usage_records` row is processed in monotonic sequence per `(nas_id, acct_unique_session_id)` and immutably stamped with its serving `network_id`, `router_id`, and effective-dated tariff version.
- **Serving-Network Attribution & Projection Discipline (`v3.0 Ch. 21, 35, 45–46`)**: Operational and partner views report authenticated actual usage per serving network—strictly separating historical total consumed bytes, statement-assigned vs. unassigned bytes, active reserved bytes, and uncertain locked bytes—and **never** infer "paid bytes" from monetary payment amounts.

---

## 5. Network Outage, Failure & Recovery Matrix (Step 03.5 | `A08`, `A09`, `OD-20261220`)

| Failure / Recovery Scenario | Unified Vouchers (New Logins) | Unified Vouchers (Active Sessions) | Local Partner Vouchers & Free Credits | Local Internet Egress & Quota Lock |
| :--- | :--- | :--- | :--- | :--- |
| **Central Cloud / VPN Unreachable (`A08`, `A09`)** | **Fail-closed (`Access-Reject` / timeout)**. Zero fresh offline or unlimited unified grants. | Continue operating **strictly within locally granted MikroTik byte/time limits**; terminate immediately when local limit expires. | **100% Unaffected** (`A07`). Local HotSpot Users, User Manager, or local RADIUS authenticate locally. | **100% Local** (`A04`). Active unified reservation stays locked centrally until verified reconnection/accounting. |
| **Router Power Loss / Reboot** | Fail-closed until router & VPN reconnect and prior session is reconciled. | Terminated on router; missing `Accounting-Stop` leaves prior central grant marked **`UNCERTAIN`** (`A22`). | Local router resumes local HotSpot auth immediately on boot. | **Quota stays locked (`UNCERTAIN`)**—never blindly released on timeout; reconciled only on late `Stop` or conservative policy. |
| **Central Cloud / VPN Restored** | Resume normal `Access-Accept` with authoritative MariaDB quota locks. | Late `Accounting-Interim` / `Accounting-Stop` records reconciled idempotently (`A23`); unused portion released only upon confirmed closure. | Unaffected. | Local egress unaffected; `300s` interim reporting resumes automatically. |
| **Central MariaDB / Auth API Unavailable** | **Fail-closed (`Access-Reject`)** immediately; zero cached or optimistic grants. | Continue strictly within router-local granted byte/time limits; terminate immediately on local exhaustion. | **100% Unaffected** (`A07`). | **100% Local** (`A04`). Existing reservations remain locked until authoritative DB recovery. |
| **Lost `Accounting-Stop` / Stale Data & Bounded Reconnect (`v3.0 Ch. 19–21, 44, 47–48`)** | **Denied (`ACTIVE_OR_UNCERTAIN_SESSION_LOCKED`)** while unresolved; never grants a second session. | Session marked `STALE` → `UNCERTAIN` once telemetry exceeds threshold; bounded safe reconnect/retry performs **no automatic destructive router changes**. | **100% Unaffected** (`A07`). | Unresolved quota stays `Uncertain Locked` (no speculative release); UI distinguishes measured `STALE`/`UNKNOWN` from confirmed outage. |

---

## 6. Financial Model, Formulas & Entitlements (Step 03.6 | `A25`, `A26`, `A30`, `A36`, `ADR-009`–`ADR-012`)

- **Currency, Display & Precision (`ADR-009` / `Q04–Q07`, `A25`)**: Configurable platform default `YER` (Yemeni Rial), displayed to **exactly 2 decimal places (`0.00 YER`) with Western/English digits `0–9`**. Future currencies may be configured without implicit FX conversion. Every monetary column pairs exact `DECIMAL(18,4)` arithmetic with an explicit ISO-4217 `currency_code CHAR(3)`.
- **Double-Entry Balanced Ledger (`A27`, `A28`)**: Every financial event posts an immutable balanced journal entry where `SUM(debits) == SUM(credits)` per currency. Direct mutable balance edits are prohibited.
- **Usage-Based Partner Entitlements & Tariff Precedence (`ADR-009`)**:
  - Partner networks earn settlement entitlements strictly from **confirmed, accepted bytes** (`accepted_usage_records`) served on their routers:
    $$\text{Partner Entitlement} = \frac{\text{accepted\_bytes}}{1{,}000{,}000{,}000} \times \text{effective\_tariff\_per\_gb}$$
  - Supports **shared**, **per-network**, and **per-package** per-GB tariffs with **one unambiguous effective tariff version** resolved in deterministic precedence (`per-package + per-network` → `per-network` → `per-package` → `shared default`). Zero hardcoded or fabricated commercial prices; administration must configure approved price, tariff, funding, and agreement before enabling any commercial package.
- **Platform & Agent Commissions (`ADR-010` / `Q08–Q12`)**:
  - **Platform Commission**: Supports `PERCENT`, `FIXED`, or `COMBINED`, evaluated on the agreed basis per package/network (confirmed usage or genuine externally evidenced sale). Never duplicates a fixed fee across repeated `300s` interim reports; never permits unsupported negative margin.
  - **Agent Commission**: Supports `PERCENT`, `FIXED`, or agent/package-specific versioned schedules; liable party follows the recorded agreement. Per `OD-20261221-RELEASE-ACCESS` & `OD-20261221-STOCK-FUNDING`, agent sales/commission writes and sale-based commissions are **deferred and disabled (`false`) by default**; authorized stock funding attestation posts atomic cash/deferred liability with zero `sales_orders`, `sold_at`, or agent commission side effects.
- **No Customer Refunds & Non-Billing of Unused Allowance (`ADR-011` / `Q13–Q18`)**:
  - Zero customer refunds (unused or partially used), no refund window, no ordinary refund-approval role.
  - Unused bytes/time at expiry generate **zero** usage billing, **zero** partner payables, **zero** platform usage revenue, **zero** artificial cash receipts, and **zero** customer cash balance (no breakage-to-revenue assumption).
  - Genuine external financial events (if lawfully recorded) remain strictly separate from usage; erroneous records are fixed via **linked balanced reversal/adjustment journals**, never customer refunds.
- **Synthetic Worked Verification Examples (Non-Commercial Fixtures Only — Real Rates `UNSET`)**:
  1. **3 / 2 / 5 GB Roaming Settlement**: Synthetic `10 GB` voucher, synthetic partner usage rate `80.0000 YER/GB`:
     - Network A (`3 GB` = `3,000,000,000` bytes) → `3 × 80.0000 = 240.0000 YER` (displayed `240.00 YER`).
     - Network B (`2 GB` = `2,000,000,000` bytes) → `2 × 80.0000 = 160.0000 YER` (displayed `160.00 YER`).
     - Network C (`5 GB` = `5,000,000,000` bytes) → `5 × 80.0000 = 400.0000 YER` (displayed `400.00 YER`).
     - Total partner payables = `800.0000 YER` (`800.00 YER`); balanced double-entry journal sum of debits = sum of credits = `800.0000 YER`.
  2. **Zero Usage / Unused Expiry**: Voucher expires with `4 GB` unused → `0.0000 YER` usage posting, `0` partner payable, `0` usage revenue.
  3. **Linked Balanced Correction**: If an erroneous `10.0000 YER` posting `J-100` occurred, a linked reversal `J-101` (`reverses_journal_id = J-100`) posts exact opposing debit/credit lines (`10.0000 YER`) with mandatory `reason_code` and audit log.
- **Entitlement vs. Payout, Holds & Historic Allocation (`v3.0 Ch. 14–15, 35–39, 46`)**:
  - **Entitlement vs. Payout**: Confirmed-byte partner entitlements (`partner_payables`) are strictly distinct from recorded payout disbursements (`partner_payouts`); payment status tracks actual allocated disbursements without double counting or converting monetary payouts into guessed "paid bytes".
  - **Holds & Per-Network Attribution**: Approved per-network attribution binds each usage record to the serving `network_id` and its historical `partner_id` owner at event time; anomaly or dispute holds pause payout on the scoped line/statement without blocking unrelated verified usage.
  - **Unresolved Historic Allocation**: Any unallocated or ambiguous legacy/historic payment balance remains explicitly marked `PENDING` for administrative review—never auto-allocated or silently written off.

---

## 7. Free & Promotional Allowance Funding Policy (Step 03.7 | `A24`, `ADR-010`)

- **Zero Unfunded Grants (`A24`)**: Every centrally issued free, trial, or promotional unified voucher MUST reference an active, pre-funded `promotional_budget` with sufficient `remaining_budget_amount`. Unfunded promotions **fail closed** at issuance and authorization—never producing an uncovered partner entitlement.
- **Approved Sponsorship Types & Coverage**:

| Sponsorship Type | Funding Party | Coverage Rule When Consumed on Any Partner Network | Spending Cap & Expiry Treatment |
| :--- | :--- | :--- | :--- |
| `PLATFORM_SPONSORED` | Central Platform | Serving partner earns contractual confirmed-byte entitlement debited from Platform's promotional reserve account | Hard budget cap + per-campaign eligibility window; unused expired budget returns to Platform reserve (never revenue) |
| `PARTNER_SPONSORED` | Specific Participating Partner | Serving partner earns entitlement debited from Sponsor Partner's pre-funded promo reserve (or own-network offset if self-served) | Hard budget cap; blocks issuance once cap reached; unused expired budget returns to Sponsor reserve |
| `APPROVED_EXTERNAL_SPONSOR` | Pre-funded Authorized Third-Party Sponsor | Serving partner earns entitlement debited from Sponsor's pre-funded escrow/reserve account | Hard budget cap + expiry date; zero uncovered liability |

- **Local Partner Free Rewards Independence**: Local free vouchers or local promotions created by a partner inside their own MikroTik router remain **100% independent** of central promotional budgets and never touch central ledger accounts.
- **Authorized Stock Funding Attestation, Concurrency & Reference Uniqueness (`OD-20261221-STOCK-FUNDING`)**: Non-promotional commercial stock activation requires explicit independent funded evidence, one pristine batch, a unique funding `reference_id` / `idempotency_key`, and an atomic balanced ledger entry (`DR Cash/Funding Asset`, `CR Deferred Voucher Liability`) with **zero** `sales_orders`, `sold_at`, or agent commission side effects. Both promotional budgets and stock funding enforce transactional InnoDB row locks (`SELECT ... FOR UPDATE`) so concurrent draws cannot overspend available funds; insufficient funds fail closed immediately even when end-user payment is absent.

---

## 8. Package, Tariff & Commission Versioning Policy (Step 03.8 | `A28`, `ADR-009`, `Q29`)

Packages, partner tariffs, commission schedules, and network ownership records are **append-only versioned entities** (`package_versions`, `tariff_versions`, `commission_rule_versions`, `network_ownership_history`) with `effective_from_utc` and `effective_to_utc` timestamps.

| Business Event | Immutable Version Bound at Event Time | Retroactive Recalculation Rule |
| :--- | :--- | :--- |
| **Voucher Batch Generation** | `package_version_id` | Future package edits create a new version; existing vouchers retain original limits/terms |
| **Authorized Stock Funding Attestation** | `package_version_id` + funding `reference_id` (`OD-20261221-STOCK-FUNDING`; externally evidenced agent sales deferred/`false` per `OD-20261221-RELEASE-ACCESS`) | Future package/tariff edits never alter posted stock funding cash/deferred-liability journals |
| **Accepted Usage Confirmation** | Active `tariff_version_id` + active `network_owner_partner_id` at `observed_at_utc` | **Changing tomorrow's tariff NEVER alters a previous entitlement or posted journal** |
| **Monthly Statement Archival** | Immutable `statement_archive_snapshot` | Closed/archived statements are never mutated; late corrections post as linked adjustments |

- **Overlap & Funded-Stock Guards (`Step 03.8` / `v3.0 Ch. 12, 14, 34–35, 46`)**:
  - **No Overlapping Windows**: Creating or activating overlapping `[effective_from_utc, effective_to_utc)` intervals for the same tariff or commission scope is rejected (`fail-closed`), guaranteeing one unambiguous effective version per event.
  - **Outstanding Funded-Stock Protection**: Tariff changes that create an incompatible uncovered liability against already-funded outstanding stock (`APPROVED_FUNDED_STOCK`) are rejected unless explicitly covered by an approved funding reserve; archived values are preserved verbatim and past usage is never repriced.

---

## 9. Monthly Accounting Periods, Archives & Payment Independence (Step 03.9 | `A31`–`A36`)

- **Timestamps & `Asia/Aden` Period Boundaries (`A36`)**: All timestamps are stored in `UTC`. Monthly accounting boundaries are evaluated in the configurable accounting timezone **`Asia/Aden` (`UTC+03:00`, no DST)** and persisted as exact half-open UTC intervals `[period_start_utc, period_end_utc)` (e.g., December 2026 in `Asia/Aden` = `[2026-11-30 21:00:00 UTC, 2026-12-31 21:00:00 UTC)`).
- **Per-Partner & Per-Network Scope (`A31`)**: One independent monthly statement is opened per `partner_id` per period, containing explicit per-network breakdowns for every network owned by that partner during the period.
- **Cross-Month Sessions (`A35`)**: Accepted usage deltas from `300s` interims and `Stop` packets are attributed deterministically to the accounting period containing each delta's `observed_at_utc`—never arbitrarily shifting an entire multi-day session into a single month.
- **Four-State Statement Lifecycle (`A32`, `A33`, `A34`) — Zero Auto-Close**:
  1. `OPEN`: Active accumulation period; provisional & confirmed totals visible.
  2. `UNDER_REVIEW`: Period cutoff reached; frozen for human reconciliation and anomaly review.
  3. `RECONCILED`: Discrepancies resolved and approved by authorized `finance_admin`/`super_admin`. **Before `ARCHIVED`**, any material late usage evidence automatically invalidates `RECONCILED` back to `UNDER_REVIEW` (`A32`) so it is reconciled before archiving.
  4. `ARCHIVED`: Final immutable cryptographic/versioned archive snapshot (`A34`). Transitions require explicit administrative approval—**calendar rollover NEVER auto-closes or auto-archives a prior month** (`A33`).
- **Late Usage After `ARCHIVED` (`A35`)**: An `ARCHIVED` statement is never modified; late confirmed evidence posts a **linked adjustment journal entry** in the current `OPEN` period referencing the original session and archived statement ID.
  - A late adjustment requires a caller-supplied stable idempotency key. Exact replays return the existing adjustment and journal without additional posting or audit events; conflicting origin, target period, amount, reason, source type/ID or explanation are rejected. The origin statement and target period status are protected within the posting transaction. Historical archived snapshots remain unchanged.
- **Independent Three-State Payment Status (`A36`)**: Tracked independently of statement lifecycle: `UNPAID` (`paid == 0`), `PARTIAL` (`0 < paid < net_payable`), and `PAID` (`paid == net_payable`). Archiving never marks a statement `PAID`; recording a partial or full payment never mutates the archived entitlement snapshot.
- **Measured Attribution vs. Provisional Estimates & Historical vs. Period Metrics (`v3.0 Ch. 15, 35–39, 46`)**: Finalized payable lines include **strictly measured, authenticated usage** (`accepted_usage_records`); any in-flight or unconfirmed session telemetry is tagged `PROVISIONAL` and excluded from finalized payout totals until confirmed. Partner and admin views strictly separate period-scoped metrics (`[period_start_utc, period_end_utc)`) and actual allocated payouts from cumulative historical totals.

---

## 10. Monetary Precision, Rounding, Event References & Provisional vs. Confirmed Usage (Step 03.10 | `ADR-009`)

- **Fixed-Point Precision**: All internal ledger lines and intermediate usage ratings use exact `DECIMAL(18,4)` (`BIGINT`/fixed-point arithmetic; **floating-point money is strictly prohibited**).
- **Unique Financial Event References (Idempotency Keys)**: Every ledger journal entry requires a deterministic unique `idempotency_key` / `event_reference` (e.g., `usage:{accepted_usage_id}:partner:{partner_id}:tv:{tariff_version_id}`, `payment:{payment_id}`, `adj:{adjustment_id}:orig:{journal_id}`) enforced by a database `UNIQUE` constraint to guarantee zero duplicate postings on retries or replays.
- **Currency-Aware Aggregation & `HALF_EVEN` Rounding**:
  - Individual accepted usage deltas are accumulated at full `DECIMAL(18,4)` precision **without per-report truncation or arbitrary per-interim rounding**.
  - Display and settlement payout totals round to the currency's minor unit (**exactly 2 decimal places for `YER`** with Western digits `0–9`) using `HALF_EVEN` (banker's rounding) at statement settlement aggregation.
  - Any sub-unit residual between exact `DECIMAL(18,4)` accumulated journals and rounded settlement payout is posted explicitly to a dedicated `ROUNDING_VARIANCE` ledger account so double-entry totals remain balanced to `0.0000`.
- **Step `03.10` Small-Increment Verification Example**: Suppose `300` small usage increments each earn `0.0033 YER` (`DECIMAL(18,4)`). Per-report rounding to 2 decimals (`0.00 YER`) would artificially lose `0.99 YER`; Wi-Fi Roam accumulates all `300` deltas at `DECIMAL(18,4)` (`300 × 0.0033 = 0.9900 YER`) and displays/settles `0.99 YER` with zero artificial loss and zero invented precision.
- **Per-Currency Totals, Deterministic Running-Balance Order & Provisional vs. Confirmed Separation (`v3.0 Ch. 14–15, 35–39, 46`)**: All ledger and statement totals are aggregated strictly **per ISO-4217 `currency_code`** with zero implicit FX conversion; running balances follow a deterministic total order `(posted_at_utc ASC, journal_id ASC, line_id ASC)`; reversals post the exact negated `DECIMAL(18,4)` amount of the original journal (`e.g., -0.9900 YER` linked to `0.9900 YER`); provisional in-flight estimates are never mixed into confirmed billable totals; and monetary payouts are never divided by a tariff rate to infer paid volume.
- **Provisional vs. Confirmed Usage**: Active or `UNCERTAIN` session estimates are labeled `PROVISIONAL` in dashboards and strictly excluded from billable journals and payable settlement totals until converted into `CONFIRMED` accepted usage records.

---

## 11. Interconnected Decisions, Acceptance/Rejection/Hold Matrix & Phase 05 Handoff (Steps 03.11–03.12 | `A29`, `A30`, `A32`, `A35`, `LP-01`, `LP-02`, `LP-05`)

### 11.1 Interconnected Decision & Acceptance / Rejection / Hold Matrix (Step 03.11)

| Interconnected Domain | Accept Condition | Reject (Fail-Closed) Condition | Hold / Review Condition | Governance Status |
| :--- | :--- | :--- | :--- | :--- |
| **Funding Eligibility & Promo Caps (`A24`, `A29`)** | Pre-funded inventory or active `promotional_budget` covers max exposure | Unfunded batch/grant or budget cap exceeded | N/A | **Fixed Approved** (real budgets `UNSET`) |
| **Stock Funding Attestation vs. First-Use Activation (`A18`, `ADR-010`, `OD-20261221`)** | Authorized independent stock funding attestation (`APPROVED_FUNDED_STOCK`: one pristine batch, atomic cash/deferred liability, idempotency, zero `sales_orders`/`sold_at`/agent side effects) sets `SOLD_ISSUED`; first verified admission sets `activated_at_utc` once | On-server customer checkout/purchase/recharge; agent sales/commission writes (`false` by default); partner business mutation; activating validity on funding or failed login | Unverified funding claim without independent evidence | **Fixed Approved** (`OD-20261221`) |
| **Package Models (`ADR-012`)** | Configured & approved `DATA_ONLY` or data-capped `COMBINED` | `TIME_ONLY` or `DATA_UNLIMITED` commercial activation while deferred flag is `FALSE` | Missing approved price/tariff/funding | **Fixed Approved** (commercial activation deferred) |
| **Refunds & Unused Expiry (`ADR-011`)** | Linked balanced accounting reversal for genuine erroneous posting | Any customer refund (unused or partial); any billing/revenue/payable on unused expired quota | N/A | **Fixed Approved** (no refunds / no breakage) |
| **Tariffs, Discounts, Commissions & Rounding (`ADR-009/010`)** | One effective tariff version; exact `DECIMAL(18,4)`; `YER` 2-dec `HALF_EVEN` + `ROUNDING_VARIANCE` | Hardcoded rates; duplicate fixed commission per interim; negative margin; implicit FX | Commercial package activation before owner rate config | **Fixed Approved** (real rates `UNSET`) |
| **Statements, Cross-Month & Late Evidence (`A31–A35`)** | 4-state manual transitions (`OPEN -> UNDER_REVIEW -> RECONCILED -> ARCHIVED`); delta attributed by `observed_at_utc`; linked adjustment after archive | Automatic calendar close; mutating an `ARCHIVED` snapshot | Late evidence before archive invalidates `RECONCILED` back to `UNDER_REVIEW` | **Fixed Approved** |
| **Payment Independence & Fraud Holds (`A36`, `A37`)** | Separate 3-state `UNPAID`/`PARTIAL`/`PAID` tracking; explainable anomaly flag with evidence | Duplicate payment; invented usage; automatic accusation without evidence | Suspect usage places payout hold until authorized human review | **Fixed Approved** |
| **Login Page Management Non-Financial Boundary (`LP-01`, `LP-02`, `LP-05`)** | Scoped consented page/button operations (`Add`, `Update`, `Move`, `Hide`, `Show`, `Remove`, `Restore Original Page`) | Unconsented/unqualified router mutation; altering local vouchers, local auth, WAN routing, tariffs, or ledger | Unsupported template/transport marked `BLOCKED`/`DEFERRED` | **Fixed Approved** (`OD-20261220-HOTSPOT`) |

### 11.2 Binding Login Page Management Clarification (Step 03.11 | `LP-01`, `LP-02`, `LP-05`)
- **Zero Commercial or Accounting Side-Effects**: HotSpot page layout and button controls (`Add`, `Update`, `Move`, `Hide`, `Show`, `Remove`, `Restore Previous Release`, `Restore Original Page`) **never** alter commercial funding, voucher issuance or activation, local voucher accounting, or approved tariffs.
- **Page Action ≠ Voucher/Session/Financial Action**: Hiding or removing the Wi-Fi Roam button or restoring the original local HotSpot page is **strictly page management**—never a voucher ban, voucher cancellation, financial transaction, or active session disconnect.
- **Separate Offboarding**: Complete partner or network offboarding is a separately authorized administrative process with its own reconciliation and settlement steps.

### 11.3 Configurable Policy Fields (Safe Fail-Closed Defaults Active Until Configured)

| Policy Field | Safe Default (Pre-Launch) | Affected Phase |
| :--- | :--- | :--- |
| `default_currency` | `YER` (`2` displayed decimals, Western digits `0–9`, internal `DECIMAL(18,4)`) | Phase 09, 16 |
| `accounting_timezone` | `Asia/Aden` (`UTC+03:00`, stored in `UTC`) | Phase 09, 17 |
| `interim_update_interval_seconds` | `300` (5 minutes; reporting only, not local enforcement interval) | Phase 07.9, 14, 15 |
| `stale_session_threshold_seconds` | Conservative default (`2 * interim_interval + 60s`), refined in Phase 07.9/15 | Phase 13, 15 |
| `rounding_mode` | `HALF_EVEN` with explicit `ROUNDING_VARIANCE` ledger account | Phase 16 |
| `customer_refunds_enabled` | `FALSE` (disabled; no refund window or ordinary refund role, `ADR-011`) | Phase 11, 16, 18 |
| `time_only_and_open_plan_enabled` | `FALSE` (commercial activation deferred & fail-closed, `ADR-012`) | Phase 11, 12, 16 |
| `promotional_campaigns_enabled` | `FALSE` (disabled until pre-funded `promotional_budget` exists) | Phase 11, 16 |
| `anomaly_payout_hold_rules` | Explainable rule-based hold with mandatory human-readable `reason_code` (`A37`) | Phase 17, 19, 25 |
| `agent_portal_and_sales_enabled` | `FALSE` (agent registration/allocation/sales/commission writes remain disabled under `OD-20261221-RELEASE-ACCESS`) | Phase 09, 18, 21 |
| `customer_portal_and_registration_enabled` | `TRUE` (customer registration and portal approved by `OD-20261225-CUSTOMER-ACCESS`; guest status & router auth remain independent) | Phase 09, 11, 21 |

### 11.4 Pending Real Commercial Values & Phase 05 Schema Handoff (Step 03.12)
- **Resolved Model-Affecting Inputs Ready for Phase 05**: Voucher state machine (without active refunds), immutable first-use activation (`activated_at_utc`), 3 credential modes, 4 package models with fail-closed flags, `BIGINT UNSIGNED` integer bytes (`1 GB = 1e9`), 5-state global single-session lock (`UNCERTAIN` segregation), `DECIMAL(18,4)` balanced double-entry ledger with unique `idempotency_key`, append-only version tables, 4-state non-auto-closing statements, independent 3-state payments, and `LP-01`–`LP-07` non-financial page-management entities.
- **Genuinely Unset Commercial Parameters (`UNSET — OWNER DECISION REQUIRED`)**: Actual commercial per-GB shared/network/package tariffs, package retail prices, platform/agent commission percentages or fixed fees, promotional funding amounts, partner commercial contracts, and future activation of `TIME_ONLY`/`DATA_UNLIMITED` plans. None are hardcoded; synthetic worked examples in this document are never production tariffs.
- **Downstream Design, Billing (`17.1`) & Screen Policy Handoff (`v3.0 Ch. 28–30, 43, 49`)**: Reconciled screen policies (Arabic RTL / English LTR with Western digits `0–9`, role-gated navigation, partner read-only scope, disabled agent gates, customer portal enabled under `OD-20261225-CUSTOMER-ACCESS`, and non-financial Login Page Management) and decision precedence hand off directly to Phase 04/05 architecture/schema and Phase 17 (`17.1` tariffs & commissions) without disguising any unresolved commercial value as an implementation assumption.

---

## OD-20261220-HOTSPOT — Login Page Management (ADR-014 organizational label)

[H] Owner decision OD-20261220-HOTSPOT — Login Page Management. Preserve participating networks' original HotSpot pages, styling, advertisements, existing functions, credentials, local card/HotSpot/User Manager/local RADIUS systems and local Internet egress. Add one standardized Wi-Fi Roam unified-card login button to a verified safe position in the original page; open a separate branded, locally stored unified HotSpot login page on the same router. No replacement of the original local page, required user account, phone app, public Internet before authentication or mandatory central-page dependency. The authorized central Network Connector connects over approved VPN, inventories each device/profile and original files/settings, stores and verifies an encrypted independent pre-change backup, prepares isolated versioned assets and minimal reversible patch, previews exact diff, obtains scoped authorization, stages/uploads and activates only via compatible secure adapters, verifies both actual local and unified login paths and original functionality, then records per-router/profile evidence or safely restores. Support RouterOS v6/v7 only when individually qualified; unsupported custom template, transport, storage or local-auth path blocks publishing. No arbitrary overwrite or production changes without recorded authorization. Add the Login Page Management administrative section with preview, design editing, target selection, publish to one or all qualified authorized networks, deployment verification, installed version, previous release restoration, button removal and original-file/settings restoration. Router detail contains scoped preview, add/update/move/hide/show/remove button, restore original, status and history; both UI entry points use the same service, permissions, events and records. See Wi-Fi-Roam-Hotspot-Page-Management-Specification-EN-v1.1.txt for binding UI, security, state and acceptance details.
See docs/LOGIN_PAGE_MANAGEMENT_SPEC.txt; do not infer runtime implementation. Existing ADR-008–013 remain.

## V1.4 approved consistency and execution placement

APPROVED V1.4 CONSISTENCY AND EXECUTION-ENVIRONMENT CLARIFICATION (2026-12-20)
1. The current release has no direct customer purchase, on-server sale/payment capture, checkout, recharge, renewal-for-payment or customer refund (unused or partly used cards); no ordinary refund window or approval role. Authentic authorized externally evidenced sale/inventory/funding records are separate; no fictitious financial event. Authorized cancellation is not a repayment. Linked accounting corrections/reversals remain mandatory. Unused or expired allowance creates no usage billing, network payable, usage revenue or customer cash balance. Only actual confirmed consumption is settled per serving network. Platform and agent commission agreement/basis/version controls remain unchanged.
2. Approved YER two-decimal display, exact internal monetary precision, one effective tariff across common/per-network/per-package options, versioned prices/policies/commissions and no retroactive financial recalculation remain binding. Models for data/time/combined/data-unlimited are supported; time-only and open/data-unlimited commercial activation deferred; future open network settlement on confirmed bytes only. Interim accounting: 300 seconds; local bounded enforcement and prompt Start/Stop/reconciliation remain mandatory.
3. Phase 04 designs existing-module Page Management and Backup & Recovery service/API ownership; Phase 05 designs scoped target/profile, page draft/release/manifest, immutable original baseline, prior/pre-change snapshot, desired vs verified observed deployment/version, job/consent/audit; backup policy/provider/job/catalog/log checkpoint/key reference/status/evidence. Phase 08 shared settings/jobs and Phase 09 RBAC; Phase 10 Connector plus protected router-file baseline and lab fixtures. Final branded router-local assets in 20/21.5. No dependency on the future Phase 24 full database backup to protect an original page in Phase 10. All page actions share one Connector, existing authorization and exact per-profile scope. No page action changes accounting, local login or WAN routing.
4. Backup & Recovery in Phase 21 is a real role-restricted navigation, validated persisted settings and available real status/account action contract; missing runner/provider actions must be disabled with explicit Phase 24 reason, never active fake controls or invented status. Phase 21.11 and 23.7 verify existing available actions and record the only staged backup-specific capability, assigned to 24.5–24.10 (not permission to defer unrelated required functions). Phase 24 completes all backup UI actions, actual local/Google Drive transfer, automatic encryption, manual and automatic jobs, schedule/count, actual quota/unknown state, independent key and verified off-host binary-log chain and recovery; 24.10 is full acceptance. Use a separate disposable Linux recovery environment and authorized free Google Drive test account, no production VPS required. If provider/account/space is unavailable, local independent recovery can prove generic recovery only; actual Drive proof and required acceptance remain blocked/pending, with needed owner access explicitly reported; no substitute fake pass. Production account/destination requalified in 26–28.
5. Defaults: full backup every 6h; maximum 20 verified full snapshots (oldest pruned only after new verified replacement; transient staging not counted); names include Asia/Aden weekday/date/time and unambiguous UTC/unique identifier. Admin may adjust schedule/count within cap and recovery targets. Original router baseline/pre-change records and needed incremental log chain are protected separately, not rotated as the 20 full database snapshots. Automatic encrypted transfer, protected independent recovery key, real quota/status, no implicit deletion on account change, no paid service without separate approval. Off-host binlogs continuously/within 15 minutes; target RPO <=15 min, RTO <=60 min including recovery reconciliation, actual measured proof required. Never claim local-only results as external success.
6. Environment classification: local drafting/implementation/tests may use isolated Linux/Docker/VM and real MariaDB/FreeRADIUS. Preserve owner-directed step-by-step authorization, PR and exact-candidate CI workflow; no unsupported forward progression. Linux Core and Linux Release run concurrently; required Release tests before final package/image, applicable artifact checks then both paths pass on actual candidate SHA before merge; no Windows packages for this Linux project. Phase 24 and 25 software implementation/qualification can be conducted in isolated lab without production VPS; exact CI/Alpha gate still required. Phase 26.1–26.2 sizing/research local; 26.3–26.8 actual authorized VPS/DNS/TLS/security/VPN/provider/monitoring. Phase 27 exact candidate staging and authorized actual router/profile evidence; Phase 28 local preparation/software checks plus actual multi-network device/field/pilot evidence; Phase 29 local planning only until real accepted RC, approved terms and explicit production deployment authorization. No simulation certifies field operation, no unauthorized purchase/deployment/router mutation, and no unperformed test claimed passed. Preserve phase gates and existing special step order 06.4 before 06.1–06.3, 12.5 before 12.2–12.4.
7. The corrections reconcile approved requirements and placement, not new commercial decisions or new roadmap IDs. All active source references are the versions bundled in this release: Technical Specification v2.3, Master Development Roadmap v2.3, Mandatory AI Development Rules v2.3, Owner Decisions EN v1.2, Login Page Management Specification EN v1.1, Detailed Implementation Guide EN v1.4 and execution package EN v1.4. Earlier releases are historical only. All unresolved actual tariff/contract/funding values, provider access/capacity, qualification, legal/application readiness and implementation evidence remain genuinely pending.

## Owner decision: explicit network settlement allocation (2026-12-24)

New externally evidenced partner payments require an explicit per-network allocation recorded together with the existing payment/ledger event. Exact amounts are reconciled without rounding the internal four-decimal values. Historic payments without network-level evidence remain unallocated; never distribute by proportion, network count, or guessed consumption. Affected per-network remaining balances are unknown until reviewed, and the system must not allow a payment against ambiguous remaining liabilities. This change does not create a new customer payment or transfer feature.

---

## Consumption-Only Revenue Recognition & Restricted Customer Wallet Rules

1. **Zero Non-Consumption Revenue Recognition**: Card generation, printing, distribution, nominal card values, unused card balances, customer wallet funding, and card purchases MUST NEVER be recognized as earned service revenue.
   - Wallet funding / approved recharge: `DEBIT ASSET:PLATFORM_CASH:{currency}` -> `CREDIT LIABILITY:CUSTOMER_WALLET_LIABILITY:{currency}` (`revenue_recognized = false`).
   - Internet card purchase: `DEBIT LIABILITY:CUSTOMER_WALLET_LIABILITY:{currency}` -> `CREDIT LIABILITY:DEFERRED_VOUCHER_LIABILITY:{currency}` (`revenue_recognized = false`).
2. **Consumption-Based Revenue & Commission Split**: Earned revenue is recognized exclusively from validated consumption (`CONFIRMED` `partner_entitlements`):
   - `DEBIT LIABILITY:DEFERRED_VOUCHER_LIABILITY:{currency}` -> `CREDIT LIABILITY:PARTNER_PAYABLE:{partner}:{currency}` (Net Network Entitlement) + `CREDIT REVENUE:PLATFORM_FEE:{currency}` (Platform Commission).
   - Percentage, fixed, and compound commission rules are snapshotted per entitlement (`commission_rule_version_id` + `calculation_snapshot_json`) so later configuration changes never alter historical records.
3. **Settlement Integrity**: Completed settlements (`settlement_payments` + `settlement_payment_allocations`) are excluded from outstanding balances per network; partial settlements are supported; ambiguous legacy unallocated payments are surfaced explicitly rather than auto-allocated.
4. **Restricted Customer Wallet**: Customers cannot self-credit, withdraw, transfer peer-to-peer, or alter financial records. All debits/credits use `DECIMAL(18,4)` + `bcmath`, InnoDB transactions, pessimistic locking (`lockForUpdate()`), unique idempotency keys, and redacted audit logging.
