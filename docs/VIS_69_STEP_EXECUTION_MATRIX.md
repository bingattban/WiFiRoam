# WiFiRoam — 69-Step Visual Identity Execution & Traceability Matrix (`VIS-01-01` .. `VIS-05-13`)

**Source Plan:** `WiFiRoam-Visual-Identity-Step-Prompts.zip` (`00_EXECUTION_ORDER.txt`, `69` steps across Phases `VIS-01`–`VIS-05`)  
**Release Candidate:** `v2.1.0-vis-rc1` (`bingattban/WiFiRoam`, live `main` verified at `dd3b3bd6de76a7b37460e9a508cf2aaa9e8e6aaa`, `protected: true`)  
**Final Release Verdict:** `NOT READY FOR PRODUCTION` (Internal code, static gates, contracts, and documentation are `IMPLEMENTED`/`VERIFIED`; external GitHub CI, Staging, Field Lab, Pilot, and Owner Sign-Off remain `NOT STARTED`/`BLOCKED`).

---

## Phase VIS-01 — Visual Assets & Centralized Branding Management (`15` Steps)

| Step ID | Title | Status | Verified Files & Evidence |
| --- | --- | --- | --- |
| `VIS-01-01` | Audit existing branding | `VERIFIED` | `docs/PHASE_VIS_01_BRANDING_ARCHITECTURE_AND_REPORT.md` (`9` legacy files `3.40 MB` inventoried) |
| `VIS-01-02` | Define stable asset contract | `VERIFIED` | `backend/app/Modules/Branding/Services/BrandingAssetRegistry.php`, `frontend/src/config/brandingAssets.ts` |
| `VIS-01-03` | Implement centralized resolver | `IMPLEMENTED` | `BrandingManagerService.php` (`resolveSlot`), `frontend/src/config/brandingAssets.ts`, `frontend/src/api/branding.ts` |
| `VIS-01-04` | Optimize logo variants | `VERIFIED` | `7` clean SVGs (`0.8–1.1 KB`), `logo-fallback.png` (`75.8 KB`), `favicon.ico` (`3.3 KB`) — `verify-vis-gates.py` PASS |
| `VIS-01-05` | Optimize photographic & heritage backgrounds | `VERIFIED` | `14` responsive desktop/mobile/banner/hotspot WebPs (`57.2–233.5 KB`, -78% to -95%) — `verify-vis-gates.py` PASS |
| `VIS-01-06` | Enforce screen background policy | `IMPLEMENTED` | `BrandingAssetRegistry::screenBackgroundPolicy()`, `PortalBrandBanner.vue`, `AdminOperationsPortal.vue`, `PartnerPortal.vue` |
| `VIS-01-07` | Optimize loading & cache revalidation | `IMPLEMENTED` | ETag `304` on `/api/v1/public/branding`, `POST /api/v1/admin/branding/cache/revalidate`, `cache_epoch` |
| `VIS-01-08` | Add explicit `visual_tier` schema | `IMPLEMENTED` | `backend/database/migrations/2026_12_26_000001_add_visual_tier_to_packages_table.php` (`php -l` PASS) |
| `VIS-01-09` | Implement package `visual_tier` controls | `IMPLEMENTED` | `PackageManagerService.php`, `PackageVoucherController.php`, `PackageVisualTierManagerPanel.vue` |
| `VIS-01-10` | Implement branding settings authorization | `IMPLEMENTED` | `User::canManageBranding()` (`general_manager` only), `BrandingController.php`, `PhaseVis01BrandingAndVisualTierTest.php` |
| `VIS-01-11` | Secure branding uploads | `IMPLEMENTED` | `BrandingAssetValidator.php` (MIME/magic-bytes, SVG sanitizer, path-traversal/double-ext rejection) |
| `VIS-01-12` | Build branding management interface | `IMPLEMENTED` | `frontend/src/components/admin/GeneralManagerBrandingPanel.vue`, `frontend/src/api/branding.ts` |
| `VIS-01-13` | Implement atomic publication & rollback | `IMPLEMENTED` | `BrandingManagerService.php` (`publishDraft`, `rollbackToRevision`, `restoreDefaults`, `409` concurrency check) |
| `VIS-01-14` | Integrate branding audit logs | `IMPLEMENTED` | `AuditLogger` hooks across upload/reject/publish/conflict/rollback/restore/revalidate/denied in `BrandingManagerService.php` |
| `VIS-01-15` | Verify stable filename replacement & phase gate | `VERIFIED` (Static) / `NOT RUN` (CI) | Live same-filename swap of `defaults/logo.svg` (`36978864` → `84af6be0` → restored) passed `verify-vis-gates.py`; PHPUnit/Vitest deferred to CI |

---

## Phase VIS-02 — Design System, Theme Management & Accessibility (`13` Steps)

| Step ID | Title | Status | Verified Files & Evidence |
| --- | --- | --- | --- |
| `VIS-02-01` | Audit live UI and styles | `VERIFIED` | `docs/PHASE_VIS_02_DESIGN_SYSTEM_AND_ACCESSIBILITY_REPORT.md` |
| `VIS-02-02` | Centralize semantic design tokens | `VERIFIED` | `frontend/src/styles/tokens.css`, `frontend/src/style.css` (`22/22` WCAG AA pairs PASS) |
| `VIS-02-03` | Standardize buttons and actions | `IMPLEMENTED` | `frontend/src/components/ui/UiButton.vue` |
| `VIS-02-04` | Standardize forms | `IMPLEMENTED` | `UiInput.vue`, `UiTextarea.vue`, `UiCheckbox.vue`, `components/ui/index.ts` |
| `VIS-02-05` | Standardize tables and navigation | `IMPLEMENTED` | `UiTable.vue`, `AppShell.vue` |
| `VIS-02-06` | Implement operational states | `IMPLEMENTED` | `UiStatePanel.vue` (loading/empty/error/success/aria-live) |
| `VIS-02-07` | Implement three theme modes | `IMPLEMENTED` | `frontend/src/composables/useThemeMode.ts` (`light`/`dark`/`system` + live `matchMedia`) |
| `VIS-02-08` | Prevent incorrect theme flash | `VERIFIED` (Static) | `frontend/public/theme-init.js` (`node --check` PASS, CSP-safe), loaded in `frontend/index.html` |
| `VIS-02-09` | Complete dark theme and print isolation | `VERIFIED` (Static) | `[data-theme='dark']` semantic tokens + `@media print { color-scheme: light }` in `tokens.css` & `VoucherPrintService.php` |
| `VIS-02-10` | Implement accessibility requirements | `VERIFIED` (Static) / `NOT RUN` (E2E) | `22/22` WCAG 2.2 AA contrast (`5.47:1`–`17.92:1`), skip links, focus rings, `prefers-reduced-motion`, `PhaseVis02DesignSystemAndTheme.spec.ts` |
| `VIS-02-11` | Verify Arabic and English direction | `IMPLEMENTED` | Logical CSS, `.wr-bidi-ltr`/`.wr-num`, `dir="rtl"`/`dir="ltr"` checks in `visual-identity-vis04.e2e.mjs` |
| `VIS-02-12` | Verify responsive layouts | `IMPLEMENTED` | 6-viewport matrix (`320`–`1920px`) in `visual-identity-vis04.e2e.mjs` (runtime deferred to CI) |
| `VIS-02-13` | Integrate branding and close phase | `IMPLEMENTED` | `docs/PHASE_VIS_02_DESIGN_SYSTEM_AND_ACCESSIBILITY_REPORT.md` |

---

## Phase VIS-03 — Functional Integration & Screen Connectivity (`13` Steps)

| Step ID | Title | Status | Verified Files & Evidence |
| --- | --- | --- | --- |
| `VIS-03-01` | Inventory required production screens | `VERIFIED` | `docs/PHASE_VIS_03_FUNCTIONAL_INTEGRATION_AND_TRACEABILITY_REPORT.md` (`14` routes + `446` Stitch refs + `5` Hotspot templates) |
| `VIS-03-02` | Verify package `visual_tier` end to end | `IMPLEMENTED` | `PackageVisualTierManagerPanel.vue` → `PackageManagerService.php` → `PublicPackageCatalog.vue` → `CustomerPortal.vue` → `VoucherPrintService.php` |
| `VIS-03-03` | Implement generic voucher rendering | `VERIFIED` (Static) | `defaults/voucher-generic.webp` (`8.9 KB`), `BrandedVoucherCard.vue`, `PackageManagerService.php` default `generic` |
| `VIS-03-04` | Protect voucher credentials | `IMPLEMENTED` | Masked display by default, explicit reveal, zero console/audit leakage (`PhaseVis04SecurityLeakageAndRecoveryTest.php`) |
| `VIS-03-05` | Integrate Hotspot branding | `VERIFIED` (Static) / `BLOCKED` (Field) | `5/5` `hotspot/v1/*.html` preserve RouterOS v6/v7 vars with `0` external URLs; `hotspot-background-light/dark.webp` (`57.2`/`61.0 KB`); live RouterOS hardware `BLOCKED` |
| `VIS-03-06` | Verify print and PDF workflows | `IMPLEMENTED` / `BLOCKED` (Printer) | `VoucherPrintService.php` preserves `OFFLINE_NON_URL_V1` QR (`quietZone: 4`); physical printer/QR scanner `BLOCKED` |
| `VIS-03-07` | Verify financial screens | `IMPLEMENTED` | Zero changes to double-entry ledger, wallet, settlements, or YER decimal math (`PhaseVis03FunctionalIntegrationTest.php`) |
| `VIS-03-08` | Verify customer portal | `IMPLEMENTED` | `CustomerPortal.vue`, `customerPortal.ts`, `BrandedVoucherCard.vue`, `PortalBrandBanner.vue` |
| `VIS-03-09` | Verify network owner portal | `IMPLEMENTED` | `PartnerPortal.vue` (`controlled_banner_only` policy) |
| `VIS-03-10` | Verify administration portal | `IMPLEMENTED` | `AdminOperationsPortal.vue` (`neutral_operational` policy + GM Branding + Package `visual_tier` panels) |
| `VIS-03-11` | Resolve API and interaction gaps | `VERIFIED` (Contract) | `docs/openapi.yaml` (`OPENAPI_SYNC_PASS: 174 paths, 190 operations 100% matched`) |
| `VIS-03-12` | Verify data integrity and performance | `IMPLEMENTED` | `PhaseVis03FunctionalIntegrationTest.php` + asset payload reduction (`3.40 MB` → `2.22 MB` across 30 files) |
| `VIS-03-13` | Close functional integration gate | `IMPLEMENTED` | `docs/PHASE_VIS_03_FUNCTIONAL_INTEGRATION_AND_TRACEABILITY_REPORT.md` |

---

## Phase VIS-04 — Comprehensive Testing, Security & Performance (`15` Steps)

| Step ID | Title | Status | Verified Files & Evidence |
| --- | --- | --- | --- |
| `VIS-04-01` | Prepare reproducible test environment | `VERIFIED` (Sandbox) | Linux `6.12.105+`, PHP `8.2.36`, Node `v18.20.4`, Python `3.11.2`; CI pinned (`ubuntu-24.04`, MariaDB `10.11.19`, Node `22.24.0`) |
| `VIS-04-02` | Run static analysis and builds | `VERIFIED` (Syntax/Gates) / `NOT RUN` (CI Build) | `php -l` (`296`), `bash -n` (`33`), `node --check` (`3`), `verify-vis-gates.py`, `verify-openapi-sync.py`, `verify-stitch-source.py` PASS; Pint/Larastan/ESLint/Vite deferred to CI |
| `VIS-04-03` | Implement Playwright E2E | `IMPLEMENTED` (`NOT RUN` CI) | `frontend/e2e/visual-identity-vis04.e2e.mjs` (`node --check` PASS) |
| `VIS-04-04` | Establish visual regression baselines | `IMPLEMENTED` (`NOT RUN` CI) | `E2E_SNAPSHOT_DIR` baseline capture hook in `visual-identity-vis04.e2e.mjs` |
| `VIS-04-05` | Verify cross-browser & responsive behavior | `IMPLEMENTED` (`NOT RUN` CI) | `320/390/768/1024/1440/1920px` overflow assertions in `visual-identity-vis04.e2e.mjs` |
| `VIS-04-06` | Verify translations and accessibility | `VERIFIED` (Contrast) / `NOT RUN` (E2E) | `22/22` WCAG 2.2 AA pairs PASS + DOM `lang`/`dir`/`alt`/button-name checks |
| `VIS-04-07` | Test same-filename replacement | `VERIFIED` (Local Swap) / `NOT RUN` (PHPUnit) | Live `defaults/logo.svg` swap & restore verified (`VIS_04_07_SAME_FILENAME_SWAP_PASS`) |
| `VIS-04-08` | Test voucher print and QR | `BLOCKED` (Physical Hardware) | Code verified (`OFFLINE_NON_URL_V1`, `quietZone: 4`); real printer & smartphone QR scan require hardware |
| `VIS-04-09` | Audit credential leakage | `IMPLEMENTED` (`NOT RUN` CI) | `PhaseVis04SecurityLeakageAndRecoveryTest.php` (`WR-CANARY-VIS04-987654`) + E2E console check |
| `VIS-04-10` | Test upload security | `IMPLEMENTED` (`NOT RUN` CI) | `PhaseVis01BrandingAndVisualTierTest.php` (6 malicious SVG/path-traversal/double-ext/fake-MIME cases) |
| `VIS-04-11` | Re-run financial and concurrency tests | `NOT RUN` (CI) | Deferred to GitHub CI (`backend-core` on MariaDB `10.11.19`) |
| `VIS-04-12` | Measure frontend performance | `VERIFIED` (Asset Budget) / `NOT RUN` (Lighthouse) | Asset byte reduction verified (`3.40 MB` → `2.22 MB` across 30 files; -78% to -95% per asset) |
| `VIS-04-13` | Run backend load regression | `IMPLEMENTED` (`NOT RUN` Staging) | `infra/loadtest/k6-stage13-workload.js` extended with `branding_manifest_caching` (`p(95)<200ms`) |
| `VIS-04-14` | Test failures and recovery | `IMPLEMENTED` (`NOT RUN` CI) | `PhaseVis04SecurityLeakageAndRecoveryTest.php` (missing disk file fallback, SHA-256 tamper block, `409` conflict atomicity) |
| `VIS-04-15` | Perform critical review and gate | `VERIFIED` (Static) | `docs/PHASE_VIS_04_VERIFICATION_AND_QUALITY_GATE_REPORT.md` |

---

## Phase VIS-05 — Production Qualification, CI/CD & Release Readiness (`13` Steps)

| Step ID | Title | Status | Verified Files & Evidence |
| --- | --- | --- | --- |
| `VIS-05-01` | Identify release candidate | `VERIFIED` | `v2.1.0-vis-rc1`, `56` added + `32` modified files, lockfile SHA-256s pinned |
| `VIS-05-02` | Review external qualification gates | `VERIFIED` | Full gate table in `docs/PHASE_VIS_05_RELEASE_READINESS_REPORT.md` |
| `VIS-05-03` | Qualify MikroTik and FreeRADIUS in field | `BLOCKED` | Requires physical RouterOS v6/v7 devices, Starlink/CGNAT, and live FreeRADIUS lab |
| `VIS-05-04` | Verify CI/CD | `IMPLEMENTED` (`NOT RUN`) | `.github/workflows/ci.yml` & `release.yml` hardened with VIS gates; awaits PR push for live CI run IDs |
| `VIS-05-05` | Verify Git governance | `VERIFIED` (Live Branch Flag) / `BLOCKED` (Ruleset Details) | Verified live via GitHub MCP (`bingattban/WiFiRoam`): `main` at `dd3b3bd6de76a7b37460e9a508cf2aaa9e8e6aaa` has `protected: true`; open PRs `#28` & `#19` untouched; full ruleset JSON requires owner UI/admin scope |
| `VIS-05-06` | Build and verify release artifacts | `IMPLEMENTED` | `docs/RELEASE_VIS_05_SBOM_AND_MANIFEST.json` + `WiFiRoam-Phase-VIS-05-RC.zip` SHA-256; signed Linux tarball awaits CI |
| `VIS-05-07` | Deploy authorized staging | `BLOCKED` | Requires authorized Staging host/credentials; `docker-compose.prod.yml` `app_storage_data` persistence verified |
| `VIS-05-08` | Qualify backup and restoration | `IMPLEMENTED` / `BLOCKED` (Live Drill) | `infra/scripts/backup-recovery-bundle.sh` upgraded to archive `branding/overrides` + SHA-256; isolated Staging restore drill pending |
| `VIS-05-09` | Qualify production-like load | `BLOCKED` | `k6-stage13-workload.js` ready; requires Staging deployment |
| `VIS-05-10` | Verify monitoring & operational readiness | `IMPLEMENTED` / `BLOCKED` (Live Stack) | Alert thresholds, structured audit logs, and redaction documented in `PHASE_VIS_05_RELEASE_READINESS_REPORT.md` |
| `VIS-05-11` | Conduct controlled pilot | `BLOCKED` | Requires CI, Staging, and Field Lab gates closed first |
| `VIS-05-12` | Verify rollback | `IMPLEMENTED` / `BLOCKED` (Live Drill) | Zero-downtime branding rollback API + additive backward-compatible migrations documented; Staging drill pending |
| `VIS-05-13` | Prepare final approval and release gate | `VERIFIED` (Report) / `BLOCKED` (Approval) | Final decision: **`NOT READY FOR PRODUCTION`** (`PENDING OWNER APPROVAL`) |
