<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wi-Fi Roam Settlement Engine (Phase 19.4 & 19.5 / A33, A37).
 *
 * - Tracks 3-state payment status (UNPAID / PARTIAL / PAID) independently of statement archival lifecycle.
 * - Calculates exact balances payable excluding both active payout holds and unresolved anomaly holds.
 * - Allocates approved full or partial payments with unique settlement references, source/time metadata,
 *   and idempotent double-entry ledger postings without ever initiating automatic external fund transfers.
 */
final class SettlementEngineService
{
    public const EXECUTION_MODE_RECORD_ONLY = 'RECORD_ONLY_NO_AUTO_TRANSFER';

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
     * active payout holds and unresolved anomaly holds (19.5 / A33, A37).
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
            ->select(['h.id', 'h.held_net_partner_amount', 'h.reason_code'])
            ->get();

        $anomalyHoldsAmount = '0.0000';
        foreach ($activeAnomalyHolds as $anomalyHold) {
            $anomalyHoldsAmount = bcadd($anomalyHoldsAmount, (string) $anomalyHold->held_net_partner_amount, 4);
        }

        $allocatedPaidAmount = '0.0000';
        $payments = DB::table('settlement_payments')
            ->where('monthly_statement_id', $statementId)
            ->orderBy('id')
            ->get();
        foreach ($payments as $payment) {
            $allocatedPaidAmount = bcadd($allocatedPaidAmount, (string) $payment->amount, 4);
        }

        $confirmedGross = bcadd((string) $statement->gross_entitlement_amount, '0', 4);
        $adjustments = bcadd((string) $statement->adjustments_amount, '0', 4);
        $netPayable = bcsub(bcadd($confirmedGross, $adjustments, 4), $payoutHoldsAmount, 4);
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
            'currency_code' => (string) $statement->currency_code,
            'confirmed_entitlement_amount' => $confirmedGross,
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
            'payments_count' => $payments->count(),
            'execution_mode' => self::EXECUTION_MODE_RECORD_ONLY,
        ];
    }

    /**
     * Record and allocate an approved full or partial settlement payment without duplicating postings,
     * exceeding payable balance, paying held amounts, or triggering automated external transfers (19.4, 19.5).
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
    ): int {
        $normalizedSource = strtoupper(trim($paymentSource));
        if (! in_array($normalizedSource, self::ALLOWED_PAYMENT_SOURCES, true)) {
            throw new DomainException("Unsupported payment_source: {$paymentSource}.");
        }

        $trimmedRef = trim($paymentReference);
        if ($trimmedRef === '') {
            throw new DomainException('Settlement payment_reference is required.');
        }

        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '') {
            throw new DomainException('Settlement idempotency_key is required.');
        }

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
            $allowOpenPeriodAllocation
        ): int {
            $existing = DB::table('settlement_payments')->where('idempotency_key', $trimmedKey)->first();
            if ($existing) {
                return (int) $existing->id;
            }

            $statement = DB::table('monthly_statements')->where('id', $statementId)->lockForUpdate()->first();
            if (! $statement) {
                throw new DomainException('Monthly statement not found.');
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

            // Lock active payout holds and compute authoritative payable ceiling excluding all held amounts.
            $activeHolds = DB::table('payout_holds')
                ->where('monthly_statement_id', $statementId)
                ->where('status', 'ACTIVE')
                ->lockForUpdate()
                ->get();
            $activeHoldsTotal = '0.0000';
            foreach ($activeHolds as $hold) {
                $activeHoldsTotal = bcadd($activeHoldsTotal, (string) $hold->held_amount, 4);
            }

            $payableCeiling = bcsub(
                bcadd((string) $statement->gross_entitlement_amount, (string) $statement->adjustments_amount, 4),
                $activeHoldsTotal,
                4
            );
            if (bccomp($payableCeiling, '0.0000', 4) < 0) {
                $payableCeiling = '0.0000';
            }

            $recordedPaid = '0.0000';
            $priorPayments = DB::table('settlement_payments')
                ->where('monthly_statement_id', $statementId)
                ->lockForUpdate()
                ->get();
            foreach ($priorPayments as $p) {
                $recordedPaid = bcadd($recordedPaid, (string) $p->amount, 4);
            }

            $newPaid = bcadd($recordedPaid, $payAmount, 4);
            if (bccomp($newPaid, $payableCeiling, 4) > 0) {
                throw new DomainException(
                    "EXCESS_OR_HELD_PAYMENT: Payment ({$payAmount}) brings allocated total ({$newPaid}) above payable balance ({$payableCeiling}) after excluding held amounts."
                );
            }

            $currency = (string) $statement->currency_code;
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

            $effectivePaidAt = ($paidAtUtc ? $paidAtUtc->copy() : Carbon::now('UTC'))->setTimezone('UTC');
            $nowUtc = Carbon::now('UTC');

            $journalEntryId = $this->ledger->postEntry(
                idempotencyKey: 'je:payout:'.$trimmedKey,
                eventType: 'PARTNER_SETTLEMENT_PAYMENT',
                referenceType: 'monthly_statement',
                referenceId: (string) $statementId,
                description: "Partner #{$statement->partner_id} settlement payment ({$normalizedSource}) ref {$trimmedRef}",
                lines: [
                    ['account_id' => $partnerPayableId, 'debit' => $payAmount],
                    ['account_id' => $bankCashId, 'credit' => $payAmount],
                ],
                currencyCode: $currency,
                createdByUserId: $actorUserId,
                postedAtUtc: $effectivePaidAt,
            );

            $paymentId = DB::table('settlement_payments')->insertGetId([
                'idempotency_key' => $trimmedKey,
                'partner_id' => (int) $statement->partner_id,
                'monthly_statement_id' => $statementId,
                'payment_source' => $normalizedSource,
                'payment_reference' => $trimmedRef,
                'amount' => $payAmount,
                'currency_code' => $currency,
                'journal_entry_id' => $journalEntryId,
                'paid_at_utc' => $effectivePaidAt->format('Y-m-d H:i:s.u'),
                'recorded_by_user_id' => $actorUserId,
                'approved_by_user_id' => $approvedByUserId ?? $actorUserId,
                'approval_notes' => $approvalNotes !== null ? trim($approvalNotes) : null,
                'execution_mode' => self::EXECUTION_MODE_RECORD_ONLY,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            $paymentStatus = $this->derivePaymentStatus($payableCeiling, $newPaid);

            DB::table('monthly_statements')->where('id', $statementId)->update([
                'paid_amount' => $newPaid,
                'payment_status' => $paymentStatus,
                'updated_at' => $nowUtc,
            ]);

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
                    'amount' => $payAmount,
                    'allocated_total' => $newPaid,
                    'payable_ceiling' => $payableCeiling,
                    'payment_status' => $paymentStatus,
                    'approved_by_user_id' => $approvedByUserId ?? $actorUserId,
                    'execution_mode' => self::EXECUTION_MODE_RECORD_ONLY,
                ],
            );

            return $paymentId;
        });
    }
}
