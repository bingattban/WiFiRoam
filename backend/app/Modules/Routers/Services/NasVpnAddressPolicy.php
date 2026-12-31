<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

/** Approved control-plane allocation; never use the subscriber or WAN address. */
final class NasVpnAddressPolicy
{
    public const CENTRAL_IP = '10.250.0.1';

    public static function isAssignable(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && str_starts_with($ip, '10.250.')
            && ! in_array($ip, ['10.250.0.0', self::CENTRAL_IP, '10.250.255.255'], true);
    }
}
