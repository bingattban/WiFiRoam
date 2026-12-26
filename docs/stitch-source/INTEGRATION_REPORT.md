# WiFiRoam — Stitch code-only integration (historical baseline)

For the subsequent functional linking of the 88 reference-only variants, see [REMAINING_INTEGRATION_REPORT.md](REMAINING_INTEGRATION_REPORT.md). The test evidence in this historical report is not the follow-up evidence.
Date: 2026-12-24 (Asia/Aden)

## Inputs and boundaries
- Baseline: the previously delivered `WiFiRoam-v4.0-Integrated-Remediation-Local-Verified.zip`.
- Owner-supplied `stitch_remix_of_remix_of_wifiroam.zip`.
- No GitHub changes, external deployment, commercial change, real account data, or live router operation.
- Keep existing Laravel, Vue, API, RBAC, read-only partner policy, exact network-specific financial allocation, and HotSpot safety decisions. No new persistence or backend route was introduced for a design prototype.

## Imported source
All **446 HTML design variants** are represented in the sanitized reference source. The import excluded all **446 standalone PNG/JPEG image files** from the supplied archive. The sanitizer removed 480 embedded image/SVG elements and 1,786 scripts, prohibited inline event handlers and external resources, and disabled non-live prototype controls. No design-image asset is copied into the package. The original empty framework favicon is retained from the baseline. The live product uses the existing locally bundled Lucide code icons instead of image/logo payloads. A local Tailwind stylesheet is provided for layout/reference inspection, not production routing. Sample text and numbers in the design references are not live data.

The mapping contains 358 variants with a related live component and 88 reference-only variants. **Related means the design family has an existing or adapted runtime counterpart, not that all 358 variant-specific functions are independently implemented or accepted.** Read `SCREEN_RUNTIME_MAPPING.tsv` and `SCREEN_INVENTORY.tsv` for individual entries. The full 446 prototypes must not be served as authenticated pages.

## Live integration
| Area | Runtime changes |
|---|---|
| Shell and tokens | Shared responsive header (64px desktop), logical RTL/LTR layout, desktop admin sidebar, locally compiled palette/spacing/type styles, focus & reduced-motion support, existing portal authentication/role boundaries. |
| Public and guest (UI-001–007) | Public website and directory search; unified-card lookup and true result/empty/error states; sign-in, actual MFA/enrollment, and recovery UI using the existing API. No synthetic balances. The recovery channel's actual delivery remains an operational dependency. |
| Administrator | Overview and live-refresh telemetry; network registry filters/detail/authorized edit using existing PATCH endpoint; owner and router inventory, provisioning and session evidence; HotSpot management, backups with independent local/external states, monitor and support views. |
| Finance | Financial dashboard, statement details, exact decimal allocation and payment review; do not infer unallocated legacy payments; preserve ledger and existing authorization. |
| Partner | Responsive read-only navigation; scoped network/router/session/usage/entitlement and statement/payment projections; preserve tenant isolation. |
| Local router pages | CSS-only restyling of five existing HotSpot templates. RouterOS variables, form actions, and non-style content remain byte-identical to the previous baseline. The existing live local-network page is not overwritten. |

## Verification
- Backend PHP on real MariaDB: **171 passed, 2,416 assertions**, no failures (no backend source changed during this integration).
- Frontend Vitest: **51 passed, 16 test files**, no failures. Three new test files contain 11 new cases. Existing test assertions for Arabic locale and semantic submission were updated while preserving and strengthening access/financial and API checks.
- TypeScript: passed; Prettier: passed; ESLint: zero errors, **350 warnings** (predominantly template formatting rules, not claimed as cleared); Vite production build: passed, 1,664 modules, ~562 kB main JS (chunk-size warning remains; no performance certification).
- Source-only verification script: passed all 446 paths, hashes, resource and control safety checks. No external runtime asset imports.
- Chromium/Playwright: PASS, actual local Laravel API and disposable MariaDB, synthetic accounts with real TOTP MFA, verified public discovery and real admin/partner registry synchronization; 10 sampled desktop/mobile Arabic/English viewport checks (360/390/1440px) without horizontal overflow, image elements, external requests or page errors. Screenshots used only for visual inspection and excluded from the package.
- Previous v4 backend dependency and static infrastructure evidence remains historical; lockfiles unchanged. No GitHub CI run was requested or executed.

## Pending or not independently certified
- The 446 export files are variants (desktop, mobile, LTR/RTL, and states), not 446 distinct fully qualified screens. Existing backend functions are used, not invented; separate designs requiring unavailable/undecided functions remain references. Examples: partner change approval, partner application verification and terms workflows, offline local-router catalog, specialized drill-down and independent-audit/approval screens, dedicated recovery/versioning workflows. Existing owner release access restrictions remain binding.
- Device-level RouterOS v6/v7 lab, live Google Drive, actual VPN/CGNAT and VPS production deployment, real recovery exercises, every distinct authenticated workflow and browser/device combination, and independent visual acceptance of all screen variants remain unqualified. No production-ready or zero-defect guarantee.
- The archive contains no illustrative image assets, browser screenshots, runtime logs containing credentials, database contents, test secrets, generated caches, vendor/node_modules or build output. Install from existing lockfiles and build normally. See original v4 report for previous qualifications and decisions.
