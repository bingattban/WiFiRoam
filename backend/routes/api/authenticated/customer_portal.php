<?php

declare(strict_types=1);

use App\Modules\Customers\Http\Controllers\AdminCustomerController;
use App\Modules\Customers\Http\Controllers\CustomerPortalController;
use Illuminate\Support\Facades\Route;

// Restricted Customer Portal Endpoints (enforced by EnsureReleasePortalAccess + CustomerPortalController)
Route::prefix('customer')->group(function (): void {
    Route::get('/dashboard', [CustomerPortalController::class, 'dashboard'])->name('api.v1.customer.dashboard');
    Route::get('/profile', [CustomerPortalController::class, 'profile'])->name('api.v1.customer.profile');
    Route::get('/wallet', [CustomerPortalController::class, 'wallet'])->name('api.v1.customer.wallet');
    Route::get('/wallet/transactions', [CustomerPortalController::class, 'walletTransactions'])->name('api.v1.customer.wallet.transactions');
    Route::get('/wallet/recharge-requests', [CustomerPortalController::class, 'listRechargeRequests'])->name('api.v1.customer.wallet.recharge_requests.index');
    Route::post('/wallet/recharge-requests', [CustomerPortalController::class, 'submitRechargeRequest'])
        ->middleware('throttle:15,1')
        ->name('api.v1.customer.wallet.recharge_requests.store');
    Route::get('/wallet/recharge-requests/{requestId}', [CustomerPortalController::class, 'showRechargeRequest'])
        ->whereNumber('requestId')
        ->name('api.v1.customer.wallet.recharge_requests.show');
    Route::post('/wallet/recharge-requests/{requestId}/evidences', [CustomerPortalController::class, 'uploadRechargeEvidence'])
        ->whereNumber('requestId')
        ->middleware('throttle:20,1')
        ->name('api.v1.customer.wallet.recharge_requests.evidences.store');
    Route::get('/wallet/recharge-requests/{requestId}/evidences/{evidenceUuid}/download', [CustomerPortalController::class, 'downloadRechargeEvidence'])
        ->whereNumber('requestId')
        ->whereUuid('evidenceUuid')
        ->middleware('throttle:30,1')
        ->name('api.v1.customer.wallet.recharge_requests.evidences.download');
    Route::delete('/wallet/recharge-requests/{requestId}/evidences/{evidenceUuid}', [CustomerPortalController::class, 'deleteRechargeEvidence'])
        ->whereNumber('requestId')
        ->whereUuid('evidenceUuid')
        ->name('api.v1.customer.wallet.recharge_requests.evidences.destroy');
    Route::post('/wallet/recharge-requests/{requestId}/cancel', [CustomerPortalController::class, 'cancelRechargeRequest'])
        ->whereNumber('requestId')
        ->name('api.v1.customer.wallet.recharge_requests.cancel');
    Route::get('/cards', [CustomerPortalController::class, 'listCardsCatalog'])->name('api.v1.customer.cards.index');
    Route::get('/cards/{packageId}', [CustomerPortalController::class, 'showCardCatalogDetail'])->whereNumber('packageId')->name('api.v1.customer.cards.show');
    Route::post('/purchases', [CustomerPortalController::class, 'purchaseCard'])
        ->middleware('throttle:30,1')
        ->name('api.v1.customer.purchases.store');
    Route::get('/purchases', [CustomerPortalController::class, 'listPurchases'])->name('api.v1.customer.purchases.index');
    Route::get('/purchases/{purchaseId}', [CustomerPortalController::class, 'showPurchase'])->whereNumber('purchaseId')->name('api.v1.customer.purchases.show');
    Route::post('/purchases/{purchaseId}/gift', [CustomerPortalController::class, 'giftPurchase'])
        ->whereNumber('purchaseId')
        ->middleware('throttle:10,1')
        ->name('api.v1.customer.purchases.gift');
    Route::get('/orders', [CustomerPortalController::class, 'listOrders'])->name('api.v1.customer.orders.index');
    Route::get('/orders/{orderId}', [CustomerPortalController::class, 'showOrder'])->whereNumber('orderId')->name('api.v1.customer.orders.show');
    Route::get('/modification-requests', [CustomerPortalController::class, 'listModificationRequests'])->name('api.v1.customer.modification_requests.index');
    Route::post('/modification-requests', [CustomerPortalController::class, 'submitModificationRequest'])
        ->middleware('throttle:15,1')
        ->name('api.v1.customer.modification_requests.store');
});

// Administrative Customer, Wallet & Authoritative Financial Accounting Endpoints
Route::prefix('admin')->group(function (): void {
    Route::get('/customers', [AdminCustomerController::class, 'indexCustomers'])->name('api.v1.admin.customers.index');
    Route::get('/customers/{customerId}', [AdminCustomerController::class, 'showCustomer'])->whereNumber('customerId')->name('api.v1.admin.customers.show');
    Route::patch('/customers/{customerId}/status', [AdminCustomerController::class, 'updateCustomerStatus'])->whereNumber('customerId')->name('api.v1.admin.customers.status');
    Route::post('/customers/{customerId}/wallet/fund', [AdminCustomerController::class, 'fundCustomerWallet'])->whereNumber('customerId')->name('api.v1.admin.customers.wallet.fund');

    Route::get('/wallet-recharge-requests', [AdminCustomerController::class, 'indexRechargeRequests'])->name('api.v1.admin.wallet_recharge_requests.index');
    Route::get('/wallet-recharge-requests/{requestId}', [AdminCustomerController::class, 'showRechargeRequest'])->whereNumber('requestId')->name('api.v1.admin.wallet_recharge_requests.show');
    Route::post('/wallet-recharge-requests/{requestId}/review-start', [AdminCustomerController::class, 'startRechargeReview'])->whereNumber('requestId')->name('api.v1.admin.wallet_recharge_requests.review_start');
    Route::get('/wallet-recharge-requests/{requestId}/evidences/{evidenceUuid}/download', [AdminCustomerController::class, 'downloadRechargeEvidence'])->whereNumber('requestId')->whereUuid('evidenceUuid')->name('api.v1.admin.wallet_recharge_requests.evidences.download');
    Route::post('/wallet-recharge-requests/{requestId}/approve', [AdminCustomerController::class, 'approveRechargeRequest'])->whereNumber('requestId')->name('api.v1.admin.wallet_recharge_requests.approve');
    Route::post('/wallet-recharge-requests/{requestId}/reject', [AdminCustomerController::class, 'rejectRechargeRequest'])->whereNumber('requestId')->name('api.v1.admin.wallet_recharge_requests.reject');

    Route::get('/customer-modification-requests', [AdminCustomerController::class, 'indexModificationRequests'])->name('api.v1.admin.customer_modification_requests.index');
    Route::post('/customer-modification-requests/{requestId}/review', [AdminCustomerController::class, 'reviewModificationRequest'])->whereNumber('requestId')->name('api.v1.admin.customer_modification_requests.review');

    Route::get('/customer-purchases', [AdminCustomerController::class, 'indexCustomerPurchases'])->name('api.v1.admin.customer_purchases.index');

    Route::get('/wallet-funding-registry', [AdminCustomerController::class, 'indexFundingRegistry'])->name('api.v1.admin.wallet_funding_registry.index');
    Route::post('/wallet-funding-registry/{registryId}/reverse', [AdminCustomerController::class, 'reverseWalletFunding'])->whereNumber('registryId')->name('api.v1.admin.wallet_funding_registry.reverse');
    Route::get('/wallet-funding-duplicate-flags', [AdminCustomerController::class, 'indexDuplicateFlags'])->name('api.v1.admin.wallet_funding_duplicate_flags.index');
    Route::post('/wallet-funding-duplicate-flags/{flagId}/resolve', [AdminCustomerController::class, 'resolveDuplicateFlag'])->whereNumber('flagId')->name('api.v1.admin.wallet_funding_duplicate_flags.resolve');
    Route::get('/finance/wallet-funding-reconciliation', [AdminCustomerController::class, 'walletFundingReconciliationReport'])->name('api.v1.admin.finance.wallet_funding_reconciliation');

    Route::get('/finance/accounting-dashboard', [AdminCustomerController::class, 'adminAccountingDashboard'])->name('api.v1.admin.finance.accounting_dashboard');
});

// Network Owner (Partner) Authoritative Financial Dashboard
Route::get('/partner/financial-dashboard', [AdminCustomerController::class, 'partnerFinancialDashboard'])
    ->name('api.v1.partner.financial_dashboard');
