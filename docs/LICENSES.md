# Wi-Fi Roam — Third-Party Licenses & Provenance Register

- **Document Version**: 2.3 (Owner decision; prior audit retained)
- **Date**: 2026-12-20
- **Roadmap Coverage**: Phase 02 (`02.6`) & Phase 23 (`23.9`, `A44`)
- **Wi-Fi Roam Project License Status**: **APPROVED POLICY — public, owner-controlled source-available; rights reserved.**
> **Governance & Legal Notice (`ADR-008` / Step `02.6`)**: This register documents verified provenance, licenses, attribution obligations, and security/maintenance boundaries for all third-party components. It is technical provenance documentation—not a definitive legal opinion; final legal sign-off on draft `LICENSE` and `NOTICE` rests with the project owner prior to publishing a qualifying release.


---

## 1. Compatibility Policy & Zero Copyleft Contamination

All four hotspot/RADIUS reference projects studied in Phase 02 carry strong copyleft licenses (`PHPNuxBill` GPL-2.0+, `RADIUSdesk` GPL-3.0/GPL-2.0, `OpenWISP RADIUS` GPL-3.0, `daloRADIUS` GPL-2.0).

**Verified Compliance (Rule 22.4)**:
- Zero source code was copied or adapted from any GPL-licensed reference project.
- All Wi-Fi Roam backend (`backend/app/`) and frontend (`frontend/src/`) modules were authored independently using public RFCs (RFC 2865, RFC 2866, RFC 5176) and permissive dependencies.

---

## 2. Lockfile-Verified Application Dependency Register (Phase 23.9)

### 2.1 Backend PHP Dependencies (`backend/composer.lock`)
- **Production packages (`78` total)**:
  - `MIT`: `70` packages (including `laravel/framework`, `laravel/sanctum`, `symfony/*`, `nesbot/carbon`, `ramsey/uuid`)
  - `BSD-3-Clause`: `5` packages
  - `Apache-2.0`: `1` package
  - Dual-licensed `BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only`: `2` packages (`nette/schema v1.4.0`, `nette/utils v4.1.6`) — consumed under permissive `BSD-3-Clause`.
- **Development packages (`38` total)**:
  - `MIT`: `12` packages, `BSD-3-Clause`: `26` packages (including `phpunit/phpunit`, `laravel/pint`, `larastan/larastan`).
- **Copyleft-only PHP packages**: `0`.

### 2.2 Frontend JavaScript/TypeScript Dependencies (`frontend/package-lock.json` + `node_modules`)
- **Direct production dependencies (`5`)**:
  - `vue` (`3.5.48`, MIT), `vue-router` (`4.6.5`, MIT), `pinia` (`2.3.1`, MIT), `chart.js` (`4.6.3`, MIT), `lucide-vue-next` (`0.475.0`, ISC).
- **All production packages (`31` total)**:
  - `MIT`: `26`, `ISC`: `2`, `BSD-2-Clause`: `1`, `BSD-3-Clause`: `1`, `Apache-2.0`: `1`.
- **Development/build packages (`314` total)**:
  - `MIT`: `206`, `ISC`: `20`, `Apache-2.0`: `19`, `BSD-2-Clause`: `11`, `BlueOak-1.0.0`: `7`, `BSD-3-Clause`: `1`, `Python-2.0`: `1`, `CC-BY-4.0`: `1`, `(MIT OR CC0-1.0)`: `1`.
  - `47` optional non-Linux platform binary entries (`@esbuild/*`, `@rollup/*`, `fsevents`) are not installed on Linux x64; their upstream parent packages (`esbuild`, `rollup`, `fsevents`) are MIT-licensed.
- **Copyleft-only JS/TS packages**: `0`.

---

## 3. Runtime Infrastructure & External Services Provenance

| Component | Pinned Image / Source | License | Integration Boundary | Obligations & Status |
| :--- | :--- | :--- | :--- | :--- |
| **MariaDB Server** | `mariadb:10.11.19` | GPL-2.0 | Standalone DB service over TCP | External process/container; no static linking — **Compliant** |
| **FreeRADIUS Server** | `freeradius/freeradius-server:3.2.6-alpine` | GPL-2.0 (server) | Standalone AAA daemon over loopback HTTP/UDP | External process/container; custom configs original — **Compliant** |
| **Valkey (Queue/Cache)** | `valkey/valkey:8.0-alpine` | BSD-3-Clause | Standalone optional cache/queue broker | **Resolved in Phase 23.9 (`LIC-23.9-01`)**: replaced RSALv2/SSPLv1 `redis:7.4-alpine` with BSD-3-Clause Valkey |
| **Nginx** | `nginx:1.30.9-alpine` (`infra/docker/nginx/Dockerfile:10`) | BSD-2-Clause | Reverse proxy / TLS termination / SPA static hosting | Permissive infrastructure — **Compliant** |
| **PHP-FPM** | `php:8.2.37-fpm-bookworm` (`Dockerfile:4`, `infra/docker/php/Dockerfile:4`) | PHP-3.01 | Application runtime container | Permissive runtime — **Compliant** |
| **Node.js Build Stage** | `node:22.24.0-alpine` (`infra/docker/nginx/Dockerfile:3`) | MIT | Multi-stage frontend build only (not shipped in runtime stage) | Permissive build tool — **Compliant** |
| **Arabic/Latin Typography & PDF Fonts** | Web CSS stack (self-hosted Cairo variable and Tajawal static faces — `frontend/public/assets/fonts/`, original SIL OFL notices included, zero external CDN); Container PDF fonts (`fonts-noto-core` SIL OFL 1.1, `fonts-dejavu-core` Bitstream Vera/Public Domain — `infra/docker/php/Dockerfile:9`) | SIL OFL 1.1 / Bitstream Vera | Web CSS & headless Chromium PDF voucher/statement rendering | Zero external CDN calls; preserve OFL 1.1 & Bitstream Vera notices when bundled — **Compliant** |

---

## 3.1 Evaluated Reference Projects, Risks, Attribution & Permissive Alternatives (Step 02.6)

| Component / Reference | Source Repository & Pinned Revision | License | Security / Maintenance / Data-Model Risk | Attribution Obligation & Chosen Alternative |
| :--- | :--- | :--- | :--- | :--- |
| **PHPNuxBill** | `hotspotbilling/phpnuxbill` @ `fe583091` | `GPL-2.0-or-later` | Legacy procedural PHP, single-ISP mutable balance model, strong copyleft incompatible with `ADR-008` | **Zero code copied** (no attribution triggered); replaced by independent Laravel 12 modules |
| **RADIUSdesk (`rdcore` + `rd_login`)** | `RADIUSdesk/rdcore` @ `c7059a87` | `GPL-3.0` / `GPL-2.0` | CakePHP/ExtJS coupling, `radacct` schema lock-in, strong copyleft | **Zero code copied**; replaced by independent Laravel 12 + Vue 3 SPA |
| **OpenWISP RADIUS** | `openwisp/openwisp-radius` @ `dd905ff7` (`1.3.3`) | `GPL-3.0` | Python/Django stack mismatch, strong copyleft | **Zero code copied**; `rlm_rest` HTTP pattern implemented independently in PHP/Laravel |
| **daloRADIUS** | `lirantal/daloradius` @ `9e09fd29` | `GPL-2.0` | Legacy PHP architecture, no double-entry settlement, strong copyleft | **Zero code copied**; replaced by independent MariaDB schema & reporting engine |
| **Redis (Replaced)** | `redis:7.4-alpine` | `RSALv2 / SSPLv1` | Non-OSI dual source-available restriction risk for commercial hosting | **Replaced in `LIC-23.9-01`** by `valkey/valkey:8.0-alpine` (`BSD-3-Clause`); preserve BSD notice |
| **Laravel, Vue 3 & Lockfile Deps** | `backend/composer.lock` & `frontend/package-lock.json` | `MIT` / `BSD` / `ISC` / `Apache-2.0` | Low; verified `0` copyleft-only packages in lockfiles | Preserve upstream copyright & license notices in `NOTICE` and release bundles |

---

## 4. Owner-approved repository license policy (ADR-008)
- Public repository and source inspection; all rights in owner-owned code reserved. Commercial use, modification and redistribution outside explicit authorized permission are not granted by public availability.
- No MIT, Apache, GPL, AGPL or other open-source license is granted for the owner-owned code by this decision. Third-party components and applicable GitHub terms retain their own rights and obligations.
- Preserve notices and provenance, verify exact lockfiles, images and distribution contents at the release SHA. The previous dependency inventory is a historical audit, not fresh verification. Review the copyright notice, exact rights holder and any actual release/bundled components before publication.

## V1.4 approved consistency and execution placement

APPROVED V1.4 CONSISTENCY AND EXECUTION-ENVIRONMENT CLARIFICATION (2026-12-20)
1. The current release has no direct customer purchase, on-server sale/payment capture, checkout, recharge, renewal-for-payment or customer refund (unused or partly used cards); no ordinary refund window or approval role. Authentic authorized externally evidenced sale/inventory/funding records are separate; no fictitious financial event. Authorized cancellation is not a repayment. Linked accounting corrections/reversals remain mandatory. Unused or expired allowance creates no usage billing, network payable, usage revenue or customer cash balance. Only actual confirmed consumption is settled per serving network. Platform and agent commission agreement/basis/version controls remain unchanged.
2. Approved YER two-decimal display, exact internal monetary precision, one effective tariff across common/per-network/per-package options, versioned prices/policies/commissions and no retroactive financial recalculation remain binding. Models for data/time/combined/data-unlimited are supported; time-only and open/data-unlimited commercial activation deferred; future open network settlement on confirmed bytes only. Interim accounting: 300 seconds; local bounded enforcement and prompt Start/Stop/reconciliation remain mandatory.
3. Phase 04 designs existing-module Page Management and Backup & Recovery service/API ownership; Phase 05 designs scoped target/profile, page draft/release/manifest, immutable original baseline, prior/pre-change snapshot, desired vs verified observed deployment/version, job/consent/audit; backup policy/provider/job/catalog/log checkpoint/key reference/status/evidence. Phase 08 shared settings/jobs and Phase 09 RBAC; Phase 10 Connector plus protected router-file baseline and lab fixtures. Final branded router-local assets in 20/21.5. No dependency on the future Phase 24 full database backup to protect an original page in Phase 10. All page actions share one Connector, existing authorization and exact per-profile scope. No page action changes accounting, local login or WAN routing.
4. Backup & Recovery in Phase 21 is a real role-restricted navigation, validated persisted settings and available real status/account action contract; missing runner/provider actions must be disabled with explicit Phase 24 reason, never active fake controls or invented status. Phase 21.11 and 23.7 verify existing available actions and record the only staged backup-specific capability, assigned to 24.5–24.10 (not permission to defer unrelated required functions). Phase 24 completes all backup UI actions, actual local/Google Drive transfer, automatic encryption, manual and automatic jobs, schedule/count, actual quota/unknown state, independent key and verified off-host binary-log chain and recovery; 24.10 is full acceptance. Use a separate disposable Linux recovery environment and authorized free Google Drive test account, no production VPS required. If provider/account/space is unavailable, local independent recovery can prove generic recovery only; actual Drive proof and required acceptance remain blocked/pending, with needed owner access explicitly reported; no substitute fake pass. Production account/destination requalified in 26–28.
5. Defaults: full backup every 6h; maximum 20 verified full snapshots (oldest pruned only after new verified replacement; transient staging not counted); names include Asia/Aden weekday/date/time and unambiguous UTC/unique identifier. Admin may adjust schedule/count within cap and recovery targets. Original router baseline/pre-change records and needed incremental log chain are protected separately, not rotated as the 20 full database snapshots. Automatic encrypted transfer, protected independent recovery key, real quota/status, no implicit deletion on account change, no paid service without separate approval. Off-host binlogs continuously/within 15 minutes; target RPO <=15 min, RTO <=60 min including recovery reconciliation, actual measured proof required. Never claim local-only results as external success.
6. Environment classification: local drafting/implementation/tests may use isolated Linux/Docker/VM and real MariaDB/FreeRADIUS. Preserve owner-directed step-by-step authorization, PR and exact-candidate CI workflow; no unsupported forward progression. Linux Core and Linux Release run concurrently; required Release tests before final package/image, applicable artifact checks then both paths pass on actual candidate SHA before merge; no Windows packages for this Linux project. Phase 24 and 25 software implementation/qualification can be conducted in isolated lab without production VPS; exact CI/Alpha gate still required. Phase 26.1–26.2 sizing/research local; 26.3–26.8 actual authorized VPS/DNS/TLS/security/VPN/provider/monitoring. Phase 27 exact candidate staging and authorized actual router/profile evidence; Phase 28 local preparation/software checks plus actual multi-network device/field/pilot evidence; Phase 29 local planning only until real accepted RC, approved terms and explicit production deployment authorization. No simulation certifies field operation, no unauthorized purchase/deployment/router mutation, and no unperformed test claimed passed. Preserve phase gates and existing special step order 06.4 before 06.1–06.3, 12.5 before 12.2–12.4.
7. The corrections reconcile approved requirements and placement, not new commercial decisions or new roadmap IDs. All active source references are the versions bundled in this release: Technical Specification v2.3, Master Development Roadmap v2.3, Mandatory AI Development Rules v2.3, Owner Decisions EN v1.2, Login Page Management Specification EN v1.1, Detailed Implementation Guide EN v1.4 and execution package EN v1.4. Earlier releases are historical only. All unresolved actual tariff/contract/funding values, provider access/capacity, qualification, legal/application readiness and implementation evidence remain genuinely pending.
