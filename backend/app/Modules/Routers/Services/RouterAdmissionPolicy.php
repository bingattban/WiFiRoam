<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

/**
 * Single server-owned router capability, ownership, and private VPN admission contract.
 *
 * Separates administrative identity approval, capability compatibility, tunnel allocation,
 * and runtime verification. An ACTIVE database row or downloaded script never proves
 * live VPN/device readiness or subscriber connectivity.
 */
final class RouterAdmissionPolicy
{
    public const APPROVED_CONTROL_PLANE_CIDR = '10.250.0.0/16';

    public const CENTRAL_VPN_IP = NasVpnAddressPolicy::CENTRAL_IP;

    /** @var array<string, list<string>> */
    private const SUPPORTED_CAPABILITIES = [
        'V7' => ['WIREGUARD'],
        'V6' => ['IPSEC_IKEV2'],
    ];

    public static function supportsCapability(string $routerosGeneration, string $vpnTransportType): bool
    {
        $gen = strtoupper(trim($routerosGeneration));
        $transport = strtoupper(trim($vpnTransportType));

        return in_array($transport, self::SUPPORTED_CAPABILITIES[$gen] ?? [], true);
    }

    public static function isAssignableVpnIp(string $ip): bool
    {
        return NasVpnAddressPolicy::isAssignable($ip);
    }

    /**
     * Evaluate unified admission criteria across RADIUS grants, desired NAS staging,
     * availability diagnostics, and management API discovery/writes.
     *
     * @return array{
     *   admitted: bool,
     *   reason_code: ?string,
     *   identity_approval: string,
     *   admission_state: string,
     *   runtime_verified: false,
     *   hardware_qualification_required: true
     * }
     */
    public static function evaluate(
        string $routerStatus,
        string $networkStatus,
        string $partnerStatus,
        int $routerPartnerId,
        int $networkPartnerId,
        string $nasVpnIp,
        string $routerosGeneration,
        string $vpnTransportType,
        ?string $tunnelStatus,
        ?string $tunnelSubnetIp,
    ): array {
        $normRouterStatus = strtoupper(trim($routerStatus));
        $normNetworkStatus = strtoupper(trim($networkStatus));
        $normPartnerStatus = strtoupper(trim($partnerStatus));
        $normTunnelStatus = $tunnelStatus !== null ? strtoupper(trim($tunnelStatus)) : null;

        $identityApproval = match ($normRouterStatus) {
            'ACTIVE' => 'APPROVED',
            'REVOKED' => 'REVOKED',
            'SUSPENDED' => 'SUSPENDED',
            'MAINTENANCE' => 'MAINTENANCE',
            default => 'UNAPPROVED',
        };

        $reasonCode = null;
        if ($normRouterStatus !== 'ACTIVE') {
            $reasonCode = 'ROUTER_INACTIVE_OR_REVOKED';
        } elseif ($routerPartnerId !== $networkPartnerId) {
            $reasonCode = 'CONFLICTING_NETWORK_OWNERSHIP';
        } elseif ($normNetworkStatus !== 'ACTIVE' || $normPartnerStatus !== 'ACTIVE') {
            $reasonCode = 'NETWORK_OR_PARTNER_SUSPENDED';
        } elseif (! self::isAssignableVpnIp($nasVpnIp)) {
            $reasonCode = 'INVALID_NAS_VPN_ADDRESS';
        } elseif (! self::supportsCapability($routerosGeneration, $vpnTransportType)) {
            $reasonCode = 'INCOMPATIBLE_VPN_TRANSPORT';
        } elseif (
            $normTunnelStatus === null
            || $tunnelSubnetIp === null
            || $tunnelSubnetIp !== $nasVpnIp
            || ! in_array($normTunnelStatus, DeviceAvailabilityService::ADMITTED_TUNNEL_STATES, true)
        ) {
            $reasonCode = 'NAS_TUNNEL_NOT_ADMITTED';
        }

        $admitted = $reasonCode === null;

        return [
            'admitted' => $admitted,
            'reason_code' => $reasonCode,
            'identity_approval' => $identityApproval,
            'admission_state' => $admitted ? 'ADMITTED' : 'DENIED',
            'runtime_verified' => false,
            'hardware_qualification_required' => true,
        ];
    }
}
