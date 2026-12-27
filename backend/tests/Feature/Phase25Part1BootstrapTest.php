<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\Services\ProductionBootstrapService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class Phase25Part1BootstrapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_production_env_validation_rejects_debug_and_weak_radius_token(): void
    {
        $service = app(ProductionBootstrapService::class);

        config()->set('app.env', 'production');
        config()->set('app.debug', true);
        config()->set('wifi_roam.radius_internal_token', 'change_me_short');

        $errors = $service->validateEnvironmentConfig();
        $this->assertNotEmpty($errors);
        $this->assertTrue(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'APP_DEBUG')));
        $this->assertTrue(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'RADIUS_REST_INTERNAL_TOKEN')));
    }

    public function test_production_env_validation_enforces_governance_invariants_and_hardening_audit(): void
    {
        $service = app(ProductionBootstrapService::class);
        config()->set('app.env', 'production');
        config()->set('app.debug', false);
        config()->set('database.default', 'mariadb');
        config()->set('wifi_roam.radius_internal_token', str_repeat('a1b2c3d4', 4));
        config()->set('wifi_roam.release_access.agent_sales_enabled', true);
        config()->set('wifi_roam.release_access.customer_accounts_enabled', true);
        config()->set('wifi_roam.commercial_policy.allow_customer_refunds', true);

        $errors = $service->validateEnvironmentConfig();
        $this->assertSame(1, collect($errors)->filter(fn (string $e): bool => str_contains($e, 'RELEASE_ACCESS_VIOLATION'))->count());
        $this->assertTrue(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'agent_sales_enabled')));
        $this->assertFalse(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'customer_accounts_enabled')));
        $this->assertTrue(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'COMMERCIAL_POLICY_VIOLATION')));

        $warnings = $service->auditProductionHardeningWarnings();
        $this->assertTrue(collect($warnings)->contains(fn (string $w): bool => str_contains($w, 'WIFI_ROAM_ENFORCE_PRIVILEGED_MFA')));
        $this->assertTrue(collect($warnings)->contains(fn (string $w): bool => str_contains($w, 'WIFI_ROAM_RADIUS_REQUIRE_NAS_SOURCE_IP')));
    }

    public function test_bootstrap_creates_first_super_admin_with_0600_password_file_and_refuses_overwrite(): void
    {
        config()->set('app.env', 'production');
        config()->set('app.debug', false);
        config()->set('database.default', 'mariadb');
        config()->set('wifi_roam.radius_internal_token', str_repeat('a1b2c3d4', 4));

        $passFile = storage_path('app/test_initial_admin_p25.pass');
        @unlink($passFile);

        // Invalid identity must fail before any protected credential is written.
        $this->assertSame(1, Artisan::call('wifi-roam:bootstrap-admin', [
            '--email' => 'owner@wifi-roam.test',
            '--username' => 'invalid@name',
            '--password-file' => $passFile,
        ]));
        $this->assertStringContainsString('INVALID_ADMIN_USERNAME', Artisan::output());
        $this->assertFileDoesNotExist($passFile);
        $this->assertDatabaseCount('users', 0);

        $exit = Artisan::call('wifi-roam:bootstrap-admin', [
            '--email' => 'owner@wifi-roam.test',
            '--username' => 'Owner.Admin',
            '--password-file' => $passFile,
        ]);

        $this->assertSame(0, $exit);
        $this->assertFileExists($passFile);
        $this->assertSame(0600, fileperms($passFile) & 0777);
        $this->assertDatabaseHas('users', ['email' => 'owner@wifi-roam.test', 'username' => 'owner.admin']);

        $generatedPass = trim((string) file_get_contents($passFile));
        $this->assertGreaterThanOrEqual(24, strlen($generatedPass));
        $this->assertTrue(Hash::check($generatedPass, (string) DB::table('users')->where('email', 'owner@wifi-roam.test')->value('password')));

        // Generated password must NEVER appear in command output
        $this->assertStringNotContainsString($generatedPass, Artisan::output());

        // Verify actual login and mandatory MFA enrollment for the first administrator.
        config(['wifi_roam.enforce_privileged_mfa' => true]);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@wifi-roam.test',
            'password' => $generatedPass,
        ])->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', [
            'username' => 'OWNER.ADMIN',
            'password' => $generatedPass,
        ])->assertOk()
            ->assertJsonPath('data.user.username', 'owner.admin')
            ->assertJsonPath('data.mfa_enrollment_required', true);

        // Second run MUST refuse to overwrite existing super_admin
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('REFUSED_OVERWRITE');

        try {
            app(ProductionBootstrapService::class)->initializeFirstSuperAdmin(
                'Duplicate Admin',
                'second@wifi-roam.test',
                'second.admin',
                null,
                $passFile,
            );
        } finally {
            @unlink($passFile);
        }
    }

    public function test_existing_password_output_is_not_overwritten_and_no_account_is_created(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'wr-bootstrap-');
        $this->assertNotFalse($file);
        file_put_contents($file, 'preserve-original');
        try {
            app(ProductionBootstrapService::class)->initializeFirstSuperAdmin('Owner', 'owner@wifi-roam.test', 'owner.admin', null, $file);
            $this->fail('Existing password output must be refused.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('PASSWORD_OUTPUT_CREATE_FAILED', $exception->getMessage());
            $this->assertSame('preserve-original', file_get_contents($file));
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('role_user', 0);
        } finally {
            unlink($file);
        }
    }

    public function test_missing_output_directory_leaves_no_admin(): void
    {
        $file = sys_get_temp_dir().'/wr-bootstrap-missing-'.bin2hex(random_bytes(12)).'/password';
        try {
            app(ProductionBootstrapService::class)->initializeFirstSuperAdmin('Owner', 'owner@wifi-roam.test', 'owner.admin', null, $file);
            $this->fail('Missing password output directory must be refused.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('PASSWORD_OUTPUT_PATH_INVALID', $exception->getMessage());
            $this->assertFileDoesNotExist($file);
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('role_user', 0);
        }
    }

    public function test_failed_account_creation_removes_only_new_credential_file(): void
    {
        $file = sys_get_temp_dir().'/wr-bootstrap-failed-'.bin2hex(random_bytes(12));
        User::creating(static function (): void {
            throw new DomainException('TEST_ACCOUNT_CREATION_FAILED');
        });

        try {
            app(ProductionBootstrapService::class)->initializeFirstSuperAdmin('Owner', 'owner@wifi-roam.test', 'owner.admin', null, $file);
            $this->fail('Account creation failure must roll back bootstrap.');
        } catch (DomainException $exception) {
            $this->assertSame('TEST_ACCOUNT_CREATION_FAILED', $exception->getMessage());
            $this->assertFileDoesNotExist($file);
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('role_user', 0);
        } finally {
            @unlink($file);
        }
    }

    public function test_reference_seeder_preserves_existing_system_settings(): void
    {
        DB::table('system_settings')->where('key', 'accounting_timezone')->update(['value_json' => json_encode('UTC')]);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->assertSame('UTC', json_decode((string) DB::table('system_settings')->where('key', 'accounting_timezone')->value('value_json'), true));
    }
}
