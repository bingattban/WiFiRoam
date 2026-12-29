<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Middleware\EnsureIdentityReady;
use App\Modules\Identity\Http\Middleware\EnsureMfaNotPending;
use App\Modules\Identity\Http\Middleware\EnsureReleasePortalAccess;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    require __DIR__.'/api/public/core.php';
    require __DIR__.'/api/public/onboarding.php';
    require __DIR__.'/api/public/router_enrollment.php';
    require __DIR__.'/api/public/customer_registration.php';

    Route::middleware(['auth:sanctum', EnsureReleasePortalAccess::class, EnsureMfaNotPending::class, EnsureIdentityReady::class])->group(function (): void {
        require __DIR__.'/api/authenticated/router_enrollment.php';
        require __DIR__.'/api/authenticated/onboarding.php';
        require __DIR__.'/api/authenticated/settings_branding_audit.php';
        require __DIR__.'/api/authenticated/partner_services.php';
        require __DIR__.'/api/authenticated/customer_portal.php';
        require __DIR__.'/api/authenticated/identity_readiness.php';
        require __DIR__.'/api/authenticated/monitoring.php';
        require __DIR__.'/api/authenticated/identity_management.php';
        require __DIR__.'/api/authenticated/partner_networks.php';
        require __DIR__.'/api/authenticated/hotspot_pages.php';
        require __DIR__.'/api/authenticated/settlements.php';
        require __DIR__.'/api/authenticated/voucher_inventory.php';
        require __DIR__.'/api/authenticated/platform_services.php';
        require __DIR__.'/api/authenticated/sessions.php';
        require __DIR__.'/api/authenticated/usage_accounting.php';
        require __DIR__.'/api/authenticated/ledger.php';
        require __DIR__.'/api/authenticated/billing.php';
        require __DIR__.'/api/authenticated/sales_and_rewards.php';
        require __DIR__.'/api/authenticated/backup_recovery.php';
        require __DIR__.'/api/authenticated/system_updates.php';
    });
});

// Phase 15: Internal FreeRADIUS rlm_rest Gateway (protected by X-Radius-Internal-Token)
Route::prefix('internal/radius')->group(function (): void {
    require __DIR__.'/api/internal/radius.php';
});
