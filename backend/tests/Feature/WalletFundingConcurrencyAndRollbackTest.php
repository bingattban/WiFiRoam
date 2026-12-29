<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Customers\Services\CustomerWalletService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
final class WalletFundingConcurrencyAndRollbackTest extends TestCase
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
            DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_wallet_credit');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_journal_post');
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ([
                'wallet_funding_duplicate_flags',
                'wallet_funding_evidence_registry',
                'customer_wallet_recharge_state_history',
                'customer_wallet_recharge_evidences',
                'customer_wallet_recharge_requests',
                'customer_wallet_transactions',
                'customer_wallets',
                'journal_lines',
                'journal_entries',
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

    private function makeValidPng(string $filename = 'receipt.png', int $variant = 1): UploadedFile
    {
        $basePng = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            true
        );
        // Insert a valid PNG tEXt chunk before IEND so each variant has a distinct SHA-256 checksum
        $iend = substr($basePng, -12);
        $body = substr($basePng, 0, -12);
        $textData = "Receipt\0variant-{$variant}";
        $chunk = pack('N', strlen($textData)).'tEXt'.$textData.pack('N', crc32('tEXt'.$textData));
        $bytes = $body.$chunk.$iend;

        return UploadedFile::fake()->createWithContent($filename, $bytes);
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

    public function test_audit_schema_delta_preserves_existing_funding_and_replays_safely(): void
    {
        $this->assertSame('mariadb', config('database.default'));
        $customer = $this->createUserWithRole('customer_account', 'upgrade-customer@example.com', 'Upgrade Customer');
        $admin = $this->createUserWithRole('finance_admin', 'upgrade-finance@example.com', 'Upgrade Finance');
        $wallets = app(CustomerWalletService::class);
        $request = $wallets->submitRechargeRequest((int) $customer->id, '125.0000', 'CASH', 'UPGRADE-LEGACY-RECEIPT');
        $id = (int) $request['id'];
        $approval = $wallets->approveRechargeRequest($id, (int) $admin->id, 'upgrade-old-approval', receiptVerified: true);

        // Model the previous audit schema's legacy approval, which has no
        // payload fingerprint. All changes here are on disposable test data.
        DB::table('customer_wallet_recharge_requests')->where('id', $id)->update(['approval_payload_hash' => null]);
        $legacy = DB::table('customer_wallet_recharge_requests')->where('id', $id)->firstOrFail();
        $wallet = DB::table('customer_wallets')->where('user_id', $customer->id)->firstOrFail();
        $registry = DB::table('wallet_funding_evidence_registry')->where('recharge_request_id', $id)->firstOrFail();
        $journal = DB::table('journal_entries')->where('id', $approval['transaction']['journal_entry_id'])->firstOrFail();
        $journalLines = DB::table('journal_lines')->where('journal_entry_id', $journal->id)->orderBy('id')->get()->all();

        // Reverse the additive migration delta only on disposable fixtures.
        // The late-usage link is empty here; no historical link is removed.
        // Reverse only absent/null data
        // in the fixture, then apply the real migration implementations.
        $evidenceMigration = require database_path('migrations/2026_12_28_000001_add_evidence_reference_to_customer_account_modification_requests.php');
        $fingerprintMigration = require database_path('migrations/2026_12_29_000001_add_recharge_approval_payload_hash.php');
        $lateLinkMigration = require database_path('migrations/2026_12_29_000002_link_late_usage_adjustments_to_entitlements.php');
        try {
            $lateLinkMigration->down();
            $fingerprintMigration->down();
            $evidenceMigration->down();
            $this->assertFalse(Schema::hasColumn('customer_wallet_recharge_requests', 'approval_payload_hash'));
            $this->assertFalse(Schema::hasColumn('customer_account_modification_requests', 'evidence_reference'));
            $evidenceMigration->up();
            $fingerprintMigration->up();
            $lateLinkMigration->up();
        } finally {
            if (! Schema::hasColumn('customer_account_modification_requests', 'evidence_reference')) {
                $evidenceMigration->up();
            }
            if (! Schema::hasColumn('customer_wallet_recharge_requests', 'approval_payload_hash')) {
                $fingerprintMigration->up();
            }
            if (! Schema::hasColumn('statement_adjustments', 'linked_entitlement_id')) {
                $lateLinkMigration->up();
            }
        }

        $this->assertEquals($legacy, DB::table('customer_wallet_recharge_requests')->where('id', $id)->firstOrFail());
        $this->assertEquals($wallet, DB::table('customer_wallets')->where('id', $wallet->id)->firstOrFail());
        $this->assertEquals($registry, DB::table('wallet_funding_evidence_registry')->where('id', $registry->id)->firstOrFail());
        $this->assertEquals($journal, DB::table('journal_entries')->where('id', $journal->id)->firstOrFail());
        $this->assertEquals($journalLines, DB::table('journal_lines')->where('journal_entry_id', $journal->id)->orderBy('id')->get()->all());
        try {
            $wallets->approveRechargeRequest($id, (int) $admin->id, 'upgrade-old-approval', receiptVerified: true);
            $this->fail('Legacy approval without proof must not replay as verified.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('RECHARGE_REQUEST_ALREADY_APPROVED', $e->getMessage());
        }
        $this->assertSame('125.0000', DB::table('customer_wallets')->where('id', $wallet->id)->value('balance'));
        $this->assertDatabaseCount('wallet_funding_evidence_registry', 1);
        $this->assertDatabaseCount('customer_wallet_transactions', 1);
    }

    public function test_concurrent_approval_of_separate_requests_using_same_funding_evidence_credits_only_once(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Concurrent InnoDB locking test requires MariaDB/MySQL.');
        }

        $customerA = $this->createUserWithRole('customer_account', 'conc-fund-a@example.com', 'Conc Fund A');
        $customerB = $this->createUserWithRole('customer_account', 'conc-fund-b@example.com', 'Conc Fund B');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'conc-fund-fin@example.com', 'Conc Finance');

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);

        // Two separate customers submit the exact same external transfer before either is approved
        $reqA = $wallets->submitRechargeRequest(
            customerUserId: (int) $customerA->id,
            requestedAmount: '2000.0000',
            paymentMethod: 'BANK_TRANSFER',
            paymentReference: 'CONC-WIRE-9991',
            providerName: 'Kuraimi Bank',
            attachments: [$this->makeValidPng('ca.png', 1)],
        );

        $reqB = $wallets->submitRechargeRequest(
            customerUserId: (int) $customerB->id,
            requestedAmount: '2000.0000',
            paymentMethod: 'BANK_TRANSFER',
            paymentReference: 'CONC WIRE 9991',
            providerName: 'Al Kuraimi',
            attachments: [$this->makeValidPng('cb.png', 2)],
        );

        $reqAId = (int) $reqA['id'];
        $reqBId = (int) $reqB['id'];
        $adminId = (int) $financeAdmin->id;

        // Launch two concurrent PHP worker processes attempting to approve Request A and Request B simultaneously
        $workerScript = <<<'PHP'
<?php
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$reqId = (int) $argv[1];
$adminId = (int) $argv[2];
$idemKey = (string) $argv[3];
$barrierFile = (string) $argv[4];

// Synchronize start
$deadline = microtime(true) + 3.0;
while (! file_exists($barrierFile) && microtime(true) < $deadline) {
    usleep(5000);
}

$wallets = $app->make(App\Modules\Customers\Services\CustomerWalletService::class);
try {
    $res = $wallets->approveRechargeRequest(
        rechargeRequestId: $reqId,
        actorUserId: $adminId,
        idempotencyKey: $idemKey,
        receiptVerified: true,
        acknowledgeSuspiciousFlags: true,
    );
    echo json_encode(['status' => 'OK', 'request_id' => $reqId, 'registry_id' => $res['funding_registry_id']]);
} catch (Throwable $e) {
    echo json_encode(['status' => 'ERR', 'request_id' => $reqId, 'message' => $e->getMessage()]);
}
PHP;

        $basePath = base_path();
        $scriptPath = $basePath.'/storage/framework/testing_conc_fund_worker.php';
        $barrierPath = $basePath.'/storage/framework/testing_conc_fund_barrier';
        @unlink($barrierPath);
        file_put_contents($scriptPath, $workerScript);

        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => config('database.default'),
            'DB_HOST' => (string) config('database.connections.'.config('database.default').'.host'),
            'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => (string) config('database.connections.'.config('database.default').'.database'),
            'DB_USERNAME' => (string) config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => (string) config('database.connections.'.config('database.default').'.password'),
        ]);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $p1 = proc_open([PHP_BINARY, $scriptPath, (string) $reqAId, (string) $adminId, 'conc-approve-A', $barrierPath], $descriptors, $pipes1, $basePath, $env);
        $p2 = proc_open([PHP_BINARY, $scriptPath, (string) $reqBId, (string) $adminId, 'conc-approve-B', $barrierPath], $descriptors, $pipes2, $basePath, $env);

        $this->assertIsResource($p1);
        $this->assertIsResource($p2);

        usleep(120_000);
        file_put_contents($barrierPath, 'GO');

        $out1 = stream_get_contents($pipes1[1]);
        $out2 = stream_get_contents($pipes2[1]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        proc_close($p1);
        proc_close($p2);
        @unlink($scriptPath);
        @unlink($barrierPath);

        $r1 = json_decode((string) $out1, true);
        $r2 = json_decode((string) $out2, true);

        $this->assertIsArray($r1, 'Worker 1 output: '.$out1);
        $this->assertIsArray($r2, 'Worker 2 output: '.$out2);

        $statuses = [$r1['status'], $r2['status']];
        sort($statuses);
        $this->assertSame(['ERR', 'OK'], $statuses, 'Exactly one concurrent approval must succeed and the other must fail.');

        $loser = $r1['status'] === 'ERR' ? $r1 : $r2;
        $this->assertStringContainsString('DUPLICATE_FUNDING_EVENT', (string) $loser['message']);

        // Strictly ONE registry row, ONE wallet transaction, ONE approved request, and total credited across both wallets == 2000.0000
        $this->assertSame(1, DB::table('wallet_funding_evidence_registry')->where('status', 'CONSUMED')->count());
        $this->assertSame(1, DB::table('customer_wallet_recharge_requests')->where('status', 'APPROVED')->count());
        $this->assertSame(1, DB::table('customer_wallet_transactions')->where('transaction_type', 'RECHARGE_APPROVAL')->count());

        $balA = (string) DB::table('customer_wallets')->where('user_id', $customerA->id)->value('balance');
        $balB = (string) DB::table('customer_wallets')->where('user_id', $customerB->id)->value('balance');
        $this->assertSame('2000.0000', bcadd($balA, $balB, 4));
        $this->assertGreaterThanOrEqual(1, DB::table('wallet_funding_duplicate_flags')->where('flag_type', 'CONCURRENT_APPROVAL_COLLISION')->count());
    }

    public function test_failure_during_wallet_credit_rolls_back_registry_and_journal_atomically(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB trigger rollback test requires MariaDB/MySQL.');
        }

        Storage::fake('recharge_evidence');
        $customer = $this->createUserWithRole('customer_account', 'rb-wallet@example.com', 'RB Wallet');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'rb-fin1@example.com', 'RB Finance 1');

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $req = $wallets->submitRechargeRequest(
            customerUserId: (int) $customer->id,
            requestedAmount: '1200.0000',
            paymentMethod: 'BANK_TRANSFER',
            paymentReference: 'RB-WALLET-001',
            providerName: 'CAC Bank',
            attachments: [$this->makeValidPng('rb1.png', 5)],
        );
        $reqId = (int) $req['id'];

        $journalCountBefore = DB::table('journal_entries')->count();

        // Inject DB-level failure during customer_wallets UPDATE (after registry reservation and journal insert)
        DB::unprepared(<<<'SQL'
CREATE TRIGGER trg_test_fail_wallet_credit
BEFORE UPDATE ON customer_wallets
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SIMULATED_WALLET_CREDIT_FAILURE';
END
SQL);

        try {
            $wallets->approveRechargeRequest($reqId, (int) $financeAdmin->id, 'rb-wallet-key-1', receiptVerified: true);
            $this->fail('Expected simulated wallet credit failure.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('SIMULATED_WALLET_CREDIT_FAILURE', $e->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_wallet_credit');
        }

        // Everything must be rolled back atomically: registry, journal, wallet, transactions, request status
        $this->assertSame(0, DB::table('wallet_funding_evidence_registry')->count());
        $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('customer_wallet_transactions')->count());
        $this->assertSame('PENDING', DB::table('customer_wallet_recharge_requests')->where('id', $reqId)->value('status'));

        // Subsequent retry after fault clears MUST succeed cleanly (registry was not orphaned)
        $ok = $wallets->approveRechargeRequest($reqId, (int) $financeAdmin->id, 'rb-wallet-key-1', receiptVerified: true);
        $this->assertSame('1200.0000', $ok['wallet']['balance']);
        $this->assertSame(1, DB::table('wallet_funding_evidence_registry')->where('status', 'CONSUMED')->count());
    }

    public function test_failure_during_journal_posting_rolls_back_registry_and_leaves_wallet_unchanged(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('MariaDB trigger rollback test requires MariaDB/MySQL.');
        }

        Storage::fake('recharge_evidence');
        $customer = $this->createUserWithRole('customer_account', 'rb-je@example.com', 'RB Journal');
        $financeAdmin = $this->createUserWithRole('finance_admin', 'rb-fin2@example.com', 'RB Finance 2');

        /** @var CustomerWalletService $wallets */
        $wallets = app(CustomerWalletService::class);
        $req = $wallets->submitRechargeRequest(
            customerUserId: (int) $customer->id,
            requestedAmount: '1800.0000',
            paymentMethod: 'REMITTANCE',
            paymentReference: 'RB-JOURNAL-002',
            providerName: 'Al Amqi',
            attachments: [$this->makeValidPng('rb2.png', 6)],
        );
        $reqId = (int) $req['id'];

        $journalCountBefore = DB::table('journal_entries')->count();

        // Inject DB-level failure during journal_entries INSERT (after registry reservation)
        DB::unprepared(<<<'SQL'
CREATE TRIGGER trg_test_fail_journal_post
BEFORE INSERT ON journal_entries
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SIMULATED_JOURNAL_POST_FAILURE';
END
SQL);

        try {
            $wallets->approveRechargeRequest($reqId, (int) $financeAdmin->id, 'rb-je-key-1', receiptVerified: true);
            $this->fail('Expected simulated journal posting failure.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('SIMULATED_JOURNAL_POST_FAILURE', $e->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_journal_post');
        }

        // Everything must be rolled back atomically
        $this->assertSame(0, DB::table('wallet_funding_evidence_registry')->count());
        $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());
        $this->assertSame('0.0000', DB::table('customer_wallets')->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, DB::table('customer_wallet_transactions')->count());
        $this->assertSame('PENDING', DB::table('customer_wallet_recharge_requests')->where('id', $reqId)->value('status'));

        // Retry after fault clears succeeds cleanly
        $ok = $wallets->approveRechargeRequest($reqId, (int) $financeAdmin->id, 'rb-je-key-1', receiptVerified: true);
        $this->assertSame('1800.0000', $ok['wallet']['balance']);
        $this->assertSame(1, DB::table('wallet_funding_evidence_registry')->where('status', 'CONSUMED')->count());
    }
}
