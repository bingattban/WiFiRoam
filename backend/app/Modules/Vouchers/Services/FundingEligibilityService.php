<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Services;

use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Settings\Services\SystemSettingsService;
use Illuminate\Support\Facades\DB;

final class FundingEligibilityService
{
    public function __construct(
        private readonly ?SystemSettingsService $settings = null,
    ) {}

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

        $batchApproved = $fundingType === 'COMMERCIAL_PREPAID'
            && VoucherBatchFundingService::hasValidApproval((int) $voucher->batch_id);
        $hasStockApproval = $fundingType === 'COMMERCIAL_PREPAID'
            && DB::table('voucher_batch_funding_approvals')->where('batch_id', $voucher->batch_id)->exists();
        if ($hasStockApproval && ! $batchApproved) {
            return ['eligible' => false, 'reason_code' => 'STOCK_FUNDING_RECONCILIATION_REQUIRED', 'ledger_backed' => false];
        }

        if (! in_array((string) $voucher->status, ['SOLD', 'ACTIVE'], true)
            && ! ($voucher->status === 'GENERATED' && $batchApproved)) {
            return ['eligible' => false, 'reason_code' => 'VOUCHER_NOT_ELIGIBLE_'.$voucher->status, 'ledger_backed' => false];
        }

        // ADR-012: Fail closed at authorization/eligibility for deferred TIME_ONLY / DATA_UNLIMITED package versions
        if (isset($voucher->package_version_id)) {
            $version = DB::table('package_versions')->where('id', (int) $voucher->package_version_id)->first();
            if ($version) {
                $packageModel = strtoupper((string) ($version->package_model ?? 'DATA_ONLY'));
                $isDeferredModel = in_array($packageModel, PackageManagerService::DEFERRED_COMMERCIAL_MODELS, true)
                    || (bool) ($version->is_open_plan ?? false)
                    || $version->data_limit_bytes === null;

                if ($isDeferredModel) {
                    $settingsService = $this->settings ?? app(SystemSettingsService::class);
                    $flagEnabled = $settingsService->isFeatureEnabled('time_only_and_open_plan_enabled');
                    $approved = (bool) ($version->commercial_activation_approved ?? false);
                    $hasExposureCap = $version->max_financial_exposure !== null
                        && bccomp((string) $version->max_financial_exposure, '0.0000', MoneyAmount::SCALE) > 0;

                    if (! $flagEnabled || ! $approved || ! $hasExposureCap) {
                        return [
                            'eligible' => false,
                            'reason_code' => 'DEFERRED_PACKAGE_MODEL_DISABLED',
                            'ledger_backed' => false,
                        ];
                    }
                }
            }
        }

        if (in_array($fundingType, ['PROMO_PLATFORM', 'PROMO_PARTNER'], true)) {
            $batch = DB::table('voucher_batches')->where('id', $voucher->batch_id)->first();
            if (! $batch || ! $batch->promotional_budget_id) {
                return ['eligible' => false, 'reason_code' => 'UNFUNDED_PROMOTIONAL_VOUCHER', 'ledger_backed' => false];
            }

            $budgetQuery = DB::table('promotional_budgets')
                ->where('id', $batch->promotional_budget_id);
            if (DB::transactionLevel() > 0) {
                $budgetQuery->lockForUpdate();
            }
            $budget = $budgetQuery->first();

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

        $ledgerBacked = $batchApproved || $this->hasPostedFundingLedgerEntry((int) $voucher->id, $fundingType);
        if ($mustHaveLedger && ! $ledgerBacked) {
            return ['eligible' => false, 'reason_code' => 'UNFUNDED_MISSING_LEDGER_ENTRY', 'ledger_backed' => false];
        }

        return ['eligible' => true, 'reason_code' => 'ELIGIBLE', 'ledger_backed' => $ledgerBacked];
    }

    private function hasPostedFundingLedgerEntry(int $voucherId, string $fundingType): bool
    {
        if ($fundingType === 'COMMERCIAL_PREPAID') {
            if (DB::table('sales_orders')
                ->where('voucher_id', $voucherId)
                ->whereNotNull('journal_entry_id')
                ->exists()) {
                return true;
            }

            return DB::table('customer_card_purchases')
                ->where('voucher_id', $voucherId)
                ->where('status', 'COMPLETED')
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
