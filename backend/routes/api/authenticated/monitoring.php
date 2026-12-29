<?php

declare(strict_types=1);

use App\Modules\Operations\Http\Controllers\MonitoringHealthController;
use Illuminate\Support\Facades\Route;

// Phase 24.1 & 24.3: Protected Service Health & Operations Metrics
Route::get('/admin/monitoring/health', [MonitoringHealthController::class, 'deepHealth'])->name('api.v1.admin.monitoring.health');
Route::get('/admin/monitoring/metrics', [MonitoringHealthController::class, 'metrics'])->name('api.v1.admin.monitoring.metrics');
