<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\BillingAnomalyHoldService;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Core\Logging\StructuredJsonLogTap;
use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Operations\Services\BackupAndRecoveryService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Logger as IlluminateLogger;
use Illuminate\Support\Facades\DB;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class Phase24Part1HealthLogsAndMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_public_liveness_readiness_and_protected_deep_health_checks(): void
    {
        // Public liveness & readiness return 200 and zero secrets
        $this->getJson('/api/v1/health/live')
            ->assertOk()
            ->assertJsonPath('data.status', 'alive');

        $readyRes = $this->getJson('/api/v1/health/ready')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.database', 'ok');

        $this->assertStringNotContainsString('secret', strtolower((string) $readyRes->getContent()));

        // Unauthenticated and partner users are blocked from deep diagnostics
        $this->getJson('/api/v1/admin/monitoring/health')->assertUnauthorized();

        $partnerUser = $this->createUserWithRole('partner_owner', 'partner-mon@test.local');
        $this->actingAs($partnerUser, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/health')
            ->assertForbidden();

        // Super admin receives real multi-service diagnostics
        $admin = $this->createUserWithRole('super_admin', 'admin-mon@test.local');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/health')
            ->assertOk()
            ->assertJsonPath('data.services.mariadb.status', 'healthy')
            ->assertJsonPath('data.services.laravel_app.status', 'healthy')
            ->assertJsonPath('data.services.queue_workers.status', 'healthy')
            ->assertJsonPath('data.services.valkey_cache.status', 'disabled')
            ->assertJsonPath('data.services.nginx_php_fpm.status', 'unknown');

        // Inject a real failed job -> queue_workers transitions to degraded (never hard-coded healthy)
        DB::table('failed_jobs')->insert([
            'uuid' => '00000000-0000-4000-8000-000000000024',
            'connection' => 'database',
            'queue' => 'reports',
            'payload' => '{}',
            'exception' => 'Simulated worker failure for Phase 24.1 verification',
            'failed_at' => now('UTC'),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/health')
            ->assertOk()
            ->assertJsonPath('data.overall_status', 'degraded')
            ->assertJsonPath('data.services.queue_workers.status', 'degraded')
            ->assertJsonPath('data.services.queue_workers.failed_jobs', 1);
    }

    public function test_structured_json_logging_redacts_secrets_and_attaches_correlation_and_nas(): void
    {
        $testHandler = new TestHandler;
        $monolog = new MonologLogger('wifi-roam-test', [$testHandler]);
        $illuminateLogger = new IlluminateLogger($monolog);

        (new StructuredJsonLogTap)($illuminateLogger);

        request()->headers->set('X-Correlation-ID', 'corr-p24-trace-001');

        $illuminateLogger->info('RADIUS authorize attempt', [
            'nas_id' => 'nas-aden-01',
            'voucher_code' => '9988-7766-5544',
            'password' => 'top-secret-pass',
            'radius_secret' => 'shared-nas-secret',
            'nested' => [
                'token' => 'bearer-xyz',
                'safe_field' => 'visible',
            ],
        ]);

        $records = $testHandler->getRecords();
        $this->assertCount(1, $records);

        $rec = $records[0];
        $this->assertSame('[REDACTED]', $rec->context['voucher_code']);
        $this->assertSame('[REDACTED]', $rec->context['password']);
        $this->assertSame('[REDACTED]', $rec->context['radius_secret']);
        $this->assertSame('[REDACTED]', $rec->context['nested']['token']);
        $this->assertSame('visible', $rec->context['nested']['safe_field']);
        $this->assertSame('corr-p24-trace-001', $rec->extra['correlation_id']);
        $this->assertSame('nas-aden-01', $rec->extra['nas_id']);
        $this->assertSame('wifi-roam', $rec->extra['service']);

        // Confirm SecretRedactor covers monitoring scrape token directly
        $redacted = SecretRedactor::redact(['X-Metrics-Scrape-Token' => 'scrape-123']);
        $this->assertSame('[REDACTED]', $redacted['X-Metrics-Scrape-Token']);
    }

    public function test_monitor_capabilities_match_existing_server_authorization(): void
    {
        $roles = [
            'super_admin' => [true, true, true],
            'network_ops' => [true, true, true],
            'support_agent' => [true, false, false],
            'finance_admin' => [true, true, false],
            'general_manager' => [false, false, false],
            'partner_owner' => [false, false, false],
        ];
        foreach ($roles as $role => [$access, $metrics, $backups]) {
            $actor = $this->createUserWithRole($role, $role.'-capability@test.local');
            $this->actingAs($actor, 'sanctum')->getJson('/api/v1/auth/me')->assertOk()
                ->assertJsonPath('data.capabilities.monitoring_access', $access)
                ->assertJsonPath('data.capabilities.monitoring_metrics', $metrics)
                ->assertJsonPath('data.capabilities.monitoring_backups', $backups);
            $this->getJson('/api/v1/admin/sessions/stats')->assertStatus($access ? 200 : 403);
            $this->getJson('/api/v1/admin/monitoring/metrics')->assertStatus($metrics ? 200 : 403);
            $this->getJson('/api/v1/admin/backups/status')->assertStatus($backups ? 200 : 403);
        }
    }

    public function test_operations_metrics_alerts_backup_status_and_protected_prometheus_endpoint(): void
    {
        $admin = $this->createUserWithRole('super_admin', 'admin-metrics@test.local');
        $partner = $this->createUserWithRole('partner_owner', 'partner-metrics@test.local');

        $this->actingAs($partner, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertForbidden();

        // Missing backup status file reports explicit unknown + BACKUP_NOT_VERIFIED alert
        $tmpStatusPath = storage_path('app/test_backup_status_p24.json');
        @unlink($tmpStatusPath);
        config()->set('wifi_roam.backup_status_path', $tmpStatusPath);

        $resUnknown = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertOk()
            ->assertJsonPath('data.backup.status', 'unknown')
            ->assertJsonPath('data.database.status', 'healthy');

        $alertCodes = array_column($resUnknown->json('data.alerts'), 'code');
        $this->assertContains('BACKUP_NOT_VERIFIED', $alertCodes);

        // A manifest with a digest and an asserted off-host flag cannot prove readback.
        file_put_contents($tmpStatusPath, json_encode([
            'status' => 'success',
            'encrypted' => true,
            'sha256' => str_repeat('a', 64),
            'off_server_synced' => true,
            'completed_at_utc' => now('UTC')->subMinutes(15)->toIso8601String(),
        ]));

        $manifestOnly = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertOk()
            ->assertJsonPath('data.backup.status', 'unknown')
            ->assertJsonPath('data.backup.external_status', 'unverified')
            ->assertJsonPath('data.backup.off_server_synced', false);
        $this->assertContains('BACKUP_NOT_VERIFIED', array_column($manifestOnly->json('data.alerts'), 'code'));

        // Synthetic persisted metadata exercises the authoritative status path;
        // it is not a live cloud upload or restore qualification.
        $snapshotId = DB::table('backup_snapshots')->insertGetId([
            'snapshot_uuid' => '00000000-0000-4000-8000-000000000042',
            'filename' => 'synthetic-status-fixture.sql.gz.enc',
            'local_path' => '/synthetic/status-fixture.sql.gz.enc',
            'local_sha256' => str_repeat('a', 64),
            'local_status' => 'VERIFIED',
            'local_verified_at_utc' => now('UTC')->subMinutes(15),
            'external_provider' => 'GOOGLE_DRIVE',
            'external_file_id' => 'synthetic-external-fixture',
            'external_sha256' => str_repeat('b', 64),
            'external_status' => 'VERIFIED',
            'external_verified_at_utc' => now('UTC')->subMinutes(14),
            'size_bytes' => 42,
            'started_at_utc' => now('UTC')->subMinutes(16),
            'completed_at_utc' => now('UTC')->subMinutes(13),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertOk()->assertJsonPath('data.backup.status', 'local_only');
        DB::table('backup_snapshots')->where('id', $snapshotId)->update([
            'external_sha256' => str_repeat('a', 64),
            'external_verified_at_utc' => now('UTC')->addHour(),
        ]);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertOk()->assertJsonPath('data.backup.external_status', 'unverified');
        DB::table('backup_snapshots')->where('id', $snapshotId)->update([
            'external_verified_at_utc' => now('UTC')->subMinutes(14),
        ]);
        $resVerified = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertOk()
            ->assertJsonPath('data.backup.status', 'verified')
            ->assertJsonPath('data.backup.encrypted', true);

        $alertCodesAfter = array_column($resVerified->json('data.alerts'), 'code');
        $this->assertNotContains('BACKUP_NOT_VERIFIED', $alertCodesAfter);

        // Prometheus endpoint rejects unauthenticated scrape, accepts valid scrape token
        auth()->forgetGuards();
        config()->set('wifi_roam.metrics_scrape_token', 'prom-secret-token-p24');
        $this->get('/api/v1/admin/monitoring/metrics/prometheus')->assertUnauthorized();

        $prom = $this->withHeader('X-Metrics-Scrape-Token', 'prom-secret-token-p24')
            ->get('/api/v1/admin/monitoring/metrics/prometheus')
            ->assertOk();

        $this->assertStringContainsString('wifi_roam_database_up 1', (string) $prom->getContent());
        $this->assertStringContainsString('wifi_roam_backup_verified 1', (string) $prom->getContent());

        @unlink($tmpStatusPath);
    }

    public function test_active_hold_outbox_radius_and_backup_binlog_alerts_with_dedup_and_recovery(): void
    {
        $admin = $this->createUserWithRole('super_admin', 'admin-f013@test.local');
        $partner = $this->createUserWithRole('partner_owner', 'partner-f013@test.local');

        // 1. Cross-tenant / partner access to global operational metrics is strictly denied (403)
        $this->actingAs($partner, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertForbidden();

        // 2. Persist a real ACTIVE_HOLD billing anomaly row + failed outbox event + missing RADIUS token
        config()->set('wifi_roam.radius_internal_token', '');
        $partnerId = SyntheticRoamingFixtures::createPartner('F013');
        $networkId = SyntheticRoamingFixtures::createNetwork($partnerId, 'NET-F013');
        SyntheticRoamingFixtures::createRouter($partnerId, $networkId, 'nas-f013', '10.200.18.13');
        app(TariffManagerService::class)->publishTariffVersion(null, null, '100.0000', 'YER', now('UTC')->subHour(), null);
        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-F013', 'CODE_ONLY', 5_000_000_000, 3600);
        $voucher = app(VoucherGeneratorService::class)->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];
        $auth = app(QuotaRoamingEngine::class)->authorize('nas-f013', $voucher['username'], '', 'sess-f013', null, '10.200.18.13');
        $this->assertSame('ACCEPT', $auth['decision']);
        app(UsageAccountingEngine::class)->ingest('nas-f013', 'sess-f013', 'Stop', 1_000_000_000, 0, 0, 0, 300, $auth['reply_attributes']['Class'], 'User-Request', null, '10.200.18.13');
        app(UsageBillingService::class)->processPendingOutbox();
        $entitlementId = DB::table('partner_entitlements')->where('partner_id', $partnerId)->value('id');
        $this->assertNotNull($entitlementId, 'Fixture must create an actual tariff-priced entitlement before placing a hold.');
        $holdId = app(BillingAnomalyHoldService::class)->placeHoldOnEntitlement(
            (int) $entitlementId,
            BillingAnomalyHoldService::CLASS_COUNTER_INCONSISTENCY,
            'F013_COUNTER_REGRESSION',
            'Observed counter rollback during accounting ingestion',
            [],
            (int) $admin->id,
        );
        DB::table('outbox_events')->insert([
            'event_uuid' => '00000000-0000-4000-8000-00000001f013',
            'event_type' => 'usage.late_correction',
            'idempotency_key' => 'f013-outbox-fail-01',
            'payload_json' => json_encode(['session' => 'f013']),
            'status' => 'FAILED',
            'attempts' => 3,
            'available_at_utc' => now('UTC'),
            'created_at_utc' => now('UTC'),
        ]);

        $res = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertOk()
            ->assertJsonPath('data.accounting.open_billing_anomaly_holds', 1)
            ->assertJsonPath('data.accounting.outbox_failed', 1)
            ->assertJsonPath('data.freeradius.status', 'degraded');

        $codes = array_column($res->json('data.alerts'), 'code');
        $this->assertContains('OPEN_BILLING_ANOMALY_HOLDS', $codes);
        $this->assertContains('OUTBOX_FAILED_EVENTS', $codes);
        $this->assertContains('RADIUS_GATEWAY_DEGRADED', $codes);

        // 3. Recovery: resolve ACTIVE_HOLD -> RELEASED, mark outbox PROCESSED, restore RADIUS token -> alerts clear
        DB::table('billing_anomaly_holds')
            ->where('id', $holdId)
            ->update(['status' => BillingAnomalyHoldService::STATUS_RELEASED]);
        DB::table('outbox_events')
            ->where('idempotency_key', 'f013-outbox-fail-01')
            ->update(['status' => 'PROCESSED', 'processed_at_utc' => now('UTC')]);
        config()->set('wifi_roam.radius_internal_token', 'valid-internal-radius-token');

        $recovered = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/monitoring/metrics')
            ->assertOk()
            ->assertJsonPath('data.accounting.open_billing_anomaly_holds', 0)
            ->assertJsonPath('data.accounting.outbox_failed', 0);

        $recoveredCodes = array_column($recovered->json('data.alerts'), 'code');
        $this->assertNotContains('OPEN_BILLING_ANOMALY_HOLDS', $recoveredCodes);
        $this->assertNotContains('OUTBOX_FAILED_EVENTS', $recoveredCodes);
        $this->assertNotContains('RADIUS_GATEWAY_DEGRADED', $recoveredCodes);

        // 4. Backup no-checkpoint state triggers risk + deduplicated operator notification (no spam on repeat)
        /** @var BackupAndRecoveryService $backupService */
        $backupService = app(BackupAndRecoveryService::class);
        $eval1 = $backupService->evaluateRpoAndHealthAlerts($admin);
        $this->assertSame('NO_CHECKPOINTS_YET', $eval1['binlog_rpo_status']['state']);
        $this->assertTrue((bool) $eval1['binlog_rpo_status']['alert_required']);
        $this->assertContains('BACKUP_BINLOG_NO_CHECKPOINTS', $eval1['alerts_emitted']);
        $this->assertContains('BACKUP_FULL_SNAPSHOT_MISSING', $eval1['alerts_emitted']);

        $countAfterFirst = DB::table('notifications')
            ->where('user_id', $admin->id)
            ->where('event_type', 'BACKUP_BINLOG_NO_CHECKPOINTS')
            ->count();
        $this->assertSame(1, $countAfterFirst);

        // Repeat evaluation within same window must deduplicate rather than duplicate notification rows
        $backupService->evaluateRpoAndHealthAlerts($admin);
        $countAfterSecond = DB::table('notifications')
            ->where('user_id', $admin->id)
            ->where('event_type', 'BACKUP_BINLOG_NO_CHECKPOINTS')
            ->count();
        $this->assertSame(1, $countAfterSecond);
    }

    private function createUserWithRole(string $roleSlug, string $email): User
    {
        $roleId = (int) DB::table('roles')->where('slug', $roleSlug)->value('id');
        $user = User::create([
            'name' => "User {$roleSlug}",
            'email' => $email,
            'password' => 'StrongPass!2026',
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }
}
