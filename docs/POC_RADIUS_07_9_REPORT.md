# Phase 07.9 Executable RADIUS Protocol Proof Report

**Date Executed:** 2026-12-19 (UTC)  
**Harness Location:** `infra/poc-radius-07-9/` (disposable PoC — retired prior to production AAA module implementation in Phase 12–13)  
**Real Services Executed:**
- **FreeRADIUS:** `3.2.1` (`/usr/sbin/freeradius` with `rlm_rest` + `rlm_always`, listening on `127.0.0.1:18120` auth / `127.0.0.1:18130` acct)
- **MariaDB:** `10.11.19` InnoDB (`wifi_roam_poc` isolated schema on `127.0.0.1:3307`)
- **RADIUS Client:** `radclient` (`freeradius-utils 3.2.1`)
- **REST Bridge:** PHP `8.2.37` disposable `poc_rest_server.php` over `127.0.0.1:18089`

---

## 1. Verified Executable Results (Real Protocol + Real MariaDB)

| Fixture | Invariant | Command / Scenario | Observed Result | Status |
| :--- | :--- | :--- | :--- | :--- |
| **F1a** | `A13` | `DISTINCT_CREDENTIALS` with empty password | `Access-Reject` | **PASS** |
| **F1b** | `A18` | Failed login must not activate voucher | `activated_at_utc = NULL` in MariaDB | **PASS** |
| **F1c** | `A13` | `CODE_ONLY` direct guest login (no user row) | `Access-Accept` | **PASS** |
| **F1d** | `A13`, `A19` | `DISTINCT_CREDENTIALS` valid login for 10 GB (`10,000,000,000` bytes) | `Access-Accept`, `Mikrotik-Total-Limit = 1410065408`, `Mikrotik-Total-Limit-Gigawords = 2` | **PASS** |
| **F2** | `A21` | Concurrent login on `NAS-B` while `ACTIVE` on `NAS-A` | `Access-Reject` enforced by MariaDB `UNIQUE(active_guard_voucher_id)` | **PASS** |
| **F3** | `A23` | Interim `100 MB` -> `150 MB` -> `150 MB` (dup) -> Stop `200 MB` | Exact `confirmed_bytes_consumed = 200000000` bytes | **PASS** |
| **F4** | `A18`, `A19`, `A21` | Sequential roaming `NAS-A (3 GB) + NAS-B (2 GB) + NAS-C (5 GB)` -> 4th login | Exact `10000000000` bytes, immutable `activated_at_utc = 2026-12-19 12:55:43.216114`, 4th login `Access-Reject` | **PASS** |
| **F5** | `A09` | Stop REST backend during active FreeRADIUS | Immediate fail-closed `Access-Reject` | **PASS** |

---

## 2. Explicit Scope Boundaries & Unverified Hardware Assumptions (Step 07.10)

- **Real / Verified in Phase 07.9:** FreeRADIUS `rlm_rest` JSON request/response contract, 64-bit MikroTik reply attribute splitting, MariaDB InnoDB `FOR UPDATE` + generated-column single-session uniqueness constraint, cumulative delta idempotency, immutable first-use timestamp, and fail-closed outage behavior.
- **Simulated in Phase 07.9:** NAS clients were simulated via local `radclient` packets rather than physical MikroTik RouterOS hardware or CHR instances.
- **Unverified / Deferred to Phase 15 & Phases 27–28 (Physical Hardware Required):**
  1. Real MikroTik **RouterOS v6** encrypted VPN tunnel selection (IPsec/IKEv2 vs. L2TP/IPsec) and CoA `Disconnect-Request` UDP `3799` responsiveness.
  2. Real MikroTik **RouterOS v6 & v7** 64-bit `Mikrotik-Total-Limit` + `Mikrotik-Total-Limit-Gigawords` enforcement above `4 GiB`.
  3. Real MikroTik Hotspot `/radius` `domain=` ordering and coexistence with local Hotspot Users, User Manager, and local FreeRADIUS (`A06`, `A07`).
  4. HTTP-CHAP vs. PAP login template credential handling on partner captive portals.
