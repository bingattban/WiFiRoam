<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Services;

use App\Modules\Core\ValueObjects\ByteQuantity;
use DomainException;

final class MikrotikAttributeMapper
{
    private const SUPPORTED_GENERATIONS = ['V6', 'V7'];

    public const APPROVED_INTERIM_INTERVAL_SECONDS = 300;

    public const SUPPORTED_AUTH_METHODS = ['PAP'];

    public const UNSUPPORTED_AUTH_METHODS = ['CHAP', 'MS-CHAP', 'MS-CHAPv2', 'EAP'];

    /**
     * Map an approved session quota grant to validated MikroTik RADIUS reply attributes (Phase 15.3, A09, A17, OD-20261220 [N]/[O]).
     * Never strips data/time bounds or emits unsupported attributes.
     * Enforces 300-second (5-minute) Acct-Interim-Interval and distinguishes unlimited_speed from unlimited data.
     *
     * @return array{
     *     Session-Timeout: int,
     *     Acct-Interim-Interval: int,
     *     Mikrotik-Total-Limit: int,
     *     Mikrotik-Total-Limit-Gigawords: int,
     *     Mikrotik-Rate-Limit?: string,
     *     Class: string
     * }
     */
    public function mapGrant(
        string $routerOsGeneration,
        int $allocatedBytes,
        int $sessionTimeoutSeconds,
        int $rateLimitUpKbps,
        int $rateLimitDownKbps,
        string $classToken,
        bool $unlimitedSpeed = false,
    ): array {
        $generation = strtoupper($routerOsGeneration);
        if (! in_array($generation, self::SUPPORTED_GENERATIONS, true)) {
            throw new DomainException("Unsupported RouterOS generation for RADIUS mapping: {$routerOsGeneration}");
        }

        if ($allocatedBytes <= 0 || $sessionTimeoutSeconds <= 0) {
            throw new DomainException('Approved session grant must have strictly positive byte and time bounds.');
        }

        if (! $unlimitedSpeed && ($rateLimitUpKbps <= 0 || $rateLimitDownKbps <= 0)) {
            throw new DomainException('Rate limit bounds must be strictly positive unless unlimited_speed is explicitly configured.');
        }

        $split = (new ByteQuantity($allocatedBytes))->splitForMikrotik64Bit();
        // Owner decision N is fixed at 300 seconds on both generations.
        $attributes = [
            'Session-Timeout' => $sessionTimeoutSeconds,
            'Acct-Interim-Interval' => self::APPROVED_INTERIM_INTERVAL_SECONDS,
            'Mikrotik-Total-Limit' => $split['low_octets'],
            'Mikrotik-Total-Limit-Gigawords' => $split['gigawords'],
            'Class' => $classToken,
        ];

        if (! $unlimitedSpeed) {
            $attributes['Mikrotik-Rate-Limit'] = "{$rateLimitUpKbps}k/{$rateLimitDownKbps}k";
        }

        return $attributes;
    }

    /**
     * Report supported attribute capabilities and hardware qualification status for a RouterOS generation.
     *
     * @return array<string, mixed>
     */
    public function capabilityState(string $routerOsGeneration): array
    {
        $generation = strtoupper($routerOsGeneration);
        if (! in_array($generation, self::SUPPORTED_GENERATIONS, true)) {
            throw new DomainException("Unsupported RouterOS generation: {$routerOsGeneration}");
        }

        return [
            'routeros_generation' => $generation,
            'supported_auth_methods' => self::SUPPORTED_AUTH_METHODS,
            'unsupported_auth_methods' => self::UNSUPPORTED_AUTH_METHODS,
            'supported_attributes' => [
                'Session-Timeout',
                'Acct-Interim-Interval',
                'Mikrotik-Total-Limit',
                'Mikrotik-Total-Limit-Gigawords',
                'Mikrotik-Rate-Limit',
                'Class',
            ],
            'interim_update_seconds' => self::APPROVED_INTERIM_INTERVAL_SECONDS,
            'supports_64bit_gigawords' => true,
            'supports_unlimited_speed_flag' => true,
            'physical_hardware_verified' => false,
            'pending_qualification_phase' => 'Phase 28 (Physical MikroTik RouterOS v6/v7 Field Verification)',
        ];
    }
}
