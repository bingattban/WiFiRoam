<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class AccountingEventsDiagnosticsAndCumulativeExampleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    /**
     * Step 14.9: Canonical cumulative accounting example (100 -> 150 -> dup 150 -> 200 MB = 200 MB, not 600 MB)
     * plus Step 14.7 crash-between-commit-and-dispatch outbox replay idempotency.
     */
    public function test_cumulative_100_50_0_50_example_and_crash_recovery_outbox_replay(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('EX14-9');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-EX14-9');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-ex14-9', '10.99.22.1');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-EX14-1GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 1_000_000_000,
            timeLimitSeconds: 7200,
            validityDurationSeconds: 86400,
        );
        $voucher = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        // Configure active tariff so Billing outbox replay can process usage.accepted.v1 into financial ledger
        DB::table('tariff_versions')->insert([
            'partner_id' => $partner,
            'package_id' => null,
            'version_number' => 1,
            'rate_per_gb' => '100.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => now('UTC')->subDay(),
            'effective_to_utc' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);

        $auth = $roaming->authorize('nas-ex14-9', $voucher['username'], $voucher['username'], 'sess-ex14-9');
        $classToken = (string) $auth['reply_attributes']['Class'];

        // Report 1: cumulative 100 MB -> +100 MB
        $r1 = $accounting->ingest('nas-ex14-9', 'sess-ex14-9', 'Interim-Update', 40_000_000, 0, 60_000_000, 0, 100, $classToken);
        $this->assertSame(100_000_000, $r1['delta_bytes']);

        // Report 2: cumulative 150 MB -> +50 MB
        $r2 = $accounting->ingest('nas-ex14-9', 'sess-ex14-9', 'Interim-Update', 60_000_000, 0, 90_000_000, 0, 200, $classToken);
        $this->assertSame(50_000_000, $r2['delta_bytes']);

        // Report 3: duplicate 150 MB -> +0 MB
        $r3 = $accounting->ingest('nas-ex14-9', 'sess-ex14-9', 'Interim-Update', 60_000_000, 0, 90_000_000, 0, 200, $classToken);
        $this->assertTrue($r3['deduplicated']);
        $this->assertSame(0, $r3['delta_bytes']);

        // Report 4: cumulative 200 MB (Stop) -> +50 MB
        $r4 = $accounting->ingest('nas-ex14-9', 'sess-ex14-9', 'Stop', 80_000_000, 0, 120_000_000, 0, 300, $classToken, 'User-Request');
        $this->assertSame(50_000_000, $r4['delta_bytes']);

        // Verify total accepted consumption is EXACTLY 200 MB (not 600 MB) and exactly 3 outbox events emitted
        $this->assertSame(
            200_000_000,
            (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'),
        );
        $this->assertSame(
            200_000_000,
            (int) DB::table('accepted_usage_records')->where('voucher_id', $voucher['id'])->sum('delta_bytes'),
        );
        $this->assertSame(
            3,
            DB::table('outbox_events')->where('event_type', 'usage.accepted.v1')->count(),
        );

        // Step 14.7: Process pending outbox, then simulate crash between dispatch and status update (reset to PENDING) and replay!
        $billing = app(UsageBillingService::class);
        $this->assertSame(3, $billing->processPendingOutbox());
        $billLinesFirst = DB::table('partner_entitlements')->count();
        $this->assertSame(3, $billLinesFirst);

        // Simulate crash replay: reset all outbox rows back to PENDING and re-run worker
        DB::table('outbox_events')->where('event_type', 'usage.accepted.v1')->update(['status' => 'PENDING']);
        $billing->processPendingOutbox();

        // Zero duplicate billing expenses created on replay!
        $this->assertSame($billLinesFirst, DB::table('partner_entitlements')->count());
    }

    /**
     * Step 14.8: Scoped network usage statistics, quota ledger reconciliation, and reviewable anomalies
     * without automatic financial approval.
     */
    public function test_accounting_metrics_and_diagnostics_reconcile_ledger_and_flag_reviewable_anomalies(): void
    {
        $partnerA = SyntheticRoamingFixtures::createPartner('DIAG14-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('DIAG14-B');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-DIAG14-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-DIAG14-B');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-diag14-a', '10.99.22.2');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-diag14-b', '10.99.22.3');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-DIAG14-1GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 1_000_000_000,
            timeLimitSeconds: 7200,
            validityDurationSeconds: 86400,
        );
        $voucher = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $partnerAUser = User::query()->create([
            'name' => 'Partner A Diag',
            'email' => 'diag-a@wifiroam.test',
            'password' => Hash::make('DiagA#Pass123'),
            'status' => 'ACTIVE',
        ]);
        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
        DB::table('role_user')->insert(['user_id' => $partnerAUser->id, 'role_id' => $partnerRoleId]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $partnerAUser->id,
            'role_id' => $partnerRoleId,
            'partner_id' => $partnerA,
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);

        $auth = $roaming->authorize('nas-diag14-a', $voucher['username'], $voucher['username'], 'sess-diag-1');
        $classToken = (string) $auth['reply_attributes']['Class'];

        // Accepted 150 MB, then suspicious regression 80 MB (quarantined)
        $accounting->ingest('nas-diag14-a', 'sess-diag-1', 'Interim-Update', 50_000_000, 0, 100_000_000, 0, 200, $classToken);
        $accounting->ingest('nas-diag14-a', 'sess-diag-1', 'Interim-Update', 30_000_000, 0, 50_000_000, 0, 210, $classToken);

        // Cross-partner metrics request denied with 403
        $this->actingAs($partnerAUser, 'sanctum')
            ->getJson("/api/v1/partner/accounting/metrics?network_id={$netB}")
            ->assertStatus(403);

        // Partner A metrics + diagnostics reconcile exactly (150 MB == 150 MB) and expose reviewable anomaly
        $resp = $this->actingAs($partnerAUser, 'sanctum')
            ->getJson('/api/v1/partner/accounting/metrics')
            ->assertOk()
            ->assertJsonPath('data.metrics.total_accepted_bytes', 150_000_000)
            ->assertJsonPath('data.diagnostics.reconciliation.accepted_usage_bytes', 150_000_000)
            ->assertJsonPath('data.diagnostics.reconciliation.quota_ledger_consumed_bytes', 150_000_000)
            ->assertJsonPath('data.diagnostics.reconciliation.discrepancy_bytes', 0)
            ->assertJsonPath('data.diagnostics.reconciliation.is_consistent', true)
            ->assertJsonPath('data.diagnostics.suspicious_observations.0.reason_code', 'ANOMALY_COUNTER_REGRESSION')
            ->assertJsonPath('data.diagnostics.suspicious_observations.0.review_state', 'NEEDS_REVIEW')
            ->assertJsonPath('data.diagnostics.suspicious_observations.0.automatic_financial_approval', false);

        $this->assertCount(1, $resp->json('data.diagnostics.suspicious_observations'));
    }

    public function test_file006_late_after_close_valid_monotonic_usage_is_billed_via_outbox_without_reopening_session(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('F006-LATE');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-F006-LATE');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-f006-1', '10.99.26.1');

        $versionId = SyntheticRoamingFixtures::createPackageVariant(
            code: 'PKG-F006-1GB',
            credentialMode: 'EQUAL_CREDENTIALS',
            dataLimitBytes: 1_000_000_000,
            timeLimitSeconds: 7200,
            validityDurationSeconds: 86400,
        );
        $voucher = app(VoucherGeneratorService::class)->generateBatch($versionId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);

        $auth = $roaming->authorize('nas-f006-1', $voucher['username'], $voucher['username'], 'sess-f006-late');
        $sessionId = (int) $auth['session_id'];
        $classToken = (string) $auth['reply_attributes']['Class'];

        // 1. Session closes cleanly at 200 MB
        $stop = $accounting->ingest('nas-f006-1', 'sess-f006-late', 'Stop', 80_000_000, 0, 120_000_000, 0, 300, $classToken, 'User-Request');
        $this->assertSame(200_000_000, $stop['delta_bytes']);
        $this->assertSame('CLOSED_VERIFIED', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));

        // 2. Valid monotonic late-after-close packet arrives with 250 MB total (+50 MB legitimate additional usage)
        $lateValid = $accounting->ingest('nas-f006-1', 'sess-f006-late', 'Stop', 100_000_000, 0, 150_000_000, 0, 340, $classToken, 'Lost-Carrier');
        $this->assertTrue($lateValid['accepted']);
        $this->assertFalse($lateValid['deduplicated']);
        $this->assertSame(50_000_000, $lateValid['delta_bytes']);
        $this->assertSame('LATE_AFTER_CLOSE_CORRECTION', $lateValid['anomaly_flag']);
        $this->assertSame('LATE_CORRECTION_ACCEPTED', $lateValid['processing_status']);

        // Session MUST stay CLOSED_VERIFIED (never reopened) and confirmed usage = 250 MB across quota, accepted_usage, and outbox
        $this->assertSame('CLOSED_VERIFIED', (string) DB::table('roaming_sessions')->where('id', $sessionId)->value('state'));
        $this->assertSame(250_000_000, (int) DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->value('confirmed_bytes_consumed'));
        $this->assertSame(250_000_000, (int) DB::table('accepted_usage_records')->where('voucher_id', $voucher['id'])->sum('delta_bytes'));
        $this->assertSame(2, DB::table('outbox_events')->where('event_type', 'usage.accepted.v1')->count());

        // 3. Re-delivery of same late packet is deduplicated cleanly (zero double debit)
        $lateDup = $accounting->ingest('nas-f006-1', 'sess-f006-late', 'Stop', 100_000_000, 0, 150_000_000, 0, 340, $classToken, 'Lost-Carrier');
        $this->assertTrue($lateDup['deduplicated']);
        $this->assertSame(0, $lateDup['delta_bytes']);
    }

    public function test_late_correction_cannot_double_spend_new_reservation_and_time_only_delta_is_preserved(): void
    {
        $partner = SyntheticRoamingFixtures::createPartner('QA-LATE');
        $network = SyntheticRoamingFixtures::createNetwork($partner, 'QA-LATE-NET');
        SyntheticRoamingFixtures::createRouter($partner, $network, 'qa-late-router', '10.99.26.10');
        $version = SyntheticRoamingFixtures::createPackageVariant('QA-LATE-PKG', 'CODE_ONLY', 1_000_000_000, 3600);
        $voucher = app(VoucherGeneratorService::class)->generateBatch($version, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];

        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);
        $first = $roaming->authorize('qa-late-router', $voucher['username'], '', 'qa-late-1');
        $class1 = (string) $first['reply_attributes']['Class'];
        $accounting->ingest('qa-late-router', 'qa-late-1', 'Stop', 100, 0, 100, 0, 60, $class1);

        // Equal bytes but higher connected time remains a legitimate correction.
        $timeOnly = $accounting->ingest('qa-late-router', 'qa-late-1', 'Stop', 100, 0, 100, 0, 70, $class1);
        $this->assertSame('LATE_CORRECTION_ACCEPTED', $timeOnly['processing_status']);
        $this->assertSame(10, (int) DB::table('accepted_usage_records')
            ->where('roaming_session_id', $first['session_id'])->where('delta_bytes', 0)->value('delta_seconds'));

        $second = $roaming->authorize('qa-late-router', $voucher['username'], '', 'qa-late-2');
        $this->assertSame('ACCEPT', $second['decision']);
        $late = $accounting->ingest('qa-late-router', 'qa-late-1', 'Stop', 150, 0, 150, 0, 80, $class1);
        $this->assertSame('LATE_OVERAGE_QUARANTINED', $late['processing_status']);
        $this->assertSame(0, $late['delta_bytes']);
        $this->assertDatabaseHas('raw_accounting_observations', [
            'receipt_uuid' => $late['receipt_uuid'],
            'roaming_session_id' => $first['session_id'],
            'input_octets_64' => 150,
            'output_octets_64' => 150,
        ]);
        $quota = DB::table('voucher_quotas')->where('voucher_id', $voucher['id'])->first();
        $this->assertSame(200, (int) $quota->confirmed_bytes_consumed);
        $this->assertSame(70, (int) $quota->confirmed_seconds_consumed);
        $this->assertSame(1_000_000_000, (int) $quota->confirmed_bytes_consumed + (int) $quota->active_bytes_reserved + (int) $quota->uncertain_bytes_locked);
        $this->assertSame(3600, (int) $quota->confirmed_seconds_consumed + (int) $quota->active_seconds_reserved + (int) $quota->uncertain_seconds_locked);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $first['session_id'], 'state' => 'CLOSED_VERIFIED']);
        $this->assertDatabaseHas('roaming_sessions', ['id' => $second['session_id'], 'state' => 'ACTIVE']);
        $this->assertSame(2, DB::table('accepted_usage_records')->where('voucher_id', $voucher['id'])->count());
    }
}
