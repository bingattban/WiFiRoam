<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

class PackageVoucherFundingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_generates_all_three_credential_modes_without_activation_and_supports_direct_guest_lookup(): void
    {
        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-10GB',
            'name_ar' => 'باقة 10 جيجا موحدة',
            'name_en' => 'Unified 10 GB Package',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $generator = app(VoucherGeneratorService::class);

        foreach (['CODE_ONLY', 'EQUAL_CREDENTIALS', 'DISTINCT_CREDENTIALS'] as $idx => $mode) {
            $verId = DB::table('package_versions')->insertGetId([
                'package_id' => $pkgId,
                'version_number' => $idx + 1,
                'data_limit_bytes' => 10_000_000_000,
                'validity_duration_seconds' => 2_592_000,
                'credential_mode' => $mode,
                'list_price' => '1000.0000',
                'currency_code' => 'YER',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            $batch = $generator->generateBatch($verId, 2, 'COMMERCIAL_PREPAID', null, null, true, 'SYNTH-SALE-001');
            $this->assertCount(2, $batch['vouchers']);

            $v = $batch['vouchers'][0];
            if ($mode === 'CODE_ONLY') {
                $this->assertNull($v['password']);
            } elseif ($mode === 'EQUAL_CREDENTIALS') {
                $this->assertSame($v['username'], $v['password']);
            } else {
                $this->assertNotNull($v['password']);
                $this->assertNotSame($v['username'], $v['password']);
            }

            // Direct guest lookup works with zero user account and activated_at_utc remains NULL (A13, A18)
            $this->postJson('/api/v1/public/vouchers/status', array_filter(['voucher_code' => $v['username'], 'voucher_password' => $v['password']]))
                ->assertOk()
                ->assertJsonPath('data.account_required', false)
                ->assertJsonPath('data.status', 'SOLD')
                ->assertJsonPath('data.activated_at_utc', null)
                ->assertJsonPath('data.safely_available_bytes', 10_000_000_000);
        }
    }

    public function test_promotional_vouchers_reject_unfunded_grants_and_reserve_funded_budget_atomically(): void
    {
        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-PROMO',
            'name_ar' => 'باقة ترويجية',
            'name_en' => 'Promo Package',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $verId = DB::table('package_versions')->insertGetId([
            'package_id' => $pkgId,
            'version_number' => 1,
            'data_limit_bytes' => 1_000_000_000,
            'validity_duration_seconds' => 86_400,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '500.0000',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $generator = app(VoucherGeneratorService::class);

        // Unfunded promo must be rejected (A24)
        try {
            $generator->generateBatch($verId, 2, 'PROMO_PLATFORM');
            $this->fail('Expected unfunded promotional grant to throw DomainException');
        } catch (DomainException $e) {
            $this->assertStringContainsString('A24', $e->getMessage());
        }

        // Create funded budget for exactly 1,000 YER (covers 2 vouchers @ 500 YER)
        $budgetId = DB::table('promotional_budgets')->insertGetId([
            'sponsor_type' => 'PLATFORM',
            'name' => 'Launch Promo Pool',
            'total_budget_amount' => '1000.0000',
            'reserved_amount' => '0.0000',
            'consumed_amount' => '0.0000',
            'currency_code' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $generator->generateBatch($verId, 2, 'PROMO_PLATFORM', $budgetId, null, true, 'PROMO-001');
        $this->assertSame('1000.0000', DB::table('promotional_budgets')->where('id', $budgetId)->value('reserved_amount'));

        // Exceeding remaining budget must fail closed (A24)
        $this->expectException(DomainException::class);
        $generator->generateBatch($verId, 1, 'PROMO_PLATFORM', $budgetId);
    }

    public function test_package_manager_publishes_immutable_versions_blocks_disabled_open_plans_and_lists_customer_bound_vouchers(): void
    {
        config(['wifi_roam.release_access.customer_accounts_enabled' => true, 'wifi_roam.release_access.agent_sales_enabled' => true]); // Retained future binding and sale contract only.
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $admin = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        $customer = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $customer->id, 'role_id' => DB::table('roles')->where('slug', 'customer_account')->value('id')]);

        // Open plan rejected by default policy (ADR-011)
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/packages', [
            'code' => 'OPEN-DISABLED',
            'name_ar' => 'باقة مفتوحة',
            'name_en' => 'Open Plan',
            'data_limit_bytes' => null,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 2048,
            'rate_limit_down_kbps' => 4096,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => 1000,
            'is_open_plan' => true,
        ])->assertStatus(422)->assertJsonPath('error.code', 'PACKAGE_POLICY_VIOLATION');

        // Create package v1 (5 GB, 500 YER)
        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/packages', [
            'code' => 'PKG-VER-TEST',
            'name_ar' => 'باقة 5 جيجا',
            'name_en' => '5GB Unified',
            'data_limit_bytes' => 5_000_000_000,
            'validity_duration_seconds' => 604800,
            'rate_limit_up_kbps' => 2048,
            'rate_limit_down_kbps' => 6144,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => 500,
        ])->assertStatus(201);

        $packageId = (int) $created->json('data.package_id');
        $v1Id = (int) $created->json('data.version_id');

        // Generate voucher on v1 via API
        $batch = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/voucher-batches', [
            'package_version_id' => $v1Id,
            'quantity' => 1,
            'funding_type' => 'COMMERCIAL_PREPAID',
            'mark_as_sold' => true,
        ])->assertStatus(201);
        $v1Code = (string) $batch->json('data.vouchers.0.username');

        // Publish immutable v2 (10 GB, 900 YER)
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/packages/{$packageId}/versions", [
            'data_limit_bytes' => 10_000_000_000,
            'validity_duration_seconds' => 1209600,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'DISTINCT_CREDENTIALS',
            'list_price' => 900,
        ])->assertStatus(201)->assertJsonPath('data.version_number', 2);

        // Prior v1 row and v1 voucher remain strictly unchanged (11.2 / 11.5)
        $this->assertSame('500.0000', (string) DB::table('package_versions')->where('id', $v1Id)->value('list_price'));
        $this->assertSame(5_000_000_000, (int) DB::table('package_versions')->where('id', $v1Id)->value('data_limit_bytes'));
        $this->postJson('/api/v1/public/vouchers/status', ['voucher_code' => $v1Code])
            ->assertOk()
            ->assertJsonPath('data.remaining_bytes', 5_000_000_000);

        // Optional customer binds voucher & lists own bound vouchers without secret exposure (11.1)
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/customer/vouchers/bind', ['voucher_code' => $v1Code])
            ->assertOk();

        $list = $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/customer/vouchers')
            ->assertOk()
            ->assertJsonCount(1, 'data.vouchers');
        $this->assertArrayNotHasKey('secret_verifier', $list->json('data.vouchers.0'));
    }

    public function test_radius_authorize_rejects_empty_and_wrong_passwords_for_equal_and_distinct_modes(): void
    {
        $now = now('UTC');
        $partnerId = DB::table('partners')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'legal_name' => 'Auth Mode Partner',
            'display_name_ar' => 'شريك المصادقة',
            'display_name_en' => 'Auth Partner',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $netId = DB::table('networks')->insertGetId([
            'partner_id' => $partnerId, 'code' => 'AUTH-NET', 'name' => 'Auth Net', 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('routers')->insert([
            'partner_id' => $partnerId, 'network_id' => $netId, 'nas_identifier' => 'NAS-AUTH-MODE',
            'nas_vpn_ip' => '10.250.9.10', 'routeros_generation' => 'V7', 'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => Crypt::encryptString('secret-test'),
            'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-CRED-MODES', 'name_ar' => 'أنماط الاعتماد', 'name_en' => 'Cred Modes', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $gen = app(VoucherGeneratorService::class);
        $roaming = app(QuotaRoamingEngine::class);

        foreach (['EQUAL_CREDENTIALS', 'DISTINCT_CREDENTIALS'] as $idx => $mode) {
            $verId = DB::table('package_versions')->insertGetId([
                'package_id' => $pkgId, 'version_number' => $idx + 1, 'data_limit_bytes' => 1_000_000_000,
                'validity_duration_seconds' => 86400, 'credential_mode' => $mode, 'list_price' => '100.0000',
                'currency_code' => 'YER', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $v = $gen->generateBatch($verId, 1, 'COMMERCIAL_PREPAID', null, null, true)['vouchers'][0];

            // Empty password bypass MUST be rejected (A13, 11.3)
            $emptyRes = $roaming->authorize('NAS-AUTH-MODE', $v['username'], '', 'sess-empty-'.$idx);
            $this->assertSame('REJECT', $emptyRes['decision']);
            $this->assertSame('INVALID_CREDENTIALS', $emptyRes['reason_code']);

            // Wrong password MUST be rejected
            $wrongRes = $roaming->authorize('NAS-AUTH-MODE', $v['username'], 'WRONG-SECRET', 'sess-wrong-'.$idx);
            $this->assertSame('REJECT', $wrongRes['decision']);

            // Correct password MUST succeed
            $okRes = $roaming->authorize('NAS-AUTH-MODE', $v['username'], (string) $v['password'], 'sess-ok-'.$idx);
            $this->assertSame('ACCEPT', $okRes['decision']);
        }
    }

    public function test_voucher_lifecycle_suspend_reactivate_cancel_package_disable_and_filtered_admin_views(): void
    {
        config(['wifi_roam.release_access.agent_sales_enabled' => true]); // Retained future SOLD lifecycle contract.
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $admin = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        $partner = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $partner->id, 'role_id' => $partnerRoleId]);

        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/packages', [
            'code' => 'PKG-LIFE-01',
            'name_ar' => 'باقة دورة الحياة',
            'name_en' => 'Lifecycle Package',
            'data_limit_bytes' => 2_000_000_000,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 1024,
            'rate_limit_down_kbps' => 2048,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => 300,
        ])->assertStatus(201);

        $pkgId = (int) $created->json('data.package_id');
        $verId = (int) $created->json('data.version_id');

        $batch = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/voucher-batches', [
            'package_version_id' => $verId,
            'quantity' => 2,
            'funding_type' => 'COMMERCIAL_PREPAID',
            'mark_as_sold' => true,
        ])->assertStatus(201);

        $batchId = (int) $batch->json('data.batch_id');
        $voucherId = (int) $batch->json('data.vouchers.0.id');

        // 11.4: Suspend -> Reactivate (returns to SOLD without activating!) -> Cancel (terminal)
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/vouchers/{$voucherId}/status", [
                'target_status' => 'SUSPENDED',
                'reason_code' => 'FRAUD_REVIEW',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUSPENDED')
            ->assertJsonPath('data.activated_at_utc', null);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/vouchers/{$voucherId}/status", [
                'target_status' => 'REACTIVATE',
                'reason_code' => 'REVIEW_CLEARED',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'SOLD')
            ->assertJsonPath('data.activated_at_utc', null);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/vouchers/{$voucherId}/status", [
                'target_status' => 'CANCELLED',
                'reason_code' => 'CUSTOMER_REFUND',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        // Terminal CANCELLED voucher rejects further transitions (422)
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/vouchers/{$voucherId}/status", [
                'target_status' => 'SUSPENDED',
                'reason_code' => 'INVALID',
            ])
            ->assertStatus(422);

        // 11.5: Disabling package preserves existing vouchers and versions
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/packages/{$pkgId}", ['status' => 'DISABLED'])
            ->assertOk()
            ->assertJsonPath('data.status', 'DISABLED');
        $this->assertDatabaseHas('package_versions', ['id' => $verId, 'list_price' => '300.0000']);

        // 11.6: Filtered admin voucher & batch views never leak secrets and deny unauthorized partner
        $this->actingAs($partner, 'sanctum')->getJson('/api/v1/admin/vouchers')->assertStatus(403);
        $this->actingAs($partner, 'sanctum')->getJson('/api/v1/admin/voucher-batches')->assertStatus(403);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/voucher-batches')
            ->assertOk()
            ->assertJsonCount(1, 'data.batches');

        $filtered = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/vouchers?batch_id={$batchId}&status=CANCELLED")
            ->assertOk()
            ->assertJsonCount(1, 'data.vouchers')
            ->json('data.vouchers.0');
        $this->assertArrayNotHasKey('secret_verifier', $filtered);
        $this->assertArrayNotHasKey('code_lookup_hash', $filtered);
    }

    public function test_funding_eligibility_service_blocks_quota_reservation_when_promo_budget_is_suspended(): void
    {
        $partnerId = SyntheticRoamingFixtures::createPartner('ELIG');
        $networkId = SyntheticRoamingFixtures::createNetwork($partnerId, 'ELIG-NET');
        SyntheticRoamingFixtures::createRouter($partnerId, $networkId, 'NAS-ELIG-01', '10.250.8.10');

        $verId = SyntheticRoamingFixtures::createPackageVariant('SYNTH-PROMO-ELIG', 'CODE_ONLY', 1_000_000_000, 3600, 86400, '200.0000');
        $budgetId = SyntheticRoamingFixtures::createPromoBudget('Suspendable Promo Pool', '400.0000');

        $batch = app(VoucherGeneratorService::class)->generateBatch($verId, 1, 'PROMO_PLATFORM', $budgetId, null, true, 'PROMO-ELIG-01');
        $code = $batch['vouchers'][0]['username'];

        // Suspend budget -> QuotaRoamingEngine MUST reject admission before creating any quota reservation (11.8, A24)
        DB::table('promotional_budgets')->where('id', $budgetId)->update(['status' => 'SUSPENDED']);

        $res = app(QuotaRoamingEngine::class)->authorize('NAS-ELIG-01', $code, '', 'sess-elig-01');
        $this->assertSame('REJECT', $res['decision']);
        $this->assertSame('PROMOTIONAL_BUDGET_INACTIVE', $res['reason_code']);
        $this->assertSame(0, DB::table('quota_reservations')->count());
    }

    public function test_deferred_models_fail_closed_at_voucher_issuance_and_unlimited_speed_api_is_supported(): void
    {
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $admin = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        // ADR-012: Unlimited speed DATA_ONLY package can be created via API without forcing rate_limit_* >= 1
        $unlimitedSpeedPkg = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/packages', [
            'code' => 'PKG-UNLIM-SPEED',
            'name_ar' => 'باقة سرعة مفتوحة',
            'name_en' => 'Unlimited Speed Metered Package',
            'package_model' => 'DATA_ONLY',
            'data_limit_bytes' => 2_000_000_000,
            'validity_duration_seconds' => 86_400,
            'unlimited_speed' => true,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => 400,
        ])->assertStatus(201);

        $unlimitedSpeedVerId = (int) $unlimitedSpeedPkg->json('data.version_id');
        $this->assertTrue((bool) DB::table('package_versions')->where('id', $unlimitedSpeedVerId)->value('unlimited_speed'));
        $this->assertSame(0, (int) DB::table('package_versions')->where('id', $unlimitedSpeedVerId)->value('rate_limit_down_kbps'));

        // ADR-012: Deferred TIME_ONLY / DATA_UNLIMITED package versions MUST fail closed at voucher issuance
        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'PKG-DEFERRED-TEST',
            'name_ar' => 'باقة مؤجلة',
            'name_en' => 'Deferred Model Package',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        foreach (['TIME_ONLY', 'DATA_UNLIMITED'] as $idx => $model) {
            $verId = DB::table('package_versions')->insertGetId([
                'package_id' => $pkgId,
                'version_number' => $idx + 1,
                'package_model' => $model,
                'data_limit_bytes' => null,
                'time_limit_seconds' => $model === 'TIME_ONLY' ? 3600 : null,
                'validity_duration_seconds' => 86_400,
                'credential_mode' => 'CODE_ONLY',
                'list_price' => '500.0000',
                'currency_code' => 'YER',
                'is_open_plan' => $model === 'DATA_UNLIMITED',
                'commercial_activation_approved' => false,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            try {
                app(VoucherGeneratorService::class)->generateBatch($verId, 1, 'COMMERCIAL_PREPAID');
                $this->fail("Expected {$model} voucher issuance to fail closed under ADR-012.");
            } catch (DomainException $e) {
                $this->assertStringContainsString('DEFERRED_PACKAGE_MODEL_ISSUANCE_BLOCKED', $e->getMessage());
            }
        }
    }
}
