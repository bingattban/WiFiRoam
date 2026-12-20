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
}
