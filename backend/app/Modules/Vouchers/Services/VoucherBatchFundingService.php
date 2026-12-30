<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Services;

use App\Modules\Finance\Services\ChartOfAccountsService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class VoucherBatchFundingService
{
    public function __construct(private readonly DoubleEntryLedgerService $ledger) {}

    /**
     * Current-release administrative stock funding, not a retail sale.
     * The administrator attests to independently verified, received and previously unrecorded funds.
     * Approval and the balanced non-revenue journal commit atomically.
     */
    public function approve(int $batchId, string $externalReference, string $total, int $actorId): object
    {
        $reference = strtoupper(trim($externalReference));
        if ($reference === '' || mb_strlen($reference) > 128 || ! preg_match('/^\d{1,14}(\.\d{1,4})?$/D', $total) || bccomp($total, '0', 4) <= 0) {
            throw new DomainException('A unique external funding reference and a positive exact verified amount are required.');
        }
        $total = bcadd($total, '0', 4);

        return DB::transaction(function () use ($batchId, $reference, $total, $actorId): object {
            self::lockTariffFundingPolicy();
            $batch = DB::table('voucher_batches')->where('id', $batchId)->lockForUpdate()->first();
            if (! $batch || $batch->funding_type !== 'COMMERCIAL_PREPAID') {
                throw new DomainException('Commercial stock batch not found.');
            }
            $existing = DB::table('voucher_batch_funding_approvals')->where('batch_id', $batchId)->first();
            if ($existing) {
                if ($existing->external_reference !== $reference || bccomp((string) $existing->total_amount, $total, 4) !== 0
                    || ! self::hasValidApproval($batchId)) {
                    throw new DomainException('Batch funding already recorded or requires accounting reconciliation.');
                }

                return $existing;
            }

            $vouchers = DB::table('vouchers')->where('batch_id', $batchId)->orderBy('id')->lockForUpdate()->get();
            if ($vouchers->count() !== (int) $batch->quantity || $vouchers->isEmpty()
                || $vouchers->contains(fn (object $v): bool => $v->status !== 'GENERATED'
                    || $v->sold_at_utc !== null
                    || $v->activated_at_utc !== null
                    || ($v->customer_allocated_at_utc ?? null) !== null
                    || (bool) ($v->customer_purchase_approved ?? false)
                    || $v->funding_type !== 'COMMERCIAL_PREPAID')) {
                throw new DomainException('Only complete, unused generated commercial batches can be approved.');
            }

            if (DB::table('voucher_batch_funding_approvals')->where('external_reference', $reference)->exists()
                || DB::table('sales_orders')->where(function (Builder $q) use ($reference): void {
                    $q->where('external_source_reference', $reference)->orWhere('payment_reference', $reference)->orWhere('sale_reference', $reference);
                })->exists()
                || DB::table('sales_orders')->whereIn('voucher_id', $vouchers->pluck('id'))->exists()
                || DB::table('customer_card_purchases')->whereIn('voucher_id', $vouchers->pluck('id'))->exists()) {
                throw new DomainException('External funding reference or vouchers already recorded.');
            }

            $version = DB::table('package_versions')->where('id', $batch->package_version_id)->first();
            if (! $version || ! in_array((string) $version->currency_code, ChartOfAccountsService::APPROVED_CURRENCIES, true)
                || ! in_array((string) ($version->package_model ?? 'DATA_ONLY'), ['DATA_ONLY', 'COMBINED'], true)
                || (bool) $version->is_open_plan || (int) $version->data_limit_bytes <= 0
                || DB::table('packages')->where('id', $version->package_id)->value('status') !== 'ACTIVE') {
                throw new DomainException('An active, bounded commercial data package is required.');
            }

            $currency = (string) $version->currency_code;
            $unit = bcdiv($total, (string) $batch->quantity, 4);
            if (bccomp(bcmul($unit, (string) $batch->quantity, 4), $total, 4) !== 0) {
                throw new DomainException('Verified total must divide exactly across the batch at four-decimal precision.');
            }
            $tariffs = DB::table('tariff_versions')
                ->where('approval_status', 'APPROVED')
                ->where(fn (Builder $q) => $q->whereNull('package_id')->orWhere('package_id', $version->package_id))
                ->where(fn (Builder $q) => $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', now('UTC')))
                ->get();

            // A currently effective shared/package fallback ensures every serving network has an approved tariff.
            if (! $tariffs->contains(fn (object $t): bool => $t->partner_id === null && (string) $t->effective_from_utc <= now('UTC')->format('Y-m-d H:i:s.u'))) {
                throw new DomainException('An effective shared or package-wide approved tariff is required before funding stock.');
            }
            foreach ($tariffs as $tariff) {
                self::assertCovered($version, $unit, $currency, (string) $tariff->rate_per_gb, (string) $tariff->currency_code, (string) $tariff->pricing_basis);
            }

            $cash = $this->ledger->ensureAccount("ASSET:PLATFORM_CASH:{$currency}", "Platform Cash ({$currency})", 'ASSET', currencyCode: $currency);
            $liability = $this->ledger->ensureAccount("LIABILITY:DEFERRED_VOUCHER_LIABILITY:{$currency}", "Deferred Prepaid Voucher Liability ({$currency})", 'LIABILITY', currencyCode: $currency);
            $journalId = $this->ledger->postEntry(
                idempotencyKey: 'je:voucher-stock-funding:'.$batchId,
                eventType: 'VOUCHER_STOCK_FUNDING',
                referenceType: 'voucher_batch',
                referenceId: (string) $batchId,
                description: 'Verified external stock funding; no retail sale or earned revenue',
                lines: [['account_id' => $cash, 'debit' => $total], ['account_id' => $liability, 'credit' => $total]],
                currencyCode: $currency,
                createdByUserId: $actorId,
                auditMetadata: ['external_funding_reference' => $reference, 'quantity' => (int) $batch->quantity, 'per_voucher_amount' => $unit],
            );
            $id = DB::table('voucher_batch_funding_approvals')->insertGetId([
                'batch_id' => $batchId,
                'external_reference' => $reference,
                'per_voucher_amount' => $unit,
                'total_amount' => $total,
                'currency_code' => $currency,
                'journal_entry_id' => $journalId,
                'approved_by_user_id' => $actorId,
                'approved_at_utc' => now('UTC'),
            ]);

            return DB::table('voucher_batch_funding_approvals')->where('id', $id)->firstOrFail();
        });
    }

    // Serialize funding and tariff changes when commercial stock can be affected.
    public static function lockTariffFundingPolicy(): void
    {
        DB::table('packages')->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** Compare every current/future applicable tariff with the immutable card price. */
    public static function assertCustomerPurchaseExposure(object $version, string $unitPrice, Carbon $asOf): void
    {
        $ts = $asOf->format('Y-m-d H:i:s.u');
        $tariffs = DB::table('tariff_versions')
            ->where('approval_status', 'APPROVED')
            ->where(fn (Builder $q) => $q->whereNull('package_id')->orWhere('package_id', $version->package_id))
            ->where(fn (Builder $q) => $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $ts))
            ->sharedLock()->get();

        // Honor the established release gate for complete ledger-backed commercial activation.
        if ((app()->environment('production') || (bool) config('wifi_roam.require_ledger_backed_funding', false))
            && ! $tariffs->contains(fn (object $t): bool => $t->network_id === null && $t->partner_id === null
                && (string) $t->effective_from_utc <= $ts)) {
            throw new DomainException('CARD_TARIFF_COVERAGE_REQUIRED: An effective shared or package-wide approved tariff is required.');
        }
        foreach ($tariffs as $tariff) {
            self::assertCovered($version, $unitPrice, (string) $version->currency_code, (string) $tariff->rate_per_gb, (string) $tariff->currency_code, (string) $tariff->pricing_basis);
        }
    }

    /** Prevent a newly approved tariff from increasing exposure beyond funded stock. */
    public static function assertTariffCompatible(?int $packageId, string $rate, string $currency, string $basis): void
    {
        $query = DB::table('voucher_batch_funding_approvals as a')
            ->join('voucher_batches as b', 'b.id', '=', 'a.batch_id')
            ->join('package_versions as p', 'p.id', '=', 'b.package_version_id')
            ->whereExists(function (Builder $q): void {
                $q->selectRaw('1')->from('vouchers as v')->whereColumn('v.batch_id', 'b.id')
                    ->whereIn('v.status', ['GENERATED', 'SOLD', 'ACTIVE', 'SUSPENDED'])
                    ->where(fn (Builder $expiry) => $expiry->whereNull('v.expires_at_utc')->orWhere('v.expires_at_utc', '>', now('UTC')));
            });
        if ($packageId !== null) {
            $query->where('p.package_id', $packageId);
        }
        foreach ($query->get(['p.data_limit_bytes', 'a.per_voucher_amount', 'a.currency_code']) as $stock) {
            self::assertCovered($stock, (string) $stock->per_voucher_amount, (string) $stock->currency_code, $rate, $currency, $basis);
        }

        // The same approved tariff must not silently underfund current customer inventory or previously purchased cards.
        $customerCards = DB::table('vouchers as v')
            ->join('package_versions as p', 'p.id', '=', 'v.package_version_id')
            ->leftJoin('customer_card_purchases as c', 'c.voucher_id', '=', 'v.id')
            ->where('v.funding_type', 'COMMERCIAL_PREPAID')
            ->whereIn('v.status', ['GENERATED', 'SOLD', 'ACTIVE', 'SUSPENDED'])
            ->where(fn (Builder $q) => $q->whereNull('v.expires_at_utc')->orWhere('v.expires_at_utc', '>', now('UTC')))
            ->where(fn (Builder $q) => $q->where('v.customer_purchase_approved', true)->orWhere('c.status', 'COMPLETED'));
        if ($packageId !== null) {
            $customerCards->where('p.package_id', $packageId);
        }
        foreach ($customerCards->distinct()->get(['p.data_limit_bytes', 'p.list_price', 'p.currency_code', 'c.price_amount', 'c.currency_code as purchase_currency']) as $card) {
            self::assertCovered($card, (string) ($card->price_amount ?? $card->list_price), (string) ($card->purchase_currency ?? $card->currency_code), $rate, $currency, $basis);
        }
    }

    private static function assertCovered(object $version, string $unit, string $currency, string $rate, string $tariffCurrency, string $basis): void
    {
        // Compare the unrounded cost directly with the funded amount; do not round down the risk.
        $cost = bcdiv(bcmul((string) $version->data_limit_bytes, $rate, 4), '1000000000', 13);
        if ($basis !== 'PER_GB' || $currency !== $tariffCurrency || bccomp($rate, '0', 4) <= 0 || bccomp($unit, $cost, 13) < 0) {
            throw new DomainException('VOUCHER_FUNDING_EXPOSURE_EXCEEDED: Approved tariff exceeds or is incompatible with verified per-voucher funding.');
        }
    }

    /**
     * Check voucher-level funded exposure before posting any new rated usage.
     * The caller holds the voucher write lock, serializing its accepted entitlements.
     */
    public static function assertCommercialUsageCovered(object $voucher, string $grossAmount, string $currency): void
    {
        $stock = DB::table('voucher_batch_funding_approvals')->where('batch_id', $voucher->batch_id)->sharedLock()->first();
        $purchase = DB::table('customer_card_purchases')->where('voucher_id', $voucher->id)->sharedLock()->first();
        $sale = DB::table('sales_orders')->where('voucher_id', $voucher->id)->sharedLock()->first();
        $sources = (int) ($stock !== null) + (int) ($purchase !== null) + (int) ($sale !== null);
        if ($sources === 0 && ! app()->environment('production') && ! (bool) config('wifi_roam.require_ledger_backed_funding', false)) {
            // Preserve the existing non-release fixture/development policy; release requires ledger proof.
            return;
        }
        if ($sources !== 1) {
            throw new DomainException('VOUCHER_FUNDING_REVIEW_REQUIRED: Missing or conflicting voucher funding proof.');
        }

        if ($stock !== null) {
            $unit = (string) $stock->per_voucher_amount;
            $total = (string) $stock->total_amount;
            $proof = $stock;
            $event = 'VOUCHER_STOCK_FUNDING';
            $refType = 'voucher_batch';
            $refId = (string) $voucher->batch_id;
        } elseif ($purchase !== null) {
            $unit = (string) $purchase->price_amount;
            $proof = $purchase;
            $order = DB::table('customer_purchase_orders')->where('id', $purchase->purchase_order_id)->sharedLock()->first();
            if ($purchase->status !== 'COMPLETED' || ! $order || $order->status !== 'COMPLETED'
                || (int) $order->journal_entry_id !== (int) $purchase->journal_entry_id
                || $order->currency_code !== $currency
                || bccomp((string) $order->unit_price_amount, $unit, 4) !== 0
                || bccomp(bcmul($unit, (string) $order->quantity, 4), (string) $order->total_price_amount, 4) !== 0
                || DB::table('customer_card_purchases')->where('purchase_order_id', $order->id)->sharedLock()->count() !== (int) $order->quantity) {
                throw new DomainException('VOUCHER_FUNDING_REVIEW_REQUIRED: Customer purchase lacks matching immutable order proof.');
            }
            $total = (string) $order->total_price_amount;
            $event = 'CUSTOMER_CARD_PURCHASE';
            $refType = 'customer_purchase_order';
            $refId = (string) $order->order_number;
        } else {
            $unit = (string) $sale->gross_amount;
            $total = $unit;
            $proof = $sale;
            $event = 'VOUCHER_SALE';
            $refType = 'voucher';
            $refId = (string) $voucher->id;
        }

        $journal = DB::table('journal_entries')->where('id', $proof->journal_entry_id)->sharedLock()->first();
        if ($proof->currency_code !== $currency || bccomp($unit, '0', 4) <= 0 || ! $journal
            || $journal->currency_code !== $currency || $journal->event_type !== $event
            || $journal->reference_type !== $refType || $journal->reference_id !== $refId
            || $journal->reverses_journal_entry_id !== null
            || DB::table('journal_entries')->where(function (Builder $q) use ($journal): void {
                $q->where('reverses_journal_entry_id', $journal->id)
                    ->orWhere(fn (Builder $correction) => $correction->where('event_type', $journal->event_type.'.ADJUSTMENT')
                        ->where('reference_type', $journal->reference_type)->where('reference_id', $journal->reference_id));
            })->sharedLock()->exists()) {
            throw new DomainException('VOUCHER_FUNDING_REVIEW_REQUIRED: Funding journal is absent, mismatched or corrected.');
        }
        $liability = DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('l.journal_entry_id', $journal->id)->where('a.code', 'LIABILITY:DEFERRED_VOUCHER_LIABILITY:'.$currency)
            ->sharedLock()->selectRaw('COALESCE(SUM(l.credit_amount), 0) - COALESCE(SUM(l.debit_amount), 0) as amount')->first();
        if (! $liability || bccomp((string) $liability->amount, $total, 4) !== 0) {
            throw new DomainException('VOUCHER_FUNDING_REVIEW_REQUIRED: Deferred liability credit does not match funding proof.');
        }

        // Count all previously rated gross conservatively; an adjustment requires separate review.
        $prior = DB::table('partner_entitlements')->where('voucher_id', $voucher->id)->sharedLock();
        if ((clone $prior)->where('currency_code', '!=', $currency)->exists()
            || (clone $prior)->whereIn('status', ['REVERSED', 'ADJUSTED'])->exists()
            || bccomp(bcadd((string) $prior->sum('gross_amount'), $grossAmount, 4), $unit, 4) > 0) {
            throw new DomainException('VOUCHER_FUNDING_REVIEW_REQUIRED: Rated usage exceeds verified per-voucher funding or requires correction review.');
        }
    }

    /** Shared proof predicate for eligibility and inventory. Corrections require reconciliation, never new grants. */
    public static function validApprovalQuery(): Builder
    {
        return DB::table('voucher_batch_funding_approvals as approval')
            ->join('journal_entries as funding_journal', 'funding_journal.id', '=', 'approval.journal_entry_id')
            ->where('funding_journal.event_type', 'VOUCHER_STOCK_FUNDING')
            ->where('funding_journal.reference_type', 'voucher_batch')
            ->whereColumn('funding_journal.currency_code', 'approval.currency_code')
            ->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')->from('journal_entries as correction')->where(function (Builder $c): void {
                    $c->whereColumn('correction.reverses_journal_entry_id', 'funding_journal.id')
                        ->orWhere(function (Builder $adjustment): void {
                            $adjustment->where('correction.event_type', 'VOUCHER_STOCK_FUNDING.ADJUSTMENT')
                                ->whereColumn('correction.reference_type', 'funding_journal.reference_type')
                                ->whereColumn('correction.reference_id', 'funding_journal.reference_id');
                        });
                });
            });
    }

    public static function hasValidApproval(int $batchId): bool
    {
        return self::validApprovalQuery()->where('approval.batch_id', $batchId)->exists();
    }
}
