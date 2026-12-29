# WiFiRoam — Phase VIS-01 Report: Visual Assets Optimization & Centralized Branding Management

**Status:** `IMPLEMENTED` (Static/Schema/OpenAPI/Asset Verification `PASS`; Dynamic PHPUnit/Vitest/Vite Build `NOT RUN — deferred to GitHub CI` due to absence of `vendor/`, `node_modules/`, and MariaDB in offline sandbox).

---

## 1. Existing Asset Inventory & Before-and-After Optimization Measurements

All 9 legacy files in `frontend/public/assets/branding/` are preserved untouched for backward compatibility. Thirty (30) optimized canonical default assets were generated in `frontend/public/assets/branding/defaults/`.

| Canonical Asset (`frontend/public/assets/branding/defaults/`) | Source Asset | Before Size | After Size | Reduction | Dimensions | Budget Status |
|---|---|---:|---:|---:|---|---|
| `logo.svg`, `logo-light.svg`, `logo-dark.svg`, `logo-monochrome.svg`, `logo-print.svg` | `Logo.jpg` (vectorized geometric concept) | 179.6 KB | 1.1 KB each | -99.4% | Scalable SVG | PASS (<= 50 KB) |
| `logo-symbol.svg`, `favicon.svg` | `Logo.jpg` (symbol mark) | 179.6 KB | 0.8 KB each | -99.6% | Scalable SVG | PASS (<= 50 KB) |
| `logo-fallback.png` | `Logo.jpg` | 179.6 KB | 75.8 KB | -57.8% | 512×512 PNG | PASS |
| `favicon.ico` | `Logo.jpg` | 179.6 KB | 3.3 KB | -98.2% | 16/32/48 ICO | PASS |
| `background-day.webp`, `background-day-desktop.webp`, `heritage-background-light.webp` | `Day mode.jpg` | 964.9 KB | 209.5 KB | -78.3% | 1920×1080 WebP | PASS (300–500 KB) |
| `background-night.webp`, `background-night-desktop.webp`, `heritage-background-dark.webp` | `Night Mode.jpg` | 1306.4 KB | 233.5 KB | -82.1% | 1920×1080 WebP | PASS (300–500 KB) |
| `background-day-mobile.webp`, `heritage-background-mobile-light.webp` | `Day mode.jpg` | 964.9 KB | 93.7 KB | -90.3% | 800×1000 WebP | PASS (<= 250 KB) |
| `background-night-mobile.webp`, `heritage-background-mobile-dark.webp` | `Night Mode.jpg` | 1306.4 KB | 101.1 KB | -92.3% | 800×1000 WebP | PASS (<= 250 KB) |
| `heritage-banner-light.webp` | `Day mode.jpg` | 964.9 KB | 103.4 KB | -89.3% | 1600×500 WebP | PASS (100–200 KB) |
| `heritage-banner-dark.webp` | `Night Mode.jpg` | 1306.4 KB | 112.9 KB | -91.4% | 1600×500 WebP | PASS (100–200 KB) |
| `hotspot-background-light.webp` | `Day mode.jpg` | 964.9 KB | 57.2 KB | -94.1% | 960×540 WebP | PASS (50–100 KB) |
| `hotspot-background-dark.webp` | `Night Mode.jpg` | 1306.4 KB | 61.0 KB | -95.3% | 960×540 WebP | PASS (50–100 KB) |
| `voucher-economy-daily.webp` | `Daily Economy Class.jpg` | 179.1 KB | 22.1 KB | -87.7% | 960×640 WebP | PASS (<= 150 KB) |
| `voucher-economy-weekly.webp` | `Weekly Economic Category.jpg` | 170.9 KB | 20.6 KB | -87.9% | 960×640 WebP | PASS (<= 150 KB) |
| `voucher-economy-monthly.webp` | `Monthly Budget-Friendly Tier.jpg` | 157.5 KB | 17.9 KB | -88.6% | 960×640 WebP | PASS (<= 150 KB) |
| `voucher-standard-daily.webp` | `Standard Daily Category.jpg` | 174.8 KB | 22.4 KB | -87.2% | 960×640 WebP | PASS (<= 150 KB) |
| `voucher-standard-weekly.webp` | `Standard Weekly Category.jpg` | 158.8 KB | 19.0 KB | -88.0% | 960×640 WebP | PASS (<= 150 KB) |
| `voucher-standard-monthly.webp` | `Standard Monthly Tier.jpg` | 186.8 KB | 24.1 KB | -87.1% | 960×640 WebP | PASS (<= 150 KB) |
| `voucher-generic.webp` | Generated neutral branded 3:2 template | — | 8.9 KB | — | 960×640 WebP | PASS (<= 150 KB) |

> **Logo Vector Fidelity Note (Section 4):** The SVG logo variants (`logo.svg`, `logo-light.svg`, `logo-dark.svg`, `logo-symbol.svg`, `logo-monochrome.svg`, `logo-print.svg`, `favicon.svg`) are clean, genuine geometric SVG vectors preserving the approved Wi-Fi Roam location-pin + orbital ring + Wi-Fi arcs + amber dot concept with zero embedded raster payloads and zero active scripts. The original supplied raster artwork is retained verbatim in `logo-fallback.png` and `Logo.jpg` until an original designer vector source (`.ai`/`.svg`) is supplied if finer typographic flourishes are desired.

---

## 2. Centralized Asset Contract & Resolution Precedence

Defined authoritatively in `backend/app/Modules/Branding/Services/BrandingAssetRegistry.php` and mirrored in `frontend/src/config/brandingAssets.ts`:

1. **Valid active published override** (`storage/app/branding/overrides/rev_{id}/{canonical_filename}`, served via `/api/v1/public/branding/assets/{assetKey}?v=r{rev}-{hash10}`).
2. **Valid packaged default asset** (`/assets/branding/defaults/{canonical_filename}?v=e{epoch}-r{rev}`).
3. **Safe generic fallback** (`logo-fallback.png` for logos, `voucher-generic.webp` for voucher cards, `background-day.webp` for backgrounds).

### Mandatory Screen-Specific Background Policy
- **Public Landing (`public_landing`)**: Full heritage/photo responsive `<picture>` (`heritage-background-light/dark` desktop + mobile) with readability overlay.
- **Authentication (`auth_login`, `auth_customer_register`, `auth_partner_register`, `auth_password_recovery`)**: Full day/night responsive `<picture>` with readability overlay.
- **Administration Dashboard (`admin_dashboard`), Financial Reports (`financial_reports`), Network Monitoring (`network_monitoring`)**: Neutral operational surface ONLY (`allowPhoto: false`) — zero distracting photographic backgrounds behind operational content.
- **Partner Dashboard (`partner_dashboard`) & Customer Portal (`customer_portal`)**: Controlled banner only (`heritage-banner-light/dark.webp`).
- **Hotspot / Captive Portal (`hotspot_captive_portal`)**: Lightweight 57–61 KB WebP background (`hotspot-background-light/dark.webp`), preserving Zero-CDN compliance (`ADR-014`).

---

## 3. Database Migrations, Explicit `visual_tier`, & API Contract

- **Migration 1**: `2026_12_26_000001_add_visual_tier_to_packages_table.php` — adds `packages.visual_tier` (`VARCHAR(32) DEFAULT 'generic'`). Existing packages default cleanly to `generic` with zero heuristic guessing.
  - Allowed values: `economy_daily`, `economy_weekly`, `economy_monthly`, `standard_daily`, `standard_weekly`, `standard_monthly`, `generic`.
  - Presentation metadata only — does not affect commercial rules, validity, speed limits, accounting, or roaming.
- **Migration 2**: `2026_12_26_000002_create_branding_management_tables.php` — creates `branding_revisions` and `branding_asset_overrides`.
- **OpenAPI Sync**: `docs/openapi.yaml` updated and verified (`OPENAPI_SYNC_PASS: 174 paths, 190 operations 100% matched`).

---

## 4. Security, Authorization & Audit Review

- **Server-Side RBAC**: Every `/api/v1/admin/branding/*` endpoint enforces `$actor->canManageBranding()` (`super_admin` or `general_manager`), plus Sanctum auth, mandatory admin MFA (`EnsureMfaNotPending`), and rate throttling. Unauthorized attempts return `403 FORBIDDEN` and are recorded in `audit_logs`.
- **Upload Validation (`BrandingAssetValidator`)**:
  - Extension allowlist, path-traversal (`..`, `/`, `\`, null byte) & double-extension rejection.
  - Server-side `finfo` MIME + magic-byte signature verification (never trusts client MIME/filename).
  - GD decoding with decompression-bomb protection (`<= 25M` pixels), max dimensions, aspect-ratio bounds, and EXIF/metadata stripping via re-encoding.
  - Strict SVG sanitization rejecting `<script>`, `on*=`, `javascript:`, `vbscript:`, `<foreignObject>`, `<!DOCTYPE`/`<!ENTITY` (XXE), external `http(s)://` references, and large embedded raster payloads.
  - Binary responses enforce `X-Content-Type-Options: nosniff` and sandboxed `Content-Security-Policy` for SVGs.
- **Draft Isolation & Concurrency**: Unpublished drafts are never served on `/api/v1/public/branding*`; preview endpoint is GM-only (`Cache-Control: no-store`). Publish/rollback/restore enforce optimistic concurrency via `expected_revision_number` (`409 BRANDING_REVISION_CONFLICT` on stale revision).
- **Audit Logging**: Records actor, role, action, asset slot, previous/new revision, reason code, correlation ID, and result in `audit_logs` without storing raw binary payloads or secrets.

---

## 5. Operations Runbook: Manual Replacement, Cache Invalidation & Rollback

### Manual Same-Filename Asset Replacement (Zero Code Changes)
1. Replace the target file in `frontend/public/assets/branding/defaults/` (or deployed web root `/assets/branding/defaults/`) using the exact canonical filename and approved extension (e.g., `background-day.webp`).
2. Do **not** modify any Vue, TypeScript, CSS, PHP, or migration files.
3. Trigger cache revalidation via General Manager Branding Settings (**Revalidate Manual Cache**) or `POST /api/v1/admin/branding/cache/revalidate` with `{"reason_code": "MANUAL_ASSET_SWAP"}`. This increments `branding_cache_epoch`, updating `?v=e{epoch}-r{rev}` and the manifest `ETag` immediately.

### Rollback & Default Restoration
- **Via UI**: General Manager → Settings → Visual Identity & Branding → enter target revision number and click **Rollback to Revision**, or click **Restore All Default Assets**.
- **Via API**: `POST /api/v1/admin/branding/rollback` or `POST /api/v1/admin/branding/restore-defaults` with current `expected_revision_number` and `reason_code`.
- Packaged defaults in `frontend/public/assets/branding/defaults/` remain immutable during all administrative operations.
