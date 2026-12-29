<?php

declare(strict_types=1);

use App\Modules\Partners\Http\Controllers\PartnerNetworkController;
use Illuminate\Support\Facades\Route;

// Phase 10: Partner, Network & Router Management
Route::get('/admin/partners', [PartnerNetworkController::class, 'indexPartners']);
Route::post('/admin/partners', [PartnerNetworkController::class, 'storePartner']);
Route::patch('/admin/partners/{partnerId}', [PartnerNetworkController::class, 'updatePartner'])
    ->whereNumber('partnerId');
Route::post('/admin/networks', [PartnerNetworkController::class, 'storeNetwork']);
Route::patch('/admin/networks/{networkId}', [PartnerNetworkController::class, 'updateNetwork'])
    ->whereNumber('networkId');
Route::get('/admin/routers', [PartnerNetworkController::class, 'indexRouters']);
Route::post('/admin/routers', [PartnerNetworkController::class, 'storeRouter']);
Route::patch('/admin/routers/{routerId}', [PartnerNetworkController::class, 'updateRouter'])
    ->whereNumber('routerId');
Route::get('/admin/routers/{routerId}/connector-script', [PartnerNetworkController::class, 'connectorScript'])
    ->whereNumber('routerId');
Route::post('/admin/routers/{routerId}/connector-script', [PartnerNetworkController::class, 'connectorScript'])
    ->whereNumber('routerId');
Route::post('/admin/routers/{routerId}/credentials/rotate', [PartnerNetworkController::class, 'rotateRouterCredentials'])
    ->whereNumber('routerId');
Route::post('/admin/routers/{routerId}/credentials/revoke', [PartnerNetworkController::class, 'revokeRouterCredentials'])
    ->whereNumber('routerId');
Route::post('/admin/routers/{routerId}/heartbeat', [PartnerNetworkController::class, 'recordRouterHeartbeat'])
    ->whereNumber('routerId');
Route::get('/admin/routers/{routerId}/diagnostics', [PartnerNetworkController::class, 'routerDiagnostics'])
    ->whereNumber('routerId');
Route::get('/partner/networks', [PartnerNetworkController::class, 'partnerNetworks']);
Route::get('/partner/networks/{networkId}', [PartnerNetworkController::class, 'partnerNetworkShow'])
    ->whereNumber('networkId');
Route::get('/partner/routers', [PartnerNetworkController::class, 'partnerRouters']);
