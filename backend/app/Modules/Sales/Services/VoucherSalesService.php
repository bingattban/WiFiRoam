<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Vouchers\Services\VoucherBatchFundingService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class VoucherSalesService
{
    public function __construct(
        private readonly DoubleEntryLedgerService $ledger,
        private readonly AuditLogger $audit,
        private readonly AgentManagerService $agents,
        private readonly AgentCommissionService $commissions,
    ) {}

    /**
     * Sell a GENERATED COMMERCIAL_PREPAID voucher through the single funded ledger path (Phases 11, 16.9, 18.2-18.3).
     * Never activates validity (activated_at_utc and expires_at_utc stay null until first verified network use, A16).
     */
    public function sellVoucher(
        int $voucherId,
        ?int $agentId,
        string $idempotencyKey,
        int $actorUserId,
        ?string $saleReference = null,
        ?string $paymentReference = null,
        string $paymentMethod = 'CASH',
        ?string $batchSaleReference = null,
        bool $requireAllocatedInventory = false,
        ?string $externalSourceReference = null,
    ): int {
        // This operation records an already completed external event; it never collects payment.
        $externalSourceReference = trim($externalSourceReference ?? '');
        if ($externalSourceReference === '' || mb_strlen($externalSourceReference) > 128) {
            throw new DomainException('EXTERNAL_SALE_EVIDENCE_REQUIRED: A real external sale source reference is required.');
        }
        $paymentMethod = strtoupper(trim($paymentMethod));
        if (in_array($paymentMethod, ['CASH', 'BANK_TRANSFER', 'MOBILE_MONEY', 'WALLET'], true) === false) {
            throw new DomainException('INVALID_EXTERNAL_PAYMENT_METHOD: Select the method used outside the platform.');
        }
        if ($paymentMethod !== 'CASH' && trim($paymentReference ?? '') === '') {
            throw new DomainException('EXTERNAL_PAYMENT_REFERENCE_REQUIRED: Non-cash external payments require their payment reference.');
        }

        return DB::transaction(function () use (
            $voucherId,
            $agentId,
            $idempotencyKey,
            $actorUserId,
            $saleReference,
            $paymentReference,
            $paymentMethod,
            $batchSaleReference,
            $requireAllocatedInventory,
            $externalSourceReference
        ): int {
            VoucherBatchFundingService::lockTariffFundingPolicy();
            $existing = DB::table('sales_orders')->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                $existingIdentity = [
                    (int) $existing->voucher_id,
                    $existing->agent_id !== null ? (int) $existing->agent_id : null,
                    (string) $existing->external_source_reference,
                    (string) $existing->payment_method,
                    trim((string) $existing->payment_reference),
                    trim((string) $existing->sale_reference),
                ];
                $requestedIdentity = [
                    $voucherId,
                    $agentId,
                    $externalSourceReference,
                    $paymentMethod,
                    trim($paymentReference ?? ''),
                    trim($saleReference ?? ''),
                ];
                if ($existingIdentity !== $requestedIdentity) {
                    throw new DomainException('SALE_IDEMPOTENCY_CONFLICT: This key belongs to a different external sale event.');
                }

                return (int) $existing->id;
            }

            if ($paymentReference !== null && trim($paymentReference) !== '') {
                $dupPay = DB::table('sales_orders')->where('payment_reference', trim($paymentReference))->first();
                if ($dupPay) {
                    throw new DomainException("DUPLICATE_PAYMENT_REFERENCE: Payment reference '{$paymentReference}' is already recorded on sales order #{$dupPay->id}.");
                }
            }

            if ($saleReference !== null && trim($saleReference) !== '') {
                $dupSale = DB::table('sales_orders')->where('sale_reference', trim($saleReference))->first();
                if ($dupSale) {
                    throw new DomainException("DUPLICATE_SALE_REFERENCE: Sale reference '{$saleReference}' is already recorded on sales order #{$dupSale->id}.");
                }
            }

            $dupExt = DB::table('sales_orders')->where('external_source_reference', $externalSourceReference)->first();
            if ($dupExt) {
                throw new DomainException("DUPLICATE_EXTERNAL_SOURCE_REFERENCE: External source reference '{$externalSourceReference}' is already recorded on sales order #{$dupExt->id}.");
            }

            $voucher = DB::table('vouchers')->where('id', $voucherId)->lockForUpdate()->first();
            if (! $voucher) {
                throw new DomainException('Voucher not found.');
            }
            if (DB::table('voucher_batch_funding_approvals')
                ->where('batch_id', $voucher->batch_id)
                ->orWhereIn('external_reference', array_filter([$externalSourceReference, $paymentReference, $saleReference]))
                ->exists()) {
                throw new DomainException('Stock funding already recorded; duplicate commercial funding is prohibited.');
            }
            if ((string) $voucher->funding_type !== 'COMMERCIAL_PREPAID') {
                throw new DomainException("Voucher #{$voucherId} has funding_type {$voucher->funding_type} and cannot be sold commercially.");
            }
            if ($voucher->status !== 'GENERATED') {
                throw new DomainException("Voucher must be GENERATED to be sold (current: {$voucher->status}).");
            }
            if (($voucher->customer_allocated_at_utc ?? null) !== null
                || DB::table('customer_card_purchases')->where('voucher_id', $voucherId)->exists()) {
                throw new DomainException("VOUCHER_ALREADY_PURCHASED_BY_CUSTOMER: Voucher #{$voucherId} has already been allocated to a customer purchase.");
            }
            if ((bool) ($voucher->customer_purchase_approved ?? false)) {
                throw new DomainException("VOUCHER_RESERVED_FOR_CUSTOMER_INVENTORY: Voucher #{$voucherId} is approved for customer purchasing inventory and cannot be sold externally.");
            }

            $version = DB::table('package_versions')->where('id', $voucher->package_version_id)->first();
            if (! $version) {
                throw new DomainException('Package version not found.');
            }

            $packageModel = strtoupper((string) ($version->package_model ?? 'DATA_ONLY'));
            if (in_array($packageModel, ['TIME_ONLY', 'DATA_UNLIMITED'], true) && ! (bool) config('wifi_roam.commercial_policy.allow_deferred_package_models', false)) {
                throw new DomainException(
                    "DEFERRED_PACKAGE_MODEL_SALE_BLOCKED: Package model {$packageModel} is deferred and disabled by default under ADR-012."
                );
            }

            $inventory = DB::table('agent_voucher_inventory')->where('voucher_id', $voucherId)->lockForUpdate()->first();
            if ($inventory === null && $agentId !== null && $requireAllocatedInventory) {
                throw new DomainException("VOUCHER_NOT_ALLOCATED_TO_AGENT: Voucher #{$voucherId} is not allocated to agent #{$agentId}.");
            }
            if ($inventory !== null) {
                if ((string) $inventory->status !== 'ALLOCATED') {
                    throw new DomainException("Voucher #{$voucherId} inventory state is {$inventory->status} and cannot be sold.");
                }
                if ($agentId === null || (int) $inventory->agent_id !== $agentId) {
                    throw new DomainException("VOUCHER_ALLOCATED_TO_ANOTHER_AGENT: Voucher #{$voucherId} is exclusively allocated to agent #{$inventory->agent_id}.");
                }
            }

            $grossAmount = bcadd((string) $version->list_price, '0', 4);
            $currency = (string) $version->currency_code;
            $nowUtc = Carbon::now('UTC');

            $commissionRule = null;
            $commissionAmount = '0.0000';
            if ($agentId !== null) {
                $this->agents->assertCanSellPackage($agentId, (int) $version->package_id);

                $ts = $nowUtc->format('Y-m-d H:i:s.u');
                $packageId = (int) $version->package_id;
                $commissionRule = DB::table('commission_rule_versions')
                    ->where('scope_type', 'AGENT_COMMISSION')
                    ->where('currency_code', $currency)
                    ->where(function ($q) use ($agentId): void {
                        $q->where('agent_id', $agentId)->orWhereNull('agent_id');
                    })
                    ->where(function ($q) use ($packageId): void {
                        $q->where('package_id', $packageId)->orWhereNull('package_id');
                    })
                    ->where('effective_from_utc', '<=', $ts)
                    ->where(function ($q) use ($ts): void {
                        $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $ts);
                    })
                    ->orderByRaw('agent_id IS NULL ASC, package_id IS NULL ASC')
                    ->orderByDesc('id')
                    ->first();

                // Resolve the effective agreement before checking its entitlement trigger.
                // A more specific usage-based rule must not fall back to a sale-based rule.
                if ($commissionRule && $commissionRule->commission_basis !== 'EXTERNAL_SALE') {
                    $commissionRule = null;
                }

                if ($commissionRule) {
                    $pctPart = bcdiv(bcmul($grossAmount, (string) $commissionRule->rate_percent, 8), '100', 4);
                    $commissionAmount = bcadd($pctPart, (string) $commissionRule->fixed_amount, 4);
                }
            }

            $cashOrReceivableCode = $agentId !== null
                ? "ASSET:AGENT_RECEIVABLE:{$agentId}:{$currency}"
                : "ASSET:PLATFORM_CASH:{$currency}";
            $cashAccountId = $this->ledger->ensureAccount(
                code: $cashOrReceivableCode,
                name: $agentId !== null ? "Agent #{$agentId} Receivable ({$currency})" : "Platform Cash ({$currency})",
                accountType: 'ASSET',
                ownerType: $agentId !== null ? 'AGENT' : 'PLATFORM',
                ownerId: $agentId,
                currencyCode: $currency,
            );

            $deferredLiabilityId = $this->ledger->ensureAccount(
                code: "LIABILITY:DEFERRED_VOUCHER_LIABILITY:{$currency}",
                name: "Deferred Prepaid Voucher Liability ({$currency})",
                accountType: 'LIABILITY',
                ownerType: 'PLATFORM',
                ownerId: null,
                currencyCode: $currency,
            );

            $lines = [
                ['account_id' => $cashAccountId, 'debit' => $grossAmount],
                ['account_id' => $deferredLiabilityId, 'credit' => $grossAmount],
            ];

            if ($agentId !== null && bccomp($commissionAmount, '0.0000', 4) > 0) {
                $commExpenseId = $this->ledger->ensureAccount(
                    code: "EXPENSE:AGENT_COMMISSION:{$currency}",
                    name: "Agent Sales Commission Expense ({$currency})",
                    accountType: 'EXPENSE',
                    ownerType: 'PLATFORM',
                    ownerId: null,
                    currencyCode: $currency,
                );
                $commPayableId = $this->ledger->ensureAccount(
                    code: "LIABILITY:AGENT_COMMISSION_PAYABLE:{$agentId}:{$currency}",
                    name: "Agent #{$agentId} Commission Payable ({$currency})",
                    accountType: 'LIABILITY',
                    ownerType: 'AGENT',
                    ownerId: $agentId,
                    currencyCode: $currency,
                );
                $lines[] = ['account_id' => $commExpenseId, 'debit' => $commissionAmount];
                $lines[] = ['account_id' => $commPayableId, 'credit' => $commissionAmount];
            }

            $journalEntryId = $this->ledger->postEntry(
                idempotencyKey: 'je:sale:'.$idempotencyKey,
                eventType: 'VOUCHER_SALE',
                referenceType: 'voucher',
                referenceId: (string) $voucherId,
                description: "Sale of voucher #{$voucherId} ({$grossAmount} {$currency})",
                lines: $lines,
                currencyCode: $currency,
                createdByUserId: $actorUserId,
                postedAtUtc: $nowUtc,
            );

            $soldTs = $nowUtc->format('Y-m-d H:i:s.u');
            DB::table('vouchers')->where('id', $voucherId)->update([
                'status' => 'SOLD',
                'sold_at_utc' => $soldTs,
                'updated_at' => $nowUtc,
            ]);

            if ($inventory !== null) {
                DB::table('agent_voucher_inventory')->where('id', (int) $inventory->id)->update([
                    'status' => 'SOLD',
                    'sold_at_utc' => $soldTs,
                    'updated_at' => $nowUtc,
                ]);
            }

            $orderId = DB::table('sales_orders')->insertGetId([
                'idempotency_key' => $idempotencyKey,
                'sale_reference' => $saleReference !== null && trim($saleReference) !== '' ? trim($saleReference) : null,
                'external_source_reference' => $externalSourceReference,
                'payment_reference' => $paymentReference !== null && trim($paymentReference) !== '' ? trim($paymentReference) : null,
                'payment_method' => strtoupper(trim($paymentMethod)) !== '' ? strtoupper(trim($paymentMethod)) : 'CASH',
                'batch_sale_reference' => $batchSaleReference !== null && trim($batchSaleReference) !== '' ? trim($batchSaleReference) : null,
                'agent_id' => $agentId,
                'voucher_id' => $voucherId,
                'gross_amount' => $grossAmount,
                'commission_amount' => $commissionAmount,
                'currency_code' => $currency,
                'commission_rule_version_id' => $commissionRule?->id,
                'journal_entry_id' => $journalEntryId,
                'sold_at_utc' => $soldTs,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            if ($agentId !== null && bccomp($commissionAmount, '0.0000', 4) > 0) {
                $this->commissions->recordEarnedCommission(
                    salesOrderId: $orderId,
                    agentId: $agentId,
                    commissionRuleVersionId: $commissionRule !== null ? (int) $commissionRule->id : null,
                    grossSaleAmount: $grossAmount,
                    commissionAmount: $commissionAmount,
                    currencyCode: $currency,
                    journalEntryId: $journalEntryId,
                );
            }

            $this->audit->record(
                action: 'voucher.sold',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'sales_order',
                targetId: (string) $orderId,
                metadata: [
                    'voucher_id' => $voucherId,
                    'agent_id' => $agentId,
                    'gross_amount' => $grossAmount,
                    'commission_amount' => $commissionAmount,
                    'sale_reference' => $saleReference,
                    'external_source_reference' => $externalSourceReference,
                    'payment_reference' => $paymentReference,
                    'batch_sale_reference' => $batchSaleReference,
                ],
            );

            return $orderId;
        });
    }

    /**
     * Atomically sell a batch of vouchers through the single funded sellVoucher() path (Phase 18.2-18.3).
     *
     * @param  list<int>  $voucherIds
     * @param  array<int, string>  $externalSourceReferences
     * @return array{batch_sale_reference: string, sales_order_ids: list<int>, voucher_count: int}
     */
    public function sellVoucherBatch(
        array $voucherIds,
        ?int $agentId,
        string $batchIdempotencyKey,
        int $actorUserId,
        ?string $batchPaymentReference = null,
        string $paymentMethod = 'CASH',
        array $externalSourceReferences = [],
    ): array {
        $uniqueIds = array_values(array_unique(array_map(static fn (int $id): int => $id, $voucherIds)));
        if ($uniqueIds === []) {
            throw new DomainException('Batch sale requires at least one voucher ID.');
        }

        return DB::transaction(function () use ($uniqueIds, $agentId, $batchIdempotencyKey, $actorUserId, $batchPaymentReference, $paymentMethod, $externalSourceReferences): array {
            $orderIds = [];
            foreach ($uniqueIds as $index => $voucherId) {
                $itemKey = "{$batchIdempotencyKey}:v:{$voucherId}";
                $itemPayRef = $batchPaymentReference !== null && trim($batchPaymentReference) !== ''
                    ? trim($batchPaymentReference).'-'.($index + 1)
                    : null;

                $orderIds[] = $this->sellVoucher(
                    voucherId: $voucherId,
                    agentId: $agentId,
                    idempotencyKey: $itemKey,
                    actorUserId: $actorUserId,
                    paymentReference: $itemPayRef,
                    paymentMethod: $paymentMethod,
                    batchSaleReference: $batchIdempotencyKey,
                    externalSourceReference: $externalSourceReferences[$voucherId] ?? null,
                );
            }

            return [
                'batch_sale_reference' => $batchIdempotencyKey,
                'sales_order_ids' => $orderIds,
                'voucher_count' => count($orderIds),
            ];
        });
    }

    /**
     * Policy-gated refund for an unactivated, unconsumed sold voucher via linked reversal journal entry (ADR-011 / A30).
     * Fails closed by default unless an explicit owner-approved commercial refund policy version is enabled.
     */
    public function approveRefund(int $salesOrderId, string $reasonCode, int $actorUserId): int
    {
        if (! (bool) config('wifi_roam.commercial_policy.allow_customer_refunds', false)) {
            $this->audit->record(
                action: 'voucher.refund.denied_by_policy',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'sales_order',
                targetId: (string) $salesOrderId,
                reasonCode: 'CUSTOMER_REFUND_DISABLED_BY_POLICY',
                metadata: ['attempted_reason_code' => $reasonCode],
            );

            throw new DomainException(
                'CUSTOMER_REFUND_DISABLED_BY_POLICY: ADR-011 prohibits ordinary customer refunds. Use authorized access-state cancellation or linked financial journal corrections.'
            );
        }

        return DB::transaction(function () use ($salesOrderId, $reasonCode, $actorUserId): int {
            $order = DB::table('sales_orders')->where('id', $salesOrderId)->lockForUpdate()->first();
            if (! $order) {
                throw new DomainException('Sales order not found.');
            }

            $voucher = DB::table('vouchers')->where('id', $order->voucher_id)->lockForUpdate()->first();
            if ($voucher->status !== 'SOLD' || $voucher->activated_at_utc !== null) {
                throw new DomainException('Cannot refund a voucher that has already been activated or is not SOLD.');
            }

            $quota = DB::table('voucher_quotas')->where('voucher_id', $voucher->id)->first();
            if ($quota && ((int) $quota->confirmed_bytes_consumed > 0 || (int) $quota->active_bytes_reserved > 0)) {
                throw new DomainException('Cannot refund a voucher with recorded or reserved usage.');
            }

            $reversalEntryId = $this->ledger->reverseEntry(
                originalEntryId: (int) $order->journal_entry_id,
                idempotencyKey: 'je:refund:order:'.$salesOrderId,
                reason: "Voucher refund ({$reasonCode})",
                actorUserId: $actorUserId,
            );

            $nowUtc = now('UTC');
            DB::table('vouchers')->where('id', $voucher->id)->update([
                'status' => 'REFUNDED',
                'updated_at' => $nowUtc,
            ]);

            $this->commissions->markReversedForSaleOrder($salesOrderId, $reversalEntryId);

            $refundId = DB::table('refund_requests')->insertGetId([
                'sales_order_id' => $salesOrderId,
                'voucher_id' => $voucher->id,
                'status' => 'APPROVED',
                'reason_code' => $reasonCode,
                'reversal_journal_entry_id' => $reversalEntryId,
                'approved_by_user_id' => $actorUserId,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            $this->audit->record(
                action: 'voucher.refunded',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'refund_request',
                targetId: (string) $refundId,
                reasonCode: $reasonCode,
                metadata: ['sales_order_id' => $salesOrderId, 'reversal_journal_entry_id' => $reversalEntryId],
            );

            return $refundId;
        });
    }
}
