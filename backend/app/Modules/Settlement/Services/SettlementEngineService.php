<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wi-Fi Roam Settlement Engine (Phase 19.4 & 19.5 / A33, A37 + Stage 10).
 *
 * - Tracks 3-state statement payment status (UNPAID / PARTIAL / PAID) independently of statement archival lifecycle.
 * - Separates individual settlement payment states: PENDING, EXECUTED, MATCHED, FAILED, CANCELLED, REVERSED.
 * - Counts ONLY EXECUTED and MATCHED payments toward settled balances and network allocations.
 * - Calculates exact balances payable excluding both active payout holds and unresolved anomaly holds,
 *   deduplicating overlapping holds per entitlement and detecting stale statement totals.
 * - Under transaction locks, re-validates live confirmed entitlements, active anomaly holds, payout holds,
 *   adjustments, and prior settled payments before allocating any payout (rejecting stale statements fail-closed).
 * - Preserves immutable reversing double-entry journal entries and audit trails when payments are reversed.
 */
final class SettlementEngineService
{
    public const EXECUTION_MODE_RECORD_ONLY = 'RECORD_ONLY_NO_AUTO_TRANSFER';

    public const PAYMENT_STATUS_PENDING = 'PENDING';

    public const PAYMENT_STATUS_EXECUTED = 'EXECUTED';

    public const PAYMENT_STATUS_MATCHED = 'MATCHED';

    public const PAYMENT_STATUS_FAILED = 'FAILED';

    public const PAYMENT_STATUS_CANCELLED = 'CANCELLED';

    public const PAYMENT_STATUS_REVERSED = 'REVERSED';

    /** @var list<string> */
    public const SETTLED_PAYMENT_STATUSES = [
        self::PAYMENT_STATUS_EXECUTED,
        self::PAYMENT_STATUS_MATCHED,
    ];

    /** @var list<string> */
    public const ALLOWED_PAYMENT_STATUSES = [
        self::PAYMENT_STATUS_PENDING,
        self::PAYMENT_STATUS_EXECUTED,
        self::PAYMENT_STATUS_MATCHED,
        self::PAYMENT_STATUS_FAILED,
        self::PAYMENT_STATUS_CANCELLED,
        self::PAYMENT_STATUS_REVERSED,
    ];

    /** @var list<string> */
    public const ALLOWED_INITIAL_PAYMENT_STATUSES = [
        self::PAYMENT_STATUS_PENDING,
        self::PAYMENT_STATUS_EXECUTED,
        self::PAYMENT_STATUS_MATCHED,
        self::PAYMENT_STATUS_FAILED,
    ];

    /** @var list<string> */
    public const ALLOWED_PAYMENT_SOURCES = [
        'BANK_TRANSFER',
        'CASH',
        'EXCHANGE_OFFICE',
        'MANUAL_SETTLEMENT',
        'APPROVED_OFFSET',
    ];

    public function __construct(
        private readonly DoubleEntryLedgerService $ledger,
        private readonly AuditLogger $audit,
        private readonly NetworkPaymentAllocationService $networkAllocations,
    ) {}

    /**
     * Derive payment status deterministically from payable balance and allocated payments (19.4).
     */
    public function derivePaymentStatus(string $netPayableAmount, string $allocatedPaidAmount): string
    {
        $payable = bcadd($netPayableAmount, '0', 4);
        $paid = bcadd($allocatedPaidAmount, '0', 4);

        if (bccomp($paid, '0.0000', 4) <= 0) {
            return 'UNPAID';
        }

        if (bccomp($payable, '0.0000', 4) > 0 && bccomp($paid, $payable, 4) >= 0) {
            return 'PAID';
        }

        return 'PARTIAL';
    }

    /**
     * Calculate authoritative payable summary for a partner statement, explicitly excluding
     * active payout holds and unresolved anomaly holds (deduplicated per entitlement),
     * counting only EXECUTED/MATCHED payments as settled, and surfacing live entitlement drift.
     *
     * @return array<string, mixed>
     */
    public function calculatePayableSummary(int $statementId): array
    {
        $statement = DB::table('monthly_statements')->where('id', $statementId)->first();
        if (! $statement) {
            throw new DomainException('Monthly statement not found.');
        }

        $activePayoutHolds = DB::table('payout_holds')
            ->where('monthly_statement_id', $statementId)
            ->where('status', 'ACTIVE')
            ->get();

        $payoutHoldsAmount = '0.0000';
        foreach ($activePayoutHolds as $hold) {
            $payoutHoldsAmount = bcadd($payoutHoldsAmount, (string) $hold->held_amount, 4);
        }

        $activeAnomalyHolds = DB::table('billing_anomaly_holds AS h')
            ->join('partner_entitlements AS pe', 'pe.id', '=', 'h.partner_entitlement_id')
            ->where('h.partner_id', $statement->partner_id)
            ->where('pe.accounting_period_id', $statement->accounting_period_id)
            ->where('h.currency_code', $statement->currency_code)
            ->where('h.status', 'ACTIVE_HOLD')
            ->select(['h.id', 'h.partner_entitlement_id', 'pe.net_partner_amount', 'h.held_net_partner_amount', 'h.reason_code'])
            ->orderBy('h.id')
            ->get();

        // Deduplicate anomaly hold amount per partner_entitlement_id so overlapping holds never double-count
        $anomalyHoldsAmount = '0.0000';
        $seenHeldEntitlementIds = [];
        foreach ($activeAnomalyHolds as $anomalyHold) {
            $entId = (int) $anomalyHold->partner_entitlement_id;
            if (! isset($seenHeldEntitlementIds[$entId])) {
                $seenHeldEntitlementIds[$entId] = true;
                $anomalyHoldsAmount = bcadd($anomalyHoldsAmount, (string) $anomalyHold->net_partner_amount, 4);
            }
        }

        $liveConfirmedRow = DB::table('partner_entitlements')
            ->where('partner_id', $statement->partner_id)
            ->where('accounting_period_id', $statement->accounting_period_id)
            ->where('currency_code', $statement->currency_code)
            ->where('status', 'CONFIRMED')
            ->when(
                $seenHeldEntitlementIds !== [],
                static fn ($q) => $q->whereNotIn('id', array_keys($seenHeldEntitlementIds))
            )
            ->selectRaw('COALESCE(SUM(net_partner_amount), 0) AS live_confirmed')
            ->first();
        $liveConfirmedGross = bcadd((string) ($liveConfirmedRow->live_confirmed ?? '0.0000'), '0', 4);

        $allocatedPaidAmount = '0.0000';
        $payments = DB::table('settlement_payments')
            ->where('monthly_statement_id', $statementId)
            ->orderBy('id')
            ->get();

        $statusBreakdown = $this->emptyPaymentStatusBreakdown();
        $settledPaymentsCount = 0;

        foreach ($payments as $payment) {
            $pStatus = strtoupper((string) ($payment->payment_status ?? self::PAYMENT_STATUS_EXECUTED));
            $amt = bcadd((string) $payment->amount, '0', 4);
            $key = strtolower($pStatus);
            if (isset($statusBreakdown[$key])) {
                $statusBreakdown[$key]['count']++;
                $statusBreakdown[$key]['amount'] = bcadd($statusBreakdown[$key]['amount'], $amt, 4);
            }
            if (in_array($pStatus, self::SETTLED_PAYMENT_STATUSES, true)) {
                $allocatedPaidAmount = bcadd($allocatedPaidAmount, $amt, 4);
                $settledPaymentsCount++;
            }
        }

        $confirmedGross = bcadd((string) $statement->gross_entitlement_amount, '0', 4);
        $statementIsStale = bccomp($liveConfirmedGross, $confirmedGross, 4) !== 0;
        $effectiveGross = bccomp($liveConfirmedGross, $confirmedGross, 4) < 0 ? $liveConfirmedGross : $confirmedGross;

        $adjustments = bcadd((string) $statement->adjustments_amount, '0', 4);
        $netPayable = bcsub(bcadd($effectiveGross, $adjustments, 4), $payoutHoldsAmount, 4);
        if (bccomp($netPayable, '0.0000', 4) < 0) {
            $netPayable = '0.0000';
        }

        $remaining = bcsub($netPayable, $allocatedPaidAmount, 4);
        if (bccomp($remaining, '0.0000', 4) < 0) {
            $remaining = '0.0000';
        }

        $derivedPaymentStatus = $this->derivePaymentStatus($netPayable, $allocatedPaidAmount);
        $totalHeld = bcadd($payoutHoldsAmount, $anomalyHoldsAmount, 4);

        return [
            'statement_id' => (int) $statement->id,
            'partner_id' => (int) $statement->partner_id,
            'accounting_period_id' => (int) $statement->accounting_period_id,
            'lifecycle_status' => (string) $statement->lifecycle_status,
            'reconciled_snapshot_hash' => $statement->reconciled_snapshot_hash ?? null,
            'currency_code' => (string) $statement->currency_code,
            'confirmed_entitlement_amount' => $confirmedGross,
            'live_confirmed_entitlement_amount' => $liveConfirmedGross,
            'statement_is_stale' => $statementIsStale,
            'adjustments_amount' => $adjustments,
            'payout_holds_amount' => $payoutHoldsAmount,
            'anomaly_holds_amount' => $anomalyHoldsAmount,
            'total_held_amount' => $totalHeld,
            'net_payable_amount' => $netPayable,
            'allocated_paid_amount' => $allocatedPaidAmount,
            'remaining_payable_balance' => $remaining,
            'derived_payment_status' => $derivedPaymentStatus,
            'stored_payment_status' => (string) $statement->payment_status,
            'active_payout_holds_count' => $activePayoutHolds->count(),
            'unresolved_anomaly_holds_count' => $activeAnomalyHolds->count(),
            'unresolved_anomaly_entitlements_count' => count($seenHeldEntitlementIds),
            'payments_count' => $payments->count(),
            'settled_payments_count' => $settledPaymentsCount,
            'payment_status_breakdown' => $statusBreakdown,
            'execution_mode' => self::EXECUTION_MODE_RECORD_ONLY,
            ...$this->networkAllocations->project($statement),
        ];
    }

    /**
     * Record and allocate an approved full or partial settlement payment without duplicating postings,
     * exceeding live authoritative payable balance, paying held amounts, relying on stale statement totals,
     * or triggering automated external transfers (19.4, 19.5 + Stage 10).
     *
     * @param  array<int, array{network_id: int, amount: string}>  $networkAllocations
     */
    public function allocateApprovedPayment(
        int $statementId,
        string $amount,
        string $paymentReference,
        string $idempotencyKey,
        int $actorUserId,
        string $paymentSource = 'BANK_TRANSFER',
        ?int $approvedByUserId = null,
        ?string $approvalNotes = null,
        ?Carbon $paidAtUtc = null,
        bool $allowOpenPeriodAllocation = false,
        ?string $expectedSnapshotHash = null,
        array $networkAllocations = [],
        string $initialStatus = self::PAYMENT_STATUS_EXECUTED,
        ?string $evidenceReference = null,
        ?string $failureReason = null,
    ): int {
        $normalizedSource = strtoupper(trim($paymentSource));
        if (! in_array($normalizedSource, self::ALLOWED_PAYMENT_SOURCES, true)) {
            throw new DomainException("Unsupported payment_source: {$paymentSource}.");
        }

        $normalizedStatus = strtoupper(trim($initialStatus));
        if (! in_array($normalizedStatus, self::ALLOWED_INITIAL_PAYMENT_STATUSES, true)) {
            throw new DomainException("Unsupported initial payment_status: {$initialStatus}.");
        }

        $trimmedEvidence = $evidenceReference !== null ? trim($evidenceReference) : null;
        if ($normalizedStatus === self::PAYMENT_STATUS_MATCHED && ($trimmedEvidence === null || $trimmedEvidence === '')) {
            throw new DomainException('SETTLEMENT_EVIDENCE_REQUIRED: Matched settlement payments require an evidence_reference.');
        }

        $trimmedFailure = $failureReason !== null ? trim($failureReason) : null;
        if ($normalizedStatus === self::PAYMENT_STATUS_FAILED && ($trimmedFailure === null || $trimmedFailure === '')) {
            throw new DomainException('FAILURE_REASON_REQUIRED: Failed settlement payments require a failure_reason.');
        }

        $trimmedRef = trim($paymentReference);
        if ($trimmedRef === '') {
            throw new DomainException('Settlement payment_reference is required.');
        }

        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '' || mb_strlen($trimmedKey) > 128) {
            throw new DomainException('Settlement idempotency_key (max 128 chars) is required.');
        }

        $normalizedAllocations = $this->networkAllocations->normalize($networkAllocations, $amount);

        try {
            return DB::transaction(function () use (
                $statementId,
                $amount,
                $trimmedRef,
                $trimmedKey,
                $actorUserId,
                $normalizedSource,
                $approvedByUserId,
                $approvalNotes,
                $paidAtUtc,
                $allowOpenPeriodAllocation,
                $expectedSnapshotHash,
                $normalizedAllocations,
                $normalizedStatus,
                $trimmedEvidence,
                $trimmedFailure,
            ): int {
                $existing = DB::table('settlement_payments')
                    ->where('idempotency_key', $trimmedKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    $this->assertPaymentReplayMatches($existing, $statementId, $amount, $trimmedRef, $normalizedSource, $normalizedAllocations);

                    return (int) $existing->id;
                }

                // Canonical lock order: monthly_statements -> partner_entitlements -> billing_anomaly_holds -> payout_holds -> settlement_payments
                $statement = DB::table('monthly_statements')->where('id', $statementId)->lockForUpdate()->first();
                if (! $statement) {
                    throw new DomainException('Monthly statement not found.');
                }

                if ($expectedSnapshotHash !== null && trim($expectedSnapshotHash) !== '') {
                    $storedHash = (string) ($statement->reconciled_snapshot_hash ?? '');
                    if ($storedHash === '' || ! hash_equals($storedHash, trim($expectedSnapshotHash))) {
                        throw new DomainException('STALE_STATEMENT_VERSION: Statement snapshot hash does not match expected version.');
                    }
                }

                $duplicateRef = DB::table('settlement_payments')
                    ->where('partner_id', $statement->partner_id)
                    ->where('payment_reference', $trimmedRef)
                    ->first();
                if ($duplicateRef) {
                    throw new DomainException("DUPLICATE_PAYMENT_REFERENCE: Payment reference '{$trimmedRef}' has already been recorded for this partner.");
                }

                $lifecycle = (string) $statement->lifecycle_status;
                if (! in_array($lifecycle, ['RECONCILED', 'ARCHIVED'], true)) {
                    if (! $allowOpenPeriodAllocation || $approvedByUserId === null) {
                        throw new DomainException('Payments on OPEN or UNDER_REVIEW statements require explicit financial approval allocation (allow_open_period_allocation with approver).');
                    }
                }

                $payAmount = bcadd($amount, '0', 4);
                if (bccomp($payAmount, '0.0000', 4) <= 0) {
                    throw new DomainException('Payment amount must be strictly positive.');
                }

                [$payableCeiling, $recordedPaid] = $this->lockAndValidateStatementCeiling($statement, $lifecycle);

                if ($normalizedStatus !== self::PAYMENT_STATUS_FAILED) {
                    $newPaid = bcadd($recordedPaid, $payAmount, 4);
                    if (bccomp($newPaid, $payableCeiling, 4) > 0) {
                        throw new DomainException(
                            "EXCESS_OR_HELD_PAYMENT: Payment ({$payAmount}) brings allocated total ({$newPaid}) above payable balance ({$payableCeiling}) after excluding held amounts."
                        );
                    }
                    $this->networkAllocations->assertAllocatable($statement, $normalizedAllocations);
                }

                $currency = (string) $statement->currency_code;
                $effectivePaidAt = ($paidAtUtc ? $paidAtUtc->copy() : Carbon::now('UTC'))->setTimezone('UTC');
                $nowUtc = Carbon::now('UTC');

                $isSettled = in_array($normalizedStatus, self::SETTLED_PAYMENT_STATUSES, true);
                $journalEntryId = null;

                if ($isSettled) {
                    $journalEntryId = $this->postSettlementCashJournal(
                        partnerId: (int) $statement->partner_id,
                        statementId: $statementId,
                        currency: $currency,
                        payAmount: $payAmount,
                        idempotencyKey: $this->journalKey('payout:', $trimmedKey),
                        normalizedSource: $normalizedSource,
                        trimmedRef: $trimmedRef,
                        actorUserId: $actorUserId,
                        effectivePaidAt: $effectivePaidAt,
                    );
                }

                $paymentId = DB::table('settlement_payments')->insertGetId([
                    'idempotency_key' => $trimmedKey,
                    'partner_id' => (int) $statement->partner_id,
                    'monthly_statement_id' => $statementId,
                    'payment_source' => $normalizedSource,
                    'payment_reference' => $trimmedRef,
                    'amount' => $payAmount,
                    'currency_code' => $currency,
                    'payment_status' => $normalizedStatus,
                    'journal_entry_id' => $journalEntryId,
                    'paid_at_utc' => $effectivePaidAt->format('Y-m-d H:i:s.u'),
                    'recorded_by_user_id' => $actorUserId,
                    'approved_by_user_id' => $approvedByUserId ?? $actorUserId,
                    'approval_notes' => $approvalNotes !== null ? trim($approvalNotes) : null,
                    'evidence_reference' => $trimmedEvidence,
                    'matched_at_utc' => $normalizedStatus === self::PAYMENT_STATUS_MATCHED ? $nowUtc->format('Y-m-d H:i:s.u') : null,
                    'matched_by_user_id' => $normalizedStatus === self::PAYMENT_STATUS_MATCHED ? $actorUserId : null,
                    'failure_or_cancel_reason' => $normalizedStatus === self::PAYMENT_STATUS_FAILED ? $trimmedFailure : null,
                    'execution_mode' => self::EXECUTION_MODE_RECORD_ONLY,
                    'created_at' => $nowUtc,
                    'updated_at' => $nowUtc,
                ]);

                foreach ($normalizedAllocations as $networkId => $networkAmount) {
                    DB::table('settlement_payment_allocations')->insert([
                        'settlement_payment_id' => $paymentId,
                        'network_id' => $networkId,
                        'amount' => $networkAmount,
                        'created_at' => $nowUtc,
                    ]);
                }

                $effectiveTotalPaid = $isSettled ? bcadd($recordedPaid, $payAmount, 4) : $recordedPaid;
                $statementPaymentStatus = $this->derivePaymentStatus($payableCeiling, $effectiveTotalPaid);

                if ($isSettled) {
                    DB::table('monthly_statements')->where('id', $statementId)->update([
                        'paid_amount' => $effectiveTotalPaid,
                        'payment_status' => $statementPaymentStatus,
                        'updated_at' => $nowUtc,
                    ]);
                }

                $this->audit->record(
                    action: 'settlement.payment_recorded',
                    actorUserId: $actorUserId,
                    partnerId: (int) $statement->partner_id,
                    targetType: 'settlement_payment',
                    targetId: (string) $paymentId,
                    metadata: [
                        'statement_id' => $statementId,
                        'lifecycle_status' => $lifecycle,
                        'payment_source' => $normalizedSource,
                        'payment_reference' => $trimmedRef,
                        'payment_status' => $normalizedStatus,
                        'amount' => $payAmount,
                        'allocated_total' => $effectiveTotalPaid,
                        'payable_ceiling' => $payableCeiling,
                        'statement_payment_status' => $statementPaymentStatus,
                        'approved_by_user_id' => $approvedByUserId ?? $actorUserId,
                        'evidence_reference' => $trimmedEvidence,
                        'failure_or_cancel_reason' => $trimmedFailure,
                        'execution_mode' => self::EXECUTION_MODE_RECORD_ONLY,
                        'network_allocations' => $normalizedAllocations,
                    ],
                );

                return $paymentId;
            }, 3);
        } catch (UniqueConstraintViolationException|QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? '');
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($e instanceof UniqueConstraintViolationException || ($sqlState === '23000' && $driverCode === 1062)) {
                $winner = DB::table('settlement_payments')->where('idempotency_key', $trimmedKey)->first();
                if ($winner) {
                    $this->assertPaymentReplayMatches($winner, $statementId, $amount, $trimmedRef, $normalizedSource, $normalizedAllocations);

                    return (int) $winner->id;
                }
            }

            throw $e;
        }
    }

    /**
     * Transition an existing settlement payment through its authorized lifecycle:
     * - PENDING -> EXECUTED (posts cash journal entry & updates statement paid totals)
     * - PENDING -> FAILED | CANCELLED (requires reason; no cash journal entry)
     * - EXECUTED -> MATCHED (requires evidence_reference; records reconciliation proof)
     * - EXECUTED | MATCHED -> REVERSED (requires reason; posts immutable reversing journal entry & restores receivable)
     *
     * @return array<string, mixed>
     */
    public function transitionPaymentStatus(
        int $paymentId,
        string $targetStatus,
        int $actorUserId,
        ?string $reason = null,
        ?string $evidenceReference = null,
    ): array {
        $target = strtoupper(trim($targetStatus));
        if (! in_array($target, self::ALLOWED_PAYMENT_STATUSES, true)) {
            throw new DomainException("Unsupported target payment_status: {$targetStatus}.");
        }

        $trimmedReason = $reason !== null ? trim($reason) : null;
        $trimmedEvidence = $evidenceReference !== null ? trim($evidenceReference) : null;

        $paymentLookup = DB::table('settlement_payments')->where('id', $paymentId)->first(['id', 'monthly_statement_id']);
        if (! $paymentLookup) {
            throw new DomainException('Settlement payment not found.');
        }

        $statementId = (int) $paymentLookup->monthly_statement_id;

        return DB::transaction(function () use (
            $paymentId,
            $statementId,
            $target,
            $actorUserId,
            $trimmedReason,
            $trimmedEvidence,
        ): array {
            // Canonical lock order: monthly_statements -> entitlements/holds -> settlement_payments
            $statement = DB::table('monthly_statements')->where('id', $statementId)->lockForUpdate()->first();
            if (! $statement) {
                throw new DomainException('Monthly statement not found.');
            }

            $payment = DB::table('settlement_payments')->where('id', $paymentId)->lockForUpdate()->first();
            if (! $payment) {
                throw new DomainException('Settlement payment not found.');
            }

            $current = strtoupper((string) ($payment->payment_status ?? self::PAYMENT_STATUS_EXECUTED));
            $nowUtc = Carbon::now('UTC');
            $currency = (string) $payment->currency_code;
            $payAmount = bcadd((string) $payment->amount, '0', 4);
            $lifecycle = (string) $statement->lifecycle_status;

            $allowedTransitions = [
                self::PAYMENT_STATUS_PENDING => [
                    self::PAYMENT_STATUS_EXECUTED,
                    self::PAYMENT_STATUS_FAILED,
                    self::PAYMENT_STATUS_CANCELLED,
                ],
                self::PAYMENT_STATUS_EXECUTED => [
                    self::PAYMENT_STATUS_MATCHED,
                    self::PAYMENT_STATUS_REVERSED,
                ],
                self::PAYMENT_STATUS_MATCHED => [
                    self::PAYMENT_STATUS_REVERSED,
                ],
                self::PAYMENT_STATUS_FAILED => [],
                self::PAYMENT_STATUS_CANCELLED => [],
                self::PAYMENT_STATUS_REVERSED => [],
            ];

            if (! in_array($target, $allowedTransitions[$current] ?? [], true)) {
                throw new DomainException("INVALID_PAYMENT_STATUS_TRANSITION: Cannot transition settlement payment from {$current} to {$target}.");
            }

            if ($target === self::PAYMENT_STATUS_EXECUTED) {
                [$payableCeiling, $recordedPaid] = $this->lockAndValidateStatementCeiling($statement, $lifecycle);
                $newPaid = bcadd($recordedPaid, $payAmount, 4);
                if (bccomp($newPaid, $payableCeiling, 4) > 0) {
                    throw new DomainException(
                        "EXCESS_OR_HELD_PAYMENT: Executing payment ({$payAmount}) brings allocated total ({$newPaid}) above payable balance ({$payableCeiling})."
                    );
                }

                $allocations = $this->networkAllocations->recordedAllocations($paymentId);
                $this->networkAllocations->assertAllocatable($statement, $allocations);

                $journalEntryId = $this->postSettlementCashJournal(
                    partnerId: (int) $statement->partner_id,
                    statementId: $statementId,
                    currency: $currency,
                    payAmount: $payAmount,
                    idempotencyKey: $this->journalKey('payout:', (string) $payment->idempotency_key),
                    normalizedSource: (string) $payment->payment_source,
                    trimmedRef: (string) $payment->payment_reference,
                    actorUserId: $actorUserId,
                    effectivePaidAt: $nowUtc,
                );

                DB::table('settlement_payments')->where('id', $paymentId)->update([
                    'payment_status' => self::PAYMENT_STATUS_EXECUTED,
                    'journal_entry_id' => $journalEntryId,
                    'paid_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'updated_at' => $nowUtc,
                ]);

                $stmtStatus = $this->derivePaymentStatus($payableCeiling, $newPaid);
                DB::table('monthly_statements')->where('id', $statementId)->update([
                    'paid_amount' => $newPaid,
                    'payment_status' => $stmtStatus,
                    'updated_at' => $nowUtc,
                ]);

                $this->audit->record(
                    action: 'settlement.payment_executed',
                    actorUserId: $actorUserId,
                    partnerId: (int) $statement->partner_id,
                    targetType: 'settlement_payment',
                    targetId: (string) $paymentId,
                    metadata: [
                        'statement_id' => $statementId,
                        'from_status' => $current,
                        'to_status' => $target,
                        'amount' => $payAmount,
                        'journal_entry_id' => $journalEntryId,
                        'statement_paid_amount' => $newPaid,
                        'statement_payment_status' => $stmtStatus,
                    ],
                );
            } elseif (in_array($target, [self::PAYMENT_STATUS_FAILED, self::PAYMENT_STATUS_CANCELLED], true)) {
                if ($trimmedReason === null || $trimmedReason === '') {
                    throw new DomainException("REASON_REQUIRED: Transitioning payment to {$target} requires a reason.");
                }

                DB::table('settlement_payments')->where('id', $paymentId)->update([
                    'payment_status' => $target,
                    'failure_or_cancel_reason' => $trimmedReason,
                    'updated_at' => $nowUtc,
                ]);

                $this->audit->record(
                    action: 'settlement.payment_status_changed',
                    actorUserId: $actorUserId,
                    partnerId: (int) $statement->partner_id,
                    targetType: 'settlement_payment',
                    targetId: (string) $paymentId,
                    metadata: [
                        'statement_id' => $statementId,
                        'from_status' => $current,
                        'to_status' => $target,
                        'reason' => $trimmedReason,
                    ],
                );
            } elseif ($target === self::PAYMENT_STATUS_MATCHED) {
                if ($trimmedEvidence === null || $trimmedEvidence === '') {
                    throw new DomainException('SETTLEMENT_EVIDENCE_REQUIRED: Matching a settlement payment requires an evidence_reference.');
                }

                DB::table('settlement_payments')->where('id', $paymentId)->update([
                    'payment_status' => self::PAYMENT_STATUS_MATCHED,
                    'evidence_reference' => $trimmedEvidence,
                    'matched_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'matched_by_user_id' => $actorUserId,
                    'updated_at' => $nowUtc,
                ]);

                $this->audit->record(
                    action: 'settlement.payment_matched',
                    actorUserId: $actorUserId,
                    partnerId: (int) $statement->partner_id,
                    targetType: 'settlement_payment',
                    targetId: (string) $paymentId,
                    metadata: [
                        'statement_id' => $statementId,
                        'from_status' => $current,
                        'to_status' => $target,
                        'evidence_reference' => $trimmedEvidence,
                    ],
                );
            } elseif ($target === self::PAYMENT_STATUS_REVERSED) {
                if ($trimmedReason === null || $trimmedReason === '') {
                    throw new DomainException('REVERSAL_REASON_REQUIRED: Reversing a settlement payment requires a reversal reason.');
                }

                $partnerPayableId = $this->ledger->ensureAccount(
                    code: "LIABILITY:PARTNER_PAYABLE:{$statement->partner_id}:{$currency}",
                    name: "Partner #{$statement->partner_id} Settlement Payable ({$currency})",
                    accountType: 'LIABILITY',
                    ownerType: 'PARTNER',
                    ownerId: (int) $statement->partner_id,
                    currencyCode: $currency,
                );
                $bankCashId = $this->ledger->ensureAccount(
                    code: "ASSET:PLATFORM_BANK_CASH:{$currency}",
                    name: "Platform Settlement Bank/Cash ({$currency})",
                    accountType: 'ASSET',
                    ownerType: 'PLATFORM',
                    ownerId: null,
                    currencyCode: $currency,
                );

                // Immutable reversing double-entry journal: restore cash asset and partner payable liability
                $reversalJournalId = $this->ledger->postEntry(
                    idempotencyKey: $this->journalKey('payout-reversal:'.$paymentId.':', (string) $payment->idempotency_key),
                    eventType: 'PARTNER_SETTLEMENT_PAYMENT_REVERSAL',
                    referenceType: 'settlement_payment',
                    referenceId: (string) $paymentId,
                    description: "Reversal of Partner #{$statement->partner_id} settlement payment ref {$payment->payment_reference}: {$trimmedReason}",
                    lines: [
                        ['account_id' => $bankCashId, 'debit' => $payAmount],
                        ['account_id' => $partnerPayableId, 'credit' => $payAmount],
                    ],
                    currencyCode: $currency,
                    createdByUserId: $actorUserId,
                    postedAtUtc: $nowUtc,
                );

                DB::table('settlement_payments')->where('id', $paymentId)->update([
                    'payment_status' => self::PAYMENT_STATUS_REVERSED,
                    'reversed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'reversed_by_user_id' => $actorUserId,
                    'reversal_reason' => $trimmedReason,
                    'reversal_journal_entry_id' => $reversalJournalId,
                    'updated_at' => $nowUtc,
                ]);

                // Recalculate statement paid_amount from remaining EXECUTED/MATCHED payments
                $remainingSettled = '0.0000';
                $settledRows = DB::table('settlement_payments')
                    ->where('monthly_statement_id', $statementId)
                    ->whereIn('payment_status', self::SETTLED_PAYMENT_STATUSES)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                foreach ($settledRows as $sr) {
                    $remainingSettled = bcadd($remainingSettled, (string) $sr->amount, 4);
                }

                $netPayable = bcadd((string) $statement->net_payable_amount, '0', 4);
                $stmtStatus = $this->derivePaymentStatus($netPayable, $remainingSettled);

                DB::table('monthly_statements')->where('id', $statementId)->update([
                    'paid_amount' => $remainingSettled,
                    'payment_status' => $stmtStatus,
                    'updated_at' => $nowUtc,
                ]);

                $this->audit->record(
                    action: 'settlement.payment_reversed',
                    actorUserId: $actorUserId,
                    partnerId: (int) $statement->partner_id,
                    targetType: 'settlement_payment',
                    targetId: (string) $paymentId,
                    metadata: [
                        'statement_id' => $statementId,
                        'from_status' => $current,
                        'to_status' => $target,
                        'amount' => $payAmount,
                        'original_journal_entry_id' => $payment->journal_entry_id,
                        'reversal_journal_entry_id' => $reversalJournalId,
                        'reversal_reason' => $trimmedReason,
                        'statement_paid_amount' => $remainingSettled,
                        'statement_payment_status' => $stmtStatus,
                    ],
                );
            }

            $updated = DB::table('settlement_payments')->where('id', $paymentId)->first();

            return [
                'payment' => (array) $updated,
                'payable' => $this->calculatePayableSummary($statementId),
            ];
        }, 3);
    }

    /**
     * Lock entitlements, anomaly holds, payout holds, and settled payments in canonical order
     * and return [payableCeiling, recordedSettledPaid].
     *
     * @return array{0: string, 1: string}
     */
    private function lockAndValidateStatementCeiling(object $statement, string $lifecycle): array
    {
        $statementId = (int) $statement->id;

        $lockedEntitlements = DB::table('partner_entitlements')
            ->where('partner_id', $statement->partner_id)
            ->where('accounting_period_id', $statement->accounting_period_id)
            ->where('currency_code', $statement->currency_code)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $entitlementIds = $lockedEntitlements->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $activeAnomalyEntitlementIds = [];
        if ($entitlementIds !== []) {
            $activeAnomalyRows = DB::table('billing_anomaly_holds')
                ->whereIn('partner_entitlement_id', $entitlementIds)
                ->where('status', 'ACTIVE_HOLD')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($activeAnomalyRows as $ah) {
                $activeAnomalyEntitlementIds[(int) $ah->partner_entitlement_id] = true;
            }
        }

        $liveConfirmedGross = '0.0000';
        foreach ($lockedEntitlements as $ent) {
            if ((string) $ent->status === 'CONFIRMED' && ! isset($activeAnomalyEntitlementIds[(int) $ent->id])) {
                $liveConfirmedGross = bcadd($liveConfirmedGross, (string) $ent->net_partner_amount, 4);
            }
        }

        $storedGross = bcadd((string) $statement->gross_entitlement_amount, '0', 4);
        if (bccomp($liveConfirmedGross, $storedGross, 4) < 0) {
            throw new DomainException(
                "STALE_STATEMENT_TOTALS: Live eligible confirmed entitlements ({$liveConfirmedGross}) are lower than statement gross ({$storedGross}) due to active anomaly holds or reversals; refresh and re-verify before allocating payment."
            );
        }
        if ($lifecycle !== 'ARCHIVED' && bccomp($liveConfirmedGross, $storedGross, 4) !== 0) {
            throw new DomainException(
                "STALE_STATEMENT_TOTALS: Statement gross ({$storedGross}) does not match live confirmed entitlements ({$liveConfirmedGross}); refresh statement before allocating payment."
            );
        }

        $activeHolds = DB::table('payout_holds')
            ->where('monthly_statement_id', $statementId)
            ->where('status', 'ACTIVE')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $activeHoldsTotal = '0.0000';
        foreach ($activeHolds as $hold) {
            $activeHoldsTotal = bcadd($activeHoldsTotal, (string) $hold->held_amount, 4);
        }

        $payableCeiling = bcsub(
            bcadd($liveConfirmedGross, (string) $statement->adjustments_amount, 4),
            $activeHoldsTotal,
            4
        );
        if (bccomp($payableCeiling, '0.0000', 4) < 0) {
            $payableCeiling = '0.0000';
        }

        $recordedPaid = '0.0000';
        $priorPayments = DB::table('settlement_payments')
            ->where('monthly_statement_id', $statementId)
            ->whereIn('payment_status', self::SETTLED_PAYMENT_STATUSES)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        foreach ($priorPayments as $p) {
            $recordedPaid = bcadd($recordedPaid, (string) $p->amount, 4);
        }

        return [$payableCeiling, $recordedPaid];
    }

    private function postSettlementCashJournal(
        int $partnerId,
        int $statementId,
        string $currency,
        string $payAmount,
        string $idempotencyKey,
        string $normalizedSource,
        string $trimmedRef,
        int $actorUserId,
        Carbon $effectivePaidAt,
    ): int {
        $partnerPayableId = $this->ledger->ensureAccount(
            code: "LIABILITY:PARTNER_PAYABLE:{$partnerId}:{$currency}",
            name: "Partner #{$partnerId} Settlement Payable ({$currency})",
            accountType: 'LIABILITY',
            ownerType: 'PARTNER',
            ownerId: $partnerId,
            currencyCode: $currency,
        );
        $bankCashId = $this->ledger->ensureAccount(
            code: "ASSET:PLATFORM_BANK_CASH:{$currency}",
            name: "Platform Settlement Bank/Cash ({$currency})",
            accountType: 'ASSET',
            ownerType: 'PLATFORM',
            ownerId: null,
            currencyCode: $currency,
        );

        return $this->ledger->postEntry(
            idempotencyKey: $idempotencyKey,
            eventType: 'PARTNER_SETTLEMENT_PAYMENT',
            referenceType: 'monthly_statement',
            referenceId: (string) $statementId,
            description: "Partner #{$partnerId} settlement payment ({$normalizedSource}) ref {$trimmedRef}",
            lines: [
                ['account_id' => $partnerPayableId, 'debit' => $payAmount],
                ['account_id' => $bankCashId, 'credit' => $payAmount],
            ],
            currencyCode: $currency,
            createdByUserId: $actorUserId,
            postedAtUtc: $effectivePaidAt,
        );
    }

    /**
     * @return array<string, array{count: int, amount: string}>
     */
    private function emptyPaymentStatusBreakdown(): array
    {
        return [
            'pending' => ['count' => 0, 'amount' => '0.0000'],
            'executed' => ['count' => 0, 'amount' => '0.0000'],
            'matched' => ['count' => 0, 'amount' => '0.0000'],
            'failed' => ['count' => 0, 'amount' => '0.0000'],
            'cancelled' => ['count' => 0, 'amount' => '0.0000'],
            'reversed' => ['count' => 0, 'amount' => '0.0000'],
        ];
    }

    private function journalKey(string $prefix, string $key): string
    {
        $legacy = 'je:'.$prefix.$key;

        return mb_strlen($legacy) <= 128
            ? $legacy
            : 'je:settlement-v2:'.hash('sha256', $prefix.$key);
    }

    /**
     * Idempotency keys identify an immutable financial operation, not merely a prior response.
     *
     * @param  array<int, string>  $networkAllocations
     */
    private function assertPaymentReplayMatches(
        object $payment,
        int $statementId,
        string $amount,
        string $reference,
        string $source,
        array $networkAllocations,
    ): void {
        if ((int) $payment->monthly_statement_id !== $statementId
            || bccomp((string) $payment->amount, $amount, 4) !== 0
            || (string) $payment->payment_reference !== $reference
            || (string) $payment->payment_source !== $source
            || $this->networkAllocations->recordedAllocations((int) $payment->id) !== $networkAllocations) {
            throw new DomainException('IDEMPOTENCY_CONFLICT: Settlement key belongs to a different payment.');
        }
    }
}
