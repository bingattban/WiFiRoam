<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Finance\Services\AccountingPeriodService;
use App\Modules\Finance\Services\ChartOfAccountsService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Finance\Services\FinancialPostingTemplateService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class LedgerIdempotencyCorrectionsAndQueriesTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $email, string $roleSlug): User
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

        return $user;
    }

    public function test_idempotent_posting_returns_single_journal_entry_with_no_duplicates(): void
    {
        $templates = app(FinancialPostingTemplateService::class);

        $firstId = $templates->postVoucherSale('idem-sale-9001', 'SALE-9001', new MoneyAmount('250.0000', 'YER'));
        $secondId = $templates->postVoucherSale('idem-sale-9001', 'SALE-9001', new MoneyAmount('250.0000', 'YER'));

        $this->assertSame($firstId, $secondId);
        $this->assertSame(1, DB::table('journal_entries')->where('idempotency_key', 'idem-sale-9001')->count());
        $this->assertSame(2, DB::table('journal_lines')->where('journal_entry_id', $firstId)->count());
    }

    public function test_reversal_and_adjustment_preserve_original_and_link_closed_period(): void
    {
        $financeAdmin = $this->createUserWithRole('fin-p16@wifiroam.test', 'finance_admin');
        $partnerOwner = $this->createUserWithRole('partner-p16@wifiroam.test', 'partner_owner');

        $chart = app(ChartOfAccountsService::class);
        $ledger = app(DoubleEntryLedgerService::class);
        $periods = app(AccountingPeriodService::class);

        $accounts = $chart->bootstrapPlatformChart('YER');

        // Create an older period (2026-11), post a sale there, then CLOSE that historical period
        $novPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-11-15 10:00:00', 'UTC'));
        $decPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2026-12-19 10:00:00', 'UTC'));

        $origEntryId = $ledger->postEntry(
            idempotencyKey: 'hist-sale-nov-1',
            eventType: 'VOUCHER_SALE',
            referenceType: 'voucher_sale',
            referenceId: 'NOV-1',
            description: 'Historical November sale with wrong amount',
            lines: [
                ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '400.0000'],
                ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '400.0000'],
            ],
            accountingPeriodId: (int) $novPeriod->id,
            currencyCode: 'YER',
        );

        DB::table('accounting_periods')->where('id', $novPeriod->id)->update(['status' => 'CLOSED']);

        // Partner cannot reverse or adjust posted journal (403 Forbidden)
        $this->actingAs($partnerOwner, 'sanctum')
            ->postJson("/api/v1/admin/ledger/entries/{$origEntryId}/reverse", [
                'idempotency_key' => 'rev-unauth-1',
                'reason' => 'Unauthorized partner reversal attempt',
            ])
            ->assertStatus(403);

        // Finance Admin reverses the closed-period entry into the current OPEN period (2026-12)
        $revResp = $this->actingAs($financeAdmin, 'sanctum')
            ->postJson("/api/v1/admin/ledger/entries/{$origEntryId}/reverse", [
                'idempotency_key' => 'rev-nov-1',
                'reason' => 'Wrong sale amount entered in November archive',
                'target_open_period_id' => (int) $decPeriod->id,
            ])
            ->assertStatus(201);

        $revResp->assertJsonPath('data.reversal_entry.reverses_journal_entry_id', $origEntryId);
        $revResp->assertJsonPath('data.reversal_entry.period_code', '2026-12');
        $revResp->assertJsonPath('data.reversal_entry.audit_metadata.original_period_code', '2026-11');

        // Original entry remains untouched and net balances return to 0.0000
        $this->assertDatabaseHas('journal_entries', ['id' => $origEntryId, 'accounting_period_id' => $novPeriod->id]);
        $this->assertSame('0.0000', $ledger->accountBalance($accounts['cash_voucher_sales']));
        $this->assertSame('0.0000', $ledger->accountBalance($accounts['unconsumed_prepaid_obligations']));

        // Double-reversal with a new idempotency key is rejected (422)
        $this->actingAs($financeAdmin, 'sanctum')
            ->postJson("/api/v1/admin/ledger/entries/{$origEntryId}/reverse", [
                'idempotency_key' => 'rev-nov-1-duplicate',
                'reason' => 'Second reversal attempt',
                'target_open_period_id' => (int) $decPeriod->id,
            ])
            ->assertStatus(422);

        // Linked adjustment entry posts the corrected 350.0000 amount
        $adjResp = $this->actingAs($financeAdmin, 'sanctum')
            ->postJson("/api/v1/admin/ledger/entries/{$origEntryId}/adjust", [
                'idempotency_key' => 'adj-nov-1',
                'reason' => 'Post corrected sale amount 350 YER',
                'target_open_period_id' => (int) $decPeriod->id,
                'lines' => [
                    ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '350.0000'],
                    ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '350.0000'],
                ],
            ])
            ->assertStatus(201);

        $adjResp->assertJsonPath('data.adjustment_entry.audit_metadata.adjusts_journal_entry_id', $origEntryId);
        $this->assertSame('350.0000', $ledger->accountBalance($accounts['cash_voucher_sales']));
        $this->assertSame('350.0000', $ledger->accountBalance($accounts['unconsumed_prepaid_obligations']));

        // Audit logs recorded both actions
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance.journal.reversed', 'actor_user_id' => $financeAdmin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance.journal.adjusted', 'actor_user_id' => $financeAdmin->id]);
    }

    public function test_reversal_rejects_keys_bound_to_another_journal_and_replays_exactly_once(): void
    {
        $admin = $this->createUserWithRole('fin-reversal@wifiroam.test', 'finance_admin');
        $templates = app(FinancialPostingTemplateService::class);
        $first = $templates->postVoucherSale('sale-reversal-a', 'SALE-A', new MoneyAmount('250.0000', 'YER'));
        $second = $templates->postVoucherSale('sale-reversal-b', 'SALE-B', new MoneyAmount('250.0000', 'YER'));
        $this->actingAs($admin, 'sanctum');
        $this->postJson("/api/v1/admin/ledger/entries/{$first}/reverse", [
            'idempotency_key' => 'sale-reversal-b',
            'reason' => 'Incorrect sale entry',
        ])->assertStatus(422);
        $this->assertDatabaseCount('journal_entries', 2);

        $payload = ['idempotency_key' => 'reverse-sale-a', 'reason' => 'Incorrect sale entry'];
        $firstResponse = $this->postJson("/api/v1/admin/ledger/entries/{$first}/reverse", $payload)
            ->assertCreated()
            ->assertJsonPath('data.reversal_entry.reverses_journal_entry_id', $first);
        $this->postJson("/api/v1/admin/ledger/entries/{$first}/reverse", $payload)
            ->assertCreated()
            ->assertJsonPath('data.reversal_entry.id', $firstResponse->json('data.reversal_entry.id'));
        $this->postJson("/api/v1/admin/ledger/entries/{$second}/reverse", $payload)
            ->assertStatus(422);
        $this->postJson("/api/v1/admin/ledger/entries/{$first}/reverse", array_replace($payload, ['reason' => 'Different correction reason']))
            ->assertStatus(422);
        $this->assertDatabaseCount('journal_entries', 3);
        $this->assertDatabaseCount('journal_lines', 6);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'finance.journal.reversed')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('reverses_journal_entry_id', $second)->count());
    }

    public function test_low_level_reversal_does_not_reuse_key_for_identical_lines_with_a_different_original(): void
    {
        $templates = app(FinancialPostingTemplateService::class);
        $ledger = app(DoubleEntryLedgerService::class);
        $first = $templates->postVoucherSale('same-ref-first', 'SAME-REF', new MoneyAmount('250.0000', 'YER'));
        $second = $templates->postVoucherSale('same-ref-second', 'SAME-REF', new MoneyAmount('250.0000', 'YER'));
        $reversal = $ledger->reverseEntry($first, 'same-ref-reversal', 'Correct first entry');

        try {
            $ledger->reverseEntry($second, 'same-ref-reversal', 'Correct first entry');
            $this->fail('A reversal may not be linked to a different original entry.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('IDEMPOTENCY_PAYLOAD_CONFLICT', $e->getMessage());
        }

        $this->assertDatabaseHas('journal_entries', ['id' => $reversal, 'reverses_journal_entry_id' => $first]);
        $this->assertDatabaseCount('journal_entries', 3);
        $this->assertSame(0, DB::table('journal_entries')->where('reverses_journal_entry_id', $second)->count());
    }

    public function test_adjustment_replay_is_bound_to_original_entry_reason_period_and_lines(): void
    {
        $admin = $this->createUserWithRole('fin-adjust-replay@wifiroam.test', 'finance_admin');
        $templates = app(FinancialPostingTemplateService::class);
        $accounts = app(ChartOfAccountsService::class)->bootstrapPlatformChart('YER');
        $original = $templates->postVoucherSale('adjust-original-a', 'SAME-ADJUST-REF', new MoneyAmount('250.0000', 'YER'));
        $other = $templates->postVoucherSale('adjust-original-b', 'SAME-ADJUST-REF', new MoneyAmount('250.0000', 'YER'));
        $periods = app(AccountingPeriodService::class);
        $period = $periods->resolveOrCreateForUtc(Carbon::parse('2026-12-19 10:00:00', 'UTC'));
        $otherPeriod = $periods->resolveOrCreateForUtc(Carbon::parse('2027-01-19 10:00:00', 'UTC'));
        $payload = [
            'idempotency_key' => 'adjust-replay-key',
            'reason' => 'Correct verified sale amount',
            'target_open_period_id' => (int) $period->id,
            'lines' => [
                ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '25.0000'],
                ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '25.0000'],
            ],
        ];

        $this->actingAs($admin, 'sanctum');
        $url = "/api/v1/admin/ledger/entries/{$original}/adjust";
        $first = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.adjustment_entry.audit_metadata.adjusts_journal_entry_id', $original);
        $this->postJson($url, array_replace($payload, ['lines' => array_reverse($payload['lines'])]))
            ->assertCreated()->assertJsonPath('data.adjustment_entry.id', $first->json('data.adjustment_entry.id'));
        $this->postJson("/api/v1/admin/ledger/entries/{$other}/adjust", $payload)->assertStatus(422);
        $this->postJson($url, array_replace($payload, ['reason' => 'Different correction reason']))->assertStatus(422);
        $this->postJson($url, array_replace($payload, ['target_open_period_id' => (int) $otherPeriod->id]))->assertStatus(422);
        $this->postJson($url, array_replace($payload, ['lines' => [
            ['account_id' => $accounts['cash_voucher_sales'], 'debit' => '30.0000'],
            ['account_id' => $accounts['unconsumed_prepaid_obligations'], 'credit' => '30.0000'],
        ]]))->assertStatus(422);

        $this->assertDatabaseCount('journal_entries', 3);
        $this->assertDatabaseCount('journal_lines', 6);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'finance.journal.adjusted')->count());
        $this->assertSame('525.0000', app(DoubleEntryLedgerService::class)->accountBalance($accounts['cash_voucher_sales']));
    }

    public function test_ledger_queries_reconcile_with_journal_lines_and_deny_unauthorized_roles(): void
    {
        $financeAdmin = $this->createUserWithRole('fin-q@wifiroam.test', 'finance_admin');
        $supportAgent = $this->createUserWithRole('sup-q@wifiroam.test', 'support_agent');
        $partnerViewer = $this->createUserWithRole('pv-q@wifiroam.test', 'partner_operator');

        $templates = app(FinancialPostingTemplateService::class);
        $entryId = $templates->postVoucherSale('q-sale-1', 'Q-100', new MoneyAmount('600.0000', 'YER'));

        // Unauthorized roles get 403 with zero data exposure
        foreach ([$supportAgent, $partnerViewer] as $unauthUser) {
            $this->actingAs($unauthUser, 'sanctum')->getJson('/api/v1/admin/ledger/accounts')->assertStatus(403);
            $this->actingAs($unauthUser, 'sanctum')->getJson('/api/v1/admin/ledger/trial-balance')->assertStatus(403);
            $this->actingAs($unauthUser, 'sanctum')->getJson('/api/v1/admin/ledger/entries')->assertStatus(403);
            $this->actingAs($unauthUser, 'sanctum')->getJson("/api/v1/admin/ledger/entries/{$entryId}")->assertStatus(403);
        }

        // Finance admin retrieves reconciled accounts, trial balance, entries list, and entry detail
        $this->actingAs($financeAdmin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/trial-balance?currency_code=YER')
            ->assertStatus(200)
            ->assertJsonPath('data.trial_balance.total_debits', '600.0000')
            ->assertJsonPath('data.trial_balance.total_credits', '600.0000')
            ->assertJsonPath('data.trial_balance.is_balanced', true);

        $this->actingAs($financeAdmin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/accounts?currency_code=YER')
            ->assertStatus(200)
            ->assertJsonFragment(['code' => ChartOfAccountsService::CODE_CASH_VOUCHER_SALES, 'net_balance' => '600.0000'])
            ->assertJsonFragment(['code' => ChartOfAccountsService::CODE_UNCONSUMED_PREPAID_OBLIGATIONS, 'net_balance' => '600.0000']);

        $this->actingAs($financeAdmin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/entries?reference_id=Q-100')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.entries.0.total_debit', '600.0000');

        $this->actingAs($financeAdmin, 'sanctum')
            ->getJson("/api/v1/admin/ledger/entries/{$entryId}")
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.entry.lines');
    }
}
