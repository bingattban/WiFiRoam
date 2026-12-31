<?php

declare(strict_types=1);

namespace App\Modules\Routers\Services;

use DomainException;

/**
 * Bounded canary-first rollout and stop-on-failure policy for HotSpot batch publishing (Step 014).
 */
final class HotspotRolloutPolicy
{
    public const DEFAULT_MAX_BATCH_PROFILES = 25;

    public const MAX_ALLOWED_BATCH_PROFILES = 100;

    public const MAX_CONCURRENT_DEPLOYMENTS = 1;

    /**
     * Validate and normalize an ordered list of target HotSpot profile IDs.
     * Rejects empty lists, non-positive IDs, duplicates, and batches exceeding the configured cap.
     *
     * @param  list<mixed>  $profileIds
     * @return list<int>
     */
    public static function validateAndNormalizeTargets(array $profileIds, ?int $maxBatch = null): array
    {
        $cap = $maxBatch ?? (function_exists('config')
            ? (int) config('wifi_roam.hotspot_management.max_batch_profiles', self::DEFAULT_MAX_BATCH_PROFILES)
            : self::DEFAULT_MAX_BATCH_PROFILES);
        $cap = max(1, min(self::MAX_ALLOWED_BATCH_PROFILES, $cap));

        if ($profileIds === []) {
            throw new DomainException('BATCH_EMPTY_TARGETS: At least one authorized HotSpot profile ID is required.');
        }

        if (count($profileIds) > $cap) {
            throw new DomainException("BATCH_SIZE_LIMIT_EXCEEDED: Batch target count exceeds maximum allowed cap of {$cap}.");
        }

        $normalized = [];
        $seen = [];
        foreach ($profileIds as $rawId) {
            if (! is_int($rawId) && ! (is_string($rawId) && ctype_digit($rawId))) {
                throw new DomainException('INVALID_BATCH_PROFILE_ID: All target profile IDs must be positive integers.');
            }
            $id = (int) $rawId;
            if ($id <= 0) {
                throw new DomainException('INVALID_BATCH_PROFILE_ID: Target profile IDs must be strictly positive.');
            }
            if (isset($seen[$id])) {
                throw new DomainException("DUPLICATE_BATCH_PROFILE_IDS: Profile #{$id} appears more than once in the batch.");
            }
            $seen[$id] = true;
            $normalized[] = $id;
        }

        return $normalized;
    }

    /**
     * Any non-verified target outcome (failure, pending verification, recovery required, or blocked)
     * MUST immediately halt scheduling of subsequent targets in the rollout.
     */
    public static function shouldHaltRemainingTargets(string $targetStatus): bool
    {
        return strtoupper(trim($targetStatus)) !== 'INSTALLED_AND_VERIFIED';
    }

    /**
     * Determine the explicit halted status for subsequent unexecuted targets.
     */
    public static function haltedTargetStatus(bool $haltedAtCanary, ?string $triggerStatus): string
    {
        $isPending = strtoupper((string) $triggerStatus) === 'AWAITING_VERIFICATION';
        if ($haltedAtCanary) {
            return $isPending ? 'HALTED_CANARY_PENDING' : 'HALTED_CANARY_FAILED';
        }

        return $isPending ? 'HALTED_AFTER_TARGET_PENDING' : 'HALTED_AFTER_TARGET_FAILURE';
    }
}
