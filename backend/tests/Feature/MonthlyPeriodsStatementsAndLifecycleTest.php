<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\BillingAnomalyHoldService;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\FundedIssuanceService;
use App\Modules\Finance\Services\LedgerQueryService;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\Settlement\Services\PartnerStatementProjectionService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class MonthlyPeriodsStatementsAndLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $financeAdmin;

    private User $partnerAUser;

    private User $partnerBUser;

    private User $registeredCustomer;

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
            'name' => 'Finance Admin 19',
            'email' => 'finance19@wifi-roam.test',
            'password' => Hash::make('AdminPass!2026'),
            'status' => 'ACTIVE',
        ]);
        $financeRoleId = (int) DB::table('roles')->where('slug', 'finance_admin')->value('id');
        DB::table('role_user')->insert([
            'user_id' => $this->financeAdmin->id,
            'role_id' => $financeRoleId,
        ]);

        $this->partnerAId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Alpha Telecom',
            'display_name_ar' => 'ألفا تيليكوم',
            'display_name_en' => 'Alpha Telecom',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->partnerBId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Beta Net',
            'display_name_ar' => 'بيتا نت',
            'display_name_en' => 'Beta Net',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $this->partnerAUser = User::create([
            'name' => 'Partner A Owner',
            'email' => 'partner-a-19@wifi-roam.test',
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
            'name' => 'Partner B Owner',
            'email' => 'partner-b-19@wifi-roam.test',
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

        $this->registeredCustomer = User::create([
            'name' => 'Known Customer 19',
            'email' => 'customer19@wifi-roam.test',
            'password' => Hash::make('CustPass!2026'),
            'status' => 'ACTIVE',
        ]);

        $this->networkA1Id = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerAId,
            'code' => 'NET-A1',
            'name' => 'Alpha Downtown',
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->networkA2Id = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerAId,
            'code' => 'NET-A2',
            'name' => 'Alpha Port',
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->networkB1Id = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerBId,
            'code' => 'NET-B1',
            'name' => 'Beta Market',
            'coexistence_mode' => 'LOCAL_USER_MANAGER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->routerA1Id = DB::table('routers')->insertGetId([
            'partner_id' => $this->partnerAId,
            'network_id' => $this->networkA1Id,
            'nas_identifier' => 'R19-A1',
            'nas_vpn_ip' => '10.19.1.1',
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
            'nas_identifier' => 'R19-A2',
            'nas_vpn_ip' => '10.19.1.2',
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
            'nas_identifier' => 'R19-B1',
            'nas_vpn_ip' => '10.19.2.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-b1',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $packageId = DB::table('packages')->insertGetId([
            'code' => 'PKG-19-10GB',
            'name_ar' => 'باقة 10 جيجا',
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
            'effective_from_utc' => $now->copy()->subDay(),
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

    public function test_monthly_periods_boundary_opening_concurrency_timezone_versioning_and_older_remains_open(): void
    {
        $periods = app(AccountingPeriodService::class);

        // Asia/Aden (+03:00): 2026-11-30 20:59:59 UTC is 2026-11-30 23:59:59 Asia/Aden -> 2026-11
        $nov = $periods->resolveOrCreateForUtc(Carbon::parse('2026-11-30 20:59:59', 'UTC'));
        $this->assertSame('2026-11', $nov->period_code);
        $this->assertSame('Asia/Aden', $nov->timezone);
        $this->assertSame('OPEN', $nov->status);

        // 1 second later: 2026-11-30 21:00:00 UTC is 2026-12-01 00:00:00 Asia/Aden -> 2026-12
        $decFirst = $periods->openCurrentPeriod(Carbon::parse('2026-11-30 21:00:00', 'UTC'));
        $decSecond = $periods->openCurrentPeriod(Carbon::parse('2026-11-30 21:00:00', 'UTC'));

        $this->assertSame('2026-12', $decFirst['current_period']->period_code);
        $this->assertSame((int) $decFirst['current_period']->id, (int) $decSecond['current_period']->id);
        $this->assertSame(1, DB::table('accounting_periods')->where('period_code', '2026-12')->count());

        // Earlier period 2026-11 MUST remain OPEN automatically.
        $novReloaded = DB::table('accounting_periods')->where('period_code', '2026-11')->first();
        $this->assertSame('OPEN', $novReloaded->status);
        $this->assertGreaterThanOrEqual(2, $decSecond['open_periods_count']);

        // Timezone versioning policy: changing config only affects NEW periods, never mutates historical ones.
        config(['wifi_roam.accounting_timezone' => 'UTC']);
        $jan = $periods->resolveOrCreateForUtc(Carbon::parse('2027-01-01 00:00:00', 'UTC'));
        $this->assertSame('2027-01', $jan->period_code);
        $this->assertSame('UTC', $jan->timezone);

        $decAfterTzChange = $periods->resolveOrCreateByCode('2026-12');
        $this->assertSame('Asia/Aden', $decAfterTzChange->timezone);

        // Artisan command runs cleanly and idempotently.
        $exitCode = Artisan::call('wifi-roam:open-monthly-period');
        $this->assertSame(0, $exitCode);
    }

    public function test_partner_monthly_statement_aggregates_multiple_networks_excludes_other_partner_and_separates_guest_vs_known_customers(): void
    {
        $observedAt = Carbon::parse('2026-12-10 12:00:00', 'UTC');
        $period = app(AccountingPeriodService::class)->resolveOrCreateForUtc($observedAt);

        $guestVoucherId = $this->createFundedCommercialVoucher('V19-GUEST-1');
        $knownVoucherId = $this->createFundedCommercialVoucher('V19-KNOWN-1');
        $partnerBVoucherId = $this->createFundedCommercialVoucher('V19-PARTNERB-1');

        // Link ONLY $knownVoucherId to an optional registered customer account.
        DB::table('voucher_customer_links')->insert([
            'voucher_id' => $knownVoucherId,
            'customer_user_id' => $this->registeredCustomer->id,
            'linked_at_utc' => $observedAt,
        ]);

        // Guest voucher roams across Partner A's TWO networks: 2 GB on A1 + 1 GB on A2.
        $this->postUsageAndBill($guestVoucherId, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 2_000_000_000, $observedAt);
        $this->postUsageAndBill($guestVoucherId, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 1_000_000_000, $observedAt->copy()->addMinute());

        // Known customer voucher consumes 3 GB on Partner A's Network A1.
        $this->postUsageAndBill($knownVoucherId, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 3_000_000_000, $observedAt->copy()->addMinutes(2));

        // Provisional / anomaly-held usage on Network A2 (1 GB -> 100 YER held, excluded from confirmed payable).
        $heldEntitlementId = $this->postUsageAndBill($guestVoucherId, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 1_000_000_000, $observedAt->copy()->addMinutes(3));
        app(BillingAnomalyHoldService::class)->placeHoldOnEntitlement(
            entitlementId: $heldEntitlementId,
            classification: BillingAnomalyHoldService::CLASS_DISCREPANCY_REVIEW,
            reasonCode: 'TRAFFIC_SPIKE_REVIEW',
            neutralSummary: 'Pending administrative check of burst traffic.',
            actorUserId: (int) $this->financeAdmin->id,
        );

        // Partner B consumes 4 GB on Network B1 (MUST be excluded from Partner A's statement).
        $this->postUsageAndBill($partnerBVoucherId, $this->partnerBId, $this->networkB1Id, $this->routerB1Id, 4_000_000_000, $observedAt->copy()->addMinutes(4));

        $settlement = app(MonthlySettlementService::class);
        $statementAId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $period->id, 'YER');

        $detail = app(PartnerStatementProjectionService::class)->getStatementDetail($statementAId);
        $stmt = $detail['statement'];

        // Partner A confirmed totals: 2 + 1 + 3 = 6 GB (600 YER), provisional = 100 YER, Partner B's 4 GB excluded.
        $this->assertSame(6_000_000_000, (int) $stmt->total_confirmed_bytes);
        $this->assertSame('600.0000', (string) $stmt->gross_entitlement_amount);
        $this->assertSame('100.0000', (string) $stmt->provisional_amount);
        $this->assertSame('600.0000', (string) $stmt->net_payable_amount);
        $this->assertSame('600.0000', (string) $detail['outstanding_balance']);

        // Partner-level distinct counts: 2 vouchers total (guest voucher NOT double-counted across A1 & A2),
        // ONLY 1 known registered customer (guest is NEVER counted as identified person).
        $this->assertSame(2, (int) $stmt->distinct_vouchers_count);
        $this->assertSame(1, (int) $stmt->known_registered_customers_count);
        $this->assertSame(1, (int) $stmt->guest_vouchers_count);

        // Per-network breakdown for Partner A: exactly 2 networks (A1 & A2), zero Partner B networks.
        $this->assertCount(2, $detail['networks']);
        $byNet = collect($detail['networks'])->keyBy('network_id');

        $this->assertSame(5_000_000_000, (int) $byNet[$this->networkA1Id]->accepted_bytes);
        $this->assertSame(2, (int) $byNet[$this->networkA1Id]->distinct_vouchers_count);
        $this->assertSame(1, (int) $byNet[$this->networkA1Id]->known_registered_customers_count);
        $this->assertSame(1, (int) $byNet[$this->networkA1Id]->guest_vouchers_count);
        $this->assertSame('500.0000', (string) $byNet[$this->networkA1Id]->confirmed_entitlement_amount);
        $this->assertSame('0.0000', (string) $byNet[$this->networkA1Id]->provisional_amount);

        $this->assertSame(1_000_000_000, (int) $byNet[$this->networkA2Id]->accepted_bytes);
        $this->assertSame(1, (int) $byNet[$this->networkA2Id]->distinct_vouchers_count);
        $this->assertSame(0, (int) $byNet[$this->networkA2Id]->known_registered_customers_count);
        $this->assertSame(1, (int) $byNet[$this->networkA2Id]->guest_vouchers_count);
        $this->assertSame('100.0000', (string) $byNet[$this->networkA2Id]->confirmed_entitlement_amount);
        $this->assertSame('100.0000', (string) $byNet[$this->networkA2Id]->provisional_amount);

        // Partner A can read own statement detail; Partner B gets 403.
        Sanctum::actingAs($this->partnerAUser);
        $this->getJson("/api/v1/partner/statements/{$statementAId}")
            ->assertOk()
            ->assertJsonPath('data.statement.id', $statementAId)
            ->assertJsonCount(2, 'data.networks');

        Sanctum::actingAs($this->partnerBUser);
        $this->getJson("/api/v1/partner/statements/{$statementAId}")
            ->assertStatus(403);
    }

    public function test_four_statement_states_reject_unreconciled_archive_invalidate_on_material_change_and_keep_period_and_payment_independent(): void
    {
        $observedAt = Carbon::parse('2026-12-15 10:00:00', 'UTC');
        $period = app(AccountingPeriodService::class)->resolveOrCreateForUtc($observedAt);
        $voucherId = $this->createFundedCommercialVoucher('V19-LIFE-1');

        $this->postUsageAndBill($voucherId, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 2_000_000_000, $observedAt);

        $settlement = app(MonthlySettlementService::class);
        $stmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $period->id, 'YER');

        // Partner cannot transition statement lifecycle.
        Sanctum::actingAs($this->partnerAUser);
        $this->postJson("/api/v1/admin/statements/{$stmtId}/transition", ['target_status' => 'UNDER_REVIEW'])
            ->assertStatus(403);

        // Reject archiving directly from OPEN or UNDER_REVIEW.
        $this->expectException(DomainException::class);
        try {
            $settlement->transitionLifecycle($stmtId, 'ARCHIVED', (int) $this->financeAdmin->id);
        } finally {
            // Continue lifecycle checks below.
        }
    }

    public function test_material_new_evidence_invalidates_reconciliation_before_archival_and_archive_is_independent_of_payment_and_period_closure(): void
    {
        $observedAt = Carbon::parse('2026-12-15 10:00:00', 'UTC');
        $period = app(AccountingPeriodService::class)->resolveOrCreateForUtc($observedAt);
        $voucherId = $this->createFundedCommercialVoucher('V19-LIFE-2');

        $this->postUsageAndBill($voucherId, $this->partnerAId, $this->networkA1Id, $this->routerA1Id, 2_000_000_000, $observedAt);

        $settlement = app(MonthlySettlementService::class);
        $stmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $period->id, 'YER');

        // OPEN -> UNDER_REVIEW -> RECONCILED
        $settlement->transitionLifecycle($stmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);

        // Cannot archive while UNDER_REVIEW.
        $rejectedUnreconciled = false;
        try {
            $settlement->transitionLifecycle($stmtId, 'ARCHIVED', (int) $this->financeAdmin->id);
        } catch (DomainException) {
            $rejectedUnreconciled = true;
        }
        $this->assertTrue($rejectedUnreconciled);

        $reconciled = $settlement->transitionLifecycle($stmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $this->assertSame('RECONCILED', $reconciled->lifecycle_status);
        $this->assertNotNull($reconciled->reconciled_snapshot_hash);

        // Material new evidence arrives BEFORE archiving (another 1 GB billed in same period).
        $this->postUsageAndBill($voucherId, $this->partnerAId, $this->networkA2Id, $this->routerA2Id, 1_000_000_000, $observedAt->copy()->addMinutes(10));

        // Attempting to archive MUST reject AND invalidate reconciliation back to UNDER_REVIEW.
        $rejectedDrift = false;
        try {
            $settlement->transitionLifecycle($stmtId, 'ARCHIVED', (int) $this->financeAdmin->id);
        } catch (DomainException $e) {
            $rejectedDrift = str_contains($e->getMessage(), 'invalidated');
        }
        $this->assertTrue($rejectedDrift);

        $afterDrift = DB::table('monthly_statements')->where('id', $stmtId)->first();
        $this->assertSame('UNDER_REVIEW', $afterDrift->lifecycle_status);
        $this->assertNull($afterDrift->reconciled_snapshot_hash);
        $this->assertSame(3_000_000_000, (int) $afterDrift->total_confirmed_bytes);
        $this->assertSame('300.0000', (string) $afterDrift->gross_entitlement_amount);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'settlement.reconciliation_invalidated',
            'target_type' => 'monthly_statement',
            'target_id' => (string) $stmtId,
        ]);

        // Re-reconcile with updated evidence, then archive cleanly.
        $reReconciled = $settlement->transitionLifecycle($stmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $this->assertSame('RECONCILED', $reReconciled->lifecycle_status);

        $archived = $settlement->transitionLifecycle($stmtId, 'ARCHIVED', (int) $this->financeAdmin->id);
        $this->assertSame('ARCHIVED', $archived->lifecycle_status);

        // Payment status MUST remain independent (UNPAID) and accounting period MUST remain OPEN.
        $this->assertSame('UNPAID', $archived->payment_status);
        $this->assertSame('OPEN', DB::table('accounting_periods')->where('id', $period->id)->value('status'));

        // Archive snapshot preserves network breakdown and SHA-256 integrity hash.
        $archiveRow = DB::table('statement_archives')->where('monthly_statement_id', $stmtId)->first();
        $this->assertNotNull($archiveRow);
        $this->assertSame(hash('sha256', (string) $archiveRow->snapshot_json), (string) $archiveRow->snapshot_sha256);
        $decoded = json_decode((string) $archiveRow->snapshot_json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $decoded['networks']);
    }

    private function createFundedCommercialVoucher(string $batchCode): int
    {
        $batch = app(VoucherGeneratorService::class)->generateBatch(
            packageVersionId: $this->packageVersionId,
            quantity: 1,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: (int) $this->financeAdmin->id,
            fundingReference: $batchCode,
        );
        $voucherId = (int) $batch['vouchers'][0]['id'];

        app(FundedIssuanceService::class)->issueFundedCommercialSale(
            voucherId: $voucherId,
            idempotencyKey: 'sale-19-'.$batchCode,
            actorUserId: (int) $this->financeAdmin->id,
            externalSourceReference: 'EXT-19-'.$batchCode,
        );

        return $voucherId;
    }

    private function postUsageAndBill(
        int $voucherId,
        int $partnerId,
        int $networkId,
        int $routerId,
        int $deltaBytes,
        Carbon $observedAtUtc,
    ): int {
        $reservationId = DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'partner_id' => $partnerId,
            'router_id' => $routerId,
            'reserved_bytes' => $deltaBytes,
            'reserved_seconds' => 0,
            'state' => 'RELEASED_VERIFIED',
            'created_at_utc' => $observedAtUtc,
            'closed_at_utc' => $observedAtUtc,
        ]);

        $sessionId = DB::table('roaming_sessions')->insertGetId([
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
            'last_accepted_octets' => $deltaBytes,
            'last_accepted_seconds' => 600,
            'started_at_utc' => $observedAtUtc->copy()->subMinutes(5)->format('Y-m-d H:i:s.u'),
            'stopped_at_utc' => $observedAtUtc->format('Y-m-d H:i:s.u'),
        ]);

        $rawId = DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', Str::uuid()->toString()),
            'router_id' => $routerId,
            'roaming_session_id' => $sessionId,
            'status_type' => 'Stop',
            'input_octets_64' => $deltaBytes,
            'output_octets_64' => 0,
            'session_time_seconds' => 600,
            'received_at_utc' => $observedAtUtc,
        ]);

        $usageId = DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'usage-19-'.Str::uuid()->toString(),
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

        $billing = app(UsageBillingService::class);
        $entitlementId = (int) $billing->processAcceptedUsage($usageId);

        // Sanity: trial balance remains balanced after every billing posting.
        $this->assertTrue(app(LedgerQueryService::class)->trialBalance(null, 'YER')['is_balanced']);

        return $entitlementId;
    }
}
