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
final class CustomerCardPurchaseConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        // Clean up committed rows created by multi-process concurrency workers so subsequent
        // RefreshDatabase tests (which rely on transaction rollback without truncation) see an empty DB.
        $this->truncateDatabaseTables();

        parent::tearDown();
    }

    public function test_concurrent_purchasing_of_same_available_card_allocates_exactly_once_on_mariadb(): void
    {
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]);
        $this->seed(RoleAndPermissionSeeder::class);

        $admin = User::query()->create([
            'name' => 'Concurrency Admin',
            'email' => 'conc.admin@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'status' => 'ACTIVE',
        ]);
        $financeRoleId = DB::table('roles')->where('slug', 'finance_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $financeRoleId]);

        $accounts = app(CustomerAccountService::class);
        $wallets = app(CustomerWalletService::class);

        $c1 = $accounts->registerCustomer(
            name: 'Concurrent Buyer 1',
            email: 'conc.buyer1@example.com',
            password: 'CustomerPass#2026',
            phone: sprintf('770%06d', User::query()->count() + 1000),
        );
        $c2 = $accounts->registerCustomer(
            name: 'Concurrent Buyer 2',
            email: 'conc.buyer2@example.com',
            password: 'CustomerPass#2026',
            phone: sprintf('770%06d', User::query()->count() + 1000),
        );

        $c1Id = (int) $c1['user']->id;
        $c2Id = (int) $c2['user']->id;

        $wallets->fundWalletByAdmin($c1Id, '2000.0000', 'CONC-DEP-1', 'conc-fund-1', (int) $admin->id, 'Concurrency test');
        $wallets->fundWalletByAdmin($c2Id, '2000.0000', 'CONC-DEP-2', 'conc-fund-2', (int) $admin->id, 'Concurrency test');

        // Create package and exactly ONE approved available card
        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-CONC-1GB', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '1000.0000');
        $packageId = (int) DB::table('package_versions')->where('id', $versionId)->value('package_id');

        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: false);
        $soleVoucherId = (int) $batch['vouchers'][0]['id'];
        app(CustomerInventoryApprovalService::class)->approveBatchForCustomerPurchase((int) $batch['batch_id'], (int) $admin->id);

        // Spawn two concurrent PHP processes racing for the exact same sole available card
        $barrierTime = microtime(true) + 0.35;
        $workerCode = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['wifi_roam.release_access.customer_accounts_enabled' => true]);

$customerId = (int) $argv[2];
$packageId = (int) $argv[3];
$idempotencyKey = (string) $argv[4];
$barrier = (float) $argv[5];

while (microtime(true) < $barrier) {
    usleep(2000);
}

try {
    $res = app(App\Modules\Customers\Services\CustomerCardPurchaseService::class)->purchaseCard(
        customerUserId: $customerId,
        packageId: $packageId,
        idempotencyKey: $idempotencyKey,
    );
    echo json_encode([
        'status' => 'ok',
        'customer_id' => $customerId,
        'voucher_id' => (int) $res['card']['voucher_id'],
        'wallet_balance' => (string) $res['wallet']['balance'],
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
        foreach ([[$c1Id, 'conc-buy-1'], [$c2Id, 'conc-buy-2']] as $idx => [$cid, $idemKey]) {
            $cmd = [
                PHP_BINARY,
                '-r',
                $workerCode,
                $basePath,
                (string) $cid,
                (string) $packageId,
                $idemKey,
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

        $winners = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
        $losers = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'domain_error'));

        $this->assertCount(1, $winners, 'Exactly one concurrent buyer must succeed: '.json_encode($results));
        $this->assertCount(1, $losers, 'Exactly one concurrent buyer must fail cleanly with DomainException: '.json_encode($results));
        $this->assertSame($soleVoucherId, $winners[0]['voucher_id']);
        $this->assertSame('1000.0000', $winners[0]['wallet_balance']);
        $this->assertStringContainsString('CARD_INVENTORY_UNAVAILABLE', (string) $losers[0]['message']);

        // Verify database state: zero new vouchers generated, single allocation, loser untouched
        $winnerId = (int) $winners[0]['customer_id'];
        $loserId = (int) $losers[0]['customer_id'];

        $this->assertSame(1, DB::table('vouchers')->count());
        $this->assertSame(1, DB::table('customer_card_purchases')->where('voucher_id', $soleVoucherId)->count());
        $this->assertSame(1, DB::table('voucher_customer_links')->where('voucher_id', $soleVoucherId)->count());
        $this->assertSame(1, DB::table('journal_entries')->where('event_type', 'CUSTOMER_CARD_PURCHASE')->count());
        $this->assertSame($winnerId, (int) DB::table('customer_card_purchases')->where('voucher_id', $soleVoucherId)->value('user_id'));
        $this->assertSame('1000.0000', DB::table('customer_wallets')->where('user_id', $winnerId)->value('balance'));
        $this->assertSame('2000.0000', DB::table('customer_wallets')->where('user_id', $loserId)->value('balance'));
        $this->assertSame(0, DB::table('customer_wallet_transactions')->where('user_id', $loserId)->where('direction', 'DEBIT')->count());
    }
}
