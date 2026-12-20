# Wi-Fi Roam (تجوال واي فاي) — MikroTik RouterOS v6 & v7 Integration & Coexistence Design

**Phase:** 04 — Software Architecture Design (Step 04.7)  
**Version:** 1.0.0  
**Date:** 2026-12-19  
**Governing Invariants:** `A04`, `A05`, `A06`, `A07`, `A08`, `A09`

---

## 1. Dual-Generation Transport Matrix (`A05`)

All control traffic between partner MikroTik routers and the central Wi-Fi Roam VPS (RADIUS Auth UDP `1812`, RADIUS Acct UDP `1813`, RADIUS CoA/Disconnect UDP `3799`) travels exclusively over encrypted VPN tunnels. **Zero plaintext RADIUS traffic is allowed over the public Internet.**

| RouterOS Generation | Primary Tunnel Transport | Traffic Carried Over Tunnel | Local Internet Egress (`A04`) | Status |
| :--- | :--- | :--- | :--- | :--- |
| **RouterOS v7** | **WireGuard** (native kernel interface, point-to-hub `/32` peer routing) | Control/RADIUS/CoA only (`10.250.0.0/16` management subnet) | **100% Local** (default route `0.0.0.0/0` untouched) | Approved |
| **RouterOS v6** | **Validated Encrypted VPN Adapter** (IPsec/IKEv2 or L2TP/IPsec — exact profile verified in Phase 15 lab) | Control/RADIUS/CoA only (`10.250.0.0/16` management subnet) | **100% Local** (default route `0.0.0.0/0` untouched) | Adapter contract approved; **v6 hardware verification required in Phase 15** |

### Strict Local Internet Egress Preservation (`A04`)
- VPN peer `AllowedIPs` (v7) and static tunnel routes (v6) route **only** the central RADIUS/management `/32` IP (`e.g., 10.250.0.1/32`).
- Partner WAN/ISP routes, NAT masquerade rules, PCC/load-balancing, and Starlink/fiber uplinks remain **100% untouched**. End-user browsing data never traverses the Wi-Fi Roam VPS.

---

## 2. Coexistence with Existing Local Partner Systems (`A06`, `A07`, `A08`)

Participating partners operate independent local hotspots alongside Wi-Fi Roam. Integration **must never** require replacing or wiping existing local voucher systems.

### Supported Local Coexistence Profiles
1. **Local MikroTik Hotspot Users (`/ip hotspot user`):**
   - MikroTik Hotspot checks local `/ip hotspot user` first before querying external RADIUS (standard RouterOS behavior when `use-radius=yes`).
   - Local partner vouchers and local free trial/credit profiles authenticate locally with zero dependency on the central VPN.
2. **Local User Manager (RouterOS v6/v7 `user-manager`) or Local FreeRADIUS:**
   - Routed via explicit **RADIUS Domain / Realm Namespace** (`domain` attribute or prefix/realm routing, e.g., `wfr-` prefix or `@roam` realm) so local RADIUS handles local accounts while Wi-Fi Roam's central RADIUS handles only unified roaming vouchers.
   - **Device-Dependent Assumption (`VERIFY IN PHASE 15`):** Exact MikroTik Hotspot RADIUS entry ordering (`domain=` matching vs. fallback ordering when two `/radius` entries exist on RouterOS v6 and v7) must be verified on real hardware in Phase 15 to guarantee local credentials never leak to central RADIUS and central outages never block local User Manager logins.

### Independent Local Free Credits (`A07`)
- Partner local trial/free-access profiles (`login-by=trial` or local zero-cost hotspot users) remain strictly local and continue functioning even if the central Wi-Fi Roam VPN is completely disconnected.

---

## 3. Outage Behavior & Safe Rollback Plan (`A09`)

### During Central Outage
- **New unified roaming logins:** Timeout / `Access-Reject` (fail-closed; no unverified offline grants).
- **Already-active unified roaming sessions:** Continue running locally on the MikroTik until their granted `Mikrotik-Total-Limit` or `Session-Timeout` expires.
- **Local partner vouchers & local free credits:** Continue working normally with zero disruption.

### Zero-Destruction Partner Onboarding & Rollback
Every partner onboarding template generated in Phase 15 must include an inverse **1-command rollback script** that:
1. Removes only the tagged `comment="wifi-roam-managed"` `/radius` entry, `/radius incoming` rule (if newly enabled), and VPN interface/peer.
2. Never deletes, overwrites, or resets existing partner `/ip hotspot user`, firewall rules, queues, or local User Manager databases.
