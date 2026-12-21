<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class ScreenDesignUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_upload_validate_activate_promote_and_reset_screen_designs_including_hotspot_login(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'slug' => 'super_admin', 'name' => 'Super Admin', 'requires_mfa' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::query()->create([
            'name' => 'Admin', 'email' => 'admin@wifiroam.test',
            'password' => Hash::make('AdminPass123!'), 'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $roleId]);

        // 1. Hotspot login with external CDN URL MUST be rejected
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/screen-designs/upload', [
                'screen_key' => 'hotspot_unified_login',
                'file_name' => 'bad-login.html',
                'content' => '<link href="https://cdn.example.com/a.css"><form action="$(link-login-only)" method="post"></form>',
            ])->assertStatus(422);

        // 2. Valid zero-CDN hotspot unified login page succeeds and activates
        $hotspotHtml = '<!doctype html><html dir="rtl"><body><form action="$(link-login-only)" method="post"><input name="username"></form></body></html>';
        $uploadRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/screen-designs/upload', [
                'screen_key' => 'hotspot_unified_login',
                'file_name' => 'custom-unified-login.html',
                'content' => $hotspotHtml,
            ])->assertStatus(201)
            ->assertJsonPath('data.status', 'DRAFT');

        $uploadId = (int) $uploadRes->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/screen-designs/{$uploadId}/activate")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.requires_separate_router_deploy', true);

        // 3. Promote hotspot upload to immutable APPROVED login_page_releases (ADR-014, no router mutation)
        $promoteRes = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/screen-designs/{$uploadId}/promote-hotspot-release")
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonPath('data.router_mutated', false);

        $releaseId = (int) $promoteRes->json('data.release_id');
        $release = DB::table('login_page_releases')->where('id', $releaseId)->first();
        $this->assertNotNull($release);
        $this->assertSame($hotspotHtml, (string) $release->rendered_unified_page_html);

        // 4. Non-hotspot screen design cannot be promoted to hotspot login releases
        $landingRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/screen-designs/upload', [
                'screen_key' => 'landing_website',
                'file_name' => 'theme.css',
                'content' => ':root { --wr-primary: #0f766e; }',
            ])->assertStatus(201);
        $landingId = (int) $landingRes->json('data.id');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/screen-designs/{$landingId}/promote-hotspot-release")
            ->assertStatus(422);

        // 5. Public endpoint serves active design; reset restores default
        $this->getJson('/api/v1/public/screen-designs/hotspot_unified_login/active')
            ->assertStatus(200)
            ->assertJsonPath('data.active_design.file_name', 'custom-unified-login.html');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/screen-designs/hotspot_unified_login/reset-default')
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'DEFAULT_RESTORED');
    }
}
