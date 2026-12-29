# Wi-Fi Roam — Stage 12 FreeRADIUS & MikroTik RouterOS Integration Qualification Report

**Date:** 2026-12-25 (UTC)  
**Overall Qualification Verdict:** **PASS (ISOLATED LINUX + LIVE FREERADIUS 3.2.1 + MARIADB 10.11) / BLOCKED (ACTUAL ROUTEROS v6/v7 & PHYSICAL FIELD QUALIFICATION)**

---

## 1. Explicit Separation of Qualification Tiers (Acceptance Criteria)

Per Stage 12 Acceptance Criteria, software/protocol qualification and physical field readiness are strictly separated:

| Qualification Tier | Environment Used | Verification Executed | Status |
| :--- | :--- | :--- | :--- |
| **Tier 1 — Simulated RouterOS / Application Integration** | Isolated Linux + Live MariaDB 10.11 + Laravel + Real `radclient` CoA | `Stage12RadiusMikrotikQualificationTest` (3 tests) + `Phase15RealRadclientDisconnectTest` (4 tests) + 10 existing RADIUS/Accounting/Roaming/Coexistence suites (41 tests) = **48 tests, 647 assertions**; `verify-templates.sh`; `radius-rest-json-contract.py` | **PASSED** |
| **Tier 2 — Actual FreeRADIUS 3.2.1 Daemon + Real UDP 1812/1813** | Isolated Linux + **Actual FreeRADIUS 3.2.1** (`/usr/sbin/freeradius`) + **Real `radclient`** (`/usr/bin/radclient`) + Real Laravel `rlm_rest` HTTP gateway + Live MariaDB 10.11 | `infra/freeradius/verify_stage12_customer_roaming.sh` (`freeradius -CX` + 2 independent NAS peers on `127.0.0.1` [v7] & `127.0.0.2` [v6] with distinct per-device RADIUS secrets, wallet->FIFO purchase->64-bit Gigawords roaming->financial entitlements) | **PASSED** |
| **Tier 3 — Actual RouterOS v6 & v7 Devices + Physical Field Qualification** | Physical MikroTik RouterOS v6 & v7 routers (or CHR VMs), live WireGuard (`wg`) / strongSwan IKEv2 tunnels, live CGNAT & Starlink WAN links, two physical Hotspot networks | Not available in isolated Linux sandbox (`wg`, `swanctl`, `qemu`, RouterOS v6/v7 hardware, and Starlink/CGNAT WAN are absent) | **BLOCKED (FIELD-PENDING)** |

> **Field Readiness Statement:** Software, FreeRADIUS 3.2.1, `rlm_rest`, 64-bit Gigawords accounting, CoA `radclient` dispatch, and RouterOS v6/v7 configuration templates are verified. **Physical field readiness is NOT claimed** until Tier 3 hardware and CGNAT/Starlink WAN tests complete in Group G.

---

## 2. Architecture Constraints Compliance Audit

| Architecture Constraint | Verified Implementation / Evidence | Status |
| :--- | :--- | :--- |
| **Centralized AAA & financial management** | FreeRADIUS 3.2.1 delegates Authorize & Accounting to Laravel `/api/internal/radius/*` via `rlm_rest` backed by MariaDB 10.11 (`infra/freeradius/prod/mods-enabled/rest`, `sites-enabled/wifi-roam`). | **VERIFIED** |
| **Local internet exit through serving network** | `mikrotik-v7-wireguard.rsc.template` restricts `allowed-address=10.250.0.1/32` (never `0.0.0.0/0`); `mikrotik-v6-ikev2-ipsec.rsc.template` restricts IPsec policy to `dst-address=10.250.0.1/32`; `nftables-wifi-roam.conf.template` drops VPN-to-VPN and VPN-to-WAN subscriber forwarding. | **VERIFIED** |
| **Hotspot-only scope / Zero PPPoE** | Both RouterOS v6 & v7 templates configure `/radius ... service=hotspot`; repository-wide scan across `infra/network/` and `infra/freeradius/` confirmed **0 PPPoE references** (`Stage12RadiusMikrotikQualificationTest::test_03`). | **VERIFIED** |
| **Prefer WireGuard (v7) + preserve v6 compatibility (IKEv2)** | RouterOS v7 uses WireGuard (`wg-wifiroam`, `mtu=1420`, `persistent-keepalive=25s`); RouterOS v6 uses IKEv2/IPsec (`exchange-mode=ike2`, AES-256/SHA256/MODP2048, `dpd-interval=30s`, NAT bypass). Both passed `NETWORK_TEMPLATES_VERIFICATION_PASS`. | **VERIFIED (Templates)** / **BLOCKED (Live Tunnel)** |

---

## 3. Stage 12 Requirements Traceability (Requirements 1–20)

| Req # | Requirement | Evidence & Execution Result | Status |
| :---: | :--- | :--- | :--- |
| **1–2** | FreeRADIUS config, RouterOS v6 & v7 support & compatibility matrix | `freeradius -CX` (`Configuration appears to be OK`), `radius-rest-json-contract.py` (`OK`), `verify-templates.sh` (`NETWORK_TEMPLATES_VERIFICATION_PASS`), `RadiusGatewayAndMikrotikMappingTest` & `RadiusAccountingDisconnectVpnTest` PASS. | **VERIFIED (Software)** / **BLOCKED (Physical v6/v7)** |
| **3** | Per-device RADIUS secrets & secure NAS identity | `infra/freeradius/prod/clients.conf` enforces per-NAS `/32` unique secrets + `require_message_authenticator = yes` (CVE-2024-3596). Live FreeRADIUS test used distinct `NAS_SECRET_A` (`127.0.0.1`) & `NAS_SECRET_B` (`127.0.0.2`) and rejected spoofed NAS source IP (`Access-Reject` / `NAS_IDENTITY_MISMATCH`). | **VERIFIED** |
| **4–5** | Eligible purchased card auth & rejection of unapproved, unallocated, suspended, exhausted, expired, revoked cards | Live FreeRADIUS 3.2.1 `radclient` UDP tests rejected all 6 ineligible card states with `Access-Reject` and accepted the FIFO-purchased customer card with `Access-Accept`. | **VERIFIED** |
| **6** | Activation occurs exactly once at first successful authorized auth | Verified `activated_at_utc = NULL` & `expires_at_utc = NULL` immediately after FIFO purchase; populated once on Network A first `Access-Accept`; unchanged across handover to Network B (`Stage12RadiusMikrotikQualificationTest::test_01` + live script). | **VERIFIED** |
| **7–8** | Multi-network roaming with unified balance, validity, and limits | 10 GB purchased card authenticated on Network A (RouterOS v7, 6.0 GB consumed), roamed to Network B (RouterOS v6, received exact `Mikrotik-Total-Limit = 4000000000`, 2.0 GB consumed), final remaining balance = `2,000,000,000` bytes (2.0 GB). | **VERIFIED** |
| **9–10** | Accurate upload/download accounting + 64-bit Gigawords rollover | 10 GB grant split into `Mikrotik-Total-Limit-Gigawords = 2` + `Mikrotik-Total-Limit = 1410065408`; live UDP `Interim-Update` & `Stop` with `Acct-Output-Gigawords = 1` + `Acct-Output-Octets = 205032704` + `Acct-Input-Octets = 1500000000` accounted for exact `6,000,000,000` bytes (6.0 GB). | **VERIFIED** |
| **11–12** | Start/Interim/Stop processing + duplicate & out-of-order protection | Live UDP sequence (`Start` -> `Interim 5GB` -> duplicate `Interim 5GB` -> out-of-order `Interim 2GB` -> `Stop 6GB`) produced exact 6.0 GB deduction with zero duplication and zero regression. | **VERIFIED** |
| **13** | Serving-network attribution | Consumption on Network A attributed strictly to Partner A / Network A; consumption on Network B attributed strictly to Partner B / Network B. | **VERIFIED** |
| **14** | Session termination & simultaneous-device restrictions | Competing login on Network B while Network A session active rejected with `Access-Reject` (`GLOBAL_SINGLE_SESSION_CONFLICT`); real `radclient` RFC 5176 CoA/Disconnect verified in `Phase15RealRadclientDisconnectTest` (4/4 PASS). | **VERIFIED** |
| **15 & 17** | Connectivity interruption, reconnection & delayed accounting reconciliation | `Stage12RadiusMikrotikQualificationTest::test_02` verified `Lost-Carrier` delayed `Stop` reconciling positive unbilled 0.5 GB delta idempotently (replay = 0 delta); `SessionStateMachineHandoverRecoveryTest` (4/4 PASS) verified stale sweep & uncertain reservation holds. | **VERIFIED (Software)** / **BLOCKED (Live WAN)** |
| **16** | CGNAT & Starlink-compatible connectivity | Templates include WireGuard `persistent-keepalive=25s` (outbound-initiated NAT pinhole keepalive) and IKEv2 UDP `4500` NAT-T + `dpd-interval=30s`. Live CGNAT/Starlink WAN test requires physical field hardware. | **BLOCKED (Field WAN)** |
| **18** | Financial commission & network entitlement from actual accounting events | Outbox billing processed live FreeRADIUS accounting into `partner_entitlements` & balanced `journal_entries`: Network A (6.0 GB @ 100 YER, 20% comm) = `600.0000` gross / `120.0000` comm / `480.0000` net; Network B (2.0 GB @ 100 YER, 20% comm) = `200.0000` gross / `40.0000` comm / `160.0000` net (and 150 YER / 10% comm in PHPUnit `test_01`). | **VERIFIED** |
| **19–20** | Secret protection & zero real credentials in test artifacts | `verify-templates.sh` confirmed zero live keys/secrets; `verify_stage12_customer_roaming.sh` uses ephemeral synthetic test secrets only and prints zero secrets or plaintext credentials. | **VERIFIED** |

---

## 4. Quality Gates & Artifacts Summary

- **Live FreeRADIUS 3.2.1 Qualification (`infra/freeradius/verify_stage12_customer_roaming.sh`):** **PASS** (all 11 live protocol & financial checks passed).
- **Stage 12 + Real `radclient` CoA PHPUnit (`Stage12RadiusMikrotikQualificationTest` + `Phase15RealRadclientDisconnectTest`):** **PASS — 7/7 tests, 74 assertions**.
- **Full RADIUS / Accounting / Roaming / Coexistence Regression (11 suites):** **PASS — 41/41 tests, 573 assertions**.
- **Laravel Pint:** **PASS — 283 files, 0 issues**.
- **PHPStan Level 5:** **PASS — 0 errors**.
- **Network Template Verification (`infra/network/verify-templates.sh`):** **PASS (`NETWORK_TEMPLATES_VERIFICATION_PASS`)**.
- **RADIUS REST JSON Contract (`infra/tests/radius-rest-json-contract.py`):** **PASS**.
- **New/Updated Files in Stage 12:**
  - `infra/freeradius/verify_stage12_customer_roaming.sh`
  - `backend/tests/Feature/Stage12RadiusMikrotikQualificationTest.php`
  - `docs/STAGE_12_FREERADIUS_MIKROTIK_QUALIFICATION_REPORT.md`
