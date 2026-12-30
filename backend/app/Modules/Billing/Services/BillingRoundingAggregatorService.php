<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Core\Services\MoneyCalculatorService;
use Illuminate\Support\Facades\DB;

/**
 * Exact Cumulative Rounding & Usage Aggregation Service (Phase 17.4).
 * Computes incremental entitlements as exact_cumulative(before + delta) - already_billed,
 * excluding REVERSED entitlements so corrections never distort subsequent cumulative rounding.
 */
final class BillingRoundingAggregatorService
{
    public const DECIMAL_BYTES_PER_GB = '1000000000';

    public const SECONDS_PER_HOUR = '3600';

    public function __construct(
        private readonly MoneyCalculatorService $calculator,
    ) {}

    /**
     * Calculate exact incremental gross entitlement for bytes using cumulative high-watermark rounding.
     *
     * @return array{incremental_gross: string, cumulative_bytes_after: int, exact_cumulative_gross: string, already_billed_gross: string}
     */
    public function calculateIncrementalByteEntitlement(
        int $voucherId,
        int $partnerId,
        int $tariffVersionId,
        int $deltaBytes,
        string $ratePerGb,
    ): array {
        $prior = DB::table('partner_entitlements')
            ->where('voucher_id', $voucherId)
            ->where('partner_id', $partnerId)
            ->where('tariff_version_id', $tariffVersionId)
            ->where('status', '!=', 'REVERSED')
            ->selectRaw('COALESCE(SUM(billable_bytes), 0) AS prior_bytes, COALESCE(SUM(gross_amount), 0) AS prior_gross')
            ->sharedLock()
            ->first();

        $priorBytes = (int) ($prior->prior_bytes ?? 0);
        $priorGross = bcadd((string) ($prior->prior_gross ?? '0.0000'), '0', 4);
        $cumulativeBytesAfter = $priorBytes + $deltaBytes;

        $rawTotalAfter = bcdiv(
            bcmul((string) $cumulativeBytesAfter, $ratePerGb, 12),
            self::DECIMAL_BYTES_PER_GB,
            12,
        );
        $exactTotalAfter = $this->calculator->roundDecimal($rawTotalAfter, 4, MoneyCalculatorService::ROUND_HALF_UP);

        $incremental = bcsub($exactTotalAfter, $priorGross, 4);
        if (bccomp($incremental, '0.0000', 4) < 0) {
            $incremental = '0.0000';
        }

        return [
            'incremental_gross' => $incremental,
            'cumulative_bytes_after' => $cumulativeBytesAfter,
            'exact_cumulative_gross' => $exactTotalAfter,
            'already_billed_gross' => $priorGross,
        ];
    }

    /**
     * Calculate exact incremental gross entitlement for approved time-only tariffs.
     *
     * @return array{incremental_gross: string, cumulative_seconds_after: int, exact_cumulative_gross: string, already_billed_gross: string}
     */
    public function calculateIncrementalTimeEntitlement(
        int $voucherId,
        int $partnerId,
        int $tariffVersionId,
        int $deltaSeconds,
        string $ratePerHour,
    ): array {
        $prior = DB::table('partner_entitlements')
            ->where('voucher_id', $voucherId)
            ->where('partner_id', $partnerId)
            ->where('tariff_version_id', $tariffVersionId)
            ->where('status', '!=', 'REVERSED')
            ->selectRaw('COALESCE(SUM(billable_seconds), 0) AS prior_seconds, COALESCE(SUM(gross_amount), 0) AS prior_gross')
            ->sharedLock()
            ->first();

        $priorSeconds = (int) ($prior->prior_seconds ?? 0);
        $priorGross = bcadd((string) ($prior->prior_gross ?? '0.0000'), '0', 4);
        $cumulativeSecondsAfter = $priorSeconds + $deltaSeconds;

        $rawTotalAfter = bcdiv(
            bcmul((string) $cumulativeSecondsAfter, $ratePerHour, 12),
            self::SECONDS_PER_HOUR,
            12,
        );
        $exactTotalAfter = $this->calculator->roundDecimal($rawTotalAfter, 4, MoneyCalculatorService::ROUND_HALF_UP);

        $incremental = bcsub($exactTotalAfter, $priorGross, 4);
        if (bccomp($incremental, '0.0000', 4) < 0) {
            $incremental = '0.0000';
        }

        return [
            'incremental_gross' => $incremental,
            'cumulative_seconds_after' => $cumulativeSecondsAfter,
            'exact_cumulative_gross' => $exactTotalAfter,
            'already_billed_gross' => $priorGross,
        ];
    }

    /**
     * Compute exact platform commission and net partner share without rounding drift.
     *
     * @return array{platform_commission: string, net_partner_amount: string}
     */
    public function splitPlatformCommission(
        string $grossAmount,
        ?object $commissionRule,
        ?string $exactCumulativeGross = null,
        ?int $voucherId = null,
        ?int $partnerId = null,
        ?int $tariffVersionId = null,
    ): array {
        $gross = bcadd($grossAmount, '0', 4);
        if ($commissionRule === null) {
            return [
                'platform_commission' => '0.0000',
                'net_partner_amount' => $gross,
            ];
        }

        if ($exactCumulativeGross !== null && $voucherId !== null && $partnerId !== null && $tariffVersionId !== null) {
            $priorRule = DB::table('partner_entitlements')
                ->where('voucher_id', $voucherId)
                ->where('partner_id', $partnerId)
                ->where('tariff_version_id', $tariffVersionId)
                ->where('commission_rule_version_id', (int) $commissionRule->id)
                ->where('status', '!=', 'REVERSED')
                ->selectRaw('COALESCE(SUM(platform_commission_amount), 0) AS prior_fee, COALESCE(SUM(gross_amount), 0) AS prior_rule_gross')
                ->sharedLock()
                ->first();

            $priorFeeStr = bcadd((string) ($priorRule->prior_fee ?? '0.0000'), '0', 4);
            // The current rule applies to its own gross only, never earlier rule versions.
            $ruleGross = bcadd((string) ($priorRule->prior_rule_gross ?? '0.0000'), $gross, 4);
            $cumPctRaw = bcdiv(bcmul($ruleGross, (string) $commissionRule->rate_percent, 12), '100', 12);
            $cumPctRounded = $this->calculator->roundDecimal($cumPctRaw, 4, MoneyCalculatorService::ROUND_HALF_UP);
            // ADR-010: fixed_amount is part of the cumulative target (applied AT MOST ONCE per voucher/partner/tariff/rule version, never duplicated per interim)
            $cumTargetFee = bcadd($cumPctRounded, (string) $commissionRule->fixed_amount, 4);
            $commission = bcsub($cumTargetFee, $priorFeeStr, 4);
            if (bccomp($commission, '0.0000', 4) < 0) {
                $commission = '0.0000';
            }
        } else {
            $pctRaw = bcdiv(bcmul($gross, (string) $commissionRule->rate_percent, 12), '100', 12);
            $pctRounded = $this->calculator->roundDecimal($pctRaw, 4, MoneyCalculatorService::ROUND_HALF_UP);
            $commission = bcadd($pctRounded, (string) $commissionRule->fixed_amount, 4);
        }

        if (bccomp($commission, $gross, 4) > 0) {
            $commission = $gross;
        }

        return [
            'platform_commission' => $commission,
            'net_partner_amount' => bcsub($gross, $commission, 4),
        ];
    }
}
