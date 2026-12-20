<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

/**
 * RFC 6238 TOTP Multi-Factor Authentication service with encrypted-at-rest secrets (Step 09.3, A42).
 */
final class TotpMfaService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD_SECONDS = 30;

    private const DIGITS = 6;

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

    public function computeCode(string $base32Secret, ?int $timestamp = null): string
    {
        $ts = $timestamp ?? time();
        $counter = intdiv($ts, self::PERIOD_SECONDS);
        $binarySecret = $this->base32Decode($base32Secret);
        $counterBytes = pack('N*', 0, $counter);
        $hash = hash_hmac('sha1', $counterBytes, $binarySecret, true);
        $offset = ord($hash[19]) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        );
        $code = $truncated % (10 ** self::DIGITS);

        return str_pad((string) $code, self::DIGITS, '0', STR_PAD_LEFT);
    }

    public function verify(string $base32Secret, string $code, ?int $timestamp = null, int $window = 1): bool
    {
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $ts = $timestamp ?? time();
        for ($step = -$window; $step <= $window; $step++) {
            $expected = $this->computeCode($base32Secret, $ts + ($step * self::PERIOD_SECONDS));
            if (hash_equals($expected, $code)) {
                return true;
            }
        }

        return false;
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
