<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Routers\Contracts\HotspotDeploymentTransportInterface;
use App\Modules\Routers\Contracts\HotspotDiscoveryTransportInterface;
use App\Modules\Routers\Services\LoginPageManagementService;
use App\Modules\Routers\Services\RouterOsHotspotDiscoveryService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Support\SimulatedHotspotDeploymentTransport;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class HotspotLoginPageManagementTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed>|null */
    private ?array $discoveryFixture = null;

    private function bindDiscoveryFixtureTransport(): void
    {
        $this->app->instance(HotspotDiscoveryTransportInterface::class, new class($this) implements HotspotDiscoveryTransportInterface
        {
            public function __construct(private readonly HotspotLoginPageManagementTest $test) {}

            public function discoverReadOnly(object $router, string $profileName, ?string $requestedStoragePath = null): array
            {
                return $this->test->readDiscoveryFixture();
            }
        });
    }

    /** @return array<string, mixed> */
    public function readDiscoveryFixture(): array
    {
        if ($this->discoveryFixture === null) {
            throw new DomainException('OBSERVED_DISCOVERY_REQUIRED: No device fixture is available.');
        }

        return $this->discoveryFixture;
    }

    /** @param array<string, mixed> $payload */
    private function qualifyWithFixture(User $admin, array $payload): TestResponse
    {
        $this->discoveryFixture = $payload['observed_discovery'] ?? null;
        unset($payload['observed_discovery']);

        return $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/profiles/qualify', $payload);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_caller_cannot_qualify_hotspot_or_capture_original_without_device_transport(): void
    {
        $admin = $this->createUserWithRole('lp-unverified-admin@wifi-roam.test', 'super_admin');
        $partner = SyntheticRoamingFixtures::createPartner('LP-UNVERIFIED');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'LP-UNVERIFIED-NET');
        $router = SyntheticRoamingFixtures::createRouter($partner, $network, 'nas-unverified', '10.200.93.10', 'V7');
        $payload = [
            'router_id' => $router,
            'profile_name' => 'hsprof-unverified',
            'compatibility_status' => 'QUALIFIED',
            'consent_recorded' => true,
        ];
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/profiles/qualify', $payload)
            ->assertStatus(422)->assertJsonPath('error.code', 'FORGED_COMPATIBILITY_REJECTED');
        $payload['observed_discovery'] = $this->buildObservedDiscovery('nas-unverified', '7.16.2', 'flash/hotspot', '<html><body><form action="$(link-login-only)"><input name="username"></form></body></html>');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/profiles/qualify', $payload)
            ->assertStatus(422)->assertJsonPath('error.code', 'UNVERIFIED_DISCOVERY_REJECTED');
        $this->assertDatabaseMissing('router_hotspot_profiles', ['router_id' => $router]);
    }

    public function test_full_lp01_to_lp07_lifecycle_security_rollback_and_partner_isolation(): void
    {
        $this->bindDiscoveryFixtureTransport();
        $admin = $this->createUserWithRole('lp-admin@wifi-roam.test', 'super_admin');
        $partnerId = SyntheticRoamingFixtures::createPartner('LP-PARTNER-A');
        $netId = SyntheticRoamingFixtures::createNetwork($partnerId, 'LP-NET-A');
        $routerId = SyntheticRoamingFixtures::createRouter($partnerId, $netId, 'nas-lp-a', '10.200.90.10', 'V7');

        $partnerUser = $this->createUserWithRole('lp-partner@wifi-roam.test', 'partner_owner');
        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
        DB::table('tenant_memberships')->insert([
            'user_id' => $partnerUser->id,
            'role_id' => $partnerRoleId,
            'partner_id' => $partnerId,
            'status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Reject unsafe JS/HTML/CDN injection (LP-02/LP-06)
        $badDraft = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/designs', [
            'name' => 'Unsafe Draft',
            'button_label_ar' => '<script>alert(1)</script>',
            'button_label_en' => 'Sign in',
            'placement_slot' => 'BEFORE_LOCAL_FORM',
            'accent_color' => '#0f766e',
        ]);
        $badDraft->assertStatus(422);

        // 2. Save valid draft & approve immutable release
        $draftRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/designs', [
            'name' => 'Unified Aden v1',
            'button_label_ar' => 'الدخول عبر تجوال واي فاي',
            'button_label_en' => 'Sign in with Wi-Fi Roam',
            'placement_slot' => 'BEFORE_LOCAL_FORM',
            'accent_color' => '#0f766e',
        ]);
        $draftRes->assertStatus(201);
        $designId = (int) $draftRes->json('data.design_id');
        $this->assertGreaterThan(0, $designId);

        $approveRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/designs/{$designId}/approve");
        $approveRes->assertStatus(201);
        $releaseId = (int) $approveRes->json('data.release_id');
        $this->assertGreaterThan(0, $releaseId);

        // 3. Qualify router HotSpot profile from verified observed discovery & capture immutable encrypted ORIGINAL_BASELINE
        $originalHtml = "<!doctype html><html><body><form name=\"login\" action=\"\$(link-login-only)\"><input name=\"username\" /></form></body></html>\n";
        $qualifyRes = $this->qualifyWithFixture($admin, [
            'router_id' => $routerId,
            'profile_name' => 'hsprof1',
            'consent_recorded' => true,
            'observed_discovery' => $this->buildObservedDiscovery(
                identity: 'nas-lp-a',
                routerOsVersion: '7.16.2',
                storagePath: 'flash/hotspot',
                loginHtml: $originalHtml,
            ),
        ]);
        $qualifyRes->assertStatus(201);
        $profileId = (int) $qualifyRes->json('data.profile.id');
        $this->assertGreaterThan(0, $profileId);
        $this->assertSame('QUALIFIED', (string) $qualifyRes->json('data.profile.compatibility_status'));
        $this->assertNotNull(DB::table('router_hotspot_profiles')->where('id', $profileId)->value('server_discovery_verified_at_utc'));

        $this->assertSame(
            1,
            DB::table('router_page_snapshots')
                ->where('router_hotspot_profile_id', $profileId)
                ->where('snapshot_kind', 'ORIGINAL_BASELINE')
                ->count()
        );

        // 4. Preview patch & unified diff before mutating router state
        $previewRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/preview", [
            'release_id' => $releaseId,
            'operation_type' => 'ADD',
        ]);
        $previewRes->assertStatus(200);
        $this->assertStringContainsString('wifi-roam-login.html', (string) $previewRes->json('data.patched_original_html'));
        $this->assertStringContainsString('login.html', (string) $previewRes->json('data.unified_page_html'));

        // 5. Execute ADD, HIDE, SHOW, VERIFY, and RESTORE_ORIGINAL
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'ADD',
            'release_id' => $releaseId,
        ])->assertStatus(200);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'HIDE',
        ])->assertStatus(200);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'SHOW',
        ])->assertStatus(200);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'VERIFY',
        ])->assertStatus(200);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$profileId}/operations", [
            'operation_type' => 'RESTORE_ORIGINAL',
        ])->assertStatus(200);

        // 6. Canary-first batch publish
        $batchRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/publish-batch', [
            'release_id' => $releaseId,
            'profile_ids' => [$profileId],
            'idempotency_key' => 'lp-batch-test-001',
        ]);
        $batchRes->assertStatus(200);
        $this->assertSame('AWAITING_DEVICE_VERIFICATION', (string) $batchRes->json('data.overall_status'));

        // 7. Partner read-only status & forbidden admin mutation
        $this->actingAs($partnerUser, 'sanctum')
            ->getJson('/api/v1/partner/login-pages/status')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.profiles');

        $this->actingAs($partnerUser, 'sanctum')
            ->postJson('/api/v1/admin/login-pages/designs', ['name' => 'Forbidden'])
            ->assertStatus(403);

        // Owner Decision: network_ops is authorized alongside super_admin
        $networkOps = $this->createUserWithRole('lp-netops@wifi-roam.test', 'network_ops');
        $this->actingAs($networkOps, 'sanctum')
            ->getJson('/api/v1/admin/login-pages')
            ->assertStatus(200);
    }

    public function test_file010_hotspot_discovery_baseline_security_and_encrypted_readback(): void
    {
        $this->bindDiscoveryFixtureTransport();
        $admin = $this->createUserWithRole('lp-f010-admin@wifi-roam.test', 'super_admin');
        $partnerA = SyntheticRoamingFixtures::createPartner('LP-F010-PARTNER-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('LP-F010-PARTNER-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'LP-F010-NET-A');
        $routerV7 = SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-f010-v7', '10.200.91.10', 'V7');
        $suspendedRouter = SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-f010-susp', '10.200.91.11', 'V7');
        DB::table('routers')->where('id', $suspendedRouter)->update(['status' => 'SUSPENDED']);

        $validHtml = "<!doctype html><html><body><h1>Partner A Original Hotspot</h1><form action=\"\$(link-login-only)\"><input name=\"username\" /></form></body></html>\n";

        // Missing device fixture cannot establish compatibility.
        $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-forged',
            'compatibility_status' => 'QUALIFIED',
            'consent_recorded' => true,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'OBSERVED_DISCOVERY_REQUIRED');

        // 1b. Forged compatibility on unsupported RouterOS version (v6 on V7 router) -> 422 FORGED_COMPATIBILITY_REJECTED
        $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-forged-ver',
            'compatibility_status' => 'QUALIFIED',
            'consent_recorded' => true,
            'observed_discovery' => $this->buildObservedDiscovery('nas-f010-v7', '6.49.17', 'flash/hotspot', $validHtml),
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'FORGED_COMPATIBILITY_REJECTED');

        // 2. Absent original login.html -> 422 MISSING_ORIGINAL_LOGIN_HTML
        $css = 'body { color: #111; }';
        $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-no-login',
            'consent_recorded' => true,
            'observed_discovery' => [
                'observed_router_identity' => 'nas-f010-v7',
                'observed_routeros_version' => '7.16.2',
                'observed_storage_path' => 'flash/hotspot',
                'local_auth_mode' => 'HOTSPOT_USERS',
                'enumeration_complete' => true,
                'transport_mode' => 'LABELED_SIMULATED_TEST_TRANSPORT',
                'files' => [
                    ['path' => 'style.css', 'content' => $css, 'sha256' => hash('sha256', $css), 'size_bytes' => strlen($css)],
                ],
            ],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'MISSING_ORIGINAL_LOGIN_HTML');

        // 3. Built-in sample HTML rejected as ORIGINAL_BASELINE -> 422 SAMPLE_HTML_REJECTED_AS_BASELINE
        $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-sample',
            'consent_recorded' => true,
            'observed_discovery' => $this->buildObservedDiscovery(
                'nas-f010-v7',
                '7.16.2',
                'flash/hotspot',
                LoginPageManagementService::DEFAULT_SAMPLE_ORIGINAL_HTML
            ),
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'SAMPLE_HTML_REJECTED_AS_BASELINE');

        // 4. Incomplete file listing (enumeration_complete=false) -> 422 INCOMPLETE_ORIGINAL_FILE_LISTING
        $incompleteDiscovery = $this->buildObservedDiscovery('nas-f010-v7', '7.16.2', 'flash/hotspot', $validHtml);
        $incompleteDiscovery['enumeration_complete'] = false;
        $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-incomplete',
            'consent_recorded' => true,
            'observed_discovery' => $incompleteDiscovery,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'INCOMPLETE_ORIGINAL_FILE_LISTING');

        // 5. Hash mismatch -> 422 BASELINE_HASH_MISMATCH
        $badHashDiscovery = $this->buildObservedDiscovery('nas-f010-v7', '7.16.2', 'flash/hotspot', $validHtml);
        $badHashDiscovery['files'][0]['sha256'] = str_repeat('0', 64);
        $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-bad-hash',
            'consent_recorded' => true,
            'observed_discovery' => $badHashDiscovery,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'BASELINE_HASH_MISMATCH');

        // 6. Unauthorized router (SUSPENDED status and partner scope mismatch) -> 403 UNAUTHORIZED_ROUTER_SCOPE
        $this->qualifyWithFixture($admin, [
            'router_id' => $suspendedRouter,
            'profile_name' => 'hsprof-susp',
            'consent_recorded' => true,
            'observed_discovery' => $this->buildObservedDiscovery('nas-f010-susp', '7.16.2', 'flash/hotspot', $validHtml),
        ])->assertStatus(403)
            ->assertJsonPath('error.code', 'UNAUTHORIZED_ROUTER_SCOPE');

        $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'partner_id' => $partnerB,
            'profile_name' => 'hsprof-wrong-partner',
            'consent_recorded' => true,
            'observed_discovery' => $this->buildObservedDiscovery('nas-f010-v7', '7.16.2', 'flash/hotspot', $validHtml),
        ])->assertStatus(403)
            ->assertJsonPath('error.code', 'UNAUTHORIZED_ROUTER_SCOPE');

        // 7. Unsafe router-local path traversal & CLI injection -> 422 UNSAFE_ROUTER_STORAGE_PATH
        foreach (['../etc/passwd', '/flash/hotspot', 'flash/hotspot;reboot', 'flash\\hotspot'] as $unsafePath) {
            $this->qualifyWithFixture($admin, [
                'router_id' => $routerV7,
                'profile_name' => 'hsprof-unsafe',
                'consent_recorded' => true,
                'observed_discovery' => $this->buildObservedDiscovery('nas-f010-v7', '7.16.2', $unsafePath, $validHtml),
            ])->assertStatus(422)
                ->assertJsonPath('error.code', 'UNSAFE_ROUTER_STORAGE_PATH');
        }

        // 8. Valid qualification + idempotent duplicate replay + conflicting duplicate baseline rejection (409)
        $validDiscovery = $this->buildObservedDiscovery('nas-f010-v7', '7.16.2', 'flash/hotspot', $validHtml);
        $first = $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-primary',
            'consent_recorded' => true,
            'observed_discovery' => $validDiscovery,
        ])->assertStatus(201);

        $profileId = (int) $first->json('data.profile.id');
        $baselineSnapshotId = (int) $first->json('data.original_baseline_snapshot_id');
        $this->assertGreaterThan(0, $baselineSnapshotId);
        $this->assertFalse((bool) $first->json('data.baseline_reused'));

        // Idempotent replay with identical manifest reuses existing snapshot (count stays 1)
        $replay = $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-primary',
            'consent_recorded' => true,
            'observed_discovery' => $validDiscovery,
        ])->assertStatus(201);
        $this->assertTrue((bool) $replay->json('data.baseline_reused'));
        $this->assertSame($baselineSnapshotId, (int) $replay->json('data.original_baseline_snapshot_id'));
        $this->assertSame(
            1,
            DB::table('router_page_snapshots')
                ->where('router_hotspot_profile_id', $profileId)
                ->where('snapshot_kind', 'ORIGINAL_BASELINE')
                ->count()
        );

        // Conflicting second baseline rejected with 409 DUPLICATE_ORIGINAL_BASELINE_CONFLICT; original preserved
        $modifiedHtml = "<!doctype html><html><body><h1>Modified Different Page</h1></body></html>\n";
        $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-primary',
            'consent_recorded' => true,
            'observed_discovery' => $this->buildObservedDiscovery('nas-f010-v7', '7.16.2', 'flash/hotspot', $modifiedHtml),
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'DUPLICATE_ORIGINAL_BASELINE_CONFLICT');

        // 9. Encrypted read-back and decryption proof + tamper detection
        /** @var LoginPageManagementService $service */
        $service = app(LoginPageManagementService::class);
        $snapRow = DB::table('router_page_snapshots')->where('id', $baselineSnapshotId)->first();
        $this->assertNotNull($snapRow);
        $this->assertNotNull($snapRow->verified_at_utc);
        $this->assertStringNotContainsString('Partner A Original Hotspot', (string) $snapRow->encrypted_payload);
        $this->assertStringContainsString(RouterOsHotspotDiscoveryService::ENVELOPE_FORMAT, (string) $snapRow->encrypted_payload);

        $verified = $service->verifyBaselineSnapshot($baselineSnapshotId);
        $this->assertSame($validHtml, (string) $verified['payload']['login_html']);
        $empty = collect($verified['payload']['files'])->firstWhere('path', 'empty.txt');
        $this->assertSame('', $empty['content']);
        $this->assertSame(0, $empty['size_bytes']);
        $this->assertSame('nas-f010-v7', (string) $verified['payload']['observed_router_identity']);
        $this->assertSame($partnerA, (int) $verified['payload']['partner_id']);

        // Quarantine untrustworthy baseline and verify clean requalification path
        $service->quarantineUntrustworthyBaseline($admin, $profileId, 'Audit requalification drill');
        $quarantinedProfile = DB::table('router_hotspot_profiles')->where('id', $profileId)->first();
        $this->assertSame('UNQUALIFIED', (string) $quarantinedProfile->compatibility_status);
        $this->assertNull($quarantinedProfile->original_baseline_snapshot_id);
        $this->assertSame('QUARANTINED_BASELINE', (string) DB::table('router_page_snapshots')->where('id', $baselineSnapshotId)->value('snapshot_kind'));

        // Requalify after quarantine creates a fresh verified ORIGINAL_BASELINE while preserving quarantined record
        $requalified = $this->qualifyWithFixture($admin, [
            'router_id' => $routerV7,
            'profile_name' => 'hsprof-primary',
            'consent_recorded' => true,
            'observed_discovery' => $validDiscovery,
        ])->assertStatus(201);
        $this->assertNotSame($baselineSnapshotId, (int) $requalified->json('data.original_baseline_snapshot_id'));
        $this->assertSame(2, DB::table('router_page_snapshots')->where('router_hotspot_profile_id', $profileId)->count());
    }

    public function test_file011_staging_independent_readback_rollback_canary_and_spoof_rejection(): void
    {
        $this->bindDiscoveryFixtureTransport();
        $admin = $this->createUserWithRole('lp-f011-admin@wifi-roam.test', 'super_admin');
        $partnerUser = $this->createUserWithRole('lp-f011-partner@wifi-roam.test', 'partner_owner');
        $partnerId = SyntheticRoamingFixtures::createPartner('LP-F011-PARTNER');
        $netId = SyntheticRoamingFixtures::createNetwork($partnerId, 'LP-F011-NET');
        $routerCanaryId = SyntheticRoamingFixtures::createRouter($partnerId, $netId, 'nas-f011-canary', '10.200.92.10', 'V7');
        $routerSecondId = SyntheticRoamingFixtures::createRouter($partnerId, $netId, 'nas-f011-second', '10.200.92.11', 'V6');

        // Bind the test-only transport before any HTTP request resolves a route controller.
        // Laravel caches route controllers and their constructor-injected dependencies.
        $simTransport = new SimulatedHotspotDeploymentTransport;
        $this->app->instance(HotspotDeploymentTransportInterface::class, $simTransport);

        // Create and approve bilingual design release
        $draftRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/designs', [
            'slug' => 'f011-bilingual',
            'button_label_ar' => 'الدخول بكرت تجوال واي فاي',
            'button_label_en' => 'Login with Wi-Fi Roam Card',
            'accent_color' => '#0f766e',
        ])->assertStatus(201);
        $designId = (int) $draftRes->json('data.design_id');
        $releaseRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/designs/{$designId}/approve")->assertStatus(201);
        $releaseId = (int) $releaseRes->json('data.release_id');

        $originalHtml = "<!doctype html><html lang=\"ar\" dir=\"rtl\"><body><div class=\"brand\">شبكة عدن الأصلية</div><div class=\"ad-slot\">Ad Banner</div><form name=\"local-login\" action=\"\$(link-login-only)\"><input name=\"username\" /><button type=\"submit\">كرت محلي</button></form></body></html>\n";
        $originalSha = hash('sha256', $originalHtml);
        $simTransport->seedRouterFiles($routerCanaryId, 'hsprof-canary', ['login.html' => $originalHtml]);
        $simTransport->seedRouterFiles($routerSecondId, 'hsprof-v6', ['login.html' => $originalHtml]);

        $q1 = $this->qualifyWithFixture($admin, [
            'router_id' => $routerCanaryId,
            'profile_name' => 'hsprof-canary',
            'consent_recorded' => true,
            'observed_discovery' => $this->buildObservedDiscovery('nas-f011-canary', '7.16.2', 'flash/hotspot', $originalHtml),
        ])->assertStatus(201);
        $canaryProfileId = (int) $q1->json('data.profile.id');

        $q2 = $this->qualifyWithFixture($admin, [
            'router_id' => $routerSecondId,
            'profile_name' => 'hsprof-v6',
            'consent_recorded' => true,
            'observed_discovery' => $this->buildObservedDiscovery('nas-f011-second', '6.49.17', 'hotspot', $originalHtml),
        ])->assertStatus(201);
        $secondProfileId = (int) $q2->json('data.profile.id');

        // 1. Spoofed verification flags rejected on single operation & batch publish (422 SPOOFED_VERIFICATION_REJECTED)
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'ADD',
            'release_id' => $releaseId,
            'verified_on_device' => true,
        ])->assertStatus(422)->assertJsonPath('error.code', 'SPOOFED_VERIFICATION_REJECTED');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'ADD',
            'release_id' => $releaseId,
            'simulate_verification_failure' => true,
        ])->assertStatus(422)->assertJsonPath('error.code', 'SPOOFED_VERIFICATION_REJECTED');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/publish-batch', [
            'release_id' => $releaseId,
            'profile_ids' => [$canaryProfileId],
            'idempotency_key' => 'f011-spoof-batch',
            'verified_on_device' => true,
        ])->assertStatus(422)->assertJsonPath('error.code', 'SPOOFED_VERIFICATION_REJECTED');

        // 2. Unauthorized publish blocked (partner_owner -> 403)
        $this->actingAs($partnerUser, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'ADD',
            'release_id' => $releaseId,
        ])->assertStatus(403);

        // 3. Clean staged -> activated -> independent read-back verified ADD
        $addRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'ADD',
            'release_id' => $releaseId,
            'idempotency_key' => 'f011-add-canary-001',
        ])->assertStatus(200);
        $this->assertSame('INSTALLED_AND_VERIFIED', (string) $addRes->json('data.job.status'));
        $verifiedHash = (string) $addRes->json('data.profile.observed_content_hash');
        $this->assertSame($releaseId, (int) $addRes->json('data.profile.observed_release_id'));

        // Verify original branding, ad slot, local card form preserved + bilingual unified page has zero external CDN
        $liveFiles = $simTransport->getRouterFiles($routerCanaryId, 'hsprof-canary');
        $this->assertStringContainsString('شبكة عدن الأصلية', $liveFiles['login.html']);
        $this->assertStringContainsString('Ad Banner', $liveFiles['login.html']);
        $this->assertStringContainsString('كرت محلي', $liveFiles['login.html']);
        $this->assertStringContainsString('wifi-roam-login.html', $liveFiles['login.html']);
        $this->assertStringContainsString('تجوال واي فاي', $liveFiles['wifi-roam-login.html']);
        $this->assertStringContainsString('Wi-Fi Roam', $liveFiles['wifi-roam-login.html']);
        $this->assertStringNotContainsString('http://', $liveFiles['wifi-roam-login.html']);
        $this->assertStringNotContainsString('https://', $liveFiles['wifi-roam-login.html']);

        // Verify must independently confirm BOTH files of a managed release.
        // Missing/corrupt unified page cannot be hidden by a correct login.html hash.
        $simTransport->seedRouterFiles($routerCanaryId, 'hsprof-canary', ['login.html' => $liveFiles['login.html']]);
        $missingUnified = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'VERIFY',
            'idempotency_key' => 'f011-verify-missing-unified',
        ])->assertStatus(200);
        $this->assertSame('FAILED', (string) $missingUnified->json('data.job.status'));
        $this->assertSame($verifiedHash, (string) $missingUnified->json('data.profile.observed_content_hash'));

        $simTransport->seedRouterFiles($routerCanaryId, 'hsprof-canary', $liveFiles);
        $verifiedAgain = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'VERIFY',
            'idempotency_key' => 'f011-verify-both-files',
        ])->assertStatus(200);
        $this->assertSame('INSTALLED_AND_VERIFIED', (string) $verifiedAgain->json('data.job.status'));

        // 4. Duplicate operation idempotency replay
        $dupRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'ADD',
            'release_id' => $releaseId,
            'idempotency_key' => 'f011-add-canary-001',
        ])->assertStatus(200);
        $this->assertTrue((bool) $dupRes->json('data.idempotent_replay'));

        // 5. Stale job conflict (409 STALE_JOB_CONFLICT)
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'HIDE',
            'expected_observed_content_hash' => str_repeat('f', 64),
        ])->assertStatus(409)->assertJsonPath('error.code', 'STALE_JOB_CONFLICT');

        // 6. Read-back hash mismatch triggers rollback & preserves last verified observed state
        $simTransport->corruptNextReadBackHash = true;
        $mismatchRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'HIDE',
            'idempotency_key' => 'f011-hide-mismatch',
        ])->assertStatus(200);
        $this->assertSame('FAILED', (string) $mismatchRes->json('data.job.status'));
        $this->assertSame($verifiedHash, (string) $mismatchRes->json('data.profile.observed_content_hash'));
        $this->assertSame($releaseId, (int) $mismatchRes->json('data.profile.observed_release_id'));
        $this->assertGreaterThanOrEqual(1, $simTransport->rollbackCallCount);

        // 7. Interrupted transfer during staging preserves last verified observed state
        $simTransport->failNextStaging = true;
        $interruptedRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'HIDE',
            'idempotency_key' => 'f011-hide-interrupted',
        ])->assertStatus(200);
        $this->assertSame('FAILED', (string) $interruptedRes->json('data.job.status'));
        $this->assertSame($verifiedHash, (string) $interruptedRes->json('data.profile.observed_content_hash'));

        // 8. Canary-first batch halt when canary fails
        $simTransport->failNextStaging = true;
        $canaryBatch = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/login-pages/publish-batch', [
            'release_id' => $releaseId,
            'profile_ids' => [$canaryProfileId, $secondProfileId],
            'idempotency_key' => 'f011-canary-halt',
        ])->assertStatus(200);
        $this->assertSame('HALTED_CANARY_FAILED', (string) $canaryBatch->json('data.overall_status'));
        $this->assertTrue((bool) $canaryBatch->json('data.canary_halted'));
        $this->assertSame('HALTED_CANARY_FAILED', (string) $canaryBatch->json('data.targets.1.status'));

        // 9. Exact-hash RESTORE_ORIGINAL verified via independent read-back
        $restoreRes = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/login-pages/profiles/{$canaryProfileId}/operations", [
            'operation_type' => 'RESTORE_ORIGINAL',
            'idempotency_key' => 'f011-restore-original',
        ])->assertStatus(200);
        $this->assertSame('RESTORED_AND_VERIFIED', (string) $restoreRes->json('data.job.status'));
        $this->assertSame($originalSha, (string) $restoreRes->json('data.profile.observed_content_hash'));
        $this->assertNull($restoreRes->json('data.profile.observed_release_id'));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildObservedDiscovery(
        string $identity,
        string $routerOsVersion,
        string $storagePath,
        string $loginHtml,
    ): array {
        $css = "body { font-family: sans-serif; }\n";
        $files = [
            [
                'path' => 'empty.txt',
                'content' => '',
                'sha256' => hash('sha256', ''),
                'size_bytes' => 0,
            ],
            [
                'path' => 'login.html',
                'content' => $loginHtml,
                'sha256' => hash('sha256', $loginHtml),
                'size_bytes' => strlen($loginHtml),
            ],
            [
                'path' => 'style.css',
                'content' => $css,
                'sha256' => hash('sha256', $css),
                'size_bytes' => strlen($css),
            ],
        ];

        $manifest = array_map(
            static fn (array $f): array => ['path' => $f['path'], 'sha256' => $f['sha256'], 'size_bytes' => $f['size_bytes']],
            $files
        );

        return [
            'observed_router_identity' => $identity,
            'observed_routeros_version' => $routerOsVersion,
            'observed_storage_path' => $storagePath,
            'local_auth_mode' => 'HOTSPOT_USERS',
            'enumeration_complete' => true,
            'observed_at_utc' => now('UTC')->toIso8601String(),
            'transport_mode' => 'LABELED_SIMULATED_TEST_TRANSPORT',
            'manifest_sha256' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'files' => $files,
        ];
    }

    private function createUserWithRole(string $email, string $roleSlug): User
    {
        $user = User::query()->create([
            'name' => $roleSlug,
            'email' => $email,
            'password' => Hash::make('StrongPass#2026!'),
            'status' => 'ACTIVE',
        ]);
        $roleId = (int) DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }
}
