<?php

declare(strict_types=1);

use App\Modules\Settlement\Http\Controllers\FinanceSettlementController;
use Illuminate\Support\Facades\Route;

// Phase 19: Monthly Settlement & Statement Lifecycle
Route::get('/admin/accounting-periods', [FinanceSettlementController::class, 'adminPeriods']);
Route::post('/admin/accounting-periods/open', [FinanceSettlementController::class, 'openPeriod']);
Route::get('/partner/statements', [FinanceSettlementController::class, 'partnerStatements']);
Route::get('/partner/statements/{statementId}', [FinanceSettlementController::class, 'partnerStatementShow'])
    ->whereNumber('statementId');
Route::get('/partner/statements/{statementId}/payments', [FinanceSettlementController::class, 'partnerStatementPayments'])
    ->whereNumber('statementId');
Route::post('/admin/statements/{statementId}/adjustments', [FinanceSettlementController::class, 'postAdjustment'])
    ->whereNumber('statementId');
Route::get('/admin/statements/{statementId}/adjustments', [FinanceSettlementController::class, 'statementAdjustments'])
    ->whereNumber('statementId');
Route::get('/admin/sessions/{sessionId}/cross-month-attribution', [FinanceSettlementController::class, 'sessionCrossMonthAttribution'])
    ->whereNumber('sessionId');
Route::post('/admin/statements/{statementId}/transition', [FinanceSettlementController::class, 'transition'])
    ->whereNumber('statementId');
Route::get('/admin/statements/{statementId}/payable', [FinanceSettlementController::class, 'statementPayable'])
    ->whereNumber('statementId');
Route::post('/admin/statements/{statementId}/payments', [FinanceSettlementController::class, 'recordPayment'])
    ->whereNumber('statementId');
Route::post('/admin/settlement-payments/{paymentId}/status', [FinanceSettlementController::class, 'transitionPaymentStatus'])
    ->whereNumber('paymentId');
Route::get('/admin/archives', [FinanceSettlementController::class, 'adminArchives']);
Route::get('/admin/archives/{archiveId}', [FinanceSettlementController::class, 'adminArchiveShow'])
    ->whereNumber('archiveId');
Route::get('/admin/archives/{archiveId}/verify', [FinanceSettlementController::class, 'verifyArchive'])
    ->whereNumber('archiveId');
Route::get('/partner/archives', [FinanceSettlementController::class, 'partnerArchives']);
Route::get('/partner/archives/{archiveId}', [FinanceSettlementController::class, 'partnerArchiveShow'])
    ->whereNumber('archiveId');
