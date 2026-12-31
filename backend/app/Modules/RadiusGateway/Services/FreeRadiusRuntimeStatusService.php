<?php

declare(strict_types=1);

namespace App\Modules\RadiusGateway\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Read-only interpreter for host-worker FreeRADIUS reconciler state.
 * Never touches Docker sockets, never executes privileged reloads, and never
 * promotes a staged file write to runtime_verified=true without matching host evidence.
 */
final class FreeRadiusRuntimeStatusService
{
    /**
     * @return array{
     *   status: string,
     *   runtime_verified: bool,
     *   desired_generation_sha256: ?string,
     *   applied_generation_sha256: ?string,
     *   verified_at_utc: ?string,
     *   last_error_code: ?string
     * }
     */
    public function evaluate(string $desiredSha256, ?string $stateFilePath = null, ?DateTimeInterface $nowUtc = null): array
    {
        $path = $stateFilePath ?? (function_exists('config') ? (string) config('wifi_roam.radius.reconciler_state_file', '') : '');
        if ($path === '' || is_link($path) || ! is_file($path)) {
            return [
                'status' => 'HOST_WORKER_UNCONFIGURED',
                'runtime_verified' => false,
                'desired_generation_sha256' => $desiredSha256,
                'applied_generation_sha256' => null,
                'verified_at_utc' => null,
                'last_error_code' => 'STATE_FILE_MISSING',
            ];
        }

        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return [
                'status' => 'STATE_CORRUPT',
                'runtime_verified' => false,
                'desired_generation_sha256' => $desiredSha256,
                'applied_generation_sha256' => null,
                'verified_at_utc' => null,
                'last_error_code' => 'INVALID_STATE_JSON',
            ];
        }

        $applyState = is_string($decoded['apply_state'] ?? null) ? $decoded['apply_state'] : 'UNKNOWN';
        $appliedSha = is_string($decoded['applied_generation_sha256'] ?? null) ? $decoded['applied_generation_sha256'] : null;
        $verifiedFlag = ($decoded['runtime_verified'] ?? false) === true;
        $verifiedAtRaw = is_string($decoded['verified_at_utc'] ?? null) ? $decoded['verified_at_utc'] : null;
        $lastError = is_string($decoded['last_error_code'] ?? null) ? $decoded['last_error_code'] : null;

        $utc = new DateTimeZone('UTC');
        $now = $nowUtc !== null
            ? DateTimeImmutable::createFromInterface($nowUtc)->setTimezone($utc)
            : new DateTimeImmutable('now', $utc);
        $verifiedAtValid = false;
        if ($verifiedAtRaw !== null) {
            try {
                $parsed = (new DateTimeImmutable($verifiedAtRaw, $utc))->setTimezone($utc);
                $verifiedAtValid = $parsed->getTimestamp() <= ($now->getTimestamp() + 5);
            } catch (\Throwable) {
                $verifiedAtValid = false;
            }
        }

        if ($applyState === 'ROLLBACK_HOLD_ALERT') {
            return [
                'status' => 'ROLLBACK_HOLD_ALERT',
                'runtime_verified' => false,
                'desired_generation_sha256' => $desiredSha256,
                'applied_generation_sha256' => $appliedSha,
                'verified_at_utc' => null,
                'last_error_code' => $lastError ?? 'ROLLBACK_HOLD_ALERT',
            ];
        }

        $generationMatched = $appliedSha !== null && hash_equals($desiredSha256, $appliedSha);
        $runtimeVerified = $applyState === 'VERIFIED' && $verifiedFlag && $generationMatched && $verifiedAtValid;

        $status = $runtimeVerified
            ? 'VERIFIED'
            : ($applyState === 'VERIFIED' && ! $generationMatched ? 'GENERATION_DRIFT' : $applyState);

        return [
            'status' => $status,
            'runtime_verified' => $runtimeVerified,
            'desired_generation_sha256' => $desiredSha256,
            'applied_generation_sha256' => $appliedSha,
            'verified_at_utc' => $runtimeVerified ? $verifiedAtRaw : null,
            'last_error_code' => $lastError,
        ];
    }
}
