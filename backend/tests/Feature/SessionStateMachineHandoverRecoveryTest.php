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
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class SessionStateMachineHandoverRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    /**
     * @return array{
     *   partner_a_id: int,
     *   router_a_id: int,
     *   router_a_nas: string,
     *   router_b_id: int,
     *   router_b_nas: string,
     *   voucher_id: int,
     *   voucher_code: string
     * }
     */
    private function createRoamingFixture(int $dataLimitBytes = 1_000_000_000, int $timeLimitSeconds = 7200): array
    {
        $partnerA = SyntheticRoamingFixtures::createPartner('S13-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('S13-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-S13-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-S13-B');
        $routerA = SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-s13-a', '10.99.13.1');
        $routerB = SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-s13-b', '10.99.13.2');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-S13-1GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: $dataLimitBytes,
            timeLimitSeconds: $timeLimitSeconds,
            validityDurationSeconds: 86400,
        );

        $generator = app(VoucherGeneratorService::class);
        $batch = $generator->generateBatch(
            packageVersionId: $versionId,
            fundingType: 'COMMERCIAL_PREPAID',
            quantity: 1,
            markAsSold: true,
        );

        $voucher = $batch['vouchers'][0];

        return [
            'partner_a_id' => $partnerA,
            'router_a_id' => $routerA,
            'router_a_nas' => 'nas-s13-a',
            'router_b_id' => $routerB,
            'router_b_nas' => 'nas-s13-b',
            'voucher_id' => $voucher['id'],
            'voucher_code' => $voucher['username'],
        ];
    }

    public function test_session_state_machine_enforces_transitions_and_blocks_reopening_on_out_of_order_reports(): void
    {
        $fixture = $this->createRoamingFixture();

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);
        $stateMachine = app(SessionStateMachine::class);

        $auth = $roaming->authorize($fixture['router_a_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-sm-01');
        $this->assertSame('ACCEPT', $auth['decision']);
        $sessionId = (int) $auth['session_id'];
        $classToken = (string) $auth['reply_attributes']['Class'];

        // Initial transition persisted
        $initialTransition = DB::table('session_state_transitions')
            ->where('roaming_session_id', $sessionId)
            ->orderBy('id')
            ->first();
        $this->assertNotNull($initialTransition);
        $this->assertNull($initialTransition->from_state);
        $this->assertSame('ACTIVE', $initialTransition->to_state);
        $this->assertSame('ACTIVE', $initialTransition->reservation_state);

        // Interim-Update arrives BEFORE delayed Start (out-of-order Start/Interim)
        $interim = $accounting->ingest(
            nasIdentifier: $fixture['router_a_nas'],
            acctSessionId: 'sess-sm-01',
            statusType: 'Interim-Update',
            inputOctets: 40_000_000,
            inputGigawords: 0,
            outputOctets: 60_000_000,
            outputGigawords: 0,
            sessionTimeSeconds: 180,
            classToken: $classToken,
        );
        $this->assertSame(100_000_000, $interim['delta_bytes']);

        $lateStart = $accounting->ingest(
            nasIdentifier: $fixture['router_a_nas'],
            acctSessionId: 'sess-sm-01',
            statusType: 'Start',
            inputOctets: 0,
            inputGigawords: 0,
            outputOctets: 0,
            outputGigawords: 0,
            sessionTimeSeconds: 0,
            classToken: $classToken,
        );
        $this->assertSame(0, $lateStart['delta_bytes']);
        $this->assertSame('ANOMALY_COUNTER_REGRESSION', $lateStart['anomaly_flag']);
        $this->assertSame('ACTIVE', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));

        // Valid transition ACTIVE -> STALE -> ACTIVE (via fresh monotonic Interim-Update)
        $stateMachine->transition($sessionId, SessionStateMachine::STATE_STALE, 'TEST_STALE_SIM');
        $this->assertSame('STALE', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));

        $freshInterim = $accounting->ingest(
            nasIdentifier: $fixture['router_a_nas'],
            acctSessionId: 'sess-sm-01',
            statusType: 'Interim-Update',
            inputOctets: 50_000_000,
            inputGigawords: 0,
            outputOctets: 100_000_000,
            outputGigawords: 0,
            sessionTimeSeconds: 240,
            classToken: $classToken,
        );
        $this->assertSame(50_000_000, $freshInterim['delta_bytes']);
        $this->assertSame('ACTIVE', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));

        // Stop closes session -> CLOSED_VERIFIED
        $accounting->ingest(
            nasIdentifier: $fixture['router_a_nas'],
            acctSessionId: 'sess-sm-01',
            statusType: 'Stop',
            inputOctets: 60_000_000,
            inputGigawords: 0,
            outputOctets: 140_000_000,
            outputGigawords: 0,
            sessionTimeSeconds: 300,
            classToken: $classToken,
            terminateCause: 'User-Request',
        );
        $this->assertSame('CLOSED_VERIFIED', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));

        // Illegal transition: closed session can NEVER reopen
        try {
            $stateMachine->transition($sessionId, SessionStateMachine::STATE_ACTIVE, 'ILLEGAL_REOPEN');
            $this->fail('Expected DomainException when reopening CLOSED_VERIFIED session.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Illegal session state transition', $e->getMessage());
        }

        // Duplicate/older Interim arriving after Stop cannot reopen session
        $lateAfterClose = $accounting->ingest(
            nasIdentifier: $fixture['router_a_nas'],
            acctSessionId: 'sess-sm-01',
            statusType: 'Interim-Update',
            inputOctets: 55_000_000,
            inputGigawords: 0,
            outputOctets: 110_000_000,
            outputGigawords: 0,
            sessionTimeSeconds: 250,
            classToken: $classToken,
        );
        $this->assertSame('LATE_AFTER_CLOSE', $lateAfterClose['anomaly_flag']);
        $this->assertSame('CLOSED_VERIFIED', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));
    }

    public function test_safe_handover_requires_verified_stop_after_disconnect_ack_and_locks_on_disconnect_timeout(): void
    {
        $fixture = $this->createRoamingFixture();

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);
        $handover = app(SafeHandoverService::class);

        // 1. Active session on Router A
        $authA = $roaming->authorize($fixture['router_a_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-ho-A');
        $this->assertSame('ACCEPT', $authA['decision']);
        $sessionAId = (int) $authA['session_id'];
        $classA = (string) $authA['reply_attributes']['Class'];

        // 2. Initiate handover to Router B -> requests CoA Disconnect, blocks target authorization
        $ho = $handover->initiateHandover($fixture['voucher_id'], $fixture['router_b_id']);
        $this->assertSame('DISCONNECT_REQUESTED', $ho['status']);
        $this->assertFalse($ho['can_authorize_target']);
        $coaId = (int) $ho['coa_request_id'];

        // Competing authorize on B MUST be rejected while closure is pending
        $rejectBeforeAck = $roaming->authorize($fixture['router_b_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-ho-B');
        $this->assertSame('REJECT', $rejectBeforeAck['decision']);
        $this->assertSame('HANDOVER_CLOSURE_PENDING', $rejectBeforeAck['reason_code']);

        // 3. Disconnect ACK alone is NOT final counter evidence -> B MUST still be rejected!
        $ackResult = $handover->recordDisconnectResult($coaId, 'ACK');
        $this->assertSame('ACK', $ackResult['coa_status']);
        $this->assertFalse($ackResult['quota_released']);
        $this->assertSame('AWAITING_ACCOUNTING_STOP', $ackResult['reason_code']);

        $rejectAfterAck = $roaming->authorize($fixture['router_b_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-ho-B');
        $this->assertSame('REJECT', $rejectAfterAck['decision']);
        $this->assertSame('HANDOVER_CLOSURE_PENDING', $rejectAfterAck['reason_code']);

        // 4. Verified Accounting Stop arrives for A -> closes A and releases exact remaining quota
        $accounting->ingest(
            nasIdentifier: $fixture['router_a_nas'],
            acctSessionId: 'sess-ho-A',
            statusType: 'Stop',
            inputOctets: 100_000_000,
            inputGigawords: 0,
            outputOctets: 200_000_000,
            outputGigawords: 0,
            sessionTimeSeconds: 300,
            classToken: $classA,
            terminateCause: 'Admin-Reset',
        );

        // 5. Router B now authorizes cleanly with exact remaining 700MB (no overlap)
        $authB = $roaming->authorize($fixture['router_b_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-ho-B');
        $this->assertSame('ACCEPT', $authB['decision']);
        $this->assertSame(700_000_000, $authB['reply_attributes']['Mikrotik-Total-Limit']);
        $this->assertSame('CLOSED_VERIFIED', (string) DB::table('roaming_sessions')->where('id', $sessionAId)->value('state'));

        // 6. Now test disconnect TIMEOUT on Router B -> conservatively locks UNCERTAIN, blocking Router A
        $ho2 = $handover->initiateHandover($fixture['voucher_id'], $fixture['router_a_id']);
        $this->assertSame('DISCONNECT_REQUESTED', $ho2['status']);
        $timeoutResult = $handover->recordDisconnectResult((int) $ho2['coa_request_id'], 'TIMEOUT');
        $this->assertSame('UNCERTAIN', $timeoutResult['session_state']);
        $this->assertFalse($timeoutResult['quota_released']);

        $rejectAfterTimeout = $roaming->authorize($fixture['router_a_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-ho-A2');
        $this->assertSame('REJECT', $rejectAfterTimeout['decision']);
        $this->assertSame('UNCERTAIN_RESERVATION_LOCKED', $rejectAfterTimeout['reason_code']);
    }

    public function test_device_return_inventory_must_not_override_newer_activity_or_expired_grants(): void
    {
        $fixture = $this->createRoamingFixture();
        $roaming = app(QuotaRoamingEngine::class);
        $recovery = app(SessionLifecycleRecoveryService::class);
        $auth = $roaming->authorize($fixture['router_a_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-readback-fence');
        $this->assertSame('ACCEPT', $auth['decision']);
        $sessionId = (int) $auth['session_id'];

        // An earlier complete empty inventory predates the current grant.
        $old = $recovery->reconcileDeviceReturn($fixture['router_a_id'], [], snapshotAtUtc: now('UTC')->subMinute());
        $this->assertSame(['confirmed_active' => 0, 'locked_uncertain' => 0], $old);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $sessionId, 'state' => 'ACTIVE']);

        // Accounting newer than a read-back prevents old absence from locking quota.
        $capture = now('UTC')->subSeconds(10);
        DB::table('roaming_sessions')->where('id', $sessionId)->update([
            'started_at_utc' => now('UTC')->subMinutes(2)->format('Y-m-d H:i:s.u'),
            'last_interim_at_utc' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $staleReadback = $recovery->reconcileDeviceReturn($fixture['router_a_id'], [], snapshotAtUtc: $capture);
        $this->assertSame(0, $staleReadback['locked_uncertain']);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $sessionId, 'state' => 'ACTIVE']);

        DB::table('vouchers')->where('id', $fixture['voucher_id'])->update([
            'expires_at_utc' => now('UTC')->subSecond()->format('Y-m-d H:i:s.u'),
        ]);
        app(SessionStateMachine::class)->transition($sessionId, SessionStateMachine::STATE_STALE, 'TEST_EXPIRED');
        $positive = $recovery->reconcileDeviceReturn($fixture['router_a_id'], ['sess-readback-fence']);
        $this->assertSame(0, $positive['confirmed_active']);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $sessionId, 'state' => 'STALE']);

        // New truthful accounting is retained but never reopens an expired grant.
        app(UsageAccountingEngine::class)->ingest(
            $fixture['router_a_nas'], 'sess-readback-fence', 'Interim-Update', 200, 0, 100, 0, 60,
            (string) $auth['reply_attributes']['Class'],
        );
        $this->assertDatabaseHas('roaming_sessions', ['id' => $sessionId, 'state' => 'STALE']);
        $this->assertSame(300, (int) DB::table('voucher_quotas')->where('voucher_id', $fixture['voucher_id'])->value('confirmed_bytes_consumed'));

        $absence = $recovery->reconcileDeviceReturn($fixture['router_a_id'], []);
        $replay = $recovery->reconcileDeviceReturn($fixture['router_a_id'], []);
        $this->assertSame(1, $absence['locked_uncertain']);
        $this->assertSame(0, $replay['locked_uncertain']);
        $this->assertSame(1, DB::table('quota_ledger_entries')->where('voucher_id', $fixture['voucher_id'])->where('entry_type', 'LOCK_UNCERTAIN')->count());
    }

    public function test_stale_sweep_admin_disconnect_and_device_return_retain_uncertain_reservations(): void
    {
        $fixture = $this->createRoamingFixture();

        $roaming = app(QuotaRoamingEngine::class);
        $recovery = app(SessionLifecycleRecoveryService::class);

        $netOps = User::query()->create([
            'name' => 'Network Ops',
            'email' => 'netops-s13@wifiroam.test',
            'password' => Hash::make('NetOps#Pass123'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $netOps->id, 'role_id' => DB::table('roles')->where('slug', 'network_ops')->value('id')]);

        $partnerReadOnly = User::query()->create([
            'name' => 'Partner Viewer',
            'email' => 'viewer-s13@wifiroam.test',
            'password' => Hash::make('Viewer#Pass123'),
            'status' => 'ACTIVE',
            'partner_id' => $fixture['partner_a_id'],
        ]);
        DB::table('role_user')->insert(['user_id' => $partnerReadOnly->id, 'role_id' => DB::table('roles')->where('slug', 'partner_owner')->value('id')]);

        // 1. Authorize session on Router A and test admin disconnect RBAC + CoA creation
        $auth = $roaming->authorize($fixture['router_a_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-rec-01');
        $sessionId = (int) $auth['session_id'];

        $this->actingAs($partnerReadOnly, 'sanctum')
            ->postJson("/api/v1/admin/sessions/{$sessionId}/disconnect", ['reason_code' => 'PARTNER_TRY'])
            ->assertStatus(403);

        $this->actingAs($netOps, 'sanctum')
            ->postJson("/api/v1/admin/sessions/{$sessionId}/disconnect", ['reason_code' => 'OPS_EMERGENCY_CUT'])
            ->assertStatus(202)
            ->assertJsonPath('data.session_state', 'DISCONNECT_REQUESTED');

        $this->assertDatabaseHas('coa_requests', [
            'roaming_session_id' => $sessionId,
            'request_type' => 'DISCONNECT',
            'status' => 'PENDING',
            'reason_code' => 'OPS_EMERGENCY_CUT',
        ]);

        // 2. Simulate device return after reboot where sess-rec-01 is missing from router active table
        $deviceReturn = $recovery->reconcileDeviceReturn($fixture['router_a_id'], []);
        $this->assertSame(0, $deviceReturn['confirmed_active']);
        $this->assertSame(1, $deviceReturn['locked_uncertain']);

        // Quota must remain locked in uncertain_bytes_locked, NOT released as spendable
        $quota = DB::table('voucher_quotas')->where('voucher_id', $fixture['voucher_id'])->first();
        $this->assertSame(1_000_000_000, (int) $quota->uncertain_bytes_locked);
        $this->assertSame(0, (int) $quota->active_bytes_reserved);

        $blocked = $roaming->authorize($fixture['router_b_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-rec-B');
        $this->assertSame('REJECT', $blocked['decision']);
        $this->assertSame('UNCERTAIN_RESERVATION_LOCKED', $blocked['reason_code']);

        // 3. Reconcile via admin endpoint -> releases verified unused balance
        $this->actingAs($netOps, 'sanctum')
            ->postJson("/api/v1/admin/sessions/{$sessionId}/reconcile", [
                'confirmed_additional_bytes' => 250_000_000,
                'reason_code' => 'POST_REBOOT_AUDIT',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CLOSED_RECONCILED');

        // 4. Test scheduled stale sweep command on a new session whose last activity is 45 minutes old
        $auth2 = $roaming->authorize($fixture['router_b_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-stale-02');
        $this->assertSame('ACCEPT', $auth2['decision']);
        $session2Id = (int) $auth2['session_id'];

        DB::table('roaming_sessions')->where('id', $session2Id)->update([
            'started_at_utc' => Carbon::now('UTC')->subMinutes(45)->format('Y-m-d H:i:s.u'),
        ]);

        // A candidate that has received an Interim since selection must not be locked.
        $this->assertFalse($roaming->markSessionUncertain(
            $session2Id,
            'STALE_SESSION_LOCKED_UNCERTAIN',
            Carbon::now('UTC')->subMinutes(30)->format('Y-m-d H:i:s.u'),
        ));
        $this->assertSame('ACTIVE', (string) DB::table('roaming_sessions')->where('id', $session2Id)->value('state'));

        $exitCode = Artisan::call('wifi-roam:sweep-stale-sessions');
        $this->assertSame(0, $exitCode);

        // Session transitioned ACTIVE -> STALE -> UNCERTAIN, locking remaining 750MB conservatively
        $this->assertSame('UNCERTAIN', (string) DB::table('roaming_sessions')->where('id', $session2Id)->value('state'));
        $quotaAfterSweep = DB::table('voucher_quotas')->where('voucher_id', $fixture['voucher_id'])->first();
        $this->assertSame(750_000_000, (int) $quotaAfterSweep->uncertain_bytes_locked);
    }

    public function test_file005_admin_reconcile_rejects_unverified_manual_release_and_permits_conservative_full_forfeit(): void
    {
        $fixture = $this->createRoamingFixture(1_000_000_000, 3600);
        $roaming = app(QuotaRoamingEngine::class);

        $netOps = User::query()->create([
            'name' => 'Ops F005',
            'email' => 'ops-f005@wifiroam.test',
            'password' => Hash::make('Ops#Pass123'),
            'status' => 'ACTIVE',
        ]);
        DB::table('role_user')->insert(['user_id' => $netOps->id, 'role_id' => DB::table('roles')->where('slug', 'network_ops')->value('id')]);

        $auth = $roaming->authorize($fixture['router_a_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-f005-01');
        $sessionId = (int) $auth['session_id'];

        // Pending/NAK disconnect is NOT verified termination evidence
        DB::table('coa_requests')->insert([
            'roaming_session_id' => $sessionId,
            'router_id' => $fixture['router_a_id'],
            'request_type' => 'DISCONNECT',
            'status' => 'NAK',
            'reason_code' => 'ROUTER_REJECTED_COA',
            'created_at_utc' => now('UTC'),
        ]);
        $roaming->markSessionUncertain($sessionId, 'DISCONNECT_NAK_UNCERTAIN');

        // 1. Attempting to release 750MB manually without verified termination evidence MUST fail with 409 UNVERIFIED_TERMINATION_EVIDENCE
        $this->actingAs($netOps, 'sanctum')
            ->postJson("/api/v1/admin/sessions/{$sessionId}/reconcile", [
                'confirmed_additional_bytes' => 250_000_000,
                'reason_code' => 'UNVERIFIED_MANUAL_RELEASE',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'UNVERIFIED_TERMINATION_EVIDENCE');

        // Session stays UNCERTAIN and new admission remains blocked
        $this->assertSame('UNCERTAIN', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));
        $blocked = $roaming->authorize($fixture['router_b_nas'], $fixture['voucher_code'], $fixture['voucher_code'], 'sess-f005-B');
        $this->assertSame('REJECT', $blocked['decision']);
        $this->assertSame('UNCERTAIN_RESERVATION_LOCKED', $blocked['reason_code']);

        // 2. Full conservative forfeit (releasing 0 bytes and 0 seconds) is allowed without router ACK
        $this->actingAs($netOps, 'sanctum')
            ->postJson("/api/v1/admin/sessions/{$sessionId}/reconcile", [
                'confirmed_additional_bytes' => 1_000_000_000,
                'confirmed_additional_seconds' => 3600,
                'reason_code' => 'DESTROYED_ROUTER_FULL_FORFEIT',
                'evidence_type' => 'CONSERVATIVE_FULL_FORFEIT',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CLOSED_RECONCILED')
            ->assertJsonPath('data.evidence_type', 'CONSERVATIVE_FULL_FORFEIT')
            ->assertJsonPath('data.released_bytes', 0)
            ->assertJsonPath('data.released_seconds', 0);

        $this->assertSame('EXHAUSTED', (string) DB::table('vouchers')->where('id', $fixture['voucher_id'])->value('status'));
    }
}
