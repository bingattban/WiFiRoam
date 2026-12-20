<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Services;

use Illuminate\Support\Facades\DB;

final class FundingEligibilityService
{
    /**
     * Verify voucher funding eligibility before granting a roaming quota reservation (Phase 11.8 & 16.9, A24, A29).
     * Verifies funded commercial/promotional backing atomically, checks budget cap integrity, and
     * enforces posted ledger backing when required.
     *
     * @return array{eligible: bool, reason_code: string, ledger_backed: bool}
     */
    public function verifyVoucherEligibility(object $voucher, ?bool $requirePostedLedger = null): array
    {
        $fundingType = (string) ($voucher->funding_type ?? '');
        $mustHaveLedger = $requirePostedLedger ?? (bool) config('wifi_roam.require_ledger_backed_funding', false);

        if (! in_array($fundingType, ['COMMERCIAL_PREPAID', 'PROMO_PLATFORM', 'PROMO_PARTNER'], true)) {
            return ['eligible' => false, 'reason_code' => 'UNSUPPORTED_FUNDING_TYPE', 'ledger_backed' => false];
        }

        if (! in_array((string) $voucher->status, ['SOLD', 'ACTIVE'], true)) {
            return ['eligible' => false, 'reason_code' => 'VOUCHER_NOT_ELIGIBLE_'.$voucher->status, 'ledger_backed' => false];
        }

        if (in_array($fundingType, ['PROMO_PLATFORM', 'PROMO_PARTNER'], true)) {
            $batch = DB::table('voucher_batches')->where('id', $voucher->batch_id)->first();
            if (! $batch || ! $batch->promotional_budget_id) {
                return ['eligible' => false, 'reason_code' => 'UNFUNDED_PROMOTIONAL_VOUCHER', 'ledger_backed' => false];
            }

            $budget = DB::table('promotional_budgets')
                ->where('id', $batch->promotional_budget_id)
                ->first();

            if (! $budget || (string) $budget->status !== 'ACTIVE') {
                return ['eligible' => false, 'reason_code' => 'PROMOTIONAL_BUDGET_INACTIVE', 'ledger_backed' => false];
            }

            $committed = bcadd((string) $budget->reserved_amount, (string) $budget->consumed_amount, 4);
            if (bccomp($committed, (string) $budget->total_budget_amount, 4) > 0) {
                return ['eligible' => false, 'reason_code' => 'PROMOTIONAL_BUDGET_OVERDRAFT', 'ledger_backed' => false];
            }

            if ($fundingType === 'PROMO_PARTNER' && ! $budget->sponsor_partner_id) {
                return ['eligible' => false, 'reason_code' => 'MISSING_PARTNER_SPONSOR', 'ledger_backed' => false];
            }
        }

        $ledgerBacked = $this->hasPostedFundingLedgerEntry((int) $voucher->id, $fundingType);
        if ($mustHaveLedger && ! $ledgerBacked) {
            return ['eligible' => false, 'reason_code' => 'UNFUNDED_MISSING_LEDGER_ENTRY', 'ledger_backed' => false];
        }

        return ['eligible' => true, 'reason_code' => 'ELIGIBLE', 'ledger_backed' => $ledgerBacked];
    }

    private function hasPostedFundingLedgerEntry(int $voucherId, string $fundingType): bool
    {
        if ($fundingType === 'COMMERCIAL_PREPAID') {
            return DB::table('sales_orders')
                ->where('voucher_id', $voucherId)
                ->whereNotNull('journal_entry_id')
                ->exists();
        }

        return DB::table('journal_entries')
            ->where('reference_type', 'voucher_promo_grant')
            ->where('reference_id', (string) $voucherId)
            ->where('event_type', 'PROMO_FUNDING_ISSUE')
            ->exists();
    }
}
