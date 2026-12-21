<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PlatformServicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_optional_customer_voucher_binding_notifications_tenant_scoped_exports_and_maintenance_audit(): void
    {
        config(['wifi_roam.release_access.customer_accounts_enabled' => true]); // Retained future binding contract only.
        $this->seed(RoleAndPermissionSeeder::class);
        $now = Carbon::now('UTC');

        $admin = User::factory()->create(['status' => 'ACTIVE']);
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        $customer = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $customer->id, 'role_id' => DB::table('roles')->where('slug', 'customer_account')->value('id')]);
        $partnerAUser = User::factory()->create(['status' => 'ACTIVE']);

        $partnerAId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Aden Net Co',
            'display_name_ar' => 'شبكة عدن',
            'display_name_en' => 'Aden Net',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $partnerBId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Taiz Net Co',
            'display_name_ar' => 'شبكة تعز',
            'display_name_en' => 'Taiz Net',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
        DB::table('tenant_memberships')->insert([
            'user_id' => $partnerAUser->id,
            'partner_id' => $partnerAId,
            'role_id' => $partnerRoleId,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 1. Optional customer voucher binding (A13) while guest status lookup remains open
        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'ROAM-5GB-SVC', 'name_ar' => 'باقة 5 جيجا', 'name_en' => '5GB Roam', 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $verId = DB::table('package_versions')->insertGetId([
            'package_id' => $pkgId, 'version_number' => 1, 'data_limit_bytes' => 5_000_000_000,
            'time_limit_seconds' => 86400 * 7, 'validity_duration_seconds' => 86400 * 7,
            'rate_limit_up_kbps' => 2048, 'rate_limit_down_kbps' => 5120,
            'credential_mode' => 'CODE_ONLY', 'list_price' => '500.0000', 'currency_code' => 'YER',
            'effective_from_utc' => $now->copy()->subDay(), 'created_at' => $now, 'updated_at' => $now,
        ]);

        $batch = app(VoucherGeneratorService::class)->generateBatch(packageVersionId: $verId, quantity: 1, fundingType: 'COMMERCIAL_PREPAID', actorUserId: $admin->id);
        $code = $batch['vouchers'][0]['username'];

        // Guest lookup works BEFORE binding
        $this->postJson('/api/v1/public/vouchers/status', ['voucher_code' => $code])
            ->assertOk();

        // Optional voluntary customer binding succeeds
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/customer/vouchers/bind', ['voucher_code' => $code])
            ->assertOk()
            ->assertJsonPath('data.linked', true);

        // 2. Bilingual notifications + mark read
        $notifId = app(NotificationService::class)->send(
            userId: $partnerAUser->id,
            eventType: 'STATEMENT_READY',
            titleAr: 'كشف التسوية جاهز',
            titleEn: 'Settlement Statement Ready',
            bodyAr: 'تم تجهيز كشف الشهر الحالي للمراجعة.',
            bodyEn: 'Your current monthly statement is ready for review.',
            partnerId: $partnerAId,
        );

        $this->actingAs($partnerAUser, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data.notifications');

        $this->actingAs($partnerAUser, 'sanctum')
            ->postJson("/api/v1/notifications/{$notifId}/read")
            ->assertForbidden();

        // 3. Tenant-scoped CSV export with SHA-256 verification (blocks cross-tenant export)
        $period = app(AccountingPeriodService::class)->resolveOrCreateForUtc($now);
        app(MonthlySettlementService::class)->generateOrRefreshStatement($partnerAId, (int) $period->id);
        app(MonthlySettlementService::class)->generateOrRefreshStatement($partnerBId, (int) $period->id);

        $this->actingAs($partnerAUser, 'sanctum')
            ->postJson('/api/v1/exports/statements', ['partner_id' => $partnerBId])
            ->assertStatus(403);

        $exportResp = $this->actingAs($partnerAUser, 'sanctum')
            ->postJson('/api/v1/exports/statements')
            ->assertOk()
            ->assertJsonPath('data.row_count', 1);

        $csv = (string) $exportResp->json('data.csv');
        $this->assertSame(hash('sha256', $csv), (string) $exportResp->json('data.content_sha256'));
        $this->assertStringContainsString((string) $partnerAId, $csv);

        // 4. Audited maintenance action (blocked for partner, allowed for platform admin)
        $this->actingAs($partnerAUser, 'sanctum')
            ->postJson('/api/v1/admin/maintenance/audit', [
                'action' => 'CACHE_CLEAR',
                'reason_code' => 'UNAUTHORIZED',
                'notes' => 'Should fail',
            ])->assertStatus(403);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/maintenance/audit', [
                'action' => 'CACHE_CLEAR',
                'reason_code' => 'ROUTINE_MAINTENANCE',
                'notes' => 'Cleared application config cache after tariff rollout.',
            ])->assertStatus(201)
            ->assertJsonPath('data.action', 'CACHE_CLEAR');

        $this->assertDatabaseHas('maintenance_audit_refs', ['action' => 'CACHE_CLEAR', 'reason_code' => 'ROUTINE_MAINTENANCE']);
    }
}
