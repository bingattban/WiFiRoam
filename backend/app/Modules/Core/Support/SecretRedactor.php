<?php

declare(strict_types=1);

namespace App\Modules\Core\Support;

final class SecretRedactor
{
    /** @var list<string> */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'secret',
        'token',
        'access_token',
        'authorization',
        'voucher_secret',
        'voucher_code',
        'pin',
        'passphrase',
        'private_key',
        'mfa_secret',
        'cookie',
        'radius_secret',
        'secret_verifier',
        'code_lookup_hash',
        'x-radius-internal-token',
        'x-metrics-scrape-token',
    ];

    /**
     * Recursively redact sensitive keys before writing to logs or audit trails (A38, A42).
     *
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    public static function redact(array $payload): array
    {
        $redacted = [];

        foreach ($payload as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (self::isSensitiveKey($lowerKey)) {
                $redacted[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $redacted[$key] = self::redact($value);
            } else {
                $redacted[$key] = $value;
            }
        }

        return $redacted;
    }

    private static function isSensitiveKey(string $key): bool
    {
        foreach (self::SENSITIVE_KEYS as $needle) {
            if (str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }
}
