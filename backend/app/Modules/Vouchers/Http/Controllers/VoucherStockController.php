<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherBatchFundingService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class VoucherStockController extends Controller
{
    public function approve(Request $request, int $batchId, VoucherBatchFundingService $funding): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administration required.', 403, [], $request);
        }
        $input = $request->validate([
            'external_reference' => ['required', 'string', 'max:128'],
            'verified_total_amount' => ['required', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/D'],
            'funds_received_and_not_previously_recorded' => ['required', 'accepted'],
        ]);

        try {
            $approval = $funding->approve($batchId, $input['external_reference'], $input['verified_total_amount'], (int) $user->id);
        } catch (DomainException $e) {
            return ApiResponse::error('STOCK_APPROVAL_REJECTED', $e->getMessage(), 422, [], $request);
        } catch (UniqueConstraintViolationException $e) {
            return ApiResponse::error('DUPLICATE_STOCK_FUNDING', 'The funding reference or batch is already recorded.', 422, [], $request);
        }

        return ApiResponse::ok(['approval' => $approval], 200, $request);
    }

    public function approveForCustomerPurchase(
        Request $request,
        int $batchId,
        CustomerInventoryApprovalService $approval,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administration required.', 403, [], $request);
        }

        $input = $request->validate([
            'available_at_utc' => ['sometimes', 'nullable', 'date'],
        ]);

        $availableAtUtc = isset($input['available_at_utc']) && is_string($input['available_at_utc'])
            ? Carbon::parse($input['available_at_utc'], 'UTC')
            : null;

        try {
            $result = $approval->approveBatchForCustomerPurchase(
                batchId: $batchId,
                actorUserId: (int) $user->id,
                availableAtUtc: $availableAtUtc,
                actorRole: $user->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            $status = str_contains($e->getMessage(), 'NOT_FOUND') ? 404 : 422;

            return ApiResponse::error('CUSTOMER_INVENTORY_APPROVAL_REJECTED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok(['approval' => $result], 200, $request);
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasGlobalTenantAccess()) {
            return ApiResponse::error('FORBIDDEN', 'Global administrative read role required.', 403, [], $request);
        }
        $filters = $request->validate([
            'batch_id' => ['sometimes', 'integer', 'min:1'],
            'state' => ['sometimes', 'in:PENDING_APPROVAL,READY_UNUSED,ACTIVATED_UNUSED,USED,EXPIRED,EXHAUSTED,SUSPENDED,CANCELLED,FUNDING_REVIEW'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $validFunding = VoucherBatchFundingService::validApprovalQuery()->select('approval.batch_id');
        $state = "CASE
            WHEN v.status = 'CANCELLED' THEN 'CANCELLED'
            WHEN v.status = 'EXPIRED' OR v.expires_at_utc <= ? THEN 'EXPIRED'
            WHEN v.status = 'EXHAUSTED' OR (q.total_bytes_granted > 0 AND q.confirmed_bytes_consumed >= q.total_bytes_granted) OR (q.total_seconds_granted > 0 AND q.confirmed_seconds_consumed >= q.total_seconds_granted) THEN 'EXHAUSTED'
            WHEN v.status = 'SUSPENDED' THEN 'SUSPENDED'
            WHEN a.id IS NOT NULL AND approved.batch_id IS NULL THEN 'FUNDING_REVIEW'
            WHEN COALESCE(q.confirmed_bytes_consumed, 0) > 0 OR COALESCE(q.confirmed_seconds_consumed, 0) > 0 THEN 'USED'
            WHEN v.activated_at_utc IS NOT NULL THEN 'ACTIVATED_UNUSED'
            WHEN approved.batch_id IS NOT NULL OR (v.status = 'SOLD' AND (EXISTS (SELECT 1 FROM sales_orders s WHERE s.voucher_id = v.id AND s.journal_entry_id IS NOT NULL) OR EXISTS (SELECT 1 FROM customer_card_purchases ccp WHERE ccp.voucher_id = v.id AND ccp.status = 'COMPLETED' AND ccp.journal_entry_id IS NOT NULL))) THEN 'READY_UNUSED'
            WHEN v.status = 'GENERATED' THEN 'PENDING_APPROVAL'
            ELSE 'FUNDING_REVIEW'
            END";

        $classifications = DB::table('vouchers as v')
            ->leftJoin('voucher_quotas as q', 'q.voucher_id', '=', 'v.id')
            ->leftJoin('voucher_batch_funding_approvals as a', 'a.batch_id', '=', 'v.batch_id')
            ->leftJoinSub($validFunding, 'approved', 'approved.batch_id', '=', 'v.batch_id')
            ->where('v.funding_type', 'COMMERCIAL_PREPAID')
            ->select('v.id', 'v.batch_id', 'v.activated_at_utc', 'v.expires_at_utc', 'q.confirmed_bytes_consumed', 'q.confirmed_seconds_consumed')
            ->selectRaw($state.' AS inventory_state', [now('UTC')]);

        if (isset($filters['batch_id'])) {
            $classifications->where('v.batch_id', $filters['batch_id']);
        }

        $stock = DB::query()->fromSub($classifications, 'stock');
        $counts = (clone $stock)->select('inventory_state')->selectRaw('COUNT(*) AS quantity')
            ->groupBy('inventory_state')->pluck('quantity', 'inventory_state')->map(fn ($quantity): int => (int) $quantity);
        $totals = (clone $stock)->selectRaw('COUNT(*) AS total, SUM(CASE WHEN activated_at_utc IS NOT NULL THEN 1 ELSE 0 END) AS activated, SUM(CASE WHEN confirmed_bytes_consumed > 0 OR confirmed_seconds_consumed > 0 THEN 1 ELSE 0 END) AS used')->first();

        $batchCounts = (clone $stock)->select('batch_id', 'inventory_state')->selectRaw('COUNT(*) AS quantity')
            ->groupBy('batch_id', 'inventory_state');
        $batches = DB::table('voucher_batches as b')
            ->join('package_versions as p', 'p.id', '=', 'b.package_version_id')
            ->leftJoin('voucher_batch_funding_approvals as a', 'a.batch_id', '=', 'b.id')
            ->leftJoinSub(VoucherBatchFundingService::validApprovalQuery()->select('approval.batch_id'), 'approved', 'approved.batch_id', '=', 'b.id')
            ->where('b.funding_type', 'COMMERCIAL_PREPAID');
        if (isset($filters['batch_id'])) {
            $batches->where('b.id', $filters['batch_id']);
        }
        $batchRows = $batches->orderByDesc('b.id')->limit(100)
            ->get(['b.id', 'b.batch_code', 'b.package_version_id', 'b.quantity', 'p.currency_code', 'a.total_amount', 'a.approved_at_utc', 'approved.batch_id as valid_approval']);
        $groupedCounts = DB::query()->fromSub($batchCounts, 'batch_counts')->whereIn('batch_id', $batchRows->pluck('id'))->get()->groupBy('batch_id');
        foreach ($batchRows as $batch) {
            $batch->counts = ($groupedCounts->get($batch->id) ?? collect())->pluck('quantity', 'inventory_state')->map(fn ($quantity): int => (int) $quantity);
        }

        if (isset($filters['state'])) {
            $stock->where('inventory_state', $filters['state']);
        }
        $items = $stock->orderByDesc('id')->paginate(50, ['*'], 'page', $filters['page'] ?? 1);

        return ApiResponse::ok([
            'counts' => $counts,
            'total' => (int) $totals->total,
            'activated' => (int) $totals->activated,
            'used' => (int) $totals->used,
            'batches' => $batchRows,
            'vouchers' => $items->items(),
            'page' => $items->currentPage(),
            'last_page' => $items->lastPage(),
        ], 200, $request);
    }
}
