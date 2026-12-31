<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Routers\Services\HotspotJobCrashRecoveryService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class HotspotJobCrashRecoveryServiceTest extends TestCase
{
    public function test_active_lease_is_never_taken_over_and_expired_lease_is_eligible(): void
    {
        $now = new DateTimeImmutable('2026-12-31T12:00:00Z');

        $active = (object) [
            'status' => 'IN_PROGRESS',
            'lease_expires_at_utc' => '2026-12-31T12:01:30Z',
            'updated_at' => '2026-12-31T11:59:30Z',
        ];
        $resActive = HotspotJobCrashRecoveryService::evaluateOrphanedInProgress($active, $now);
        $this->assertFalse($resActive['eligible_for_reconciliation']);
        $this->assertSame('LEASE_ACTIVE_DO_NOT_TAKEOVER', $resActive['decision']);

        $expired = (object) [
            'status' => 'IN_PROGRESS',
            'lease_expires_at_utc' => '2026-12-31T11:59:59Z',
            'updated_at' => '2026-12-31T11:58:00Z',
        ];
        $resExpired = HotspotJobCrashRecoveryService::evaluateOrphanedInProgress($expired, $now);
        $this->assertTrue($resExpired['eligible_for_reconciliation']);
        $this->assertSame('EXPIRED_LEASE_ORPHANED', $resExpired['decision']);
    }

    public function test_legacy_null_lease_rows_respect_grace_window(): void
    {
        $now = new DateTimeImmutable('2026-12-31T12:00:00Z');

        $recentLegacy = (object) [
            'status' => 'IN_PROGRESS',
            'lease_expires_at_utc' => null,
            'updated_at' => '2026-12-31T11:58:00Z',
        ];
        $this->assertFalse(HotspotJobCrashRecoveryService::isOrphanedInProgressExpired($recentLegacy, $now));

        $oldLegacy = (object) [
            'status' => 'IN_PROGRESS',
            'lease_expires_at_utc' => null,
            'updated_at' => '2026-12-31T11:50:00Z',
        ];
        $resOld = HotspotJobCrashRecoveryService::evaluateOrphanedInProgress($oldLegacy, $now);
        $this->assertTrue($resOld['eligible_for_reconciliation']);
        $this->assertSame('LEGACY_GRACE_ORPHANED', $resOld['decision']);

        $nonInProgress = (object) ['status' => 'RECOVERY_REQUIRED', 'lease_expires_at_utc' => null];
        $this->assertSame('NOT_IN_PROGRESS', HotspotJobCrashRecoveryService::evaluateOrphanedInProgress($nonInProgress, $now)['decision']);
    }
}
