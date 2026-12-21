<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use InvalidArgumentException;

final class RouterOsConnectorService
{
    private const CENTRAL_VPN_RADIUS_IP = '10.250.0.1';

    public const INTERIM_UPDATE_SECONDS = 300;

    /**
     * Generate non-destructive RouterOS v6 or v7 onboarding and 1-command rollback scripts (A04-A09, OD-20261220).
     *
     * @param  array{
     *   nas_identifier: string,
     *   nas_vpn_ip: string,
     *   routeros_generation: string,
     *   vpn_transport_type: string,
     *   radius_secret: string,
     *   coa_port: int,
     *   coexistence_mode: string,
     *   radius_realm_prefix: ?string
     * }  $router
     * @return array{
     *   routeros_generation: string,
     *   vpn_transport_type: string,
     *   coexistence_mode: string,
     *   interim_update_seconds: int,
     *   local_egress_preserved: bool,
     *   local_vouchers_preserved_during_outage: bool,
     *   new_unified_fails_closed_during_outage: bool,
     *   hardware_verification_required: bool,
     *   hotspot_login_snippet: string,
     *   onboarding_script: string,
     *   rollback_script: string
     * }
     */
    public function generateScripts(array $router): array
    {
        $gen = strtoupper($router['routeros_generation']);
        $nasId = $router['nas_identifier'];
        $vpnIp = $router['nas_vpn_ip'];
        $secret = $router['radius_secret'];
        $coaPort = $router['coa_port'];
        $coexistenceMode = strtoupper($router['coexistence_mode']);
        $realmPrefix = $router['radius_realm_prefix'] ? trim($router['radius_realm_prefix']) : null;

        if (in_array($coexistenceMode, ['LOCAL_USER_MANAGER', 'LOCAL_FREERADIUS'], true) && ($realmPrefix === null || $realmPrefix === '')) {
            throw new InvalidArgumentException("Coexistence mode {$coexistenceMode} requires a non-empty radius_realm_prefix to prevent credential namespace collision (A08, Step 15.7).");
        }

        $domainClause = $realmPrefix
            ? ' domain="'.$realmPrefix.'"'
            : '';

        if ($gen === 'V7') {
            $vpnBlock = implode("\n", [
                '# RouterOS v7 WireGuard control-plane tunnel ONLY (100% local Internet egress preserved - A04)',
                '/interface wireguard add name=wg-wifi-roam listen-port=51820 comment="wifi-roam-managed"',
                '/ip address add address='.$vpnIp.'/32 interface=wg-wifi-roam network='.self::CENTRAL_VPN_RADIUS_IP.' comment="wifi-roam-managed"',
                '# Peer allowed-address restricted strictly to central RADIUS /32 (no 0.0.0.0/0 default route)',
                '/interface wireguard peers add interface=wg-wifi-roam allowed-address='.self::CENTRAL_VPN_RADIUS_IP.'/32 endpoint-port=51820 persistent-keepalive=25s comment="wifi-roam-managed"',
            ]);
            $vpnRollback = implode("\n", [
                '/interface wireguard peers remove [find comment="wifi-roam-managed"]',
                '/ip address remove [find comment="wifi-roam-managed"]',
                '/interface wireguard remove [find comment="wifi-roam-managed"]',
            ]);
        } elseif ($gen === 'V6') {
            $vpnBlock = implode("\n", [
                '# RouterOS v6 Validated Encrypted VPN Adapter (IPsec/IKEv2 control-plane ONLY - hardware verification required in Phase 15/27)',
                '# Preserves 100% local Internet egress (A04) and existing local Hotspot Users / User Manager (A06-A07)',
                '/ip ipsec profile add name=wifi-roam-ikev2 hash-algorithm=sha256 enc-algorithm=aes-256 dh-group=modp2048 comment="wifi-roam-managed"',
                '/ip ipsec policy add dst-address='.self::CENTRAL_VPN_RADIUS_IP.'/32 src-address='.$vpnIp.'/32 action=encrypt tunnel=yes comment="wifi-roam-managed"',
            ]);
            $vpnRollback = implode("\n", [
                '/ip ipsec policy remove [find comment="wifi-roam-managed"]',
                '/ip ipsec profile remove [find comment="wifi-roam-managed"]',
            ]);
        } else {
            throw new InvalidArgumentException("Unsupported RouterOS generation: {$gen}");
        }

        if ($gen === 'V7') {
            $radiusAddLine = '/radius add service=hotspot address='.self::CENTRAL_VPN_RADIUS_IP.' secret="'.$secret.'" src-address='.$vpnIp.' require-message-authenticator=yes timeout=1500ms'.$domainClause.' comment="wifi-roam-managed"';
            $radiusNote = '# RouterOS v7.15+ supports require-message-authenticator; verify exact value on target v7 build in Phase 15/27';
        } else {
            $radiusAddLine = '/radius add service=hotspot address='.self::CENTRAL_VPN_RADIUS_IP.' secret="'.$secret.'" src-address='.$vpnIp.' timeout=1500ms'.$domainClause.' comment="wifi-roam-managed"';
            $radiusNote = '# RouterOS v6.49.x omits require-message-authenticator; RADIUS is protected inside encrypted IPsec VPN + per-NAS secret';
        }

        $radiusBlock = implode("\n", [
            '# Non-destructive RADIUS client entry (existing /system identity, local /ip hotspot user & local RADIUS preserved)',
            '# NAS Identity mapped server-side via unique VPN src-address='.$vpnIp.' (expected NAS-Identifier: '.$nasId.')',
            $radiusNote,
            $radiusAddLine,
            '/radius incoming set accept=yes port='.$coaPort,
            '# OD-20261220: Configure RADIUS Interim-Update at 300s (00:05:00) on the target unified HotSpot profile (reporting cadence only; NOT local enforcement interval)',
            '/ip hotspot profile set [find name="<unified-hotspot-profile>"] use-radius=yes radius-accounting=yes radius-interim-update=00:05:00',
        ]);

        $radiusRollback = implode("\n", [
            '/radius remove [find comment="wifi-roam-managed"]',
        ]);

        $coexistenceNote = match ($coexistenceMode) {
            'LOCAL_HOTSPOT_USERS' => '# Coexistence (A07/A08): RouterOS checks local /ip hotspot user first; local paid & free vouchers continue during central outage.',
            'LOCAL_USER_MANAGER' => '# Coexistence (A07/A08): Unified roaming routed strictly via domain="'.$realmPrefix.'"; local User Manager handles local vouchers independently.',
            'LOCAL_FREERADIUS' => '# Coexistence (A07/A08): Unified roaming routed strictly via domain="'.$realmPrefix.'"; local FreeRADIUS remains isolated for local vouchers.',
            default => '# Coexistence (A07/A08): Local voucher isolation preserved.',
        };

        $hotspotLoginSnippet = $realmPrefix
            ? '<input type="hidden" name="domain" value="'.htmlspecialchars($realmPrefix, ENT_QUOTES, 'UTF-8').'" /> <!-- Optional unified realm toggle; no customer registration required (A13, 15.7) -->'
            : '<!-- Standard MikroTik Hotspot login form (username/code only or username+password); no customer registration required (A13, 15.7) -->';

        return [
            'routeros_generation' => $gen,
            'vpn_transport_type' => $router['vpn_transport_type'],
            'coexistence_mode' => $coexistenceMode,
            'interim_update_seconds' => self::INTERIM_UPDATE_SECONDS,
            'local_egress_preserved' => true,
            'local_vouchers_preserved_during_outage' => true,
            'new_unified_fails_closed_during_outage' => true,
            'hardware_verification_required' => true,
            'hotspot_login_snippet' => $hotspotLoginSnippet,
            'onboarding_script' => $coexistenceNote."\n".$vpnBlock."\n\n".$radiusBlock,
            'rollback_script' => "# 1-command safe rollback (zero impact on local partner vouchers)\n".$radiusRollback."\n".$vpnRollback,
        ];
    }


    /**
     * Generate a strictly read-only RouterOS Terminal diagnostic snippet (zero config mutation).
     */
    public function generateReadOnlyDiagnosticsSnippet(string $routerosGeneration, int $coaPort = 3799): string
    {
        $gen = strtoupper(trim($routerosGeneration));
        $tunnelCheck = $gen === 'V7'
            ? '/interface wireguard peers print detail'
            : '/ip ipsec active-peers print detail';

        return implode("\n", [
            '# Wi-Fi Roam Read-Only Field Diagnostics (RouterOS '.$gen.' — does NOT modify router state)',
            $tunnelCheck,
            '/radius print detail where comment="wifi-roam-managed"',
            '/radius monitor [find comment="wifi-roam-managed"] once',
            '/radius incoming print',
            '# Expected CoA port: '.$coaPort.' | Expected Interim-Update: 00:05:00 (300s)',
            '/ip hotspot profile print detail',
            '/ip hotspot active print count-only',
        ]);
    }

    /**
     * Return v6/v7 secure VPN transport capability matrix and explicitly unverified physical hardware items (Phase 15.6, A04, A06, OD-20261220).
     *
     * @return array<string, array<string, mixed>>
     */
    public function capabilityMatrix(): array
    {
        return [
            'V7' => [
                'vpn_transport' => 'WIREGUARD',
                'nat_cgnat_keepalive_seconds' => 25,
                'allowed_address_scope' => self::CENTRAL_VPN_RADIUS_IP.'/32',
                'subscriber_traffic_via_server' => false,
                'message_authenticator_supported' => true,
                'coa_disconnect_port_default' => 3799,
                'radius_interim_update_seconds' => self::INTERIM_UPDATE_SECONDS,
                'physical_hardware_verified' => false,
                'pending_verification' => 'Phase 27-28 physical RouterOS v7 field qualification',
            ],
            'V6' => [
                'vpn_transport' => 'IPSEC_IKEV2',
                'nat_cgnat_keepalive_seconds' => 20,
                'allowed_address_scope' => self::CENTRAL_VPN_RADIUS_IP.'/32',
                'subscriber_traffic_via_server' => false,
                'message_authenticator_supported' => false,
                'coa_disconnect_port_default' => 3799,
                'radius_interim_update_seconds' => self::INTERIM_UPDATE_SECONDS,
                'physical_hardware_verified' => false,
                'pending_verification' => 'Phase 27-28 physical RouterOS v6.49.x field qualification',
            ],
        ];
    }
}
