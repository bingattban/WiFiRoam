<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class BillingTariffsRatingAndRoundingTest extends TestCase
{
    use RefreshDatabase;

    public function test_tariff_manager_blocks_unapproved_open_plan_and_preserves_history(): void
    {
        $tariffs = app(TariffManagerService::class);
        $partnerId = SyntheticRoamingFixtures::createPartner('TAR-P1');

        // OPEN_PLAN pricing strictly blocked
        try {
            $tariffs->publishTariffVersion($partnerId, null, '100.0000', 'YER', Carbon::parse('2026-12-01 00:00:00', 'UTC'), null, 'OPEN_PLAN');
            $this->fail('Expected OPEN_PLAN pricing to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Unapproved or unsupported pricing basis', $e->getMessage());
        }

        // TIME_ONLY blocked by default without explicit policy approval
        try {
            $tariffs->publishTariffVersion($partnerId, null, '0.0000', 'YER', Carbon::parse('2026-12-01 00:00:00', 'UTC'), null, TariffManagerService::BASIS_TIME_ONLY_APPROVED, '50.0000');
            $this->fail('Expected unapproved TIME_ONLY pricing to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('TIME_ONLY_TARIFF_NOT_APPROVED', $e->getMessage());
        }

        // DRAFT tariff is ignored by resolveApprovedTariffAt
        $tariffs->publishTariffVersion($partnerId, null, '999.0000', 'YER', Carbon::parse('2026-12-01 00:00:00', 'UTC'), null, TariffManagerService::BASIS_PER_GB, null, 'DRAFT');
        $this->assertNull($tariffs->resolveApprovedTariffAt(Carbon::parse('2026-12-05 00:00:00', 'UTC'), $partnerId, 1));

        // Publish v1 (100 YER/GB) effective Dec 1, then v2 (150 YER/GB) effective Dec 15 -> Dec 10 still resolves v1!
        $v1Id = $tariffs->publishTariffVersion($partnerId, null, '100.0000', 'YER', Carbon::parse('2026-12-01 00:00:00', 'UTC'), null);
        $v2Id = $tariffs->publishTariffVersion($partnerId, null, '150.0000', 'YER', Carbon::parse('2026-12-15 00:00:00', 'UTC'), null);

        $historic = $tariffs->resolveApprovedTariffAt(Carbon::parse('2026-12-10 12:00:00', 'UTC'), $partnerId, 1);
        $current = $tariffs->resolveApprovedTariffAt(Carbon::parse('2026-12-19 12:00:00', 'UTC'), $partnerId, 1);

        $this->assertSame($v1Id, (int) $historic->id);
        $this->assertSame('100.0000', bcadd((string) $historic->rate_per_gb, '0', 4));
        $this->assertSame($v2Id, (int) $current->id);
        $this->assertSame('150.0000', bcadd((string) $current->rate_per_gb, '0', 4));
    }

    public function test_partner_differing_rates_platform_commission_and_zero_drift_cumulative_rounding(): void
    {
        $tariffs = app(TariffManagerService::class);
        $billing = app(UsageBillingService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $gen = app(VoucherGeneratorService::class);
        $ledger = app(DoubleEntryLedgerService::class);

        $partnerA = SyntheticRoamingFixtures::createPartner('RATE-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('RATE-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-RATE-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-RATE-B');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-rate-a', '10.200.17.1', 'V7');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-rate-b', '10.200.17.2', 'V7');

        // Partner A: 100 YER/GB, Partner B: 120 YER/GB, Platform Fee: 10%
        $tariffs->publishTariffVersion($partnerA, null, '100.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'), null);
        $tariffs->publishTariffVersion($partnerB, null, '120.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'), null);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'));

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-17-4', 'CODE_ONLY', 3000000000, 7200, 86400, '400.0000');
        $voucher = $gen->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        // Authorize on Partner A and split 1 GB (1,000,000,000 bytes) into 3 uneven interims: 333,333,333 + 333,333,333 + 333,333,334
        $roaming->authorize('nas-rate-a', $voucher['username'], '', 'sess-split-a', null, '10.200.17.1');
        $acct->ingest('nas-rate-a', 'sess-split-a', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.17.1');
        $acct->ingest('nas-rate-a', 'sess-split-a', 'Interim-Update', 333333333, 0, 0, 0, 60, null, null, null, '10.200.17.1');
        $acct->ingest('nas-rate-a', 'sess-split-a', 'Interim-Update', 666666666, 0, 0, 0, 120, null, null, null, '10.200.17.1');
        $acct->ingest('nas-rate-a', 'sess-split-a', 'Stop', 1000000000, 0, 0, 0, 180, null, 'User-Request', null, '10.200.17.1');

        // Roam to Partner B and consume 500,000,000 bytes (0.5 GB @ 120 = 60.0000 YER -> 54 partner + 6 platform)
        $roaming->authorize('nas-rate-b', $voucher['username'], '', 'sess-split-b', null, '10.200.17.2');
        $acct->ingest('nas-rate-b', 'sess-split-b', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.17.2');
        $acct->ingest('nas-rate-b', 'sess-split-b', 'Stop', 500000000, 0, 0, 0, 120, null, 'User-Request', null, '10.200.17.2');

        $processed = $billing->processPendingOutbox();
        $this->assertGreaterThanOrEqual(4, $processed);

        // Partner A: sum of 3 split increments MUST equal 100.0000 exact (ZERO rounding loss!)
        $sumA = DB::table('partner_entitlements')
            ->where('partner_id', $partnerA)
            ->selectRaw('SUM(billable_bytes) AS b, SUM(gross_amount) AS g, SUM(platform_commission_amount) AS fee, SUM(net_partner_amount) AS net')
            ->first();
        $this->assertSame(1000000000, (int) $sumA->b);
        $this->assertSame('100.0000', bcadd((string) $sumA->g, '0', 4));
        $this->assertSame('10.0000', bcadd((string) $sumA->fee, '0', 4));
        $this->assertSame('90.0000', bcadd((string) $sumA->net, '0', 4));

        // Partner B: 0.5 GB @ 120 = 60.0000 gross -> 6.0000 fee + 54.0000 net partner
        $sumB = DB::table('partner_entitlements')
            ->where('partner_id', $partnerB)
            ->selectRaw('SUM(billable_bytes) AS b, SUM(gross_amount) AS g, SUM(platform_commission_amount) AS fee, SUM(net_partner_amount) AS net')
            ->first();
        $this->assertSame(500000000, (int) $sumB->b);
        $this->assertSame('60.0000', bcadd((string) $sumB->g, '0', 4));
        $this->assertSame('6.0000', bcadd((string) $sumB->fee, '0', 4));
        $this->assertSame('54.0000', bcadd((string) $sumB->net, '0', 4));

        // Verify ledger balances match entitlement splits exactly
        $feeAccountId = (int) DB::table('ledger_accounts')->where('code', 'REVENUE:PLATFORM_FEE:YER')->value('id');
        $this->assertSame('16.0000', $ledger->accountBalance($feeAccountId));
    }
}
