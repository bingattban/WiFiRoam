<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Services\MoneyCalculatorService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Finance\Services\JournalCorrectionService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Voucher Cancellation & Policy-Gated Refund Enforcement (ADR-011 / OD-20261220).
 *
 * Under approved Owner Decision ADR-011:
 * - No ordinary customer refund for unused or partly used vouchers.
 * - No refund window and no ordinary refund-approval role.
 * - Authorized voucher suspension/cancellation is an access-state operation only:
 *   it preserves accepted usage/accounting and never creates cash repayment or bills unused quota.
 * - Linked corrections/reversals of erroneous financial entries use JournalCorrectionService.
 */
final class SalesRefundAndCancellationService
{
    public function __construct(
        private readonly DoubleEntryLedgerService $ledger,
        private readonly JournalCorrectionService $corrections,
        private readonly AgentCommissionService $commissions,
        private readonly MoneyCalculatorService $money,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Fail closed unless an explicit future owner-approved refund policy version is enabled (ADR-011).
     *
     * @return array{refund_request_id: int, reversal_journal_entry_id: int, refunded_amount: string, refund_type: string}
     */
    public function approveFullRefund(
        int $salesOrderId,
        string $reasonCode,
        string $idempotencyKey,
        int $actorUserId,
    ): array {
        $this->assertCustomerRefundPolicyEnabled($salesOrderId, 'FULL', $actorUserId);

        return DB::transaction(function () use ($salesOrderId, $reasonCode, $idempotencyKey, $actorUserId): array {
            $existingByKey = DB::table('refund_requests')->where('idempotency_key', $idempotencyKey)->first();
            if ($existingByKey) {
                return [
                    'refund_request_id' => (int) $existingByKey->id,
                    'reversal_journal_entry_id' => (int) $existingByKey->reversal_journal_entry_id,
                    'refunded_amount' => (string) $existingByKey->refunded_amount,
                    'refund_type' => (string) $existingByKey->refund_type,
                ];
            }

            $order = DB::table('sales_orders')->where('id', $salesOrderId)->lockForUpdate()->first();
            if (! $order) {
                throw new DomainException('Sales order not found.');
            }

            $priorApproved = DB::table('refund_requests')
                ->where('sales_order_id', $salesOrderId)
                ->where('status', 'APPROVED')
                ->exists();
            if ($priorApproved) {
                throw new DomainException("DUPLICATE_REFUND_BLOCKED: Sales order #{$salesOrderId} has already been refunded.");
            }

            $voucher = DB::table('vouchers')->where('id', (int) $order->voucher_id)->lockForUpdate()->first();
            if (! $voucher) {
                throw new DomainException('Voucher not found for sales order.');
            }
            if ((string) $voucher->funding_type !== 'COMMERCIAL_PREPAID') {
                throw new DomainException('PROMO_REFUND_FORBIDDEN: Promotional vouchers cannot be cash-refunded.');
            }
            if ((string) $voucher->status !== 'SOLD' || $voucher->activated_at_utc !== null) {
                throw new DomainException('FULL_REFUND_INELIGIBLE: Voucher is already activated or not in SOLD state.');
            }

            $this->assertNoActiveOrUncertainSession((int) $voucher->id);

            $quota = DB::table('voucher_quotas')->where('voucher_id', (int) $voucher->id)->lockForUpdate()->first();
            if ($quota && ((int) $quota->confirmed_bytes_consumed > 0 || (int) $quota->active_bytes_reserved > 0 || (int) $quota->uncertain_bytes_locked > 0)) {
                throw new DomainException('FULL_REFUND_INELIGIBLE: Voucher has recorded or reserved usage.');
            }

            $reversalEntryId = $this->corrections->reverse(
                originalEntryId: (int) $order->journal_entry_id,
                idempotencyKey: 'je:refund:full:order:'.$salesOrderId,
                reason: "Policy-authorized voucher refund ({$reasonCode})",
                actorUserId: $actorUserId,
            );

            $now = now('UTC');
            DB::table('vouchers')->where('id', (int) $voucher->id)->update([
                'status' => 'REFUNDED',
                'updated_at' => $now,
            ]);

            DB::table('agent_voucher_inventory')->where('voucher_id', (int) $voucher->id)->update([
                'status' => 'CANCELLED',
                'updated_at' => $now,
            ]);

            $this->commissions->markReversedForSaleOrder($salesOrderId, $reversalEntryId);

            $refundedAmount = bcadd((string) $order->gross_amount, '0', 4);
            $refundId = DB::table('refund_requests')->insertGetId([
                'idempotency_key' => $idempotencyKey,
                'sales_order_id' => $salesOrderId,
                'voucher_id' => (int) $voucher->id,
                'refund_type' => 'FULL',
                'refunded_amount' => $refundedAmount,
                'status' => 'APPROVED',
                'reason_code' => $reasonCode,
                'reversal_journal_entry_id' => $reversalEntryId,
                'approved_by_user_id' => $actorUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'voucher.refund.full_approved',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'refund_request',
                targetId: (string) $refundId,
                reasonCode: $reasonCode,
                metadata: [
                    'sales_order_id' => $salesOrderId,
                    'voucher_id' => (int) $voucher->id,
                    'refunded_amount' => $refundedAmount,
                    'reversal_journal_entry_id' => $reversalEntryId,
                ],
            );

            return [
                'refund_request_id' => $refundId,
                'reversal_journal_entry_id' => $reversalEntryId,
                'refunded_amount' => $refundedAmount,
                'refund_type' => 'FULL',
            ];
        });
    }

    /**
     * Fail closed unless an explicit future owner-approved refund policy version is enabled (ADR-011).
     *
     * @return array{refund_request_id: int, adjustment_journal_entry_id: int, refunded_amount: string, refund_type: string, remaining_bytes_forfeited: int}
     */
    public function approvePartialRefund(
        int $salesOrderId,
        string $reasonCode,
        string $idempotencyKey,
        int $actorUserId,
    ): array {
        $this->assertCustomerRefundPolicyEnabled($salesOrderId, 'PARTIAL', $actorUserId);

        return DB::transaction(function () use ($salesOrderId, $reasonCode, $idempotencyKey, $actorUserId): array {
            $existingByKey = DB::table('refund_requests')->where('idempotency_key', $idempotencyKey)->first();
            if ($existingByKey) {
                return [
                    'refund_request_id' => (int) $existingByKey->id,
                    'adjustment_journal_entry_id' => (int) $existingByKey->reversal_journal_entry_id,
                    'refunded_amount' => (string) $existingByKey->refunded_amount,
                    'refund_type' => (string) $existingByKey->refund_type,
                    'remaining_bytes_forfeited' => 0,
                ];
            }

            $order = DB::table('sales_orders')->where('id', $salesOrderId)->lockForUpdate()->first();
            if (! $order) {
                throw new DomainException('Sales order not found.');
            }

            if (DB::table('refund_requests')->where('sales_order_id', $salesOrderId)->where('status', 'APPROVED')->exists()) {
                throw new DomainException("DUPLICATE_REFUND_BLOCKED: Sales order #{$salesOrderId} already has an approved refund.");
            }

            $voucher = DB::table('vouchers')->where('id', (int) $order->voucher_id)->lockForUpdate()->first();
            if (! $voucher || (string) $voucher->funding_type !== 'COMMERCIAL_PREPAID') {
                throw new DomainException('PARTIAL_REFUND_INELIGIBLE: Only COMMERCIAL_PREPAID vouchers support partial refunds.');
            }
            if (! in_array((string) $voucher->status, ['ACTIVE', 'SUSPENDED'], true)) {
                throw new DomainException("PARTIAL_REFUND_INELIGIBLE: Voucher must be ACTIVE or SUSPENDED for partial refund (current: {$voucher->status}).");
            }

            $this->assertNoActiveOrUncertainSession((int) $voucher->id);

            $quota = DB::table('voucher_quotas')->where('voucher_id', (int) $voucher->id)->lockForUpdate()->first();
            if (! $quota) {
                throw new DomainException('Voucher quota row not found.');
            }
            if ((int) $quota->active_bytes_reserved > 0 || (int) $quota->uncertain_bytes_locked > 0) {
                throw new DomainException('ACTIVE_RESERVATION_BLOCKS_REFUND: Active or uncertain quota reservations must be reconciled before partial refund.');
            }

            $totalGranted = (int) $quota->total_bytes_granted;
            $consumed = (int) $quota->confirmed_bytes_consumed;
            $remainingBytes = max(0, $totalGranted - $consumed);
            if ($totalGranted <= 0 || $remainingBytes <= 0) {
                throw new DomainException('NO_REMAINING_VALUE_FOR_REFUND: Voucher quota is fully consumed.');
            }

            $exactRefund = bcdiv(
                bcmul((string) $order->gross_amount, (string) $remainingBytes, 12),
                (string) $totalGranted,
                12,
            );
            $refundAmount = $this->money->roundDecimal($exactRefund, 4, MoneyCalculatorService::ROUND_HALF_UP);
            if (bccomp($refundAmount, '0.0000', 4) <= 0) {
                throw new DomainException('NO_REMAINING_VALUE_FOR_REFUND: Computed pro-rata refund amount is zero.');
            }

            $currency = (string) $order->currency_code;
            $deferredLiabilityId = $this->ledger->ensureAccount(
                code: "LIABILITY:DEFERRED_VOUCHER_LIABILITY:{$currency}",
                name: "Deferred Prepaid Voucher Liability ({$currency})",
                accountType: 'LIABILITY',
                ownerType: 'PLATFORM',
                ownerId: null,
                currencyCode: $currency,
            );

            $agentId = $order->agent_id !== null ? (int) $order->agent_id : null;
            $refundCreditAccountId = $this->ledger->ensureAccount(
                code: $agentId !== null ? "ASSET:AGENT_RECEIVABLE:{$agentId}:{$currency}" : "ASSET:PLATFORM_CASH:{$currency}",
                name: $agentId !== null ? "Agent #{$agentId} Receivable ({$currency})" : "Platform Cash ({$currency})",
                accountType: 'ASSET',
                ownerType: $agentId !== null ? 'AGENT' : 'PLATFORM',
                ownerId: $agentId,
                currencyCode: $currency,
            );

            $adjustmentLines = [
                ['account_id' => $deferredLiabilityId, 'debit' => $refundAmount],
                ['account_id' => $refundCreditAccountId, 'credit' => $refundAmount],
            ];

            $earnedCommission = $agentId !== null
                ? DB::table('agent_commission_records')
                    ->where('sales_order_id', $salesOrderId)
                    ->where('status', 'EARNED')
                    ->lockForUpdate()
                    ->first()
                : null;
            $commissionReversalAmount = '0.0000';
            if ($earnedCommission !== null && bccomp((string) $earnedCommission->commission_amount, '0.0000', 4) > 0) {
                $commissionReversalAmount = bcdiv(
                    bcmul((string) $earnedCommission->commission_amount, (string) $remainingBytes, 8),
                    (string) $totalGranted,
                    4,
                );
                if (bccomp($commissionReversalAmount, '0.0000', 4) > 0) {
                    $commPayableId = $this->ledger->ensureAccount(
                        code: "LIABILITY:AGENT_COMMISSION_PAYABLE:{$agentId}:{$currency}",
                        name: "Agent #{$agentId} Commission Payable ({$currency})",
                        accountType: 'LIABILITY',
                        ownerType: 'AGENT',
                        ownerId: $agentId,
                        currencyCode: $currency,
                    );
                    $commExpenseId = $this->ledger->ensureAccount(
                        code: "EXPENSE:AGENT_COMMISSION:{$currency}",
                        name: "Agent Commission Expense ({$currency})",
                        accountType: 'EXPENSE',
                        ownerType: 'PLATFORM',
                        ownerId: null,
                        currencyCode: $currency,
                    );
                    $adjustmentLines[] = ['account_id' => $commPayableId, 'debit' => $commissionReversalAmount];
                    $adjustmentLines[] = ['account_id' => $commExpenseId, 'credit' => $commissionReversalAmount];
                }
            }

            $adjustmentEntryId = $this->corrections->adjust(
                originalEntryId: (int) $order->journal_entry_id,
                idempotencyKey: 'je:refund:partial:order:'.$salesOrderId,
                reason: "Policy-authorized partial pro-rata voucher refund ({$reasonCode}; {$remainingBytes}/{$totalGranted} bytes unused)",
                adjustmentLines: $adjustmentLines,
                actorUserId: $actorUserId,
            );

            if ($earnedCommission !== null && bccomp($commissionReversalAmount, '0.0000', 4) > 0) {
                $remainingCommission = bcsub((string) $earnedCommission->commission_amount, $commissionReversalAmount, 4);
                DB::table('agent_commission_records')->where('id', (int) $earnedCommission->id)->update([
                    'commission_amount' => bccomp($remainingCommission, '0.0000', 4) > 0 ? $remainingCommission : '0.0000',
                    'status' => bccomp($remainingCommission, '0.0000', 4) > 0 ? 'EARNED' : 'REVERSED',
                    'reversal_journal_entry_id' => $adjustmentEntryId,
                    'updated_at' => now('UTC'),
                ]);
            }

            $now = now('UTC');
            DB::table('voucher_quotas')->where('voucher_id', (int) $voucher->id)->update([
                'total_bytes_granted' => $consumed,
                'total_seconds_granted' => (int) $quota->confirmed_seconds_consumed,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);

            DB::table('vouchers')->where('id', (int) $voucher->id)->update([
                'status' => 'CANCELLED',
                'updated_at' => $now,
            ]);

            $refundId = DB::table('refund_requests')->insertGetId([
                'idempotency_key' => $idempotencyKey,
                'sales_order_id' => $salesOrderId,
                'voucher_id' => (int) $voucher->id,
                'refund_type' => 'PARTIAL',
                'refunded_amount' => $refundAmount,
                'status' => 'APPROVED',
                'reason_code' => $reasonCode,
                'reversal_journal_entry_id' => $adjustmentEntryId,
                'approved_by_user_id' => $actorUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'voucher.refund.partial_approved',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'refund_request',
                targetId: (string) $refundId,
                reasonCode: $reasonCode,
                metadata: [
                    'sales_order_id' => $salesOrderId,
                    'voucher_id' => (int) $voucher->id,
                    'refunded_amount' => $refundAmount,
                    'remaining_bytes_forfeited' => $remainingBytes,
                    'adjustment_journal_entry_id' => $adjustmentEntryId,
                ],
            );

            return [
                'refund_request_id' => $refundId,
                'adjustment_journal_entry_id' => $adjustmentEntryId,
                'refunded_amount' => $refundAmount,
                'refund_type' => 'PARTIAL',
                'remaining_bytes_forfeited' => $remainingBytes,
            ];
        });
    }

    /**
     * Authorized voucher cancellation: access-state operation only (ADR-011).
     * Resolves/checks grants safely, preserves accepted usage and accounting,
     * and NEVER creates a cash repayment or bills unused quota.
     */
    public function cancelVoucherSafely(int $voucherId, string $reasonCode, int $actorUserId): void
    {
        DB::transaction(function () use ($voucherId, $reasonCode, $actorUserId): void {
            $voucher = DB::table('vouchers')->where('id', $voucherId)->lockForUpdate()->first();
            if (! $voucher) {
                throw new DomainException("Voucher #{$voucherId} not found.");
            }
            if ((string) $voucher->status === 'CANCELLED') {
                return;
            }

            $this->assertNoActiveOrUncertainSession($voucherId);

            $now = now('UTC');
            DB::table('vouchers')->where('id', $voucherId)->update([
                'status' => 'CANCELLED',
                'updated_at' => $now,
            ]);

            DB::table('agent_voucher_inventory')
                ->where('voucher_id', $voucherId)
                ->where('status', 'ALLOCATED')
                ->update(['status' => 'CANCELLED', 'updated_at' => $now]);

            $this->audit->record(
                action: 'voucher.cancelled_safely',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'voucher',
                targetId: (string) $voucherId,
                reasonCode: $reasonCode,
                metadata: [
                    'previous_status' => (string) $voucher->status,
                    'cash_repayment_created' => false,
                    'unused_quota_billed' => false,
                ],
            );
        });
    }

    private function assertCustomerRefundPolicyEnabled(int $salesOrderId, string $refundType, int $actorUserId): void
    {
        if (! (bool) config('wifi_roam.commercial_policy.allow_customer_refunds', false)) {
            $this->audit->record(
                action: 'voucher.refund.denied_by_policy',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'sales_order',
                targetId: (string) $salesOrderId,
                reasonCode: 'CUSTOMER_REFUND_DISABLED_BY_POLICY',
                metadata: ['attempted_refund_type' => $refundType],
            );

            throw new DomainException(
                'CUSTOMER_REFUND_DISABLED_BY_POLICY: ADR-011 prohibits ordinary customer refunds for unused or partly used vouchers. Use authorized access-state cancellation or linked financial journal corrections for erroneous entries.'
            );
        }
    }

    private function assertNoActiveOrUncertainSession(int $voucherId): void
    {
        $hasLiveSession = DB::table('roaming_sessions')
            ->where('voucher_id', $voucherId)
            ->whereIn('state', ['AUTHORIZED', 'ACTIVE', 'DISCONNECTING', 'UNCERTAIN'])
            ->exists();

        if ($hasLiveSession) {
            throw new DomainException("ACTIVE_SESSION_BLOCKS_CANCELLATION: Voucher #{$voucherId} has an active or uncertain roaming session that must be closed/reconciled first.");
        }
    }
}
