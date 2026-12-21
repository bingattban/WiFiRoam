<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Core\Services\MoneyCalculatorService;
use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\ChartOfAccountsService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Finance\Services\FinancialPostingTemplateService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

final class FinancialLedgerFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_chart_of_accounts_enforces_entity_links_and_rejects_incompatible_definitions(): void
    {
        $chart = app(ChartOfAccountsService::class);
        $partner = SyntheticRoamingFixtures::createPartner('FIN-P1');

        $platformAccounts = $chart->bootstrapPlatformChart('YER');
        $this->assertArrayHasKey('cash_voucher_sales', $platformAccounts);
        $this->assertArrayHasKey('unconsumed_prepaid_obligations', $platformAccounts);
        $this->assertArrayHasKey('platform_revenue', $platformAccounts);

        $partnerPayableId = $chart->ensurePartnerPayableAccount($partner, 'YER');
        $agentPayableId = $chart->ensureAgentPayableAccount(42, 'YER');

        $this->assertDatabaseHas('ledger_accounts', [
            'id' => $partnerPayableId,
            'owner_type' => 'PARTNER',
            'owner_id' => $partner,
            'currency_code' => 'YER',
            'account_type' => 'LIABILITY',
        ]);
        $this->assertDatabaseHas('ledger_accounts', [
            'id' => $agentPayableId,
            'owner_type' => 'AGENT',
            'owner_id' => 42,
            'currency_code' => 'YER',
        ]);

        // Unapproved currency rejected
        try {
            $chart->ensureAccount('9999-UNAPPROVED', 'Bad Currency', 'ASSET', 'PLATFORM', null, 'EUR');
            $this->fail('Expected unsupported currency to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Unsupported currency', $e->getMessage());
        }

        // Non-existent partner rejected
        try {
            $chart->ensurePartnerPayableAccount(999999, 'YER');
            $this->fail('Expected missing partner entity to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Partner entity not found', $e->getMessage());
        }

        // Incompatible currency/classification on existing code rejected
        try {
            $chart->ensureAccount(
                ChartOfAccountsService::CODE_CASH_VOUCHER_SALES,
                'Wrong Type',
                'LIABILITY',
                'PLATFORM',
                null,
                'YER',
            );
            $this->fail('Expected incompatible account classification to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Incompatible account definition', $e->getMessage());
        }
    }

    public function test_double_entry_journal_atomicity_period_guard_and_metadata(): void
    {
        $chart = app(ChartOfAccountsService::class);
        $ledger = app(DoubleEntryLedgerService::class);
        $periods = app(AccountingPeriodService::class);

        $accounts = $chart->bootstrapPlatformChart('YER');

        // Balanced entry succeeds with effective_date and audit_metadata_json
        $entryId = $ledger->postEntry(
            idempotencyKey: 'p16-2-valid-1',
            eventType: 'VOUCHER_SALE',
            referenceType: 'voucher_sale',
            referenceId: 'sale-100',
            description: 'Balanced synthetic sale',
            lines: [
                ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '500.0000'],
                ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '500.0000'],
            ],
            currencyCode: 'YER',
            effectiveDate: '2026-12-19',
            auditMetadata: ['source' => 'unit-test', 'ticket' => 'P16-2'],
        );

        $this->assertDatabaseHas('journal_entries', [
            'id' => $entryId,
            'effective_date' => '2026-12-19',
            'currency_code' => 'YER',
        ]);

        // Unbalanced entry rejected with zero rows written
        $beforeEntries = DB::table('journal_entries')->count();
        $beforeLines = DB::table('journal_lines')->count();
        try {
            $ledger->postEntry(
                idempotencyKey: 'p16-2-unbalanced',
                eventType: 'VOUCHER_SALE',
                referenceType: 'voucher_sale',
                referenceId: 'sale-bad',
                description: 'Unbalanced entry',
                lines: [
                    ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '500.0000'],
                    ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '499.9999'],
                ],
            );
            $this->fail('Expected unbalanced entry to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Unbalanced journal entry', $e->getMessage());
        }
        $this->assertSame($beforeEntries, DB::table('journal_entries')->count());
        $this->assertSame($beforeLines, DB::table('journal_lines')->count());

        // Mid-posting failure (non-existent account on line 2) cannot leave orphaned half-entry
        try {
            $ledger->postEntry(
                idempotencyKey: 'p16-2-orphan-guard',
                eventType: 'VOUCHER_SALE',
                referenceType: 'voucher_sale',
                referenceId: 'sale-orphan',
                description: 'Invalid second account',
                lines: [
                    ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '100.0000'],
                    ['account_id' => 987654321, 'credit' => '100.0000'],
                ],
            );
            $this->fail('Expected invalid account to fail atomically.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Ledger account not found', $e->getMessage());
        }
        $this->assertSame($beforeEntries, DB::table('journal_entries')->count());
        $this->assertSame($beforeLines, DB::table('journal_lines')->count());

        // Posting to a CLOSED accounting period is rejected
        $period = $periods->resolveOrCreateForUtc(now('UTC'));
        DB::table('accounting_periods')->where('id', $period->id)->update(['status' => 'CLOSED']);

        try {
            $ledger->postEntry(
                idempotencyKey: 'p16-2-closed-period',
                eventType: 'VOUCHER_SALE',
                referenceType: 'voucher_sale',
                referenceId: 'sale-closed',
                description: 'Closed period attempt',
                lines: [
                    ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '10.0000'],
                    ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '10.0000'],
                ],
                accountingPeriodId: (int) $period->id,
            );
            $this->fail('Expected posting into CLOSED period to fail.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CLOSED accounting period', $e->getMessage());
        }
    }

    public function test_exact_monetary_arithmetic_rounding_cumulative_and_large_amounts(): void
    {
        $calc = app(MoneyCalculatorService::class);

        // Small & cumulative (1000 x 0.0001 === 0.1000 exact, zero float drift)
        $micros = array_fill(0, 1000, new MoneyAmount('0.0001', 'YER'));
        $sum = $calc->sum($micros, 'YER');
        $this->assertSame('0.1000', $sum->amount);

        // Large amounts (DECIMAL(18,4) range)
        $large = new MoneyAmount('999999999999.9999', 'YER');
        $plusMicro = $large->add(new MoneyAmount('0.0001', 'YER'));
        $this->assertSame('1000000000000.0000', $plusMicro->amount);

        // HALF_UP vs HALF_EVEN rounding
        $this->assertSame('1.25', $calc->roundDecimal('1.245', 2, MoneyCalculatorService::ROUND_HALF_UP));
        $this->assertSame('1.24', $calc->roundDecimal('1.245', 2, MoneyCalculatorService::ROUND_HALF_EVEN));
        $this->assertSame('1.26', $calc->roundDecimal('1.255', 2, MoneyCalculatorService::ROUND_HALF_EVEN));

        // Zero-drift proportional allocation: 100.0000 split 1:1:1 sums back to 100.0000 exact
        $parts = $calc->allocate(new MoneyAmount('100.0000', 'YER'), ['a' => '1', 'b' => '1', 'c' => '1'], 4);
        $reconstructed = $calc->sum(array_values($parts), 'YER');
        $this->assertSame('100.0000', $reconstructed->amount);
        $this->assertSame('33.3334', $parts['a']->amount);
        $this->assertSame('33.3333', $parts['b']->amount);
        $this->assertSame('33.3333', $parts['c']->amount);
    }

    public function test_financial_categories_templates_separate_sale_from_consumption_and_balance(): void
    {
        $templates = app(FinancialPostingTemplateService::class);
        $chart = app(ChartOfAccountsService::class);
        $ledger = app(DoubleEntryLedgerService::class);

        $partner = SyntheticRoamingFixtures::createPartner('FIN-HOST-A');
        $accounts = $chart->bootstrapPlatformChart('YER');

        // 1. Voucher sale -> Cash (Debit) / Unconsumed Prepaid Obligations (Credit); Platform Revenue stays 0!
        $templates->postVoucherSale('tpl-sale-1', 'S-1001', new MoneyAmount('1300.0000', 'YER'));
        $this->assertSame('1300.0000', $ledger->accountBalance($accounts['cash_voucher_sales']));
        $this->assertSame('1300.0000', $ledger->accountBalance($accounts['unconsumed_prepaid_obligations']));
        $this->assertSame('0.0000', $ledger->accountBalance($accounts['platform_revenue']));

        // 2. Verified usage consumption -> Unconsumed Obligations (Debit) / Partner Payable (700) + Platform Revenue (300)
        $templates->postUsageConsumption(
            'tpl-usage-1',
            'U-2001',
            $partner,
            new MoneyAmount('700.0000', 'YER'),
            new MoneyAmount('300.0000', 'YER'),
        );
        $partnerPayableId = $chart->ensurePartnerPayableAccount($partner, 'YER');
        $this->assertSame('300.0000', $ledger->accountBalance($accounts['unconsumed_prepaid_obligations']));
        $this->assertSame('700.0000', $ledger->accountBalance($partnerPayableId));
        $this->assertSame('300.0000', $ledger->accountBalance($accounts['platform_revenue']));

        // 3. Agent commission -> Expense (50) / Agent Payable (50)
        $templates->postAgentCommission('tpl-comm-1', 'C-3001', 7, new MoneyAmount('50.0000', 'YER'));
        $agentPayableId = $chart->ensureAgentPayableAccount(7, 'YER');
        $this->assertSame('50.0000', $ledger->accountBalance($accounts['agent_commission_expense']));
        $this->assertSame('50.0000', $ledger->accountBalance($agentPayableId));

        // 4. Promotional funding + promo consumption
        $templates->postPromotionalFunding('tpl-promo-1', 'P-4001', new MoneyAmount('200.0000', 'YER'));
        $templates->postUsageConsumption(
            'tpl-promo-use-1',
            'PU-4002',
            $partner,
            new MoneyAmount('150.0000', 'YER'),
            new MoneyAmount('0.0000', 'YER'),
            isPromotional: true,
        );
        $this->assertSame('200.0000', $ledger->accountBalance($accounts['promo_costs_expense']));
        $this->assertSame('50.0000', $ledger->accountBalance($accounts['unconsumed_promo_obligations']));
        $this->assertSame('850.0000', $ledger->accountBalance($partnerPayableId));

        // 5. ADR-011: Ordinary customer refund MUST fail closed by default (unused 300.0000 stays unbilled/unrefunded)
        try {
            $templates->postVoucherRefund('tpl-refund-1', 'R-5001', new MoneyAmount('300.0000', 'YER'));
            $this->fail('Expected ADR-011 to block customer voucher refund by default.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CUSTOMER_REFUND_DISABLED_BY_POLICY', $e->getMessage());
        }
        $this->assertSame('300.0000', $ledger->accountBalance($accounts['unconsumed_prepaid_obligations']));
        $this->assertSame('0.0000', $ledger->accountBalance($accounts['refunds_payable']));

        // Global trial balance check: total debits === total credits across all journal lines
        $totals = DB::table('journal_lines')
            ->selectRaw('COALESCE(SUM(debit_amount), 0) AS d, COALESCE(SUM(credit_amount), 0) AS c')
            ->first();
        $this->assertSame(
            bcadd((string) $totals->d, '0', 4),
            bcadd((string) $totals->c, '0', 4),
        );
    }
}
