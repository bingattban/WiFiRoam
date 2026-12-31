<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Roaming\Services\SafeHandoverService;
use App\Modules\Roaming\Services\SessionLifecycleRecoveryService;
use App\Modules\Roaming\Services\SessionStateMachine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

/**
 * Step 010: Unified Quota Handover, Replay, and Conservative Recovery Invariants.
 * Runs against real MariaDB 10.11.19/InnoDB in CI.
 */
final class ConcurrentQuotaHandoverReplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_two_nas_handover_duplicate_stop_replay_and_uncertain_never_auto_released(): void
    {
        $partnerA = SyntheticRoamingFixtures::createPartner('S10-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('S10-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-S10-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-S10-B');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-s10-a', '10.250.20.1', 'V7');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-s10-b', '10.250.20.2', 'V7');

        $versionId = SyntheticRoamingFixtures::createPackageVariant('PKG-S10', 'EQUAL_CREDENTIALS', 2_000_000_000, 7200, 86400);
        $voucher = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);
        $handover = app(SafeHandoverService::class);
        $recovery = app(SessionLifecycleRecoveryService::class);

        // 1. Authorize on NAS A -> reserve full remaining quota
        $authA = $roaming->authorize('nas-s10-a', $voucher['username'], $voucher['username'], 'sess-s10-a', null, '10.250.20.1');
        $this->assertSame('ACCEPT', $authA['decision']);
        $classToken = (string) $authA['reply_attributes']['Class'];

        // 2. Concurrent / competing authorize on NAS B while NAS A is active -> REJECT (triggers CoA disconnect, no double spend)
        $authB = $roaming->authorize('nas-s10-b', $voucher['username'], $voucher['username'], 'sess-s10-b', null, '10.250.20.2');
        $this->assertSame('REJECT', $authB['decision']);

        // 3. Duplicate Stop replay on NAS A -> exact byte deduction once, zero duplicate billing
        $stop1 = $accounting->ingest('nas-s10-a', 'sess-s10-a', 'Stop', 500_000_000, 0, 0, 0, 300, $classToken, 'User-Request', null, '10.250.20.1');
        $stop2 = $accounting->ingest('nas-s10-a', 'sess-s10-a', 'Stop', 500_000_000, 0, 0, 0, 300, $classToken, 'User-Request', null, '10.250.20.1');
        $this->assertTrue($stop1['accepted']);
        $this->assertTrue($stop2['deduplicated']);
        $this->assertSame(500_000_000, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'));

        // 4. Now NAS B is granted exact remaining quota (1.5 GB)
        $authB2 = $roaming->authorize('nas-s10-b', $voucher['username'], $voucher['username'], 'sess-s10-b2', null, '10.250.20.2');
        $this->assertSame('ACCEPT', $authB2['decision']);
        $this->assertSame(1_500_000_000, (int) $authB2['reply_attributes']['Mikrotik-Total-Limit']);

        // 5. Administrative disconnect (canonical lock order) + CoA TIMEOUT -> locks UNCERTAIN, time sweep never releases it
        $sessionBId = (int) DB::table('roaming_sessions')->where('acct_session_id', 'sess-s10-b2')->value('id');
        $actor = User::factory()->create();
        $dc = $recovery->requestAdministrativeDisconnect($sessionBId, (int) $actor->id, 'OPERATOR_TEST_DISCONNECT');
        $timeout = $handover->recordDisconnectResult($dc['coa_request_id'], 'TIMEOUT');
        $this->assertSame(SessionStateMachine::STATE_UNCERTAIN, $timeout['session_state']);
        $this->assertFalse($timeout['quota_released']);

        // Sweep cannot clear UNCERTAIN on time alone; competing authorize must remain rejected
        $recovery->sweepExpiredAndStaleSessions(0, 0);
        $blocked = $roaming->authorize('nas-s10-a', $voucher['username'], $voucher['username'], 'sess-s10-a2', null, '10.250.20.1');
        $this->assertSame('REJECT', $blocked['decision']);
        $this->assertSame('UNCERTAIN_RESERVATION_LOCKED', $blocked['reason_code']);
    }
}
