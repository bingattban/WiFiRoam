<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Modules\RadiusGateway\Services\FreeRadiusRuntimeStatusService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Coordinates cross-layer VPN and FreeRADIUS credential reconciliation state.
 * Never promotes a DB mutation or staged file write to runtime_verified=true,
 * holds new grants on partial success, rejects stale generations, and never
 * casually re-enables revoked credentials.
 */
final class CredentialReconciliationCoordinator
{
    public const ORDER_ROTATE = [
        'STAGE_NEW_GENERATION',
        'RADIUS_APPLY_AND_VERIFY',
        'VPN_APPLY_AND_VERIFY',
        'LIFT_NEW_GRANT_HOLD',
    ];

    public const ORDER_REVOKE = [
        'VPN_PEER_REVOKE',
        'RADIUS_CLIENT_REVOKE',
        'VERIFY_BOTH_LAYERS_REMOVED',
    ];

    public function __construct(
        private readonly ?FreeRadiusRuntimeStatusService $radiusStatus = null,
    ) {}

    /**
     * Evaluate VPN host-worker reconciler state file (read-only, zero secrets).
     *
     * @return array{
     *   status: string,
     *   runtime_verified: bool,
     *   desired_generation_sha256: string,
     *   applied_generation_sha256: ?string,
     *   verified_at_utc: ?string,
     *   last_error_code: ?string
     * }
     */
    public function evaluateVpnLayer(
        string $desiredVpnGenerationSha256,
        ?string $vpnStateFilePath = null,
        ?DateTimeInterface $nowUtc = null,
    ): array {
        $path = $vpnStateFilePath ?? (function_exists('config') ? (string) config('wifi_roam.vpn.reconciler_state_file', '') : '');
        if ($path === '' || is_link($path) || ! is_file($path)) {
            return [
                'status' => 'HOST_WORKER_UNCONFIGURED',
                'runtime_verified' => false,
                'desired_generation_sha256' => $desiredVpnGenerationSha256,
                'applied_generation_sha256' => null,
                'verified_at_utc' => null,
                'last_error_code' => 'STATE_FILE_MISSING',
            ];
        }

        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return [
                'status' => 'STATE_CORRUPT',
                'runtime_verified' => false,
                'desired_generation_sha256' => $desiredVpnGenerationSha256,
                'applied_generation_sha256' => null,
                'verified_at_utc' => null,
                'last_error_code' => 'INVALID_STATE_JSON',
            ];
        }

        $applyState = is_string($decoded['apply_state'] ?? null) ? $decoded['apply_state'] : 'UNKNOWN';
        $appliedSha = is_string($decoded['applied_generation_sha256'] ?? null) ? $decoded['applied_generation_sha256'] : null;
        $verifiedFlag = ($decoded['runtime_verified'] ?? false) === true;
        $verifiedAtRaw = is_string($decoded['verified_at_utc'] ?? null) ? $decoded['verified_at_utc'] : null;
        $lastError = is_string($decoded['last_error_code'] ?? null) ? $decoded['last_error_code'] : null;

        $utc = new DateTimeZone('UTC');
        $now = $nowUtc !== null
            ? DateTimeImmutable::createFromInterface($nowUtc)->setTimezone($utc)
            : new DateTimeImmutable('now', $utc);
        $verifiedAtValid = false;
        if ($verifiedAtRaw !== null) {
            try {
                $parsed = (new DateTimeImmutable($verifiedAtRaw, $utc))->setTimezone($utc);
                $verifiedAtValid = $parsed->getTimestamp() <= ($now->getTimestamp() + 5);
            } catch (\Throwable) {
                $verifiedAtValid = false;
            }
        }

        if ($applyState === 'ROLLBACK_HOLD_ALERT') {
            return [
                'status' => 'ROLLBACK_HOLD_ALERT',
                'runtime_verified' => false,
                'desired_generation_sha256' => $desiredVpnGenerationSha256,
                'applied_generation_sha256' => $appliedSha,
                'verified_at_utc' => null,
                'last_error_code' => $lastError ?? 'ROLLBACK_HOLD_ALERT',
            ];
        }

        $matched = $appliedSha !== null && hash_equals($desiredVpnGenerationSha256, $appliedSha);
        $verified = $applyState === 'VERIFIED' && $verifiedFlag && $matched && $verifiedAtValid;
        $status = $verified
            ? 'VERIFIED'
            : ($applyState === 'VERIFIED' && ! $matched ? 'GENERATION_DRIFT' : $applyState);

        return [
            'status' => $status,
            'runtime_verified' => $verified,
            'desired_generation_sha256' => $desiredVpnGenerationSha256,
            'applied_generation_sha256' => $appliedSha,
            'verified_at_utc' => $verified ? $verifiedAtRaw : null,
            'last_error_code' => $lastError,
        ];
    }

    /**
     * Evaluate combined VPN + FreeRADIUS reconciliation status for authorized portal display
     * and new-grant gating.
     *
     * @return array{
     *   operation: string,
     *   execution_order: list<string>,
     *   overall_state: string,
     *   runtime_verified: bool,
     *   new_grants_held: bool,
     *   alert_required: bool,
     *   vpn_layer: array<string, mixed>,
     *   radius_layer: array<string, mixed>
     * }
     */
    public function evaluateCrossLayer(
        string $operation,
        string $desiredVpnGenerationSha256,
        string $desiredRadiusGenerationSha256,
        ?string $vpnStateFilePath = null,
        ?string $radiusStateFilePath = null,
        ?DateTimeInterface $nowUtc = null,
        ?string $jobFencedGeneration = null,
    ): array {
        $op = strtoupper($operation) === 'REVOKE' ? 'REVOKE' : 'ROTATE';
        $order = $op === 'REVOKE' ? self::ORDER_REVOKE : self::ORDER_ROTATE;

        $radiusEvaluator = $this->radiusStatus ?? new FreeRadiusRuntimeStatusService;
        $vpn = $this->evaluateVpnLayer($desiredVpnGenerationSha256, $vpnStateFilePath, $nowUtc);
        $radius = $radiusEvaluator->evaluate($desiredRadiusGenerationSha256, $radiusStateFilePath, $nowUtc);

        $expectedCombined = hash('sha256', $desiredVpnGenerationSha256.':'.$desiredRadiusGenerationSha256);
        if ($jobFencedGeneration !== null && ! hash_equals($expectedCombined, $jobFencedGeneration)) {
            return [
                'operation' => $op,
                'execution_order' => $order,
                'overall_state' => 'STALE_GENERATION_REJECTED',
                'runtime_verified' => false,
                'new_grants_held' => true,
                'alert_required' => false,
                'vpn_layer' => $vpn,
                'radius_layer' => $radius,
            ];
        }

        if ($vpn['status'] === 'ROLLBACK_HOLD_ALERT' || $radius['status'] === 'ROLLBACK_HOLD_ALERT') {
            return [
                'operation' => $op,
                'execution_order' => $order,
                'overall_state' => 'RECOVERY_HOLD_ALERT',
                'runtime_verified' => false,
                'new_grants_held' => true,
                'alert_required' => true,
                'vpn_layer' => $vpn,
                'radius_layer' => $radius,
            ];
        }

        $vpnOk = $vpn['runtime_verified'] === true;
        $radiusOk = $radius['runtime_verified'] === true;

        if ($vpnOk && $radiusOk) {
            return [
                'operation' => $op,
                'execution_order' => $order,
                'overall_state' => $op === 'REVOKE' ? 'REVOKED_VERIFIED' : 'VERIFIED',
                'runtime_verified' => true,
                'new_grants_held' => $op === 'REVOKE',
                'alert_required' => false,
                'vpn_layer' => $vpn,
                'radius_layer' => $radius,
            ];
        }

        if ($vpnOk !== $radiusOk) {
            return [
                'operation' => $op,
                'execution_order' => $order,
                'overall_state' => 'PARTIAL_SUCCESS_HOLD',
                'runtime_verified' => false,
                'new_grants_held' => true,
                'alert_required' => true,
                'vpn_layer' => $vpn,
                'radius_layer' => $radius,
            ];
        }

        return [
            'operation' => $op,
            'execution_order' => $order,
            'overall_state' => $op === 'REVOKE' ? 'REVOKED_PENDING_RUNTIME' : 'PENDING_RECONCILIATION',
            'runtime_verified' => false,
            'new_grants_held' => true,
            'alert_required' => false,
            'vpn_layer' => $vpn,
            'radius_layer' => $radius,
        ];
    }

    /**
     * Bind the expected generation only from configured read-only host evidence.
     * This command is not exposed to HTTP callers or device-return observations.
     *
     * @return array{router_id: int, runtime_verified: true, new_grants_held: false}
     */
    public function qualifyRouter(int $routerId, string $vpnSha, string $radiusSha): array
    {
        if ($routerId < 1 || preg_match('/^[a-f0-9]{64}$/D', $vpnSha) !== 1 || preg_match('/^[a-f0-9]{64}$/D', $radiusSha) !== 1) {
            throw new DomainException('INVALID_RECONCILIATION_GENERATION');
        }

        return DB::transaction(function () use ($routerId, $vpnSha, $radiusSha): array {
            $router = DB::table('routers')->where('id', $routerId)->lockForUpdate()->first();
            $tunnel = DB::table('vpn_tunnels')->where('router_id', $routerId)->lockForUpdate()->first();
            if (! $router || ! $tunnel || $router->status !== 'ACTIVE'
                || ! in_array($tunnel->status, DeviceAvailabilityService::ADMITTED_TUNNEL_STATES, true)
                || (string) $tunnel->tunnel_subnet_ip !== (string) $router->nas_vpn_ip) {
                throw new DomainException('ROUTER_NOT_ADMITTED_FOR_QUALIFICATION');
            }
            $network = DB::table('networks')->where('id', $router->network_id)->sharedLock()->first();
            $partner = DB::table('partners')->where('id', $router->partner_id)->sharedLock()->first();
            if (! $network || ! $partner || $network->status !== 'ACTIVE' || $partner->status !== 'ACTIVE'
                || (int) $network->partner_id !== (int) $router->partner_id) {
                throw new DomainException('ROUTER_PARENT_NOT_ADMITTED');
            }

            $result = $this->evaluateCrossLayer('ROTATE', $vpnSha, $radiusSha);
            if (! $result['runtime_verified']) {
                throw new DomainException('CROSS_LAYER_RECONCILIATION_NOT_VERIFIED');
            }
            // A staged digest is not enough. Both readbacks must be recent and after rotation.
            foreach ([$result['vpn_layer'], $result['radius_layer']] as $layer) {
                $at = Carbon::parse((string) $layer['verified_at_utc'], 'UTC');
                if ($at->lessThan(Carbon::parse((string) $tunnel->updated_at, 'UTC')) || $at->lessThan(now('UTC')->subMinutes(10))) {
                    throw new DomainException('CROSS_LAYER_RECONCILIATION_STALE');
                }
            }
            $desired = rtrim((string) config('wifi_roam.radius.clients_d_dir'), '/').'/per-nas-clients.conf';
            if (is_link($desired) || ! is_file($desired) || ! hash_equals($radiusSha, (string) hash_file('sha256', $desired))) {
                throw new DomainException('RADIUS_DESIRED_GENERATION_DRIFT');
            }
            $path = (string) config('wifi_roam.vpn.reconciler_state_file', '');
            $state = ! is_link($path) && is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            if (! is_array($state) || ($state['applied_generation_sha256'] ?? null) !== $vpnSha
                || ($state['runtime_verified'] ?? false) !== true || ! is_array($state['verified_peers'] ?? null)) {
                throw new DomainException('VPN_VERIFIED_PEER_EVIDENCE_MISSING');
            }
            $matched = false;
            foreach ($state['verified_peers'] as $peer) {
                if (! is_array($peer) || ($peer['router_id'] ?? null) !== $routerId
                    || ($peer['allowed_ip'] ?? null) !== $router->nas_vpn_ip.'/32'
                    || ($peer['transport'] ?? null) !== $router->vpn_transport_type) {
                    continue;
                }
                if ($router->vpn_transport_type === 'WIREGUARD' && (! is_string($tunnel->public_key)
                    || ! hash_equals(hash('sha256', $tunnel->public_key), (string) ($peer['public_key_sha256'] ?? '')))) {
                    continue;
                }
                $matched = true;
            }
            if (! $matched) {
                throw new DomainException('VPN_VERIFIED_PEER_DOES_NOT_MATCH_ROUTER');
            }

            $update = [
                'peer_generation_sha256' => $vpnSha,
                'credential_reconciliation_pending' => false,
                'updated_at' => now('UTC'),
            ];
            if ($tunnel->peer_generation_sha256 !== $vpnSha) {
                $update['last_device_return_sequence'] = null;
            }
            DB::table('vpn_tunnels')->where('id', $tunnel->id)->update($update);

            return ['router_id' => $routerId, 'runtime_verified' => true, 'new_grants_held' => false];
        }, 3);
    }
}
