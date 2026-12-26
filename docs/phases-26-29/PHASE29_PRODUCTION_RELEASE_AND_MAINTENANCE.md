# Phase 29: Production Release, Commercial Configuration & Ongoing Maintenance Governance

> **Status**: `PREPARED_LOCALLY_GATED` — All stable release go/no-go gates, production deployment runbooks, commercial configuration checklists, and maintenance procedures are prepared locally. Actual `v1.0.0` release publication, owner-signed `LICENSE`/`NOTICE`, GitHub CI/CD tag release, live commercial terms, and production launch require explicit owner authorization and accepted real-world evidence. **No production release, remote mutation, or commercial launch has been executed.**

---

## Part 1: Stable Release Approval, Safe Deployment & Commercial Configuration (Steps 29.1–29.3)

### 1.1 Stable `v1.0.0` Go/No-Go Release Approval Gate (Step 29.1 — `A01`, `ADR-008`, `OD-20261220 [B]/[V]`, `OD-20261220-HOTSPOT` `LP-01`–`LP-07`)
Stable `Wi-Fi Roam v1.0.0` may be tagged and approved **only** when **all** mandatory gates below are `PASS` on the exact release-candidate commit SHA. **No missing essential gate may be treated as passed, and unavailable networks or docs/upload success never substitute for real hardware evidence.**

| Mandatory Release Gate | Required Accepted Evidence | Current Status |
|---|---|---|
| **1. Exact Source SHA & GitHub CI (`Linux Core` + `Release`)** | Exact candidate SHA on protected `main`, green PHPUnit/PHPStan/Pint/Vitest/ESLint/`vue-tsc`/Vite/Docker/Trivy + signed SHA-256 & `hotspot-templates.sha256` digests | `PENDING_OWNER_PUSH_AND_CI` |
| **2. Legal & Provenance Sign-Off (`ADR-008`)** | Owner-approved final `LICENSE` (Owner-Controlled Source-Available, All Rights Reserved — not OSI open-source) & `NOTICE` + third-party provenance (`docs/LICENSES.md`) | `PENDING_OWNER_LEGAL_SIGN_OFF` |
| **3. Physical Field & Coexistence Qualification (`27`–`28`)** | Accepted real MikroTik RouterOS v6/v7 enforcement, `3+2+5` + `D` denial (or owner-approved scoped coverage), local coexistence, and outage proof | `PENDING_PHYSICAL_PILOT` |
| **4. Login Page Management Field Proof (`LP-01`–`LP-07`)** | Verified admin/Connector flows, router-hosted unified page, preserved original baselines, per-profile v6/v7 qualification, local outage independence & scoped rollback (never inferred from file upload alone) | `PENDING_PHYSICAL_PILOT` |
| **5. Production Backup & Recovery Proof (`OD-20261220 [B]`)** | Live Google Drive OAuth (`drive.file`, free quota initially), independent recovery key outside VPS/GitHub, `<= 20` snapshots + `<= 15m` binlogs, and isolated restore proving `RPO <= 15m` & `RTO <= 60m` | `PENDING_PROVIDER_AND_VPS` |
| **6. Security, Finance, Privacy & Owner Commercial Approval (`Q29`)** | Balanced double-entry ledger, partner isolation, privacy/contractual agreements, funding sources, and explicit written owner `GO` decision | `PENDING_OWNER_APPROVAL` |

**Go / No-Go Decision Record**: `NO-GO (PREPARED_LOCALLY_GATED)` until all 6 gates above carry verified dated evidence and owner sign-off.

---

### 1.2 Safe Production Deployment Procedure (Step 29.2 — `OD-20261220 [B]`)
Execute **only after** Step `29.1` is explicitly approved (`GO`) during an authorized change window:
- [ ] **Pre-Deployment Backup & Recovery Verification**: Create and SHA-256-verify a fresh encrypted full snapshot (mirrored to approved Google Drive destination) + confirm `<= 15m` MariaDB `ROW` binlog checkpoint and independent owner recovery key availability.
- [ ] **Preflight & Exact Artifact Verification**: Run `infra/cloud/vps-preflight-check.sh` and verify the exact pinned `v1.0.0` release artifact inside `trusted_release_dir` (`sha256sum -c` + `hotspot-templates.sha256`; never deploy unverified moving `main`).
- [ ] **Versioned Installer / Updater Execution**: Deploy via `./install.sh` (fresh host) or `PlatformUpdaterService` (upgrade), run non-destructive migrations (`php artisan migrate --force`), verify `/health/live`, `/health/ready`, `/admin/monitoring/health`, and `wifi-roam:verify-recovery-state`.
- [ ] **Integrity & Launch Boundary**: Confirm pre/post data conservation and balanced ledger; if any integrity check fails, engage `recovery_grant_hold = true` and halt new grants until reconciled. Do not interpret the approved customer-access scope (`OD-20261225`) as production launch authorization; public production operation remains subject to Step `29.3`–`29.6` launch prerequisites and explicit release approval.

---

### 1.3 Actual Commercial Configuration & Page-Eligibility Separation (Step 29.3 — `ADR-009`–`ADR-012`, `OD-20261220-HOTSPOT` `LP-01`–`LP-05`)
Configure **only** owner-approved production values — **illustrative test fixtures are never used as live commercial pricing**:
- [ ] **Partners, Devices & Funding Sources**: Enroll only contracted partners, qualified RouterOS v6/v7 NAS devices (matching Step `27.9`/`28.12` compatibility matrix), approved funding sources, default currency (`YER`, 2-decimal display / `DECIMAL(18,4)` internal precision, zero implicit FX), and open monthly accounting periods (`Asia/Aden`).
- [ ] **Tariffs & Commissions (`ADR-009`, `ADR-010`)**: Publish effective-dated per-GB tariffs (shared / per-partner / per-package) and platform/agent commission rules per signed agreements — verifying zero duplicate fixed fee per interim report, sale-based commission disabled unless authorized external sale evidence exists, and no external payment capture or checkout; customer card purchases, if offered in the approved portal, use only the internal wallet.
- [ ] **Refunds, Expiry & Package Models (`ADR-011`, `ADR-012`)**: Confirm no-customer-refund policy and zero expiry breakage revenue remain active; enable **only** approved `DATA_ONLY` and data-capped `COMBINED` packages while keeping `TIME_ONLY` and `DATA_UNLIMITED` disabled/fail-closed by default.
- [ ] **Contractual Sample Verification**: Run an authorized sample voucher/network/funding/posting check confirming exact match to contractual terms without polluting live commercial books.
- [ ] **Strict Login Page Eligibility Separation (`LP-01`–`LP-05`)**: Keep Login Page Management publishing strictly separate from commercial tariff/commission setup (configuring commercial terms **never** grants router mutation). Publish managed pages **only** to explicitly enrolled, qualified network/router/profile targets with preserved original baselines and observed status — zero implicit fleet updates and zero mixing of local and unified financial records.

---

## Part 2: Onboarding, Ongoing Operations & Public Service Information (Steps 29.4–29.6)

### 2.1 Onboarding, Partner Agreements, Privacy & Legal Arrangements (Step 29.4 — `ADR-010`, `ADR-011`)
> **Governance Boundary**: A software runbook or template is **not** legal advice or regulatory approval. All contractual, privacy, and regulatory arrangements must be reviewed and approved by the project owner and responsible professionals before opening public service access.

- [ ] **Partner & Operator Agreements**: Signed partner onboarding agreements defining per-GB settlement tariffs, platform/agent commissions, funding obligations, monthly statement review/dispute windows, and HotSpot Login Page Management consent scope (`LP-03`).
- [ ] **Commercial & Refund Policy Alignment (`ADR-010`, `ADR-011`)**: Written service terms reflecting internal-wallet-only customer card purchases, recharge requests for review without automatic wallet credit, no external payment capture/checkout, no customer refunds for unused/partly used vouchers, zero expiry breakage revenue, and separation of external voucher sales from central consumption settlement.
- [ ] **Privacy & Data Retention**: Published privacy notice covering minimum personal data (guest/account-free default, optional voluntary customer binding), 7-year financial archive retention (`A28`/`Q29`), log redaction (`SecretRedactor`), and applicable local regulatory requirements.
- [ ] **Customer & Partner Support**: Defined support channels, escalation SLA, and operator responsibilities confirmed prior to public access.

---

### 2.2 Ongoing Production Operations & Login Page Maintenance Governance (Step 29.5 — `OD-20261220 [B]/[U]`, `OD-20261220-HOTSPOT` `LP-03`–`LP-05`)
Assign named operational responsibility (owner/ops/finance/support) and verify real staff capability before public launch (**never schedule paid services or real financial payouts without explicit owner approval**):

| Operational Domain | Cadence & Responsible Role | Mandatory Controls & Guardrails |
|---|---|---|
| **Health, RADIUS, VPN & Alerts** | Continuous (`24/7` alerts) — Operations | Monitor `/admin/monitoring/health`, Prometheus loopback scrape, WireGuard/IKEv2 handshake age, queue backlog, and TLS expiry |
| **Encrypted Backups & DR Drills (`OD-20261220 [B]/[U]`)** | 6h snapshots / `<=15m` binlogs / Quarterly isolated DR drill — Operations + Owner | Verify separate local & Google Drive (`drive.file`, free quota initially) timestamps, `<= 20` snapshot cap, `unknown` if quota unreadable, independent owner recovery key, and `RPO <= 15m` / `RTO <= 60m` |
| **Monthly Settlement, Payments & Anomaly Holds** | Monthly cycle — Finance Admin + Owner | Review `OPEN -> UNDER_REVIEW -> RECONCILED -> ARCHIVED` (`SHA-256`), resolve `HELD_FOR_REVIEW` anomalies, track `UNPAID`/`PARTIAL`/`PAID` (`RECORD_ONLY_NO_AUTO_TRANSFER`) |
| **Login Page Management Ops (`LP-03`–`LP-05`)** | Ongoing + planned releases — Operations + Partner Consent | Monitor verified page versions, stale/drift alerts, original/recovery snapshot integrity, consent/credential revocation, planned version preview & exact targeted rollout, failed-job recovery; **never enable automatic fleet publishing and never delete unique original baselines during routine backup rotation** |
| **Incident Response & Support** | On-demand — Support + Operations | Follow `docs/OPERATIONS_RUNBOOK.md`, preserve independent local HotSpot login during incidents, and keep all logs secret-redacted |

---

### 2.3 Bilingual Approved Service Information Publication (Step 29.6 — `A02`, `ADR-010`)
Publish **only** owner-approved Arabic & English service information (`PublicWebsiteView.vue`, `/guest`, partner & customer manuals) after verifying exact alignment with the implemented authorized release:
- [ ] **External Voucher Acquisition & Direct Guest Use**: Clearly explain where/how to obtain unified vouchers externally when agreed, how to connect directly without any mandatory account or app (all 3 credential modes), and how to check remaining quota/status on `/guest`.
- [ ] **Support & No-Refund Service Terms**: Display approved customer/partner support channels and the versioned no-refund policy (`ADR-011`).
- [ ] **Strict Content Prohibitions**: Confirm **zero** online checkout/payment/recharge/renewal-for-payment/refund forms, **zero** public secrets or internal endpoints, **zero** invented/unapproved pricing, and **zero** claims of support for unqualified RouterOS models/versions.

---

## Part 3: Production Environment Records & Post-Release Maintenance (Steps 29.7–29.8)

### 3.1 Non-Secret Production Environment & Login Page Handover Record (Step 29.7 — `OD-20261220 [B]/[V]`, `OD-20261220-HOTSPOT` `LP-04`, `LP-07`)
Populate **only** with verified production observations after Steps `29.1`–`29.6` execute (**never publish live secrets, private partner data, router credentials, OAuth tokens, or backup keys in the public repository; label any unverified/unknown entry honestly**):

| Production Inventory Item | Non-Secret Verified Reference (Populate Post-Launch Only) | Secret / Privacy Boundary |
|---|---|---|
| **Application Release Tag & Commit SHA** | `PENDING_STABLE_RELEASE` (`v1.0.0` target) | Public tag & SHA-256 manifest only |
| **Runtime & Service Versions** | `Ubuntu 24.04 LTS` / `MariaDB 10.11.19` / `Valkey 8.0` / `FreeRADIUS 3.2.6` / `Nginx` / `PHP 8.2+` | Non-secret versions only |
| **Artifact & Hotspot Template Digests** | `RELEASE_MANIFEST_v1.0.0.json` + `hotspot-templates.sha256` | SHA-256 digests only |
| **Backup Destination & Recovery Key Ref** | `Google Drive OAuth 2.0 (drive.file, free quota initially)` + `Owner offline vault ref` | Zero tokens, zero key bytes, zero public links |
| **Login Page Management Inventory (`LP-04`, `LP-07`)** | Per-router/profile observed page release hash, widget state/position, `ORIGINAL_BASELINE`/`PRE_OPERATION` backup refs, approved scope, operator, verification date & limitations | Private partner IPs/credentials stored outside public repo |
| **Known Limitations & Deferred Scope** | Explicitly list any unqualified RouterOS models, deferred `TIME_ONLY`/`DATA_UNLIMITED` plans (`ADR-012`), disabled direct checkout/refunds (`ADR-010`/`ADR-011`), and pending scaling triggers | Must match actual verified evidence |

---

### 3.2 Continuing Post-Release Maintenance & Future Enhancement Backlog (Step 29.8 — `A45`, `A46`, `ADR-010`, `ADR-012`)
> **Governance Rule**: Every post-release backlog item requires **separate bounded owner authorization** and must preserve backward-compatible migrations, recovery safety (`RPO <= 15m` / `RTO <= 60m`), single-grant quota invariants, local HotSpot coexistence, and balanced double-entry accounting.

| Backlog Item | Purpose & Expected Impact | Mandatory Prerequisites & Safety Constraints | Authorization State |
|---|---|---|---|
| **1. Security & Dependency Maintenance** | Timely OS, PHP, Vue, MariaDB, Valkey, FreeRADIUS, and Trivy patch updates | Passing `Linux Core CI`, verified pre-update encrypted backup, `PlatformUpdaterService` SHA-256 gate | `ONGOING_POST_RELEASE` |
| **2. Measured Capacity Scaling (`A46`)** | Vertical VPS upgrade (`Tier 1 -> Tier 2/3`) or read/report tuning only when `26.1`/`28.8` triggers fire | Demonstrated live telemetry (`p95 > 50 ms`, CPU/disk `> 70%`, or `70%` session ceiling) + owner budget approval | `SEPARATE_OWNER_APPROVAL` |
| **3. Additional Partner & Router Onboarding** | Expand participating networks and newly tested RouterOS models/versions | Per-model `27.9`/`28.5` physical qualification, explicit partner agreement & `LP-03` consent | `SEPARATE_OWNER_APPROVAL` |
| **4. Deferred `TIME_ONLY` & `DATA_UNLIMITED` Plans (`ADR-012`)** | Optional commercial activation of time-only or open-data packages | Funded exposure ceilings, confirmed-byte-only partner settlement, physical RouterOS v6/v7 cutoff qualification & owner approval | `DEFERRED_FAIL_CLOSED` |
| **5. Advanced External/Online Payments & Refund Policy (`ADR-010`, `ADR-011`)** | Optional verified payment gateway integration or future refund workflow | Legal/accounting/regulatory sign-off, explicit funding & reversal rules, zero fictitious sale events | `DEFERRED_BY_OWNER` |
| **6. Native Mobile Applications (`A45`)** | Optional Android/iOS companion apps for balance, partner discovery, and notifications | Must never make accounts mandatory for basic guest voucher use (`A13`) | `FUTURE_BACKLOG` |
| **7. Passpoint / Hotspot 2.0 & Optional GPS Discovery Map** | Seamless IEEE 802.11u roaming and map-based active-network discovery | Hardware/OS capability verification, privacy review, and preservation of basic captive-portal guest flow | `FUTURE_BACKLOG` |
