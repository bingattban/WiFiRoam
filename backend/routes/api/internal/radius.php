<?php

declare(strict_types=1);

use App\Modules\RadiusGateway\Http\Controllers\RadiusGatewayController;
use Illuminate\Support\Facades\Route;

Route::post('/authorize', [RadiusGatewayController::class, 'authorize'])
    ->name('api.internal.radius.authorize');
Route::post('/accounting', [RadiusGatewayController::class, 'accounting'])
    ->name('api.internal.radius.accounting');
Route::post('/disconnect-result', [RadiusGatewayController::class, 'disconnectResult'])
    ->name('api.internal.radius.disconnect_result');
