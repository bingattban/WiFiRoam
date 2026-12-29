<?php

declare(strict_types=1);

use App\Modules\Audit\Http\Controllers\AuditLogController;
use App\Modules\Branding\Http\Controllers\BrandingController;
use App\Modules\Settings\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/settings', [SettingsController::class, 'show']);
Route::put('/admin/settings', [SettingsController::class, 'update']);
Route::get('/admin/display-preferences', [SettingsController::class, 'displayPreferences']);
Route::put('/admin/display-preferences', [SettingsController::class, 'saveDisplayPreferences']);
Route::get('/admin/audit-logs', [AuditLogController::class, 'index'])->middleware('throttle:60,1');
Route::get('/admin/audit-logs/{eventId}', [AuditLogController::class, 'show'])->whereNumber('eventId')->middleware('throttle:60,1');
Route::get('/admin/branding', [BrandingController::class, 'adminShow'])->middleware('throttle:60,1');
Route::post('/admin/branding/draft/assets', [BrandingController::class, 'uploadDraftAsset'])->middleware('throttle:30,1');
Route::delete('/admin/branding/draft/assets/{assetKey}', [BrandingController::class, 'restoreDraftAsset'])->where('assetKey', '[a-z0-9_]+')->middleware('throttle:30,1');
Route::get('/admin/branding/draft/assets/{assetKey}/preview', [BrandingController::class, 'previewDraftAsset'])->where('assetKey', '[a-z0-9_]+')->middleware('throttle:120,1');
Route::post('/admin/branding/publish', [BrandingController::class, 'publish'])->middleware('throttle:20,1');
Route::post('/admin/branding/rollback', [BrandingController::class, 'rollback'])->middleware('throttle:20,1');
Route::post('/admin/branding/restore-defaults', [BrandingController::class, 'restoreDefaults'])->middleware('throttle:20,1');
Route::post('/admin/branding/cache/revalidate', [BrandingController::class, 'revalidateCache'])->middleware('throttle:20,1');
