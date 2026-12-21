<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReleasePortalAccessTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $role): User
    {
        $user = User::factory()->create(['status' => 'ACTIVE', 'password' => Hash::make('TestReleasePass#2026')]);
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('slug', $role)->value('id'),
        ]);

        return $user;
    }

    public function test_current_release_blocks_agent_sales_customer_login_and_partner_mutations_but_preserves_guest_and_scoped_reads(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $this->assertFalse(config('wifi_roam.release_access.agent_sales_enabled'));
        $this->assertFalse(config('wifi_roam.release_access.customer_accounts_enabled'));

        foreach (['sales_agent', 'customer_account'] as $role) {
            $user = $this->account($role);
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestReleasePass#2026'])
                ->assertForbidden()
                ->assertJsonPath('error.code', 'PORTAL_ACCESS_DISABLED');
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/auth/me')->assertForbidden();
            $this->postJson('/api/v1/agent/sales/orders')->assertForbidden();
            $this->postJson('/api/v1/customer/vouchers/bind')->assertForbidden();
        }

        $admin = $this->account('super_admin');
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.portal_layer', 'ADMINISTRATION');
        $this->getJson('/api/v1/admin/roles')->assertOk()->assertJsonCount(6, 'data.roles');
        $this->postJson('/api/v1/admin/sales/agents')->assertForbidden()->assertJsonPath('error.code', 'FEATURE_DEFERRED');
        $this->postJson('/api/v1/agent/sales/orders')->assertForbidden();
        $this->assertDatabaseCount('sales_orders', 0);

        $partner = $this->account('partner_owner');
        DB::table('tenant_memberships')->insert([
            'user_id' => $partner->id,
            'partner_id' => 101,
            'role_id' => DB::table('roles')->where('slug', 'partner_owner')->value('id'),
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        Sanctum::actingAs($partner);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.portal_layer', 'PARTNER_READ_ONLY');
        $this->getJson('/api/v1/partners/101/summary')->assertOk();
        $this->getJson('/api/v1/partners/202/summary')->assertForbidden();
        $this->getJson('/api/v1/admin/partners')->assertForbidden();
        $this->postJson('/api/v1/admin/voucher-batches')->assertForbidden();
        $this->putJson('/api/v1/notifications/rules')->assertForbidden();
        $this->postJson('/api/v1/vouchers/print')->assertForbidden();

        $this->postJson('/api/v1/public/vouchers/status', ['voucher_code' => 'EXTERNAL001'])
            ->assertOk()
            ->assertJsonPath('data.account_required', false);
    }
}
