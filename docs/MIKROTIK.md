# Wi-Fi Roam (تجوال واي فاي) — MikroTik RouterOS v6 & v7 Integration, Coexistence & Page Delivery Design

**Phase:** 04 — Software Architecture Design (Step 04.7)  
**Version:** 1.3.0  
**Date:** 2026-12-23  
**Governing Invariants:** `A04`, `A05`, `A06`, `A07`, `A08`, `A09`, `OD-20261220` (`300s` Interim-Update), `OD-20261220-HOTSPOT` (`LP-01`–`LP-07`, `ADR-014`), `v3.0 Ch. 18–20, 40, 44, 47`, `v4.0 Ch. 53–56`

---

## 1. Trusted NAS Identity, Partner Mapping & Dual-Generation VPN Topology (`A04`, `A05`)

All control-plane traffic between partner MikroTik routers and the central Wi-Fi Roam VPS — RADIUS Auth (`UDP 1812`), RADIUS Acct (`UDP 1813`), RADIUS CoA/Disconnect (`UDP 3799`), and **Network Connector / Login Page Management transport** — travels exclusively over encrypted per-device VPN tunnels. **Zero plaintext RADIUS traffic and zero public WAN management access (Winbox/API/SSH/FTP) are permitted.**

### 1.1 Unique Trusted NAS Identity & Mapping
- Every onboarded router receives a unique server-assigned `router_id`, unique `nas_identifier`, unique static VPN `/32` address (`10.250.x.y/32`), and unique high-entropy encrypted RADIUS shared secret.
- MariaDB authoritatively maps `nas_ip` + `nas_identifier` -> `router_id` -> `network_id` -> `partner_id`; client-supplied partner/network identifiers are never trusted.

### 1.2 Dual-Generation Transport Matrix
| RouterOS Generation | Primary Tunnel Transport | Traffic Carried Over Tunnel | Local Internet Egress (`A04`) | Qualification Status |
| :--- | :--- | :--- | :--- | :--- |
| **RouterOS v7** | **WireGuard** (native kernel interface, point-to-hub `/32` peer routing) | Control / RADIUS / CoA / VPN-managed Connector only (`10.250.0.0/16`) | **100% Local** (default route `0.0.0.0/0` untouched) | Architecture approved; physical proof in Phases 15 & 27–28 |
| **RouterOS v6** | **Qualified Encrypted VPN Adapter** (IPsec/IKEv2 or L2TP/IPsec) | Control / RADIUS / CoA / VPN-managed Connector only (`10.250.0.0/16`) | **100% Local** (default route `0.0.0.0/0` untouched) | Adapter contract approved; **physical v6 qualification required in Phases 15 & 27–28** |

### 1.3 Strict Local Internet Egress Preservation (`A04`)
- VPN `AllowedIPs` (v7) and static tunnel routes (v6) route **only** the central RADIUS/management `/32` IP (`10.250.0.1/32`).
- Partner WAN/ISP routes, NAT masquerade rules, PCC/load-balancing, and Starlink/fiber uplinks remain **100% untouched**. Subscriber Internet traffic never traverses the Wi-Fi Roam VPS.

---

## 2. Version-Specific Local Authentication Coexistence (`A06`, `A07`, `A08`, v1.4 Step 04.7)

Participating partners operate independent local hotspots alongside Wi-Fi Roam. Integration **must never** disable, overwrite, or depend on replacing existing local voucher systems.

### 2.1 Supported Coexistence Profiles & Anti-Collision Rules
1. **Local MikroTik HotSpot Users (`/ip hotspot user`):**
   - RouterOS evaluates local `/ip hotspot user` before external RADIUS (`use-radius=yes`). Local vouchers and local free trials authenticate locally with zero dependency on the central VPN.
2. **Local User Manager (RouterOS v6/v7 `user-manager`) or Local FreeRADIUS:**
   - **No Prefix-Only Routing Assumption (`v1.4`):** The architecture **must not assume** that prefix-only routing alone safely separates local and unified accounts across all RouterOS v6/v7 HotSpot profiles. Exact separation relies on explicit HotSpot server-profile / RADIUS `domain` mapping, deterministic namespace isolation, and verified local-vs-unified routing behavior per target profile.
   - **Device-Dependent Uncertainty (`VERIFY IN PHASES 15 & 27–28`):** Exact RouterOS v6 vs. v7 `/radius` entry ordering, `domain=` matching, and fallback behavior when local User Manager/FreeRADIUS coexists with central Wi-Fi Roam RADIUS must be verified on real hardware to guarantee local credentials never leak centrally and central outages never block local logins.
3. **Independent Local Free Credits (`A07`):**
   - Partner local trial/free-access profiles (`login-by=trial` or local zero-cost users) remain strictly local and operate normally even during a complete central VPN outage.

---

## 3. RADIUS Interim-Update (`300s`) & Handover Clarification (`OD-20261220`)

- Every supported RouterOS v6/v7 unified HotSpot integration is configured and qualified with **`Acct-Interim-Interval = 300` seconds (5 minutes)**.
- Central remaining quota is updated from authenticated cumulative `upload + download` deltas per serving network; `Start` and `Stop` packets are processed promptly and duplicate, delayed, or missing observations reconcile without double debit (`A23`).
- **Critical Boundary:** The 5-minute `Interim-Update` cadence is **strictly a reporting interval — NOT the local enforcement interval and NOT permission to overrun the reserved quota**. MikroTik enforces the granted `Mikrotik-Total-Limit` and `Session-Timeout` locally in real time.
- **Safe Handover:** Cross-network handover is allowed **only** after the prior active grant is safely resolved (via CoA `Disconnect-Request` / `Stop` or bounded `UNCERTAIN` hold per `A21`/`A22`). Independent local vouchers are completely unaffected.

---

## 4. Router-Hosted Login Page Delivery & Safe Staging (`LP-01`–`LP-07`, v1.4 Step 04.7)

- **Local-First Guest Experience (`LP-02`):**
  1. The partner's **original local login page remains the default landing page** so local voucher users experience zero disruption.
  2. Central management injects **one managed widget/entry control** (`add`/`update`/`move`/`hide`/`show`/`remove`) on the consented HotSpot profile linking to a **separate router-local branded unified entry** (hosted locally on the MikroTik flash/hotspot directory — zero dependency on external Internet/CDNs before authentication).
  3. **No Financial/Payment Fields (`LP-05`):** Unified login pages contain authentication and status/branding elements only — zero checkout, recharge, or payment forms.
- **VPN-Managed Safe Staging, Transfer & Rollback (`LP-03`, `LP-04`):**
  1. **Explicit Scoped Partner Consent:** No router file mutation proceeds without recorded partner consent and target HotSpot profile qualification.
  2. **Immutable Pre-Change Baseline (`LP-03`):** Before any first modification, the Connector captures and verifies an encrypted pre-change baseline of the original router HotSpot assets (stored independently of Phase 24 DB snapshots).
  3. **Safe Staging & Qualified Transfer:** Rendered static assets are staged and transferred exclusively over the approved VPN tunnel via typed Connector operations (never arbitrary RouterOS CLI commands and never public management ports).
  4. **Pre-Auth Browser & Routing Verification:** Post-deploy verification confirms pre-auth captive-portal browser reachability of router-local assets, local voucher login independence, and unified voucher routing before marking `observed_version = VERIFIED`.
  5. **1-Action Rollback (`restore`):** Restores the verified immutable pre-change baseline cleanly on failure, drift, or partner request.

### 4.1 Target / Profile Compatibility Matrix Plan (`v1.4` Step 04.7)

| Target Profile | RouterOS Gen | VPN Transport | Local Auth Coexistence | Login Page Delivery Mode | Physical Qualification Gate |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **v7 + Local HotSpot Users** | RouterOS v7 | WireGuard | Local `/ip hotspot user` first + central RADIUS | Default local page + 1 managed widget + router-local unified entry | Phases 15 & 27–28 (Hardware Lab + Pilot) |
| **v7 + Local User Manager / Local RADIUS** | RouterOS v7 | WireGuard | Explicit `domain`/profile separation (no prefix-only assumption) | Default local page + 1 managed widget + router-local unified entry | Phases 15 & 27–28 (Hardware Lab + Pilot) |
| **v6 + Local HotSpot Users** | RouterOS v6 | Qualified IPsec/IKEv2 (or L2TP/IPsec) | Local `/ip hotspot user` first + central RADIUS | Default local page + 1 managed widget + router-local unified entry | Phases 15 & 27–28 (Hardware Lab + Pilot) |
| **v6 + Local User Manager / Local RADIUS** | RouterOS v6 | Qualified IPsec/IKEv2 (or L2TP/IPsec) | Explicit `domain`/profile separation (no prefix-only assumption) | Default local page + 1 managed widget + router-local unified entry | Phases 15 & 27–28 (Hardware Lab + Pilot) |
| **Unsupported / Unconsented Profile** | Any | Any | Untouched | **Fail Closed (`unsupported` / `not_configured`)** — zero mutation | Blocked by policy |

---

## 5. Outage Behavior & Zero-Destruction Onboarding Rollback (`A09`)

### 5.1 During Central Outage
- **New unified roaming logins:** Timeout / `Access-Reject` (fail-closed; zero unverified offline grants).
- **Already-active unified sessions:** Continue running locally on MikroTik strictly bounded by granted `Mikrotik-Total-Limit` and `Session-Timeout`.
- **Local partner vouchers, local free credits & original local login page:** Continue working normally with zero disruption.

### 5.2 Zero-Destruction Onboarding Rollback
Every partner onboarding template generated in Phase 15 includes an inverse **1-command rollback script** that:
1. Removes only the tagged `comment="wifi-roam-managed"` `/radius` entry, `/radius incoming` rule (if newly enabled), and VPN interface/peer, and restores the pre-change HotSpot login baseline if deployed.
2. Never deletes, overwrites, or resets existing partner `/ip hotspot user`, firewall rules, queues, or local User Manager databases.

---

## 6. Guided Enrollment, Independent Capability Qualification, Diagnostics & Drift Resolution (`v3.0 Ch. 18–20, 40, 44, 47` | `v4.0 Ch. 53–56`)

- **RouterOS v6/v7 Independent Capability Qualification (`v4.0 Ch. 53`):** Each target `(router_id, routeros_major, hotspot_profile_name)` must pass independent observed capability qualification over the secured VPN Connector before entering the allowed deployment matrix. Unqualified firmware/profiles or missing production transport bindings remain fail-closed (`AWAITING_VERIFICATION` / `unsupported`)—never silently promoted to `VERIFIED`.
- **Elimination of Caller-Forged Qualification & Independent Read-Back (`v4.0 Ch. 56`):** Profile qualification and pre-change baseline capture must originate from verified device read-back via `HotspotDiscoveryTransportInterface` and `HotspotDeploymentTransportInterface`, **never** from caller-supplied `original_login_html` payloads in HTTP/UI clients. *(Forensic handoff tracked for Phase 10 Connector & Phase 21 UI: production transport implementations remain to be bound over `null` defaults, and `frontend/src/api/client.ts:1320` `original_login_html` must be retired in favor of server-observed discovery.)*
- **Scoped Read-Only Diagnostics & Incident Triage (`v3.0 Ch. 18–20, 40` | `v4.0 Ch. 54`):** Network diagnostics collect typed, read-only VPN tunnel, RADIUS Auth/Acct, CoA `3799`, heartbeat, and observed-page revision telemetry correlated with `DiscoveryAndAnomalyVisibilityService`—strictly tenant-scoped for read-only partners and with zero raw interactive router CLI shells.
- **Scoped Reversible Drift Resolution & Safe Retry (`v3.0 Ch. 44, 47` | `v4.0 Ch. 55`):** Any divergence between `desired_release_id` and `observed_release_id` marks the specific `(router_id, hotspot_profile_name)` as `DRIFT_DETECTED` or `RECOVERY_REQUIRED`; operators resolve drift strictly per-target via reversible `restore` (immutable pre-change baseline) or idempotent re-application of an approved release, preserving existing local topology and local vouchers.
