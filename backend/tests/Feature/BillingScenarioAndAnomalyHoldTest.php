<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\BillingAnomalyHoldService;
use App\Modules\Billing\Services\BillingReconciliationService;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\FundedIssuanceService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

/**
 * Phase 17.8-17.9 Verification:
 * - Illustrative 10 GB / 1,000 YER / 20% commission roaming & ledger fixture scenario (A:240, B:160, C:400, Platform:200).
 * - Explicit funding/budget exposure enforcement (A29) and targeted anomaly-review settlement holds with authorized release/correction & idempotent replay (A37).
 */
final class BillingScenarioAndAnomalyHoldTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $email, string $roleSlug, ?int $partnerId = null): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::query()->create([
            'name' => $roleSlug.' User',
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'status' => 'ACTIVE',
        ]);

        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('id');
        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);

        if ($partnerId !== null) {
            DB::table('tenant_memberships')->insert([
                'user_id' => $user->id,
                'partner_id' => $partnerId,
                'role_id' => $roleId,
                'status' => 'ACTIVE',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        return $user;
    }

    public function test_illustrative_10gb_1000yer_20pct_commission_roaming_and_ledger_scenario(): void
    {
        $tariffs = app(TariffManagerService::class);
        $funded = app(FundedIssuanceService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);
        $reconciliation = app(BillingReconciliationService::class);
        $settlement = app(MonthlySettlementService::class);
        $periods = app(AccountingPeriodService::class);
        $gen = app(VoucherGeneratorService::class);

        $partnerA = SyntheticRoamingFixtures::createPartner('ILL-A');
        $partnerB = SyntheticRoamingFixtures::createPartner('ILL-B');
        $partnerC = SyntheticRoamingFixtures::createPartner('ILL-C');

        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-ILL-A');
        $netB = SyntheticRoamingFixtures::createNetwork($partnerB, 'NET-ILL-B');
        $netC = SyntheticRoamingFixtures::createNetwork($partnerC, 'NET-ILL-C');

        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-ill-a', '10.200.18.10', 'V7');
        SyntheticRoamingFixtures::createRouter($partnerB, $netB, 'nas-ill-b', '10.200.18.20', 'V7');
        SyntheticRoamingFixtures::createRouter($partnerC, $netC, 'nas-ill-c', '10.200.18.30', 'V7');

        // Illustrative fixture ONLY (10 GB = 10,000,000,000 decimal bytes, sale = 1,000 YER, commission = 20%)
        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-ILL-10GB', 'CODE_ONLY', 10000000000, 86400, 86400, '1000.0000');
        $voucher = $gen->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: false)['vouchers'][0];

        $financeUser = $this->createUserWithRole('finance-ill@wifiroam.test', 'finance_admin');
        $funded->issueFundedCommercialSale(
            voucherId: $voucher['id'],
            idempotencyKey: 'sale:illustrative-10gb',
            actorUserId: (int) $financeUser->id,
            externalSourceReference: 'EXT-ILLUSTRATIVE-10GB',
        );

        $effectiveFrom = now('UTC')->subHour();
        $tariffs->publishTariffVersion(null, null, '100.0000', 'YER', $effectiveFrom, null);
        $tariffs->publishPlatformCommissionRule('20.0000', '0.0000', 'YER', $effectiveFrom);

        // Network A: 3 GB consumed -> 240 YER partner entitlement, 60 YER commission
        $roaming->authorize('nas-ill-a', $voucher['username'], '', 'ill-sess-a', 'AA:17:08:00:00:01', '10.200.18.10');
        $acct->ingest('nas-ill-a', 'ill-sess-a', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.10');
        $acct->ingest('nas-ill-a', 'ill-sess-a', 'Stop', 1000000000, 0, 2000000000, 0, 900, null, 'User-Request', null, '10.200.18.10');

        // Network B: 2 GB consumed -> 160 YER partner entitlement, 40 YER commission
        $roaming->authorize('nas-ill-b', $voucher['username'], '', 'ill-sess-b', 'AA:17:08:00:00:01', '10.200.18.20');
        $acct->ingest('nas-ill-b', 'ill-sess-b', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.20');
        $acct->ingest('nas-ill-b', 'ill-sess-b', 'Stop', 500000000, 0, 1500000000, 0, 600, null, 'User-Request', null, '10.200.18.20');

        // Network C: 5 GB consumed -> 400 YER partner entitlement, 100 YER commission
        // 5,000,000,000 = input 2,000,000,000 + output 3,000,000,000 (both < 2^32)
        $roaming->authorize('nas-ill-c', $voucher['username'], '', 'ill-sess-c', 'AA:17:08:00:00:01', '10.200.18.30');
        $acct->ingest('nas-ill-c', 'ill-sess-c', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.30');
        $acct->ingest('nas-ill-c', 'ill-sess-c', 'Stop', 2000000000, 0, 3000000000, 0, 1200, null, 'User-Request', null, '10.200.18.30');

        $this->assertSame(3, $billing->processPendingOutbox());

        $entA = DB::table('partner_entitlements')->where('partner_id', $partnerA)->first();
        $entB = DB::table('partner_entitlements')->where('partner_id', $partnerB)->first();
        $entC = DB::table('partner_entitlements')->where('partner_id', $partnerC)->first();

        $this->assertSame(3000000000, (int) $entA->billable_bytes);
        $this->assertSame('240.0000', (string) $entA->net_partner_amount);
        $this->assertSame('60.0000', (string) $entA->platform_commission_amount);

        $this->assertSame(2000000000, (int) $entB->billable_bytes);
        $this->assertSame('160.0000', (string) $entB->net_partner_amount);
        $this->assertSame('40.0000', (string) $entB->platform_commission_amount);

        $this->assertSame(5000000000, (int) $entC->billable_bytes);
        $this->assertSame('400.0000', (string) $entC->net_partner_amount);
        $this->assertSame('100.0000', (string) $entC->platform_commission_amount);

        // Totals: 3+2+5 = 10 GB; 240+160+400 = 800 YER; commission = 200 YER; total allocation = 1,000 YER
        $totalBytes = (int) DB::table('partner_entitlements')->sum('billable_bytes');
        $totalPartnerNet = bcadd((string) DB::table('partner_entitlements')->sum('net_partner_amount'), '0', 4);
        $totalCommission = bcadd((string) DB::table('partner_entitlements')->sum('platform_commission_amount'), '0', 4);
        $totalAllocation = bcadd($totalPartnerNet, $totalCommission, 4);

        $this->assertSame(10000000000, $totalBytes);
        $this->assertSame('800.0000', $totalPartnerNet);
        $this->assertSame('200.0000', $totalCommission);
        $this->assertSame('1000.0000', $totalAllocation);

        // Deferred liability cleared to 0.0000 (1,000 sale credit - 1,000 consumption debit)
        $deferredAccId = DB::table('ledger_accounts')->where('code', 'LIABILITY:DEFERRED_VOUCHER_LIABILITY:YER')->value('id');
        $deferredDebits = bcadd((string) DB::table('journal_lines')->where('ledger_account_id', $deferredAccId)->sum('debit_amount'), '0', 4);
        $deferredCredits = bcadd((string) DB::table('journal_lines')->where('ledger_account_id', $deferredAccId)->sum('credit_amount'), '0', 4);
        $this->assertSame('1000.0000', $deferredDebits);
        $this->assertSame('1000.0000', $deferredCredits);

        // Monthly statements reflect exact net partner payables (240 / 160 / 400)
        $period = $periods->resolveOrCreateForUtc(Carbon::now('UTC'));
        $stmtA = DB::table('monthly_statements')->where('id', $settlement->generateOrRefreshStatement($partnerA, (int) $period->id, 'YER'))->first();
        $stmtB = DB::table('monthly_statements')->where('id', $settlement->generateOrRefreshStatement($partnerB, (int) $period->id, 'YER'))->first();
        $stmtC = DB::table('monthly_statements')->where('id', $settlement->generateOrRefreshStatement($partnerC, (int) $period->id, 'YER'))->first();
        $this->assertSame('240.0000', (string) $stmtA->net_payable_amount);
        $this->assertSame('160.0000', (string) $stmtB->net_payable_amount);
        $this->assertSame('400.0000', (string) $stmtC->net_payable_amount);

        // Reconciliation report confirms balanced ledger
        $report = $reconciliation->reconciliationReport();
        $this->assertTrue($report['ledger_reconciled']);
        $this->assertSame(0, $report['unposted_usage_count']);
    }

    public function test_funding_budget_exposure_blocks_unfunded_and_over_budget_consumption(): void
    {
        $tariffs = app(TariffManagerService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);
        $gen = app(VoucherGeneratorService::class);

        $partnerId = SyntheticRoamingFixtures::createPartner('COV-A');
        $netId = SyntheticRoamingFixtures::createNetwork($partnerId, 'NET-COV-A');
        SyntheticRoamingFixtures::createRouter($partnerId, $netId, 'nas-cov-a', '10.200.18.50', 'V7');
        $tariffs->publishTariffVersion(null, null, '100.0000', 'YER', now('UTC')->subHour(), null);

        // 1. Commercial voucher whose status was reverted to GENERATED (unfunded) -> blocked from creating unbacked payable
        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-COV-1', 'CODE_ONLY', 2000000000, 3600, 86400, '200.0000');
        $comm = $gen->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'][0];
        $roaming->authorize('nas-cov-a', $comm['username'], '', 'sess-cov-comm', null, '10.200.18.50');
        $acct->ingest('nas-cov-a', 'sess-cov-comm', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.50');
        $acct->ingest('nas-cov-a', 'sess-cov-comm', 'Stop', 1000000000, 0, 0, 0, 60, null, 'User-Request', null, '10.200.18.50');
        DB::table('vouchers')->where('id', $comm['id'])->update(['status' => 'GENERATED']);

        $usageId = (int) DB::table('accepted_usage_records')->where('voucher_id', $comm['id'])->value('id');
        try {
            $billing->processAcceptedUsage($usageId);
            $this->fail('Expected UNFUNDED_COMMERCIAL_VOUCHER exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('UNFUNDED_COMMERCIAL_VOUCHER', $e->getMessage());
        }
        $this->assertSame(0, DB::table('partner_entitlements')->count());

        // 2. Promotional voucher exceeding approved budget ceiling -> blocked from creating unbacked payable
        $now = now('UTC');
        $budgetId = DB::table('promotional_budgets')->insertGetId([
            'sponsor_type' => 'PLATFORM',
            'sponsor_partner_id' => null,
            'name' => 'Capped Promo Budget',
            'total_budget_amount' => '200.0000',
            'reserved_amount' => '0.0000',
            'consumed_amount' => '0.0000',
            'currency_code' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $promo = $gen->generateBatch($variantId, 1, 'PROMO_PLATFORM', promotionalBudgetId: $budgetId, markAsSold: true)['vouchers'][0];
        // Simulate prior consumption leaving only 50 YER remaining before a 100 YER usage arrives
        DB::table('promotional_budgets')->where('id', $budgetId)->update([
            'consumed_amount' => '150.0000',
            'reserved_amount' => '50.0000',
        ]);
        $roaming->authorize('nas-cov-a', $promo['username'], '', 'sess-cov-promo', null, '10.200.18.50');
        $acct->ingest('nas-cov-a', 'sess-cov-promo', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.50');
        $acct->ingest('nas-cov-a', 'sess-cov-promo', 'Stop', 1000000000, 0, 0, 0, 60, null, 'User-Request', null, '10.200.18.50');

        $promoUsageId = (int) DB::table('accepted_usage_records')->where('voucher_id', $promo['id'])->value('id');
        try {
            $billing->processAcceptedUsage($promoUsageId);
            $this->fail('Expected PROMO_BUDGET_EXPOSURE_EXCEEDED exception.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('PROMO_BUDGET_EXPOSURE_EXCEEDED', $e->getMessage());
        }
        $this->assertSame(0, DB::table('partner_entitlements')->count());
    }

    public function test_anomaly_hold_excludes_only_affected_payable_and_authorized_release_or_correction_is_idempotent(): void
    {
        $tariffs = app(TariffManagerService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);
        $settlement = app(MonthlySettlementService::class);
        $periods = app(AccountingPeriodService::class);
        $holds = app(BillingAnomalyHoldService::class);
        $gen = app(VoucherGeneratorService::class);

        $partnerA = SyntheticRoamingFixtures::createPartner('HLD-A');
        $netA = SyntheticRoamingFixtures::createNetwork($partnerA, 'NET-HLD-A');
        SyntheticRoamingFixtures::createRouter($partnerA, $netA, 'nas-hld-a', '10.200.18.40', 'V7');

        $tariffs->publishTariffVersion(null, null, '100.0000', 'YER', now('UTC')->subHour(), null);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-HLD-1', 'CODE_ONLY', 5000000000, 3600, 86400, '500.0000');
        $vouchers = $gen->generateBatch($variantId, 2, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'];

        // Session 1 (clean 1 GB = 100 YER)
        $roaming->authorize('nas-hld-a', $vouchers[0]['username'], '', 'hld-clean-1', 'BB:17:09:00:00:01', '10.200.18.40');
        $acct->ingest('nas-hld-a', 'hld-clean-1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.40');
        $acct->ingest('nas-hld-a', 'hld-clean-1', 'Stop', 500000000, 0, 500000000, 0, 300, null, 'User-Request', null, '10.200.18.40');

        // Session 2 (anomalous counter reset observed -> 2 GB = 200 YER)
        $roaming->authorize('nas-hld-a', $vouchers[1]['username'], '', 'hld-anom-2', 'BB:17:09:00:00:02', '10.200.18.40');
        $acct->ingest('nas-hld-a', 'hld-anom-2', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.40');
        $acct->ingest('nas-hld-a', 'hld-anom-2', 'Interim-Update', 1000000000, 0, 1000000000, 0, 300, null, null, null, '10.200.18.40');
        $acct->ingest('nas-hld-a', 'hld-anom-2', 'Stop', 100, 0, 100, 0, 360, null, 'User-Request', null, '10.200.18.40');

        $billing->processPendingOutbox();

        // Clean entitlement is CONFIRMED; anomalous entitlement is HELD_FOR_REVIEW with preserved evidence
        $cleanEnt = DB::table('partner_entitlements')->where('voucher_id', $vouchers[0]['id'])->first();
        $anomEnt = DB::table('partner_entitlements')->where('voucher_id', $vouchers[1]['id'])->orderBy('id')->first();

        $this->assertSame('CONFIRMED', (string) $cleanEnt->status);
        $this->assertSame('HELD_FOR_REVIEW', (string) $anomEnt->status);

        $activeHolds = $holds->listHolds($partnerA, 'ACTIVE_HOLD');
        $this->assertCount(1, $activeHolds);
        $this->assertSame('COUNTER_INCONSISTENCY', $activeHolds[0]['classification']);

        // Monthly statement excludes ONLY the held unverified payable (100 YER payable, NOT 300 YER)
        $period = $periods->resolveOrCreateForUtc(Carbon::now('UTC'));
        $stmtId = $settlement->generateOrRefreshStatement($partnerA, (int) $period->id, 'YER');
        $stmt = DB::table('monthly_statements')->where('id', $stmtId)->first();
        $this->assertSame('100.0000', (string) $stmt->net_payable_amount);

        // Unauthorized partner role cannot release or correct holds
        $partnerUser = $this->createUserWithRole('partner-hld@wifiroam.test', 'partner_owner', $partnerA);
        $financeUser = $this->createUserWithRole('finance-hld@wifiroam.test', 'finance_admin');

        $this->actingAs($partnerUser, 'sanctum')
            ->postJson("/api/v1/admin/billing/holds/{$activeHolds[0]['id']}/correct", ['review_notes' => 'Unauthorized attempt'])
            ->assertStatus(403);

        // Authorized finance admin corrects hold -> immutable ledger reversal, REVERSED status, and replay cannot duplicate value
        $correctRes = $this->actingAs($financeUser, 'sanctum')
            ->postJson("/api/v1/admin/billing/holds/{$activeHolds[0]['id']}/correct", [
                'review_notes' => 'Verified router counter reset discrepancy; reversed unverified entitlement.',
            ])
            ->assertStatus(200);
        $reversalId1 = (int) $correctRes->json('data.correction_journal_entry_id');
        $this->assertGreaterThan(0, $reversalId1);

        // Replay correction -> returns same reversal entry ID, zero duplicate journal entries
        $correctReplay = $this->actingAs($financeUser, 'sanctum')
            ->postJson("/api/v1/admin/billing/holds/{$activeHolds[0]['id']}/correct", [
                'review_notes' => 'Replay test',
            ])
            ->assertStatus(200);
        $this->assertSame($reversalId1, (int) $correctReplay->json('data.correction_journal_entry_id'));
        $this->assertSame('REVERSED', (string) DB::table('partner_entitlements')->where('id', $anomEnt->id)->value('status'));

        // Also verify manual hold + authorized release path on clean entitlement
        $manualHoldRes = $this->actingAs($financeUser, 'sanctum')
            ->postJson("/api/v1/admin/billing/entitlements/{$cleanEnt->id}/hold", [
                'classification' => 'DISCREPANCY_REVIEW',
                'reason_code' => 'ROUTINE_SPOT_CHECK',
                'neutral_summary' => 'Temporary review hold for telemetry cross-check.',
                'evidence' => ['ticket' => 'REV-1709'],
            ])
            ->assertStatus(201);
        $manualHoldId = (int) $manualHoldRes->json('data.hold_id');

        $settlement->generateOrRefreshStatement($partnerA, (int) $period->id, 'YER');
        $this->assertSame('0.0000', (string) DB::table('monthly_statements')->where('id', $stmtId)->value('net_payable_amount'));

        $this->actingAs($financeUser, 'sanctum')
            ->postJson("/api/v1/admin/billing/holds/{$manualHoldId}/release", [
                'review_notes' => 'Telemetry verified against NAS logs; cleared for settlement.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.entitlement_status', 'CONFIRMED')
            ->assertJsonPath('data.remaining_active_holds', 0);

        $settlement->generateOrRefreshStatement($partnerA, (int) $period->id, 'YER');
        $this->assertSame('100.0000', (string) DB::table('monthly_statements')->where('id', $stmtId)->value('net_payable_amount'));
    }

    /**
     * File 008 (Steps 16.6, 17.9, 23.6): Overlapping active holds on the same entitlement MUST keep
     * the entitlement HELD_FOR_REVIEW until ALL active holds are released, and correcting one hold
     * must supersede sibling holds with a single immutable reversal (never double-reversing).
     */
    public function test_overlapping_active_holds_keep_entitlement_held_until_all_released_and_prevent_double_reversal(): void
    {
        $tariffs = app(TariffManagerService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $acct = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);
        $settlement = app(MonthlySettlementService::class);
        $periods = app(AccountingPeriodService::class);
        $holds = app(BillingAnomalyHoldService::class);
        $gen = app(VoucherGeneratorService::class);

        $partner = SyntheticRoamingFixtures::createPartner('OVL-A');
        $net = SyntheticRoamingFixtures::createNetwork($partner, 'NET-OVL-A');
        SyntheticRoamingFixtures::createRouter($partner, $net, 'nas-ovl-a', '10.200.18.60', 'V7');
        $tariffs->publishTariffVersion(null, null, '100.0000', 'YER', now('UTC')->subHour(), null);

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-OVL-1', 'CODE_ONLY', 5000000000, 3600, 86400, '500.0000');
        $vouchers = $gen->generateBatch($variantId, 2, 'COMMERCIAL_PREPAID', markAsSold: true)['vouchers'];

        // Entitlement 1: 1 GB = 100 YER
        $roaming->authorize('nas-ovl-a', $vouchers[0]['username'], '', 'ovl-s1', null, '10.200.18.60');
        $acct->ingest('nas-ovl-a', 'ovl-s1', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.60');
        $acct->ingest('nas-ovl-a', 'ovl-s1', 'Stop', 1000000000, 0, 0, 0, 300, null, 'User-Request', null, '10.200.18.60');

        // Entitlement 2: 1 GB = 100 YER
        $roaming->authorize('nas-ovl-a', $vouchers[1]['username'], '', 'ovl-s2', null, '10.200.18.60');
        $acct->ingest('nas-ovl-a', 'ovl-s2', 'Start', 0, 0, 0, 0, 0, null, null, null, '10.200.18.60');
        $acct->ingest('nas-ovl-a', 'ovl-s2', 'Stop', 1000000000, 0, 0, 0, 300, null, 'User-Request', null, '10.200.18.60');

        $billing->processPendingOutbox();

        $ent1 = DB::table('partner_entitlements')->where('voucher_id', $vouchers[0]['id'])->first();
        $ent2 = DB::table('partner_entitlements')->where('voucher_id', $vouchers[1]['id'])->first();
        $financeUser = $this->createUserWithRole('finance-ovl@wifiroam.test', 'finance_admin');
        $period = $periods->resolveOrCreateForUtc(Carbon::now('UTC'));

        // Place TWO overlapping ACTIVE_HOLDs on Entitlement 1
        $hold1A = $holds->placeHoldOnEntitlement((int) $ent1->id, BillingAnomalyHoldService::CLASS_DISCREPANCY_REVIEW, 'HOLD_REASON_A', 'First review hold.', [], (int) $financeUser->id);
        $hold1B = $holds->placeHoldOnEntitlement((int) $ent1->id, BillingAnomalyHoldService::CLASS_SESSION_ANOMALY, 'HOLD_REASON_B', 'Second overlapping hold.', [], (int) $financeUser->id);

        // Release Hold 1A -> Entitlement 1 MUST stay HELD_FOR_REVIEW because Hold 1B is still ACTIVE_HOLD
        $relA = $holds->releaseHold($hold1A, (int) $financeUser->id, 'Cleared reason A only.');
        $this->assertSame('HELD_FOR_REVIEW', $relA['entitlement_status']);
        $this->assertSame(1, $relA['remaining_active_holds']);
        $this->assertSame('HELD_FOR_REVIEW', (string) DB::table('partner_entitlements')->where('id', $ent1->id)->value('status'));

        $stmtId = $settlement->generateOrRefreshStatement($partner, (int) $period->id, 'YER');
        // Only Entitlement 2 (100 YER) is CONFIRMED; Entitlement 1 remains excluded
        $this->assertSame('100.0000', (string) DB::table('monthly_statements')->where('id', $stmtId)->value('net_payable_amount'));

        // Release Hold 1B -> NOW Entitlement 1 transitions to CONFIRMED
        $relB = $holds->releaseHold($hold1B, (int) $financeUser->id, 'Cleared reason B as well.');
        $this->assertSame('CONFIRMED', $relB['entitlement_status']);
        $this->assertSame(0, $relB['remaining_active_holds']);
        $this->assertSame('CONFIRMED', (string) DB::table('partner_entitlements')->where('id', $ent1->id)->value('status'));

        $settlement->generateOrRefreshStatement($partner, (int) $period->id, 'YER');
        $this->assertSame('200.0000', (string) DB::table('monthly_statements')->where('id', $stmtId)->value('net_payable_amount'));

        // Place TWO overlapping holds on Entitlement 2 and resolve one with correction -> single reversal, sibling closed
        $hold2A = $holds->placeHoldOnEntitlement((int) $ent2->id, BillingAnomalyHoldService::CLASS_COUNTER_INCONSISTENCY, 'REV_A', 'Counter mismatch A.', [], (int) $financeUser->id);
        $hold2B = $holds->placeHoldOnEntitlement((int) $ent2->id, BillingAnomalyHoldService::CLASS_BUDGET_EXPOSURE, 'REV_B', 'Exposure check B.', [], (int) $financeUser->id);

        $revId = $holds->resolveHoldWithCorrection($hold2A, (int) $financeUser->id, 'Confirmed reversal.');
        $this->assertSame('REVERSED', (string) DB::table('partner_entitlements')->where('id', $ent2->id)->value('status'));
        $this->assertSame('CORRECTED', (string) DB::table('billing_anomaly_holds')->where('id', $hold2B)->value('status'));
        $this->assertSame($revId, (int) DB::table('billing_anomaly_holds')->where('id', $hold2B)->value('correction_journal_entry_id'));
        $this->assertSame(1, DB::table('journal_entries')->where('reverses_journal_entry_id', $ent2->journal_entry_id)->count());

        // Replay correction on sibling hold returns the exact same reversal ID (zero duplicate reversals)
        $this->assertSame($revId, $holds->resolveHoldWithCorrection($hold2B, (int) $financeUser->id, 'Replay on sibling hold.'));
    }
}
