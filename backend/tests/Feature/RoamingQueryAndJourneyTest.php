<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class RoamingQueryAndJourneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_partner_scoped_session_queries_and_statistics_separate_verified_customers_from_guest_vouchers(): void
    {
        $partnerA = SyntheticRoamingFixtures::createPartner('Q13-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('Q13-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-Q13-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-Q13-B');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-q13-a', '10.99.14.1');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-q13-b', '10.99.14.2');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-Q13-2GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 2_000_000_000,
            timeLimitSeconds: 7200,
            validityDurationSeconds: 86400,
        );

        $generator = app(VoucherGeneratorService::class);
        $batch = $generator->generateBatch(
            packageVersionId: $versionId,
            quantity: 3,
            fundingType: 'COMMERCIAL_PREPAID',
            markAsSold: true,
        );

        $boundVoucher = $batch['vouchers'][0];
        $guestVoucher = $batch['vouchers'][1];
        $partnerBVoucher = $batch['vouchers'][2];

        // Create verified optional customer account and bind voucher #1
        $customer = User::query()->create([
            'name' => 'Verified Customer',
            'email' => 'customer-q13@wifiroam.test',
            'password' => Hash::make('Cust#Pass123'),
            'status' => 'ACTIVE',
        ]);
        DB::table('voucher_customer_links')->insert([
            'voucher_id' => $boundVoucher['id'],
            'customer_user_id' => $customer->id,
            'linked_at_utc' => now('UTC'),
        ]);

        // Create Partner A user
        $partnerAUser = User::query()->create([
            'name' => 'Partner A Owner',
            'email' => 'partner-a-q13@wifiroam.test',
            'password' => Hash::make('PartnerA#Pass123'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert([
            'user_id' => $partnerAUser->id,
            'role_id' => DB::table('roles')->where('slug', 'partner_owner')->value('id'),
        ]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $partnerAUser->id,
            'role_id' => DB::table('roles')->where('slug', 'partner_owner')->value('id'),
            'partner_id' => $partnerA,
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);

        // Session 1 (Partner A, verified customer, ACTIVE)
        $auth1 = $roaming->authorize('nas-q13-a', $boundVoucher['username'], $boundVoucher['username'], 'sess-q13-1', 'AA:BB:CC:00:00:01');
        $this->assertSame('ACCEPT', $auth1['decision']);

        // Session 2 & 3 (Partner A, SAME unbound guest voucher used on 2 different MACs: 1 historical + 1 active)
        $auth2 = $roaming->authorize('nas-q13-a', $guestVoucher['username'], $guestVoucher['username'], 'sess-q13-2', 'AA:BB:CC:00:00:02');
        $this->assertSame('ACCEPT', $auth2['decision']);
        $accounting->ingest('nas-q13-a', 'sess-q13-2', 'Stop', 100_000_000, 0, 100_000_000, 0, 120, $auth2['reply_attributes']['Class'], 'User-Request');

        $auth3 = $roaming->authorize('nas-q13-a', $guestVoucher['username'], $guestVoucher['username'], 'sess-q13-3', 'AA:BB:CC:00:00:99');
        $this->assertSame('ACCEPT', $auth3['decision']);

        // Session 4 (Partner B, must NEVER appear in Partner A results)
        $auth4 = $roaming->authorize('nas-q13-b', $partnerBVoucher['username'], $partnerBVoucher['username'], 'sess-q13-4', 'DD:EE:FF:00:00:01');
        $this->assertSame('ACCEPT', $auth4['decision']);

        // Partner A queries own sessions -> sees 3 sessions (all partner_id == $partnerA), zero secrets
        $listResp = $this->actingAs($partnerAUser, 'sanctum')
            ->getJson('/api/v1/partner/sessions')
            ->assertOk();

        $sessions = $listResp->json('data.sessions');
        $this->assertCount(3, $sessions);
        foreach ($sessions as $s) {
            $this->assertSame($partnerA, $s['partner_id']);
            $this->assertArrayNotHasKey('class_token', $s);
            $this->assertArrayNotHasKey('secret_verifier', $s);
        }

        // Cross-partner network_id filter is strictly forbidden (403)
        $this->actingAs($partnerAUser, 'sanctum')
            ->getJson("/api/v1/partner/sessions?network_id={$netB}")
            ->assertStatus(403);
        $this->actingAs($partnerAUser, 'sanctum')
            ->getJson("/api/v1/partner/sessions/stats?network_id={$netB}")
            ->assertStatus(403);

        // Partner A statistics separate verified optional-account customer (1) from unbound guest voucher (1)
        $this->actingAs($partnerAUser, 'sanctum')
            ->getJson('/api/v1/partner/sessions/stats')
            ->assertOk()
            ->assertJsonPath('data.scope', 'UNIFIED_ROAMING_ONLY')
            ->assertJsonPath('data.local_only_vouchers_excluded', true)
            ->assertJsonPath('data.total_sessions_count', 3)
            ->assertJsonPath('data.active_sessions_count', 2)
            ->assertJsonPath('data.historical_sessions_count', 1)
            ->assertJsonPath('data.distinct_unified_vouchers_count', 2)
            ->assertJsonPath('data.verified_optional_account_customers_count', 1)
            ->assertJsonPath('data.guest_vouchers_unknown_holders_count', 1);
    }

    /**
     * Step 13.8: Logical software integration evidence (not hardware certification)
     * Exercises 10 GB voucher roaming A -> B -> C -> deny D + competing attempt + missing closure reconciliation
     * using the single centralized QuotaRoamingEngine and UsageAccountingEngine.
     */
    public function test_logical_roaming_journey_10gb_across_networks_a_b_c_denies_d_and_handles_uncertain_reconciliation(): void
    {
        $partners = [];
        $nas = [];
        foreach (['A', 'B', 'C', 'D'] as $idx => $letter) {
            $pId = SyntheticRoamingFixtures::createPartner("J13-{$letter}");
            $nId = SyntheticRoamingFixtures::createNetwork($pId, "NET-J13-{$letter}");
            SyntheticRoamingFixtures::createRouter($pId, $nId, "nas-j13-{$letter}", '10.99.15.'.($idx + 1));
            $partners[$letter] = $pId;
            $nas[$letter] = "nas-j13-{$letter}";
        }

        // 10 GB decimal (A19: 10 * 1,000,000,000 bytes)
        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-J13-10GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 10_000_000_000,
            timeLimitSeconds: 36_000,
            validityDurationSeconds: 86_400,
        );

        $generator = app(VoucherGeneratorService::class);
        $batch = $generator->generateBatch(
            packageVersionId: $versionId,
            quantity: 2,
            fundingType: 'COMMERCIAL_PREPAID',
            markAsSold: true,
        );

        $voucher1 = $batch['vouchers'][0];
        $voucher2 = $batch['vouchers'][1];

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);

        // --- Journey 1: 10 GB consumed across A (3 GB) -> B (4 GB) -> C (3 GB) -> D denied ---
        // Network A: Authorize 10 GB (2 gigawords + 1,410,065,408 low octets)
        $authA = $roaming->authorize($nas['A'], $voucher1['username'], $voucher1['username'], 'j13-sess-A');
        $this->assertSame('ACCEPT', $authA['decision']);
        $this->assertSame(2, $authA['reply_attributes']['Mikrotik-Total-Limit-Gigawords']);
        $this->assertSame(1_410_065_408, $authA['reply_attributes']['Mikrotik-Total-Limit']);

        // Competing concurrent attempt on B while A is active MUST be rejected (no overlapping allocation)
        $competingB = $roaming->authorize($nas['B'], $voucher1['username'], $voucher1['username'], 'j13-sess-B-compete');
        $this->assertSame('REJECT', $competingB['decision']);
        $this->assertSame('GLOBAL_SINGLE_SESSION_CONFLICT', $competingB['reason_code']);

        // Interim 1.5 GB + Stop at 3 GB on Network A
        $accounting->ingest($nas['A'], 'j13-sess-A', 'Interim-Update', 500_000_000, 0, 1_000_000_000, 0, 600, $authA['reply_attributes']['Class']);
        $accounting->ingest($nas['A'], 'j13-sess-A', 'Stop', 1_000_000_000, 0, 2_000_000_000, 0, 1200, $authA['reply_attributes']['Class'], 'User-Request');

        // Network B: Authorize remaining 7 GB, Stop at 4 GB (remaining 3 GB)
        $authB = $roaming->authorize($nas['B'], $voucher1['username'], $voucher1['username'], 'j13-sess-B');
        $this->assertSame('ACCEPT', $authB['decision']);
        $this->assertSame(1, $authB['reply_attributes']['Mikrotik-Total-Limit-Gigawords']);
        $this->assertSame(2_705_032_704, $authB['reply_attributes']['Mikrotik-Total-Limit']);

        $accounting->ingest($nas['B'], 'j13-sess-B', 'Stop', 1_000_000_000, 0, 3_000_000_000, 0, 1800, $authB['reply_attributes']['Class'], 'User-Request');

        // Network C: Authorize remaining 3 GB, Stop at 3 GB (total 10 GB accepted, remaining 0)
        $authC = $roaming->authorize($nas['C'], $voucher1['username'], $voucher1['username'], 'j13-sess-C');
        $this->assertSame('ACCEPT', $authC['decision']);
        $this->assertSame(0, $authC['reply_attributes']['Mikrotik-Total-Limit-Gigawords']);
        $this->assertSame(3_000_000_000, $authC['reply_attributes']['Mikrotik-Total-Limit']);

        $accounting->ingest($nas['C'], 'j13-sess-C', 'Stop', 1_000_000_000, 0, 2_000_000_000, 0, 1200, $authC['reply_attributes']['Class'], 'Session-Timeout');

        // Verify exact 10 GB accepted, remaining 0, voucher EXHAUSTED
        $quota1 = DB::table('voucher_quotas')->where('voucher_id', $voucher1['id'])->first();
        $this->assertSame(10_000_000_000, (int) $quota1->confirmed_bytes_consumed);
        $this->assertSame(0, (int) $quota1->active_bytes_reserved);
        $this->assertSame(0, (int) $quota1->uncertain_bytes_locked);
        $this->assertSame('EXHAUSTED', (string) DB::table('vouchers')->where('id', $voucher1['id'])->value('status'));

        // Network D: Denied because quota is exhausted
        $denyD = $roaming->authorize($nas['D'], $voucher1['username'], $voucher1['username'], 'j13-sess-D');
        $this->assertSame('REJECT', $denyD['decision']);
        $this->assertSame('VOUCHER_NOT_ELIGIBLE_EXHAUSTED', $denyD['reason_code']);

        // --- Journey 2: Missing closure -> UNCERTAIN locked -> approved reconciliation -> B allowed ---
        $admin = User::query()->create([
            'name' => 'Ops Reconciler',
            'email' => 'ops-j13@wifiroam.test',
            'password' => Hash::make('Ops#Pass123'),
            'status' => 'ACTIVE',
        ]);

        $auth2A = $roaming->authorize($nas['A'], $voucher2['username'], $voucher2['username'], 'j13-v2-A');
        $this->assertSame('ACCEPT', $auth2A['decision']);
        $accounting->ingest($nas['A'], 'j13-v2-A', 'Interim-Update', 500_000_000, 0, 1_500_000_000, 0, 600, $auth2A['reply_attributes']['Class']);

        // Missing closure on A -> conservatively lock 8 GB as UNCERTAIN
        $roaming->markSessionUncertain((int) $auth2A['session_id'], 'LINK_LOST_NO_STOP');

        // Uncertain exposure MUST NOT be reissued on Network B
        $deny2B = $roaming->authorize($nas['B'], $voucher2['username'], $voucher2['username'], 'j13-v2-B');
        $this->assertSame('REJECT', $deny2B['decision']);
        $this->assertSame('UNCERTAIN_RESERVATION_LOCKED', $deny2B['reason_code']);

        // Approved reconciliation confirms 1 GB additional usage -> 3 GB total consumed, 7 GB safely released
        DB::table('coa_requests')->insert([
            'roaming_session_id' => (int) $auth2A['session_id'],
            'router_id' => (int) DB::table('roaming_sessions')->where('id', (int) $auth2A['session_id'])->value('router_id'),
            'request_type' => 'DISCONNECT',
            'status' => 'ACK',
            'reason_code' => 'VERIFIED_DISCONNECT_ACK',
            'created_at_utc' => now('UTC'),
        ]);
        $roaming->reconcileUncertainSession((int) $auth2A['session_id'], 1_000_000_000, (int) $admin->id, 'VERIFIED_ROUTER_COUNTER_AUDIT');

        $auth2B = $roaming->authorize($nas['B'], $voucher2['username'], $voucher2['username'], 'j13-v2-B');
        $this->assertSame('ACCEPT', $auth2B['decision']);
        $this->assertSame(1, $auth2B['reply_attributes']['Mikrotik-Total-Limit-Gigawords']);
        $this->assertSame(2_705_032_704, $auth2B['reply_attributes']['Mikrotik-Total-Limit']); // 7 GB exact
    }
}
