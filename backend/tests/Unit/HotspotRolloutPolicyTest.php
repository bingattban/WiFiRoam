<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Routers\Services\HotspotRolloutPolicy;
use DomainException;
use PHPUnit\Framework\TestCase;

final class HotspotRolloutPolicyTest extends TestCase
{
    public function test_enforces_batch_cap_and_rejects_duplicates_and_invalid_ids(): void
    {
        $this->assertSame([10, 20, 30], HotspotRolloutPolicy::validateAndNormalizeTargets([10, 20, 30], 5));

        foreach ([
            ['empty', [], 5],
            ['exceeds_cap', [1, 2, 3, 4], 3],
            ['duplicate', [1, 2, 1], 5],
            ['zero_id', [0, 2], 5],
            ['negative_id', [-1], 5],
        ] as [$label, $ids, $cap]) {
            try {
                HotspotRolloutPolicy::validateAndNormalizeTargets($ids, $cap);
                $this->fail("Expected DomainException for {$label}");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_stop_on_failure_and_pending_halts_remaining_targets(): void
    {
        $this->assertFalse(HotspotRolloutPolicy::shouldHaltRemainingTargets('INSTALLED_AND_VERIFIED'));
        foreach (['AWAITING_VERIFICATION', 'FAILED', 'RECOVERY_REQUIRED', 'IN_PROGRESS', 'SKIPPED_OR_BLOCKED'] as $st) {
            $this->assertTrue(HotspotRolloutPolicy::shouldHaltRemainingTargets($st));
        }

        $this->assertSame('HALTED_CANARY_PENDING', HotspotRolloutPolicy::haltedTargetStatus(true, 'AWAITING_VERIFICATION'));
        $this->assertSame('HALTED_CANARY_FAILED', HotspotRolloutPolicy::haltedTargetStatus(true, 'FAILED'));
        $this->assertSame('HALTED_AFTER_TARGET_PENDING', HotspotRolloutPolicy::haltedTargetStatus(false, 'AWAITING_VERIFICATION'));
        $this->assertSame('HALTED_AFTER_TARGET_FAILURE', HotspotRolloutPolicy::haltedTargetStatus(false, 'RECOVERY_REQUIRED'));
    }
}
