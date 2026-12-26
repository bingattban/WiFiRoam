<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Operations\Services\NotificationDispatchService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class StitchPartnerServicesTest extends TestCase
{
    use RefreshDatabase;

    private function partner(): int
    {
        return (int) DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(), 'legal_name' => 'Test partner',
            'display_name_ar' => 'شريك', 'display_name_en' => 'Test partner',
            'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function network(int $partner): int
    {
        return (int) DB::table('networks')->insertGetId([
            'partner_id' => $partner, 'code' => (string) Str::uuid(), 'name' => 'Network',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function user(string $role, ?int $partner = null): User
    {
        $user = User::factory()->create(['status' => 'ACTIVE']);
        $roleId = DB::table('roles')->where('slug', $role)->value('id');
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);
        if ($partner !== null) {
            DB::table('tenant_memberships')->insert([
                'user_id' => $user->id, 'partner_id' => $partner, 'role_id' => $roleId,
                'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }

        return $user;
    }

    public function test_profile_tariff_and_notifications_are_scoped_to_active_memberships(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $a = $this->partner();
        $b = $this->partner();
        $actor = $this->user('partner_owner', $a);
        $other = $this->user('partner_owner', $b);

        foreach ([[$a, 'APPROVED'], [$b, 'APPROVED'], [null, 'APPROVED'], [$a, 'DRAFT']] as $i => [$partner, $status]) {
            DB::table('tariff_versions')->insert([
                'partner_id' => $partner, 'version_number' => $i + 1, 'rate_per_gb' => '12.3456',
                'approval_status' => $status, 'effective_from_utc' => now('UTC')->subDay(),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
        foreach ([[$a, 'PLATFORM_FEE'], [$b, 'PLATFORM_FEE'], [null, 'PLATFORM_FEE'], [$a, 'AGENT_COMMISSION']] as [$partner, $type]) {
            DB::table('commission_rule_versions')->insert([
                'partner_id' => $partner, 'scope_type' => $type, 'rate_percent' => '5.0000',
                'fixed_amount' => '0.0000', 'effective_from_utc' => now('UTC')->subDay(),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
        $dispatcher = app(NotificationDispatchService::class);
        foreach ([[$actor, $a], [$actor, $b], [$actor, null], [$other, $a]] as $i => [$recipient, $partner]) {
            $dispatcher->dispatch((int) $recipient->id, 'SYSTEM', 'TEST', 'Title', 'Title', 'Body', 'Body', 'stitch-note-'.$i, partnerId: $partner);
        }

        Sanctum::actingAs($actor);
        $this->getJson('/api/v1/partner/profile')->assertOk()->assertJsonPath('data.partners.0.id', $a)
            ->assertJsonCount(1, 'data.partners')->assertJsonPath('data.account.email', $actor->email);
        $this->getJson('/api/v1/partner/tariffs-and-commissions?partner_id='.$a.'&period=CURRENT')->assertOk()
            ->assertJsonCount(2, 'data.tariffs')->assertJsonCount(2, 'data.commissions');
        $this->getJson('/api/v1/partner/tariffs-and-commissions?partner_id='.$b)->assertForbidden();
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(2, 'data.notifications')
            ->assertJsonPath('data.unread_count', 2);
        $this->patchJson('/api/v1/partner/profile', ['legal_name' => 'Changed'])->assertStatus(405);
        DB::table('tenant_memberships')->where('user_id', $actor->id)->update(['status' => 'INACTIVE']);
        $this->getJson('/api/v1/partner/profile')->assertOk()->assertJsonCount(0, 'data.partners');
        $this->getJson('/api/v1/partner/tariffs-and-commissions?partner_id='.$a)->assertForbidden();
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'data.notifications')
            ->assertJsonPath('data.unread_count', 1);
    }

    public function test_support_request_is_idempotent_and_review_does_not_modify_business_data(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $a = $this->partner();
        $b = $this->partner();
        $netA = $this->network($a);
        $netB = $this->network($b);
        $actor = $this->user('partner_operator', $a);
        $differentMember = $this->user('partner_owner', $a);
        $support = $this->user('support_agent');
        $finance = $this->user('finance_admin');
        $input = ['partner_id' => $a, 'network_id' => $netA, 'request_key' => (string) Str::uuid(),
            'subject' => 'Connection question', 'description' => 'Issue. password=DoNotPersist'];
        Sanctum::actingAs($actor);
        $this->postJson('/api/v1/partner/support-tickets', [...$input, 'partner_id' => $b])->assertForbidden();
        $this->postJson('/api/v1/partner/support-tickets', [...$input, 'network_id' => $netB])->assertForbidden();
        $first = $this->postJson('/api/v1/partner/support-tickets', $input)->assertCreated()
            ->assertJsonPath('data.ticket.description', 'Issue. password=[REDACTED]');
        $id = (int) $first->json('data.ticket.id');
        $this->postJson('/api/v1/partner/support-tickets', $input)->assertOk()->assertJsonPath('data.ticket.id', $id);
        $this->postJson('/api/v1/partner/support-tickets', [...$input, 'subject' => 'Different'])->assertConflict();
        $this->getJson('/api/v1/partner/support-tickets')->assertOk()->assertJsonCount(1, 'data.tickets');
        $this->getJson('/api/v1/admin/support-tickets')->assertForbidden();
        $this->patchJson('/api/v1/admin/support-tickets/'.$id, ['status' => 'RESOLVED', 'revision' => 1, 'response' => 'No'])->assertForbidden();
        Sanctum::actingAs($differentMember);
        $this->getJson('/api/v1/partner/support-tickets')->assertOk()->assertJsonCount(0, 'data.tickets');
        Sanctum::actingAs($finance);
        $this->getJson('/api/v1/admin/support-tickets')->assertForbidden();
        Sanctum::actingAs($support);
        $this->getJson('/api/v1/admin/support-tickets')->assertOk()->assertJsonCount(1, 'data.tickets');
        $review = ['status' => 'IN_PROGRESS', 'revision' => 1, 'response' => 'Review started'];
        $this->patchJson('/api/v1/admin/support-tickets/'.$id, $review)->assertOk()->assertJsonPath('data.ticket.revision', 2);
        $this->patchJson('/api/v1/admin/support-tickets/'.$id, $review)->assertOk()->assertJsonPath('data.ticket.revision', 2);
        $this->patchJson('/api/v1/admin/support-tickets/'.$id, [...$review, 'response' => 'Changed'])->assertConflict();
        $this->patchJson('/api/v1/admin/support-tickets/'.$id, ['status' => 'RESOLVED', 'revision' => 2, 'response' => 'Resolved'])->assertOk();
        $this->patchJson('/api/v1/admin/support-tickets/'.$id, ['status' => 'IN_PROGRESS', 'revision' => 3, 'response' => 'Reopen'])->assertConflict();

        Sanctum::actingAs($actor);
        $this->getJson('/api/v1/partner/support-tickets')->assertOk()->assertJsonPath('data.tickets.0.status', 'RESOLVED')
            ->assertJsonPath('data.tickets.0.response', 'Resolved');
        $this->assertDatabaseCount('partner_support_tickets', 1);
        $this->assertDatabaseCount('partner_entitlements', 0);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseHas('networks', ['id' => $netA, 'status' => 'ACTIVE']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'partner_support.created', 'target_id' => (string) $id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'partner_support.reviewed', 'target_id' => (string) $id]);
        DB::table('tenant_memberships')->where('user_id', $actor->id)->update(['status' => 'INACTIVE']);
        $this->getJson('/api/v1/partner/support-tickets')->assertOk()->assertJsonCount(0, 'data.tickets');
        $this->postJson('/api/v1/partner/support-tickets', $input)->assertForbidden();
    }
}
