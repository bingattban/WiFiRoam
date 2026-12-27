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

    public function test_current_release_allows_customer_access_but_blocks_agent_sales_and_preserves_scoped_reads(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $this->assertFalse(config('wifi_roam.release_access.agent_sales_enabled'));
        $this->assertTrue(config('wifi_roam.release_access.customer_accounts_enabled'));
        $this->assertContains('customer_account', User::availablePortalRoles());

        // Sales agent portal remains disabled in this release.
        $salesAgent = $this->account('sales_agent');
        $this->postJson('/api/v1/auth/login', ['email' => $salesAgent->email, 'password' => 'TestReleasePass#2026'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'PORTAL_ACCESS_DISABLED');
        Sanctum::actingAs($salesAgent);
        $this->getJson('/api/v1/auth/me')->assertForbidden();
        $this->postJson('/api/v1/agent/sales/orders')->assertForbidden();

        // Customer registration, authentication, and the existing self-service portal are approved.
        $customer = $this->account('customer_account');
        $this->assertSame('CUSTOMER', $customer->portalLayer());
        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'TestReleasePass#2026'])
            ->assertOk()
            ->assertJsonPath('data.user.portal_layer', 'CUSTOMER');
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.portal_layer', 'CUSTOMER');
        $this->getJson('/api/v1/customer/dashboard')->assertOk();
        $this->postJson('/api/v1/auth/customer/register', [
            'phone' => sprintf('770%06d', User::query()->count() + 1000),
            'name' => 'Approved Customer',
            'email' => 'approved.customer@example.com',
            'password' => 'CustomerPass#2026',
            'password_confirmation' => 'CustomerPass#2026',
        ])->assertCreated()->assertJsonPath('data.user.portal_layer', 'CUSTOMER');
        $this->assertDatabaseHas('users', ['email' => 'approved.customer@example.com']);
        $this->getJson('/api/v1/admin/partners')->assertForbidden();
        $this->getJson('/api/v1/admin/customers')->assertForbidden();
        $this->getJson('/api/v1/partner/networks')->assertForbidden();
        $this->postJson('/api/v1/agent/sales/orders')->assertForbidden();

        $admin = $this->account('super_admin');
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.portal_layer', 'ADMINISTRATION');
        $this->getJson('/api/v1/admin/roles')->assertOk()->assertJsonCount(8, 'data.roles')
            ->assertJsonFragment(['slug' => 'general_manager']);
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
        // An unrelated active role assignment must not broaden partner read scope.
        DB::table('tenant_memberships')->insert([
            'user_id' => $partner->id,
            'partner_id' => 202,
            'role_id' => DB::table('roles')->where('slug', 'sales_agent')->value('id'),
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
