<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use InvalidArgumentException;

final class RouterOsConnectorService
{
    public const CENTRAL_VPN_RADIUS_IP = NasVpnAddressPolicy::CENTRAL_IP;

    public const INTERIM_UPDATE_SECONDS = 300;

    public const REDACTED_SECRET_PLACEHOLDER = '<REDACTED_DELIVER_VIA_PROTECTED_CHANNEL>';

    public const MANAGED_MARKER = 'wifi-roam-managed';

    private const ALLOWED_COEXISTENCE_MODES = [
        'LOCAL_HOTSPOT_USERS',
        'LOCAL_USER_MANAGER',
        'LOCAL_FREERADIUS',
        'HYBRID',
    ];

    /**
     * Generate non-destructive RouterOS v6 or v7 onboarding and 1-command rollback scripts (A04-A09, 10.1-10.8, 15.6, OD-20261220).
     *
     * @param  array{
     *   nas_identifier: string,
     *   nas_vpn_ip: string,
     *   routeros_generation: string,
     *   vpn_transport_type: string,
     *   radius_secret: string,
     *   coa_port: int,
     *   coexistence_mode: string,
     *   radius_realm_prefix: ?string,
     *   hotspot_profile_name?: ?string,
     *   vpn_endpoint_host?: ?string,
     *   vpn_server_public_key?: ?string,
     *   ipsec_identity_ref?: ?string,
     *   include_secret?: bool,
     *   prior_radius_incoming?: ?array{accept: bool, port: int},
     *   prior_hotspot_profile?: ?array{use_radius: bool, radius_accounting: bool, radius_interim_update: string}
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
     *   secret_included: bool,
     *   configuration_ready: bool,
     *   missing_inputs: list<string>,
     *   requires_operator_review: bool,
     *   global_listener_review_reasons: list<string>,
     *   hotspot_login_snippet: string,
     *   idempotent_reapply_supported: bool,
     *   managed_marker: string,
     *   exact_inverse_ready: bool,
     *   missing_inverse_inputs: list<string>,
     *   desired_manifest_sha256: string,
     *   runtime_applied: false,
     *   onboarding_script: string,
     *   rollback_script: string,
     *   freeradius_client_stanza: string
     * }
     */
    public function generateScripts(array $router): array
    {
        $gen = strtoupper(trim($router['routeros_generation']));
        $vpnTransport = strtoupper(trim($router['vpn_transport_type']));
        $nasId = $this->assertSafeRouterOsToken($router['nas_identifier'], 'nas_identifier');
        $vpnIp = $this->assertValidNasVpnIp($router['nas_vpn_ip']);
        $secret = $this->assertSafeRouterOsToken($router['radius_secret'], 'radius_secret');
        $coaPort = $router['coa_port'];
        $coexistenceMode = strtoupper(trim($router['coexistence_mode']));
        $realmPrefix = isset($router['radius_realm_prefix']) && trim($router['radius_realm_prefix']) !== ''
            ? $this->assertSafeRouterOsToken($router['radius_realm_prefix'], 'radius_realm_prefix')
            : null;
        $includeSecret = (bool) ($router['include_secret'] ?? false);

        if (! in_array($gen, ['V6', 'V7'], true)) {
            throw new InvalidArgumentException("Unsupported RouterOS generation: {$gen}");
        }

        if (! $this->supportsTransport($gen, $vpnTransport)) {
            throw new InvalidArgumentException('No supported connector template exists for this RouterOS generation and VPN transport.');
        }

        if ($coaPort < 1024 || $coaPort > 65535) {
            throw new InvalidArgumentException("Invalid CoA port: {$coaPort}. Expected range 1024-65535.");
        }

        if (! in_array($coexistenceMode, self::ALLOWED_COEXISTENCE_MODES, true)) {
            throw new InvalidArgumentException("Unsupported coexistence_mode: {$coexistenceMode}");
        }

        if (in_array($coexistenceMode, ['LOCAL_USER_MANAGER', 'LOCAL_FREERADIUS'], true) && $realmPrefix === null) {
            throw new InvalidArgumentException("Coexistence mode {$coexistenceMode} requires a non-empty radius_realm_prefix to prevent credential namespace collision (A08, Step 15.7).");
        }

        $missingInputs = [];

        $hotspotProfile = isset($router['hotspot_profile_name']) && trim((string) $router['hotspot_profile_name']) !== ''
            ? $this->assertSafeRouterOsToken((string) $router['hotspot_profile_name'], 'hotspot_profile_name', allowSpaces: true)
            : null;
        if ($hotspotProfile === null) {
            $missingInputs[] = 'hotspot_profile_name';
        }

        $vpnEndpointHost = isset($router['vpn_endpoint_host']) && trim((string) $router['vpn_endpoint_host']) !== ''
            ? $this->assertVpnEndpoint((string) $router['vpn_endpoint_host'])
            : null;
        if ($vpnEndpointHost === null) {
            $missingInputs[] = 'vpn_endpoint_host';
        }

        $wgServerPubKey = isset($router['vpn_server_public_key']) && trim((string) $router['vpn_server_public_key']) !== ''
            ? $this->assertSafeRouterOsToken((string) $router['vpn_server_public_key'], 'vpn_server_public_key')
            : null;

        $ipsecIdentityRef = isset($router['ipsec_identity_ref']) && trim((string) $router['ipsec_identity_ref']) !== ''
            ? $this->assertSafeRouterOsToken((string) $router['ipsec_identity_ref'], 'ipsec_identity_ref')
            : null;

        if ($gen === 'V7' && $wgServerPubKey !== null && ! self::isValidWireGuardPublicKey($wgServerPubKey)) {
            throw new InvalidArgumentException('Invalid WireGuard public key: expected canonical base64 for a nonzero 32-byte key.');
        }
        if ($gen === 'V7' && $wgServerPubKey === null) {
            $missingInputs[] = 'vpn_server_public_key';
        }
        if ($gen === 'V6' && $ipsecIdentityRef === null) {
            $missingInputs[] = 'ipsec_identity_ref';
        }

        $renderedSecret = $includeSecret ? $secret : self::REDACTED_SECRET_PLACEHOLDER;

        $domainClause = $realmPrefix !== null
            ? ' domain="'.$realmPrefix.'"'
            : '';

        if ($gen === 'V7') {
            $endpointToken = $vpnEndpointHost ?? '<REQUIRED_CENTRAL_VPN_ENDPOINT>';
            $pubKeyToken = $wgServerPubKey ?? '<REQUIRED_CENTRAL_WG_PUBLIC_KEY>';
            $vpnMissingNote = ($vpnEndpointHost === null || $wgServerPubKey === null)
                ? '# ACTION REQUIRED: Supply verified central vpn_endpoint_host and vpn_server_public_key before applying peer.'
                : '# Verified central WireGuard endpoint and public key supplied.';

            $vpnBlock = implode("\n", [
                '# RouterOS v7 WireGuard control-plane tunnel ONLY (100% local Internet egress preserved - A04)',
                '# Conflict guard: fail closed if an unmanaged interface named wg-wifi-roam exists',
                ':if ([:len [/interface wireguard find name=wg-wifi-roam comment!="wifi-roam-managed"]] > 0) do={ :error "WIFIROAM_CONFLICT: unmanaged wg-wifi-roam exists"; }',
                ':if ([:len [/interface wireguard find name=wg-wifi-roam comment="wifi-roam-managed"]] = 0) do={ /interface wireguard add name=wg-wifi-roam listen-port=51820 comment="wifi-roam-managed"; } else={ /interface wireguard set [find name=wg-wifi-roam comment="wifi-roam-managed"] listen-port=51820; }',
                '/ip address remove [find comment="wifi-roam-managed"]',
                '/ip address add address='.$vpnIp.'/32 interface=wg-wifi-roam network='.self::CENTRAL_VPN_RADIUS_IP.' comment="wifi-roam-managed"',
                '# Peer allowed-address restricted strictly to central RADIUS /32 (no 0.0.0.0/0 default route)',
                $vpnMissingNote,
                '/interface wireguard peers remove [find comment="wifi-roam-managed"]',
                '/interface wireguard peers add interface=wg-wifi-roam public-key="'.$pubKeyToken.'" endpoint-address='.$endpointToken.' endpoint-port=51820 allowed-address='.self::CENTRAL_VPN_RADIUS_IP.'/32 persistent-keepalive=25s comment="wifi-roam-managed"',
            ]);
            $vpnRollback = implode("\n", [
                '/interface wireguard peers remove [find comment="wifi-roam-managed"]',
                '/ip address remove [find comment="wifi-roam-managed"]',
                '/interface wireguard remove [find comment="wifi-roam-managed"]',
            ]);
        } else {
            $endpointToken = $vpnEndpointHost ?? '<REQUIRED_CENTRAL_VPN_ENDPOINT>';
            $ikeSecretToken = ($includeSecret && $ipsecIdentityRef !== null)
                ? $ipsecIdentityRef
                : ($ipsecIdentityRef !== null ? self::REDACTED_SECRET_PLACEHOLDER : '<REQUIRED_IPSEC_IDENTITY_REF>');
            $vpnMissingNote = ($vpnEndpointHost === null || $ipsecIdentityRef === null)
                ? '# ACTION REQUIRED: Supply verified central vpn_endpoint_host and ipsec_identity_ref before applying IPsec peer/identity.'
                : '# Verified central IPsec/IKEv2 endpoint and identity reference supplied.';

            $vpnBlock = implode("\n", [
                '# RouterOS v6 Encrypted VPN Adapter Template (IPsec/IKEv2 control-plane ONLY - hardware verification required in Phase 15/27)',
                '# Preserves 100% local Internet egress (A04) and existing local Hotspot Users / User Manager (A06-A07)',
                '# Conflict guards: fail closed if unmanaged Wi-Fi Roam named objects already exist',
                ':if ([:len [/interface bridge find name=br-wifiroam-lo comment!="wifi-roam-managed"]] > 0) do={ :error "WIFIROAM_CONFLICT: unmanaged br-wifiroam-lo exists"; }',
                ':if ([:len [/ip ipsec profile find name=wifi-roam-ikev2 comment!="wifi-roam-managed"]] > 0) do={ :error "WIFIROAM_CONFLICT: unmanaged wifi-roam-ikev2 profile exists"; }',
                ':if ([:len [/ip ipsec proposal find name=wifi-roam-ikev2 comment!="wifi-roam-managed"]] > 0) do={ :error "WIFIROAM_CONFLICT: unmanaged wifi-roam-ikev2 proposal exists"; }',
                ':if ([:len [/ip ipsec peer find name=wifi-roam-central comment!="wifi-roam-managed"]] > 0) do={ :error "WIFIROAM_CONFLICT: unmanaged wifi-roam-central peer exists"; }',
                $vpnMissingNote,
                ':if ([:len [/interface bridge find name=br-wifiroam-lo comment="wifi-roam-managed"]] = 0) do={ /interface bridge add name=br-wifiroam-lo comment="wifi-roam-managed"; }',
                '/ip address remove [find comment="wifi-roam-managed"]',
                '/ip address add address='.$vpnIp.'/32 interface=br-wifiroam-lo comment="wifi-roam-managed"',
                '/ip firewall nat remove [find comment="wifi-roam-managed"]',
                '/ip firewall nat add chain=srcnat action=accept src-address='.$vpnIp.'/32 dst-address='.self::CENTRAL_VPN_RADIUS_IP.'/32 place-before=0 comment="wifi-roam-managed"',
                '/ip ipsec policy remove [find comment="wifi-roam-managed"]',
                '/ip ipsec identity remove [find comment="wifi-roam-managed"]',
                '/ip ipsec peer remove [find comment="wifi-roam-managed"]',
                '/ip ipsec proposal remove [find comment="wifi-roam-managed"]',
                '/ip ipsec profile remove [find comment="wifi-roam-managed"]',
                '/ip ipsec profile add name=wifi-roam-ikev2 hash-algorithm=sha256 enc-algorithm=aes-256 dh-group=modp2048 dpd-interval=30s comment="wifi-roam-managed"',
                '/ip ipsec proposal add name=wifi-roam-ikev2 auth-algorithms=sha256 enc-algorithms=aes-256-cbc pfs-group=modp2048 comment="wifi-roam-managed"',
                '/ip ipsec peer add name=wifi-roam-central address='.$endpointToken.' profile=wifi-roam-ikev2 exchange-mode=ike2 send-initial-contact=yes comment="wifi-roam-managed"',
                '/ip ipsec identity add peer=wifi-roam-central auth-method=pre-shared-key secret="'.$ikeSecretToken.'" my-id=fqdn:'.$nasId.' comment="wifi-roam-managed"',
                '/ip ipsec policy add peer=wifi-roam-central dst-address='.self::CENTRAL_VPN_RADIUS_IP.'/32 src-address='.$vpnIp.'/32 action=encrypt tunnel=yes proposal=wifi-roam-ikev2 comment="wifi-roam-managed"',
            ]);
            $vpnRollback = implode("\n", [
                '/ip ipsec policy remove [find comment="wifi-roam-managed"]',
                '/ip ipsec identity remove [find comment="wifi-roam-managed"]',
                '/ip ipsec peer remove [find comment="wifi-roam-managed"]',
                '/ip ipsec proposal remove [find comment="wifi-roam-managed"]',
                '/ip ipsec profile remove [find comment="wifi-roam-managed"]',
                '/ip firewall nat remove [find comment="wifi-roam-managed"]',
                '/ip address remove [find comment="wifi-roam-managed"]',
                '/interface bridge remove [find name=br-wifiroam-lo comment="wifi-roam-managed"]',
            ]);
        }

        if ($gen === 'V7') {
            $radiusAddLine = '/radius add service=hotspot address='.self::CENTRAL_VPN_RADIUS_IP.' secret="'.$renderedSecret.'" src-address='.$vpnIp.' require-message-authenticator=yes timeout=1500ms'.$domainClause.' comment="wifi-roam-managed"';
            $radiusNote = '# RouterOS v7.15+ supports require-message-authenticator; verify exact value on target v7 build in Phase 15/27';
        } else {
            $radiusAddLine = '/radius add service=hotspot address='.self::CENTRAL_VPN_RADIUS_IP.' secret="'.$renderedSecret.'" src-address='.$vpnIp.' timeout=1500ms'.$domainClause.' comment="wifi-roam-managed"';
            $radiusNote = '# RouterOS v6.49.x omits require-message-authenticator; RADIUS is protected inside encrypted IPsec VPN + per-NAS secret';
        }

        $hotspotProfileLine = $hotspotProfile !== null
            ? '/ip hotspot profile set [find name="'.$hotspotProfile.'"] use-radius=yes radius-accounting=yes radius-interim-update=00:05:00'
            : '# ACTION REQUIRED: Supply verified hotspot_profile_name before running: /ip hotspot profile set [find name="<verified-hotspot-profile>"] use-radius=yes radius-accounting=yes radius-interim-update=00:05:00';

        $coaTunnelMatch = $gen === 'V7' ? ' in-interface=wg-wifi-roam' : ' ipsec-policy=in,ipsec';
        $coaOutsideTunnelMatch = $gen === 'V7' ? ' in-interface=!wg-wifi-roam' : ' ipsec-policy=in,none';

        $radiusBlock = implode("\n", [
            '# Non-destructive idempotent RADIUS client entry (existing /system identity, local /ip hotspot user & local RADIUS preserved)',
            '# NAS Identity mapped server-side via unique VPN src-address='.$vpnIp.' (expected NAS-Identifier: '.$nasId.')',
            $radiusNote,
            '/radius remove [find comment="wifi-roam-managed"]',
            $radiusAddLine,
            '# OPERATOR REVIEW REQUIRED: /radius incoming is a global listener; restrict UDP '.$coaPort.' strictly to '.self::CENTRAL_VPN_RADIUS_IP.' even on permissive firewalls',
            '/ip firewall filter remove [find comment="wifi-roam-managed"]',
            '/ip firewall filter add chain=input protocol=udp dst-port='.$coaPort.$coaOutsideTunnelMatch.' action=drop place-before=0 comment="wifi-roam-managed"',
            '/ip firewall filter add chain=input protocol=udp dst-port='.$coaPort.' src-address='.self::CENTRAL_VPN_RADIUS_IP.$coaOutsideTunnelMatch.' action=drop place-before=0 comment="wifi-roam-managed"',
            '/ip firewall filter add chain=input protocol=udp dst-port='.$coaPort.' dst-address='.$vpnIp.'/32 action=drop place-before=0 comment="wifi-roam-managed"',
            '/ip firewall filter add chain=input protocol=udp dst-port='.$coaPort.' src-address='.self::CENTRAL_VPN_RADIUS_IP.$coaTunnelMatch.' dst-address='.$vpnIp.'/32 action=accept place-before=0 comment="wifi-roam-managed"',
            '/radius incoming set accept=yes port='.$coaPort,
            '# OD-20261220: Configure RADIUS Interim-Update at 300s (00:05:00) on the target unified HotSpot profile (reporting cadence only; NOT local enforcement interval)',
            $hotspotProfileLine,
        ]);

        $radiusRollback = implode("\n", [
            '/ip firewall filter remove [find comment="wifi-roam-managed"]',
            '/radius remove [find comment="wifi-roam-managed"]',
        ]);

        $coexistenceNote = match ($coexistenceMode) {
            'LOCAL_HOTSPOT_USERS' => '# Coexistence (A07/A08): RouterOS checks local /ip hotspot user first; local paid & free vouchers continue during central outage.',
            'LOCAL_USER_MANAGER' => '# Coexistence (A07/A08): Unified roaming routed strictly via domain="'.$realmPrefix.'"; local User Manager handles local vouchers independently.',
            'LOCAL_FREERADIUS' => '# Coexistence (A07/A08): Unified roaming routed strictly via domain="'.$realmPrefix.'"; local FreeRADIUS remains isolated for local vouchers.',
            default => '# Coexistence (A07/A08): Local voucher isolation preserved.',
        };

        $hotspotLoginSnippet = $realmPrefix !== null
            ? '<input type="hidden" name="domain" value="'.htmlspecialchars($realmPrefix, ENT_QUOTES, 'UTF-8').'" /> <!-- Optional unified realm toggle; no customer registration required (A13, 15.7) -->'
            : '<!-- Standard MikroTik Hotspot login form (username/code only or username+password); no customer registration required (A13, 15.7) -->';

        $stanza = $this->renderFreeRadiusClientStanza([
            'nas_identifier' => $nasId,
            'nas_vpn_ip' => $vpnIp,
            'routeros_generation' => $gen,
            'radius_secret' => $secret,
        ], $includeSecret);

        $missingInverseInputs = [];
        $priorIncoming = $router['prior_radius_incoming'] ?? null;
        $priorProfile = $router['prior_hotspot_profile'] ?? null;
        $inverseLines = [];

        if (is_array($priorIncoming)) {
            $priorAccept = $priorIncoming['accept'] ? 'yes' : 'no';
            $priorPort = (int) $priorIncoming['port'];
            if ($priorPort < 1024 || $priorPort > 65535) {
                throw new InvalidArgumentException("Invalid prior_radius_incoming.port: {$priorPort}. Expected range 1024-65535.");
            }
            $inverseLines[] = '/radius incoming set accept='.$priorAccept.' port='.$priorPort;
        } else {
            $missingInverseInputs[] = 'prior_radius_incoming';
        }

        if (is_array($priorProfile) && $hotspotProfile !== null) {
            $priorUseRadius = $priorProfile['use_radius'] ? 'yes' : 'no';
            $priorAcct = $priorProfile['radius_accounting'] ? 'yes' : 'no';
            $priorInterim = $this->assertSafeRouterOsToken((string) $priorProfile['radius_interim_update'], 'prior_hotspot_profile.radius_interim_update');
            if (preg_match('/^(?:\d{2}:\d{2}:\d{2}|\d+[smhd])$/', $priorInterim) !== 1) {
                throw new InvalidArgumentException('Invalid prior_hotspot_profile.radius_interim_update format.');
            }
            $inverseLines[] = '/ip hotspot profile set [find name="'.$hotspotProfile.'"] use-radius='.$priorUseRadius.' radius-accounting='.$priorAcct.' radius-interim-update='.$priorInterim;
        } else {
            $missingInverseInputs[] = 'prior_hotspot_profile';
        }

        $exactInverseReady = $missingInverseInputs === [];
        $inverseBlock = $exactInverseReady
            ? "# Exact pre-change inverse restoration for global /radius incoming and target HotSpot profile:\n".implode("\n", $inverseLines)."\n"
            : '# FAIL-CLOSED INVERSE NOTICE: Missing '.implode(', ', $missingInverseInputs)."; restore saved /radius incoming and target HotSpot profile settings manually from preflight backup.\n";

        $desiredManifestSha256 = hash('sha256', (string) json_encode([
            'managed_marker' => self::MANAGED_MARKER,
            'nas_identifier' => $nasId,
            'nas_vpn_ip' => $vpnIp,
            'routeros_generation' => $gen,
            'vpn_transport_type' => $vpnTransport,
            'coa_port' => $coaPort,
            'coexistence_mode' => $coexistenceMode,
            'radius_realm_prefix' => $realmPrefix,
            'hotspot_profile_name' => $hotspotProfile,
            'vpn_endpoint_host' => $vpnEndpointHost,
            'vpn_server_public_key' => $wgServerPubKey,
            'exact_inverse_ready' => $exactInverseReady,
        ], JSON_UNESCAPED_SLASHES));

        return [
            'routeros_generation' => $gen,
            'vpn_transport_type' => $vpnTransport,
            'coexistence_mode' => $coexistenceMode,
            'interim_update_seconds' => self::INTERIM_UPDATE_SECONDS,
            'local_egress_preserved' => true,
            'local_vouchers_preserved_during_outage' => true,
            'new_unified_fails_closed_during_outage' => true,
            'hardware_verification_required' => true,
            'secret_included' => $includeSecret,
            'configuration_ready' => $missingInputs === [],
            'missing_inputs' => $missingInputs,
            'requires_operator_review' => true,
            'global_listener_review_reasons' => [
                'Global /radius incoming listener enabled on UDP '.$coaPort.'; verify firewall input rule order on target router.',
                'Verify HotSpot profile coexistence with existing local vouchers before applying in production.',
            ],
            'hotspot_login_snippet' => $hotspotLoginSnippet,
            'idempotent_reapply_supported' => true,
            'managed_marker' => self::MANAGED_MARKER,
            'exact_inverse_ready' => $exactInverseReady,
            'missing_inverse_inputs' => $missingInverseInputs,
            'desired_manifest_sha256' => $desiredManifestSha256,
            'runtime_applied' => false,
            'onboarding_script' => "# OPERATOR PREFLIGHT: Save encrypted configuration backup and export; record existing /radius incoming and target HotSpot profile settings. Safe idempotent reapply removes only comment=\"wifi-roam-managed\" objects and halts on unmanaged name conflicts.\n".$coexistenceNote."\n".$vpnBlock."\n\n".$radiusBlock,
            'rollback_script' => "# Scoped removal only. Restore saved /radius incoming and target HotSpot profile settings from the preflight backup; verify original local login and accounting.\n".$inverseBlock.$radiusRollback."\n".$vpnRollback,
            'freeradius_client_stanza' => $stanza,
        ];
    }

    /**
     * Render a deterministic per-NAS FreeRADIUS clients.d stanza (coordinated with File 007).
     * Never emits a shared subnet secret; binds 1:1 to unique nas_vpn_ip/32.
     *
     * @param  array{
     *   nas_identifier: string,
     *   nas_vpn_ip: string,
     *   routeros_generation: string,
     *   radius_secret: string
     * }  $router
     */
    public function renderFreeRadiusClientStanza(array $router, bool $includeSecret = false): string
    {
        $gen = strtoupper(trim($router['routeros_generation']));
        $nasId = $this->assertSafeRouterOsToken($router['nas_identifier'], 'nas_identifier');
        if (preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $nasId) !== 1) {
            throw new InvalidArgumentException('Invalid NAS-Identifier for FreeRADIUS client stanza.');
        }
        $vpnIp = $this->assertValidNasVpnIp($router['nas_vpn_ip']);
        $secret = $this->assertSafeRouterOsToken($router['radius_secret'], 'radius_secret');

        if (! in_array($gen, ['V6', 'V7'], true)) {
            throw new InvalidArgumentException("Unsupported RouterOS generation: {$gen}");
        }

        // Distinct admitted identifiers such as nas-east and nas_east must not
        // collapse to the same FreeRADIUS section name after sanitization.
        $clientSlug = (preg_replace('/[^A-Za-z0-9_]+/', '_', strtolower($nasId)) ?: 'nas')
            .'_'.substr(hash('sha256', strtolower($nasId)), 0, 32);
        $requireMessageAuth = $gen === 'V7' ? 'yes' : 'no';
        $renderedSecret = $includeSecret ? $secret : self::REDACTED_SECRET_PLACEHOLDER;

        return implode("\n", [
            'client nas_'.$clientSlug.' {',
            '    ipaddr = '.$vpnIp.'/32',
            '    shortname = '.$nasId,
            '    nas_type = other',
            '    secret = "'.$renderedSecret.'"',
            '    require_message_authenticator = '.$requireMessageAuth,
            '}',
        ]);
    }

    public function supportsTransport(string $generation, string $transport): bool
    {
        $matrix = $this->capabilityMatrix();

        return ($matrix[strtoupper(trim($generation))]['vpn_transport'] ?? null) === strtoupper(trim($transport));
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

    public static function isValidWireGuardPublicKey(string $value): bool
    {
        $decoded = base64_decode($value, true);

        return $decoded !== false && strlen($decoded) === 32
            && hash_equals(base64_encode($decoded), $value)
            && ! hash_equals(str_repeat("\0", 32), $decoded);
    }

    private function assertVpnEndpoint(string $value): string
    {
        $host = $this->assertSafeRouterOsToken($value, 'vpn_endpoint_host');
        // This value is inserted unquoted into RouterOS arguments. A token
        // with whitespace or extra CLI parameters must never be accepted.
        if (filter_var($host, FILTER_VALIDATE_IP) === false && (
            preg_match('/^[A-Za-z0-9.-]+$/D', $host) !== 1
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
        )) {
            throw new InvalidArgumentException('vpn_endpoint_host must be a single IP address or DNS hostname.');
        }

        return $host;
    }

    private function assertValidNasVpnIp(string $ip): string
    {
        $clean = trim($ip);
        if (filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException("Invalid IPv4 nas_vpn_ip: {$clean}");
        }

        if ($clean === self::CENTRAL_VPN_RADIUS_IP) {
            throw new InvalidArgumentException('nas_vpn_ip cannot collide with central VPN RADIUS IP '.self::CENTRAL_VPN_RADIUS_IP.'.');
        }

        if (! NasVpnAddressPolicy::isAssignable($clean)) {
            throw new InvalidArgumentException('nas_vpn_ip must be an assignable address within 10.250.0.0/16.');
        }

        return $clean;
    }

    private function assertSafeRouterOsToken(string $value, string $field, bool $allowSpaces = false): string
    {
        $clean = trim($value);
        if ($clean === '') {
            throw new InvalidArgumentException("Missing required RouterOS connector field: {$field}");
        }

        if (preg_match('/[\x00-\x1F\x7F"\\\\$`\[\];]/', $clean) === 1) {
            throw new InvalidArgumentException("Field {$field} contains unsafe RouterOS CLI characters.");
        }

        if (! $allowSpaces && preg_match('/\s/u', $clean) === 1) {
            throw new InvalidArgumentException("Field {$field} must not contain whitespace.");
        }

        return $clean;
    }
}
