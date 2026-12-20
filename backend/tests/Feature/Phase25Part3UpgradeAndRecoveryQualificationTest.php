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
}
