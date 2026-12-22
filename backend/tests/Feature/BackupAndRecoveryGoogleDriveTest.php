<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Operations\Services\BackupAndRecoveryService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class BackupAndRecoveryGoogleDriveTest extends TestCase
{
    use RefreshDatabase;

    private string $tmpBackupDir;

    private string $tmpBinlogDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->tmpBackupDir = storage_path('app/test_backups_'.uniqid('', true));
        $this->tmpBinlogDir = storage_path('app/test_binlogs_'.uniqid('', true));
        config()->set('wifi_roam.backup_policy.local_backup_dir', $this->tmpBackupDir);
        config()->set('wifi_roam.backup_policy.binlog_archive_dir', $this->tmpBinlogDir);
        config()->set('wifi_roam.backup_policy.require_binlog_coordinates', false);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmpBackupDir);
        File::deleteDirectory($this->tmpBinlogDir);
        parent::tearDown();
    }

    public function test_adr013_policy_cap_encrypted_backup_binlog_oauth_non_destructive_disconnect_and_drill(): void
    {
        $admin = User::query()->create([
            'name' => 'Backup Admin',
            'email' => 'backup-admin@wifi-roam.test',
            'password' => Hash::make('StrongPass#2026!'),
            'status' => 'ACTIVE',
        ]);
        $roleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert([
            'user_id' => $admin->id,
            'role_id' => $roleId,
        ]);

        // 1. Policy enforces hard cap <= 20 and binlog <= 15m
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/admin/backups/policy', [
            'max_retained_snapshots' => 25,
        ])->assertStatus(422);

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/admin/backups/policy', [
            'auto_enabled' => true,
            'interval_hours' => 6,
            'max_retained_snapshots' => 2,
            'binlog_shipping_interval_minutes' => 15,
        ])->assertStatus(200)
            ->assertJsonPath('data.max_retained_snapshots', 2);

        // 2. Local-only encrypted MariaDB backup (Google Drive disconnected -> external_status MUST be NOT_CONFIGURED)
        $snap1 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/snapshots');
        $snap1->assertStatus(201)
            ->assertJsonPath('data.local_status', 'VERIFIED')
            ->assertJsonPath('data.external_status', 'NOT_CONFIGURED')
            ->assertJsonPath('data.snapshot_binlog_checkpoint', null);

        $snap1Filename = (string) $snap1->json('data.filename');
        $this->assertStringContainsString('Asia-Aden__UTC-', $snap1Filename);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $snap1Filename);

        // 3. Verify authenticated snapshot integrity; a preflight cannot certify an actual restore.
        $snap1Id = (int) $snap1->json('data.id');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/backups/snapshots/{$snap1Id}/verify")
            ->assertStatus(200)
            ->assertJsonPath('data.sha256_verified', true)
            ->assertJsonPath('data.decrypt_and_gzip_verified', true)
            ->assertJsonPath('data.snapshot_binlog_checkpoint', null);

        $drill = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/backups/snapshots/{$snap1Id}/recovery-drill");
        $drill->assertStatus(201)
            ->assertJsonPath('data.status', 'BLOCKED')
            ->assertJsonPath('data.reconciliation_passed', false)
            ->assertJsonPath('data.measured_rpo_seconds', null)
            ->assertJsonPath('data.measured_rto_seconds', null)
            ->assertJsonPath('data.evidence.database_restored', false)
            ->assertJsonPath('data.evidence.binlogs_replayed', false)
            ->assertJsonPath('data.evidence.snapshot_binlog_checkpoint', null);

        $localPath = $this->tmpBackupDir.'/'.$snap1Filename;
        $this->assertFileExists($localPath.'.sha256');
        $hmac = File::get($localPath.'.hmac');
        File::delete($localPath.'.hmac');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/backups/snapshots/{$snap1Id}/recovery-drill")
            ->assertStatus(422);
        File::put($localPath.'.hmac', $hmac);
        $checksum = File::get($localPath.'.sha256');
        File::delete($localPath.'.sha256');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/backups/snapshots/{$snap1Id}/verify")
            ->assertStatus(422);
        File::put($localPath.'.sha256', $checksum);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/backups/snapshots/{$snap1Id}/verify")
            ->assertOk()
            ->assertJsonPath('data.sha256_verified', true);

        // 4. MariaDB binary log checkpoint shipping (excluded from 20 full-snapshot cap)
        $binlogRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/binlogs/ship');
        $binlogRes->assertStatus(201)
            ->assertJsonPath('data.external_status', 'LOCAL_ONLY');
        $this->assertFalse((bool) $binlogRes->json('data.chain_valid'));
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/backups/status')
            ->assertOk()
            ->assertJsonPath('data.binlog_rpo_status.state', 'OFF_HOST_CHAIN_UNVERIFIED')
            ->assertJsonPath('data.binlog_rpo_status.latest_age_minutes', null);

        // 5. Google Drive OAuth 2.0 flow (faked HTTP transport, narrow drive.file scope, encrypted tokens, unknown quota)
        config()->set('wifi_roam.backup_policy.google_oauth.client_id', 'test-client-id');
        config()->set('wifi_roam.backup_policy.google_oauth.client_secret', 'test-client-secret');
        config()->set('wifi_roam.backup_policy.google_oauth.redirect_uri', 'https://app.wifi-roam.test/oauth/google/callback');

        $checksumMode = 'valid';
        $accountId = null;
        $remoteFiles = [];
        $deletedIds = [];
        $refreshes = 0;
        Http::fake([
            'https://oauth2.googleapis.com/token' => function (Request $request) use (&$refreshes) {
                if ($request['grant_type'] === 'refresh_token') {
                    $refreshes++;

                    return Http::response(['access_token' => 'ya29.refreshed-access-token', 'expires_in' => 3600]);
                }

                return Http::response([
                    'access_token' => 'ya29.test-access-token',
                    'refresh_token' => '1//test-refresh-token',
                    'expires_in' => 3600,
                ]);
            },
            'https://www.googleapis.com/drive/v3/about*' => function () use (&$accountId) {
                return $accountId === null ? Http::response([], 503) : Http::response([
                    'user' => ['permissionId' => $accountId, 'emailAddress' => 'backup@example.test'],
                ]);
            },
            'https://www.googleapis.com/upload/drive/v3/files*' => function (Request $request) use (&$checksumMode, &$remoteFiles, &$accountId) {
                // Simulate a provider checksum over the actual received encrypted bytes, not local metadata.
                $this->assertSame(1, preg_match('/\\r\\nContent-Type: application\\/octet-stream\\r\\n\\r\\n(.*)\\r\\n--wifi_roam_[a-f0-9]+--$/sD', $request->body(), $matches));
                $this->assertSame(1, preg_match('/"name":"([^"]+)"/', $request->body(), $nameMatch));
                $filename = $nameMatch[1];
                $suffix = str_ends_with($filename, '.hmac') ? 'hmac' : (str_ends_with($filename, '.sha256') ? 'sha256' : '001');
                $id = 'gdrive-file-'.$suffix;
                if (isset($remoteFiles[$id])) {
                    $id .= '-'.count($remoteFiles);
                }
                $payload = [
                    'id' => $id,
                    'name' => $filename,
                    'size' => (string) strlen($matches[1]),
                ];
                if ($checksumMode === 'valid' || ($checksumMode === 'companion' && $suffix !== 'hmac')) {
                    $payload['sha256Checksum'] = hash('sha256', $matches[1]);
                } elseif ($checksumMode === 'mismatch') {
                    $payload['sha256Checksum'] = str_repeat('0', 64);
                }

                $remoteFiles[$id] = [
                    ...$payload,
                    'ownedByMe' => true,
                    'trashed' => false,
                    'parents' => ['folder-'.$accountId],
                    'account' => $accountId,
                ];

                return Http::response($payload, 200);
            },
            'https://www.googleapis.com/drive/v3/files/*' => function (Request $request) use (&$remoteFiles, &$deletedIds, &$accountId) {
                $id = basename((string) parse_url($request->url(), PHP_URL_PATH));
                if (! isset($remoteFiles[$id]) || $remoteFiles[$id]['account'] !== $accountId) {
                    return Http::response([], 404);
                }
                if ($request->method() === 'DELETE') {
                    $deletedIds[] = $id;
                    unset($remoteFiles[$id]);

                    return Http::response('', 204);
                }

                return Http::response($remoteFiles[$id]);
            },
            'https://oauth2.googleapis.com/revoke' => Http::response([], 200),
        ]);

        $init = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/google-drive/oauth/initiate');
        $init->assertStatus(200);
        $state = (string) $init->json('data.state');
        $this->assertStringContainsString('drive.file', (string) $init->json('data.authorization_url'));

        $complete = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/google-drive/oauth/complete', [
            'code' => 'auth-code-123',
            'state' => $state,
        ]);
        $complete->assertStatus(200)
            ->assertJsonPath('data.status', 'CONNECTED')
            ->assertJsonPath('data.quota_unknown', true);

        // Trigger external verified backup after identity becomes available (quota is still unknown).
        $accountId = 'account-a';
        $snap2 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/snapshots');
        $snap2->assertStatus(201)
            ->assertJsonPath('data.local_status', 'VERIFIED')
            ->assertJsonPath('data.external_status', 'VERIFIED')
            ->assertJsonPath('data.external_file_id', 'gdrive-file-001');
        $this->assertSame($snap2->json('data.local_sha256'), $snap2->json('data.external_sha256'));

        // Each recovery companion must be uploaded and independently checksummed.
        Http::assertSent(static fn (Request $request): bool => str_contains($request->body(), '.enc.sha256"'));
        Http::assertSent(static fn (Request $request): bool => str_contains($request->body(), '.enc.hmac"'));

        // Missing or incorrect provider evidence must never count as VERIFIED or prune remote backups.
        foreach ([
            'missing' => 'GOOGLE_DRIVE_CHECKSUM_MISSING',
            'mismatch' => 'GOOGLE_DRIVE_CHECKSUM_MISMATCH',
            'companion' => 'GOOGLE_DRIVE_RECOVERY_COMPANION_CHECKSUM_FAILED',
        ] as $mode => $reason) {
            $checksumMode = $mode;
            $this->travel(2)->seconds();
            $failed = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/snapshots');
            $failed->assertStatus(201)
                ->assertJsonPath('data.local_status', 'VERIFIED')
                ->assertJsonPath('data.external_status', 'FAILED')
                ->assertJsonPath('data.external_sha256', null)
                ->assertJsonPath('data.external_verified_at_utc', null)
                ->assertJsonPath('data.failure_reason', $reason);
        }
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'DELETE');

        // Single integrated scenario: scheduled backup refreshes an expired grant and rotates only its own verified triplet.
        $checksumMode = 'valid';
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/admin/backups/policy', [
            'max_retained_snapshots' => 1,
        ])->assertOk();
        $service = app(BackupAndRecoveryService::class);
        $this->assertSame('NOT_DUE', $service->runScheduledBackup());
        $this->travel(7)->hours();
        $this->assertSame('LOCAL_VERIFIED', $service->runScheduledBackup());
        $this->assertSame(1, $refreshes);
        $this->assertCount(3, $deletedIds);
        $this->assertContains('gdrive-file-001', $deletedIds);
        $this->assertSame('PRUNED', DB::table('backup_snapshots')->where('id', (int) $snap2->json('data.id'))->value('external_status'));
        $this->assertNull(DB::table('backup_snapshots')->where('trigger_source', 'SCHEDULED')->latest('id')->value('initiated_by_user_id'));
        $this->assertSame('NOT_DUE', $service->runScheduledBackup());

        // Re-authorize another account: a new valid replacement must not rotate the previous account's objects.
        $accountId = 'account-b';
        $state = (string) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/google-drive/oauth/initiate')->json('data.state');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/google-drive/oauth/complete', [
            'code' => 'another-test-auth-code',
            'state' => $state,
        ])->assertOk();
        // A missing cached access token must not hide a valid refresh grant.
        $connectionQuery = DB::table('backup_provider_connections')->where('provider', 'google_drive');
        $refreshToken = $connectionQuery->value('encrypted_refresh_token');
        $connectionQuery->update(['encrypted_access_token' => null]);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/snapshots')
            ->assertCreated()->assertJsonPath('data.external_status', 'VERIFIED');
        $this->assertSame(2, $refreshes);
        $this->assertCount(3, $deletedIds);

        // An incomplete connected grant is a failed external backup, never NOT_CONFIGURED.
        $connectionQuery->update(['encrypted_access_token' => null, 'encrypted_refresh_token' => null]);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/snapshots')
            ->assertCreated()
            ->assertJsonPath('data.local_status', 'VERIFIED')
            ->assertJsonPath('data.external_status', 'FAILED')
            ->assertJsonPath('data.failure_reason', 'GOOGLE_DRIVE_OAUTH_RECONNECT_REQUIRED');
        $this->assertCount(3, $deletedIds);

        // Disconnect must also revoke a remaining refresh-only grant.
        $connectionQuery->update(['encrypted_refresh_token' => $refreshToken]);

        $this->travelBack();

        // 6. Disconnect Google Drive MUST NOT delete existing backups
        $disc = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/google-drive/disconnect');
        $disc->assertStatus(200)->assertJsonPath('data.status', 'DISCONNECTED');
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://oauth2.googleapis.com/revoke');
        $this->assertCount(3, $deletedIds);
        $this->assertSame(
            'gdrive-file-001',
            (string) DB::table('backup_snapshots')->where('id', (int) $snap2->json('data.id'))->value('external_file_id')
        );

        // Owner Decision: network_ops is authorized alongside super_admin
        $netOps = User::factory()->create(['email' => 'backup-netops@wifi-roam.test', 'mfa_enabled' => false, 'status' => 'ACTIVE']);
        $netOpsRoleId = (int) DB::table('roles')->where('slug', 'network_ops')->value('id');
        DB::table('role_user')->insert([
            'user_id' => $netOps->id,
            'role_id' => $netOpsRoleId,
        ]);
        $this->actingAs($netOps, 'sanctum')
            ->getJson('/api/v1/admin/backups/status')
            ->assertStatus(200)
            ->assertJsonStructure(['data', 'meta']);
    }
}
