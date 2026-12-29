# Phase 07.9–07.10 Executable RADIUS Protocol Proof & Resolution Report

**Version:** `1.3.0` (Audited against Roadmap v2.3, `OD-20261220`, `OD-20261220-HOTSPOT` `LP-02`/`LP-07`, Safety Addendum `Ch. 53`, and Implementation Guide EN v1.4)  
**Original Proof Executed:** 2026-12-19 (UTC) | **Audit & Resolution Updated:** 2026-12-23 (UTC)  
**Harness Location:** `infra/poc-radius-07-9/` (disposable PoC fixture — **retired from runtime**; zero production imports; production AAA & Quota live exclusively in `backend/app/Modules/RadiusGateway/`, `backend/app/Modules/Roaming/`, and `backend/app/Modules/UsageAccounting/`)  

**Real Services Executed in Phase 07.9:**
- **FreeRADIUS:** `3.2.1` (`/usr/sbin/freeradius` with `rlm_rest` + `rlm_always`, listening on `127.0.0.1:18120` auth / `127.0.0.1:18130` acct)
- **MariaDB:** `10.11.19` InnoDB (`wifi_roam_poc` isolated schema on `127.0.0.1:3307`)
- **RADIUS Client:** `radclient` (`freeradius-utils 3.2.1`)
- **REST Bridge:** PHP `8.2.37` disposable `infra/poc-radius-07-9/poc_rest_server.php` over `127.0.0.1:18089`

---

## 1. Verified Executable Results (Real FreeRADIUS + Real MariaDB)

| Fixture | Invariant | Command / Scenario | Observed Result | Evidence Tier | Status |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **F1a** | `A13`, `A15` | `DISTINCT_CREDENTIALS` with empty password / wrong secret | `Access-Reject` | Real FreeRADIUS + MariaDB | **PASS** |
| **F1b** | `A18` | Failed login must not activate voucher | `activated_at_utc = NULL` in MariaDB | Real FreeRADIUS + MariaDB | **PASS** |
| **F1c** | `A13`, `A15` | `CODE_ONLY` direct guest login (no user account row) | `Access-Accept` | Real FreeRADIUS + MariaDB | **PASS** |
| **F1d** | `A13`, `A15`, `A19` | `DISTINCT_CREDENTIALS` valid login for 10 GB (`10,000,000,000` bytes) | `Access-Accept`, `Mikrotik-Total-Limit = 1410065408`, `Mikrotik-Total-Limit-Gigawords = 2` | Real FreeRADIUS + MariaDB | **PASS** |
| **F2** | `A21` | Concurrent login on `NAS-B` while `ACTIVE` on `NAS-A` | `Access-Reject` enforced by MariaDB `UNIQUE(active_guard_voucher_id)` | Real FreeRADIUS + MariaDB | **PASS** |
| **F3** | `A23` | Interim `100 MB` -> `150 MB` -> `150 MB` (dup) -> Stop `200 MB` | Exact `confirmed_bytes_consumed = 200000000` bytes (idempotent, zero double debit) | Real FreeRADIUS + MariaDB | **PASS** |
| **F4** | `A18`, `A19`, `A21` | Sequential roaming `NAS-A (3 GB) + NAS-B (2 GB) + NAS-C (5 GB)` -> 4th login on `NAS-D` | Exact `10000000000` bytes, immutable `activated_at_utc = 2026-12-19 12:55:43.216114`, 4th login `Access-Reject` | Real FreeRADIUS + MariaDB | **PASS** |
| **F5** | `A08`, `A09` | Stop REST backend during active FreeRADIUS | Immediate fail-closed `Access-Reject` for new unified logins | Real FreeRADIUS + MariaDB | **PASS** |

---

## 2. Accounting Interval Clarification (`OD-20261220`)

In accordance with binding owner decision **`OD-20261220`**:
- **`Acct-Interim-Interval = 300` seconds (5 minutes)** is configured and qualified on each supported RouterOS v6/v7 unified HotSpot integration.
- **Reporting Cadence Only (Not Enforcement):** The 5-minute interim interval is strictly a periodic telemetry/accounting reporting cadence—it is **not** the router's local quota enforcement interval and **never** grants permission to overrun the reserved quota (`Mikrotik-Total-Limit` / `Mikrotik-Total-Limit-Gigawords` + `Session-Timeout` remain locally enforced by the serving MikroTik router at packet/second granularity).
- **Authoritative Central Updates & Handover Safety:** The central authoritative remaining quota is updated exclusively from authenticated cumulative `upload + download` deltas per serving network. `Accounting-Start` and `Accounting-Stop` are processed promptly, and duplicate, delayed, or missing observations are reconciled idempotently without double debit. On cross-network handover, a new grant is issued **only after** the previous active grant is safely resolved (`STOPPED` / `EXPIRED` / reconciled).
- **Zero Impact on Local Vouchers:** Independent local partner vouchers (Hotspot Users, User Manager, local FreeRADIUS) are completely unaffected by central interim reporting or central outage.

---

## 3. Local vs. Unified Auth Paths & Representative HotSpot Template Qualification (`OD-20261220-HOTSPOT` | `LP-02`, `LP-07`)

### 3.1 Security Proof Rule (No Widget / Prefix Assumption)
- **A login button, HTML form field, or username prefix alone is NEVER proof of actual RADIUS routing or trusted NAS identity.**
- Production qualification requires proving actual RADIUS packet routing and trusted NAS identity (`NAS-IP-Address` / `NAS-Identifier` + per-NAS shared secret over encrypted WireGuard v7 or validated IPsec v6 VPN tunnel) on real RouterOS v6/v7 profiles.

### 3.2 Qualified vs. Unresolved Auth Paths & HotSpot Requirements
| Auth Path / Target | Current Evidence Status | What Is Verified Now | What Remains Pending (Physical Hardware Required) |
| :--- | :--- | :--- | :--- |
| **Central Unified Guest Modes (`CODE_ONLY`, `SAME_AS_USERNAME`, `DISTINCT_CREDENTIALS`)** | **Software / Protocol Verified** | Real FreeRADIUS `rlm_rest` + MariaDB `10.11.19` PoC (`F1a`–`F5`) + `46` PHPUnit test files (`158` `test_*` methods, CI-executed on MariaDB `10.11.19`) | End-to-end credential submission from physical RouterOS v6/v7 captive portal (`HTTP-CHAP` vs `PAP`) |
| **Central Outage Fail-Closed (`A08`, `A09`)** | **Simulated / Software Verified** | Stopping REST bridge yields immediate `Access-Reject` (`F5`) | Physical lab outage test proving local HotSpot logins continue uninterrupted while new unified logins fail closed |
| **Local HotSpot Users / User Manager / Local FreeRADIUS Coexistence (`A07`, `LP-02`)** | **Unresolved — Pending Hardware** | Configuration templates (`infra/network/vpn/mikrotik-*.rsc.template` & `hotspot/v1/`) and `verify-templates.sh` syntax/static checks | Live RouterOS v6 & v7 coexistence proof showing original local page & local auth untouched |
| **Router-Hosted Unified Login Page (`LP-02`, `LP-07`)** | **Templates & Service Verified Locally; Device Pending** | Router-local HTML templates, `HotspotLoginPageManagementTest`, `LoginPagesAndBackupPanels.spec.ts` | Physical RouterOS v6 & v7 rendering, single unified-card button routing, zero dependency on central web page or account/app, and safe rollback/restore |

### 3.3 Requirements Carried Forward to Router-Hosted Page & RouterOS v6/v7 Compatibility Matrix
1. **Router-Local Delivery:** Unified login page files must be hosted locally on the MikroTik router (never redirecting guests to a central web server for login, and never requiring an account or mobile app).
2. **Original Local Page Preservation:** The partner's original local HotSpot login page and local authentication path must remain intact; only a single reversible unified-card button is added to open the router-local unified page.
3. **Target Matrix Tracking:** All RouterOS v6 and v7 compatibility targets and unsupported/blocked combinations are tracked explicitly in `docs/COMPATIBILITY_MATRIX.md` and `docs/PHASE_15_PHYSICAL_QUALIFICATION_MATRIX.md` (`BLOCKED` / `DEFERRED` until physical hardware evidence is recorded).

---

## 4. Step 07.10 Resolution, Spike Retirement & Gate Separation

### 4.1 Retirement of Disposable Spike Logic (Zero Competing Quota Engines)
- **`infra/poc-radius-07-9/poc_rest_server.php`** and **`infra/poc-radius-07-9/schema.sql`** are retired as non-production historical proof artifacts. They are **not** referenced by `backend/`, `docker-compose.yml`, `docker-compose.prod.yml`, or `release.yml`.
- **Single Authoritative Engine:** All production authentication, reservation, quota accounting, and handover logic runs exclusively in `backend/app/Modules/RadiusGateway/`, `backend/app/Modules/Roaming/`, and `backend/app/Modules/UsageAccounting/` backed by the 33 authoritative MariaDB migrations.
- **Retained Reusable Fixtures:** Reusable deterministic protocol fixtures live in `backend/tests/Support/SyntheticRoamingFixtures.php` and `infra/freeradius/verify_protocol_slice.sh`.

### 4.2 PoC Finding-to-Resolution Mapping
| Finding / Risk from Phase 07.9 | Verified Design Resolution | Updated Reference / Gate | Software vs. Hardware Verification Boundary |
| :--- | :--- | :--- | :--- |
| **64-bit Data Limit (> 4 GiB)** | Split integer bytes into `Mikrotik-Total-Limit` (low 32-bit) + `Mikrotik-Total-Limit-Gigawords` (high 32-bit) | `docs/RADIUS.md`, `docs/DATABASE.md` §1, `ADR-005` | **Phase 15:** Protocol/unit verified (`F1d`, PHPUnit); **Phases 27–28:** Physical RouterOS v6 & v7 >4 GiB cutoff check |
| **Concurrent Multi-NAS Race (`A21`)** | MariaDB `InnoDB` `SELECT ... FOR UPDATE` + generated `STORED` column `UNIQUE(active_guard_voucher_id)` | `docs/DATABASE.md` §3, `docs/TESTING.md`, `ADR-004` | **Phase 15:** Real MariaDB concurrency tests (`F2`, PHPUnit); **Phases 27–28:** Multi-router live roaming pilot |
| **300s Interim Accounting & Replay (`OD-20261220`, `A23`)** | `Acct-Interim-Interval = 300s` reporting only; idempotent cumulative deltas via `raw_accounting_observations` | `docs/BUSINESS_RULES.md` §4, `docs/RADIUS.md`, `OD-20261220` | **Phase 15:** Real MariaDB idempotency tests (`F3`, PHPUnit); **Phases 27–28:** Live RouterOS v6/v7 300s interim cadence |
| **RouterOS v6 vs. v7 Transport & CoA (`A05`, `A06`)** | WireGuard (v7) and validated encrypted IPsec/IKEv2 adapter (v6); CoA UDP `3799` over VPN only | `docs/MIKROTIK.md`, `docs/COMPATIBILITY_MATRIX.md`, `ADR-006` | **Phase 15:** Template & software adapter verification; **Phases 27–28:** Physical v6 & v7 VPN + CoA UDP `3799` qualification |
| **Local vs. Unified HotSpot Coexistence & Login Page (`A07`, `LP-02`, `LP-07`)** | Trusted NAS identity + isolated unified `/radius` profile; router-local unified page; immutable pre-change original backup | `docs/MIKROTIK.md`, `docs/COMPATIBILITY_MATRIX.md`, `ADR-014` | **Phase 15:** Service/UI/template checks (`PHPUnit`, `Vitest`, `verify-templates.sh`); **Phases 27–28:** Physical v6 & v7 local coexistence, outage & restore drill |

### 4.3 Explicit Gate Separation (Honesty Boundary)
- **Real / Verified Locally (Phase 07.9–07.10 & Phase 15 Software Slice):** FreeRADIUS `3.2.1` `rlm_rest` JSON contract, 64-bit MikroTik attribute splitting, MariaDB `10.11.19` InnoDB `FOR UPDATE` + single-session uniqueness constraint, cumulative delta idempotency, immutable first-use timestamp, fail-closed REST outage behavior, plus `46` PHPUnit (`158` `test_*` methods) & `12` Vitest (`36` cases) software suites (note: live FreeRADIUS/MariaDB re-execution is `EXTERNAL_BLOCKED` in offline sandboxes without daemons; physical RouterOS v6/v7 hardware qualification per Safety Addendum `Ch. 53` remains independently gated).
- **Simulated Locally:** NAS packets were sent via `radclient` rather than physical MikroTik RouterOS hardware or CHR instances.
- **Deferred to Phases 27–28 (Physical Hardware & Pilot Qualification — Not Yet Claimed):** Real MikroTik RouterOS v6 & v7 VPN/CoA responsiveness, real >4 GiB router-side cutoff enforcement, real `/radius` `domain=` coexistence with local Hotspot Users / User Manager / local FreeRADIUS, real HTTP-CHAP vs. PAP login template credential handling, and live router-hosted Login Page deployment/restore drills.
