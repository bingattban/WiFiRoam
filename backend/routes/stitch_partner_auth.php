<?php

declare(strict_types=1);

use App\Modules\Partners\Http\Controllers\PartnerServicesController;
use App\Modules\Partners\Http\Controllers\PartnerSupportController;
use Illuminate\Support\Facades\Route;

Route::get('/partner/profile', [PartnerServicesController::class, 'profile']);
Route::get('/partner/tariffs-and-commissions', [PartnerServicesController::class, 'tariffs']);
Route::get('/partner/support-tickets', [PartnerSupportController::class, 'index']);
Route::post('/partner/support-tickets', [PartnerSupportController::class, 'store'])->middleware('throttle:10,1');
Route::get('/admin/support-tickets', [PartnerSupportController::class, 'adminIndex']);
Route::patch('/admin/support-tickets/{ticketId}', [PartnerSupportController::class, 'review'])->whereNumber('ticketId');
