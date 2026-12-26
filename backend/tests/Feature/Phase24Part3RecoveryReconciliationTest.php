<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Operations\Services\BackupAndRecoveryService;
use App\Modules\Operations\Services\RecoveryReconciliationService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class Phase24Part3RecoveryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private string $gatewayToken = 'p24_recovery_token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('wifi_roam.radius_internal_token', $this->gatewayToken);
    }

    public function test_post_restore_reconciliation_locks_open_sessions_preserves_spent_quota_and_prevents_revival(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('REC-24');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-REC-24');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-rec-24', '10.240.0.1', 'V7');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-REC-10G', 'CODE_ONLY', 10_000_000_000, 7200, 86400);
        $voucher = app(VoucherGeneratorService::class)
            ->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        // Authorize + consume 3 GB before snapshot
        $auth = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-rec-24',
                'nas_src_ip' => '10.240.0.1',
                'username' => $voucher['username'],
                'password' => '',
                'acct_session_id' => 'sess-rec-24',
            ])
            ->assertOk();

        $classToken = (string) $auth->json('reply:Class');

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-rec-24',
                'nas_src_ip' => '10.240.0.1',
                'acct_session_id' => 'sess-rec-24',
                'status_type' => 'Interim-Update',
                'in_octets' => 3_000_000_000,
                'out_octets' => 0,
                'session_time' => 600,
                'class_token' => $classToken,
            ])
            ->assertOk()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('delta_bytes', 3_000_000_000);

        // Simulate post-restore reconciliation command with --lock-open-sessions
        $exitCode = Artisan::call('wifi-roam:verify-recovery-state', ['--lock-open-sessions' => true]);
        $this->assertSame(0, $exitCode);

        $service = app(RecoveryReconciliationService::class);
        $audit = $service->verifyAndReconcile(false);

        $this->assertTrue($audit['passed']);
        $this->assertSame(0, $audit['ledger']['imbalanced_entries']);
        $this->assertSame(0, $audit['quotas']['invariant_violations']);
        $this->assertSame(0, $audit['statement_archives']['sha256_mismatches']);
        $this->assertSame(3_000_000_000, $audit['quotas']['total_confirmed_bytes_consumed']);
        $this->assertSame(0, $audit['sessions']['active_remaining']);
        $this->assertSame(1, $audit['sessions']['uncertain_pending_reconciliation']);
        $reservationId = DB::table('roaming_sessions')->where('voucher_id', $voucher['id'])->value('reservation_id');
        $this->assertNotNull($reservationId);
        $this->assertSame('UNCERTAIN', DB::table('quota_reservations')->where('id', $reservationId)->value('state'));
        $this->assertDatabaseHas('quota_ledger_entries', [
            'voucher_id' => $voucher['id'],
            'reservation_id' => $reservationId,
            'entry_type' => 'LOCK_UNCERTAIN',
            'reason' => 'POST_RESTORE_RECONCILIATION_LOCK',
        ]);

        // Attempt to authorize the same voucher before reconciling UNCERTAIN lock -> MUST BE DENIED (no quota revival!)
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-rec-24',
                'nas_src_ip' => '10.240.0.1',
                'username' => $voucher['username'],
                'password' => '',
                'acct_session_id' => 'sess-rec-24-revival-attempt',
            ])
            ->assertStatus(401);

        // Verify spent quota was NOT revived
        $confirmed = (int) DB::table('voucher_quotas')
            ->where('voucher_id', $voucher['id'])
            ->value('confirmed_bytes_consumed');
        $this->assertSame(3_000_000_000, $confirmed);
    }

    public function test_recovery_reconciliation_detects_corrupted_hotspot_baseline_snapshot(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('REC-HS');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-REC-HS');
        $routerId = SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-rec-hs', '10.240.0.2', 'V7');

        $profileId = DB::table('router_hotspot_profiles')->insertGetId([
            'partner_id' => $partner,
            'network_id' => $net,
            'router_id' => $routerId,
            'profile_name' => 'hsprof1',
            'routeros_version' => '7.16.2',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('router_page_snapshots')->insert([
            'snapshot_uuid' => (string) Str::uuid(),
            'router_hotspot_profile_id' => $profileId,
            'snapshot_kind' => 'ORIGINAL_BASELINE',
            'encrypted_payload' => 'enc_payload_ok',
            'payload_sha256' => 'invalid-not-64-hex',
            'key_ref' => 'vault-key-v1',
            'affected_files_json' => json_encode(['login.html']),
            'immutable_protected' => false,
            'captured_at_utc' => now('UTC'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $audit = app(RecoveryReconciliationService::class)->verifyAndReconcile(false);
        $this->assertFalse($audit['passed']);
        $this->assertSame(1, $audit['hotspot_page_snapshots']['corrupted_or_unprotected']);
    }

    public function test_ingest_isolated_recovery_drill_receipt_verifies_hmac_grades_rpo_rto_and_rejects_forged_or_preflight(): void
    {
        $key = 'file018-independent-test-key-secret-value';
        $service = app(BackupAndRecoveryService::class);
        $snapshotSha = hash('sha256', 'isolated-snapshot-bytes');
        $manifestSha = hash('sha256', 'isolated-manifest-json');

        $payload = [
            'binlogs_replayed' => true,
            'completed_at_utc' => '2026-12-22T09:10:00Z',
            'database_restored' => true,
            'drill_uuid' => '11111111-2222-4333-8444-555555555555',
            'environment_type' => 'ISOLATED_LOCAL',
            'isolated_target_verified' => true,
            'manifest_sha256' => $manifestSha,
            'measured_rpo_seconds' => 420,
            'measured_rto_seconds' => 1200,
            'reconciliation_passed' => true,
            'schema' => BackupAndRecoveryService::RECOVERY_DRILL_RECEIPT_SCHEMA,
            'segments_replayed' => 3,
            'snapshot_sha256' => $snapshotSha,
            'started_at_utc' => '2026-12-22T08:50:00Z',
            'target_server_id' => 9991,
        ];
        ksort($payload);
        $macKey = hash('sha256', "wifi-roam:recovery-drill-receipt-v1\0".$key, true);
        $payload['hmac_sha256'] = hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $macKey);

        // 1. Valid authenticated receipt passes RPO <=900s & RTO <=3600s, keeps safety_hold_released=false
        $ingested = $service->ingestIsolatedRecoveryDrillReceipt($payload, null, $key);
        $this->assertSame('PASSED', $ingested['status']);
        $this->assertSame(420, $ingested['measured_rpo_seconds']);
        $this->assertSame(1200, $ingested['measured_rto_seconds']);
        $this->assertFalse($ingested['safety_hold_released']);
        $this->assertFalse($ingested['deduplicated']);

        // 2. Re-ingesting identical receipt is idempotently deduplicated
        $dup = $service->ingestIsolatedRecoveryDrillReceipt($payload, null, $key);
        $this->assertTrue($dup['deduplicated']);

        // 3. Forged HMAC fails closed
        $forged = $payload;
        $forged['drill_uuid'] = '22222222-2222-4333-8444-555555555555';
        $forged['hmac_sha256'] = str_repeat('a', 64);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RECOVERY_DRILL_RECEIPT_HMAC_FAILED');
        $service->ingestIsolatedRecoveryDrillReceipt($forged, null, $key);
    }
}
