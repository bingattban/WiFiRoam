<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Customers\Services\CustomerAccountService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

#[Group('serial')]
final class CustomerMultiCardConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        $this->truncateDatabaseTables();

        parent::tearDown();
    }

    /**
     * @param  list<array{customer_id: int, package_id: int, quantity: int, idempotency_key: string}>  $jobs
     * @return list<array<string, mixed>>
     */
    private function runConcurrentPurchaseWorkers(array $jobs): array
    {
        $barrierTime = microtime(true) + 0.35;
        $workerCode = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['wifi_roam.release_access.customer_accounts_enabled' => true]);

$customerId = (int) $argv[2];
$packageId = (int) $argv[3];
$quantity = (int) $argv[4];
$idempotencyKey = (string) $argv[5];
$barrier = (float) $argv[6];

while (microtime(true) < $barrier) {
    usleep(2000);
}

try {
    $res = app(App\Modules\Customers\Services\CustomerCardPurchaseService::class)->purchaseCard(
        customerUserId: $customerId,
        packageId: $packageId,
        idempotencyKey: $idempotencyKey,
        quantity: $quantity,
    );
    echo json_encode([
        'status' => 'ok',
        'customer_id' => $customerId,
        'order_id' => (int) $res['order']['id'],
        'quantity' => (int) $res['order']['quantity'],
        'voucher_ids' => array_map(static fn (array $c): int => (int) $c['voucher_id'], $res['cards']),
        'wallet_balance' => (string) $res['wallet']['balance'],
        'idempotent_replay' => (bool) $res['idempotent_replay'],
    ]);
} catch (DomainException $e) {
    echo json_encode([
        'status' => 'domain_error',
        'customer_id' => $customerId,
        'message' => $e->getMessage(),
    ]);
} catch (Throwable $e) {
    echo json_encode([
        'status' => 'error',
        'customer_id' => $customerId,
        'class' => $e::class,
        'message' => $e->getMessage(),
    ]);
}
PHP;

        $basePath = base_path();
        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => (string) config('database.default'),
            'DB_HOST' => (string) config('database.connections.mariadb.host', '127.0.0.1'),
            'DB_PORT' => (string) config('database.connections.mariadb.port', '3307'),
            'DB_DATABASE' => (string) config('database.connections.mariadb.database', 'wifi_roam_test'),
            'DB_USERNAME' => (string) config('database.connections.mariadb.username', 'root'),
            'DB_PASSWORD' => (string) config('database.connections.mariadb.password', ''),
        ]);

        $procs = [];
        $pipesList = [];
        foreach ($jobs as $idx => $job) {
            $cmd = [
                PHP_BINARY,
                '-r',
                $workerCode,
                $basePath,
                (string) $job['customer_id'],
                (string) $job['package_id'],
                (string) $job['quantity'],
                $job['idempotency_key'],
                sprintf('%.6F', $barrierTime),
            ];
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open($cmd, $descriptors, $pipes, $basePath, $env);
            $this->assertIsResource($proc, "Failed to spawn concurrent worker {$idx}");
            fclose($pipes[0]);
            $procs[$idx] = $proc;
            $pipesList[$idx] = $pipes;
        }

        $results = [];
        foreach ($procs as $idx => $proc) {
            $stdout = stream_get_contents($pipesList[$idx][1]);
            $stderr = stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            $exitCode = proc_close($proc);

            $this->assertSame(0, $exitCode, "Worker {$idx} exited with {$exitCode}: {$stderr}");
            $decoded = json_decode((string) $stdout, true);
            $this->assertIsArray($decoded, "Worker {$idx} returned non-JSON output: {$stdout} | stderr: {$stderr}");
            $results[] = $decoded;
        }

        return $results;
    }

    public function test_concurrent_multi_card_orders_enforce_all_or_nothing_fifo_without_duplicates(): void
    {
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        $this->seed(RoleAndPermissionSeeder::class);

        $admin = User::query()->create([
            'name' => 'Multi Conc Admin',
            'email' => 'mconc.admin@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $financeRoleId = DB::table('roles')->where('slug', 'finance_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $financeRoleId]);

        $accounts = app(CustomerAccountService::class);
        $wallets = app(CustomerWalletService::class);

        $c1 = $accounts->registerCustomer('Multi Buyer 1', 'mconc.b1@example.com', 'CustomerPass#2026', phone: sprintf('770%06d', User::query()->count() + 1000));
        $c2 = $accounts->registerCustomer('Multi Buyer 2', 'mconc.b2@example.com', 'CustomerPass#2026', phone: sprintf('770%06d', User::query()->count() + 1000));
        $c1Id = (int) $c1['user']->id;
        $c2Id = (int) $c2['user']->id;

        $wallets->fundWalletByAdmin($c1Id, '5000.0000', 'MCONC-1', 'mconc-f1', (int) $admin->id, 'test');
        $wallets->fundWalletByAdmin($c2Id, '5000.0000', 'MCONC-2', 'mconc-f2', (int) $admin->id, 'test');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-MCONC-5', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        // Exactly 5 approved cards; two buyers concurrently request 3 cards each
        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 5, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);
        $expectedFifoFirstThree = array_slice(
            array_map(static fn (array $v): int => (int) $v['id'], $batch['vouchers']),
            0,
            3
        );
        sort($expectedFifoFirstThree);

        $results = $this->runConcurrentPurchaseWorkers([
            ['customer_id' => $c1Id, 'package_id' => $packageId, 'quantity' => 3, 'idempotency_key' => 'mconc-order-1'],
            ['customer_id' => $c2Id, 'package_id' => $packageId, 'quantity' => 3, 'idempotency_key' => 'mconc-order-2'],
        ]);

        $winners = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
        $losers = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'domain_error'));

        $this->assertCount(1, $winners, 'Exactly one 3-card order must succeed: '.json_encode($results));
        $this->assertCount(1, $losers, 'Exactly one 3-card order must fail cleanly without partial fulfillment: '.json_encode($results));
        $this->assertSame($expectedFifoFirstThree, $winners[0]['voucher_ids']);
        $this->assertSame('2000.0000', $winners[0]['wallet_balance']);
        $this->assertStringContainsString('CARD_INVENTORY_UNAVAILABLE', (string) $losers[0]['message']);

        $winnerId = (int) $winners[0]['customer_id'];
        $loserId = (int) $losers[0]['customer_id'];

        $this->assertSame(5, DB::table('vouchers')->count());
        $this->assertSame(3, DB::table('vouchers')->where('status', 'SOLD')->count());
        $this->assertSame(2, DB::table('vouchers')->where('status', 'GENERATED')->count());
        $this->assertSame(1, DB::table('customer_purchase_orders')->count());
        $this->assertSame(3, DB::table('customer_card_purchases')->count());
        $this->assertSame(3, DB::table('voucher_customer_links')->count());
        $this->assertSame('2000.0000', DB::table('customer_wallets')->where('user_id', $winnerId)->value('balance'));
        $this->assertSame('5000.0000', DB::table('customer_wallets')->where('user_id', $loserId)->value('balance'));
    }

    public function test_same_customer_concurrent_orders_cannot_overspend_wallet(): void
    {
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        $this->seed(RoleAndPermissionSeeder::class);

        $admin = User::query()->create([
            'name' => 'Overspend Admin',
            'email' => 'over.admin@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $financeRoleId = DB::table('roles')->where('slug', 'finance_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $financeRoleId]);

        $accounts = app(CustomerAccountService::class);
        $wallets = app(CustomerWalletService::class);

        $c = $accounts->registerCustomer('Single Wallet Racer', 'over.buyer@example.com', 'CustomerPass#2026', phone: sprintf('770%06d', User::query()->count() + 1000));
        $cid = (int) $c['user']->id;
        // Balance = 3000.0000 YER; two concurrent orders of 2 cards (2000 YER each) race against 6 available cards
        $wallets->fundWalletByAdmin($cid, '3000.0000', 'OVER-1', 'over-f1', (int) $admin->id, 'test');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-OVER-6', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');
        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 6, 'COMMERCIAL_PREPAID', markAsSold: false);
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);

        $results = $this->runConcurrentPurchaseWorkers([
            ['customer_id' => $cid, 'package_id' => $packageId, 'quantity' => 2, 'idempotency_key' => 'over-ord-1'],
            ['customer_id' => $cid, 'package_id' => $packageId, 'quantity' => 2, 'idempotency_key' => 'over-ord-2'],
        ]);

        $winners = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
        $losers = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'domain_error'));

        $this->assertCount(1, $winners, 'Exactly one order must succeed without overspending: '.json_encode($results));
        $this->assertCount(1, $losers, 'Second concurrent order must fail with INSUFFICIENT_WALLET_BALANCE: '.json_encode($results));
        $this->assertStringContainsString('INSUFFICIENT_WALLET_BALANCE', (string) $losers[0]['message']);
        $this->assertSame('1000.0000', DB::table('customer_wallets')->where('user_id', $cid)->value('balance'));
        $this->assertSame(1, DB::table('customer_purchase_orders')->count());
        $this->assertSame(2, DB::table('customer_card_purchases')->count());
        $this->assertSame(4, DB::table('vouchers')->where('status', 'GENERATED')->count());
    }
}
