<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MonthlySettlementService
{
    /** @var array<string, array<int, string>> */
    private const ALLOWED_TRANSITIONS = [
        'OPEN' => ['UNDER_REVIEW'],
        'UNDER_REVIEW' => ['RECONCILED'],
        'RECONCILED' => ['ARCHIVED', 'UNDER_REVIEW'],
    ];

    public function __construct(
        private readonly DoubleEntryLedgerService $ledger,
        private readonly AuditLogger $audit,
        private readonly PartnerStatementProjectionService $projection,
        private readonly SettlementEngineService $engine,
        private readonly StatementArchiveManagerService $archiveManager,
    ) {}

    /**
     * Generate or refresh an OPEN monthly partner statement and its per-network breakdown
     * from confirmed entitlements, provisional holds, linked adjustments, and active payout holds (19.2).
     */
    public function generateOrRefreshStatement(int $partnerId, int $accountingPeriodId, string $currencyCode = 'YER'): int
    {
        return DB::transaction(function () use ($partnerId, $accountingPeriodId, $currencyCode): int {
            // Serialize concurrent statement creation/refresh per partner via parent row lock
            // to eliminate InnoDB gap-lock deadlocks on empty (partner_id, accounting_period_id) ranges.
            $partnerExists = DB::table('partners')
                ->where('id', $partnerId)
                ->lockForUpdate()
                ->exists();
            if (! $partnerExists) {
                throw new DomainException("Partner #{$partnerId} not found.");
            }

            $existing = DB::table('monthly_statements')
                ->where('partner_id', $partnerId)
                ->where('accounting_period_id', $accountingPeriodId)
                ->lockForUpdate()
                ->first();

            if ($existing && (string) $existing->currency_code !== $currencyCode) {
                throw new DomainException('Statement currency is immutable; another currency requires financial review.');
            }

            if ($existing && $existing->lifecycle_status !== 'OPEN') {
                throw new DomainException("Cannot refresh statement in lifecycle_status {$existing->lifecycle_status} (A34).");
            }

            $computed = $this->projection->computeForPartnerPeriod(
                partnerId: $partnerId,
                accountingPeriodId: $accountingPeriodId,
                currencyCode: $currencyCode,
                statementId: $existing ? (int) $existing->id : null,
            );

            $now = now('UTC');
            if (! $existing) {
                // Concurrency-safe creation: insertOrIgnore eliminates 1062 race on UNIQUE(partner_id, accounting_period_id)
                DB::table('monthly_statements')->insertOrIgnore([
                    'statement_uuid' => Str::uuid()->toString(),
                    'partner_id' => $partnerId,
                    'accounting_period_id' => $accountingPeriodId,
                    'lifecycle_status' => 'OPEN',
                    'payment_status' => 'UNPAID',
                    'total_confirmed_bytes' => $computed['total_confirmed_bytes'],
                    'distinct_vouchers_count' => $computed['distinct_vouchers_count'],
                    'known_registered_customers_count' => $computed['known_registered_customers_count'],
                    'guest_vouchers_count' => $computed['guest_vouchers_count'],
                    'gross_entitlement_amount' => $computed['gross_entitlement_amount'],
                    'provisional_amount' => $computed['provisional_amount'],
                    'adjustments_amount' => $computed['adjustments_amount'],
                    'holds_amount' => $computed['holds_amount'],
                    'net_payable_amount' => $computed['net_payable_amount'],
                    'paid_amount' => '0.0000',
                    'currency_code' => $currencyCode,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $existing = DB::table('monthly_statements')
                    ->where('partner_id', $partnerId)
                    ->where('accounting_period_id', $accountingPeriodId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($existing->lifecycle_status !== 'OPEN') {
                    throw new DomainException("Cannot refresh statement in lifecycle_status {$existing->lifecycle_status} (A34).");
                }
            }

            $statementId = (int) $existing->id;
            DB::table('monthly_statements')->where('id', $statementId)->update([
                'total_confirmed_bytes' => $computed['total_confirmed_bytes'],
                'distinct_vouchers_count' => $computed['distinct_vouchers_count'],
                'known_registered_customers_count' => $computed['known_registered_customers_count'],
                'guest_vouchers_count' => $computed['guest_vouchers_count'],
                'gross_entitlement_amount' => $computed['gross_entitlement_amount'],
                'provisional_amount' => $computed['provisional_amount'],
                'adjustments_amount' => $computed['adjustments_amount'],
                'holds_amount' => $computed['holds_amount'],
                'net_payable_amount' => $computed['net_payable_amount'],
                'payment_status' => $this->engine->derivePaymentStatus(
                    $computed['net_payable_amount'],
                    (string) $existing->paid_amount
                ),
                'updated_at' => $now,
            ]);

            $this->syncNetworkLines($statementId, $partnerId, $computed['networks'], $now);

            return $statementId;
        }, 3);
    }

    /**
     * Place an explainable payout hold with mandatory reason_code and explanation_text (A37).
     */
    public function placeHold(
        int $statementId,
        string $heldAmount,
        string $reasonCode,
        string $explanationText,
        int $actorUserId,
    ): int {
        if (trim($reasonCode) === '' || trim($explanationText) === '') {
            throw new DomainException('Payout holds require both a reason_code and human-readable explanation_text (A37).');
        }

        return DB::transaction(function () use ($statementId, $heldAmount, $reasonCode, $explanationText, $actorUserId): int {
            $statement = DB::table('monthly_statements')->where('id', $statementId)->lockForUpdate()->first();
            if (! $statement) {
                throw new DomainException('Monthly statement not found.');
            }
            if (! in_array($statement->lifecycle_status, ['OPEN', 'UNDER_REVIEW'], true)) {
                throw new DomainException('Holds can only be placed before statement reconciliation/archival.');
            }

            $amount = bcadd($heldAmount, '0', 4);
            if (bccomp($amount, '0.0000', 4) <= 0) {
                throw new DomainException('Held amount must be positive.');
            }

            $now = now('UTC');
            $holdId = DB::table('payout_holds')->insertGetId([
                'partner_id' => (int) $statement->partner_id,
                'monthly_statement_id' => $statementId,
                'reason_code' => $reasonCode,
                'explanation_text' => $explanationText,
                'held_amount' => $amount,
                'currency_code' => $statement->currency_code,
                'status' => 'ACTIVE',
                'created_by_user_id' => $actorUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $newHolds = bcadd((string) $statement->holds_amount, $amount, 4);
            $newNet = bcsub(bcadd((string) $statement->gross_entitlement_amount, (string) $statement->adjustments_amount, 4), $newHolds, 4);
            if (bccomp($newNet, '0.0000', 4) < 0) {
                $newNet = '0.0000';
            }

            DB::table('monthly_statements')->where('id', $statementId)->update([
                'holds_amount' => $newHolds,
                'net_payable_amount' => $newNet,
                'payment_status' => $this->engine->derivePaymentStatus($newNet, (string) $statement->paid_amount),
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'settlement.hold_placed',
                actorUserId: $actorUserId,
                partnerId: (int) $statement->partner_id,
                targetType: 'payout_hold',
                targetId: (string) $holdId,
                reasonCode: $reasonCode,
                metadata: ['statement_id' => $statementId, 'held_amount' => $amount],
            );

            return $holdId;
        });
    }

    /**
     * Check whether material new evidence arrived for a RECONCILED statement before archival.
     * If material drift is detected, invalidate the prior reconciliation and return the statement to UNDER_REVIEW (19.3).
     */
    public function invalidateReconciliationIfMaterialChange(
        int $statementId,
        ?int $actorUserId = null,
        string $reasonCode = 'MATERIAL_NEW_EVIDENCE',
    ): bool {
        return DB::transaction(function () use ($statementId, $actorUserId, $reasonCode): bool {
            $statement = DB::table('monthly_statements')->where('id', $statementId)->lockForUpdate()->first();
            if (! $statement || $statement->lifecycle_status !== 'RECONCILED') {
                return false;
            }

            $live = $this->projection->computeForPartnerPeriod(
                partnerId: (int) $statement->partner_id,
                accountingPeriodId: (int) $statement->accounting_period_id,
                currencyCode: (string) $statement->currency_code,
                statementId: $statementId,
            );

            $storedHash = $statement->reconciled_snapshot_hash;
            if ($storedHash !== null && hash_equals((string) $storedHash, $live['evidence_fingerprint'])) {
                return false;
            }

            $now = Carbon::now('UTC');
            DB::table('monthly_statements')->where('id', $statementId)->update([
                'lifecycle_status' => 'UNDER_REVIEW',
                'reconciled_by_user_id' => null,
                'reconciled_at_utc' => null,
                'reconciled_snapshot_hash' => null,
                'total_confirmed_bytes' => $live['total_confirmed_bytes'],
                'distinct_vouchers_count' => $live['distinct_vouchers_count'],
                'known_registered_customers_count' => $live['known_registered_customers_count'],
                'guest_vouchers_count' => $live['guest_vouchers_count'],
                'gross_entitlement_amount' => $live['gross_entitlement_amount'],
                'provisional_amount' => $live['provisional_amount'],
                'adjustments_amount' => $live['adjustments_amount'],
                'holds_amount' => $live['holds_amount'],
                'net_payable_amount' => $live['net_payable_amount'],
                'updated_at' => $now,
            ]);

            $this->syncNetworkLines($statementId, (int) $statement->partner_id, $live['networks'], $now);

            $this->audit->record(
                action: 'settlement.reconciliation_invalidated',
                actorUserId: $actorUserId,
                partnerId: (int) $statement->partner_id,
                targetType: 'monthly_statement',
                targetId: (string) $statementId,
                reasonCode: $reasonCode,
                metadata: [
                    'previous_hash' => $storedHash,
                    'live_hash' => $live['evidence_fingerprint'],
                ],
            );

            return true;
        });
    }

    /**
     * Enforce strict manual 4-state statement lifecycle: OPEN -> UNDER_REVIEW -> RECONCILED -> ARCHIVED (19.3, A32-A34).
     *
     * - RECONCILED requires verified matching against accepted usage records and the double-entry ledger.
     * - Material new evidence before archival invalidates prior reconciliation and returns statement to UNDER_REVIEW.
     * - ARCHIVED locks period, statement, and underlying evidence rows against concurrent postings during snapshot creation.
     * - Payment status remains independent and the calendar accounting period is never closed automatically.
     */
    public function transitionLifecycle(int $statementId, string $targetStatus, int $actorUserId): object
    {
        if ($targetStatus === 'ARCHIVED') {
            $invalidated = $this->invalidateReconciliationIfMaterialChange(
                statementId: $statementId,
                actorUserId: $actorUserId,
                reasonCode: 'MATERIAL_DRIFT_BEFORE_ARCHIVE',
            );

            if ($invalidated) {
                throw new DomainException(
                    'Material new evidence arrived after reconciliation; prior reconciliation has been invalidated and the statement returned to UNDER_REVIEW for re-verification.'
                );
            }
        }

        return DB::transaction(function () use ($statementId, $targetStatus, $actorUserId): object {
            $statement = DB::table('monthly_statements')->where('id', $statementId)->lockForUpdate()->first();
            if (! $statement) {
                throw new DomainException('Monthly statement not found.');
            }

            $current = (string) $statement->lifecycle_status;
            $allowedNext = self::ALLOWED_TRANSITIONS[$current] ?? [];

            if (! in_array($targetStatus, $allowedNext, true)) {
                throw new DomainException("Invalid statement lifecycle transition: {$current} -> {$targetStatus} (A32-A34).");
            }

            $now = Carbon::now('UTC');
            $update = [
                'lifecycle_status' => $targetStatus,
                'updated_at' => $now,
            ];

            if ($targetStatus === 'RECONCILED') {
                $live = $this->projection->computeForPartnerPeriod(
                    partnerId: (int) $statement->partner_id,
                    accountingPeriodId: (int) $statement->accounting_period_id,
                    currencyCode: (string) $statement->currency_code,
                    statementId: $statementId,
                );

                $this->assertStatementMatchesUsageAndLedger($statement, $live);

                $update['reconciled_by_user_id'] = $actorUserId;
                $update['reconciled_at_utc'] = $now->format('Y-m-d H:i:s.u');
                $update['reconciled_snapshot_hash'] = $live['evidence_fingerprint'];
            }

            if ($targetStatus === 'UNDER_REVIEW' && $current === 'RECONCILED') {
                $update['reconciled_by_user_id'] = null;
                $update['reconciled_at_utc'] = null;
                $update['reconciled_snapshot_hash'] = null;
            }

            $archiveProjection = null;
            if ($targetStatus === 'ARCHIVED') {
                // Guard against concurrent postings during snapshot creation by locking period and evidence rows.
                DB::table('accounting_periods')
                    ->where('id', $statement->accounting_period_id)
                    ->lockForUpdate()
                    ->first();

                DB::table('partner_entitlements')
                    ->where('partner_id', $statement->partner_id)
                    ->where('accounting_period_id', $statement->accounting_period_id)
                    ->where('currency_code', $statement->currency_code)
                    ->lockForUpdate()
                    ->get();

                DB::table('payout_holds')
                    ->where('monthly_statement_id', $statementId)
                    ->lockForUpdate()
                    ->get();

                $archiveProjection = $this->projection->computeForPartnerPeriod(
                    partnerId: (int) $statement->partner_id,
                    accountingPeriodId: (int) $statement->accounting_period_id,
                    currencyCode: (string) $statement->currency_code,
                    statementId: $statementId,
                );

                if (
                    $statement->reconciled_snapshot_hash === null
                    || ! hash_equals((string) $statement->reconciled_snapshot_hash, $archiveProjection['evidence_fingerprint'])
                ) {
                    throw new DomainException('Concurrent posting or reconciliation drift detected during archive snapshot creation.');
                }

                $this->assertStatementMatchesUsageAndLedger($statement, $archiveProjection);

                $update['archived_at_utc'] = $now->format('Y-m-d H:i:s.u');
            }

            DB::table('monthly_statements')->where('id', $statementId)->update($update);
            $updated = DB::table('monthly_statements')->where('id', $statementId)->firstOrFail();

            if ($targetStatus === 'ARCHIVED') {
                $this->archiveManager->createImmutableArchive(
                    statement: $updated,
                    projection: $archiveProjection,
                    actorUserId: $actorUserId,
                    archivedAtUtc: $now,
                );
            }

            $this->audit->record(
                action: 'settlement.lifecycle_transitioned',
                actorUserId: $actorUserId,
                partnerId: (int) $statement->partner_id,
                targetType: 'monthly_statement',
                targetId: (string) $statementId,
                metadata: ['from' => $current, 'to' => $targetStatus],
            );

            return $updated;
        });
    }

    /**
     * Record a settlement payout with independent 3-state payment_status (UNPAID -> PARTIAL -> PAID) (19.4, 19.5 / A33, A36).
     *
     * @param  array<int, array{network_id: int, amount: string}>  $networkAllocations
     */
    public function recordPayment(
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
        array $networkAllocations = [],
    ): int {
        return $this->engine->allocateApprovedPayment(
            statementId: $statementId,
            amount: $amount,
            paymentReference: $paymentReference,
            idempotencyKey: $idempotencyKey,
            actorUserId: $actorUserId,
            paymentSource: $paymentSource,
            approvedByUserId: $approvedByUserId,
            approvalNotes: $approvalNotes,
            paidAtUtc: $paidAtUtc,
            allowOpenPeriodAllocation: $allowOpenPeriodAllocation,
            networkAllocations: $networkAllocations,
        );
    }

    /**
     * Post an idempotent linked adjustment into an OPEN period without ever mutating
     * an ARCHIVED/RECONCILED statement (19.7 / A34, A35).
     */
    public function postLateAdjustment(
        int $originStatementId,
        int $targetOpenPeriodId,
        string $deltaAmount,
        string $reasonCode,
        int $actorUserId,
        string $idempotencyKey,
        string $sourceEventType = 'FINANCIAL_DISCREPANCY',
        ?string $sourceEventId = null,
        ?string $explanationText = null,
    ): int {
        $resolvedKey = trim($idempotencyKey);
        if ($resolvedKey === '' || mb_strlen($resolvedKey) > 128) {
            throw new DomainException('A stable adjustment idempotency key of at most 128 characters is required.');
        }
        if (! preg_match('/^-?\d{1,14}(\.\d{1,4})?$/D', $deltaAmount)) {
            throw new DomainException('Adjustment delta must fit DECIMAL(18,4).');
        }
        $delta = bcadd($deltaAmount, '0', 4);
        if (bccomp($delta, '0.0000', 4) === 0) {
            throw new DomainException('Adjustment delta must be non-zero.');
        }
        $reasonCode = trim($reasonCode);
        $sourceEventType = strtoupper(trim($sourceEventType));
        $sourceEventId = $sourceEventId !== null ? trim($sourceEventId) : null;
        $explanationText = $explanationText !== null ? trim($explanationText) : null;

        $assertReplay = static function (object $existing) use ($resolvedKey, $originStatementId, $targetOpenPeriodId, $delta, $reasonCode, $sourceEventType, $sourceEventId, $explanationText): int {
            if (
                (string) $existing->idempotency_key !== $resolvedKey
                || (int) $existing->origin_statement_id !== $originStatementId
                || (int) $existing->target_open_period_id !== $targetOpenPeriodId
                || bccomp((string) $existing->delta_amount, $delta, 4) !== 0
                || (string) $existing->reason_code !== $reasonCode
                || (string) $existing->source_event_type !== $sourceEventType
                || $existing->source_event_id !== $sourceEventId
                || $existing->explanation_text !== $explanationText
            ) {
                throw new DomainException('ADJUSTMENT_IDEMPOTENCY_CONFLICT: Adjustment idempotency key has already been used with a different payload.');
            }

            return (int) $existing->id;
        };

        try {
            return DB::transaction(function () use (
                $originStatementId,
                $targetOpenPeriodId,
                $delta,
                $reasonCode,
                $actorUserId,
                $resolvedKey,
                $sourceEventType,
                $sourceEventId,
                $explanationText,
                $assertReplay
            ): int {
                $origin = DB::table('monthly_statements')->where('id', $originStatementId)->lockForUpdate()->first();
                $existing = DB::table('statement_adjustments')->where('idempotency_key', $resolvedKey)->lockForUpdate()->first();
                if ($existing) {
                    return $assertReplay($existing);
                }

                if ($sourceEventType === 'LATE_ACCEPTED_USAGE' || str_starts_with(strtolower($resolvedKey), 'late-usage:')) {
                    throw new DomainException('LATE_USAGE_BILLING_REQUIRED: Accepted usage must be processed by the authoritative usage billing flow.');
                }

                if (! $origin || ! in_array($origin->lifecycle_status, ['RECONCILED', 'ARCHIVED'], true)) {
                    throw new DomainException('Late adjustments must reference a RECONCILED or ARCHIVED origin statement.');
                }

                $targetPeriod = DB::table('accounting_periods')->where('id', $targetOpenPeriodId)->sharedLock()->first();
                if (! $targetPeriod || $targetPeriod->status !== 'OPEN') {
                    throw new DomainException('Target accounting period for adjustment must be OPEN.');
                }

                $originPeriodCode = DB::table('accounting_periods')->where('id', $origin->accounting_period_id)->value('period_code');
                if ($originPeriodCode === null || strcmp((string) $targetPeriod->period_code, (string) $originPeriodCode) <= 0) {
                    throw new DomainException('Target accounting period for adjustment must be later than the origin period.');
                }

                $currency = (string) $origin->currency_code;
                $absAmount = bccomp($delta, '0.0000', 4) > 0 ? $delta : bcmul($delta, '-1', 4);

                $partnerPayableId = $this->ledger->ensureAccount(
                    code: "LIABILITY:PARTNER_PAYABLE:{$origin->partner_id}:{$currency}",
                    name: "Partner #{$origin->partner_id} Settlement Payable ({$currency})",
                    accountType: 'LIABILITY',
                    ownerType: 'PARTNER',
                    ownerId: (int) $origin->partner_id,
                    currencyCode: $currency,
                );
                $adjClearingId = $this->ledger->ensureAccount(
                    code: "EXPENSE:SETTLEMENT_ADJUSTMENTS:{$currency}",
                    name: "Prior-Period Settlement Adjustments ({$currency})",
                    accountType: 'EXPENSE',
                    ownerType: 'PLATFORM',
                    ownerId: null,
                    currencyCode: $currency,
                );

                $lines = bccomp($delta, '0.0000', 4) > 0
                    ? [
                        ['account_id' => $adjClearingId, 'debit' => $absAmount],
                        ['account_id' => $partnerPayableId, 'credit' => $absAmount],
                    ]
                    : [
                        ['account_id' => $partnerPayableId, 'debit' => $absAmount],
                        ['account_id' => $adjClearingId, 'credit' => $absAmount],
                    ];

                $nowUtc = Carbon::now('UTC');
                $journalEntryId = $this->ledger->postEntry(
                    idempotencyKey: mb_strlen($resolvedKey) <= 121 ? 'je:adj:'.$resolvedKey : 'je:adj-hash:'.hash('sha256', $resolvedKey),
                    eventType: 'PRIOR_PERIOD_STATEMENT_ADJUSTMENT',
                    referenceType: 'monthly_statement',
                    referenceId: (string) $originStatementId,
                    description: "Linked adjustment for archived statement #{$originStatementId}: {$reasonCode}",
                    lines: $lines,
                    accountingPeriodId: $targetOpenPeriodId,
                    currencyCode: $currency,
                    createdByUserId: $actorUserId,
                    postedAtUtc: $nowUtc,
                );

                $adjId = DB::table('statement_adjustments')->insertGetId([
                    'idempotency_key' => $resolvedKey,
                    'origin_statement_id' => $originStatementId,
                    'origin_accounting_period_id' => (int) $origin->accounting_period_id,
                    'target_open_period_id' => $targetOpenPeriodId,
                    'reason_code' => $reasonCode,
                    'source_event_type' => $sourceEventType,
                    'source_event_id' => $sourceEventId,
                    'explanation_text' => $explanationText,
                    'delta_amount' => $delta,
                    'currency_code' => $currency,
                    'journal_entry_id' => $journalEntryId,
                    'created_by_user_id' => $actorUserId,
                    'created_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                ]);

                $this->audit->record(
                    action: 'settlement.late_adjustment_posted',
                    actorUserId: $actorUserId,
                    partnerId: (int) $origin->partner_id,
                    targetType: 'statement_adjustment',
                    targetId: (string) $adjId,
                    reasonCode: $reasonCode,
                    metadata: [
                        'idempotency_key' => $resolvedKey,
                        'origin_statement_id' => $originStatementId,
                        'origin_accounting_period_id' => (int) $origin->accounting_period_id,
                        'target_open_period_id' => $targetOpenPeriodId,
                        'source_event_type' => $sourceEventType,
                        'source_event_id' => $sourceEventId,
                        'delta_amount' => $delta,
                    ],
                );

                return $adjId;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // The unique constraint arbitrates cross-origin requests that race on the same key.
            // The losing transaction has rolled back all journal/audit writes before this read.
            $winner = DB::table('statement_adjustments')->where('idempotency_key', $resolvedKey)->first();
            if ($winner) {
                return $assertReplay($winner);
            }

            throw $e;
        }
    }

    /**
     * List all linked adjustments originating from or applied to a given statement.
     *
     * @return array{originating: list<array<string, mixed>>, applied_in_period: list<array<string, mixed>>}
     */
    public function listAdjustmentsForStatement(int $statementId): array
    {
        $statement = DB::table('monthly_statements')->where('id', $statementId)->first();
        if (! $statement) {
            throw new DomainException('Monthly statement not found.');
        }

        $originating = DB::table('statement_adjustments')
            ->where('origin_statement_id', $statementId)
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        $appliedInPeriod = DB::table('statement_adjustments AS sa')
            ->join('monthly_statements AS orig', 'orig.id', '=', 'sa.origin_statement_id')
            ->where('orig.partner_id', $statement->partner_id)
            ->where('sa.target_open_period_id', $statement->accounting_period_id)
            ->where('sa.currency_code', $statement->currency_code)
            ->select(['sa.*'])
            ->orderBy('sa.id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return [
            'originating' => $originating,
            'applied_in_period' => $appliedInPeriod,
        ];
    }

    /**
     * @param  array<int, array{network_id: int, network_code: string, network_name: string, accepted_bytes: int, distinct_vouchers_count: int, known_registered_customers_count: int, guest_vouchers_count: int, confirmed_entitlement_amount: string, provisional_amount: string, currency_code: string}>  $networks
     */
    private function syncNetworkLines(int $statementId, int $partnerId, array $networks, Carbon $now): void
    {
        DB::table('monthly_statement_network_lines')
            ->where('monthly_statement_id', $statementId)
            ->delete();

        foreach ($networks as $net) {
            DB::table('monthly_statement_network_lines')->insert([
                'monthly_statement_id' => $statementId,
                'partner_id' => $partnerId,
                'network_id' => $net['network_id'],
                'accepted_bytes' => $net['accepted_bytes'],
                'distinct_vouchers_count' => $net['distinct_vouchers_count'],
                'known_registered_customers_count' => $net['known_registered_customers_count'],
                'guest_vouchers_count' => $net['guest_vouchers_count'],
                'confirmed_entitlement_amount' => $net['confirmed_entitlement_amount'],
                'provisional_amount' => $net['provisional_amount'],
                'currency_code' => $net['currency_code'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Verify statement totals match live accepted usage records and balanced partner-payable ledger postings (19.3).
     *
     * @param  array<string, mixed>  $live
     */
    private function assertStatementMatchesUsageAndLedger(object $statement, array $live): void
    {
        if (
            (int) $statement->total_confirmed_bytes !== (int) $live['total_confirmed_bytes']
            || bccomp((string) $statement->gross_entitlement_amount, (string) $live['gross_entitlement_amount'], 4) !== 0
            || bccomp((string) $statement->adjustments_amount, (string) $live['adjustments_amount'], 4) !== 0
            || bccomp((string) $statement->holds_amount, (string) $live['holds_amount'], 4) !== 0
            || bccomp((string) $statement->net_payable_amount, (string) $live['net_payable_amount'], 4) !== 0
        ) {
            throw new DomainException('Statement figures do not reconcile with live accepted usage, entitlements, adjustments, or holds.');
        }

        $confirmedRows = DB::table('partner_entitlements AS pe')
            ->join('accepted_usage_records AS aur', 'aur.id', '=', 'pe.accepted_usage_id')
            ->where('pe.partner_id', $statement->partner_id)
            ->where('pe.accounting_period_id', $statement->accounting_period_id)
            ->where('pe.currency_code', $statement->currency_code)
            ->where('pe.status', 'CONFIRMED')
            ->select([
                'pe.id',
                'pe.billable_bytes',
                'pe.net_partner_amount',
                'pe.journal_entry_id',
                'aur.delta_bytes',
                'aur.partner_id AS usage_partner_id',
            ])
            ->get();

        $jeIds = [];
        foreach ($confirmedRows as $row) {
            if ((int) $row->billable_bytes !== (int) $row->delta_bytes || (int) $row->usage_partner_id !== (int) $statement->partner_id) {
                throw new DomainException("Entitlement #{$row->id} does not match accepted usage record.");
            }
            $jeIds[] = (int) $row->journal_entry_id;
        }

        if ($jeIds !== []) {
            $payableCode = "LIABILITY:PARTNER_PAYABLE:{$statement->partner_id}:{$statement->currency_code}";
            $ledgerRow = DB::table('journal_lines AS jl')
                ->join('ledger_accounts AS la', 'la.id', '=', 'jl.ledger_account_id')
                ->whereIn('jl.journal_entry_id', $jeIds)
                ->where('la.code', $payableCode)
                ->selectRaw('COALESCE(SUM(jl.credit_amount) - SUM(jl.debit_amount), 0) AS payable_net')
                ->first();

            $ledgerPayable = bcadd((string) ($ledgerRow->payable_net ?? '0'), '0', 4);
            if (bccomp($ledgerPayable, (string) $statement->gross_entitlement_amount, 4) !== 0) {
                throw new DomainException(
                    "Statement gross entitlement ({$statement->gross_entitlement_amount}) does not match ledger payable ({$ledgerPayable})."
                );
            }
        }
    }
}
