<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\RadiusGateway\Services\FreeRadiusClientSyncService;
use App\Modules\Routers\Services\DeviceAvailabilityService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PartnerNetworkConnectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_admin_provisions_partners_networks_v6_v7_routers_and_tenant_isolation_holds(): void
    {
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $admin = User::query()->create([
            'name' => 'Net Admin',
            'email' => 'netadmin@wifi-roam.test',
            'password' => Hash::make('AdminPass!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        $p1 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Synthetic Partner A',
            'display_name_ar' => 'شبكة الشريك أ',
            'display_name_en' => 'Partner A Net',
        ])->assertStatus(201)->json('data.id');

        $p2 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Synthetic Partner B',
            'display_name_ar' => 'شبكة الشريك ب',
            'display_name_en' => 'Partner B Net',
        ])->assertStatus(201)->json('data.id');

        $n1 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $p1,
            'code' => 'NET-A-01',
            'name' => 'Aden Central Hotspot',
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
        ])->assertStatus(201)->json('data.id');

        $n2 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $p2,
            'code' => 'NET-B-01',
            'name' => 'Mukalla Coastal Hotspot',
            'coexistence_mode' => 'LOCAL_USER_MANAGER',
            'radius_realm_prefix' => 'wfr',
        ])->assertStatus(201)->json('data.id');

        // Every unsupported version/transport pair is rejected before creating a router.
        foreach ([
            ['V6', 'WIREGUARD'],
            ['V6', 'L2TP_IPSEC'],
            ['V7', 'IPSEC_IKEV2'],
            ['V7', 'L2TP_IPSEC'],
        ] as [$generation, $transport]) {
            $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
                'network_id' => $n1,
                'nas_identifier' => 'UNSUPPORTED-NAS',
                'nas_vpn_ip' => '10.250.1.99',
                'routeros_generation' => $generation,
                'vpn_transport_type' => $transport,
            ])->assertStatus(422)->assertJsonPath('error.code', 'INCOMPATIBLE_VPN_TRANSPORT');
        }
        $this->assertDatabaseMissing('routers', ['nas_identifier' => 'UNSUPPORTED-NAS']);

        // Provision RouterOS v7 WireGuard router
        $rV7 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $n1,
            'nas_identifier' => 'NAS-ADEN-V7',
            'nas_vpn_ip' => '10.250.1.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(201)->json('data.id');

        // Provision RouterOS v6 encrypted VPN router
        $rV6 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $n2,
            'nas_identifier' => 'NAS-MUKALLA-V6',
            'nas_vpn_ip' => '10.250.1.11',
            'routeros_generation' => 'V6',
            'vpn_transport_type' => 'IPSEC_IKEV2',
        ])->assertStatus(201)->json('data.id');

        // Verify v7 WireGuard onboarding + rollback preserves local egress
        $v7Script = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rV7}/connector-script")
            ->assertOk()
            ->assertJsonPath('data.local_egress_preserved', true)
            ->assertJsonPath('data.hardware_verification_required', true)
            ->json('data');
        $this->assertStringContainsString('/interface wireguard', $v7Script['onboarding_script']);
        $this->assertStringContainsString('allowed-address=10.250.0.1/32', $v7Script['onboarding_script']);
        $this->assertStringContainsString('comment="wifi-roam-managed"', $v7Script['rollback_script']);

        // Verify v6 IPsec onboarding + rollback preserves local egress
        $v6Script = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rV6}/connector-script")
            ->assertOk()
            ->json('data');
        $this->assertStringContainsString('/ip ipsec policy', $v6Script['onboarding_script']);
        $this->assertStringContainsString('/interface bridge add name=br-wifiroam-lo', $v6Script['onboarding_script']);
        $this->assertStringContainsString('/ip firewall nat add chain=srcnat action=accept', $v6Script['onboarding_script']);
        $this->assertStringContainsString('ipsec-policy=in,ipsec', $v6Script['onboarding_script']);
        $this->assertStringContainsString('in-interface=wg-wifi-roam', $v7Script['onboarding_script']);
        $this->assertStringContainsString('/ip firewall nat remove', $v6Script['rollback_script']);
        $this->assertStringContainsString('Restore saved', $v6Script['rollback_script']);
        $this->assertStringContainsString('domain="wfr"', $v6Script['onboarding_script']);
        $this->assertStringNotContainsString('require-message-authenticator=yes', $v6Script['onboarding_script']);
        $this->assertStringNotContainsString('/system identity set', $v6Script['onboarding_script']);
        $this->assertStringNotContainsString('/system identity set', $v7Script['onboarding_script']);
        $this->assertStringContainsString('require-message-authenticator=yes', $v7Script['onboarding_script']);

        // Verify Partner A user sees ONLY Partner A networks (A41)
        $partnerUser = User::query()->create([
            'name' => 'Partner A Owner',
            'email' => 'owner-a@wifi-roam.test',
            'password' => Hash::make('OwnerPass!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $partnerUser->id, 'role_id' => $partnerRoleId]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $partnerUser->id,
            'partner_id' => $p1,
            'role_id' => $partnerRoleId,
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $partnerResp = $this->actingAs($partnerUser, 'sanctum')
            ->getJson('/api/v1/partner/networks')
            ->assertOk();
        $partnerResp->assertJsonCount(1, 'data.networks');
        $partnerResp->assertJsonPath('data.networks.0.code', 'NET-A-01');
    }

    public function test_partner_profile_status_multiple_networks_and_router_conflict_guards(): void
    {
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $admin = User::query()->create([
            'name' => 'Inventory Admin',
            'email' => 'inv-admin@wifi-roam.test',
            'password' => Hash::make('AdminPass!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        // 10.1: Create & update partner profile/status (ACTIVE -> SUSPENDED)
        $p1 = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Partner One Co',
            'display_name_ar' => 'الشريك الأول',
            'display_name_en' => 'Partner One',
        ])->assertStatus(201)->json('data.id');

        $p2 = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Partner Two Co',
            'display_name_ar' => 'الشريك الثاني',
            'display_name_en' => 'Partner Two',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/partners/{$p1}", [
                'display_name_en' => 'Partner One Updated',
                'status' => 'SUSPENDED',
            ])
            ->assertOk()
            ->assertJsonPath('data.partner.status', 'SUSPENDED')
            ->assertJsonPath('data.partner.display_name_en', 'Partner One Updated');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/partners')
            ->assertOk()
            ->assertJsonCount(2, 'data.partners');

        // 10.2: One partner can own multiple networks; duplicate code or invalid partner rejected
        $n1a = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $p1,
            'code' => 'P1-NET-01',
            'name' => 'Partner 1 North',
            'location_label' => 'Aden North',
        ])->assertStatus(201)->json('data.id');

        $n1b = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $p1,
            'code' => 'P1-NET-02',
            'name' => 'Partner 1 South',
            'location_label' => 'Aden South',
        ])->assertStatus(201)->json('data.id');

        $n2 = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $p2,
            'code' => 'P2-NET-01',
            'name' => 'Partner 2 Main',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $p1,
            'code' => 'P1-NET-01',
            'name' => 'Duplicate Code',
        ])->assertStatus(422);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/networks/{$n1b}", [
            'location_label' => 'Aden Crater',
            'status' => 'SUSPENDED',
        ])->assertOk()->assertJsonPath('data.network.status', 'SUSPENDED');

        // Re-enable both tenant and target network before exercising admitted device operations.
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/partners/{$p1}", ['status' => 'ACTIVE'])->assertOk();
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/networks/{$n1b}", ['status' => 'ACTIVE'])->assertOk();

        // 10.3: Unique NAS identity & VPN IP; same-partner reassignment allowed; cross-partner reassignment denied
        $routerId = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $n1a,
            'nas_identifier' => 'NAS-P1-01',
            'nas_vpn_ip' => '10.250.2.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(201)->json('data.id');

        // Duplicate NAS identifier rejected
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $n2,
            'nas_identifier' => 'NAS-P1-01',
            'nas_vpn_ip' => '10.250.2.11',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(422);

        // Cross-partner reassignment strictly denied (422 CONFLICTING_NETWORK_OWNERSHIP)
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/routers/{$routerId}", ['network_id' => $n2])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CONFLICTING_NETWORK_OWNERSHIP');

        // Same-partner reassignment & maintenance status allowed
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/routers/{$routerId}", [
                'network_id' => $n1b,
                'status' => 'MAINTENANCE',
            ])
            ->assertOk()
            ->assertJsonPath('data.router.network_id', $n1b)
            ->assertJsonPath('data.router.status', 'MAINTENANCE');

        // Inventory list never leaks radius_secret_encrypted
        $inventory = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/routers')
            ->assertOk()
            ->json('data.routers.0');
        $this->assertArrayNotHasKey('radius_secret_encrypted', $inventory);
    }

    public function test_device_credential_rotation_revocation_and_availability_diagnostics(): void
    {
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $admin = User::query()->create([
            'name' => 'Ops Admin',
            'email' => 'ops-cred@wifi-roam.test',
            'password' => Hash::make('AdminPass!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        $p1 = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Ops Partner LLC',
            'display_name_ar' => 'شريك العمليات',
            'display_name_en' => 'Ops Partner',
        ])->assertStatus(201)->json('data.id');

        $n1 = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $p1,
            'code' => 'OPS-NET-01',
            'name' => 'Ops Main Hotspot',
        ])->assertStatus(201)->json('data.id');

        $routerId = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $n1,
            'nas_identifier' => 'NAS-OPS-V7',
            'nas_vpn_ip' => '10.250.3.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(201)->json('data.id');

        // 10.6: Initial state with no contact must be UNKNOWN and never imply subscriber connectivity
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$routerId}/diagnostics")
            ->assertOk()
            ->assertJsonPath('data.availability_state', 'UNKNOWN')
            ->assertJsonPath('data.subscriber_connectivity_implied', false);

        // Operator assertions, including future dates, are audit evidence only.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/routers/{$routerId}/heartbeat", [
                'source' => 'VPN_HANDSHAKE',
                'observed_at_utc' => now('UTC')->addDay()->toIso8601String(),
            ])
            ->assertOk()
            ->assertJsonPath('data.verification_performed', false)
            ->assertJsonPath('data.availability_state', 'UNKNOWN')
            ->assertJsonPath('data.last_verified_contact_utc', null);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'router.operator_contact_reported',
            'target_id' => (string) $routerId,
        ]);

        // The server's authenticated gateway must match the configured source IP.
        config(['wifi_roam.radius_internal_token' => 'synthetic-contact-test-token']);
        $packet = [
            'nas_id' => 'NAS-OPS-V7',
            'nas_src_ip' => '10.250.3.11',
            'status_type' => 'Accounting-On',
            'event_timestamp_epoch' => now('UTC')->timestamp,
        ];
        $this->postJson('/api/internal/radius/accounting', $packet, [
            'X-Radius-Internal-Token' => 'synthetic-contact-test-token',
        ])->assertOk()->assertJsonPath('accepted', false);
        $this->assertNull(DB::table('routers')->where('id', $routerId)->value('last_radius_contact_utc'));

        $packet['nas_src_ip'] = '10.250.3.10';
        $this->postJson('/api/internal/radius/accounting', $packet, [
            'X-Radius-Internal-Token' => 'synthetic-contact-test-token',
        ])->assertOk()->assertJsonPath('accepted', true);
        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/admin/routers/{$routerId}/diagnostics")
            ->assertOk()
            ->assertJsonPath('data.availability_state', 'ONLINE')
            ->assertJsonPath('data.contact_source', 'RADIUS_ACCT')
            ->assertJsonPath('data.subscriber_connectivity_implied', false);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/routers')
            ->assertOk()
            ->assertJsonPath('data.routers.0.availability_state', 'ONLINE')
            ->assertJsonStructure(['data' => ['routers' => [['last_verified_contact_utc']]]]);

        $this->travel(6)->minutes();
        try {
            // A new manual assertion cannot refresh an expired verified contact.
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/v1/admin/routers/{$routerId}/heartbeat", ['source' => 'RADIUS_ACCT'])
                ->assertOk()
                ->assertJsonPath('data.verification_performed', false)
                ->assertJsonPath('data.availability_state', 'OFFLINE');
            $packet['event_timestamp_epoch'] = now('UTC')->timestamp;
            $this->postJson('/api/internal/radius/accounting', $packet, [
                'X-Radius-Internal-Token' => 'synthetic-contact-test-token',
            ])->assertOk()->assertJsonPath('accepted', true);
            $this->actingAs($admin, 'sanctum')->getJson("/api/v1/admin/routers/{$routerId}/diagnostics")
                ->assertOk()->assertJsonPath('data.availability_state', 'ONLINE');
        } finally {
            $this->travelBack();
        }

        // 10.4: Credential rotation changes encrypted secret, never leaks in response or audit log
        $oldCipher = (string) DB::table('routers')->where('id', $routerId)->value('radius_secret_encrypted');
        DB::table('vpn_tunnels')->where('router_id', $routerId)->update(['handshake_last_seen_utc' => now('UTC')]);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/routers/{$routerId}/credentials/rotate", [
                'vpn_public_key' => 'invalid-peer-key',
            ])->assertStatus(422);
        $this->assertSame($oldCipher, DB::table('routers')->where('id', $routerId)->value('radius_secret_encrypted'));
        $rotateResp = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/routers/{$routerId}/credentials/rotate", [
                'vpn_public_key' => base64_encode(str_repeat('P', 32)),
                'reason_code' => 'QUARTERLY_ROTATION',
            ])
            ->assertOk()
            ->assertJsonPath('data.runtime_verified', false);
        $this->assertArrayNotHasKey('radius_secret', $rotateResp->json('data'));

        $newCipher = (string) DB::table('routers')->where('id', $routerId)->value('radius_secret_encrypted');
        $this->assertNotSame($oldCipher, $newCipher);
        $this->assertNull(DB::table('routers')->where('id', $routerId)->value('last_radius_contact_utc'));
        $this->assertNull(DB::table('vpn_tunnels')->where('router_id', $routerId)->value('handshake_last_seen_utc'));

        $rotateAudit = (string) DB::table('audit_logs')
            ->where('action', 'router.credentials_rotated')
            ->where('target_id', (string) $routerId)
            ->value('metadata_redacted_json');
        $this->assertStringContainsString('[REDACTED]', $rotateAudit);

        // 10.4: Credential revocation scrubs secret, marks REVOKED, blocks connector-script (409), and reports ADMINISTRATIVELY_DISABLED
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/routers/{$routerId}/credentials/revoke", [
                'reason_code' => 'DEVICE_COMPROMISED',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'REVOKED')
            ->assertJsonPath('data.vpn_status', 'REVOKED')
            ->assertJsonPath('data.runtime_verified', false);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$routerId}/connector-script")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ROUTER_REVOKED');

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$routerId}/diagnostics")
            ->assertOk()
            ->assertJsonPath('data.availability_state', 'ADMINISTRATIVELY_DISABLED');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/routers/{$routerId}", ['status' => 'ACTIVE'])
            ->assertStatus(409);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/routers/{$routerId}/heartbeat", ['source' => 'VPN_HANDSHAKE'])
            ->assertOk()
            ->assertJsonPath('data.availability_state', 'ADMINISTRATIVELY_DISABLED');
    }

    public function test_partner_scoped_read_only_network_and_router_views_deny_cross_tenant_and_writes(): void
    {
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $admin = User::query()->create([
            'name' => 'Scope Admin',
            'email' => 'scope-admin@wifi-roam.test',
            'password' => Hash::make('AdminPass!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        $pA = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Partner Alpha',
            'display_name_ar' => 'الشريك ألفا',
            'display_name_en' => 'Alpha',
        ])->assertStatus(201)->json('data.id');

        $pB = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Partner Beta',
            'display_name_ar' => 'الشريك بيتا',
            'display_name_en' => 'Beta',
        ])->assertStatus(201)->json('data.id');

        $nA = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $pA, 'code' => 'ALPHA-01', 'name' => 'Alpha Net',
        ])->assertStatus(201)->json('data.id');

        $nB = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $pB, 'code' => 'BETA-01', 'name' => 'Beta Net',
        ])->assertStatus(201)->json('data.id');

        $rA = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $nA, 'nas_identifier' => 'NAS-ALPHA-01', 'nas_vpn_ip' => '10.250.4.10',
            'routeros_generation' => 'V7', 'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $nB, 'nas_identifier' => 'NAS-BETA-01', 'nas_vpn_ip' => '10.250.4.11',
            'routeros_generation' => 'V6', 'vpn_transport_type' => 'IPSEC_IKEV2',
        ])->assertStatus(201);

        $partnerA = User::query()->create([
            'name' => 'Alpha Owner',
            'email' => 'alpha@wifi-roam.test',
            'password' => Hash::make('AlphaPass!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $partnerA->id, 'role_id' => $partnerRoleId]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $partnerA->id, 'partner_id' => $pA, 'role_id' => $partnerRoleId,
            'status' => 'ACTIVE', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        // Own network & router reads succeed without secret exposure
        $this->actingAs($partnerA, 'sanctum')
            ->getJson("/api/v1/partner/networks/{$nA}")
            ->assertOk()
            ->assertJsonPath('data.network.code', 'ALPHA-01');

        $routersResp = $this->actingAs($partnerA, 'sanctum')
            ->getJson('/api/v1/partner/routers')
            ->assertOk()
            ->assertJsonCount(1, 'data.routers')
            ->assertJsonPath('data.routers.0.nas_identifier', 'NAS-ALPHA-01');
        $this->assertArrayNotHasKey('radius_secret_encrypted', $routersResp->json('data.routers.0'));

        // Cross-partner network ID strictly denied (403) + audited
        $this->actingAs($partnerA, 'sanctum')
            ->getJson("/api/v1/partner/networks/{$nB}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');

        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $partnerA->id,
            'action' => 'access.cross_tenant_denied',
            'target_type' => 'network',
            'target_id' => (string) $nB,
        ]);

        // Partner write operations strictly denied (403)
        $this->actingAs($partnerA, 'sanctum')
            ->patchJson("/api/v1/admin/networks/{$nA}", ['name' => 'Hijacked'])
            ->assertStatus(403);
        $this->actingAs($partnerA, 'sanctum')
            ->patchJson("/api/v1/admin/routers/{$rA}", ['status' => 'SUSPENDED'])
            ->assertStatus(403);
        $this->actingAs($partnerA, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rA}/connector-script")
            ->assertStatus(403);
    }

    public function test_file003_connector_hardening_redacted_preview_reserved_ip_and_complete_v6_v7_stanzas(): void
    {
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $admin = User::query()->create([
            'name' => 'Connector QA Admin',
            'email' => 'connector-qa@wifi-roam.test',
            'password' => Hash::make('AdminPass!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        $partnerId = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Connector QA Partner',
            'display_name_ar' => 'شريك اختبار الموصل',
            'display_name_en' => 'Connector QA Partner',
        ])->assertStatus(201)->json('data.id');

        $networkId = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $partnerId,
            'code' => 'QA-CONN-01',
            'name' => 'Connector QA Network',
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
        ])->assertStatus(201)->json('data.id');

        // 1. Reserved central VPN RADIUS IP (10.250.0.1) must be rejected
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-RESERVED-IP',
            'nas_vpn_ip' => '10.250.0.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(422)->assertJsonPath('error.code', 'RESERVED_VPN_IP');

        foreach (['192.168.0.50', '10.251.1.10', '10.250.0.0', '10.250.255.255'] as $invalidIp) {
            $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
                'network_id' => $networkId,
                'nas_identifier' => 'NAS-OUTSIDE-POOL',
                'nas_vpn_ip' => $invalidIp,
                'routeros_generation' => 'V7',
                'vpn_transport_type' => 'WIREGUARD',
            ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_NAS_VPN_ADDRESS');
            $this->assertDatabaseMissing('routers', ['nas_identifier' => 'NAS-OUTSIDE-POOL']);
        }

        // 2. RouterOS CLI injection characters in nas_identifier must be rejected
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-BAD";/system reboot',
            'nas_vpn_ip' => '10.250.9.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(422);

        // 3. Provision valid V7 and V6 routers
        $rV7 = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-QA-V7',
            'nas_vpn_ip' => '10.250.9.11',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(201)->json('data.id');

        $rV6 = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-QA-V6',
            'nas_vpn_ip' => '10.250.9.12',
            'routeros_generation' => 'V6',
            'vpn_transport_type' => 'IPSEC_IKEV2',
        ])->assertStatus(201)->json('data.id');

        // A VPN allocation conflict discovered after the router insert rolls
        // back the whole provisioning unit instead of leaving an orphan NAS.
        DB::table('vpn_tunnels')->where('router_id', $rV6)->update(['tunnel_subnet_ip' => '10.250.9.13']);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $networkId,
            'nas_identifier' => 'NAS-QA-ROLLBACK',
            'nas_vpn_ip' => '10.250.9.13',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(422)->assertJsonPath('error.code', 'ROUTER_ADDRESS_CONFLICT');
        $this->assertDatabaseMissing('routers', ['nas_identifier' => 'NAS-QA-ROLLBACK']);
        DB::table('vpn_tunnels')->where('router_id', $rV6)->update(['tunnel_subnet_ip' => '10.250.9.12']);

        // 4. Ordinary preview redacts secret, reports missing_inputs, and includes firewall & per-NAS stanza
        $previewV7 = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rV7}/connector-script")
            ->assertOk()
            ->assertJsonPath('data.secret_included', false)
            ->assertJsonPath('data.configuration_ready', false)
            ->assertJsonPath('data.requires_operator_review', true)
            ->json('data');

        $this->assertContains('hotspot_profile_name', $previewV7['missing_inputs']);
        $this->assertContains('vpn_endpoint_host', $previewV7['missing_inputs']);
        $this->assertContains('vpn_server_public_key', $previewV7['missing_inputs']);
        $this->assertStringContainsString('<REDACTED_DELIVER_VIA_PROTECTED_CHANNEL>', $previewV7['onboarding_script']);
        $this->assertStringContainsString('/ip firewall filter add chain=input protocol=udp dst-port=3799 src-address=10.250.0.1', $previewV7['onboarding_script']);
        $this->assertStringContainsString('dst-address=10.250.9.11/32 action=drop place-before=0', $previewV7['onboarding_script']);
        $this->assertStringContainsString('in-interface=wg-wifi-roam dst-address=10.250.9.11/32 action=accept place-before=0', $previewV7['onboarding_script']);
        $this->assertStringContainsString('ipaddr = 10.250.9.11/32', $previewV7['freeradius_client_stanza']);
        $this->assertStringContainsString('require_message_authenticator = yes', $previewV7['freeradius_client_stanza']);

        // URL parameters must not trigger secret delivery or accept PSK material.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rV7}/connector-script?include_secret=1")
            ->assertStatus(422)->assertJsonPath('error.code', 'USE_PROTECTED_POST');
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rV6}/connector-script?ipsec_identity_ref=SYNTHETIC_IKE_REF")
            ->assertStatus(422)->assertJsonPath('error.code', 'USE_PROTECTED_POST');

        // 5. Protected delivery with verified inputs marks configuration_ready=true and delivers secret + audit record
        $readyV7 = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/routers/{$rV7}/connector-script", [
                'include_secret' => true,
                'hotspot_profile_name' => 'hsprof-unified',
                'vpn_endpoint_host' => 'vpn.wifi-roam.test',
                'vpn_server_public_key' => base64_encode(str_repeat('S', 32)),
            ])
            ->assertOk()
            ->assertJsonPath('data.secret_included', true)
            ->assertJsonPath('data.configuration_ready', true)
            ->json('data');

        $this->assertSame([], $readyV7['missing_inputs']);
        $this->assertStringNotContainsString('<REDACTED_DELIVER_VIA_PROTECTED_CHANNEL>', $readyV7['onboarding_script']);
        $this->assertStringContainsString('endpoint-address=vpn.wifi-roam.test', $readyV7['onboarding_script']);
        $this->assertStringContainsString('public-key="'.base64_encode(str_repeat('S', 32)).'"', $readyV7['onboarding_script']);
        $this->assertStringContainsString('/ip hotspot profile set [find name="hsprof-unified"]', $readyV7['onboarding_script']);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'router.connector_script_delivered',
            'target_type' => 'router',
            'target_id' => (string) $rV7,
            'reason_code' => 'PROTECTED_SECRET_DELIVERY',
        ]);

        // 6. V6 generates full IPsec/IKEv2 stack + 5-command rollback + per-NAS stanza with require_message_authenticator=no
        $readyV6 = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/routers/{$rV6}/connector-script", [
                'hotspot_profile_name' => 'hsprof-v6',
                'vpn_endpoint_host' => 'vpn.wifi-roam.test',
                'ipsec_identity_ref' => 'SYNTHETIC_IKE_REF',
            ])
            ->assertOk()
            ->assertJsonPath('data.configuration_ready', true)
            ->json('data');

        $this->assertStringContainsString('/ip ipsec proposal add', $readyV6['onboarding_script']);
        $this->assertStringContainsString('/ip ipsec peer add', $readyV6['onboarding_script']);
        $this->assertStringContainsString('/ip ipsec identity add', $readyV6['onboarding_script']);
        $this->assertStringContainsString('/ip ipsec policy remove [find comment="wifi-roam-managed"]', $readyV6['rollback_script']);
        $this->assertStringContainsString('/ip ipsec identity remove [find comment="wifi-roam-managed"]', $readyV6['rollback_script']);
        $this->assertStringContainsString('/ip ipsec peer remove [find comment="wifi-roam-managed"]', $readyV6['rollback_script']);
        $this->assertStringContainsString('/ip ipsec proposal remove [find comment="wifi-roam-managed"]', $readyV6['rollback_script']);
        $this->assertStringContainsString('require_message_authenticator = no', $readyV6['freeradius_client_stanza']);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rV7}/connector-script?vpn_endpoint_host=".urlencode('vpn.wifi-roam.test endpoint-port=1'))
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CONNECTOR_INPUT');
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rV7}/connector-script?vpn_server_public_key=invalid")
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CONNECTOR_INPUT');

        // 7. CLI injection in hotspot_profile_name rejected with 422 INVALID_CONNECTOR_INPUT
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/routers/{$rV7}/connector-script?hotspot_profile_name=".urlencode('bad";/system reboot'))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_CONNECTOR_INPUT');

        // A RADIUS observation requires a consistent, eligible tunnel and never proves VPN connectivity.
        $availability = app(DeviceAvailabilityService::class);
        $availability->recordRadiusContact('NAS-QA-V7', '10.250.9.11', 'RADIUS_AUTH');
        $this->assertSame('ONLINE', $availability->diagnostics($rV7)['availability_state']);
        $this->assertFalse($availability->diagnostics($rV7)['subscriber_connectivity_implied']);
        DB::table('vpn_tunnels')->where('router_id', $rV7)->update(['tunnel_subnet_ip' => '10.250.9.99']);
        DB::table('routers')->where('id', $rV7)->update(['last_radius_contact_utc' => null, 'last_radius_contact_source' => 'NONE']);
        $availability->recordRadiusContact('NAS-QA-V7', '10.250.9.11', 'RADIUS_AUTH');
        $this->assertNull(DB::table('routers')->where('id', $rV7)->value('last_radius_contact_utc'));
        $this->assertSame('UNKNOWN', $availability->diagnostics($rV7)['availability_state']);
        DB::table('vpn_tunnels')->where('router_id', $rV7)->update(['tunnel_subnet_ip' => '10.250.9.11']);

        // Desired staging must not modify any live path; rotation and revocation affect the next generation.
        $root = sys_get_temp_dir().'/wifi-roam-desired-'.bin2hex(random_bytes(8));
        $desired = $root.'/desired/clients.d';
        $backups = $root.'/desired/backups';
        $live = $root.'/live/clients.d';
        File::makeDirectory($live, 0700, true);
        config(['wifi_roam.radius.clients_d_dir' => $live, 'wifi_roam.radius.clients_backup_dir' => $root.'/live/backups']);
        $sync = app(FreeRadiusClientSyncService::class);
        $liveFile = $live.'/'.FreeRadiusClientSyncService::MANAGED_FILENAME;
        file_put_contents($liveFile, 'previous live generation');
        try {
            try {
                $sync->stageFromDatabase($live, $backups);
                $this->fail('Expected rejection of overlapping live staging path');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('isolated', $e->getMessage());
            }

            $first = $sync->stageFromDatabase($desired, $backups);
            $this->assertSame(2, $first['synced_clients']);
            $this->assertTrue($first['changed']);
            $this->assertFalse($first['runtime_verified']);
            $this->assertFalse($first['binary_validated']);
            $this->assertSame('previous live generation', file_get_contents($liveFile));
            $this->assertSame(0600, fileperms($first['target_file']) & 0777);
            $before = DB::table('audit_logs')->where('action', 'radius.freeradius_desired_staged')->count();
            $this->assertFalse($sync->stageFromDatabase($desired, $backups)['changed']);
            $this->assertSame($before, DB::table('audit_logs')->where('action', 'radius.freeradius_desired_staged')->count());

            DB::table('vpn_tunnels')->where('router_id', $rV6)->update(['status' => 'REVOKED']);
            $newSecret = 'SyntheticRadiusCredentialForRotation123';
            DB::table('routers')->where('id', $rV7)->update(['radius_secret_encrypted' => Crypt::encryptString($newSecret)]);
            $next = $sync->stageFromDatabase($desired, $backups);
            $this->assertSame(1, $next['synced_clients']);
            $this->assertSame(1, $next['excluded_inactive_or_revoked']);
            $this->assertTrue($next['changed']);
            $content = file_get_contents($next['target_file']);
            $this->assertStringContainsString($newSecret, $content);
            $this->assertStringNotContainsString('10.250.9.12/32', $content);

            DB::table('routers')->where('id', $rV7)->update(['radius_secret_encrypted' => 'not-an-encrypted-credential']);
            try {
                $sync->stageFromDatabase($desired, $backups);
                $this->fail('Expected rejection of damaged admitted secret');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('Failed to decrypt', $e->getMessage());
            }
            $this->assertSame($content, file_get_contents($next['target_file']));
            $this->assertSame('previous live generation', file_get_contents($liveFile));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_unified_admission_policy_blocks_suspended_provisioning_and_incompatible_freeradius_rows(): void
    {
        $adminRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        $admin = User::query()->create([
            'name' => 'Admission Admin',
            'email' => 'admission-admin@wifi-roam.test',
            'password' => Hash::make('AdminPass123!'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $adminRoleId]);

        $partnerId = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/partners', [
            'legal_name' => 'Admission Partner',
            'display_name_ar' => 'شريك القبول',
            'display_name_en' => 'Admission Partner',
        ])->assertStatus(201)->json('data.id');

        $activeNetworkId = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $partnerId,
            'code' => 'NET-ADM-ACT',
            'name' => 'Active Net',
        ])->assertStatus(201)->json('data.id');

        $suspendedNetworkId = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/networks', [
            'partner_id' => $partnerId,
            'code' => 'NET-ADM-SUSP',
            'name' => 'Suspended Net',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/networks/{$suspendedNetworkId}", [
            'status' => 'SUSPENDED',
        ])->assertOk();

        // Provisioning under a suspended network must fail closed.
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $suspendedNetworkId,
            'nas_identifier' => 'NAS-SUSP-NET',
            'nas_vpn_ip' => '10.250.14.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(422)->assertJsonPath('error.code', 'NETWORK_OR_PARTNER_SUSPENDED');

        $routerId = (int) $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/routers', [
            'network_id' => $activeNetworkId,
            'nas_identifier' => 'NAS-ADM-V7',
            'nas_vpn_ip' => '10.250.14.11',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
        ])->assertStatus(201)
            ->assertJsonPath('data.runtime_verified', false)
            ->assertJsonPath('data.hardware_qualification_required', true)
            ->json('data.id');

        // Reassigning an active router to a suspended network must fail closed.
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/routers/{$routerId}", [
            'network_id' => $suspendedNetworkId,
        ])->assertStatus(422)->assertJsonPath('error.code', 'NETWORK_OR_PARTNER_SUSPENDED');

        // Simulate incompatible transport drift directly in DB: FreeRADIUS staging must exclude it.
        DB::table('routers')->where('id', $routerId)->update(['vpn_transport_type' => 'IPSEC_IKEV2']);
        $root = sys_get_temp_dir().'/wifi-roam-adm-'.bin2hex(random_bytes(8));
        try {
            $sync = app(FreeRadiusClientSyncService::class);
            $staged = $sync->stageFromDatabase($root.'/desired/clients.d', $root.'/desired/backups');
            $this->assertSame(0, $staged['synced_clients']);
            $this->assertSame(1, $staged['excluded_inactive_or_revoked']);
            $this->assertSame('DENIED', app(DeviceAvailabilityService::class)->diagnostics($routerId)['admission_state']);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
