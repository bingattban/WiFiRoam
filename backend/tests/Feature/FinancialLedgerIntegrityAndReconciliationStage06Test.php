<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\BillingReconciliationService;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Finance\Services\IndependentFinancialReconciliationService;
use App\Modules\Finance\Services\JournalCorrectionService;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\Settlement\Services\SettlementEngineService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FinancialLedgerIntegrityAndReconciliationStage06Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function createUserWithRole(string $roleSlug, string $email, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'status' => 'ACTIVE',
        ]);
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    /**
     * @return array{package_id: int, package_version_id: int, batch_id: int, voucher_ids: list<int>}
     */
    private function seedApprovedCommercialCards(int $adminId, string $priceYer = '1000.0000', int $qty = 3, int $bytes = 1_000_000_000): array
    {
        /** @var PackageManagerService $packages */
        $packages = app(PackageManagerService::class);
        $pkg = $packages->createPackageWithInitialVersion([
            'code' => 'S06-PKG-'.strtoupper(Str::random(6)),
            'name_en' => 'Stage 06 Financial Card',
            'name_ar' => 'بطاقة المرحلة السادسة',
            'data_limit_bytes' => $bytes,
            'time_limit_seconds' => 36000,
            'validity_duration_seconds' => 86400 * 30,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 8192,
            'credential_mode' => 'DISTINCT_CREDENTIALS',
            'list_price' => $priceYer,
            'currency_code' => 'YER',
        ], $adminId);

        /** @var VoucherGeneratorService $generator */
        $generator = app(VoucherGeneratorService::class);
        $batch = $generator->generateBatch(
            packageVersionId: (int) $pkg['version_id'],
            quantity: $qty,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: $adminId,
        );

        /** @var CustomerInventoryApprovalService $approvals */
        $approvals = app(CustomerInventoryApprovalService::class);
        $approvals->approveBatchForCustomerPurchase((int) $batch['batch_id'], $adminId);

        $voucherIds = DB::table('vouchers')
            ->where('batch_id', (int) $batch['batch_id'])
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return [
            'package_id' => (int) $pkg['package_id'],
            'package_version_id' => (int) $pkg['version_id'],
            'batch_id' => (int) $batch['batch_id'],
            'voucher_ids' => $voucherIds,
        ];
    }

    /**
     * @return array{partner_id: int, network_id: int, router_id: int, nas_identifier: string}
     */
    private function seedPartnerNetworkRouter(string $suffix, string $ip): array
    {
        $now = now('UTC');
        $partnerId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => "Partner {$suffix}",
            'display_name_ar' => "شريك {$suffix}",
            'display_name_en' => "Partner {$suffix}",
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $networkId = DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => "NET-{$suffix}",
            'name' => "Network {$suffix}",
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $nas = "NAS-{$suffix}";
        $routerId = DB::table('routers')->insertGetId([
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'nas_identifier' => $nas,
            'nas_vpn_ip' => $ip,
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => encrypt('secret123'),
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'router_id' => $routerId,
            'nas_identifier' => $nas,
        ];
    }

    /**
     * @param  array<string, mixed>  $auth
     * @return array<string, mixed>
     */
    private function ingestPacket(
        string $nas,
        string $sessionId,
        array $auth,
        string $statusType,
        int $inBytes,
        int $outBytes,
        int $seconds,
        ?string $terminateCause = null,
    ): array {
        return app(UsageAccountingEngine::class)->ingest(
            nasIdentifier: $nas,
            acctSessionId: $sessionId,
            statusType: $statusType,
            inputOctets: $inBytes,
            inputGigawords: 0,
            outputOctets: $outBytes,
            outputGigawords: 0,
            sessionTimeSeconds: $seconds,
            classToken: (string) $auth['reply_attributes']['Class'],
            terminateCause: $terminateCause,
        );
    }

    private function totalRevenueCredited(): string
    {
        $val = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->where('la.account_type', 'REVENUE')
            ->sum('jl.credit_amount');

        return bcadd((string) $val, '0', 4);
    }

    public function test_01_card_generation_wallet_funding_and_card_purchase_never_recognize_revenue(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's06-adm1@example.com', 'S06 Admin 1');
        $customer = $this->createUserWithRole('customer_account', 's06-c1@example.com', 'S06 Customer 1');

        // 1. Printed/generated cards must NOT be recognized as revenue
        $cards = $this->seedApprovedCommercialCards((int) $admin->id, '1000.0000', 3);
        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame('0.0000', $this->totalRevenueCredited());

        // 2. Wallet funding creates a financial liability, NOT revenue
        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $funded = $wallets->fundWalletByAdmin((int) $customer->id, '2500.0000', 'S06-F1', 's06-f1-idem', (int) $admin->id);
        $this->assertSame('2500.0000', $funded['wallet']['balance']);
        $this->assertSame('0.0000', $this->totalRevenueCredited());

        $walletLiabilityCredits = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->where('la.code', 'LIABILITY:CUSTOMER_WALLET_LIABILITY:YER')
            ->sum('jl.credit_amount');
        $this->assertSame('2500.0000', bcadd((string) $walletLiabilityCredits, '0', 4));

        // 3. Card purchase transfers liability from wallet to prepaid card, NOT revenue
        /** @var CustomerCardPurchaseService $purchases */
        $purchases = app(CustomerCardPurchaseService::class);
        $order = $purchases->purchaseCard((int) $customer->id, $cards['package_id'], 's06-buy-1', 2);
        $this->assertSame('2000.0000', $order['order']['total_price_amount']);
        $this->assertSame('500.0000', $order['wallet']['balance_after']);
        $this->assertSame('0.0000', $this->totalRevenueCredited());

        $deferredLiabilityCredits = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->where('la.code', 'LIABILITY:DEFERRED_VOUCHER_LIABILITY:YER')
            ->sum('jl.credit_amount');
        $this->assertSame('2000.0000', bcadd((string) $deferredLiabilityCredits, '0', 4));

        // Independent reconciliation confirms clean state
        $report = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame('RECONCILED', $report['status']);
        $this->assertSame(0, $report['discrepancy_count']);
        $this->assertSame('500.0000', $report['summary']['wallets']['total_derived_balance']);
        $this->assertSame('2000.0000', $report['summary']['card_purchases']['total_orders_value']);
    }

    public function test_02_partial_and_complete_card_consumption_and_expired_unused_balance(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's06-adm2@example.com', 'S06 Admin 2');
        $customer = $this->createUserWithRole('customer_account', 's06-c2@example.com', 'S06 Customer 2');
        $cards = $this->seedApprovedCommercialCards((int) $admin->id, '1000.0000', 2, 1_000_000_000);
        $net = $this->seedPartnerNetworkRouter('S06-N2', '10.60.2.1');

        /** @var TariffManagerService $tariffs */
        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($net['partner_id'], $cards['package_id'], '1000.0000', 'YER', now('UTC')->subDay(), (int) $admin->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', now('UTC')->subDay(), $net['partner_id'], $cards['package_id']);

        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '2000.0000', 'S06-F2', 's06-f2-idem', (int) $admin->id);
        $order = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $cards['package_id'], 's06-buy-2', 2);

        /** @var QuotaRoamingEngine $roaming */
        $roaming = app(QuotaRoamingEngine::class);
        /** @var UsageBillingService $billing */
        $billing = app(UsageBillingService::class);

        // Card 1: partial consumption (400 MB of 1 GB = 400.0000 YER gross -> 40.0000 comm + 360.0000 partner)
        $card1 = $order['cards'][0];
        $auth1 = $roaming->authorize($net['nas_identifier'], $card1['username'], (string) $card1['password'], 's06-p1', 'AA:BB:CC:06:02:01', '10.60.2.1');
        $this->assertSame('ACCEPT', $auth1['decision']);
        $this->ingestPacket($net['nas_identifier'], 's06-p1', $auth1, 'Stop', 200_000_000, 200_000_000, 300, 'User-Request');
        $billing->processPendingOutbox();

        // Unused 600.0000 YER on Card 1 remains in deferred liability; only 40.0000 YER is platform revenue
        $this->assertSame('40.0000', $this->totalRevenueCredited());

        // Expire Card 1 with unused 600 MB balance -> must NOT be auto-recognized as consumption revenue
        DB::table('vouchers')->where('id', $card1['voucher_id'])->update([
            'status' => 'EXPIRED',
            'expires_at_utc' => now('UTC')->subMinute()->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertSame('40.0000', $this->totalRevenueCredited());

        // Card 2: complete consumption (1,000 MB = 1000.0000 YER gross -> 100.0000 comm + 900.0000 partner)
        $card2 = $order['cards'][1];
        $auth2 = $roaming->authorize($net['nas_identifier'], $card2['username'], (string) $card2['password'], 's06-p2', 'AA:BB:CC:06:02:02', '10.60.2.1');
        $this->assertSame('ACCEPT', $auth2['decision']);
        $this->ingestPacket($net['nas_identifier'], 's06-p2', $auth2, 'Stop', 500_000_000, 500_000_000, 600, 'Session-Timeout');
        $billing->processPendingOutbox();

        $this->assertSame('140.0000', $this->totalRevenueCredited());

        $report = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame('RECONCILED', $report['status']);
        $this->assertSame('1400.0000', $report['summary']['consumption_and_commissions']['total_gross']);
        $this->assertSame('140.0000', $report['summary']['consumption_and_commissions']['total_platform_commission']);
        $this->assertSame('1260.0000', $report['summary']['consumption_and_commissions']['total_net_partner_entitlement']);
        $this->assertSame(1, $report['summary']['expired_unused_cards']['expired_with_unused_balance_count']);
        $this->assertFalse($report['summary']['expired_unused_cards']['auto_recognized_as_consumption_revenue']);
    }

    public function test_03_consumption_across_multiple_networks_and_duplicate_accounting_events(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's06-adm3@example.com', 'S06 Admin 3');
        $customer = $this->createUserWithRole('customer_account', 's06-c3@example.com', 'S06 Customer 3');
        $cards = $this->seedApprovedCommercialCards((int) $admin->id, '1000.0000', 1, 1_000_000_000);
        $netA = $this->seedPartnerNetworkRouter('S06-A', '10.60.3.1');
        $netB = $this->seedPartnerNetworkRouter('S06-B', '10.60.3.2');

        /** @var TariffManagerService $tariffs */
        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($netA['partner_id'], $cards['package_id'], '1000.0000', 'YER', now('UTC')->subDay(), (int) $admin->id);
        $tariffs->publishTariffVersion($netB['partner_id'], $cards['package_id'], '1000.0000', 'YER', now('UTC')->subDay(), (int) $admin->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', now('UTC')->subDay(), $netA['partner_id'], $cards['package_id']);
        $tariffs->publishPlatformCommissionRule('15.0000', '0.0000', 'YER', now('UTC')->subDay(), $netB['partner_id'], $cards['package_id']);

        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '1000.0000', 'S06-F3', 's06-f3-idem', (int) $admin->id);
        $order = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $cards['package_id'], 's06-buy-3', 1);
        $card = $order['cards'][0];

        /** @var QuotaRoamingEngine $roaming */
        $roaming = app(QuotaRoamingEngine::class);
        /** @var UsageBillingService $billing */
        $billing = app(UsageBillingService::class);

        // Session 1 on Partner A (400 MB) + duplicate Stop replay
        $authA = $roaming->authorize($netA['nas_identifier'], $card['username'], (string) $card['password'], 's06-multi-a', 'AA:BB:CC:06:03:01', '10.60.3.1');
        $this->ingestPacket($netA['nas_identifier'], 's06-multi-a', $authA, 'Stop', 200_000_000, 200_000_000, 200, 'User-Request');
        $dup = $this->ingestPacket($netA['nas_identifier'], 's06-multi-a', $authA, 'Stop', 200_000_000, 200_000_000, 200, 'User-Request');
        $this->assertSame(0, (int) ($dup['delta_bytes'] ?? 0));

        // Session 2 on Partner B (600 MB)
        $authB = $roaming->authorize($netB['nas_identifier'], $card['username'], (string) $card['password'], 's06-multi-b', 'AA:BB:CC:06:03:02', '10.60.3.2');
        $this->ingestPacket($netB['nas_identifier'], 's06-multi-b', $authB, 'Stop', 300_000_000, 300_000_000, 300, 'Session-Timeout');

        $billing->processPendingOutbox();
        // Replay outbox again -> zero duplicate postings
        $this->assertSame(0, $billing->processPendingOutbox());

        $this->assertSame(2, DB::table('partner_entitlements')->count());
        $entA = DB::table('partner_entitlements')->where('partner_id', $netA['partner_id'])->firstOrFail();
        $entB = DB::table('partner_entitlements')->where('partner_id', $netB['partner_id'])->firstOrFail();

        $this->assertSame('400.0000', $entA->gross_amount);
        $this->assertSame('40.0000', $entA->platform_commission_amount);
        $this->assertSame('360.0000', $entA->net_partner_amount);

        $this->assertSame('600.0000', $entB->gross_amount);
        $this->assertSame('90.0000', $entB->platform_commission_amount);
        $this->assertSame('510.0000', $entB->net_partner_amount);

        $report = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame('RECONCILED', $report['status']);
        $this->assertSame('1000.0000', $report['summary']['consumption_and_commissions']['total_gross']);
        $this->assertSame('130.0000', $report['summary']['consumption_and_commissions']['total_platform_commission']);
        $this->assertSame('870.0000', $report['summary']['consumption_and_commissions']['total_net_partner_entitlement']);
    }

    public function test_04_commission_precision_and_rounding_percentage_fixed_and_compound(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's06-adm4@example.com', 'S06 Admin 4');
        $customer = $this->createUserWithRole('customer_account', 's06-c4@example.com', 'S06 Customer 4');
        $cards = $this->seedApprovedCommercialCards((int) $admin->id, '1000.0000', 3, 1_000_000_000);

        $netPct = $this->seedPartnerNetworkRouter('S06-PCT', '10.60.4.1');
        $netFix = $this->seedPartnerNetworkRouter('S06-FIX', '10.60.4.2');
        $netCmp = $this->seedPartnerNetworkRouter('S06-CMP', '10.60.4.3');

        /** @var TariffManagerService $tariffs */
        $tariffs = app(TariffManagerService::class);
        foreach ([$netPct, $netFix, $netCmp] as $n) {
            $tariffs->publishTariffVersion($n['partner_id'], $cards['package_id'], '1000.0000', 'YER', now('UTC')->subDay(), (int) $admin->id);
        }
        // Percentage-only: 12.5000%
        $tariffs->publishPlatformCommissionRule('12.5000', '0.0000', 'YER', now('UTC')->subDay(), $netPct['partner_id'], $cards['package_id']);
        // Fixed-only: 75.0000 YER
        $tariffs->publishPlatformCommissionRule('0.0000', '75.0000', 'YER', now('UTC')->subDay(), $netFix['partner_id'], $cards['package_id']);
        // Compound: 10.0000% + 25.0000 YER fixed
        $tariffs->publishPlatformCommissionRule('10.0000', '25.0000', 'YER', now('UTC')->subDay(), $netCmp['partner_id'], $cards['package_id']);

        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '3000.0000', 'S06-F4', 's06-f4-idem', (int) $admin->id);
        $order = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $cards['package_id'], 's06-buy-4', 3);

        /** @var QuotaRoamingEngine $roaming */
        $roaming = app(QuotaRoamingEngine::class);
        /** @var UsageBillingService $billing */
        $billing = app(UsageBillingService::class);

        // 1. Percentage-only across 3 fractional byte chunks summing to 1,000,000,000 bytes (zero rounding drift!)
        $c1 = $order['cards'][0];
        $a1 = $roaming->authorize($netPct['nas_identifier'], $c1['username'], (string) $c1['password'], 's06-pct', 'AA:BB:CC:06:04:01', '10.60.4.1');
        $this->ingestPacket($netPct['nas_identifier'], 's06-pct', $a1, 'Interim-Update', 166_666_666, 166_666_667, 100);
        $billing->processPendingOutbox();
        $this->ingestPacket($netPct['nas_identifier'], 's06-pct', $a1, 'Interim-Update', 333_333_333, 333_333_333, 200);
        $billing->processPendingOutbox();
        $this->ingestPacket($netPct['nas_identifier'], 's06-pct', $a1, 'Stop', 500_000_000, 500_000_000, 300, 'Session-Timeout');
        $billing->processPendingOutbox();

        $pctTotals = DB::table('partner_entitlements')
            ->where('partner_id', $netPct['partner_id'])
            ->selectRaw('SUM(gross_amount) AS g, SUM(platform_commission_amount) AS c, SUM(net_partner_amount) AS n')
            ->firstOrFail();
        $this->assertSame('1000.0000', bcadd((string) $pctTotals->g, '0', 4));
        $this->assertSame('125.0000', bcadd((string) $pctTotals->c, '0', 4));
        $this->assertSame('875.0000', bcadd((string) $pctTotals->n, '0', 4));

        // 2. Fixed-only across 2 interims: fixed 75.0000 applied ONCE
        $c2 = $order['cards'][1];
        $a2 = $roaming->authorize($netFix['nas_identifier'], $c2['username'], (string) $c2['password'], 's06-fix', 'AA:BB:CC:06:04:02', '10.60.4.2');
        $this->ingestPacket($netFix['nas_identifier'], 's06-fix', $a2, 'Interim-Update', 200_000_000, 200_000_000, 100);
        $billing->processPendingOutbox();
        $this->ingestPacket($netFix['nas_identifier'], 's06-fix', $a2, 'Stop', 500_000_000, 500_000_000, 200, 'Session-Timeout');
        $billing->processPendingOutbox();

        $fixTotals = DB::table('partner_entitlements')
            ->where('partner_id', $netFix['partner_id'])
            ->selectRaw('SUM(gross_amount) AS g, SUM(platform_commission_amount) AS c, SUM(net_partner_amount) AS n')
            ->firstOrFail();
        $this->assertSame('1000.0000', bcadd((string) $fixTotals->g, '0', 4));
        $this->assertSame('75.0000', bcadd((string) $fixTotals->c, '0', 4));
        $this->assertSame('925.0000', bcadd((string) $fixTotals->n, '0', 4));

        // 3. Compound (10% + 25 fixed) across 2 interims: 100.0000 + 25.0000 = 125.0000
        $c3 = $order['cards'][2];
        $a3 = $roaming->authorize($netCmp['nas_identifier'], $c3['username'], (string) $c3['password'], 's06-cmp', 'AA:BB:CC:06:04:03', '10.60.4.3');
        $this->ingestPacket($netCmp['nas_identifier'], 's06-cmp', $a3, 'Interim-Update', 250_000_000, 250_000_000, 100);
        $billing->processPendingOutbox();
        $this->ingestPacket($netCmp['nas_identifier'], 's06-cmp', $a3, 'Stop', 500_000_000, 500_000_000, 200, 'Session-Timeout');
        $billing->processPendingOutbox();

        $cmpTotals = DB::table('partner_entitlements')
            ->where('partner_id', $netCmp['partner_id'])
            ->selectRaw('SUM(gross_amount) AS g, SUM(platform_commission_amount) AS c, SUM(net_partner_amount) AS n')
            ->firstOrFail();
        $this->assertSame('1000.0000', bcadd((string) $cmpTotals->g, '0', 4));
        $this->assertSame('125.0000', bcadd((string) $cmpTotals->c, '0', 4));
        $this->assertSame('875.0000', bcadd((string) $cmpTotals->n, '0', 4));

        // Verify complete commission snapshot preservation
        $cmpRow = DB::table('partner_entitlements')->where('partner_id', $netCmp['partner_id'])->firstOrFail();
        $snap = json_decode((string) $cmpRow->calculation_snapshot_json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('10.0000', $snap['commission_rate_percent']);
        $this->assertSame('25.0000', $snap['commission_fixed_amount']);

        $report = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame('RECONCILED', $report['status']);
        $this->assertSame(0, $report['discrepancy_count']);
    }

    public function test_05_partial_settlements_explicit_network_allocation_and_legacy_unassigned_payment(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's06-adm5@example.com', 'S06 Admin 5');
        $customer = $this->createUserWithRole('customer_account', 's06-c5@example.com', 'S06 Customer 5');
        $cards = $this->seedApprovedCommercialCards((int) $admin->id, '1000.0000', 2, 1_000_000_000);
        $net1 = $this->seedPartnerNetworkRouter('S06-S1', '10.60.5.1');

        // Add second network under same partner
        $now = now('UTC');
        $net2Id = DB::table('networks')->insertGetId([
            'partner_id' => $net1['partner_id'],
            'code' => 'NET-S06-S2',
            'name' => 'Network S06-S2',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('routers')->insert([
            'partner_id' => $net1['partner_id'],
            'network_id' => $net2Id,
            'nas_identifier' => 'NAS-S06-S2',
            'nas_vpn_ip' => '10.60.5.2',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => encrypt('secret123'),
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        app(TariffManagerService::class)->publishTariffVersion($net1['partner_id'], $cards['package_id'], '1000.0000', 'YER', now('UTC')->subDay(), (int) $admin->id);
        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '2000.0000', 'S06-F5', 's06-f5-idem', (int) $admin->id);
        $order = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $cards['package_id'], 's06-buy-5', 2);

        $roaming = app(QuotaRoamingEngine::class);
        $billing = app(UsageBillingService::class);

        $a1 = $roaming->authorize($net1['nas_identifier'], $order['cards'][0]['username'], (string) $order['cards'][0]['password'], 's06-stl-1', 'AA:BB:CC:06:05:01', '10.60.5.1');
        $this->ingestPacket($net1['nas_identifier'], 's06-stl-1', $a1, 'Stop', 500_000_000, 500_000_000, 200, 'Session-Timeout');
        $a2 = $roaming->authorize('NAS-S06-S2', $order['cards'][1]['username'], (string) $order['cards'][1]['password'], 's06-stl-2', 'AA:BB:CC:06:05:02', '10.60.5.2');
        $this->ingestPacket('NAS-S06-S2', 's06-stl-2', $a2, 'Stop', 500_000_000, 500_000_000, 200, 'Session-Timeout');
        $billing->processPendingOutbox();

        $periodId = (int) DB::table('partner_entitlements')->value('accounting_period_id');
        /** @var MonthlySettlementService $settlement */
        $settlement = app(MonthlySettlementService::class);
        $statementId = $settlement->generateOrRefreshStatement($net1['partner_id'], $periodId, 'YER');
        $settlement->transitionLifecycle($statementId, 'UNDER_REVIEW', (int) $admin->id);
        $settlement->transitionLifecycle($statementId, 'RECONCILED', (int) $admin->id);

        /** @var SettlementEngineService $engine */
        $engine = app(SettlementEngineService::class);

        // Future settlement payments MUST require explicit network allocations
        try {
            $engine->allocateApprovedPayment($statementId, '500.0000', 'NO-ALLOC-REF', 'no-alloc-idem', (int) $admin->id, allowOpenPeriodAllocation: true);
            $this->fail('Payment without explicit network allocations must be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('NETWORK_ALLOCATIONS_REQUIRED', $e->getMessage());
        }

        // Valid partial settlement explicitly allocated to Network 1 (600 YER of 2000 YER)
        $paymentId = $engine->allocateApprovedPayment(
            statementId: $statementId,
            amount: '600.0000',
            paymentReference: 'STL-PARTIAL-01',
            idempotencyKey: 'stl-partial-idem-01',
            actorUserId: (int) $admin->id,
            allowOpenPeriodAllocation: true,
            networkAllocations: [['network_id' => $net1['network_id'], 'amount' => '600.0000']],
        );
        $this->assertGreaterThan(0, $paymentId);
        $this->assertSame('PARTIAL', DB::table('monthly_statements')->where('id', $statementId)->value('payment_status'));
        $this->assertSame('600.0000', DB::table('monthly_statements')->where('id', $statementId)->value('paid_amount'));

        $cleanReport = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame('RECONCILED', $cleanReport['status']);

        // Simulate a legacy unassigned payment (no settlement_payment_allocations row) -> preserved, blocks further unreviewed allocation, flagged in reconciliation
        $legacyJeId = (int) DB::table('settlement_payments')->where('id', $paymentId)->value('journal_entry_id');
        DB::table('settlement_payments')->insert([
            'monthly_statement_id' => $statementId,
            'partner_id' => $net1['partner_id'],
            'idempotency_key' => 'legacy-unassigned-01',
            'payment_reference' => 'LEGACY-REF-01',
            'amount' => '200.0000',
            'currency_code' => 'YER',
            'journal_entry_id' => $legacyJeId,
            'paid_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'recorded_by_user_id' => $admin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('monthly_statements')->where('id', $statementId)->update(['paid_amount' => '800.0000']);

        $legacyReport = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame(1, $legacyReport['legacy_unassigned_payment_count']);
        $this->assertSame('200.0000', $legacyReport['legacy_unassigned_payments'][0]['unassigned_legacy_amount']);
        $this->assertTrue($legacyReport['legacy_unassigned_payments'][0]['preserved_without_mutation']);
        $this->assertContains('LEGACY_UNASSIGNED_PAYMENT', array_column($legacyReport['discrepancies'], 'code'));
    }

    public function test_06_reversed_and_failed_payments_with_immutable_compensating_entries(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's06-adm6@example.com', 'S06 Admin 6');
        $customer = $this->createUserWithRole('customer_account', 's06-c6@example.com', 'S06 Customer 6');
        $cards = $this->seedApprovedCommercialCards((int) $admin->id, '1000.0000', 1, 1_000_000_000);
        $net = $this->seedPartnerNetworkRouter('S06-R6', '10.60.6.1');

        app(TariffManagerService::class)->publishTariffVersion($net['partner_id'], $cards['package_id'], '1000.0000', 'YER', now('UTC')->subDay(), (int) $admin->id);

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $funded = $wallets->fundWalletByAdmin((int) $customer->id, '1500.0000', 'S06-F6', 's06-f6-idem', (int) $admin->id);
        $registryId = (int) DB::table('wallet_funding_evidence_registry')->value('id');

        // Reversed wallet funding via authorized compensating transaction preserves original entry immutably
        $rev = $wallets->reverseWalletFunding($registryId, 'Duplicate external deposit confirmed by bank', 's06-rev-fund-1', (int) $admin->id);
        $this->assertSame('0.0000', $rev['wallet']['balance']);
        $this->assertSame(2, DB::table('customer_wallet_transactions')->count());
        $this->assertSame(2, DB::table('journal_entries')->count());

        // Re-fund and consume 1000 YER so we can test settlement overpayment failure + journal reversal
        $wallets->fundWalletByAdmin((int) $customer->id, '1000.0000', 'S06-F6B', 's06-f6b-idem', (int) $admin->id);
        $order = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $cards['package_id'], 's06-buy-6', 1);
        $auth = app(QuotaRoamingEngine::class)->authorize($net['nas_identifier'], $order['cards'][0]['username'], (string) $order['cards'][0]['password'], 's06-rev-1', 'AA:BB:CC:06:06:01', '10.60.6.1');
        $this->ingestPacket($net['nas_identifier'], 's06-rev-1', $auth, 'Stop', 500_000_000, 500_000_000, 200, 'Session-Timeout');
        app(UsageBillingService::class)->processPendingOutbox();

        $periodId = (int) DB::table('partner_entitlements')->value('accounting_period_id');
        $settlement = app(MonthlySettlementService::class);
        $statementId = $settlement->generateOrRefreshStatement($net['partner_id'], $periodId, 'YER');
        $settlement->transitionLifecycle($statementId, 'UNDER_REVIEW', (int) $admin->id);
        $settlement->transitionLifecycle($statementId, 'RECONCILED', (int) $admin->id);

        // Failed settlement overpayment (> 1000 YER) must leave zero partial state
        $engine = app(SettlementEngineService::class);
        $journalCountBefore = DB::table('journal_entries')->count();
        try {
            $engine->allocateApprovedPayment(
                statementId: $statementId,
                amount: '1200.0000',
                paymentReference: 'OVERPAY-FAIL',
                idempotencyKey: 'overpay-fail-idem',
                actorUserId: (int) $admin->id,
                allowOpenPeriodAllocation: true,
                networkAllocations: [['network_id' => $net['network_id'], 'amount' => '1200.0000']],
            );
            $this->fail('Overpayment must fail.');
        } catch (DomainException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
        $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());
        $this->assertSame('0.0000', DB::table('monthly_statements')->where('id', $statementId)->value('paid_amount'));

        // Valid payment followed by authorized compensating journal reversal via JournalCorrectionService
        $payId = $engine->allocateApprovedPayment(
            statementId: $statementId,
            amount: '400.0000',
            paymentReference: 'PAY-TO-REVERSE',
            idempotencyKey: 'pay-to-reverse-idem',
            actorUserId: (int) $admin->id,
            allowOpenPeriodAllocation: true,
            networkAllocations: [['network_id' => $net['network_id'], 'amount' => '400.0000']],
        );
        $payJeId = (int) DB::table('settlement_payments')->where('id', $payId)->value('journal_entry_id');

        /** @var JournalCorrectionService $corrections */
        $corrections = app(JournalCorrectionService::class);
        $revJeId = $corrections->reverse($payJeId, 'rev-pay-je-1', 'Bank wire bounced after settlement dispatch', (int) $admin->id);
        $this->assertGreaterThan($payJeId, $revJeId);
        $this->assertSame($payJeId, (int) DB::table('journal_entries')->where('id', $revJeId)->value('reverses_journal_entry_id'));

        $report = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame('RECONCILED', $report['status']);
        $this->assertTrue($report['summary']['journals']['trial_balance_balanced']);
    }

    public function test_wallet_reversal_accepts_the_full_idempotency_key_length_and_replays_without_duplicate_debit(): void
    {
        $admin = $this->createUserWithRole('super_admin', 'wallet-rev-admin@example.com', 'Wallet Reversal Admin');
        $customer = $this->createUserWithRole('customer_account', 'wallet-rev-customer@example.com', 'Wallet Reversal Customer');
        $wallets = app(CustomerWalletService::class);
        $wallets->fundWalletByAdmin((int) $customer->id, '1500.0000', 'REV-FUND', 'rev-fund-original', (int) $admin->id);
        $registryId = (int) DB::table('wallet_funding_evidence_registry')->value('id');
        $originalJournal = (int) DB::table('wallet_funding_evidence_registry')->where('id', $registryId)->value('journal_entry_id');
        $key = str_repeat('r', 128);
        $reason = 'Duplicate funding confirmed';
        $result = $wallets->reverseWalletFunding($registryId, $reason, $key, (int) $admin->id);
        $replay = $wallets->reverseWalletFunding($registryId, $reason, $key, (int) $admin->id);

        $this->assertSame('0.0000', $result['wallet']['balance']);
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame($result['reversal_journal_entry_id'], $replay['reversal_journal_entry_id']);
        $this->assertDatabaseHas('journal_entries', [
            'id' => $result['reversal_journal_entry_id'],
            'reverses_journal_entry_id' => $originalJournal,
        ]);
        $this->assertDatabaseCount('customer_wallet_transactions', 2);
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_generic_ledger_corrections_cannot_bypass_wallet_domain_accounting(): void
    {
        $admin = $this->createUserWithRole('super_admin', 'wallet-guard-admin@example.com', 'Wallet Guard Admin');
        $customer = $this->createUserWithRole('customer_account', 'wallet-guard-customer@example.com', 'Wallet Guard Customer');
        $wallets = app(CustomerWalletService::class);
        $funded = $wallets->fundWalletByAdmin((int) $customer->id, '1500.0000', 'GUARD-FUND', 'guard-fund-key', (int) $admin->id);
        $entryId = (int) $funded['transaction']['journal_entry_id'];
        $registryId = (int) $funded['funding_registry_id'];
        $walletId = (int) $funded['transaction']['wallet_id'];
        $liabilityId = (int) DB::table('customer_wallets')->where('id', $walletId)->value('ledger_account_id');
        $cashId = (int) DB::table('ledger_accounts')->where('code', 'ASSET:PLATFORM_CASH:YER')->value('id');
        $ledger = app(DoubleEntryLedgerService::class);
        $otherLiabilityId = $ledger->ensureAccount('LIABILITY:GUARD_TEST:YER', 'Test non-wallet liability', 'LIABILITY');
        $otherEntryId = $ledger->postEntry(
            idempotencyKey: 'guard-other-entry',
            eventType: 'GUARD_TEST',
            referenceType: 'test_entry',
            referenceId: 'GUARD-OTHER',
            description: 'Non-wallet test entry',
            lines: [
                ['account_id' => $cashId, 'debit' => '10.0000'],
                ['account_id' => $otherLiabilityId, 'credit' => '10.0000'],
            ],
        );

        $this->actingAs($admin, 'sanctum');
        $this->postJson("/api/v1/admin/ledger/entries/{$entryId}/reverse", [
            'idempotency_key' => 'guard-reverse',
            'reason' => 'Generic reversal must be rejected',
        ])->assertStatus(422)->assertJsonPath('error.code', 'REVERSAL_REJECTED')
            ->assertJsonPath('error.message', 'WALLET_DOMAIN_CORRECTION_REQUIRED: Use the dedicated wallet correction workflow.');
        $this->postJson("/api/v1/admin/ledger/entries/{$entryId}/adjust", [
            'idempotency_key' => 'guard-adjust-origin',
            'reason' => 'Generic adjustment of wallet entry must be rejected',
            'lines' => [
                ['account_id' => $cashId, 'debit' => '5.0000'],
                ['account_id' => $otherLiabilityId, 'credit' => '5.0000'],
            ],
        ])->assertStatus(422)->assertJsonPath('error.code', 'ADJUSTMENT_REJECTED')
            ->assertJsonPath('error.message', 'WALLET_DOMAIN_CORRECTION_REQUIRED: Use the dedicated wallet correction workflow.');
        $this->postJson("/api/v1/admin/ledger/entries/{$otherEntryId}/adjust", [
            'idempotency_key' => 'guard-adjust-lines',
            'reason' => 'Generic adjustment of wallet liability must be rejected',
            'lines' => [
                ['account_id' => $liabilityId, 'debit' => '20.0000'],
                ['account_id' => $cashId, 'credit' => '20.0000'],
            ],
        ])->assertStatus(422)->assertJsonPath('error.code', 'ADJUSTMENT_REJECTED')
            ->assertJsonPath('error.message', 'WALLET_DOMAIN_CORRECTION_REQUIRED: Manual journal corrections cannot post to wallet liability accounts.');

        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertDatabaseCount('customer_wallet_transactions', 1);
        $this->assertSame('1500.0000', $ledger->accountBalance($liabilityId));
        $this->assertDatabaseHas('customer_wallets', ['id' => $walletId, 'balance' => '1500.0000']);
        $this->assertDatabaseHas('wallet_funding_evidence_registry', ['id' => $registryId, 'status' => 'CONSUMED']);

        $reversal = $wallets->reverseWalletFunding($registryId, 'Confirmed funding correction', 'guard-domain-reverse', (int) $admin->id);
        $this->assertSame('0.0000', $reversal['wallet']['balance']);
        $this->assertSame('0.0000', $ledger->accountBalance($liabilityId));
        $this->assertDatabaseCount('journal_entries', 3);
        $this->assertDatabaseCount('customer_wallet_transactions', 2);
        $this->assertDatabaseHas('wallet_funding_evidence_registry', ['id' => $registryId, 'status' => 'REVERSED']);
    }

    public function test_07_delayed_accounting_events_and_historical_price_changes(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's06-adm7@example.com', 'S06 Admin 7');
        $customer = $this->createUserWithRole('customer_account', 's06-c7@example.com', 'S06 Customer 7');
        // Keep the full grant covered even by the later 2000 YER/GB version; historical event remains 500 MB.
        $cards = $this->seedApprovedCommercialCards((int) $admin->id, '1000.0000', 1, 500_000_000);
        $net = $this->seedPartnerNetworkRouter('S06-D7', '10.60.7.1');

        $t1 = Carbon::now('UTC')->subDays(5);
        $t2 = Carbon::now('UTC')->subDays(1);

        /** @var TariffManagerService $tariffs */
        $tariffs = app(TariffManagerService::class);
        // Historical tariff v1 (effective T1 - 1d): 1000 YER/GB, 10% commission
        $tariffV1 = $tariffs->publishTariffVersion($net['partner_id'], $cards['package_id'], '1000.0000', 'YER', $t1->copy()->subDay(), (int) $admin->id);
        $commV1 = $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', $t1->copy()->subDay(), $net['partner_id'], $cards['package_id']);

        // Current tariff v2 (effective T2): 1500 YER/GB, 20% commission
        $tariffs->publishTariffVersion($net['partner_id'], $cards['package_id'], '1500.0000', 'YER', $t2, (int) $admin->id);
        $tariffs->publishPlatformCommissionRule('20.0000', '0.0000', 'YER', $t2, $net['partner_id'], $cards['package_id']);

        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '1000.0000', 'S06-F7', 's06-f7-idem', (int) $admin->id);
        $order = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $cards['package_id'], 's06-buy-7', 1);
        $voucherId = (int) $order['cards'][0]['voucher_id'];

        // Simulate a delayed accounting event observed at T1 (before price change at T2), arriving now
        $resId = DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'partner_id' => $net['partner_id'],
            'router_id' => $net['router_id'],
            'reserved_bytes' => 500_000_000,
            'reserved_seconds' => 300,
            'state' => 'RELEASED_VERIFIED',
            'created_at_utc' => $t1,
        ]);
        $sessId = DB::table('roaming_sessions')->insertGetId([
            'session_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'reservation_id' => $resId,
            'partner_id' => $net['partner_id'],
            'network_id' => $net['network_id'],
            'router_id' => $net['router_id'],
            'nas_identifier' => $net['nas_identifier'],
            'acct_session_id' => 'delayed-sess-7',
            'class_token' => 'delayed-cls-7',
            'state' => 'CLOSED_VERIFIED',
            'started_at_utc' => $t1->format('Y-m-d H:i:s.u'),
        ]);
        $rawObsId = DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', 'delayed-obs-7'),
            'router_id' => $net['router_id'],
            'roaming_session_id' => $sessId,
            'status_type' => 'Stop',
            'input_octets_64' => 250_000_000,
            'output_octets_64' => 250_000_000,
            'session_time_seconds' => 300,
            'received_at_utc' => now('UTC'),
        ]);
        $usageId = DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'delayed-usage-7',
            'raw_observation_id' => $rawObsId,
            'roaming_session_id' => $sessId,
            'voucher_id' => $voucherId,
            'partner_id' => $net['partner_id'],
            'network_id' => $net['network_id'],
            'router_id' => $net['router_id'],
            'delta_bytes' => 500_000_000,
            'delta_seconds' => 300,
            'observed_at_utc' => $t1->format('Y-m-d H:i:s.u'),
        ]);

        // Reconcile delayed unposted usage -> MUST use historical Tariff v1 (1000/GB) & Commission v1 (10%)
        $rec = app(BillingReconciliationService::class)->reconcileUnpostedUsage();
        $this->assertSame(1, $rec['posted_count']);

        $ent = DB::table('partner_entitlements')->where('accepted_usage_id', $usageId)->firstOrFail();
        $this->assertSame($tariffV1, (int) $ent->tariff_version_id);
        $this->assertSame($commV1, (int) $ent->commission_rule_version_id);
        $this->assertSame('500.0000', $ent->gross_amount);
        $this->assertSame('50.0000', $ent->platform_commission_amount);
        $this->assertSame('450.0000', $ent->net_partner_amount);

        // Publish Tariff v3 later -> historical entitlement and reconciliation remain completely unaffected
        $tariffs->publishTariffVersion($net['partner_id'], $cards['package_id'], '2000.0000', 'YER', now('UTC')->addHour(), (int) $admin->id);

        $report = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $this->assertSame('RECONCILED', $report['status']);
        $this->assertSame(0, $report['discrepancy_count']);
    }

    public function test_08_independent_reconciliation_detects_all_injected_discrepancies_without_mutating_records(): void
    {
        $financeAdmin = $this->createUserWithRole('finance_admin', 's06-fin@example.com', 'S06 Finance Admin');
        $customer = $this->createUserWithRole('customer_account', 's06-c8@example.com', 'S06 Customer 8');
        $cards = $this->seedApprovedCommercialCards((int) $financeAdmin->id, '1000.0000', 1, 1_000_000_000);
        $net = $this->seedPartnerNetworkRouter('S06-D8', '10.60.8.1');

        app(TariffManagerService::class)->publishTariffVersion($net['partner_id'], $cards['package_id'], '1000.0000', 'YER', now('UTC')->subDay(), (int) $financeAdmin->id);
        app(TariffManagerService::class)->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', now('UTC')->subDay(), $net['partner_id'], $cards['package_id']);

        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '1500.0000', 'S06-F8', 's06-f8-idem', (int) $financeAdmin->id);
        $order = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $cards['package_id'], 's06-buy-8', 1);
        $auth = app(QuotaRoamingEngine::class)->authorize($net['nas_identifier'], $order['cards'][0]['username'], (string) $order['cards'][0]['password'], 's06-disc-1', 'AA:BB:CC:06:08:01', '10.60.8.1');
        $this->ingestPacket($net['nas_identifier'], 's06-disc-1', $auth, 'Stop', 500_000_000, 500_000_000, 200, 'Session-Timeout');
        app(UsageBillingService::class)->processPendingOutbox();

        $periodId = (int) DB::table('partner_entitlements')->value('accounting_period_id');
        $settlement = app(MonthlySettlementService::class);
        $statementId = $settlement->generateOrRefreshStatement($net['partner_id'], $periodId, 'YER');
        $settlement->transitionLifecycle($statementId, 'UNDER_REVIEW', (int) $financeAdmin->id);
        $settlement->transitionLifecycle($statementId, 'RECONCILED', (int) $financeAdmin->id);
        $payId = app(SettlementEngineService::class)->allocateApprovedPayment(
            statementId: $statementId,
            amount: '500.0000',
            paymentReference: 'STL-D8-01',
            idempotencyKey: 'stl-d8-idem-01',
            actorUserId: (int) $financeAdmin->id,
            allowOpenPeriodAllocation: true,
            networkAllocations: [['network_id' => $net['network_id'], 'amount' => '500.0000']],
        );

        // Non-finance customer must be denied access to independent reconciliation endpoint
        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/admin/ledger/independent-reconciliation')
            ->assertStatus(403);

        // Deliberately inject 7 distinct financial anomalies directly in DB (simulating corruption/bugs)
        $revAccountId = app(DoubleEntryLedgerService::class)->ensureAccount('REVENUE:PLATFORM_FEE:YER', 'Platform Fee', 'REVENUE', 'PLATFORM', null, 'YER');
        $purchaseJeId = (int) $order['order']['journal_entry_id'];

        // 1 & 2. Unbalanced journal entry + Unauthorized revenue recognition on card purchase
        DB::table('journal_lines')->insert([
            'journal_entry_id' => $purchaseJeId,
            'ledger_account_id' => $revAccountId,
            'debit_amount' => '0.0000',
            'credit_amount' => '25.0000',
        ]);

        // 3. Wallet balance drift (stored 777.0000 vs derived 500.0000)
        DB::table('customer_wallets')->where('user_id', $customer->id)->update(['balance' => '777.0000']);

        // 4. Orphaned wallet transaction (dangling non-existent journal_entry_id)
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('customer_wallet_transactions')->insert([
            'wallet_id' => (int) DB::table('customer_wallets')->where('user_id', $customer->id)->value('id'),
            'user_id' => $customer->id,
            'idempotency_key' => 'orphan-tx-d8',
            'transaction_type' => 'ADMIN_FUNDING',
            'direction' => 'CREDIT',
            'amount' => '50.0000',
            'balance_before' => '500.0000',
            'balance_after' => '550.0000',
            'currency_code' => 'YER',
            'reference_type' => 'admin_funding',
            'reference_id' => 'orphan-ref-d8',
            'journal_entry_id' => 999999,
            'created_at' => now('UTC'),
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        // 5. Entitlement calculation drift (tampered commission 99.0000 vs independent 100.0000)
        $entId = (int) DB::table('partner_entitlements')->value('id');
        DB::table('partner_entitlements')->where('id', $entId)->update([
            'platform_commission_amount' => '99.0000',
            'net_partner_amount' => '901.0000',
        ]);

        // 6. Settlement paid_amount mismatch (tampered 450.0000 vs payments sum 500.0000)
        DB::table('monthly_statements')->where('id', $statementId)->update(['paid_amount' => '450.0000']);

        // 7. Legacy unassigned payment (delete its network allocation row to simulate legacy payment)
        DB::table('settlement_payment_allocations')->where('settlement_payment_id', $payId)->delete();

        // Execute via authorized Finance Admin API endpoint
        $response = $this->actingAs($financeAdmin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/independent-reconciliation')
            ->assertStatus(200)
            ->json('data.reconciliation');

        $this->assertSame('DISCREPANCIES_FOUND', $response['status']);
        $codes = array_column($response['discrepancies'], 'code');

        $this->assertContains('UNBALANCED_JOURNAL_ENTRY', $codes);
        $this->assertContains('GLOBAL_TRIAL_BALANCE_IMBALANCE', $codes);
        $this->assertContains('UNAUTHORIZED_REVENUE_RECOGNITION', $codes);
        $this->assertContains('WALLET_BALANCE_MISMATCH', $codes);
        $this->assertContains('ORPHANED_WALLET_TRANSACTION', $codes);
        $this->assertContains('ENTITLEMENT_CALCULATION_DRIFT', $codes);
        $this->assertContains('SETTLEMENT_PAID_AMOUNT_MISMATCH', $codes);
        $this->assertContains('LEGACY_UNASSIGNED_PAYMENT', $codes);

        // Verify strictly READ-ONLY: historical records were NOT silently mutated/repaired
        $this->assertSame('777.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame('99.0000', DB::table('partner_entitlements')->where('id', $entId)->value('platform_commission_amount'));
        $this->assertSame('450.0000', DB::table('monthly_statements')->where('id', $statementId)->value('paid_amount'));
    }
    public function test_independent_reconciliation_detects_wrong_effective_tariff_and_balanced_wrong_account(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's06-scope-admin@example.com', 'Scope Admin');
        $customer = $this->createUserWithRole('customer_account', 's06-scope-customer@example.com', 'Scope Customer');
        $cards = $this->seedApprovedCommercialCards((int) $admin->id, '1000.0000', 1, 1_000_000_000);
        $net = $this->seedPartnerNetworkRouter('S06-SCOPE', '10.60.9.1');
        $tariffs = app(TariffManagerService::class);
        $shared = $tariffs->publishTariffVersion(null, (int) $cards['package_id'], '1000.0000', 'YER', now('UTC')->subDay(), (int) $admin->id);
        $specific = $tariffs->publishTariffVersion($net['partner_id'], (int) $cards['package_id'], '1000.0000', 'YER', now('UTC')->subHour(), (int) $admin->id, networkId: $net['network_id']);
        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '1000.0000', 'S06-SCOPE-FUND', 's06-scope-fund', (int) $admin->id);
        $order = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, $cards['package_id'], 's06-scope-buy', 1);
        $auth = app(QuotaRoamingEngine::class)->authorize($net['nas_identifier'], $order['cards'][0]['username'], (string) $order['cards'][0]['password'], 's06-scope-sess', 'AA:BB:CC:06:09:01', '10.60.9.1');
        $this->ingestPacket($net['nas_identifier'], 's06-scope-sess', $auth, 'Stop', 250_000_000, 250_000_000, 200, 'Session-Timeout');
        app(UsageBillingService::class)->processPendingOutbox();

        $entitlement = DB::table('partner_entitlements')->firstOrFail();
        $this->assertSame($specific, (int) $entitlement->tariff_version_id);
        $this->assertSame('RECONCILED', app(IndependentFinancialReconciliationService::class)->runFullReconciliation()['status']);

        // The wrong effective version has exactly the same rate, so a
        // calculator which trusts the pinned ID cannot detect this corruption.
        DB::table('partner_entitlements')->where('id', $entitlement->id)->update(['tariff_version_id' => $shared]);
        $wrongAccount = app(DoubleEntryLedgerService::class)->ensureAccount('LIABILITY:SYNTHETIC_WRONG_ACCOUNT:YER', 'Synthetic wrong account', 'LIABILITY', currencyCode: 'YER');
        DB::table('journal_lines')->where('journal_entry_id', $entitlement->journal_entry_id)->where('credit_amount', '>', 0)
            ->update(['ledger_account_id' => $wrongAccount]);

        $report = app(IndependentFinancialReconciliationService::class)->runFullReconciliation();
        $codes = array_column($report['discrepancies'], 'code');
        $this->assertContains('ENTITLEMENT_TARIFF_SELECTION_MISMATCH', $codes);
        $this->assertContains('ENTITLEMENT_JOURNAL_SOURCE_MISMATCH', $codes);
        $this->assertNotContains('UNBALANCED_JOURNAL_ENTRY', $codes);
        $this->assertSame($shared, (int) DB::table('partner_entitlements')->where('id', $entitlement->id)->value('tariff_version_id'));
    }

}
