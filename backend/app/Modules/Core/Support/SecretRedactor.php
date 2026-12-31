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
        'refresh_token',
        'id_token',
        'authorization',
        'voucher_secret',
        'voucher_code',
        'pin',
        'passphrase',
        'private_key',
        'encryption_key',
        'recovery_key',
        'recovery_code',
        'backup_key',
        'api_key',
        'credential',
        'oauth_state',
        'client_secret',
        'mfa_secret',
        'cookie',
        'radius_secret',
        'secret_verifier',
        'code_lookup_hash',
        'x-radius-internal-token',
        'x-metrics-scrape-token',
        'otp_code',
        'totp_code',
        'provisioning_secret',
        'mail_password',
        'payment_reference',
        'financial_transaction_reference',
        'provider_account',
        'bank_account',
        'iban',
        'card_number',
        'account_number',
        'storage_path',
    ];

    /**
     * Recursively redact sensitive keys before writing to logs or audit trails (A38, A42, Q23-Q29).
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

    /**
     * Redact inline credential/token patterns from free-text error summaries (Step 23.4 / LP-06).
     */
    /** @var list<string> */
    private const EXTRA_TEXT_KEYS = [
        'shared_secret',
        'download_token',
        'hmac',
    ];

    public static function redactText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $keys = array_values(array_unique(array_merge(self::SENSITIVE_KEYS, self::EXTRA_TEXT_KEYS)));
        usort($keys, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $escapedKeys = implode('|', array_map(static fn (string $k): string => preg_quote($k, '/'), $keys));

        $keyValuePattern = '/(["\']?)\b('.$escapedKeys.')\b\1(\s*[=:]\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s,;&}\\]"\']+)/i';

        $bearer = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/-]+=*/i', 'Bearer [REDACTED]', $text);
        $working = is_string($bearer) ? $bearer : $text;

        $sanitized = preg_replace_callback(
            $keyValuePattern,
            static function (array $matches): string {
                $keyQuote = $matches[1];
                $key = $matches[2];
                $sep = $matches[3];
                $val = $matches[4];
                if (($val[0] ?? '') === '"' || ($val[0] ?? '') === "'") {
                    $q = $val[0];

                    return $keyQuote.$key.$keyQuote.$sep.$q.'[REDACTED]'.$q;
                }

                return $keyQuote.$key.$keyQuote.$sep.'[REDACTED]';
            },
            $working,
        );

        return is_string($sanitized) ? $sanitized : $working;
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
