<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Sales\Services\AgentInventoryService;
use App\Modules\Sales\Services\VoucherSalesService;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherBatchFundingService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use App\Modules\Vouchers\Services\VoucherLifecycleService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class CustomerCardPurchaseFifoInventoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
    }

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::query()->create([
            'name' => $roleSlug.' User',
            'email' => $email,
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    private function createFundedCustomer(User $admin, string $email, string $amount = '10000.00'): User
    {
        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Customer '.$email,
            'email' => $email,
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated();

        $customer = User::query()->findOrFail((int) $reg->json('data.user.id'));

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/customers/'.$customer->id.'/wallet/fund', [
            'amount' => $amount,
            'reference' => 'DEP-'.substr(md5($email), 0, 8),
            'idempotency_key' => 'fund-'.md5($email),
        ])->assertCreated();

        return $customer;
    }

    public function test_fifo_allocation_uses_approved_availability_timestamp_without_generating_new_vouchers(): void
    {
        $admin = $this->createUserWithRole('fifo.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'fifo.buyer@example.com', '5000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-FIFO-1GB', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        $gen = app(VoucherGeneratorService::class);
        $approval = app(CustomerInventoryApprovalService::class);

        // Generate 3 separate single-card batches in ascending ID order: B1 < B2 < B3
        $b1 = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $b2 = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $b3 = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);

        $v1Id = (int) $b1['vouchers'][0]['id'];
        $v2Id = (int) $b2['vouchers'][0]['id'];
        $v3Id = (int) $b3['vouchers'][0]['id'];

        // Approve out of ID order: B2 oldest (-3h), B3 middle (-2h), B1 newest (-1h)
        $now = Carbon::now('UTC');
        $approval->approveBatchForCustomerPurchase((int) $b2['batch_id'], (int) $admin->id, $now->copy()->subHours(3));
        $approval->approveBatchForCustomerPurchase((int) $b3['batch_id'], (int) $admin->id, $now->copy()->subHours(2));
        $approval->approveBatchForCustomerPurchase((int) $b1['batch_id'], (int) $admin->id, $now->copy()->subHours(1));

        $initialVoucherCount = DB::table('vouchers')->count();
        $this->assertSame(3, $initialVoucherCount);

        Sanctum::actingAs($customer);

        // Catalog reports exactly 3 available cards
        $this->getJson('/api/v1/customer/cards/'.$packageId)
            ->assertOk()
            ->assertJsonPath('data.card.available_inventory_count', 3)
            ->assertJsonPath('data.card.is_available', true);

        // Purchase 1 -> MUST allocate v2 (oldest availability timestamp)
        $p1 = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'fifo-buy-1',
        ])->assertCreated();
        $this->assertSame($v2Id, (int) $p1->json('data.card.voucher_id'));
        $this->assertSame($b2['vouchers'][0]['username'], (string) $p1->json('data.card.username'));

        // Purchase 2 -> MUST allocate v3
        $p2 = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'fifo-buy-2',
        ])->assertCreated();
        $this->assertSame($v3Id, (int) $p2->json('data.card.voucher_id'));

        // Purchase 3 -> MUST allocate v1
        $p3 = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'fifo-buy-3',
        ])->assertCreated();
        $this->assertSame($v1Id, (int) $p3->json('data.card.voucher_id'));

        // Zero new vouchers were generated during all 3 purchases
        $this->assertSame($initialVoucherCount, DB::table('vouchers')->count());

        // Purchase 4 -> inventory exhausted, MUST fail cleanly without generating a card or deducting wallet
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'fifo-buy-4-empty',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'CARD_PURCHASE_FAILED');

        $this->assertSame($initialVoucherCount, DB::table('vouchers')->count());
        $this->assertSame('2000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
    }

    public function test_deterministic_allocation_when_availability_timestamps_are_identical(): void
    {
        $admin = $this->createUserWithRole('tie.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'tie.buyer@example.com', '6000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-TIE-1GB', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 4, 'COMMERCIAL_PREPAID', markAsSold: false);
        $sameTimestamp = Carbon::parse('2026-12-25 08:30:00.123456', 'UTC');

        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            batchId: (int) $batch['batch_id'],
            actorUserId: (int) $admin->id,
            availableAtUtc: $sameTimestamp,
        );

        $expectedOrder = array_map(static fn (array $v): int => (int) $v['id'], $batch['vouchers']);
        sort($expectedOrder);

        // Confirm all 4 vouchers have the exact same availability timestamp
        $distinctTimestamps = DB::table('vouchers')
            ->whereIn('id', $expectedOrder)
            ->distinct()
            ->pluck('customer_inventory_available_at_utc')
            ->all();
        $this->assertCount(1, $distinctTimestamps);

        Sanctum::actingAs($customer);
        $allocatedOrder = [];
        foreach ($expectedOrder as $idx => $expectedId) {
            $res = $this->postJson('/api/v1/customer/purchases', [
                'package_id' => $packageId,
                'idempotency_key' => 'tie-buy-'.$idx,
            ])->assertCreated();
            $allocatedOrder[] = (int) $res->json('data.card.voucher_id');
        }

        $this->assertSame($expectedOrder, $allocatedOrder);
        $this->assertSame(4, DB::table('vouchers')->count());
    }

    public function test_empty_inventory_and_unavailable_packages_are_rejected_without_mutations(): void
    {
        $admin = $this->createUserWithRole('empty.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'empty.buyer@example.com', '3000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-EMPTY-1GB', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        Sanctum::actingAs($customer);

        // Catalog must NOT list package with zero approved inventory
        $catalog = $this->getJson('/api/v1/customer/cards')->assertOk()->json('data.cards');
        $this->assertNotContains($packageId, array_column($catalog, 'package_id'));
        $this->getJson('/api/v1/customer/cards/'.$packageId)->assertNotFound();

        // Direct purchase attempt rejected cleanly
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'empty-buy-1',
        ])->assertStatus(422);

        $this->assertSame(0, DB::table('vouchers')->count());
        $this->assertSame('3000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('customer_card_purchases')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());

        // Now add approved inventory, then DISABLE the package -> purchase must be rejected
        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);
        DB::table('packages')->where('id', $packageId)->update(['status' => 'DISABLED']);

        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'disabled-pkg-buy-1',
        ])->assertStatus(422);

        $this->assertSame('GENERATED', DB::table('vouchers')->where('id', $batch['vouchers'][0]['id'])->value('status'));
        $this->assertSame('3000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
    }

    public function test_ineligible_and_unapproved_inventory_is_never_allocated(): void
    {
        $admin = $this->createUserWithRole('inelig.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'inelig.buyer@example.com', '5000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-INELIG-1GB', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        $otherVersionId = SyntheticRoamingFixtures::createPackageVariant('PKG-OTHER-2GB', 'CODE_ONLY', 2_000_000_000, 7200, 86400, '1500.0000');

        $gen = app(VoucherGeneratorService::class);
        $approval = app(CustomerInventoryApprovalService::class);
        $now = Carbon::now('UTC');

        // 1. Unapproved GENERATED commercial voucher
        $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);

        // 2. Approved card with future availability timestamp (+2 hours)
        $futureBatch = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $approval->approveBatchForCustomerPurchase((int) $futureBatch['batch_id'], (int) $admin->id, $now->copy()->addHours(2));

        // 3. Cards in non-GENERATED statuses (SOLD, ACTIVE, SUSPENDED, CANCELLED, EXPIRED, EXHAUSTED, REFUNDED)
        foreach (['SOLD', 'ACTIVE', 'SUSPENDED', 'CANCELLED', 'EXPIRED', 'EXHAUSTED', 'REFUNDED'] as $badStatus) {
            $b = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
            DB::table('vouchers')->where('id', $b['vouchers'][0]['id'])->update([
                'status' => $badStatus,
                'customer_purchase_approved' => true,
                'customer_inventory_available_at_utc' => $now->copy()->subHour()->format('Y-m-d H:i:s.u'),
            ]);
        }

        // 4. GENERATED card with past expires_at_utc
        $expiredTsBatch = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        DB::table('vouchers')->where('id', $expiredTsBatch['vouchers'][0]['id'])->update([
            'customer_purchase_approved' => true,
            'customer_inventory_available_at_utc' => $now->copy()->subHour()->format('Y-m-d H:i:s.u'),
            'expires_at_utc' => $now->copy()->subMinute()->format('Y-m-d H:i:s.u'),
        ]);

        // 5. Promotional card (PROMO_PLATFORM)
        $promoBudgetId = SyntheticRoamingFixtures::createPromoBudget('Inelig Promo', '5000.0000');
        $promoBatch = $gen->generateBatch($versionId, 1, 'PROMO_PLATFORM', $promoBudgetId, (int) $admin->id, false);
        DB::table('vouchers')->where('id', $promoBatch['vouchers'][0]['id'])->update([
            'customer_purchase_approved' => true,
            'customer_inventory_available_at_utc' => $now->copy()->subHour()->format('Y-m-d H:i:s.u'),
        ]);

        // 6. Externally stock-funded batch (voucher_batch_funding_approvals)
        app(TariffManagerService::class)->publishTariffVersion(null, $packageId, '80.0000', 'YER', $now->copy()->subDay(), (int) $admin->id);
        $stockBatch = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(VoucherBatchFundingService::class)->approve((int) $stockBatch['batch_id'], 'EXT-FUND-INELIG-1', '1000.0000', (int) $admin->id);
        DB::table('vouchers')->where('id', $stockBatch['vouchers'][0]['id'])->update([
            'customer_purchase_approved' => true,
            'customer_inventory_available_at_utc' => $now->copy()->subHour()->format('Y-m-d H:i:s.u'),
        ]);

        // 7. Approved card belonging to a different package
        $otherBatch = $gen->generateBatch($otherVersionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $approval->approveBatchForCustomerPurchase((int) $otherBatch['batch_id'], (int) $admin->id, $now->copy()->subHours(5));

        // 8. Card with partially consumed quota
        $consumedBatch = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        DB::table('vouchers')->where('id', $consumedBatch['vouchers'][0]['id'])->update([
            'customer_purchase_approved' => true,
            'customer_inventory_available_at_utc' => $now->copy()->subHour()->format('Y-m-d H:i:s.u'),
        ]);
        DB::table('voucher_quotas')->where('voucher_id', $consumedBatch['vouchers'][0]['id'])->update([
            'confirmed_bytes_consumed' => 1024,
        ]);

        $vouchersBefore = DB::table('vouchers')->count();

        // NONE of the above may be allocated
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'inelig-buy-fail',
        ])->assertStatus(422);

        $this->assertSame($vouchersBefore, DB::table('vouchers')->count());
        $this->assertSame('5000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));

        // Now approve 1 genuinely eligible card -> MUST allocate ONLY that exact card
        $validBatch = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $validVoucherId = (int) $validBatch['vouchers'][0]['id'];
        $approval->approveBatchForCustomerPurchase((int) $validBatch['batch_id'], (int) $admin->id, $now->copy()->subMinutes(5));

        $ok = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'inelig-buy-ok',
        ])->assertCreated();

        $this->assertSame($validVoucherId, (int) $ok->json('data.card.voucher_id'));
        $this->assertSame($vouchersBefore + 1, DB::table('vouchers')->count());
    }

    public function test_duplicate_allocation_prevention_and_purchased_cards_cannot_return_to_available_inventory(): void
    {
        $admin = $this->createUserWithRole('dup.admin@example.com', 'finance_admin');
        $customer1 = $this->createFundedCustomer($admin, 'dup.c1@example.com', '3000.00');
        $customer2 = $this->createFundedCustomer($admin, 'dup.c2@example.com', '3000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-DUP-GUARD', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $batchId = (int) $batch['batch_id'];
        $voucherId = (int) $batch['vouchers'][0]['id'];

        $approval = app(CustomerInventoryApprovalService::class);
        $approval->approveBatchForCustomerPurchase($batchId, (int) $admin->id);

        // Customer 1 purchases the sole card
        Sanctum::actingAs($customer1);
        $p1 = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'dup-guard-c1',
        ])->assertCreated();
        $this->assertSame($voucherId, (int) $p1->json('data.card.voucher_id'));

        // Customer 2 cannot buy the already-allocated card
        Sanctum::actingAs($customer2);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'dup-guard-c2',
        ])->assertStatus(422);

        // Database unique constraints enforce single allocation at schema level
        $purchaseRow = DB::table('customer_card_purchases')->where('voucher_id', $voucherId)->firstOrFail();
        $duplicateLinkBlocked = false;
        try {
            DB::table('voucher_customer_links')->insert([
                'voucher_id' => $voucherId,
                'customer_user_id' => $customer2->id,
                'linked_at_utc' => now('UTC'),
            ]);
        } catch (QueryException) {
            $duplicateLinkBlocked = true;
        }
        $this->assertTrue($duplicateLinkBlocked, 'DB UNIQUE constraint on voucher_customer_links.voucher_id must block duplicate ownership.');

        $duplicatePurchaseBlocked = false;
        try {
            DB::table('customer_card_purchases')->insert([
                'user_id' => $customer2->id,
                'wallet_id' => (int) DB::table('customer_wallets')->where('user_id', $customer2->id)->value('id'),
                'package_id' => $packageId,
                'package_version_id' => $versionId,
                'voucher_id' => $voucherId,
                'idempotency_key' => 'forced-dup-voucher-id',
                'price_amount' => '1000.0000',
                'currency_code' => 'YER',
                'status' => 'COMPLETED',
                'wallet_transaction_id' => (int) $purchaseRow->wallet_transaction_id,
                'journal_entry_id' => (int) $purchaseRow->journal_entry_id,
                'purchased_at_utc' => now('UTC')->format('Y-m-d H:i:s.u'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        } catch (QueryException) {
            $duplicatePurchaseBlocked = true;
        }
        $this->assertTrue($duplicatePurchaseBlocked, 'DB UNIQUE constraint on customer_card_purchases.voucher_id must block duplicate allocation.');

        // Purchased card CANNOT return to available inventory via re-approval
        try {
            $approval->approveVouchersForCustomerPurchase([$voucherId], (int) $admin->id);
            $this->fail('Expected PURCHASED_CARD_IMMUTABLE DomainException');
        } catch (DomainException $e) {
            $this->assertStringContainsString('PURCHASED_CARD_IMMUTABLE', $e->getMessage());
        }

        // Purchased card CANNOT return to GENERATED via VoucherLifecycleService suspend -> reactivate
        $lifecycle = app(VoucherLifecycleService::class);
        $lifecycle->transitionStatus($voucherId, 'SUSPENDED', (int) $admin->id, 'TEMP_HOLD');
        $reactivated = $lifecycle->transitionStatus($voucherId, 'REACTIVATE', (int) $admin->id, 'HOLD_CLEARED');
        $this->assertSame('SOLD', $reactivated['status']);
        $this->assertNull($reactivated['activated_at_utc']);

        // Purchased card CANNOT be sold externally via VoucherSalesService
        try {
            app(VoucherSalesService::class)->sellVoucher(
                voucherId: $voucherId,
                agentId: null,
                idempotencyKey: 'ext-sale-dup-attempt',
                actorUserId: (int) $admin->id,
                externalSourceReference: 'EXT-REF-DUP-1',
            );
            $this->fail('Expected VoucherSalesService to reject purchased card.');
        } catch (DomainException) {
            // Expected
        }

        // Batch containing purchased card CANNOT be externally stock-funded
        try {
            app(VoucherBatchFundingService::class)->approve($batchId, 'EXT-FUND-AFTER-PURCHASE', '1000.0000', (int) $admin->id);
            $this->fail('Expected VoucherBatchFundingService to reject batch with purchased card.');
        } catch (DomainException) {
            // Expected
        }

        // Purchased card CANNOT be allocated to an agent
        $agentUser = User::query()->create([
            'name' => 'Blocked Agent User',
            'email' => 'blocked.agent@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $agentId = DB::table('agents')->insertGetId([
            'user_id' => $agentUser->id,
            'display_name' => 'Blocked Agent',
            'agent_code' => 'AGT-BLK-1',
            'status' => 'ACTIVE',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        try {
            app(AgentInventoryService::class)->allocateBatchToAgent($batchId, $agentId, 'AGT-ALLOC-BLK-1', (int) $admin->id);
            $this->fail('Expected AgentInventoryService to reject batch with purchased card.');
        } catch (DomainException) {
            // Expected
        }
    }

    public function test_transaction_rollback_restores_card_availability_and_wallet_balance_cleanly(): void
    {
        $admin = $this->createUserWithRole('rb.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'rb.buyer@example.com', '2000.00');
        $other = $this->createFundedCustomer($admin, 'rb.other@example.com', '100.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-RB-FIFO', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $voucherId = (int) $batch['vouchers'][0]['id'];
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);

        // Plant a wallet transaction idempotency key collision to force mid-transaction rollback AFTER voucher row update
        $otherWalletId = (int) DB::table('customer_wallets')->where('user_id', $other->id)->value('id');
        $existingJournalId = (int) DB::table('journal_entries')->orderByDesc('id')->value('id');
        DB::table('customer_wallet_transactions')->insert([
            'wallet_id' => $otherWalletId,
            'user_id' => $other->id,
            'idempotency_key' => 'card-purchase:'.$customer->id.':rb-collide-key',
            'transaction_type' => 'ADMIN_FUNDING',
            'direction' => 'CREDIT',
            'amount' => '1.0000',
            'balance_before' => '0.0000',
            'balance_after' => '1.0000',
            'currency_code' => 'YER',
            'reference_type' => 'test_collision',
            'reference_id' => 'rb-1',
            'journal_entry_id' => $existingJournalId,
            'actor_user_id' => $admin->id,
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'rb-collide-key',
        ])->assertStatus(500);

        // Voucher MUST roll back to GENERATED and unallocated; wallet & ledger MUST remain untouched
        $voucherAfterRollback = DB::table('vouchers')->where('id', $voucherId)->firstOrFail();
        $this->assertSame('GENERATED', (string) $voucherAfterRollback->status);
        $this->assertNull($voucherAfterRollback->sold_at_utc);
        $this->assertNull($voucherAfterRollback->customer_allocated_at_utc);
        $this->assertNull($voucherAfterRollback->activated_at_utc);
        $this->assertSame('2000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('customer_card_purchases')->count());
        $this->assertSame(0, DB::table('voucher_customer_links')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());

        // Subsequent clean purchase MUST succeed and allocate that exact recovered card
        $ok = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'rb-clean-retry',
        ])->assertCreated();
        $this->assertSame($voucherId, (int) $ok->json('data.card.voucher_id'));
        $this->assertSame('1000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
    }

    public function test_preserves_original_credentials_config_and_defers_activation_until_first_network_auth(): void
    {
        $admin = $this->createUserWithRole('cred.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'cred.buyer@example.com', '5000.00');

        $partner = SyntheticRoamingFixtures::createPartner('PARTNER-CRED-FIFO');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'NET-CRED-FIFO');
        SyntheticRoamingFixtures::createRouter($partner, $network, 'nas-cred-fifo', '10.200.77.10', 'V7');

        $gen = app(VoucherGeneratorService::class);
        $approval = app(CustomerInventoryApprovalService::class);
        $roaming = app(QuotaRoamingEngine::class);

        foreach (['CODE_ONLY', 'EQUAL_CREDENTIALS', 'DISTINCT_CREDENTIALS'] as $idx => $mode) {
            $versionId = SyntheticRoamingFixtures::createPackageVariant("PKG-CRED-{$mode}", $mode, 1_500_000_000, 5400, 86400 * 3, '1000.0000');
            $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

            $batch = $gen->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', null, (int) $admin->id, false, "ORIG-REF-{$mode}");
            $voucherId = (int) $batch['vouchers'][0]['id'];
            $expectedPassword = $batch['vouchers'][0]['password'];

            $approval->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);

            $beforeVoucher = DB::table('vouchers')->where('id', $voucherId)->firstOrFail();
            $beforeQuota = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->firstOrFail();

            Sanctum::actingAs($customer);
            $res = $this->postJson('/api/v1/customer/purchases', [
                'package_id' => $packageId,
                'idempotency_key' => "cred-buy-{$mode}",
            ])->assertCreated();

            $afterVoucher = DB::table('vouchers')->where('id', $voucherId)->firstOrFail();
            $afterQuota = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->firstOrFail();

            // Original credentials, package configuration, and lifecycle metadata strictly preserved
            $this->assertSame($voucherId, (int) $res->json('data.card.voucher_id'));
            $this->assertSame((string) $beforeVoucher->uuid, (string) $afterVoucher->uuid);
            $this->assertSame((int) $beforeVoucher->batch_id, (int) $afterVoucher->batch_id);
            $this->assertSame((int) $beforeVoucher->package_version_id, (int) $afterVoucher->package_version_id);
            $this->assertSame((string) $beforeVoucher->code_lookup_hash, (string) $afterVoucher->code_lookup_hash);
            $this->assertSame((string) $beforeVoucher->username_display, (string) $afterVoucher->username_display);
            $this->assertSame((string) $beforeVoucher->secret_verifier, (string) $afterVoucher->secret_verifier);
            $this->assertSame((string) $beforeVoucher->credential_mode, (string) $afterVoucher->credential_mode);
            $this->assertSame((string) $beforeVoucher->funding_type, (string) $afterVoucher->funding_type);
            $this->assertSame((string) $beforeVoucher->funding_reference, (string) $afterVoucher->funding_reference);
            $this->assertSame((string) $beforeVoucher->created_at, (string) $afterVoucher->created_at);
            $this->assertSame((int) $beforeQuota->total_bytes_granted, (int) $afterQuota->total_bytes_granted);
            $this->assertSame((int) $beforeQuota->total_seconds_granted, (int) $afterQuota->total_seconds_granted);

            // Response returns original credentials and MUST NOT activate during purchase
            $this->assertSame((string) $beforeVoucher->username_display, (string) $res->json('data.card.username'));
            $this->assertSame($expectedPassword, $res->json('data.card.password'));
            $this->assertSame('SOLD', (string) $afterVoucher->status);
            $this->assertNotNull($afterVoucher->sold_at_utc);
            $this->assertNotNull($afterVoucher->customer_allocated_at_utc);
            $this->assertNull($afterVoucher->activated_at_utc);
            $this->assertNull($afterVoucher->expires_at_utc);
            $this->assertNull($res->json('data.card.activated_at_utc'));
            $this->assertNull($res->json('data.card.expires_at_utc'));

            // Activation occurs ONLY upon first successful authorized network authentication
            $auth = $roaming->authorize(
                nasIdentifier: 'nas-cred-fifo',
                username: (string) $beforeVoucher->username_display,
                password: (string) ($expectedPassword ?? ''),
                acctSessionId: "sess-cred-{$idx}",
                nasSourceIp: '10.200.77.10',
            );
            $this->assertSame('ACCEPT', $auth['decision']);

            $activatedVoucher = DB::table('vouchers')->where('id', $voucherId)->firstOrFail();
            $this->assertSame('ACTIVE', (string) $activatedVoucher->status);
            $this->assertNotNull($activatedVoucher->activated_at_utc);
            $this->assertNotNull($activatedVoucher->expires_at_utc);
        }
    }

    public function test_admin_customer_purchase_approval_endpoint_enforces_rbac_and_batch_guards(): void
    {
        $admin = $this->createUserWithRole('ep.admin@example.com', 'finance_admin');
        $partner = $this->createUserWithRole('ep.partner@example.com', 'partner_owner');
        $customer = $this->createFundedCustomer($admin, 'ep.customer@example.com', '2000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-EP-APPROVE', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 2, 'COMMERCIAL_PREPAID', markAsSold: false);
        $batchId = (int) $batch['batch_id'];

        // Non-finance roles forbidden
        Sanctum::actingAs($partner);
        $this->postJson("/api/v1/admin/voucher-batches/{$batchId}/customer-purchase-approval")->assertForbidden();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/admin/voucher-batches/{$batchId}/customer-purchase-approval")->assertForbidden();

        // Finance admin approves batch via HTTP API
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/voucher-batches/{$batchId}/customer-purchase-approval", [
            'available_at_utc' => '2026-12-25T09:00:00Z',
        ])->assertOk()
            ->assertJsonPath('data.approval.batch_id', $batchId)
            ->assertJsonPath('data.approval.approved_count', 2);

        // Verify CustomerCardPurchaseService constructor does not depend on VoucherGeneratorService
        $ref = new \ReflectionClass(CustomerCardPurchaseService::class);
        $ctor = $ref->getConstructor();
        $this->assertNotNull($ctor);
        $paramTypes = array_map(
            static fn (\ReflectionParameter $p): string => (string) $p->getType(),
            $ctor->getParameters(),
        );
        $this->assertNotContains(VoucherGeneratorService::class, $paramTypes);
    }
}
