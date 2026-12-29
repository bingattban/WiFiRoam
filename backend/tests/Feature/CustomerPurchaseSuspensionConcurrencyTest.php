<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Customers\Services\CustomerAccountService;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

#[Group('serial')]
final class CustomerPurchaseSuspensionConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        $this->truncateDatabaseTables();

        parent::tearDown();
    }

    public function test_suspension_committed_first_prevents_purchase_on_mariadb(): void
    {
        [$customerId, $adminId, $packageId, $voucherId] = $this->preparePurchase();

        DB::beginTransaction();
        $worker = null;

        try {
            app(CustomerAccountService::class)->updateCustomerStatus($customerId, 'SUSPENDED', 'Concurrency test', $adminId);

            $worker = $this->startWorker('purchase', $customerId, $adminId, $packageId);
            $this->waitForCustomerRowLock($worker, 'lock in share mode');

            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertSame('domain_error', $result['status']);
            $this->assertStringContainsString('CUSTOMER_NOT_ELIGIBLE', $result['message']);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $this->assertSame('SUSPENDED', User::query()->findOrFail($customerId)->status);
        $this->assertSame('2000.0000', DB::table('customer_wallets')->where('user_id', $customerId)->value('balance'));
        $this->assertSame('GENERATED', DB::table('vouchers')->where('id', $voucherId)->value('status'));
        $this->assertPurchaseEffects($customerId, $voucherId, 0);
    }

    public function test_purchase_committed_first_remains_valid_after_suspension_on_mariadb(): void
    {
        [$customerId, $adminId, $packageId, $voucherId] = $this->preparePurchase();

        DB::beginTransaction();
        $worker = null;

        try {
            $purchase = app(CustomerCardPurchaseService::class)->purchaseCard($customerId, $packageId, 'suspension-race-purchase');

            $worker = $this->startWorker('suspend', $customerId, $adminId, $packageId);
            $this->waitForCustomerRowLock($worker, 'for update');

            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertSame('ok', $result['status'], json_encode($result, JSON_THROW_ON_ERROR));
            $this->assertSame($voucherId, (int) $purchase['card']['voucher_id']);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $this->assertSame('SUSPENDED', User::query()->findOrFail($customerId)->status);
        $this->assertSame('1000.0000', DB::table('customer_wallets')->where('user_id', $customerId)->value('balance'));
        $this->assertSame('SOLD', DB::table('vouchers')->where('id', $voucherId)->value('status'));
        $this->assertNull(DB::table('vouchers')->where('id', $voucherId)->value('activated_at_utc'));
        $this->assertPurchaseEffects($customerId, $voucherId, 1);
    }

    public function test_close_committed_first_prevents_funding_on_mariadb(): void
    {
        [, $adminId] = $this->preparePurchase();
        $customerId = $this->registerEmptyCustomer();
        DB::beginTransaction();
        $worker = null;
        try {
            app(CustomerAccountService::class)->updateCustomerStatus($customerId, 'CLOSED', 'Concurrency test', $adminId);
            $worker = $this->startWorker('fund', $customerId, $adminId, 0);
            $this->waitForCustomerRowLock($worker, 'lock in share mode');
            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertSame('domain_error', $result['status']);
            $this->assertStringContainsString('WALLET_NOT_ACTIVE', $result['message']);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $this->assertSame('CLOSED', User::query()->findOrFail($customerId)->status);
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customerId)->value('balance'));
        $this->assertDatabaseMissing('customer_wallet_transactions', ['user_id' => $customerId]);
        $this->assertDatabaseMissing('wallet_funding_evidence_registry', ['customer_user_id' => $customerId]);
    }

    public function test_funding_committed_first_prevents_closure_on_mariadb(): void
    {
        [, $adminId] = $this->preparePurchase();
        $customerId = $this->registerEmptyCustomer();
        DB::beginTransaction();
        $worker = null;
        try {
            app(CustomerWalletService::class)->fundWalletByAdmin($customerId, '100.0000', 'RACE-FUND', 'closure-race-fund', $adminId);
            $worker = $this->startWorker('close', $customerId, $adminId, 0);
            $this->waitForCustomerRowLock($worker, 'for update');
            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertSame('domain_error', $result['status']);
            $this->assertStringContainsString('ACCOUNT_CLOSURE_NONZERO_BALANCE', $result['message']);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $this->assertSame('ACTIVE', User::query()->findOrFail($customerId)->status);
        $this->assertSame('100.0000', DB::table('customer_wallets')->where('user_id', $customerId)->value('balance'));
        $this->assertSame(1, DB::table('customer_wallet_transactions')->where('user_id', $customerId)->count());
        $this->assertDatabaseHas('wallet_funding_evidence_registry', ['customer_user_id' => $customerId, 'status' => 'CONSUMED']);
    }

    public function test_suspension_committed_first_prevents_recharge_approval_on_mariadb(): void
    {
        [, $adminId] = $this->preparePurchase();
        $customerId = $this->registerEmptyCustomer();
        $recharge = app(CustomerWalletService::class)->submitRechargeRequest($customerId, '100.0000', 'CASH', 'RACE-RECHARGE');
        DB::beginTransaction();
        $worker = null;
        try {
            app(CustomerAccountService::class)->updateCustomerStatus($customerId, 'SUSPENDED', 'Concurrency test', $adminId);
            $worker = $this->startWorker('approve', $customerId, $adminId, (int) $recharge['id']);
            $this->waitForCustomerRowLock($worker, 'lock in share mode');
            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertSame('domain_error', $result['status']);
            $this->assertStringContainsString('WALLET_NOT_ACTIVE', $result['message']);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customerId)->value('balance'));
        $this->assertDatabaseHas('customer_wallet_recharge_requests', ['id' => $recharge['id'], 'status' => 'PENDING']);
        $this->assertDatabaseMissing('wallet_funding_evidence_registry', ['customer_user_id' => $customerId]);
    }

    public function test_recipient_closure_committed_first_prevents_gift_on_mariadb(): void
    {
        [$senderId, $adminId, $packageId, $voucherId] = $this->preparePurchase();
        $recipientId = $this->registerEmptyCustomer();
        app(CustomerCardPurchaseService::class)->purchaseCard($senderId, $packageId, 'gift-race-purchase');
        $purchaseId = (int) DB::table('customer_card_purchases')->where('voucher_id', $voucherId)->value('id');
        DB::beginTransaction();
        $worker = null;
        try {
            app(CustomerAccountService::class)->updateCustomerStatus($recipientId, 'CLOSED', 'Concurrency test', $adminId);
            $worker = $this->startWorker('gift', $senderId, $adminId, $purchaseId);
            $this->waitForCustomerRowLock($worker, 'lock in share mode');
            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertSame('domain_error', $result['status']);
            $this->assertStringContainsString('CUSTOMER_NOT_ELIGIBLE', $result['message']);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $this->assertSame('CLOSED', User::query()->findOrFail($recipientId)->status);
        $this->assertDatabaseHas('customer_card_purchases', ['id' => $purchaseId, 'user_id' => $senderId]);
        $this->assertDatabaseMissing('voucher_gift_transfers', ['voucher_id' => $voucherId]);
    }

    public function test_parallel_identical_recharge_approval_replays_original_on_mariadb(): void
    {
        [, $adminId] = $this->preparePurchase();
        $customerId = $this->registerEmptyCustomer();
        $recharge = app(CustomerWalletService::class)->submitRechargeRequest($customerId, '100.0000', 'CASH', 'RACE-RECHARGE');
        DB::beginTransaction();
        $worker = null;
        try {
            $approval = app(CustomerWalletService::class)->approveRechargeRequest((int) $recharge['id'], $adminId, 'race-approval', receiptVerified: true);
            $worker = $this->startWorker('approve', $customerId, $adminId, (int) $recharge['id']);
            $this->waitForCustomerRowLock($worker, 'for update', 'customer_wallet_recharge_requests');
            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertSame('ok', $result['status']);
            $this->assertSame('true', $result['replayed']);
            $this->assertSame((string) $approval['transaction']['journal_entry_id'], $result['journal_id']);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $this->assertSame('100.0000', DB::table('customer_wallets')->where('user_id', $customerId)->value('balance'));
        $this->assertSame(1, DB::table('customer_wallet_transactions')->where('user_id', $customerId)->count());
        $this->assertSame(1, DB::table('wallet_funding_evidence_registry')->where('customer_user_id', $customerId)->where('status', 'CONSUMED')->count());
    }

    private function registerEmptyCustomer(): int
    {
        $customer = app(CustomerAccountService::class)->registerCustomer(
            name: 'Concurrency Empty Customer',
            email: 'empty.race@example.com',
            password: 'CustomerPass#2026',
            phone: sprintf('770%06d', User::query()->count() + 1000),
        );

        return (int) $customer['user']->id;
    }

    /**
     * @return array{int, int, int, int}
     */
    private function preparePurchase(): array
    {
        // This is a real MariaDB row-lock test, not a SQLite substitute.
        $this->assertSame('mariadb', config('database.default'));
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        $this->seed(RoleAndPermissionSeeder::class);

        $admin = User::query()->create([
            'name' => 'Suspension Concurrency Admin',
            'email' => 'suspend.admin@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $roleId = DB::table('roles')->where('slug', 'finance_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $roleId]);

        $customer = app(CustomerAccountService::class)->registerCustomer(
            name: 'Suspension Concurrency Customer',
            email: 'suspend.customer@example.com',
            password: 'CustomerPass#2026',
            phone: sprintf('770%06d', User::query()->count() + 1000),
        );
        $customerId = (int) $customer['user']->id;
        $adminId = (int) $admin->id;
        app(CustomerWalletService::class)->fundWalletByAdmin($customerId, '2000.0000', 'SUSP-DEP-1', 'susp-fund-1', $adminId, 'Concurrency test');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-SUSP-CONC', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $voucherId = (int) $batch['vouchers'][0]['id'];
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], $adminId);

        return [$customerId, $adminId, $packageId, $voucherId];
    }

    private function startWorker(string $operation, int $customerId, int $adminId, int $packageId): Process
    {
        $workerCode = <<<'WORKER'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['wifi_roam.release_access.customer_accounts_enabled' => true]);

$db = Illuminate\Support\Facades\DB::connection();
echo 'connection_id=' . $db->selectOne('SELECT CONNECTION_ID() AS id')->id . "\n";
flush();

try {
    if ($argv[2] === 'purchase') {
        app(App\Modules\Customers\Services\CustomerCardPurchaseService::class)->purchaseCard(
            (int) $argv[3], (int) $argv[5], 'suspension-race-purchase'
        );
    } elseif ($argv[2] === 'fund') {
        app(App\Modules\Customers\Services\CustomerWalletService::class)->fundWalletByAdmin(
            (int) $argv[3], '100.0000', 'RACE-FUND', 'closure-race-fund', (int) $argv[4]
        );
    } elseif ($argv[2] === 'approve') {
        $approval = app(App\Modules\Customers\Services\CustomerWalletService::class)->approveRechargeRequest(
            (int) $argv[5], (int) $argv[4], 'race-approval', receiptVerified: true
        );
        echo json_encode(['status' => 'ok', 'replayed' => $approval['idempotent_replay'] ? 'true' : 'false', 'journal_id' => (string) $approval['transaction']['journal_entry_id']], JSON_THROW_ON_ERROR);
        return;
    } elseif ($argv[2] === 'gift') {
        app(App\Modules\Customers\Services\CustomerCardPurchaseService::class)->giftPurchasedCard(
            (int) $argv[3], (int) $argv[5], 'empty.race@example.com'
        );
    } else {
        app(App\Modules\Customers\Services\CustomerAccountService::class)->updateCustomerStatus(
            (int) $argv[3], $argv[2] === 'close' ? 'CLOSED' : 'SUSPENDED', 'Concurrency test', (int) $argv[4]
        );
    }
    echo json_encode(['status' => 'ok'], JSON_THROW_ON_ERROR);
} catch (DomainException $e) {
    echo json_encode(['status' => 'domain_error', 'message' => $e->getMessage()], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()], JSON_THROW_ON_ERROR);
}
WORKER;
        $worker = new Process([
            PHP_BINARY, '-r', $workerCode, base_path(),
            $operation, (string) $customerId, (string) $adminId, (string) $packageId,
        ], base_path(), [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mariadb',
            'DB_HOST' => (string) config('database.connections.mariadb.host'),
            'DB_PORT' => (string) config('database.connections.mariadb.port'),
            'DB_DATABASE' => (string) config('database.connections.mariadb.database'),
            'DB_USERNAME' => (string) config('database.connections.mariadb.username'),
            'DB_PASSWORD' => (string) config('database.connections.mariadb.password'),
        ], timeout: 20);
        $worker->start();

        return $worker;
    }

    private function waitForCustomerRowLock(Process $worker, string $lockClause, string $table = 'users'): void
    {
        // The first transaction already owns the conflicting users row lock.
        // Do not use a timing-only race: observe the second connection's actual
        // customer locking SELECT before allowing the first transaction to commit.
        $deadline = microtime(true) + 10;
        do {
            $output = $worker->getOutput();
            if (preg_match('/connection_id=(\d+)/', $output, $matches) === 1) {
                $connectionId = (int) $matches[1];
                foreach (DB::select('SHOW FULL PROCESSLIST') as $process) {
                    if ((int) $process->Id !== $connectionId) {
                        continue;
                    }
                    $query = strtolower((string) $process->Info);
                    if (str_contains($query, 'from `'.$table.'`') && str_contains($query, $lockClause)) {
                        return;
                    }
                }
            }
            if (! $worker->isRunning()) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        $this->fail('Worker did not reach the customer row lock barrier: '.$worker->getOutput().' '.$worker->getErrorOutput());
    }

    /**
     * @return array<string, string>
     */
    private function collectWorker(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $output = explode("\n", trim($worker->getOutput()), 2);
        $result = json_decode($output[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);

        return $result;
    }

    private function assertPurchaseEffects(int $customerId, int $voucherId, int $expected): void
    {
        $this->assertSame(1, DB::table('vouchers')->count());
        $this->assertSame($expected, DB::table('customer_purchase_orders')->where('user_id', $customerId)->count());
        $this->assertSame($expected, DB::table('customer_card_purchases')->where('user_id', $customerId)->where('voucher_id', $voucherId)->count());
        $this->assertSame($expected, DB::table('voucher_customer_links')->where('voucher_id', $voucherId)->where('customer_user_id', $customerId)->count());
        $this->assertSame($expected, DB::table('customer_wallet_transactions')->where('user_id', $customerId)->where('direction', 'DEBIT')->count());
        $this->assertSame($expected, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());
    }
}
