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
     * Rotate per-device RADIUS secret and optional VPN peer public key (Phase 10.4, A06).
     * Never returns the plaintext secret — secure delivery happens strictly via connector-script.
     *
     * @return array{router_id: int, status: string, vpn_status: string, rotated_at_utc: string}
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

            if ($vpnPublicKey !== null && (string) $router->routeros_generation === 'V6' && (string) $router->vpn_transport_type === 'WIREGUARD') {
                throw new DomainException('RouterOS v6 does not support WireGuard peer keys.');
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
                    'radius_secret' => $newSecret, // Automatically redacted by SecretRedactor
                    'vpn_public_key_updated' => $vpnPublicKey !== null,
                ],
                request: $request,
            );

            return [
                'router_id' => $routerId,
                'status' => (string) $router->status,
                'vpn_status' => 'PROVISIONED',
                'rotated_at_utc' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * Immediately revoke per-device RADIUS secret and VPN peer access (Phase 10.4, A06).
     *
     * @return array{router_id: int, status: string, vpn_status: string, revoked_at_utc: string}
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

            DB::table('vpn_tunnels')->where('router_id', $routerId)->update([
                'status' => 'REVOKED',
                'public_key' => null,
                'updated_at' => $now,
            ]);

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
                    'radius_secret' => $scrubbedSecret, // Automatically redacted
                ],
                request: $request,
            );

            return [
                'router_id' => $routerId,
                'status' => 'REVOKED',
                'vpn_status' => 'REVOKED',
                'revoked_at_utc' => $now->toIso8601String(),
            ];
        });
    }
}
