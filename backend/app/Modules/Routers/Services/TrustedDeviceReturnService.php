<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Roaming\Services\SessionLifecycleRecoveryService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Verifies HMAC-SHA256 authenticated host VPN/device-return observations and
 * invokes SessionLifecycleRecoveryService::reconcileDeviceReturn() safely.
 * Rejects manual, forged, future, stale, replayed, or stale-peer observations,
 * and never equates a tunnel handshake with subscriber connectivity or quota release.
 */
final class TrustedDeviceReturnService
{
    public const TRUSTED_SOURCE = 'TRUSTED_HOST_VPN_COLLECTOR';

    public const MAX_FUTURE_SKEW_SECONDS = 5;

    public const MAX_OBSERVATION_AGE_SECONDS = 300;

    public const MAX_BOUNDED_SESSIONS = 5000;

    public function __construct(
        private readonly ?AuditLogger $audit = null,
    ) {}

    /**
     * Build canonical HMAC-SHA256 signing string for a host observation payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function canonicalSigningString(array $payload): string
    {
        $sessions = is_array($payload['active_acct_session_ids'] ?? null)
            ? $payload['active_acct_session_ids']
            : [];
        $sortedSessions = array_values(array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $sessions));
        sort($sortedSessions, SORT_STRING);

        return implode('|', [
            'v1',
            (string) ($payload['source'] ?? ''),
            (string) ($payload['router_id'] ?? ''),
            (string) ($payload['nas_vpn_ip'] ?? ''),
            (string) ($payload['peer_generation_sha256'] ?? ''),
            (string) ($payload['monotonic_sequence'] ?? ''),
            (string) ($payload['observed_at_utc'] ?? ''),
            (string) ($payload['snapshot_at_utc'] ?? ''),
            ($payload['inventory_complete'] ?? false) === true ? '1' : '0',
            hash('sha256', implode("\n", $sortedSessions)),
        ]);
    }

    /**
     * Verify an HMAC-SHA256 signed trusted host observation (pure, side-effect free).
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *   router_id: int,
     *   nas_vpn_ip: string,
     *   peer_generation_sha256: string,
     *   monotonic_sequence: int,
     *   observed_at_utc: string,
     *   snapshot_at_utc: string,
     *   inventory_complete: bool,
     *   active_acct_session_ids: list<string>,
     *   vpn_handshake_observed: true,
     *   subscriber_connectivity_implied: false
     * }
     */
    public function verifySignedObservation(
        array $payload,
        string $hmacSecret,
        ?DateTimeInterface $nowUtc = null,
        ?int $lastSequence = null,
        ?string $expectedPeerGeneration = null,
    ): array {
        if (strlen($hmacSecret) < 32) {
            throw new DomainException('TRUSTED_OBSERVATION_HMAC_UNCONFIGURED');
        }

        $source = is_string($payload['source'] ?? null) ? $payload['source'] : '';
        if ($source !== self::TRUSTED_SOURCE) {
            throw new DomainException('UNTRUSTED_OR_MANUAL_OBSERVATION_REJECTED');
        }

        $sig = is_string($payload['hmac_sha256'] ?? null) ? strtolower(trim($payload['hmac_sha256'])) : '';
        $expectedSig = hash_hmac('sha256', self::canonicalSigningString($payload), $hmacSecret);
        if ($sig === '' || ! hash_equals($expectedSig, $sig)) {
            throw new DomainException('INVALID_OBSERVATION_SIGNATURE');
        }

        $routerId = $payload['router_id'] ?? null;
        if (! is_int($routerId) || $routerId <= 0) {
            throw new DomainException('INVALID_ROUTER_ID');
        }

        $nasVpnIp = is_string($payload['nas_vpn_ip'] ?? null) ? $payload['nas_vpn_ip'] : '';
        if (! NasVpnAddressPolicy::isAssignable($nasVpnIp)) {
            throw new DomainException('INVALID_NAS_VPN_IP');
        }

        $peerGen = is_string($payload['peer_generation_sha256'] ?? null) ? $payload['peer_generation_sha256'] : '';
        if (preg_match('/^[a-f0-9]{64}$/i', $peerGen) !== 1) {
            throw new DomainException('INVALID_PEER_GENERATION');
        }
        if ($expectedPeerGeneration !== null && ! hash_equals(strtolower($expectedPeerGeneration), strtolower($peerGen))) {
            throw new DomainException('STALE_PEER_GENERATION_REJECTED');
        }

        $seq = $payload['monotonic_sequence'] ?? null;
        if (! is_int($seq) || $seq <= 0) {
            throw new DomainException('INVALID_MONOTONIC_SEQUENCE');
        }
        if ($lastSequence !== null && $seq <= $lastSequence) {
            throw new DomainException('REPLAYED_OR_STALE_OBSERVATION_SEQUENCE');
        }

        $utc = new DateTimeZone('UTC');
        $now = $nowUtc !== null
            ? DateTimeImmutable::createFromInterface($nowUtc)->setTimezone($utc)
            : new DateTimeImmutable('now', $utc);

        $observedRaw = is_string($payload['observed_at_utc'] ?? null) ? $payload['observed_at_utc'] : '';
        $snapshotRaw = is_string($payload['snapshot_at_utc'] ?? null) ? $payload['snapshot_at_utc'] : $observedRaw;
        if ($observedRaw === '' || $snapshotRaw === '') {
            throw new DomainException('INVALID_OBSERVATION_TIMESTAMP');
        }
        try {
            $observedAt = (new DateTimeImmutable($observedRaw, $utc))->setTimezone($utc);
            $snapshotAt = (new DateTimeImmutable($snapshotRaw, $utc))->setTimezone($utc);
        } catch (\Throwable) {
            throw new DomainException('INVALID_OBSERVATION_TIMESTAMP');
        }

        $obsDelta = $observedAt->getTimestamp() - $now->getTimestamp();
        if ($obsDelta > self::MAX_FUTURE_SKEW_SECONDS || $snapshotAt->getTimestamp() > ($now->getTimestamp() + self::MAX_FUTURE_SKEW_SECONDS)) {
            throw new DomainException('FUTURE_OBSERVATION_TIMESTAMP_REJECTED');
        }
        if (($now->getTimestamp() - $observedAt->getTimestamp()) > self::MAX_OBSERVATION_AGE_SECONDS) {
            throw new DomainException('STALE_OBSERVATION_TIMESTAMP_REJECTED');
        }
        if ($snapshotAt->getTimestamp() > $observedAt->getTimestamp()) {
            throw new DomainException('SNAPSHOT_AFTER_OBSERVATION_REJECTED');
        }

        $inventoryComplete = ($payload['inventory_complete'] ?? false) === true;
        $rawSessions = $payload['active_acct_session_ids'] ?? [];
        if (! is_array($rawSessions) || count($rawSessions) > self::MAX_BOUNDED_SESSIONS) {
            throw new DomainException('INVALID_OR_UNBOUNDED_SESSION_INVENTORY');
        }
        $cleanSessions = [];
        foreach ($rawSessions as $sid) {
            if (! is_string($sid) || $sid === '' || trim($sid) !== $sid || strlen($sid) > 96
                || preg_match('/[\x00-\x1f\x7f]/', $sid) === 1) {
                throw new DomainException('INVALID_SESSION_ID_IN_OBSERVATION');
            }
            $cleanSessions[] = $sid;
        }
        $cleanSessions = array_values(array_unique($cleanSessions));

        return [
            'router_id' => $routerId,
            'nas_vpn_ip' => $nasVpnIp,
            'peer_generation_sha256' => strtolower($peerGen),
            'monotonic_sequence' => $seq,
            'observed_at_utc' => $observedAt->format('Y-m-d\TH:i:s\Z'),
            'snapshot_at_utc' => $snapshotAt->format('Y-m-d\TH:i:s\Z'),
            'inventory_complete' => $inventoryComplete,
            'active_acct_session_ids' => $cleanSessions,
            'vpn_handshake_observed' => true,
            'subscriber_connectivity_implied' => false,
        ];
    }

    /**
     * Ingest a verified trusted host observation and invoke reconcileDeviceReturn()
     * only for an admitted, non-revoked router when inventory_complete=true.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *   status: string,
     *   router_id: int,
     *   vpn_handshake_observed: true,
     *   subscriber_connectivity_implied: false,
     *   inventory_reconciled: bool,
     *   confirmed_active: int,
     *   locked_uncertain: int
     * }
     */
    public function ingestObservationAndReconcile(
        array $payload,
        SessionLifecycleRecoveryService $recovery,
        ?string $hmacSecret = null,
    ): array {
        $secret = $hmacSecret ?? (function_exists('config') ? (string) config('wifi_roam.vpn.observer_hmac_secret', '') : '');
        // Pre-verify signature and payload shape before acquiring DB locks.
        $preVerified = $this->verifySignedObservation($payload, $secret);

        return DB::transaction(function () use ($payload, $recovery, $secret, $preVerified): array {
            $router = DB::table('routers')
                ->join('networks', 'routers.network_id', '=', 'networks.id')
                ->join('partners', 'routers.partner_id', '=', 'partners.id')
                ->leftJoin('vpn_tunnels', 'vpn_tunnels.router_id', '=', 'routers.id')
                ->where('routers.id', $preVerified['router_id'])
                ->select(
                    'routers.id',
                    'routers.partner_id',
                    'routers.nas_vpn_ip',
                    'routers.routeros_generation',
                    'routers.vpn_transport_type',
                    'routers.status as router_status',
                    'networks.partner_id as network_partner_id',
                    'networks.status as network_status',
                    'partners.status as partner_status',
                    'vpn_tunnels.id as tunnel_id',
                    'vpn_tunnels.status as tunnel_status',
                    'vpn_tunnels.tunnel_subnet_ip',
                    'vpn_tunnels.last_device_return_sequence',
                    'vpn_tunnels.peer_generation_sha256',
                )
                ->lockForUpdate()
                ->first();

            if (! $router || (string) $router->nas_vpn_ip !== $preVerified['nas_vpn_ip']) {
                throw new DomainException('ROUTER_IDENTITY_OR_IP_MISMATCH');
            }

            $lastSequence = $router->last_device_return_sequence !== null
                ? (int) $router->last_device_return_sequence
                : null;
            $expectedPeerGeneration = is_string($router->peer_generation_sha256) && trim($router->peer_generation_sha256) !== ''
                ? trim($router->peer_generation_sha256)
                : null;

            if ($expectedPeerGeneration === null) {
                throw new DomainException('PEER_GENERATION_NOT_QUALIFIED');
            }

            $verified = $this->verifySignedObservation(
                payload: $payload,
                hmacSecret: $secret,
                nowUtc: null,
                lastSequence: $lastSequence,
                expectedPeerGeneration: $expectedPeerGeneration,
            );

            $admission = RouterAdmissionPolicy::evaluate(
                routerStatus: (string) $router->router_status,
                networkStatus: (string) $router->network_status,
                partnerStatus: (string) $router->partner_status,
                routerPartnerId: (int) $router->partner_id,
                networkPartnerId: (int) $router->network_partner_id,
                nasVpnIp: (string) $router->nas_vpn_ip,
                routerosGeneration: (string) $router->routeros_generation,
                vpnTransportType: (string) $router->vpn_transport_type,
                tunnelStatus: $router->tunnel_status !== null ? (string) $router->tunnel_status : null,
                tunnelSubnetIp: $router->tunnel_subnet_ip !== null ? (string) $router->tunnel_subnet_ip : null,
            );
            if (! $admission['admitted']) {
                throw new DomainException('ROUTER_NOT_ADMITTED_FOR_DEVICE_RETURN');
            }

            if ($router->tunnel_id !== null) {
                DB::table('vpn_tunnels')
                    ->where('id', (int) $router->tunnel_id)
                    ->update([
                        'last_device_return_sequence' => $verified['monotonic_sequence'],
                        'updated_at' => now('UTC'),
                    ]);
            }

            $confirmedActive = 0;
            $lockedUncertain = 0;
            $reconciled = false;

            if ($verified['inventory_complete']) {
                $res = $recovery->reconcileDeviceReturn(
                    routerId: $verified['router_id'],
                    reportedActiveAcctSessionIds: $verified['active_acct_session_ids'],
                    actorUserId: null,
                    snapshotAtUtc: Carbon::parse($verified['snapshot_at_utc'], 'UTC'),
                );
                $confirmedActive = $res['confirmed_active'];
                $lockedUncertain = $res['locked_uncertain'];
                $reconciled = true;
            }

            $this->audit?->record(
                action: 'router.trusted_device_return_observed',
                actorUserId: null,
                actorRole: 'SYSTEM_HOST_COLLECTOR',
                partnerId: (int) $router->partner_id,
                targetType: 'router',
                targetId: (string) $verified['router_id'],
                reasonCode: $reconciled ? 'TRUSTED_RETURN_RECONCILED' : 'TRUSTED_HANDSHAKE_NO_INVENTORY',
                metadata: [
                    'monotonic_sequence' => $verified['monotonic_sequence'],
                    'peer_generation_sha256' => $verified['peer_generation_sha256'],
                    'inventory_complete' => $verified['inventory_complete'],
                    'confirmed_active' => $confirmedActive,
                    'locked_uncertain' => $lockedUncertain,
                    'subscriber_connectivity_implied' => false,
                ],
            );

            return [
                'status' => $reconciled ? 'RECONCILED' : 'HANDSHAKE_OBSERVED_INVENTORY_PENDING',
                'router_id' => $verified['router_id'],
                'vpn_handshake_observed' => true,
                'subscriber_connectivity_implied' => false,
                'inventory_reconciled' => $reconciled,
                'confirmed_active' => $confirmedActive,
                'locked_uncertain' => $lockedUncertain,
            ];
        });
    }
}
