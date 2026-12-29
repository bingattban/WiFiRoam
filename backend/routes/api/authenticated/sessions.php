<?php

declare(strict_types=1);

use App\Modules\Roaming\Http\Controllers\SessionOperationsController;
use Illuminate\Support\Facades\Route;

// Phase 13.6-13.7: Session Queries, Statistics, Administrative Disconnect & Reconciliation
Route::get('/partner/sessions', [SessionOperationsController::class, 'partnerSessions']);
Route::get('/partner/sessions/stats', [SessionOperationsController::class, 'partnerSessionStats']);
Route::get('/admin/sessions', [SessionOperationsController::class, 'adminSessions']);
Route::get('/admin/sessions/stats', [SessionOperationsController::class, 'adminSessionStats']);
Route::post('/admin/sessions/{sessionId}/disconnect', [SessionOperationsController::class, 'adminDisconnect'])
    ->whereNumber('sessionId');
Route::post('/admin/sessions/{sessionId}/reconcile', [SessionOperationsController::class, 'adminReconcile'])
    ->whereNumber('sessionId');
