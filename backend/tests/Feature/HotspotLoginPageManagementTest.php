<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class HotspotLoginPageManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_full_lp01_to_lp07_lifecycle_security_rollback_and_partner_isolation(): void
    {
        $admin = $this->createUserWithRole('lp-admin@wifi-roam.test', 'super_admin');
        $partnerId = SyntheticRoamingFixtures::createPartner('LP-PARTNER-A');
        $netId = SyntheticRoamingFixtures::createNetwork($partnerId, 'LP-NET-A');
        $routerId = SyntheticRoamingFixtures::createRouter($partnerId, $netId, 'nas-lp-a', '10.200.90.10', 'V7');

        $partnerUser = $this->createUserWithRole('lp-partner@wifi-roam.test', 'partner_owner');
        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
        DB::table('tenant_memberships')->insert([
            'user_id' => $partnerUser->id,
            'role_id' => $partnerRoleId,
            'partner_id' => $partnerId,
            'status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Reject unsafe JS/HTML/CDN injection (LP-02/LP-06)
        $badDraft = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/designs', [
            'name' => 'Unsafe Draft',
            'button_label_ar' => '<script>alert(1)</script>',
            'button_label_en' => 'Sign in',
            'placement_slot' => 'BEFORE_LOCAL_FORM',
            'accent_color' => '#0f766e',
        ]);
        $badDraft->assertStatus(422);

        // 2. Save valid draft & approve immutable release
        $draftRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/designs', [
            'name' => 'Unified Aden v1',
            'button_label_ar' => 'الدخول عبر تجوال واي فاي',
            'button_label_en' => 'Sign in with Wi-Fi Roam',
            'placement_slot' => 'BEFORE_LOCAL_FORM',
            'accent_color' => '#0f766e',
        ]);
        $draftRes->assertStatus(201);
        $designId = (int) $draftRes->json('data.design_id');
        $this->assertGreaterThan(0, $designId);

        $approveRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/designs/{$designId}/approve");
        $approveRes->assertStatus(201);
        $releaseId = (int) $approveRes->json('data.release_id');
        $this->assertGreaterThan(0, $releaseId);

        // 3. Qualify router HotSpot profile & capture immutable encrypted ORIGINAL_BASELINE
        $originalHtml = "<!doctype html><html><body><form name=\"login\"><input name=\"username\" /></form></body></html>\n";
        $qualifyRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/profiles/qualify', [
            'router_id' => $routerId,
            'profile_name' => 'hsprof1',
            'html_directory' => 'hotspot',
            'original_login_html' => $originalHtml,
            'consent_recorded' => true,
        ]);
        $qualifyRes->assertStatus(201);
        $profileId = (int) $qualifyRes->json('data.profile.id');
        $this->assertGreaterThan(0, $profileId);

        $this->assertSame(
            1,
            DB::table('router_page_snapshots')
                ->where('router_hotspot_profile_id', $profileId)
                ->where('snapshot_kind', 'ORIGINAL_BASELINE')
                ->count()
        );

        // 4. Preview patch & unified diff before mutating router state
        $previewRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/preview", [
            'release_id' => $releaseId,
            'operation_type' => 'ADD',
        ]);
        $previewRes->assertStatus(200);
        $this->assertStringContainsString('wifi-roam-login.html', (string) $previewRes->json('data.patched_original_html'));
        $this->assertStringContainsString('login.html', (string) $previewRes->json('data.unified_page_html'));

        // 5. Execute ADD, HIDE, SHOW, VERIFY, and RESTORE_ORIGINAL
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'ADD',
            'release_id' => $releaseId,
        ])->assertStatus(200);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'HIDE',
        ])->assertStatus(200);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'SHOW',
        ])->assertStatus(200);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'VERIFY',
        ])->assertStatus(200);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'RESTORE_ORIGINAL',
        ])->assertStatus(200);

        // 6. Canary-first batch publish
        $batchRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/publish-batch', [
            'release_id' => $releaseId,
            'profile_ids' => [$profileId],
            'idempotency_key' => 'lp-batch-test-001',
            'verified_on_device' => true,
        ]);
        $batchRes->assertStatus(200);

        // 7. Partner read-only status & forbidden admin mutation
        $this->actingAs($partnerUser, 'sanctum')
            ->getJson('/api/v1/partner/login-pages/status')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.profiles');

        $this->actingAs($partnerUser, 'sanctum')
            ->postJson('/api/v1/admin/login-pages/designs', ['name' => 'Forbidden'])
            ->assertStatus(403);

        // Owner Decision: network_ops is authorized alongside super_admin
        $networkOps = $this->createUserWithRole('lp-netops@wifi-roam.test', 'network_ops');
        $this->actingAs($networkOps, 'sanctum')
            ->getJson('/api/v1/admin/login-pages')
            ->assertStatus(200);
    }

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $user = User::query()->create([
            'name' => $roleSlug,
            'email' => $email,
            'password' => Hash::make('StrongPass#2026!'),
            'status' => 'ACTIVE',
        ]);
        $roleId = (int) DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }
}
