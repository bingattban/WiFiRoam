<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Finance\Services\LedgerQueryService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Sales\Services\AgentCommissionService;
use App\Modules\Sales\Services\AgentInventoryService;
use App\Modules\Sales\Services\AgentManagerService;
use App\Modules\Sales\Services\RewardsManagerService;
use App\Modules\Sales\Services\SalesRefundAndCancellationService;
use App\Modules\Sales\Services\VoucherSalesService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class SalesPromotionsViewsAndQualificationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::query()->create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'status' => 'ACTIVE',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    public function test_partner_sponsored_promotional_usage_preserves_serving_partner_entitlement_and_reconciles_sponsor_budget(): void
    {
        $rewards = app(RewardsManagerService::class);
        $tariffs = app(TariffManagerService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);
        $ledgerQueries = app(LedgerQueryService::class);

        $admin = $this->createUserWithRole('admin-1807@wifiroam.test', 'finance_admin');

        $sponsorPartner = SyntheticRoamingFixtures::createPartner('SPON-1807');
        $servingPartner = SyntheticRoamingFixtures::createPartner('SERV-1807');
        $servingNet = SyntheticRoamingFixtures::createNetwork($servingPartner, 'NET-SERV-1807');
        SyntheticRoamingFixtures::createRouter($servingPartner, $servingNet, 'nas-serv-1807', '10.200.18.107', 'V7');

        $now = Carbon::now('UTC');
        $tariffs->publishTariffVersion(null, null, '100.0000', 'YER', $now->copy()->subHour(), (int) $admin->id);

        $budgetId = DB::table('promotional_budgets')->insertGetId([
            'sponsor_type' => 'PARTNER',
            'sponsor_partner_id' => $sponsorPartner,
            'name' => 'Sponsor Partner Welcome Promo',
            'total_budget_amount' => '500.0000',
            'reserved_amount' => '0.0000',
            'consumed_amount' => '0.0000',
            'currency_code' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-1807-SPON', 'CODE_ONLY', 2000000000, 3600, 86400, '200.0000');
        $campaignId = $rewards->createCampaign(
            code: 'PARTNER-WELCOME-1807',
            name: 'Partner Sponsored Free 2GB',
            campaignType: 'SPONSORED_ALLOWANCE',
            promotionalBudgetId: $budgetId,
            packageVersionId: $variantId,
            maxIssuances: 2,
            startsAtUtc: $now->copy()->subHour(),
            endsAtUtc: $now->copy()->addDay(),
            actorUserId: (int) $admin->id,
        );

        $issued = $rewards->issueCampaignReward($campaignId, 'rew:1807:1', (int) $admin->id, 'guest-1807');
        $this->assertSame('200.0000', (string) DB::table('promotional_budgets')->where('id', $budgetId)->value('reserved_amount'));

        $roaming->authorize('nas-serv-1807', $issued['username'], '', 'sess-1807-1', 'EE:18:07:00:00:01', '10.200.18.107');
        $acct->ingest('nas-serv-1807', 'sess-1807-1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.107');
        $acct->ingest('nas-serv-1807', 'sess-1807-1', 'Stop', 500000000, 0, 1000000000, 0, 300, null, 'User-Request', null, '10.200.18.107');

        $this->assertSame(1, $billing->processPendingOutbox());

        $ent = DB::table('partner_entitlements')->where('partner_id', $servingPartner)->first();
        $this->assertNotNull($ent);
        $this->assertSame('150.0000', (string) $ent->gross_amount);
        $this->assertSame('150.0000', (string) $ent->net_partner_amount);

        /** @var array<string, mixed> $snap */
        $snap = json_decode((string) $ent->calculation_snapshot_json, true);
        $this->assertSame('PROMO_PARTNER', $snap['funding_type']);
        $this->assertSame('PARTNER', $snap['sponsor_type']);
        $this->assertSame($sponsorPartner, $snap['sponsor_partner_id']);
        $this->assertSame($budgetId, $snap['promotional_budget_id']);

        $budgetAfter = DB::table('promotional_budgets')->where('id', $budgetId)->first();
        $this->assertSame('50.0000', (string) $budgetAfter->reserved_amount);
        $this->assertSame('150.0000', (string) $budgetAfter->consumed_amount);

        $tb = $ledgerQueries->trialBalance(null, 'YER');
        $this->assertTrue($tb['is_balanced']);
    }

    public function test_agent_views_enforce_strict_isolation_and_full_sales_promotions_qualification_reconciles(): void
    {
        config(['wifi_roam.release_access.agent_sales_enabled' => true]); // Retained deferred agent implementation.
        $agents = app(AgentManagerService::class);
        $inventory = app(AgentInventoryService::class);
        $sales = app(VoucherSalesService::class);
        $commissions = app(AgentCommissionService::class);
        $refunds = app(SalesRefundAndCancellationService::class);
        $rewards = app(RewardsManagerService::class);
        $tariffs = app(TariffManagerService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);
        $ledgerQueries = app(LedgerQueryService::class);
        $gen = app(VoucherGeneratorService::class);

        $financeAdmin = $this->createUserWithRole('finance-1808@wifiroam.test', 'finance_admin');
        $userA = $this->createUserWithRole('agentA-1808@wifiroam.test', 'sales_agent');
        $userB = $this->createUserWithRole('agentB-1808@wifiroam.test', 'sales_agent');

        $agentA = $agents->registerAgent((int) $userA->id, 'Agent Alpha', actorUserId: (int) $financeAdmin->id);
        $agentB = $agents->registerAgent((int) $userB->id, 'Agent Beta', actorUserId: (int) $financeAdmin->id);

        $now = Carbon::now('UTC');
        $agents->publishAgentCommissionRule($agentA, '10.0000', '0.0000', 'YER', $now->copy()->subHour(), (int) $financeAdmin->id);
        $agents->publishAgentCommissionRule($agentB, '5.0000', '0.0000', 'YER', $now->copy()->subHour(), (int) $financeAdmin->id);

        $partner = SyntheticRoamingFixtures::createPartner('QUAL-1809');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-QUAL-1809');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-qual-1809', '10.200.18.109', 'V7');
        $tariffs->publishTariffVersion(null, null, '100.0000', 'YER', $now->copy()->subHour(), (int) $financeAdmin->id);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-1809', 'CODE_ONLY', 1000000000, 3600, 86400, '200.0000');
        $batch = $gen->generateBatch($variantId, 4, 'COMMERCIAL_PREPAID', markAsSold: false);

        $allocA = $inventory->allocateBatchToAgent((int) $batch['batch_id'], $agentA, 'ALLOC-A-1809', (int) $financeAdmin->id, 3);
        $allocB = $inventory->allocateBatchToAgent((int) $batch['batch_id'], $agentB, 'ALLOC-B-1809', (int) $financeAdmin->id, 1);

        $sales->sellVoucher($allocA['allocated_voucher_ids'][0], $agentA, 'sale:1809:a1', (int) $userA->id, 'SR-A1', 'PR-A1', externalSourceReference: 'EXT-sale:1809:a1');
        $saleA2 = $sales->sellVoucher($allocA['allocated_voucher_ids'][1], $agentA, 'sale:1809:a2', (int) $userA->id, 'SR-A2', 'PR-A2', externalSourceReference: 'EXT-sale:1809:a2');
        $refunds->cancelVoucherSafely($allocA['allocated_voucher_ids'][1], 'ADMIN_ACCESS_CANCEL', (int) $financeAdmin->id);

        $sales->sellVoucher($allocB['allocated_voucher_ids'][0], $agentB, 'sale:1809:b1', (int) $userB->id, 'SR-B1', 'PR-B1', externalSourceReference: 'EXT-sale:1809:b1');
        $commissions->settleEarnedCommissions($agentB, 'YER', 'payout:1809:b1', (int) $financeAdmin->id);

        $vA1Username = (string) DB::table('vouchers')->where('id', $allocA['allocated_voucher_ids'][0])->value('username_display');
        $roaming->authorize('nas-qual-1809', $vA1Username, '', 'sess-qual-a1', 'FF:18:09:00:00:01', '10.200.18.109');
        $acct->ingest('nas-qual-1809', 'sess-qual-a1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.109');
        $acct->ingest('nas-qual-1809', 'sess-qual-a1', 'Stop', 500000000, 0, 500000000, 0, 300, null, 'User-Request', null, '10.200.18.109');
        $billing->processPendingOutbox();

        $budgetId = DB::table('promotional_budgets')->insertGetId([
            'sponsor_type' => 'PLATFORM',
            'sponsor_partner_id' => null,
            'name' => 'Qualification Promo',
            'total_budget_amount' => '300.0000',
            'reserved_amount' => '0.0000',
            'consumed_amount' => '0.0000',
            'currency_code' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $campId = $rewards->createCampaign('QUAL-PROMO', 'Qual Free', 'FREE_VOUCHER', $budgetId, $variantId, 2, $now->copy()->subHour(), $now->copy()->addDay(), (int) $financeAdmin->id);
        $rewards->issueCampaignReward($campId, 'rew:1809:1', (int) $financeAdmin->id);

        $resA = $this->actingAs($userA, 'sanctum')
            ->getJson("/api/v1/agent/sales/overview?agent_id={$agentB}")
            ->assertStatus(200)
            ->assertJsonPath('data.agent.id', $agentA)
            ->assertJsonPath('data.inventory_summary.allocated_count', 1)
            ->assertJsonPath('data.inventory_summary.sold_count', 2)
            ->assertJsonPath('data.inventory_summary.cancelled_count', 0)
            ->assertJsonPath('data.sales_summary.orders_count', 2)
            ->assertJsonPath('data.sales_summary.gross_sales_total', '400.0000')
            ->assertJsonPath('data.commission_summary.earned_unpaid_total', '40.0000')
            ->assertJsonPath('data.commission_summary.reversed_total', '0.0000');
        $this->assertCount(2, $resA->json('data.sales_orders'));

        $this->actingAs($userB, 'sanctum')
            ->getJson('/api/v1/agent/sales/overview')
            ->assertStatus(200)
            ->assertJsonPath('data.agent.id', $agentB)
            ->assertJsonPath('data.inventory_summary.allocated_count', 0)
            ->assertJsonPath('data.inventory_summary.sold_count', 1)
            ->assertJsonPath('data.commission_summary.paid_total', '10.0000')
            ->assertJsonPath('data.commission_summary.earned_unpaid_total', '0.0000');

        $this->actingAs($userA, 'sanctum')->getJson('/api/v1/admin/sales/report')->assertStatus(403);

        $this->actingAs($financeAdmin, 'sanctum')
            ->getJson('/api/v1/admin/sales/report?currency_code=YER')
            ->assertStatus(200)
            ->assertJsonPath('data.report.commercial_sales.orders_count', 3)
            ->assertJsonPath('data.report.commercial_sales.gross_sales_total', '600.0000')
            ->assertJsonPath('data.report.commercial_sales.approved_refunds_count', 0)
            ->assertJsonPath('data.report.commercial_sales.approved_refunds_total', '0.0000')
            ->assertJsonPath('data.report.agent_commissions.earned_unpaid_total', '40.0000')
            ->assertJsonPath('data.report.agent_commissions.paid_total', '10.0000')
            ->assertJsonPath('data.report.agent_commissions.reversed_total', '0.0000')
            ->assertJsonPath('data.report.promotional_budgets.0.issued_rewards_count', 1);

        $tb = $ledgerQueries->trialBalance(null, 'YER');
        $this->assertTrue($tb['is_balanced']);
        $this->assertSame($tb['total_debits'], $tb['total_credits']);
    }
}
