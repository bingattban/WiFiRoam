<?php

declare(strict_types=1);

use App\Modules\Branding\Http\Controllers\BrandingController;
use App\Modules\Identity\Http\Controllers\AdministrativeRecoveryController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\GuestVoucherContractController;
use App\Modules\Operations\Http\Controllers\DiscoveryAndAsyncExportsController;
use App\Modules\Operations\Http\Controllers\MonitoringHealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [MonitoringHealthController::class, 'health'])->name('api.v1.health');
Route::get('/health/live', [MonitoringHealthController::class, 'live'])->name('api.v1.health.live');
Route::get('/health/ready', [MonitoringHealthController::class, 'ready'])->name('api.v1.health.ready');
Route::get('/admin/monitoring/metrics/prometheus', [MonitoringHealthController::class, 'prometheus'])
    ->middleware('throttle:60,1,monitoring-prometheus')
    ->name('api.v1.admin.monitoring.prometheus');

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:60,1,auth-login')
    ->name('api.v1.auth.login');
Route::post('/auth/recovery/request', [AuthController::class, 'requestRecovery'])
    ->middleware('throttle:5,1')
    ->name('api.v1.auth.recovery.request');
Route::post('/auth/recovery/reset', [AuthController::class, 'resetPassword'])
    ->middleware('throttle:5,1')
    ->name('api.v1.auth.recovery.reset');

Route::post('/auth/recovery/review/request', [AdministrativeRecoveryController::class, 'requestReview'])
    ->middleware('throttle:5,1,administrative-recovery-request');
Route::post('/auth/recovery/review/reset', [AdministrativeRecoveryController::class, 'reset'])
    ->middleware('throttle:5,1,administrative-recovery-reset');

Route::post('/public/vouchers/status', [GuestVoucherContractController::class, 'status'])
    ->middleware('throttle:30,1')
    ->name('api.v1.public.vouchers.status');

Route::get('/public/branding', [BrandingController::class, 'publicManifest'])
    ->middleware('throttle:120,1');
Route::get('/public/branding/assets/{assetKey}', [BrandingController::class, 'publicAsset'])
    ->where('assetKey', '[a-z0-9_]+')
    ->middleware('throttle:240,1');
Route::get('/public/discovery', [DiscoveryAndAsyncExportsController::class, 'publicDiscovery'])
    ->middleware('throttle:30,1')
    ->name('api.v1.public.discovery');
