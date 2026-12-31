<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use Throwable;

/**
 * RFC 6238 TOTP Multi-Factor Authentication service with encrypted-at-rest secrets (Step 09.3, A42).
 */
final class TotpMfaService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD_SECONDS = 30;

    private const DIGITS = 6;

    private const PENDING_ENVELOPE_VERSION = 2;

    public function generateSecret(int $length = 32): string
    {
        $secret = '';
        $max = strlen(self::BASE32_ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::BASE32_ALPHABET[random_int(0, $max)];
        }

        return $secret;
    }

    public function encryptSecret(string $plainBase32Secret): string
    {
        return Crypt::encryptString($plainBase32Secret);
    }

    public function decryptSecret(string $encryptedSecret): string
    {
        return Crypt::decryptString($encryptedSecret);
    }

    /**
     * Fail-closed decryption and Base32 validation for an active MFA secret.
     */
    public function tryDecryptValidSecret(?string $encryptedSecret): ?string
    {
        if (! is_string($encryptedSecret) || trim($encryptedSecret) === '') {
            return null;
        }

        try {
            $plain = $this->decryptSecret($encryptedSecret);
            if ($plain === '' || str_starts_with(ltrim($plain), '{')) {
                return null;
            }
            $this->base32Decode($plain);

            return $plain;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Encrypt a pending MFA enrollment challenge bound to a secret version, expiry, and token context.
     */
    public function encryptEnrollmentChallenge(
        string $plainBase32Secret,
        string $challengeId,
        Carbon $expiresAtUtc,
        ?int $tokenId,
        bool $restrictedToken,
    ): string {
        $payload = json_encode([
            'v' => self::PENDING_ENVELOPE_VERSION,
            'secret' => $plainBase32Secret,
            'challenge_id' => $challengeId,
            'expires_at_utc' => $expiresAtUtc->copy()->setTimezone('UTC')->toIso8601String(),
            'token_id' => $tokenId,
            'restricted' => $restrictedToken,
        ], JSON_THROW_ON_ERROR);

        return Crypt::encryptString($payload);
    }

    /**
     * Decrypt a pending MFA enrollment payload (v2 bound envelope or legacy encrypted Base32 secret).
     *
     * @return array{
     *     secret: string,
     *     challenge_id: ?string,
     *     expires_at_utc: ?Carbon,
     *     token_id: ?int,
     *     restricted: bool
     * }|null
     */
    public function decryptPendingEnrollment(?string $encryptedPayload): ?array
    {
        if (! is_string($encryptedPayload) || trim($encryptedPayload) === '') {
            return null;
        }

        try {
            $plain = $this->decryptSecret($encryptedPayload);
        } catch (Throwable) {
            return null;
        }

        if (str_starts_with(ltrim($plain), '{')) {
            try {
                $decoded = json_decode($plain, true, 8, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return null;
            }

            if (! is_array($decoded)
                || ($decoded['v'] ?? null) !== self::PENDING_ENVELOPE_VERSION
                || ! is_string($decoded['secret'] ?? null)
                || ! is_string($decoded['challenge_id'] ?? null)
                || ! is_string($decoded['expires_at_utc'] ?? null)) {
                return null;
            }

            try {
                $this->base32Decode($decoded['secret']);
                $expiresAt = Carbon::parse($decoded['expires_at_utc'], 'UTC');
            } catch (Throwable) {
                return null;
            }

            $tokenId = isset($decoded['token_id']) && is_int($decoded['token_id']) ? $decoded['token_id'] : null;

            return [
                'secret' => $decoded['secret'],
                'challenge_id' => $decoded['challenge_id'],
                'expires_at_utc' => $expiresAt,
                'token_id' => $tokenId,
                'restricted' => (bool) ($decoded['restricted'] ?? false),
            ];
        }

        try {
            $this->base32Decode($plain);
        } catch (Throwable) {
            return null;
        }

        return [
            'secret' => $plain,
            'challenge_id' => null,
            'expires_at_utc' => null,
            'token_id' => null,
            'restricted' => false,
        ];
    }

    public function computeCode(string $base32Secret, ?int $timestamp = null): string
    {
        $ts = $timestamp ?? Carbon::now('UTC')->timestamp;
        $counter = intdiv($ts, self::PERIOD_SECONDS);
        $binarySecret = $this->base32Decode($base32Secret);
        $counterBytes = pack('N*', 0, $counter);
        $hash = hash_hmac('sha1', $counterBytes, $binarySecret, true);
        $offset = ord($hash[19]) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | ((ord($hash[$offset + 3]) & 0xFF))
        );
        $code = $truncated % (10 ** self::DIGITS);

        return str_pad((string) $code, self::DIGITS, '0', STR_PAD_LEFT);
    }

    public function verify(string $base32Secret, string $code, ?int $timestamp = null, int $window = 1): bool
    {
        return $this->verifyAndReturnMatchedStep($base32Secret, $code, null, $timestamp, $window) !== null;
    }

    /**
     * Verify a 6-digit TOTP code and enforce RFC 6238 §5.2 monotonic step replay resistance.
     * Returns the matched time-step counter on success, or null on invalid/replayed codes.
     */
    public function verifyAndReturnMatchedStep(
        string $base32Secret,
        string $code,
        ?int $lastUsedStep = null,
        ?int $timestamp = null,
        int $window = 1,
    ): ?int {
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $ts = $timestamp ?? Carbon::now('UTC')->timestamp;
        $baseStep = intdiv($ts, self::PERIOD_SECONDS);
        for ($offset = -$window; $offset <= $window; $offset++) {
            $candidateStep = $baseStep + $offset;
            if ($candidateStep < 0) {
                continue;
            }
            if ($lastUsedStep !== null && $candidateStep <= $lastUsedStep) {
                continue;
            }
            $expected = $this->computeCode($base32Secret, $candidateStep * self::PERIOD_SECONDS);
            if (hash_equals($expected, $code)) {
                return $candidateStep;
            }
        }

        return null;
    }

    private function base32Decode(string $encoded): string
    {
        $cleaned = strtoupper(str_replace([' ', '-', '='], '', $encoded));
        if ($cleaned === '') {
            throw new InvalidArgumentException('Empty Base32 secret.');
        }

        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        $len = strlen($cleaned);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $cleaned[$i]);
            if ($pos === false) {
                throw new InvalidArgumentException('Invalid Base32 character in MFA secret.');
            }
            $buffer = ($buffer << 5) | $pos;
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }
}
