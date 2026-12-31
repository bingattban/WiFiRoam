<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Billing\Services\BillingRoundingAggregatorService;
use App\Modules\Core\Services\MoneyCalculatorService;
use App\Modules\Core\ValueObjects\MoneyAmount;
use PHPUnit\Framework\TestCase;

/**
 * Independent manually-expected fictional fixture tests for Step 017:
 * Usage Rating, Commission, Cumulative Rounding, and Decimal Precision.
 *
 * All rates and commission rules below are strictly fictional test fixtures
 * (never real pilot/commercial tariffs) and every expected value is hand-computed
 * independently from exact rational arithmetic.
 */
final class BillingPrecisionAndFixtureOracleTest extends TestCase
{
    public function test_cumulative_byte_rounding_across_interims_has_zero_drift(): void
    {
        $calc = new MoneyCalculatorService;

        // Fictional fixture: 100.0000 YER per 1,000,000,000 decimal bytes.
        // 3 interims of 333,333,333 bytes + final 1 byte = 1,000,000,000 bytes exact.
        // Hand-computed exact cumulative totals:
        //   After 1: 333,333,333 * 100 / 1e9 = 33.3333333 -> HALF_UP(4) = 33.3333 -> delta = 33.3333
        //   After 2: 666,666,666 * 100 / 1e9 = 66.6666666 -> HALF_UP(4) = 66.6667 -> delta = 33.3334
        //   After 3: 999,999,999 * 100 / 1e9 = 99.9999999 -> HALF_UP(4) = 100.0000 -> delta = 33.3333
        //   After 4: 1,000,000,000 * 100 / 1e9 = 100.0000 -> HALF_UP(4) = 100.0000 -> delta = 0.0000
        $deltas = [333_333_333, 333_333_333, 333_333_333, 1];
        $expectedIncrementals = ['33.3333', '33.3334', '33.3333', '0.0000'];

        $priorBytes = 0;
        $priorGross = '0.0000';
        $sumIncrementals = '0.0000';

        foreach ($deltas as $idx => $deltaBytes) {
            $cumBytes = $priorBytes + $deltaBytes;
            $rawTotal = bcdiv(bcmul((string) $cumBytes, '100.0000', 12), BillingRoundingAggregatorService::DECIMAL_BYTES_PER_GB, 12);
            $exactTotal = $calc->roundDecimal($rawTotal, 4, MoneyCalculatorService::ROUND_HALF_UP);
            $inc = bcsub($exactTotal, $priorGross, 4);

            $this->assertSame($expectedIncrementals[$idx], $inc, "Interim #{$idx} incremental mismatch");

            $priorBytes = $cumBytes;
            $priorGross = bcadd($priorGross, $inc, 4);
            $sumIncrementals = bcadd($sumIncrementals, $inc, 4);
        }

        $this->assertSame(1_000_000_000, $priorBytes);
        $this->assertSame('100.0000', $sumIncrementals);
    }

    public function test_sub_unit_zero_rounded_usage_yields_zero_gross_and_zero_commission(): void
    {
        $calc = new MoneyCalculatorService;
        $agg = new BillingRoundingAggregatorService($calc);

        // Fictional fixture: 100 bytes at 100.0000 / GB = 0.00001 -> rounds HALF_UP(4) to 0.0000
        $raw = bcdiv(bcmul('100', '100.0000', 12), BillingRoundingAggregatorService::DECIMAL_BYTES_PER_GB, 12);
        $roundedGross = $calc->roundDecimal($raw, 4, MoneyCalculatorService::ROUND_HALF_UP);
        $this->assertSame('0.0000', $roundedGross);

        $rule = (object) ['id' => 9001, 'rate_percent' => '15.0000', 'fixed_amount' => '2.5000'];
        $split = $agg->splitPlatformCommission($roundedGross, $rule);

        $this->assertSame('0.0000', $split['platform_commission']);
        $this->assertSame('0.0000', $split['net_partner_amount']);
    }

    public function test_percentage_fixed_and_compound_commission_splits_match_manual_oracle(): void
    {
        $calc = new MoneyCalculatorService;
        $agg = new BillingRoundingAggregatorService($calc);

        // 1. Percentage-only (12.5% of 80.0000 = 10.0000, net = 70.0000)
        $pctSplit = $agg->splitPlatformCommission('80.0000', (object) ['id' => 1, 'rate_percent' => '12.5000', 'fixed_amount' => '0.0000']);
        $this->assertSame('10.0000', $pctSplit['platform_commission']);
        $this->assertSame('70.0000', $pctSplit['net_partner_amount']);

        // 2. Fixed-only (fixed 5.0000 on 80.0000 = 5.0000, net = 75.0000)
        $fixSplit = $agg->splitPlatformCommission('80.0000', (object) ['id' => 2, 'rate_percent' => '0.0000', 'fixed_amount' => '5.0000']);
        $this->assertSame('5.0000', $fixSplit['platform_commission']);
        $this->assertSame('75.0000', $fixSplit['net_partner_amount']);

        // 3. Compound (10% + 5.0000 fixed on 80.0000 = 13.0000, net = 67.0000)
        $cmpSplit = $agg->splitPlatformCommission('80.0000', (object) ['id' => 3, 'rate_percent' => '10.0000', 'fixed_amount' => '5.0000']);
        $this->assertSame('13.0000', $cmpSplit['platform_commission']);
        $this->assertSame('67.0000', $cmpSplit['net_partner_amount']);

        // 4. Clamping: commission exceeding gross never yields negative net partner amount
        $clamped = $agg->splitPlatformCommission('3.0000', (object) ['id' => 4, 'rate_percent' => '10.0000', 'fixed_amount' => '5.0000']);
        $this->assertSame('3.0000', $clamped['platform_commission']);
        $this->assertSame('0.0000', $clamped['net_partner_amount']);

        // 5. Null commission rule: 0.0000 platform commission, full gross to partner
        $none = $agg->splitPlatformCommission('42.1234', null);
        $this->assertSame('0.0000', $none['platform_commission']);
        $this->assertSame('42.1234', $none['net_partner_amount']);
    }

    public function test_money_calculator_rounding_display_and_zero_drift_allocation(): void
    {
        $calc = new MoneyCalculatorService;

        // HALF_UP vs HALF_EVEN on exact midpoint 1.00005
        $this->assertSame('1.0001', $calc->roundDecimal('1.00005', 4, MoneyCalculatorService::ROUND_HALF_UP));
        $this->assertSame('1.0000', $calc->roundDecimal('1.00005', 4, MoneyCalculatorService::ROUND_HALF_EVEN));
        $this->assertSame('1.0002', $calc->roundDecimal('1.00015', 4, MoneyCalculatorService::ROUND_HALF_EVEN));

        // Display rounding only (scale 2 for YER/SAR/USD) without mutating internal 4-decimal amount
        $m1 = new MoneyAmount('123.4550', 'YER');
        $m2 = new MoneyAmount('123.4549', 'USD');
        $this->assertSame('123.4550', $m1->amount);
        $this->assertSame('123.46', $m1->formatForDisplay(2));
        $this->assertSame('123.45', $m2->formatForDisplay(2));

        // Zero-drift proportional allocation: 100.0000 across 1:1:1
        $allocated = $calc->allocate(new MoneyAmount('100.0000', 'YER'), ['a' => '1', 'b' => '1', 'c' => '1'], 4);
        $this->assertSame('33.3334', $allocated['a']->amount);
        $this->assertSame('33.3333', $allocated['b']->amount);
        $this->assertSame('33.3333', $allocated['c']->amount);
        $this->assertSame('100.0000', bcadd(bcadd($allocated['a']->amount, $allocated['b']->amount, 4), $allocated['c']->amount, 4));
    }
}
