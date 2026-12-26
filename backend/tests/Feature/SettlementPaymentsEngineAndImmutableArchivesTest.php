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
use App\Modules\Settlement\Services\SettlementEngineService;
use App\Modules\Settlement\Services\StatementArchiveManagerService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SettlementPaymentsEngineAndImmutableArchivesTest extends TestCase
{
    use RefreshDatabase;

    private User $financeAdmin;

    private User $generalManager;

    private User $partnerAUser;

    private User $partnerBUser;

    private int $partnerAId;

    private int $partnerBId;

    private int $networkAId;

    private int $routerAId;

    private int $packageVersionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $now = now('UTC');

        $this->financeAdmin = User::create([
            'name' => 'Finance Admin 19P2',
            'email' => 'finance19p2@wifi-roam.test',
            'password' => Hash::make('AdminPass!2026'),
            'status' => 'ACTIVE',
        ]);
        $financeRoleId = (int) DB::table('roles')->where('slug', 'finance_admin')->value('id');
        DB::table('role_user')->insert([
            'user_id' => $this->financeAdmin->id,
            'role_id' => $financeRoleId,
        ]);

        $this->generalManager = User::create([
            'name' => 'General Manager 19P2',
            'email' => 'gm19p2@wifi-roam.test',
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
            'legal_name' => 'Hadramout Roam Co',
            'display_name_ar' => 'حضرموت تجوال',
            'display_name_en' => 'Hadramout Roam',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->partnerBId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Seiyun Net Co',
            'display_name_ar' => 'سيئون نت',
            'display_name_en' => 'Seiyun Net',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $partnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');

        $this->partnerAUser = User::create([
            'name' => 'Partner A 19P2',
            'email' => 'partner-a-19p2@wifi-roam.test',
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
            'name' => 'Partner B 19P2',
            'email' => 'partner-b-19p2@wifi-roam.test',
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

        $this->networkAId = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerAId,
            'code' => 'NET-HDR-1',
            'name' => 'Mukalla Main',
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->routerAId = DB::table('routers')->insertGetId([
            'partner_id' => $this->partnerAId,
            'network_id' => $this->networkAId,
            'nas_identifier' => 'R19P2-A1',
            'nas_vpn_ip' => '10.19.20.1',
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-a1',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $packageId = DB::table('packages')->insertGetId([
            'code' => 'PKG-19P2-10GB',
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

    public function test_independent_payment_status_preserves_archived_unpaid_open_partial_and_blocks_duplicate_payment_double_application(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);
        $engine = app(SettlementEngineService::class);

        // Period 1: 2026-10 -> ARCHIVED while UNPAID (must remain ARCHIVED + UNPAID)
        $octUtc = Carbon::parse('2026-10-10 10:00:00', 'UTC');
        $octPeriod = $periods->resolveOrCreateForUtc($octUtc);
        $vOct = $this->createFundedVoucher('B194-OCT');
        $this->postUsageAndBill($vOct, 3_000_000_000, $octUtc); // 300 YER

        $octStmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $octPeriod->id, 'YER');
        $settlement->transitionLifecycle($octStmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($octStmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $archivedOct = $settlement->transitionLifecycle($octStmtId, 'ARCHIVED', (int) $this->financeAdmin->id);

        $this->assertSame('ARCHIVED', $archivedOct->lifecycle_status);
        $this->assertSame('UNPAID', $archivedOct->payment_status);
        $this->assertSame('0.0000', (string) $archivedOct->paid_amount);

        // Period 2: 2026-11 -> OPEN with explicitly approved partial advance payment -> OPEN + PARTIAL preserved
        $novUtc = Carbon::parse('2026-11-12 10:00:00', 'UTC');
        $novPeriod = $periods->resolveOrCreateForUtc($novUtc);
        $vNov = $this->createFundedVoucher('B194-NOV');
        $this->postUsageAndBill($vNov, 4_000_000_000, $novUtc); // 400 YER

        $novStmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $novPeriod->id, 'YER');

        // Unapproved open allocation is rejected by default
        try {
            $engine->allocateApprovedPayment(
                statementId: $novStmtId,
                amount: '150.0000',
                paymentReference: 'ADV-UNAPPROVED-1',
                idempotencyKey: 'key-unapproved-1',
                actorUserId: (int) $this->financeAdmin->id,
                networkAllocations: [['network_id' => $this->networkAId, 'amount' => '150.0000']],
            );
            $this->fail('Expected unapproved OPEN statement payment to fail.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('explicit financial approval', $e->getMessage());
        }

        // Explicitly approved open partial allocation succeeds and preserves OPEN + PARTIAL
        $payId1 = $engine->allocateApprovedPayment(
            statementId: $novStmtId,
            amount: '150.0000',
            paymentReference: 'BANK-ADV-2026-11-01',
            idempotencyKey: 'key-nov-adv-1',
            actorUserId: (int) $this->financeAdmin->id,
            paymentSource: 'BANK_TRANSFER',
            approvedByUserId: (int) $this->financeAdmin->id,
            approvalNotes: 'Approved mid-month advance',
            paidAtUtc: $novUtc->copy()->addHour(),
            allowOpenPeriodAllocation: true,
            networkAllocations: [['network_id' => $this->networkAId, 'amount' => '150.0000']],
        );

        $novRow = DB::table('monthly_statements')->where('id', $novStmtId)->first();
        $this->assertSame('OPEN', $novRow->lifecycle_status);
        $this->assertSame('PARTIAL', $novRow->payment_status);
        $this->assertSame('150.0000', (string) $novRow->paid_amount);

        // Idempotent replay with same idempotency_key returns same payment ID and does NOT alter balance twice
        $payIdReplay = $engine->allocateApprovedPayment(
            statementId: $novStmtId,
            amount: '150.0000',
            paymentReference: 'BANK-ADV-2026-11-01',
            idempotencyKey: 'key-nov-adv-1',
            actorUserId: (int) $this->financeAdmin->id,
            paymentSource: 'BANK_TRANSFER',
            approvedByUserId: (int) $this->financeAdmin->id,
            allowOpenPeriodAllocation: true,
            networkAllocations: [['network_id' => $this->networkAId, 'amount' => '150.0000']],
        );
        $this->assertSame($payId1, $payIdReplay);
        $this->assertSame('150.0000', (string) DB::table('monthly_statements')->where('id', $novStmtId)->value('paid_amount'));

        // An idempotency key cannot masquerade as success for a different payment or statement.
        foreach ([
            ['statement_id' => $novStmtId, 'amount' => '151.0000', 'reference' => 'BANK-ADV-2026-11-01', 'source' => 'BANK_TRANSFER'],
            ['statement_id' => $octStmtId, 'amount' => '150.0000', 'reference' => 'BANK-ADV-2026-11-01', 'source' => 'BANK_TRANSFER'],
            ['statement_id' => $novStmtId, 'amount' => '150.0000', 'reference' => 'OTHER-REF', 'source' => 'BANK_TRANSFER'],
            ['statement_id' => $novStmtId, 'amount' => '150.0000', 'reference' => 'BANK-ADV-2026-11-01', 'source' => 'CASH'],
        ] as $conflict) {
            try {
                $engine->allocateApprovedPayment(
                    statementId: $conflict['statement_id'],
                    amount: $conflict['amount'],
                    paymentReference: $conflict['reference'],
                    idempotencyKey: 'key-nov-adv-1',
                    actorUserId: (int) $this->financeAdmin->id,
                    paymentSource: $conflict['source'],
                    approvedByUserId: (int) $this->financeAdmin->id,
                    allowOpenPeriodAllocation: true,
                    networkAllocations: [['network_id' => $this->networkAId, 'amount' => $conflict['amount']]],
                );
                $this->fail('Expected inconsistent payment replay to be rejected.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('IDEMPOTENCY_CONFLICT', $e->getMessage());
            }
        }
        $this->assertDatabaseCount('settlement_payments', 1);
        $this->assertSame('150.0000', (string) DB::table('monthly_statements')->where('id', $novStmtId)->value('paid_amount'));
        $this->assertSame('0.0000', (string) DB::table('monthly_statements')->where('id', $octStmtId)->value('paid_amount'));
        $this->assertSame(
            DB::table('monthly_statements')->where('id', $octStmtId)->value('reconciled_snapshot_hash'),
            $engine->calculatePayableSummary($octStmtId)['reconciled_snapshot_hash'],
        );

        // Distinct idempotency_key reusing the SAME payment_reference is rejected (no double balance alteration)
        try {
            $engine->allocateApprovedPayment(
                statementId: $novStmtId,
                amount: '150.0000',
                paymentReference: 'BANK-ADV-2026-11-01',
                idempotencyKey: 'key-nov-adv-duplicate-ref',
                actorUserId: (int) $this->financeAdmin->id,
                paymentSource: 'BANK_TRANSFER',
                approvedByUserId: (int) $this->financeAdmin->id,
                allowOpenPeriodAllocation: true,
                networkAllocations: [['network_id' => $this->networkAId, 'amount' => '150.0000']],
            );
            $this->fail('Expected duplicate payment_reference to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('DUPLICATE_PAYMENT_REFERENCE', $e->getMessage());
        }

        // Transitioning lifecycle to UNDER_REVIEW -> RECONCILED -> ARCHIVED preserves PARTIAL status & paid_amount
        $settlement->transitionLifecycle($novStmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($novStmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $archivedNov = $settlement->transitionLifecycle($novStmtId, 'ARCHIVED', (int) $this->financeAdmin->id);
        $this->assertSame('ARCHIVED', $archivedNov->lifecycle_status);
        $this->assertSame('PARTIAL', $archivedNov->payment_status);
        $this->assertSame('150.0000', (string) $archivedNov->paid_amount);
    }

    public function test_settlement_engine_excludes_anomaly_and_payout_holds_rejects_excess_and_reconciles_payments_exactly(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);

        $obsUtc = Carbon::parse('2026-11-18 09:00:00', 'UTC');
        $period = $periods->resolveOrCreateForUtc($obsUtc);

        $v1 = $this->createFundedVoucher('B195-A');
        $v2 = $this->createFundedVoucher('B195-B');

        // 5 GB confirmed -> 500 YER
        $this->postUsageAndBill($v1, 5_000_000_000, $obsUtc);
        // 2 GB placed under unresolved billing anomaly hold -> 200 YER excluded from payable
        $heldEntId = $this->postUsageAndBill($v2, 2_000_000_000, $obsUtc->copy()->addMinutes(5));
        app(BillingAnomalyHoldService::class)->placeHoldOnEntitlement(
            entitlementId: $heldEntId,
            classification: BillingAnomalyHoldService::CLASS_SESSION_ANOMALY,
            reasonCode: 'UNVERIFIED_BURST',
            neutralSummary: 'Pending administrative verification.',
            actorUserId: (int) $this->financeAdmin->id,
        );

        $stmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $period->id, 'YER');

        // Also place a 100 YER statement payout hold -> net payable = 500 - 100 = 400 YER
        $settlement->placeHold($stmtId, '100.0000', 'REVIEW_RESERVE', 'Temporary review reserve', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($stmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($stmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($stmtId, 'ARCHIVED', (int) $this->financeAdmin->id);

        // Partner owner cannot record payments (403)
        Sanctum::actingAs($this->partnerAUser);
        $this->postJson("/api/v1/admin/statements/{$stmtId}/payments", [
            'amount' => 100,
            'payment_reference' => 'UNAUTH-001',
            'idempotency_key' => 'unauth-1',
        ])->assertStatus(403);

        // Finance admin checks payable summary
        Sanctum::actingAs($this->financeAdmin);
        $this->getJson("/api/v1/admin/statements/{$stmtId}/payable")
            ->assertOk()
            ->assertJsonPath('data.payable.confirmed_entitlement_amount', '500.0000')
            ->assertJsonPath('data.payable.payout_holds_amount', '100.0000')
            ->assertJsonPath('data.payable.anomaly_holds_amount', '200.0000')
            ->assertJsonPath('data.payable.total_held_amount', '300.0000')
            ->assertJsonPath('data.payable.net_payable_amount', '400.0000')
            ->assertJsonPath('data.payable.remaining_payable_balance', '400.0000')
            ->assertJsonPath('data.payable.derived_payment_status', 'UNPAID')
            ->assertJsonPath('data.payable.execution_mode', SettlementEngineService::EXECUTION_MODE_RECORD_ONLY);

        // Stage 10: General Manager executes settlement payments
        Sanctum::actingAs($this->generalManager);

        // Attempting to pay 401 YER (touching held/excess amount) is rejected with 422
        $this->postJson("/api/v1/admin/statements/{$stmtId}/payments", [
            'amount' => 401,
            'network_allocations' => [['network_id' => $this->networkAId, 'amount' => '401.0000']],
            'payment_reference' => 'EXCESS-001',
            'idempotency_key' => 'excess-1',
            'payment_source' => 'BANK_TRANSFER',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'SETTLEMENT_PAYMENT_REJECTED');

        // Partial payment 150 YER -> PARTIAL, remaining 250 YER
        $this->postJson("/api/v1/admin/statements/{$stmtId}/payments", [
            'amount' => 150,
            'network_allocations' => [['network_id' => $this->networkAId, 'amount' => '150.0000']],
            'payment_reference' => 'BANK-195-001',
            'idempotency_key' => 'pay-195-1',
            'payment_source' => 'BANK_TRANSFER',
            'approval_notes' => 'First partial settlement tranche',
        ])->assertStatus(201)
            ->assertJsonPath('data.payable.allocated_paid_amount', '150.0000')
            ->assertJsonPath('data.payable.remaining_payable_balance', '250.0000')
            ->assertJsonPath('data.payable.derived_payment_status', 'PARTIAL');

        // Final payment 250 YER -> PAID, remaining 0.0000
        $this->postJson("/api/v1/admin/statements/{$stmtId}/payments", [
            'amount' => 250,
            'network_allocations' => [['network_id' => $this->networkAId, 'amount' => '250.0000']],
            'payment_reference' => 'EXCH-195-002',
            'idempotency_key' => 'pay-195-2',
            'payment_source' => 'EXCHANGE_OFFICE',
            'approval_notes' => 'Final settlement balance',
        ])->assertStatus(201)
            ->assertJsonPath('data.payable.allocated_paid_amount', '400.0000')
            ->assertJsonPath('data.payable.remaining_payable_balance', '0.0000')
            ->assertJsonPath('data.payable.derived_payment_status', 'PAID');

        // Trial balance remains strictly balanced across all postings
        $this->assertTrue(app(LedgerQueryService::class)->trialBalance(null, 'YER')['is_balanced']);
    }

    public function test_immutable_archive_manager_preserves_snapshot_against_later_usage_rate_changes_sql_writes_and_enforces_tenant_isolation(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);
        $archiveManager = app(StatementArchiveManagerService::class);

        $octUtc = Carbon::parse('2026-10-20 12:00:00', 'UTC');
        $octPeriod = $periods->resolveOrCreateForUtc($octUtc);
        $vOct = $this->createFundedVoucher('B196-OCT');
        $this->postUsageAndBill($vOct, 2_000_000_000, $octUtc); // 2 GB @ 100 YER/GB = 200 YER

        $stmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $octPeriod->id, 'YER');
        $settlement->transitionLifecycle($stmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($stmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($stmtId, 'ARCHIVED', (int) $this->financeAdmin->id);

        $archiveRow = DB::table('statement_archives')->where('monthly_statement_id', $stmtId)->first();
        $this->assertNotNull($archiveRow);
        $archiveId = (int) $archiveRow->id;
        $originalSha256 = (string) $archiveRow->snapshot_sha256;
        $originalJson = (string) $archiveRow->snapshot_json;
        $this->assertNotEmpty($archiveRow->audit_reference);
        $this->assertNotNull($archiveRow->retention_until_utc);

        // Publish a new tariff rate (250 YER/GB) AND post later usage in a new period (2026-11)
        app(TariffManagerService::class)->publishTariffVersion(
            partnerId: null,
            packageId: null,
            ratePerGb: '250.0000',
            currencyCode: 'YER',
            effectiveFromUtc: Carbon::parse('2026-11-01 00:00:00', 'UTC'),
            approvedByUserId: (int) $this->financeAdmin->id,
        );
        $novUtc = Carbon::parse('2026-11-05 12:00:00', 'UTC');
        $vNov = $this->createFundedVoucher('B196-NOV');
        $this->postUsageAndBill($vNov, 3_000_000_000, $novUtc); // 750 YER in Nov

        // Attempting to refresh archived Oct statement via service/job is blocked
        try {
            $settlement->generateOrRefreshStatement($this->partnerAId, (int) $octPeriod->id, 'YER');
            $this->fail('Expected refresh on ARCHIVED statement to be blocked.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('ARCHIVED', $e->getMessage());
        }

        // Direct SQL UPDATE or DELETE on statement_archives is blocked by MariaDB immutability triggers
        try {
            DB::table('statement_archives')->where('id', $archiveId)->update(['snapshot_json' => '{"tampered":true}']);
            $this->fail('Expected MariaDB BEFORE UPDATE trigger to block archive rewrite.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('IMMUTABLE_ARCHIVE', $e->getMessage());
        }

        try {
            DB::table('statement_archives')->where('id', $archiveId)->delete();
            $this->fail('Expected MariaDB BEFORE DELETE trigger to block archive deletion.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('IMMUTABLE_ARCHIVE', $e->getMessage());
        }

        // Restored original snapshot matches original digest, values, and original 100 YER/GB tariff version
        $restored = $archiveManager->restoreSnapshotPayload($archiveId);
        $this->assertSame($originalJson, (string) DB::table('statement_archives')->where('id', $archiveId)->value('snapshot_json'));
        $this->assertSame('200.0000', $restored['net_payable_amount']);
        $this->assertSame('2026-10', $restored['period_code']);
        $this->assertSame('100.0000', $restored['tariff_versions'][0]['rate_per_gb']);
        $this->assertCount(1, $restored['networks']);

        // Admin archive retrieval & verification endpoints
        Sanctum::actingAs($this->financeAdmin);
        $this->getJson('/api/v1/admin/archives?period_code=2026-10')
            ->assertOk()
            ->assertJsonCount(1, 'data.archives')
            ->assertJsonPath('data.archives.0.snapshot_sha256', $originalSha256);

        $this->getJson("/api/v1/admin/archives/{$archiveId}/verify")
            ->assertOk()
            ->assertJsonPath('data.verification.verified', true)
            ->assertJsonPath('data.verification.stored_sha256', $originalSha256)
            ->assertJsonPath('data.verification.computed_sha256', $originalSha256);

        // Partner A can read its own archive in read-only scope
        Sanctum::actingAs($this->partnerAUser);
        $this->getJson('/api/v1/partner/archives')
            ->assertOk()
            ->assertJsonCount(1, 'data.archives');
        $this->getJson("/api/v1/partner/archives/{$archiveId}")
            ->assertOk()
            ->assertJsonPath('data.archive.integrity_verified', true)
            ->assertJsonPath('data.snapshot.net_payable_amount', '200.0000');

        // Partner B is strictly blocked from Partner A's archive (403)
        Sanctum::actingAs($this->partnerBUser);
        $this->getJson('/api/v1/partner/archives')
            ->assertOk()
            ->assertJsonCount(0, 'data.archives');
        $this->getJson("/api/v1/partner/archives/{$archiveId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_SCOPE');
    }

    /**
     * File 009 (Steps 19.4, 19.5, 17.9, 23.6): An anomaly hold placed AFTER statement generation
     * must cause payment allocation to fail closed with STALE_STATEMENT_TOTALS instead of paying
     * stale totals, overlapping holds must not double-count in payable summary, and stale
     * expected_snapshot_hash must be rejected with STALE_STATEMENT_VERSION.
     */
    public function test_anomaly_hold_after_statement_generation_blocks_stale_payout_and_deduplicates_overlapping_holds(): void
    {
        $periods = app(AccountingPeriodService::class);
        $settlement = app(MonthlySettlementService::class);
        $engine = app(SettlementEngineService::class);
        $holds = app(BillingAnomalyHoldService::class);

        $obsUtc = Carbon::parse('2026-12-05 10:00:00', 'UTC');
        $period = $periods->resolveOrCreateForUtc($obsUtc);

        $v1 = $this->createFundedVoucher('F009-A');
        $v2 = $this->createFundedVoucher('F009-B');
        $this->postUsageAndBill($v1, 3_000_000_000, $obsUtc); // 300 YER
        $ent2Id = $this->postUsageAndBill($v2, 2_000_000_000, $obsUtc->copy()->addMinutes(5)); // 200 YER

        // Statement generated while both entitlements are CONFIRMED -> stored gross = 500 YER
        $stmtId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $period->id, 'YER');
        $settlement->transitionLifecycle($stmtId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $reconciled = $settlement->transitionLifecycle($stmtId, 'RECONCILED', (int) $this->financeAdmin->id);

        // Place TWO overlapping anomaly holds on ent2 AFTER statement reconciliation
        $holds->placeHoldOnEntitlement($ent2Id, BillingAnomalyHoldService::CLASS_SESSION_ANOMALY, 'LATE_ANOM_A', 'Post-statement hold A.', [], (int) $this->financeAdmin->id);
        $holds->placeHoldOnEntitlement($ent2Id, BillingAnomalyHoldService::CLASS_DISCREPANCY_REVIEW, 'LATE_ANOM_B', 'Post-statement hold B.', [], (int) $this->financeAdmin->id);

        // Payable summary detects staleness and deduplicates overlapping holds (200 YER, NOT 400 YER)
        $summary = $engine->calculatePayableSummary($stmtId);
        $this->assertTrue($summary['statement_is_stale']);
        $this->assertSame('300.0000', $summary['live_confirmed_entitlement_amount']);
        $this->assertSame('200.0000', $summary['anomaly_holds_amount']);
        $this->assertSame(2, $summary['unresolved_anomaly_holds_count']);
        $this->assertSame(1, $summary['unresolved_anomaly_entitlements_count']);

        // Attempting to pay against stale statement fails closed with STALE_STATEMENT_TOTALS
        try {
            $engine->allocateApprovedPayment(
                statementId: $stmtId,
                amount: '100.0000',
                paymentReference: 'STALE-PAY-001',
                idempotencyKey: 'stale-pay-key-1',
                actorUserId: (int) $this->financeAdmin->id,
                networkAllocations: [['network_id' => $this->networkAId, 'amount' => '100.0000']],
            );
            $this->fail('Expected STALE_STATEMENT_TOTALS rejection.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('STALE_STATEMENT_TOTALS', $e->getMessage());
        }

        // Stale expected_snapshot_hash is rejected with STALE_STATEMENT_VERSION
        try {
            $engine->allocateApprovedPayment(
                statementId: $stmtId,
                amount: '100.0000',
                paymentReference: 'STALE-HASH-001',
                idempotencyKey: 'stale-hash-key-1',
                actorUserId: (int) $this->financeAdmin->id,
                expectedSnapshotHash: str_repeat('0', 64),
                networkAllocations: [['network_id' => $this->networkAId, 'amount' => '100.0000']],
            );
            $this->fail('Expected STALE_STATEMENT_VERSION rejection.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('STALE_STATEMENT_VERSION', $e->getMessage());
        }

        // Invalidate reconciliation & re-reconcile with live 300 YER -> payout now succeeds up to 300 YER
        $this->assertTrue($settlement->invalidateReconciliationIfMaterialChange($stmtId, (int) $this->financeAdmin->id));
        $freshReconciled = $settlement->transitionLifecycle($stmtId, 'RECONCILED', (int) $this->financeAdmin->id);
        $this->assertNotSame((string) $reconciled->reconciled_snapshot_hash, (string) $freshReconciled->reconciled_snapshot_hash);

        $payId = $engine->allocateApprovedPayment(
            statementId: $stmtId,
            amount: '300.0000',
            paymentReference: 'FRESH-PAY-001',
            idempotencyKey: 'fresh-pay-key-1',
            actorUserId: (int) $this->financeAdmin->id,
            expectedSnapshotHash: (string) $freshReconciled->reconciled_snapshot_hash,
            networkAllocations: [['network_id' => $this->networkAId, 'amount' => '300.0000']],
        );
        $this->assertGreaterThan(0, $payId);
        $this->assertSame('PAID', (string) DB::table('monthly_statements')->where('id', $stmtId)->value('payment_status'));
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
            idempotencyKey: 'sale-19p2-'.$ref,
            actorUserId: (int) $this->financeAdmin->id,
            externalSourceReference: 'EXT-19P2-'.$ref,
        );

        return $voucherId;
    }

    private function postUsageAndBill(int $voucherId, int $deltaBytes, Carbon $observedAtUtc): int
    {
        $reservationId = DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'partner_id' => $this->partnerAId,
            'router_id' => $this->routerAId,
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
            'partner_id' => $this->partnerAId,
            'network_id' => $this->networkAId,
            'router_id' => $this->routerAId,
            'nas_identifier' => 'R19P2-A1',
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
            'router_id' => $this->routerAId,
            'roaming_session_id' => $sessionId,
            'status_type' => 'Stop',
            'input_octets_64' => $deltaBytes,
            'output_octets_64' => 0,
            'session_time_seconds' => 600,
            'received_at_utc' => $observedAtUtc,
        ]);

        $usageId = DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'usage-19p2-'.Str::uuid()->toString(),
            'raw_observation_id' => $rawId,
            'roaming_session_id' => $sessionId,
            'voucher_id' => $voucherId,
            'partner_id' => $this->partnerAId,
            'network_id' => $this->networkAId,
            'router_id' => $this->routerAId,
            'delta_bytes' => $deltaBytes,
            'delta_seconds' => 600,
            'observed_at_utc' => $observedAtUtc->format('Y-m-d H:i:s.u'),
        ]);

        return (int) app(UsageBillingService::class)->processAcceptedUsage($usageId);
    }
}
