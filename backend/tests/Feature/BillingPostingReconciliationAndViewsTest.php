<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\BillingReconciliationService;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class BillingPostingReconciliationAndViewsTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $email, string $roleSlug, ?int $partnerId = null): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::query()->create([
            'name' => $roleSlug.' User',
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'status' => 'ACTIVE',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        if ($partnerId !== null) {
            DB::table('tenant_memberships')->insert([
                'user_id' => $user->id,
                'partner_id' => $partnerId,
                'role_id' => $roleId,
                'status' => 'ACTIVE',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        return $user;
    }

    public function test_failed_posting_leaves_no_false_entitlement_and_durable_recovery_replays_once(): void
    {
        $reconciliation = app(BillingReconciliationService::class);
        $tariffs = app(TariffManagerService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $gen = app(VoucherGeneratorService::class);

        $partnerA = SyntheticRoamingFixtures::createPartner('REC-A');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-REC-A');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-rec-a', '10.200.17.10', 'V7');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-REC-1', 'CODE_ONLY', 1000000000, 3600, 86400, '200.0000');
        $voucher = $gen->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        // Accept 500 MB usage BEFORE any approved tariff exists (simulating blocker / worker failure after commit)
        $roaming->authorize('nas-rec-a', $voucher['username'], '', 'sess-rec-1', null, '10.200.17.10');
        $acct->ingest('nas-rec-a', 'sess-rec-1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.17.10');
        $acct->ingest('nas-rec-a', 'sess-rec-1', 'Stop', 500000000, 0, 0, 0, 120, null, 'User-Request', null, '10.200.17.10');

        // First reconciliation attempt fails cleanly with visible blocker and ZERO false entitlement/journal
        $pass1 = $reconciliation->reconcileUnpostedUsage();
        $this->assertSame(0, $pass1['posted_count']);
        $this->assertSame(1, $pass1['blocked_count']);
        $this->assertStringContainsString('No active approved tariff version', $pass1['blockers'][0]['reason']);
        $this->assertSame(0, DB::table('partner_entitlements')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('event_type', 'PARTNER_USAGE_ENTITLEMENT')->count());

        $reportBlocked = $reconciliation->reconciliationReport();
        $this->assertSame(1, $reportBlocked['unposted_usage_count']);
        $this->assertCount(1, $reportBlocked['blocked_events']);

        // Now publish approved tariff and run Artisan wifi-roam:reconcile-billing TWICE (idempotent recovery)
        $tariffs->publishTariffVersion($partnerA, null, '100.0000', 'YER', Carbon::parse('2026-01-01 00:00:00', 'UTC'), null);

        Artisan::call('wifi-roam:reconcile-billing');
        Artisan::call('wifi-roam:reconcile-billing');

        $this->assertSame(1, DB::table('partner_entitlements')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('event_type', 'PARTNER_USAGE_ENTITLEMENT')->count());

        $reportFinal = $reconciliation->reconciliationReport();
        $this->assertSame(0, $reportFinal['unposted_usage_count']);
        $this->assertTrue($reportFinal['ledger_reconciled']);
        $this->assertSame('50.0000', $reportFinal['entitlement_gross_total']);
        $this->assertSame('50.0000', $reportFinal['ledger_entitlement_debit_total']);
    }

    public function test_authorized_tariff_management_and_strict_partner_tenant_isolation(): void
    {
        $partnerA = SyntheticRoamingFixtures::createPartner('ISO-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('ISO-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-ISO-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-ISO-B');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-iso-a', '10.200.17.21', 'V7');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-iso-b', '10.200.17.22', 'V7');

        $financeAdmin = $this->createUserWithRole('fin-177@wifiroam.test', 'finance_admin');
        $ownerA = $this->createUserWithRole('owner-a-177@wifiroam.test', 'partner_owner', $partnerA);
        $ownerB = $this->createUserWithRole('owner-b-177@wifiroam.test', 'partner_owner', $partnerB);

        // Partner cannot publish tariffs or view admin billing endpoints (403)
        $this->actingAs($ownerA, 'sanctum')
            ->postJson('/api/v1/admin/billing/tariffs', [
                'partner_id' => $partnerA,
                'rate_per_gb' => '500.0000',
                'currency_code' => 'YER',
                'effective_from_utc' => '2026-01-01 00:00:00',
            ])
            ->assertStatus(403);
        $this->actingAs($ownerA, 'sanctum')->getJson('/api/v1/admin/billing/reconciliation')->assertStatus(403);

        // Reject numeric exponent syntax and out-of-scale money before BCMath/SQL.
        foreach (['1e3', '100.00001', '100000000000000.0000'] as $invalidRate) {
            $this->actingAs($financeAdmin, 'sanctum')
                ->postJson('/api/v1/admin/billing/tariffs', [
                    'partner_id' => $partnerA,
                    'rate_per_gb' => $invalidRate,
                    'currency_code' => 'YER',
                    'effective_from_utc' => '2026-01-01 00:00:00',
                ])->assertUnprocessable();
        }

        // Finance Admin publishes tariffs for A (100 YER/GB) and B (200 YER/GB)
        $this->actingAs($financeAdmin, 'sanctum')
            ->postJson('/api/v1/admin/billing/tariffs', [
                'partner_id' => $partnerA,
                'rate_per_gb' => '100.0000',
                'currency_code' => 'YER',
                'effective_from_utc' => '2026-01-01 00:00:00',
            ])
            ->assertStatus(201);

        $this->actingAs($financeAdmin, 'sanctum')
            ->postJson('/api/v1/admin/billing/tariffs', [
                'partner_id' => $partnerB,
                'rate_per_gb' => '200.0000',
                'currency_code' => 'YER',
                'effective_from_utc' => '2026-01-01 00:00:00',
            ])
            ->assertStatus(201);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-ISO-1', 'CODE_ONLY', 2000000000, 7200, 86400, '500.0000');
        $gen = app(VoucherGeneratorService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $voucher = $gen->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        // 0.5 GB on A (50 YER), then 0.5 GB on B (100 YER)
        $roaming->authorize('nas-iso-a', $voucher['username'], '', 'sess-iso-a', null, '10.200.17.21');
        $acct->ingest('nas-iso-a', 'sess-iso-a', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.17.21');
        $acct->ingest('nas-iso-a', 'sess-iso-a', 'Stop', 500000000, 0, 0, 0, 60, null, 'User-Request', null, '10.200.17.21');

        $roaming->authorize('nas-iso-b', $voucher['username'], '', 'sess-iso-b', null, '10.200.17.22');
        $acct->ingest('nas-iso-b', 'sess-iso-b', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.17.22');
        $acct->ingest('nas-iso-b', 'sess-iso-b', 'Stop', 500000000, 0, 0, 0, 60, null, 'User-Request', null, '10.200.17.22');

        Artisan::call('wifi-roam:reconcile-billing');

        // Partner A sees ONLY Partner A's 50.0000 entitlement and ZERO Partner B records
        $respA = $this->actingAs($ownerA, 'sanctum')
            ->getJson('/api/v1/partner/billing/entitlements')
            ->assertStatus(200)
            ->assertJsonPath('data.confirmed_total_net', '50.0000')
            ->assertJsonCount(1, 'data.entitlements');
        $this->assertSame($partnerA, $respA->json('data.entitlements.0.partner_id'));

        $this->actingAs($ownerA, 'sanctum')
            ->getJson("/api/v1/partner/billing/entitlements?partner_id={$partnerA}&network_id={$netA}")
            ->assertOk()
            ->assertJsonCount(1, 'data.entitlements');
        $this->getJson("/api/v1/partner/billing/entitlements?partner_id={$partnerB}")->assertForbidden();
        $this->getJson("/api/v1/partner/billing/entitlements?network_id={$netB}")->assertForbidden();

        // Partner B sees ONLY Partner B's 100.0000 entitlement
        $respB = $this->actingAs($ownerB, 'sanctum')
            ->getJson('/api/v1/partner/billing/entitlements')
            ->assertStatus(200)
            ->assertJsonPath('data.confirmed_total_net', '100.0000')
            ->assertJsonCount(1, 'data.entitlements');
        $this->assertSame($partnerB, $respB->json('data.entitlements.0.partner_id'));

        // Admin sees both (150.0000 total) + reconciled ledger
        $this->actingAs($financeAdmin, 'sanctum')
            ->getJson('/api/v1/admin/billing/entitlements')
            ->assertStatus(200)
            ->assertJsonPath('data.confirmed_total_net', '150.0000')
            ->assertJsonCount(2, 'data.entitlements');

        $this->actingAs($financeAdmin, 'sanctum')
            ->getJson('/api/v1/admin/billing/reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('data.reconciliation.ledger_reconciled', true);
    }
}
