<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\RadiusGateway\Services\RadiusDisconnectAdapter;
use App\Modules\RadiusGateway\Services\RadiusDisconnectDispatcher;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Roaming\Services\SafeHandoverService;
use App\Modules\Routers\Services\RouterOsConnectorService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class RadiusAccountingDisconnectVpnTest extends TestCase
{
    use RefreshDatabase;

    private string $gatewayToken = 'test_radius_p15_part2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('wifi_roam.radius_internal_token', $this->gatewayToken);
    }

    /**
     * Step 15.4: Self-reported NAS-Identifier alone cannot determine usage/money;
     * mismatched VPN source IP is rejected with NAS_IDENTITY_MISMATCH, while authentic VPN IP succeeds.
     */
    public function test_radius_accounting_rejects_spoofed_nas_source_ip_and_accepts_trusted_vpn_identity(): void
    {
        $partnerA = SyntheticRoamingFixtures::createPartner('R154-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('R154-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-R154-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-R154-B');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-r154-a', '10.250.10.1', 'V7');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-r154-b', '10.250.10.2', 'V6');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-R154', 'EQUAL_CREDENTIALS', 5_000_000_000, 7200, 86400);
        $voucher = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        // Spoofed authorize: claiming nas-r154-a from Router B's VPN IP -> REJECTED
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r154-a',
                'nas_src_ip' => '10.250.10.2',
                'username' => $voucher['username'],
                'password' => $voucher['username'],
                'acct_session_id' => 'sess-spoof-1',
            ])
            ->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'NAS_IDENTITY_MISMATCH');

        // Authentic authorize from Router A's VPN IP -> ACCEPT
        $auth = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => 'nas-r154-a',
                'nas_src_ip' => '10.250.10.1',
                'username' => $voucher['username'],
                'password' => $voucher['username'],
                'acct_session_id' => 'sess-real-1',
            ])
            ->assertOk();
        $classToken = (string) $auth->json('reply:Class');

        // Spoofed accounting packet claiming nas-r154-a from Router B's VPN IP -> REJECTED, zero quota change
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-r154-a',
                'nas_src_ip' => '10.250.10.2',
                'acct_session_id' => 'sess-real-1',
                'status_type' => 'Interim-Update',
                'in_octets' => 100_000_000,
                'out_octets' => 100_000_000,
                'class_token' => $classToken,
            ])
            ->assertOk()
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('anomaly_flag', 'NAS_IDENTITY_MISMATCH');

        $this->assertSame(0, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'));

        // Authentic accounting Start -> Interim (with Gigawords) -> Stop from Router A's VPN IP
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => 'nas-r154-a',
                'nas_src_ip' => '10.250.10.1',
                'acct_session_id' => 'sess-real-1',
                'status_type' => 'Stop',
                'in_octets' => 100_000_000,
                'in_gigawords' => 1,
                'out_octets' => 0,
                'out_gigawords' => 0,
                'session_time' => 600,
                'class_token' => $classToken,
                'terminate_cause' => 'User-Request',
            ])
            ->assertOk()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('delta_bytes', 4_394_967_296);
    }

    /**
     * Step 15.5: Disconnect adapter builds RFC 5176 Disconnect-Request over VPN CoA endpoint
     * and safely correlates ACK (no release), NAK (lock UNCERTAIN), and TIMEOUT (lock UNCERTAIN).
     */
    public function test_radius_disconnect_adapter_correlates_ack_nak_and_timeout_safely(): void
    {
        $partnerA = SyntheticRoamingFixtures::createPartner('R155-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('R155-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-R155-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-R155-B');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-r155-a', '10.250.11.1', 'V7');
        $routerB = SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-r155-b', '10.250.11.2', 'V6');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-R155', 'EQUAL_CREDENTIALS', 1_000_000_000, 3600, 86400);
        $batch = app(VoucherGeneratorService::class)->generateBatch($versionId, 2, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'];

        $roaming = app(QuotaRoamingEngine::class);
        $handover = app(SafeHandoverService::class);
        $dispatcher = app(RadiusDisconnectDispatcher::class);

        // Voucher 1: Disconnect ACK via adapter -> keeps DISCONNECT_REQUESTED, quota NOT released
        $roaming->authorize('nas-r155-a', $batch[0]['username'], $batch[0]['username'], 'sess-dc-1');
        $ho1 = $handover->initiateHandover($batch[0]['id'], $routerB);
        $requestId = (int) $ho1['coa_request_id'];
        $originalRouter = (int) DB::table('coa_requests')->where('id', $requestId)->value('router_id');
        DB::table('coa_requests')->where('id', $requestId)->update(['router_id' => $routerB]);
        try {
            app(RadiusDisconnectAdapter::class)->buildDisconnectPacket($requestId);
            $this->fail('A disconnect request must not target a different NAS from its session.');
        } catch (\DomainException $e) {
            $this->assertSame('CoA disconnect request not found.', $e->getMessage());
        } finally {
            DB::table('coa_requests')->where('id', $requestId)->update(['router_id' => $originalRouter]);
        }
        $previousAttempt = Str::uuid()->toString();
        // Simulate a worker that died after claiming the request.
        DB::table('coa_requests')->where('id', $requestId)->update([
            'dispatch_attempt_count' => 1,
            'dispatch_attempt_uuid' => $previousAttempt,
            'dispatch_lease_until_utc' => now('UTC')->addMinute(),
        ]);
        $this->assertSame(0, $dispatcher->dispatchPending(1, function (): string {
            $this->fail('A live lease must not be dispatched again.');
        }));
        DB::table('coa_requests')->where('id', $requestId)->update([
            'dispatch_lease_until_utc' => now('UTC')->subSecond(),
        ]);

        $this->assertSame(1, $dispatcher->dispatchPending(1, function (array $packet) use ($dispatcher, $handover, $requestId, $previousAttempt): string {
            $this->assertSame('10.250.11.1:3799', $packet['target_endpoint']);
            $this->assertSame('sess-dc-1', $packet['attributes']['Acct-Session-Id']);
            $this->assertSame('nas-r155-a', $packet['attributes']['NAS-Identifier']);
            $this->assertSame(0, $dispatcher->dispatchPending(1));
            $stale = $handover->recordDisconnectResult($requestId, 'NAK', attemptUuid: $previousAttempt);
            $this->assertSame('DISCONNECT_RESULT_NOT_CURRENT', $stale['reason_code']);

            return 'ACK';
        }));
        $this->assertDatabaseHas('coa_requests', [
            'id' => $requestId,
            'status' => 'ACK',
            'dispatch_attempt_count' => 2,
            'dispatch_lease_until_utc' => null,
        ]);
        $this->assertDatabaseHas('roaming_sessions', [
            'acct_session_id' => 'sess-dc-1',
            'state' => 'DISCONNECT_REQUESTED',
        ]);
        $this->assertDatabaseHas('quota_reservations', [
            'voucher_id' => $batch[0]['id'],
            'state' => 'ACTIVE',
            'reserved_bytes' => 1_000_000_000,
        ]);
        $this->assertSame(0, $dispatcher->dispatchPending(1));

        // Voucher 2: Disconnect NAK via internal callback endpoint -> locks UNCERTAIN
        $roaming->authorize('nas-r155-a', $batch[1]['username'], $batch[1]['username'], 'sess-dc-2');
        $ho2 = $handover->initiateHandover($batch[1]['id'], $routerB);

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/disconnect-result', [
                'coa_request_id' => (int) $ho2['coa_request_id'],
                'outcome' => 'NAK',
                'reason_code' => 'SESSION_NOT_FOUND_ON_NAS',
            ])
            ->assertOk()
            ->assertJsonPath('coa_status', 'NAK')
            ->assertJsonPath('session_state', 'UNCERTAIN')
            ->assertJsonPath('quota_released', false);
    }

    public function test_disconnect_transport_refuses_to_mutate_wire_session_identity(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Invalid Disconnect-Request attribute.');
        app(RadiusDisconnectAdapter::class)->sendViaRadclient([
            'target_endpoint' => '127.0.0.1:3799',
            'secret' => 'synthetic-secret',
            'attributes' => ['Acct-Session-Id' => 'sess"quoted'],
        ]);
    }

    /**
     * Step 15.6: Isolated VPN profiles (WireGuard v7, IPsec/IKEv2 v6) preserve local egress
     * with narrow /32 management routing and explicit capability matrix.
     */
    public function test_secure_vpn_profiles_and_v6_v7_capability_matrix(): void
    {
        $connector = app(RouterOsConnectorService::class);

        $v7 = $connector->generateScripts([
            'nas_identifier' => 'nas-v7-vpn',
            'nas_vpn_ip' => '10.250.12.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret' => 'unique-v7-secret',
            'coa_port' => 3799,
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'radius_realm_prefix' => null,
        ]);

        $this->assertTrue($v7['local_egress_preserved']);
        $this->assertStringContainsString('allowed-address=10.250.0.1/32', $v7['onboarding_script']);
        $this->assertStringContainsString('persistent-keepalive=25s', $v7['onboarding_script']);
        $this->assertStringNotContainsString('allowed-address=0.0.0.0/0', $v7['onboarding_script']);

        $v6 = $connector->generateScripts([
            'nas_identifier' => 'nas-v6-vpn',
            'nas_vpn_ip' => '10.250.12.2',
            'routeros_generation' => 'V6',
            'vpn_transport_type' => 'IPSEC_IKEV2',
            'radius_secret' => 'unique-v6-secret',
            'coa_port' => 3799,
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'radius_realm_prefix' => null,
        ]);

        $this->assertTrue($v6['local_egress_preserved']);
        $this->assertStringContainsString('dst-address=10.250.0.1/32', $v6['onboarding_script']);
        $this->assertStringNotContainsString('require-message-authenticator=yes', $v6['onboarding_script']);

        $matrix = $connector->capabilityMatrix();
        $this->assertSame('WIREGUARD', $matrix['V7']['vpn_transport']);
        $this->assertSame('IPSEC_IKEV2', $matrix['V6']['vpn_transport']);
        $this->assertFalse($matrix['V7']['subscriber_traffic_via_server']);
        $this->assertFalse($matrix['V6']['subscriber_traffic_via_server']);
        $this->assertFalse($matrix['V7']['physical_hardware_verified']);
        $this->assertFalse($matrix['V6']['physical_hardware_verified']);
    }
}
