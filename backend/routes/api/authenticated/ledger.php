<?php

declare(strict_types=1);

use App\Modules\Finance\Http\Controllers\LedgerAdminController;
use Illuminate\Support\Facades\Route;

// Phase 16.6-16.7: Financial Ledger Queries, Trial Balance, Reversals & Adjustments
Route::get('/admin/ledger/accounts', [LedgerAdminController::class, 'accounts']);
Route::get('/admin/ledger/trial-balance', [LedgerAdminController::class, 'trialBalance']);
Route::get('/admin/ledger/independent-reconciliation', [LedgerAdminController::class, 'independentReconciliation']);
Route::get('/admin/ledger/entries', [LedgerAdminController::class, 'entries']);
Route::get('/admin/ledger/entries/{entryId}', [LedgerAdminController::class, 'showEntry'])
    ->whereNumber('entryId');
Route::post('/admin/ledger/entries/{entryId}/reverse', [LedgerAdminController::class, 'reverseEntry'])
    ->whereNumber('entryId');
Route::post('/admin/ledger/entries/{entryId}/adjust', [LedgerAdminController::class, 'adjustEntry'])
    ->whereNumber('entryId');
