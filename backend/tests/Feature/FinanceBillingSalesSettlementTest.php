<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Sales\Services\VoucherSalesService;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\UsageAccounting\Services\UsageAccountingEngine;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FinanceBillingSalesSettlementTest extends TestCase
{
    use RefreshDatabase;

    private User $financeAdmin;

    private User $partnerAUser;

    private int $partnerAId;

    private int $partnerBId;

    private int $routerAId;

    private int $routerBId;

    private int $packageId;

    private int $packageVersionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->financeAdmin = User::factory()->create(['status' => 'ACTIVE']);
        $roleId = (int) DB::table('roles')->where('slug', 'finance_admin')->value('id');
        DB::table('role_user')->insert(['user_id' => $this->financeAdmin->id, 'role_id' => $roleId]);

        $now = now('UTC');
        $this->partnerAId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Aden Roam Net',
            'display_name_ar' => 'شبكة عدن',
            'display_name_en' => 'Aden Net',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->partnerBId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Mukalla Roam Net',
            'display_name_ar' => 'شبكة المكلا',
            'display_name_en' => 'Mukalla Net',
            'status' => 'ACTIVE',
            'default_currency' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->partnerAUser = User::factory()->create(['status' => 'ACTIVE']);
        $partnerOwnerRoleId = (int) DB::table('roles')->where('slug', 'partner_owner')->value('id');
        DB::table('tenant_memberships')->insert([
            'user_id' => $this->partnerAUser->id,
            'partner_id' => $this->partnerAId,
            'role_id' => $partnerOwnerRoleId,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $netA = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerAId, 'code' => 'ADEN-MAIN', 'name' => 'Aden-Main', 'coexistence_mode' => 'LOCAL_HOTSPOT_USERS', 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $netB = DB::table('networks')->insertGetId([
            'partner_id' => $this->partnerBId, 'code' => 'MUKALLA-MAIN', 'name' => 'Mukalla-Main', 'coexistence_mode' => 'LOCAL_USER_MANAGER', 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->routerAId = DB::table('routers')->insertGetId([
            'partner_id' => $this->partnerAId, 'network_id' => $netA, 'nas_identifier' => 'nas-fin-a', 'nas_vpn_ip' => '10.90.0.10',
            'routeros_generation' => 'V7', 'vpn_transport_type' => 'WIREGUARD', 'radius_secret_encrypted' => 'enc', 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->routerBId = DB::table('routers')->insertGetId([
            'partner_id' => $this->partnerBId, 'network_id' => $netB, 'nas_identifier' => 'nas-fin-b', 'nas_vpn_ip' => '10.90.0.20',
            'routeros_generation' => 'V6', 'vpn_transport_type' => 'IPSEC_IKEV2', 'radius_secret_encrypted' => 'enc', 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->packageId = DB::table('packages')->insertGetId([
            'code' => 'ROAM-10GB-FIN', 'name_ar' => 'باقة 10 جيجا', 'name_en' => '10GB Roam', 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->packageVersionId = DB::table('package_versions')->insertGetId([
            'package_id' => $this->packageId,
            'version_number' => 1,
            'data_limit_bytes' => 10_000_000_000,
            'time_limit_seconds' => 86400 * 30,
            'validity_duration_seconds' => 86400 * 30,
            'rate_limit_up_kbps' => 4096,
            'rate_limit_down_kbps' => 10240,
            'credential_mode' => 'EQUAL_CREDENTIALS',
            'list_price' => '1000.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => $now->copy()->subDays(5),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_double_entry_ledger_enforces_balance_idempotency_and_asia_aden_period_cutoffs(): void
    {
        $periods = app(AccountingPeriodService::class);
        $ledger = app(DoubleEntryLedgerService::class);

        // 2026-11-30 21:00:00 UTC == 2026-12-01 00:00:00 Asia/Aden (UTC+3) (A26)
        $decPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-11-30 21:00:00', 'UTC'));
        $this->assertSame('2026-12', $decPeriod->period_code);
        $this->assertSame('Asia/Aden', $decPeriod->timezone);
        $this->assertStringStartsWith('2026-11-30 21:00:00', (string) $decPeriod->period_start_utc);

        $cashId = $ledger->ensureAccount('ASSET:TEST_CASH:YER', 'Test Cash', 'ASSET');
        $liabId = $ledger->ensureAccount('LIABILITY:TEST_LIAB:YER', 'Test Liab', 'LIABILITY');

        // Unbalanced entry must be rejected (A28)
        try {
            $ledger->postEntry(
                idempotencyKey: 'unbalanced-1',
                eventType: 'TEST',
                referenceType: 'test',
                referenceId: '1',
                description: 'Bad entry',
                lines: [
                    ['account_id' => $cashId, 'debit' => '100.0000'],
                    ['account_id' => $liabId, 'credit' => '99.9999'],
                ],
            );
            $this->fail('Expected unbalanced journal entry to throw DomainException.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Unbalanced', $e->getMessage());
        }

        // Balanced idempotent posting
        $entryId1 = $ledger->postEntry(
            idempotencyKey: 'balanced-1',
            eventType: 'TEST_POST',
            referenceType: 'test',
            referenceId: '1',
            description: 'Balanced posting',
            lines: [
                ['account_id' => $cashId, 'debit' => '250.5000'],
                ['account_id' => $liabId, 'credit' => '250.5000'],
            ],
        );
        $entryId2 = $ledger->postEntry(
            idempotencyKey: 'balanced-1',
            eventType: 'TEST_POST',
            referenceType: 'test',
            referenceId: '1',
            description: 'Duplicate posting ignored',
            lines: [
                ['account_id' => $cashId, 'debit' => '250.5000'],
                ['account_id' => $liabId, 'credit' => '250.5000'],
            ],
        );

        $this->assertSame($entryId1, $entryId2);
        $this->assertSame('250.5000', $ledger->accountBalance($cashId));
        $this->assertSame('250.5000', $ledger->accountBalance($liabId));
    }

    public function test_end_to_end_sales_usage_billing_tariffs_promo_funding_settlement_holds_archive_and_adjustments(): void
    {
        $now = Carbon::now('UTC');
        $generator = app(VoucherGeneratorService::class);
        $sales = app(VoucherSalesService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);
        $settlement = app(MonthlySettlementService::class);
        $periods = app(AccountingPeriodService::class);
        $ledger = app(DoubleEntryLedgerService::class);

        // Seed synthetic test tariff v1 (80.0000 YER/GB) effective before usage, and v2 (120.0000 YER/GB) effective in future (A29)
        $tariffV1Id = DB::table('tariff_versions')->insertGetId([
            'partner_id' => null,
            'package_id' => $this->packageId,
            'version_number' => 1,
            'rate_per_gb' => '80.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => $now->copy()->subDays(10),
            'effective_to_utc' => $now->copy()->addDays(10),
            'approved_by_user_id' => $this->financeAdmin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('tariff_versions')->insert([
            'partner_id' => null,
            'package_id' => $this->packageId,
            'version_number' => 2,
            'rate_per_gb' => '120.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => $now->copy()->addDays(10),
            'effective_to_utc' => null,
            'approved_by_user_id' => $this->financeAdmin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Seed agent + 10% commission rule
        $agentUser = User::factory()->create(['status' => 'ACTIVE']);
        $agentId = DB::table('agents')->insertGetId([
            'user_id' => $agentUser->id,
            'partner_id' => null,
            'display_name' => 'Aden Pos Agent',
            'status' => 'ACTIVE',
            'currency_code' => 'YER',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('commission_rule_versions')->insert([
            'scope_type' => 'AGENT_COMMISSION',
            'commission_basis' => 'EXTERNAL_SALE',
            'agent_id' => $agentId,
            'rate_percent' => '10.0000',
            'fixed_amount' => '0.0000',
            'currency_code' => 'YER',
            'effective_from_utc' => $now->copy()->subDays(5),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 1. Generate 2 commercial vouchers: sell #1 (consumed), sell & refund #2 (unactivated)
        $batch = $generator->generateBatch(
            packageVersionId: $this->packageVersionId,
            quantity: 2,
            fundingType: 'COMMERCIAL_PREPAID',
            actorUserId: $this->financeAdmin->id,
        );
        $v1 = $batch['vouchers'][0];
        $v2 = $batch['vouchers'][1];

        $order1Id = $sales->sellVoucher($v1['id'], $agentId, 'sale-v1', $this->financeAdmin->id, externalSourceReference: 'EXT-sale-v1');
        $order2Id = $sales->sellVoucher($v2['id'], $agentId, 'sale-v2', $this->financeAdmin->id, externalSourceReference: 'EXT-sale-v2');

        $order1 = DB::table('sales_orders')->where('id', $order1Id)->first();
        $this->assertSame('1000.0000', (string) $order1->gross_amount);
        $this->assertSame('100.0000', (string) $order1->commission_amount);

        // ADR-011: Refund is denied fail-closed by default
        try {
            $sales->approveRefund($order2Id, 'CUSTOMER_CANCELLED', $this->financeAdmin->id);
            $this->fail('Expected CUSTOMER_REFUND_DISABLED_BY_POLICY by default under ADR-011.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CUSTOMER_REFUND_DISABLED_BY_POLICY', $e->getMessage());
        }

        // Under an explicit controlled policy toggle, unactivated voucher #2 reverses cleanly
        config()->set('wifi_roam.commercial_policy.allow_customer_refunds', true);
        try {
            $refundId = $sales->approveRefund($order2Id, 'CUSTOMER_CANCELLED', $this->financeAdmin->id);
            $this->assertGreaterThan(0, $refundId);
            $this->assertSame('REFUNDED', DB::table('vouchers')->where('id', $v2['id'])->value('status'));
        } finally {
            config()->set('wifi_roam.commercial_policy.allow_customer_refunds', false);
        }

        // 2. Consume 6 GB on Partner A and 4 GB on Partner B (A19 decimal GB)
        $authA = $roaming->authorize('nas-fin-a', $v1['username'], $v1['password'], 'fin-sess-a');
        $this->assertSame('ACCEPT', $authA['decision']);
        $accounting->ingest(
            nasIdentifier: 'nas-fin-a',
            acctSessionId: 'fin-sess-a',
            statusType: 'Stop',
            inputOctets: 1_000_000_000,
            inputGigawords: 0,
            outputOctets: 705_032_704,
            outputGigawords: 1, // 4,294,967,296 + 705,032,704 = 5,000,000,000; total = 6,000,000,000 (6 GB)
            sessionTimeSeconds: 3600,
        );

        // Activated/consumed voucher #1 cannot be refunded even if policy toggle were enabled
        config()->set('wifi_roam.commercial_policy.allow_customer_refunds', true);
        try {
            $sales->approveRefund($order1Id, 'LATE_REFUND_ATTEMPT', $this->financeAdmin->id);
            $this->fail('Expected refund of consumed voucher to fail.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Cannot refund', $e->getMessage());
        } finally {
            config()->set('wifi_roam.commercial_policy.allow_customer_refunds', false);
        }

        $authB = $roaming->authorize('nas-fin-b', $v1['username'], $v1['password'], 'fin-sess-b');
        $this->assertSame('ACCEPT', $authB['decision']);
        $accounting->ingest(
            nasIdentifier: 'nas-fin-b',
            acctSessionId: 'fin-sess-b',
            statusType: 'Stop',
            inputOctets: 1_000_000_000,
            inputGigawords: 0,
            outputOctets: 3_000_000_000,
            outputGigawords: 0, // total = 4,000,000,000 (4 GB)
            sessionTimeSeconds: 2400,
        );

        // 3. Also test funded PROMO_PLATFORM voucher consumed on Partner B (1 GB -> 80.0000 YER funded by promo budget, A24)
        $promoBudgetId = DB::table('promotional_budgets')->insertGetId([
            'sponsor_type' => 'PLATFORM',
            'sponsor_partner_id' => null,
            'name' => 'Launch Promo Pool',
            'total_budget_amount' => '2000.0000',
            'reserved_amount' => '0.0000',
            'consumed_amount' => '0.0000',
            'currency_code' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $promoBatch = $generator->generateBatch(
            packageVersionId: $this->packageVersionId,
            quantity: 1,
            fundingType: 'PROMO_PLATFORM',
            actorUserId: $this->financeAdmin->id,
            promotionalBudgetId: $promoBudgetId,
        );
        $promoV = $promoBatch['vouchers'][0];
        DB::table('vouchers')->where('id', $promoV['id'])->update(['status' => 'SOLD', 'sold_at_utc' => $now]);
        $promoAuth = $roaming->authorize('nas-fin-b', $promoV['username'], $promoV['password'], 'fin-sess-promo');
        $this->assertSame('ACCEPT', $promoAuth['decision']);
        $accounting->ingest(
            nasIdentifier: 'nas-fin-b',
            acctSessionId: 'fin-sess-promo',
            statusType: 'Stop',
            inputOctets: 200_000_000,
            inputGigawords: 0,
            outputOctets: 800_000_000,
            outputGigawords: 0, // 1 GB
            sessionTimeSeconds: 600,
        );

        // 4. Process outbox -> price all 3 accepted usage records using tariff v1 (80.0000 YER/GB)
        $processed = $billing->processPendingOutbox();
        $this->assertSame(3, $processed);
        $this->assertSame(0, DB::table('outbox_events')->where('status', 'PENDING')->count());
        $this->assertSame(3, DB::table('outbox_events')->where('status', 'COMPLETED')->whereNotNull('processed_at_utc')->count());

        // Second sweep must process 0 events (no duplicate polling or posting)
        $this->assertSame(0, $billing->processPendingOutbox());

        // Simulate crash-after-commit before outbox ack: re-open one outbox event and replay
        $entitlementCountBefore = DB::table('partner_entitlements')->count();
        $journalCountBefore = DB::table('journal_entries')->count();
        $firstOutboxId = (int) DB::table('outbox_events')->orderBy('id')->value('id');
        DB::table('outbox_events')->where('id', $firstOutboxId)->update(['status' => 'PENDING', 'processed_at_utc' => null]);
        $this->assertSame(1, $billing->processPendingOutbox());
        $this->assertSame('COMPLETED', DB::table('outbox_events')->where('id', $firstOutboxId)->value('status'));
        $this->assertSame($entitlementCountBefore, DB::table('partner_entitlements')->count());
        $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());

        // Partner A: 6 GB * 80 = 480.0000 YER; Partner B: (4 + 1) GB * 80 = 400.0000 YER
        $partnerAEntitlement = DB::table('partner_entitlements')->where('partner_id', $this->partnerAId)->first();
        $this->assertSame($tariffV1Id, (int) $partnerAEntitlement->tariff_version_id);
        $this->assertSame('480.0000', (string) $partnerAEntitlement->gross_amount);

        $partnerBTotal = DB::table('partner_entitlements')->where('partner_id', $this->partnerBId)->sum('gross_amount');
        $this->assertSame('400.0000', bcadd((string) $partnerBTotal, '0', 4));

        // Verify promo budget consumed_amount increased by 80.0000 YER (A24)
        $this->assertSame('80.0000', (string) DB::table('promotional_budgets')->where('id', $promoBudgetId)->value('consumed_amount'));

        // 5. Generate Monthly Statement for Partner A & Partner B
        $currentPeriod = $periods->resolveOrCreateForUtc($now);
        $stmtAId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $currentPeriod->id);
        $stmtBId = $settlement->generateOrRefreshStatement($this->partnerBId, (int) $currentPeriod->id);

        $stmtA = DB::table('monthly_statements')->where('id', $stmtAId)->first();
        $this->assertSame('480.0000', (string) $stmtA->gross_entitlement_amount);
        $this->assertSame('480.0000', (string) $stmtA->net_payable_amount);
        $this->assertSame('OPEN', $stmtA->lifecycle_status);
        $this->assertSame('UNPAID', $stmtA->payment_status);

        // Explainable hold required (A37): empty explanation must fail
        try {
            $settlement->placeHold($stmtAId, '80.0000', 'ANOMALY_REVIEW', '', $this->financeAdmin->id);
            $this->fail('Expected hold without explanation to fail.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('A37', $e->getMessage());
        }

        // Valid explainable hold: 80.0000 YER -> net payable drops to 400.0000 YER
        $settlement->placeHold(
            $stmtAId,
            '80.0000',
            'LATE_CDR_CHECK',
            'Holding 80 YER pending verification of high-volume burst on nas-fin-a.',
            $this->financeAdmin->id,
        );
        $this->assertSame('400.0000', (string) DB::table('monthly_statements')->where('id', $stmtAId)->value('net_payable_amount'));

        // 6. Strict 4-state manual transitions (A32-A34): skipping OPEN -> ARCHIVED via API fails with 422
        $this->actingAs($this->financeAdmin, 'sanctum')
            ->postJson("/api/v1/admin/statements/{$stmtAId}/transition", ['target_status' => 'ARCHIVED'])
            ->assertStatus(422);

        $this->actingAs($this->financeAdmin, 'sanctum')
            ->postJson("/api/v1/admin/statements/{$stmtAId}/transition", ['target_status' => 'UNDER_REVIEW'])
            ->assertOk();
        $this->actingAs($this->financeAdmin, 'sanctum')
            ->postJson("/api/v1/admin/statements/{$stmtAId}/transition", ['target_status' => 'RECONCILED'])
            ->assertOk();
        $this->actingAs($this->financeAdmin, 'sanctum')
            ->postJson("/api/v1/admin/statements/{$stmtAId}/transition", ['target_status' => 'ARCHIVED'])
            ->assertOk();

        // Verify immutable SHA-256 archive (A34)
        $archive = DB::table('statement_archives')->where('monthly_statement_id', $stmtAId)->first();
        $this->assertNotNull($archive);
        $this->assertSame(hash('sha256', (string) $archive->snapshot_json), (string) $archive->snapshot_sha256);

        // Attempting to refresh ARCHIVED statement must fail
        try {
            $settlement->generateOrRefreshStatement($this->partnerAId, (int) $currentPeriod->id);
            $this->fail('Expected refresh on ARCHIVED statement to fail.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('A34', $e->getMessage());
        }

        // 7. Independent 3-state payment tracking on ARCHIVED statement (UNPAID -> PARTIAL -> PAID, A36)
        $networkId = (int) DB::table('networks')->where('partner_id', $this->partnerAId)->value('id');
        $settlement->recordPayment($stmtAId, '150.0000', 'BANK-TX-001', 'pay-a-1', $this->financeAdmin->id, networkAllocations: [['network_id' => $networkId, 'amount' => '150.0000']]);
        $this->assertSame('PARTIAL', DB::table('monthly_statements')->where('id', $stmtAId)->value('payment_status'));

        $settlement->recordPayment($stmtAId, '250.0000', 'BANK-TX-002', 'pay-a-2', $this->financeAdmin->id, networkAllocations: [['network_id' => $networkId, 'amount' => '250.0000']]);
        $this->assertSame('PAID', DB::table('monthly_statements')->where('id', $stmtAId)->value('payment_status'));
        $this->assertSame('400.0000', (string) DB::table('monthly_statements')->where('id', $stmtAId)->value('paid_amount'));

        // Verify Partner A payable balance equals held 80.0000 YER (480 earned - 400 paid)
        $partnerAPayableId = (int) DB::table('ledger_accounts')
            ->where('code', "LIABILITY:PARTNER_PAYABLE:{$this->partnerAId}:YER")
            ->value('id');
        $this->assertSame('80.0000', $ledger->accountBalance($partnerAPayableId));

        // 8. Linked late adjustment into next OPEN period (A35) — archive snapshot remains untouched
        $nextMonthCode = $now->copy()->setTimezone('Asia/Aden')->addMonth()->format('Y-m');
        $nextPeriod = $periods->resolveOrCreateByCode($nextMonthCode);
        $settlement->postLateAdjustment($stmtAId, (int) $nextPeriod->id, '25.0000', 'LATE_STOP_CDR', $this->financeAdmin->id, 'finance-late-stop-cdr');

        $nextStmtAId = $settlement->generateOrRefreshStatement($this->partnerAId, (int) $nextPeriod->id);
        $this->assertSame('25.0000', (string) DB::table('monthly_statements')->where('id', $nextStmtAId)->value('adjustments_amount'));
        $this->assertSame('25.0000', (string) DB::table('monthly_statements')->where('id', $nextStmtAId)->value('net_payable_amount'));
        $this->assertSame($archive->snapshot_sha256, DB::table('statement_archives')->where('monthly_statement_id', $stmtAId)->value('snapshot_sha256'));

        // 9. Tenant isolation on GET /api/v1/partner/statements (Partner A never sees Partner B's statement)
        $resp = $this->actingAs($this->partnerAUser, 'sanctum')
            ->getJson('/api/v1/partner/statements')
            ->assertOk();
        $returnedPartnerIds = array_unique(array_column($resp->json('data.statements'), 'partner_id'));
        $this->assertSame([$this->partnerAId], $returnedPartnerIds);
        $this->assertNotContains($stmtBId, array_column($resp->json('data.statements'), 'id'));
    }

    public function test_approved_stock_roams_and_settles_confirmed_usage_without_any_sale(): void
    {
        config(['wifi_roam.require_ledger_backed_funding' => true]);
        $tariffs = app(TariffManagerService::class);
        $tariffs->publishTariffVersion(null, $this->packageId, '80.0000', 'YER', Carbon::now('UTC')->subDay(), $this->financeAdmin->id);
        $roaming = app(QuotaRoamingEngine::class);
        $accounting = app(UsageAccountingEngine::class);
        $billing = app(UsageBillingService::class);

        $this->actingAs($this->financeAdmin, 'sanctum')->postJson('/api/v1/admin/voucher-batches', [
            'package_version_id' => $this->packageVersionId,
            'quantity' => 4,
            'funding_type' => 'COMMERCIAL_PREPAID',
            'mark_as_sold' => true,
        ])->assertUnprocessable();

        $batch = $this->postJson('/api/v1/admin/voucher-batches', [
            'package_version_id' => $this->packageVersionId,
            'quantity' => 4,
            'funding_type' => 'COMMERCIAL_PREPAID',
        ])->assertCreated()->json('data');
        $id = $batch['batch_id'];
        [$used, $activated, $expired, $ready] = $batch['vouchers'];
        $endpoint = "/api/v1/admin/voucher-batches/{$id}/funding-approval";
        $proof = [
            'external_reference' => 'TEST-STOCK-FUNDING',
            'verified_total_amount' => '4000.0000',
            'funds_received_and_not_previously_recorded' => true,
        ];
        $this->assertSame('REJECT', $roaming->authorize('nas-fin-a', $used['username'], $used['password'], 'stock-a')['decision']);
        $this->getJson('/api/v1/admin/voucher-stock')->assertOk()->assertJsonPath('data.counts.PENDING_APPROVAL', 4);
        $this->postJson($endpoint, array_replace($proof, ['verified_total_amount' => '1.0000']))->assertUnprocessable();
        $this->postJson($endpoint, $proof)->assertOk();
        $this->postJson($endpoint, $proof)->assertOk(); // No duplicate liability on retry.
        $this->assertDatabaseCount('voucher_batch_funding_approvals', 1);
        $this->assertDatabaseCount('sales_orders', 0);
        $this->assertDatabaseCount('partner_entitlements', 0);
        $this->assertSame(1, DB::table('journal_entries')->where('event_type', 'VOUCHER_STOCK_FUNDING')->count());
        $this->assertSame(4, DB::table('vouchers')->where('batch_id', $id)->whereNull('sold_at_utc')->whereNull('activated_at_utc')->count());
        $this->getJson('/api/v1/admin/voucher-stock')->assertOk()->assertJsonPath('data.counts.READY_UNUSED', 4);

        $another = app(VoucherGeneratorService::class)->generateBatch($this->packageVersionId, 4, 'COMMERCIAL_PREPAID');
        $this->postJson('/api/v1/admin/voucher-batches/'.$another['batch_id'].'/funding-approval', $proof)->assertUnprocessable();

        try {
            $tariffs->publishTariffVersion(null, $this->packageId, '150.0000', 'YER', Carbon::now('UTC')->addDay(), $this->financeAdmin->id);
            $this->fail('Tariff exceeding approved stock funding must be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('funding', $e->getMessage());
        }

        // Two different serving networks receive only the confirmed part of the allowance.
        foreach (['nas-fin-a', 'nas-fin-b'] as $nas) {
            $this->assertSame('ACCEPT', $roaming->authorize($nas, $used['username'], $used['password'], 'stock-'.$nas)['decision']);
            $accounting->ingest(
                nasIdentifier: $nas,
                acctSessionId: 'stock-'.$nas,
                statusType: 'Stop',
                inputOctets: 100_000_000,
                inputGigawords: 0,
                outputOctets: 900_000_000,
                outputGigawords: 0,
                sessionTimeSeconds: 600,
            );
        }
        $this->assertSame(2, $billing->processPendingOutbox());
        $this->assertSame(0, $billing->processPendingOutbox());
        foreach ([$this->partnerAId, $this->partnerBId] as $partnerId) {
            $this->assertDatabaseHas('partner_entitlements', [
                'voucher_id' => $used['id'],
                'partner_id' => $partnerId,
                'gross_amount' => '80.0000',
            ]);
        }

        $this->assertSame('ACCEPT', $roaming->authorize('nas-fin-a', $activated['username'], $activated['password'], 'stock-activated')['decision']);
        $this->assertSame('ACCEPT', $roaming->authorize('nas-fin-b', $expired['username'], $expired['password'], 'stock-expired')['decision']);
        DB::table('vouchers')->where('id', $expired['id'])->update(['activated_at_utc' => now('UTC')->subDays(30), 'expires_at_utc' => now('UTC')->subSecond()]);

        $this->getJson('/api/v1/admin/voucher-stock?batch_id='.$id)
            ->assertOk()
            ->assertJsonPath('data.total', 4)
            ->assertJsonPath('data.activated', 3)
            ->assertJsonPath('data.used', 1)
            ->assertJsonPath('data.counts.READY_UNUSED', 1)
            ->assertJsonPath('data.counts.ACTIVATED_UNUSED', 1)
            ->assertJsonPath('data.counts.USED', 1)
            ->assertJsonPath('data.counts.EXPIRED', 1);
        $this->getJson('/api/v1/admin/voucher-stock?batch_id='.$id.'&state=EXPIRED')
            ->assertOk()->assertJsonCount(1, 'data.vouchers')->assertJsonPath('data.vouchers.0.id', $expired['id']);
        $this->assertNull(DB::table('vouchers')->where('id', $ready['id'])->value('sold_at_utc'));
        $this->assertDatabaseCount('sales_orders', 0);

        $this->actingAs($this->partnerAUser, 'sanctum')->getJson('/api/v1/admin/voucher-stock')->assertForbidden();
        $this->postJson($endpoint, $proof)->assertForbidden();
    }
}
