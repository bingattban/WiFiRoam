<?php

declare(strict_types=1);

use App\Modules\Onboarding\Http\Controllers\PublicOnboardingController;
use Illuminate\Support\Facades\Route;

Route::get('/public/legal', [PublicOnboardingController::class, 'legal'])->middleware('throttle:30,1,onboarding-legal');
Route::post('/public/partner-applications', [PublicOnboardingController::class, 'apply'])->middleware('throttle:5,1,onboarding-apply');
Route::post('/public/partner-applications/verify', [PublicOnboardingController::class, 'verify'])->middleware('throttle:10,1,onboarding-verify');
Route::post('/public/partner-applications/status', [PublicOnboardingController::class, 'status'])->middleware('throttle:10,1,onboarding-status');
Route::get('/public/sales-locations', [PublicOnboardingController::class, 'locations'])->middleware('throttle:30,1,onboarding-locations');
