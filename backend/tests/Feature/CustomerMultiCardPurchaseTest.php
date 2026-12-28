<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class CustomerMultiCardPurchaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $user = User::query()->create([
            'name' => 'Test '.$roleSlug,
            'email' => $email,
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);

        return $user;
    }

    private function createFundedCustomer(User $admin, string $email, string $amount): User
    {
        $reg = $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Buyer '.$email,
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

    /**
     * @return list<int>
     */
    private function approveCommercialInventory(int $versionId, int $count, User $admin, ?Carbon $availableAt = null): array
    {
        $batch = app(VoucherGeneratorService::class)->generateBatch(
            $versionId,
            $count,
            'COMMERCIAL_PREPAID',
            markAsSold: false,
        );
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase(
            (int) $batch['batch_id'],
            (int) $admin->id,
            $availableAt,
        );

        return array_map(static fn (array $v): int => (int) $v['id'], $batch['vouchers']);
    }

    public function test_single_card_and_multi_card_purchases_allocate_fifo_atomically_with_zero_revenue(): void
    {
        $admin = $this->createUserWithRole('multi.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'multi.buyer@example.com', '10000.00');
        $otherCustomer = $this->createFundedCustomer($admin, 'multi.other@example.com', '1000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-MULTI-1GB', 'DISTINCT_CREDENTIALS', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        $now = Carbon::now('UTC');
        // Approve 2 older cards, then 3 newer cards -> total 5 cards
        $olderIds = $this->approveCommercialInventory($versionId, 2, $admin, $now->copy()->subHours(3));
        $newerIds = $this->approveCommercialInventory($versionId, 3, $admin, $now->copy()->subHours(1));
        sort($olderIds);
        sort($newerIds);

        $this->assertSame(5, DB::table('vouchers')->count());

        Sanctum::actingAs($customer);

        // 1. Single-card purchase (quantity omitted -> defaults to 1)
        $single = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'idempotency_key' => 'single-buy-1',
        ])->assertCreated()
            ->assertJsonPath('data.order.quantity', 1)
            ->assertJsonPath('data.order.unit_price_amount', '1000.0000')
            ->assertJsonPath('data.order.total_price_amount', '1000.0000')
            ->assertJsonPath('data.order.currency_code', 'YER')
            ->assertJsonPath('data.order.wallet_balance_before', '10000.0000')
            ->assertJsonPath('data.order.wallet_balance_after', '9000.0000')
            ->assertJsonPath('data.wallet.balance', '9000.0000')
            ->assertJsonPath('data.wallet.balance_before', '10000.0000')
            ->assertJsonPath('data.wallet.balance_after', '9000.0000')
            ->assertJsonPath('data.card.voucher_id', $olderIds[0])
            ->assertJsonPath('data.idempotent_replay', false);

        $this->assertCount(1, $single->json('data.cards'));

        // 2. Multi-card purchase (quantity = 3 -> must allocate olderIds[1], newerIds[0], newerIds[1] in exact FIFO order)
        $multi = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'multi-buy-3',
        ])->assertCreated()
            ->assertJsonPath('data.order.quantity', 3)
            ->assertJsonPath('data.order.unit_price_amount', '1000.0000')
            ->assertJsonPath('data.order.total_price_amount', '3000.0000')
            ->assertJsonPath('data.order.currency_code', 'YER')
            ->assertJsonPath('data.order.wallet_balance_before', '9000.0000')
            ->assertJsonPath('data.order.wallet_balance_after', '6000.0000')
            ->assertJsonPath('data.wallet.balance', '6000.0000')
            ->assertJsonPath('data.wallet.balance_before', '9000.0000')
            ->assertJsonPath('data.wallet.balance_after', '6000.0000')
            ->assertJsonPath('data.idempotent_replay', false);

        $allocatedIds = array_map(
            static fn (array $c): int => (int) $c['voucher_id'],
            (array) $multi->json('data.cards')
        );
        $this->assertSame([$olderIds[1], $newerIds[0], $newerIds[1]], $allocatedIds);
        $this->assertCount(3, $multi->json('data.purchases'));

        // Zero new vouchers generated; all 3 allocated cards remain unactivated
        $this->assertSame(5, DB::table('vouchers')->count());
        foreach ($allocatedIds as $vid) {
            $v = DB::table('vouchers')->where('id', $vid)->firstOrFail();
            $this->assertSame('SOLD', $v->status);
            $this->assertNull($v->activated_at_utc);
            $this->assertNull($v->expires_at_utc);
            $this->assertNotNull($v->customer_allocated_at_utc);
        }

        // Remaining 1 card still GENERATED & unallocated
        $remaining = DB::table('vouchers')->where('id', $newerIds[2])->firstOrFail();
        $this->assertSame('GENERATED', $remaining->status);
        $this->assertNull($remaining->customer_allocated_at_utc);

        // Single balanced double-entry journal for the 3-card order, ZERO revenue
        $orderId = (int) $multi->json('data.order.id');
        $journalId = (int) $multi->json('data.order.journal_entry_id');
        $lines = DB::table('journal_lines AS jl')
            ->join('ledger_accounts AS la', 'la.id', '=', 'jl.ledger_account_id')
            ->where('jl.journal_entry_id', $journalId)
            ->select(['la.code', 'la.account_type', 'jl.debit_amount', 'jl.credit_amount'])
            ->get();

        $this->assertCount(2, $lines);
        $this->assertSame('3000.0000', $lines->firstWhere('code', 'LIABILITY:CUSTOMER_WALLET_LIABILITY:YER')->debit_amount);
        $this->assertSame('3000.0000', $lines->firstWhere('code', 'LIABILITY:DEFERRED_VOUCHER_LIABILITY:YER')->credit_amount);
        $this->assertSame(
            0,
            DB::table('journal_lines AS jl')
                ->join('ledger_accounts AS la', 'la.id', '=', 'jl.ledger_account_id')
                ->where('la.account_type', 'REVENUE')
                ->count(),
            'Zero earned revenue may be recognized at card purchase time.'
        );

        // Customer order read endpoints & cross-customer isolation
        $this->getJson('/api/v1/customer/orders')
            ->assertOk()
            ->assertJsonCount(2, 'data.orders');

        $this->getJson('/api/v1/customer/orders/'.$orderId)
            ->assertOk()
            ->assertJsonPath('data.order.quantity', 3)
            ->assertJsonCount(3, 'data.order.cards');

        Sanctum::actingAs($otherCustomer);
        $this->getJson('/api/v1/customer/orders/'.$orderId)->assertNotFound();
    }

    public function test_exact_wallet_balance_purchase_succeeds_and_insufficient_balance_fails_cleanly(): void
    {
        $admin = $this->createUserWithRole('bal.admin@example.com', 'finance_admin');
        $exactBuyer = $this->createFundedCustomer($admin, 'bal.exact@example.com', '3000.00');
        $shortBuyer = $this->createFundedCustomer($admin, 'bal.short@example.com', '2999.9999');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-BAL-1GB', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $this->approveCommercialInventory($versionId, 6, $admin);

        // Insufficient balance by 0.0001 YER -> rejected with zero mutations
        Sanctum::actingAs($shortBuyer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'short-buy-3',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'CARD_PURCHASE_FAILED');

        $this->assertSame('2999.9999', DB::table('customer_wallets')->where('user_id', $shortBuyer->id)->value('balance'));
        $this->assertSame(0, DB::table('customer_purchase_orders')->count());
        $this->assertSame(6, DB::table('vouchers')->where('status', 'GENERATED')->count());

        // Exact balance (3000.0000 for 3 x 1000.0000) -> succeeds with 0.0000 balance remaining
        Sanctum::actingAs($exactBuyer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'exact-buy-3',
        ])->assertCreated()
            ->assertJsonPath('data.order.total_price_amount', '3000.0000')
            ->assertJsonPath('data.wallet.balance_before', '3000.0000')
            ->assertJsonPath('data.wallet.balance_after', '0.0000')
            ->assertJsonPath('data.wallet.balance', '0.0000');

        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $exactBuyer->id)->value('balance'));
        $this->assertSame(3, DB::table('vouchers')->where('status', 'GENERATED')->count());
    }

    public function test_insufficient_inventory_rejects_entire_order_without_partial_fulfillment(): void
    {
        $admin = $this->createUserWithRole('inv.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'inv.buyer@example.com', '5000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-INV-PARTIAL', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $voucherIds = $this->approveCommercialInventory($versionId, 2, $admin);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'partial-forbidden-3',
        ])->assertStatus(422);

        // Zero partial allocation: both cards untouched, wallet untouched, zero orders/journals
        foreach ($voucherIds as $vid) {
            $v = DB::table('vouchers')->where('id', $vid)->firstOrFail();
            $this->assertSame('GENERATED', $v->status);
            $this->assertNull($v->customer_allocated_at_utc);
            $this->assertNull($v->sold_at_utc);
        }
        $this->assertSame('5000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('customer_purchase_orders')->count());
        $this->assertSame(0, DB::table('customer_card_purchases')->count());
        $this->assertSame(0, DB::table('voucher_customer_links')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());
    }

    public function test_invalid_quantities_and_non_yer_currency_are_rejected(): void
    {
        $admin = $this->createUserWithRole('qty.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'qty.buyer@example.com', '50000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-QTY-GUARD', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '500.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $this->approveCommercialInventory($versionId, 10, $admin);

        config([
            'wifi_roam.commercial_policy.customer_purchase_min_quantity' => 1,
            'wifi_roam.commercial_policy.customer_purchase_max_quantity' => 5,
        ]);

        Sanctum::actingAs($customer);

        $invalidPayloads = [
            0,
            -1,
            -10,
            1.5,
            2.5,
            '2.0',
            '1.5',
            '0',
            '-3',
            'abc',
            '1e2',
            '',
            null,
            true,
            false,
            [2],
            6, // exceeds configured max_quantity = 5
            999,
        ];

        foreach ($invalidPayloads as $idx => $badQty) {
            $this->postJson('/api/v1/customer/purchases', [
                'package_id' => $packageId,
                'quantity' => $badQty,
                'idempotency_key' => 'bad-qty-'.$idx,
            ])->assertStatus(422)
                ->assertJsonPath('error.code', 'INVALID_PURCHASE_QUANTITY');
        }

        // Configurable min_quantity > 1 also enforced
        config(['wifi_roam.commercial_policy.customer_purchase_min_quantity' => 2]);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 1,
            'idempotency_key' => 'below-min-qty',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_PURCHASE_QUANTITY');

        // Restore min=1 and verify non-YER package currency is rejected without conversion
        config(['wifi_roam.commercial_policy.customer_purchase_min_quantity' => 1]);
        DB::table('package_versions')->where('id', $versionId)->update(['currency_code' => 'USD']);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 1,
            'idempotency_key' => 'non-yer-blocked',
        ])->assertStatus(422);

        $this->assertSame('50000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('customer_purchase_orders')->count());
        $this->assertSame(10, DB::table('vouchers')->where('status', 'GENERATED')->count());
    }

    public function test_idempotency_replays_identical_requests_and_rejects_conflicting_parameters(): void
    {
        $admin = $this->createUserWithRole('idem.admin@example.com', 'finance_admin');
        $c1 = $this->createFundedCustomer($admin, 'idem.buyer1@example.com', '10000.00');
        $c2 = $this->createFundedCustomer($admin, 'idem.buyer2@example.com', '10000.00');

        $v1 = SyntheticRoamingFixtures::createPackageVariant('PKG-IDEM-A', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $pkgA = (int) DB::table('package_versions')->where('id', $v1)->value('package_id');
        $v2 = SyntheticRoamingFixtures::createPackageVariant('PKG-IDEM-B', 'CODE_ONLY', 2_000_000_000, 7200, 86400, '2000.0000');
        $pkgB = (int) DB::table('package_versions')->where('id', $v2)->value('package_id');

        $this->approveCommercialInventory($v1, 5, $admin);
        $this->approveCommercialInventory($v2, 5, $admin);

        Sanctum::actingAs($c1);

        // Initial 2-card order
        $first = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $pkgA,
            'quantity' => 2,
            'idempotency_key' => 'shared-order-key-1',
        ])->assertCreated()
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.order.quantity', 2)
            ->assertJsonPath('data.wallet.balance', '8000.0000');

        // Repeated identical request -> HTTP 200 replay, same order & cards, zero extra deduction
        $replay = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $pkgA,
            'quantity' => 2,
            'idempotency_key' => 'shared-order-key-1',
        ])->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.order.id', $first->json('data.order.id'))
            ->assertJsonPath('data.wallet.balance', '8000.0000');

        $this->assertSame($first->json('data.cards'), $replay->json('data.cards'));

        // Same key with DIFFERENT quantity -> HTTP 409 IDEMPOTENCY_CONFLICT
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $pkgA,
            'quantity' => 3,
            'idempotency_key' => 'shared-order-key-1',
        ])->assertStatus(409);

        // Same key with DIFFERENT package_id -> HTTP 409 IDEMPOTENCY_CONFLICT
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $pkgB,
            'quantity' => 2,
            'idempotency_key' => 'shared-order-key-1',
        ])->assertStatus(409);

        // Different customer using the SAME idempotency_key succeeds independently (customer-scoped idempotency)
        Sanctum::actingAs($c2);
        $c2Order = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $pkgA,
            'quantity' => 1,
            'idempotency_key' => 'shared-order-key-1',
        ])->assertCreated()
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.order.quantity', 1)
            ->assertJsonPath('data.wallet.balance', '9000.0000');

        $this->assertNotSame($first->json('data.order.id'), $c2Order->json('data.order.id'));
        $this->assertSame('8000.0000', DB::table('customer_wallets')->where('user_id', $c1->id)->value('balance'));
        $this->assertSame('9000.0000', DB::table('customer_wallets')->where('user_id', $c2->id)->value('balance'));
        $this->assertSame(2, DB::table('customer_purchase_orders')->count());
        $this->assertSame(3, DB::table('customer_card_purchases')->count());
    }

    public function test_decimal_precision_and_four_decimal_bcmath_boundaries(): void
    {
        $admin = $this->createUserWithRole('dec.admin@example.com', 'finance_admin');
        $customer = $this->createFundedCustomer($admin, 'dec.buyer@example.com', '1000.0000');

        // Fractional YER unit price at 4 decimal places: 333.3333 * 3 = 999.9999 (exact, 0.0001 remaining)
        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-DEC-4DP', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '333.3333');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $this->approveCommercialInventory($versionId, 4, $admin);

        Sanctum::actingAs($customer);
        $res = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'dec-4dp-order',
        ])->assertCreated()
            ->assertJsonPath('data.order.unit_price_amount', '333.3333')
            ->assertJsonPath('data.order.total_price_amount', '999.9999')
            ->assertJsonPath('data.order.wallet_balance_before', '1000.0000')
            ->assertJsonPath('data.order.wallet_balance_after', '0.0001')
            ->assertJsonPath('data.wallet.balance', '0.0001');

        $journalId = (int) $res->json('data.order.journal_entry_id');
        $debitSum = (string) DB::table('journal_lines')->where('journal_entry_id', $journalId)->sum('debit_amount');
        $creditSum = (string) DB::table('journal_lines')->where('journal_entry_id', $journalId)->sum('credit_amount');
        $itemsSum = (string) DB::table('customer_card_purchases')->where('purchase_order_id', (int) $res->json('data.order.id'))->sum('price_amount');

        $this->assertSame('999.9999', bcadd($debitSum, '0', 4));
        $this->assertSame('999.9999', bcadd($creditSum, '0', 4));
        $this->assertSame('999.9999', bcadd($itemsSum, '0', 4));
        $this->assertSame('0.0001', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
    }

    #[Group('serial')]
    public function test_purchase_orders_migration_rolls_back_and_reapplies_cleanly(): void
    {
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_25_000003_create_customer_purchase_orders_table.php', '--force' => true]);
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('customer_purchase_orders'));

        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('customer_purchase_orders'));
    }
}
