<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SystemUpdateRun;
use App\Models\User;
use App\Modules\Operations\Services\PlatformUpdaterService;
use App\Modules\Operations\Services\RollbackRecoveryService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class Phase25Part2UpdaterAndRollbackTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    private User $networkOps;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Cache::forget(PlatformUpdaterService::LOCK_KEY);
        Cache::forget(PlatformUpdaterService::VERSION_CACHE_KEY);
        Cache::forget(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY);

        $this->superAdmin = $this->createUserWithRole('super_admin', 'updater-admin-'.Str::random(6).'@wifi-roam.test');
        $this->networkOps = $this->createUserWithRole('network_ops', 'updater-ops-'.Str::random(6).'@wifi-roam.test');
    }

    protected function tearDown(): void
    {
        Cache::forget(PlatformUpdaterService::LOCK_KEY);
        Cache::forget(PlatformUpdaterService::VERSION_CACHE_KEY);
        Cache::forget(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY);

        parent::tearDown();
    }

    private function createUserWithRole(string $roleSlug, string $email): User
    {
        $user = User::query()->create([
            'name' => 'Test '.$roleSlug,
            'email' => $email,
            'password' => Hash::make('StrongTestPass!2026'),
            'status' => 'ACTIVE',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    /** @return array<string, mixed> */
    private function validUpdatePayload(array $overrides = []): array
    {
        $digest = str_repeat('a', 64);
        $backupDigest = str_repeat('b', 64);

        return array_merge([
            'target_version' => '1.0.0-alpha.2',
            'release_tag' => 'v1.0.0-alpha.2',
            'artifact_sha256' => $digest,
            'expected_sha256' => $digest,
            'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
            'backup_manifest' => [
                'backup_file' => '/var/backups/wifi-roam/mariadb-20261219.sql.gz.enc',
                'sha256' => $backupDigest,
                'encrypted' => true,
                'verified' => true,
                'status' => 'ok',
            ],
            'secret' => 'should-never-appear-in-audit-log',
        ], $overrides);
    }

    public function test_unauthorized_roles_cannot_access_updater_or_rollback(): void
    {
        $this->getJson('/api/v1/admin/system/updates/status')->assertStatus(401);

        $this->actingAs($this->networkOps, 'sanctum');
        $this->getJson('/api/v1/admin/system/updates/status')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_UPDATER_ACCESS');

        $this->postJson('/api/v1/admin/system/updates/apply', $this->validUpdatePayload())
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_UPDATER_ACCESS');

        $this->postJson('/api/v1/admin/system/updates/rollback', [
            'mode' => 'IMAGE_ROLLBACK',
            'target_version' => '1.0.0-alpha.1',
            'schema_compatible' => true,
        ])->assertStatus(403);
    }

    public function test_invalid_artifact_provenance_path_and_unencrypted_backup_are_rejected_with_redacted_audit(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        // 1. Checksum mismatch
        $this->postJson('/api/v1/admin/system/updates/apply', $this->validUpdatePayload([
            'artifact_sha256' => str_repeat('c', 64),
        ]))
            ->assertStatus(422)
            ->assertJsonPath('data.failure_code', 'INVALID_ARTIFACT_CHECKSUM');

        // 2. Untrusted provenance
        $this->postJson('/api/v1/admin/system/updates/apply', $this->validUpdatePayload([
            'provenance_issuer' => 'https://untrusted.example/evil',
        ]))
            ->assertStatus(422)
            ->assertJsonPath('data.failure_code', 'UNTRUSTED_PROVENANCE');

        // 3. Unsupported upgrade path (downgrade / same version)
        $this->postJson('/api/v1/admin/system/updates/apply', $this->validUpdatePayload([
            'target_version' => '1.0.0-alpha.1',
        ]))
            ->assertStatus(422)
            ->assertJsonPath('data.failure_code', 'UNSUPPORTED_UPGRADE_PATH');

        // 4. Unencrypted backup rejected
        $this->postJson('/api/v1/admin/system/updates/apply', $this->validUpdatePayload([
            'backup_manifest' => [
                'backup_file' => '/tmp/plain.sql.gz',
                'sha256' => str_repeat('b', 64),
                'encrypted' => false,
                'verified' => true,
            ],
        ]))
            ->assertStatus(422)
            ->assertJsonPath('data.failure_code', 'BACKUP_NOT_VERIFIED');

        // Verify secret redaction in system_update_runs and audit_logs
        $latestRun = SystemUpdateRun::query()->latest('id')->firstOrFail();
        $this->assertSame('[REDACTED]', $latestRun->redacted_audit_json['secret'] ?? null);
        $this->assertStringNotContainsString(
            'should-never-appear-in-audit-log',
            (string) json_encode($latestRun->redacted_audit_json)
        );
    }

    public function test_unqualified_production_host_never_reports_cached_version_as_deployed_or_applies_update(): void
    {
        Cache::forever(PlatformUpdaterService::VERSION_CACHE_KEY, '9.9.9');
        $updater = app(PlatformUpdaterService::class);
        $environment = app()->environment();
        app()->instance('env', 'production');

        try {
            $this->assertSame('1.0.0-alpha.1', $updater->currentVersion());
            $this->assertFalse($updater->status()['host_execution_available']);
            foreach ([false, true] as $dryRun) {
                $response = $updater->executeUpdate($this->superAdmin, $this->validUpdatePayload(['dry_run' => $dryRun]));
                $this->assertSame(503, $response['http_status']);
                $this->assertSame('HOST_UPDATER_NOT_QUALIFIED', $response['data']['failure_code']);
                $this->assertSame('PREFLIGHT_FAILED', $response['run']->status);
                $this->assertFalse((bool) $response['run']->post_update_health_passed);
            }
            $this->assertSame('9.9.9', Cache::get(PlatformUpdaterService::VERSION_CACHE_KEY));
        } finally {
            app()->instance('env', $environment);
        }
    }

    public function test_concurrent_update_lock_blocks_overlapping_update(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $lock = Cache::lock(PlatformUpdaterService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());

        try {
            $this->postJson('/api/v1/admin/system/updates/apply', $this->validUpdatePayload())
                ->assertStatus(409)
                ->assertJsonPath('data.status', 'LOCKED_CONFLICT')
                ->assertJsonPath('data.failure_code', 'CONCURRENT_UPDATE_LOCKED');
        } finally {
            $lock->release();
        }
    }

    public function test_successful_versioned_upgrade_updates_version_and_records_verified_audit(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $response = $this->postJson('/api/v1/admin/system/updates/apply', $this->validUpdatePayload());

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'SUCCEEDED')
            ->assertJsonPath('data.from_version', '1.0.0-alpha.1')
            ->assertJsonPath('data.current_version', '1.0.0-alpha.2')
            ->assertJsonPath('data.backup_verified', true)
            ->assertJsonPath('data.post_update_health_passed', true);

        $this->getJson('/api/v1/admin/system/updates/status')
            ->assertStatus(200)
            ->assertJsonPath('data.current_version', '1.0.0-alpha.2')
            ->assertJsonPath('data.recovery_grant_hold_active', false);
    }

    public function test_injected_migration_failure_preserves_data_and_blocks_new_grants_until_reconciliation(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        $response = $this->postJson('/api/v1/admin/system/updates/apply', $this->validUpdatePayload([
            'simulate_failure' => 'migration_failure',
        ]));

        $response->assertStatus(500)
            ->assertJsonPath('data.status', 'FAILED')
            ->assertJsonPath('data.failure_code', 'MIGRATION_EXECUTION_FAILED')
            ->assertJsonPath('data.current_version', '1.0.0-alpha.1')
            ->assertJsonPath('data.persistent_records_preserved', true)
            ->assertJsonPath('data.recovery_grant_hold_active', true);

        // No new roaming grant may be issued while recovery hold is active (Step 25.5)
        /** @var QuotaRoamingEngine $engine */
        $engine = app(QuotaRoamingEngine::class);
        $decision = $engine->authorize('NAS-TEST-01', 'VOUCHER-TEST', 'PASS', 'ACCT-HOLD-1');
        $this->assertSame('REJECT', $decision['decision']);
        $this->assertSame('RECOVERY_RECONCILIATION_REQUIRED', $decision['reason_code']);

        // Release hold only after reconciliation passes
        $this->postJson('/api/v1/admin/system/updates/reconcile-release-hold')
            ->assertStatus(200)
            ->assertJsonPath('data.released', true)
            ->assertJsonPath('data.recovery_grant_hold_active', false);
    }

    public function test_rollback_distinguishes_image_rollback_from_schema_recovery_and_blocks_intervening_activity(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        // 1. Incompatible image rollback is refused
        $this->postJson('/api/v1/admin/system/updates/rollback', [
            'mode' => 'IMAGE_ROLLBACK',
            'target_version' => '1.0.0-alpha.1',
            'schema_compatible' => false,
        ])
            ->assertStatus(422)
            ->assertJsonPath('data.failure_code', 'SCHEMA_INCOMPATIBLE_FOR_IMAGE_ROLLBACK');

        // 2. Compatible image rollback succeeds without restoring DB
        $this->postJson('/api/v1/admin/system/updates/rollback', [
            'mode' => 'IMAGE_ROLLBACK',
            'target_version' => '1.0.0-alpha.1',
            'schema_compatible' => true,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.operation_type', 'IMAGE_ROLLBACK')
            ->assertJsonPath('data.status', 'ROLLED_BACK')
            ->assertJsonPath('data.database_restored', false);

        // 3. Insert intervening post-backup financial journal entry
        $backupTime = now('UTC')->subMinutes(10);
        $periodId = DB::table('accounting_periods')->where('period_code', '2026-12')->value('id');
        if (! $periodId) {
            $periodId = DB::table('accounting_periods')->insertGetId([
                'period_code' => '2026-12',
                'timezone' => 'Asia/Aden',
                'period_start_utc' => now('UTC')->startOfMonth(),
                'period_end_utc' => now('UTC')->endOfMonth(),
                'status' => 'OPEN',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        DB::table('journal_entries')->insert([
            'entry_uuid' => (string) Str::uuid(),
            'idempotency_key' => 'test-intervening-'.Str::random(8),
            'event_type' => 'USAGE_ROAMING_RECOGNITION',
            'reference_type' => 'recovery_test',
            'reference_id' => 'ref-'.Str::random(6),
            'accounting_period_id' => $periodId,
            'currency_code' => 'YER',
            'description' => 'Intervening posted financial activity after backup',
            'posted_at_utc' => now('UTC'),
        ]);

        // 4. Blind schema recovery must be DENIED when intervening posted activity exists
        $this->postJson('/api/v1/admin/system/updates/rollback', [
            'mode' => 'SCHEMA_RECOVERY',
            'target_version' => '1.0.0-alpha.1',
            'backup_manifest_ref' => '/var/backups/wifi-roam/mariadb-pre.sql.gz.enc',
            'backup_sha256' => str_repeat('d', 64),
            'backup_encrypted' => true,
            'backup_verified' => true,
            'backup_timestamp_utc' => $backupTime->toIso8601String(),
            'approved_recovery_procedure' => false,
        ])
            ->assertStatus(409)
            ->assertJsonPath('data.failure_code', 'ROLLBACK_DENIED_INTERVENING_ACTIVITY');

        // 5. Approved recovery procedure engages recovery grant hold and blocks new grants until reconciliation
        $this->postJson('/api/v1/admin/system/updates/rollback', [
            'mode' => 'SCHEMA_RECOVERY',
            'target_version' => '1.0.0-alpha.1',
            'backup_manifest_ref' => '/var/backups/wifi-roam/mariadb-pre.sql.gz.enc',
            'backup_sha256' => str_repeat('d', 64),
            'backup_encrypted' => true,
            'backup_verified' => true,
            'backup_timestamp_utc' => $backupTime->toIso8601String(),
            'approved_recovery_procedure' => true,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.operation_type', 'SCHEMA_RECOVERY')
            ->assertJsonPath('data.recovery_grant_hold_active', true)
            ->assertJsonPath('data.new_grants_blocked', true);

        /** @var QuotaRoamingEngine $engine */
        $engine = app(QuotaRoamingEngine::class);
        $decision = $engine->authorize('NAS-TEST-01', 'VOUCHER-TEST', 'PASS', 'ACCT-HOLD-2');
        $this->assertSame('REJECT', $decision['decision']);
        $this->assertSame('RECOVERY_RECONCILIATION_REQUIRED', $decision['reason_code']);
    }
}
