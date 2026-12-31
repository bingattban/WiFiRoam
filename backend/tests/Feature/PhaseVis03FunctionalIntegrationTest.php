<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Exports\Services\VoucherPrintService;
use App\Modules\Identity\Services\TotpMfaService;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

final class PhaseVis03FunctionalIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $customerUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->superAdmin = $this->createUserWithRole('sa-vis03@wifiroam.test', 'super_admin');
        $this->customerUser = $this->createUserWithRole('cust-vis03@wifiroam.test', 'customer_account');
    }

    // Real Chromium shares the private renderer lock and should not compete with ParaTest workers.
    #[Group('serial')]
    public function test_visual_tier_persists_to_print_pdf_and_qr_without_altering_vouchers_or_balances(): void
    {
        /** @var PackageManagerService $pkgSvc */
        $pkgSvc = app(PackageManagerService::class);
        /** @var VoucherGeneratorService $genSvc */
        $genSvc = app(VoucherGeneratorService::class);
        /** @var VoucherPrintService $printSvc */
        $printSvc = app(VoucherPrintService::class);

        // 1. Create package with unusual custom duration (11 days) and NO explicit tier -> defaults to generic
        $pkg = $pkgSvc->createPackageWithInitialVersion([
            'code' => 'CUSTOM_11D_7GB',
            'name_ar' => 'باقة مخصصة 11 يوم',
            'name_en' => 'Custom 11-Day 7GB Plan',
            'data_limit_bytes' => 7_000_000_000,
            'validity_duration_seconds' => 11 * 86400,
            'rate_limit_up_kbps' => 2048,
            'rate_limit_down_kbps' => 4096,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '1250.0000',
        ], (int) $this->superAdmin->id, 'super_admin');

        $this->assertSame('generic', $pkg['visual_tier']);

        $batch = $genSvc->generateBatch(
            packageVersionId: (int) $pkg['version_id'],
            quantity: 2,
            fundingType: 'COMMERCIAL_PREPAID',
            promotionalBudgetId: null,
            actorUserId: (int) $this->superAdmin->id,
        );

        $beforeVouchers = DB::table('vouchers')->where('batch_id', $batch['batch_id'])->orderBy('id')->get();
        $voucherIds = $beforeVouchers->pluck('id')->all();
        $beforeQuotas = DB::table('voucher_quotas')->whereIn('voucher_id', $voucherIds)->orderBy('voucher_id')->get()->all();
        $beforeVersions = DB::table('package_versions')->where('package_id', $pkg['package_id'])->orderBy('id')->get()->all();
        $this->assertCount(2, $beforeVouchers);
        $this->assertCount(2, $beforeQuotas);
        $this->assertCount(1, $beforeVersions);

        // 2. Render generic printable HTML + PDF + offline non-URL QR
        $genericPrint = $printSvc->renderBatchPrint($this->superAdmin, (int) $batch['batch_id'], 'STANDARD_GRID_A4', true);
        $this->assertSame('generic', $genericPrint['visual_tier']);
        $this->assertFalse($genericPrint['contains_url_credentials']);
        $this->assertStringContainsString('data-visual-tier="generic"', $genericPrint['html']);
        $this->assertStringContainsString('color-scheme: light', $genericPrint['html']);
        $this->assertNotNull($genericPrint['pdf_base64']);
        $this->assertStringStartsWith('%PDF-', (string) base64_decode($genericPrint['pdf_base64'], true));
        foreach ($genericPrint['cards'] as $card) {
            $this->assertStringStartsWith('WIFIROAM:V1;M=CODE;U=', $card['qr_payload']);
        }

        // 3. Change visual_tier via API -> vouchers, versions, and balances remain completely intact
        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/v1/admin/packages/{$pkg['package_id']}", [
            'visual_tier' => 'standard_monthly',
        ])->assertOk()->assertJsonPath('data.visual_tier', 'standard_monthly');

        $afterVouchers = DB::table('vouchers')->where('batch_id', $batch['batch_id'])->orderBy('id')->get()->all();
        $afterQuotas = DB::table('voucher_quotas')->whereIn('voucher_id', $voucherIds)->orderBy('voucher_id')->get()->all();
        $afterVersions = DB::table('package_versions')->where('package_id', $pkg['package_id'])->orderBy('id')->get()->all();
        $this->assertEquals($beforeVouchers->all(), $afterVouchers);
        $this->assertEquals($beforeQuotas, $afterQuotas);
        $this->assertEquals($beforeVersions, $afterVersions);

        $updatedPrint = $printSvc->renderBatchPrint($this->superAdmin, (int) $batch['batch_id'], 'STANDARD_GRID_A4', false);
        $this->assertSame('standard_monthly', $updatedPrint['visual_tier']);
        $this->assertStringContainsString('data-visual-tier="standard_monthly"', $updatedPrint['html']);

        // 4. Unauthorized customer cannot print voucher batch
        $this->expectException(AuthorizationException::class);
        $printSvc->renderBatchPrint($this->customerUser, (int) $batch['batch_id'], 'STANDARD_GRID_A4', false);
    }

    public function test_public_packages_endpoint_exposes_explicit_visual_tier(): void
    {
        /** @var PackageManagerService $pkgSvc */
        $pkgSvc = app(PackageManagerService::class);
        $pkgSvc->createPackageWithInitialVersion([
            'code' => 'PUB_ECO_DAY',
            'name_ar' => 'باقة يومية اقتصادية',
            'name_en' => 'Daily Economy Plan',
            'visual_tier' => 'economy_daily',
            'data_limit_bytes' => 500_000_000,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 1024,
            'rate_limit_down_kbps' => 2048,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '200.0000',
        ], (int) $this->superAdmin->id, 'super_admin');

        $res = $this->getJson('/api/v1/public/packages');
        $res->assertOk();
        $packages = $res->json('data.packages');
        $this->assertNotEmpty($packages);
        $this->assertSame('economy_daily', $packages[0]['visual_tier']);
    }

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $totp = app(TotpMfaService::class);
        $user = User::query()->create([
            'name' => $roleSlug,
            'email' => $email,
            'password' => Hash::make('StrongPass#2026!'),
            'status' => 'ACTIVE',
            'mfa_enabled' => true,
            'mfa_secret_encrypted' => $totp->encryptSecret($totp->generateSecret()),
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        $this->assertNotNull($roleId, "Expected seeded role {$roleSlug}.");
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }
}
