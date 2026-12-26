# Wi-Fi Roam — Open-Source Reference Analysis (Phase 02)

- **Document Version**: 1.2
- **Date**: 2026-12-20
- **Roadmap Coverage**: Phase 02 (Steps 02.1–02.5, 02.7–02.8; see [docs/LICENSES.md](LICENSES.md) for Step 02.6)
- **Requirement Link**: `A44`, `REQ-OSS-001`, `ADR-008`

---

## 1. Pinned Reference Inventory (Verified via `git ls-remote`)

All upstream commit SHAs below were verified directly against GitHub (`2026-12-19`) and re-checked against `ADR-008` (Owner-Controlled Source-Available policy; zero copyleft code imported):

| Project | Repository URL | Verified Pinned Revision (SHA / Ref) | License | Role in Wi-Fi Roam |
| :--- | :--- | :--- | :--- | :--- |
| **PHPNuxBill** | `https://github.com/hotspotbilling/phpnuxbill` | `fe5830916aede41648fe92ef2310aa2d246992f9` (`2025.10.25 Legacy`) | GPL-2.0-or-later | Non-runtime reference only (voucher UX, print templates, MikroTik/agent idioms) |
| **RADIUSdesk (`rdcore` + companions)** | `https://github.com/RADIUSdesk/rdcore` | `c7059a871269ec54ca095503a85c394704db05ed` (`HEAD`) | GPL-3.0 (`rd_login`: GPL-2.0) | Non-runtime reference only (FreeRADIUS policy patterns, NAS grouping, session tracking) |
| **FreeRADIUS** | `https://github.com/FreeRADIUS/freeradius-server` | `312acd93702d588472a8f1afca82793e2a46be85` (`v3.2.x`; stable `3.2.11` / Docker `3.2.6-alpine`) | GPL-2.0 (server) / BSD (client lib) | **Approved standalone runtime AAA service** (separate process/container) |
| **OpenWISP RADIUS** | `https://github.com/openwisp/openwisp-radius` | `dd905ff74ac80614cbb22d1a897c6cb552f632c8` (`1.3.3`) | GPL-3.0 | Extended non-runtime reference only (`rlm_rest` HTTP policy bridge & multi-org patterns) |
| **daloRADIUS** | `https://github.com/lirantal/daloradius` | `9e09fd292518b5a00b083702ae73dcbde0a085d4` (`HEAD`) | GPL-2.0 | Extended non-runtime reference only (voucher batch & RADIUS SQL schema inspection) |
| **Laravel** | `https://github.com/laravel/laravel` | `238e7861b16b8ee97a20488fc239e4c614e2793e` (`HEAD`) | MIT | **Approved backend framework** (exact version pinned in Step `06.4`) |
| **Vue.js (`core`)** | `https://github.com/vuejs/core` | `c4718f17f1b168317f326c916419ca26696ffced` (`HEAD`) | MIT | **Approved frontend framework** (exact version pinned in Step `06.4`) |

---

## 2. Project-by-Project Evaluation (Steps 02.1–02.4, 02.8)

### 2.1 PHPNuxBill Evaluation & Feature Mapping (Step 02.1 | `A44`)

Inspected at pinned commit `fe5830916aede41648fe92ef2310aa2d246992f9` (`GPL-2.0-or-later`). PHPNuxBill is a single-ISP hotspot/PPPoE billing tool using procedural/legacy PHP and IdiORM/Smarty—never imported into Wi-Fi Roam.

| Functional Area | Observed PHPNuxBill Source Locations | Useful Conceptual Pattern | Fit / Rejection Reason vs. Wi-Fi Roam |
| :--- | :--- | :--- | :--- |
| **Voucher Generation & Printing** | `system/controllers/plan.php`, `system/controllers/voucher.php`, `ui/ui/voucher-print.tpl` | Practical batch prefixes, printable card grid templates, QR code layout idioms | **Concept only (zero code copied)**: Lacks 3-mode strict secret rules (`A15`), atomic first-use activation (`A18`), and funded promo budget checks (`A24`) |
| **Packages / Plans** | `system/controllers/services.php`, `tbl_plans` | Clear speed/bandwidth/validity field naming | **Rejected**: No immutable `package_versions` (`A28`), no fail-closed `TIME_ONLY`/`DATA_UNLIMITED` gating (`ADR-012`), no per-GB roaming settlement tariffs |
| **Customer Accounts** | `system/controllers/customers.php`, `tbl_customers` | Simple customer-to-plan binding | **Rejected**: Assumes registered customer records; conflicts with mandatory account-free direct guest voucher use (`Corrected A13`) |
| **MikroTik Integration** | `system/devices/MikrotikHotspot.php`, `system/controllers/routers.php`, `radius.php` | Practical field idioms for MikroTik Hotspot & lightweight REST RADIUS hook | **Rejected**: Directly mutates router user lists via RouterOS API; incompatible with local-voucher coexistence (`A07`), central roaming (`A21`), and safe Login Page Connector (`LP-03`) |
| **Sales & Agent Workflows** | `system/controllers/reports.php`, `tbl_transactions` | Simple single-table transaction log and reseller balance top-up | **Rejected**: Mutable balance edits without double-entry ledger (`A27`), versioned agent commission rules (`ADR-010`), or multi-partner monthly statements (`A31`) |
| **Payment-Related Features** | `system/paymentgateway/*`, `system/controllers/order.php` | External payment gateway callback structure (for future post-v1.0.0 backlog study only) | **Explicitly Excluded from v1.0.0 (`ADR-010`, `ADR-011`)**: Wi-Fi Roam v1.0.0 prohibits direct customer purchase, checkout, recharge, and refunds on this server |

- **Decision**: Reference voucher print/QR layout UX concepts only; **zero code, templates, or foundation imported** (incompatible single-ISP architecture + `GPL-2.0-or-later` copyleft vs. `ADR-008`).

### 2.2 RADIUSdesk Evaluation & Layer Separation (Step 02.2 | `A44`)

Inspected at pinned commit `c7059a871269ec54ca095503a85c394704db05ed` (`rdcore`, `GPL-3.0`) alongside companion repositories (`rd_login` `GPL-2.0` captive-portal UI, `rd_client` PWA/UI). No local execution of RADIUSdesk is claimed; evaluation is strictly architectural inspection.

| Architectural Layer | RADIUSdesk Implementation & Companion Repos | Observed Capabilities | Differences & Rejection Reason vs. Wi-Fi Roam |
| :--- | :--- | :--- | :--- |
| **UI Layer** | `rd_login` (captive portal pages), `rd_client` / ExtJS admin frontend | Multi-realm portal styling, voucher batch UI, usage charts | **Rejected**: ExtJS/legacy UI stack incompatible with Wi-Fi Roam's single Vue 3 + TypeScript Arabic RTL/LTR SPA (`A42`, `A43`) |
| **FreeRADIUS Runtime Layer** | `rdcore/cake4/rd_cake/setup/radius/` (`sites-enabled`, Unlang, Perl/SQL hooks) | Mature FreeRADIUS v3 NAS grouping, dynamic clients, CoA/Disconnect hooks, `radacct` accounting | **Conceptually studied**: Confirms clean separation between FreeRADIUS daemon and application logic, though RADIUSdesk couples tightly to `radcheck`/`radacct` SQL tables |
| **Application / Policy Layer** | `rdcore/cake4/rd_cake/src/Controller/` (`VouchersController.php`, `DynamicClientsController.php`, `RadacctsController.php`) | Voucher administration, NAS/realm grouping, session tracking, usage limits | **Rejected**: Built on CakePHP; realm/cloud ownership model does NOT implement Wi-Fi Roam's strict read-only multi-network `partner_id` isolation (`A11`, `A12`), global single-session MariaDB row locks (`A21`), or double-entry clearinghouse ledgers (`A27`, `A31`) |

- **Decision**: Study FreeRADIUS NAS grouping and Unlang policy separation conceptually; **zero code imported** (CakePHP/ExtJS stack mismatch + `GPL-3.0` copyleft conflicts with `ADR-008` Owner-Controlled Source-Available terms).

### 2.3 FreeRADIUS Protocol & Architecture Study (Step 02.3)

- **Approved Runtime Role**: Unmodified standalone FreeRADIUS AAA daemon (`v3.2.x` stable series, e.g., `3.2.11` / Docker `freeradius/freeradius-server:3.2.6-alpine`) running in its own isolated container/process over a private internal interface.
- **Authoritative Protocol & Dictionary Sources**:
  - `RFC 2865` (RADIUS Authentication), `RFC 2866` (RADIUS Accounting), `RFC 5176` (Dynamic Authorization Extensions — CoA / `Disconnect-Request`), and FreeRADIUS `v3.2.x` bundled `share/freeradius/dictionary.mikrotik`.
  - See [docs/RADIUS.md](RADIUS.md) for the full initial protocol contract and [docs/POC_RADIUS_07_9_REPORT.md](POC_RADIUS_07_9_REPORT.md) for executable PoC results.
- **Configuration & Policy Mechanism Comparison**:
  - **`rlm_rest` + Unlang (Adopted Primary Bridge)**: Synchronous authenticated HTTP/JSON bridge over loopback/private network from FreeRADIUS `authorize`, `authenticate`, and `accounting` sections to Laravel. Eliminates dual-source-of-truth balance mutations in SQL triggers and lets MariaDB/InnoDB enforce atomic `SELECT ... FOR UPDATE` global single-session locks (`A21`).
  - **`clients.conf` / SQL `nas` table**: Per-router unique shared secrets bound to authenticated encrypted VPN peer IPs (`A06`, `A38`).
  - **MikroTik Vendor & Standard Attributes**: Candidate reply attributes `Mikrotik-Total-Limit`, `Mikrotik-Total-Limit-Gigawords`, `Mikrotik-Rate-Limit`, `Session-Timeout`, `Acct-Interim-Interval = 300` (`OD-20261220`: 5-minute reporting interval—never a substitute for immediate local router enforcement); accounting attributes `Acct-Input-Octets`, `Acct-Output-Octets`, `Acct-Input-Gigawords`, `Acct-Output-Gigawords`, `Acct-Session-Id`, `Acct-Unique-Session-Id`, `Acct-Session-Time`, `Class`.
  - **Dynamic Authorization (`radclient` / RFC 5176 `Disconnect-Request`)**: Used for verified roaming handover termination; exact port (`3799`) and RouterOS v6/v7 behavior qualified in Phases `07.9`, `15`, and `27–28` (never guessing RouterOS syntax).
- **Properties Explicitly Requiring Phase `07.9` Executable Proof**:
  1. Exact `rlm_rest` timeout/retry behavior under fail-closed authorization (`A09`) and durable accounting delivery.
  2. Three guest credential modes (`CODE_ONLY`, `EQUAL_CREDENTIALS`, `DISTINCT_CREDENTIALS`) with RouterOS PAP/CHAP/HTTPS login and zero empty-password bypass (`A15`).
  3. 64-bit Gigawords reconstruction (`Octets + Gigawords * 2^32`) and upload+download direction mapping on MikroTik (`A19`).
  4. `Class` attribute echo across `Access-Accept` → `Accounting-Start` / `300s Interim-Update` / `Accounting-Stop` and idempotent deduplication (`A23`).
  5. RFC 5176 `Disconnect-Request` (`Disconnect-ACK` vs. unreachable timeout → `UNCERTAIN` lock, `A22`).
- **Version-Specific Gaps & RouterOS v6/v7 Capability Qualification Contract (v4.0 Safety Addendum — Chapter 53 | Scope Limit: Research Only, No Adapters Implemented in 02.3)**:
  - **FreeRADIUS Version Delta (`3.2.6-alpine` vs. `3.2.11`)**: Repository Docker manifests (`docker-compose.yml:84`, `docker-compose.prod.yml:153`) pin `freeradius/freeradius-server:3.2.6-alpine`, while upstream `v3.2.x` reference commit `312acd93702d588472a8f1afca82793e2a46be85` tracks `3.2.11` (`GPL-2.0` server / `BSD` client lib). Both include BlastRADIUS (`CVE-2024-3596`) `require_message_authenticator = yes` support (introduced in `3.2.5`), but `dictionary.mikrotik` entries and `rlm_rest` behavior must always be matched to the exact installed container binary rather than assumed across minor patch releases.
  - **Independent Capability Qualification & Explicit Allow-List (`Ch. 53`)**: Never infer RouterOS compatibility from major version or virtualized CHR alone, and never guess RouterOS CLI/API syntax. Each target router model/architecture/version/HotSpot profile requires independent qualification recorded as `UNSUPPORTED`, `NOT_RUN`, `FAILED`, or `VERIFIED` before commercial activation or profile publishing:
    - **Transport**: WireGuard where natively supported (RouterOS v7); validated compatible encrypted fallback (e.g., IKEv2/IPsec) for RouterOS v6 — zero unencrypted fallback or public RADIUS/management exposure.
    - **Independent v6 vs. v7 Verification Matrix**: Verify per version actual PAP/CHAP authentication modes, 64-bit upload+download bounded quota (`Mikrotik-Total-Limit` + `Mikrotik-Total-Limit-Gigawords`), `Session-Timeout`, `Acct-Interim-Interval = 300`, prompt `Start`/`Stop`, RFC 5176 `Disconnect-Request` (`UDP 3799`) ACK/NAK/timeout, counter rollover/reset, encrypted tunnel reconnect, coexistence with existing local cards/original HotSpot pages, and direct local subscriber egress.
    - **Evidence Boundary**: Isolated lab FreeRADIUS/packet traces (Phase `07.9`) are strictly separated from physical RouterOS v6/v7 device traces (Phases `15`, `27–28`). Requalification is mandatory after relevant firmware, HotSpot profile, or adapter changes.

### 2.4 Laravel & Vue.js Preliminary Compatibility, Capability Matrix & Integration Approach (Step 02.4)

Official compatibility verified against upstream support matrices (`laravel.com/docs/releases`, `php.net/supported-versions.php`, `vuejs.org`, `nodejs.org/en/about/previous-releases`). Exact dependency versions are finalized and lockfile-pinned in **Step `06.4`** (see [docs/COMPATIBILITY_MATRIX.md](COMPATIBILITY_MATRIX.md) and [docs/LICENSES.md](LICENSES.md)).

| Layer / Component | Approved Choice (License) | Supported Runtime & Compatibility | Core Capabilities Used in Wi-Fi Roam |
| :--- | :--- | :--- | :--- |
| **Backend Framework** | **Laravel 12** (`MIT`) | PHP `8.2–8.5` (security fixes through Feb 2027); MariaDB `10.11 LTS` (`InnoDB`) | Modular monolith (`app/Modules/*`), InnoDB `DB::transaction` + `lockForUpdate`, versioned migrations, server-side Policies/Gates, Sanctum API auth, Queues (DB / Valkey), Scheduler, Localization |
| **Frontend Framework** | **Vue 3** + **TypeScript** (`MIT`) | Node.js `18.20.4` (pinned in Dockerfile/CI; `20/22 LTS` upstream compatible), Vite `5.4.21`, `vue-tsc` `2.2.12` strict typecheck | Composition API `<script setup>`, single role-scoped SPA (`Admin`, `Partner` read-only, `Hotspot`/Guest, `Monitor`; `User`/`Agent` portals preserved as deferred and gated `false` by default per `OD-20261221-RELEASE-ACCESS`), responsive mobile-first design |
| **State, Routing & UI** | **Pinia** (`MIT`), **Vue Router** (`MIT`), **Tailwind CSS** `3.4.19` (`MIT`), **Chart.js** (`MIT`), **Lucide Vue** (`ISC`) | Compatible with Vue `3.5.48` & Vite `5.4.21` (pinned in `frontend/package-lock.json`) | Role-gated route navigation, RTL/LTR logical CSS + Western digits `0–9` (`A43`), accessible WCAG 2.2 AA components, zero abandoned (`0` in `composer.lock`) or copyleft dependencies |
| **Testing & Quality** | **PHPUnit** `11.5.58`, **Larastan/PHPStan** `3.16.0`, **Laravel Pint** `1.30.7`, **Vitest** `2.1.9`, **ESLint**, **Prettier** | Native PHP `8.2.37` (`^8.2`) & Node `18.20.4` | Automated backend/DB concurrency tests, static analysis, frontend component/localization tests, CI gates |

- **Modular Integration Approach**: One Laravel 12 Modular Monolith (`backend/app/Modules/{Identity,Partners,Routers,Vouchers,Sessions,Accounting,Billing,Ledger,Settlement,Backup,Audit}`) exposes versioned REST APIs (`/api/v1/*`) consumed by one Vue 3 + TypeScript SPA (`frontend/src/`) segmented strictly by server-side RBAC policies (`A42`) and `partner_id` tenant scopes (`A12`).

### 2.5 Expanded Open-Source & Official Documentation Register (Step 02.8 | `A44`, `ADR-008`)

Beyond PHPNuxBill and RADIUSdesk, we evaluated additional open-source projects and authoritative vendor/RFC documentation across all six required domains (**ISP billing, captive portals, voucher provisioning, RADIUS accounting, multi-tenant isolation, and financial settlement**) based on behavior, architecture quality, maintenance, license compatibility, and integration cost (never popularity/stars):

| Domain | Reference / Official Source | Pinned Revision / Version | License | Maintenance & Fit Assessment | Decision & Rationale |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **RADIUS Accounting & `rlm_rest`** | **OpenWISP RADIUS** (`github.com/openwisp/openwisp-radius`) | `dd905ff74ac80614cbb22d1a897c6cb552f632c8` (`1.3.3`) | `GPL-3.0` | Active, well-tested Django project demonstrating clean `rlm_rest` HTTP token bridge & multi-org RADIUS separation | **Reference pattern only (Rejected for code)**: Python/Django mismatch + `GPL-3.0` copyleft; conceptual `rlm_rest` contract adopted independently in `docs/RADIUS.md` |
| **Voucher Provisioning & RADIUS SQL** | **daloRADIUS** (`github.com/lirantal/daloradius`) | `9e09fd292518b5a00b083702ae73dcbde0a085d4` (`HEAD`) | `GPL-2.0` | Legacy PHP UI over `radcheck`/`radacct`; lacks double-entry clearing, immutable versioning & modern testing | **Rejected**: Legacy PHP + `GPL-2.0` + no multi-partner roaming clearinghouse |
| **Captive Portal / HotSpot** | **MikroTik Official RouterOS v6 & v7 HotSpot/RADIUS Docs** (`help.mikrotik.com/docs/spaces/ROS`) | RouterOS `v6.49.x` & `v7.x` | Vendor docs | Authoritative specification for local HotSpot login templates, `login.html`, Walled Garden, `Mikrotik-Total-Limit`, `Mikrotik-Rate-Limit`, WireGuard (v7), IKEv2 (v6) | **Adopted as authoritative technical reference** for independent templates & `LP-02`/`LP-03` Connector (verified on real hardware in Phases 15, 27–28) |
| **Captive Portal Alternatives** | **CoovaChilli / openNDS** | Upstream stable (`GPL-2.0` / `GPL-3.0`) | `GPL` | Linux-router captive portal daemons; require replacing MikroTik HotSpot firmware/daemon | **Rejected**: Violates `A05`/`A07` (must run on existing partner MikroTik RouterOS v6/v7 preserving original HotSpot pages & local vouchers) |
| **AAA Runtime & Protocol** | **FreeRADIUS `v3.2.x` Official Docs + RFC 2865 / 2866 / 5176** | `312acd93702d588472a8f1afca82793e2a46be85` (`3.2.11`) | `GPL-2.0` (daemon) / IETF RFCs | Industry-standard standalone AAA daemon; mature `rlm_rest`, Unlang, `radclient`, MikroTik dictionary | **Approved standalone runtime service** (sole AAA engine) |
| **Multi-Tenant Isolation & Concurrency** | **MariaDB `10.11 LTS` InnoDB & Laravel 12 Official Docs** | MariaDB `10.11.19` / Laravel `12.x` | `GPL-2.0` (DB) / `MIT` | Native `InnoDB` row locking (`SELECT ... FOR UPDATE`), `DECIMAL(18,4)`, Laravel Policies & global/explicit `partner_id` scopes | **Approved runtime & framework** for independent tenancy & atomic quota engine |
| **ISP Billing & Double-Entry Clearinghouse Settlement** | **No suitable OSS multi-partner roaming clearinghouse** (evaluated PHPNuxBill, RADIUSdesk, daloRADIUS, Kill Bill) | N/A | Various (`GPL` / `Apache-2.0` Java) | Single-ISP billing tools lack megabyte-level cross-partner clearing, 4-state non-auto-closing statements (`A31–A35`), and `YER` 2-decimal double-entry ledgers; Kill Bill requires heavy Java/JVM microservice footprint violating `A46` single-VPS cost | **Independent implementation** in Laravel 12 + MariaDB `DECIMAL(18,4)` |
| **Container Runtime & Orchestration** | **Docker Engine & Compose v2 Spec** (`docs.docker.com/compose/`) | Compose Spec v2 (`docker-compose.yml`, `docker-compose.prod.yml`) | `Apache-2.0` (CLI/spec) | Standardized single-host multi-container isolation (`PHP-FPM`, `Nginx`, `MariaDB`, `FreeRADIUS`, `Valkey`) with read-only mounts and pinned tags | **Adopted as deployment runtime**; no Kubernetes/Swarm overhead added (`A46` single-VPS constraint) |
| **VPN Transport & Web Security** | **WireGuard Protocol Docs** (`wireguard.com/protocol/`) & **OWASP ASVS / Cheat Sheet Series** (`owasp.org`) | WireGuard (RouterOS v7 native) / OWASP ASVS `4.0.x` | `GPL-2.0` (kernel) / `CC-BY-SA-4.0` (docs) | Modern authenticated encrypted UDP tunnel for v7 (`A06`) and authoritative web/API hardening guidance (CSRF, RBAC, rate limiting, secret redaction, `A37–A41`) | **Adopted as security reference**; RouterOS v6 uses validated compatible encrypted fallback (IKEv2/IPsec); physical tunnel verification gated to Phases 15 & 27–28 |
| **External Backup OAuth Storage** | **Google Drive API v3 & OAuth 2.0 `drive.file` Scope** (`developers.google.com/drive/api`) | Drive REST API `v3` | Proprietary Google API terms | Narrow least-privilege `drive.file` scope limits app access strictly to app-created encrypted backup snapshots (`ADR-013`, `Q23–Q29`); no broad Drive read/write | **Adopted for Phase 24 external backup adapter**; live OAuth/quota/restore proof remains `EXTERNAL_BLOCKED` until authorized Google Drive test account is connected |

---

## 3. Requirement-to-Reference-to-Adoption Matrix (Step 02.5)

Every core Wi-Fi Roam requirement and supplemental `LP` requirement is explicitly assigned an adoption strategy. **Zero full reference applications are obligatory**, and **zero requirements without an OSS reference are omitted**:

| Requirement ID(s) | Wi-Fi Roam Capability | Adoption Strategy | Guidance / Runtime Source | Required Redesign for Tenancy, Quota, Sessions & Funding |
| :--- | :--- | :--- | :--- | :--- |
| `REQ-ARCH-001`, `REQ-TENANT-001/002` | Modular Monolith, RBAC, Multi-Network Read-Only Tenant Isolation | **Independent** | Laravel 12 official docs (`MIT`) | Custom `partner_id` scoping across APIs, jobs & exports; historical network ownership preserved on transfer |
| `REQ-GUEST-001`, `REQ-AUTH-001`, `REQ-VOUCHER-001` | Direct Account-Free Guest Use (`A13`), 3 Credential Modes (`A15`), Batches, Printing/QR | **Independent (Reference-Guided)** | PHPNuxBill (print/QR layout idioms only) | Built from scratch in Laravel/Vue; eliminates mandatory customer records; enforces strict 3-mode secret checks & funded promo checks |
| `REQ-PKG-001`, `REQ-ACT-001` | 4 Package Models (`ADR-012`), First-Use Activation (`A18`) | **Independent** | Original Wi-Fi Roam design | Immutable `package_versions`; fail-closed `TIME_ONLY`/`DATA_UNLIMITED`; atomic one-time `activated_at_utc` |
| `REQ-QUOTA-001`, `REQ-ROAM-001`, `REQ-RECON-001`, `REQ-ACCT-001` | Atomic Quota Engine, Global Single-Session Roaming, 300s Cumulative 64-bit Accounting | **Independent** | Original design + RFC 2865/2866/5176 | Single authoritative MariaDB/InnoDB row-locked quota store; `UNCERTAIN` lock on missing `Stop`/reboot; idempotent delta accounting |
| `REQ-NET-001..005` | Local Egress, RouterOS v6/v7, VPN (WG/IKEv2), Local Coexistence, FreeRADIUS Bridge | **Standalone Runtime + Independent Adapter** | FreeRADIUS `v3.2.x` + OpenWISP `rlm_rest` pattern + MikroTik docs | FreeRADIUS runs standalone with zero direct quota writes; Laravel owns all grant/accounting decisions; local vouchers untouched |
| `REQ-FUND-001`, `REQ-BILL-001`, `REQ-LEDGER-001`, `REQ-SETTLE-001`, `REQ-ARCHV-001`, `REQ-FRAUD-001` | Funded Sponsorship & Stock Funding Attestation (`OD-20261221-STOCK-FUNDING`), Versioned Tariffs/Commissions, Double-Entry Ledger, 4-State Statements, Archives, Anomaly Holds | **Independent** | Accounting best practices (no OSS reference fits) | Built from scratch in `DECIMAL(18,4)`; `YER` 2-decimal display; zero on-server customer purchase/checkout/refund (`ADR-010/011`, `OD-20261221-RELEASE-ACCESS`); atomic cash/deferred-liability stock funding with zero `sales_orders`/`sold_at`/agent side effects; immutable snapshots & linked reversals |
| `REQ-OPS-001`, `REQ-UPD-001`, `REQ-AUDIT-001`, `REQ-UI-001` | Monitoring, Encrypted Local + Google Drive Backup (`Q23–Q29`), Updater, Bilingual RTL/LTR UI | **Independent** | Laravel / Vue 3 / OpenSSL / Google OAuth 2.0 REST | Role-restricted SPA; automatic AES-256-CBC + independent recovery key + off-server binlogs; Western digits `0–9`; WCAG 2.2 AA |
| `LP-01`–`LP-07` | HotSpot Login Page Management, Safe Connector & Immutable Pre-Change Baseline Backup | **Independent** | MikroTik RouterOS docs + `OD-20261220-HOTSPOT` | Shared service & dual UI entry points inside existing SPA; protects original partner HotSpot pages & local auth; fail-closed unsupported adapters |
| `REQ-BRAND-001`, `REQ-OSS-001`, `REQ-SCOPE-001` | Bilingual Identity & Owner-Controlled License (`ADR-008`), OSS Provenance Governance (`A44`), Mandatory v1 Release Scope & Deferred Gates (`OD-20261221-RELEASE-ACCESS`, `A45–A46`) | **Independent** | Original Wi-Fi Roam governance (no OSS reference applies) | All-Rights-Reserved source-available ownership; verified upstream SHA/license registry with zero unauthorized code copy; deferred agent/customer portals gated `false` by default |

---

## 4. Architectural Reuse & Integration Boundaries (Step 02.7 | `ADR-008`)

1. **Independent Application Core**: The Laravel 12 backend and Vue 3 SPA are 100% original owner-controlled source-available code (`ADR-008`). No upstream application foundation (`PHPNuxBill`, `RADIUSdesk`, `OpenWISP RADIUS`, `daloRADIUS`) is imported or required at runtime.
2. **Single Authoritative Quota Engine**: MariaDB/InnoDB inside the Laravel application is the **sole authoritative store** for voucher balances, reservations, `UNCERTAIN` locks, and financial journals. FreeRADIUS SQL counters (`rlm_sqlcounter`) or upstream schemas are **prohibited** so no competing quota engine can exist.
3. **Standalone FreeRADIUS Runtime Contract**: FreeRADIUS runs as a separately configured process/container communicating strictly over a private loopback/internal HTTP interface (`rlm_rest` with shared bearer/internal auth) and UDP/RADIUS over encrypted VPN to MikroTik routers. FreeRADIUS holds **zero write privileges** to Wi-Fi Roam financial, voucher, or ledger tables.
4. **Permissive Component Data & Privilege Isolation**: All Composer (`MIT`/`BSD-3-Clause`/`Apache-2.0`) and npm (`MIT`/`ISC`/`BSD`/`Apache-2.0`) libraries execute strictly within application-layer boundaries without external telemetry, hidden network calls, or copyleft licensing obligations, and infrastructure services (`MariaDB`, `FreeRADIUS`, `Valkey`, `Nginx`) remain isolated processes over explicit network/socket boundaries.
