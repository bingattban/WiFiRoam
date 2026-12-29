<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\FundedIssuanceService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Sales\Services\AgentInventoryService;
use App\Modules\Sales\Services\AgentManagerService;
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

final class AgentInventoryAndSalesLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, string $status = 'ACTIVE'): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        return User::query()->create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'status' => $status,
        ]);
    }

    public function test_agent_manager_enforces_status_package_scope_role_separation_and_preserves_commission_history(): void
    {
        $agents = app(AgentManagerService::class);
        $sales = app(VoucherSalesService::class);
        $gen = app(VoucherGeneratorService::class);

        $admin = $this->createUser('admin-1801@wifiroam.test');
        $agentUser = $this->createUser('agent-1801@wifiroam.test');

        $variantAllowed = SyntheticRoamingFixtures::createPackageVariant('PKG-18-ALLOW', 'CODE_ONLY', 1000000000, 3600, 86400, '200.0000');
        $variantDenied = SyntheticRoamingFixtures::createPackageVariant('PKG-18-DENY', 'CODE_ONLY', 2000000000, 3600, 86400, '400.0000');

        $allowedPkgId = (int) DB::table('package_versions')->where('id', $variantAllowed)->value('package_id');

        $agentId = $agents->registerAgent(
            userId: (int) $agentUser->id,
            displayName: 'Ghayl Agent 1',
            partnerId: null,
            creditLimit: '50000.0000',
            currencyCode: 'YER',
            allowedPackageIds: [$allowedPkgId],
            commercialConfig: ['channel' => 'RETAIL_KIOSK'],
            actorUserId: (int) $admin->id,
        );

        $agentRoles = DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $agentUser->id)
            ->pluck('roles.slug')
            ->all();
        $this->assertContains('sales_agent', $agentRoles);
        $this->assertNotContains('partner_owner', $agentRoles);
        $this->assertNotContains('partner_operator', $agentRoles);

        $rule1 = $agents->publishAgentCommissionRule($agentId, '5.0000', '0.0000', 'YER', Carbon::now('UTC')->subDays(10), (int) $admin->id);
        $rule2 = $agents->publishAgentCommissionRule($agentId, '8.0000', '10.0000', 'YER', Carbon::now('UTC')->subHour(), (int) $admin->id);

        $r1Row = DB::table('commission_rule_versions')->where('id', $rule1)->first();
        $r2Row = DB::table('commission_rule_versions')->where('id', $rule2)->first();
        $this->assertSame('5.0000', (string) $r1Row->rate_percent);
        $this->assertNotNull($r1Row->effective_to_utc);
        $this->assertSame('8.0000', (string) $r2Row->rate_percent);
        $this->assertNull($r2Row->effective_to_utc);

        $deniedVoucher = $gen->generateBatch($variantDenied, 1, 'COMMERCIAL_PREPAID', markAsSold: false)['vouchers'][0];
        try {
            $sales->sellVoucher($deniedVoucher['id'], $agentId, 'sale:out-of-scope', (int) $agentUser->id, externalSourceReference: 'EXT-sale:out-of-scope');
            $this->fail('Expected AGENT_OUT_OF_SCOPE exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('AGENT_OUT_OF_SCOPE', $e->getMessage());
        }

        $allowedVouchers = $gen->generateBatch($variantAllowed, 2, 'COMMERCIAL_PREPAID', markAsSold: false)['vouchers'];
        $orderId = $sales->sellVoucher($allowedVouchers[0]['id'], $agentId, 'sale:in-scope-1', (int) $agentUser->id, externalSourceReference: 'EXT-sale:in-scope-1');
        $order = DB::table('sales_orders')->where('id', $orderId)->first();
        $this->assertSame('26.0000', (string) $order->commission_amount);
        $this->assertSame($rule2, (int) $order->commission_rule_version_id);

        $agents->updateAgentStatus($agentId, 'SUSPENDED', 'Routine compliance hold', (int) $admin->id);
        try {
            $sales->sellVoucher($allowedVouchers[1]['id'], $agentId, 'sale:suspended-attempt', (int) $agentUser->id, externalSourceReference: 'EXT-sale:suspended-attempt');
            $this->fail('Expected AGENT_SUSPENDED exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('AGENT_SUSPENDED', $e->getMessage());
        }
    }

    public function test_atomic_inventory_allocation_prevents_cross_agent_sale_and_duplicate_payment_or_batch_sale(): void
    {
        $agents = app(AgentManagerService::class);
        $inventory = app(AgentInventoryService::class);
        $sales = app(VoucherSalesService::class);
        $gen = app(VoucherGeneratorService::class);

        $admin = $this->createUser('admin-1802@wifiroam.test');
        $u1 = $this->createUser('agent1-1802@wifiroam.test');
        $u2 = $this->createUser('agent2-1802@wifiroam.test');

        $agent1 = $agents->registerAgent((int) $u1->id, 'Agent One', actorUserId: (int) $admin->id);
        $agent2 = $agents->registerAgent((int) $u2->id, 'Agent Two', actorUserId: (int) $admin->id);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-18-INV', 'CODE_ONLY', 1000000000, 3600, 86400, '150.0000');
        $batch = $gen->generateBatch($variantId, 3, 'COMMERCIAL_PREPAID', markAsSold: false);
        $batchId = (int) $batch['batch_id'];

        $alloc1 = $inventory->allocateBatchToAgent($batchId, $agent1, 'ALLOC-1802-A', (int) $admin->id, 2);
        $alloc2 = $inventory->allocateBatchToAgent($batchId, $agent2, 'ALLOC-1802-B', (int) $admin->id, 2);

        $this->assertCount(2, $alloc1['allocated_voucher_ids']);
        $this->assertCount(1, $alloc2['allocated_voucher_ids']);

        try {
            $sales->sellVoucher($alloc1['allocated_voucher_ids'][0], $agent2, 'sale:steal-attempt', (int) $u2->id, externalSourceReference: 'EXT-sale:steal-attempt');
            $this->fail('Expected VOUCHER_ALLOCATED_TO_ANOTHER_AGENT exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('VOUCHER_ALLOCATED_TO_ANOTHER_AGENT', $e->getMessage());
        }

        try {
            $sales->sellVoucher($alloc1['allocated_voucher_ids'][0], $agent1, 'sale:missing-evidence', (int) $u1->id);
            $this->fail('Expected EXTERNAL_SALE_EVIDENCE_REQUIRED exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('EXTERNAL_SALE_EVIDENCE_REQUIRED', $e->getMessage());
        }
        $this->assertDatabaseCount('sales_orders', 0);

        $batchSale = $sales->sellVoucherBatch(
            voucherIds: $alloc1['allocated_voucher_ids'],
            agentId: $agent1,
            batchIdempotencyKey: 'batch-sale-1802-a',
            actorUserId: (int) $u1->id,
            batchPaymentReference: 'PAY-1802-A',
            paymentMethod: 'CASH',
            externalSourceReferences: [
                $alloc1['allocated_voucher_ids'][0] => 'EXT-BATCH-1802-A-1',
                $alloc1['allocated_voucher_ids'][1] => 'EXT-BATCH-1802-A-2',
            ],
        );
        $this->assertSame(2, $batchSale['voucher_count']);

        $batchReplay = $sales->sellVoucherBatch(
            voucherIds: $alloc1['allocated_voucher_ids'],
            agentId: $agent1,
            batchIdempotencyKey: 'batch-sale-1802-a',
            actorUserId: (int) $u1->id,
            batchPaymentReference: 'PAY-1802-A',
            paymentMethod: 'CASH',
            externalSourceReferences: [
                $alloc1['allocated_voucher_ids'][0] => 'EXT-BATCH-1802-A-1',
                $alloc1['allocated_voucher_ids'][1] => 'EXT-BATCH-1802-A-2',
            ],
        );
        $this->assertSame($batchSale['sales_order_ids'], $batchReplay['sales_order_ids']);
        $this->assertSame(2, DB::table('sales_orders')->count());
        $this->assertSame(2, DB::table('journal_entries')->where('event_type', 'VOUCHER_SALE')->count());

        try {
            $sales->sellVoucher(
                voucherId: $alloc2['allocated_voucher_ids'][0],
                agentId: $agent2,
                idempotencyKey: 'sale:dup-pay-ref',
                actorUserId: (int) $u2->id,
                paymentReference: 'PAY-1802-A-1',
                externalSourceReference: 'EXT-1802-DUP-PAY',
            );
            $this->fail('Expected DUPLICATE_PAYMENT_REFERENCE exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('DUPLICATE_PAYMENT_REFERENCE', $e->getMessage());
        }
    }

    public function test_sale_does_not_activate_validity_and_posting_failure_cannot_leave_unfunded_usable_voucher(): void
    {
        $funded = app(FundedIssuanceService::class);
        $periods = app(AccountingPeriodService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $gen = app(VoucherGeneratorService::class);

        $admin = $this->createUser('admin-1803@wifiroam.test');
        $partnerId = SyntheticRoamingFixtures::createPartner('ACT-1803');
        $netId = SyntheticRoamingFixtures::createNetwork($partnerId, 'NET-1803');
        SyntheticRoamingFixtures::createRouter($partnerId, $netId, 'nas-1803', '10.200.18.90', 'V7');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-18-ACT', 'CODE_ONLY', 1000000000, 3600, 86400, '100.0000');
        $vouchers = $gen->generateBatch($variantId, 2, 'COMMERCIAL_PREPAID', markAsSold: false)['vouchers'];

        $period = $periods->resolveOrCreateForUtc(Carbon::now('UTC'));
        DB::table('accounting_periods')->where('id', $period->id)->update(['status' => 'CLOSED']);

        try {
            $funded->issueFundedCommercialSale($vouchers[0]['id'], 'sale:closed-period-fail', (int) $admin->id, null, 'SREF-FAIL', 'PREF-FAIL', externalSourceReference: 'EXT-sale:closed-period-fail');
            $this->fail('Expected ledger posting failure on CLOSED accounting period.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CLOSED', $e->getMessage());
        }

        $failedVoucher = DB::table('vouchers')->where('id', $vouchers[0]['id'])->first();
        $this->assertSame('GENERATED', (string) $failedVoucher->status);
        $this->assertNull($failedVoucher->sold_at_utc);
        $this->assertNull($failedVoucher->activated_at_utc);
        $this->assertSame(0, DB::table('sales_orders')->count());

        DB::table('accounting_periods')->where('id', $period->id)->update(['status' => 'OPEN']);
        $saleRes = $funded->issueFundedCommercialSale($vouchers[0]['id'], 'sale:valid-1803', (int) $admin->id, null, 'SREF-1803', 'PREF-1803', externalSourceReference: 'EXT-sale:valid-1803');
        $this->assertSame('SOLD', $saleRes['status']);

        $soldVoucher = DB::table('vouchers')->where('id', $vouchers[0]['id'])->first();
        $this->assertSame('SOLD', (string) $soldVoucher->status);
        $this->assertNotNull($soldVoucher->sold_at_utc);
        $this->assertNull($soldVoucher->activated_at_utc);
        $this->assertNull($soldVoucher->expires_at_utc);

        $auth = $roaming->authorize('nas-1803', $vouchers[0]['username'], '', 'sess-1803-first', 'CC:18:03:00:00:01', '10.200.18.90');
        $this->assertSame('ACCEPT', $auth['decision']);
        $acct->ingest('nas-1803', 'sess-1803-first', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.90');

        $activatedVoucher = DB::table('vouchers')->where('id', $vouchers[0]['id'])->first();
        $this->assertSame('ACTIVE', (string) $activatedVoucher->status);
        $this->assertNotNull($activatedVoucher->activated_at_utc);
        $this->assertNotNull($activatedVoucher->expires_at_utc);
    }
}
