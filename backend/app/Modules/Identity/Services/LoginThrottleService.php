<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * R-005 (Step 02): Progressive bounded login backoff with obfuscated canonical identifier,
 * pair (identifier+IP), and CGNAT-tolerant IP aggregate buckets.
 *
 * - Stores only HMAC-SHA256 digests as cache keys (never raw email/username PII or passwords).
 * - Pair bucket catches single-IP brute force quickly (default threshold: 5 failures, max 300s).
 * - Identifier aggregate bucket catches distributed stuffing without permanent DoS lockout (threshold: 10, max 300s).
 * - IP aggregate bucket catches password spraying while tolerating shared CGNAT IPs (threshold: 30, max 120s).
 */
final class LoginThrottleService
{
    public function canonicalize(?string $email, ?string $username): string
    {
        $raw = $username !== null && trim($username) !== ''
            ? $username
            : ($email ?? '');

        return strtolower(trim($raw));
    }

    public function identifierHashPrefix(string $canonicalIdentifier): string
    {
        return substr($this->digest('login-id:'.$canonicalIdentifier), 0, 16);
    }

    public function retryAfterSeconds(string $canonicalIdentifier, string $ip): int
    {
        $now = Carbon::now('UTC')->getTimestamp();

        $pairBlockedUntil = $this->blockedUntil($this->pairKey($canonicalIdentifier, $ip));
        $idBlockedUntil = $this->blockedUntil($this->identifierKey($canonicalIdentifier));
        $ipBlockedUntil = $this->blockedUntil($this->ipKey($ip));

        $maxBlockedUntil = max($pairBlockedUntil, $idBlockedUntil, $ipBlockedUntil);

        return max(0, $maxBlockedUntil - $now);
    }

    /**
     * User-scoped retry check (pair + identifier buckets only, excluding the shared IP spray bucket)
     * so other users' failed logins behind a shared CGNAT IP cannot block an authenticated user's MFA confirmation.
     */
    public function retryAfterUserScopedSeconds(string $canonicalIdentifier, string $ip): int
    {
        $now = Carbon::now('UTC')->getTimestamp();

        $pairBlockedUntil = $this->blockedUntil($this->pairKey($canonicalIdentifier, $ip));
        $idBlockedUntil = $this->blockedUntil($this->identifierKey($canonicalIdentifier));

        return max(0, max($pairBlockedUntil, $idBlockedUntil) - $now);
    }

    /**
     * Record a user-scoped failure (pair + identifier buckets only, excluding the shared IP bucket).
     */
    public function recordUserScopedFailure(string $canonicalIdentifier, string $ip): int
    {
        $decaySeconds = $this->intConfig('decay_seconds', 900);
        $baseBackoff = $this->intConfig('base_backoff_seconds', 5);

        $pairDelay = $this->incrementAndComputeBackoff(
            key: $this->pairKey($canonicalIdentifier, $ip),
            threshold: $this->intConfig('pair_threshold', 5),
            baseSeconds: $baseBackoff,
            maxSeconds: $this->intConfig('max_pair_backoff_seconds', 300),
            decaySeconds: $decaySeconds,
        );

        $idDelay = $this->incrementAndComputeBackoff(
            key: $this->identifierKey($canonicalIdentifier),
            threshold: $this->intConfig('identifier_threshold', 10),
            baseSeconds: $baseBackoff,
            maxSeconds: $this->intConfig('max_identifier_backoff_seconds', 300),
            decaySeconds: $decaySeconds,
        );

        return max($pairDelay, $idDelay);
    }

    /**
     * Record a failed authentication attempt (invalid password, unknown account, inactive account, or invalid MFA)
     * and return the resulting retry-after delay in seconds (0 if below all thresholds).
     */
    public function recordFailure(string $canonicalIdentifier, string $ip): int
    {
        $decaySeconds = $this->intConfig('decay_seconds', 900);
        $baseBackoff = $this->intConfig('base_backoff_seconds', 5);

        $pairDelay = $this->incrementAndComputeBackoff(
            key: $this->pairKey($canonicalIdentifier, $ip),
            threshold: $this->intConfig('pair_threshold', 5),
            baseSeconds: $baseBackoff,
            maxSeconds: $this->intConfig('max_pair_backoff_seconds', 300),
            decaySeconds: $decaySeconds,
        );

        $idDelay = $this->incrementAndComputeBackoff(
            key: $this->identifierKey($canonicalIdentifier),
            threshold: $this->intConfig('identifier_threshold', 10),
            baseSeconds: $baseBackoff,
            maxSeconds: $this->intConfig('max_identifier_backoff_seconds', 300),
            decaySeconds: $decaySeconds,
        );

        $ipDelay = $this->incrementAndComputeBackoff(
            key: $this->ipKey($ip),
            threshold: $this->intConfig('ip_threshold', 30),
            baseSeconds: $baseBackoff,
            maxSeconds: $this->intConfig('max_ip_backoff_seconds', 120),
            decaySeconds: $decaySeconds,
        );

        return max($pairDelay, $idDelay, $ipDelay);
    }

    /**
     * Clear identifier-scoped failure counters after a fully authorized login.
     * The IP aggregate bucket is intentionally not wiped so a single valid login cannot reset an active spray attack.
     */
    public function clearOnSuccess(string $canonicalIdentifier, string $ip): void
    {
        foreach ([$this->pairKey($canonicalIdentifier, $ip), $this->identifierKey($canonicalIdentifier)] as $key) {
            Cache::lock($key.':lock', 10)->block(3, static function () use ($key): void {
                Cache::forget($key);
            });
        }
    }

    /**
     * After an authorized ownership review, invalidate all identifier/IP pair
     * buckets for this account without clearing the shared IP spray bucket.
     */
    public function resetReviewedIdentifier(string $canonicalIdentifier): void
    {
        // A persistent generation prevents old pair keys from becoming active again.
        $generationKey = 'auth_login_throttle:generation:'.$this->digest('login-id:'.$canonicalIdentifier);
        if (! Cache::forever($generationKey, bin2hex(random_bytes(16)))) {
            throw new DomainException('Unable to reset reviewed login failure state.');
        }
    }

    private function incrementAndComputeBackoff(
        string $key,
        int $threshold,
        int $baseSeconds,
        int $maxSeconds,
        int $decaySeconds,
    ): int {
        // A lock on the shared cache serializes read/modify/write across API workers.
        // Lock/write failures propagate rather than silently allowing uncounted logins.
        return Cache::lock($key.':lock', 10)->block(3, function () use ($key, $threshold, $baseSeconds, $maxSeconds, $decaySeconds): int {
            $now = Carbon::now('UTC')->getTimestamp();
            $state = $this->readState($key, $now);

            $attempts = $state['attempts'] + 1;
            $blockedUntil = $state['blocked_until'];
            $backoffSeconds = 0;

            if ($attempts >= $threshold) {
                $exponent = min(10, $attempts - $threshold);
                $backoffSeconds = min($maxSeconds, $baseSeconds * (1 << $exponent));
                $blockedUntil = max($blockedUntil, $now + $backoffSeconds);
            }

            $ttl = max($decaySeconds, ($blockedUntil - $now) + 60);
            if (! Cache::put($key, [
                'attempts' => $attempts,
                'blocked_until' => $blockedUntil,
                'window_expires_at' => $now + $decaySeconds,
            ], $ttl)) {
                throw new DomainException('Unable to persist login failure state.');
            }

            return $backoffSeconds;
        });
    }

    private function blockedUntil(string $key): int
    {
        $now = Carbon::now('UTC')->getTimestamp();
        $state = $this->readState($key, $now);

        return $state['blocked_until'];
    }

    /**
     * @return array{attempts: int, blocked_until: int, window_expires_at: int}
     */
    private function readState(string $key, int $now): array
    {
        $raw = Cache::get($key);
        if (! is_array($raw)) {
            return ['attempts' => 0, 'blocked_until' => 0, 'window_expires_at' => 0];
        }

        $windowExpiresAt = (int) ($raw['window_expires_at'] ?? 0);
        $blockedUntil = (int) ($raw['blocked_until'] ?? 0);

        if ($windowExpiresAt > 0 && $now >= $windowExpiresAt && $now >= $blockedUntil) {
            // Read-only expiry avoids deleting a newer value written concurrently.
            return ['attempts' => 0, 'blocked_until' => 0, 'window_expires_at' => 0];
        }

        return [
            'attempts' => max(0, (int) ($raw['attempts'] ?? 0)),
            'blocked_until' => $blockedUntil,
            'window_expires_at' => $windowExpiresAt,
        ];
    }

    private function pairKey(string $canonicalIdentifier, string $ip): string
    {
        return 'auth_login_throttle:pair:'.$this->digest('login-pair:'.$canonicalIdentifier.'|'.$ip.$this->generationSuffix($canonicalIdentifier));
    }

    private function identifierKey(string $canonicalIdentifier): string
    {
        return 'auth_login_throttle:id:'.$this->digest('login-id:'.$canonicalIdentifier.$this->generationSuffix($canonicalIdentifier));
    }

    private function generationSuffix(string $canonicalIdentifier): string
    {
        $generation = Cache::get('auth_login_throttle:generation:'.$this->digest('login-id:'.$canonicalIdentifier));

        return is_string($generation) ? '|'.$generation : '';
    }

    private function ipKey(string $ip): string
    {
        return 'auth_login_throttle:ip:'.$this->digest('login-ip:'.$ip);
    }

    private function digest(string $value): string
    {
        $appKey = (string) config('app.key', '');
        $secret = $appKey !== '' ? $appKey : 'wifi-roam-login-throttle';

        return hash_hmac('sha256', $value, $secret);
    }

    private function intConfig(string $key, int $default): int
    {
        return max(1, (int) config('wifi_roam.login_throttle.'.$key, $default));
    }
}
