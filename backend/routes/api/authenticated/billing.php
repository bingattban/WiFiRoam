<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\BillingController;
use Illuminate\Support\Facades\Route;

// Phase 17.6-17.7: Authorized Tariff Management, Billing Reconciliation & Partner-Scoped Billing Views
Route::get('/admin/billing/tariffs', [BillingController::class, 'adminTariffs']);
Route::post('/admin/billing/tariffs', [BillingController::class, 'publishTariff']);
Route::get('/admin/billing/platform-commission-rules', [BillingController::class, 'adminCommissionRules']);
Route::post('/admin/billing/platform-commission-rules', [BillingController::class, 'publishCommissionRule']);
Route::get('/admin/billing/effective-rules', [BillingController::class, 'previewEffectiveBillingRules']);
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
