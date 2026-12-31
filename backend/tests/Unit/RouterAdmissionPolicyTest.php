<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Routers\Services\RouterAdmissionPolicy;
use PHPUnit\Framework\TestCase;

final class RouterAdmissionPolicyTest extends TestCase
{
    public function test_admits_valid_v7_wireguard_and_v6_ikev2_routers_with_explicit_unverified_runtime(): void
    {
        $v7 = RouterAdmissionPolicy::evaluate(
            routerStatus: 'ACTIVE',
            networkStatus: 'ACTIVE',
            partnerStatus: 'ACTIVE',
            routerPartnerId: 10,
            networkPartnerId: 10,
            nasVpnIp: '10.250.1.10',
            routerosGeneration: 'V7',
            vpnTransportType: 'WIREGUARD',
            tunnelStatus: 'PROVISIONED',
            tunnelSubnetIp: '10.250.1.10',
        );

        $this->assertTrue($v7['admitted']);
        $this->assertNull($v7['reason_code']);
        $this->assertSame('APPROVED', $v7['identity_approval']);
        $this->assertSame('ADMITTED', $v7['admission_state']);
        $this->assertFalse($v7['runtime_verified']);
        $this->assertTrue($v7['hardware_qualification_required']);

        $v6 = RouterAdmissionPolicy::evaluate(
            routerStatus: 'ACTIVE',
            networkStatus: 'ACTIVE',
            partnerStatus: 'ACTIVE',
            routerPartnerId: 10,
            networkPartnerId: 10,
            nasVpnIp: '10.250.2.20',
            routerosGeneration: 'V6',
            vpnTransportType: 'IPSEC_IKEV2',
            tunnelStatus: 'PROVISIONED',
            tunnelSubnetIp: '10.250.2.20',
        );

        $this->assertTrue($v6['admitted']);
        $this->assertNull($v6['reason_code']);
    }

    public function test_rejects_reserved_public_cross_tenant_suspended_incompatible_and_mismatched_tunnel(): void
    {
        $cases = [
            'revoked_router' => ['REVOKED', 'ACTIVE', 'ACTIVE', 1, 1, '10.250.1.10', 'V7', 'WIREGUARD', 'PROVISIONED', '10.250.1.10', 'ROUTER_INACTIVE_OR_REVOKED'],
            'cross_tenant' => ['ACTIVE', 'ACTIVE', 'ACTIVE', 1, 2, '10.250.1.10', 'V7', 'WIREGUARD', 'PROVISIONED', '10.250.1.10', 'CONFLICTING_NETWORK_OWNERSHIP'],
            'suspended_partner' => ['ACTIVE', 'ACTIVE', 'SUSPENDED', 1, 1, '10.250.1.10', 'V7', 'WIREGUARD', 'PROVISIONED', '10.250.1.10', 'NETWORK_OR_PARTNER_SUSPENDED'],
            'central_ip' => ['ACTIVE', 'ACTIVE', 'ACTIVE', 1, 1, '10.250.0.1', 'V7', 'WIREGUARD', 'PROVISIONED', '10.250.0.1', 'INVALID_NAS_VPN_ADDRESS'],
            'public_ip' => ['ACTIVE', 'ACTIVE', 'ACTIVE', 1, 1, '8.8.8.8', 'V7', 'WIREGUARD', 'PROVISIONED', '8.8.8.8', 'INVALID_NAS_VPN_ADDRESS'],
            'arbitrary_rfc1918' => ['ACTIVE', 'ACTIVE', 'ACTIVE', 1, 1, '192.168.88.1', 'V7', 'WIREGUARD', 'PROVISIONED', '192.168.88.1', 'INVALID_NAS_VPN_ADDRESS'],
            'v6_wireguard' => ['ACTIVE', 'ACTIVE', 'ACTIVE', 1, 1, '10.250.1.10', 'V6', 'WIREGUARD', 'PROVISIONED', '10.250.1.10', 'INCOMPATIBLE_VPN_TRANSPORT'],
            'v7_ikev2' => ['ACTIVE', 'ACTIVE', 'ACTIVE', 1, 1, '10.250.1.10', 'V7', 'IPSEC_IKEV2', 'PROVISIONED', '10.250.1.10', 'INCOMPATIBLE_VPN_TRANSPORT'],
            'tunnel_ip_drift' => ['ACTIVE', 'ACTIVE', 'ACTIVE', 1, 1, '10.250.1.10', 'V7', 'WIREGUARD', 'PROVISIONED', '10.250.1.99', 'NAS_TUNNEL_NOT_ADMITTED'],
            'revoked_tunnel' => ['ACTIVE', 'ACTIVE', 'ACTIVE', 1, 1, '10.250.1.10', 'V7', 'WIREGUARD', 'REVOKED', '10.250.1.10', 'NAS_TUNNEL_NOT_ADMITTED'],
        ];

        foreach ($cases as $name => [$rS, $nS, $pS, $rp, $np, $ip, $gen, $tr, $tS, $tIp, $expectedCode]) {
            $res = RouterAdmissionPolicy::evaluate($rS, $nS, $pS, $rp, $np, $ip, $gen, $tr, $tS, $tIp);
            $this->assertFalse($res['admitted'], "Case {$name} must be denied.");
            $this->assertSame($expectedCode, $res['reason_code'], "Case {$name} reason mismatch.");
            $this->assertSame('DENIED', $res['admission_state'], "Case {$name} state mismatch.");
        }
    }
}
