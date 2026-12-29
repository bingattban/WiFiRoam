<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\EmailVerificationController;
use App\Modules\Identity\Http\Controllers\LegalConsentController;
use Illuminate\Support\Facades\Route;

Route::get('/auth/me', [AuthController::class, 'me'])->name('api.v1.auth.me');
Route::post('/auth/legal/accept', [LegalConsentController::class, 'accept'])
    ->middleware('throttle:10,1,identity-legal-accept')->name('api.v1.auth.legal.accept');
Route::post('/auth/email/verification/request', [EmailVerificationController::class, 'requestVerification'])
    ->middleware('throttle:3,1,email-verification-request')->name('api.v1.auth.email.verification.request');
Route::post('/auth/email/verification/confirm', [EmailVerificationController::class, 'confirm'])
    ->middleware('throttle:5,1,email-verification-confirm')->name('api.v1.auth.email.verification.confirm');
