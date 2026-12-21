<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Operations\Services\RecoveryReconciliationService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherBatchFundingService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticRoamingFixtures;

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

// Never migrate or reconcile a database outside the disposable CI test.
$mode = $argv[1] ?? '';
$database = getenv('DB_DATABASE') ?: '';
$fixturePath = getenv('WR_RESTORE_FIXTURE_PATH') ?: '';
$prefix = in_array($mode, ['prepare', 'advance', 'source-check'], true) ? 'src' : 'dst';
check(getenv('GITHUB_ACTIONS') === 'true' && getenv('WR_RUN_DISPOSABLE_RESTORE_TEST') === 'true'
    && getenv('APP_ENV') === 'testing' && getenv('DB_HOST') === '127.0.0.1'
    && getenv('DB_PORT') === '3307' && preg_match('/^wr_restore_'.$prefix.'_[a-f0-9]{12}$/D', $database) === 1
    && in_array($mode, ['prepare', 'advance', 'source-check', 'verify', 'held'], true)
    && $fixturePath !== '', 'Refusing non-disposable application restore test.');

$backend = dirname(__DIR__, 2).'/backend';
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
check($app->environment('testing') && config('database.default') === 'mariadb'
    && config('database.connections.mariadb.host') === '127.0.0.1'
    && (string) config('database.connections.mariadb.port') === '3307'
    && DB::selectOne('SELECT DATABASE() AS db')->db === $database, 'Unexpected database connection.');

function financialFingerprint(): string
{
    $snapshot = [];
    foreach (['journal_entries', 'journal_lines', 'voucher_batch_funding_approvals', 'partner_entitlements', 'sales_orders', 'tariff_versions'] as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()->all();
    }

    return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
}

function account(array $fixture, int $input, int $output, int $seconds, int $delta): void
{
    $result = app(UsageAccountingEngine::class)->ingest(
        nasIdentifier: 'nas-restore-ci', acctSessionId: 'restore-ci-session',
        statusType: 'Interim-Update', inputOctets: $input, inputGigawords: 0,
        outputOctets: $output, outputGigawords: 0, sessionTimeSeconds: $seconds,
        classToken: $fixture['class'], nasSourceIp: '10.240.0.1',
    );
    check($result['accepted'] && $result['delta_bytes'] === $delta, 'Accounting did not confirm the expected usage.');
    check(app(UsageBillingService::class)->processPendingOutbox() === 1, 'Confirmed usage was not billed.');
}

function quota(array $fixture): object
{
    return DB::table('voucher_quotas')->where('voucher_id', $fixture['id'])->firstOrFail();
}

function checkUsage(array $fixture, int $bytes, string $amount): void
{
    check((int) quota($fixture)->confirmed_bytes_consumed === $bytes, 'Confirmed bytes differ.');
    $gross = DB::table('partner_entitlements')->where('voucher_id', $fixture['id'])->sum('gross_amount');
    check(bccomp((string) $gross, $amount, 4) === 0, 'Confirmed entitlement differs.');
    check(DB::table('sales_orders')->count() === 0 && DB::table('voucher_batch_funding_approvals')->count() === 1,
        'Funding or sale history differs.');
}

if ($mode === 'prepare') {
    check(Artisan::call('migrate', ['--force' => true]) === 0, 'Fixture migration failed.');
    $actor = User::factory()->create(['status' => 'ACTIVE']);
    $partner = SyntheticRoamingFixtures::createPartner('RESTORE-CI');
    $network = SyntheticRoamingFixtures::createNetwork($partner, 'RESTORE-CI');
    SyntheticRoamingFixtures::createRouter($partner, $network, 'nas-restore-ci', '10.240.0.1');
    $variant = SyntheticRoamingFixtures::createPackageVariant('RESTORE-CI', 'CODE_ONLY', 10_000_000_000, 7200, 86400, '1000.0000');
    $package = (int) DB::table('package_versions')->where('id', $variant)->value('package_id');
    app(TariffManagerService::class)->publishTariffVersion(null, $package, '80.0000', 'YER', now('UTC')->subDay(), $actor->id);
    $batch = app(VoucherGeneratorService::class)->generateBatch($variant, 1, 'COMMERCIAL_PREPAID');
    app(VoucherBatchFundingService::class)->approve($batch['batch_id'], 'RESTORE-CI-FUNDING', '1000.0000', $actor->id);
    $voucher = $batch['vouchers'][0];
    $grant = app(QuotaRoamingEngine::class)->authorize('nas-restore-ci', $voucher['username'], '', 'restore-ci-session', nasSourceIp: '10.240.0.1');
    check($grant['decision'] === 'ACCEPT', 'Funded voucher was not authorized.');
    $fixture = ['id' => $voucher['id'], 'username' => $voucher['username'], 'class' => $grant['reply_attributes']['Class']];
    account($fixture, 1_000_000_000, 2_000_000_000, 600, 3_000_000_000);
    checkUsage($fixture, 3_000_000_000, '240.0000');
    $fixture['reservation'] = DB::table('roaming_sessions')->where('voucher_id', $fixture['id'])->value('reservation_id');
    $fixture['reserved_bytes'] = (int) quota($fixture)->active_bytes_reserved;
    $fixture['reserved_seconds'] = (int) quota($fixture)->active_seconds_reserved;
    check($fixture['reservation'] !== null && $fixture['reserved_bytes'] > 0 && $fixture['reserved_seconds'] > 0
        && DB::table('journal_entries')->count() >= 2, 'Missing real financial or active grant state.');
    $fixture['finance'] = financialFingerprint();
    umask(0077);
    check(file_put_contents($fixturePath, json_encode($fixture, JSON_THROW_ON_ERROR)) !== false, 'Unable to save fixture manifest.');
    exit(0);
}

$fixture = json_decode(file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
if ($mode === 'advance') {
    account($fixture, 1_500_000_000, 2_500_000_000, 900, 1_000_000_000);
}
if (in_array($mode, ['advance', 'source-check'], true)) {
    checkUsage($fixture, 4_000_000_000, '320.0000');
    check(financialFingerprint() !== $fixture['finance'], 'Source did not advance after snapshot.');
    exit(0);
}

checkUsage($fixture, 3_000_000_000, '240.0000');
check(financialFingerprint() === $fixture['finance'], 'Restored financial records differ from snapshot.');
if ($mode === 'verify') {
    check(DB::table('roaming_sessions')->where('voucher_id', $fixture['id'])->value('state') === 'ACTIVE', 'Snapshot session missing.');
    check(Artisan::call('wifi-roam:verify-recovery-state', ['--lock-open-sessions' => true]) === 0, 'Recovery reconciliation failed.');
}
$audit = app(RecoveryReconciliationService::class)->verifyAndReconcile(false);
check($audit['passed'] && $audit['sessions']['active_remaining'] === 0
    && $audit['sessions']['uncertain_pending_reconciliation'] === 1, 'Restored state integrity failed.');
$q = quota($fixture);
check((int) $q->active_bytes_reserved === 0 && (int) $q->active_seconds_reserved === 0
    && (int) $q->uncertain_bytes_locked === $fixture['reserved_bytes']
    && (int) $q->uncertain_seconds_locked === $fixture['reserved_seconds'], 'Restored quota was released instead of locked.');
check(DB::table('quota_reservations')->where('id', $fixture['reservation'])->value('state') === 'UNCERTAIN', 'Reservation was not locked.');
check(Artisan::call('wifi-roam:verify-recovery-state', ['--lock-open-sessions' => true]) === 0, 'Repeated reconciliation failed.');
check(DB::table('quota_ledger_entries')->where('voucher_id', $fixture['id'])->where('reservation_id', $fixture['reservation'])
    ->where('entry_type', 'LOCK_UNCERTAIN')->where('reason', 'POST_RESTORE_RECONCILIATION_LOCK')->count() === 1, 'Lock journal was missing or duplicated.');
$denied = app(QuotaRoamingEngine::class)->authorize('nas-restore-ci', $fixture['username'], '', 'restore-ci-revival', nasSourceIp: '10.240.0.1');
check($denied['decision'] === 'REJECT' && app(UsageBillingService::class)->processPendingOutbox() === 0, 'Restoration permitted a new grant or duplicate billing.');
checkUsage($fixture, 3_000_000_000, '240.0000');
check(financialFingerprint() === $fixture['finance'], 'Reconciliation modified immutable financial records.');
