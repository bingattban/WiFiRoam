# Wi-Fi Roam (تجوال واي فاي) — FreeRADIUS Integration & Phase 07.9 PoC Specification

**Phase:** 04 — Software Architecture Design (Steps 04.7, 04.8)  
**Version:** 1.3.0  
**Date:** 2026-12-23  
**Upstream Reference:** FreeRADIUS `v3.2.x` (upstream stable `3.2.11`, GPL-2.0 standalone daemon; current `infra/freeradius/Dockerfile` pin `3.2.6-alpine` tracked for upgrade/CVE-2024-3596 verification in `docs/REFERENCE_ANALYSIS.md` §2.3)  
**Governing Decisions:** `A09`, `A13`, `A18`, `A19`, `A20`, `A21`, `A23`, `A40`, `OD-20261220` (`300s` Interim-Update)

---

## 1. Integration Architecture (`rlm_rest` Boundary)

FreeRADIUS runs as a standalone daemon and communicates with the Laravel Modular Monolith strictly over an authenticated loopback/private HTTP interface (`rlm_rest`). **Zero GPL code is embedded into Laravel.**

| RADIUS Phase | FreeRADIUS Section | Laravel Internal Endpoint (`backend/routes/api.php`) | Execution Mode |
| :--- | :--- | :--- | :--- |
| Authorize / Credential Check | `authorize` | `POST /internal/radius/authorize` | **Synchronous** (`< 1500 ms` budget; never waits on billing queues) |
| Accounting (Start/Interim/Stop) | `accounting` | `POST /internal/radius/accounting` | **Synchronous Ack** + Durable DB persistence + Outbox async billing |
| Disconnect / CoA Result | Outbound `radclient` / CoA | `POST /internal/radius/disconnect-result` | **Bounded Synchronous** (handover) + Async audit/retry log |

### Security Hardening on the RADIUS Boundary
- FreeRADIUS listens **only** on the private WireGuard/VPN interface (never exposed to the public Internet).
- Every NAS has a unique high-entropy `secret` stored encrypted at rest and mapped to its verified `router_id` / `network_id` / `partner_id`.
- `require_message_authenticator = yes` enforced for all RADIUS clients (CVE-2024-3596 BlastRADIUS mitigation, `A40`).
- Internal `rlm_rest` HTTP calls bind strictly to `127.0.0.1` with a high-entropy bearer token (`X-Radius-Internal-Token`).

---

## 2. Credential Modes & Authentication Protocol Handling (`A13`)

| Credential Mode | Captive Portal Input | FreeRADIUS Handling | Empty-Password Guard |
| :--- | :--- | :--- | :--- |
| `CODE_ONLY` | Voucher code as `User-Name` (MikroTik sends code as password or configured login template) | Laravel verifies voucher is explicitly `credential_mode = CODE_ONLY`; returns `Cleartext-Password` / `Auth-Type` matching MikroTik login contract | **Strict:** Non-`CODE_ONLY` vouchers always reject empty passwords |
| `EQUAL_CREDENTIALS` | `User-Name == voucher_code`, `User-Password == voucher_code` | Standard PAP/CHAP verification against stored credential | Rejected if password missing or mismatched |
| `DISTINCT_CREDENTIALS` | Separate `User-Name` and `User-Password` | Standard PAP/CHAP verification against stored credential | Rejected if password missing or mismatched |

> **Device-Dependent Assumption (`VERIFY IN PHASES 07.9, 15 & 27–28`):** MikroTik HotSpot login templates vary between PAP, HTTP-CHAP, and MAC-cookie logins. If HTTP-CHAP is enabled on MikroTik, FreeRADIUS requires a recoverable cleartext credential (encrypted at rest in `vouchers.secret_encrypted`) to compute the CHAP MD5 challenge; if PAP over encrypted VPN is enforced, salted hash verification suffices. Both paths are verified in Phase 07.9 and confirmed on physical RouterOS v6/v7 hardware in Phases 15 & 27–28.

---

## 3. RADIUS Attributes & Correlation Contract

### 3.1 Inbound Request Attributes (Required)
- `User-Name`, `NAS-IP-Address` / `NAS-Identifier`, `Calling-Station-Id` (client MAC), `Called-Station-Id` (HotSpot server name)
- `Acct-Status-Type` (`Start`, `Interim-Update`, `Stop`, `Accounting-On`, `Accounting-Off`)
- `Acct-Session-Id`, `Acct-Unique-Session-Id`
- `Acct-Input-Octets`, `Acct-Input-Gigawords`, `Acct-Output-Octets`, `Acct-Output-Gigawords` (64-bit byte assembly)
- `Acct-Session-Time`, `Acct-Terminate-Cause`, `Event-Timestamp`

### 3.2 Outbound `Access-Accept` Reply Attributes
- `Class`: Signed opaque correlation token (`wfr:<reservation_uuid>:<hmac_short>`) echoed back by the NAS in all subsequent Accounting packets to eliminate session ambiguity.
- `Session-Timeout`: Remaining safely available connected seconds capped by `expires_at_utc - now_utc` (`A20`).
- `Acct-Interim-Interval`: **Mandatory `300` seconds (5 minutes)** on every supported RouterOS v6/v7 unified HotSpot integration (`OD-20261220`). This is strictly the accounting reporting cadence — **not** the local enforcement interval or permission to overrun reserved quota.
- `Mikrotik-Total-Limit` & `Mikrotik-Total-Limit-Gigawords`: Remaining safely available total bytes (upload + download, 64-bit split: low 32 bits + high 32 bits) (`A19`, `A09`).
- `Mikrotik-Rate-Limit`: Configured upload/download speed profile from `package_version` (e.g., `4M/10M`).

> **Device-Dependent Assumption (`VERIFY IN PHASES 15 & 27–28`):** Verify exact 64-bit `Mikrotik-Total-Limit` + `Mikrotik-Total-Limit-Gigawords` enforcement above 4 GB, `Acct-Interim-Interval = 300`, and CoA `Disconnect-Request` (`UDP 3799`) on both **physical RouterOS v6** and **physical RouterOS v7** devices.

---

## 4. Mandatory Phase 07.9 Executable PoC Plan & Protocol Fixtures (Step 04.8)

Before any production feature module is built (Phase 09+), **Phase 07.9** executes an isolated proof of concept using **real MariaDB + real FreeRADIUS 3.2.x + synthetic NAS (`radtest` / `radclient`)** with **100% synthetic test vouchers and zero dependency on production networks or actual customer vouchers**.

### 4.1 Synthetic Protocol Fixtures & Expected Pass Criteria
1. **Fixture 1 — All 3 Credential Modes & Empty-Password Rejection (`A13`):** Synthetic vouchers for `CODE_ONLY`, `EQUAL_CREDENTIALS`, and `DISTINCT_CREDENTIALS` succeed via `radtest` with zero customer user row; empty or mismatched password on `EQUAL_CREDENTIALS`/`DISTINCT_CREDENTIALS` returns `Access-Reject`.
2. **Fixture 2 — Immutable First-Use Activation (`A18`):** Failed auth leaves `activated_at_utc = NULL`; first `Access-Accept` sets `activated_at_utc` once; subsequent auth preserves the exact original timestamp.
3. **Fixture 3 — 64-Bit Reply Attributes & `300s` Interim Interval (`A19`, `OD-20261220`):** Synthetic `10 GB` (`10,000,000,000` bytes) voucher returns exact `Mikrotik-Total-Limit = 1410065408`, `Mikrotik-Total-Limit-Gigawords = 2` (`2 * 2^32 + 1410065408 = 10,000,000,000`), and `Acct-Interim-Interval = 300`.
4. **Fixture 4 — Cumulative Delta & Duplicate/Repeated Accounting Reports (`A23`):** Sequence of `radclient` packets (`100 MB -> 150 MB -> 150 MB duplicate -> 200 MB Stop`) results in exact `200,000,000` accepted bytes with zero double debit.
5. **Fixture 5 — Concurrent Login & Global Single-Session Lock (`A21`):** Two parallel `radtest` calls for the same voucher result in exactly 1 `Access-Accept` and 1 `Access-Reject` (or controlled handover) — zero double grants.
6. **Fixture 6 — `3 + 2 + 5 GB` Multi-Network Roaming & Exhaustion Rejection (`A01`, `A19`):** Single synthetic `10 GB` voucher consumes `3 GB` on synthetic NAS-A (`7 GB` left), `2 GB` on synthetic NAS-B (`5 GB` left), and `5 GB` on synthetic NAS-C (`0` left); any subsequent `Access-Request` returns `Access-Reject` (`VOUCHER_EXHAUSTED`).
7. **Fixture 7 — Fail-Closed Outage (`A09`):** Stopping the Laravel REST endpoint causes FreeRADIUS to return `Access-Reject` immediately rather than granting unverified access.
8. **Fixture 8 — CoA / `Disconnect-Request` & Timeout Handling (`A21`, `A22`):** Synthetic `radclient` / mock NAS exercises `ACK` (session closed cleanly, handover unblocked), `NAK`, and `TIMEOUT` (prior session transitions to `UNCERTAIN` with `recovery_grant_hold`, blocking new grants fail-closed).

> **Isolated Executable Kit & Ch. 53 Scope Limit:** The synthetic PoC harness lives in `infra/poc-radius-07-9/` (`run_poc.sh`, `poc_rest_server.php`, `freeradius_conf/radiusd.conf`) with zero dependency on production networks or real customer vouchers. Per `v4.0 Ch. 53`, Level 1 synthetic PoC results validate protocol framing only and **never** substitute for independent RouterOS v6 vs. v7 physical capability qualification (Level 3, Phases 15 & 27–28).

### 4.2 Evidence-Level Distinctions (Strict Honesty Gate)
| Evidence Level | Environment | What It Proves | What It Does NOT Prove |
| :--- | :--- | :--- | :--- |
| **Level 1 — Isolated Local PoC (Phase 07.9)** | Real MariaDB + Real FreeRADIUS 3.2.x + synthetic NAS (`radtest`/`radclient`) | Wire-protocol RADIUS framing, 3 credential modes, 64-bit attributes, `300s` interim reply, dedup, concurrency lock, `3+2+5 GB` & fail-closed rejection | Real MikroTik RouterOS v6/v7 firmware quirks, CHAP/HotSpot template rendering, or physical VPN/CoA behavior |
| **Level 2 — Optional Virtualized CHR (If Available)** | MikroTik CHR VM + FreeRADIUS + MariaDB | RouterOS v7 virtualized HotSpot/RADIUS/WireGuard behavior | Physical RouterOS v6 hardware, real WAN/ISP coexistence, or physical flash storage behavior |
| **Level 3 — Physical Hardware Lab & Pilot (Phases 15, 27–28)** | Physical MikroTik RouterOS v6 & v7 routers + consented pilot networks | End-to-end production-grade qualification (VPN, CoA `3799`, local coexistence, router-local Login Page delivery, live roaming) | Never claimed from Level 1 or Level 2 runs |
