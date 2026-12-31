<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Sales\Services\VoucherSalesService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Atomic Funded Sale/Issue & Sponsored-Budget Ledger Path (Phase 16.9 / A24, A29).
 * Connects Phase 11.8 funding eligibility to immutable balanced ledger postings so that:
 * - Over-budget or failed ledger postings roll back atomically and cannot enable a grant.
 * - Duplicate event keys never double-post a sale or promotional grant.
 * - Issuing/selling a voucher NEVER activates its validity window (activated_at_utc stays null).
 */
final class FundedIssuanceService
{
    public function __construct(
        private readonly VoucherSalesService $sales,
        private readonly ChartOfAccountsService $chart,
        private readonly DoubleEntryLedgerService $ledger,
    ) {}

    /**
     * Build a deterministic journal idempotency key for promotional grants that always fits VARCHAR(128).
     */
    public static function buildPromotionalGrantJournalKey(string $idempotencyKey): string
    {
        $trimmed = trim($idempotencyKey);
        if ($trimmed === '' || mb_strlen($trimmed) > 128) {
            throw new DomainException('INVALID_IDEMPOTENCY_KEY: Promotional grant idempotency_key (1-128 chars) is required.');
        }

        $candidate = 'je:promo_grant:'.$trimmed;

        return strlen($candidate) <= 128
            ? $candidate
            : 'je:promo_grant_v2:'.hash('sha256', $trimmed);
    }

    /**
     * Verify that an existing promotional grant journal entry matches the exact replayed voucher and budget.
     * Fails closed on same-key / different-payload collisions.
     */
    public static function assertPromotionalGrantReplayMatches(
        object $existingEntry,
        int $voucherId,
        int $promotionalBudgetId,
    ): void {
        $existingMetadata = is_string($existingEntry->audit_metadata_json ?? null)
            ? json_decode((string) $existingEntry->audit_metadata_json, true)
            : null;
        $recordedBudgetId = is_array($existingMetadata) && isset($existingMetadata['promotional_budget_id'])
            ? (int) $existingMetadata['promotional_budget_id']
            : null;

        if ((string) ($existingEntry->event_type ?? '') !== 'PROMO_FUNDING_ISSUE'
            || (string) ($existingEntry->reference_type ?? '') !== 'voucher_promo_grant'
            || (string) ($existingEntry->reference_id ?? '') !== (string) $voucherId
            || $recordedBudgetId !== $promotionalBudgetId) {
            throw new DomainException(
                'PROMO_GRANT_IDEMPOTENCY_CONFLICT: This idempotency key was already used for a different promotional grant.'
            );
        }
    }

    /**
     * Atomically sell/issue a COMMERCIAL_PREPAID voucher with a balanced ledger entry.
     *
     * @return array{sales_order_id: int, journal_entry_id: int, voucher_id: int, status: string}
     */
    public function issueFundedCommercialSale(
        int $voucherId,
        string $idempotencyKey,
        int $actorUserId,
        ?int $agentId = null,
        ?string $saleReference = null,
        ?string $paymentReference = null,
        string $paymentMethod = 'CASH',
        ?string $externalSourceReference = null,
    ): array {
        $voucher = DB::table('vouchers')->where('id', $voucherId)->first();
        if (! $voucher) {
            throw new DomainException('Voucher not found.');
        }
        if ((string) $voucher->funding_type !== 'COMMERCIAL_PREPAID') {
            throw new DomainException("Expected COMMERCIAL_PREPAID voucher, got {$voucher->funding_type}.");
        }

        $salesOrderId = $this->sales->sellVoucher(
            voucherId: $voucherId,
            agentId: $agentId,
            idempotencyKey: $idempotencyKey,
            actorUserId: $actorUserId,
            saleReference: $saleReference,
            paymentReference: $paymentReference,
            paymentMethod: $paymentMethod,
            externalSourceReference: $externalSourceReference,
        );

        $order = DB::table('sales_orders')->where('id', $salesOrderId)->first();

        return [
            'sales_order_id' => $salesOrderId,
            'journal_entry_id' => (int) $order->journal_entry_id,
            'voucher_id' => $voucherId,
            'status' => 'SOLD',
        ];
    }

    /**
     * Atomically fund and issue a PROMO_PLATFORM or PROMO_PARTNER voucher against an active
     * promotional_budget cap with a balanced ledger entry. Rolls back completely on over-budget or posting failure.
     *
     * @return array{journal_entry_id: int, promotional_budget_id: int, voucher_id: int, funded_amount: string, status: string}
     */
    public function issueFundedPromotionalGrant(
        int $voucherId,
        int $promotionalBudgetId,
        string $idempotencyKey,
        int $actorUserId,
        ?int $accountingPeriodId = null,
    ): array {
        $journalKey = self::buildPromotionalGrantJournalKey($idempotencyKey);

        return DB::transaction(function () use (
            $voucherId,
            $promotionalBudgetId,
            $journalKey,
            $actorUserId,
            $accountingPeriodId
        ): array {
            $existingEntry = DB::table('journal_entries')
                ->where('idempotency_key', $journalKey)
                ->sharedLock()
                ->first();
            if ($existingEntry) {
                self::assertPromotionalGrantReplayMatches($existingEntry, $voucherId, $promotionalBudgetId);

                $v = DB::table('vouchers')->where('id', $voucherId)->sharedLock()->first();
                if (! $v) {
                    throw new DomainException('Voucher not found.');
                }
                $version = DB::table('package_versions')->where('id', $v->package_version_id)->sharedLock()->first();
                if (! $version) {
                    throw new DomainException('Package version not found.');
                }

                return [
                    'journal_entry_id' => (int) $existingEntry->id,
                    'promotional_budget_id' => $promotionalBudgetId,
                    'voucher_id' => $voucherId,
                    'funded_amount' => bcadd((string) $version->list_price, '0', 4),
                    'status' => (string) $v->status,
                ];
            }

            $voucher = DB::table('vouchers')->where('id', $voucherId)->lockForUpdate()->first();
            if (! $voucher) {
                throw new DomainException('Voucher not found.');
            }
            if (! in_array((string) $voucher->funding_type, ['PROMO_PLATFORM', 'PROMO_PARTNER'], true)) {
                throw new DomainException("Voucher #{$voucherId} is not a promotional voucher ({$voucher->funding_type}).");
            }
            if ((string) $voucher->status !== 'GENERATED') {
                throw new DomainException("Promotional voucher must be GENERATED to be funded/issued (current: {$voucher->status}).");
            }

            $version = DB::table('package_versions')->where('id', $voucher->package_version_id)->first();
            if (! $version) {
                throw new DomainException('Package version not found.');
            }

            $packageModel = strtoupper((string) ($version->package_model ?? 'DATA_ONLY'));
            if (in_array($packageModel, ['TIME_ONLY', 'DATA_UNLIMITED'], true) && ! (bool) config('wifi_roam.commercial_policy.allow_deferred_package_models', false)) {
                throw new DomainException(
                    "DEFERRED_PACKAGE_MODEL_ISSUANCE_BLOCKED: Package model {$packageModel} is deferred and disabled by default under ADR-012."
                );
            }

            $grantAmount = new MoneyAmount(bcadd((string) $version->list_price, '0', 4), (string) $version->currency_code);
            if (bccomp($grantAmount->amount, '0.0000', 4) <= 0) {
                throw new DomainException('Promotional grant funding amount must be strictly positive.');
            }

            $budget = DB::table('promotional_budgets')
                ->where('id', $promotionalBudgetId)
                ->lockForUpdate()
                ->first();

            if (! $budget || (string) $budget->status !== 'ACTIVE') {
                throw new DomainException('Active promotional budget not found.');
            }
            if ((string) $budget->currency_code !== $grantAmount->currency) {
                throw new DomainException("Promotional budget currency ({$budget->currency_code}) does not match package currency ({$grantAmount->currency}).");
            }
            if ((string) $voucher->funding_type === 'PROMO_PARTNER' && ! $budget->sponsor_partner_id) {
                throw new DomainException('Partner-sponsored promotional grant requires a budget linked to sponsor_partner_id.');
            }

            $newReserved = bcadd((string) $budget->reserved_amount, $grantAmount->amount, 4);
            $projectedCommitted = bcadd($newReserved, (string) $budget->consumed_amount, 4);
            if (bccomp($projectedCommitted, (string) $budget->total_budget_amount, 4) > 0) {
                throw new DomainException('PROMOTIONAL_BUDGET_CAP_EXCEEDED: Insufficient promotional budget cap.');
            }

            $accounts = $this->chart->bootstrapPlatformChart($grantAmount->currency);
            $debitAccountId = $accounts['promo_costs_expense'];
            if ((string) $voucher->funding_type === 'PROMO_PARTNER' && $budget->sponsor_partner_id) {
                $debitAccountId = $this->chart->ensureAccount(
                    code: "1300-PARTNER-PROMO-SPONSOR-{$budget->sponsor_partner_id}-{$grantAmount->currency}",
                    name: "Partner #{$budget->sponsor_partner_id} Promo Sponsor Receivable ({$grantAmount->currency})",
                    accountType: 'ASSET',
                    ownerType: 'PARTNER',
                    ownerId: (int) $budget->sponsor_partner_id,
                    currencyCode: $grantAmount->currency,
                );
            }

            $nowUtc = Carbon::now('UTC');

            $journalEntryId = $this->ledger->postEntry(
                idempotencyKey: $journalKey,
                eventType: 'PROMO_FUNDING_ISSUE',
                referenceType: 'voucher_promo_grant',
                referenceId: (string) $voucherId,
                description: "Funded promotional grant for voucher #{$voucherId} from budget #{$promotionalBudgetId}",
                lines: [
                    ['account_id' => $debitAccountId, 'debit' => $grantAmount->amount],
                    ['account_id' => $accounts['unconsumed_promo_obligations'], 'credit' => $grantAmount->amount],
                ],
                accountingPeriodId: $accountingPeriodId,
                currencyCode: $grantAmount->currency,
                createdByUserId: $actorUserId,
                postedAtUtc: $nowUtc,
                auditMetadata: [
                    'funding_type' => (string) $voucher->funding_type,
                    'promotional_budget_id' => $promotionalBudgetId,
                    'package_version_id' => (int) $voucher->package_version_id,
                    'sponsor_partner_id' => $budget->sponsor_partner_id !== null ? (int) $budget->sponsor_partner_id : null,
                ],
            );

            DB::table('promotional_budgets')
                ->where('id', $promotionalBudgetId)
                ->update([
                    'reserved_amount' => $newReserved,
                    'updated_at' => $nowUtc,
                ]);

            DB::table('voucher_batches')
                ->where('id', $voucher->batch_id)
                ->update([
                    'promotional_budget_id' => $promotionalBudgetId,
                    'updated_at' => $nowUtc,
                ]);

            // Sale/grant NEVER starts validity (activated_at_utc remains null until first use)
            DB::table('vouchers')
                ->where('id', $voucherId)
                ->update([
                    'status' => 'SOLD',
                    'sold_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'updated_at' => $nowUtc,
                ]);

            return [
                'journal_entry_id' => $journalEntryId,
                'promotional_budget_id' => $promotionalBudgetId,
                'voucher_id' => $voucherId,
                'funded_amount' => $grantAmount->amount,
                'status' => 'SOLD',
            ];
        });
    }
}
