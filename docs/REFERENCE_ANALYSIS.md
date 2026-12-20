# Wi-Fi Roam — Open-Source Reference Analysis (Phase 02)

- **Document Version**: 1.0
- **Date**: 2026-12-19
- **Roadmap Coverage**: Phase 02 (Steps 02.1–02.5, 02.7–02.8; see [docs/LICENSES.md](LICENSES.md) for Step 02.6)
- **Requirement Link**: `A44`, `REQ-OSS-001`

---

## 1. Pinned Reference Inventory (Verified 2026-12-19)

All upstream commit SHAs below were verified directly via `git ls-remote` against GitHub on `2026-12-19`:

| Project | Repository URL | Verified Pinned Revision (SHA / Ref) | License | Role in Wi-Fi Roam |
| :--- | :--- | :--- | :--- | :--- |
| **PHPNuxBill** | `https://github.com/hotspotbilling/phpnuxbill` | `fe5830916aede41648fe92ef2310aa2d246992f9` (`2025.10.25 Legacy`) | GPL-2.0-or-later | Reference only (voucher UX, print templates, MikroTik/agent flows) |
| **RADIUSdesk (`rdcore`)** | `https://github.com/RADIUSdesk/rdcore` | `c7059a871269ec54ca095503a85c394704db05ed` (`HEAD`) | GPL-3.0 | Reference only (FreeRADIUS policy patterns, NAS grouping, session tracking) |
| **FreeRADIUS** | `https://github.com/FreeRADIUS/freeradius-server` | `312acd93702d588472a8f1afca82793e2a46be85` (`v3.2.x`; latest stable `3.2.11`) | GPL-2.0 (server) / BSD (client lib) | **Approved standalone runtime AAA service** |
| **OpenWISP RADIUS** | `https://github.com/openwisp/openwisp-radius` | `dd905ff74ac80614cbb22d1a897c6cb552f632c8` (`1.3.3`) | GPL-3.0 | Extended reference only (`rlm_rest` HTTP policy bridge & multi-org patterns) |
| **daloRADIUS** | `https://github.com/lirantal/daloradius` | `9e09fd292518b5a00b083702ae73dcbde0a085d4` (`HEAD`) | GPL-2.0 | Extended reference only (voucher batch & RADIUS SQL schema inspection) |
| **Laravel** | `https://github.com/laravel/laravel` | `238e7861b16b8ee97a20488fc239e4c614e2793e` (`HEAD`) | MIT | **Approved backend framework** (exact version pinned in Step 06.4) |
| **Vue.js (`core`)** | `https://github.com/vuejs/core` | `c4718f17f1b168317f326c916419ca26696ffced` (`HEAD`) | MIT | **Approved frontend framework** (exact version pinned in Step 06.4) |

---

## 2. Project-by-Project Evaluation (Steps 02.1–02.4, 02.8)

### 2.1 PHPNuxBill (Step 02.1)
- **Strengths Observed**: Practical MikroTik hotspot voucher generator, customizable HTML print templates, QR code support, multi-router management, agent/reseller flows, and a lightweight `radius.php` REST hook.
- **Architectural Gaps vs. Wi-Fi Roam**:
  - Designed for single-operator ISP billing rather than multi-partner roaming clearinghouses.
  - Lacks atomic MariaDB row-locked quota reservations, global single-session cross-network handovers, and double-entry partner settlement ledgers with immutable monthly archives.
  - Legacy PHP structure (non-Laravel, procedural/custom framework) and GPL-2.0-or-later license.
- **Decision**: Study voucher printing layouts and MikroTik field idioms; **do not import code**.

### 2.2 RADIUSdesk (`rdcore` & Companion Repos) (Step 02.2)
- **Strengths Observed**: Mature FreeRADIUS integration, NAS/realm grouping, voucher batching, dynamic attributes, and companion repositories (`rd_login` GPL-2.0, `rd_client` PWA).
- **Architectural Gaps vs. Wi-Fi Roam**:
  - Built on CakePHP + ExtJS/custom stack (not Laravel/Vue), tightly coupled to its own schema and `radacct` counters.
  - No built-in megabyte-level cross-partner clearinghouse, versioned per-network tariff snapshots, or double-entry accounting ledger.
  - GPL-3.0 copyleft license conflicts with keeping Wi-Fi Roam's license choice open until owner approval.
- **Decision**: Study FreeRADIUS Unlang/NAS grouping concepts; **do not import code**.

### 2.3 FreeRADIUS (Step 02.3)
- **Approved Runtime Role**: Standalone AAA daemon (`v3.2.x` stable series, e.g. `3.2.11`) running in its own isolated container/service.
- **Key Integration Mechanisms**:
  - `rlm_rest` module: Synchronous HTTP/JSON policy bridge over private internal network to Laravel for `Access-Request` authorization and durable `Accounting-Start/Interim/Stop` delivery (eliminating dual-source-of-truth balance mutations in SQL triggers).
  - `clients.conf` (or SQL `nas` table synced from Wi-Fi Roam): Per-router unique shared secrets bound to authenticated VPN peer IPs.
  - MikroTik vendor dictionary (`dictionary.mikrotik`): Candidate attributes `Mikrotik-Total-Limit`, `Mikrotik-Total-Limit-Gigawords`, `Mikrotik-Rate-Limit`, `Session-Timeout`, plus standard `Acct-Input-Octets`, `Acct-Output-Octets`, `Acct-Input-Gigawords`, `Acct-Output-Gigawords`, `Acct-Session-Id`, `Class`.
  - `radclient` / `Disconnect-Request` (RFC 5176 CoA/DM): Requires device/version verification in Phases 07.9, 15, and 27–28.
- **Items Explicitly Requiring Phase 07.9 Executable Proof**:
  1. Exact `rlm_rest` timeout/retry behavior under fail-closed authorization and durable accounting.
  2. Three guest credential modes (username-only, equal, distinct) with RouterOS PAP/CHAP/HTTPS login without empty-password bypass.
  3. 64-bit Gigawords reconstruction and direction mapping on MikroTik.
  4. `Class` attribute echo across `Access-Accept` → `Accounting-Start/Interim/Stop`.

### 2.4 Laravel & Vue.js Framework Fit (Step 02.4)
- **Laravel (MIT)**: Verified support cycle shows **Laravel 12** (PHP 8.2–8.5, security fixes until Feb 24, 2027) and **Laravel 13** (released Mar 17, 2026, PHP 8.3–8.5, bug fixes until Q3 2027, security fixes until Mar 17, 2028). Provides native InnoDB transactions (`DB::transaction`, `lockForUpdate`), Eloquent migrations, Policies/Gates, Sanctum API auth, Queues (database driver initially, Redis optional), Scheduler, and Localization. Final version pinning is deferred to **Step 06.4** per roadmap rules.
- **Vue.js 3 + TypeScript + Tailwind CSS + Vite (MIT)**: Clean SPA/modular UI architecture with Pinia, Vue Router, Vue I18n (RTL/LTR + English digits `0–9`), Lucide Icons, and Chart.js.

### 2.5 Extended Open-Source References (Step 02.8)
- **OpenWISP RADIUS (`openwisp/openwisp-radius`, GPL-3.0, Python/Django)**: Best-in-class reference for decoupling FreeRADIUS from application business logic via `rlm_rest` HTTP endpoints with token authentication and clean REST contracts. Rejected as a codebase due to Python/Django stack mismatch and GPL-3.0 license; its `rlm_rest` architectural pattern is adopted conceptually in [docs/RADIUS.md](RADIUS.md).
- **daloRADIUS (`lirantal/daloradius`, GPL-2.0, PHP)**: Useful legacy reference for FreeRADIUS SQL tables and voucher batch reporting, but suffers from legacy PHP architecture, lack of double-entry financial clearing, and GPL-2.0 licensing. Rejected for code reuse.

---

## 3. Requirement-to-Reference Mapping & Integration Boundaries (Steps 02.5 & 02.7)

| Wi-Fi Roam Capability | Strategy | Guidance Source | Boundary Rule |
| :--- | :--- | :--- | :--- |
| Modular Monolith, RBAC, Tenant Isolation | **Independent** | Laravel official docs | Native Laravel Policies + server-side tenant scopes |
| Voucher Lifecycle, 3 Guest Modes, Printing/QR | **Independent (Reference-Guided)** | PHPNuxBill (print UX only) | Built from scratch in Laravel/Vue; zero copied PHP |
| Quota Engine, Roaming & Session State | **Independent** | Original Wi-Fi Roam design | Single authoritative store in MariaDB/InnoDB |
| FreeRADIUS AAA Protocol & `rlm_rest` Bridge | **Runtime Service + Independent Adapter** | FreeRADIUS v3.2 docs; OpenWISP `rlm_rest` pattern | FreeRADIUS runs standalone; Laravel owns all balance decisions |
| Double-Entry Ledger, Billing, Statements, Archives | **Independent** | Accounting best practices | Built from scratch; zero reference project has this |
| MikroTik v6/v7 Templates & Local Coexistence | **Independent (Vendor-Doc Verified)** | MikroTik official docs + Phase 07.9/27 tests | Never copy unverified RouterOS scripts |

**Hard Integration Boundary (Step 02.7)**:
- PHPNuxBill, RADIUSdesk, OpenWISP RADIUS, and daloRADIUS remain **non-runtime reference projects only**. No files are copied from them into Wi-Fi Roam.
- FreeRADIUS remains a **separately configured standalone runtime service** communicating over a private authenticated interface.
