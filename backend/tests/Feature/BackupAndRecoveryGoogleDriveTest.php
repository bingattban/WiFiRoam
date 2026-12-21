<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertJsonPath('data.external_status', 'NOT_CONFIGURED');

        $snap1Filename = (string) $snap1->json('data.filename');
        $this->assertStringContainsString('Asia-Aden__UTC-', $snap1Filename);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $snap1Filename);

        // 3. Independent SHA-256 + AES-256-CBC decrypt verification & isolated recovery drill
        $snap1Id = (int) $snap1->json('data.id');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/backups/snapshots/{$snap1Id}/verify")
            ->assertStatus(200)
            ->assertJsonPath('data.sha256_verified', true)
            ->assertJsonPath('data.decrypt_and_gzip_verified', true);

        $drill = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/backups/snapshots/{$snap1Id}/recovery-drill");
        $drill->assertStatus(201)
            ->assertJsonPath('data.status', 'PASSED')
            ->assertJsonPath('data.reconciliation_passed', true);

        // 4. MariaDB binary log checkpoint shipping (excluded from 20 full-snapshot cap)
        $binlogRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/binlogs/ship');
        $binlogRes->assertStatus(201)
            ->assertJsonPath('data.external_status', 'LOCAL_ONLY');

        // 5. Google Drive OAuth 2.0 flow (faked HTTP transport, narrow drive.file scope, encrypted tokens, unknown quota)
        config()->set('wifi_roam.backup_policy.google_oauth.client_id', 'test-client-id');
        config()->set('wifi_roam.backup_policy.google_oauth.client_secret', 'test-client-secret');
        config()->set('wifi_roam.backup_policy.google_oauth.redirect_uri', 'https://app.wifi-roam.test/oauth/google/callback');

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.test-access-token',
                'refresh_token' => '1//test-refresh-token',
                'expires_in' => 3600,
            ], 200),
            'https://www.googleapis.com/drive/v3/about*' => Http::response([], 503), // simulate unavailable quota -> must report unknown!
            'https://www.googleapis.com/upload/drive/v3/files*' => Http::response([
                'id' => 'gdrive-file-001',
                'name' => 'backup.sql.gz.enc',
                'size' => '1024',
            ], 200),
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

        // Trigger external verified backup
        $snap2 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/snapshots');
        $snap2->assertStatus(201)
            ->assertJsonPath('data.local_status', 'VERIFIED')
            ->assertJsonPath('data.external_status', 'VERIFIED')
            ->assertJsonPath('data.external_file_id', 'gdrive-file-001');

        // 6. Disconnect Google Drive MUST NOT delete existing backups
        $disc = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/backups/google-drive/disconnect');
        $disc->assertStatus(200)->assertJsonPath('data.status', 'DISCONNECTED');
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
