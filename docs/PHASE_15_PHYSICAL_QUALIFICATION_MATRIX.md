# Wi-Fi Roam (تجوال واي فاي) — Phase 15 Physical Qualification Matrix & Plan (Step 15.9)

**Phase:** 15 — FreeRADIUS and MikroTik Integration (Step 15.9)  
**Governing Baseline:** Technical Specification v2.3 (`A04`–`A22`), `OD-20261220`, `OD-20261220-HOTSPOT` (`LP-02`, `LP-03`, `LP-07`)  
**Status:** Software & FreeRADIUS Protocol Qualified | **Physical MikroTik Hardware Qualification PENDING (Phases 27–28)**

> **Governance Rule (Step 15.9):** Evidence from `radclient`, `radtest`, FreeRADIUS integration tests, or MikroTik CHR does **not** certify physical MikroTik RouterOS hardware models. **No catch-all "supported" flag is permitted** — every target RouterOS model/patch/profile/template combination must carry either real physical hardware evidence or explicit `PENDING_PHYSICAL_QUALIFICATION` / `UNSUPPORTED_BLOCKED` status linked to the Phase 27–28 field release gate.

---

## 1. RouterOS v6 vs. v7 RADIUS, VPN & Accounting Qualification Matrix

| Feature / Invariant | RouterOS v7 (`7.15+` target) | RouterOS v6 (`6.49.x` target) | Software / FreeRADIUS Evidence (Phase 15) | Required Physical Verification (Phases 27–28) |
| :--- | :--- | :--- | :--- | :--- |
| **VPN Control-Plane Transport (`A04`, `A05`, `15.6`)** | WireGuard (`/interface wireguard`, `allowed-address=10.250.0.1/32`, `persistent-keepalive=25s`) | IPsec/IKEv2 (`dst-address=10.250.0.1/32`, AES-256/SHA-256/modp2048) | Verified in `RouterOsConnectorService`, `infra/network/vpn/*`, & `RadiusAccountingDisconnectVpnTest` | Test real tunnel establishment across Yemen ISP NAT/CGNAT & Starlink dual-WAN without touching `0.0.0.0/0` local egress |
| **RADIUS Message-Authenticator (`15.1`–`15.2`)** | `require-message-authenticator=yes` | Omitted (protected inside IPsec VPN + per-NAS secret) | Verified in `infra/freeradius/clients.conf` & `RouterOsConnectorService` | Verify exact RouterOS v7.15+ build syntax and zero auth drops on v6.49.x |
| **RADIUS Interim-Update 300s (`OD-20261220`)** | `radius-interim-update=00:05:00` + `Acct-Interim-Interval=300` | `radius-interim-update=00:05:00` + `Acct-Interim-Interval=300` | Verified in `RadiusGatewayController::authorize()`, `MikrotikAttributeMapper`, `RouterOsConnectorService`, & `verify_protocol_slice.sh` | Confirm physical router honors `300s` reporting cadence (reporting only, never overriding local reserved-quota enforcement) and reconciles cumulative upload+download deltas without double debit |
| **64-bit Data Limit Enforcement (`A09`, `A17`, `A19`)** | `Mikrotik-Total-Limit` + `Mikrotik-Total-Limit-Gigawords` | `Mikrotik-Total-Limit` + `Mikrotik-Total-Limit-Gigawords` | Verified 10 GB (`2` gigawords + `1,410,065,408` low octets) via `MikrotikAttributeMapper` & live FreeRADIUS `radclient` | Verify real Hotspot cuts off subscriber at exact limit (> 4 GiB rollover) on physical RB1100AHx4 / hEX / CCR models |
| **Rate-Limit, Unlimited Speed & Session-Timeout (`A09`, `A17`, `ADR-012`)** | `Mikrotik-Rate-Limit` (`up/down`, omitted when `unlimited_speed=true`), `Session-Timeout` | `Mikrotik-Rate-Limit` (`up/down`, omitted when `unlimited_speed=true`), `Session-Timeout` | Verified in `MikrotikAttributeMapper` & `RadiusGatewayController::authorize()` | Verify dynamic simple queue creation/removal and clean unlimited-speed behavior without disturbing partner queues |
| **Remote Disconnect / CoA (`A21`, `15.5`)** | `/radius incoming set accept=yes port=3799` | `/radius incoming set accept=yes port=3799` | Verified `RadiusDisconnectAdapter::sendViaRadclient()` (`ACK`, `NAK`, `TIMEOUT`) & conservative `UNCERTAIN` lock (`ACK` alone never releases quota) | Measure real CoA `Disconnect-ACK` -> `Accounting-Stop` latency over VPN; confirm final counters arrive on `Stop` |
| **Accounting During WAN/VPN Interruption & Reboot (`A22`, `13.6`, `14.1`)** | `Accounting-On`/`Off`, Interim-Update retries | `Accounting-On`/`Off`, Interim-Update retries | Verified `NAS_LIFECYCLE` locks open sessions `UNCERTAIN`; `reconcileDeviceReturn` retains locked quota | Pull WAN/VPN cable mid-session & reboot physical router; verify zero double-spend and clean recovery |
| **Local Voucher & Free Credit Coexistence (`A06`, `A07`, `A08`, `15.7`)** | `/ip hotspot user` checked first; `domain=` routing for User Manager / local FreeRADIUS | `/ip hotspot user` checked first; `domain=` routing for User Manager / local FreeRADIUS | Verified namespace collision guard & rollback script in `RouterOsConnectorService` & `CoexistenceAndQualificationTest` | Disconnect central VPN on physical router; prove local paid + free trial vouchers still log in while new unified vouchers fail closed |

---

## 2. HotSpot Login Page Management — Device & Template Capability Matrix (`OD-20261220-HOTSPOT`, `LP-02`, `LP-03`, `LP-07`)

> **Blocking Rule:** Publishing or mutating HotSpot login files is **blocked by default** for any router/profile combination that lacks qualification evidence or uses an unsupported adapter/storage layout (`LoginPageManagementService`).

| Qualification Dimension | RouterOS v7 Target (`7.15+`) | RouterOS v6 Target (`6.49.x`) | Current Status | Required Physical Evidence (Phases 27–28) |
| :--- | :--- | :--- | :--- | :--- |
| **Model & Patch Version Tracking** | Recorded per router (`model`, exact patch version e.g. `7.15.3`) — no wildcard v7 sign-off | Recorded per router (`model`, exact patch version e.g. `6.49.15`) — no wildcard v6 sign-off | `PENDING_PHYSICAL_QUALIFICATION` | Log exact `/system resource print` output for every qualified bench/pilot model |
| **Storage Persistence (`flash/` vs Volatile RAM)** | Verify whether `html-directory` resides on persistent storage (`flash/hotspot` on 16 MB NAND/NOR devices vs `hotspot/` on larger storage) | Verify `flash/hotspot` vs volatile root persistence across reboot | `PENDING_PHYSICAL_QUALIFICATION` | Reboot physical device after `ADD` and verify both `login.html` and `wifi-roam-login.html` survive intact |
| **Multiple HotSpot Profiles / Shared HTML Directory** | Inspect all `/ip hotspot profile` entries sharing the same `html-directory` before patching | Inspect all `/ip hotspot profile` entries sharing the same `html-directory` before patching | `PENDING_PHYSICAL_QUALIFICATION` | Verify shared-directory warning/scoping does not alter unintended partner HotSpot servers |
| **Custom HotSpot Template & Auth Method** | Inspect existing `login.html` form variables (`$(link-login-only)`, `$(chap-id)`, `$(chap-challenge)`, `$(dst)`, `$(error)`) and CHAP/PAP/HTTP-PAP/MAC-cookie behavior | Same template variable & CHAP/PAP/MD5 preservation audit | `SOFTWARE_VERIFIED_PHYSICAL_PENDING` | Test real browser/captive-portal login on Android/iOS/Windows for both local and unified paths without breaking local JS/CHAP |
| **Secure Transfer Adapter (`LP-03`)** | Strictly over established WireGuard VPN tunnel (`10.250.x.x`) via qualified encrypted channel (SFTP / API-SSL over VPN) | Strictly over established IPsec/IKEv2 VPN tunnel (`10.250.x.x`) via qualified encrypted channel | `SOFTWARE_PREFLIGHT_VERIFIED_PHYSICAL_PENDING` | Prove transfer succeeds inside VPN and is blocked/refused on public WAN or plaintext FTP/HTTP |
| **Local Auth Type Coexistence (`LP-02`, `15.7`)** | `LOCAL_HOTSPOT_USERS`, `LOCAL_USER_MANAGER` (`domain=`), `LOCAL_FREERADIUS` (`domain=`) | `LOCAL_HOTSPOT_USERS`, `LOCAL_USER_MANAGER` (`domain=`), `LOCAL_FREERADIUS` (`domain=`) | `SOFTWARE_VERIFIED_PHYSICAL_PENDING` | Prove local paid/free card works during central VPN outage and never creates central usage records |
| **Managed Button Insertion, Hide/Show & 1-Click Rollback (`LP-04`, `LP-06`)** | Immutable encrypted `ORIGINAL_BASELINE` snapshot -> safe marker patch adding 1 managed button linking to separate `wifi-roam-login.html` -> `HIDE`/`SHOW`/`RESTORE_ORIGINAL` | Same immutable snapshot & byte-identical `RESTORE_ORIGINAL` rollback | `SOFTWARE_VERIFIED_PHYSICAL_PENDING` (`HotspotLoginPageManagementTest`) | Execute `ADD` -> `VERIFY` -> `HIDE` -> `SHOW` -> `RESTORE_ORIGINAL` on physical v6 & v7 and verify SHA-256 byte-equality with original `login.html` |

### Explicitly Unsupported / Blocked Deployment Combinations
- **Plaintext public-WAN file transfer** (FTP, HTTP, unencrypted RouterOS API outside VPN): **UNSUPPORTED / BLOCKED**.
- **Unqualified custom templates** missing verifiable form markers or using obfuscated/external CDN scripts (`LP-06`): **BLOCKED** until manually inspected and qualified.
- **Unscoped `LOCAL_USER_MANAGER` or `LOCAL_FREERADIUS`** without an explicit non-empty `radius_realm_prefix` (`domain=`): **BLOCKED** by `RouterOsConnectorService` namespace collision guard.
- **Unpersisted volatile RAM directories** on low-flash models where files vanish on reboot: **BLOCKED** unless relocated to persistent `flash/` storage with partner consent.

---

## 3. Safe Repeatable Physical Qualification Procedure (Phases 27–28 Gate)

1. **Isolated Staging Router First:** Never run first-time onboarding or HotSpot page mutation on a live partner production router; qualify on a dedicated v6.49.x and v7.15+ bench router first.
2. **Pre-Flight Snapshot:** Export `/export file=pre-wifi-roam-backup` and capture immutable `ORIGINAL_BASELINE` HotSpot HTML snapshot before applying any `comment="wifi-roam-managed"` command.
3. **Verify 1-Command & 1-Click Rollback:** Run both the RouterOS rollback script and `RESTORE_ORIGINAL` login-page operation, then diff `/export` and HTML SHA-256 hashes to confirm zero residual changes to local Hotspot users, login pages, queues, NAT, or firewall rules.
4. **Release Gate Link:** Production partner rollout (Phase 29) remains **BLOCKED** until every physical row in Sections 1 and 2 is signed off with real hardware evidence in Phases 27–28.
