<?php

declare(strict_types=1);

use App\Modules\Routers\Http\Controllers\LoginPageManagementController;
use Illuminate\Support\Facades\Route;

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
