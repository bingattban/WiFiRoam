<?php

declare(strict_types=1);

use App\Modules\AccessControl\Http\Controllers\PartnerScopeController;
use App\Modules\Billing\Http\Controllers\BillingController;
use App\Modules\Exports\Http\Controllers\ExportsPrintController;
use App\Modules\Finance\Http\Controllers\LedgerAdminController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\GuestVoucherContractController;
use App\Modules\Identity\Http\Controllers\IdentityAdminController;
use App\Modules\Identity\Http\Controllers\PartnerRegistrationController;
use App\Modules\Identity\Http\Middleware\EnsureMfaNotPending;
use App\Modules\Identity\Http\Middleware\EnsureReleasePortalAccess;
use App\Modules\Operations\Http\Controllers\BackupAndRecoveryController;
use App\Modules\Operations\Http\Controllers\DiscoveryAndAsyncExportsController;
use App\Modules\Operations\Http\Controllers\MonitoringHealthController;
use App\Modules\Operations\Http\Controllers\NotificationsReportsController;
use App\Modules\Operations\Http\Controllers\PlatformServicesController;
use App\Modules\Operations\Http\Controllers\PortalContentSettingsController;
use App\Modules\Operations\Http\Controllers\ScreenDesignUploadController;
use App\Modules\Operations\Http\Controllers\SystemUpdaterController;
use App\Modules\Partners\Http\Controllers\PartnerNetworkController;
use App\Modules\RadiusGateway\Http\Controllers\RadiusGatewayController;
use App\Modules\Roaming\Http\Controllers\SessionOperationsController;
use App\Modules\Routers\Http\Controllers\LoginPageManagementController;
use App\Modules\Sales\Http\Controllers\SalesController;
use App\Modules\Settlement\Http\Controllers\FinanceSettlementController;
use App\Modules\UsageAccounting\Http\Controllers\AccountingMetricsController;
use App\Modules\Vouchers\Http\Controllers\PackageVoucherController;
use App\Modules\Vouchers\Http\Controllers\VoucherStockController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', [MonitoringHealthController::class, 'health'])->name('api.v1.health');
    Route::get('/health/live', [MonitoringHealthController::class, 'live'])->name('api.v1.health.live');
    Route::get('/health/ready', [MonitoringHealthController::class, 'ready'])->name('api.v1.health.ready');
    Route::get('/admin/monitoring/metrics/prometheus', [MonitoringHealthController::class, 'prometheus'])
        ->name('api.v1.admin.monitoring.prometheus');

    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:20,1')
        ->name('api.v1.auth.login');
    Route::post('/auth/recovery/request', [AuthController::class, 'requestRecovery'])
        ->middleware('throttle:5,1')
        ->name('api.v1.auth.recovery.request');
    Route::post('/auth/recovery/reset', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:5,1')
        ->name('api.v1.auth.recovery.reset');

    Route::post('/public/vouchers/status', [GuestVoucherContractController::class, 'status'])
        ->middleware('throttle:30,1')
        ->name('api.v1.public.vouchers.status');

    Route::get('/public/discovery', [DiscoveryAndAsyncExportsController::class, 'publicDiscovery'])
        ->middleware('throttle:30,1')
        ->name('api.v1.public.discovery');


    Route::get('/public/partner-terms', [PortalContentSettingsController::class, 'publicPartnerTerms'])
        ->middleware('throttle:60,1');
    Route::get('/public/landing-theme', [PartnerRegistrationController::class, 'landingTheme'])
        ->middleware('throttle:60,1')
        ->name('api.v1.public.landing_theme');
    Route::get('/public/screen-designs/{screenKey}/active', [ScreenDesignUploadController::class, 'activePublic'])
        ->middleware('throttle:60,1')
        ->name('api.v1.public.screen_designs.active');
    Route::post('/public/partner-registrations', [PartnerRegistrationController::class, 'register'])
        ->middleware('throttle:5,10')
        ->name('api.v1.public.partner_registrations.store');
    Route::post('/public/partner-registrations/{registrationUuid}/verify-email', [PartnerRegistrationController::class, 'verifyEmail'])
        ->middleware('throttle:10,5')
        ->name('api.v1.public.partner_registrations.verify_email');
    Route::post('/public/partner-registrations/{registrationUuid}/resend-otp', [PartnerRegistrationController::class, 'resendOtp'])
        ->middleware('throttle:3,10')
        ->name('api.v1.public.partner_registrations.resend_otp');

    Route::middleware(['auth:sanctum', EnsureReleasePortalAccess::class, EnsureMfaNotPending::class])->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('api.v1.auth.me');
        Route::get('/auth/sessions', [AuthController::class, 'listSessions'])->name('api.v1.auth.sessions.index');
        Route::delete('/auth/sessions/{tokenId}', [AuthController::class, 'revokeSession'])
            ->whereNumber('tokenId')
            ->name('api.v1.auth.sessions.destroy');

        // Phase 24.1 & 24.3: Protected Service Health & Operations Metrics
        Route::get('/admin/monitoring/health', [MonitoringHealthController::class, 'deepHealth'])->name('api.v1.admin.monitoring.health');
        Route::get('/admin/monitoring/metrics', [MonitoringHealthController::class, 'metrics'])->name('api.v1.admin.monitoring.metrics');
        Route::get('/admin/monitoring/launch-readiness', [MonitoringHealthController::class, 'launchReadiness'])->name('api.v1.admin.monitoring.launch_readiness');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
        Route::post('/auth/password', [AuthController::class, 'changePassword'])->name('api.v1.auth.password');
        Route::post('/auth/mfa/enroll', [AuthController::class, 'enrollMfa'])->name('api.v1.auth.mfa.enroll');
        Route::post('/auth/mfa/confirm', [AuthController::class, 'confirmMfa'])->name('api.v1.auth.mfa.confirm');

        // Phase 09.7: Identity Administration (Super Admin only)
        Route::get('/admin/roles', [IdentityAdminController::class, 'indexRoles']);
        Route::get('/admin/users', [IdentityAdminController::class, 'indexUsers']);
        Route::post('/admin/users', [IdentityAdminController::class, 'storeUser']);
        Route::patch('/admin/users/{userId}', [IdentityAdminController::class, 'updateUser'])
            ->whereNumber('userId');

        // Partner Network Owner Self-Registration Review (Super Admin only)
        Route::get('/admin/partner-registrations', [PartnerRegistrationController::class, 'adminIndex']);
        Route::post('/admin/partner-registrations/{registrationId}/approve', [PartnerRegistrationController::class, 'adminApprove'])
            ->whereNumber('registrationId');
        Route::post('/admin/partner-registrations/{registrationId}/reject', [PartnerRegistrationController::class, 'adminReject'])
            ->whereNumber('registrationId');
        Route::post('/admin/partner-registrations/{registrationId}/resend-notification', [PartnerRegistrationController::class, 'adminResendNotification'])
            ->whereNumber('registrationId');

        // Admin Drag-and-Drop Ready-Made Screen Design Uploads (All Screens + Unified Hotspot Login)
        Route::get('/admin/screen-designs', [ScreenDesignUploadController::class, 'adminIndex']);
        Route::post('/admin/screen-designs/upload', [ScreenDesignUploadController::class, 'adminUpload']);
        Route::post('/admin/screen-designs/{uploadId}/activate', [ScreenDesignUploadController::class, 'adminActivate'])
            ->whereNumber('uploadId');
        Route::post('/admin/screen-designs/{uploadId}/promote-hotspot-release', [ScreenDesignUploadController::class, 'adminPromoteHotspotRelease'])
            ->whereNumber('uploadId');
        Route::post('/admin/screen-designs/{screenKey}/reset-default', [ScreenDesignUploadController::class, 'adminResetDefault']);
        Route::put('/admin/portal-settings/partner-terms', [PortalContentSettingsController::class, 'adminUpdatePartnerTerms']);
        Route::put('/admin/portal-settings/landing-theme', [PortalContentSettingsController::class, 'adminUpdateLandingTheme']);


        Route::get('/partners/{partnerId}/summary', [PartnerScopeController::class, 'summary'])
            ->whereNumber('partnerId')
            ->name('api.v1.partners.summary');

        // Phase 10: Partner, Network & Router Management
        Route::get('/admin/partners', [PartnerNetworkController::class, 'indexPartners']);
        Route::post('/admin/partners', [PartnerNetworkController::class, 'storePartner']);
        Route::patch('/admin/partners/{partnerId}', [PartnerNetworkController::class, 'updatePartner'])
            ->whereNumber('partnerId');
        Route::post('/admin/networks', [PartnerNetworkController::class, 'storeNetwork']);
        Route::patch('/admin/networks/{networkId}', [PartnerNetworkController::class, 'updateNetwork'])
            ->whereNumber('networkId');
        Route::get('/admin/routers', [PartnerNetworkController::class, 'indexRouters']);
        Route::post('/admin/routers', [PartnerNetworkController::class, 'storeRouter']);
        Route::patch('/admin/routers/{routerId}', [PartnerNetworkController::class, 'updateRouter'])
            ->whereNumber('routerId');
        Route::get('/admin/routers/{routerId}/connector-script', [PartnerNetworkController::class, 'connectorScript'])
            ->whereNumber('routerId');
        Route::post('/admin/routers/{routerId}/credentials/rotate', [PartnerNetworkController::class, 'rotateRouterCredentials'])
            ->whereNumber('routerId');
        Route::post('/admin/routers/{routerId}/credentials/revoke', [PartnerNetworkController::class, 'revokeRouterCredentials'])
            ->whereNumber('routerId');
        Route::post('/admin/routers/{routerId}/heartbeat', [PartnerNetworkController::class, 'recordRouterHeartbeat'])
            ->whereNumber('routerId');
        Route::get('/admin/routers/{routerId}/diagnostics', [PartnerNetworkController::class, 'routerDiagnostics'])
            ->whereNumber('routerId');
        Route::get('/partner/networks', [PartnerNetworkController::class, 'partnerNetworks']);
        Route::get('/partner/networks/{networkId}', [PartnerNetworkController::class, 'partnerNetworkShow'])
            ->whereNumber('networkId');
        Route::get('/partner/routers', [PartnerNetworkController::class, 'partnerRouters']);

        // OD-20261220-HOTSPOT (LP-01..LP-07): HotSpot Login Page Management (Central + Router Detail + Partner Status)
        Route::get('/admin/login-pages', [LoginPageManagementController::class, 'overview']);
        Route::post('/admin/login-pages/designs', [LoginPageManagementController::class, 'saveDesignDraft']);
        Route::post('/admin/login-pages/designs/{designId}/approve', [LoginPageManagementController::class, 'approveRelease'])
            ->whereNumber('designId');
        Route::post('/admin/login-pages/profiles/qualify', [LoginPageManagementController::class, 'qualifyProfile']);
        Route::post('/admin/login-pages/profiles/{profileId}/preview', [LoginPageManagementController::class, 'previewProfile'])
            ->whereNumber('profileId');
        Route::post('/admin/login-pages/profiles/{profileId}/operations', [LoginPageManagementController::class, 'executeOperation'])
            ->whereNumber('profileId');
        Route::post('/admin/login-pages/publish-batch', [LoginPageManagementController::class, 'publishBatch']);
        Route::get('/admin/routers/{routerId}/login-page', [LoginPageManagementController::class, 'routerDetailProfiles'])
            ->whereNumber('routerId');
        Route::get('/partner/login-pages/status', [LoginPageManagementController::class, 'partnerStatus']);

        // Phase 19: Monthly Settlement & Statement Lifecycle
        Route::get('/admin/accounting-periods', [FinanceSettlementController::class, 'adminPeriods']);
        Route::post('/admin/accounting-periods/open', [FinanceSettlementController::class, 'openPeriod']);
        Route::get('/partner/statements', [FinanceSettlementController::class, 'partnerStatements']);
        Route::get('/partner/statements/{statementId}', [FinanceSettlementController::class, 'partnerStatementShow'])
            ->whereNumber('statementId');
        Route::get('/partner/statements/{statementId}/payments', [FinanceSettlementController::class, 'partnerStatementPayments'])
            ->whereNumber('statementId');
        Route::post('/admin/statements/{statementId}/adjustments', [FinanceSettlementController::class, 'postAdjustment'])
            ->whereNumber('statementId');
        Route::get('/admin/statements/{statementId}/adjustments', [FinanceSettlementController::class, 'statementAdjustments'])
            ->whereNumber('statementId');
        Route::get('/admin/sessions/{sessionId}/cross-month-attribution', [FinanceSettlementController::class, 'sessionCrossMonthAttribution'])
            ->whereNumber('sessionId');
        Route::post('/admin/statements/{statementId}/transition', [FinanceSettlementController::class, 'transition'])
            ->whereNumber('statementId');
        Route::get('/admin/statements/{statementId}/payable', [FinanceSettlementController::class, 'statementPayable'])
            ->whereNumber('statementId');
        Route::post('/admin/statements/{statementId}/payments', [FinanceSettlementController::class, 'recordPayment'])
            ->whereNumber('statementId');
        Route::get('/admin/archives', [FinanceSettlementController::class, 'adminArchives']);
        Route::get('/admin/archives/{archiveId}', [FinanceSettlementController::class, 'adminArchiveShow'])
            ->whereNumber('archiveId');
        Route::get('/admin/archives/{archiveId}/verify', [FinanceSettlementController::class, 'verifyArchive'])
            ->whereNumber('archiveId');
        Route::get('/partner/archives', [FinanceSettlementController::class, 'partnerArchives']);
        Route::get('/partner/archives/{archiveId}', [FinanceSettlementController::class, 'partnerArchiveShow'])
            ->whereNumber('archiveId');
        Route::get('/admin/settlements/alomqi-payout-batch', [FinanceSettlementController::class, 'adminAlOmqiPayoutBatch']);
        Route::get('/admin/settlements/network-usage-mom', [FinanceSettlementController::class, 'adminNetworkUsageMom']);
        Route::get('/partner/holds', [FinanceSettlementController::class, 'partnerHolds']);

        // Phase 11: Packages, Versions & Voucher Batches
        Route::get('/admin/packages', [PackageVoucherController::class, 'indexPackages']);
        Route::post('/admin/packages', [PackageVoucherController::class, 'storePackage']);
        Route::post('/admin/packages/{packageId}/versions', [PackageVoucherController::class, 'publishPackageVersion'])
            ->whereNumber('packageId');
        Route::patch('/admin/packages/{packageId}', [PackageVoucherController::class, 'updatePackageStatus'])
            ->whereNumber('packageId');
        Route::get('/admin/voucher-batches', [PackageVoucherController::class, 'indexVoucherBatches']);
        Route::post('/admin/voucher-batches', [PackageVoucherController::class, 'storeVoucherBatch']);
        Route::get('/admin/voucher-stock', [VoucherStockController::class, 'index']);
        Route::post('/admin/voucher-batches/{batchId}/funding-approval', [VoucherStockController::class, 'approve'])
            ->whereNumber('batchId');
        Route::get('/admin/vouchers', [PackageVoucherController::class, 'indexVouchers']);
        Route::patch('/admin/vouchers/{voucherId}/status', [PackageVoucherController::class, 'transitionVoucherStatus'])
            ->whereNumber('voucherId');

        // Phase 22: Optional Customer Voucher Binding, Notifications, Exports & Maintenance Audit
        Route::get('/customer/vouchers', [PlatformServicesController::class, 'listBoundVouchers']);
        Route::post('/customer/vouchers/bind', [PlatformServicesController::class, 'bindVoucher']);
        Route::get('/notifications', [PlatformServicesController::class, 'listNotifications']);
        Route::post('/notifications/{notificationId}/read', [PlatformServicesController::class, 'markNotificationRead'])
            ->whereNumber('notificationId');
        Route::get('/notifications/rules', [NotificationsReportsController::class, 'listAlertRules']);
        Route::put('/notifications/rules', [NotificationsReportsController::class, 'upsertAlertRule']);
        Route::post('/admin/notifications/dispatch', [NotificationsReportsController::class, 'adminDispatchNotification']);
        Route::post('/admin/notifications/{notificationId}/retry', [NotificationsReportsController::class, 'adminRetryNotification'])
            ->whereNumber('notificationId');
        Route::post('/admin/notifications/evaluate-alerts', [NotificationsReportsController::class, 'adminEvaluateVoucherAlerts']);
        Route::get('/reports/{reportType}', [NotificationsReportsController::class, 'showReport']);
        Route::post('/exports/statements', [PlatformServicesController::class, 'exportStatements']);
        Route::post('/exports/reports/{reportType}', [ExportsPrintController::class, 'exportReport']);
        Route::post('/exports/reports/{reportType}/async', [DiscoveryAndAsyncExportsController::class, 'enqueueAsyncReport']);
        Route::get('/exports/jobs/{jobUuid}', [DiscoveryAndAsyncExportsController::class, 'showExportJobStatus']);
        Route::get('/operations/anomalies', [DiscoveryAndAsyncExportsController::class, 'anomalyVisibility']);
        Route::get('/exports/jobs/{jobUuid}/download', [ExportsPrintController::class, 'downloadExport']);
        Route::post('/vouchers/print', [ExportsPrintController::class, 'printVouchers']);

        // Phase 13.6-13.7: Session Queries, Statistics, Administrative Disconnect & Reconciliation
        Route::get('/partner/sessions', [SessionOperationsController::class, 'partnerSessions']);
        Route::get('/partner/sessions/stats', [SessionOperationsController::class, 'partnerSessionStats']);
        Route::get('/admin/sessions', [SessionOperationsController::class, 'adminSessions']);
        Route::get('/admin/sessions/stats', [SessionOperationsController::class, 'adminSessionStats']);
        Route::post('/admin/sessions/{sessionId}/disconnect', [SessionOperationsController::class, 'adminDisconnect'])
            ->whereNumber('sessionId');
        Route::post('/admin/sessions/{sessionId}/reconcile', [SessionOperationsController::class, 'adminReconcile'])
            ->whereNumber('sessionId');

        // Phase 14.8: Scoped Network Usage Metrics & Accounting Diagnostics
        Route::get('/partner/accounting/metrics', [AccountingMetricsController::class, 'partnerMetrics']);
        Route::get('/admin/accounting/diagnostics', [AccountingMetricsController::class, 'adminDiagnostics']);

        // Phase 16.6-16.7: Financial Ledger Queries, Trial Balance, Reversals & Adjustments
        Route::get('/admin/ledger/accounts', [LedgerAdminController::class, 'accounts']);
        Route::get('/admin/ledger/trial-balance', [LedgerAdminController::class, 'trialBalance']);
        Route::get('/admin/ledger/entries', [LedgerAdminController::class, 'entries']);
        Route::get('/admin/ledger/entries/{entryId}', [LedgerAdminController::class, 'showEntry'])
            ->whereNumber('entryId');
        Route::post('/admin/ledger/entries/{entryId}/reverse', [LedgerAdminController::class, 'reverseEntry'])
            ->whereNumber('entryId');
        Route::post('/admin/ledger/entries/{entryId}/adjust', [LedgerAdminController::class, 'adjustEntry'])
            ->whereNumber('entryId');

        // Phase 17.6-17.7: Authorized Tariff Management, Billing Reconciliation & Partner-Scoped Billing Views
        Route::get('/admin/billing/tariffs', [BillingController::class, 'adminTariffs']);
        Route::post('/admin/billing/tariffs', [BillingController::class, 'publishTariff']);
        Route::get('/admin/billing/reconciliation', [BillingController::class, 'adminReconciliation']);
        Route::get('/admin/billing/entitlements', [BillingController::class, 'adminEntitlements']);
        Route::get('/partner/billing/entitlements', [BillingController::class, 'partnerEntitlements']);
        Route::get('/admin/billing/holds', [BillingController::class, 'adminHolds']);
        Route::post('/admin/billing/entitlements/{entitlementId}/hold', [BillingController::class, 'placeAnomalyHold'])
            ->whereNumber('entitlementId');
        Route::post('/admin/billing/holds/{holdId}/release', [BillingController::class, 'releaseAnomalyHold'])
            ->whereNumber('holdId');
        Route::post('/admin/billing/holds/{holdId}/correct', [BillingController::class, 'correctAnomalyHold'])
            ->whereNumber('holdId');

        // Phase 18 (ADR-010 & ADR-011): Externally Evidenced Agent Sales, Access-Only Cancellation & Rewards Campaigns
        // Ordinary customer refund endpoint intentionally removed per ADR-011.
        Route::get('/agent/sales/overview', [SalesController::class, 'agentOverview']);
        Route::post('/agent/sales/orders', [SalesController::class, 'recordAgentSale']);
        Route::get('/admin/sales/report', [SalesController::class, 'adminReport']);
        Route::get('/admin/sales/agents', [SalesController::class, 'adminAgents']);
        Route::post('/admin/sales/agents', [SalesController::class, 'registerAgent']);
        Route::patch('/admin/sales/agents/{agentId}/status', [SalesController::class, 'updateAgentStatus'])
            ->whereNumber('agentId');
        Route::post('/admin/sales/agents/{agentId}/commission-rules', [SalesController::class, 'publishCommissionRule'])
            ->whereNumber('agentId');
        Route::post('/admin/sales/agents/{agentId}/allocations', [SalesController::class, 'allocateBatch'])
            ->whereNumber('agentId');
        Route::post('/admin/sales/vouchers/{voucherId}/cancel', [SalesController::class, 'cancelVoucher'])
            ->whereNumber('voucherId');
        Route::post('/admin/rewards/campaigns', [SalesController::class, 'createRewardCampaign']);
        Route::post('/admin/rewards/campaigns/{campaignId}/issue', [SalesController::class, 'issueCampaignReward'])
            ->whereNumber('campaignId');

        Route::post('/admin/maintenance/audit', [PlatformServicesController::class, 'recordMaintenanceAction']);

        // Phase 24.5-24.8 (ADR-013): Backup & Recovery Administration + Google Drive OAuth
        Route::get('/admin/backups/status', [BackupAndRecoveryController::class, 'status']);
        Route::put('/admin/backups/policy', [BackupAndRecoveryController::class, 'updatePolicy']);
        Route::post('/admin/backups/google-drive/oauth/initiate', [BackupAndRecoveryController::class, 'initiateGoogleDriveOAuth']);
        Route::post('/admin/backups/google-drive/oauth/complete', [BackupAndRecoveryController::class, 'completeGoogleDriveOAuth']);
        Route::post('/admin/backups/google-drive/disconnect', [BackupAndRecoveryController::class, 'disconnectGoogleDrive']);
        Route::post('/admin/backups/google-drive/quota/refresh', [BackupAndRecoveryController::class, 'refreshGoogleDriveQuota']);
        Route::post('/admin/backups/snapshots', [BackupAndRecoveryController::class, 'triggerBackup']);
        Route::post('/admin/backups/binlogs/ship', [BackupAndRecoveryController::class, 'shipBinlog']);
        Route::post('/admin/backups/snapshots/{snapshotId}/verify', [BackupAndRecoveryController::class, 'verifySnapshot'])
            ->whereNumber('snapshotId');
        Route::post('/admin/backups/snapshots/{snapshotId}/recovery-drill', [BackupAndRecoveryController::class, 'runRecoveryDrill'])
            ->whereNumber('snapshotId');

        // Phase 25.4-25.5: Narrowly Scoped Administration-Panel Updater & Safe Rollback/Recovery
        Route::get('/admin/system/updates/status', [SystemUpdaterController::class, 'status']);
        Route::post('/admin/system/updates/apply', [SystemUpdaterController::class, 'applyUpdate']);
        Route::post('/admin/system/updates/rollback', [SystemUpdaterController::class, 'rollbackOrRecover']);
        Route::post('/admin/system/updates/reconcile-release-hold', [SystemUpdaterController::class, 'reconcileAndReleaseHold']);
    });
});

// Phase 15: Internal FreeRADIUS rlm_rest Gateway (protected by X-Radius-Internal-Token)
Route::prefix('internal/radius')->middleware('throttle:600,1')->group(function (): void {
    Route::post('/authorize', [RadiusGatewayController::class, 'authorize'])
        ->name('api.internal.radius.authorize');
    Route::post('/accounting', [RadiusGatewayController::class, 'accounting'])
        ->name('api.internal.radius.accounting');
    Route::post('/disconnect-result', [RadiusGatewayController::class, 'disconnectResult'])
        ->name('api.internal.radius.disconnect_result');
});
