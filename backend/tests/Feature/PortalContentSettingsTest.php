<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class PortalContentSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_update_partner_terms_with_versioning_and_landing_theme(): void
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

        $normalUser = User::query()->create([
            'name' => 'Viewer', 'email' => 'viewer@wifiroam.test',
            'password' => Hash::make('ViewerPass123!'), 'status' => 'ACTIVE',
        ]);

        // 1. Non-admin cannot update terms or theme
        $this->actingAs($normalUser, 'sanctum')
            ->putJson('/api/v1/admin/portal-settings/partner-terms', [
                'content_ar' => 'محاولة غير مصرح بها',
            ])->assertStatus(403);

        // 2. Super admin updates partner terms -> version increments to 2
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/portal-settings/partner-terms', [
                'content_ar' => 'الشروط الرسمية المعتمدة لشبكات تجوال واي فاي.',
                'content_en' => 'Official Wi-Fi Roam Partner Terms.',
            ])->assertStatus(200)
            ->assertJsonPath('data.terms.version', 2);

        $this->getJson('/api/v1/public/partner-terms')
            ->assertStatus(200)
            ->assertJsonPath('data.terms.version', 2)
            ->assertJsonPath('data.terms.content_ar', 'الشروط الرسمية المعتمدة لشبكات تجوال واي فاي.');

        // 3. Invalid hex color rejected
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/portal-settings/landing-theme', [
                'accent_color' => 'not-a-color',
            ])->assertStatus(422);

        // 4. Valid landing theme update reflected on public endpoint
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/portal-settings/landing-theme', [
                'theme_id' => 'ocean-roam-v2',
                'accent_color' => '#0369a1',
                'hero_from' => '#0c4a6e',
                'hero_to' => '#0369a1',
                'hero_title_ar' => 'عنوان الصفحة التعريفية المحدث',
            ])->assertStatus(200)
            ->assertJsonPath('data.theme.theme_id', 'ocean-roam-v2')
            ->assertJsonPath('data.theme.version', 2);

        $this->getJson('/api/v1/public/landing-theme')
            ->assertStatus(200)
            ->assertJsonPath('data.theme.theme_id', 'ocean-roam-v2')
            ->assertJsonPath('data.theme.hero_title_ar', 'عنوان الصفحة التعريفية المحدث');
    }
}
