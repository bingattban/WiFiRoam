<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Core\Services\ProductionBootstrapService;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Operations\Services\PlatformUpdaterService;
use App\Modules\Operations\Services\RecoveryReconciliationService;
use App\Modules\Operations\Services\RollbackRecoveryService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

/**
 * Step 25.8 (A41) — Complete Upgrade, Failure Injection & Recovery Qualification
 * with Existing Synthetic Data (users, cards/vouchers, reservations, usage,
 * double-entry journals, tariffs, statements, archives, keys & configuration).
 */
final class Phase25Part3UpgradeAndRecoveryQualificationTest extends TestCase
{
    use RefreshDatabase;

    private string $gatewayToken = 'p25_qual_radius_token_min_24_chars';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('wifi_roam.radius_internal_token', $this->gatewayToken);
        Cache::forget(PlatformUpdaterService::LOCK_KEY);
        Cache::forget(PlatformUpdaterService::VERSION_CACHE_KEY);
        Cache::forget(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY);
    }

    protected function tearDown(): void
    {
        Cache::forget(PlatformUpdaterService::LOCK_KEY);
        Cache::forget(PlatformUpdaterService::VERSION_CACHE_KEY);
        Cache::forget(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY);
        parent::tearDown();
    }

    public function test_clean_install_bootstrap_supported_upgrade_failure_injection_and_recovery_reconciliation_preserve_all_records(): void
    {
        // 1. Clean-install protected super_admin bootstrap (0600 password file, no static password)
        $pwFile = '/tmp/wifi_roam_qual_25_8_pw_'.Str::random(6);
        try {
            /** @var ProductionBootstrapService $bootstrap */
            $bootstrap = app(ProductionBootstrapService::class);
            $boot = $bootstrap->initializeFirstSuperAdmin(
                'Qualification Super Admin',
                'qual-admin-25-8@wifi-roam.test',
                'qual-admin-25-8',
                null,
                $pwFile,
            );
            $this->assertFileExists($pwFile);
            $this->assertSame(0600, fileperms($pwFile) & 0777);
            $superAdmin = User::query()->where('email', $boot['email'])->firstOrFail();
        } finally {
            if (is_file($pwFile)) {
                unlink($pwFile);
            }
        }

        // 2. Seed existing synthetic data: partner, network, router, package, voucher, session, 3 GB usage, outbox/ledger
        $partner = SyntheticRoamingFixtures::createPartner('QUAL-25');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-QUAL-25');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-qual-25', '10.250.0.25', 'V7');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-QUAL-10G', 'CODE_ONLY', 10_000_000_000, 7200, 86400);
        $voucher = app(VoucherGeneratorService::class)
            ->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $auth = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-qual-25',
                'nas_src_ip' => '10.250.0.25',
                'username' => $voucher['username'],
                'password' => '',
                'acct_session_id' => 'sess-qual-25-1',
            ])
            ->assertOk();

        $classToken = (string) $auth->json('reply:Class');

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-qual-25',
                'nas_src_ip' => '10.250.0.25',
                'acct_session_id' => 'sess-qual-25-1',
                'status_type' => 'Interim-Update',
                'in_octets' => 3_000_000_000,
                'out_octets' => 0,
                'session_time' => 900,
                'class_token' => $classToken,
            ])
            ->assertOk()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('delta_bytes', 3_000_000_000);

        // Publish approved tariff & commission rule + open monthly period so real double-entry journals post
        app(AccountingPeriodService::class)->openCurrentPeriod();
        $tariffManager = app(TariffManagerService::class);
        $tariffManager->publishTariffVersion(
            partnerId: $partner,
            packageId: null,
            ratePerGb: '100.0000',
            currencyCode: 'YER',
            effectiveFromUtc: now('UTC')->subDay(),
            approvedByUserId: $superAdmin->id,
        );
        $tariffManager->publishPlatformCommissionRule(
            ratePercent: '20.0000',
            fixedAmount: '0.0000',
            currencyCode: 'YER',
            effectiveFromUtc: now('UTC')->subDay(),
        );

        // Drain durable outbox to post authoritative double-entry ledger records
        app(UsageBillingService::class)->processPendingOutbox();

        $confirmedBefore = (int) DB::table('voucher_quotas')
            ->where('voucher_id', $voucher['id'])
            ->value('confirmed_bytes_consumed');
        $journalCountBefore = DB::table('journal_entries')->count();
        $usageCountBefore = DB::table('accepted_usage_records')->count();

        $this->assertSame(3_000_000_000, $confirmedBefore);
        $this->assertGreaterThanOrEqual(1, $usageCountBefore);
        $this->assertGreaterThanOrEqual(1, $journalCountBefore);

        // 3. Panel-triggered supported upgrade (1.0.0-alpha.1 -> 1.0.0-alpha.2)
        $this->actingAs($superAdmin, 'sanctum');
        $digest = str_repeat('e', 64);
        $backupDigest = str_repeat('f', 64);
        $snapshotTimestamp = now('UTC')->subMinutes(5);

        $this->postJson('/api/v1/admin/system/updates/apply', [
            'target_version' => '1.0.0-alpha.2',
            'release_tag' => 'v1.0.0-alpha.2',
            'artifact_sha256' => $digest,
            'expected_sha256' => $digest,
            'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
            'backup_manifest' => [
                'backup_file' => '/var/backups/wifi-roam/qual-25-8.sql.gz.enc',
                'sha256' => $backupDigest,
                'encrypted' => true,
                'verified' => true,
                'status' => 'ok',
            ],
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'SUCCEEDED')
            ->assertJsonPath('data.current_version', '1.0.0-alpha.2')
            ->assertJsonPath('data.post_update_health_passed', true);

        // Verify zero duplicate postings and exact preservation of spent quota
        $this->assertSame($confirmedBefore, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'));
        $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());

        // 4. Failure injection on next upgrade (1.0.0-alpha.2 -> 1.0.0-alpha.3)
        $this->postJson('/api/v1/admin/system/updates/apply', [
            'target_version' => '1.0.0-alpha.3',
            'release_tag' => 'v1.0.0-alpha.3',
            'artifact_sha256' => $digest,
            'expected_sha256' => $digest,
            'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
            'simulate_failure' => 'migration_failure',
            'backup_manifest' => [
                'backup_file' => '/var/backups/wifi-roam/qual-25-8.sql.gz.enc',
                'sha256' => $backupDigest,
                'encrypted' => true,
                'verified' => true,
                'status' => 'ok',
            ],
        ])
            ->assertStatus(500)
            ->assertJsonPath('data.status', 'FAILED')
            ->assertJsonPath('data.current_version', '1.0.0-alpha.2')
            ->assertJsonPath('data.recovery_grant_hold_active', true);

        // 5. Blind rollback MUST be denied due to post-snapshot activity (accepted_usage_records / roaming_sessions)
        $this->postJson('/api/v1/admin/system/updates/rollback', [
            'mode' => 'SCHEMA_RECOVERY',
            'target_version' => '1.0.0-alpha.1',
            'backup_manifest_ref' => '/var/backups/wifi-roam/qual-25-8.sql.gz.enc',
            'backup_sha256' => $backupDigest,
            'backup_encrypted' => true,
            'backup_verified' => true,
            'backup_timestamp_utc' => $snapshotTimestamp->toIso8601String(),
            'approved_recovery_procedure' => false,
        ])
            ->assertStatus(409)
            ->assertJsonPath('data.failure_code', 'ROLLBACK_DENIED_INTERVENING_ACTIVITY');

        // 6. Approved schema recovery locks open ACTIVE session and blocks any new roaming grant until reconciliation
        $this->postJson('/api/v1/admin/system/updates/rollback', [
            'mode' => 'SCHEMA_RECOVERY',
            'target_version' => '1.0.0-alpha.1',
            'backup_manifest_ref' => '/var/backups/wifi-roam/qual-25-8.sql.gz.enc',
            'backup_sha256' => $backupDigest,
            'backup_encrypted' => true,
            'backup_verified' => true,
            'backup_timestamp_utc' => $snapshotTimestamp->toIso8601String(),
            'approved_recovery_procedure' => true,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.recovery_grant_hold_active', true)
            ->assertJsonPath('data.new_grants_blocked', true);

        // Verify RADIUS gateway refuses new grant while recovery hold is active
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-qual-25',
                'nas_src_ip' => '10.250.0.25',
                'username' => $voucher['username'],
                'password' => '',
                'acct_session_id' => 'sess-qual-25-blocked',
            ])
            ->assertStatus(401);

        // 7. Run reconciliation and release recovery hold
        $this->postJson('/api/v1/admin/system/updates/reconcile-release-hold')
            ->assertStatus(200)
            ->assertJsonPath('data.released', true)
            ->assertJsonPath('data.recovery_grant_hold_active', false);

        // Final invariant check: spent quota preserved, zero imbalanced journals, open session locked conservatively
        $finalAudit = app(RecoveryReconciliationService::class)->verifyAndReconcile(false);
        $this->assertTrue($finalAudit['passed']);
        $this->assertSame(0, $finalAudit['ledger']['imbalanced_entries']);
        $this->assertSame(0, $finalAudit['quotas']['invariant_violations']);
        $this->assertSame(0, $finalAudit['statement_archives']['sha256_mismatches']);
        $this->assertSame(3_000_000_000, $finalAudit['quotas']['total_confirmed_bytes_consumed']);
        $this->assertSame(0, $finalAudit['sessions']['active_remaining']);
        $this->assertSame(1, $finalAudit['sessions']['uncertain_pending_reconciliation']);
        $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());
    }

    public function test_two_real_versioned_artifacts_preserve_login_page_baselines_jobs_and_reject_implicit_device_mutations(): void
    {
        $superAdmin = User::query()->create([
            'name' => 'Hotspot Qual Admin',
            'email' => 'qual-hotspot-25-8@wifi-roam.test',
            'password' => bcrypt('StrongQualPass!2026'),
            'status' => 'ACTIVE',
        ]);
        $roleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $superAdmin->id, 'role_id' => $roleId]);

        $partner = SyntheticRoamingFixtures::createPartner('QUAL-LP-25');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-QUAL-LP-25');
        $routerId = SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-qual-lp-25', '10.250.0.26', 'V7');

        $designId = DB::table('login_page_designs')->insertGetId([
            'slug' => 'qual-design-25-8',
            'name_ar' => 'تصميم تأهيل 25.8',
            'name_en' => 'Qualification Design 25.8',
            'design_tokens_json' => json_encode(['primary' => '#0f4c81']),
            'strings_json' => json_encode(['ar' => 'تجوال واي فاي', 'en' => 'Wi-Fi Roam']),
            'status' => 'APPROVED',
            'created_by_user_id' => $superAdmin->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $releaseV1Id = DB::table('login_page_releases')->insertGetId([
            'design_id' => $designId,
            'version_number' => 1,
            'release_tag' => 'lp-qual-v1',
            'rendered_unified_page_html' => '<html><body>v1</body></html>',
            'rendered_button_snippet_html' => '<a href="wifi-roam-login.html">Wi-Fi Roam</a>',
            'design_tokens_json' => json_encode(['primary' => '#0f4c81']),
            'content_sha256' => hash('sha256', '<html><body>v1</body></html>'),
            'status' => 'APPROVED',
            'approved_by_user_id' => $superAdmin->id,
            'approved_at_utc' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $releaseV2Id = DB::table('login_page_releases')->insertGetId([
            'design_id' => $designId,
            'version_number' => 2,
            'release_tag' => 'lp-qual-v2',
            'rendered_unified_page_html' => '<html><body>v2</body></html>',
            'rendered_button_snippet_html' => '<a href="wifi-roam-login.html">Wi-Fi Roam v2</a>',
            'design_tokens_json' => json_encode(['primary' => '#0f4c81']),
            'content_sha256' => hash('sha256', '<html><body>v2</body></html>'),
            'status' => 'APPROVED',
            'approved_by_user_id' => $superAdmin->id,
            'approved_at_utc' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $observedHash = hash('sha256', '<html><body>v1</body></html>');
        $profileId = DB::table('router_hotspot_profiles')->insertGetId([
            'partner_id' => $partner,
            'network_id' => $net,
            'router_id' => $routerId,
            'profile_name' => 'hsprof-qual',
            'routeros_version' => '7.16.2',
            'persistent_storage_path' => 'flash/hotspot',
            'consent_recorded' => true,
            'consent_actor_ref' => 'owner-qual-25-8',
            'consent_recorded_at_utc' => now('UTC'),
            'compatibility_status' => 'COMPATIBLE',
            'placement_anchor' => 'BEFORE_BODY_CLOSE',
            'button_visible' => true,
            'desired_release_id' => $releaseV2Id,
            'observed_release_id' => $releaseV1Id,
            'observed_content_hash' => $observedHash,
            'deployment_status' => 'PENDING',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $baselineSnapId = DB::table('router_page_snapshots')->insertGetId([
            'snapshot_uuid' => (string) Str::uuid(),
            'router_hotspot_profile_id' => $profileId,
            'snapshot_kind' => 'ORIGINAL_BASELINE',
            'encrypted_payload' => 'enc:original-baseline-v1',
            'payload_sha256' => hash('sha256', 'original-baseline-v1'),
            'key_ref' => 'external-owner-vault:key-v1',
            'affected_files_json' => json_encode(['flash/hotspot/login.html']),
            'immutable_protected' => true,
            'captured_by_user_id' => $superAdmin->id,
            'captured_at_utc' => now('UTC'),
            'verified_at_utc' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $preOpSnapId = DB::table('router_page_snapshots')->insertGetId([
            'snapshot_uuid' => (string) Str::uuid(),
            'router_hotspot_profile_id' => $profileId,
            'snapshot_kind' => 'PRE_OPERATION',
            'encrypted_payload' => 'enc:pre-op-v1',
            'payload_sha256' => hash('sha256', 'pre-op-v1'),
            'key_ref' => 'external-owner-vault:key-v1',
            'affected_files_json' => json_encode(['flash/hotspot/login.html', 'flash/hotspot/wifi-roam-login.html']),
            'immutable_protected' => true,
            'captured_by_user_id' => $superAdmin->id,
            'captured_at_utc' => now('UTC'),
            'verified_at_utc' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        DB::table('router_hotspot_profiles')->where('id', $profileId)->update([
            'original_baseline_snapshot_id' => $baselineSnapId,
            'pre_operation_snapshot_id' => $preOpSnapId,
        ]);

        DB::table('login_page_deployment_jobs')->insert([
            [
                'job_uuid' => (string) Str::uuid(),
                'idempotency_key' => 'qual-lp-completed-'.Str::random(6),
                'router_hotspot_profile_id' => $profileId,
                'operation_type' => 'DEPLOY_ADDITIVE_BUTTON',
                'target_release_id' => $releaseV1Id,
                'status' => 'VERIFIED',
                'actor_user_id' => $superAdmin->id,
                'approved_by_user_id' => $superAdmin->id,
                'started_at_utc' => now('UTC')->subMinutes(10),
                'completed_at_utc' => now('UTC')->subMinutes(9),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ],
            [
                'job_uuid' => (string) Str::uuid(),
                'idempotency_key' => 'qual-lp-pending-'.Str::random(6),
                'router_hotspot_profile_id' => $profileId,
                'operation_type' => 'DEPLOY_ADDITIVE_BUTTON',
                'target_release_id' => $releaseV2Id,
                'status' => 'AWAITING_VERIFICATION',
                'actor_user_id' => $superAdmin->id,
                'approved_by_user_id' => $superAdmin->id,
                'started_at_utc' => now('UTC')->subMinutes(2),
                'completed_at_utc' => null,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ],
        ]);

        $releaseDir = storage_path('app/qual_releases_25_8_'.uniqid('', true));
        File::ensureDirectoryExists($releaseDir);
        config()->set('wifi_roam.updater.trusted_release_dir', $releaseDir);
        config()->set('wifi_roam.updater.require_disk_artifact_verification', true);

        $artifactV2 = $releaseDir.'/wifi-roam-1.0.0-alpha.2.tar.gz';
        $artifactV3 = $releaseDir.'/wifi-roam-1.0.0-alpha.3.tar.gz';
        file_put_contents($artifactV2, 'wifi-roam-release-artifact-1.0.0-alpha.2-bytes');
        file_put_contents($artifactV3, 'wifi-roam-release-artifact-1.0.0-alpha.3-bytes');
        $shaV2 = (string) hash_file('sha256', $artifactV2);
        $shaV3 = (string) hash_file('sha256', $artifactV3);
        $backupDigest = str_repeat('a', 64);

        try {
            $this->actingAs($superAdmin, 'sanctum');

            // 1. Implicit router login page auto-deploy MUST be refused fail-closed (LP-03/LP-04)
            $this->postJson('/api/v1/admin/system/updates/apply', [
                'target_version' => '1.0.0-alpha.2',
                'release_tag' => 'v1.0.0-alpha.2',
                'artifact_path' => $artifactV2,
                'artifact_sha256' => $shaV2,
                'expected_sha256' => $shaV2,
                'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
                'auto_deploy_login_pages' => true,
            ])
                ->assertStatus(422)
                ->assertJsonPath('data.failure_code', 'IMPLICIT_LOGIN_PAGE_DEPLOY_FORBIDDEN');

            // 2. Real on-disk artifact #1 (1.0.0-alpha.1 -> 1.0.0-alpha.2) succeeds without touching device pages
            $this->postJson('/api/v1/admin/system/updates/apply', [
                'target_version' => '1.0.0-alpha.2',
                'release_tag' => 'v1.0.0-alpha.2',
                'artifact_path' => $artifactV2,
                'artifact_sha256' => $shaV2,
                'expected_sha256' => $shaV2,
                'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
                'backup_manifest' => [
                    'backup_file' => '/var/backups/wifi-roam/qual-lp-25-8.sql.gz.enc',
                    'sha256' => $backupDigest,
                    'encrypted' => true,
                    'verified' => true,
                    'status' => 'ok',
                ],
            ])
                ->assertStatus(200)
                ->assertJsonPath('data.status', 'SUCCEEDED')
                ->assertJsonPath('data.disk_artifact_verified', true)
                ->assertJsonPath('data.auto_deploy_login_pages', false)
                ->assertJsonPath('data.login_page_records_preserved', true);

            // 3. Real on-disk artifact #2 (1.0.0-alpha.2 -> 1.0.0-alpha.3) with injected migration failure halts safely
            $this->postJson('/api/v1/admin/system/updates/apply', [
                'target_version' => '1.0.0-alpha.3',
                'release_tag' => 'v1.0.0-alpha.3',
                'artifact_path' => $artifactV3,
                'artifact_sha256' => $shaV3,
                'expected_sha256' => $shaV3,
                'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
                'simulate_failure' => 'migration_failure',
                'backup_manifest' => [
                    'backup_file' => '/var/backups/wifi-roam/qual-lp-25-8.sql.gz.enc',
                    'sha256' => $backupDigest,
                    'encrypted' => true,
                    'verified' => true,
                    'status' => 'ok',
                ],
            ])
                ->assertStatus(500)
                ->assertJsonPath('data.status', 'FAILED')
                ->assertJsonPath('data.current_version', '1.0.0-alpha.2');

            // 4. Attempting to overwrite device login pages via app rollback MUST be refused (LP-04/LP-05)
            $this->postJson('/api/v1/admin/system/updates/rollback', [
                'mode' => 'IMAGE_ROLLBACK',
                'target_version' => '1.0.0-alpha.1',
                'schema_compatible' => true,
                'rollback_router_login_pages' => true,
            ])
                ->assertStatus(422)
                ->assertJsonPath('data.failure_code', 'DEVICE_PAGE_ROLLBACK_MUST_BE_SEPARATE');

            // 5. Compatible image rollback preserves all page baselines, snapshots, desired/observed state & jobs
            $this->postJson('/api/v1/admin/system/updates/rollback', [
                'mode' => 'IMAGE_ROLLBACK',
                'target_version' => '1.0.0-alpha.1',
                'schema_compatible' => true,
            ])
                ->assertStatus(200)
                ->assertJsonPath('data.device_login_pages_touched', false)
                ->assertJsonPath('data.login_page_metadata_preserved', true);

            $profileAfter = DB::table('router_hotspot_profiles')->where('id', $profileId)->first();
            $this->assertNotNull($profileAfter);
            $this->assertSame($releaseV2Id, (int) $profileAfter->desired_release_id);
            $this->assertSame($releaseV1Id, (int) $profileAfter->observed_release_id);
            $this->assertSame($observedHash, $profileAfter->observed_content_hash);
            $this->assertTrue((bool) $profileAfter->button_visible);
            $this->assertSame($baselineSnapId, (int) $profileAfter->original_baseline_snapshot_id);
            $this->assertSame($preOpSnapId, (int) $profileAfter->pre_operation_snapshot_id);
            $this->assertSame(2, DB::table('router_page_snapshots')->where('router_hotspot_profile_id', $profileId)->count());
            $this->assertSame(1, DB::table('login_page_deployment_jobs')->where('router_hotspot_profile_id', $profileId)->where('status', 'VERIFIED')->count());
            $this->assertSame(1, DB::table('login_page_deployment_jobs')->where('router_hotspot_profile_id', $profileId)->where('status', 'AWAITING_VERIFICATION')->count());
        } finally {
            File::deleteDirectory($releaseDir);
        }
    }
}
