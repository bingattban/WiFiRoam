<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class DeviceAvailabilityService
{
    public const STALE_THRESHOLD_SECONDS = 300;

    /** Administrative eligibility only; none of these statuses proves a live VPN. */
    public const ADMITTED_TUNNEL_STATES = ['PROVISIONED', 'CONNECTED', 'DISCONNECTED', 'AUTH_FAILED'];

    private const RADIUS_CONTACT_SOURCES = ['RADIUS_AUTH', 'RADIUS_ACCT'];

    /**
     * Record receipt of an admitted RADIUS request from the internal gateway.
     * The packet source must match the configured NAS; only server receipt time
     * is recorded. This is not evidence of a WireGuard/IPsec handshake.
     */
    public function recordRadiusContact(string $nasIdentifier, string $sourceIp, string $source): void
    {
        if (! in_array($source, self::RADIUS_CONTACT_SOURCES, true)) {
            throw new DomainException('Invalid verified RADIUS observation source.');
        }
        if (! NasVpnAddressPolicy::isAssignable($sourceIp)) {
            return;
        }

        $now = Carbon::now('UTC')->format('Y-m-d H:i:s');
        DB::table('routers')
            ->where('nas_identifier', $nasIdentifier)
            ->where('nas_vpn_ip', $sourceIp)
            ->where('status', 'ACTIVE')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('networks')
                    ->join('partners', 'networks.partner_id', '=', 'partners.id')
                    ->whereColumn('networks.id', 'routers.network_id')
                    ->whereColumn('networks.partner_id', 'routers.partner_id')
                    ->where('networks.status', 'ACTIVE')
                    ->where('partners.status', 'ACTIVE');
            })
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('vpn_tunnels')
                    ->whereColumn('vpn_tunnels.router_id', 'routers.id')
                    ->whereColumn('vpn_tunnels.tunnel_subnet_ip', 'routers.nas_vpn_ip')
                    ->whereIn('vpn_tunnels.status', self::ADMITTED_TUNNEL_STATES);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('last_radius_contact_utc')->orWhere('last_radius_contact_utc', '<=', $now);
            })
            ->update([
                'last_radius_contact_utc' => $now,
                'last_radius_contact_source' => $source,
            ]);
    }

    /**
     * Compute diagnostic connectivity state distinguishing ONLINE, OFFLINE, UNKNOWN, and ADMINISTRATIVELY_DISABLED.
     * Never equates RADIUS receipt with tunnel or subscriber connectivity (Phase 10.6, A39).
     *
     * @return array{
     *   router_id: int,
     *   nas_identifier: string,
     *   router_status: string,
     *   vpn_status: string,
     *   availability_state: string,
     *   last_verified_contact_utc: ?string,
     *   seconds_since_contact: ?int,
     *   stale_threshold_seconds: int,
     *   contact_source: string,
     *   subscriber_connectivity_implied: bool,
     *   admission_state: string,
     *   admission_reason_code: ?string,
     *   hardware_qualification_required: bool
     * }
     */
    public function diagnostics(int $routerId, ?Carbon $nowUtc = null): array
    {
        $router = DB::table('routers')
            ->join('networks', 'routers.network_id', '=', 'networks.id')
            ->join('partners', 'routers.partner_id', '=', 'partners.id')
            ->leftJoin('vpn_tunnels', 'vpn_tunnels.router_id', '=', 'routers.id')
            ->where('routers.id', $routerId)
            ->select(
                'routers.nas_identifier',
                'routers.nas_vpn_ip',
                'routers.routeros_generation',
                'routers.vpn_transport_type',
                'routers.status',
                'routers.partner_id as router_partner_id',
                'routers.last_radius_contact_utc',
                'routers.last_radius_contact_source',
                'networks.partner_id as network_partner_id',
                'networks.status as network_status',
                'partners.status as partner_status',
                'vpn_tunnels.status as tunnel_status',
                'vpn_tunnels.tunnel_subnet_ip',
            )
            ->first();
        if (! $router) {
            throw new DomainException('Router not found.');
        }

        $now = ($nowUtc ?? Carbon::now('UTC'))->copy()->setTimezone('UTC');

        $routerStatus = (string) $router->status;
        $storedVpnStatus = (string) $router->tunnel_status;
        $admission = RouterAdmissionPolicy::evaluate(
            routerStatus: $routerStatus,
            networkStatus: (string) $router->network_status,
            partnerStatus: (string) $router->partner_status,
            routerPartnerId: (int) $router->router_partner_id,
            networkPartnerId: (int) $router->network_partner_id,
            nasVpnIp: (string) $router->nas_vpn_ip,
            routerosGeneration: (string) $router->routeros_generation,
            vpnTransportType: (string) $router->vpn_transport_type,
            tunnelStatus: $router->tunnel_status !== null ? (string) $router->tunnel_status : null,
            tunnelSubnetIp: $router->tunnel_subnet_ip !== null ? (string) $router->tunnel_subnet_ip : null,
        );
        $tunnelMatches = $admission['admitted'];
        // Legacy handshake fields were writable by manual reports; do not
        // promote them to trusted runtime evidence or infer tunnel state.
        $vpnStatus = in_array($storedVpnStatus, ['PROVISIONED', 'REVOKED'], true)
            ? $storedVpnStatus
            : 'UNKNOWN';
        $lastSeenRaw = $router->last_radius_contact_utc;
        $source = (string) $router->last_radius_contact_source;
        $lastSeen = $lastSeenRaw && in_array($source, self::RADIUS_CONTACT_SOURCES, true)
            ? Carbon::parse((string) $lastSeenRaw, 'UTC')
            : null;
        $ageSeconds = $lastSeen && $lastSeen->lte($now) ? (int) $lastSeen->diffInSeconds($now, false) : null;

        if ($routerStatus !== 'ACTIVE' || $vpnStatus === 'REVOKED'
            || (string) $router->network_status !== 'ACTIVE' || (string) $router->partner_status !== 'ACTIVE'
            || (int) $router->router_partner_id !== (int) $router->network_partner_id) {
            $state = 'ADMINISTRATIVELY_DISABLED';
        } elseif (! $tunnelMatches || $ageSeconds === null) {
            $state = 'UNKNOWN';
        } elseif ($ageSeconds > self::STALE_THRESHOLD_SECONDS) {
            $state = 'OFFLINE';
        } else {
            $state = 'ONLINE';
        }

        return [
            'router_id' => $routerId,
            'nas_identifier' => (string) $router->nas_identifier,
            'router_status' => $routerStatus,
            'vpn_status' => $vpnStatus,
            'availability_state' => $state,
            'last_verified_contact_utc' => $ageSeconds !== null ? $lastSeen->toIso8601String() : null,
            'seconds_since_contact' => $ageSeconds,
            'stale_threshold_seconds' => self::STALE_THRESHOLD_SECONDS,
            'contact_source' => $ageSeconds !== null ? $source : 'NONE',
            'subscriber_connectivity_implied' => false,
            'admission_state' => $admission['admission_state'],
            'admission_reason_code' => $admission['reason_code'],
            'hardware_qualification_required' => $admission['hardware_qualification_required'],
        ];
    }
}
