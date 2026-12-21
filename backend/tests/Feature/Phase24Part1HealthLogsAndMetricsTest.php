<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\Logging\StructuredJsonLogTap;
use App\Modules\Core\Support\SecretRedactor;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Logger as IlluminateLogger;
use Illuminate\Support\Facades\DB;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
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

        // Write verified encrypted backup manifest -> backup status becomes verified and alert clears
        file_put_contents($tmpStatusPath, json_encode([
            'status' => 'success',
            'encrypted' => true,
            'sha256' => str_repeat('a', 64),
            'off_server_synced' => true,
            'completed_at_utc' => now('UTC')->subMinutes(15)->toIso8601String(),
        ]));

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
