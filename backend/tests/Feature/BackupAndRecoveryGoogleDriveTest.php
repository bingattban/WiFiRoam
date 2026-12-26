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

    public function test_backup_key_file_provisioning_fails_closed_on_missing_or_world_readable_key(): void
    {
        $admin = User::query()->create([
            'name' => 'Key Provisioning Admin',
            'email' => 'key-admin@wifi-roam.test',
            'password' => Hash::make('StrongPass#2026!'),
            'status' => 'ACTIVE',
        ]);
        $roleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $roleId]);

        $service = app(BackupAndRecoveryService::class);

        // 1. Missing configured key file -> must fail closed (never fall back silently)
        config()->set('wifi_roam.backup_policy.encryption_key_file', $this->tmpBackupDir.'/missing.key');
        try {
            $service->createBackupSnapshot($admin, 'MANUAL');
            $this->fail('Expected missing configured key file to fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('BACKUP_ENCRYPTION_KEY_FILE_UNREADABLE', $e->getMessage());
        }

        // 2. World-readable (0644) key file -> must fail closed
        File::ensureDirectoryExists($this->tmpBackupDir, 0750, true);
        $badKeyFile = $this->tmpBackupDir.'/insecure.key';
        file_put_contents($badKeyFile, str_repeat('K', 48)."\n");
        chmod($badKeyFile, 0644);
        config()->set('wifi_roam.backup_policy.encryption_key_file', $badKeyFile);
        try {
            $service->createBackupSnapshot($admin, 'MANUAL');
            $this->fail('Expected world-readable 0644 key file to fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('BACKUP_ENCRYPTION_KEY_FILE_INSECURE_PERMISSIONS', $e->getMessage());
        }

        // 3. Protected 0600 key file -> succeeds, and wrong-key verify fails closed
        chmod($badKeyFile, 0600);
        $snap = $service->createBackupSnapshot($admin, 'MANUAL');
        $this->assertSame('VERIFIED', $snap['local_status']);

        $this->expectException(\RuntimeException::class);
        $service->verifySnapshotIntegrity((int) $snap['id'], $admin, 'wrong-key-material-must-fail');
    }

    public function test_authenticated_host_binlog_receipt_ingestion_rejects_forged_stale_replay_and_regression(): void
    {
        $service = app(BackupAndRecoveryService::class);
        $key = '0123456789abcdef0123456789abcdef0123456789abcdef';

        $sign = static function (array $payload, string $k): array {
            ksort($payload);
            $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $macKey = hash('sha256', "wifi-roam:binlog-host-receipt-v1\0".$k, true);
            $payload['hmac_sha256'] = hash_hmac('sha256', $canonical, $macKey);

            return $payload;
        };

        $sha1 = str_repeat('a', 64);
        $uuid1 = '11111111-1111-4111-8111-111111111111';
        $validReceipt = $sign([
            'schema_version' => 'wifi-roam.binlog-receipt.v1',
            'receipt_uuid' => $uuid1,
            'host_id' => 'vps-prod-01.wifi-roam.local',
            'binlog_file' => 'wifi-roam-bin.000010',
            'binlog_position' => 4096,
            'first_sequence' => 8,
            'last_sequence' => 10,
            'shipped_count' => 3,
            'manifest_sha256' => $sha1,
            'remote_sha256' => $sha1,
            'destination_readback_verified' => true,
            'shipped_at_utc' => now('UTC')->subMinutes(2)->toIso8601String(),
        ], $key);

        // 1. Valid signed receipt -> VERIFIED + chain_valid=true -> RPO state WITHIN_TARGET
        $ingested = $service->ingestHostBinlogReceipt($validReceipt, null, $key);
        $this->assertSame('VERIFIED', $ingested['external_status']);
        $this->assertTrue((bool) $ingested['chain_valid']);
        $this->assertFalse((bool) $ingested['deduplicated']);
        $this->assertSame('WITHIN_TARGET', $service->getStatus()['binlog_rpo_status']['state']);

        // 2. Identical replay -> idempotent deduplicated=true
        $dup = $service->ingestHostBinlogReceipt($validReceipt, null, $key);
        $this->assertTrue((bool) $dup['deduplicated']);

        // 3. Forged signature -> rejected
        $forged = $validReceipt;
        $forged['receipt_uuid'] = '22222222-2222-4222-8222-222222222222';
        $forged['hmac_sha256'] = str_repeat('f', 64);
        try {
            $service->ingestHostBinlogReceipt($forged, null, $key);
            $this->fail('Expected forged HMAC to be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertSame('BINLOG_RECEIPT_INVALID_SIGNATURE', $e->getMessage());
        }

        // 4. Stale receipt (> 30m) -> rejected
        $stale = $sign([
            'schema_version' => 'wifi-roam.binlog-receipt.v1',
            'receipt_uuid' => '33333333-3333-4333-8333-333333333333',
            'host_id' => 'vps-prod-01.wifi-roam.local',
            'binlog_file' => 'wifi-roam-bin.000011',
            'binlog_position' => 1024,
            'first_sequence' => 11,
            'last_sequence' => 11,
            'shipped_count' => 1,
            'manifest_sha256' => $sha1,
            'remote_sha256' => $sha1,
            'destination_readback_verified' => true,
            'shipped_at_utc' => now('UTC')->subMinutes(45)->toIso8601String(),
        ], $key);
        try {
            $service->ingestHostBinlogReceipt($stale, null, $key);
            $this->fail('Expected stale receipt to be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertSame('BINLOG_RECEIPT_STALE_OR_FUTURE', $e->getMessage());
        }

        // 5. Sequence regression (seq 9 after verified seq 10) -> rejected
        $regressed = $sign([
            'schema_version' => 'wifi-roam.binlog-receipt.v1',
            'receipt_uuid' => '44444444-4444-4444-8444-444444444444',
            'host_id' => 'vps-prod-01.wifi-roam.local',
            'binlog_file' => 'wifi-roam-bin.000009',
            'binlog_position' => 512,
            'first_sequence' => 9,
            'last_sequence' => 9,
            'shipped_count' => 1,
            'manifest_sha256' => $sha1,
            'remote_sha256' => $sha1,
            'destination_readback_verified' => true,
            'shipped_at_utc' => now('UTC')->subMinute()->toIso8601String(),
        ], $key);
        try {
            $service->ingestHostBinlogReceipt($regressed, null, $key);
            $this->fail('Expected sequence regression to be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertSame('BINLOG_RECEIPT_SEQUENCE_REGRESSION', $e->getMessage());
        }
    }

    public function test_independent_external_recovery_retrieval_verifies_bytes_hmac_decrypt_and_rejects_corruption_or_quota_exceeded(): void
    {
        $admin = User::query()->create([
            'name' => 'Recovery Retrieval Admin',
            'email' => 'retrieval-admin@wifi-roam.test',
            'password' => Hash::make('StrongPass#2026!'),
            'status' => 'ACTIVE',
        ]);
        $roleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $roleId]);

        config()->set('wifi_roam.backup_policy.google_oauth.client_id', 'test-client-id');
        config()->set('wifi_roam.backup_policy.google_oauth.client_secret', 'test-client-secret');
        config()->set('wifi_roam.backup_policy.google_oauth.redirect_uri', 'https://app.wifi-roam.test/oauth/google/callback');

        $remoteBytes = [];
        $corruptDownload = false;
        $quotaExceeded = false;

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.retrieval-access',
                'refresh_token' => '1//retrieval-refresh',
                'expires_in' => 3600,
            ]),
            'https://www.googleapis.com/drive/v3/about*' => Http::response([
                'user' => ['permissionId' => 'acct-retrieval', 'emailAddress' => 'recovery@example.test'],
                'storageQuota' => ['limit' => '16106127360', 'usage' => '1048576'],
            ]),
            'https://www.googleapis.com/upload/drive/v3/files*' => function (Request $request) use (&$remoteBytes, &$quotaExceeded) {
                if ($quotaExceeded) {
                    return Http::response(['error' => ['errors' => [['reason' => 'storageQuotaExceeded']]]], 403);
                }
                $this->assertSame(1, preg_match('/\r\nContent-Type: application\/octet-stream\r\n\r\n(.*)\r\n--wifi_roam_[a-f0-9]+--$/sD', $request->body(), $m));
                $this->assertSame(1, preg_match('/"name":"([^"]+)"/', $request->body(), $nm));
                $id = 'drv-ret-'.(count($remoteBytes) + 1);
                $remoteBytes[$id] = [
                    'id' => $id,
                    'name' => $nm[1],
                    'bytes' => $m[1],
                    'sha256Checksum' => hash('sha256', $m[1]),
                    'ownedByMe' => true,
                    'trashed' => false,
                    'parents' => ['folder-ret'],
                ];

                return Http::response([
                    'id' => $id,
                    'name' => $nm[1],
                    'sha256Checksum' => $remoteBytes[$id]['sha256Checksum'],
                    'size' => (string) strlen($m[1]),
                ], 200);
            },
            'https://www.googleapis.com/drive/v3/files/*' => function (Request $request) use (&$remoteBytes, &$corruptDownload) {
                $id = basename((string) parse_url($request->url(), PHP_URL_PATH));
                if (! isset($remoteBytes[$id])) {
                    return Http::response([], 404);
                }
                if (str_contains($request->url(), 'alt=media')) {
                    $bytes = $remoteBytes[$id]['bytes'];
                    if ($corruptDownload && ! str_ends_with($remoteBytes[$id]['name'], '.sha256') && ! str_ends_with($remoteBytes[$id]['name'], '.hmac')) {
                        $bytes .= 'CORRUPTED';
                    }

                    return Http::response($bytes, 200, ['Content-Type' => 'application/octet-stream']);
                }

                return Http::response([
                    'id' => $remoteBytes[$id]['id'],
                    'name' => $remoteBytes[$id]['name'],
                    'parents' => $remoteBytes[$id]['parents'],
                    'ownedByMe' => true,
                    'trashed' => false,
                    'sha256Checksum' => $remoteBytes[$id]['sha256Checksum'],
                ], 200);
            },
        ]);

        $state = (string) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/google-drive/oauth/initiate')->json('data.state');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/google-drive/oauth/complete', [
            'code' => 'code-ret',
            'state' => $state,
        ])->assertOk();

        $snap = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/snapshots')
            ->assertCreated()
            ->assertJsonPath('data.external_status', 'VERIFIED');
        $snapId = (int) $snap->json('data.id');

        $service = app(BackupAndRecoveryService::class);
        $stagingDir = $this->tmpBackupDir.'/isolated_retrieve';

        // 1. Valid independent retrieval verifies SHA-256, HMAC, and AES-256-CBC + gzip decrypt
        $retrieved = $service->retrieveVerifiedExternalSnapshot($snapId, $stagingDir, $admin);
        $this->assertTrue((bool) $retrieved['sha256_verified']);
        $this->assertTrue((bool) $retrieved['hmac_verified']);
        $this->assertTrue((bool) $retrieved['decrypt_and_gzip_verified']);
        $this->assertFileExists((string) $retrieved['encrypted_path']);

        // 2. Corrupted download bytes fail closed with GOOGLE_DRIVE_RETRIEVAL_CORRUPT_CHECKSUM
        $corruptDownload = true;
        try {
            $service->retrieveVerifiedExternalSnapshot($snapId, $stagingDir, $admin);
            $this->fail('Expected corrupted external retrieval to fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('GOOGLE_DRIVE_RETRIEVAL_CORRUPT_CHECKSUM', $e->getMessage());
        }

        // 3. Quota exceeded upload preserves local verified backup and marks external FAILED with GOOGLE_DRIVE_QUOTA_EXCEEDED
        $corruptDownload = false;
        $quotaExceeded = true;
        $this->travel(2)->seconds();
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/snapshots')
            ->assertCreated()
            ->assertJsonPath('data.local_status', 'VERIFIED')
            ->assertJsonPath('data.external_status', 'FAILED')
            ->assertJsonPath('data.failure_reason', 'GOOGLE_DRIVE_QUOTA_EXCEEDED');

        // 4. An expired credential without refresh token must request a reconnect
        // before download or staging. No provider request is allowed.
        DB::table('backup_provider_connections')->where('provider', 'google_drive')->update([
            'encrypted_refresh_token' => null,
            'token_expires_at_utc' => now('UTC')->subMinute(),
        ]);
        $sentBefore = count(Http::recorded());
        $staleStagingDir = $this->tmpBackupDir.'/expired_token_retrieve';
        try {
            $service->retrieveVerifiedExternalSnapshot($snapId, $staleStagingDir, $admin);
            $this->fail('Expected expired token without refresh credential to fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('GOOGLE_DRIVE_OAUTH_RECONNECT_REQUIRED', $e->getMessage());
        }
        $this->assertSame($sentBefore, count(Http::recorded()));
        $this->assertDirectoryDoesNotExist($staleStagingDir);
    }
}
