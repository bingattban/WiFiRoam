<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Roaming\Services\SafeHandoverService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuotaRoamingAccountingRadiusTest extends TestCase
{
    use RefreshDatabase;

    private string $gatewayToken = 'test_radius_internal_token_2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('wifi_roam.radius_internal_token', $this->gatewayToken);
    }

    /**
     * @return array{nas_a: string, nas_b: string, nas_c: string, voucher: array{id: int, username: string, password: ?string, credential_mode: string, status: string}}
     */
    private function seedThreePartnerNetworksAndVoucher(string $mode = 'DISTINCT_CREDENTIALS'): array
    {
        $nasList = [];
        foreach (['A', 'B', 'C'] as $idx => $letter) {
            $pId = DB::table('partners')->insertGetId([
                'uuid' => Str::uuid()->toString(),
                'legal_name' => "Partner {$letter}",
                'display_name_ar' => "الشريك {$letter}",
                'display_name_en' => "Partner {$letter}",
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $nId = DB::table('networks')->insertGetId([
                'partner_id' => $pId,
                'code' => "NET-{$letter}",
                'name' => "Network {$letter}",
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $nasId = "NAS-{$letter}";
            DB::table('routers')->insert([
                'partner_id' => $pId,
                'network_id' => $nId,
                'nas_identifier' => $nasId,
                'nas_vpn_ip' => '10.250.9.'.($idx + 1),
                'routeros_generation' => $letter === 'B' ? 'V6' : 'V7',
                'vpn_transport_type' => $letter === 'B' ? 'IPSEC_IKEV2' : 'WIREGUARD',
                'radius_secret_encrypted' => Crypt::encryptString('secret-'.$letter),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $nasList[$letter] = $nasId;
        }

        $pkgId = DB::table('packages')->insertGetId([
            'code' => 'ROAM-10GB-'.$mode,
            'name_ar' => 'باقة تجوال 10 جيجا',
            'name_en' => 'Roam 10 GB',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $verId = DB::table('package_versions')->insertGetId([
            'package_id' => $pkgId,
            'version_number' => 1,
            'data_limit_bytes' => 10_000_000_000,
            'time_limit_seconds' => 86_400,
            'validity_duration_seconds' => 2_592_000,
            'credential_mode' => $mode,
            'list_price' => '1000.0000',
            'currency_code' => 'YER',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $batch = app(VoucherGeneratorService::class)->generateBatch($verId, 1, 'COMMERCIAL_PREPAID', null, null, true, 'SALE-TEST');

        return [
            'nas_a' => $nasList['A'],
            'nas_b' => $nasList['B'],
            'nas_c' => $nasList['C'],
            'voucher' => $batch['vouchers'][0],
        ];
    }

    public function test_full_roaming_lifecycle_single_session_cumulative_delta_outbox_and_exhaustion(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('DISTINCT_CREDENTIALS');
        $v = $fixture['voucher'];

        // Unauthorized internal RADIUS call rejected (401)
        $this->postJson('/api/internal/radius/authorize', [
            'nas_id' => $fixture['nas_a'],
            'username' => $v['username'],
            'password' => $v['password'],
        ])->assertStatus(401);

        // Empty password on DISTINCT_CREDENTIALS rejected without activating voucher (A13, A18)
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_a'],
                'username' => $v['username'],
                'password' => '',
                'acct_session_id' => 'bad-1',
            ])->assertStatus(401);
        $this->assertNull(DB::table('vouchers')->where('id', $v['id'])->value('activated_at_utc'));

        // Leg 1 on Partner A (NAS-A): Authorize 10 GB -> exact 64-bit split (A19)
        $authA = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_a'],
                'username' => $v['username'],
                'password' => $v['password'],
                'acct_session_id' => 'sess-a',
            ])->assertOk()
            ->assertJsonPath('reply:Mikrotik-Total-Limit', 1_410_065_408)
            ->assertJsonPath('reply:Mikrotik-Total-Limit-Gigawords', 2);

        $classA = (string) $authA->json('reply:Class');
        $firstActivatedAt = DB::table('vouchers')->where('id', $v['id'])->value('activated_at_utc');
        $this->assertNotNull($firstActivatedAt);

        // Concurrent login on Partner B while ACTIVE on Partner A MUST fail (A21)
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_b'],
                'username' => $v['username'],
                'password' => $v['password'],
                'acct_session_id' => 'sess-conflict',
            ])->assertStatus(401)
            ->assertJsonPath('Reply-Message', 'GLOBAL_SINGLE_SESSION_CONFLICT');

        // Cumulative delta accounting on Partner A: 1 GB -> 2 GB -> 2 GB (dup) -> 3 GB Stop (A23)
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'], 'acct_session_id' => 'sess-a', 'class_token' => $classA,
                'status_type' => 'Interim-Update', 'in_octets' => 400_000_000, 'out_octets' => 600_000_000, 'session_time' => 600,
            ])->assertOk()->assertJsonPath('delta_bytes', 1_000_000_000);

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'], 'acct_session_id' => 'sess-a', 'class_token' => $classA,
                'status_type' => 'Interim-Update', 'in_octets' => 800_000_000, 'out_octets' => 1_200_000_000, 'session_time' => 1200,
            ])->assertOk()->assertJsonPath('delta_bytes', 1_000_000_000);

        // Exact duplicate packet -> deduplicated, delta = 0
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'], 'acct_session_id' => 'sess-a', 'class_token' => $classA,
                'status_type' => 'Interim-Update', 'in_octets' => 800_000_000, 'out_octets' => 1_200_000_000, 'session_time' => 1200,
            ])->assertOk()->assertJsonPath('deduplicated', true)->assertJsonPath('delta_bytes', 0);

        // Stop at 3 GB total on Partner A
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'], 'acct_session_id' => 'sess-a', 'class_token' => $classA,
                'status_type' => 'Stop', 'in_octets' => 1_000_000_000, 'out_octets' => 2_000_000_000, 'session_time' => 1800,
            ])->assertOk()->assertJsonPath('delta_bytes', 1_000_000_000);

        // Leg 2 on Partner B (RouterOS v6): 2 GB
        $authB = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_b'], 'username' => $v['username'], 'password' => $v['password'], 'acct_session_id' => 'sess-b',
            ])->assertOk();
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_b'], 'acct_session_id' => 'sess-b', 'class_token' => (string) $authB->json('reply:Class'),
                'status_type' => 'Stop', 'in_octets' => 500_000_000, 'out_octets' => 1_500_000_000, 'session_time' => 900,
            ])->assertOk()->assertJsonPath('delta_bytes', 2_000_000_000);

        // Leg 3 on Partner C: 5 GB (64-bit gigawords = 1, low = 705032704) -> reaches exact 10 GB
        $authC = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_c'], 'username' => $v['username'], 'password' => $v['password'], 'acct_session_id' => 'sess-c',
            ])->assertOk();
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_c'], 'acct_session_id' => 'sess-c', 'class_token' => (string) $authC->json('reply:Class'),
                'status_type' => 'Stop', 'in_gigawords' => 1, 'in_octets' => 705_032_704, 'out_octets' => 0, 'session_time' => 1500,
            ])->assertOk()->assertJsonPath('delta_bytes', 5_000_000_000);

        // Verify immutable activated_at_utc (A18), exact 10 GB consumed, EXHAUSTED status, and Outbox events emitted
        $this->assertSame($firstActivatedAt, DB::table('vouchers')->where('id', $v['id'])->value('activated_at_utc'));
        $this->assertSame('EXHAUSTED', DB::table('vouchers')->where('id', $v['id'])->value('status'));
        $this->assertSame(10_000_000_000, (int) DB::table('voucher_quotas')->where('voucher_id', $v['id'])->value('confirmed_bytes_consumed'));
        $this->assertSame(5, DB::table('outbox_events')->where('event_type', 'usage.accepted.v1')->count());

        // 4th login rejected because voucher is EXHAUSTED
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_a'], 'username' => $v['username'], 'password' => $v['password'], 'acct_session_id' => 'sess-d',
            ])->assertStatus(401);
    }

    public function test_uncertain_session_locks_quota_conservatively_until_audited_reconciliation(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $v = $fixture['voucher'];
        $engine = app(QuotaRoamingEngine::class);

        $auth = $engine->authorize($fixture['nas_a'], $v['username'], '', 'sess-uncertain');
        $this->assertSame('ACCEPT', $auth['decision']);
        $sessionId = (int) $auth['session_id'];

        // Mark session UNCERTAIN (A22): quota moves to uncertain_bytes_locked and blocks new logins
        $engine->markSessionUncertain($sessionId, 'VPN_DROPPED');

        $blocked = $engine->authorize($fixture['nas_b'], $v['username'], '', 'sess-retry');
        $this->assertSame('REJECT', $blocked['decision']);
        $this->assertSame('UNCERTAIN_RESERVATION_LOCKED', $blocked['reason_code']);

        // Audited reconciliation settles 1 GB and releases remaining 9 GB cleanly
        $admin = User::query()->create([
            'name' => 'Ops Admin',
            'email' => 'ops@wifi-roam.test',
            'password' => Hash::make('OpsPass!'),
        ]);
        // File 005: Manual number without verified DB termination evidence MUST be rejected fail-closed
        $unverifiedBlocked = false;
        try {
            $engine->reconcileUncertainSession($sessionId, 1_000_000_000, $admin->id, 'UNVERIFIED_MANUAL_TRY');
        } catch (\DomainException $e) {
            $unverifiedBlocked = str_contains($e->getMessage(), 'UNVERIFIED_TERMINATION_EVIDENCE');
        }
        $this->assertTrue($unverifiedBlocked, 'Uncertain reconciliation without verified termination evidence must fail closed.');

        DB::table('raw_accounting_observations')->insert([
            'dedup_hash' => hash('sha256', 'quarantined-stop-fixture-'.$sessionId),
            'router_id' => (int) DB::table('roaming_sessions')->where('id', $sessionId)->value('router_id'),
            'roaming_session_id' => $sessionId,
            'acct_session_id' => 'sess-uncertain',
            'status_type' => 'Stop',
            'processing_status' => 'QUARANTINED_CONFLICT',
            'anomaly_flag' => 'ANOMALY_COUNTER_REGRESSION',
        ]);
        try {
            $engine->reconcileUncertainSession($sessionId, 1_000_000_000, $admin->id, 'UNVERIFIED_QUARANTINED_STOP');
            $this->fail('A quarantined Stop is not verified evidence.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('UNVERIFIED_TERMINATION_EVIDENCE', $e->getMessage());
        }
        $this->assertSame('UNCERTAIN', DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));

        // Record verified CoA Disconnect ACK tied to this exact session & router
        DB::table('coa_requests')->insert([
            'roaming_session_id' => $sessionId,
            'router_id' => (int) DB::table('roaming_sessions')->where('id', $sessionId)->value('router_id'),
            'request_type' => 'DISCONNECT',
            'status' => 'ACK',
            'reason_code' => 'VERIFIED_DISCONNECT_ACK',
            'created_at_utc' => now('UTC'),
        ]);
        $engine->reconcileUncertainSession($sessionId, 1_000_000_000, $admin->id, 'OPERATOR_CONFIRMED_1GB');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'session.uncertain_reconciled',
            'actor_user_id' => $admin->id,
        ]);

        $reopened = $engine->authorize($fixture['nas_b'], $v['username'], '', 'sess-after-reconcile');
        $this->assertSame('ACCEPT', $reopened['decision']);
    }

    public function test_reused_acct_session_id_after_router_reboot_does_not_combine_unrelated_session_counters(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('EQUAL_CREDENTIALS');
        $v = $fixture['voucher'];

        // Session 1 before router reboot uses acct_session_id = "80000001" and consumes 1 GB
        $auth1 = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_a'], 'username' => $v['username'], 'password' => $v['password'], 'acct_session_id' => '80000001',
            ])->assertOk();
        $class1 = (string) $auth1->json('reply:Class');

        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'], 'acct_session_id' => '80000001', 'class_token' => $class1,
                'status_type' => 'Stop', 'in_octets' => 400_000_000, 'out_octets' => 600_000_000, 'session_time' => 600,
            ])->assertOk()->assertJsonPath('delta_bytes', 1_000_000_000);

        // Router reboots and reuses exact same acct_session_id = "80000001" for Session 2 (500 MB)
        $auth2 = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_a'], 'username' => $v['username'], 'password' => $v['password'], 'acct_session_id' => '80000001',
            ])->assertOk();
        $class2 = (string) $auth2->json('reply:Class');
        $this->assertNotSame($class1, $class2);

        // A delayed Stop without Class cannot select the newest grant.
        $ambiguous = $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'], 'acct_session_id' => '80000001',
                'status_type' => 'Stop', 'in_octets' => 400_000_000, 'out_octets' => 600_000_000, 'session_time' => 600,
            ])->assertOk()
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('delta_bytes', 0)
            ->assertJsonPath('anomaly_flag', 'AMBIGUOUS_SESSION_ID')
            ->assertJsonPath('processing_status', 'QUARANTINED_CONFLICT');
        $this->assertDatabaseHas('raw_accounting_observations', [
            'receipt_uuid' => $ambiguous->json('receipt_uuid'),
            'roaming_session_id' => null,
        ]);
        $this->assertDatabaseHas('roaming_sessions', ['class_token' => $class2, 'state' => 'ACTIVE']);
        $this->assertSame(1_000_000_000, (int) DB::table('voucher_quotas')->where('voucher_id', $v['id'])->value('confirmed_bytes_consumed'));

        // Even with identical acct_session_id & lower counter (500 MB < 1 GB from old session), Session 2 is isolated (no regression anomaly, exact 500 MB delta)
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'], 'acct_session_id' => '80000001', 'class_token' => $class2,
                'status_type' => 'Stop', 'in_octets' => 200_000_000, 'out_octets' => 300_000_000, 'session_time' => 300,
            ])->assertOk()
            ->assertJsonPath('delta_bytes', 500_000_000)
            ->assertJsonPath('anomaly_flag', null);

        $this->assertSame(1_500_000_000, (int) DB::table('voucher_quotas')->where('voucher_id', $v['id'])->value('confirmed_bytes_consumed'));

        $versionId = (int) DB::table('vouchers')->where('id', $v['id'])->value('package_version_id');
        $other = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $versionId,
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            markAsSold: true,
        )['vouchers'][0];
        $third = app(QuotaRoamingEngine::class)->authorize($fixture['nas_a'], $other['username'], $other['username'], '80000001');
        $this->assertSame('ACCEPT', $third['decision']);
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'], 'acct_session_id' => '80000001',
                'status_type' => 'Stop', 'in_octets' => 200_000_001, 'out_octets' => 300_000_000, 'session_time' => 301,
            ])->assertOk()->assertJsonPath('anomaly_flag', 'AMBIGUOUS_SESSION_ID');
        $this->assertDatabaseHas('roaming_sessions', ['id' => $third['session_id'], 'state' => 'ACTIVE']);
        $this->assertSame(0, (int) DB::table('voucher_quotas')->where('voucher_id', $other['id'])->value('confirmed_bytes_consumed'));

    }

    public function test_mariadb_check_unique_and_transaction_rollback_enforce_authoritative_quota_bounds(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $v = $fixture['voucher'];

        // 12.1: Exact 10 GB persistence in MariaDB (10,000,000,000 bytes)
        $quota = DB::table('voucher_quotas')->where('voucher_id', $v['id'])->first();
        $this->assertSame(10_000_000_000, (int) $quota->total_bytes_granted);

        // 12.1 / 12.5: MariaDB CHECK constraint chk_voucher_quotas_bounds rejects excess reservation/consumption
        $checkFailed = false;
        try {
            DB::table('voucher_quotas')->where('voucher_id', $v['id'])->update([
                'active_bytes_reserved' => 10_000_000_001,
            ]);
        } catch (QueryException) {
            $checkFailed = true;
        }
        $this->assertTrue($checkFailed, 'MariaDB CHECK constraint must reject excess quota allocation.');

        // 12.5: Authorize legitimate session on NAS-A -> creates single ACTIVE reservation
        $auth = app(QuotaRoamingEngine::class)->authorize($fixture['nas_a'], $v['username'], '', 'sess-db-lock-1');
        $this->assertSame('ACCEPT', $auth['decision']);

        // 12.5: MariaDB UNIQUE(active_guard_voucher_id) blocks any competing ACTIVE/UNCERTAIN reservation at relational layer
        $routerB = DB::table('routers')->where('nas_identifier', $fixture['nas_b'])->first();
        $uniqueFailed = false;
        try {
            DB::table('quota_reservations')->insert([
                'reservation_uuid' => Str::uuid()->toString(),
                'voucher_id' => $v['id'],
                'partner_id' => $routerB->partner_id,
                'router_id' => $routerB->id,
                'reserved_bytes' => 1_000_000_000,
                'reserved_seconds' => 600,
                'state' => 'ACTIVE',
                'created_at_utc' => now('UTC'),
            ]);
        } catch (QueryException) {
            $uniqueFailed = true;
        }
        $this->assertTrue($uniqueFailed, 'MariaDB UNIQUE active_guard_voucher_id must reject competing global grant.');

        // 12.5: Failed transaction rolls back atomically with zero partial mutation
        try {
            DB::transaction(function () use ($v): void {
                DB::table('voucher_quotas')->where('voucher_id', $v['id'])->lockForUpdate()->update(['version' => 999]);
                throw new \RuntimeException('Simulated mid-transaction crash');
            });
        } catch (\RuntimeException) {
            // expected
        }
        $this->assertNotSame(999, (int) DB::table('voucher_quotas')->where('voucher_id', $v['id'])->value('version'));
    }

    public function test_quota_ledger_records_reserve_consume_release_and_prevents_double_release_on_late_stop(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $v = $fixture['voucher'];

        $auth = app(QuotaRoamingEngine::class)->authorize($fixture['nas_a'], $v['username'], '', 'sess-ledger-1');
        $this->assertSame('ACCEPT', $auth['decision']);
        $classToken = $auth['reply_attributes']['Class'];

        // Interim consumes 1 GB and 600 seconds -> active_seconds_reserved must shrink symmetrically (86400 - 600 = 85800)
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'],
                'acct_session_id' => 'sess-ledger-1',
                'class_token' => $classToken,
                'status_type' => 'Interim-Update',
                'in_octets' => 400_000_000,
                'out_octets' => 600_000_000,
                'session_time' => 600,
            ])->assertOk()->assertJsonPath('delta_bytes', 1_000_000_000);

        $quotaMid = DB::table('voucher_quotas')->where('voucher_id', $v['id'])->first();
        $this->assertSame(600, (int) $quotaMid->confirmed_seconds_consumed);
        $this->assertSame(85_800, (int) $quotaMid->active_seconds_reserved);

        // Verified Stop releases remaining 9 GB once
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'],
                'acct_session_id' => 'sess-ledger-1',
                'class_token' => $classToken,
                'status_type' => 'Stop',
                'in_octets' => 400_000_000,
                'out_octets' => 600_000_000,
                'session_time' => 600,
                'terminate_cause' => 'User-Request',
            ])->assertOk();

        // A monotonic late Stop adds one connected second, never releasing the reservation again.
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'],
                'acct_session_id' => 'sess-ledger-1',
                'class_token' => $classToken,
                'status_type' => 'Stop',
                'in_octets' => 400_000_000,
                'out_octets' => 600_000_000,
                'session_time' => 601,
                'terminate_cause' => 'Lost-Carrier',
            ])->assertOk()
            ->assertJsonPath('anomaly_flag', 'LATE_AFTER_CLOSE_CORRECTION')
            ->assertJsonPath('delta_bytes', 0);

        // Time-only late corrections are confirmed once and may not reopen/re-release a closed session.
        $quotaAfter = DB::table('voucher_quotas')->where('voucher_id', $v['id'])->first();
        $this->assertSame(601, (int) $quotaAfter->confirmed_seconds_consumed);
        $this->assertSame(0, (int) $quotaAfter->active_seconds_reserved);
        $this->assertSame(1_000_000_000, (int) $quotaAfter->confirmed_bytes_consumed);

        // Verify complete quota_ledger_entries trail, including exactly one RELEASE.
        $entryTypes = DB::table('quota_ledger_entries')
            ->where('voucher_id', $v['id'])
            ->orderBy('id')
            ->pluck('entry_type')
            ->all();
        $this->assertSame(['RESERVE', 'CONSUME_DELTA', 'RELEASE', 'CONSUME_DELTA'], $entryTypes);
    }

    public function test_effective_session_timeout_utc_expiration_and_idempotent_reconciliation_qualification(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $v = $fixture['voucher'];
        $engine = app(QuotaRoamingEngine::class);

        // First login activates voucher; connected time limit (86400s) < calendar validity (2592000s) -> Session-Timeout = 86400
        $leg1 = $engine->authorize($fixture['nas_a'], $v['username'], '', 'sess-time-1');
        $this->assertSame('ACCEPT', $leg1['decision']);
        $this->assertSame(86_400, $leg1['reply_attributes']['Session-Timeout']);
        $activatedAt = (string) DB::table('vouchers')->where('id', $v['id'])->value('activated_at_utc');
        $expiresAt = (string) DB::table('vouchers')->where('id', $v['id'])->value('expires_at_utc');

        // Close leg 1 cleanly
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'],
                'acct_session_id' => 'sess-time-1',
                'class_token' => $leg1['reply_attributes']['Class'],
                'status_type' => 'Stop',
                'in_octets' => 100_000_000,
                'out_octets' => 100_000_000,
                'session_time' => 300,
                'terminate_cause' => 'User-Request',
            ])->assertOk();

        // Shorten calendar expiry to 120 seconds from now (< remaining connected seconds 86100) -> Session-Timeout must clamp to <= 120s
        $shortExpiry = now('UTC')->addSeconds(120)->format('Y-m-d H:i:s.u');
        DB::table('vouchers')->where('id', $v['id'])->update(['expires_at_utc' => $shortExpiry]);

        $leg2 = $engine->authorize($fixture['nas_b'], $v['username'], '', 'sess-time-2');
        $this->assertSame('ACCEPT', $leg2['decision']);
        $this->assertLessThanOrEqual(120, $leg2['reply_attributes']['Session-Timeout']);
        // Subsequent login never resets activated_at_utc (12.6, A18)
        $this->assertSame($activatedAt, (string) DB::table('vouchers')->where('id', $v['id'])->value('activated_at_utc'));
        $this->assertNotEmpty($expiresAt);

        // Mark uncertain & reconcile once; second reconcile MUST throw DomainException (12.8)
        $sessionId = (int) $leg2['session_id'];
        $engine->markSessionUncertain($sessionId, 'LINK_DROP');
        $actor = User::factory()->create(['status' => 'ACTIVE']);
        DB::table('coa_requests')->insert([
            'roaming_session_id' => $sessionId,
            'router_id' => (int) DB::table('roaming_sessions')->where('id', $sessionId)->value('router_id'),
            'request_type' => 'DISCONNECT',
            'status' => 'ACK',
            'reason_code' => 'VERIFIED_DISCONNECT_ACK',
            'created_at_utc' => now('UTC'),
        ]);
        $engine->reconcileUncertainSession($sessionId, 50_000_000, $actor->id, 'RECONCILED_OK');

        $secondFailed = false;
        try {
            $engine->reconcileUncertainSession($sessionId, 50_000_000, $actor->id, 'DUP_RECONCILE');
        } catch (\DomainException) {
            $secondFailed = true;
        }
        $this->assertTrue($secondFailed, 'Repeated reconciliation must be rejected.');

        // Past UTC expiry rejects with VOUCHER_EXPIRED and transitions status to EXPIRED (12.6)
        DB::table('vouchers')->where('id', $v['id'])->update([
            'expires_at_utc' => now('UTC')->subSeconds(5)->format('Y-m-d H:i:s.u'),
        ]);
        $expired = $engine->authorize($fixture['nas_c'], $v['username'], '', 'sess-time-expired');
        $this->assertSame('REJECT', $expired['decision']);
        $this->assertSame('VOUCHER_EXPIRED', $expired['reason_code']);
        $this->assertSame('EXPIRED', DB::table('vouchers')->where('id', $v['id'])->value('status'));
    }

    public function test_authorization_rechecks_parent_status_after_initial_nas_lookup(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $voucher = $fixture['voucher'];
        $router = DB::table('routers')->where('nas_identifier', $fixture['nas_a'])->first();
        $parentToSuspend = 'networks';
        $changed = false;

        // Deterministically interleave a committed-status-equivalent change just
        // after the initial SELECT has fetched the previously active parent.
        DB::listen(function (QueryExecuted $query) use ($router, &$parentToSuspend, &$changed): void {
            if ($changed || ! str_contains($query->sql, 'network_status') || ! str_contains($query->sql, 'partner_status')) {
                return;
            }
            $changed = true;
            $id = $parentToSuspend === 'networks' ? $router->network_id : $router->partner_id;
            DB::table($parentToSuspend)->where('id', $id)->update(['status' => 'SUSPENDED']);
        });

        foreach (['networks' => $router->network_id, 'partners' => $router->partner_id] as $table => $id) {
            $parentToSuspend = $table;
            $changed = false;
            $result = app(QuotaRoamingEngine::class)->authorize($fixture['nas_a'], $voucher['username'], '', 'late-suspend-'.$table);
            $this->assertTrue($changed);
            $this->assertSame('REJECT', $result['decision']);
            $this->assertSame('NETWORK_OR_PARTNER_SUSPENDED', $result['reason_code']);
            $this->assertSame(0, DB::table('quota_reservations')->where('voucher_id', $voucher['id'])->count());
            DB::table($table)->where('id', $id)->update(['status' => 'ACTIVE']);
        }
    }

    public function test_auth_requires_session_identity_and_retries_cannot_merge_different_stations(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $voucher = $fixture['voucher'];
        $engine = app(QuotaRoamingEngine::class);

        foreach (['', '   ', str_repeat('x', 97)] as $invalidSessionId) {
            $reject = $engine->authorize($fixture['nas_a'], $voucher['username'], '', $invalidSessionId, 'AA:BB:CC:DD:EE:01');
            $this->assertSame('REJECT', $reject['decision']);
            $this->assertSame('INVALID_SESSION_IDENTITY', $reject['reason_code']);
        }
        $this->assertSame(0, DB::table('roaming_sessions')->count());
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', [
                'nas_id' => $fixture['nas_a'],
                'username' => $voucher['username'],
                'password' => '',
            ])->assertStatus(401)->assertJsonPath('Reply-Message', 'INVALID_SESSION_IDENTITY');

        $first = $engine->authorize($fixture['nas_a'], $voucher['username'], '', 'same-session', 'AA:BB:CC:DD:EE:01');
        $this->assertSame('ACCEPT', $first['decision']);
        $repeat = $engine->authorize($fixture['nas_a'], $voucher['username'], '', 'same-session', 'AA:BB:CC:DD:EE:01');
        $this->assertSame('AUTHORIZED_IDEMPOTENT_RETRY', $repeat['reason_code']);
        $this->assertSame($first['session_id'], $repeat['session_id']);
        foreach (['AA:BB:CC:DD:EE:02', null] as $otherStation) {
            $reject = $engine->authorize($fixture['nas_a'], $voucher['username'], '', 'same-session', $otherStation);
            $this->assertSame('REJECT', $reject['decision']);
            $this->assertSame('GLOBAL_SINGLE_SESSION_CONFLICT', $reject['reason_code']);
        }
        $this->assertSame(1, DB::table('roaming_sessions')->count());
    }

    public function test_same_nas_session_id_cannot_identify_two_open_grants_or_be_reused_during_disconnect(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $voucher = $fixture['voucher'];
        $versionId = (int) DB::table('vouchers')->where('id', $voucher['id'])->value('package_version_id');
        $other = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $versionId,
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            markAsSold: true,
        )['vouchers'][0];
        $engine = app(QuotaRoamingEngine::class);
        $first = $engine->authorize($fixture['nas_a'], $voucher['username'], '', 'reused-active-id');
        $this->assertSame('ACCEPT', $first['decision']);

        $duplicate = $engine->authorize($fixture['nas_a'], $other['username'], '', 'reused-active-id');
        $this->assertSame('REJECT', $duplicate['decision']);
        $this->assertSame('NAS_SESSION_ID_CONFLICT', $duplicate['reason_code']);
        $this->assertSame(0, DB::table('quota_reservations')->where('voucher_id', $other['id'])->count());

        // A Stop can close the old grant before the asynchronous disconnect
        // worker finishes. Reusing the NAS ID during that window could cause
        // the old Disconnect-Request to terminate the new voucher's session.
        $targetRouterId = (int) DB::table('routers')->where('nas_identifier', $fixture['nas_b'])->value('id');
        $handover = app(SafeHandoverService::class);
        $pending = $handover->initiateHandover($voucher['id'], $targetRouterId);
        $this->assertSame('DISCONNECT_REQUESTED', $pending['status']);
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'],
                'acct_session_id' => 'reused-active-id',
                'class_token' => $first['reply_attributes']['Class'],
                'status_type' => 'Stop',
                'in_octets' => 100,
                'session_time' => 10,
            ])->assertOk()->assertJsonPath('accepted', true);

        $duringDisconnect = $engine->authorize($fixture['nas_a'], $other['username'], '', 'reused-active-id');
        $this->assertSame('REJECT', $duringDisconnect['decision']);
        $this->assertSame('NAS_SESSION_ID_CONFLICT', $duringDisconnect['reason_code']);
        $handover->recordDisconnectResult((int) $pending['coa_request_id'], 'ACK');
        $afterDisconnect = $engine->authorize($fixture['nas_a'], $other['username'], '', 'reused-active-id');
        $this->assertSame('ACCEPT', $afterDisconnect['decision']);
        $this->assertNotSame($first['session_id'], $afterDisconnect['session_id']);
    }

    public function test_verified_same_station_handover_requests_one_disconnect_without_second_grant(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('DISTINCT_CREDENTIALS');
        $voucher = $fixture['voucher'];
        $engine = app(QuotaRoamingEngine::class);
        $station = 'AA:BB:CC:DD:EE:01';
        $first = $engine->authorize($fixture['nas_a'], $voucher['username'], $voucher['password'], 'handover-source', $station, '10.250.9.1');
        $this->assertSame('ACCEPT', $first['decision']);

        $wrongPassword = $engine->authorize($fixture['nas_b'], $voucher['username'], 'wrong', 'handover-target', $station, '10.250.9.2');
        $this->assertSame('INVALID_CREDENTIALS', $wrongPassword['reason_code']);
        $otherDevice = $engine->authorize($fixture['nas_b'], $voucher['username'], $voucher['password'], 'handover-target', 'AA:BB:CC:DD:EE:02', '10.250.9.2');
        $this->assertSame('GLOBAL_SINGLE_SESSION_CONFLICT', $otherDevice['reason_code']);
        $unverified = $engine->authorize($fixture['nas_b'], $voucher['username'], $voucher['password'], 'handover-target', $station);
        $this->assertSame('GLOBAL_SINGLE_SESSION_CONFLICT', $unverified['reason_code']);
        $this->assertSame(0, DB::table('coa_requests')->count());

        for ($i = 0; $i < 2; $i++) {
            $pending = $engine->authorize($fixture['nas_b'], $voucher['username'], $voucher['password'], 'handover-target', $station, '10.250.9.2');
            $this->assertSame('REJECT', $pending['decision']);
            $this->assertSame('HANDOVER_CLOSURE_PENDING', $pending['reason_code']);
        }
        $this->assertSame(1, DB::table('coa_requests')->count());
        $this->assertSame(1, DB::table('roaming_sessions')->count());
        $this->assertDatabaseHas('roaming_sessions', ['id' => $first['session_id'], 'state' => 'DISCONNECT_REQUESTED']);
        $this->assertDatabaseHas('coa_requests', ['roaming_session_id' => $first['session_id'], 'status' => 'PENDING']);
    }

    public function test_tunnel_grant_fence_and_retry_deadline_preserve_late_stop(): void
    {
        config()->set('wifi_roam.radius.require_admitted_tunnel', true);
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $voucher = $fixture['voucher'];
        $router = DB::table('routers')->where('nas_identifier', $fixture['nas_a'])->first();
        $this->assertNotNull($router);
        $packet = [
            'nas_id' => $fixture['nas_a'],
            'nas_src_ip' => $router->nas_vpn_ip,
            'username' => $voucher['username'],
            'password' => '',
            'acct_session_id' => 'tunnel-fenced-session',
        ];
        $authorize = fn () => $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/authorize', $packet);
        $authorize()->assertStatus(401)->assertJsonPath('Reply-Message', 'NAS_TUNNEL_NOT_ADMITTED');
        $this->assertDatabaseMissing('quota_reservations', ['voucher_id' => $voucher['id']]);

        DB::table('vpn_tunnels')->insert([
            'router_id' => $router->id,
            'tunnel_subnet_ip' => '10.250.9.200',
            'status' => 'PROVISIONED',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $authorize()->assertStatus(401)->assertJsonPath('Reply-Message', 'NAS_TUNNEL_NOT_ADMITTED');
        DB::table('vpn_tunnels')->where('router_id', $router->id)->update(['tunnel_subnet_ip' => $router->nas_vpn_ip]);

        $this->freezeSecond(function () use ($authorize, $router, $packet, $voucher): void {
            $first = $authorize()->assertOk();
            $class = (string) $first->json('reply:Class');
            $initialTimeout = (int) $first->json('reply:Session-Timeout');
            $this->assertGreaterThan(60, $initialTimeout);
            $this->travel(60)->seconds();
            $authorize()->assertOk()->assertJsonPath('reply:Class', $class)
                ->assertJsonPath('reply:Session-Timeout', $initialTimeout - 60);
            $this->travel($initialTimeout - 59)->seconds();
            $authorize()->assertStatus(401)->assertJsonPath('Reply-Message', 'ORIGINAL_GRANT_TIMEOUT_REACHED');
            DB::table('vpn_tunnels')->where('router_id', $router->id)->update(['status' => 'REVOKED']);
            $authorize()->assertStatus(401)->assertJsonPath('Reply-Message', 'NAS_TUNNEL_NOT_ADMITTED');
            $this->assertSame(1, DB::table('quota_reservations')->where('voucher_id', $voucher['id'])->count());

            // The tunnel grant fence must not discard authenticated final usage.
            $stop = [
                'nas_id' => $packet['nas_id'],
                'nas_src_ip' => $packet['nas_src_ip'],
                'acct_session_id' => $packet['acct_session_id'],
                'class_token' => $class,
                'status_type' => 'Stop',
                'in_octets' => 1024,
                'out_octets' => 2048,
                'session_time' => 60,
            ];
            $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
                ->postJson('/api/internal/radius/accounting', $stop)->assertOk()
                ->assertJsonPath('accepted', true)->assertJsonPath('delta_bytes', 3072);
            $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
                ->postJson('/api/internal/radius/accounting', $stop)->assertOk()
                ->assertJsonPath('deduplicated', true)->assertJsonPath('delta_bytes', 0);
        });
    }

    public function test_suspended_partner_network_rejected_and_repeat_authorize_is_idempotent_across_nas(): void
    {
        $fixture = $this->seedThreePartnerNetworksAndVoucher('CODE_ONLY');
        $v = $fixture['voucher'];
        $engine = app(QuotaRoamingEngine::class);

        // 13.2: Suspended network rejects authorization even if router row is ACTIVE
        $routerA = DB::table('routers')->where('nas_identifier', $fixture['nas_a'])->first();
        DB::table('networks')->where('id', $routerA->network_id)->update(['status' => 'SUSPENDED']);
        $suspendedNet = $engine->authorize($fixture['nas_a'], $v['username'], '', 'shared-sess-01');
        $this->assertSame('REJECT', $suspendedNet['decision']);
        $this->assertSame('NETWORK_OR_PARTNER_SUSPENDED', $suspendedNet['reason_code']);
        DB::table('networks')->where('id', $routerA->network_id)->update(['status' => 'ACTIVE']);

        // 13.3: Initial authorize + identical UDP retry returns same session_id and Class without second reservation
        $first = $engine->authorize($fixture['nas_a'], $v['username'], '', 'shared-sess-01');
        $this->assertSame('ACCEPT', $first['decision']);
        $activatedAt = (string) DB::table('vouchers')->where('id', $v['id'])->value('activated_at_utc');

        $retry = $engine->authorize($fixture['nas_a'], $v['username'], '', 'shared-sess-01');
        $this->assertSame('ACCEPT', $retry['decision']);
        $this->assertSame('AUTHORIZED_IDEMPOTENT_RETRY', $retry['reason_code']);
        $this->assertSame($first['session_id'], $retry['session_id']);
        $this->assertSame($first['reply_attributes']['Class'], $retry['reply_attributes']['Class']);
        $this->assertSame(1, DB::table('quota_reservations')->where('voucher_id', $v['id'])->count());
        $this->assertSame($activatedAt, (string) DB::table('vouchers')->where('id', $v['id'])->value('activated_at_utc'));

        // Different NAS with same acct_session_id while active MUST still reject
        $conflict = $engine->authorize($fixture['nas_b'], $v['username'], '', 'shared-sess-01');
        $this->assertSame('REJECT', $conflict['decision']);
        $this->assertSame('GLOBAL_SINGLE_SESSION_CONFLICT', $conflict['reason_code']);

        // 13.1: After verified Stop on NAS-A, identical acct_session_id on NAS-B creates a separate session attributed to Partner B
        $this->withHeader('X-Radius-Internal-Token', $this->gatewayToken)
            ->postJson('/api/internal/radius/accounting', [
                'nas_id' => $fixture['nas_a'],
                'acct_session_id' => 'shared-sess-01',
                'class_token' => $first['reply_attributes']['Class'],
                'status_type' => 'Stop',
                'in_octets' => 100_000_000,
                'out_octets' => 100_000_000,
                'session_time' => 60,
                'terminate_cause' => 'User-Request',
            ])->assertOk();

        $legB = $engine->authorize($fixture['nas_b'], $v['username'], '', 'shared-sess-01');
        $this->assertSame('ACCEPT', $legB['decision']);
        $this->assertNotSame($first['session_id'], $legB['session_id']);
        $this->assertNotSame($first['reply_attributes']['Class'], $legB['reply_attributes']['Class']);
    }
}
