<?php

declare(strict_types=1);

use App\Modules\Routers\Http\Controllers\HotspotCatalogController;
use App\Modules\Routers\Http\Controllers\RouterReviewController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/routers/{routerId}/configuration-review', [RouterReviewController::class, 'show'])->whereNumber('routerId');
Route::post('/admin/routers/{routerId}/configuration-revisions', [RouterReviewController::class, 'capture'])->whereNumber('routerId');
Route::post('/admin/routers/{routerId}/recovery-reviews', [RouterReviewController::class, 'requestReview'])->whereNumber('routerId');
Route::post('/admin/routers/{routerId}/recovery-reviews/{reviewId}', [RouterReviewController::class, 'review'])->whereNumber('routerId')->whereNumber('reviewId');
Route::get('/admin/hotspot/catalog', [HotspotCatalogController::class, 'download'])->middleware('throttle:10,1');
