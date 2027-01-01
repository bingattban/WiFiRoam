<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Services\TotpMfaService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PhaseVis01BrandingAndVisualTierTest extends TestCase
{
    use RefreshDatabase;

    private User $generalManager;

    private User $financeAdmin;

    private User $partnerOwner;

    private User $customerUser;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(RoleAndPermissionSeeder::class);

        $this->generalManager = $this->createUserWithRole('gm-branding@wifiroam.test', 'general_manager');
        $this->financeAdmin = $this->createUserWithRole('fin-branding@wifiroam.test', 'finance_admin');
        $this->partnerOwner = $this->createUserWithRole('partner-branding@wifiroam.test', 'partner_owner');
        $this->customerUser = $this->createUserWithRole('cust-branding@wifiroam.test', 'customer_account');
    }

    public function test_public_manifest_returns_canonical_defaults_etag_and_screen_policy(): void
    {
        $res = $this->getJson('/api/v1/public/branding');
        $res->assertOk();
        $res->assertJsonPath('data.revision_number', 0);
        $res->assertJsonPath('data.assets.logo.source', 'default');
        $res->assertJsonPath('data.assets.voucher_generic.source', 'default');
        $res->assertJsonPath('data.screen_policy.admin_dashboard.mode', 'neutral_operational');
        $res->assertJsonPath('data.screen_policy.admin_dashboard.allow_detailed_photo_behind_content', false);
        $res->assertJsonPath('data.screen_policy.partner_dashboard.mode', 'controlled_banner_only');
        $res->assertJsonPath('data.screen_policy.customer_portal.mode', 'controlled_banner_only');

        $etag = (string) $res->headers->get('ETag');
        $this->assertNotSame('', $etag);

        $cached = $this->withHeader('If-None-Match', $etag)->get('/api/v1/public/branding');
        $cached->assertStatus(304);
    }

    public function test_unauthorized_roles_cannot_view_or_mutate_branding(): void
    {
        $this->getJson('/api/v1/admin/branding')->assertStatus(401);

        foreach ([$this->financeAdmin, $this->partnerOwner, $this->customerUser] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/branding')->assertStatus(403);
            $this->postJson('/api/v1/admin/branding/publish', [
                'expected_revision_number' => 0,
                'reason_code' => 'UNAUTHORIZED_ATTEMPT',
            ])->assertStatus(403);
            $this->postJson('/api/v1/admin/branding/restore-defaults', [
                'expected_revision_number' => 0,
                'reason_code' => 'UNAUTHORIZED_ATTEMPT',
            ])->assertStatus(403);
        }

        $this->assertGreaterThanOrEqual(
            3,
            DB::table('audit_logs')->where('target_type', 'branding')->where('action', 'like', '%denied%')->count(),
        );
    }

    public function test_gm_draft_upload_isolation_atomic_publish_conflict_rollback_and_restore(): void
    {
        Sanctum::actingAs($this->generalManager);

        $validSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 128" width="320" height="128"><circle cx="64" cy="64" r="32" fill="#0F766E"/></svg>';
        $file = UploadedFile::fake()->createWithContent('logo-new.svg', $validSvg);

        $upload = $this->post('/api/v1/admin/branding/draft/assets', [
            'asset_key' => 'logo',
            'file' => $file,
        ]);
        $upload->assertStatus(201);
        $upload->assertJsonPath('data.asset_key', 'logo');

        // Draft isolation: public manifest still serves default before publish.
        $this->getJson('/api/v1/public/branding')->assertJsonPath('data.assets.logo.source', 'default');
        $this->get('/api/v1/public/branding/assets/logo')->assertStatus(404);

        // GM can preview draft, non-GM cannot.
        $this->get('/api/v1/admin/branding/draft/assets/logo/preview')->assertOk();
        Sanctum::actingAs($this->financeAdmin);
        $this->get('/api/v1/admin/branding/draft/assets/logo/preview')->assertStatus(403);

        // Concurrent publish conflict (wrong expected_revision_number).
        Sanctum::actingAs($this->generalManager);
        $this->postJson('/api/v1/admin/branding/publish', [
            'expected_revision_number' => 99,
            'reason_code' => 'STALE_PUBLISH',
        ])->assertStatus(409);

        // Atomic publish succeeds.
        $pub = $this->postJson('/api/v1/admin/branding/publish', [
            'expected_revision_number' => 0,
            'reason_code' => 'BRAND_REFRESH_V1',
            'notes' => 'Initial vector logo publication',
        ]);
        $pub->assertOk();
        $rev1 = (int) $pub->json('data.active_revision_number');
        $this->assertGreaterThan(0, $rev1);

        // Public manifest now serves override with revision token.
        $publicAfter = $this->getJson('/api/v1/public/branding');
        $publicAfter->assertOk();
        $publicAfter->assertJsonPath('data.revision_number', $rev1);
        $publicAfter->assertJsonPath('data.assets.logo.source', 'override');
        $this->get('/api/v1/public/branding/assets/logo')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        // Restore all defaults atomically.
        $restore = $this->postJson('/api/v1/admin/branding/restore-defaults', [
            'expected_revision_number' => $rev1,
            'reason_code' => 'RESTORE_BASELINE',
        ]);
        $restore->assertOk();
        $rev2 = (int) $restore->json('data.active_revision_number');
        $this->getJson('/api/v1/public/branding')->assertJsonPath('data.assets.logo.source', 'default');

        // Rollback back to rev1 restores override.
        $rollback = $this->postJson('/api/v1/admin/branding/rollback', [
            'target_revision_number' => $rev1,
            'expected_revision_number' => $rev2,
            'reason_code' => 'ROLLBACK_TO_REV1',
        ]);
        $rollback->assertOk();
        $this->getJson('/api/v1/public/branding')->assertJsonPath('data.assets.logo.source', 'override');

        // Manual cache revalidation bumps cache_epoch without code changes.
        $beforeCache = $this->getJson('/api/v1/public/branding')->assertOk();
        $beforeEpoch = (int) $beforeCache->json('data.cache_epoch');
        $beforeEtag = (string) $beforeCache->headers->get('ETag');
        $reval = $this->postJson('/api/v1/admin/branding/cache/revalidate', [
            'reason_code' => 'MANUAL_FILE_SWAP',
        ]);
        $reval->assertOk();
        $this->assertSame($beforeEpoch + 1, (int) $reval->json('data.cache_epoch'));
        $afterCache = $this->getJson('/api/v1/public/branding')->assertOk()
            ->assertJsonPath('data.cache_epoch', $beforeEpoch + 1)
            ->assertJsonPath('data.revision_number', $beforeCache->json('data.revision_number'))
            ->assertJsonPath('data.assets.logo.source', 'override');
        $this->assertNotSame($beforeEtag, (string) $afterCache->headers->get('ETag'));

        // Audit logs recorded without raw SVG binary content.
        $actions = DB::table('audit_logs')->where('target_type', 'branding')->pluck('action')->all();
        $this->assertContains('branding.draft_asset_uploaded', $actions);
        $this->assertContains('branding.publish_conflict', $actions);
        $this->assertContains('branding.revision_published', $actions);
        $this->assertContains('branding.defaults_restored', $actions);
        $this->assertContains('branding.revision_rolled_back', $actions);
        $this->assertContains('branding.cache_revalidated', $actions);
    }

    public function test_malicious_svg_path_traversal_and_invalid_images_are_rejected(): void
    {
        Sanctum::actingAs($this->generalManager);

        $cases = [
            'script_svg' => ['logo', 'evil.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
            'event_handler_svg' => ['logo', 'click.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="10" height="10"/></svg>'],
            'external_href_svg' => ['logo', 'ssrf.svg', '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://evil.example/a.png"/></svg>'],
            'entity_js_svg' => ['logo', 'entity-js.svg', '<svg xmlns="http://www.w3.org/2000/svg"><a href="&#x6a;avascript:alert(1)"><rect width="10" height="10"/></a></svg>'],
            'animate_svg' => ['logo', 'animate.svg', '<svg xmlns="http://www.w3.org/2000/svg"><animate attributeName="href" to="javascript:alert(1)"/></svg>'],
            'proto_relative_svg' => ['logo', 'proto.svg', '<svg xmlns="http://www.w3.org/2000/svg"><image href="//evil.example/a.png"/></svg>'],
            'non_svg_root' => ['logo', 'polyglot.svg', '<html><body><svg xmlns="http://www.w3.org/2000/svg"/></body></html>'],
            'path_traversal' => ['logo', '../etc/passwd.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>'],
            'double_ext' => ['logo_fallback', 'shell.php.png', "\x89PNG\r\n\x1a\nfake"],
            'fake_mime_png' => ['logo_fallback', 'notreally.png', 'plain text disguised as png'],
        ];

        foreach ($cases as $label => [$slot, $filename, $content]) {
            $file = UploadedFile::fake()->createWithContent($filename, $content);
            $resp = $this->post('/api/v1/admin/branding/draft/assets', [
                'asset_key' => $slot,
                'file' => $file,
            ]);
            $resp->assertStatus(422, "Expected 422 rejection for security case: {$label}");
        }
    }

    public function test_explicit_package_visual_tier_validation_and_generic_default(): void
    {
        Sanctum::actingAs($this->financeAdmin);

        // 1. Package created without visual_tier defaults cleanly to 'generic' (never inferred from name).
        $createDefault = $this->postJson('/api/v1/admin/packages', [
            'code' => 'MONTHLY_ECO_NAME_ONLY',
            'name_ar' => 'باقة اقتصادية شهرية بالاسم فقط',
            'name_en' => 'Monthly Economy Name Only',
            'data_limit_bytes' => 1073741824,
            'validity_duration_seconds' => 2592000,
            'rate_limit_up_kbps' => 2048,
            'rate_limit_down_kbps' => 4096,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '500.0000',
        ]);
        $createDefault->assertStatus(201);
        $createDefault->assertJsonPath('data.visual_tier', 'generic');
        $pkgId = (int) $createDefault->json('data.package_id');

        // 2. Explicit visual_tier accepted on creation.
        $createExplicit = $this->postJson('/api/v1/admin/packages', [
            'code' => 'STD_WEEKLY_01',
            'name_ar' => 'باقة أسبوعية قياسية',
            'name_en' => 'Standard Weekly 01',
            'visual_tier' => 'standard_weekly',
            'data_limit_bytes' => 3221225472,
            'validity_duration_seconds' => 604800,
            'rate_limit_up_kbps' => 2048,
            'rate_limit_down_kbps' => 4096,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '1000.0000',
        ]);
        $createExplicit->assertStatus(201);
        $createExplicit->assertJsonPath('data.visual_tier', 'standard_weekly');

        // 3. Invalid visual_tier rejected with 422.
        $this->postJson('/api/v1/admin/packages', [
            'code' => 'BAD_TIER_01',
            'name_ar' => 'باقة غير صالحة',
            'name_en' => 'Invalid Tier',
            'visual_tier' => 'vip_gold_super',
            'data_limit_bytes' => 1073741824,
            'validity_duration_seconds' => 86400,
            'rate_limit_up_kbps' => 1024,
            'rate_limit_down_kbps' => 2048,
            'credential_mode' => 'CODE_ONLY',
            'list_price' => '200.0000',
        ])->assertStatus(422);

        // 4. Updating visual_tier updates presentation metadata without touching versions.
        $patch = $this->patchJson("/api/v1/admin/packages/{$pkgId}", [
            'visual_tier' => 'economy_monthly',
        ]);
        $patch->assertOk();
        $patch->assertJsonPath('data.visual_tier', 'economy_monthly');
        $this->assertSame(1, DB::table('package_versions')->where('package_id', $pkgId)->count());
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
