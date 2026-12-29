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
    public static function redactText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $patterns = [
            '/(password|passphrase|radius_secret|shared_secret|client_secret|secret|x-radius-internal-token|x-metrics-scrape-token|access_token|refresh_token|download_token|token|api_key|authorization|hmac|totp_code|provisioning_secret)\s*([=:])\s*([^\s&;,"\']+)/i' => '$1$2[REDACTED]',
            '/Bearer\s+[A-Za-z0-9._~+\/-]+=*/i' => 'Bearer [REDACTED]',
        ];

        $sanitized = $text;
        foreach ($patterns as $pattern => $replacement) {
            $result = preg_replace($pattern, $replacement, $sanitized);
            if (is_string($result)) {
                $sanitized = $result;
            }
        }

        return $sanitized;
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
