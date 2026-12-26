# WiFiRoam — Phase VIS-05 Production Qualification, CI/CD & Release Readiness Report

## Final Release Decision

**FINAL DECISION: `NOT READY FOR PRODUCTION`**  
**Phase VIS-05 Status:** `BLOCKED` (Code, static gates, release pipelines, backup scripts, SBOM, and documentation are `IMPLEMENTED`; production promotion is **blocked** until mandatory external gates — GitHub CI/CD dynamic suite, live GitHub branch-protection audit, Staging deployment + restore + k6 load qualification, physical MikroTik RouterOS v6/v7 + FreeRADIUS field tests, controlled pilot, and explicit Owner sign-off — are executed and verified with real evidence).

---

## 1. Exact Release Candidate Identification

| Field | Verified Value |
| --- | --- |
| Project / Repository | `WiFiRoam` (`https://github.com/bingattban/WiFiRoam.git`) |
| Proposed Release Candidate Version | `v2.1.0-vis-rc1` |
| Source Baseline | Rolling in-place baseline built on `WiFiRoam-The new visual identity.zip` (no `.git/` directory present in uploaded archive; Git commit SHA to be recorded upon owner push to GitHub) |
| Target Branch | `main` (via protected Pull Request only — never direct push) |
| Backend Lockfile (`backend/composer.lock`) | Preserved unmodified — `78` prod / `38` dev packages — SHA-256 `8b76d19493c04b7f0cd2710919b7a50d9c31b39929a6544d067d03a6c79aacc6` |
| Frontend Lockfile (`frontend/package-lock.json`) | Preserved unmodified — `31` prod / `314` dev (`345` total) packages — SHA-256 `2181ce81801c3e5f915d6146193c2c0fb19c1ceec043ef0f2fb667354a8e0b07` |
| Software Dependency Inventory (SBOM) | `docs/RELEASE_VIS_05_SBOM_AND_MANIFEST.json` |
| Additive Database Migrations | `2026_12_26_000001_add_visual_tier_to_packages_table.php`, `2026_12_26_000002_create_branding_management_tables.php` (both additive & backward-compatible) |
| OpenAPI Specification (`docs/openapi.yaml`) | `174` paths, `190` operations (`100%` 1:1 route sync verified by `verify-openapi-sync.py`) |
| Default Branding Asset Revision | Revision `0` (`30` canonical optimized assets in `frontend/public/assets/branding/defaults/`, `2,273.7 KB` total; `9` legacy files preserved for backward compatibility) |
| Cumulative Change Scope (VIS-01..05) | `56` added files, `32` modified files, `0` deleted files, `0` unauthorized modifications to financial ledger, wallet, settlement, roaming, or RADIUS AAA business rules |

---

## 2. Quality Gate Classification Matrix (No Arbitrary Percentages)

| Gate ID | Quality / Qualification Gate | Status | Evidence / Blocker |
| --- | --- | --- | --- |
| `QG-01` | Phase VIS-01 Branding Asset Optimization & Centralized Management | `IMPLEMENTED` | `30` canonical assets verified (`verify-vis-gates.py` PASS); PHPUnit & Vitest deferred to CI |
| `QG-02` | Phase VIS-02 Unified Design System, 3-Mode Theme & WCAG 2.2 AA | `IMPLEMENTED` | `22/22` WCAG AA pairs (`5.47:1`–`17.92:1`), `theme-init.js` CSP-safe; Vitest/build deferred to CI |
| `QG-03` | Phase VIS-03 Functional Integration, `visual_tier` & Voucher Print | `IMPLEMENTED` | `14` routes + `446` Stitch refs + `OFFLINE_NON_URL_V1` QR preserved; PHPUnit/Vitest deferred to CI |
| `QG-04` | Phase VIS-04 Static Gates (`php -l`, `bash -n`, `node --check`, VIS/OpenAPI/Stitch/RADIUS contract) | `VERIFIED` | `296` PHP files, `33` bash scripts, `3` JS/MJS, `174` OpenAPI paths, `446` Stitch refs, `30` assets, `7` SVGs, `5` Hotspot Zero-CDN files, `radius-rest-json-contract.py` all `PASS` |
| `QG-05` | GitHub CI/CD (`ci.yml` + `release.yml`: Pint, Larastan, PHPUnit/MariaDB, ESLint, Prettier, `vue-tsc`, Vitest, Vite, Trivy, Gitleaks, Playwright) | `NOT STARTED` (deferred to push) | Offline sandbox has no `vendor/`, `node_modules/`, MariaDB, Docker daemon, or Chromium; workflows updated and ready for GitHub Actions run |
| `QG-06` | Repository Branch Protection & Git Governance (`main`) | `BLOCKED` | Requires live GitHub repository settings inspection with owner authorization after pushing RC |
| `QG-07` | Release Artifact Build, Checksums & SBOM | `IMPLEMENTED` | `RELEASE_VIS_05_SBOM_AND_MANIFEST.json` generated; `release.yml` updated to enforce `verify-vis-gates.py`, verify canonical branding defaults in tarball, and exclude `branding/overrides`; signed Linux tarball build deferred to CI |
| `QG-08` | Staging Deployment & Persistent Storage Verification | `BLOCKED` | `docker-compose.prod.yml` mounts persistent `app_storage_data:/var/www/html/storage`; live Staging deployment not yet executed |
| `QG-09` | Backup & Isolated Restoration Qualification (DB + `branding/overrides`) | `BLOCKED` | `infra/scripts/backup-recovery-bundle.sh` upgraded to package `branding/overrides` + SHA-256 manifest (`bash -n` PASS); live isolated restore drill pending Staging |
| `QG-10` | Staging Production-Like Load Qualification (`k6`) | `BLOCKED` | `infra/loadtest/k6-stage13-workload.js` extended with `branding_manifest_caching` ETag/304 (`p(95)<200ms`); live execution pending Staging |
| `QG-11` | MikroTik RouterOS v6/v7 & FreeRADIUS Field Qualification | `BLOCKED` | `hotspot/v1/*.html` Zero-CDN verified (`0` external URLs); physical RouterOS v6/v7, CGNAT/Starlink, WireGuard/IKEv2, CoA, and multi-network roaming require field lab hardware |
| `QG-12` | Controlled Pilot Deployment | `BLOCKED` | Requires Staging, CI, and field lab gates closed first |
| `QG-13` | Rollback Plan & Verification | `IMPLEMENTED` | Procedures documented below; live Staging rollback drill pending |
| `QG-14` | Explicit Owner Approval for Production | `BLOCKED` | Pending owner review of CI, Staging, Field Lab, and Pilot evidence |

---

## 3. CI/CD Pipeline Verification (`.github/workflows/ci.yml` & `release.yml`)

- **Approved Pipeline Architecture Preserved:** Both `Linux Core CI` (`ci.yml`) and `Linux Release Pipeline` (`release.yml`) retain parallel verification (`backend-core`, `frontend-core`, `infra-scripts-check`) gating `package-and-verify-linux-release` (`needs: [verify-candidate]`).
- **New VIS Gates Enforced Without Weakening Existing Thresholds:**
  - `node --check public/theme-init.js` added to frontend verification.
  - `python3 infra/scripts/verify-vis-gates.py` and `python3 infra/scripts/verify-openapi-sync.py` enforced in both `ci.yml` and `release.yml`.
  - `release.yml` tarball assembly explicitly excludes `backend/storage/app/branding/overrides` (preventing deployment overwrites of active GM branding overrides) and asserts `frontend/public/theme-init.js` and `frontend/public/assets/branding/defaults/logo.svg` are present in the release tarball.
- **Existing Security Scanners Preserved:** `composer audit`, `npm audit --omit=dev --audit-level=high`, `gitleaks/gitleaks-action@v2`, and `aquasecurity/trivy-action` (`HIGH,CRITICAL`, `exit-code: 1`) remain unmodified and mandatory.

---

## 4. External Qualification & MikroTik/FreeRADIUS Field Test Matrix (`BLOCKED`)

Before moving to Pilot/Production, execute and attach real device logs for:
1. **MikroTik RouterOS v6 & v7 Hardware:** Hotspot captive portal rendering (`hotspot/v1/*.html`, Zero-CDN verified), lightweight branding delivery without external internet access, local internet breakout (zero central traffic relay), WireGuard (v7) & IKEv2 (v6) tunnels over CGNAT/Starlink.
2. **FreeRADIUS AAA & Roaming:** `Access-Request`/`Accept`/`Reject`, `Accounting Start`, `Interim-Update`, `Stop`, RFC 5176 CoA/Disconnect-Request, duplicate/delayed accounting packet handling, cross-network roaming with unified voucher balance, validity, and device limits.
3. **Physical Voucher Print & QR Scan:** A4/thermal print output from `VoucherPrintService.php` (`@media print { color-scheme: light }`) scanned by real Android/iOS cameras verifying `OFFLINE_NON_URL_V1` QR payload integrity.
4. **GitHub Branch Protection Audit:** Verify on `github.com/bingattban/WiFiRoam` that `main` enforces Pull Requests, required CI checks, approved reviews, no direct pushes, no force pushes, no branch deletion, and no unauthorized bypass.

---

## 5. Staging Deployment, Persistent Storage, Backup & Monitoring Readiness

- **Persistent Storage (`docker-compose.prod.yml`):** Named volume `app_storage_data` mounts `/var/www/html/storage` across `app`, `worker`, `queue-reports`, and `scheduler`, ensuring `storage/app/branding/overrides` persists across container recreations and deployments. Stable-filename replacement in `frontend/public/assets/branding/defaults/` remains supported with manual cache revalidation (`POST /api/v1/admin/branding/cache/revalidate`).
- **Backup & Restoration (`infra/scripts/backup-recovery-bundle.sh`):** Upgraded in VIS-05 to archive `backend/storage/app/branding/overrides` with a `branding_overrides_manifest.sha256` checksum inside the AES-256-CBC encrypted vault alongside `.env`, WireGuard/FreeRADIUS configs, and `wallet_recharge_evidence`. Database backups (`backup-mariadb.sh`) capture `branding_revisions`, `branding_asset_overrides`, `system_settings`, and `packages.visual_tier`. Live isolated restoration drill (measuring RTO & RPO) is **mandatory in Staging** before production.
- **Monitoring & Alerting Targets:** Monitor HTTP 5xx rate (`< 0.5%`), `/api/v1/public/branding` p95 latency (`< 200ms`), `branding.upload_rejected` / `branding.*denied*` spikes in `audit_logs`, queue backlog (`mail,accounting,default,reports`), MariaDB replication/binlog shipping, and FreeRADIUS auth/accounting failures—with strict redaction ensuring zero voucher credentials or private financial payloads enter logs/metrics.

---

## 6. Controlled Pilot Deployment Plan

1. **Entry Criteria:** `QG-05` through `QG-11` all `VERIFIED` with signed evidence.
2. **Phase P1 (2–3 Authorized Partner Networks, Synthetic + Controlled Test Accounts, 72 hours):** Validate real login, wallet top-up, voucher purchase, roaming, consumption accounting, partner reports, platform commissions, settlements, mobile/desktop RTL & LTR UX, and Hotspot login.
3. **Stop-Gates (Immediate Halt & Rollback):** Any discrepancy in wallet balance, double-entry ledger reconciliation, voucher credential leakage, unauthorized branding mutation, or RADIUS accounting loss.
4. **Expansion:** Only after 72h zero-critical-defect verification and explicit Owner sign-off.

---

## 7. Verified Rollback Plan

1. **Branding-Only Rollback (Zero Downtime):** General Manager invokes `POST /api/v1/admin/branding/rollback` to target previous `revision_number` or `POST /api/v1/admin/branding/restore-defaults`; ETag bumps immediately and all clients refresh without redeploying code.
2. **Application Release Rollback (`rollback.sh` / `infra/scripts/rollback-platform.sh`):**
   - Switch active release symlink/containers back to prior verified release artifact and restart `app`, `worker`, `queue-reports`, `scheduler`, and `nginx`.
   - **Database Migration Safety:** Both VIS migrations (`2026_12_26_000001_add_visual_tier_to_packages_table.php` and `2026_12_26_000002_create_branding_management_tables.php`) are strictly **additive and backward-compatible**—reverting application code does **not** require destructive `migrate:rollback` and preserves 100% of financial, wallet, voucher, and accounting tables.
   - Flush application cache (`php artisan optimize:clear`), verify `healthcheck.sh`, and run independent ledger reconciliation (`/api/v1/admin/ledger/independent-reconciliation`).

---

## 8. Release Notes (`v2.1.0-vis-rc1`)

- **VIS-01 (Branding & Assets):** Replaced 9 heavy raw assets (`3.40 MB`) with 30 optimized canonical SVG/WebP/ICO/PNG defaults (`2.22 MB` total; 78%–95% per-asset savings), introduced `App\Modules\Branding` (draft upload, SVG/MIME/magic-byte sanitization, isolated preview, atomic publish, optimistic concurrency `409`, rollback, restore-defaults, cache revalidation, ETag `304`, audit logging), and added `packages.visual_tier`.
- **VIS-02 (Design System & Accessibility):** Added centralized primitive/semantic tokens (`tokens.css`), CSP-safe zero-FOUC `public/theme-init.js`, 3-mode theme (`light`/`dark`/`system`), independent light `@media print`, standardized UI primitives (`UiButton`, `UiInput`, `UiTextarea`, `UiCheckbox`, `UiTable`, `UiStatePanel`), and verified `22/22` WCAG 2.2 AA contrast pairs (`5.47:1`–`17.92:1`).
- **VIS-03 (Functional Integration):** Connected end-to-end `visual_tier` flow from `PackageVisualTierManagerPanel.vue` through API/DB to `PublicPackageCatalog`, `CustomerPortal`, and `VoucherPrintService` (preserving `OFFLINE_NON_URL_V1` QR), with full 14-route + 446 Stitch traceability matrix.
- **VIS-04 & VIS-05 (Verification & Release Readiness):** Added Playwright E2E/visual-regression/responsive suite, backend canary-leakage & SHA-256 tamper-recovery tests, `verify-vis-gates.py` wired into `ci.yml` and `release.yml`, k6 ETag/304 loadtest scenario, encrypted backup coverage for `branding/overrides`, and machine-readable SBOM.

---

## 9. Complete Verified List of Added (`56`) & Modified (`32`) Files

### Added Files (`56`)
- `backend/app/Modules/Branding/Http/Controllers/BrandingController.php`
- `backend/app/Modules/Branding/Services/BrandingAssetRegistry.php`
- `backend/app/Modules/Branding/Services/BrandingAssetValidator.php`
- `backend/app/Modules/Branding/Services/BrandingManagerService.php`
- `backend/database/migrations/2026_12_26_000001_add_visual_tier_to_packages_table.php`
- `backend/database/migrations/2026_12_26_000002_create_branding_management_tables.php`
- `backend/tests/Feature/PhaseVis01BrandingAndVisualTierTest.php`
- `backend/tests/Feature/PhaseVis03FunctionalIntegrationTest.php`
- `backend/tests/Feature/PhaseVis04SecurityLeakageAndRecoveryTest.php`
- `docs/PHASE_VIS_01_BRANDING_ARCHITECTURE_AND_REPORT.md`
- `docs/PHASE_VIS_02_DESIGN_SYSTEM_AND_ACCESSIBILITY_REPORT.md`
- `docs/PHASE_VIS_03_FUNCTIONAL_INTEGRATION_AND_TRACEABILITY_REPORT.md`
- `docs/PHASE_VIS_04_VERIFICATION_AND_QUALITY_GATE_REPORT.md`
- `docs/PHASE_VIS_05_RELEASE_READINESS_REPORT.md`
- `docs/RELEASE_VIS_05_SBOM_AND_MANIFEST.json`
- `frontend/e2e/visual-identity-vis04.e2e.mjs`
- `frontend/public/theme-init.js`
- `frontend/public/assets/branding/defaults/*` (`30` canonical optimized SVG/WebP/ICO/PNG assets)
- `frontend/src/__tests__/PhaseVis02DesignSystemAndTheme.spec.ts`
- `frontend/src/__tests__/PhaseVis03FunctionalIntegration.spec.ts`
- `frontend/src/api/branding.ts`
- `frontend/src/components/admin/GeneralManagerBrandingPanel.vue`
- `frontend/src/components/admin/PackageVisualTierManagerPanel.vue`
- `frontend/src/components/ui/UiCheckbox.vue`
- `frontend/src/components/ui/UiTextarea.vue`
- `frontend/src/styles/tokens.css`
- `infra/scripts/verify-vis-gates.py`

### Modified Files (`32`)
- `.github/workflows/ci.yml`
- `.github/workflows/release.yml`
- `backend/app/Models/User.php`
- `backend/app/Modules/Customers/Services/CustomerCardPurchaseService.php`
- `backend/app/Modules/Exports/Services/VoucherPrintService.php`
- `backend/app/Modules/Packages/Services/PackageManagerService.php`
- `backend/app/Modules/Routers/Http/Controllers/HotspotCatalogController.php`
- `backend/app/Modules/Vouchers/Http/Controllers/PackageVoucherController.php`
- `backend/routes/api.php`
- `backend/routes/stitch_settings_auth.php`
- `docs/openapi.yaml`
- `frontend/index.html`
- `frontend/src/App.vue`
- `frontend/src/style.css`
- `frontend/src/__tests__/BrandingVisualIdentity.spec.ts`
- `frontend/src/api/client.ts`
- `frontend/src/api/customerPortal.ts`
- `frontend/src/components/branding/BrandedVoucherCard.vue`
- `frontend/src/components/branding/PortalBrandBanner.vue`
- `frontend/src/components/layout/AppShell.vue`
- `frontend/src/components/onboarding/PublicPackageCatalog.vue`
- `frontend/src/components/ui/UiButton.vue`
- `frontend/src/components/ui/UiInput.vue`
- `frontend/src/components/ui/UiStatePanel.vue`
- `frontend/src/components/ui/UiTable.vue`
- `frontend/src/components/ui/index.ts`
- `frontend/src/composables/useThemeMode.ts`
- `frontend/src/config/brandingAssets.ts`
- `frontend/src/views/AdminOperationsPortal.vue`
- `frontend/src/views/PartnerPortal.vue`
- `infra/loadtest/k6-stage13-workload.js`
- `infra/scripts/backup-recovery-bundle.sh`

---

## 10. Known Limitations, Remaining Operational Risks & Owner Approval

- **Known Limitations:** Dynamic CI tests, Trivy/Gitleaks scans, Staging deployment/restore/load qualification, and physical MikroTik v6/v7 + FreeRADIUS + printer/QR tests cannot execute inside an offline sandbox VM.
- **Remaining Operational Risks:** Potential untracked formatting/type mismatches until first `npm run format:check`/`lint`/`typecheck`/`pint`/`phpstan` run on GitHub CI; unverified physical captive-portal rendering across RouterOS v6 vs. v7 browser engines.
- **Final Owner Approval Status:** `PENDING OWNER APPROVAL` — Do not deploy to production until all `BLOCKED`/`NOT STARTED` gates in Section 2 are closed with verified evidence.
