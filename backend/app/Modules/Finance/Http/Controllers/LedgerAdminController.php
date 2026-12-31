<?php

declare(strict_types=1);

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Finance\Services\IndependentFinancialReconciliationService;
use App\Modules\Finance\Services\JournalCorrectionService;
use App\Modules\Finance\Services\LedgerQueryService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authorized Administrative Ledger Queries & Corrections API (Phase 16.6-16.7).
 * Strictly restricted to finance-authorized administrators (SUPER_ADMIN / FINANCE_ADMIN).
 */
final class LedgerAdminController extends Controller
{
    public function __construct(
        private readonly LedgerQueryService $queries,
        private readonly JournalCorrectionService $corrections,
        private readonly IndependentFinancialReconciliationService $independentReconciliation,
    ) {}

    public function accounts(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $accounts = $this->queries->listAccounts(
            ownerType: $request->query('owner_type') ? (string) $request->query('owner_type') : null,
            ownerId: $request->query('owner_id') !== null ? (int) $request->query('owner_id') : null,
            currencyCode: $request->query('currency_code') ? (string) $request->query('currency_code') : null,
        );

        return ApiResponse::ok(['accounts' => $accounts], 200, $request);
    }

    public function trialBalance(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $report = $this->queries->trialBalance(
            periodCode: $request->query('period_code') ? (string) $request->query('period_code') : null,
            currencyCode: (string) $request->query('currency_code', 'YER'),
        );

        return ApiResponse::ok(['trial_balance' => $report], 200, $request);
    }

    public function independentReconciliation(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'accounting_period_id' => ['nullable', 'integer', 'min:1'],
            'partner_id' => ['nullable', 'integer', 'min:1'],
            'chunk_size' => ['nullable', 'integer', 'min:50', 'max:2000'],
        ]);

        $periodId = isset($validated['accounting_period_id']) ? (int) $validated['accounting_period_id'] : null;
        $partnerId = isset($validated['partner_id']) ? (int) $validated['partner_id'] : null;
        $chunkSize = isset($validated['chunk_size'])
            ? (int) $validated['chunk_size']
            : IndependentFinancialReconciliationService::DEFAULT_CHUNK_SIZE;

        $report = ($periodId !== null || $partnerId !== null)
            ? $this->independentReconciliation->runScopedReconciliation($periodId, $partnerId, $chunkSize)
            : $this->independentReconciliation->runFullReconciliation($chunkSize);

        return ApiResponse::ok([
            'reconciliation' => $report,
        ], 200, $request);
    }

    public function entries(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $entries = $this->queries->listEntries(
            filters: [
                'period_code' => $request->query('period_code'),
                'event_type' => $request->query('event_type'),
                'reference_type' => $request->query('reference_type'),
                'reference_id' => $request->query('reference_id'),
            ],
            limit: (int) $request->query('limit', 50),
        );

        return ApiResponse::ok(['entries' => $entries], 200, $request);
    }

    public function showEntry(Request $request, int $entryId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $entry = $this->queries->showEntry($entryId);
        if ($entry === null) {
            return ApiResponse::error('JOURNAL_ENTRY_NOT_FOUND', 'Journal entry not found.', 404, [], $request);
        }

        return ApiResponse::ok(['entry' => $entry], 200, $request);
    }

    public function reverseEntry(Request $request, int $entryId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:128'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'target_open_period_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $reversalId = $this->corrections->reverseManually(
                originalEntryId: $entryId,
                idempotencyKey: (string) $validated['idempotency_key'],
                reason: (string) $validated['reason'],
                actorUserId: (int) $user->id,
                targetOpenPeriodId: isset($validated['target_open_period_id']) ? (int) $validated['target_open_period_id'] : null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('REVERSAL_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['reversal_entry' => $this->queries->showEntry($reversalId)], 201, $request);
    }

    public function adjustEntry(Request $request, int $entryId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:128'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'target_open_period_id' => ['nullable', 'integer', 'min:1'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer', 'min:1'],
            'lines.*.debit' => ['nullable', 'string'],
            'lines.*.credit' => ['nullable', 'string'],
        ]);

        try {
            $adjustmentId = $this->corrections->adjustManually(
                originalEntryId: $entryId,
                idempotencyKey: (string) $validated['idempotency_key'],
                reason: (string) $validated['reason'],
                adjustmentLines: $validated['lines'],
                actorUserId: (int) $user->id,
                targetOpenPeriodId: isset($validated['target_open_period_id']) ? (int) $validated['target_open_period_id'] : null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('ADJUSTMENT_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['adjustment_entry' => $this->queries->showEntry($adjustmentId)], 201, $request);
    }

    private function denyUnlessFinanceAuthorized(Request $request): ?JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        return null;
    }
}
