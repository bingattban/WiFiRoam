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
     * Record a verified connectivity signal or authentication failure for a router (Phase 10.6, A39).
     *
     * @return array{router_id: int, availability_state: string, last_verified_contact_utc: ?string, contact_source: string, subscriber_connectivity_implied: bool}
     */
    public function recordContact(
        int $routerId,
        string $source,
        ?Carbon $observedAtUtc = null,
    ): array {
        $router = DB::table('routers')->where('id', $routerId)->first();
        if (! $router) {
            throw new DomainException('Router not found.');
        }

        $at = ($observedAtUtc ?? Carbon::now('UTC'))->copy()->setTimezone('UTC');
        $vpnStatus = $source === 'AUTH_FAILURE' ? 'AUTH_FAILED' : 'CONNECTED';

        $update = [
            'status' => $vpnStatus,
            'updated_at' => Carbon::now('UTC'),
        ];
        if ($source !== 'AUTH_FAILURE') {
            $update['handshake_last_seen_utc'] = $at->format('Y-m-d H:i:s');
        }

        DB::table('vpn_tunnels')->where('router_id', $routerId)->update($update);

        $diag = $this->diagnostics($routerId);
        $diag['contact_source'] = $source;

        return $diag;
    }

    /**
     * Compute diagnostic connectivity state distinguishing ONLINE, OFFLINE, UNKNOWN, AUTH_FAILURE, and ADMINISTRATIVELY_DISABLED.
     * Never equates tunnel reachability with subscriber connectivity (Phase 10.6, A39).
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
        $router = DB::table('routers')->where('id', $routerId)->first();
        if (! $router) {
            throw new DomainException('Router not found.');
        }

        $tunnel = DB::table('vpn_tunnels')->where('router_id', $routerId)->first();
        $now = ($nowUtc ?? Carbon::now('UTC'))->copy()->setTimezone('UTC');

        $routerStatus = (string) $router->status;
        $vpnStatus = $tunnel ? (string) $tunnel->status : 'UNKNOWN';
        $lastSeenRaw = $tunnel?->handshake_last_seen_utc;
        $lastSeen = $lastSeenRaw ? Carbon::parse((string) $lastSeenRaw, 'UTC') : null;
        $ageSeconds = $lastSeen ? (int) max(0, $lastSeen->diffInSeconds($now, false)) : null;

        if (in_array($routerStatus, ['REVOKED', 'SUSPENDED', 'MAINTENANCE'], true) || $vpnStatus === 'REVOKED') {
            $state = 'ADMINISTRATIVELY_DISABLED';
        } elseif ($vpnStatus === 'AUTH_FAILED') {
            $state = 'AUTH_FAILURE';
        } elseif ($lastSeen === null) {
            $state = 'UNKNOWN';
        } elseif ($ageSeconds > self::STALE_THRESHOLD_SECONDS) {
            $state = 'OFFLINE';
        } else {
            $state = 'ONLINE';
        }

        $coaHost = (string) ($router->coa_ip ?? $router->tunnel_ip ?? $tunnel?->tunnel_ip ?? $router->nas_ip ?? '');
        $coaPort = (int) ($router->coa_port ?? 3799);
        $hasSecret = trim((string) ($router->radius_secret_encrypted ?? $router->radius_secret_hash ?? '')) !== '';

        $checks = [
            'nas_identifier_valid' => trim((string) $router->nas_identifier) !== '',
            'tunnel_configured' => $tunnel !== null && $vpnStatus !== 'REVOKED',
            'coa_endpoint_valid' => filter_var($coaHost, FILTER_VALIDATE_IP) !== false && $coaPort >= 1 && $coaPort <= 65535,
            'radius_secret_configured' => $hasSecret,
            'heartbeat_fresh' => $state === 'ONLINE',
        ];
        $checks['ready_for_commercial_activation'] = ! in_array(false, $checks, true);

        return [
            'router_id' => $routerId,
            'nas_identifier' => (string) $router->nas_identifier,
            'router_status' => $routerStatus,
            'vpn_status' => $vpnStatus,
            'availability_state' => $state,
            'last_verified_contact_utc' => $lastSeen?->toIso8601String(),
            'seconds_since_contact' => $ageSeconds,
            'stale_threshold_seconds' => self::STALE_THRESHOLD_SECONDS,
            'contact_source' => $vpnStatus === 'AUTH_FAILED' ? 'AUTH_FAILURE' : ($lastSeen ? 'VPN_HANDSHAKE' : 'NONE'),
            'subscriber_connectivity_implied' => false,
            'pre_activation_readiness' => $checks,
        ];
    }
}
