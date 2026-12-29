<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Packages\Services\PackageManagerService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StitchRouterReviewTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        $user = User::query()->create(['name' => $role, 'email' => $role.'@review.test',
            'password' => Hash::make('test-password'), 'status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', $role)->value('id')]);

        return $user;
    }

    public function test_public_package_catalog_does_not_publish_unapproved_or_future_versions(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = $this->user('super_admin');
        $service = app(PackageManagerService::class);
        foreach (['APPROVED', 'UNAPPROVED', 'FUTURE'] as $code) {
            $result = $service->createPackageWithInitialVersion([
                'code' => $code, 'name_ar' => $code, 'name_en' => $code, 'package_model' => 'DATA_ONLY',
                'credential_mode' => 'CODE_ONLY', 'data_limit_bytes' => 1000000,
                'validity_duration_seconds' => 86400, 'rate_limit_up_kbps' => 2048,
                'rate_limit_down_kbps' => 6144, 'list_price' => '100.1234', 'currency_code' => 'YER',
            ], (int) $admin->id);
            if ($code === 'UNAPPROVED') {
                DB::table('package_versions')->where('id', $result['version_id'])->update(['commercial_activation_approved' => false]);
            } elseif ($code === 'FUTURE') {
                DB::table('package_versions')->where('id', $result['version_id'])->update(['effective_from_utc' => now('UTC')->addDay()]);
            }
        }
        $this->getJson('/api/v1/public/packages')->assertOk()->assertJsonPath('data.purchase_enabled', false)
            ->assertJsonCount(1, 'data.packages')->assertJsonPath('data.packages.0.code', 'APPROVED');
    }

    public function test_revision_recovery_and_catalog_preserve_boundaries(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = $this->user('super_admin');
        $partner = $this->user('partner_owner');
        $this->actingAs($admin, 'sanctum');
        $p = $this->postJson('/api/v1/admin/partners', ['legal_name' => 'Test Partner', 'display_name_ar' => 'شريك', 'display_name_en' => 'Partner'])->assertCreated()->json('data.id');
        $n = $this->postJson('/api/v1/admin/networks', ['partner_id' => $p, 'code' => 'NET-R', 'name' => '<script>alert(1)</script>', 'coexistence_mode' => 'LOCAL_HOTSPOT_USERS'])->assertCreated()->json('data.id');
        $r = $this->postJson('/api/v1/admin/routers', ['network_id' => $n, 'nas_identifier' => 'NAS-REVIEW', 'nas_vpn_ip' => '10.250.2.20', 'routeros_generation' => 'V7', 'vpn_transport_type' => 'WIREGUARD'])->assertCreated()->json('data.id');
        $path = "/api/v1/admin/routers/{$r}";
        $this->getJson($path.'/configuration-review')->assertOk()->assertJsonPath('data.revision_state', 'NOT_CAPTURED')
            ->assertJsonPath('data.evidence.configuration_observation', 'FULL_ROUTER_CONFIGURATION_UNVERIFIED')->assertJsonMissing(['radius_secret_encrypted' => null]);
        $this->postJson($path.'/configuration-revisions')->assertCreated()->assertJsonPath('data.version', 1);
        $this->postJson($path.'/configuration-revisions')->assertOk()->assertJsonPath('data.created', false);
        DB::table('routers')->where('id', $r)->update(['coa_port' => 3798]);
        $this->getJson($path.'/configuration-review')->assertOk()->assertJsonPath('data.revision_state', 'CHANGED_DESIRED');
        $this->postJson($path.'/configuration-revisions')->assertCreated()->assertJsonPath('data.version', 2);
        $key = Str::uuid()->toString();
        $payload = ['request_id' => $key, 'goal' => 'RESTORE_REVIEW'];
        $job = $this->postJson($path.'/recovery-reviews', $payload)->assertCreated()->json('data.id');
        $this->postJson($path.'/recovery-reviews', $payload)->assertOk()->assertJsonPath('data.id', $job);
        $this->postJson($path.'/recovery-reviews', ['request_id' => $key, 'goal' => 'RECONNECT'])->assertConflict();
        $this->postJson($path.'/recovery-reviews/'.$job, ['action' => 'REFRESH_EVIDENCE'])->assertOk()
            ->assertJsonPath('data.status', 'REVIEW_REQUIRED')->assertJsonPath('data.evidence.transport_action_performed', false);
        $this->postJson($path.'/recovery-reviews/'.$job, ['action' => 'CANCEL'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->postJson($path.'/recovery-reviews/'.$job, ['action' => 'REFRESH_EVIDENCE'])->assertConflict();
        $catalog = $this->getJson('/api/v1/admin/hotspot/catalog?locale=en')->assertOk()
            ->assertJsonPath('data.deployment_status', 'NOT_DEPLOYED')->json('data.html');
        $this->assertStringContainsString('&lt;script&gt;', $catalog);
        $this->assertStringNotContainsString('<script>', $catalog);
        $this->actingAs($partner, 'sanctum')->getJson($path.'/configuration-review')->assertForbidden();
        $this->postJson($path.'/recovery-reviews', $payload)->assertForbidden();
        $this->getJson('/api/v1/admin/hotspot/catalog?locale=en')->assertForbidden();
    }
}
