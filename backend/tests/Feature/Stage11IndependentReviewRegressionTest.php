<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Finance\Services\IndependentFinancialReconciliationService;
use App\Modules\Settlement\Services\MonthlySettlementService;
use App\Modules\Settlement\Services\PartnerStatementProjectionService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Stage 11 — Regression Tests for Confirmed Defects Found During Independent Technical Review.
 */
final class Stage11IndependentReviewRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_01_reconciliation_catches_unauthorized_revenue_on_customer_wallet_recharge_approval(): void
    {
        /** @var DoubleEntryLedgerService $ledger */
        $ledger = app(DoubleEntryLedgerService::class);
        $cashAcct = $ledger->ensureAccount('ASSET:CASH_ON_HAND:YER', 'Cash on Hand', 'ASSET');
        $revAcct = $ledger->ensureAccount('REVENUE:CONSUMPTION_SERVICE:YER', 'Consumption Revenue', 'REVENUE');

        // Simulate a tampered or buggy recharge approval entry crediting REVENUE
        $ledger->postEntry(
            idempotencyKey: 's11-reg-tampered-recharge-rev',
            eventType: 'CUSTOMER_WALLET_RECHARGE_APPROVAL',
            referenceType: 'customer_wallet_recharge_request',
            referenceId: '999',
            description: 'Tampered recharge approval crediting revenue',
            lines: [
                ['account_id' => $cashAcct, 'debit' => '1000.0000'],
                ['account_id' => $revAcct, 'credit' => '1000.0000'],
            ],
        );

        /** @var IndependentFinancialReconciliationService $reconciler */
        $reconciler = app(IndependentFinancialReconciliationService::class);
        $report = $reconciler->runFullReconciliation();

        $codes = array_column($report['discrepancies'], 'code');
        $this->assertContains('UNAUTHORIZED_REVENUE_RECOGNITION', $codes);
    }

    public function test_02_reconciliation_and_partner_projection_exclude_non_settled_payment_statuses(): void
    {
        $now = Carbon::now('UTC');
        $nowMicros = $now->format('Y-m-d H:i:s.u');

        /** @var AccountingPeriodService $periods */
        $periods = app(AccountingPeriodService::class);
        $period = $periods->resolveOrCreateForUtc($now);

        /** @var DoubleEntryLedgerService $ledger */
        $ledger = app(DoubleEntryLedgerService::class);
        $cashAcct = $ledger->ensureAccount('ASSET:CASH_ON_HAND:YER', 'Cash on Hand', 'ASSET');

        $partnerId = DB::table('partners')->insertGetId([
            'uuid' => Str::uuid()->toString(),
            'legal_name' => 'Stage 11 Partner LLC',
            'display_name_ar' => 'شريك المرحلة 11',
            'display_name_en' => 'Stage 11 Partner',
            'default_currency' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $networkId = DB::table('networks')->insertGetId([
            'partner_id' => $partnerId,
            'code' => 'N-S11-REG',
            'name' => 'Stage 11 Network',
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $payableAcct = $ledger->ensureAccount("LIABILITY:PARTNER_PAYABLE:{$partnerId}:YER", 'Partner Payable', 'LIABILITY', 'PARTNER', $partnerId);

        // Establish an independent authorized payable source, not just a stored statement total.
        $priorPeriod = $periods->resolveOrCreateForUtc($now->copy()->subMonthNoOverflow());
        $originId = DB::table('monthly_statements')->insertGetId([
            'statement_uuid' => Str::uuid()->toString(),
            'partner_id' => $partnerId,
            'accounting_period_id' => (int) $priorPeriod->id,
            'currency_code' => 'YER',
            'lifecycle_status' => 'RECONCILED',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $actor = User::factory()->create();
        app(MonthlySettlementService::class)->postLateAdjustment($originId, (int) $period->id, '1000.0000', 'TEST_CORRECTION', $actor->id, 's11-reg-payable-adjustment');

        // Seed 500.0000 YER executed payout + its journal entry
        $executedJeId = $ledger->postEntry(
            idempotencyKey: 's11-reg-pay-exec-je',
            eventType: 'SETTLEMENT_PAYMENT',
            referenceType: 'settlement_payment',
            referenceId: '1',
            description: 'Executed settlement payment',
            lines: [
                ['account_id' => $payableAcct, 'debit' => '500.0000'],
                ['account_id' => $cashAcct, 'credit' => '500.0000'],
            ],
            accountingPeriodId: (int) $period->id,
        );

        // Seed a reversed payout + its reversal journal entry
        $origRevJeId = $ledger->postEntry(
            idempotencyKey: 's11-reg-pay-rev-orig-je',
            eventType: 'SETTLEMENT_PAYMENT',
            referenceType: 'settlement_payment',
            referenceId: '2',
            description: 'Original settlement payment later reversed',
            lines: [
                ['account_id' => $payableAcct, 'debit' => '300.0000'],
                ['account_id' => $cashAcct, 'credit' => '300.0000'],
            ],
            accountingPeriodId: (int) $period->id,
        );
        $reversalJeId = $ledger->reverseEntry(
            originalEntryId: $origRevJeId,
            idempotencyKey: 's11-reg-pay-rev-je',
            reason: 'Bank wire bounced',
            targetOpenPeriodId: (int) $period->id,
        );

        $statementId = DB::table('monthly_statements')->insertGetId([
            'statement_uuid' => Str::uuid()->toString(),
            'partner_id' => $partnerId,
            'accounting_period_id' => (int) $period->id,
            'currency_code' => 'YER',
            'gross_entitlement_amount' => '0.0000',
            'adjustments_amount' => '1000.0000',
            'holds_amount' => '0.0000',
            'net_payable_amount' => '1000.0000',
            'paid_amount' => '500.0000',
            'lifecycle_status' => 'OPEN',
            'payment_status' => 'PARTIAL',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 1. EXECUTED payment (500.0000) with explicit network allocation -> counts
        $execPayId = DB::table('settlement_payments')->insertGetId([
            'idempotency_key' => 's11-pay-exec',
            'partner_id' => $partnerId,
            'monthly_statement_id' => $statementId,
            'payment_source' => 'BANK_TRANSFER',
            'payment_reference' => 'REF-EXEC-1',
            'amount' => '500.0000',
            'currency_code' => 'YER',
            'payment_status' => 'EXECUTED',
            'journal_entry_id' => $executedJeId,
            'paid_at_utc' => $nowMicros,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('settlement_payment_allocations')->insert([
            'settlement_payment_id' => $execPayId,
            'network_id' => $networkId,
            'amount' => '500.0000',
            'created_at' => $now,
        ]);

        // 2. PENDING, FAILED, CANCELLED payments (journal_entry_id = NULL) -> must NOT count or trigger orphan errors
        foreach (['PENDING', 'FAILED', 'CANCELLED'] as $idx => $status) {
            DB::table('settlement_payments')->insert([
                'idempotency_key' => "s11-pay-{$status}-{$idx}",
                'partner_id' => $partnerId,
                'monthly_statement_id' => $statementId,
                'payment_source' => 'BANK_TRANSFER',
                'payment_reference' => "REF-{$status}-{$idx}",
                'amount' => '400.0000',
                'currency_code' => 'YER',
                'payment_status' => $status,
                'journal_entry_id' => null,
                'paid_at_utc' => $nowMicros,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 3. REVERSED payment (300.0000) with valid original & reversal journals -> must NOT count toward paid_amount
        DB::table('settlement_payments')->insert([
            'idempotency_key' => 's11-pay-reversed',
            'partner_id' => $partnerId,
            'monthly_statement_id' => $statementId,
            'payment_source' => 'BANK_TRANSFER',
            'payment_reference' => 'REF-REV-1',
            'amount' => '300.0000',
            'currency_code' => 'YER',
            'payment_status' => 'REVERSED',
            'journal_entry_id' => $origRevJeId,
            'reversal_journal_entry_id' => $reversalJeId,
            'reversed_at_utc' => $nowMicros,
            'reversal_reason' => 'Bank wire bounced',
            'paid_at_utc' => $nowMicros,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /** @var IndependentFinancialReconciliationService $reconciler */
        $reconciler = app(IndependentFinancialReconciliationService::class);
        $report = $reconciler->runFullReconciliation();
        $settlementDiscrepancies = array_values(array_filter(
            $report['discrepancies'],
            static fn (array $d): bool => in_array($d['code'], [
                'SETTLEMENT_PAID_AMOUNT_MISMATCH',
                'SETTLEMENT_OVERPAYMENT',
                'ORPHANED_SETTLEMENT_PAYMENT',
                'ORPHANED_SETTLEMENT_REVERSAL',
                'LEGACY_UNASSIGNED_PAYMENT',
            ], true)
        ));
        $this->assertSame([], $settlementDiscrepancies, 'Non-settled payment statuses must not cause false-positive reconciliation discrepancies.');

        /** @var PartnerStatementProjectionService $projection */
        $projection = app(PartnerStatementProjectionService::class);
        $proj = $projection->computeForPartnerPeriod($partnerId, (int) $period->id, 'YER', $statementId);
        $this->assertSame('500.0000', $proj['paid_amount']);
    }

    public function test_03_double_entry_ledger_blocks_double_reversal_with_distinct_idempotency_keys(): void
    {
        /** @var DoubleEntryLedgerService $ledger */
        $ledger = app(DoubleEntryLedgerService::class);
        $cashAcct = $ledger->ensureAccount('ASSET:CASH_ON_HAND:YER', 'Cash on Hand', 'ASSET');
        $walletAcct = $ledger->ensureAccount('LIABILITY:CUSTOMER_WALLET_LIABILITY:YER', 'Customer Wallet Liability', 'LIABILITY');

        $origId = $ledger->postEntry(
            idempotencyKey: 's11-reg-orig-entry',
            eventType: 'CUSTOMER_WALLET_FUNDING',
            referenceType: 'test',
            referenceId: '1',
            description: 'Original funding entry',
            lines: [
                ['account_id' => $cashAcct, 'debit' => '250.0000'],
                ['account_id' => $walletAcct, 'credit' => '250.0000'],
            ],
        );

        $rev1 = $ledger->reverseEntry($origId, 's11-reg-rev-key-1', 'Correction #1');

        // Exact idempotent replay returns the same reversal entry ID
        $revReplay = $ledger->reverseEntry($origId, 's11-reg-rev-key-1', 'Correction #1');
        $this->assertSame($rev1, $revReplay);

        // Second reversal with a DIFFERENT idempotency key must be rejected
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage("Journal entry #{$origId} has already been reversed");
        $ledger->reverseEntry($origId, 's11-reg-rev-key-2', 'Duplicate reversal attempt');
    }

    public function test_04_general_manager_role_is_included_in_administration_portal_layer(): void
    {
        $this->assertContains('general_manager', User::ADMINISTRATION_ROLES);

        $gm = User::factory()->create([
            'name' => 'General Manager',
            'email' => 's11-gm@example.com',
            'status' => 'ACTIVE',
        ]);
        $gmRoleId = DB::table('roles')->where('slug', 'general_manager')->value('id');
        if ($gmRoleId === null) {
            $gmRoleId = DB::table('roles')->insertGetId([
                'slug' => 'general_manager',
                'name_en' => 'General Manager',
                'name_ar' => 'المدير العام',
                'requires_mfa' => true,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }
        DB::table('role_user')->insert([
            'user_id' => $gm->id,
            'role_id' => $gmRoleId,
        ]);

        $gm->refresh();
        $this->assertSame('ADMINISTRATION', $gm->portalLayer());
        $this->assertTrue($gm->canExecuteSettlementPayments());
    }
}
