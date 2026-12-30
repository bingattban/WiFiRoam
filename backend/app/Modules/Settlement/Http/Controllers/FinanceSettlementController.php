<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Services\MoneyCalculatorService;
use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Settlement\Services\CrossMonthAttributionService;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\Settlement\Services\PartnerStatementProjectionService;
use App\Modules\Settlement\Services\SettlementEngineService;
use App\Modules\Settlement\Services\StatementArchiveManagerService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class FinanceSettlementController extends Controller
{
    public function __construct(
        private readonly MonthlySettlementService $settlement,
        private readonly PartnerStatementProjectionService $projection,
        private readonly AccountingPeriodService $periods,
        private readonly SettlementEngineService $engine,
        private readonly StatementArchiveManagerService $archiveManager,
        private readonly CrossMonthAttributionService $crossMonth,
        private readonly MoneyCalculatorService $money,
    ) {}

    public function adminPeriods(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        $status = $request->query('status');

        return ApiResponse::ok([
            'periods' => $this->periods->listPeriods(is_string($status) && $status !== '' ? $status : null),
        ], 200, $request);
    }

    public function openPeriod(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'period_code' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'timezone' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            if (! empty($validated['period_code'])) {
                $period = $this->periods->resolveOrCreateByCode(
                    periodCode: (string) $validated['period_code'],
                    timezone: $validated['timezone'] ?? null,
                );

                return ApiResponse::ok(['period' => $period], 200, $request);
            }

            $result = $this->periods->openCurrentPeriod(timezone: $validated['timezone'] ?? null);

            return ApiResponse::ok($result, 200, $request);
        } catch (DomainException $e) {
            return ApiResponse::error('INVALID_PERIOD', $e->getMessage(), 422, [], $request);
        }
    }

    public function partnerStatements(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canReadPartnerFinancials()) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Finance or authorized partner scope required.', 403, [], $request);
        }

        $requestedPartnerId = $request->query('partner_id');
        $lifecycleStatus = $request->query('lifecycle_status');
        $periodCode = $request->query('period_code');

        $query = DB::table('monthly_statements AS s')
            ->join('accounting_periods AS ap', 'ap.id', '=', 's.accounting_period_id')
            ->select(['s.*', 'ap.period_code', 'ap.timezone AS period_timezone'])
            ->orderByDesc('s.id');

        if (! $user->hasGlobalTenantAccess()) {
            $partnerIds = $user->authorizedPartnerIds();
            if ($partnerIds === []) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'No partner scope assigned.', 403, [], $request);
            }
            if (is_numeric($requestedPartnerId) && ! in_array((int) $requestedPartnerId, $partnerIds, true)) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-partner statement access denied.', 403, [], $request);
            }
            $query->whereIn('s.partner_id', is_numeric($requestedPartnerId) ? [(int) $requestedPartnerId] : $partnerIds);
        } elseif (is_numeric($requestedPartnerId)) {
            $query->where('s.partner_id', (int) $requestedPartnerId);
        }

        if (is_string($lifecycleStatus) && $lifecycleStatus !== '') {
            $query->where('s.lifecycle_status', strtoupper($lifecycleStatus));
        }

        if (is_string($periodCode) && $periodCode !== '') {
            $query->where('ap.period_code', $periodCode);
        }

        $statements = $query->get()->map(function (object $statement): array {
            $outstanding = $this->projection->calculateOutstandingBalance(
                $statement->net_payable_amount,
                $statement->paid_amount,
            );

            return array_merge((array) $statement, [
                'outstanding_balance' => $outstanding,
            ]);
        })->all();

        return ApiResponse::ok(['statements' => $statements], 200, $request);
    }

    public function partnerStatementShow(Request $request, int $statementId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canReadPartnerFinancials()) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Finance or authorized partner scope required.', 403, [], $request);
        }

        if (! $user->hasGlobalTenantAccess()) {
            $owner = DB::table('monthly_statements')->where('id', $statementId)->value('partner_id');
            if ($owner === null) {
                return ApiResponse::error('STATEMENT_NOT_FOUND', 'Monthly statement not found.', 404, [], $request);
            }
            if (! in_array((int) $owner, $user->authorizedPartnerIds(), true)) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-partner statement access denied.', 403, [], $request);
            }
        }

        try {
            $detail = $this->projection->getStatementDetail($statementId);
        } catch (DomainException $e) {
            return ApiResponse::error('STATEMENT_NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        $statementPartnerId = (int) $detail['statement']->partner_id;
        if (! $user->hasGlobalTenantAccess() && ! in_array($statementPartnerId, $user->authorizedPartnerIds(), true)) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-partner statement access denied.', 403, [], $request);
        }

        return ApiResponse::ok($detail, 200, $request);
    }

    public function partnerStatementPayments(Request $request, int $statementId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canReadPartnerFinancials()) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Finance or authorized partner scope required.', 403, [], $request);
        }

        $statement = DB::table('monthly_statements')->where('id', $statementId)->first();
        if (! $statement) {
            return ApiResponse::error('STATEMENT_NOT_FOUND', 'Monthly statement not found.', 404, [], $request);
        }

        if (! $user->hasGlobalTenantAccess() && ! in_array((int) $statement->partner_id, $user->authorizedPartnerIds(), true)) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-partner payment history access denied.', 403, [], $request);
        }

        $payments = DB::table('settlement_payments')
            ->where('monthly_statement_id', $statementId)
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return ApiResponse::ok([
            'statement_id' => $statementId,
            'payment_status' => (string) $statement->payment_status,
            'paid_amount' => (string) $statement->paid_amount,
            'net_payable_amount' => (string) $statement->net_payable_amount,
            'payments' => $payments,
        ], 200, $request);
    }

    public function transition(Request $request, int $statementId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'target_status' => ['required', 'in:UNDER_REVIEW,RECONCILED,ARCHIVED'],
        ]);

        try {
            $updated = $this->settlement->transitionLifecycle(
                statementId: $statementId,
                targetStatus: $validated['target_status'],
                actorUserId: (int) $user->id,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('INVALID_TRANSITION', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['statement' => $updated], 200, $request);
    }

    public function statementPayable(Request $request, int $statementId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        try {
            $summary = $this->engine->calculatePayableSummary($statementId);
        } catch (DomainException $e) {
            return ApiResponse::error('STATEMENT_NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok(['payable' => $summary], 200, $request);
    }

    public function recordPayment(Request $request, int $statementId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canExecuteSettlementPayments()) {
            return ApiResponse::error('FORBIDDEN', 'General Manager role required to execute settlement payments.', 403, [], $request);
        }

        $validated = $request->validate([
            'amount' => ['required', 'regex:/^\d+(\.\d{1,4})?$/', 'gt:0'],
            'payment_reference' => ['required', 'string', 'max:128'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'payment_source' => ['nullable', 'string', 'max:64'],
            'approval_notes' => ['nullable', 'string', 'max:1000'],
            'paid_at_utc' => ['nullable', 'date'],
            'allow_open_period_allocation' => ['nullable', 'boolean'],
            'expected_snapshot_hash' => ['nullable', 'string', 'size:64'],
            'initial_status' => ['nullable', 'in:PENDING,EXECUTED,MATCHED,FAILED'],
            'evidence_reference' => ['nullable', 'string', 'max:191'],
            'failure_reason' => ['nullable', 'string', 'max:500'],
            'network_allocations' => ['required', 'array', 'min:1', 'max:1000'],
            'network_allocations.*.network_id' => ['required', 'integer', 'min:1', 'distinct'],
            'network_allocations.*.amount' => ['required', 'regex:/^\d{1,14}(\.\d{1,4})?$/D', 'gt:0'],
        ]);

        try {
            $paymentId = $this->engine->allocateApprovedPayment(
                statementId: $statementId,
                amount: $this->money->roundDecimal((string) $validated['amount'], MoneyAmount::SCALE),
                paymentReference: (string) $validated['payment_reference'],
                idempotencyKey: (string) $validated['idempotency_key'],
                actorUserId: (int) $user->id,
                paymentSource: (string) ($validated['payment_source'] ?? 'BANK_TRANSFER'),
                approvedByUserId: (int) $user->id,
                approvalNotes: isset($validated['approval_notes']) ? (string) $validated['approval_notes'] : null,
                paidAtUtc: ! empty($validated['paid_at_utc']) ? Carbon::parse((string) $validated['paid_at_utc'], 'UTC') : null,
                allowOpenPeriodAllocation: (bool) ($validated['allow_open_period_allocation'] ?? false),
                expectedSnapshotHash: isset($validated['expected_snapshot_hash']) ? (string) $validated['expected_snapshot_hash'] : null,
                networkAllocations: array_map(static fn (array $row): array => [
                    'network_id' => (int) $row['network_id'],
                    'amount' => (string) $row['amount'],
                ], $validated['network_allocations']),
                initialStatus: (string) ($validated['initial_status'] ?? SettlementEngineService::PAYMENT_STATUS_EXECUTED),
                evidenceReference: isset($validated['evidence_reference']) ? (string) $validated['evidence_reference'] : null,
                failureReason: isset($validated['failure_reason']) ? (string) $validated['failure_reason'] : null,
            );
            $payable = $this->engine->calculatePayableSummary($statementId);
        } catch (DomainException $e) {
            return ApiResponse::error('SETTLEMENT_PAYMENT_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok([
            'payment_id' => $paymentId,
            'payable' => $payable,
        ], 201, $request);
    }

    public function transitionPaymentStatus(Request $request, int $paymentId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canExecuteSettlementPayments()) {
            return ApiResponse::error('FORBIDDEN', 'General Manager role required to transition settlement payments.', 403, [], $request);
        }

        $validated = $request->validate([
            'target_status' => ['required', 'in:PENDING,EXECUTED,MATCHED,FAILED,CANCELLED,REVERSED'],
            'reason' => ['nullable', 'string', 'max:500'],
            'evidence_reference' => ['nullable', 'string', 'max:191'],
        ]);

        try {
            $result = $this->engine->transitionPaymentStatus(
                paymentId: $paymentId,
                targetStatus: (string) $validated['target_status'],
                actorUserId: (int) $user->id,
                reason: isset($validated['reason']) ? (string) $validated['reason'] : null,
                evidenceReference: isset($validated['evidence_reference']) ? (string) $validated['evidence_reference'] : null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('SETTLEMENT_PAYMENT_TRANSITION_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function postAdjustment(Request $request, int $statementId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        $validated = $request->validate([
            'target_open_period_id' => ['required', 'integer'],
            'delta_amount' => ['required', 'regex:/^-?\d{1,14}(\.\d{1,4})?$/D'],
            'reason_code' => ['required', 'string', 'max:64'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'source_event_type' => ['nullable', 'string', 'max:64'],
            'source_event_id' => ['nullable', 'string', 'max:128'],
            'explanation_text' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $adjustmentId = $this->settlement->postLateAdjustment(
                originStatementId: $statementId,
                targetOpenPeriodId: (int) $validated['target_open_period_id'],
                deltaAmount: $this->money->roundDecimal((string) $validated['delta_amount'], MoneyAmount::SCALE),
                reasonCode: (string) $validated['reason_code'],
                actorUserId: (int) $user->id,
                idempotencyKey: (string) $validated['idempotency_key'],
                sourceEventType: (string) ($validated['source_event_type'] ?? 'FINANCIAL_DISCREPANCY'),
                sourceEventId: isset($validated['source_event_id']) ? (string) $validated['source_event_id'] : null,
                explanationText: isset($validated['explanation_text']) ? (string) $validated['explanation_text'] : null,
            );
        } catch (DomainException $e) {
            $conflict = str_starts_with($e->getMessage(), 'ADJUSTMENT_IDEMPOTENCY_CONFLICT:');

            return ApiResponse::error($conflict ? 'ADJUSTMENT_IDEMPOTENCY_CONFLICT' : 'ADJUSTMENT_REJECTED', $e->getMessage(), $conflict ? 409 : 422, [], $request);
        }

        $adjustment = DB::table('statement_adjustments')->where('id', $adjustmentId)->first();

        return ApiResponse::ok(['adjustment' => $adjustment], 201, $request);
    }

    public function statementAdjustments(Request $request, int $statementId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        try {
            $data = $this->settlement->listAdjustmentsForStatement($statementId);
        } catch (DomainException $e) {
            return ApiResponse::error('STATEMENT_NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok($data, 200, $request);
    }

    public function sessionCrossMonthAttribution(Request $request, int $sessionId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        try {
            $analysis = $this->crossMonth->analyzeSessionCrossMonthAttribution($sessionId);
        } catch (DomainException $e) {
            return ApiResponse::error('SESSION_NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok(['attribution' => $analysis], 200, $request);
    }

    public function adminArchives(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        $partnerId = $request->query('partner_id');
        $periodCode = $request->query('period_code');

        $partnerIds = is_numeric($partnerId) ? [(int) $partnerId] : null;

        return ApiResponse::ok([
            'archives' => $this->archiveManager->listArchives(
                partnerIds: $partnerIds,
                periodCode: is_string($periodCode) && $periodCode !== '' ? $periodCode : null,
            ),
        ], 200, $request);
    }

    public function adminArchiveShow(Request $request, int $archiveId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        try {
            $detail = $this->archiveManager->getArchive($archiveId);
        } catch (DomainException $e) {
            return ApiResponse::error('ARCHIVE_NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok($detail, 200, $request);
    }

    public function verifyArchive(Request $request, int $archiveId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        try {
            $verification = $this->archiveManager->verifyArchiveIntegrity($archiveId);
        } catch (DomainException $e) {
            return ApiResponse::error('ARCHIVE_NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok(['verification' => $verification], 200, $request);
    }

    public function partnerArchives(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canReadPartnerFinancials()) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Finance or authorized partner scope required.', 403, [], $request);
        }

        $periodCode = $request->query('period_code');

        $partnerIds = null;
        if (! $user->hasGlobalTenantAccess()) {
            $partnerIds = $user->authorizedPartnerIds();
            if ($partnerIds === []) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'No partner scope assigned.', 403, [], $request);
            }
        }

        return ApiResponse::ok([
            'archives' => $this->archiveManager->listArchives(
                partnerIds: $partnerIds,
                periodCode: is_string($periodCode) && $periodCode !== '' ? $periodCode : null,
            ),
        ], 200, $request);
    }

    public function partnerArchiveShow(Request $request, int $archiveId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canReadPartnerFinancials()) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Finance or authorized partner scope required.', 403, [], $request);
        }

        if (! $user->hasGlobalTenantAccess()) {
            $owner = DB::table('statement_archives AS a')
                ->join('monthly_statements AS s', 's.id', '=', 'a.monthly_statement_id')
                ->where('a.id', $archiveId)
                ->value('s.partner_id');
            if ($owner === null) {
                return ApiResponse::error('ARCHIVE_NOT_FOUND', 'Statement archive not found.', 404, [], $request);
            }
            if (! in_array((int) $owner, $user->authorizedPartnerIds(), true)) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-partner archive access denied.', 403, [], $request);
            }
        }

        try {
            $detail = $this->archiveManager->getArchive($archiveId);
        } catch (DomainException $e) {
            return ApiResponse::error('ARCHIVE_NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        $partnerId = (int) $detail['archive']['partner_id'];
        if (! $user->hasGlobalTenantAccess() && ! in_array($partnerId, $user->authorizedPartnerIds(), true)) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-partner archive access denied.', 403, [], $request);
        }

        return ApiResponse::ok($detail, 200, $request);
    }
}
