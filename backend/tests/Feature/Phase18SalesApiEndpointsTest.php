<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase18SalesApiEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_finance_admin_registers_agent_allocates_batch_and_agent_records_sale_and_refund(): void
    {
        config(['wifi_roam.release_access.agent_sales_enabled' => true]); // Retained deferred agent implementation.
        $financeUser = $this->createUserWithRole('finance@wifi-roam.test', 'finance_admin');
        $agentUser = $this->createUserWithRole('agent@wifi-roam.test', 'sales_agent');
        $supportUser = $this->createUserWithRole('support@wifi-roam.test', 'support_agent');

        $financeToken = $financeUser->createToken('fin', ['finance_admin'])->plainTextToken;
        $agentToken = $agentUser->createToken('agt', ['sales_agent'])->plainTextToken;
        $supportToken = $supportUser->createToken('sup', ['support_agent'])->plainTextToken;

        // Non-finance role must be denied 403 on agent registration
        $this->withHeader('Authorization', 'Bearer '.$supportToken)
            ->postJson('/api/v1/admin/sales/agents', [
                'user_id' => $agentUser->id,
                'display_name' => 'Unauthorized Attempt',
            ])
            ->assertStatus(403);

        Auth::forgetGuards();

        // 1. Register agent (Step 18.1)
        $reg = $this->withHeader('Authorization', 'Bearer '.$financeToken)
            ->postJson('/api/v1/admin/sales/agents', [
                'user_id' => $agentUser->id,
                'display_name' => 'Aden Central POS',
                'credit_limit' => '50000.0000',
                'currency_code' => 'YER',
            ]);
        $reg->assertStatus(201);
        $agentId = (int) $reg->json('data.agent_id');
        $this->assertGreaterThan(0, $agentId);

        // 2. Publish commission rule (Step 18.4)
        $rule = $this->withHeader('Authorization', 'Bearer '.$financeToken)
            ->postJson("/api/v1/admin/sales/agents/{$agentId}/commission-rules", [
                'rate_percent' => '10.0000',
                'fixed_amount' => '0.0000',
                'currency_code' => 'YER',
            ]);
        $rule->assertStatus(201);

        // 3. Create package + voucher batch and allocate to agent (Step 18.2)
        /** @var PackageManagerService $pkgService */
        $pkgService = app(PackageManagerService::class);
        $pkg = $pkgService->createPackageWithInitialVersion([
            'code' => 'PKG-SALES-API-10G',
            'name_ar' => 'باقة 10 جيجا',
            'name_en' => '10 GB Package',
            'data_limit_bytes' => 10_000_000_000,
            'time_limit_seconds' => null,
            'validity_duration_seconds' => 2592000,
            'rate_limit_up_kbps' => 5000,
            'rate_limit_down_kbps' => 10000,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '1000.0000',
            'currency_code' => 'YER',
            'is_open_plan' => false,
        ], (int) $financeUser->id);

        /** @var VoucherGeneratorService $voucherGen */
        $voucherGen = app(VoucherGeneratorService::class);
        $batch = $voucherGen->generateBatch(
            packageVersionId: (int) $pkg['version_id'],
            quantity: 2,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: (int) $financeUser->id,
        );

        $alloc = $this->withHeader('Authorization', 'Bearer '.$financeToken)
            ->postJson("/api/v1/admin/sales/agents/{$agentId}/allocations", [
                'batch_id' => (int) $batch['batch_id'],
                'allocation_reference' => 'ALLOC-API-2026-01',
                'quantity_limit' => 1,
            ]);
        $alloc->assertStatus(201);
        $voucherId = (int) $alloc->json('data.allocated_voucher_ids.0');
        $this->assertGreaterThan(0, $voucherId);

        Auth::forgetGuards();

        // 3b. Unallocated voucher in central stock must be rejected at HTTP POS boundary
        $unallocatedVoucherId = (int) collect($batch['vouchers'])->pluck('id')->first(fn ($id) => (int) $id !== $voucherId);
        $this->withHeader('Authorization', 'Bearer '.$agentToken)
            ->postJson('/api/v1/agent/sales/orders', [
                'voucher_id' => $unallocatedVoucherId,
                'idempotency_key' => 'sale-api-unallocated-reject',
                'external_source_reference' => 'EXT-UNALLOCATED-001',
                'external_sale_confirmed' => true,
                'payment_method' => 'CASH',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SALE_REJECTED');

        // 4. The former one-click POS payload cannot create a sale or journal entry.
        $this->withHeader('Authorization', 'Bearer '.$agentToken)
            ->postJson('/api/v1/agent/sales/orders', [
                'voucher_id' => $voucherId,
                'idempotency_key' => 'sale-api-no-evidence',
                'sale_reference' => 'POS-'.$voucherId,
                'payment_method' => 'CASH',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['external_source_reference', 'external_sale_confirmed']]]]);

        $this->withHeader('Authorization', 'Bearer '.$agentToken)
            ->postJson('/api/v1/agent/sales/orders', [
                'voucher_id' => $voucherId,
                'idempotency_key' => 'sale-api-no-payment-ref',
                'external_source_reference' => 'EXT-NONCASH-001',
                'external_sale_confirmed' => true,
                'payment_method' => 'BANK_TRANSFER',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['payment_reference']]]]);

        $this->assertDatabaseCount('sales_orders', 0);
        $this->assertSame(0, DB::table('journal_entries')->where('event_type', 'VOUCHER_SALE')->count());
        $this->assertDatabaseHas('vouchers', ['id' => $voucherId, 'status' => 'GENERATED']);

        // Record a genuine synthetic external event (Step 18.3).
        $sale = $this->withHeader('Authorization', 'Bearer '.$agentToken)
            ->postJson('/api/v1/agent/sales/orders', [
                'voucher_id' => $voucherId,
                'idempotency_key' => 'sale-api-test-001',
                'external_source_reference' => 'EXT-REF-001',
                'external_sale_confirmed' => true,
                'payment_method' => 'CASH',
            ]);
        $sale->assertStatus(201);
        $salesOrderId = (int) $sale->json('data.sales_order_id');
        $this->assertGreaterThan(0, $salesOrderId);
        $this->assertDatabaseHas('sales_orders', [
            'id' => $salesOrderId,
            'external_source_reference' => 'EXT-REF-001',
        ]);
        $this->assertNull(DB::table('vouchers')->where('id', $voucherId)->value('activated_at_utc'));

        $this->withHeader('Authorization', 'Bearer '.$agentToken)
            ->postJson('/api/v1/agent/sales/orders', [
                'voucher_id' => $voucherId,
                'idempotency_key' => 'sale-api-duplicate-evidence',
                'external_source_reference' => 'EXT-REF-001',
                'external_sale_confirmed' => true,
                'payment_method' => 'CASH',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'SALE_REJECTED');
        $this->assertDatabaseCount('sales_orders', 1);
        $this->assertSame(1, DB::table('journal_entries')->where('event_type', 'VOUCHER_SALE')->count());

        Auth::forgetGuards();

        // 5. ADR-011: Ordinary customer refund endpoint is removed (404), replaced by access-state-only cancel
        $refund = $this->withHeader('Authorization', 'Bearer '.$financeToken)
            ->postJson("/api/v1/admin/sales/orders/{$salesOrderId}/refund", [
                'refund_type' => 'FULL',
                'reason_code' => 'CUSTOMER_CANCELLED_UNUSED',
                'idempotency_key' => 'refund-api-test-001',
            ]);
        $refund->assertStatus(404);

        $cancel = $this->withHeader('Authorization', 'Bearer '.$financeToken)
            ->postJson("/api/v1/admin/sales/vouchers/{$voucherId}/cancel", [
                'reason_code' => 'ADMIN_ACCESS_CANCEL',
            ]);
        $cancel->assertStatus(200)
            ->assertJsonPath('data.status', 'CANCELLED');

        // 6. Agent status transition (Step 18.1)
        $status = $this->withHeader('Authorization', 'Bearer '.$financeToken)
            ->patchJson("/api/v1/admin/sales/agents/{$agentId}/status", [
                'status' => 'SUSPENDED',
                'reason' => 'Periodic reconciliation audit',
            ]);
        $status->assertOk()->assertJsonPath('data.status', 'SUSPENDED');
    }

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $user = User::query()->create([
            'name' => $roleSlug,
            'email' => $email,
            'password' => Hash::make('TestSecret#2026'),
            'status' => 'ACTIVE',
        ]);

        $roleId = (int) DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'role_id' => $roleId,
            'user_id' => $user->id,
        ]);

        return $user;
    }
}
