<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Sales\Services\AgentCommissionService;
use App\Modules\Sales\Services\AgentManagerService;
use App\Modules\Sales\Services\RewardsManagerService;
use App\Modules\Sales\Services\SalesRefundAndCancellationService;
use App\Modules\Sales\Services\VoucherSalesService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class CommissionsRefundsAndRewardsTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        return User::query()->create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'status' => 'ACTIVE',
        ]);
    }

    public function test_agent_commission_version_change_idempotent_payout_and_linked_reversal(): void
    {
        $agents = app(AgentManagerService::class);
        $sales = app(VoucherSalesService::class);
        $commissions = app(AgentCommissionService::class);
        $refunds = app(SalesRefundAndCancellationService::class);
        $gen = app(VoucherGeneratorService::class);

        $admin = $this->createUser('admin-1804@wifiroam.test');
        $agentUser = $this->createUser('agent-1804@wifiroam.test');
        $agentId = $agents->registerAgent((int) $agentUser->id, 'Distributor A', actorUserId: (int) $admin->id);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-1804', 'CODE_ONLY', 1000000000, 3600, 86400, '1000.0000');
        $vouchers = $gen->generateBatch($variantId, 4, 'COMMERCIAL_PREPAID', markAsSold: false)['vouchers'];

        $agents->publishAgentCommissionRule($agentId, '10.0000', '0.0000', 'YER', Carbon::now('UTC')->subDays(2), (int) $admin->id);
        $order1 = $sales->sellVoucher($vouchers[0]['id'], $agentId, 'sale:1804:1', (int) $agentUser->id, externalSourceReference: 'EXT-sale:1804:1');

        $agents->publishAgentCommissionRule($agentId, '15.0000', '0.0000', 'YER', Carbon::now('UTC')->subSecond(), (int) $admin->id);
        $order2 = $sales->sellVoucher($vouchers[1]['id'], $agentId, 'sale:1804:2', (int) $agentUser->id, externalSourceReference: 'EXT-sale:1804:2');
        $order3 = $sales->sellVoucher($vouchers[2]['id'], $agentId, 'sale:1804:3', (int) $agentUser->id, externalSourceReference: 'EXT-sale:1804:3');

        $this->assertSame('100.0000', (string) DB::table('agent_commission_records')->where('sales_order_id', $order1)->value('commission_amount'));
        $this->assertSame('150.0000', (string) DB::table('agent_commission_records')->where('sales_order_id', $order2)->value('commission_amount'));

        // ADR-011: Ordinary customer refund is disabled fail-closed
        try {
            $refunds->approveFullRefund($order3, 'CUSTOMER_CANCELLED', 'ref:1804:3', (int) $admin->id);
            $this->fail('Expected CUSTOMER_REFUND_DISABLED_BY_POLICY.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CUSTOMER_REFUND_DISABLED_BY_POLICY', $e->getMessage());
        }

        // A package-specific confirmed-usage agreement overrides the general external-sale
        // agreement, but earns no commission merely because the voucher was sold.
        $packageId = (int) DB::table('package_versions')->where('id', $variantId)->value('package_id');
        $agents->publishAgentCommissionRule(
            $agentId,
            '25.0000',
            '10.0000',
            'YER',
            Carbon::now('UTC'),
            (int) $admin->id,
            packageId: $packageId,
            commissionBasis: 'CONFIRMED_USAGE',
        );
        $order4 = $sales->sellVoucher(
            $vouchers[3]['id'],
            $agentId,
            'sale:1804:4',
            (int) $agentUser->id,
            saleReference: 'SR-1804-4',
            paymentReference: 'PR-1804-4',
            externalSourceReference: 'EXTERNAL-1804-4',
        );
        $this->assertSame('0.0000', (string) DB::table('sales_orders')->where('id', $order4)->value('commission_amount'));
        $this->assertNull(DB::table('sales_orders')->where('id', $order4)->value('commission_rule_version_id'));
        $this->assertDatabaseMissing('agent_commission_records', ['sales_order_id' => $order4]);
        $journalId = DB::table('sales_orders')->where('id', $order4)->value('journal_entry_id');
        $this->assertSame(2, DB::table('journal_lines')->where('journal_entry_id', $journalId)->count());

        // All 3 earned commissions (100 + 150 + 150 = 400.0000) settle idempotently
        $payout1 = $commissions->settleEarnedCommissions($agentId, 'YER', 'payout:1804:1', (int) $admin->id);
        $payoutReplay = $commissions->settleEarnedCommissions($agentId, 'YER', 'payout:1804:1', (int) $admin->id);

        $this->assertSame('400.0000', $payout1['paid_amount']);
        $this->assertSame(3, $payout1['settled_record_count']);
        $this->assertSame($payout1['payout_journal_entry_id'], $payoutReplay['payout_journal_entry_id']);
        $this->assertSame(1, DB::table('journal_entries')->where('event_type', 'AGENT_COMMISSION_PAYOUT')->count());
    }

    public function test_permitted_rejected_and_partial_refunds_enforce_active_session_guard_and_no_negative_quota(): void
    {
        $sales = app(VoucherSalesService::class);
        $refunds = app(SalesRefundAndCancellationService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $gen = app(VoucherGeneratorService::class);

        $admin = $this->createUser('admin-1805@wifiroam.test');
        $partnerId = SyntheticRoamingFixtures::createPartner('REF-1805');
        $netId = SyntheticRoamingFixtures::createNetwork($partnerId, 'NET-1805');
        SyntheticRoamingFixtures::createRouter($partnerId, $netId, 'nas-1805', '10.200.18.95', 'V7');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-1805', 'CODE_ONLY', 10000000000, 3600, 86400, '1000.0000');
        $vouchers = $gen->generateBatch($variantId, 2, 'COMMERCIAL_PREPAID', markAsSold: false)['vouchers'];

        $orderUnused = $sales->sellVoucher($vouchers[0]['id'], null, 'sale:1805:unused', (int) $admin->id, externalSourceReference: 'EXT-sale:1805:unused');
        try {
            $refunds->approveFullRefund($orderUnused, 'UNUSED_RETURN', 'ref:1805:full:1', (int) $admin->id);
            $this->fail('Expected CUSTOMER_REFUND_DISABLED_BY_POLICY.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CUSTOMER_REFUND_DISABLED_BY_POLICY', $e->getMessage());
        }

        // ADR-011: Authorized access-state-only cancellation (no cash refund)
        $refunds->cancelVoucherSafely($vouchers[0]['id'], 'ADMIN_ACCESS_CANCEL', (int) $admin->id);
        $this->assertSame('CANCELLED', (string) DB::table('vouchers')->where('id', $vouchers[0]['id'])->value('status'));

        $orderPartial = $sales->sellVoucher($vouchers[1]['id'], null, 'sale:1805:partial', (int) $admin->id, externalSourceReference: 'EXT-sale:1805:partial');
        $roaming->authorize('nas-1805', $vouchers[1]['username'], '', 'sess-1805-p', 'DD:18:05:00:00:01', '10.200.18.95');
        $acct->ingest('nas-1805', 'sess-1805-p', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.95');
        $acct->ingest('nas-1805', 'sess-1805-p', 'Stop', 1000000000, 0, 2000000000, 0, 600, null, 'User-Request', null, '10.200.18.95');

        try {
            $refunds->approvePartialRefund($orderPartial, 'PARTIAL_UNUSED_REFUND', 'ref:1805:partial:ok', (int) $admin->id);
            $this->fail('Expected CUSTOMER_REFUND_DISABLED_BY_POLICY.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CUSTOMER_REFUND_DISABLED_BY_POLICY', $e->getMessage());
        }

        $refunds->cancelVoucherSafely($vouchers[1]['id'], 'ADMIN_REVOKE_REMAINING', (int) $admin->id);
        $this->assertSame('CANCELLED', (string) DB::table('vouchers')->where('id', $vouchers[1]['id'])->value('status'));
        $quota = DB::table('voucher_quotas')->where('voucher_id', $vouchers[1]['id'])->first();
        $this->assertSame(3000000000, (int) $quota->confirmed_bytes_consumed);
        $this->assertSame(0, (int) $quota->active_bytes_reserved);
    }

    public function test_funded_rewards_manager_issues_within_budget_and_blocks_suspended_or_exhausted_budgets(): void
    {
        $rewards = app(RewardsManagerService::class);
        $admin = $this->createUser('admin-1806@wifiroam.test');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-1806-REWARD', 'CODE_ONLY', 1000000000, 3600, 86400, '300.0000');

        $now = Carbon::now('UTC');
        $budgetId = DB::table('promotional_budgets')->insertGetId([
            'sponsor_type' => 'PLATFORM',
            'sponsor_partner_id' => null,
            'name' => 'Welcome Rewards Q4',
            'total_budget_amount' => '400.0000',
            'reserved_amount' => '0.0000',
            'consumed_amount' => '0.0000',
            'currency_code' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $campaignId = $rewards->createCampaign(
            code: 'WELCOME-2026',
            name: 'Welcome Free Voucher',
            campaignType: 'WELCOME_CREDIT',
            promotionalBudgetId: $budgetId,
            packageVersionId: $variantId,
            maxIssuances: 5,
            startsAtUtc: $now->copy()->subHour(),
            endsAtUtc: $now->copy()->addDays(7),
            actorUserId: (int) $admin->id,
        );

        $issue1 = $rewards->issueCampaignReward($campaignId, 'rew:1806:1', (int) $admin->id, 'customer-001');
        $issue1Replay = $rewards->issueCampaignReward($campaignId, 'rew:1806:1', (int) $admin->id, 'customer-001');
        $this->assertSame($issue1['issuance_id'], $issue1Replay['issuance_id']);
        $this->assertSame('300.0000', $issue1['funded_amount']);
        $this->assertNull(DB::table('vouchers')->where('id', $issue1['voucher_id'])->value('activated_at_utc'));
        $this->assertSame('SOLD', (string) DB::table('vouchers')->where('id', $issue1['voucher_id'])->value('status'));

        try {
            $rewards->issueCampaignReward($campaignId, 'rew:1806:2', (int) $admin->id, 'customer-002');
            $this->fail('Expected PROMOTIONAL_BUDGET_CAP_EXCEEDED.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('PROMOTIONAL_BUDGET_CAP_EXCEEDED', $e->getMessage());
        }
        $this->assertSame(1, DB::table('reward_issuances')->count());

        DB::table('promotional_budgets')->where('id', $budgetId)->update(['total_budget_amount' => '1000.0000']);
        $rewards->updateCampaignStatus($campaignId, 'SUSPENDED', (int) $admin->id);
        try {
            $rewards->issueCampaignReward($campaignId, 'rew:1806:3', (int) $admin->id, 'customer-003');
            $this->fail('Expected CAMPAIGN_NOT_ACTIVE.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CAMPAIGN_NOT_ACTIVE', $e->getMessage());
        }
    }
}
