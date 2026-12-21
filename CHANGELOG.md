## [1.0.0-alpha.1+hardening.20261221] - 2026-12-21
### Added
- 9-track comprehensive platform hardening across UI/UX, MikroTik diagnostics/readiness, dual-key RADIUS token rotation, split queue workers, Nginx edge throttling & CSP, active session management, partner internal review notes & notification resend, A4 10/20-card voucher printing with separate serials, low approved stock alerts, Al-Omqi payout batch CSV export, MoM network usage anomaly comparison, partner read-only holds visibility, weekly backup verifier (`verify-backup.sh`), HTML tag allowlist for web screen uploads, persistent locale, Forgot Password flow in `PortalSignIn.vue`, Arabic RADIUS reject-code translation in `wifi-roam-login.html`, 5-indicator Admin Launch Readiness card, and `docs/phases-26-29/PILOT_FIELD_CHECKLIST.md`.

# Changelog

## [Unreleased — Security Hardening, Partner Email-OTP Onboarding, Screen Designer & Portal Settings Merged onto GitHub Baseline] - 2026-12-21

- **Security & Encryption Hardening**: Added Encrypt-then-MAC (`AES-256-CBC` + PBKDF2 600,000 + HMAC-SHA256) via `infra/scripts/lib-backup-crypto.sh`, eliminated CLI secret exposure in `healthcheck.sh` (`MYSQL_PWD`) and `RadiusDisconnectAdapter.php` (`radclient -S`, `0600`), expanded `SecretRedactor.php`, hardened `RadiusGatewayController.php` (`throttle:600,1`), fixed `RecoveryReconciliationService.php`, aligned `infra/freeradius/prod/` & `compose.yaml`/`docker-compose.prod.yml` healthchecks, fixed Zero-CDN CHAP MD5 & XSS in `hotspot/v1/login.html` & `wifi-roam-login.html`, and enabled Fail-Closed production defaults in `config/wifi_roam.php` (`false` in `phpunit.xml`).
- **Root Landing Page & Portal Settings/Terms**: Routed `/` to themed `PublicWebsiteView.vue` with live hex-validated theme colors (`landingTheme.ts`), and added `portal_content_settings` + `PortalSettingsAndTermsPanel.vue` for admin-editable bilingual Partner Terms (auto-versioned) and landing theme customization.
- **Partner Network Owner Self-Registration (Email OTP) & Unified Sign-In**: Added `PartnerRegisterView.vue` (9 fields + Terms modal), `EmailOtpGatewayInterface` / `LaravelMailOtpGateway` (SMTP), migrations `2026_12_21_120000` & `2026_12_21_170000`, `PartnerRegistrationsPanel.vue` in Admin Identity, and unified authentication inside `PortalSignIn.vue` (username/email, localized pending/rejected approval messages, TOTP MFA, and `EnsureReleasePortalAccess` `portal_layer` enforcement).
- **Drag-and-Drop Screen Design Uploader (`ADR-014`)**: Added `screen_design_uploads`, `ScreenDesignUploadService`/`Controller`, `ScreenDesignUploaderPanel.vue` (7 screens including `hotspot_unified_login` with Zero-CDN checks & `/promote-hotspot-release` bridge, and `agent_portal` kept for future activation while `/agent` stays disabled per `OD-20261221-RELEASE-ACCESS`), and centralized `useActiveScreenDesign.ts` in `App.vue` (excluding `/admin*`).
- **Post-Merge Hardening (Steps 1–6)**: Synchronized `docs/openapi.yaml` & `docs/API.md` 1:1 with `backend/routes/api.php` (`148` paths / `157` operations) with automated CI gate `infra/scripts/verify-openapi-sync.py`; added `OD-20261221` integration assertions in `PartnerOnboardingAndApprovalTest` & `PartnerAuthAndOnboarding.spec.ts`; added deferred `OD-20261221` badge for `agent_portal` in `ScreenDesignUploaderPanel.vue`; added read-only `MAIL_*` SMTP & `.env` permission checks in `infra/cloud/vps-preflight-check.sh`; wired proactive operator notifications in `BackupAndRecoveryService` for Google Drive upload/OAuth failures and binlog RPO > 15m drift; synchronized `PROJECT_STATUS.md` and `RELEASE_MANIFEST`.
- **Preserved GitHub Baseline**: Retained `OD-20261221-RELEASE-ACCESS`, `OD-20261221-STOCK-FUNDING` (`VoucherStockController`, `VoucherBatchFundingService`, `VoucherStockPanel.vue`), and container security refresh (`php:8.2.37-fpm-bookworm`, `nginx:1.30.9-alpine`).

## [Unreleased — container security refresh] - 2026-12-21

- Replaced PHP 8.2.27 with 8.2.37 FPM on Debian Bookworm in both Dockerfiles; refresh Debian packages before extension installation.
- Replaced obsolete Nginx 1.27.3 Alpine with official stable Nginx 1.30.9 Alpine in the web image and local development stack; refresh Alpine packages. No framework, database, Node or application logic changes.
- Force base-image pull for release builds; assert production PHP Dockerfiles match. The Trivy gate remains mandatory. New images require fresh CI build and scan qualification; no production or vulnerability-free claim is made.

## [Unreleased — Audited & Reconciled to v2.3 / EN v1.4] - 2026-12-20

### Governance & Licensing (ADR-008)
- Archived superseded `v2.0` / `AR v1.0` specifications to `docs/governance/historical/` and installed authoritative `v2.3`, `EN v1.2` (`OD-20261220`), `EN v1.1` (`LP-01`–`LP-07`), and `EN v1.4` governance documents in `docs/governance/` and `docs/`.
- Replaced root `LICENSE` with clearly marked `DRAFT` Owner-Controlled Source-Available License (`All Rights Reserved`, NOT MIT) pending owner sign-off, and updated `backend/composer.json` license to `proprietary`.
- Removed 15 stale test export artifacts from `backend/storage/app/private/exports/` and added `.gitignore` placeholders for `storage/framework/{views,sessions}` and `storage/logs`.

### Core Backend & RADIUS Alignment (OD-20261220)
- **Accounting `[N]`**: Standardized `Acct-Interim-Interval = 300` seconds (5 minutes) in `config/wifi_roam.php` and `MikrotikAttributeMapper`.
- **Real RFC 5176 CoA/Disconnect**: Implemented `RadiusDisconnectAdapter::sendViaRadclient()` using Symfony `Process` with zero shell interpolation, secret redaction, and ACK/NAK/timeout parsing.
- **ADR-011 No Ordinary Customer Refund**: Disabled `approveFullRefund`/`approvePartialRefund` fail-closed (`CUSTOMER_REFUND_DISABLED_BY_POLICY`), removed `POST /api/v1/admin/sales/orders/{salesOrderId}/refund`, and exposed `POST /api/v1/admin/sales/vouchers/{voucherId}/cancel` for access-state-only cancellation.
- **ADR-012 Package Models**: Added additive migration and `PackageManagerService` support for `DATA_ONLY`, `TIME_ONLY`, `COMBINED`, and `DATA_UNLIMITED` with separate `unlimited_speed` boolean and fail-closed default for deferred models.
- **Step 25.4 Updater Hardening**: Added independent on-disk artifact SHA-256 verification inside `trusted_release_dir`, on-disk backup verification, and migration execution in `PlatformUpdaterService`.

### HotSpot Login Page Management (OD-20261220-HOTSPOT / LP-01..LP-07)
- Added additive schema (`hotspot_login_page_designs`, `hotspot_login_page_profiles`, `hotspot_login_page_backups`, `hotspot_login_page_operations`).
- Implemented `SafeHotspotPatchEngine`, `LoginPageManagementService`, `LoginPageManagementController`, standalone zero-CDN `hotspot/v1/wifi-roam-login.html`, API routes, and Vue 3 `LoginPageManagementPanel.vue`.

### Backup & Recovery + Google Drive OAuth (ADR-013)
- Added additive schema (`backup_policies`, `backup_provider_connections`, `backup_snapshots`, `backup_binlog_checkpoints`, `backup_recovery_drills`).
- Implemented `GoogleDriveOAuthAdapter` (`drive.file` scope, zero password capture, unknown quota handling, non-destructive disconnect), `BackupAndRecoveryService` (AES-256-CBC `mariadb-dump`, Asia/Aden + UTC English-digit naming, post-verify pruning capped at 20, binlog checkpoints, isolated RPO/RTO recovery drills), `BackupAndRecoveryController`, `infra/scripts/ship-mariadb-binlogs.sh`, updated `infra/scripts/backup-mariadb.sh`, and Vue 3 `BackupAndRecoveryPanel.vue`.

### Frontend & Formatting (ADR-009)
- Updated `formatMoney()` to format `YER` to **exactly 2 decimal places** with Western digits (`0-9`) using zero-float BigInt half-up rounding.
- Mounted `/admin/login-pages` and `/admin/backups` in Vue Router and `AdminOperationsPortal.vue` with bilingual Arabic/English support.

### Phases 26–29 Preparation
- Added complete preparation runbooks under `docs/phases-26-29/`, `infra/cloud/vps-preflight-check.sh`, updated `docs/openapi.yaml`, and generated the full 275-step `docs/TRACEABILITY_MATRIX.md`.

### Post-Audit Remediation & Owner Decisions Alignment (2026-12-20)
- **RBAC Unification (Owner Decision)**: Bound `LoginPageManagementController` and `BackupAndRecoveryController` to `super_admin` and `network_ops` (matching `RoleAndPermissionSeeder.php`), removing non-existent `network_admin`, `ops_admin`, and `operations_admin` checks; added `network_ops` coverage to `HotspotLoginPageManagementTest` and `BackupAndRecoveryGoogleDriveTest`.
- **API Contract & Multi-Partner Isolation Fixes**: Standardized `BackupAndRecoveryController` on `ApiResponse::ok()` / `ApiResponse::error()`, updated `LoginPageManagementService::listProfiles()` and `partnerStatus()` to support multi-partner owners (`whereIn`), and fixed `previewProfile()` to accept both JSON body and query parameters.
- **Frontend SPA Integration**: Aligned `frontend/src/api/client.ts` and `LoginPageManagementPanel.vue` with actual backend contracts (`releases`, `publishBatch`, `preview`, `MOVE` operation, exact LP-02 button text `الدخول بكرت تجوال واي فاي`), wired `completeGoogleDriveOAuth` in `BackupAndRecoveryPanel.vue`, wired read-only partner login-page status (`GET /api/v1/partner/login-pages/status`) in `PartnerPortal.vue`, and added client wrappers for `qualifyLoginPageProfile`, `fetchRouterLoginPageDetail`, and `cancelVoucherAccess`.
- **Governance Link Reconciliation**: Updated active governance pointers in `README.md`, `CONTRIBUTING.md`, `ROADMAP.md`, and `docs/PROJECT_SPEC.md` from archived `v2.0`/`AR-v1.0` paths to authoritative `v2.3`/`EN v1.4` paths.
