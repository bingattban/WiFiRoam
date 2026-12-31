<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Services\AccountCredentialMutationService;
use App\Modules\Identity\Services\LoginThrottleService;
use App\Modules\Identity\Services\TotpMfaService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class Step01CredentialConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        $this->truncateDatabaseTables();

        parent::tearDown();
    }

    public function test_progressive_backoff_preserves_concurrent_failures_on_shared_database_cache(): void
    {
        $this->assertSame('mariadb', config('database.default'));
        config([
            'cache.default' => 'database',
            'wifi_roam.login_throttle.pair_threshold' => 41,
            'wifi_roam.login_throttle.identifier_threshold' => 100,
            'wifi_roam.login_throttle.ip_threshold' => 100,
            'wifi_roam.login_throttle.base_backoff_seconds' => 5,
        ]);
        $identifier = 'concurrent-'.Str::uuid();
        $ip = '198.51.100.42';
        $workers = [];
        try {
            $startAt = microtime(true) + 1;
            for ($i = 0; $i < 4; $i++) {
                $workers[] = $this->startWorker('throttle', [
                    'identifier' => $identifier, 'ip' => $ip,
                    'start_at' => $startAt, 'count' => 10,
                ]);
            }
            foreach ($workers as $worker) {
                $this->assertSame(['count' => 10, 'max_delay' => 0], $this->collectWorker($worker));
            }
            $throttle = app(LoginThrottleService::class);
            $this->assertSame(0, $throttle->retryAfterSeconds($identifier, $ip));
            // The 41st failure must arm exactly the first step, proving none of the 40 was lost.
            $this->assertSame(5, $throttle->recordFailure($identifier, $ip));
            $this->assertGreaterThan(0, $throttle->retryAfterSeconds($identifier, $ip));
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
            config(['cache.default' => 'array']);
        }
    }

    public function test_r001_concurrent_password_rotations_with_same_old_password_reject_loser_on_mariadb(): void
    {
        $this->assertSame('mariadb', config('database.default'));
        $this->seed(RoleAndPermissionSeeder::class);

        $user = $this->createUserWithRole('finance_admin', 'r001-race-rot@wifi-roam.test', 'OldSecret#2026');
        $tokenA = $user->createToken('device-a', ['finance_admin'])->accessToken;
        $tokenB = $user->createToken('device-b', ['finance_admin'])->accessToken;

        DB::beginTransaction();
        $worker = null;

        try {
            $first = app(AccountCredentialMutationService::class)->rotatePassword(
                userId: (int) $user->id,
                currentPassword: 'OldSecret#2026',
                newPassword: 'WinnerSecret#2027',
                preserveTokenId: (int) $tokenA->getKey(),
            );
            $this->assertTrue($first['ok']);

            $worker = $this->startWorker('rotate', [
                'user_id' => (int) $user->id,
                'current_password' => 'OldSecret#2026',
                'new_password' => 'LoserSecret#2027',
                'token_id' => (int) $tokenB->getKey(),
            ]);
            $this->waitForUsersRowLock($worker, 'for update');

            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertFalse((bool) ($result['ok'] ?? true));
            $this->assertSame(401, (int) ($result['status'] ?? 0));
            $this->assertSame('UNAUTHENTICATED', $result['error_code'] ?? null);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('WinnerSecret#2027', (string) $fresh->password));
        $this->assertSame(1, $fresh->tokens()->count());
        $this->assertNotNull($tokenA->fresh());
        $this->assertNull($tokenB->fresh());
    }

    public function test_r001_concurrent_reset_vs_password_change_serializes_atomically_on_mariadb(): void
    {
        $this->assertSame('mariadb', config('database.default'));
        $this->seed(RoleAndPermissionSeeder::class);

        $user = $this->createUserWithRole('network_ops', 'r001-race-reset@wifi-roam.test', 'OldSecret#2026', [
            'email_verified_at' => now('UTC'),
        ]);
        $token = $user->createToken('ops-device', ['network_ops'])->accessToken;
        $plainRecoveryToken = str_repeat('f', 64);

        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => app(AccountCredentialMutationService::class)->recoveryHash($user, $plainRecoveryToken),
            'created_at' => now('UTC'),
        ]);

        DB::beginTransaction();
        $worker = null;

        try {
            $changed = app(AccountCredentialMutationService::class)->rotatePassword(
                userId: (int) $user->id,
                currentPassword: 'OldSecret#2026',
                newPassword: 'ChangedFirst#2027',
                preserveTokenId: (int) $token->getKey(),
            );
            $this->assertTrue($changed['ok']);

            $worker = $this->startWorker('reset', [
                'email' => $user->email,
                'token' => $plainRecoveryToken,
                'new_password' => 'ResetSecond#2027',
            ]);
            $this->waitForUsersRowLock($worker, 'for update');

            DB::commit();

            $result = $this->collectWorker($worker);
            $this->assertFalse((bool) ($result['reset'] ?? true));
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $worker?->stop(0);
        }

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('ChangedFirst#2027', (string) $fresh->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_r002_concurrent_confirm_vs_enroll_and_login_serialize_on_mariadb(): void
    {
        $this->assertSame('mariadb', config('database.default'));
        $this->seed(RoleAndPermissionSeeder::class);

        $totp = app(TotpMfaService::class);
        $admin = $this->createUserWithRole('super_admin', 'r002-race-mfa@wifi-roam.test', 'SuperAdmin#2026');
        $token = $admin->createToken('mfa-enroll', ['mfa:enroll']);
        $plainBearer = $token->plainTextToken;

        $secret = $totp->generateSecret();
        $challengeId = (string) Str::uuid();
        $admin->forceFill([
            'mfa_enabled' => false,
            'mfa_secret_encrypted' => $totp->encryptEnrollmentChallenge(
                plainBase32Secret: $secret,
                challengeId: $challengeId,
                expiresAtUtc: now('UTC')->addMinutes(15),
                tokenId: (int) $token->accessToken->getKey(),
                restrictedToken: true,
            ),
        ])->save();

        // Hold exclusive lock on users while simulating confirmation commit; concurrent enroll & login must wait.
        DB::beginTransaction();
        $enrollWorker = null;
        $loginWorker = null;

        try {
            $locked = User::query()->whereKey($admin->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'mfa_secret_encrypted' => $totp->encryptSecret($secret),
                'mfa_enabled' => true,
                'remember_token' => null,
            ])->save();

            $enrollWorker = $this->startWorker('http_enroll', [
                'bearer' => $plainBearer,
            ]);
            $this->waitForUsersRowLock($enrollWorker, 'for update');

            $loginWorker = $this->startWorker('http_login', [
                'email' => $admin->email,
                'password' => 'SuperAdmin#2026',
            ]);
            $this->waitForUsersRowLock($loginWorker, 'lock in share mode');

            DB::commit();

            $enrollResult = $this->collectWorker($enrollWorker);
            $this->assertSame(409, (int) ($enrollResult['http_status'] ?? 0));
            $this->assertSame('MFA_ALREADY_ENABLED', $enrollResult['error_code'] ?? null);

            $loginResult = $this->collectWorker($loginWorker);
            $this->assertSame(403, (int) ($loginResult['http_status'] ?? 0));
            $this->assertSame('MFA_REQUIRED', $loginResult['error_code'] ?? null);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $enrollWorker?->stop(0);
            $loginWorker?->stop(0);
        }

        $fresh = $admin->fresh();
        $this->assertTrue((bool) $fresh->mfa_enabled);
        $this->assertSame($secret, $totp->tryDecryptValidSecret($fresh->mfa_secret_encrypted));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createUserWithRole(string $roleSlug, string $email, string $password, array $overrides = []): User
    {
        $user = User::query()->create(array_merge([
            'name' => 'Concurrency '.$roleSlug,
            'email' => $email,
            'password' => Hash::make($password),
            'status' => 'ACTIVE',
        ], $overrides));

        $roleId = (int) DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function startWorker(string $operation, array $payload): Process
    {
        $workerCode = <<<'WORKER'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = Illuminate\Support\Facades\DB::connection();
echo 'connection_id=' . $db->selectOne('SELECT CONNECTION_ID() AS id')->id . "\n";
flush();

$op = $argv[2];
$data = json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR);

try {
    if ($op === 'throttle') {
        config([
            'cache.default' => 'database',
            'wifi_roam.login_throttle.pair_threshold' => 41,
            'wifi_roam.login_throttle.identifier_threshold' => 100,
            'wifi_roam.login_throttle.ip_threshold' => 100,
            'wifi_roam.login_throttle.base_backoff_seconds' => 5,
        ]);
        while (microtime(true) < $data['start_at']) {
            usleep(5000);
        }
        $maxDelay = 0;
        $throttle = app(App\Modules\Identity\Services\LoginThrottleService::class);
        for ($i = 0; $i < $data['count']; $i++) {
            $maxDelay = max($maxDelay, $throttle->recordFailure($data['identifier'], $data['ip']));
        }
        echo json_encode(['count' => $i, 'max_delay' => $maxDelay], JSON_THROW_ON_ERROR);
    } elseif ($op === 'rotate') {
        $res = app(App\Modules\Identity\Services\AccountCredentialMutationService::class)->rotatePassword(
            userId: (int) $data['user_id'],
            currentPassword: (string) $data['current_password'],
            newPassword: (string) $data['new_password'],
            preserveTokenId: isset($data['token_id']) ? (int) $data['token_id'] : null,
        );
        echo json_encode($res, JSON_THROW_ON_ERROR);
    } elseif ($op === 'reset') {
        $user = app(App\Modules\Identity\Services\AccountCredentialMutationService::class)->resetPasswordWithVerifiedEmailToken(
            email: (string) $data['email'],
            plainToken: (string) $data['token'],
            newPassword: (string) $data['new_password'],
        );
        echo json_encode(['reset' => $user !== null], JSON_THROW_ON_ERROR);
    } elseif ($op === 'http_enroll') {
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $req = Illuminate\Http\Request::create('/api/v1/auth/mfa/enroll', 'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $data['bearer'],
        ]);
        $resp = $kernel->handle($req);
        $body = json_decode((string) $resp->getContent(), true);
        echo json_encode([
            'http_status' => $resp->getStatusCode(),
            'error_code' => $body['error']['code'] ?? null,
        ], JSON_THROW_ON_ERROR);
        $kernel->terminate($req, $resp);
    } elseif ($op === 'http_login') {
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $req = Illuminate\Http\Request::create('/api/v1/auth/login', 'POST', [
            'email' => $data['email'],
            'password' => $data['password'],
        ], [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $resp = $kernel->handle($req);
        $body = json_decode((string) $resp->getContent(), true);
        echo json_encode([
            'http_status' => $resp->getStatusCode(),
            'error_code' => $body['error']['code'] ?? null,
        ], JSON_THROW_ON_ERROR);
        $kernel->terminate($req, $resp);
    }
} catch (Throwable $e) {
    echo json_encode(['exception' => $e->getMessage()], JSON_THROW_ON_ERROR);
}
WORKER;

        $worker = new Process([
            PHP_BINARY, '-r', $workerCode, base_path(),
            $operation, json_encode($payload, JSON_THROW_ON_ERROR),
        ], base_path(), [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'CACHE_PREFIX' => (string) config('cache.prefix'),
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

    private function waitForUsersRowLock(Process $worker, string $lockClause): void
    {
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
                    if (str_contains($query, 'from `users`') && str_contains($query, $lockClause)) {
                        return;
                    }
                }
            }
            if (! $worker->isRunning()) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        $this->fail('Worker did not reach users row lock barrier: '.$worker->getOutput().' '.$worker->getErrorOutput());
    }

    /**
     * @return array<string, mixed>
     */
    private function collectWorker(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $output = explode("\n", trim($worker->getOutput()), 2);
        $result = json_decode($output[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);

        return $result;
    }
}
