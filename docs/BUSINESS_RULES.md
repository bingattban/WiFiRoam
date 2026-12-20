# Wi-Fi Roam (تجوال واي فاي) — Business and Operational Rules

**Phase:** 03 — Business and Operational Rules Design (Steps 03.1–03.12)  
**Version:** 1.2.0  
**Date:** 2026-12-20  
**Governing Authority:** `docs/governance/Wi-Fi-Roam-Technical-Specification-v2.3.txt` (A01–A46)

This document defines the product, operational, quota, roaming, outage, and financial rules of **Wi-Fi Roam (تجوال واي فاي)**. Every invariant is anchored to the approved `A01`–`A46` baseline. Where actual commercial numbers are not yet supplied by the project owner, this document defines the **exact behavioral semantics and safe disabled defaults** while marking commercial values explicitly as `UNSET (OWNER DECISION REQUIRED)`.

> **Illustrative Fixture Notice:** Any numeric rate, price, or commission percentage shown in worked examples below (e.g., `10 GB`, `1,000 YER`, `20%`) is a **synthetic non-commercial illustration** for formula verification only and is **never** an authorized tariff or commercial commitment.

---


> OD-20261220: Owner-approved requirements, not implementation evidence. This replacement is based on the supplied phase25 snapshot dc4fd10; compare with the exact current repository revision before applying.

## 1. Voucher Lifecycle, Package Terms & Direct Access (Step 03.1)

### 1.1 Voucher State Machine (`A13`, `A14`, `A16`, `A17`, `A18`)

| State | Entry Trigger | Can Authenticate? | Allowed Next States |
| :--- | :--- | :--- | :--- |
| `DRAFT` | Batch staged prior to approval | No | `GENERATED`, `REVOKED` |
| `GENERATED` | Batch finalized & funded/authorized | No (unless direct-issue channel explicitly marks `SOLD`) | `SOLD`, `REVOKED` |
| `SOLD` | Sold via agent/partner/direct channel or issued from funded promo pool (`A24`) | **Yes** (triggers first-use activation on verified admission) | `ACTIVE`, `SUSPENDED`, `REVOKED`, `REFUNDED` |
| `ACTIVE` | First **verified successful** network admission (`A18`) | **Yes** (subject to remaining quota, validity, and single-session lock) | `EXHAUSTED`, `EXPIRED`, `SUSPENDED`, `REVOKED`, `REFUNDED` |
| `EXHAUSTED` | Remaining data bytes `= 0` OR remaining connected seconds `= 0` | No | `ARCHIVED` (logical terminal) |
| `EXPIRED` | `now_utc >= activated_at_utc + validity_duration_seconds` | No | `ARCHIVED` (logical terminal) |
| `SUSPENDED` | Administrative hold or explainable fraud/anomaly hold (`A37`) | No | `SOLD`, `ACTIVE`, `REVOKED`, `REFUNDED` |
| `REVOKED` | Administrative cancellation (requires reason + audit log) | No | Terminal |
| `REFUNDED` | Historical/legacy state only; current customer refunds disabled | No | Terminal |

### 1.2 Immutable First-Use Activation (`A18`)
- `activated_at_utc` is `NULL` at generation and sale.
- `activated_at_utc` is set **atomically once** on the first verified successful network admission (a RADIUS `Access-Accept` paired with confirmed session start or initial authorization admission per Phase 07.9 protocol verification).
- Rejected logins, invalid credentials, suspended vouchers, or network timeouts **never** set `activated_at_utc`.
- Roaming across participating partner networks **never** resets, extends, or alters `activated_at_utc` or `expires_at_utc`.
- Once `activated_at_utc` is non-null, database and domain invariants forbid overwriting it.

### 1.3 Direct Voucher Login & Credential Modes (`A13`)
- **No Mandatory Customer Account:** A holder can authenticate and consume a unified voucher directly on any participating hotspot without registering an account, email address, phone number, or personal identity.
- **Optional Voluntary Association:** A customer may optionally create an account and bind vouchers to view balances and usage history. Account linkage (`customer_user_id`) is strictly nullable and never blocks direct guest voucher login.
- **Three Supported Credential Modes** (configured per package/batch):
  1. `CODE_ONLY` (Username-only voucher code): The voucher code itself acts as the secret credential; RADIUS validates the code directly without allowing an empty-password bypass for non-code-only vouchers.
  2. `EQUAL_CREDENTIALS`: Username and password are identical (`username == password == voucher_code`), validated strictly against the stored credential hash/verifier.
  3. `DISTINCT_CREDENTIALS`: Separate `username` and `password`, both required and validated.
- Empty-password authentication bypasses are strictly prohibited in all modes.

### 1.4 Package Terms
Each immutable `package_version` specifies:
- `data_limit_bytes` (`BIGINT UNSIGNED`, nullable if time-only)
- `time_limit_seconds` (`INT UNSIGNED`, nullable if data-only)
- `validity_duration_seconds` (`INT UNSIGNED`, calendar window starting at `activated_at_utc`)
- `rate_limit_up_kbps` and `rate_limit_down_kbps` (configured MikroTik/RADIUS speed profile)
- Combined limits: when both `data_limit_bytes` and `time_limit_seconds` are set, whichever limit reaches zero first transitions the voucher to `EXHAUSTED`; `expires_at_utc` operates independently as a hard calendar ceiling.

---

## 2. Data & Time Measurement Model (Step 03.2)

- **Integer Bytes (`A19`):** All data allowances, reservations, and consumption records are stored as unsigned 64-bit integers (`BIGINT UNSIGNED`) in bytes. Floating-point byte arithmetic is prohibited.
- **Decimal Gigabyte Definition (`A19`):**
  $$1\text{ GB} = 1{,}000{,}000{,}000\text{ bytes}$$
  (Decimal SI gigabyte; never `1,073,741,824` GiB in billing, quotas, or display.)
- **Total Traffic Counting (`A19`):** Billable and quota-deducted traffic equals `input_octets_64 + output_octets_64` (upload + download combined), assembled from standard 32-bit RADIUS `Acct-Input-Octets` + `Acct-Input-Gigawords * 2^32` and `Acct-Output-Octets` + `Acct-Output-Gigawords * 2^32`.
- **Time Measurement (`A20`):**
  - **Connected Time:** Stored as integer `seconds` (`INT UNSIGNED`), accumulating verified session durations (`Acct-Session-Time`).
  - **Calendar Validity:** Elapsed wall-clock duration from `activated_at_utc` to `expires_at_utc` stored in UTC. Disconnecting pauses connected-time consumption but **does not** pause calendar validity.

---

## 3. Global Single-Concurrent-Session & Roaming Handover (Step 03.3)

### 3.1 Single-Session Invariant (`A21`)
- At any instant, a voucher may hold **at most one** active or unresolved (`ACTIVE` or `UNCERTAIN`) global session reservation across **all** participating partner networks, routers, and client devices.
- Enforcement occurs inside a MariaDB/InnoDB transaction using row-level locking (`SELECT ... FOR UPDATE` on the voucher quota row) paired with a unique relational constraint on active/uncertain reservations.

### 3.2 Handover & Roaming Between Networks (`A21`, `A22`)
When a voucher holder moves from Network A to Network B and submits a new login:
1. **Clean Prior Stop:** If Network A already delivered a verified `Accounting-Stop`, the prior reservation is finalized, unused reserved quota is released, and Network B immediately acquires a fresh reservation.
2. **Active Prior Session (Handover):** If Network A still holds an `ACTIVE` session:
   - The core issues a RADIUS `Disconnect-Request` (PoD/CoA) to Network A's NAS.
   - **Verified Termination:** Only when Network A acknowledges disconnect (`Disconnect-ACK`) and/or delivers `Accounting-Stop` is the prior session marked `CLOSED_VERIFIED`.
   - **Unconfirmed / Unreachable Prior NAS (`A22`):** If Network A does not respond (timeout, VPN drop, router reboot), the prior session transitions to `UNCERTAIN` (not `CLOSED`). Its outstanding reserved quota remains **locked as uncertain exposure** and is **not** released for reuse until either late accounting arrives or an explicit conservative reconciliation policy settles it.
   - **New Login Policy During `UNCERTAIN`:** Under `A21` + `A22`, a new login **cannot** bypass an unresolved reservation or double-spend locked quota. The request is rejected (`Access-Reject`) with a clear diagnostic reason until the prior session is cleanly terminated or reconciled.

---

## 4. Authoritative Central Quota & Cumulative Accounting (Step 03.4)

### 4.1 Quota Accounting Formula (`A23`)
For any voucher at any point in time:
$$\text{Total Granted} = \text{Confirmed Consumed} + \text{Active Reserved} + \text{Uncertain Locked} + \text{Safely Available}$$
- Only `Safely Available` bytes/seconds may be granted to a new authorization.
- `Uncertain Locked` quota is strictly segregated from `Safely Available` quota until reconciled.

### 4.2 Idempotent Cumulative Delta Accounting (`A23`)
Unified MikroTik Hotspot accounting uses a qualified 300-second (5-minute) Interim-Update on RouterOS v6/v7. Start/Stop are processed when available, and router limits apply immediately. RADIUS `Accounting-Interim-Update` and `Accounting-Stop` packets report **cumulative** counters for a given `(nas_id, acct_session_id, acct_unique_session_id)`.
- Every raw accounting packet is persisted as an immutable observation keyed by its deduplication signature.
- Accepted usage computes `delta = max(0, reported_cumulative_octets - last_accepted_cumulative_octets)`.
- **Worked Cumulative Example (`A23`):**
  1. Interim #1 reports `100 MB` -> accepted delta `+100 MB` (cumulative accepted: `100 MB`).
  2. Interim #2 reports `150 MB` -> accepted delta `+50 MB` (cumulative accepted: `150 MB`).
  3. Duplicate Interim #2 arrives reporting `150 MB` -> accepted delta `0 MB` (idempotent ignore; cumulative accepted remains `150 MB`).
  4. Stop reports `200 MB` -> accepted delta `+50 MB` (cumulative accepted: `200 MB`; session closed; unused reservation released).
- **Out-of-Order / Counter-Regression Observations:** If a packet arrives with a lower cumulative counter than already accepted for the same `acct_unique_session_id`, the observation is logged as `ANOMALY_REGRESSION` with `delta = 0` and flagged for audit without subtracting confirmed usage.
- **Missing Stop / Stale Session:** If interim updates cease beyond `stale_session_threshold_seconds` (configurable; default safe conservative value pending Phase 07.9/15 testing), the session moves to `UNCERTAIN` rather than releasing quota optimistically.

---

## 5. Network Outage & Coexistence Behavior (Step 03.5)

| Scenario | Unified Roaming Vouchers (New Logins) | Unified Roaming Vouchers (Active Sessions) | Local Partner Vouchers & Local Free Credits | Local Internet Egress |
| :--- | :--- | :--- | :--- | :--- |
| **Central Cloud / VPN Unreachable** | **Fail-closed (`Access-Reject` / timeout)** (`A09`). No unverified offline grants. | Continue operating **strictly within locally granted MikroTik byte/time limits** (`A09`); terminate when local limit expires. | **100% Unaffected** (`A06`, `A07`). Local Hotspot Users, User Manager, or local FreeRADIUS authenticate locally. | **100% Local** (`A04`). User traffic never tunnels through the central cloud. |
| **Central Cloud Restored** | Resume normal `Access-Accept` with authoritative quota locks. | Late `Accounting-Stop` / interim records reconciled idempotently (`A23`). | Unaffected. | Unaffected. |

---

## 6. Financial Model & Entitlements (Step 03.6)

- **Default Currency (`A25`):** Configurable platform default `YER` (Yemeni Rial). Every monetary column pairs an exact `DECIMAL(18,4)` amount with an explicit ISO-4217 currency code (`currency_code CHAR(3)`).
- **Double-Entry Balanced Ledger (`A28`):** Every financial event posts a balanced journal entry where `SUM(debits) == SUM(credits)` per currency. No direct mutable balance edits are allowed.
- **Usage-Based Partner Entitlements (`A24`–`A28`):**
  - Partner networks earn settlement entitlements strictly from **confirmed, accepted usage** (`accepted_usage_records`) served on their routers, priced using the immutable `tariff_version` active at the time of usage (or package/contract binding).
  - Never infer or retroactively alter agreed tariff rates (`A29`).
- **Illustrative Worked Example (Synthetic Non-Commercial Fixture Only):**
  - Suppose a synthetic test voucher has `10 GB` (`10,000,000,000` bytes), with externally evidenced synthetic funding of `1,000.0000 YER`, with a synthetic `20%` platform fee and `80%` partner usage pool (`80.0000 YER/GB`).
  - If Partner A serves `6 GB` and Partner B serves `4 GB`:
    - Partner A entitlement: `6 * 80.0000 = 480.0000 YER`
    - Partner B entitlement: `4 * 80.0000 = 320.0000 YER`
    - Platform fee: `200.0000 YER`
    - Total balanced ledger: `480.0000 + 320.0000 + 200.0000 = 1,000.0000 YER`.
- **Agent Commissions:** Calculated only on actual authorized externally evidenced sale events using immutable rule versions; support percentage, fixed or agent/package-specific schedules. Liability per contract. No direct server sale, customer checkout or recharge. Erroneous entries corrected by linked adjustment, not customer refund.
- **Unused allowance at expiry:** No usage accounting or revenue/payable posting on unconsumed bytes/time, no customer cash balance and no refund. Only accepted consumption creates network entitlement. No direct purchase on this server; genuine external financial events are separate.

---

## 7. Free & Promotional Allowance Funding (Step 03.7)

- **Zero Unfunded Grants (`A24`):** Every free, trial, or promotional unified voucher must reference an explicit, pre-funded `promotional_budget` sponsored by either the **Platform** or a specific **Partner**.
- **Atomic Budget Reservation:** Issuing or activating a promotional voucher atomically reserves maximum liability exposure against `promotional_budget.remaining_budget_amount`. If remaining budget is insufficient, issuance fails closed.
- **Partner Cost Coverage:** When a holder consumes a platform-sponsored promotional voucher on Partner B's network, Partner B still earns its contractual usage entitlement funded by debiting the Platform's promotional expense/reserve account.

---

## 8. Package & Tariff Versioning (Step 03.8)

- Packages, partner tariffs, and agent commission schedules are **append-only versioned entities** (`package_versions`, `tariff_versions`, `commission_rule_versions`) with `effective_from_utc` and `effective_to_utc` timestamps (`A29`).
- Vouchers bind permanently to their `package_version_id` at generation.
- Accepted usage records bind permanently to the `tariff_version_id` active for that partner/product at usage confirmation.
- Updating a package or tariff creates a **new version row** and never mutates historical rows or recalculates closed statements.

---

## 9. Monthly Accounting Periods & Statement Lifecycle (Step 03.9)

- **Timestamps & Period Boundaries (`A26`):** All database timestamps are stored in `UTC`. Monthly accounting period cutoffs (e.g., `2026-12-01 00:00:00` to `2027-01-01 00:00:00`) are evaluated in the configurable accounting timezone (`Asia/Aden`, UTC+3, no DST) and persisted as exact UTC `[period_start_utc, period_end_utc)` bounds.
- **Cross-Month Sessions:** Usage deltas are attributed to the accounting period containing the `observed_at_utc` of each accepted interim/stop delta (avoiding full-session drift into the next month).
- **Late Usage Evidence:** If a delayed `Accounting-Stop` arrives after a statement is `RECONCILED` or `ARCHIVED`, the closed statement is **never mutated** (`A34`); instead, a linked **adjustment journal entry** is posted into the current `OPEN` accounting period referencing the original session and archived statement (`A35`).
- **Four-State Statement Lifecycle (`A32`, `A33`, `A34`) — No Auto-Close:**
  1. `OPEN`: Active accumulation period; provisional totals visible.
  2. `UNDER_REVIEW`: Period cutoff reached; frozen for human/operator reconciliation and anomaly review.
  3. `RECONCILED`: All discrepancies resolved and approved by authorized administrator; immutable snapshot prepared.
  4. `ARCHIVED`: Final immutable cryptographic/versioned archive snapshot (`A34`). Transitions require explicit administrative action — **automatic calendar auto-close is prohibited** (`A33`).
- **Independent Three-State Payment Status (`A36`):** Tracked separately from statement lifecycle:
  - `UNPAID` (`paid_amount == 0`)
  - `PARTIAL` (`0 < paid_amount < net_payable_amount`)
  - `PAID` (`paid_amount == net_payable_amount`)
  - Archiving a statement never marks it `PAID`; recording a payment never mutates the archived entitlement snapshot.

---

## 10. Monetary Precision, Rounding & Provisional vs. Confirmed Usage (Step 03.10)

- **Precision:** Internal ledger calculations use `DECIMAL(18,4)` (`A27`).
- **Currency-Aware Rounding:** Display and payout settlement amounts round to the currency's minor unit (exactly `2` displayed decimal places for `YER`; other currencies separately configured) using `HALF_EVEN` (banker's rounding) at statement settlement aggregation, posting any sub-unit rounding residual explicitly to a dedicated `ROUNDING_VARIANCE` ledger account so double-entry totals remain exact to `0.0000`.
- **Provisional vs. Confirmed:** Active/uncertain session estimates are labeled `PROVISIONAL` in dashboards and excluded from payable settlement totals until converted into `CONFIRMED` accepted usage records.

---

## 11. Governance Matrix: Fixed Rules vs. Configurable Fields vs. Pending Owner Decisions (Steps 03.11–03.12)

### 11.1 Fixed Approved Rules (Immutable A-Series Invariants)
- Direct guest voucher login without mandatory account (`A13`); three credential modes; no empty-password bypass.
- Immutable first-use validity activation (`A18`).
- Integer bytes (`1 GB = 1,000,000,000` bytes), upload + download, 64-bit counters (`A19`), connected seconds vs. calendar validity (`A20`).
- Global single active/uncertain session per voucher (`A21`) with conservative stale-session reconciliation (`A22`) and idempotent cumulative delta accounting (`A23`).
- Local Internet egress (`A04`), local hotspot coexistence (`A06`, `A07`), fail-closed new unified logins on outage (`A09`).
- Zero unfunded grants (`A24`), `YER` configurable default currency (`A25`), `UTC` storage + `Asia/Aden` accounting timezone (`A26`), `DECIMAL` double-entry ledger (`A27`, `A28`), immutable versioned tariffs & archived statements (`A29`, `A34`), 4-state statements with no auto-close (`A32`, `A33`), linked adjustments (`A35`), independent 3-state payment status (`A36`), explainable fraud/payout holds (`A37`).

### 11.2 Configurable Policy Fields (Safe Defaults Active Until Configured)
| Policy Field | Safe Default (Pre-Launch) | Affected Phase |
| :--- | :--- | :--- |
| `default_currency` | `YER` | Phase 09, 16 |
| `accounting_timezone` | `Asia/Aden` | Phase 09, 17 |
| `stale_session_threshold_seconds` | Conservative default (e.g., `2 * interim_interval + 60s`), refined in Phase 07.9/15 | Phase 13, 15 |
| `rounding_mode` | `HALF_EVEN` with explicit `ROUNDING_VARIANCE` account | Phase 16 |
| `time_only_and_open_plan_enabled` | `FALSE` (time-only/open activation deferred; future open-plan settlement on confirmed bytes; funding and qualification required) | Phase 11, 16 |
| `promotional_campaigns_enabled` | `FALSE` (disabled until funded budget exists) | Phase 11, 16 |
| `anomaly_payout_hold_rules` | Explicit rule-based hold with mandatory human-readable reason code (`A37`) | Phase 17, 25 |

### 11.3 Approved commercial policy and pending real values
- Prices and per-GB shared/network/package tariffs are configured by administration with one explicit effective tariff per accepted usage; do not activate commercial packages without approved price, tariff, funding and agreements.
- Platform percentage, fixed or combined commission; agreed basis per package/network. Agent percent, fixed or agent/package-specific; liable party per agreement. Historical versions and linked corrections are immutable.
- No ordinary refund for unused or partially used card; no refund time window, nor ordinary refund approver. Future change requires explicitly approved, effective-dated policy. No expired-unused quota assessment or cash sweep.
- No direct purchase/payment/checkout/recharge on this server. Any external sales event must be genuine, authorized and funded; do not infer revenue when issuing or expiring vouchers.
- Support all four package types, upload/download/unlimited speed, data quota/none, connected hours, validity, price and tariff. Commercial time-only/open activation deferred; future open plan network settlement is confirmed usage bytes.
- Actual tariffs, rates, funding, partner contracts, hardware and acceptance evidence remain pending. No historical recalculation.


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
