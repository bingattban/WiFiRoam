<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class DeviceCredentialLifecycleService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Rotate the desired per-device RADIUS secret and optional VPN peer public key.
     * Locks partner + network + router + tunnel scope, enforces RouterAdmissionPolicy,
     * emits deterministic non-secret generation fingerprint, and keeps runtime_verified=false
     * until both VPN and RADIUS host workers confirm live convergence.
     *
     * @return array{
     *   router_id: int,
     *   status: string,
     *   vpn_status: string,
     *   rotated_at_utc: string,
     *   credential_generation_sha256: string,
     *   reconciliation_state: string,
     *   new_grants_held: true,
     *   execution_order: list<string>,
     *   runtime_verified: false
     * }
     */
    public function rotate(
        int $routerId,
        int $actorUserId,
        ?string $actorRole,
        ?string $vpnPublicKey = null,
        ?string $reasonCode = 'SCHEDULED_ROTATION',
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($routerId, $actorUserId, $actorRole, $vpnPublicKey, $reasonCode, $request): array {
            $router = DB::table('routers')->where('id', $routerId)->lockForUpdate()->first();
            if (! $router) {
                throw new DomainException('Router not found.');
            }

            if ((string) $router->status === 'REVOKED') {
                throw new DomainException('Cannot rotate credentials for a revoked router; reprovision or reactivate first.');
            }

            $partner = DB::table('partners')->where('id', (int) $router->partner_id)->lockForUpdate()->first();
            $network = DB::table('networks')->where('id', (int) $router->network_id)->lockForUpdate()->first();
            $tunnel = DB::table('vpn_tunnels')->where('router_id', $routerId)->lockForUpdate()->first();

            if (! $partner || ! $network) {
                throw new DomainException('Router parent partner or network record not found.');
            }

            $admission = RouterAdmissionPolicy::evaluate(
                partnerStatus: (string) $partner->status,
                networkStatus: (string) $network->status,
                routerStatus: (string) $router->status,
                routerosGeneration: (string) $router->routeros_generation,
                vpnTransportType: (string) $router->vpn_transport_type,
                nasVpnIp: (string) $router->nas_vpn_ip,
                tunnelStatus: $tunnel ? (string) $tunnel->status : null,
                tunnelSubnetIp: $tunnel ? (string) $tunnel->tunnel_subnet_ip : null,
                networkPartnerId: (int) $network->partner_id,
                routerPartnerId: (int) $router->partner_id,
            );
            if (! $admission['admitted']) {
                throw new DomainException('Router admission or VPN provisioning is inconsistent; resolve it before credential rotation.');
            }

            if ($vpnPublicKey !== null) {
                if ((string) $router->routeros_generation !== 'V7' || (string) $router->vpn_transport_type !== 'WIREGUARD') {
                    throw new DomainException('WireGuard peer keys require a RouterOS v7 WireGuard tunnel.');
                }
                if (! RouterOsConnectorService::isValidWireGuardPublicKey($vpnPublicKey)) {
                    throw new DomainException('Invalid WireGuard public key: expected canonical base64 for a nonzero 32-byte key.');
                }
            }

            $newSecret = bin2hex(random_bytes(24));
            $now = now('UTC');
            $generationSha = hash('sha256', implode('|', [
                'ROTATE',
                (string) $routerId,
                (string) $router->nas_vpn_ip,
                $now->toIso8601String(),
                hash('sha256', $newSecret),
                $vpnPublicKey !== null ? hash('sha256', $vpnPublicKey) : 'UNCHANGED_KEY',
            ]));

            DB::table('routers')->where('id', $routerId)->update([
                'radius_secret_encrypted' => Crypt::encryptString($newSecret),
                'last_radius_contact_utc' => null,
                'last_radius_contact_source' => null,
                'updated_at' => $now,
            ]);

            $tunnelUpdate = [
                'status' => 'PROVISIONED',
                'handshake_last_seen_utc' => null,
                'peer_generation_sha256' => null,
                'credential_reconciliation_pending' => true,
                'last_device_return_sequence' => null,
                'updated_at' => $now,
            ];
            if ($vpnPublicKey !== null) {
                $tunnelUpdate['public_key'] = $vpnPublicKey;
            }
            DB::table('vpn_tunnels')->where('router_id', $routerId)->update($tunnelUpdate);

            $this->audit->record(
                action: 'router.credentials_rotated',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                partnerId: (int) $router->partner_id,
                targetType: 'router',
                targetId: (string) $routerId,
                reasonCode: $reasonCode,
                metadata: [
                    'nas_identifier' => (string) $router->nas_identifier,
                    'radius_secret' => '[REDACTED]',
                    'credential_generation_sha256' => $generationSha,
                    'reconciliation_state' => 'PENDING_RECONCILIATION',
                    'new_grants_held' => true,
                    'runtime_verified' => false,
                    'vpn_public_key_updated' => $vpnPublicKey !== null,
                ],
                request: $request,
            );

            return [
                'router_id' => $routerId,
                'status' => (string) $router->status,
                'vpn_status' => 'PROVISIONED',
                'rotated_at_utc' => $now->toIso8601String(),
                'credential_generation_sha256' => $generationSha,
                'reconciliation_state' => 'PENDING_RECONCILIATION',
                'new_grants_held' => true,
                'execution_order' => CredentialReconciliationCoordinator::ORDER_ROTATE,
                'runtime_verified' => false,
            ];
        });
    }

    /**
     * Revoke authoritative database admission and desired VPN access; live
     * daemon/peer removal remains pending external reconciliation. Preserves
     * session history and does not re-enable obsolete keys.
     *
     * @return array{
     *   router_id: int,
     *   status: string,
     *   vpn_status: string,
     *   revoked_at_utc: string,
     *   credential_generation_sha256: string,
     *   reconciliation_state: string,
     *   new_grants_held: true,
     *   execution_order: list<string>,
     *   runtime_verified: false
     * }
     */
    public function revoke(
        int $routerId,
        int $actorUserId,
        ?string $actorRole,
        string $reasonCode,
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($routerId, $actorUserId, $actorRole, $reasonCode, $request): array {
            $router = DB::table('routers')->where('id', $routerId)->lockForUpdate()->first();
            if (! $router) {
                throw new DomainException('Router not found.');
            }
            DB::table('partners')->where('id', (int) $router->partner_id)->lockForUpdate()->first();
            DB::table('networks')->where('id', (int) $router->network_id)->lockForUpdate()->first();
            DB::table('vpn_tunnels')->where('router_id', $routerId)->lockForUpdate()->first();

            $now = now('UTC');
            // Replace stored secret with an unissued random secret so obsolete secrets can never match
            $scrubbedSecret = bin2hex(random_bytes(24));
            $generationSha = hash('sha256', implode('|', [
                'REVOKE',
                (string) $routerId,
                (string) $router->nas_vpn_ip,
                $now->toIso8601String(),
                hash('sha256', $scrubbedSecret),
            ]));

            DB::table('routers')->where('id', $routerId)->update([
                'radius_secret_encrypted' => Crypt::encryptString($scrubbedSecret),
                'last_radius_contact_utc' => null,
                'last_radius_contact_source' => null,
                'status' => 'REVOKED',
                'updated_at' => $now,
            ]);

            $tunnelUpdated = DB::table('vpn_tunnels')->where('router_id', $routerId)->update([
                'status' => 'REVOKED',
                'public_key' => null,
                'handshake_last_seen_utc' => null,
                'peer_generation_sha256' => null,
                'credential_reconciliation_pending' => true,
                'last_device_return_sequence' => null,
                'updated_at' => $now,
            ]);
            $vpnStatus = $tunnelUpdated > 0
                || DB::table('vpn_tunnels')->where('router_id', $routerId)->where('status', 'REVOKED')->exists()
                ? 'REVOKED'
                : 'UNKNOWN';

            $this->audit->record(
                action: 'router.credentials_revoked',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                partnerId: (int) $router->partner_id,
                targetType: 'router',
                targetId: (string) $routerId,
                reasonCode: $reasonCode,
                metadata: [
                    'nas_identifier' => (string) $router->nas_identifier,
                    'radius_secret' => '[REDACTED]',
                    'credential_generation_sha256' => $generationSha,
                    'reconciliation_state' => 'REVOKED_PENDING_RUNTIME',
                    'new_grants_held' => true,
                    'runtime_verified' => false,
                    'vpn_record_status' => $vpnStatus,
                ],
                request: $request,
            );

            return [
                'router_id' => $routerId,
                'status' => 'REVOKED',
                'vpn_status' => $vpnStatus,
                'revoked_at_utc' => $now->toIso8601String(),
                'credential_generation_sha256' => $generationSha,
                'reconciliation_state' => 'REVOKED_PENDING_RUNTIME',
                'new_grants_held' => true,
                'execution_order' => CredentialReconciliationCoordinator::ORDER_REVOKE,
                'runtime_verified' => false,
            ];
        });
    }
}
