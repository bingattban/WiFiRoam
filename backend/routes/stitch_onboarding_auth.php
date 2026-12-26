<?php

declare(strict_types=1);

use App\Modules\Onboarding\Http\Controllers\AdminOnboardingController;
use App\Modules\Onboarding\Http\Controllers\PartnerChangeRequestController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/legal', [AdminOnboardingController::class, 'legalIndex']);
Route::post('/admin/legal', [AdminOnboardingController::class, 'legalCreate']);
Route::post('/admin/legal/{versionId}/publish', [AdminOnboardingController::class, 'legalPublish'])->whereNumber('versionId');
Route::get('/admin/partner-applications', [AdminOnboardingController::class, 'applications']);
Route::post('/admin/partner-applications/{applicationId}/review', [AdminOnboardingController::class, 'applicationReview'])->whereNumber('applicationId');
Route::get('/admin/sales-locations', [AdminOnboardingController::class, 'locations']);
Route::post('/admin/sales-locations', [AdminOnboardingController::class, 'locationCreate']);
Route::patch('/admin/sales-locations/{locationId}', [AdminOnboardingController::class, 'locationUpdate'])->whereNumber('locationId');
Route::get('/partner/change-requests', [PartnerChangeRequestController::class, 'partnerIndex']);
Route::post('/partner/change-requests', [PartnerChangeRequestController::class, 'submit'])->middleware('throttle:10,1,onboarding-change');
Route::get('/admin/change-requests', [PartnerChangeRequestController::class, 'adminIndex']);
Route::post('/admin/change-requests/{changeId}/review', [PartnerChangeRequestController::class, 'review'])->whereNumber('changeId');
