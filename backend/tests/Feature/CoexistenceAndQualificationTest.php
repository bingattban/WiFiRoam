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

    public function test_idempotent_reapply_conflict_guards_and_exact_inverse_rollback(): void
    {
        $connector = new RouterOsConnectorService;
        $wgPubKey = base64_encode(str_repeat('K', 32));

        $withoutPrior = $connector->generateScripts([
            'nas_identifier' => 'NAS-IDEMP-V7',
            'nas_vpn_ip' => '10.250.22.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret' => 'SuperSecretTestKey123',
            'coa_port' => 3799,
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'radius_realm_prefix' => null,
            'hotspot_profile_name' => 'hsprof-local',
            'vpn_endpoint_host' => 'vpn.wifi-roam.test',
            'vpn_server_public_key' => $wgPubKey,
        ]);

        $this->assertTrue($withoutPrior['idempotent_reapply_supported']);
        $this->assertSame('wifi-roam-managed', $withoutPrior['managed_marker']);
        $this->assertFalse($withoutPrior['exact_inverse_ready']);
        $this->assertFalse($withoutPrior['runtime_applied']);
        $this->assertSame(['prior_radius_incoming', 'prior_hotspot_profile'], $withoutPrior['missing_inverse_inputs']);
        $this->assertStringContainsString('WIFIROAM_CONFLICT: unmanaged wg-wifi-roam exists', $withoutPrior['onboarding_script']);
        $this->assertStringContainsString('/ip firewall filter remove [find comment="wifi-roam-managed"]', $withoutPrior['onboarding_script']);
        $this->assertStringContainsString('protocol=udp dst-port=3799 in-interface=!wg-wifi-roam action=drop place-before=0', $withoutPrior['onboarding_script']);
        $this->assertStringContainsString('FAIL-CLOSED INVERSE NOTICE', $withoutPrior['rollback_script']);

        $withPrior = $connector->generateScripts([
            'nas_identifier' => 'NAS-IDEMP-V7',
            'nas_vpn_ip' => '10.250.22.10',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret' => 'DifferentSecretValue456',
            'coa_port' => 3799,
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'radius_realm_prefix' => null,
            'hotspot_profile_name' => 'hsprof-local',
            'vpn_endpoint_host' => 'vpn.wifi-roam.test',
            'vpn_server_public_key' => $wgPubKey,
            'prior_radius_incoming' => ['accept' => false, 'port' => 3799],
            'prior_hotspot_profile' => ['use_radius' => false, 'radius_accounting' => false, 'radius_interim_update' => '00:00:00'],
        ]);

        $this->assertTrue($withPrior['exact_inverse_ready']);
        $this->assertSame([], $withPrior['missing_inverse_inputs']);
        $this->assertStringContainsString('/radius incoming set accept=no port=3799', $withPrior['rollback_script']);
        $this->assertStringContainsString('/ip hotspot profile set [find name="hsprof-local"] use-radius=no radius-accounting=no radius-interim-update=00:00:00', $withPrior['rollback_script']);
    }

    public function test_routeros_connector_rejects_whitespace_and_control_chars_in_cli_tokens(): void
    {
        $connector = new RouterOsConnectorService;
        $wgPubKey = base64_encode(str_repeat('K', 32));
        $base = [
            'nas_identifier' => 'nas-safe-01',
            'nas_vpn_ip' => '10.250.22.15',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret' => 'SafeSecretToken987',
            'coa_port' => 3799,
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'radius_realm_prefix' => 'roam',
            'hotspot_profile_name' => 'Guest Hotspot',
            'vpn_endpoint_host' => 'vpn.wifi-roam.test',
            'vpn_server_public_key' => $wgPubKey,
        ];

        $valid = $connector->generateScripts($base);
        $this->assertStringContainsString('[find name="Guest Hotspot"]', $valid['onboarding_script']);

        foreach ([
            'nas_identifier' => 'nas-bad comment=pwn',
            'radius_secret' => "sec\tret",
            'radius_realm_prefix' => 'roam domain=evil',
            'hotspot_profile_name' => "hsprof\x00evil",
        ] as $field => $badValue) {
            try {
                $connector->generateScripts(array_merge($base, [$field => $badValue]));
                $this->fail("Expected InvalidArgumentException for unsafe {$field}.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
    }
}
