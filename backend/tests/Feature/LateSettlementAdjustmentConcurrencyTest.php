<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\LedgerQueryService;
use App\Modules\Settlement\Services\MonthlySettlementService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

#[Group('serial')]
final class LateSettlementAdjustmentConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        $this->truncateDatabaseTables();

        parent::tearDown();
    }

    /** @return array<string, array{bool}> */
    public static function origins(): array
    {
        return ['matching origin' => [false], 'different origin' => [true]];
    }

    #[DataProvider('origins')]
    public function test_concurrent_adjustment_key_posts_only_one_journal_and_audit(bool $differentOrigin): void
    {
        $actor = User::create([
            'name' => 'Settlement concurrency',
            'email' => 'settlement-race@example.test',
            'password' => Hash::make('SettlementRace!123'),
            'status' => 'ACTIVE',
        ]);
        $partnerId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Settlement Race Partner',
            'display_name_ar' => 'Settlement Race Partner',
            'display_name_en' => 'Settlement Race Partner',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $periods = app(AccountingPeriodService::class);
        $originPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-10-15', 'UTC'));
        $targetPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-11-15', 'UTC'));
        $settlement = app(MonthlySettlementService::class);
        $statementId = $settlement->generateOrRefreshStatement($partnerId, (int) $originPeriod->id, 'YER');
        $settlement->transitionLifecycle($statementId, 'UNDER_REVIEW', (int) $actor->id);
        $settlement->transitionLifecycle($statementId, 'RECONCILED', (int) $actor->id);
        $settlement->transitionLifecycle($statementId, 'ARCHIVED', (int) $actor->id);
        $archive = DB::table('statement_archives')->where('monthly_statement_id', $statementId)->value('snapshot_sha256');

        $workerStatementId = $statementId;
        if ($differentOrigin) {
            $otherPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-09-15', 'UTC'));
            $workerStatementId = $settlement->generateOrRefreshStatement($partnerId, (int) $otherPeriod->id, 'YER');
            $settlement->transitionLifecycle($workerStatementId, 'UNDER_REVIEW', (int) $actor->id);
            $settlement->transitionLifecycle($workerStatementId, 'RECONCILED', (int) $actor->id);
            $settlement->transitionLifecycle($workerStatementId, 'ARCHIVED', (int) $actor->id);
        }
        $workerArchive = DB::table('statement_archives')->where('monthly_statement_id', $workerStatementId)->value('snapshot_sha256');

        $worker = null;
        DB::beginTransaction();
        try {
            $first = $settlement->postLateAdjustment($statementId, (int) $targetPeriod->id, '25.5000', 'LATE_USAGE', (int) $actor->id, 'concurrent-adjustment');
            $code = <<<'WORKER'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo 'connection_id=' . Illuminate\Support\Facades\DB::selectOne('SELECT CONNECTION_ID() AS id')->id . "\n";
flush();
try {
    $id = app(App\Modules\Settlement\Services\MonthlySettlementService::class)->postLateAdjustment(
        (int) $argv[2], (int) $argv[3], '25.50', 'LATE_USAGE', (int) $argv[4], 'concurrent-adjustment'
    );
    echo 'adjustment_id=' . $id . "\n";
} catch (DomainException $e) {
    echo 'domain_error=' . $e->getMessage() . "\n";
}
WORKER;
            $worker = new Process([PHP_BINARY, '-r', $code, base_path(), (string) $workerStatementId, (string) $targetPeriod->id, (string) $actor->id], base_path(), [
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
            $waiting = false;
            $lockTable = $differentOrigin ? 'statement_adjustments' : 'monthly_statements';
            $deadline = microtime(true) + 10;
            do {
                if (preg_match('/connection_id=(\d+)/', $worker->getOutput(), $matches) === 1) {
                    foreach (DB::select('SHOW FULL PROCESSLIST') as $process) {
                        $query = strtolower((string) $process->Info);
                        if ((int) $process->Id === (int) $matches[1] && str_contains($query, 'from `'.$lockTable.'`') && str_contains($query, 'for update')) {
                            $waiting = true;
                            break 2;
                        }
                    }
                }
                usleep(20_000);
            } while ($worker->isRunning() && microtime(true) < $deadline);
            $this->assertTrue($waiting, 'Second connection did not reach the expected row lock: '.$worker->getOutput().' '.$worker->getErrorOutput());
            DB::commit();
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            if ($differentOrigin) {
                $this->assertStringContainsString('domain_error=ADJUSTMENT_IDEMPOTENCY_CONFLICT:', $worker->getOutput());
            } else {
                $this->assertStringContainsString('adjustment_id='.$first."\n", $worker->getOutput());
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($worker !== null && $worker->isRunning()) {
                $worker->stop();
            }
        }

        $this->assertSame(1, DB::table('statement_adjustments')->where('idempotency_key', 'concurrent-adjustment')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('event_type', 'PRIOR_PERIOD_STATEMENT_ADJUSTMENT')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'settlement.late_adjustment_posted')->count());
        $this->assertSame($archive, DB::table('statement_archives')->where('monthly_statement_id', $statementId)->value('snapshot_sha256'));
        $this->assertSame($workerArchive, DB::table('statement_archives')->where('monthly_statement_id', $workerStatementId)->value('snapshot_sha256'));
        $this->assertTrue(app(LedgerQueryService::class)->trialBalance(null, 'YER')['is_balanced']);
    }
}
