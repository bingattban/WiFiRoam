<?php

declare(strict_types=1);

use App\Modules\Routers\Http\Controllers\HotspotCatalogController;
use Illuminate\Support\Facades\Route;

Route::get('/public/packages', [HotspotCatalogController::class, 'packages'])->middleware('throttle:30,1');
