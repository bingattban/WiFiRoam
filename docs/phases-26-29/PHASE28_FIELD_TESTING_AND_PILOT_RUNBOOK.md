# Phase 28: Controlled Field Testing, Coexistence Verification & Pilot Operations

> **Status**: `PREPARED_LOCALLY_GATED` — Software regression suites pass locally on MariaDB `10.11.19` and synthetic `radclient`, while physical coexistence, multi-network roaming (`3+2+5` + `D` denial), real RouterOS v6/v7 enforcement, representative provider recovery, and pilot operation require authorized real hardware and participating networks. **Software and CHR simulations are strictly separated from physical/pilot qualification and are never claimed as a physical pass.**

---

## Part 1: Roaming, Local Enforcement, Concurrency & Outages (Steps 28.1–28.4)

### 1.1 Original Multi-Network Field Roaming Scenario & Branded Captive Entry (Step 28.1 — `OD-20261220 [N]`, `OD-20261220-HOTSPOT` `LP-02`, `LP-07`)
Execute on three real independent participating networks (`A`, `B`, `C`) plus a fourth denial context (`D`) when available. If any physical network is unavailable, document the exact missing network(s), label any isolated topology explicitly as `ISOLATED_TOPOLOGY_NOT_PHYSICAL_PASS`, preserve the outstanding field evidence gap, and obtain an owner decision on arranging the full trial or narrowing pilot scope.

| Sequence | Serving Network | Managed Captive Portal Entry (`LP-02`, `LP-07`) | Usage Consumed | Authoritative Remaining Balance | Expected Result | Field Evidence Status |
|---:|---|---|---:|---:|---|---|
| 1 | **Network A** | From A's original local login page -> managed button -> branded `wifi-roam-login.html` (no account/app) | `3 GB` | `7 GB` | Access granted; verified closure before handover | `PENDING_PHYSICAL_LAB` |
| 2 | **Network B** | From B's original local login page -> managed button -> same branded unified page (no account/app) | `2 GB` | `5 GB` | Access granted; exact `7 GB` -> `5 GB` remaining | `PENDING_PHYSICAL_LAB` |
| 3 | **Network C** | From C's original local login page -> managed button -> same branded unified page (no account/app) | `5 GB` | `0 GB` | Quota exhausted; router cutoff / CoA disconnect | `PENDING_PHYSICAL_LAB` |
| 4 | **Network D** | Denial context on 4th router/NAS | `0 GB` | `0 GB` | Access rejected (`Access-Reject`), zero grant | `PENDING_PHYSICAL_LAB` |

**Mandatory `28.1` Acceptance Checks**:
- [ ] Total accepted consumption equals `10 GB` (`3 + 2 + 5`), independently attributed to Networks `A`, `B`, and `C` via authenticated cumulative `upload + download` deltas at **300-second Interim-Update** (`OD-20261220 [N]`) with zero double debit or duplicate grant.
- [ ] Local vouchers on `A`, `B`, and `C` continue working normally with **zero** local usage entering central settlement.
- [ ] Observed return/status links and deployed page versions match desired hashes with zero hidden page substitution.

---

### 1.2 Local MikroTik Router Enforcement Verification (Step 28.2 — `A05`, `A17`, `A19`, `A20`, `OD-20261220 [N]`, `ADR-012`)
Verify real local enforcement separately for each qualified RouterOS generation (**v6** and **v7**) — a material enforcement failure on any RouterOS version blocks qualification for that version:

| Enforcement Dimension | RouterOS v6 Verification | RouterOS v7 Verification | Acceptance Criteria |
|---|---|---|---|
| **Data Limit & Hard Cutoff** | Verify `Mikrotik-Total-Limit` cutoff | Verify `Mikrotik-Total-Limit` cutoff | Router disconnects at reserved grant; 300s Interim-Update is never permission to overrun grant |
| **> 32-Bit (> 4 GiB) Counters** | Verify `Mikrotik-Total-Limit-Gigawords` + `Acct-*-Gigawords` rollover | Verify 64-bit / Gigawords rollover | Exact byte reconciliation across `> 4 GiB` transfer with zero wrap-around loss |
| **Upload / Download Speed** | Verify `Mikrotik-Rate-Limit` (`rx/tx`) | Verify `Mikrotik-Rate-Limit` (`rx/tx`) | Measured client throughput matches configured package speed policy |
| **Session Time & Validity** | Verify `Session-Timeout` cutoff | Verify `Session-Timeout` cutoff | Accurate disconnect at remaining connected-time / calendar-expiry boundary |
| **`ADR-012` Deferred Models** | Confirm `TIME_ONLY` & `DATA_UNLIMITED` fail closed at issuance/auth | Confirm `TIME_ONLY` & `DATA_UNLIMITED` fail closed at issuance/auth | Disabled by default; only approved `DATA_ONLY` / data-capped `COMBINED` plans active |

---

### 1.3 Concurrency, Handover, First-Use Activation & Denial Verification (Step 28.3 — `A13`, `A15`, `A18`, `A21`, `OD-20261220 [N]`)
- [ ] **Concurrent Multi-Network Attempt**: Attempt login with the same voucher simultaneously on Network `A` and Network `B` -> **strictly one active grant**; competing login is rejected until the active grant is closed and reconciled.
- [ ] **Safe Handover**: Disconnect cleanly on Network `A` -> verify `Acct-Stop` closure -> login on Network `B` succeeds with exact remaining balance.
- [ ] **Repeated Login / Expired / Exhausted Vouchers**: Verify clean rejection without false balance deduction and without creating any spurious user account.
- [ ] **RFC 5176 CoA Disconnect (`UDP/3799`)**: Verify admin/quota-exhaustion `Disconnect-Request` terminates the active HotSpot session on both RouterOS v6 and v7 (`Disconnect-ACK`).
- [ ] **All Three Account-Free Credential Modes + Optional Binding**: Verify `CODE_ONLY`, `EQUAL_CREDENTIALS`, and `DISTINCT_CREDENTIALS` without any mandatory account/app, plus optional voluntary binding for authenticated customers.
- [ ] **First-Use-Only Validity (`A15`)**: Confirm `activated_at_utc` and `expires_at_utc` remain `null` after issuance/sale and are set **only** upon verified first successful network use (stable across subsequent logins).

---

### 1.4 Outages, Interruptions & Uncertain-Session Reconciliation (Step 28.4 — `A08`, `A09`, `A22`, `A23`, `OD-20261220 [N]`)
> **Safety Rule**: Execute **only** in an expressly authorized test environment/window. Never disrupt a live partner network without explicit permission.

| Outage / Fault Scenario | Expected Local Router Behavior | Expected Central / Reconciliation Behavior | Status |
|---|---|---|---|
| **VPN / Central Server Loss** | Existing local vouchers continue unaffected; existing unified session remains strictly bounded to its local grant (never unlimited); **new unified logins fail closed** | No partial/corrupt grants issued during outage | `PENDING_PHYSICAL_LAB` |
| **Isolated Router Reboot / Power Interruption** | Local HotSpot recovers cleanly after reboot; local auth unaffected | Open unified session locked (`UNCERTAIN` / `recovery_grant_hold`) until reconciled; unknown quota never reissued | `PENDING_PHYSICAL_LAB` |
| **Missing `Acct-Stop` Packet** | Session ended locally without reaching central server | Central server prevents blind double-grant until timeout/reconciliation resolves the grant safely | `PENDING_PHYSICAL_LAB` |
| **Duplicate / Delayed / Out-of-Order Accounting** | Replayed or late `Acct-Interim`/`Acct-Stop` packets arrive | Idempotent delta engine reconciles cumulative upload+download counters with **zero double debit** | `PENDING_PHYSICAL_LAB` |

---

## Part 2: Coexistence, Finance, Isolation & Realistic Workload (Steps 28.5–28.8)

### 2.1 Physical Coexistence & Targeted Login Page Acceptance Sequence (Step 28.5 — `A04`, `A07`, `A08`, `A24`, `OD-20261220-HOTSPOT` `LP-02`–`LP-07`)
Run this exact 5-step acceptance sequence on each representative qualifying RouterOS **v6** and **v7** router/profile (HotSpot Users / User Manager / Local FreeRADIUS):
1. **Baseline Capture**: Record the original custom HotSpot page files/hashes, local paid/free voucher login, custom template JS/CSS functions, and original local WAN egress before any deployment.
2. **Idempotent Managed Button Operations**:
   - Execute **Add Managed Button twice** -> verify strictly **one** managed marker exists and all non-managed forms/assets remain intact.
   - Exercise **Update**, **Move** (safe anchor only), **Hide**, and **Show** -> confirm local login works throughout and the uniform unified page loads locally before public Internet access. Confirm **Hide** affects visibility only (never revokes authorization).
3. **Unified Auth, Local Egress & Cloud-Down Independence**:
   - Verify all 3 unified credential modes (`CODE_ONLY`, `EQUAL_CREDENTIALS`, `DISTINCT_CREDENTIALS`), central authorization, local ISP/Starlink WAN egress (never via cloud VPN), and 300s Interim accounting.
   - Disconnect cloud/VPN -> confirm local paid/free vouchers continue working normally while new unified admission fails closed.
4. **Removal, Restore Previous & Restore Original**:
   - **Remove** managed widget without damaging the original template.
   - Execute **Restore Previous** to re-establish the prior managed edition.
   - Execute **Restore Original** from the verified immutable backup (affected assets/settings only) -> compare restored files/SHA-256 hashes and local functions against Step 1. If the partner made an independent manual edit, resolve via **reviewed diff** rather than blind overwrite.
5. **Conditional Support Record**: Record exact router model, RouterOS version, HotSpot profile, observed hashes, outcome, any exception, and explicitly list incompatible profiles. Quarantine/rollback any unsafe target; **conditional support applies only to tested combinations** (no production pass where hardware evidence is missing).

---

### 2.2 Source-to-Ledger-to-Partner Financial Reconciliation (Step 28.6 — `A25`, `A26`, `ADR-009`–`ADR-012`)
Using authorized trial contracts (or explicitly labeled illustrative fixtures — never hard-coded commercial prices), reconcile every accepted usage event end-to-end:

| Reconciliation Layer | Expected Invariant (`ADR-009`–`ADR-012`) | Verification Status |
|---|---|---|
| **Confirmed Usage -> Voucher Quota** | Authenticated cumulative upload+download deltas match remaining voucher bytes with zero duplicate deduction | `PENDING_PILOT_DATA` |
| **Usage -> Historical Tariff (`ADR-009`)** | Single unambiguous effective per-GB tariff version applied at `observed_at_utc`; `DECIMAL(18,4)` internal precision, `YER` displayed to 2 decimals with English digits (`0-9`); no implicit FX | `PENDING_PILOT_DATA` |
| **Commissions (`ADR-010`)** | Platform/agent percent, fixed, or combined commissions applied per recorded agreement; **zero duplicate fixed fee per interim report**; sale-based commission disabled until authorized external sale evidence exists; customer card purchases limited to the approved internal-wallet flow, with no external checkout/payment capture and no automatic recharge credit | `PENDING_PILOT_DATA` |
| **Expiry & No-Refund Policy (`ADR-011`)** | Zero customer refunds; unused bytes/time at expiry are non-billable (zero partner payable, zero platform usage revenue, zero breakage revenue); only linked corrections/reversals permitted for erroneous entries | `PENDING_PILOT_DATA` |
| **Deferred Package Models (`ADR-012`)** | `TIME_ONLY` & `DATA_UNLIMITED` remain disabled/fail-closed by default; only approved `DATA_ONLY` / data-capped `COMBINED` plans active | `PENDING_PILOT_DATA` |
| **Double-Entry Ledger & Discrepancies** | Global trial balance `total_debits === total_credits`; zero duplicate postings or unfunded liabilities; any discrepancy held (`HELD_FOR_REVIEW`), **never paid** | `PENDING_PILOT_DATA` |

---

### 2.3 Partner Isolation, Immutable Statements & Settlement Lifecycle (Step 28.7 — `A11`, `A12`, `A31`, `A33`)
Execute with at least **two distinct partner accounts** (`Partner A` and `Partner B`) using approved trial data (**never execute actual money transfers without explicit owner permission**):
- [ ] **Cross-Partner Isolation**: Verify `Partner A` attempting to read, export, or mutate `Partner B`'s statements, usage, or reports is denied (`403`), and all partner portals remain strictly read-only.
- [ ] **Current & Archived Statements + Exports**: Verify current statement generation, Arabic RTL PDF/XLSX export totals (`YER` 2 decimals), and `OPEN -> UNDER_REVIEW -> RECONCILED -> ARCHIVED` archival with `SHA-256` integrity verification.
- [ ] **Immutability & Late Adjustment**: Verify archived snapshot remains strictly immutable after subsequent rate/usage events; verify late post-archival adjustment posts idempotently as a linked adjustment in an `OPEN` target period referencing the archived origin statement.
- [ ] **Independent Partial & Full Settlement**: Exercise `UNPAID -> PARTIAL -> PAID` (`RECORD_ONLY_NO_AUTO_TRANSFER`) independently of archive status, confirming duplicate payment references and excess/held payments are rejected.

---

### 2.4 Realistic Operational Workload Measurement (Step 28.8 — `OD-20261220 [N]`)
Within approved safe trial limits (never damaging active partner networks or claiming unmeasured capacity), measure realistic authorization, session, 300-second Interim-Update, report, and interruption workloads on the approved VPS and compare directly against `23.8` (`authorize p95 4.20 ms`, `accounting p95 2.60 ms`, `34 MB` PHP RAM) and `26.1` sizing triggers:

| Workload Metric | `23.8` Synthetic Baseline | `26.1` Scaling Trigger | Actual Live VPS Observation | Action / Scaling Recommendation |
|---|---|---|---|---|
| **RADIUS Authorize `p95` (ms)** | `4.20 ms` | `> 50 ms` sustained | `PENDING_VPS_TRIAL` | `Document if > 50 ms` |
| **RADIUS Accounting 300s Interim `p95` (ms)** | `2.60 ms` | `> 50 ms` sustained | `PENDING_VPS_TRIAL` | `Document if > 50 ms` |
| **Core Reports Latency & SQL Queries** | `1.01–1.84 ms` (`5–6` SQL) | Slow query / N+1 regression | `PENDING_VPS_TRIAL` | `Inspect EXPLAIN if regressed` |
| **Host CPU / RAM / MariaDB Buffer Hit / Queue Lag** | `34 MB` PHP peak | CPU `> 70%` / Hit `< 98%` / Queue backlog | `PENDING_VPS_TRIAL` | `Scale only on demonstrated need` |
| **WAN/VPN Connectivity Loss Interaction** | `FIELD_PENDING` | Unbounded grant or queue stall | `PENDING_VPS_TRIAL` | `Verify clean recovery` |

---

## Part 3: Operational Recovery, Limited Pilot, Fixes & Release Candidates (Steps 28.9–28.12)

### 3.1 Monitoring, Updater Failure & Production-Equivalent Recovery Drill (Step 28.9 — `A40`, `A41`, `OD-20261220 [B]/[U]`, `OD-20261220-HOTSPOT` `LP-03`–`LP-07`, `v1.4`)
> **Binding `v1.4` Gate**: Verify actual operational recovery on **controlled isolated recovery resources** using the **real approved Google Drive destination (`drive.file`, free quota initially), owner's independent recovery key, and MariaDB `ROW` binlog chain**. No stable/commercial acceptance is permitted on unmet `RPO <= 15m` / `RTO <= 60m`, missing independent key, or mock-only proof.

- **Backup, Restore, Monitoring Alerts & Updater Qualification**:
  - [ ] Verify real `/admin/monitoring/health`, `/admin/backups`, and Prometheus alert rules (`infra/monitoring/alerts.yml`: DB/RADIUS down, `ACTIVE_HOLD` anomalies, outbox backlog/failures, backup overdue/failed, and binlog RPO breach) — confirming separate local vs external verified timestamps/status, `unknown` if quota unreadable, disconnect/change Google Drive account without deleting existing backups, `<= 20` full snapshots + `<= 15m` binlogs (`wifi-roam:ingest-binlog-receipt`).
  - [ ] Conduct signed host-updater failure & safe rollback drill (`PlatformUpdaterService` + `HostUpdateCoordinator` + `infra/scripts/host-updater.py`, strictly separating `IMAGE_ROLLBACK` from schema recovery) on isolated recovery resources with representative data while protecting live pilot records.
  - [ ] Retrieve encrypted external snapshot from Google Drive (`wifi-roam:retrieve-external-backup <snapshot_id> <staging_dir>`) -> restore encrypted full snapshot + binlogs on isolated recovery host via `infra/scripts/restore-mariadb-pitr.sh` with `WR_RECOVERY_RECEIPT_OUT` using the independent recovery key -> execute `wifi-roam:verify-recovery-state --lock-open-sessions` -> ingest authenticated receipt (`wifi-roam:ingest-recovery-drill-receipt`) proving `RPO <= 900s` (`15m`), `RTO <= 3600s` (`60m`), `safety_hold_released=false` until manual reconciliation, zero reopened/double-spent quota, and balanced ledger/archives/baselines.
- **Targeted Login Page Management Failure & Rollback Drill (`LP-03`–`LP-07`)**:
  - [ ] Exercise **VPN disconnect during stage/verify** -> confirm unreachable target marked `NEEDS_INTERVENTION` (never blind retry or false green on partial batch) and local login remains intact.
  - [ ] Exercise **missing/invalid snapshot or hash mismatch** -> confirm preflight fails closed without activating changes, and failed verification invokes safe recovery.
  - [ ] Exercise **unsupported template / external manual drift** and **partial fleet outcome** -> confirm honest per-target status, preserved original baseline, intact local HotSpot login after restoration, and re-verification of actual installed release after recovery.

---

### 3.2 Limited Authorized Pilot Operation (Step 28.10 — `OD-20261220-HOTSPOT` `LP-03`, `LP-04`, `LP-07`)
- [ ] **Pilot Agreement & Scope**: Document participating trial networks/users, pilot duration, support/escalation channel, defined reconciliation intervals, minimum personal data collection, and clear exit/rollback criteria (**no premature public commercial launch**).
- [ ] **Canary Login Page Rollout (`LP-03`, `LP-04`, `LP-07`)**:
  - Deploy **one canary per qualified RouterOS/profile combination** with explicit owner consent before any bounded expansion.
  - Exclude unknown or unauthorized targets; **halt expansion immediately** if any defect or drift occurs.
  - Record per-network actual status (`DEPLOYED` / `VERIFIED` / `SKIPPED` / `FAILED` / `RESTORED`), observed local & unified auth results, and partner feedback on widget placement and intact original pages.
- [ ] **Pilot Log & Exit Criteria**: Zero unresolved P0/P1 incidents, zero imbalanced journal entries, and recorded operator/customer speed, roaming, and finance feedback.

#### Pilot Risk, Incident & Blocked-Gate Register (`28.6`–`28.10`)
| Gate / Risk ID | Canonical Step(s) | Current Status | Concrete Blocker / Stop Condition |
|---|---|---|---|
| `P28-GATE-FINANCE` | `28.6` | `OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED` | Approved commercial/trial tariff & commission rates (`ADR-009`/`ADR-010`) and real pilot serving-network usage events required before live source-to-ledger reconciliation sign-off. |
| `P28-GATE-SETTLE` | `28.7` | `EXTERNAL_QUALIFICATION_BLOCKED` | Two live trial partner accounts on the deployed VPS required to verify cross-partner `403` isolation, Chromium Arabic RTL PDF/XLSX export totals, archive immutability, and `RECORD_ONLY_NO_AUTO_TRANSFER` settlement lifecycle. |
| `P28-GATE-LOAD` | `28.8` | `EXTERNAL_QUALIFICATION_BLOCKED` | Approved Phase 26 VPS + representative authorization/300s-interim/report workload required to capture live `p95`, CPU/RAM, MariaDB buffer-pool hit rate, and queue lag against `23.8`/`26.1` thresholds. |
| `P28-GATE-RECOVERY` | `28.9` | `EXTERNAL_QUALIFICATION_BLOCKED` / `OWNER_DECISION_REQUIRED` | Live Google Drive OAuth (`drive.file`), independent owner recovery key, isolated recovery host, and real signed updater/PITR drill required to measure `RPO <= 900s` & `RTO <= 3600s`. |
| `P28-GATE-PILOT` | `28.10` | `OWNER_DECISION_REQUIRED` / `EXTERNAL_QUALIFICATION_BLOCKED` | Explicit owner pilot authorization, consented participating networks/routers, agreed support channel, duration, and stop conditions required before starting canary rollout; zero pilot traffic or commercial launch permitted beforehand. |

---

### 3.3 Field Finding Triage & Regression Resolution (Step 28.11)
- [ ] Classify all pilot/field findings by severity/risk and RouterOS/hardware version.
- [ ] Perform root-cause investigation before modifying source code or templates; strictly preserve local network coexistence, quota accounting, and double-entry financial invariants (stop any unapproved scope expansion).
- [ ] Apply fixes via authorized PR, update compatibility matrices/docs, and **re-run all affected CI and field checks on the exact new candidate SHA** (never reuse stale green results).

---

### 3.4 Beta & Release Candidate (RC) Qualification & Packaging Gate (Step 28.12 — `OD-20261220 [B]`, `OD-20261220-HOTSPOT` `LP-01`–`LP-07`)
Build **Beta** then **Release Candidate (RC)** only after required CI checks and real field gates pass on the exact candidate commit SHA. Record exact commit SHA, release artifact SHA-256 digests, `hotspot-templates.sha256`, qualified RouterOS v6/v7 versions, known limitations, and the integrated `LP-01`–`LP-07` acceptance matrix below (**missing hardware evidence is never labeled successful; missing coverage requires an explicit owner scope decision without waiving financial/security safety**):

| Requirement / Gate | Evidence Scope | Required Proof Before RC Sign-Off | Current Status |
|---|---|---|---|
| **`LP-01` Admin Menu, Tabs & Router-Detail Controls** | SPA + Backend RBAC | Verified UI/API + shared router-detail controls (`Phase21Part4.spec.ts` / `LoginPagesAndBackupPanels.spec.ts`) | `VERIFIED_LOCALLY_CI_PENDING` |
| **`LP-02` Branded Router-Local Unified Page & Single Button** | Physical v6/v7 Captive Portal | Observed Android/iOS/Windows captive portal + zero CDN + local return/status (`28.1`, `28.5`) | `PENDING_PHYSICAL_PILOT` |
| **`LP-03` Consent, Immutable Original Backup & Scope** | Physical v6/v7 Connector | Verified `ORIGINAL_BASELINE` + `PRE_OPERATION` snapshots, zero secrets, explicit consent (`27.3`, `28.5`) | `PENDING_PHYSICAL_PILOT` |
| **`LP-04` Honest Per-Target Status, Drift & Partial Fleet** | Monitoring + Failure Drill | Observed `VERIFIED`/`FAILED`/`DRIFT_DETECTED`/`NEEDS_INTERVENTION` (`28.9`, `28.10`) | `PENDING_PHYSICAL_PILOT` |
| **`LP-05` Safe Removal, Restore Previous & Restore Original** | Physical v6/v7 Recovery | Verified SHA-256 match to original & intact local login after rollback (`28.5`, `28.9`) | `PENDING_PHYSICAL_PILOT` |
| **`LP-06` Sandboxed Preview, Redaction & Zero Shell Proxy** | Security Review + CI | Verified `<iframe sandbox="">` + `SecretRedactor::redactText()` + `23.4` audit | `VERIFIED_LOCALLY_CI_PENDING` |
| **`LP-07` Real Local/Unified Auth, Outage & Compatibility** | Physical v6/v7 Matrix | Per-model v6/v7 pass/skip matrix; unverified targets remain explicitly blocked (`27.9`, `28.5`, `28.10`) | `PENDING_PHYSICAL_PILOT` |
| **`OD-20261220 [B]` Production Backup & RPO/RTO Proof** | Isolated Recovery Host + Live Drive | Measured `RPO <= 15m`, `RTO <= 60m`, independent key, `<=20` snapshots + `<=15m` binlogs (`26.7`, `28.9`) | `PENDING_PROVIDER_AND_VPS` |
