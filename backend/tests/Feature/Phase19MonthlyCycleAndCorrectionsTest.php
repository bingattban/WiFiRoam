<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\FinancialAccountingDashboardService;
use App\Modules\Finance\Services\FundedIssuanceService;
use App\Modules\Finance\Services\LedgerQueryService;
use App\Modules\Settlement\Services\CrossMonthAttributionService;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\Settlement\Services\SettlementEngineService;
use App\Modules\Settlement\Services\StatementArchiveManagerService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class Phase19MonthlyCycleAndCorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private User $financeAdmin;

    private User $generalManager;

    private User $partnerAUser;

    private User $partnerBUser;

    private int $partnerAId;

    private int $partnerBId;

    private int $networkA1Id;

    private int $networkA2Id;

    private int $networkB1Id;

    private int $routerA1Id;

    private int $routerA2Id;

    private int $routerB1Id;

    private int $packageVersionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $now = now('UTC');

        $this->financeAdmin = User::create([
            'name' => 'Finance Admin 19P3',
            'email' => 'finance19p3@wifi-roam.test',
            'password' => Hash::make('AdminPass!2026'),
            'status' => 'ACTIVE',
        ]);
        $financeRoleId = (int) DB::table('roles')->where('slug', 'finance_admin')->value('id');
        DB::table('role_user')->insert([
            'user_id' => $this->financeAdmin->id,
            'role_id' => $financeRoleId,
        ]);

        $this->generalManager = User::create([
            'name' => 'General Manager 19P3',
            'email' => 'gm19p3@wifi-roam.test',
            'password' => Hash::make('AdminPass!2026'),
            'status' => 'ACTIVE',
        ]);
        $gmRoleId = (int) DB::table('roles')->where('slug', 'super_admin')->value('id');
        DB::table('role_user')->insert([
            'user_id' => $this->generalManager->id,
            'role_id' => $gmRoleId,
        ]);

        $this->partnerAId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Ghayl Roam Telecom',
            'display_name_ar' => 'غيل باوزير تجوال',
            'display_name_en' => 'Ghayl Roam',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->partnerBId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Shihr Net Co',
            'display_name_ar' => 'الشحر نت',
            'display_name_en' => 'Shihr Net',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $this->partnerAUser = User::create([
            'name' => 'Partner A 19P3',
            'email' => 'partner-a-19p3@wifi-roam.test',
            'password' => Hash::make('PartnerPass!2026'),
            'status' => 'ACTIVE',
        ]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $this->partnerAUser->id,
            'partner_id' => $this->partnerAId,
            'role_id' => $partnerRoleId,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->partnerBUser = User::create([
            'name' => 'Partner B 19P3',
            'email' => 'partner-b-19p3@wifi-roam.test',
            'password' => Hash::make('PartnerPass!2026'),
            'status' => 'ACTIVE',
        ]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $this->partnerBUser->id,
            'partner_id' => $this->partnerBId,
            'role_id' => $partnerRoleId,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->networkA1Id = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerAId,
            'code' => 'NET-GH-1',
            'name' => 'Ghayl Center',
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->networkA2Id = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerAId,
            'code' => 'NET-GH-2',
            'name' => 'Ghayl East',
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->networkB1Id = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerBId,
            'code' => 'NET-SH-1',
            'name' => 'Shihr Coast',
            'coexistence_mode' => 'LOCAL_USER_MANAGER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->routerA1Id = DB::table('routers')->insertGetId([
            'partner_id' => $this->partnerAId,
            'network_id' => $this->networkA1Id,
            'nas_identifier' => 'R19P3-A1',
            'nas_vpn_ip' => '10.19.30.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-a1',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->routerA2Id = DB::table('routers')->insertGetId([
            'partner_id' => $this->partnerAId,
            'network_id' => $this->networkA2Id,
            'nas_identifier' => 'R19P3-A2',
            'nas_vpn_ip' => '10.19.30.2',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-a2',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->routerB1Id = DB::table('routers')->insertGetId([
            'partner_id' => $this->partnerBId,
            'network_id' => $this->networkB1Id,
            'nas_identifier' => 'R19P3-B1',
            'nas_vpn_ip' => '10.19.31.1',
            'routeros_generation' => 'V6',
            'vpn_transport_type' => 'IPSEC_IKEV2',
            'radius_secret_encrypted' => 'enc-b1',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $packageId = DB::table('packages')->insertGetId([
            'code' => 'PKG-19P3-10GB',
            'name_ar' => 'باقة تجوال 10 جيجا',
            'name_en' => '10GB Roam Pack',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->packageVersionId = DB::table('package_versions')->insertGetId([
            'package_id' => $packageId,
            'version_number' => 1,
            'data_limit_bytes' => 10_000_000_000,
            'time_limit_seconds' => 30 * 86400,
            'validity_duration_seconds' => 30 * 86400,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'list_price' => '1000.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => $now->copy()->subDays(5),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        app(TariffManagerService::class)->publishTariffVersion(
            partnerId: null,
            packageId: null,
            ratePerGb: '100.0000',
            currencyCode: 'YER',
            effectiveFromUtc: $now->copy()->subYear(),
            approvedByUserId: (int) $this->financeAdmin->id,
        );
    }

    public function test_post_archival_late_corrections_are_idempotent_preserve_archive_and_link_to_origin_period(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);

        $octPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
        $novPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-11-05 12:00:00', 'UTC'));

        $vOct = $this->createFundedVoucher('B197-OCT');
        $this->postUsageAndBill($vOct, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 3_000_000_000, Carbon::parse('2026-10-15 12:00:00', 'UTC'));

        $octStmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $octPeriod->id, 'YER');
        $settlement->transitionLifecycle($octStmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($octStmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($octStmtId, 'ARCHIVED', (int) $this->financeAdmin->id);

        $archiveBefore = DB::table('statement_archives')->where('monthly_statement_id', $octStmtId)->first();
        $this->assertNotNull($archiveBefore);

        Sanctum::actingAs($this->financeAdmin);
        $payload = [
            'target_open_period_id' => (int) $novPeriod->id,
            'delta_amount' => 75.5,
            'reason_code' => 'LATE_ACCOUNTING_USAGE',
            'idempotency_key' => 'late-report-2026-10-evt-991',
            'source_event_type' => 'FINANCIAL_DISCREPANCY',
            'source_event_id' => '991',
            'explanation_text' => 'Delayed router Stop packet received after October archive.',
        ];

        // An archived origin may still have an OPEN accounting period. It is
        // never a valid destination for its own prior-period correction.
        $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", array_replace($payload, [
            'target_open_period_id' => (int) $octPeriod->id,
        ]))->assertStatus(422);
        $this->assertDatabaseCount('statement_adjustments', 0);

        $first = $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", $payload)
            ->assertStatus(201)
            ->assertJsonPath('data.adjustment.origin_statement_id', $octStmtId)
            ->assertJsonPath('data.adjustment.origin_accounting_period_id', (int) $octPeriod->id)
            ->assertJsonPath('data.adjustment.target_open_period_id', (int) $novPeriod->id)
            ->assertJsonPath('data.adjustment.delta_amount', '75.5000');

        $adjId = (int) $first->json('data.adjustment.id');

        // Repeated late report with same idempotency_key must NOT create a second correction or journal entry
        $second = $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", $payload)
            ->assertStatus(201)
            ->assertJsonPath('data.adjustment.id', $adjId);

        $this->assertSame($adjId, (int) $second->json('data.adjustment.id'));
        $this->assertSame(1, DB::table('statement_adjustments')->where('origin_statement_id', $octStmtId)->count());

        $decPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-12-05 12:00:00', 'UTC'));
        $otherStatementId = $settlement->generateOrRefreshStatement($this->partnerBId, (int) $octPeriod->id, 'YER');
        $settlement->transitionLifecycle($otherStatementId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($otherStatementId, 'RECONCILED', (int) $this->financeAdmin->id);

        $this->postJson("/api/v1/admin/statements/{$otherStatementId}/adjustments", $payload)->assertStatus(409)
            ->assertJsonPath('error.code', 'ADJUSTMENT_IDEMPOTENCY_CONFLICT');
        foreach ([
            ['target_open_period_id' => (int) $decPeriod->id],
            ['delta_amount' => 76.5],
            ['reason_code' => 'DIFFERENT_REASON'],
            ['source_event_type' => 'EXTERNAL_EVIDENCE'],
            ['source_event_id' => '992'],
            ['explanation_text' => 'Different explanation.'],
        ] as $conflict) {
            $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", array_replace($payload, $conflict))
                ->assertStatus(409)->assertJsonPath('error.code', 'ADJUSTMENT_IDEMPOTENCY_CONFLICT');
        }
        $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", array_replace($payload, ['delta_amount' => '75.5000']))
            ->assertStatus(201)
            ->assertJsonPath('data.adjustment.id', $adjId);
        $this->assertSame(1, DB::table('statement_adjustments')->where('idempotency_key', $payload['idempotency_key'])->count());
        $this->assertSame(1, DB::table('journal_entries')->where('event_type', 'PRIOR_PERIOD_STATEMENT_ADJUSTMENT')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'settlement.late_adjustment_posted')->count());

        // Original archived statement and snapshot remain completely untouched
        $archiveAfter = DB::table('statement_archives')->where('monthly_statement_id', $octStmtId)->first();
        $this->assertSame($archiveBefore->snapshot_sha256, $archiveAfter->snapshot_sha256);
        $this->assertSame($archiveBefore->snapshot_json, $archiveAfter->snapshot_json);

        // November open statement reflects the linked +75.5000 adjustment
        $novStmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $novPeriod->id, 'YER');
        $novStmt = DB::table('monthly_statements')->where('id', $novStmtId)->first();
        $this->assertSame('75.5000', (string) $novStmt->adjustments_amount);
        $this->assertSame('75.5000', (string) $novStmt->net_payable_amount);

        // A refresh in another currency must not overwrite a statement's existing amounts.
        try {
            $settlement->generateOrRefreshStatement($this->partnerAId, (int) $novPeriod->id, 'USD');
            $this->fail('Statement currency mismatch must be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Statement currency is immutable', $e->getMessage());
        }
        $this->assertEquals($novStmt, DB::table('monthly_statements')->where('id', $novStmtId)->first());

        // A later period with only a different serving network cannot inherit
        // an unattributed historical correction merely because it is the only line.
        $vNov = $this->createFundedVoucher('B197-NOV');
        $this->postUsageAndBill($vNov, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 1_000_000_000, Carbon::parse('2026-11-05 12:00:00', 'UTC'));
        $settlement->generateOrRefreshStatement($this->partnerAId, (int) $novPeriod->id, 'YER');
        $summary = app(SettlementEngineService::class)->calculatePayableSummary($novStmtId);
        $this->assertSame('175.5000', $summary['net_payable_amount']);
        $this->assertTrue($summary['network_allocation_review_required']);
        $this->assertSame($this->networkA2Id, $summary['network_allocations'][0]['network_id']);
        $this->assertNull($summary['network_allocations'][0]['remaining_payable_balance']);

        // Traceable via GET /admin/statements/{id}/adjustments on both origin and target
        $this->getJson("/api/v1/admin/statements/{$octStmtId}/adjustments")
            ->assertOk()
            ->assertJsonCount(1, 'data.originating');
        $this->getJson("/api/v1/admin/statements/{$novStmtId}/adjustments")
            ->assertOk()
            ->assertJsonCount(1, 'data.applied_in_period');

        $this->assertTrue(app(LedgerQueryService::class)->trialBalance(null, 'YER')['is_balanced']);

        $longKeyPayload = array_replace($payload, ['idempotency_key' => str_repeat('k', 128)]);
        $longKeyId = $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", $longKeyPayload)
            ->assertStatus(201)->json('data.adjustment.id');
        $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", $longKeyPayload)
            ->assertStatus(201)->assertJsonPath('data.adjustment.id', $longKeyId);
        $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", array_replace($payload, ['idempotency_key' => '']))
            ->assertStatus(422);
        $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", array_replace($payload, ['idempotency_key' => 'overflow', 'delta_amount' => '100000000000000.0000']))
            ->assertStatus(422);
    }

    public function test_cross_month_diagnostic_is_read_only_and_unposted_zero_byte_records_require_review(): void
    {
        $voucherId = $this->createFundedVoucher('B198-READONLY');
        $start = Carbon::parse('2027-04-30 20:50:00', 'UTC');
        $stop = Carbon::parse('2027-04-30 21:10:00', 'UTC');
        $sessionId = $this->createSessionRow($voucherId, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, $start, $stop, 0);
        $this->insertAcceptedUsage($sessionId, $voucherId, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 0, $stop);
        $periodsBefore = DB::table('accounting_periods')->orderBy('id')->get()->all();

        Sanctum::actingAs($this->financeAdmin);
        $this->getJson("/api/v1/admin/sessions/{$sessionId}/cross-month-attribution")
            ->assertOk()
            ->assertJsonPath('data.attribution.start_period_code', '2027-04')
            ->assertJsonPath('data.attribution.stop_period_code', '2027-05')
            ->assertJsonPath('data.attribution.total_accepted_records', 1)
            ->assertJsonPath('data.attribution.total_confirmed_records', 0)
            ->assertJsonPath('data.attribution.reconciled_without_loss_or_duplication', false);
        Sanctum::actingAs($this->partnerAUser);
        $this->getJson("/api/v1/admin/sessions/{$sessionId}/cross-month-attribution")->assertForbidden();
        $this->assertEquals($periodsBefore, DB::table('accounting_periods')->orderBy('id')->get()->all());
    }

    public function test_cross_month_sessions_preserve_measured_split_vs_unsplit_and_route_late_archived_usage_via_adjustment(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);
        $crossMonth = app(CrossMonthAttributionService::class);
        $billing = app(UsageBillingService::class);

        $octPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-10-31 20:00:00', 'UTC')); // 23:00 Asia/Aden
        $novPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-10-31 21:30:00', 'UTC')); // 00:30 Nov 1 Asia/Aden

        app(TariffManagerService::class)->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', Carbon::parse('2026-10-01', 'UTC'), $this->partnerAId);

        // Case A: Session spanning month-end WITH measured interim before midnight (Oct) + Stop after midnight (Nov)
        $vSplit = $this->createFundedVoucher('B198-SPLIT');
        $sessionSplitId = $this->createSessionRow(
            voucherId: $vSplit,
            partnerId: $this->partnerAId,
            networkId: $this->networkA1Id,
            routerId: $this->routerA1Id,
            startedAtUtc: Carbon::parse('2026-10-31 20:30:00', 'UTC'), // 23:30 Oct 31 Asia/Aden
            stoppedAtUtc: Carbon::parse('2026-10-31 21:30:00', 'UTC'), // 00:30 Nov 01 Asia/Aden
            totalBytes: 3_000_000_000,
        );
        $u1 = $this->insertAcceptedUsage($sessionSplitId, $vSplit, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 1_000_000_000, Carbon::parse('2026-10-31 20:50:00', 'UTC'), 'Interim-Update');
        $u2 = $this->insertAcceptedUsage($sessionSplitId, $vSplit, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 2_000_000_000, Carbon::parse('2026-10-31 21:30:00', 'UTC'), 'Stop');
        $billing->processAcceptedUsage($u1);
        $billing->processAcceptedUsage($u2);

        $splitAnalysis = $crossMonth->analyzeSessionCrossMonthAttribution($sessionSplitId);
        $this->assertTrue($splitAnalysis['spans_month_boundary']);
        $this->assertSame(CrossMonthAttributionService::CLASSIFICATION_CROSS_MONTH_MEASURED_SPLIT, $splitAnalysis['classification']);
        $this->assertTrue($splitAnalysis['reconciled_without_loss_or_duplication']);
        $this->assertSame(3_000_000_000, $splitAnalysis['total_accepted_bytes']);
        $this->assertSame(3_000_000_000, $splitAnalysis['total_confirmed_posted_bytes']);
        $this->assertSame('2026-10', $splitAnalysis['period_allocations'][0]['period_code']);
        $this->assertSame(1_000_000_000, $splitAnalysis['period_allocations'][0]['confirmed_posted_bytes']);
        $this->assertSame('YER', $splitAnalysis['period_allocations'][0]['confirmed_amounts_by_currency'][0]['currency_code']);
        $this->assertSame($splitAnalysis['period_allocations'][0]['confirmed_amount'], $splitAnalysis['period_allocations'][0]['confirmed_amounts_by_currency'][0]['amount']);
        $this->assertSame('2026-11', $splitAnalysis['period_allocations'][1]['period_code']);
        $this->assertSame(2_000_000_000, $splitAnalysis['period_allocations'][1]['confirmed_posted_bytes']);

        // Case B: Session spanning month-end WITHOUT pre-boundary interim (Stop only in Nov) -> NO synthetic split
        $vUnsplit = $this->createFundedVoucher('B198-UNSPLIT');
        $sessionUnsplitId = $this->createSessionRow(
            voucherId: $vUnsplit,
            partnerId: $this->partnerAId,
            networkId: $this->networkA1Id,
            routerId: $this->routerA1Id,
            startedAtUtc: Carbon::parse('2026-10-31 20:45:00', 'UTC'),
            stoppedAtUtc: Carbon::parse('2026-10-31 21:15:00', 'UTC'),
            totalBytes: 1_500_000_000,
        );
        $u3 = $this->insertAcceptedUsage($sessionUnsplitId, $vUnsplit, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 1_500_000_000, Carbon::parse('2026-10-31 21:15:00', 'UTC'), 'Stop');
        $billing->processAcceptedUsage($u3);

        Sanctum::actingAs($this->financeAdmin);
        $this->getJson("/api/v1/admin/sessions/{$sessionUnsplitId}/cross-month-attribution")
            ->assertOk()
            ->assertJsonPath('data.attribution.classification', CrossMonthAttributionService::CLASSIFICATION_CROSS_MONTH_STOP_OBSERVED_UNSPLIT)
            ->assertJsonPath('data.attribution.measurement_basis', 'OBSERVATION_TIMESTAMP_NO_SYNTHETIC_SPLIT')
            ->assertJsonPath('data.attribution.estimated_unconfirmed_pre_boundary_bytes', null)
            ->assertJsonPath('data.attribution.reconciled_without_loss_or_duplication', true);

        // Case C: Archive October, then receive late accepted usage observed in October -> routed via idempotent linked adjustment into November without mutating October archive
        $octStmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $octPeriod->id, 'YER');
        $settlement->transitionLifecycle($octStmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($octStmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($octStmtId, 'ARCHIVED', (int) $this->financeAdmin->id);
        $octArchiveSha = (string) DB::table('statement_archives')->where('monthly_statement_id', $octStmtId)->value('snapshot_sha256');

        $lateUsageId = $this->insertAcceptedUsage($sessionSplitId, $vSplit, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 500_000_000, Carbon::parse('2026-10-31 20:59:00', 'UTC'), 'Stop');
        $firstReconcile = $crossMonth->reconcileLateAcceptedUsageAfterArchival($lateUsageId, (int) $novPeriod->id, (int) $this->financeAdmin->id);
        $this->assertFalse($firstReconcile['duplicate_prevented']);
        $this->assertSame('45.0000', $firstReconcile['delta_amount']);

        // Replay of the exact same late accepted usage does NOT create a second adjustment
        $replayReconcile = $crossMonth->reconcileLateAcceptedUsageAfterArchival($lateUsageId, (int) $novPeriod->id, (int) $this->financeAdmin->id);
        $this->assertTrue($replayReconcile['duplicate_prevented']);
        $this->assertSame($firstReconcile['adjustment_id'], $replayReconcile['adjustment_id']);

        $decPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-12-05 12:00:00', 'UTC'));
        try {
            $crossMonth->reconcileLateAcceptedUsageAfterArchival($lateUsageId, (int) $decPeriod->id, (int) $this->financeAdmin->id);
            $this->fail('Expected conflicting late usage replay to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('different payload', $e->getMessage());
        }

        $entitlement = DB::table('partner_entitlements')->where('accepted_usage_id', $lateUsageId)->firstOrFail();
        $this->assertSame('50.0000', (string) $entitlement->gross_amount);
        $this->assertSame('5.0000', (string) $entitlement->platform_commission_amount);
        $this->assertSame((int) $entitlement->id, $billing->processAcceptedUsage($lateUsageId));
        $this->assertDatabaseHas('statement_adjustments', [
            'id' => $firstReconcile['adjustment_id'],
            'linked_entitlement_id' => $entitlement->id,
            'journal_entry_id' => $entitlement->journal_entry_id,
        ]);
        $this->assertDatabaseMissing('journal_entries', ['event_type' => 'PRIOR_PERIOD_STATEMENT_ADJUSTMENT']);
        $this->assertSame(1, DB::table('partner_entitlements')->where('accepted_usage_id', $lateUsageId)->count());

        // A second genuinely accepted event enters through the real durable outbox.
        $vLate = $this->createFundedVoucher('B198-LATE-A2');
        $lateSession = $this->createSessionRow($vLate, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, Carbon::parse('2026-10-30 10:00:00', 'UTC'), Carbon::parse('2026-10-30 10:10:00', 'UTC'), 100_000_000);
        $autoUsageId = $this->insertAcceptedUsage($lateSession, $vLate, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 100_000_000, Carbon::parse('2026-10-30 10:10:00', 'UTC'));
        DB::table('outbox_events')->insert([
            'event_uuid' => Str::uuid()->toString(),
            'event_type' => 'usage.accepted.v1',
            'idempotency_key' => 'usage:'.$autoUsageId,
            'payload_json' => json_encode(['accepted_usage_id' => $autoUsageId], JSON_THROW_ON_ERROR),
            'status' => 'PENDING',
        ]);
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'UTC'));
        try {
            $this->assertSame(1, $billing->processPendingOutbox());
            $this->assertSame(0, $billing->processPendingOutbox());
        } finally {
            $this->travelBack();
        }
        $this->assertDatabaseHas('outbox_events', ['idempotency_key' => 'usage:'.$autoUsageId, 'status' => 'COMPLETED']);
        $auto = DB::table('partner_entitlements')->where('accepted_usage_id', $autoUsageId)->firstOrFail();
        $this->assertSame('9.0000', (string) $auto->net_partner_amount);
        $this->assertSame((int) $novPeriod->id, (int) $auto->accounting_period_id);
        $this->assertDatabaseHas('statement_adjustments', [
            'linked_entitlement_id' => $auto->id,
            'journal_entry_id' => $auto->journal_entry_id,
            'created_by_user_id' => null,
        ]);
        $this->assertSame(2, DB::table('statement_adjustments')->whereNotNull('linked_entitlement_id')->count());

        // A positive but sub-unit late event is durable rating evidence, not a
        // zero-value financial journal or adjustment in a closed period.
        $microVoucher = $this->createFundedVoucher('B198-LATE-MICRO');
        $microSession = $this->createSessionRow($microVoucher, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, Carbon::parse('2026-10-30 11:00:00', 'UTC'), Carbon::parse('2026-10-30 11:01:00', 'UTC'), 1);
        $microUsage = $this->insertAcceptedUsage($microSession, $microVoucher, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 1, Carbon::parse('2026-10-30 11:01:00', 'UTC'));
        $micro = $crossMonth->reconcileLateAcceptedUsageAfterArchival($microUsage, (int) $novPeriod->id, (int) $this->financeAdmin->id);
        $this->assertNull($micro['adjustment_id']);
        $this->assertSame('0.0000', $micro['delta_amount']);
        $this->assertFalse($micro['duplicate_prevented']);
        $this->assertDatabaseHas('partner_entitlements', ['accepted_usage_id' => $microUsage, 'billable_bytes' => 1, 'journal_entry_id' => null, 'gross_amount' => '0.0000']);
        $this->assertTrue($crossMonth->reconcileLateAcceptedUsageAfterArchival($microUsage, (int) $novPeriod->id, (int) $this->financeAdmin->id)['duplicate_prevented']);
        $this->assertSame(2, DB::table('statement_adjustments')->whereNotNull('linked_entitlement_id')->count());

        $novStmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $novPeriod->id, 'YER');
        $summary = app(SettlementEngineService::class)->calculatePayableSummary($novStmtId);
        $this->assertSame('369.0000', $summary['net_payable_amount']);
        $this->assertFalse($summary['network_allocation_review_required']);
        $this->assertSame('360.0000', $summary['network_allocations'][0]['confirmed_entitlement_amount']);
        $this->assertSame('9.0000', $summary['network_allocations'][1]['confirmed_entitlement_amount']);
        $this->assertTrue(app(LedgerQueryService::class)->trialBalance(null, 'YER')['is_balanced']);

        $analysis = $crossMonth->analyzeSessionCrossMonthAttribution($sessionSplitId);
        $this->assertSame(1_500_000_000, $analysis['period_allocations'][0]['measured_accepted_bytes']);
        $this->assertSame(1_000_000_000, $analysis['period_allocations'][0]['confirmed_posted_bytes']);
        $this->assertSame(2_500_000_000, $analysis['period_allocations'][1]['confirmed_posted_bytes']);
        $this->assertTrue($analysis['reconciled_without_loss_or_duplication']);

        // An old standalone correction cannot be converted by inventing
        // provenance or posting the usage a second time.
        $legacyUsageId = $this->insertAcceptedUsage($lateSession, $vLate, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 100_000_000, Carbon::parse('2026-10-30 10:11:00', 'UTC'));
        $before = DB::table('journal_entries')->count();
        $this->postJson("/api/v1/admin/statements/{$octStmtId}/adjustments", [
            'target_open_period_id' => (int) $novPeriod->id,
            'delta_amount' => '10.0000',
            'reason_code' => 'LATE_ACCOUNTING_USAGE',
            'idempotency_key' => 'manual-late-duplicate',
            'source_event_type' => 'LATE_ACCEPTED_USAGE',
            'source_event_id' => (string) $legacyUsageId,
        ])->assertStatus(422);
        $this->assertSame($before, DB::table('journal_entries')->count());

        $legacyAdjustmentId = $settlement->postLateAdjustment($octStmtId, (int) $novPeriod->id, '10.0000', 'LEGACY_FIXTURE', (int) $this->financeAdmin->id, 'legacy-fixture');
        DB::table('statement_adjustments')->where('id', $legacyAdjustmentId)->update([
            'idempotency_key' => 'late-usage:'.$legacyUsageId,
            'source_event_type' => 'LATE_ACCEPTED_USAGE',
            'source_event_id' => (string) $legacyUsageId,
        ]);
        try {
            $billing->processAcceptedUsage($legacyUsageId);
            $this->fail('Legacy standalone correction must require review.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('LEGACY_LATE_USAGE_REVIEW_REQUIRED', $e->getMessage());
        }
        $this->assertDatabaseMissing('partner_entitlements', ['accepted_usage_id' => $legacyUsageId]);
        $this->assertSame($before + 1, DB::table('journal_entries')->count());

        // October archive untouched
        $this->assertSame($octArchiveSha, (string) DB::table('statement_archives')->where('monthly_statement_id', $octStmtId)->value('snapshot_sha256'));
    }

    public function test_partner_read_only_statements_payments_archives_and_exports_enforce_strict_tenant_scope(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);
        $engine = app(SettlementEngineService::class);

        $period = $periods->resolveOrCreateForUtc(Carbon::parse('2026-11-10 10:00:00', 'UTC'));
        $vA = $this->createFundedVoucher('B199-A');
        $vB = $this->createFundedVoucher('B199-B');
        $this->postUsageAndBill($vA, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 2_000_000_000, Carbon::parse('2026-11-10 10:00:00', 'UTC'));
        $this->postUsageAndBill($vB, $this->partnerBId, $this->networkB1Id, $this->routerB1Id, 3_000_000_000, Carbon::parse('2026-11-10 10:05:00', 'UTC'));

        $stmtAId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $period->id, 'YER');
        $stmtBId = $settlement->generateOrRefreshStatement($this->partnerBId, (int) $period->id, 'YER');

        $settlement->transitionLifecycle($stmtAId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($stmtAId, 'RECONCILED', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($stmtAId, 'ARCHIVED', (int) $this->financeAdmin->id);
        $engine->allocateApprovedPayment($stmtAId, '100.0000', 'PAY-199-A1', 'k-199-a1', (int) $this->financeAdmin->id, networkAllocations: [['network_id' => $this->networkA1Id, 'amount' => '100.0000']]);

        $archiveId = (int) DB::table('statement_archives')->where('monthly_statement_id', $stmtAId)->value('id');
        $financialRoutes = [
            '/api/v1/partner/statements',
            "/api/v1/partner/statements/{$stmtAId}",
            "/api/v1/partner/statements/{$stmtAId}/payments",
            '/api/v1/partner/archives',
            "/api/v1/partner/archives/{$archiveId}",
            '/api/v1/partner/financial-dashboard',
        ];

        foreach (['support_agent', 'network_ops'] as $role) {
            $staff = User::create([
                'name' => $role,
                'email' => "{$role}-19p3@wifi-roam.test",
                'password' => Hash::make('AdminPass!2026'),
                'status' => 'ACTIVE',
            ]);
            DB::table('role_user')->insert([
                'user_id' => $staff->id,
                'role_id' => DB::table('roles')->where('slug', $role)->value('id'),
            ]);
            Sanctum::actingAs($staff);
            foreach ($financialRoutes as $route) {
                $this->getJson($route)->assertForbidden();
            }
        }

        Sanctum::actingAs($this->financeAdmin);
        foreach ($financialRoutes as $route) {
            $this->getJson($route)->assertOk();
        }

        // Partner A can read its own statements, detail, payments, archives, and CSV export
        Sanctum::actingAs($this->partnerAUser);
        $this->getJson('/api/v1/partner/statements?period_code=2026-11')
            ->assertOk()
            ->assertJsonCount(1, 'data.statements')
            ->assertJsonPath('data.statements.0.id', $stmtAId);
        $this->getJson("/api/v1/partner/statements/{$stmtAId}")->assertOk();
        $this->getJson('/api/v1/partner/archives')->assertOk()->assertJsonCount(1, 'data.archives');
        $this->getJson("/api/v1/partner/archives/{$archiveId}")->assertOk();
        $this->getJson('/api/v1/partner/financial-dashboard')->assertOk();
        $this->getJson("/api/v1/partner/statements/{$stmtAId}/payments")
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'PARTIAL')
            ->assertJsonCount(1, 'data.payments');
        $this->postJson('/api/v1/exports/statements', ['partner_id' => $this->partnerAId])
            ->assertOk();

        // Partner A CANNOT query, view, inspect payments, export, or mutate Partner B or admin actions
        $this->getJson("/api/v1/partner/statements?partner_id={$this->partnerBId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');
        $this->getJson("/api/v1/partner/statements/{$stmtBId}")->assertStatus(403);
        $this->getJson("/api/v1/partner/statements/{$stmtBId}/payments")->assertStatus(403);
        $this->postJson('/api/v1/exports/statements', ['partner_id' => $this->partnerBId])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_CROSS_TENANT');
        $this->postJson("/api/v1/admin/statements/{$stmtAId}/transition", ['target_status' => 'ARCHIVED'])->assertStatus(403);
        $this->postJson("/api/v1/admin/statements/{$stmtAId}/payments", [
            'amount' => 50,
            'payment_reference' => 'HACK-1',
            'idempotency_key' => 'hack-1',
        ])->assertStatus(403);
        $this->postJson("/api/v1/admin/statements/{$stmtAId}/adjustments", [
            'target_open_period_id' => (int) $period->id,
            'delta_amount' => 10,
            'reason_code' => 'HACK',
            'idempotency_key' => 'hack-adj-1',
        ])->assertStatus(403);
    }

    public function test_complete_monthly_accounting_cycle_qualification_reconciles_usage_quota_ledger_statements_payments_archive_and_adjustments(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);
        $engine = app(SettlementEngineService::class);
        $archiveManager = app(StatementArchiveManagerService::class);
        $ledgerQuery = app(LedgerQueryService::class);

        // 1. Open October & November periods (Asia/Aden)
        $octPeriod = $periods->resolveOrCreateByCode('2026-10', 'Asia/Aden');
        $novPeriod = $periods->resolveOrCreateByCode('2026-11', 'Asia/Aden');

        // 2. Accumulation: multi-network synthetic usage for Partner A (A1: 3 GB, A2: 2 GB = 5 GB -> 500 YER)
        $v1 = $this->createFundedVoucher('QUAL-1910-V1');
        $v2 = $this->createFundedVoucher('QUAL-1910-V2');
        $this->postUsageAndBill($v1, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 3_000_000_000, Carbon::parse('2026-10-12 08:00:00', 'UTC'));
        $this->postUsageAndBill($v2, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 2_000_000_000, Carbon::parse('2026-10-18 14:00:00', 'UTC'));

        // 3. Statement generation -> review -> reconciliation -> immutable archival
        $octStmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $octPeriod->id, 'YER');
        $settlement->transitionLifecycle($octStmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($octStmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $archivedOct = $settlement->transitionLifecycle($octStmtId, 'ARCHIVED', (int) $this->financeAdmin->id);

        $this->assertSame('ARCHIVED', $archivedOct->lifecycle_status);
        $this->assertSame('UNPAID', $archivedOct->payment_status);
        $this->assertSame(5_000_000_000, (int) $archivedOct->total_confirmed_bytes);
        $this->assertSame('500.0000', (string) $archivedOct->net_payable_amount);

        $archiveRow = DB::table('statement_archives')->where('monthly_statement_id', $octStmtId)->first();
        $this->assertNotNull($archiveRow);
        $archiveId = (int) $archiveRow->id;
        $origSha = (string) $archiveRow->snapshot_sha256;

        // 4. Partial payment (200 YER) -> PARTIAL, remaining 300 YER
        $engine->allocateApprovedPayment($octStmtId, '200.0000', 'QUAL-BANK-001', 'qual-pay-1', (int) $this->financeAdmin->id, 'BANK_TRANSFER', networkAllocations: [['network_id' => $this->networkA1Id, 'amount' => '200.0000']]);
        $midSummary = $engine->calculatePayableSummary($octStmtId);
        $this->assertSame('PARTIAL', $midSummary['derived_payment_status']);
        $this->assertSame('300.0000', $midSummary['remaining_payable_balance']);
        $this->assertSame('200.0000', $midSummary['network_allocations'][0]['allocated_paid_amount']);
        $this->assertSame('100.0000', $midSummary['network_allocations'][0]['remaining_payable_balance']);
        $this->assertSame('0.0000', $midSummary['network_allocations'][1]['allocated_paid_amount']);
        $this->assertSame('200.0000', $midSummary['network_allocations'][1]['remaining_payable_balance']);
        $this->assertSame('0.0000', $midSummary['unallocated_legacy_paid_amount']);

        // 5. Final payment (300 YER) -> PAID, remaining 0.0000
        $engine->allocateApprovedPayment($octStmtId, '300.0000', 'QUAL-BANK-002', 'qual-pay-2', (int) $this->financeAdmin->id, 'BANK_TRANSFER', networkAllocations: [
            ['network_id' => $this->networkA1Id, 'amount' => '100.0000'],
            ['network_id' => $this->networkA2Id, 'amount' => '200.0000'],
        ]);
        $finalSummary = $engine->calculatePayableSummary($octStmtId);
        $this->assertSame('PAID', $finalSummary['derived_payment_status']);
        $this->assertSame('0.0000', $finalSummary['remaining_payable_balance']);
        $this->assertSame('0.0000', $finalSummary['network_allocations'][0]['remaining_payable_balance']);
        $this->assertSame('0.0000', $finalSummary['network_allocations'][1]['remaining_payable_balance']);
        $this->assertDatabaseCount('settlement_payment_allocations', 3);

        // 6. Post-archival linked correction (+50 YER) posted into OPEN November period
        $settlement->postLateAdjustment(
            originStatementId: $octStmtId,
            targetOpenPeriodId: (int) $novPeriod->id,
            deltaAmount: '50.0000',
            reasonCode: 'LATE_ACCOUNTING_USAGE',
            actorUserId: (int) $this->financeAdmin->id,
            idempotencyKey: 'qual-late-adj-1',
            sourceEventType: 'FINANCIAL_DISCREPANCY',
            sourceEventId: 'qual-evt-1',
        );

        // 7. Full reconciliation assertions:
        //    - Accepted usage bytes == statement confirmed bytes == 5 GB
        $sumUsageBytes = (int) DB::table('accepted_usage_records')->where('partner_id', $this->partnerAId)->sum('delta_bytes');
        $this->assertSame(5_000_000_000, $sumUsageBytes);
        //    - Quota reservations sum == 5 GB
        $sumReservedBytes = (int) DB::table('quota_reservations')->where('partner_id', $this->partnerAId)->sum('reserved_bytes');
        $this->assertSame(5_000_000_000, $sumReservedBytes);
        //    - October archive preserved & cryptographically verified
        $verification = $archiveManager->verifyArchiveIntegrity($archiveId);
        $this->assertTrue($verification['verified']);
        $this->assertSame($origSha, $verification['computed_sha256']);
        //    - November open statement carries the +50 YER linked adjustment
        $novStmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $novPeriod->id, 'YER');
        $this->assertSame('50.0000', (string) DB::table('monthly_statements')->where('id', $novStmtId)->value('net_payable_amount'));
        //    - Ledger trial balance is strictly balanced (debits == credits)
        $trialBalance = $ledgerQuery->trialBalance(null, 'YER');
        $this->assertTrue($trialBalance['is_balanced']);
        $this->assertSame($trialBalance['total_debits'], $trialBalance['total_credits']);
    }

    public function test_explicit_network_allocations_reject_cross_scope_and_mismatches_and_legacy_is_not_distributed(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);
        $engine = app(SettlementEngineService::class);
        $period = $periods->resolveOrCreateByCode('2026-09', 'Asia/Aden');
        $at = Carbon::parse('2026-09-15 08:00:00', 'UTC');
        $v1 = $this->createFundedVoucher('NETWORK-PAY-A1');
        $v2 = $this->createFundedVoucher('NETWORK-PAY-A2');
        $this->postUsageAndBill($v1, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 3_000_000_000, $at);
        $this->postUsageAndBill($v2, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 2_000_000_000, $at->copy()->addMinute());
        $statementId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $period->id, 'YER');
        $settlement->transitionLifecycle($statementId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($statementId, 'RECONCILED', (int) $this->financeAdmin->id);

        Sanctum::actingAs($this->generalManager);
        foreach ([
            [['network_id' => $this->networkB1Id, 'amount' => '100.0000']],
            [['network_id' => $this->networkA1Id, 'amount' => '99.0000']],
            [['network_id' => $this->networkA1Id, 'amount' => '50.0000'], ['network_id' => $this->networkA1Id, 'amount' => '50.0000']],
        ] as $allocations) {
            $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
                'amount' => '100.0000',
                'payment_reference' => 'NETWORK-INVALID',
                'idempotency_key' => 'NETWORK-INVALID',
                'network_allocations' => $allocations,
            ])->assertStatus(422);
        }
        $this->assertDatabaseCount('settlement_payments', 0);
        $this->assertDatabaseCount('settlement_payment_allocations', 0);

        $first = $engine->allocateApprovedPayment($statementId, '300.0000', 'NETWORK-A1', 'NETWORK-A1', (int) $this->financeAdmin->id, networkAllocations: [
            ['network_id' => $this->networkA1Id, 'amount' => '300.0000'],
        ]);
        $summary = $engine->calculatePayableSummary($statementId);
        $this->assertSame('200.0000', $summary['remaining_payable_balance']);
        $this->assertSame('0.0000', $summary['network_allocations'][0]['remaining_payable_balance']);
        $this->assertSame('200.0000', $summary['network_allocations'][1]['remaining_payable_balance']);

        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '100.0000',
            'payment_reference' => 'NETWORK-EXCESS',
            'idempotency_key' => 'NETWORK-EXCESS',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '100.0000']],
        ])->assertStatus(422);
        $this->assertDatabaseCount('settlement_payments', 1);

        // Emulate a row imported from the pre-allocation schema; retain its exact
        // original payment, journal and statement totals. No implicit distribution.
        DB::table('settlement_payment_allocations')->where('settlement_payment_id', $first)->delete();
        $legacy = $engine->calculatePayableSummary($statementId);
        $this->assertSame('300.0000', $legacy['unallocated_legacy_paid_amount']);
        $this->assertSame('200.0000', $legacy['remaining_payable_balance']);
        $this->assertTrue($legacy['network_allocation_review_required']);

        // Dashboard keeps the statement-level obligation accurate while leaving ambiguous legacy
        // cash unapplied to individual networks until evidence-backed reconciliation.
        $dashboard = app(FinancialAccountingDashboardService::class)->getAdminAccountingDashboard(
            periodCode: '2026-09',
            partnerId: $this->partnerAId,
            currencyCode: 'YER',
        );
        $this->assertSame('300.0000', $dashboard['settlements']['unallocated_legacy_paid_amount']);
        $this->assertSame('200.0000', $dashboard['settlements']['outstanding_obligations_amount']);
        $this->assertTrue($dashboard['settlements']['legacy_reconciliation_required']);
        $this->assertSame(['300.0000', '200.0000'], collect($dashboard['networks'])
            ->sortBy('network_id')->pluck('outstanding_amount')->values()->all());
        $this->assertNull($legacy['network_allocations'][0]['remaining_payable_balance']);
        $this->assertNull($legacy['network_allocations'][1]['remaining_payable_balance']);
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '100.0000',
            'payment_reference' => 'NETWORK-LEGACY-PENDING',
            'idempotency_key' => 'NETWORK-LEGACY-PENDING',
            'network_allocations' => [['network_id' => $this->networkA2Id, 'amount' => '100.0000']],
        ])->assertStatus(422)->assertJsonPath('error.code', 'SETTLEMENT_PAYMENT_REJECTED');
        $this->assertDatabaseCount('settlement_payments', 1);

        Sanctum::actingAs($this->partnerAUser);
        $this->getJson("/api/v1/partner/statements/{$statementId}")
            ->assertOk()
            ->assertJsonPath('data.unallocated_legacy_paid_amount', '300.0000')
            ->assertJsonPath('data.networks.0.remaining_payable_balance', null)
            ->assertJsonPath('data.networks.1.remaining_payable_balance', null);
        Sanctum::actingAs($this->partnerBUser);
        $this->getJson("/api/v1/partner/statements/{$statementId}")->assertStatus(403);
    }

    private function createFundedVoucher(string $ref): int
    {
        $batch = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $this->packageVersionId,
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: (int) $this->financeAdmin->id,
            fundingReference: $ref,
        );
        $voucherId = (int) $batch['vouchers'][0]['id'];

        app(FundedIssuanceService::class)->issueFundedCommercialSale(
            voucherId: $voucherId,
            idempotencyKey: 'sale-19p3-'.$ref,
            actorUserId: (int) $this->financeAdmin->id,
            externalSourceReference: 'EXT-19P3-'.$ref,
        );

        return $voucherId;
    }

    private function createSessionRow(
        int $voucherId,
        int $partnerId,
        int $networkId,
        int $routerId,
        Carbon $startedAtUtc,
        Carbon $stoppedAtUtc,
        int $totalBytes,
    ): int {
        $reservationId = DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'partner_id' => $partnerId,
            'router_id' => $routerId,
            'reserved_bytes' => $totalBytes,
            'reserved_seconds' => 0,
            'state' => 'RELEASED_VERIFIED',
            'created_at_utc' => $startedAtUtc,
            'closed_at_utc' => $stoppedAtUtc,
        ]);

        return DB::table('roaming_sessions')->insertGetId([
            'session_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'reservation_id' => $reservationId,
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'router_id' => $routerId,
            'nas_identifier' => 'NAS-'.$routerId,
            'acct_session_id' => 'ACCT-'.Str::random(10),
            'class_token' => 'CLS-'.Str::uuid()->toString(),
            'state' => 'CLOSED_VERIFIED',
            'last_accepted_octets' => $totalBytes,
            'last_accepted_seconds' => 1800,
            'started_at_utc' => $startedAtUtc->format('Y-m-d H:i:s.u'),
            'stopped_at_utc' => $stoppedAtUtc->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function insertAcceptedUsage(
        int $sessionId,
        int $voucherId,
        int $partnerId,
        int $networkId,
        int $routerId,
        int $deltaBytes,
        Carbon $observedAtUtc,
        string $statusType = 'Stop',
    ): int {
        $rawId = DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', Str::uuid()->toString()),
            'router_id' => $routerId,
            'roaming_session_id' => $sessionId,
            'status_type' => $statusType,
            'input_octets_64' => $deltaBytes,
            'output_octets_64' => 0,
            'session_time_seconds' => 600,
            'received_at_utc' => $observedAtUtc,
        ]);

        return DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'usage-19p3-'.Str::uuid()->toString(),
            'raw_observation_id' => $rawId,
            'roaming_session_id' => $sessionId,
            'voucher_id' => $voucherId,
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'router_id' => $routerId,
            'delta_bytes' => $deltaBytes,
            'delta_seconds' => 600,
            'observed_at_utc' => $observedAtUtc->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function postUsageAndBill(
        int $voucherId,
        int $partnerId,
        int $networkId,
        int $routerId,
        int $deltaBytes,
        Carbon $observedAtUtc,
    ): int {
        $sessionId = $this->createSessionRow(
            voucherId: $voucherId,
            partnerId: $partnerId,
            networkId: $networkId,
            routerId: $routerId,
            startedAtUtc: $observedAtUtc->copy()->subMinutes(5),
            stoppedAtUtc: $observedAtUtc,
            totalBytes: $deltaBytes,
        );
        $usageId = $this->insertAcceptedUsage($sessionId, $voucherId, $partnerId, $networkId, $routerId, $deltaBytes, $observedAtUtc);

        return (int) app(UsageBillingService::class)->processAcceptedUsage($usageId);
    }
}
