# Wi-Fi Roam (تجوال واي فاي) — FreeRADIUS Integration & Phase 07.9 PoC Specification

**Phase:** 04 — Software Architecture Design (Steps 04.7, 04.8)  
**Version:** 1.0.0  
**Date:** 2026-12-19  
**Upstream Reference:** FreeRADIUS `v3.2.x` (verified stable `3.2.11`, GPL-2.0 standalone daemon)

---

## 1. Integration Architecture (`rlm_rest` Boundary)

FreeRADIUS runs as a standalone daemon and communicates with the Laravel Modular Monolith strictly over an authenticated loopback/private HTTP interface (`rlm_rest`). **Zero GPL code is embedded into Laravel.**

| RADIUS Phase | FreeRADIUS Section | Laravel Internal Endpoint | Execution Mode |
| :--- | :--- | :--- | :--- |
| Authorize / Credential Check | `authorize` | `POST /internal/radius/authorize` | **Synchronous** (`< 1500 ms` budget) |
| Post-Auth (Accept/Reject) | `post-auth` | `POST /internal/radius/post-auth` | **Synchronous** (lightweight telemetry/confirmation) |
| Accounting (Start/Interim/Stop) | `accounting` | `POST /internal/radius/accounting` | **Synchronous Ack** + Durable DB persistence + Outbox async billing |
| Disconnect / CoA | Outbound `radclient` / CoA | Initiated by `CoaControl` module | **Bounded Synchronous** (handover) + Async retry log |

### Security Hardening on the RADIUS Boundary
- FreeRADIUS listens **only** on the private WireGuard/VPN interface (never exposed to the public Internet).
- Every NAS has a unique high-entropy `secret` stored encrypted at rest.
- `require_message_authenticator = yes` enforced for all RADIUS clients (CVE-2024-3596 BlastRADIUS mitigation).
- Internal `rlm_rest` HTTP calls bind strictly to `127.0.0.1` with a high-entropy bearer token (`RADIUS_REST_INTERNAL_TOKEN`).

---

## 2. Credential Modes & Authentication Protocol Handling (`A13`)

| Credential Mode | Captive Portal Input | FreeRADIUS Handling | Empty-Password Guard |
| :--- | :--- | :--- | :--- |
| `CODE_ONLY` | Voucher code as `User-Name` (MikroTik sends code as password or configured login template) | Laravel verifies voucher is explicitly `credential_mode = CODE_ONLY`; returns `Cleartext-Password` / `Auth-Type` matching MikroTik login contract | **Strict:** Non-`CODE_ONLY` vouchers always reject empty passwords |
| `EQUAL_CREDENTIALS` | `User-Name == voucher_code`, `User-Password == voucher_code` | Standard PAP/CHAP verification against stored credential | Rejected if password missing or mismatched |
| `DISTINCT_CREDENTIALS` | Separate `User-Name` and `User-Password` | Standard PAP/CHAP verification against stored credential | Rejected if password missing or mismatched |

> **Device-Dependent Assumption (`VERIFY IN PHASE 07.9 & 15`):** MikroTik Hotspot login templates vary between PAP, HTTP-CHAP, and MAC-cookie logins. If HTTP-CHAP is enabled on MikroTik, FreeRADIUS requires access to a recoverable cleartext credential (encrypted at rest via application KMS/key in `vouchers.secret_encrypted`) to compute the CHAP MD5 challenge; if PAP over encrypted VPN is enforced, salted hash verification suffices. Both paths will be verified in Phase 07.9 and locked before Phase 11.

---

## 3. RADIUS Attributes & Correlation Contract

### 3.1 Inbound Request Attributes (Required)
- `User-Name`, `NAS-IP-Address` / `NAS-Identifier`, `Calling-Station-Id` (client MAC), `Called-Station-Id` (hotspot server name)
- `Acct-Status-Type` (`Start`, `Interim-Update`, `Stop`, `Accounting-On`, `Accounting-Off`)
- `Acct-Session-Id`, `Acct-Unique-Session-Id`
- `Acct-Input-Octets`, `Acct-Input-Gigawords`, `Acct-Output-Octets`, `Acct-Output-Gigawords` (64-bit byte assembly)
- `Acct-Session-Time`, `Acct-Terminate-Cause`, `Event-Timestamp`

### 3.2 Outbound `Access-Accept` Reply Attributes
- `Class`: Signed opaque correlation token (`wfr:<reservation_uuid>:<hmac_short>`) echoed back by the NAS in all subsequent Accounting packets to eliminate session ambiguity.
- `Session-Timeout`: Remaining safely available connected seconds capped by `expires_at_utc - now_utc` (`A20`).
- `Acct-Interim-Interval`: Configured interim reporting interval (e.g., `300` seconds; configurable).
- `Mikrotik-Total-Limit` & `Mikrotik-Total-Limit-Gigawords`: Remaining safely available total bytes (upload + download, 64-bit split: low 32 bits + high 32 bits) (`A19`, `A09`).
- `Mikrotik-Rate-Limit`: Configured upload/download speed profile from `package_version` (e.g., `4M/10M`).

> **Device-Dependent Assumption (`VERIFY IN PHASE 15`):** Verify exact 64-bit `Mikrotik-Total-Limit` + `Mikrotik-Total-Limit-Gigawords` behavior on both **RouterOS v6** and **RouterOS v7** real hardware (specifically byte-limit enforcement > 4 GB and CoA `Disconnect-Request` UDP port `3799`).

---

## 4. Mandatory Phase 07.9 Executable PoC Specification (Step 04.8)

Before any production feature module is built (Phase 09+), **Phase 07.9** must execute a live proof of concept using **real MariaDB + real FreeRADIUS 3.2.x + `radtest` / `radclient`** (no mocks, per `C26`).

### Required Executable PoC Fixtures & Pass Criteria
1. **Fixture 1 — All 3 Credential Modes (`A13`):** `radtest` succeeds for `CODE_ONLY`, `EQUAL_CREDENTIALS`, and `DISTINCT_CREDENTIALS` without any customer user row, and rejects empty password on `DISTINCT_CREDENTIALS`.
2. **Fixture 2 — Immutable First-Use Activation (`A18`):** Failed auth leaves `activated_at_utc = NULL`; first `Access-Accept` sets `activated_at_utc` once; second auth preserves the exact original timestamp.
3. **Fixture 3 — 64-Bit Reply Attributes (`A19`):** Voucher with `10 GB` (`10,000,000,000` bytes) returns exact `Mikrotik-Total-Limit` (`1410065408`) and `Mikrotik-Total-Limit-Gigawords` (`2`) (`2 * 2^32 + 1410065408 = 10,000,000,000`).
4. **Fixture 4 — Cumulative Delta & Duplicate Accounting (`A23`):** Sequence of `radclient` accounting packets (`100 MB -> 150 MB -> 150 MB dup -> 200 MB Stop`) results in exact `200,000,000` accepted bytes.
5. **Fixture 5 — Global Single-Session Lock (`A21`):** Two parallel `radtest` calls for the same voucher result in exactly 1 `Access-Accept` and 1 `Access-Reject` / controlled handover — zero double grants.
6. **Fixture 6 — Fail-Closed Outage (`A09`):** Stopping the Laravel REST endpoint causes FreeRADIUS to return `Access-Reject` / fail closed immediately rather than granting access.
