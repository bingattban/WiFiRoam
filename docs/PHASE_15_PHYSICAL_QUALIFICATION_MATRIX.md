# Wi-Fi Roam (تجوال واي فاي) — Phase 15 Physical Qualification Matrix & Plan (Step 15.9)

**Phase:** 15 — FreeRADIUS and MikroTik Integration (Step 15.9)  
**Status:** Software & FreeRADIUS Protocol Qualified | **Physical MikroTik Hardware Qualification PENDING (Phases 27–28)**

> **Governance Rule (Step 15.9):** Evidence from `radclient`, `radtest`, FreeRADIUS integration tests, or MikroTik CHR does **not** certify physical MikroTik RouterOS hardware models. All hardware-dependent items below remain explicitly linked to the Phase 27–28 field release gate.

---

## 1. RouterOS v6 vs. v7 Feature & Qualification Matrix

| Feature / Invariant | RouterOS v7 (7.15+ target) | RouterOS v6 (6.49.x target) | Software / FreeRADIUS Evidence (Phase 15) | Required Physical Verification (Phases 27–28) |
| :--- | :--- | :--- | :--- | :--- |
| **VPN Control-Plane Transport (`A04`, `A05`)** | WireGuard (`/interface wireguard`, `allowed-address=10.250.0.1/32`, `persistent-keepalive=25s`) | IPsec/IKEv2 (`dst-address=10.250.0.1/32`, AES-256/SHA-256/modp2048) | Verified in `RouterOsConnectorService` & `RadiusAccountingDisconnectVpnTest` | Test real tunnel establishment across Yemen ISP NAT/CGNAT & Starlink dual-WAN without touching `0.0.0.0/0` egress |
| **RADIUS Message-Authenticator** | `require-message-authenticator=yes` | Omitted (protected inside IPsec VPN + per-NAS secret) | Verified in `infra/freeradius/clients.conf` & `RouterOsConnectorService` | Verify exact RouterOS v7.15+ build syntax and zero auth drops on v6.49.x |
| **64-bit Data Limit Enforcement (`A09`, `A17`, `A19`)** | `Mikrotik-Total-Limit` + `Mikrotik-Total-Limit-Gigawords` | `Mikrotik-Total-Limit` + `Mikrotik-Total-Limit-Gigawords` | Verified 10 GB (`2` gigawords + `1,410,065,408` low octets) via `MikrotikAttributeMapper` & live FreeRADIUS `radclient` | Verify real Hotspot cuts off subscriber at exact limit (> 4 GiB rollover) on physical RB1100AHx4 / hEX / CCR models |
| **Rate-Limit & Session-Timeout (`A09`, `A17`)** | `Mikrotik-Rate-Limit` (`up/down`), `Session-Timeout` | `Mikrotik-Rate-Limit` (`up/down`), `Session-Timeout` | Verified in live FreeRADIUS `Access-Accept` attributes | Verify dynamic simple queue creation and clean removal on disconnect without disturbing partner queues |
| **Remote Disconnect / CoA (`A21`, `15.5`)** | `/radius incoming set accept=yes port=3799` | `/radius incoming set accept=yes port=3799` | Verified `RadiusDisconnectAdapter` (`ACK`, `NAK`, `TIMEOUT`) & conservative `UNCERTAIN` lock | Measure real CoA `Disconnect-ACK` -> `Accounting-Stop` latency over VPN; confirm final counters arrive on `Stop` |
| **Accounting During WAN/VPN Interruption & Reboot (`A22`, `13.6`, `14.1`)** | `Accounting-On`/`Off`, Interim-Update retries | `Accounting-On`/`Off`, Interim-Update retries | Verified `NAS_LIFECYCLE` locks open sessions `UNCERTAIN`; `reconcileDeviceReturn` retains locked quota | Pull WAN/VPN cable mid-session & reboot physical router; verify zero double-spend and clean recovery |
| **Local Voucher & Free Credit Coexistence (`A06`, `A07`, `A08`, `15.7`)** | `/ip hotspot user` checked first; `domain=` routing for User Manager / local FreeRADIUS | `/ip hotspot user` checked first; `domain=` routing for User Manager / local FreeRADIUS | Verified namespace collision guard & rollback script in `RouterOsConnectorService` | Disconnect central VPN on physical router; prove local paid + free trial vouchers still log in while new unified vouchers fail closed |

---

## 2. Safe Repeatable Physical Qualification Procedure (Phases 27–28 Gate)

1. **Isolated Staging Router First:** Never run first-time onboarding on a live partner production router; qualify on a dedicated v6.49.x and v7.15+ bench router first.
2. **Pre-Flight Snapshot:** Export `/export file=pre-wifi-roam-backup` before applying any `comment="wifi-roam-managed"` command.
3. **Verify 1-Command Rollback:** Run the generated rollback script and diff `/export` to confirm zero residual changes to local Hotspot users, queues, NAT, or firewall rules.
4. **Release Gate Link:** Production partner rollout (Phase 29) remains **BLOCKED** until every physical row in Section 1 is signed off with real hardware evidence in Phases 27–28.
