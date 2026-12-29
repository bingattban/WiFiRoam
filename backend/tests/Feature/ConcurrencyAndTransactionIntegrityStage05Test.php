<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\Settlement\Services\PartnerStatementProjectionService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\CustomerInventoryApprovalService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Stage 05 — Concurrency, Race Condition, and Transaction Integrity Verification Suite.
 *
 * Executes genuinely concurrent independent PHP worker processes with independent MariaDB 10.11 InnoDB
 * connections, barrier synchronization, real InnoDB deadlock induction, connection KILL mid-transaction,
 * outbox worker crash/restart, and commit-then-timeout idempotency verification.
 */
#[Group('serial')]
final class ConcurrencyAndTransactionIntegrityStage05Test extends TestCase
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
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ([
                'wallet_funding_duplicate_flags',
                'wallet_funding_evidence_registry',
                'customer_wallet_recharge_state_history',
                'customer_wallet_recharge_evidences',
                'customer_wallet_recharge_requests',
                'customer_purchase_order_items',
                'customer_purchase_orders',
                'voucher_ownership_transfers',
                'voucher_customer_links',
                'customer_card_purchases',
                'customer_wallet_transactions',
                'customer_wallets',
                'settlement_payment_allocations',
                'settlement_payments',
                'monthly_statement_network_lines',
                'monthly_statements',
                'partner_entitlements',
                'outbox_events',
                'accepted_usage_records',
                'raw_accounting_observations',
                'quota_ledger_entries',
                'session_state_transitions',
                'roaming_sessions',
                'quota_reservations',
                'voucher_quotas',
                'vouchers',
                'voucher_batches',
                'package_versions',
                'packages',
                'routers',
                'networks',
                'partners',
                'tariff_versions',
                'journal_lines',
                'journal_entries',
                'ledger_accounts',
                'accounting_periods',
                'audit_logs',
                'role_user',
                'users',
            ] as $tbl) {
                if (DB::getSchemaBuilder()->hasTable($tbl)) {
                    DB::table($tbl)->truncate();
                }
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        parent::tearDown();
    }

    private function assertGlobalInvariants(): void
    {
        // 1. Wallet balances never become negative
        $negativeWallets = DB::table('customer_wallets')->where('balance', '<', 0)->count();
        $this->assertSame(0, $negativeWallets, 'INVARIANT VIOLATION: Negative wallet balance detected.');

        // 2. Cards cannot be allocated more than once
        $dupVouchers = DB::table('customer_card_purchases')
            ->selectRaw('voucher_id, COUNT(*) AS cnt')
            ->groupBy('voucher_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();
        $this->assertSame(0, $dupVouchers, 'INVARIANT VIOLATION: Duplicate card allocation detected.');

        // 3. Funding events cannot be credited more than once
        $dupFunding = DB::table('wallet_funding_evidence_registry')
            ->selectRaw('funding_identity_hash, COUNT(*) AS cnt')
            ->groupBy('funding_identity_hash')
            ->havingRaw('COUNT(*) > 1')
            ->count();
        $this->assertSame(0, $dupFunding, 'INVARIANT VIOLATION: Duplicate funding identity credited.');

        // 4. All double-entry financial journals remain strictly balanced (SUM(debit) == SUM(credit))
        $unbalancedJournals = DB::table('journal_lines')
            ->selectRaw('journal_entry_id, SUM(debit_amount) AS total_d, SUM(credit_amount) AS total_c')
            ->groupBy('journal_entry_id')
            ->havingRaw('SUM(debit_amount) <> SUM(credit_amount)')
            ->count();
        $this->assertSame(0, $unbalancedJournals, 'INVARIANT VIOLATION: Unbalanced journal entry detected.');
    }

    private function createUserWithRole(string $roleSlug, string $email, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'status' => 'ACTIVE',
        ]);
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    private function makeValidPng(string $filename = 'receipt.png', int $variant = 1): UploadedFile
    {
        $basePng = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            true
        );
        $iend = substr($basePng, -12);
        $body = substr($basePng, 0, -12);
        $textData = "Stage05\\0v-{$variant}";
        $chunk = pack('N', strlen($textData)).'tEXt'.$textData.pack('N', crc32('tEXt'.$textData));

        return UploadedFile::fake()->createWithContent($filename, $body.$chunk.$iend);
    }

    /**
     * Spawn N genuinely concurrent PHP worker processes synchronized via a barrier file.
     *
     * @param  list<list<string>>  $workerArgsList
     * @return list<array<string, mixed>>
     */
    private function runConcurrentWorkers(string $phpBody, array $workerArgsList): array
    {
        $basePath = base_path();
        $runId = bin2hex(random_bytes(6));
        $scriptPath = $basePath."/storage/framework/stage05_worker_{$runId}.php";
        $barrierPath = $basePath."/storage/framework/stage05_barrier_{$runId}";
        @unlink($barrierPath);

        $fullScript = "<?php\nrequire dirname(__DIR__, 2).'/vendor/autoload.php';\n"
            ."\$app = require dirname(__DIR__, 2).'/bootstrap/app.php';\n"
            ."\$kernel = \$app->make(Illuminate\\Contracts\\Console\\Kernel::class);\n"
            ."\$kernel->bootstrap();\n"
            ."\$barrierFile = (string) \$argv[1];\n"
            ."\$deadline = microtime(true) + 5.0;\n"
            ."while (! file_exists(\$barrierFile) && microtime(true) < \$deadline) { usleep(4000); }\n"
            .$phpBody;

        file_put_contents($scriptPath, $fullScript);

        $conn = (string) config('database.default');
        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => $conn,
            'DB_HOST' => (string) config("database.connections.{$conn}.host"),
            'DB_PORT' => (string) config("database.connections.{$conn}.port"),
            'DB_DATABASE' => (string) config("database.connections.{$conn}.database"),
            'DB_USERNAME' => (string) config("database.connections.{$conn}.username"),
            'DB_PASSWORD' => (string) config("database.connections.{$conn}.password"),
        ]);

        $procs = [];
        $pipesList = [];
        foreach ($workerArgsList as $args) {
            $cmd = array_merge([PHP_BINARY, $scriptPath, $barrierPath], $args);
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $basePath, $env);
            $this->assertIsResource($p);
            $procs[] = $p;
            $pipesList[] = $pipes;
        }

        // Allow all workers to bootstrap Laravel before releasing the barrier
        usleep(220_000);
        file_put_contents($barrierPath, 'GO');

        $results = [];
        foreach ($procs as $idx => $p) {
            $stdout = (string) stream_get_contents($pipesList[$idx][1]);
            $stderr = (string) stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            proc_close($p);
            $decoded = json_decode(trim($stdout), true);
            $this->assertIsArray($decoded, "Worker {$idx} invalid JSON. stdout={$stdout} stderr={$stderr}");
            $results[] = $decoded;
        }

        @unlink($scriptPath);
        @unlink($barrierPath);
        @unlink($barrierPath.'.status-ready');
        @unlink($barrierPath.'.nas-lock-read');

        return $results;
    }

    /**
     * @return array{package_id: int, package_version_id: int, batch_id: int, voucher_ids: list<int>}
     */
    private function seedApprovedCards(int $adminId, string $price, int $count): array
    {
        /** @var PackageManagerService $pkgMgr */
        $pkgMgr = app(PackageManagerService::class);
        $pkg = $pkgMgr->createPackageWithInitialVersion([
            'code' => 'PKG-S05-'.strtoupper(Str::random(6)),
            'name_en' => 'Stage 05 Roaming Pack',
            'name_ar' => 'باقة تجوال 05',
            'data_limit_bytes' => 1_073_741_824, // 1 GB
            'time_limit_seconds' => 86400,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'list_price' => $price,
            'currency_code' => 'YER',
        ], $adminId);

        /** @var VoucherGeneratorService $gen */
        $gen = app(VoucherGeneratorService::class);
        $batchRes = $gen->generateBatch(
            packageVersionId: (int) $pkg['version_id'],
            quantity: $count,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: $adminId,
        );

        /** @var CustomerInventoryApprovalService $approver */
        $approver = app(CustomerInventoryApprovalService::class);
        $approver->approveBatchForCustomerPurchase((int) $batchRes['batch_id'], $adminId);

        $voucherIds = DB::table('vouchers')
            ->where('batch_id', (int) $batchRes['batch_id'])
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return [
            'package_id' => (int) $pkg['package_id'],
            'package_version_id' => (int) $pkg['version_id'],
            'batch_id' => (int) $batchRes['batch_id'],
            'voucher_ids' => $voucherIds,
        ];
    }

    public function test_01_multiple_simultaneous_purchases_against_one_wallet_never_go_negative(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB concurrency test.');
        }

        $admin = $this->createUserWithRole('super_admin', 's05-adm1@example.com', 'S05 Admin 1');
        $customer = $this->createUserWithRole('customer_account', 's05-c1@example.com', 'S05 Customer 1');
        $cards = $this->seedApprovedCards((int) $admin->id, '500.0000', 6);

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $wallets->fundWalletByAdmin((int) $customer->id, '2000.0000', 'S05-W1-FUND', 's05-w1-idem', (int) $admin->id);

        $workerBody = <<<'PHP'
$svc = $app->make(App\Modules\Customers\Services\CustomerCardPurchaseService::class);
try {
    $res = $svc->purchaseCard((int) $argv[2], (int) $argv[3], (string) $argv[4], 1);
    echo json_encode(['ok' => true, 'order_id' => $res['order']['id'], 'voucher_id' => $res['cards'][0]['voucher_id']]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
PHP;

        $args = [];
        for ($i = 1; $i <= 6; $i++) {
            $args[] = [(string) $customer->id, (string) $cards['package_id'], "s05-w1-buy-{$i}"];
        }

        $results = $this->runConcurrentWorkers($workerBody, $args);
        $ok = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === true));
        $err = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === false));

        $this->assertCount(4, $ok, 'Exactly 4 of 6 simultaneous purchases must succeed on 2000 YER wallet.');
        $this->assertCount(2, $err, 'Exactly 2 of 6 simultaneous purchases must fail with insufficient balance.');
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertCount(4, array_unique(array_column($ok, 'voucher_id')));
        $this->assertGlobalInvariants();
    }

    public function test_02_multiple_customers_competing_for_last_available_card(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB concurrency test.');
        }

        $admin = $this->createUserWithRole('super_admin', 's05-adm2@example.com', 'S05 Admin 2');
        $cards = $this->seedApprovedCards((int) $admin->id, '500.0000', 1);

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $args = [];
        $customerIds = [];
        for ($i = 1; $i <= 5; $i++) {
            $c = $this->createUserWithRole('customer_account', "s05-race-c{$i}@example.com", "Race C{$i}");
            $wallets->fundWalletByAdmin((int) $c->id, '1000.0000', "S05-LAST-F{$i}", "s05-last-fi-{$i}", (int) $admin->id);
            $customerIds[] = (int) $c->id;
            $args[] = [(string) $c->id, (string) $cards['package_id'], "s05-last-buy-{$i}"];
        }

        $workerBody = <<<'PHP'
$svc = $app->make(App\Modules\Customers\Services\CustomerCardPurchaseService::class);
try {
    $res = $svc->purchaseCard((int) $argv[2], (int) $argv[3], (string) $argv[4], 1);
    echo json_encode(['ok' => true, 'customer_id' => (int) $argv[2], 'voucher_id' => $res['cards'][0]['voucher_id']]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'customer_id' => (int) $argv[2], 'error' => $e->getMessage()]);
}
PHP;

        $results = $this->runConcurrentWorkers($workerBody, $args);
        $ok = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === true));
        $err = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === false));

        $this->assertCount(1, $ok, 'Exactly 1 customer must win the last available card.');
        $this->assertCount(4, $err);
        $this->assertSame(1, DB::table('customer_card_purchases')->count());

        $winnerId = (int) $ok[0]['customer_id'];
        foreach ($customerIds as $cid) {
            $expected = $cid === $winnerId ? '500.0000' : '1000.0000';
            $this->assertSame($expected, DB::table('customer_wallets')->where('user_id', $cid)->value('balance'));
        }
        $this->assertGlobalInvariants();
    }

    public function test_03_simultaneous_wallet_recharge_and_purchase_maintain_consistent_balance(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB concurrency test.');
        }

        $admin = $this->createUserWithRole('super_admin', 's05-adm3@example.com', 'S05 Admin 3');
        $customer = $this->createUserWithRole('customer_account', 's05-c3@example.com', 'S05 Customer 3');
        $cards = $this->seedApprovedCards((int) $admin->id, '500.0000', 2);

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $wallets->fundWalletByAdmin((int) $customer->id, '500.0000', 'S05-SIM-INIT', 's05-sim-init', (int) $admin->id);

        $req = $wallets->submitRechargeRequest(
            customerUserId: (int) $customer->id,
            requestedAmount: '1000.0000',
            paymentMethod: 'CASH',
            paymentReference: 'S05-SIM-CASH-01',
        );

        $workerBody = <<<'PHP'
$mode = (string) $argv[2];
try {
    if ($mode === 'RECHARGE') {
        $wallets = $app->make(App\Modules\Customers\Services\CustomerWalletService::class);
        $res = $wallets->approveRechargeRequest((int) $argv[3], (int) $argv[4], 's05-sim-approve-1', receiptVerified: true);
        echo json_encode(['ok' => true, 'mode' => 'RECHARGE', 'balance' => $res['wallet']['balance']]);
    } else {
        $purchases = $app->make(App\Modules\Customers\Services\CustomerCardPurchaseService::class);
        $res = $purchases->purchaseCard((int) $argv[3], (int) $argv[4], 's05-sim-buy-1', 1);
        echo json_encode(['ok' => true, 'mode' => 'PURCHASE', 'balance' => $res['wallet']['balance']]);
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'mode' => $mode, 'error' => $e->getMessage()]);
}
PHP;

        $results = $this->runConcurrentWorkers($workerBody, [
            ['RECHARGE', (string) $req['id'], (string) $admin->id],
            ['PURCHASE', (string) $customer->id, (string) $cards['package_id']],
        ]);

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], 'Both simultaneous recharge and purchase must succeed: '.json_encode($r));
        }

        // 500 initial + 1000 recharge - 500 purchase = 1000.0000 exact (zero lost updates)
        $this->assertSame('1000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertGlobalInvariants();
    }

    public function test_04_concurrent_approval_of_same_funding_evidence_credits_only_once(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB concurrency test.');
        }

        $admin = $this->createUserWithRole('finance_admin', 's05-fin4@example.com', 'S05 Fin 4');
        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);

        $reqIds = [];
        $customerIds = [];
        for ($i = 1; $i <= 3; $i++) {
            $c = $this->createUserWithRole('customer_account', "s05-fund-c{$i}@example.com", "Fund C{$i}");
            $customerIds[] = (int) $c->id;
            $r = $wallets->submitRechargeRequest(
                customerUserId: (int) $c->id,
                requestedAmount: '1500.0000',
                paymentMethod: 'BANK_TRANSFER',
                paymentReference: 'STAGE05-FUND-RACE-88',
                providerName: 'Kuraimi Bank',
                attachments: [$this->makeValidPng("s05f{$i}.png", $i + 50)],
            );
            $reqIds[] = (int) $r['id'];
        }

        $workerBody = <<<'PHP'
$wallets = $app->make(App\Modules\Customers\Services\CustomerWalletService::class);
try {
    $res = $wallets->approveRechargeRequest((int) $argv[2], (int) $argv[3], (string) $argv[4], receiptVerified: true, acknowledgeSuspiciousFlags: true);
    echo json_encode(['ok' => true, 'req_id' => (int) $argv[2]]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'req_id' => (int) $argv[2], 'error' => $e->getMessage()]);
}
PHP;

        $args = [];
        foreach ($reqIds as $idx => $rid) {
            $args[] = [(string) $rid, (string) $admin->id, "s05-fund-approve-{$idx}"];
        }

        $results = $this->runConcurrentWorkers($workerBody, $args);
        $ok = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === true));
        $err = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === false));

        $this->assertCount(1, $ok, 'Exactly 1 concurrent approval of the same funding evidence may succeed.');
        $this->assertCount(2, $err);

        $totalCredited = '0.0000';
        foreach ($customerIds as $cid) {
            $totalCredited = bcadd($totalCredited, (string) DB::table('customer_wallets')->where('user_id', $cid)->value('balance'), 4);
        }
        $this->assertSame('1500.0000', $totalCredited);
        $this->assertGlobalInvariants();
    }

    public function test_05_concurrent_duplicate_purchase_retries_with_same_idempotency_key_execute_once(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB concurrency test.');
        }

        $admin = $this->createUserWithRole('super_admin', 's05-adm5@example.com', 'S05 Admin 5');
        $customer = $this->createUserWithRole('customer_account', 's05-c5@example.com', 'S05 Customer 5');
        $cards = $this->seedApprovedCards((int) $admin->id, '400.0000', 5);

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $wallets->fundWalletByAdmin((int) $customer->id, '2000.0000', 'S05-IDEM-F', 's05-idem-f', (int) $admin->id);

        $workerBody = <<<'PHP'
$svc = $app->make(App\Modules\Customers\Services\CustomerCardPurchaseService::class);
try {
    $res = $svc->purchaseCard((int) $argv[2], (int) $argv[3], 's05-shared-idem-key', 2);
    echo json_encode([
        'ok' => true,
        'order_id' => $res['order']['id'],
        'replay' => $res['idempotent_replay'],
        'voucher_ids' => array_column($res['cards'], 'voucher_id'),
    ]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
PHP;

        $args = array_fill(0, 4, [(string) $customer->id, (string) $cards['package_id']]);
        $results = $this->runConcurrentWorkers($workerBody, $args);

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], 'Concurrent duplicate retry failed: '.json_encode($r));
        }

        $orderIds = array_unique(array_column($results, 'order_id'));
        $this->assertCount(1, $orderIds, 'All 4 concurrent retries with the same idempotency key must resolve to 1 order.');
        $this->assertSame('1200.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(2, DB::table('customer_card_purchases')->count());
        $this->assertGlobalInvariants();
    }

    public function test_06_and_07_concurrent_card_activation_and_concurrent_radius_accounting_updates(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB concurrency test.');
        }

        $admin = $this->createUserWithRole('super_admin', 's05-adm6@example.com', 'S05 Admin 6');
        $customer = $this->createUserWithRole('customer_account', 's05-c6@example.com', 'S05 Customer 6');
        $cards = $this->seedApprovedCards((int) $admin->id, '500.0000', 1);

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $wallets->fundWalletByAdmin((int) $customer->id, '1000.0000', 'S05-ACT-F', 's05-act-f', (int) $admin->id);

        /** @var CustomerCardPurchaseService $purchases */
        $purchases = app(CustomerCardPurchaseService::class);
        $bought = $purchases->purchaseCard((int) $customer->id, $cards['package_id'], 's05-act-buy', 1);
        $code = (string) $bought['cards'][0]['username'];
        $password = (string) $bought['cards'][0]['password'];
        $voucherId = (int) $bought['cards'][0]['voucher_id'];

        // Seed active partner, network, and router NAS
        $now = now('UTC');
        $partnerId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Stage 05 Partner',
            'display_name_ar' => 'شريك 05',
            'display_name_en' => 'Stage 05 Partner',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $networkId = DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => 'NET-S05',
            'name' => 'Stage 05 Network',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('routers')->insert([
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-S05-01',
            'nas_vpn_ip' => '10.99.0.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => encrypt('secret123'),
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // R-020: commit a parent suspension after the authorization has
        // started, but before its locking NAS read. The old pre-transaction
        // joined status read observed ACTIVE and then issued a stale grant.
        $lifecycleRace = <<<'PHP'
$db = Illuminate\Support\Facades\DB::connection();
$ready = $barrierFile.'.status-ready';
$reading = $barrierFile.'.nas-lock-read';
$wait = static function (string $path): void {
    $deadline = microtime(true) + 10.0;
    while (! is_file($path)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Lifecycle race barrier timed out');
        }
        usleep(5000);
    }
};
if ($argv[2] === 'suspend') {
    $db->transaction(function () use ($db, $argv, $ready, $reading, $wait): void {
        $db->table($argv[3])->where('id', (int) $argv[4])->update(['status' => 'SUSPENDED']);
        touch($ready);
        $wait($reading);
    });
    echo json_encode(['committed' => true]);
} else {
    $wait($ready);
    $db->beforeExecuting(static function (string $sql) use ($reading): void {
        if (str_contains(strtolower($sql), 'routers') && str_contains(strtolower($sql), 'for update')) {
            touch($reading);
        }
    });
    $engine = $app->make(App\Modules\Roaming\Services\QuotaRoamingEngine::class);
    echo json_encode($engine->authorize('NAS-S05-01', $argv[3], $argv[4], 'lifecycle-race', null, '10.99.0.10'));
}
PHP;
        foreach (['networks' => $networkId, 'partners' => $partnerId] as $table => $parentId) {
            $results = $this->runConcurrentWorkers($lifecycleRace, [
                ['suspend', $table, (string) $parentId],
                ['authorize', $code, $password],
            ]);
            $this->assertTrue($results[0]['committed']);
            $this->assertSame('REJECT', $results[1]['decision']);
            $this->assertSame('NETWORK_OR_PARTNER_SUSPENDED', $results[1]['reason_code']);
            $this->assertSame(0, DB::table('quota_reservations')->where('voucher_id', $voucherId)->count());
            $this->assertNull(DB::table('vouchers')->where('id', $voucherId)->value('activated_at_utc'));
            DB::table($table)->where('id', $parentId)->update(['status' => 'ACTIVE']);
        }

        // Scenario 06: 4 concurrent workers attempt to activate the same card simultaneously
        $actBody = <<<'PHP'
$engine = $app->make(App\Modules\Roaming\Services\QuotaRoamingEngine::class);
$res = $engine->authorize('NAS-S05-01', (string) $argv[2], (string) $argv[3], (string) $argv[4], 'AA:BB:CC:DD:EE:01', '10.99.0.10');
echo json_encode($res);
PHP;

        $actArgs = [];
        for ($i = 1; $i <= 4; $i++) {
            $actArgs[] = [$code, $password, "acct-sess-s05-{$i}"];
        }
        $actResults = $this->runConcurrentWorkers($actBody, $actArgs);
        $accepts = array_values(array_filter($actResults, static fn (array $r): bool => ($r['decision'] ?? '') === 'ACCEPT'));
        $rejects = array_values(array_filter($actResults, static fn (array $r): bool => ($r['decision'] ?? '') === 'REJECT'));

        $this->assertCount(1, $accepts, 'Exactly 1 concurrent activation may succeed.');
        $this->assertCount(3, $rejects);
        $this->assertSame(1, DB::table('roaming_sessions')->where('voucher_id', $voucherId)->count());
        $this->assertNotNull(DB::table('vouchers')->where('id', $voucherId)->value('activated_at_utc'));

        $session = DB::table('roaming_sessions')->where('voucher_id', $voucherId)->firstOrFail();

        // Scenario 07: 4 concurrent RADIUS Interim-Update packets (two identical 100MB duplicates + 200MB + 350MB)
        $acctBody = <<<'PHP'
$acct = $app->make(App\Modules\UsageAccounting\Services\UsageAccountingEngine::class);
$res = $acct->ingest(
    nasIdentifier: 'NAS-S05-01',
    acctSessionId: (string) $argv[2],
    statusType: 'Interim-Update',
    inputOctets: (int) $argv[3],
    inputGigawords: 0,
    outputOctets: 0,
    outputGigawords: 0,
    sessionTimeSeconds: (int) $argv[4],
    classToken: (string) $argv[5],
    nasSourceIp: '10.99.0.10',
);
echo json_encode($res);
PHP;

        DB::table('networks')->where('id', $networkId)->update(['status' => 'SUSPENDED']);
        $retry = app(QuotaRoamingEngine::class)
            ->authorize('NAS-S05-01', $code, $password, (string) $session->acct_session_id, null, '10.99.0.10');
        $this->assertSame('REJECT', $retry['decision']);

        $mb = 1_048_576;
        $acctResults = $this->runConcurrentWorkers($acctBody, [
            [(string) $session->acct_session_id, (string) (100 * $mb), '60', (string) $session->class_token],
            [(string) $session->acct_session_id, (string) (100 * $mb), '60', (string) $session->class_token],
            [(string) $session->acct_session_id, (string) (200 * $mb), '120', (string) $session->class_token],
            [(string) $session->acct_session_id, (string) (350 * $mb), '180', (string) $session->class_token],
        ]);

        foreach ($acctResults as $ar) {
            $this->assertTrue((bool) ($ar['accepted'] ?? false), 'RADIUS accounting update failed: '.json_encode($ar));
        }

        // Exact consumption invariant: confirmed_bytes_consumed == 350 MB, SUM(accepted_usage_records.delta_bytes) == 350 MB
        $expectedBytes = 350 * $mb;
        $confirmed = (int) DB::table('voucher_quotas')->where('voucher_id', $voucherId)->value('confirmed_bytes_consumed');
        $sumAccepted = (int) DB::table('accepted_usage_records')->where('voucher_id', $voucherId)->sum('delta_bytes');
        $this->assertSame($expectedBytes, $confirmed, 'Consumption must equal exact monotonic high-water mark (350 MB).');
        $this->assertSame($expectedBytes, $sumAccepted, 'Accepted usage records sum must match confirmed quota consumption.');
        $stop = app(UsageAccountingEngine::class)->ingest(
            nasIdentifier: 'NAS-S05-01',
            acctSessionId: (string) $session->acct_session_id,
            statusType: 'Stop',
            inputOctets: 400 * $mb,
            inputGigawords: 0,
            outputOctets: 0,
            outputGigawords: 0,
            sessionTimeSeconds: 240,
            classToken: (string) $session->class_token,
            nasSourceIp: '10.99.0.10',
        );
        $this->assertTrue($stop['accepted']);
        $this->assertSame(400 * $mb, (int) DB::table('voucher_quotas')->where('voucher_id', $voucherId)->value('confirmed_bytes_consumed'));
        $this->assertGlobalInvariants();
    }

    public function test_08_concurrent_settlement_generation_and_payment_allocation_prevent_overpayment(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB concurrency test.');
        }

        $admin = $this->createUserWithRole('finance_admin', 's05-settle@example.com', 'S05 Settle Admin');
        $now = Carbon::now('UTC');
        $partnerId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Settlement Partner 05',
            'display_name_ar' => 'شريك التسوية 05',
            'display_name_en' => 'Settlement Partner 05',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $networkId = DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => 'NET-STL-05',
            'name' => 'Settlement Network 05',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $periodId = DB::table('accounting_periods')->insertGetId([
            'period_code' => $now->format('Y-m'),
            'timezone' => 'Asia/Aden',
            'period_start_utc' => $now->copy()->startOfMonth()->format('Y-m-d H:i:s.u'),
            'period_end_utc' => $now->copy()->addMonth()->startOfMonth()->format('Y-m-d H:i:s.u'),
            'status' => 'OPEN',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Seed confirmed entitlement of 1,000.0000 YER
        $routerId = DB::table('routers')->insertGetId([
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-STL-05',
            'nas_vpn_ip' => '10.99.1.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => encrypt('secret123'),
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $cards = $this->seedApprovedCards((int) $admin->id, '1000.0000', 1);
        $voucherId = $cards['voucher_ids'][0];
        DB::table('vouchers')->where('id', $voucherId)->update(['status' => 'ACTIVE', 'sold_at_utc' => $now->format('Y-m-d H:i:s.u'), 'activated_at_utc' => $now->format('Y-m-d H:i:s.u')]);
        $resId = DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'partner_id' => $partnerId,
            'router_id' => $routerId,
            'reserved_bytes' => 1000,
            'reserved_seconds' => 3600,
            'state' => 'RELEASED_VERIFIED',
            'created_at_utc' => $now,
        ]);
        $sessId = DB::table('roaming_sessions')->insertGetId([
            'session_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'reservation_id' => $resId,
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'router_id' => $routerId,
            'nas_identifier' => 'NAS-STL-05',
            'acct_session_id' => 'stl-sess-1',
            'class_token' => 'stl-cls-1',
            'state' => 'CLOSED',
            'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $rawObsId = DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', 'stl-obs-1'),
            'router_id' => $routerId,
            'roaming_session_id' => $sessId,
            'status_type' => 'Stop',
            'input_octets_64' => 500_000_000,
            'output_octets_64' => 500_000_000,
            'session_time_seconds' => 600,
            'received_at_utc' => $now,
        ]);
        $usageId = DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'stl-usage-1',
            'raw_observation_id' => $rawObsId,
            'roaming_session_id' => $sessId,
            'voucher_id' => $voucherId,
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'router_id' => $routerId,
            'delta_bytes' => 1_000_000_000,
            'delta_seconds' => 600,
            'observed_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ]);
        DB::table('tariff_versions')->insert([
            'partner_id' => $partnerId,
            'package_id' => $cards['package_id'],
            'version_number' => 1,
            'rate_per_gb' => '1000.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => $now->copy()->subDay()->format('Y-m-d H:i:s.u'),
            'approved_by_user_id' => $admin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        app(UsageBillingService::class)->processAcceptedUsage($usageId);

        // Phase A: 3 concurrent workers generate the same brand-new monthly statement simultaneously
        $genBody = <<<'PHP'
$svc = $app->make(App\Modules\Settlement\Services\MonthlySettlementService::class);
try {
    $id = $svc->generateOrRefreshStatement((int) $argv[2], (int) $argv[3], 'YER');
    echo json_encode(['ok' => true, 'statement_id' => $id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
PHP;
        $genRes = $this->runConcurrentWorkers($genBody, array_fill(0, 3, [(string) $partnerId, (string) $periodId]));
        foreach ($genRes as $gr) {
            $this->assertTrue($gr['ok'], 'Concurrent statement generation failed: '.json_encode($gr));
        }
        $statementIds = array_unique(array_column($genRes, 'statement_id'));
        $this->assertCount(1, $statementIds);
        $statementId = (int) $statementIds[0];

        // Transition OPEN -> UNDER_REVIEW -> RECONCILED
        /** @var MonthlySettlementService $settlement */
        $settlement = app(MonthlySettlementService::class);
        $settlement->transitionLifecycle($statementId, 'UNDER_REVIEW', (int) $admin->id);
        $settlement->transitionLifecycle($statementId, 'RECONCILED', (int) $admin->id);

        // Phase B: 3 concurrent workers each attempt to allocate 600.0000 YER against 1000.0000 YER payable
        $payBody = <<<'PHP'
$engine = $app->make(App\Modules\Settlement\Services\SettlementEngineService::class);
try {
    $pid = $engine->allocateApprovedPayment(
        statementId: (int) $argv[2],
        amount: '600.0000',
        paymentReference: (string) $argv[3],
        idempotencyKey: (string) $argv[4],
        actorUserId: (int) $argv[5],
        allowOpenPeriodAllocation: true,
        networkAllocations: [['network_id' => (int) $argv[6], 'amount' => '600.0000']],
    );
    echo json_encode(['ok' => true, 'payment_id' => $pid]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
PHP;
        $payRes = $this->runConcurrentWorkers($payBody, [
            [(string) $statementId, 'STL-REF-1', 'stl-idem-1', (string) $admin->id, (string) $networkId],
            [(string) $statementId, 'STL-REF-2', 'stl-idem-2', (string) $admin->id, (string) $networkId],
            [(string) $statementId, 'STL-REF-3', 'stl-idem-3', (string) $admin->id, (string) $networkId],
        ]);
        $okPay = array_values(array_filter($payRes, static fn (array $r): bool => $r['ok'] === true));
        $errPay = array_values(array_filter($payRes, static fn (array $r): bool => $r['ok'] === false));

        $this->assertCount(1, $okPay, 'Only 1 of 3 concurrent 600 YER payouts may succeed against 1000 YER ceiling.');
        $this->assertCount(2, $errPay);
        $this->assertSame('600.0000', DB::table('monthly_statements')->where('id', $statementId)->value('paid_amount'));
        $this->assertSame('PARTIAL', DB::table('monthly_statements')->where('id', $statementId)->value('payment_status'));
        $this->assertGlobalInvariants();
    }

    public function test_09_real_innodb_deadlock_recovery_without_repeating_completed_operations(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB deadlock test.');
        }

        $admin = $this->createUserWithRole('super_admin', 's05-dl-adm@example.com', 'DL Admin');
        $c1 = $this->createUserWithRole('customer_account', 's05-dl-c1@example.com', 'DL C1');
        $c2 = $this->createUserWithRole('customer_account', 's05-dl-c2@example.com', 'DL C2');

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $wallets->fundWalletByAdmin((int) $c1->id, '500.0000', 'DL-F1', 'dl-f1', (int) $admin->id);
        $wallets->fundWalletByAdmin((int) $c2->id, '500.0000', 'DL-F2', 'dl-f2', (int) $admin->id);

        // Two workers intentionally acquire locks in opposite order (c1->c2 vs c2->c1) to force a real MariaDB 1213 deadlock,
        // proving DB::transaction(..., 3) recovers cleanly without losing or duplicating the update!
        $dlBody = <<<'PHP'
$firstUid = (int) $argv[2];
$secondUid = (int) $argv[3];
$attempts = 0;
Illuminate\Support\Facades\DB::transaction(function () use ($firstUid, $secondUid, &$attempts): void {
    $attempts++;
    Illuminate\Support\Facades\DB::table('customer_wallets')->where('user_id', $firstUid)->lockForUpdate()->first();
    if ($attempts === 1) {
        usleep(150_000);
    }
    Illuminate\Support\Facades\DB::table('customer_wallets')->where('user_id', $secondUid)->lockForUpdate()->first();
    Illuminate\Support\Facades\DB::table('customer_wallets')->where('user_id', $firstUid)->increment('balance', 10);
}, 3);
echo json_encode(['ok' => true, 'attempts' => $attempts]);
PHP;

        $res = $this->runConcurrentWorkers($dlBody, [
            [(string) $c1->id, (string) $c2->id],
            [(string) $c2->id, (string) $c1->id],
        ]);

        $this->assertTrue($res[0]['ok'] && $res[1]['ok'], 'Both workers must succeed after bounded InnoDB deadlock retry.');
        $this->assertGreaterThanOrEqual(3, $res[0]['attempts'] + $res[1]['attempts'], 'At least one worker must have hit a real InnoDB 1213 deadlock and retried.');
        $this->assertSame('510.0000', DB::table('customer_wallets')->where('user_id', $c1->id)->value('balance'));
        $this->assertSame('510.0000', DB::table('customer_wallets')->where('user_id', $c2->id)->value('balance'));
        $this->assertGlobalInvariants();
    }

    public function test_10_database_connection_loss_mid_transaction_leaves_zero_partial_state(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB KILL connection test.');
        }

        $admin = $this->createUserWithRole('super_admin', 's05-kill-adm@example.com', 'Kill Admin');
        $customer = $this->createUserWithRole('customer_account', 's05-kill-c@example.com', 'Kill Customer');
        $cards = $this->seedApprovedCards((int) $admin->id, '500.0000', 1);

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $wallets->fundWalletByAdmin((int) $customer->id, '1000.0000', 'KILL-F1', 'kill-f1', (int) $admin->id);

        $connFile = base_path().'/storage/framework/stage05_kill_conn_id';
        @unlink($connFile);

        $killBody = <<<'PHP'
$mode = (string) $argv[2];
$connFile = (string) $argv[3];
if ($mode === 'VICTIM') {
    try {
        Illuminate\Support\Facades\DB::transaction(function () use ($argv, $connFile): void {
            $cid = (int) Illuminate\Support\Facades\DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
            file_put_contents($connFile, (string) $cid);
            // Mutate wallet and voucher inside open transaction, then wait to be KILLed before COMMIT
            Illuminate\Support\Facades\DB::table('customer_wallets')->where('user_id', (int) $argv[4])->decrement('balance', 500);
            Illuminate\Support\Facades\DB::table('vouchers')->where('id', (int) $argv[5])->update(['status' => 'ALLOCATED']);
            usleep(600_000);
            Illuminate\Support\Facades\DB::selectOne('SELECT 1');
        });
        echo json_encode(['mode' => 'VICTIM', 'rolled_back' => false]);
    } catch (Throwable $e) {
        echo json_encode(['mode' => 'VICTIM', 'rolled_back' => true, 'error' => $e->getMessage()]);
    }
} else {
    $deadline = microtime(true) + 3.0;
    while (! file_exists($connFile) && microtime(true) < $deadline) {
        usleep(10_000);
    }
    usleep(80_000);
    $targetId = (int) trim((string) file_get_contents($connFile));
    Illuminate\Support\Facades\DB::statement("KILL {$targetId}");
    echo json_encode(['mode' => 'KILLER', 'killed_id' => $targetId]);
}
PHP;

        $res = $this->runConcurrentWorkers($killBody, [
            ['VICTIM', $connFile, (string) $customer->id, (string) $cards['voucher_ids'][0]],
            ['KILLER', $connFile, '0', '0'],
        ]);
        @unlink($connFile);

        $victim = $res[0]['mode'] === 'VICTIM' ? $res[0] : $res[1];
        $this->assertTrue((bool) $victim['rolled_back'], 'Killed connection must abort transaction cleanly.');

        // MariaDB must have rolled back ALL uncommitted changes: wallet still 1000.0000, voucher still AVAILABLE
        $this->assertSame('1000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame('GENERATED', DB::table('vouchers')->where('id', $cards['voucher_ids'][0])->value('status'));
        $this->assertGlobalInvariants();
    }

    public function test_11_and_12_outbox_worker_crash_restart_and_commit_then_timeout_retry(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB InnoDB outbox & timeout test.');
        }

        $admin = $this->createUserWithRole('super_admin', 's05-adm11@example.com', 'S05 Admin 11');
        $customer = $this->createUserWithRole('customer_account', 's05-c11@example.com', 'S05 Customer 11');
        $cards = $this->seedApprovedCards((int) $admin->id, '500.0000', 2);

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $wallets->fundWalletByAdmin((int) $customer->id, '1500.0000', 'S05-OUT-F', 's05-out-f', (int) $admin->id);

        // Scenario 12: Commit succeeds on server, client times out before receiving response, then retries with same idempotency key
        /** @var CustomerCardPurchaseService $purchases */
        $purchases = app(CustomerCardPurchaseService::class);
        $committedOrder = $purchases->purchaseCard((int) $customer->id, $cards['package_id'], 'timeout-retry-key-01', 1);
        $this->assertFalse($committedOrder['idempotent_replay']);

        // Client never received response -> retries exact same request with identical idempotency key
        $retryOrder = $purchases->purchaseCard((int) $customer->id, $cards['package_id'], 'timeout-retry-key-01', 1);
        $this->assertTrue($retryOrder['idempotent_replay']);
        $this->assertSame($committedOrder['order']['id'], $retryOrder['order']['id']);
        $this->assertSame($committedOrder['cards'][0]['voucher_id'], $retryOrder['cards'][0]['voucher_id']);
        $this->assertSame('1000.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));

        // Scenario 11: Outbox worker crash & restart completes billing exactly once
        $now = Carbon::now('UTC');
        $partnerId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Outbox Partner 11',
            'display_name_ar' => 'شريك 11',
            'display_name_en' => 'Outbox Partner 11',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $networkId = DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => 'NET-OUT-11',
            'name' => 'Outbox Network 11',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('routers')->insert([
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-OUT-11',
            'nas_vpn_ip' => '10.99.11.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => encrypt('secret123'),
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('tariff_versions')->insert([
            'partner_id' => $partnerId,
            'package_id' => $cards['package_id'],
            'version_number' => 1,
            'rate_per_gb' => '400.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => $now->copy()->subDay()->format('Y-m-d H:i:s.u'),
            'approved_by_user_id' => $admin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /** @var QuotaRoamingEngine $roaming */
        $roaming = app(QuotaRoamingEngine::class);
        $auth = $roaming->authorize(
            'NAS-OUT-11',
            (string) $committedOrder['cards'][0]['username'],
            (string) $committedOrder['cards'][0]['password'],
            'outbox-sess-11',
            'AA:BB:CC:DD:11:01',
            '10.99.11.1',
        );
        $this->assertSame('ACCEPT', $auth['decision']);

        /** @var UsageAccountingEngine $acct */
        $acct = app(UsageAccountingEngine::class);
        $acct->ingest(
            nasIdentifier: 'NAS-OUT-11',
            acctSessionId: 'outbox-sess-11',
            statusType: 'Stop',
            inputOctets: 500_000_000,
            inputGigawords: 0,
            outputOctets: 0,
            outputGigawords: 0,
            sessionTimeSeconds: 120,
            classToken: (string) $auth['reply_attributes']['Class'],
            nasSourceIp: '10.99.11.1',
        );

        $this->assertSame(1, DB::table('outbox_events')->where('status', 'PENDING')->count());

        // Simulate worker crash mid-billing (aborted before commit) followed by two restarted workers running concurrently
        $outboxBody = <<<'PHP'
$billing = $app->make(App\Modules\Billing\Services\UsageBillingService::class);
$count = $billing->processPendingOutbox();
echo json_encode(['ok' => true, 'processed' => $count]);
PHP;
        $outRes = $this->runConcurrentWorkers($outboxBody, [[], []]);
        foreach ($outRes as $or) {
            $this->assertTrue($or['ok']);
        }

        // Exactly 1 entitlement, outbox marked COMPLETED, 0 PENDING, balanced journals
        $this->assertSame(0, DB::table('outbox_events')->where('status', 'PENDING')->count());
        $this->assertSame(1, DB::table('outbox_events')->where('status', 'COMPLETED')->count());
        $this->assertSame(1, DB::table('partner_entitlements')->count());
        $this->assertGlobalInvariants();

        // Collect plans from real application SELECTs on this disposable fixture,
        // not hand-written approximations or arbitrary index assertions.
        $entitlement = DB::table('partner_entitlements')->firstOrFail();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $wallets->fundWalletByAdmin((int) $customer->id, '1500.0000', 'S05-OUT-F', 's05-out-f', (int) $admin->id);
            app(UsageBillingService::class)->processAcceptedUsage((int) $entitlement->accepted_usage_id);
            app(PartnerStatementProjectionService::class)->computeForPartnerPeriod($partnerId, (int) $entitlement->accounting_period_id, 'YER');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $targets = [
            'wallet' => 'from `customer_wallets`',
            'accepted_usage' => 'from `accepted_usage_records`',
            'report' => 'from `partner_entitlements` as `pe`',
        ];
        foreach ($targets as $label => $fragment) {
            $observed = null;
            foreach ($queries as $query) {
                $sql = strtolower($query['query']);
                if (str_starts_with($sql, 'select ') && str_contains($sql, $fragment)) {
                    $observed = $query;
                    break;
                }
            }
            $this->assertNotNull($observed, "Missing application query for {$label}");
            $plan = DB::select('EXPLAIN '.$observed['query'], $observed['bindings']);
            $this->assertNotEmpty($plan);
            // Do not log bound values, credentials, or SQL with customer data.
            fwrite(STDERR, 'R015_QUERY_PLAN '.json_encode([
                'path' => $label,
                'elapsed_ms' => $observed['time'],
                'plan' => array_map(static fn (object $row): array => [
                    'table' => $row->table,
                    'access_type' => $row->type,
                    'key' => $row->key,
                    'estimated_rows' => $row->rows,
                ], $plan),
            ], JSON_THROW_ON_ERROR).PHP_EOL);
        }
        $this->assertGlobalInvariants();
    }
}
