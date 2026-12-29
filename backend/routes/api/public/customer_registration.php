<?php

declare(strict_types=1);

use App\Modules\Customers\Http\Controllers\CustomerAuthController;
use Illuminate\Support\Facades\Route;

// Public customer self-registration (no mandatory email or phone verification required)
Route::post('/auth/customer/register', [CustomerAuthController::class, 'register'])
    ->middleware('throttle:10,1')
    ->name('api.v1.auth.customer.register');
