<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

#[Group('serial')]
final class CustomerMultiCardRollbackTest extends TestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        $this->seed(RoleAndPermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_after_alloc;');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_journal;');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_after_wallet;');
        $this->truncateDatabaseTables();

        parent::tearDown();
    }

    private function createFinanceAdmin(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Rollback Admin',
            'email' => $email,
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $roleId = DB::table('roles')->where('slug', 'finance_admin')->value('id');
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
    private function approveCommercialInventory(int $versionId, int $count, User $admin): array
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
        );

        return array_map(static fn (array $v): int => (int) $v['id'], $batch['vouchers']);
    }

    public function test_failure_after_inventory_allocation_rolls_back_entire_innodb_transaction(): void
    {
        $admin = $this->createFinanceAdmin('rb.alloc.admin@example.com');
        $customer = $this->createFundedCustomer($admin, 'rb.alloc.buyer@example.com', '5000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-RB-ALLOC', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $voucherIds = $this->approveCommercialInventory($versionId, 3, $admin);

        // Fails on voucher_customer_links insert (right AFTER all 3 vouchers are updated to SOLD)
        DB::unprepared("
            DROP TRIGGER IF EXISTS trg_test_fail_after_alloc;
            CREATE TRIGGER trg_test_fail_after_alloc
            BEFORE INSERT ON voucher_customer_links
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'INJECTED_FAIL_AFTER_ALLOCATION';
            END;
        ");

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'fail-after-alloc-1',
        ])->assertStatus(500);

        DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_after_alloc;');

        // Full InnoDB rollback verified
        foreach ($voucherIds as $vid) {
            $v = DB::table('vouchers')->where('id', $vid)->firstOrFail();
            $this->assertSame('GENERATED', $v->status);
            $this->assertNull($v->sold_at_utc);
            $this->assertNull($v->customer_allocated_at_utc);
        }
        $this->assertSame('5000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('voucher_customer_links')->count());
        $this->assertSame(0, DB::table('customer_purchase_orders')->count());
        $this->assertSame(0, DB::table('customer_card_purchases')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());
        $this->assertSame(0, DB::table('customer_wallet_transactions')->where('user_id', $customer->id)->where('direction', 'DEBIT')->count());
    }

    public function test_failure_during_journal_posting_rolls_back_entire_innodb_transaction(): void
    {
        $admin = $this->createFinanceAdmin('rb.je.admin@example.com');
        $customer = $this->createFundedCustomer($admin, 'rb.je.buyer@example.com', '5000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-RB-JE', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $voucherIds = $this->approveCommercialInventory($versionId, 3, $admin);

        // Fails on journal_lines insert (inside DoubleEntryLedgerService::postEntry AFTER vouchers & wallet deduction)
        DB::unprepared("
            DROP TRIGGER IF EXISTS trg_test_fail_journal;
            CREATE TRIGGER trg_test_fail_journal
            BEFORE INSERT ON journal_lines
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'INJECTED_FAIL_JOURNAL_POSTING';
            END;
        ");

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'fail-journal-1',
        ])->assertStatus(500);

        DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_journal;');

        foreach ($voucherIds as $vid) {
            $v = DB::table('vouchers')->where('id', $vid)->firstOrFail();
            $this->assertSame('GENERATED', $v->status);
            $this->assertNull($v->sold_at_utc);
            $this->assertNull($v->customer_allocated_at_utc);
        }
        $this->assertSame('5000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('voucher_customer_links')->count());
        $this->assertSame(0, DB::table('customer_purchase_orders')->count());
        $this->assertSame(0, DB::table('customer_card_purchases')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());
        $this->assertSame(0, DB::table('customer_wallet_transactions')->where('user_id', $customer->id)->where('direction', 'DEBIT')->count());
    }

    public function test_failure_after_wallet_deduction_rolls_back_and_subsequent_retry_succeeds(): void
    {
        $admin = $this->createFinanceAdmin('rb.wal.admin@example.com');
        $customer = $this->createFundedCustomer($admin, 'rb.wal.buyer@example.com', '5000.00');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-RB-WAL', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $voucherIds = $this->approveCommercialInventory($versionId, 3, $admin);

        // Fails on customer_purchase_orders insert (AFTER vouchers updated, links created, wallet deducted, journal & wallet tx inserted)
        DB::unprepared("
            DROP TRIGGER IF EXISTS trg_test_fail_after_wallet;
            CREATE TRIGGER trg_test_fail_after_wallet
            BEFORE INSERT ON customer_purchase_orders
            FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'INJECTED_FAIL_AFTER_WALLET_DEDUCTION';
            END;
        ");

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'fail-after-wallet-1',
        ])->assertStatus(500);

        DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_after_wallet;');

        // Complete InnoDB rollback verified
        foreach ($voucherIds as $vid) {
            $v = DB::table('vouchers')->where('id', $vid)->firstOrFail();
            $this->assertSame('GENERATED', $v->status);
            $this->assertNull($v->sold_at_utc);
            $this->assertNull($v->customer_allocated_at_utc);
        }
        $this->assertSame('5000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('voucher_customer_links')->count());
        $this->assertSame(0, DB::table('customer_purchase_orders')->count());
        $this->assertSame(0, DB::table('customer_card_purchases')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());
        $this->assertSame(0, DB::table('customer_wallet_transactions')->where('user_id', $customer->id)->where('direction', 'DEBIT')->count());

        // Subsequent clean retry with the SAME idempotency key succeeds cleanly!
        $ok = $this->postJson('/api/v1/customer/purchases', [
            'package_id' => $packageId,
            'quantity' => 3,
            'idempotency_key' => 'fail-after-wallet-1',
        ])->assertCreated()
            ->assertJsonPath('data.order.quantity', 3)
            ->assertJsonPath('data.order.total_price_amount', '3000.0000')
            ->assertJsonPath('data.wallet.balance', '2000.0000');

        $this->assertCount(3, $ok->json('data.cards'));
    }
}
