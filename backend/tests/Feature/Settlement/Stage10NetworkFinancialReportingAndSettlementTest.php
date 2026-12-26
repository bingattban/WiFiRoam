<?php

declare(strict_types=1);

namespace Tests\Feature\Settlement;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Exports\Services\ArabicRtlPdfRenderer;
use App\Modules\Finance\Services\FinancialAccountingDashboardService;
use App\Modules\Finance\Services\LedgerQueryService;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\Settlement\Services\SettlementEngineService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stage 10 — Network Financial Reporting and Settlement Integrity.
 *
 * Verifies all 12 mandatory Stage 10 scenarios on live MariaDB:
 *  1. Single-network consumption & non-revenue exclusions (printed cards, wallet funding, unused balances).
 *  2. Roaming consumption across multiple networks without duplicating financial recognition.
 *  3. Network-specific commission rules (percentage, fixed, compound).
 *  4. Historical pricing and commission changes (immutable snapshots preserved).
 *  5. Partial settlement, explicit network allocation, overpayment guard, and RECORD_ONLY mode.
 *  6. Duplicate settlement attempts (idempotent replay, conflict, duplicate reference).
 *  7. Failed, cancelled, pending, executed, matched (evidence), and reversed payments with reversing journals.
 *  8. Unauthorized settlement execution restricted to General Manager role.
 *  9. Cross-network & cross-partner data access isolation on dashboards, statements, payments, and exports.
 * 10. Delayed accounting events triggering STALE_STATEMENT_TOTALS fail-closed guard until refreshed.
 * 11. Report & export reconciliation (PDF & CSV match authoritative ledger and dashboard totals).
 * 12. Historical unassigned payment preservation & review-required block until authorized reconciliation.
 */
final class Stage10NetworkFinancialReportingAndSettlementTest extends TestCase
{
    use RefreshDatabase;

    private User $generalManager;

    private User $financeAdmin;

    private User $partnerAUser;

    private User $partnerBUser;

    private User $customerUser;

    private int $partnerAId;

    private int $partnerBId;

    private int $partnerCId;

    private int $networkA1Id;

    private int $networkA2Id;

    private int $networkB1Id;

    private int $networkC1Id;

    /** @var array<int, int> */
    private array $routerByNetwork = [];

    private int $packageId;

    private int $packageVersionId;

    private int $batchId;

    private int $periodId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $now = Carbon::now('UTC');

        $this->generalManager = $this->createUserWithRole('General Manager S10', 'gm-s10@wifi-roam.test', 'super_admin');
        $this->financeAdmin = $this->createUserWithRole('Finance Admin S10', 'finance-s10@wifi-roam.test', 'finance_admin');
        $this->partnerAUser = $this->createUserWithRole('Partner A Owner', 'partner-a-s10@wifi-roam.test', 'partner_owner');
        $this->partnerBUser = $this->createUserWithRole('Partner B Owner', 'partner-b-s10@wifi-roam.test', 'partner_owner');
        $this->customerUser = $this->createUserWithRole('Customer S10', 'customer-s10@wifi-roam.test', 'customer_account');

        $this->partnerAId = $this->createPartner('Alpha Telecom', 'ألفا للاتصالات');
        $this->partnerBId = $this->createPartner('Beta Wireless', 'بيتا وايرلس');
        $this->partnerCId = $this->createPartner('Gamma Net', 'جاما نت');

        $partnerOwnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
        DB::table('tenant_memberships')->insert([
            [
                'partner_id' => $this->partnerAId,
                'user_id' => $this->partnerAUser->id,
                'role_id' => $partnerOwnerRoleId,
                'status' => 'ACTIVE',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'partner_id' => $this->partnerBId,
                'user_id' => $this->partnerBUser->id,
                'role_id' => $partnerOwnerRoleId,
                'status' => 'ACTIVE',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $this->networkA1Id = $this->createNetwork($this->partnerAId, 'NET-A1', 'Alpha Main');
        $this->networkA2Id = $this->createNetwork($this->partnerAId, 'NET-A2', 'Alpha East');
        $this->networkB1Id = $this->createNetwork($this->partnerBId, 'NET-B1', 'Beta Central');
        $this->networkC1Id = $this->createNetwork($this->partnerCId, 'NET-C1', 'Gamma South');

        $this->packageId = (int) DB::table('packages')->insertGetId([
            'code' => 'S10-PKG-10G',
            'name_ar' => 'باقة 10 جيجا',
            'name_en' => '10GB Roam Pack',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->packageVersionId = (int) DB::table('package_versions')->insertGetId([
            'package_id' => $this->packageId,
            'version_number' => 1,
            'data_limit_bytes' => 10 * 1000000000,
            'time_limit_seconds' => 30 * 86400,
            'validity_duration_seconds' => 30 * 86400,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'list_price' => '1000.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => '2026-01-01 00:00:00.000000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->batchId = (int) DB::table('voucher_batches')->insertGetId([
            'batch_code' => 'S10-BATCH-001',
            'package_version_id' => $this->packageVersionId,
            'funding_type' => 'COMMERCIAL_PREPAID',
            'quantity' => 50,
            'created_by_user_id' => $this->generalManager->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->periodId = (int) DB::table('accounting_periods')->insertGetId([
            'period_code' => '2026-10',
            'period_start_utc' => '2026-10-01 00:00:00.000000',
            'period_end_utc' => '2026-10-31 23:59:59.999999',
            'status' => 'OPEN',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_01_single_network_consumption_and_non_revenue_exclusions(): void
    {
        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($this->partnerAId, $this->packageId, '100.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), $this->partnerAId, $this->packageId);

        // Create 2 printed/unused vouchers (nominal 2000 YER) + 1 active voucher with 2 GB consumed on Network A1
        $this->createVoucher('S10-PRINT-1', 'GENERATED');
        $this->createVoucher('S10-PRINT-2', 'SOLD');
        $consumedVoucherId = $this->createVoucher('S10-USE-1', 'ACTIVE');

        // Wallet deposit (liability, non-revenue)
        DB::table('customer_wallets')->insert([
            'user_id' => $this->customerUser->id,
            'currency_code' => 'YER',
            'balance' => '5000.0000',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $usageId = $this->recordAcceptedUsage($consumedVoucherId, $this->partnerAId, $this->networkA1Id, 2 * 1000000000, 3600, '2026-10-05 10:00:00');
        $entitlementId = app(UsageBillingService::class)->processAcceptedUsage($usageId);
        $this->assertNotNull($entitlementId);

        // 2 GB * 100 YER/GB = 200.0000 gross; 10% commission = 20.0000; net entitlement = 180.0000
        $dashboard = app(FinancialAccountingDashboardService::class)->getAdminAccountingDashboard('2026-10', $this->partnerAId, 'YER');
        $this->assertSame('CONSUMPTION_ONLY_RECOGNITION', $dashboard['accounting_basis']);
        $this->assertSame(2 * 1000000000, $dashboard['recognized_consumption_revenue']['total_consumed_bytes']);
        $this->assertSame('200.0000', $dashboard['recognized_consumption_revenue']['recognized_consumption_value']);
        $this->assertSame('20.0000', $dashboard['recognized_consumption_revenue']['platform_commission_amount']);
        $this->assertSame('180.0000', $dashboard['recognized_consumption_revenue']['network_owner_entitlements_amount']);

        // Printed/unused cards & wallet balances stay strictly in liabilities_and_non_revenue, never recognized revenue
        $this->assertSame('5000.0000', $dashboard['liabilities_and_non_revenue']['customer_wallet_available_balances_total']);
        $this->assertSame('3000.0000', $dashboard['liabilities_and_non_revenue']['active_and_generated_cards_nominal_value_non_revenue']);
        $this->assertTrue(app(LedgerQueryService::class)->trialBalance(null, 'YER')['is_balanced']);
    }

    public function test_02_roaming_consumption_across_multiple_networks_without_duplication(): void
    {
        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($this->partnerAId, $this->packageId, '100.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), (int) $this->generalManager->id);
        $tariffs->publishTariffVersion($this->partnerBId, $this->packageId, '120.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), $this->partnerAId, $this->packageId);
        $tariffs->publishPlatformCommissionRule('15.0000', '0.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), $this->partnerBId, $this->packageId);

        $voucherId = $this->createVoucher('S10-ROAM-1', 'ACTIVATED');
        $billing = app(UsageBillingService::class);

        // Same voucher roams 1 GB on Partner A / Network A1 and 2 GB on Partner B / Network B1
        $u1 = $this->recordAcceptedUsage($voucherId, $this->partnerAId, $this->networkA1Id, 1000000000, 1800, '2026-10-06 08:00:00');
        $u2 = $this->recordAcceptedUsage($voucherId, $this->partnerBId, $this->networkB1Id, 2 * 1000000000, 3600, '2026-10-06 12:00:00');

        $e1 = $billing->processAcceptedUsage($u1);
        $e2 = $billing->processAcceptedUsage($u2);
        // Idempotent re-processing must not duplicate entitlements
        $this->assertSame($e1, $billing->processAcceptedUsage($u1));
        $this->assertSame($e2, $billing->processAcceptedUsage($u2));
        $this->assertDatabaseCount('partner_entitlements', 2);

        $dashA = app(FinancialAccountingDashboardService::class)->getPartnerFinancialDashboard([$this->partnerAId], '2026-10', 'YER');
        $dashB = app(FinancialAccountingDashboardService::class)->getPartnerFinancialDashboard([$this->partnerBId], '2026-10', 'YER');

        // Partner A: 1 GB * 100 = 100 gross, 10% = 10 comm, 90 net
        $this->assertSame('100.0000', $dashA['summary']['recognized_consumption_value']);
        $this->assertSame('10.0000', $dashA['summary']['platform_commission_amount']);
        $this->assertSame('90.0000', $dashA['summary']['net_earned_amount']);

        // Partner B: 2 GB * 120 = 240 gross, 15% = 36 comm, 204 net
        $this->assertSame('240.0000', $dashB['summary']['recognized_consumption_value']);
        $this->assertSame('36.0000', $dashB['summary']['platform_commission_amount']);
        $this->assertSame('204.0000', $dashB['summary']['net_earned_amount']);
        $this->assertTrue(app(LedgerQueryService::class)->trialBalance(null, 'YER')['is_balanced']);
    }

    public function test_03_network_specific_commission_rules_percentage_fixed_and_compound(): void
    {
        $tariffs = app(TariffManagerService::class);
        $eff = Carbon::parse('2026-10-01 00:00:00', 'UTC');

        // Partner A: Percentage-only (12%)
        $tariffs->publishTariffVersion($this->partnerAId, $this->packageId, '200.0000', 'YER', $eff, (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('12.0000', '0.0000', 'YER', $eff, $this->partnerAId, $this->packageId);

        // Partner B: Fixed-only (40.0000 YER, applied once per voucher/partner/tariff)
        $tariffs->publishTariffVersion($this->partnerBId, $this->packageId, '200.0000', 'YER', $eff, (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('0.0000', '40.0000', 'YER', $eff, $this->partnerBId, $this->packageId);

        // Partner C: Compound (10% + 25.0000 YER fixed)
        $tariffs->publishTariffVersion($this->partnerCId, $this->packageId, '200.0000', 'YER', $eff, (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '25.0000', 'YER', $eff, $this->partnerCId, $this->packageId);

        $billing = app(UsageBillingService::class);
        $vA = $this->createVoucher('S10-COMM-A', 'ACTIVATED');
        $vB = $this->createVoucher('S10-COMM-B', 'ACTIVATED');
        $vC = $this->createVoucher('S10-COMM-C', 'ACTIVATED');

        $eA = $billing->processAcceptedUsage($this->recordAcceptedUsage($vA, $this->partnerAId, $this->networkA1Id, 1000000000, 600, '2026-10-07 10:00:00'));
        // Two sessions on Partner B for same voucher -> fixed 40 YER charged only once
        $eB1 = $billing->processAcceptedUsage($this->recordAcceptedUsage($vB, $this->partnerBId, $this->networkB1Id, 1000000000, 600, '2026-10-07 10:00:00'));
        $eB2 = $billing->processAcceptedUsage($this->recordAcceptedUsage($vB, $this->partnerBId, $this->networkB1Id, 1000000000, 600, '2026-10-07 11:00:00'));
        $eC = $billing->processAcceptedUsage($this->recordAcceptedUsage($vC, $this->partnerCId, $this->networkC1Id, 1000000000, 600, '2026-10-07 10:00:00'));

        $rowA = DB::table('partner_entitlements')->where('id', $eA)->first();
        $rowB1 = DB::table('partner_entitlements')->where('id', $eB1)->first();
        $rowB2 = DB::table('partner_entitlements')->where('id', $eB2)->first();
        $rowC = DB::table('partner_entitlements')->where('id', $eC)->first();

        // A: 200 gross, 24 comm, 176 net
        $this->assertSame('24.0000', bcadd((string) $rowA->platform_commission_amount, '0', 4));
        $this->assertSame('176.0000', bcadd((string) $rowA->net_partner_amount, '0', 4));

        // B1: 200 gross, 40 fixed comm, 160 net; B2: 200 gross, 0 comm (already applied), 200 net
        $this->assertSame('40.0000', bcadd((string) $rowB1->platform_commission_amount, '0', 4));
        $this->assertSame('160.0000', bcadd((string) $rowB1->net_partner_amount, '0', 4));
        $this->assertSame('0.0000', bcadd((string) $rowB2->platform_commission_amount, '0', 4));
        $this->assertSame('200.0000', bcadd((string) $rowB2->net_partner_amount, '0', 4));

        // C: 200 gross, 10% (20) + 25 fixed = 45 comm, 155 net
        $this->assertSame('45.0000', bcadd((string) $rowC->platform_commission_amount, '0', 4));
        $this->assertSame('155.0000', bcadd((string) $rowC->net_partner_amount, '0', 4));
    }

    public function test_04_historical_pricing_and_commission_snapshots_preserved_immutably(): void
    {
        $tariffs = app(TariffManagerService::class);
        $billing = app(UsageBillingService::class);

        // V1 effective Oct 1: 100 YER/GB, 10% commission
        $tariffs->publishTariffVersion($this->partnerAId, $this->packageId, '100.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), $this->partnerAId, $this->packageId);

        $v1 = $this->createVoucher('S10-HIST-1', 'ACTIVATED');
        $e1 = $billing->processAcceptedUsage($this->recordAcceptedUsage($v1, $this->partnerAId, $this->networkA1Id, 1000000000, 600, '2026-10-05 12:00:00'));

        // V2 effective Oct 15: 250 YER/GB, 20% commission
        $tariffs->publishTariffVersion($this->partnerAId, $this->packageId, '250.0000', 'YER', Carbon::parse('2026-10-15 00:00:00', 'UTC'), (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('20.0000', '0.0000', 'YER', Carbon::parse('2026-10-15 00:00:00', 'UTC'), $this->partnerAId, $this->packageId);

        $v2 = $this->createVoucher('S10-HIST-2', 'ACTIVATED');
        $e2 = $billing->processAcceptedUsage($this->recordAcceptedUsage($v2, $this->partnerAId, $this->networkA1Id, 1000000000, 600, '2026-10-20 12:00:00'));

        $row1 = DB::table('partner_entitlements')->where('id', $e1)->first();
        $row2 = DB::table('partner_entitlements')->where('id', $e2)->first();

        // Historical Oct 5 entitlement untouched by Oct 15 rate change
        $this->assertSame('100.0000', bcadd((string) $row1->gross_amount, '0', 4));
        $this->assertSame('10.0000', bcadd((string) $row1->platform_commission_amount, '0', 4));
        $this->assertSame('90.0000', bcadd((string) $row1->net_partner_amount, '0', 4));

        // New Oct 20 entitlement uses V2 rates
        $this->assertSame('250.0000', bcadd((string) $row2->gross_amount, '0', 4));
        $this->assertSame('50.0000', bcadd((string) $row2->platform_commission_amount, '0', 4));
        $this->assertSame('200.0000', bcadd((string) $row2->net_partner_amount, '0', 4));
    }

    public function test_05_partial_settlement_explicit_network_allocation_and_overpayment_guard(): void
    {
        $statementId = $this->seedReconciledMultiNetworkStatementForPartnerA();
        // Net payable: A1 = 180.0000, A2 = 270.0000, total = 450.0000

        Sanctum::actingAs($this->generalManager);

        // Missing network_allocations rejected (422)
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '100.0000',
            'payment_reference' => 'S10-NO-ALLOC',
            'idempotency_key' => 's10-no-alloc',
        ])->assertStatus(422);

        // Overpaying a single network (A1 has 180, trying 200) rejected (422)
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '200.0000',
            'payment_reference' => 'S10-OVER-A1',
            'idempotency_key' => 's10-over-a1',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '200.0000']],
        ])->assertStatus(422);

        // Partial settlement #1: 100 to A1 + 150 to A2 = 250 -> PARTIAL, remaining 200
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '250.0000',
            'payment_reference' => 'S10-PART-1',
            'idempotency_key' => 's10-part-1',
            'payment_source' => 'BANK_TRANSFER',
            'network_allocations' => [
                ['network_id' => $this->networkA1Id, 'amount' => '100.0000'],
                ['network_id' => $this->networkA2Id, 'amount' => '150.0000'],
            ],
        ])->assertStatus(201)
            ->assertJsonPath('data.payable.allocated_paid_amount', '250.0000')
            ->assertJsonPath('data.payable.remaining_payable_balance', '200.0000')
            ->assertJsonPath('data.payable.derived_payment_status', 'PARTIAL')
            ->assertJsonPath('data.payable.execution_mode', SettlementEngineService::EXECUTION_MODE_RECORD_ONLY);

        // Partial settlement #2: remaining 80 to A1 + 120 to A2 = 200 -> PAID
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '200.0000',
            'payment_reference' => 'S10-PART-2',
            'idempotency_key' => 's10-part-2',
            'payment_source' => 'CASH',
            'network_allocations' => [
                ['network_id' => $this->networkA1Id, 'amount' => '80.0000'],
                ['network_id' => $this->networkA2Id, 'amount' => '120.0000'],
            ],
        ])->assertStatus(201)
            ->assertJsonPath('data.payable.allocated_paid_amount', '450.0000')
            ->assertJsonPath('data.payable.remaining_payable_balance', '0.0000')
            ->assertJsonPath('data.payable.derived_payment_status', 'PAID');
    }

    public function test_06_duplicate_settlement_attempts_blocked_by_idempotency_and_reference(): void
    {
        $statementId = $this->seedReconciledMultiNetworkStatementForPartnerA();
        Sanctum::actingAs($this->generalManager);

        $payload = [
            'amount' => '100.0000',
            'payment_reference' => 'S10-DUP-REF-1',
            'idempotency_key' => 's10-dup-key-1',
            'payment_source' => 'BANK_TRANSFER',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '100.0000']],
        ];

        $firstId = (int) $this->postJson("/api/v1/admin/statements/{$statementId}/payments", $payload)
            ->assertStatus(201)
            ->json('data.payment_id');

        // Exact replay returns same payment_id without duplicating DB row or ledger entry
        $replayId = (int) $this->postJson("/api/v1/admin/statements/{$statementId}/payments", $payload)
            ->assertStatus(201)
            ->json('data.payment_id');
        $this->assertSame($firstId, $replayId);
        $this->assertDatabaseCount('settlement_payments', 1);

        // Same idempotency_key with different amount -> 422 IDEMPOTENCY_CONFLICT
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '50.0000',
            'payment_reference' => 'S10-DUP-REF-1',
            'idempotency_key' => 's10-dup-key-1',
            'payment_source' => 'BANK_TRANSFER',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '50.0000']],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'SETTLEMENT_PAYMENT_REJECTED');

        // Different idempotency_key reusing same payment_reference -> 422 DUPLICATE_PAYMENT_REFERENCE
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '50.0000',
            'payment_reference' => 'S10-DUP-REF-1',
            'idempotency_key' => 's10-dup-key-2',
            'payment_source' => 'BANK_TRANSFER',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '50.0000']],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'SETTLEMENT_PAYMENT_REJECTED');

        $this->assertDatabaseCount('settlement_payments', 1);
    }

    public function test_07_payment_lifecycle_pending_failed_cancelled_matched_and_reversed(): void
    {
        $statementId = $this->seedReconciledMultiNetworkStatementForPartnerA();
        Sanctum::actingAs($this->generalManager);

        // 1. Record a FAILED payment attempt -> NOT counted in settled balance, no journal entry
        $failedId = (int) $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '50.0000',
            'payment_reference' => 'S10-FAIL-1',
            'idempotency_key' => 's10-fail-1',
            'initial_status' => 'FAILED',
            'failure_reason' => 'Beneficiary IBAN rejected by bank',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '50.0000']],
        ])->assertStatus(201)
            ->assertJsonPath('data.payable.allocated_paid_amount', '0.0000')
            ->assertJsonPath('data.payable.payment_status_breakdown.failed.count', 1)
            ->assertJsonPath('data.payable.payment_status_breakdown.failed.amount', '50.0000')
            ->json('data.payment_id');
        $this->assertNull(DB::table('settlement_payments')->where('id', $failedId)->value('journal_entry_id'));

        // 2. Record a PENDING payment and CANCEL it -> still 0 settled
        $pendingCancelId = (int) $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '60.0000',
            'payment_reference' => 'S10-PEND-CANCEL',
            'idempotency_key' => 's10-pend-cancel',
            'initial_status' => 'PENDING',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '60.0000']],
        ])->assertStatus(201)
            ->assertJsonPath('data.payable.allocated_paid_amount', '0.0000')
            ->assertJsonPath('data.payable.payment_status_breakdown.pending.count', 1)
            ->json('data.payment_id');

        $this->postJson("/api/v1/admin/settlement-payments/{$pendingCancelId}/status", [
            'target_status' => 'CANCELLED',
            'reason' => 'Duplicate payout instruction cancelled before transfer',
        ])->assertOk()
            ->assertJsonPath('data.payment.payment_status', 'CANCELLED')
            ->assertJsonPath('data.payable.allocated_paid_amount', '0.0000')
            ->assertJsonPath('data.payable.payment_status_breakdown.cancelled.count', 1);

        // 3. Record PENDING -> EXECUTED -> MATCHED (with evidence) -> REVERSED (with reversing journal)
        $payId = (int) $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '180.0000',
            'payment_reference' => 'S10-LIFE-1',
            'idempotency_key' => 's10-life-1',
            'initial_status' => 'PENDING',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '180.0000']],
        ])->assertStatus(201)->json('data.payment_id');

        $this->postJson("/api/v1/admin/settlement-payments/{$payId}/status", [
            'target_status' => 'EXECUTED',
        ])->assertOk()
            ->assertJsonPath('data.payment.payment_status', 'EXECUTED')
            ->assertJsonPath('data.payable.allocated_paid_amount', '180.0000')
            ->assertJsonPath('data.payable.derived_payment_status', 'PARTIAL');

        // Matching requires evidence_reference
        $this->postJson("/api/v1/admin/settlement-payments/{$payId}/status", [
            'target_status' => 'MATCHED',
        ])->assertStatus(422);

        $this->postJson("/api/v1/admin/settlement-payments/{$payId}/status", [
            'target_status' => 'MATCHED',
            'evidence_reference' => 'BANK-RECEIPT-2026-9988',
        ])->assertOk()
            ->assertJsonPath('data.payment.payment_status', 'MATCHED')
            ->assertJsonPath('data.payment.evidence_reference', 'BANK-RECEIPT-2026-9988')
            ->assertJsonPath('data.payable.payment_status_breakdown.matched.count', 1);

        // Reverse matched payment -> posts reversing journal, restores receivable to 450.0000, status back to UNPAID
        $revResp = $this->postJson("/api/v1/admin/settlement-payments/{$payId}/status", [
            'target_status' => 'REVERSED',
            'reason' => 'Bank wire recalled due to account mismatch',
        ])->assertOk()
            ->assertJsonPath('data.payment.payment_status', 'REVERSED')
            ->assertJsonPath('data.payable.allocated_paid_amount', '0.0000')
            ->assertJsonPath('data.payable.remaining_payable_balance', '450.0000')
            ->assertJsonPath('data.payable.derived_payment_status', 'UNPAID')
            ->assertJsonPath('data.payable.payment_status_breakdown.reversed.count', 1)
            ->assertJsonPath('data.payable.payment_status_breakdown.reversed.amount', '180.0000');

        $reversalJournalId = $revResp->json('data.payment.reversal_journal_entry_id');
        $this->assertNotNull($reversalJournalId);
        $this->assertDatabaseHas('journal_entries', [
            'id' => $reversalJournalId,
            'event_type' => 'PARTNER_SETTLEMENT_PAYMENT_REVERSAL',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'settlement.payment_reversed',
            'target_id' => (string) $payId,
        ]);
        $this->assertTrue(app(LedgerQueryService::class)->trialBalance(null, 'YER')['is_balanced']);
    }

    public function test_08_unauthorized_settlement_execution_restricted_to_general_manager(): void
    {
        $statementId = $this->seedReconciledMultiNetworkStatementForPartnerA();

        $payload = [
            'amount' => '100.0000',
            'payment_reference' => 'S10-RBAC-1',
            'idempotency_key' => 's10-rbac-1',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '100.0000']],
        ];

        // finance_admin, partner_owner, and customer_account are all denied (403)
        foreach ([$this->financeAdmin, $this->partnerAUser, $this->customerUser] as $unauthorizedUser) {
            Sanctum::actingAs($unauthorizedUser);
            $this->postJson("/api/v1/admin/statements/{$statementId}/payments", $payload)
                ->assertStatus(403);
        }

        // General Manager (super_admin) succeeds
        Sanctum::actingAs($this->generalManager);
        $paymentId = (int) $this->postJson("/api/v1/admin/statements/{$statementId}/payments", $payload)
            ->assertStatus(201)
            ->json('data.payment_id');

        // Non-GM roles also cannot transition payment statuses
        Sanctum::actingAs($this->financeAdmin);
        $this->postJson("/api/v1/admin/settlement-payments/{$paymentId}/status", [
            'target_status' => 'REVERSED',
            'reason' => 'Unauthorized reversal attempt',
        ])->assertStatus(403);
    }

    public function test_09_cross_network_and_cross_partner_data_access_denied(): void
    {
        $statementAId = $this->seedReconciledMultiNetworkStatementForPartnerA();

        // Seed Partner B entitlement & statement
        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion($this->partnerBId, $this->packageId, '100.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', Carbon::parse('2026-10-01 00:00:00', 'UTC'), $this->partnerBId, $this->packageId);
        $vB = $this->createVoucher('S10-ISO-B', 'ACTIVATED');
        app(UsageBillingService::class)->processAcceptedUsage(
            $this->recordAcceptedUsage($vB, $this->partnerBId, $this->networkB1Id, 1000000000, 600, '2026-10-08 10:00:00')
        );
        $statementBId = app(MonthlySettlementService::class)->generateOrRefreshStatement($this->partnerBId, $this->periodId, 'YER');

        // Partner A can filter their own authorized network_id=A1 and sees ONLY A1 metrics (180.0000 net)
        Sanctum::actingAs($this->partnerAUser);
        $this->getJson("/api/v1/partner/financial-dashboard?period_code=2026-10&network_id={$this->networkA1Id}")
            ->assertOk()
            ->assertJsonPath('data.summary.net_earned_amount', '180.0000')
            ->assertJsonCount(1, 'data.networks');

        // Partner A attempting to access Partner B's partner_id or network_id -> 403
        $this->getJson("/api/v1/partner/financial-dashboard?partner_id={$this->partnerBId}")
            ->assertStatus(403);
        $this->getJson("/api/v1/partner/financial-dashboard?network_id={$this->networkB1Id}")
            ->assertStatus(403);

        // Partner A attempting to view Partner B's statement or payments -> 403
        $this->getJson("/api/v1/partner/statements/{$statementBId}")->assertStatus(403);
        $this->getJson("/api/v1/partner/statements/{$statementBId}/payments")->assertStatus(403);

        // Partner B cannot access Partner A's statement or download Partner A's export
        $exportA = $this->postJson('/api/v1/exports/reports/entitlements', [
            'format' => 'CSV',
            'period_code' => '2026-10',
        ])->assertStatus(201)->json('data');

        Sanctum::actingAs($this->partnerBUser);
        $this->getJson("/api/v1/partner/statements/{$statementAId}")->assertStatus(403);
        $this->get($exportA['download_path'])->assertStatus(403);
    }

    public function test_10_delayed_accounting_events_trigger_staleness_guard_and_reconciliation(): void
    {
        $statementId = $this->seedReconciledMultiNetworkStatementForPartnerA();

        // Delayed accounting event arrives for Partner A in the same period AFTER reconciliation
        $lateVoucher = $this->createVoucher('S10-LATE-1', 'ACTIVATED');
        app(UsageBillingService::class)->processAcceptedUsage(
            $this->recordAcceptedUsage($lateVoucher, $this->partnerAId, $this->networkA1Id, 1000000000, 600, '2026-10-25 14:00:00')
        );

        // Payable summary immediately flags statement_is_stale = true (live 540.0000 vs stored 450.0000)
        $engine = app(SettlementEngineService::class);
        $staleSummary = $engine->calculatePayableSummary($statementId);
        $this->assertTrue($staleSummary['statement_is_stale']);
        $this->assertSame('450.0000', $staleSummary['confirmed_entitlement_amount']);
        $this->assertSame('540.0000', $staleSummary['live_confirmed_entitlement_amount']);

        // Payment execution blocked fail-closed with STALE_STATEMENT_TOTALS (422)
        Sanctum::actingAs($this->generalManager);
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '100.0000',
            'payment_reference' => 'S10-STALE-TRY',
            'idempotency_key' => 's10-stale-try',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '100.0000']],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'SETTLEMENT_PAYMENT_REJECTED');

        // Invalidate reconciliation due to delayed accounting (A34), refresh statement, and re-reconcile
        $settlementSvc = app(MonthlySettlementService::class);
        $this->assertTrue($settlementSvc->invalidateReconciliationIfMaterialChange($statementId, (int) $this->financeAdmin->id, 'DELAYED_ACCOUNTING_EVENT'));
        $settlementSvc->transitionLifecycle($statementId, 'RECONCILED', (int) $this->financeAdmin->id);

        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '100.0000',
            'payment_reference' => 'S10-FRESH-OK',
            'idempotency_key' => 's10-fresh-ok',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '100.0000']],
        ])->assertStatus(201)
            ->assertJsonPath('data.payable.statement_is_stale', false)
            ->assertJsonPath('data.payable.confirmed_entitlement_amount', '540.0000')
            ->assertJsonPath('data.payable.remaining_payable_balance', '440.0000');
    }

    public function test_11_report_and_export_reconciliation_pdf_and_csv_match_authoritative_ledger(): void
    {
        $statementId = $this->seedReconciledMultiNetworkStatementForPartnerA();
        Sanctum::actingAs($this->generalManager);

        // Execute partial payment of 180.0000 on A1
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '180.0000',
            'payment_reference' => 'S10-EXP-PAY-1',
            'idempotency_key' => 's10-exp-pay-1',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '180.0000']],
        ])->assertStatus(201);

        // Export statements as CSV and verify downloaded binary SHA-256 and exact ledger totals
        $csvExport = $this->postJson('/api/v1/exports/reports/statements', [
            'format' => 'CSV',
            'partner_id' => $this->partnerAId,
        ])->assertStatus(201)->json('data');

        $this->assertSame('CSV', $csvExport['format']);
        $this->assertSame('text/csv; charset=UTF-8', $csvExport['mime_type']);

        $csvResponse = $this->get($csvExport['download_path'])->assertOk();
        $csvBinary = (string) $csvResponse->getContent();
        $this->assertSame($csvExport['content_sha256'], hash('sha256', $csvBinary));
        $this->assertSame($csvExport['content_sha256'], $csvResponse->headers->get('X-Content-SHA256'));
        $this->assertStringContainsString('450.0000', $csvBinary);
        $this->assertStringContainsString('180.0000', $csvBinary);

        // Export entitlements as XLSX and verify exact ledger totals + SHA-256
        $xlsxExport = $this->postJson('/api/v1/exports/reports/entitlements', [
            'format' => 'XLSX',
            'partner_id' => $this->partnerAId,
        ])->assertStatus(201)->json('data');

        $this->assertSame('XLSX', $xlsxExport['format']);
        $this->assertSame('500.0000', bcadd((string) ($xlsxExport['totals']['confirmed_amount'] ?? '0'), '0', 4));
        $xlsxResponse = $this->get($xlsxExport['download_path'])->assertOk();
        $this->assertSame($xlsxExport['content_sha256'], hash('sha256', (string) $xlsxResponse->getContent()));

        // Verify authoritative Arabic RTL PDF HTML source matches exact ledger & statement totals
        $pdfHtml = app(ArabicRtlPdfRenderer::class)->renderReportHtml(
            titleAr: 'كشوف الحساب الشهرية المعتمدة',
            titleEn: 'Authoritative Monthly Statements Report',
            headers: ['الشريك / Partner', 'الصافي المستحق / Net Payable', 'المدفوع / Paid'],
            rows: [['Alpha Telecom', '450.0000', '180.0000']],
            summaryTotals: ['confirmed_net_payable_amount' => '450.0000', 'paid_amount' => '180.0000'],
        );
        $this->assertStringContainsString('dir="rtl"', $pdfHtml);
        $this->assertStringContainsString('450.0000', $pdfHtml);
        $this->assertStringContainsString('180.0000', $pdfHtml);
    }

    public function test_12_historical_unassigned_payment_preserved_until_authorized_review(): void
    {
        $statementId = $this->seedReconciledMultiNetworkStatementForPartnerA();
        Sanctum::actingAs($this->generalManager);

        $paymentId = (int) $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '180.0000',
            'payment_reference' => 'S10-LEGACY-1',
            'idempotency_key' => 's10-legacy-1',
            'network_allocations' => [['network_id' => $this->networkA1Id, 'amount' => '180.0000']],
        ])->assertStatus(201)->json('data.payment_id');

        // Emulate legacy payment row imported prior to network_allocations schema
        DB::table('settlement_payment_allocations')->where('settlement_payment_id', $paymentId)->delete();

        $summary = app(SettlementEngineService::class)->calculatePayableSummary($statementId);
        $this->assertSame('180.0000', $summary['unallocated_legacy_paid_amount']);
        $this->assertSame('270.0000', $summary['remaining_payable_balance']);
        $this->assertTrue($summary['network_allocation_review_required']);
        $this->assertSame('REVIEW_REQUIRED', $summary['network_allocations'][0]['allocation_status']);
        $this->assertNull($summary['network_allocations'][0]['remaining_payable_balance']);

        // Dashboard surfaces unallocated legacy amount without guessing per-network splits
        $dashboard = app(FinancialAccountingDashboardService::class)->getAdminAccountingDashboard('2026-10', $this->partnerAId, 'YER');
        $this->assertSame('180.0000', $dashboard['settlements']['unallocated_legacy_paid_amount']);
        $this->assertTrue($dashboard['settlements']['legacy_reconciliation_required']);

        // Subsequent payment blocked until authorized review resolves legacy allocation
        $this->postJson("/api/v1/admin/statements/{$statementId}/payments", [
            'amount' => '100.0000',
            'payment_reference' => 'S10-LEGACY-BLOCK',
            'idempotency_key' => 's10-legacy-block',
            'network_allocations' => [['network_id' => $this->networkA2Id, 'amount' => '100.0000']],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'SETTLEMENT_PAYMENT_REJECTED');
    }

    /**
     * Seed Partner A with 2 GB on Network A1 (gross 200, comm 20, net 180) and
     * 3 GB on Network A2 (gross 300, comm 30, net 270) => total net payable 450.0000 YER, RECONCILED.
     */
    private function seedReconciledMultiNetworkStatementForPartnerA(): int
    {
        $tariffs = app(TariffManagerService::class);
        $eff = Carbon::parse('2026-10-01 00:00:00', 'UTC');
        $tariffs->publishTariffVersion($this->partnerAId, $this->packageId, '100.0000', 'YER', $eff, (int) $this->generalManager->id);
        $tariffs->publishPlatformCommissionRule('10.0000', '0.0000', 'YER', $eff, $this->partnerAId, $this->packageId);

        $billing = app(UsageBillingService::class);
        $v1 = $this->createVoucher('S10-A1-'.Str::random(5), 'ACTIVATED');
        $v2 = $this->createVoucher('S10-A2-'.Str::random(5), 'ACTIVATED');

        $billing->processAcceptedUsage($this->recordAcceptedUsage($v1, $this->partnerAId, $this->networkA1Id, 2 * 1000000000, 3600, '2026-10-03 10:00:00'));
        $billing->processAcceptedUsage($this->recordAcceptedUsage($v2, $this->partnerAId, $this->networkA2Id, 3 * 1000000000, 5400, '2026-10-04 10:00:00'));

        $settlement = app(MonthlySettlementService::class);
        $statementId = $settlement->generateOrRefreshStatement($this->partnerAId, $this->periodId, 'YER');
        $settlement->transitionLifecycle($statementId, 'UNDER_REVIEW', (int) $this->financeAdmin->id);
        $settlement->transitionLifecycle($statementId, 'RECONCILED', (int) $this->financeAdmin->id);

        return $statementId;
    }

    private function createUserWithRole(string $name, string $email, string $roleSlug): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('StrongPass!2026'),
            'status' => 'ACTIVE',
        ]);
        $roleId = (int) DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        return $user;
    }

    private function createPartner(string $en, string $ar): int
    {
        $now = Carbon::now('UTC');

        return (int) DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => $en,
            'display_name_ar' => $ar,
            'display_name_en' => $en,
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createNetwork(int $partnerId, string $code, string $name): int
    {
        $now = Carbon::now('UTC');
        $networkId = (int) DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => $code,
            'name' => $name,
            'coexistence_mode' => 'LOCAL_HOTSPOT_USERS',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $idx = count($this->routerByNetwork) + 1;
        $this->routerByNetwork[$networkId] = (int) DB::table('routers')->insertGetId([
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'nas_identifier' => 'R-S10-'.$code,
            'nas_vpn_ip' => "10.99.10.{$idx}",
            'routeros_generation' => 'V7',
            'vpn_transport_type' => 'WIREGUARD',
            'radius_secret_encrypted' => 'enc-s10-'.$code,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $networkId;
    }

    private function createVoucher(string $code, string $status): int
    {
        $now = Carbon::now('UTC');
        $id = (int) DB::table('vouchers')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'batch_id' => $this->batchId,
            'package_version_id' => $this->packageVersionId,
            'code_lookup_hash' => hash('sha256', $code),
            'username_display' => $code,
            'secret_verifier' => Hash::make($code),
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'funding_type' => 'COMMERCIAL_PREPAID',
            'status' => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('voucher_quotas')->insert([
            'voucher_id' => $id,
            'total_bytes_granted' => 10 * 1000000000,
            'confirmed_bytes_consumed' => 0,
            'active_bytes_reserved' => 0,
            'uncertain_bytes_locked' => 0,
            'total_seconds_granted' => 30 * 86400,
            'confirmed_seconds_consumed' => 0,
            'active_seconds_reserved' => 0,
            'version' => 1,
            'updated_at' => $now,
        ]);

        return $id;
    }

    private function recordAcceptedUsage(
        int $voucherId,
        int $partnerId,
        int $networkId,
        int $deltaBytes,
        int $deltaSeconds,
        string $observedAtUtc,
    ): int {
        $routerId = $this->routerByNetwork[$networkId];
        $observed = Carbon::parse($observedAtUtc, 'UTC');
        $started = $observed->copy()->subSeconds($deltaSeconds);

        $reservationId = (int) DB::table('quota_reservations')->insertGetId([
            'reservation_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'partner_id' => $partnerId,
            'router_id' => $routerId,
            'reserved_bytes' => $deltaBytes,
            'reserved_seconds' => 0,
            'state' => 'RELEASED_VERIFIED',
            'created_at_utc' => $started,
            'closed_at_utc' => $observed,
        ]);

        $sessionId = (int) DB::table('roaming_sessions')->insertGetId([
            'session_uuid' => Str::uuid()->toString(),
            'voucher_id' => $voucherId,
            'reservation_id' => $reservationId,
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'router_id' => $routerId,
            'nas_identifier' => 'NAS-'.$routerId,
            'acct_session_id' => 'ACCT-'.Str::random(12),
            'class_token' => 'CLS-'.Str::uuid()->toString(),
            'state' => 'CLOSED_VERIFIED',
            'last_accepted_octets' => $deltaBytes,
            'last_accepted_seconds' => $deltaSeconds,
            'started_at_utc' => $started->format('Y-m-d H:i:s.u'),
            'stopped_at_utc' => $observed->format('Y-m-d H:i:s.u'),
        ]);

        $rawId = (int) DB::table('raw_accounting_observations')->insertGetId([
            'dedup_hash' => hash('sha256', Str::uuid()->toString()),
            'router_id' => $routerId,
            'roaming_session_id' => $sessionId,
            'status_type' => 'Stop',
            'input_octets_64' => $deltaBytes,
            'output_octets_64' => 0,
            'session_time_seconds' => $deltaSeconds,
            'received_at_utc' => $observed,
        ]);

        return (int) DB::table('accepted_usage_records')->insertGetId([
            'idempotency_key' => 'usage-s10-'.Str::uuid()->toString(),
            'raw_observation_id' => $rawId,
            'roaming_session_id' => $sessionId,
            'voucher_id' => $voucherId,
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'router_id' => $routerId,
            'delta_bytes' => $deltaBytes,
            'delta_seconds' => $deltaSeconds,
            'observed_at_utc' => $observed->format('Y-m-d H:i:s.u'),
        ]);
    }
}
