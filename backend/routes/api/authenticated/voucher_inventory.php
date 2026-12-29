<?php

declare(strict_types=1);

use App\Modules\Vouchers\Http\Controllers\PackageVoucherController;
use App\Modules\Vouchers\Http\Controllers\VoucherStockController;
use Illuminate\Support\Facades\Route;

// Phase 11: Packages, Versions & Voucher Batches
Route::get('/admin/packages', [PackageVoucherController::class, 'indexPackages']);
Route::post('/admin/packages', [PackageVoucherController::class, 'storePackage']);
Route::post('/admin/packages/{packageId}/versions', [PackageVoucherController::class, 'publishPackageVersion'])
    ->whereNumber('packageId');
Route::patch('/admin/packages/{packageId}', [PackageVoucherController::class, 'updatePackageStatus'])
    ->whereNumber('packageId');
Route::get('/admin/voucher-batches', [PackageVoucherController::class, 'indexVoucherBatches']);
Route::post('/admin/voucher-batches', [PackageVoucherController::class, 'storeVoucherBatch']);
Route::get('/admin/voucher-stock', [VoucherStockController::class, 'index']);
Route::post('/admin/voucher-batches/{batchId}/funding-approval', [VoucherStockController::class, 'approve'])
    ->whereNumber('batchId');
Route::post('/admin/voucher-batches/{batchId}/customer-purchase-approval', [VoucherStockController::class, 'approveForCustomerPurchase'])
    ->whereNumber('batchId');
Route::get('/admin/vouchers', [PackageVoucherController::class, 'indexVouchers']);
Route::patch('/admin/vouchers/{voucherId}/status', [PackageVoucherController::class, 'transitionVoucherStatus'])
    ->whereNumber('voucherId');
