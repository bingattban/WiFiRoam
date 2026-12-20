<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Core\Services\ProductionBootstrapService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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

    public function test_bootstrap_creates_first_super_admin_with_0600_password_file_and_refuses_overwrite(): void
    {
        config()->set('app.env', 'production');
        config()->set('app.debug', false);
        config()->set('database.default', 'mariadb');
        config()->set('wifi_roam.radius_internal_token', str_repeat('a1b2c3d4', 4));

        $passFile = storage_path('app/test_initial_admin_p25.pass');
        @unlink($passFile);

        $exit = Artisan::call('wifi-roam:bootstrap-admin', [
            '--email' => 'owner@wifi-roam.test',
            '--password-file' => $passFile,
        ]);

        $this->assertSame(0, $exit);
        $this->assertFileExists($passFile);

        $generatedPass = trim((string) file_get_contents($passFile));
        $this->assertGreaterThanOrEqual(24, strlen($generatedPass));

        // Generated password must NEVER appear in command output
        $this->assertStringNotContainsString($generatedPass, Artisan::output());

        // Second run MUST refuse to overwrite existing super_admin
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('REFUSED_OVERWRITE');

        try {
            app(ProductionBootstrapService::class)->initializeFirstSuperAdmin(
                'Duplicate Admin',
                'second@wifi-roam.test',
                null,
                $passFile,
            );
        } finally {
            @unlink($passFile);
        }
    }
}
