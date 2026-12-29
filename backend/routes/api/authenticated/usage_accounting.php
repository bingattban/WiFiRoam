<?php

declare(strict_types=1);

use App\Modules\UsageAccounting\Http\Controllers\AccountingMetricsController;
use Illuminate\Support\Facades\Route;

// Phase 14.8: Scoped Network Usage Metrics & Accounting Diagnostics
Route::get('/partner/accounting/metrics', [AccountingMetricsController::class, 'partnerMetrics']);
Route::get('/admin/accounting/diagnostics', [AccountingMetricsController::class, 'adminDiagnostics']);
