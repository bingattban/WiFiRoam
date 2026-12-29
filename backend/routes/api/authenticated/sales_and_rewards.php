<?php

declare(strict_types=1);

use App\Modules\Operations\Http\Controllers\PlatformServicesController;
use App\Modules\Sales\Http\Controllers\SalesController;
use Illuminate\Support\Facades\Route;

// Phase 18 (ADR-010 & ADR-011): Externally Evidenced Agent Sales, Access-Only Cancellation & Rewards Campaigns
// Ordinary customer refund endpoint intentionally removed per ADR-011.
Route::get('/agent/sales/overview', [SalesController::class, 'agentOverview']);
Route::post('/agent/sales/orders', [SalesController::class, 'recordAgentSale']);
Route::get('/admin/sales/report', [SalesController::class, 'adminReport']);
Route::get('/admin/sales/agents', [SalesController::class, 'adminAgents']);
Route::post('/admin/sales/agents', [SalesController::class, 'registerAgent']);
Route::patch('/admin/sales/agents/{agentId}/status', [SalesController::class, 'updateAgentStatus'])
    ->whereNumber('agentId');
Route::post('/admin/sales/agents/{agentId}/commission-rules', [SalesController::class, 'publishCommissionRule'])
    ->whereNumber('agentId');
Route::post('/admin/sales/agents/{agentId}/allocations', [SalesController::class, 'allocateBatch'])
    ->whereNumber('agentId');
Route::post('/admin/sales/vouchers/{voucherId}/cancel', [SalesController::class, 'cancelVoucher'])
    ->whereNumber('voucherId');
Route::post('/admin/rewards/campaigns', [SalesController::class, 'createRewardCampaign']);
Route::post('/admin/rewards/campaigns/{campaignId}/issue', [SalesController::class, 'issueCampaignReward'])
    ->whereNumber('campaignId');

Route::post('/admin/maintenance/audit', [PlatformServicesController::class, 'recordMaintenanceAction']);
