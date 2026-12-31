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
     * Never returns plaintext or claims that the live RADIUS/VPN services were updated.
     *
     * @return array{router_id: int, status: string, vpn_status: string, rotated_at_utc: string, runtime_verified: false}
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

            $tunnel = DB::table('vpn_tunnels')->where('router_id', $routerId)->lockForUpdate()->first();
            if (! NasVpnAddressPolicy::isAssignable((string) $router->nas_vpn_ip)
                || ! $tunnel || (string) $tunnel->tunnel_subnet_ip !== (string) $router->nas_vpn_ip
                || ! in_array((string) $tunnel->status, DeviceAvailabilityService::ADMITTED_TUNNEL_STATES, true)) {
                throw new DomainException('Router VPN provisioning is inconsistent; resolve it before credential rotation.');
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

            DB::table('routers')->where('id', $routerId)->update([
                'radius_secret_encrypted' => Crypt::encryptString($newSecret),
                'last_radius_contact_utc' => null,
                'last_radius_contact_source' => null,
                'updated_at' => $now,
            ]);

            $tunnelUpdate = [
                'status' => 'PROVISIONED',
                'handshake_last_seen_utc' => null,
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
                'runtime_verified' => false,
            ];
        });
    }

    /**
     * Revoke authoritative database admission and desired VPN access; live
     * daemon/peer removal remains pending external reconciliation.
     *
     * @return array{router_id: int, status: string, vpn_status: string, revoked_at_utc: string, runtime_verified: false}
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

            $now = now('UTC');
            // Replace stored secret with an unissued random secret so obsolete secrets can never match
            $scrubbedSecret = bin2hex(random_bytes(24));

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
                'runtime_verified' => false,
            ];
        });
    }
}
