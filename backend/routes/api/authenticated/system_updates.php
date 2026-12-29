<?php

declare(strict_types=1);

use App\Modules\Operations\Http\Controllers\SystemUpdaterController;
use Illuminate\Support\Facades\Route;

// Phase 25.4-25.5: Narrowly Scoped Administration-Panel Updater & Safe Rollback/Recovery
Route::get('/admin/system/updates/status', [SystemUpdaterController::class, 'status']);
Route::post('/admin/system/updates/apply', [SystemUpdaterController::class, 'applyUpdate']);
Route::post('/admin/system/updates/rollback', [SystemUpdaterController::class, 'rollbackOrRecover']);
Route::post('/admin/system/updates/reconcile-release-hold', [SystemUpdaterController::class, 'reconcileAndReleaseHold']);
