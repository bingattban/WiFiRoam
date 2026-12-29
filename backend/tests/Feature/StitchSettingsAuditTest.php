<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class StitchSettingsAuditTest extends TestCase
{
    use RefreshDatabase;

    private function withRole(string $slug): User
    {
        $user = User::factory()->create(['status' => 'ACTIVE']);
        $role = DB::table('roles')->where('slug', $slug)->value('id');
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $role]);

        return $user;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_system_settings_whitelist_and_immutable_financial_policy_with_audit(): void
    {
        $admin = $this->withRole('super_admin');
        $finance = $this->withRole('finance_admin');
        $this->getJson('/api/v1/admin/settings')->assertUnauthorized();
        Sanctum::actingAs($finance);
        $this->getJson('/api/v1/admin/settings')->assertForbidden();
        $this->putJson('/api/v1/admin/settings', ['default_locale' => 'en', 'reason_code' => 'CHANGE'])->assertForbidden();
        Sanctum::actingAs($admin);
        $admin->withAccessToken($admin->createToken('restricted-test', ['mfa:enroll'])->accessToken);
        $this->getJson('/api/v1/admin/settings')->assertForbidden()->assertJsonPath('error.code', 'MFA_ENROLLMENT_REQUIRED');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/settings')->assertOk()
            ->assertJsonPath('data.default_locale', 'ar')
            ->assertJsonPath('data.commercial_policy.default_currency', 'YER')
            ->assertJsonPath('data.commercial_policy.accounting_timezone', 'Asia/Aden');

        $this->putJson('/api/v1/admin/settings', [
            'default_locale' => 'en', 'reason_code' => 'CHANGE', 'default_currency' => 'USD',
        ])->assertUnprocessable();
        $this->putJson('/api/v1/admin/settings', ['default_locale' => 'de', 'reason_code' => 'CHANGE'])->assertUnprocessable();
        $this->putJson('/api/v1/admin/settings', ['default_locale' => 'en', 'reason_code' => 'invalid reason'])->assertUnprocessable();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'settings.updated', 'actor_user_id' => $admin->id]);

        $this->putJson('/api/v1/admin/settings', [
            'default_locale' => 'en', 'reason_code' => 'LOCALE_CHANGE',
        ])->assertOk()
            ->assertJsonPath('data.default_locale', 'en')
            ->assertJsonPath('data.commercial_policy.default_currency', 'YER')
            ->assertJsonPath('data.commercial_policy.allow_customer_refunds', false);
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $admin->id, 'actor_role' => 'super_admin',
            'action' => 'settings.updated', 'target_id' => 'default_locale', 'reason_code' => 'LOCALE_CHANGE',
        ]);
    }

    public function test_display_preferences_are_self_only_and_follow_authoritative_system_default(): void
    {
        $admin = $this->withRole('super_admin');
        $staff = $this->withRole('support_agent');
        $partner = $this->withRole('partner_owner');
        Sanctum::actingAs($partner);
        $this->getJson('/api/v1/admin/display-preferences')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/display-preferences')->assertOk()
            ->assertJsonPath('data.locale', 'ar')
            ->assertJsonPath('data.locale_override', null)
            ->assertJsonPath('data.audit_rows_per_page', 25)
            ->assertJsonPath('data.audit_show_partner', true)
            ->assertJsonPath('data.audit_show_target', true);
        $this->putJson('/api/v1/admin/display-preferences', ['locale_override' => 'en', 'audit_rows_per_page' => 50, 'audit_show_partner' => false, 'audit_show_target' => true])
            ->assertOk()->assertJsonPath('data.locale', 'en')->assertJsonPath('data.audit_show_partner', false);
        $this->putJson('/api/v1/admin/display-preferences', ['locale_override' => 'ar', 'audit_rows_per_page' => 999])
            ->assertUnprocessable();
        $this->putJson('/api/v1/admin/display-preferences', ['locale_override' => 'en', 'audit_rows_per_page' => 10, 'user_id' => $staff->id])
            ->assertUnprocessable();
        $this->assertDatabaseMissing('user_display_preferences', ['user_id' => $staff->id]);

        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/admin/display-preferences')->assertOk()->assertJsonPath('data.locale', 'ar')->assertJsonPath('data.audit_show_partner', true);
        $this->putJson('/api/v1/admin/display-preferences', ['locale_override' => null, 'audit_rows_per_page' => 10])
            ->assertOk()->assertJsonPath('data.locale_override', null);

        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/admin/settings', ['default_locale' => 'en', 'reason_code' => 'LOCALE_CHANGE'])->assertOk();
        $this->getJson('/api/v1/admin/display-preferences')->assertOk()->assertJsonPath('data.audit_rows_per_page', 50)->assertJsonPath('data.audit_show_partner', false);
        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/admin/display-preferences')->assertOk()
            ->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.audit_rows_per_page', 10);
    }

    public function test_audit_log_super_admin_only_paginated_filtered_read_with_redacted_detail(): void
    {
        $admin = $this->withRole('super_admin');
        $network = $this->withRole('network_ops');
        app(AuditLogger::class)->record('test.other', $network->id, 'network_ops', partnerId: 7);
        app(AuditLogger::class)->record('test.audit', $admin->id, 'super_admin', partnerId: 8);
        $id = DB::table('audit_logs')->insertGetId([
            'actor_user_id' => $admin->id,
            'actor_role' => 'super_admin',
            'partner_id' => 7,
            'action' => 'test.audit',
            'target_type' => 'test',
            'target_id' => '42',
            'correlation_id' => 'test-event-42',
            'ip_address' => '192.0.2.100',
            'metadata_redacted_json' => json_encode(['safe' => 'retained', 'token' => 'legacy-token', 'nested' => ['message' => 'password=legacy-password']]),
            'created_at_utc' => now('UTC'),
        ]);

        Sanctum::actingAs($network);
        $this->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->getJson('/api/v1/admin/audit-logs/'.$id)->assertForbidden();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/audit-logs?action=test.audit&per_page=1')->assertOk()
            ->assertJsonCount(1, 'data.events')
            ->assertJsonPath('data.events.0.id', $id)
            ->assertJsonPath('data.pagination.has_more', true)
            ->assertJsonMissingPath('data.events.0.metadata')
            ->assertJsonMissingPath('data.events.0.ip_address');
        $this->getJson('/api/v1/admin/audit-logs?action=test.audit&partner_id=7&per_page=1')->assertOk()
            ->assertJsonPath('data.pagination.has_more', false)
            ->assertJsonPath('data.events.0.id', $id);
        $today = now('UTC')->toDateString();
        $this->getJson('/api/v1/admin/audit-logs?actor_user_id='.$admin->id.'&target_type=test&target_id=42&correlation_id=test-event-42&date_from='.$today.'&date_to='.$today)
            ->assertOk()->assertJsonCount(1, 'data.events')->assertJsonPath('data.events.0.id', $id);
        $this->getJson('/api/v1/admin/audit-logs?date_from=2026-12-25&date_to=2026-12-24')->assertUnprocessable();
        $this->getJson('/api/v1/admin/audit-logs?per_page=101')->assertUnprocessable();
        $before = DB::table('audit_logs')->count();
        $this->getJson('/api/v1/admin/audit-logs/'.$id)->assertOk()
            ->assertJsonPath('data.event.metadata.safe', 'retained')
            ->assertJsonPath('data.event.metadata.token', '[REDACTED]')
            ->assertJsonPath('data.event.metadata.nested.message', 'password=[REDACTED]')
            ->assertJsonMissingPath('data.event.ip_address')
            ->assertDontSee('legacy-password')
            ->assertDontSee('192.0.2.100');
        $this->assertSame($before, DB::table('audit_logs')->count());
        $this->getJson('/api/v1/admin/audit-logs/9999999')->assertNotFound();
        $this->deleteJson('/api/v1/admin/audit-logs/'.$id)->assertMethodNotAllowed();
        $this->assertDatabaseHas('audit_logs', ['id' => $id]);
    }
}
