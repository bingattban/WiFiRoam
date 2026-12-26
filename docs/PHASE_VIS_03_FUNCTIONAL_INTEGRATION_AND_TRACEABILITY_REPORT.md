# WiFiRoam — Phase VIS-03 Report: Functional Integration & Complete Screen Connectivity

**Status:** `IMPLEMENTED` (Static/OpenAPI/Stitch/PHP/Hotspot/Traceability Verification `PASS`; Dynamic `PHPUnit`, `Vitest`, `vue-tsc`, `vite build`, and physical MikroTik/FreeRADIUS hardware qualification `NOT RUN — deferred to GitHub CI / field lab`).

---

## 1. Complete Screen Inventory & Traceability Matrix

| Screen ID | Route | Vue Component | Primary API Endpoints | Backend Controller / Service | Auth Policy | Status |
|---|---|---|---|---|---|---|
| `SCR-01` Public Website | `/website` | `PublicWebsiteView.vue` | `GET /api/v1/public/branding`, `GET /api/v1/public/packages`, `GET /api/v1/public/discovery`, `POST /api/v1/public/partner-onboarding` | `BrandingController`, `HotspotCatalogController`, `DiscoveryAndAsyncExportsController`, `PublicOnboardingController` | Public (throttled) | `CONNECTED` |
| `SCR-02` Guest Voucher Portal | `/guest` | `GuestVoucherPortal.vue` | `POST /api/v1/public/vouchers/status`, `GET /api/v1/public/branding` | `GuestVoucherContractController`, `BrandingController` | Public (throttled, no-cache) | `CONNECTED` |
| `SCR-03` Portal Sign-In & Auth | `/login` (embedded via `PortalSignIn.vue`) | `PortalSignIn.vue` | `POST /api/v1/auth/login`, `POST /api/v1/auth/mfa/verify`, `POST /api/v1/auth/logout` | `AuthController` / `TotpMfaService` | Public + Sanctum + Mandatory MFA | `CONNECTED` |
| `SCR-04` Customer Portal | `/customer` | `CustomerPortal.vue` + `CustomerCheckoutDialog.vue` | `/api/v1/customer/dashboard`, `/cards`, `/purchases`, `/wallet/transactions`, `/recharge-requests`, `/modification-requests` | `CustomerPortalController` / `CustomerCardPurchaseService` | `CUSTOMER` layer only (`isCustomerAccount()`) | `CONNECTED` |
| `SCR-05` Partner Portal | `/partner` | `PartnerPortal.vue` + `PartnerServiceSections.vue` | `/api/v1/partner/networks`, `/routers`, `/statements`, `/settlements`, `/support-tickets` | `PartnerPortalController`, `PartnerScopeController` | `PARTNER_READ_ONLY` + strict tenant `authorizedPartnerIds()` | `CONNECTED` |
| `SCR-06` Admin Operations | `/admin`, `/admin/operations` | `AdminOperationsPortal.vue` | `/api/v1/health`, `/api/v1/admin/operations/metrics`, `/sessions`, `/entitlements` | `AdminOperationsController`, `OperationsMetricsService` | `ADMINISTRATION` layer | `CONNECTED` |
| `SCR-07` Admin Finance & Packages | `/admin/finance` | `FinanceSection.vue` + `PackageVisualTierManagerPanel.vue` + `VoucherStockPanel.vue` | `/api/v1/admin/packages`, `/voucher-batches`, `/settlements`, `/settlement-payments`, `/ledger` | `PackageVoucherController`, `FinanceController`, `SettlementController` | `canManageFinance()` / `canExecuteSettlementPayments()` | `CONNECTED` |
| `SCR-08` Admin Customers | `/admin/customers` | `CustomerManagementPanel.vue` | `/api/v1/admin/customers/*`, `/recharge-requests/*` | `AdminCustomerController`, `CustomerWalletService` | `canManageCustomers()` / `canFundCustomerWallets()` | `CONNECTED` |
| `SCR-09` Admin Support & Requests | `/admin/support`, `/admin/requests` | `SupportSection.vue`, `PartnerSupportReviewPanel.vue`, `OnboardingAdminPanel.vue` | `/api/v1/admin/support/*`, `/onboarding/*` | `SupportController`, `OnboardingAdminController` | `ADMINISTRATION` scoped roles | `CONNECTED` |
| `SCR-10` Admin Monitoring | `/admin/monitor` | `MonitorSection.vue`, `Phase22ServicesPanel.vue` | `/api/v1/admin/operations/metrics`, `/anomalies` | `OperationsMetricsController`, `DiscoveryAndAsyncExportsController` | `ADMINISTRATION` (`network_ops`/`super_admin`) | `CONNECTED` |
| `SCR-11` Admin Identity & Routers | `/admin/identity`, `/admin/router-reviews` | `AdminOperationsPortal.vue`, `RouterReviewPanel.vue`, `RouterProvisioningPanel.vue` | `/api/v1/admin/users`, `/roles`, `/routers/*` | `IdentityAdminController`, `RouterAdminController` | `super_admin` / `canManagePartnersAndRouters()` | `CONNECTED` |
| `SCR-12` Admin Login Pages & Backups | `/admin/login-pages`, `/admin/backups` | `LoginPageManagementPanel.vue`, `BackupAndRecoveryPanel.vue`, `SystemUpdaterPanel.vue` | `/api/v1/admin/login-pages/*`, `/backups/*`, `/system/update/*` | `LoginPageController`, `BackupController`, `SystemUpdaterController` | Scoped `login_pages.*` / `backups.*` | `CONNECTED` |
| `SCR-13` Admin Settings, Audit & GM Branding | `/admin/settings` | `GeneralManagerBrandingPanel.vue` + `SettingsAuditPanel.vue` | `/api/v1/admin/branding/*`, `/api/v1/admin/settings`, `/api/v1/admin/audit-logs` | `BrandingController`, `SettingsController`, `AuditLogController` | `canManageBranding()` (`super_admin`/`general_manager`) | `CONNECTED` |
| `SCR-14` Deferred Agent Portal | `/agent` | Redirects to `/guest` (`AgentPortal.vue` kept gated) | Gated behind `agent_sales_enabled=false` (`OD-20261221-STOCK-FUNDING`) | `Sales` module (deferred) | Disabled by Owner Decision | `DEFERRED (OWNER DECISION)` |
| `REF-01..446` Stitch HTML Prototypes | `docs/stitch-source/screens/` | Static sanitized HTML references (446 files) | None (reference only) | None | N/A | `STATIC REFERENCE ONLY` |
| `HSP-01..05` MikroTik Hotspot Pages | `hotspot/v1/{login,wifi-roam-login,status,logout,error}.html` | Zero-CDN standalone HTML/CSS | RouterOS local variables `$(link-login-only)`, `$(username)`, `$(error)`, `$(uptime)` | FreeRADIUS `rlm_rest` + RouterOS HotSpot | Public pre-auth captive portal | `CONNECTED (HARDWARE QUAL PENDING)` |

---

## 2. Resolved Functional Gaps in Phase VIS-03

1. **End-to-End `visual_tier` Flow Completed**:
   - `PackageVisualTierManagerPanel.vue` added to Admin Finance section (wired to `GET/POST /api/v1/admin/packages` and `PATCH /api/v1/admin/packages/{id}`) with live safe `BrandedVoucherCard` preview using fictional `SAMPLE-0000-DEMO` credentials.
   - `VoucherPrintService.php` upgraded to select and expose `packages.visual_tier`, render `data-visual-tier`, include validity & speed metadata, apply print-safe `#0f766e` brand styling + tier accent borders, and enforce `@media print { color-scheme: light }` so Dark mode never produces unreadable printed cards.
   - Historical voucher immutability verified: changing `visual_tier` updates presentation metadata only and never alters `package_versions`, `vouchers`, balances, or financial ledger records.
2. **Credential Protection & QR Integrity**:
   - `VoucherPrintService` keeps `OFFLINE_NON_URL_V1` QR format (`contains_url_credentials: false`), `quietZone: 4`, `<meta name="referrer" content="no-referrer">`, and strict admin/agent scope authorization.
   - Frontend `BrandedVoucherCard.vue` separates decorative background images from credential overlays; real voucher credentials are never embedded in public image URLs, query strings, or branding previews.
3. **Hotspot RouterOS v6/v7 Zero-CDN Compatibility (`ADR-014`)**:
   - Verified `0` external URLs/CDNs across all 5 `hotspot/v1/*.html` files.
   - Verified required RouterOS template variables (`$(link-login-only)`, `$(link-orig)`, `$(username)`, `$(error)`, `$(endif)`, `$(uptime)`, `$(remain-bytes-total-nice)`, `$(link-logout)`).
   - No PPPoE functionality introduced; no broad Walled Garden entries required.
4. **Financial, Customer & Partner Isolation Preserved**:
   - YER default currency, `DECIMAL(18,4)` server calculations, FIFO voucher allocation, and consumption-only revenue recognition remain untouched.
   - Customer portal remains strictly scoped to `CUSTOMER` layer; Partner portal strictly scoped to `authorizedPartnerIds()` with controlled banner imagery only; Admin & Finance/Monitoring screens enforce neutral operational backgrounds.

---

## 3. Remaining External Blockers
- **GitHub CI Execution**: `PHPUnit` (including `PhaseVis01BrandingAndVisualTierTest.php` and `PhaseVis03FunctionalIntegrationTest.php`), `Vitest`, `vue-tsc`, `ESLint`, and `vite build` require `vendor/`, `node_modules/`, and MariaDB 10.11.19 in CI.
- **Physical Hardware Lab**: Live MikroTik RouterOS v6/v7 + FreeRADIUS captive portal rendering on physical routers remains pending field qualification.
