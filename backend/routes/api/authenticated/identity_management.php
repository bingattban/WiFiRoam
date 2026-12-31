<?php

declare(strict_types=1);

use App\Modules\AccessControl\Http\Controllers\PartnerScopeController;
use App\Modules\Identity\Http\Controllers\AdministrativeRecoveryController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\IdentityAdminController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
Route::post('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:10,1,auth-password')->name('api.v1.auth.password');
Route::post('/auth/mfa/enroll', [AuthController::class, 'enrollMfa'])->middleware('throttle:10,1,auth-mfa-enroll')->name('api.v1.auth.mfa.enroll');
Route::post('/auth/mfa/confirm', [AuthController::class, 'confirmMfa'])->middleware('throttle:10,1,auth-mfa-confirm')->name('api.v1.auth.mfa.confirm');

// Phase 09.7: Identity Administration (Super Admin only)
Route::get('/admin/recovery-reviews/{reference}', [AdministrativeRecoveryController::class, 'show'])
    ->whereUuid('reference')->middleware('throttle:20,1,administrative-recovery-show');
Route::post('/admin/recovery-reviews/{reference}', [AdministrativeRecoveryController::class, 'review'])
    ->whereUuid('reference')->middleware('throttle:5,1,administrative-recovery-review');
Route::get('/admin/roles', [IdentityAdminController::class, 'indexRoles']);
Route::get('/admin/users', [IdentityAdminController::class, 'indexUsers']);
Route::post('/admin/users', [IdentityAdminController::class, 'storeUser'])->middleware('throttle:10,1,admin-user-create');
Route::patch('/admin/users/{userId}', [IdentityAdminController::class, 'updateUser'])
    ->whereNumber('userId');

Route::get('/partners/{partnerId}/summary', [PartnerScopeController::class, 'summary'])
    ->whereNumber('partnerId')
    ->name('api.v1.partners.summary');
