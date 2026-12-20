<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Settings\Services\SystemSettingsService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

final class CoreSettingsAndErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_typed_system_settings_separates_financial_authority_validates_values_and_audits_changes(): void
    {
        $settings = app(SystemSettingsService::class);
        $admin = User::factory()->create(['status' => 'ACTIVE']);

        $this->assertSame('YER', $settings->defaultCurrency());
        $this->assertSame('Asia/Aden', $settings->accountingTimezone());
        $this->assertSame('ar', $settings->defaultLocale());
        $this->assertFalse($settings->isFeatureEnabled('time_only_and_open_plan_enabled'));

        // Presentation option can be updated cleanly without touching financial defaults
        $settings->updateSetting('default_locale', 'en', $admin->id, 'support_agent', 'LOCALE_SWITCH');
        $this->assertSame('en', $settings->defaultLocale());
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated', 'target_id' => 'default_locale']);

        // Non-finance role cannot alter financial-sensitive setting
        $this->expectException(InvalidArgumentException::class);
        $settings->updateSetting('default_currency', 'USD', $admin->id, 'support_agent', 'UNAUTHORIZED_CHANGE');
    }

    public function test_invalid_timezone_is_rejected_by_typed_settings_service(): void
    {
        $settings = app(SystemSettingsService::class);
        $admin = User::factory()->create(['status' => 'ACTIVE']);

        $this->expectException(InvalidArgumentException::class);
        $settings->updateSetting('accounting_timezone', 'Mars/Olympus', $admin->id, 'super_admin', 'INVALID_TZ');
    }

    public function test_api_returns_standardized_error_envelope_with_correlation_id_and_no_stack_trace(): void
    {
        $unauth = $this->getJson('/api/v1/auth/me');
        $unauth->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED')
            ->assertJsonStructure(['error' => ['code', 'message', 'details', 'correlation_id']]);
        $this->assertNotEmpty($unauth->json('error.correlation_id'));
        $this->assertArrayNotHasKey('trace', $unauth->json());

        $invalid = $this->postJson('/api/v1/auth/login', []);
        $invalid->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['fields'], 'correlation_id']]);
    }

    public function test_outbox_relay_artisan_command_executes_cleanly(): void
    {
        $this->artisan('wifi-roam:outbox-relay')
            ->expectsOutputToContain('Outbox relay processed 0 pending usage event(s).')
            ->assertSuccessful();
    }
}
