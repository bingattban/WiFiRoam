<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

/**
 * Stage 12 — FreeRADIUS and MikroTik RouterOS Integration Qualification Suite.
 *
 * Verifies end-to-end customer wallet purchasing -> FIFO allocation -> RouterOS v6/v7 RADIUS attribute mapping
 * -> first-auth activation -> multi-network roaming -> 64-bit Gigawords rollover accounting -> duplicate/out-of-order
 * protection -> delayed accounting reconciliation -> simultaneous-device enforcement -> per-network financial
 * commission & partner entitlement attribution on live MariaDB 10.11.
 */
final class Stage12RadiusMikrotikQualificationTest extends TestCase
{
    use RefreshDatabase;

    private string $radiusToken = 's12-phpunit-radius-token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config([
            'wifi_roam.release_access.customer_accounts_enabled' => true,
            'wifi_roam.radius_internal_token' => $this->radiusToken,
        ]);
    }

    public function test_01_purchased_10gb_card_roams_across_v7_and_v6_networks_with_gigawords_accounting_and_financial_attribution(): void
    {
        $admin = $this->createUserWithRole('super_admin', 's12-adm@example.test', 'S12 Admin');
        $customer = $this->createUserWithRole('customer_account', 's12-cust@example.test', 'S12 Customer');

        $pA = SyntheticRoamingFixtures::createPartner('S12-P-A');
        $pB = SyntheticRoamingFixtures::createPartner('S12-P-B');
        $nA = SyntheticRoamingFixtures::createNetwork($pA, 'NET-S12-V7');
        $nB = SyntheticRoamingFixtures::createNetwork($pB, 'NET-S12-V6');
        SyntheticRoamingFixtures::createRouter($pA, $nA, 'nas-s12-v7', '10.250.0.21', 'V7');
        SyntheticRoamingFixtures::createRouter($pB, $nB, 'nas-s12-v6', '10.250.0.22', 'V6');

        $now = Carbon::now('UTC');
        /** @var TariffManagerService $tariffs */
        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($pA, null, '100.0000', 'YER', $now->copy()->subDay(), (int) $admin->id);
        $tariffs->publishPlatformCommissionRule('20.0000', '0.0000', 'YER', $now->copy()->subDay(), $pA);
        $tariffs->publishTariffVersion($pB, null, '150.0000', 'YER', $now->copy()->subDay(), (int) $admin->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', $now->copy()->subDay(), $pB);

        /** @var PackageManagerService $pkgMgr */
        $pkgMgr = app(PackageManagerService::class);
        $pkg = $pkgMgr->createPackageWithInitialVersion([
            'code' => 'PKG-S12-10GB',
            'name_en' => 'Stage 12 10GB Roaming',
            'name_ar' => 'تجوال 10 جيجابايت',
            'data_limit_bytes' => 10_000_000_000,
            'time_limit_seconds' => 86400,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'list_price' => '1500.0000',
            'currency_code' => 'YER',
        ], (int) $admin->id);

        /** @var VoucherGeneratorService $gen */
        $gen = app(VoucherGeneratorService::class);
        $batch = $gen->generateBatch((int) $pkg['version_id'], 2, 'COMMERCIAL_PREPAID', actorUserId: (int) $admin->id);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);

        app(CustomerWalletService::class)->fundWalletByAdmin((int) $customer->id, '3000.0000', 'S12-REF-01', 's12-fund-1', (int) $admin->id);
        $purchase = app(CustomerCardPurchaseService::class)->purchaseCard((int) $customer->id, (int) $pkg['package_id'], 's12-buy-1', 1);

        $card = $purchase['cards'][0];
        $voucherId = (int) $card['voucher_id'];
        $username = (string) $card['username'];

        // After purchase, card MUST remain unactivated
        $vRow = DB::table('vouchers')->where('id', $voucherId)->first();
        $this->assertNull($vRow->activated_at_utc);
        $this->assertNull($vRow->expires_at_utc);

        // Unallocated second card in same batch MUST be rejected by RADIUS
        $unallocatedUser = (string) $batch['vouchers'][1]['username'];
        $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/authorize', [
                'username' => $unallocatedUser,
                'password' => $unallocatedUser,
                'nas_id' => 'nas-s12-v7',
                'nas_src_ip' => '10.250.0.21',
                'acct_session_id' => 's12-unalloc-1',
            ])->assertStatus(401);

        // Spoofed NAS source IP MUST be rejected
        $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/authorize', [
                'username' => $username,
                'password' => $username,
                'nas_id' => 'nas-s12-v7',
                'nas_src_ip' => '10.250.0.22',
                'acct_session_id' => 's12-spoof-1',
            ])->assertStatus(401);

        // First authorized auth on RouterOS v7 Network A -> Access-Accept with 64-bit 10 GB split
        $authA = $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/authorize', [
                'username' => $username,
                'password' => $username,
                'nas_id' => 'nas-s12-v7',
                'nas_src_ip' => '10.250.0.21',
                'acct_session_id' => 's12-sess-a',
            ])->assertOk();

        $authA->assertJsonPath('reply:Mikrotik-Total-Limit-Gigawords', 2);
        $authA->assertJsonPath('reply:Mikrotik-Total-Limit', 1410065408);
        $authA->assertJsonPath('reply:Acct-Interim-Interval', 300);

        $activatedRow = DB::table('vouchers')->where('id', $voucherId)->first();
        $this->assertNotNull($activatedRow->activated_at_utc);
        $this->assertNotNull($activatedRow->expires_at_utc);
        $originalActivatedAt = (string) $activatedRow->activated_at_utc;
        $originalExpiresAt = (string) $activatedRow->expires_at_utc;

        // Simultaneous second session on RouterOS v6 Network B MUST be rejected
        $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/authorize', [
                'username' => $username,
                'password' => $username,
                'nas_id' => 'nas-s12-v6',
                'nas_src_ip' => '10.250.0.22',
                'acct_session_id' => 's12-sess-compete',
            ])->assertStatus(401);

        // Accounting Start -> Interim 5GB (Gigawords=1) -> Duplicate 5GB -> Out-of-Order 2GB -> Stop 6GB
        $this->postAcct('Start', $username, 'nas-s12-v7', '10.250.0.21', 's12-sess-a', 0, 0, 0, 0, 0);
        $this->postAcct('Interim-Update', $username, 'nas-s12-v7', '10.250.0.21', 's12-sess-a', 500_000_000, 0, 205_032_704, 1, 300);
        $this->postAcct('Interim-Update', $username, 'nas-s12-v7', '10.250.0.21', 's12-sess-a', 500_000_000, 0, 205_032_704, 1, 300);
        $this->postAcct('Interim-Update', $username, 'nas-s12-v7', '10.250.0.21', 's12-sess-a', 500_000_000, 0, 1_500_000_000, 0, 120);
        $this->postAcct('Stop', $username, 'nas-s12-v7', '10.250.0.21', 's12-sess-a', 1_500_000_000, 0, 205_032_704, 1, 600);

        // Roam to RouterOS v6 Network B -> exact remaining 4.0 GB, continuous un-reset validity
        $authB = $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/authorize', [
                'username' => $username,
                'password' => $username,
                'nas_id' => 'nas-s12-v6',
                'nas_src_ip' => '10.250.0.22',
                'acct_session_id' => 's12-sess-b',
            ])->assertOk();
        $authB->assertJsonPath('reply:Mikrotik-Total-Limit', 4_000_000_000);

        $afterRoamRow = DB::table('vouchers')->where('id', $voucherId)->first();
        $this->assertSame($originalActivatedAt, (string) $afterRoamRow->activated_at_utc);
        $this->assertSame($originalExpiresAt, (string) $afterRoamRow->expires_at_utc);

        // Consume 2.0 GB on Network B and Stop
        $this->postAcct('Start', $username, 'nas-s12-v6', '10.250.0.22', 's12-sess-b', 0, 0, 0, 0, 0);
        $this->postAcct('Stop', $username, 'nas-s12-v6', '10.250.0.22', 's12-sess-b', 500_000_000, 0, 1_500_000_000, 0, 300);

        // Verify unified remaining balance = 2.0 GB
        $q1 = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->first();
        $this->assertSame(2_000_000_000, (int) $q1->total_bytes_granted - (int) $q1->confirmed_bytes_consumed);

        // Process outbox billing and verify per-network financial attribution
        app(UsageBillingService::class)->processPendingOutbox(50);

        // Network A: 6 GB * 100 YER = 600 YER gross, 20% commission = 120 YER, net = 480 YER
        $entA = DB::table('partner_entitlements')
            ->where('partner_id', $pA)
            ->selectRaw('COALESCE(SUM(gross_amount),0) AS g, COALESCE(SUM(platform_commission_amount),0) AS c, COALESCE(SUM(net_partner_amount),0) AS n')
            ->first();
        $this->assertSame('600.0000', bcadd((string) $entA->g, '0', 4));
        $this->assertSame('120.0000', bcadd((string) $entA->c, '0', 4));
        $this->assertSame('480.0000', bcadd((string) $entA->n, '0', 4));

        // Network B: 2 GB * 150 YER = 300 YER gross, 10% commission = 30 YER, net = 270 YER
        $entB = DB::table('partner_entitlements')
            ->where('partner_id', $pB)
            ->selectRaw('COALESCE(SUM(gross_amount),0) AS g, COALESCE(SUM(platform_commission_amount),0) AS c, COALESCE(SUM(net_partner_amount),0) AS n')
            ->first();
        $this->assertSame('300.0000', bcadd((string) $entB->g, '0', 4));
        $this->assertSame('30.0000', bcadd((string) $entB->c, '0', 4));
        $this->assertSame('270.0000', bcadd((string) $entB->n, '0', 4));
    }

    public function test_02_delayed_accounting_stop_after_reconnection_reconciles_positive_unbilled_delta_idempotently(): void
    {
        $pA = SyntheticRoamingFixtures::createPartner('S12-DELAY-A');
        $nA = SyntheticRoamingFixtures::createNetwork($pA, 'NET-S12-DELAY');
        SyntheticRoamingFixtures::createRouter($pA, $nA, 'nas-s12-delay', '10.250.0.31', 'V7');

        $vVer = SyntheticRoamingFixtures::createPackageVariant('PKG-S12-DELAY', 'EQUAL_CREDENTIALS', 5_000_000_000, 7200, 86400);
        $voucher = app(VoucherGeneratorService::class)->generateBatch($vVer, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/authorize', [
                'username' => $voucher['username'],
                'password' => $voucher['username'],
                'nas_id' => 'nas-s12-delay',
                'nas_src_ip' => '10.250.0.31',
                'acct_session_id' => 's12-delay-sess-1',
            ])->assertOk();

        $this->postAcct('Start', $voucher['username'], 'nas-s12-delay', '10.250.0.31', 's12-delay-sess-1', 0, 0, 0, 0, 0);
        // Interim at 1 GB before link drop
        $this->postAcct('Interim-Update', $voucher['username'], 'nas-s12-delay', '10.250.0.31', 's12-delay-sess-1', 400_000_000, 0, 600_000_000, 0, 180);
        $q2a = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(4_000_000_000, (int) $q2a->total_bytes_granted - (int) $q2a->confirmed_bytes_consumed);

        // Delayed Stop arrives later with 1.5 GB total (0.5 GB unbilled delta)
        $this->postAcct('Stop', $voucher['username'], 'nas-s12-delay', '10.250.0.31', 's12-delay-sess-1', 600_000_000, 0, 900_000_000, 0, 300);
        $q2 = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(3_500_000_000, (int) $q2->total_bytes_granted - (int) $q2->confirmed_bytes_consumed);

        // Replaying the same delayed Stop must be idempotent (0 additional deduction)
        $this->postAcct('Stop', $voucher['username'], 'nas-s12-delay', '10.250.0.31', 's12-delay-sess-1', 600_000_000, 0, 900_000_000, 0, 300);
        $q2 = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(3_500_000_000, (int) $q2->total_bytes_granted - (int) $q2->confirmed_bytes_consumed);
    }

    public function test_03_hotspot_only_and_local_breakout_architecture_templates_contain_zero_pppoe(): void
    {
        $v7Path = dirname(base_path()).'/infra/network/vpn/mikrotik-v7-wireguard.rsc.template';
        $v6Path = dirname(base_path()).'/infra/network/vpn/mikrotik-v6-ikev2-ipsec.rsc.template';

        if (! file_exists($v7Path) || ! file_exists($v6Path)) {
            $this->markTestSkipped('Infra templates not mounted adjacent to isolated backend runner.');
        }

        $v7 = (string) file_get_contents($v7Path);
        $v6 = (string) file_get_contents($v6Path);

        $this->assertStringContainsString('service=hotspot', $v7);
        $this->assertStringContainsString('allowed-address=10.250.0.1/32', $v7);
        $this->assertStringContainsString('persistent-keepalive=25s', $v7);
        $this->assertStringNotContainsStringIgnoringCase('pppoe', $v7);

        $this->assertStringContainsString('service=hotspot', $v6);
        $this->assertStringContainsString('dst-address=10.250.0.1/32', $v6);
        $this->assertStringContainsString('exchange-mode=ike2', $v6);
        $this->assertStringNotContainsStringIgnoringCase('pppoe', $v6);
    }

    private function postAcct(
        string $statusType,
        string $username,
        string $nasId,
        string $nasIp,
        string $sessionId,
        int $inOctets,
        int $inGigawords,
        int $outOctets,
        int $outGigawords,
        int $sessionTime,
    ): void {
        $this->withHeaders(['X-Radius-Internal-Token' => $this->radiusToken])
            ->postJson('/api/internal/radius/accounting', [
                'username' => $username,
                'nas_id' => $nasId,
                'nas_src_ip' => $nasIp,
                'acct_session_id' => $sessionId,
                'status_type' => $statusType,
                'in_octets' => $inOctets,
                'in_gigawords' => $inGigawords,
                'out_octets' => $outOctets,
                'out_gigawords' => $outGigawords,
                'session_time' => $sessionTime,
            ])->assertOk();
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
}
