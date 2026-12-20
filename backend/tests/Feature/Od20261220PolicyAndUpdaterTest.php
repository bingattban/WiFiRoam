<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Operations\Services\PlatformUpdaterService;
use App\Modules\Packages\Services\PackageManagerService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class Od20261220PolicyAndUpdaterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_adr012_supports_four_package_models_and_keeps_deferred_models_fail_closed(): void
    {
        $pkgService = app(PackageManagerService::class);
        $admin = $this->createAdmin();

        // DATA_ONLY with unlimited_speed = true (separate from unlimited data!)
        $dataOnly = $pkgService->createPackageWithInitialVersion([
            'code' => 'PKG-DATA-UNLIM-SPD',
            'name_ar' => 'باقة بيانات سرعة مفتوحة',
            'name_en' => 'Data Only Unlimited Speed',
            'package_model' => 'DATA_ONLY',
            'unlimited_speed' => true,
            'credential_mode' => 'CODE_ONLY',
            'data_limit_bytes' => 5_000_000_000,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 2048,
            'rate_limit_down_kbps' => 10240,
            'list_price' => '1000.0000',
            'currency_code' => 'YER',
        ], (int) $admin->id);

        $this->assertSame('DATA_ONLY', $dataOnly['package_model']);
        $this->assertTrue((bool) DB::table('package_versions')->where('id', $dataOnly['version_id'])->value('unlimited_speed'));

        // TIME_ONLY is fail-closed by default unless explicitly approved
        try {
            $pkgService->createPackageWithInitialVersion([
                'code' => 'PKG-TIME-DENIED',
                'name_ar' => 'باقة وقت',
                'name_en' => 'Time Only',
                'package_model' => 'TIME_ONLY',
                'credential_mode' => 'CODE_ONLY',
                'data_limit_bytes' => 0,
                'time_limit_seconds' => 3600,
                'validity_duration_seconds' => 86400,
                'rate_limit_up_kbps' => 2048,
                'rate_limit_down_kbps' => 10240,
                'list_price' => '500.0000',
                'currency_code' => 'YER',
            ], (int) $admin->id);
            $this->fail('Expected DEFERRED_PACKAGE_MODEL_DISABLED.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('DEFERRED_PACKAGE_MODEL_DISABLED', $e->getMessage());
        }

        // COMBINED package succeeds with explicit data + time bounds
        $combined = $pkgService->createPackageWithInitialVersion([
            'code' => 'PKG-COMBINED-OK',
            'name_ar' => 'باقة مدمجة',
            'name_en' => 'Combined Plan',
            'package_model' => 'COMBINED',
            'credential_mode' => 'CODE_ONLY',
            'data_limit_bytes' => 2_000_000_000,
            'time_limit_seconds' => 7200,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 2048,
            'rate_limit_down_kbps' => 10240,
            'list_price' => '1500.0000',
            'currency_code' => 'YER',
        ], (int) $admin->id);
        $this->assertSame('COMBINED', $combined['package_model']);

        // DATA_UNLIMITED is also fail-closed by default
        try {
            $pkgService->createPackageWithInitialVersion([
                'code' => 'PKG-UNLIM-DENIED',
                'name_ar' => 'باقة مفتوحة',
                'name_en' => 'Unlimited Denied',
                'package_model' => 'DATA_UNLIMITED',
                'credential_mode' => 'CODE_ONLY',
                'data_limit_bytes' => 0,
                'validity_duration_seconds' => 86400,
                'rate_limit_up_kbps' => 2048,
                'rate_limit_down_kbps' => 10240,
                'list_price' => '2500.0000',
                'currency_code' => 'YER',
            ], (int) $admin->id);
            $this->fail('Expected DEFERRED_PACKAGE_MODEL_DISABLED for DATA_UNLIMITED.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('DEFERRED_PACKAGE_MODEL_DISABLED', $e->getMessage());
        }
    }

    public function test_step_25_4_updater_verifies_real_on_disk_artifact_sha256_inside_trusted_dir(): void
    {
        $admin = $this->createAdmin();
        $releaseDir = storage_path('app/test_releases_'.uniqid('', true));
        File::ensureDirectoryExists($releaseDir);
        config()->set('wifi_roam.updater.trusted_release_dir', $releaseDir);
        config()->set('wifi_roam.updater.require_disk_artifact_verification', true);

        $artifactPath = $releaseDir.'/wifi-roam-1.0.0-alpha.2.tar.gz';
        file_put_contents($artifactPath, 'trusted-release-bundle-payload');
        $realSha = hash_file('sha256', $artifactPath);

        try {
            $updater = app(PlatformUpdaterService::class);

            // Mismatched SHA-256 must fail closed
            $bad = $updater->executeUpdate($admin, [
                'target_version' => '1.0.0-alpha.2',
                'release_tag' => 'v1.0.0-alpha.2',
                'artifact_path' => $artifactPath,
                'artifact_sha256' => str_repeat('a', 64),
                'expected_sha256' => str_repeat('a', 64),
                'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
                'signature_verified' => true,
                'backup_manifest' => [
                    'backup_file' => '/var/backups/wifi-roam/mariadb-disk-01.sql.gz.enc',
                    'encrypted' => true,
                    'sha256' => str_repeat('b', 64),
                    'verified' => true,
                    'status' => 'ok',
                ],
            ]);
            $this->assertSame('PREFLIGHT_FAILED', $bad['data']['status']);
            $this->assertSame('ARTIFACT_DIGEST_MISMATCH', $bad['data']['failure_code']);

            // Exact matching on-disk SHA-256 succeeds
            $ok = $updater->executeUpdate($admin, [
                'target_version' => '1.0.0-alpha.2',
                'release_tag' => 'v1.0.0-alpha.2',
                'artifact_path' => $artifactPath,
                'artifact_sha256' => $realSha,
                'expected_sha256' => $realSha,
                'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
                'signature_verified' => true,
                'backup_manifest' => [
                    'backup_file' => '/var/backups/wifi-roam/mariadb-disk-02.sql.gz.enc',
                    'encrypted' => true,
                    'sha256' => str_repeat('c', 64),
                    'verified' => true,
                    'status' => 'ok',
                ],
            ]);
            $this->assertSame('SUCCEEDED', $ok['data']['status']);
            $this->assertSame('1.0.0-alpha.2', $ok['data']['current_version']);
        } finally {
            File::deleteDirectory($releaseDir);
        }
    }

    private function createAdmin(): User
    {
        $admin = User::query()->create([
            'name' => 'Policy Admin',
            'email' => 'policy-admin@wifi-roam.test',
            'password' => Hash::make('StrongPass#2026!'),
            'status' => 'ACTIVE',
        ]);
        $roleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert([
            'user_id' => $admin->id,
            'role_id' => $roleId,
        ]);

        return $admin;
    }
}
