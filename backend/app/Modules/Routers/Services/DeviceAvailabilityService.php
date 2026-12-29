<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class DeviceAvailabilityService
{
    public const STALE_THRESHOLD_SECONDS = 300;

    /**
     * Record receipt of an admitted RADIUS request from the internal gateway.
     * The packet source must match the configured NAS; only server receipt time
     * is recorded. This is not evidence of a WireGuard/IPsec handshake.
     */
    public function recordRadiusContact(string $nasIdentifier, string $sourceIp, string $source): void
    {
        if (! in_array($source, ['RADIUS_AUTH', 'RADIUS_ACCT'], true)) {
            throw new DomainException('Invalid verified RADIUS observation source.');
        }
        $now = Carbon::now('UTC')->format('Y-m-d H:i:s');
        DB::table('routers')
            ->where('nas_identifier', $nasIdentifier)
            ->where('nas_vpn_ip', $sourceIp)
            ->where('status', 'ACTIVE')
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
     *   subscriber_connectivity_implied: bool
     * }
     */
    public function diagnostics(int $routerId, ?Carbon $nowUtc = null): array
    {
        $router = DB::table('routers')
            ->join('networks', 'routers.network_id', '=', 'networks.id')
            ->join('partners', 'routers.partner_id', '=', 'partners.id')
            ->where('routers.id', $routerId)
            ->select('routers.*', 'networks.status as network_status', 'partners.status as partner_status')
            ->first();
        if (! $router) {
            throw new DomainException('Router not found.');
        }

        $tunnel = DB::table('vpn_tunnels')->where('router_id', $routerId)->first();
        $now = ($nowUtc ?? Carbon::now('UTC'))->copy()->setTimezone('UTC');

        $routerStatus = (string) $router->status;
        $vpnStatus = $tunnel ? (string) $tunnel->status : 'UNKNOWN';
        // Legacy handshake fields were writable by manual reports; do not
        // promote them to trusted runtime evidence or infer tunnel state.
        if (in_array($vpnStatus, ['CONNECTED', 'AUTH_FAILED'], true)) {
            $vpnStatus = 'UNKNOWN';
        }
        $lastSeenRaw = $router->last_radius_contact_utc;
        $lastSeen = $lastSeenRaw ? Carbon::parse((string) $lastSeenRaw, 'UTC') : null;
        $ageSeconds = $lastSeen && $lastSeen->lte($now) ? (int) $lastSeen->diffInSeconds($now, false) : null;

        if ($routerStatus !== 'ACTIVE' || $vpnStatus === 'REVOKED'
            || (string) $router->network_status !== 'ACTIVE' || (string) $router->partner_status !== 'ACTIVE') {
            $state = 'ADMINISTRATIVELY_DISABLED';
        } elseif ($ageSeconds === null) {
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
            'last_verified_contact_utc' => $ageSeconds !== null ? $lastSeen?->toIso8601String() : null,
            'seconds_since_contact' => $ageSeconds,
            'stale_threshold_seconds' => self::STALE_THRESHOLD_SECONDS,
            'contact_source' => $ageSeconds !== null ? (string) $router->last_radius_contact_source : 'NONE',
            'subscriber_connectivity_implied' => false,
        ];
    }
}
