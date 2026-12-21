<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\ChartOfAccountsService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Finance\Services\FundedIssuanceService;
use App\Modules\Finance\Services\JournalCorrectionService;
use App\Modules\Finance\Services\LedgerQueryService;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Vouchers\Services\FundingEligibilityService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\Support\SyntheticRoamingFixtures;
use Tests\TestCase;

/**
 * Phase 16.8 & 16.9 Qualification Suite:
 * - Interrupted processing rollback & clean replay recovery
 * - Funded commercial sale & sponsored-budget promotional grant ledger path
 * - Over-budget & failed-posting cannot authorize first-use roaming grant
 * - Sale/grant never activates validity before first use
 */
final class LedgerQualificationAndFundedPathTest extends TestCase
{
    use RefreshDatabase;

    private function createActor(): User
    {
        return User::query()->create([
            'name' => 'Finance Qualifier',
            'email' => 'qual@wifiroam.test',
            'password' => Hash::make('Password123!'),
            'status' => 'ACTIVE',
        ]);
    }

    public function test_interrupted_transaction_leaves_zero_partial_postings_and_replays_cleanly(): void
    {
        $chart = app(ChartOfAccountsService::class);
        $ledger = app(DoubleEntryLedgerService::class);
        $queries = app(LedgerQueryService::class);
        $corrections = app(JournalCorrectionService::class);
        $actor = $this->createActor();

        $accounts = $chart->bootstrapPlatformChart('YER');

        // Simulate an interrupted workflow after posting inside an outer transaction -> full rollback
        try {
            DB::transaction(function () use ($ledger, $accounts, $actor): void {
                $ledger->postEntry(
                    idempotencyKey: 'qual-interrupt-1',
                    eventType: 'VOUCHER_SALE',
                    referenceType: 'voucher_sale',
                    referenceId: 'INT-1',
                    description: 'Interrupted synthetic sale',
                    lines: [
                        ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '750.0000'],
                        ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '750.0000'],
                    ],
                    createdByUserId: $actor->id,
                );

                throw new RuntimeException('Simulated mid-flight crash before commit');
            });
            $this->fail('Expected simulated crash.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated mid-flight crash', $e->getMessage());
        }

        // Zero pre-commit rows exist in MariaDB
        $this->assertSame(0, DB::table('journal_entries')->where('idempotency_key', 'qual-interrupt-1')->count());
        $this->assertSame('0.0000', $ledger->accountBalance($accounts['cash_voucher_sales']));

        // Clean replay succeeds once and duplicate replay is idempotent
        $entryId1 = $ledger->postEntry(
            idempotencyKey: 'qual-interrupt-1',
            eventType: 'VOUCHER_SALE',
            referenceType: 'voucher_sale',
            referenceId: 'INT-1',
            description: 'Recovered synthetic sale',
            lines: [
                ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '750.0000'],
                ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '750.0000'],
            ],
            createdByUserId: $actor->id,
        );
        $entryId2 = $ledger->postEntry(
            idempotencyKey: 'qual-interrupt-1',
            eventType: 'VOUCHER_SALE',
            referenceType: 'voucher_sale',
            referenceId: 'INT-1',
            description: 'Recovered synthetic sale duplicate',
            lines: [
                ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '750.0000'],
                ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '750.0000'],
            ],
            createdByUserId: $actor->id,
        );

        $this->assertSame($entryId1, $entryId2);
        $this->assertSame('750.0000', $ledger->accountBalance($accounts['cash_voucher_sales']));

        // Reversal restores zero balance while keeping trial balance exact
        $corrections->reverse($entryId1, 'qual-rev-1', 'Qualification reversal check', $actor->id);
        $this->assertSame('0.0000', $ledger->accountBalance($accounts['cash_voucher_sales']));

        $tb = $queries->trialBalance(null, 'YER');
        $this->assertTrue($tb['is_balanced']);
        $this->assertSame($tb['total_debits'], $tb['total_credits']);
    }

    public function test_funded_commercial_and_promotional_ledger_path_gates_first_use_authorization(): void
    {
        $actor = $this->createActor();
        $partnerId = SyntheticRoamingFixtures::createPartner('FUND-P1');
        $networkId = SyntheticRoamingFixtures::createNetwork($partnerId, 'FUND-N1');
        SyntheticRoamingFixtures::createRouter($partnerId, $networkId, 'nas-fund-1', '10.200.16.1', 'V7');

        $variantId = SyntheticRoamingFixtures::createPackageVariant('PKG-FUND-1', 'CODE_ONLY', 1000000000, 3600, 86400, '500.0000');

        $gen = app(VoucherGeneratorService::class);
        $funded = app(FundedIssuanceService::class);
        $eligibility = app(FundingEligibilityService::class);
        $roaming = app(QuotaRoamingEngine::class);
        $periods = app(AccountingPeriodService::class);
        $queries = app(LedgerQueryService::class);

        // Enable strict ledger-backed funding verification for first-use authorization
        config(['wifi_roam.require_ledger_backed_funding' => true]);

        // 1. Unsold/unfunded GENERATED commercial voucher is DENIED authorization
        $commVoucher = $gen->generateBatch($variantId, 1, 'COMMERCIAL_PREPAID', markAsSold: false)['vouchers'][0];
        $denyBeforeSale = $roaming->authorize('nas-fund-1', $commVoucher['username'], '', 'sess-before-sale', null, '10.200.16.1');
        $this->assertSame('REJECT', $denyBeforeSale['decision']);

        // 2. Funded commercial sale posts ONCE, does NOT start validity, and enables first-use authorization
        $sale1 = $funded->issueFundedCommercialSale($commVoucher['id'], 'sale-key-16-9', $actor->id, externalSourceReference: 'EXT-sale-key-16-9');
        $sale2 = $funded->issueFundedCommercialSale($commVoucher['id'], 'sale-key-16-9', $actor->id, externalSourceReference: 'EXT-sale-key-16-9');
        $this->assertSame($sale1['journal_entry_id'], $sale2['journal_entry_id']);

        $vRow = DB::table('vouchers')->where('id', $commVoucher['id'])->first();
        $this->assertSame('SOLD', $vRow->status);
        $this->assertNull($vRow->activated_at_utc, 'Sale must never start voucher validity.');

        $eligCheck = $eligibility->verifyVoucherEligibility($vRow, true);
        $this->assertTrue($eligCheck['eligible']);
        $this->assertTrue($eligCheck['ledger_backed']);

        $acceptAfterSale = $roaming->authorize('nas-fund-1', $commVoucher['username'], '', 'sess-after-sale', null, '10.200.16.1');
        $this->assertSame('ACCEPT', $acceptAfterSale['decision']);

        // 3. Promotional budget cap enforcement: 600 YER budget can fund 1x 500 YER grant, rejects 2nd (over-budget)
        $budgetId = DB::table('promotional_budgets')->insertGetId([
            'sponsor_type' => 'PLATFORM',
            'sponsor_partner_id' => null,
            'name' => 'Phase 16.9 Synthetic Cap Budget',
            'total_budget_amount' => '600.0000',
            'reserved_amount' => '0.0000',
            'consumed_amount' => '0.0000',
            'currency_code' => 'YER',
            'status' => 'ACTIVE',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // Generate two GENERATED vouchers via VoucherGeneratorService, marked as unfunded PROMO_PLATFORM pending grant
        $promoBatch = $gen->generateBatch($variantId, 2, 'COMMERCIAL_PREPAID', markAsSold: false);
        $p1 = $promoBatch['vouchers'][0];
        $p2 = $promoBatch['vouchers'][1];
        $p1Id = $p1['id'];
        $p2Id = $p2['id'];
        DB::table('vouchers')->whereIn('id', [$p1Id, $p2Id])->update(['funding_type' => 'PROMO_PLATFORM']);

        // First promo grant (500 <= 600) succeeds & enables authorization
        $grant1 = $funded->issueFundedPromotionalGrant($p1Id, $budgetId, 'promo-grant-1', $actor->id);
        $grant1Dup = $funded->issueFundedPromotionalGrant($p1Id, $budgetId, 'promo-grant-1', $actor->id);
        $this->assertSame($grant1['journal_entry_id'], $grant1Dup['journal_entry_id']);
        $this->assertNull(DB::table('vouchers')->where('id', $p1Id)->value('activated_at_utc'));

        $promoAccept = $roaming->authorize('nas-fund-1', $p1['username'], '', 'sess-promo-1', null, '10.200.16.1');
        $this->assertSame('ACCEPT', $promoAccept['decision']);

        // Second promo grant (500 + 500 = 1000 > 600) REJECTED atomically; voucher stays GENERATED and DENIED
        try {
            $funded->issueFundedPromotionalGrant($p2Id, $budgetId, 'promo-grant-2-over', $actor->id);
            $this->fail('Expected over-budget promotional grant to be rejected.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('PROMOTIONAL_BUDGET_CAP_EXCEEDED', $e->getMessage());
        }
        $this->assertSame('GENERATED', DB::table('vouchers')->where('id', $p2Id)->value('status'));
        $promoDeny = $roaming->authorize('nas-fund-1', $p2['username'], '', 'sess-promo-2', null, '10.200.16.1');
        $this->assertSame('REJECT', $promoDeny['decision']);

        // 4. Failed posting (CLOSED period) rolls back budget reservation & voucher state atomically
        $closedPeriod = $periods->resolveOrCreateForUtc(now('UTC'));
        DB::table('accounting_periods')->where('id', $closedPeriod->id)->update(['status' => 'CLOSED']);
        DB::table('promotional_budgets')->where('id', $budgetId)->update(['total_budget_amount' => '2000.0000']);

        try {
            $funded->issueFundedPromotionalGrant($p2Id, $budgetId, 'promo-grant-closed', $actor->id, (int) $closedPeriod->id);
            $this->fail('Expected closed period posting failure to roll back grant.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('CLOSED accounting period', $e->getMessage());
        }
        $this->assertSame('GENERATED', DB::table('vouchers')->where('id', $p2Id)->value('status'));
        $this->assertSame('500.0000', bcadd((string) DB::table('promotional_budgets')->where('id', $budgetId)->value('reserved_amount'), '0', 4));

        // 5. Global trial balance across ALL postings is strictly balanced
        $tb = $queries->trialBalance(null, 'YER');
        $this->assertTrue($tb['is_balanced']);
        $this->assertSame('1000.0000', $tb['total_debits']);
        $this->assertSame('1000.0000', $tb['total_credits']);
        $this->assertSame('0.0000', (new MoneyAmount($tb['total_debits'], 'YER'))->subtract(new MoneyAmount($tb['total_credits'], 'YER'))->amount);
    }
}
