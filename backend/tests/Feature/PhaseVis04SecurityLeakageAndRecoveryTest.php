<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Branding\Services\BrandingManagerService;
use App\Modules\Identity\Services\TotpMfaService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PhaseVis04SecurityLeakageAndRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $generalManager;

    private User $financeAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(RoleAndPermissionSeeder::class);

        $this->generalManager = $this->createUserWithRole('gm-vis04@wifiroam.test', 'general_manager');
        $this->financeAdmin = $this->createUserWithRole('fin-vis04@wifiroam.test', 'finance_admin');
    }

    public function test_missing_override_file_on_disk_falls_back_cleanly_to_packaged_default(): void
    {
        Sanctum::actingAs($this->generalManager);

        $validSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 128" width="320" height="128"><rect width="320" height="128" fill="#0F766E"/></svg>';
        $this->post('/api/v1/admin/branding/draft/assets', [
            'asset_key' => 'logo',
            'file' => UploadedFile::fake()->createWithContent('logo.svg', $validSvg),
        ])->assertStatus(201);

        $this->postJson('/api/v1/admin/branding/publish', [
            'expected_revision_number' => 0,
            'reason_code' => 'VIS04_RECOVERY_TEST',
        ])->assertOk();

        // Confirm override is active first.
        $this->getJson('/api/v1/public/branding')
            ->assertOk()
            ->assertJsonPath('data.assets.logo.source', 'override');

        // Simulate missing file on disk (storage failure / manual deletion).
        $override = DB::table('branding_asset_overrides')
            ->where('asset_key', 'logo')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($override);
        Storage::disk(BrandingManagerService::STORAGE_DISK)->delete((string) $override->storage_path);

        // Public manifest must never throw 500; it must cleanly fall back to packaged default.
        $fallback = $this->getJson('/api/v1/public/branding');
        $fallback->assertOk();
        $fallback->assertJsonPath('data.assets.logo.source', 'default');

        // Direct asset endpoint returns 404 cleanly (never 500).
        $this->get('/api/v1/public/branding/assets/logo')->assertStatus(404);
    }

    public function test_tampered_override_file_failing_sha256_integrity_is_not_served(): void
    {
        Sanctum::actingAs($this->generalManager);

        $validSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 128" width="320" height="128"><circle cx="64" cy="64" r="32" fill="#0F766E"/></svg>';
        $this->post('/api/v1/admin/branding/draft/assets', [
            'asset_key' => 'logo',
            'file' => UploadedFile::fake()->createWithContent('logo.svg', $validSvg),
        ])->assertStatus(201);

        $this->postJson('/api/v1/admin/branding/publish', [
            'expected_revision_number' => 0,
            'reason_code' => 'VIS04_INTEGRITY_TEST',
        ])->assertOk();

        $override = DB::table('branding_asset_overrides')
            ->where('asset_key', 'logo')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($override);

        // Tamper with stored bytes after publication.
        Storage::disk(BrandingManagerService::STORAGE_DISK)->put(
            (string) $override->storage_path,
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        );

        // SHA-256 mismatch must block serving tampered file.
        $this->get('/api/v1/public/branding/assets/logo')->assertStatus(404);
    }

    public function test_synthetic_canary_voucher_credential_never_leaks_into_branding_or_audit_logs(): void
    {
        Sanctum::actingAs($this->financeAdmin);
        $pkg = $this->postJson('/api/v1/admin/packages', [
            'code' => 'VIS04_CANARY_PKG',
            'name_ar' => 'باقة اختبار تسرب VIS-04',
            'name_en' => 'VIS-04 Canary Leakage Package',
            'visual_tier' => 'standard_weekly',
            'data_limit_bytes' => 1073741824,
            'validity_duration_seconds' => 604800,
            'rate_limit_up_kbps' => 1024,
            'rate_limit_down_kbps' => 2048,
            'credential_mode' => 'DISTINCT_CREDENTIALS',
            'list_price' => '500.0000',
        ]);
        $pkg->assertStatus(201);
        $pkgId = (int) $pkg->json('data.package_id');
        $versionId = (int) DB::table('package_versions')->where('package_id', $pkgId)->value('id');

        // Use the production voucher generator so the canary has authentic credentials, a batch and quota.
        $batch = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $versionId,
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: (int) $this->financeAdmin->id,
        );
        $canary = $batch['vouchers'][0];
        $voucherId = (int) $canary['id'];
        $canaryCode = (string) $canary['username'];
        $canaryPassword = (string) $canary['password'];
        $this->assertNotSame('', $canaryCode);
        $this->assertNotSame('', $canaryPassword);
        $this->assertNotSame($canaryCode, $canaryPassword);
        $beforeVoucher = DB::table('vouchers')->where('id', $voucherId)->firstOrFail();
        $beforeQuota = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->firstOrFail();
        $beforeVersion = DB::table('package_versions')->where('id', $versionId)->firstOrFail();

        // Perform branding publication and visual_tier update.
        Sanctum::actingAs($this->generalManager);
        $this->postJson('/api/v1/admin/branding/cache/revalidate', [
            'reason_code' => 'VIS04_CANARY_CHECK',
        ])->assertOk();

        Sanctum::actingAs($this->financeAdmin);
        $this->patchJson("/api/v1/admin/packages/{$pkgId}", [
            'visual_tier' => 'economy_monthly',
        ])->assertOk();

        // Public branding and public packages must never expose voucher credentials.
        $publicBranding = $this->getJson('/api/v1/public/branding')->assertOk()->getContent() ?: '';
        $publicPackages = $this->getJson('/api/v1/public/packages')->assertOk()->getContent() ?: '';
        $this->assertStringContainsString('VIS04_CANARY_PKG', $publicPackages);
        $this->assertStringNotContainsString($canaryCode, $publicBranding);
        $this->assertStringNotContainsString($canaryPassword, $publicBranding);
        $this->assertStringNotContainsString($canaryCode, $publicPackages);
        $this->assertStringNotContainsString($canaryPassword, $publicPackages);

        // Audit logs must never contain raw voucher credentials.
        $auditDump = json_encode(DB::table('audit_logs')->get()->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($canaryCode, $auditDump);
        $this->assertStringNotContainsString($canaryPassword, $auditDump);

        // Voucher commercial terms & balance must remain completely untouched.
        $voucher = DB::table('vouchers')->where('id', $voucherId)->firstOrFail();
        $quota = DB::table('voucher_quotas')->where('voucher_id', $voucherId)->firstOrFail();
        $version = DB::table('package_versions')->where('id', $versionId)->firstOrFail();
        $this->assertSame('GENERATED', $voucher->status);
        $this->assertSame($canaryCode, $voucher->username_display);
        $this->assertSame(1073741824, (int) $quota->total_bytes_granted);
        $this->assertSame(0, (int) $quota->confirmed_bytes_consumed);
        $this->assertSame(0, (int) $quota->active_bytes_reserved);
        $this->assertSame(0, (int) $quota->uncertain_bytes_locked);
        $this->assertEquals($beforeVoucher, $voucher);
        $this->assertEquals($beforeQuota, $quota);
        $this->assertEquals($beforeVersion, $version);
    }

    public function test_failed_conflicting_publish_preserves_active_revision_atomically(): void
    {
        Sanctum::actingAs($this->generalManager);

        $svgV1 = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 128" width="320" height="128"><rect width="320" height="128" fill="#0F766E"/></svg>';
        $this->post('/api/v1/admin/branding/draft/assets', [
            'asset_key' => 'logo',
            'file' => UploadedFile::fake()->createWithContent('logo-v1.svg', $svgV1),
        ])->assertStatus(201);

        $pub1 = $this->postJson('/api/v1/admin/branding/publish', [
            'expected_revision_number' => 0,
            'reason_code' => 'VIS04_REV1',
        ]);
        $pub1->assertOk();
        $rev1 = (int) $pub1->json('data.active_revision_number');
        $etag1 = (string) $this->getJson('/api/v1/public/branding')->headers->get('ETag');

        // Upload a second draft and attempt publish with stale expected_revision_number.
        $svgV2 = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 128" width="320" height="128"><rect width="320" height="128" fill="#B45309"/></svg>';
        $this->post('/api/v1/admin/branding/draft/assets', [
            'asset_key' => 'logo',
            'file' => UploadedFile::fake()->createWithContent('logo-v2.svg', $svgV2),
        ])->assertStatus(201);

        $this->postJson('/api/v1/admin/branding/publish', [
            'expected_revision_number' => 0,
            'reason_code' => 'VIS04_STALE_CONFLICT',
        ])->assertStatus(409);

        // Active revision and ETag must remain unchanged.
        $afterConflict = $this->getJson('/api/v1/public/branding');
        $afterConflict->assertOk();
        $afterConflict->assertJsonPath('data.revision_number', $rev1);
        $this->assertSame($etag1, (string) $afterConflict->headers->get('ETag'));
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
