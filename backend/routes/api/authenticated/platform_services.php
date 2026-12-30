<?php

declare(strict_types=1);

use App\Modules\Exports\Http\Controllers\ExportsPrintController;
use App\Modules\Operations\Http\Controllers\DiscoveryAndAsyncExportsController;
use App\Modules\Operations\Http\Controllers\NotificationsReportsController;
use App\Modules\Operations\Http\Controllers\PlatformServicesController;
use Illuminate\Support\Facades\Route;

// Phase 22: Optional Customer Voucher Binding, Notifications, Exports & Maintenance Audit
Route::get('/customer/vouchers', [PlatformServicesController::class, 'listBoundVouchers']);
Route::post('/customer/vouchers/bind', [PlatformServicesController::class, 'bindVoucher'])->middleware('throttle:10,1,customer-voucher-bind');
Route::get('/notifications', [PlatformServicesController::class, 'listNotifications']);
Route::post('/notifications/{notificationId}/read', [PlatformServicesController::class, 'markNotificationRead'])
    ->whereNumber('notificationId');
Route::get('/notifications/rules', [NotificationsReportsController::class, 'listAlertRules']);
Route::put('/notifications/rules', [NotificationsReportsController::class, 'upsertAlertRule']);
Route::post('/admin/notifications/dispatch', [NotificationsReportsController::class, 'adminDispatchNotification']);
Route::post('/admin/notifications/{notificationId}/retry', [NotificationsReportsController::class, 'adminRetryNotification'])
    ->whereNumber('notificationId');
Route::post('/admin/notifications/evaluate-alerts', [NotificationsReportsController::class, 'adminEvaluateVoucherAlerts']);
Route::get('/reports/{reportType}', [NotificationsReportsController::class, 'showReport']);
Route::post('/exports/statements', [PlatformServicesController::class, 'exportStatements']);
Route::post('/exports/reports/{reportType}', [ExportsPrintController::class, 'exportReport']);
Route::post('/exports/reports/{reportType}/async', [DiscoveryAndAsyncExportsController::class, 'enqueueAsyncReport']);
Route::get('/exports/jobs/{jobUuid}', [DiscoveryAndAsyncExportsController::class, 'showExportJobStatus']);
Route::get('/operations/anomalies', [DiscoveryAndAsyncExportsController::class, 'anomalyVisibility']);
Route::get('/exports/jobs/{jobUuid}/download', [ExportsPrintController::class, 'downloadExport']);
Route::post('/exports/jobs/{jobUuid}/download-ticket', [DiscoveryAndAsyncExportsController::class, 'issueExportDownloadTicket'])
    ->whereUuid('jobUuid')->middleware('throttle:10,1,export-download-ticket');
Route::post('/vouchers/print', [ExportsPrintController::class, 'printVouchers']);
