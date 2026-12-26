<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Routers\Services\RouterOsConnectorService;
use InvalidArgumentException;
use Tests\TestCase;

final class CoexistenceAndQualificationTest extends TestCase
{
    /**
     * Step 15.7: Preserve local-voucher coexistence across Hotspot Users, User Manager,
     * and local FreeRADIUS; reject namespace collisions when realm prefix is missing.
     */
    public function test_coexistence_modes_guard_namespace_collision_and_preserve_local_vouchers(): void
    {
        $connector = app(RouterOsConnectorService::class);

        // 1. LOCAL_HOTSPOT_USERS works without realm prefix and preserves local egress/vouchers
        $localHotspot = $connector->generateScripts([
            'nas_identifier' => 'nas-coex-1',
            'nas_vpn_ip' => '10.250.20.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret' => 'sec-coex-1',
            'coa_port' => 3799,
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'radius_realm_prefix' => null,
        ]);
        $this->assertTrue($localHotspot['local_vouchers_preserved_during_outage']);
        $this->assertTrue($localHotspot['new_unified_fails_closed_during_outage']);
        $this->assertStringContainsString('/ip hotspot user', $localHotspot['onboarding_script']);
        $this->assertStringContainsString('no customer registration required', $localHotspot['hotspot_login_snippet']);

        // 2. LOCAL_USER_MANAGER without realm prefix MUST be rejected (namespace collision guard)
        try {
            $connector->generateScripts([
                'nas_identifier' => 'nas-coex-2',
                'nas_vpn_ip' => '10.250.20.2',
                'routeros_generation' => 'V6',
                'vpn_transport_type' => 'IPSEC_IKEV2',
                'radius_secret' => 'sec-coex-2',
                'coa_port' => 3799,
                'coexistence_mode' => 'LOCAL_USER_MANAGER',
                'radius_realm_prefix' => null,
            ]);
            $this->fail('Expected InvalidArgumentException when LOCAL_USER_MANAGER omits radius_realm_prefix.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('radius_realm_prefix', $e->getMessage());
        }

        // 3. LOCAL_FREERADIUS with explicit realm prefix generates domain-isolated RADIUS entry & login snippet
        $localRadius = $connector->generateScripts([
            'nas_identifier' => 'nas-coex-3',
            'nas_vpn_ip' => '10.250.20.3',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret' => 'sec-coex-3',
            'coa_port' => 3799,
            'coexistence_mode' => 'LOCAL_FREERADIUS',
            'radius_realm_prefix' => 'roam',
        ]);
        $this->assertStringContainsString('domain="roam"', $localRadius['onboarding_script']);
        $this->assertStringContainsString('name="domain" value="roam"', $localRadius['hotspot_login_snippet']);
    }

    public function test_connector_does_not_render_wrong_transport_for_unimplemented_adapter(): void
    {
        $connector = app(RouterOsConnectorService::class);
        foreach ([['V6', 'L2TP_IPSEC'], ['V7', 'IPSEC_IKEV2'], ['V7', 'L2TP_IPSEC']] as [$generation, $transport]) {
            try {
                $connector->generateScripts([
                    'nas_identifier' => 'nas-unsupported',
                    'nas_vpn_ip' => '10.250.20.8',
                    'routeros_generation' => $generation,
                    'vpn_transport_type' => $transport,
                    'radius_secret' => 'sec-unsupported',
                    'coa_port' => 3799,
                    'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
                ]);
                $this->fail('Expected unsupported generation/transport pair to be rejected.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('No supported connector template', $e->getMessage());
            }
        }
    }
}
