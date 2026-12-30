<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stage 06 — Independent Financial Ledger & Lifecycle Reconciliation Service.
 *
 * Strictly READ-ONLY: never mutates or silently repairs historical financial records.
 * Derives expected balances, liabilities, consumption entitlements, commissions, and
 * settlement totals independently from authoritative source records using exact
 * DECIMAL(18,4) / BCMath arithmetic without invoking production posting calculators.
 */
final class IndependentFinancialReconciliationService
{
    public const EXCLUSIVE_CURRENCY = 'YER';

    private const BYTES_PER_GB = '1000000000';

    private const SECONDS_PER_HOUR = '3600';

    /** @var list<string> */
    private const NON_REVENUE_EVENT_TYPES = [
        'CUSTOMER_WALLET_FUNDING',
        'CUSTOMER_WALLET_RECHARGE_APPROVAL',
        'WALLET_RECHARGE_APPROVED',
        'CUSTOMER_CARD_PURCHASE',
        'VOUCHER_STOCK_FUNDING',
        'VOUCHER_SALE',
        'AGENT_VOUCHER_SALE',
    ];

    /**
     * Execute a full independent reconciliation across journals, wallets, card purchases,
     * verified consumption, commissions, settlements, legacy unassigned payments, and
     * expired unused card liabilities.
     *
     * @return array<string, mixed>
     */
    public function runFullReconciliation(): array
    {
        // MariaDB/InnoDB's consistent read snapshot spans the financial source
        // and projection queries, not separate autocommit instants.
        return DB::transaction(fn (): array => $this->reconcileSnapshot());
    }

    /** @return array<string, mixed> */
    private function reconcileSnapshot(): array
    {
        $checkedAt = Carbon::now('UTC')->toIso8601String();
        $discrepancies = [];
        $legacyUnassignedPayments = [];

        $journalSummary = $this->reconcileJournals($discrepancies);
        $currencySummary = $this->reconcileCurrencyScope($discrepancies);
        $walletSummary = $this->reconcileWallets($discrepancies);
        $purchaseSummary = $this->reconcileCardPurchases($discrepancies);
        $consumptionSummary = $this->reconcileConsumptionAndCommissions($discrepancies);
        $settlementSummary = $this->reconcileSettlements($discrepancies, $legacyUnassignedPayments);
        $expiredSummary = $this->summarizeExpiredUnusedLiabilities();

        return [
            'status' => $discrepancies === [] ? 'RECONCILED' : 'DISCREPANCIES_FOUND',
            'checked_at_utc' => $checkedAt,
            'currency_scope' => self::EXCLUSIVE_CURRENCY,
            'discrepancy_count' => count($discrepancies),
            'legacy_unassigned_payment_count' => count($legacyUnassignedPayments),
            'summary' => [
                'journals' => $journalSummary,
                'currency' => $currencySummary,
                'wallets' => $walletSummary,
                'card_purchases' => $purchaseSummary,
                'consumption_and_commissions' => $consumptionSummary,
                'settlements' => $settlementSummary,
                'expired_unused_cards' => $expiredSummary,
            ],
            'discrepancies' => $discrepancies,
            'legacy_unassigned_payments' => $legacyUnassignedPayments,
        ];
    }

    /**
     * Independently verify every posted journal entry balances, global trial balance is zero-sum,
     * and non-revenue funding/sale events never credit REVENUE accounts.
     *
     * @param  list<array<string, mixed>>  $discrepancies
     * @return array<string, mixed>
     */
    private function reconcileJournals(array &$discrepancies): array
    {
        $entries = DB::table('journal_entries')->orderBy('id')->get();
        $linesByEntry = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->select([
                'jl.id',
                'jl.journal_entry_id',
                'jl.ledger_account_id',
                'jl.debit_amount',
                'jl.credit_amount',
                'la.code as account_code',
                'la.account_type',
                'la.currency_code as account_currency',
            ])
            ->orderBy('jl.id')
            ->get()
            ->groupBy('journal_entry_id');

        $globalDebit = '0.0000';
        $globalCredit = '0.0000';
        $unbalancedCount = 0;

        foreach ($entries as $entry) {
            $entryId = (int) $entry->id;
            $lines = $linesByEntry->get($entryId, collect());

            $entryDebit = '0.0000';
            $entryCredit = '0.0000';

            foreach ($lines as $line) {
                $debit = $this->normalizeDecimal((string) $line->debit_amount);
                $credit = $this->normalizeDecimal((string) $line->credit_amount);
                $entryDebit = bcadd($entryDebit, $debit, 4);
                $entryCredit = bcadd($entryCredit, $credit, 4);

                if (
                    in_array((string) $entry->event_type, self::NON_REVENUE_EVENT_TYPES, true)
                    && (string) $line->account_type === 'REVENUE'
                    && bccomp($credit, '0.0000', 4) > 0
                ) {
                    $discrepancies[] = $this->discrepancy(
                        code: 'UNAUTHORIZED_REVENUE_RECOGNITION',
                        severity: 'CRITICAL',
                        entityType: 'journal_entry',
                        entityId: $entryId,
                        expected: '0.0000',
                        actual: $credit,
                        message: "Non-revenue event '{$entry->event_type}' credited revenue account {$line->account_code} by {$credit} YER.",
                        recommendedAction: 'Post an authorized compensating journal reversal via JournalCorrectionService; do not mutate historical lines.',
                    );
                }
            }

            $globalDebit = bcadd($globalDebit, $entryDebit, 4);
            $globalCredit = bcadd($globalCredit, $entryCredit, 4);

            if ($lines->count() < 2 || bccomp($entryDebit, $entryCredit, 4) !== 0 || bccomp($entryDebit, '0.0000', 4) <= 0) {
                $unbalancedCount++;
                $discrepancies[] = $this->discrepancy(
                    code: 'UNBALANCED_JOURNAL_ENTRY',
                    severity: 'CRITICAL',
                    entityType: 'journal_entry',
                    entityId: $entryId,
                    expected: $entryDebit,
                    actual: $entryCredit,
                    message: "Journal entry #{$entryId} ({$entry->event_type}) is unbalanced (debit={$entryDebit}, credit={$entryCredit}, lines={$lines->count()}).",
                    recommendedAction: 'Investigate ledger corruption and post an authorized compensating adjustment via JournalCorrectionService.',
                );
            }
        }

        if (bccomp($globalDebit, $globalCredit, 4) !== 0) {
            $discrepancies[] = $this->discrepancy(
                code: 'GLOBAL_TRIAL_BALANCE_IMBALANCE',
                severity: 'CRITICAL',
                entityType: 'ledger',
                entityId: 0,
                expected: $globalDebit,
                actual: $globalCredit,
                message: "Global trial balance out of balance: total_debit={$globalDebit}, total_credit={$globalCredit}.",
                recommendedAction: 'Halt settlement payouts and reconcile all unbalanced entries via authorized compensating entries.',
            );
        }

        // Orphaned journal lines pointing to missing entries
        $orphanLineIds = DB::table('journal_lines as jl')
            ->leftJoin('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->whereNull('je.id')
            ->pluck('jl.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        foreach ($orphanLineIds as $lineId) {
            $discrepancies[] = $this->discrepancy(
                code: 'ORPHANED_JOURNAL_LINE',
                severity: 'CRITICAL',
                entityType: 'journal_line',
                entityId: $lineId,
                expected: 'existing journal_entry',
                actual: 'missing',
                message: "Journal line #{$lineId} references a non-existent journal_entries row.",
                recommendedAction: 'Audit database referential integrity and issue an authorized compensating entry.',
            );
        }

        return [
            'entries_count' => $entries->count(),
            'unbalanced_entries_count' => $unbalancedCount,
            'total_debit' => $globalDebit,
            'total_credit' => $globalCredit,
            'trial_balance_balanced' => bccomp($globalDebit, $globalCredit, 4) === 0,
        ];
    }

    /**
     * Verify exclusive YER currency compliance across financial ledger and wallet tables.
     *
     * @param  list<array<string, mixed>>  $discrepancies
     * @return array<string, mixed>
     */
    private function reconcileCurrencyScope(array &$discrepancies): array
    {
        $nonYerEntries = DB::table('journal_entries')
            ->where('currency_code', '!=', self::EXCLUSIVE_CURRENCY)
            ->get(['id', 'currency_code']);

        foreach ($nonYerEntries as $row) {
            $discrepancies[] = $this->discrepancy(
                code: 'NON_YER_ACCOUNTING_ENTRY',
                severity: 'HIGH',
                entityType: 'journal_entry',
                entityId: (int) $row->id,
                expected: self::EXCLUSIVE_CURRENCY,
                actual: (string) $row->currency_code,
                message: "Journal entry #{$row->id} uses non-YER currency '{$row->currency_code}'.",
                recommendedAction: 'Review non-YER posting against approved YER-only accounting scope.',
            );
        }

        $nonYerWallets = DB::table('customer_wallets')
            ->where('currency_code', '!=', self::EXCLUSIVE_CURRENCY)
            ->get(['id', 'currency_code']);

        foreach ($nonYerWallets as $row) {
            $discrepancies[] = $this->discrepancy(
                code: 'NON_YER_WALLET',
                severity: 'HIGH',
                entityType: 'customer_wallet',
                entityId: (int) $row->id,
                expected: self::EXCLUSIVE_CURRENCY,
                actual: (string) $row->currency_code,
                message: "Customer wallet #{$row->id} uses non-YER currency '{$row->currency_code}'.",
                recommendedAction: 'Review non-YER wallet against approved YER-only policy.',
            );
        }

        return [
            'non_yer_journal_entries' => $nonYerEntries->count(),
            'non_yer_wallets' => $nonYerWallets->count(),
        ];
    }

    /**
     * Independently replay immutable customer_wallet_transactions to verify every wallet balance
     * and verify every wallet transaction links to a valid, matching journal entry.
     *
     * @param  list<array<string, mixed>>  $discrepancies
     * @return array<string, mixed>
     */
    private function reconcileWallets(array &$discrepancies): array
    {
        $wallets = DB::table('customer_wallets')->orderBy('id')->get();
        $transactions = DB::table('customer_wallet_transactions')->orderBy('id')->get();
        $txByWallet = $transactions->groupBy('wallet_id');

        $journalIds = DB::table('journal_entries')->pluck('id')->map(static fn ($id): int => (int) $id)->flip()->all();
        $journalTotals = DB::table('journal_lines')
            ->selectRaw('journal_entry_id, COALESCE(SUM(debit_amount), 0) AS total_debit')
            ->groupBy('journal_entry_id')
            ->pluck('total_debit', 'journal_entry_id')
            ->all();

        $totalStoredBalance = '0.0000';
        $totalDerivedBalance = '0.0000';

        foreach ($wallets as $wallet) {
            $walletId = (int) $wallet->id;
            $storedBalance = $this->normalizeDecimal((string) $wallet->balance);
            $totalStoredBalance = bcadd($totalStoredBalance, $storedBalance, 4);

            if (bccomp($storedBalance, '0.0000', 4) < 0) {
                $discrepancies[] = $this->discrepancy(
                    code: 'NEGATIVE_WALLET_BALANCE',
                    severity: 'CRITICAL',
                    entityType: 'customer_wallet',
                    entityId: $walletId,
                    expected: '>= 0.0000',
                    actual: $storedBalance,
                    message: "Customer wallet #{$walletId} has a negative balance ({$storedBalance} YER).",
                    recommendedAction: 'Freeze wallet and investigate concurrent debit or ledger corruption.',
                );
            }

            $derivedBalance = '0.0000';
            foreach ($txByWallet->get($walletId, collect()) as $tx) {
                $amount = $this->normalizeDecimal((string) $tx->amount);
                $direction = strtoupper((string) $tx->direction);
                $before = $derivedBalance;
                if ($direction === 'CREDIT') {
                    $derivedBalance = bcadd($derivedBalance, $amount, 4);
                } elseif ($direction === 'DEBIT') {
                    $derivedBalance = bcsub($derivedBalance, $amount, 4);
                }
                if ((int) $tx->user_id !== (int) $wallet->user_id || $tx->currency_code !== $wallet->currency_code
                    || ! in_array($direction, ['CREDIT', 'DEBIT'], true)
                    || bccomp($amount, '0', 4) <= 0 || bccomp($derivedBalance, '0', 4) < 0
                    || bccomp((string) $tx->balance_before, $before, 4) !== 0
                    || bccomp((string) $tx->balance_after, $derivedBalance, 4) !== 0) {
                    $discrepancies[] = $this->discrepancy('WALLET_TRANSACTION_CHAIN_MISMATCH', 'CRITICAL', 'customer_wallet_transaction', (int) $tx->id,
                        "before={$before}, after={$derivedBalance}, matching wallet owner/currency", "before={$tx->balance_before}, after={$tx->balance_after}",
                        "Wallet transaction #{$tx->id} does not reconcile with its preceding balance and owner.", 'Review immutable transactions; use authorized compensating corrections only.');
                }
            }

            $totalDerivedBalance = bcadd($totalDerivedBalance, $derivedBalance, 4);

            if (bccomp($storedBalance, $derivedBalance, 4) !== 0) {
                $discrepancies[] = $this->discrepancy(
                    code: 'WALLET_BALANCE_MISMATCH',
                    severity: 'CRITICAL',
                    entityType: 'customer_wallet',
                    entityId: $walletId,
                    expected: $derivedBalance,
                    actual: $storedBalance,
                    message: "Wallet #{$walletId} stored balance ({$storedBalance}) differs from immutable transaction replay ({$derivedBalance}).",
                    recommendedAction: 'Audit wallet transactions and post an authorized compensating wallet/journal adjustment; never overwrite historical rows.',
                );
            }
        }

        $walletLiabilityLines = DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('a.code', 'like', 'LIABILITY:CUSTOMER_WALLET_LIABILITY:%')
            ->selectRaw('l.journal_entry_id, a.currency_code, a.code, SUM(l.debit_amount) as debit, SUM(l.credit_amount) as credit')
            ->groupBy('l.journal_entry_id', 'a.currency_code', 'a.code')->get()->keyBy(fn (object $line): string => $line->journal_entry_id.':'.$line->code);

        // Check every wallet transaction for missing/orphaned journal reference or amount mismatch
        foreach ($transactions as $tx) {
            $txId = (int) $tx->id;
            $journalId = $tx->journal_entry_id !== null ? (int) $tx->journal_entry_id : null;
            if ($journalId === null || ! isset($journalIds[$journalId])) {
                $discrepancies[] = $this->discrepancy(
                    code: 'ORPHANED_WALLET_TRANSACTION',
                    severity: 'CRITICAL',
                    entityType: 'customer_wallet_transaction',
                    entityId: $txId,
                    expected: 'valid journal_entry_id',
                    actual: (string) ($journalId ?? 'NULL'),
                    message: "Wallet transaction #{$txId} ({$tx->transaction_type}) lacks a valid posted journal entry.",
                    recommendedAction: 'Trace source funding/purchase record and post an authorized compensating journal entry.',
                );

                continue;
            }

            $txAmount = $this->normalizeDecimal((string) $tx->amount);
            $walletLine = $walletLiabilityLines->get($journalId.':LIABILITY:CUSTOMER_WALLET_LIABILITY:'.$tx->currency_code);
            $wantDebit = $tx->direction === 'DEBIT' ? $txAmount : '0.0000';
            $wantCredit = $tx->direction === 'CREDIT' ? $txAmount : '0.0000';
            if (! $walletLine || $walletLine->currency_code !== $tx->currency_code || bccomp((string) $walletLine->debit, $wantDebit, 4) !== 0
                || bccomp((string) $walletLine->credit, $wantCredit, 4) !== 0) {
                $discrepancies[] = $this->discrepancy('WALLET_LIABILITY_POSTING_MISMATCH', 'CRITICAL', 'customer_wallet_transaction', $txId,
                    "debit={$wantDebit}, credit={$wantCredit}", 'wallet liability account or amount differs',
                    "Wallet transaction #{$txId} has no matching debit/credit on its liability account.", 'Review financial source and journal accounts before compensating adjustment.');
            }
            $jeDebit = $this->normalizeDecimal((string) ($journalTotals[$journalId] ?? '0.0000'));
            if (bccomp($txAmount, $jeDebit, 4) !== 0) {
                $discrepancies[] = $this->discrepancy(
                    code: 'WALLET_JOURNAL_AMOUNT_MISMATCH',
                    severity: 'HIGH',
                    entityType: 'customer_wallet_transaction',
                    entityId: $txId,
                    expected: $txAmount,
                    actual: $jeDebit,
                    message: "Wallet transaction #{$txId} amount ({$txAmount}) differs from linked journal entry #{$journalId} total ({$jeDebit}).",
                    recommendedAction: 'Investigate posting mismatch and apply an authorized compensating adjustment.',
                );
            }
        }

        $this->reconcileFundingRegistry($transactions->keyBy('id'), $discrepancies);

        return [
            'wallets_count' => $wallets->count(),
            'transactions_count' => $transactions->count(),
            'total_stored_balance' => $totalStoredBalance,
            'total_derived_balance' => $totalDerivedBalance,
            'wallets_reconciled' => bccomp($totalStoredBalance, $totalDerivedBalance, 4) === 0,
        ];
    }

    /**
     * @param Collection<int, object> $transactions
     * @param list<array<string, mixed>> $discrepancies
     */
    private function reconcileFundingRegistry(Collection $transactions, array &$discrepancies): void
    {
        $registry = DB::table('wallet_funding_evidence_registry')->get([
            'id', 'status', 'source_type', 'recharge_request_id', 'customer_user_id', 'wallet_id', 'amount', 'currency_code',
            'wallet_transaction_id', 'journal_entry_id', 'reversal_wallet_transaction_id', 'reversal_journal_entry_id',
        ])->keyBy('id');
        $registeredTx = $registry->filter(fn (object $record): bool => $record->wallet_transaction_id !== null)->keyBy('wallet_transaction_id');
        $requests = DB::table('customer_wallet_recharge_requests')->where('status', 'APPROVED')
            ->get(['id', 'user_id', 'wallet_id', 'approved_amount', 'currency_code', 'wallet_transaction_id', 'journal_entry_id', 'funding_registry_id'])->keyBy('id');
        foreach ($transactions as $tx) {
            if (in_array($tx->transaction_type, ['ADMIN_FUNDING', 'RECHARGE_APPROVAL'], true) && ! $registeredTx->has((int) $tx->id)) {
                $discrepancies[] = $this->discrepancy('WALLET_FUNDING_EVIDENCE_UNMATCHED', 'HIGH', 'customer_wallet_transaction', (int) $tx->id,
                    'registered original funding evidence', 'missing registry link', "Funding transaction #{$tx->id} requires evidence review.", 'Reconcile original evidence; never synthesize a verified receipt.');
            }
        }
        foreach ($registry as $record) {
            if (! in_array($record->status, ['CONSUMED', 'REVERSED'], true)) {
                continue;
            }
            $tx = $transactions->get((int) $record->wallet_transaction_id);
            $request = $requests->get((int) $record->recharge_request_id);
            $reversal = $transactions->get((int) $record->reversal_wallet_transaction_id);
            if (! $tx || $tx->direction !== 'CREDIT' || ! in_array($tx->transaction_type, ['ADMIN_FUNDING', 'RECHARGE_APPROVAL'], true)
                || (int) $tx->journal_entry_id !== (int) $record->journal_entry_id || (int) $tx->wallet_id !== (int) $record->wallet_id
                || (int) $tx->user_id !== (int) $record->customer_user_id || $tx->currency_code !== $record->currency_code
                || bccomp((string) $record->amount, (string) $tx->amount, 4) !== 0
                || ($record->source_type === 'RECHARGE_REQUEST' && (! $request || (int) $request->funding_registry_id !== (int) $record->id
                    || (int) $request->wallet_transaction_id !== (int) $record->wallet_transaction_id
                    || (int) $request->journal_entry_id !== (int) $record->journal_entry_id
                    || (int) $request->wallet_id !== (int) $record->wallet_id || (int) $request->user_id !== (int) $record->customer_user_id
                    || $request->approved_amount === null || bccomp((string) $request->approved_amount, (string) $record->amount, 4) !== 0
                    || $request->currency_code !== $record->currency_code))
                || ($record->status === 'REVERSED' && (! $reversal || $reversal->transaction_type !== 'REVERSAL' || $reversal->direction !== 'DEBIT'
                    || (int) $reversal->journal_entry_id !== (int) $record->reversal_journal_entry_id
                    || (int) $reversal->wallet_id !== (int) $record->wallet_id || (int) $reversal->user_id !== (int) $record->customer_user_id
                    || $reversal->currency_code !== $record->currency_code || bccomp((string) $reversal->amount, (string) $record->amount, 4) !== 0))) {
                $discrepancies[] = $this->discrepancy('WALLET_FUNDING_EVIDENCE_MISMATCH', 'CRITICAL', 'wallet_funding_evidence_registry', (int) $record->id,
                    'matching approved funding, wallet transaction and reversal links', 'source mismatch', "Funding registry entry #{$record->id} cannot be reconciled.", 'Verify original evidence and immutable financial journal references with authorized staff.');
            }
        }
        foreach ($requests as $request) {
            if ($request->funding_registry_id === null || ! $registry->has((int) $request->funding_registry_id)) {
                $discrepancies[] = $this->discrepancy('RECHARGE_EVIDENCE_UNMATCHED', 'HIGH', 'customer_wallet_recharge_request', (int) $request->id,
                    'registered approved funding evidence', 'missing registry link', "Approved recharge request #{$request->id} requires evidence review.", 'Reconcile historical evidence without creating another wallet credit.');
            }
        }
    }

    /**
     * Reconcile card purchase orders, allocated customer_card_purchases, and deferred liability journals.
     *
     * @param  list<array<string, mixed>>  $discrepancies
     * @return array<string, mixed>
     */
    private function reconcileCardPurchases(array &$discrepancies): array
    {
        $orders = DB::table('customer_purchase_orders')->orderBy('id')->get();
        $purchases = DB::table('customer_card_purchases')->orderBy('id')->get();
        $purchasesByOrder = $purchases->groupBy('purchase_order_id');
        $journalIds = DB::table('journal_entries')->pluck('id')->map(static fn ($id): int => (int) $id)->flip()->all();

        $totalOrdersValue = '0.0000';
        $totalAllocatedValue = '0.0000';

        // Detect duplicate voucher allocation across customer_card_purchases
        $voucherAllocCounts = [];
        foreach ($purchases as $p) {
            $vid = (int) $p->voucher_id;
            $voucherAllocCounts[$vid] = ($voucherAllocCounts[$vid] ?? 0) + 1;
            $totalAllocatedValue = bcadd($totalAllocatedValue, $this->normalizeDecimal((string) $p->price_amount), 4);
        }

        foreach ($voucherAllocCounts as $vid => $count) {
            if ($count > 1) {
                $discrepancies[] = $this->discrepancy(
                    code: 'DUPLICATE_CARD_ALLOCATION',
                    severity: 'CRITICAL',
                    entityType: 'voucher',
                    entityId: $vid,
                    expected: '1',
                    actual: (string) $count,
                    message: "Voucher #{$vid} is allocated {$count} times in customer_card_purchases.",
                    recommendedAction: 'Audit duplicate allocation and issue authorized compensating reversal.',
                );
            }
        }

        foreach ($orders as $order) {
            $orderId = (int) $order->id;
            $orderTotal = $this->normalizeDecimal((string) $order->total_price_amount);
            $totalOrdersValue = bcadd($totalOrdersValue, $orderTotal, 4);

            $items = $purchasesByOrder->get($orderId, collect());
            $itemsSum = '0.0000';
            foreach ($items as $item) {
                $itemsSum = bcadd($itemsSum, $this->normalizeDecimal((string) $item->price_amount), 4);
            }

            if ($items->count() !== (int) $order->quantity || bccomp($orderTotal, $itemsSum, 4) !== 0) {
                $discrepancies[] = $this->discrepancy(
                    code: 'PURCHASE_LIABILITY_MISMATCH',
                    severity: 'CRITICAL',
                    entityType: 'customer_purchase_order',
                    entityId: $orderId,
                    expected: "qty={$order->quantity}, total={$orderTotal}",
                    actual: "qty={$items->count()}, sum={$itemsSum}",
                    message: "Purchase order #{$orderId} does not reconcile with its allocated card items.",
                    recommendedAction: 'Inspect order items and post authorized compensating entries if required.',
                );
            }

            $jeId = $order->journal_entry_id !== null ? (int) $order->journal_entry_id : null;
            if ($jeId === null || ! isset($journalIds[$jeId])) {
                $discrepancies[] = $this->discrepancy(
                    code: 'MISSING_PURCHASE_JOURNAL',
                    severity: 'CRITICAL',
                    entityType: 'customer_purchase_order',
                    entityId: $orderId,
                    expected: 'valid journal_entry_id',
                    actual: (string) ($jeId ?? 'NULL'),
                    message: "Purchase order #{$orderId} lacks a valid posted liability transfer journal entry.",
                    recommendedAction: 'Post an authorized compensating liability transfer journal entry.',
                );
            }
        }

        return [
            'orders_count' => $orders->count(),
            'allocated_cards_count' => $purchases->count(),
            'total_orders_value' => $totalOrdersValue,
            'total_allocated_cards_value' => $totalAllocatedValue,
        ];
    }

    /**
     * Independently derive expected consumption gross, platform commission (percentage, fixed, compound),
     * and net partner entitlement directly from accepted_usage_records + tariff_versions + commission_rule_versions,
     * never using unrelated current pricing and never calling production billing calculators.
     *
     * @param  list<array<string, mixed>>  $discrepancies
     * @return array<string, mixed>
     */
    private function reconcileConsumptionAndCommissions(array &$discrepancies): array
    {
        $usageRows = DB::table('accepted_usage_records')->orderBy('id')->get()->keyBy('id');
        $entitlements = DB::table('partner_entitlements')->orderBy('id')->get();
        $tariffs = DB::table('tariff_versions')->get()->keyBy('id');
        $commRules = DB::table('commission_rule_versions')->get()->keyBy('id');
        $journals = DB::table('journal_entries')->get()->keyBy('id');
        $linesByJournal = DB::table('journal_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->select('l.journal_entry_id', 'l.debit_amount', 'l.credit_amount', 'a.code')->get()->groupBy('journal_entry_id');
        $vouchers = DB::table('vouchers as v')->join('package_versions as p', 'p.id', '=', 'v.package_version_id')
            ->select('v.id', 'v.batch_id', 'v.funding_type', 'p.package_id')->get()->keyBy('id');
        $rawRows = DB::table('raw_accounting_observations')->get(['id', 'router_id', 'roaming_session_id', 'input_octets_64', 'output_octets_64', 'session_time_seconds'])->keyBy('id');
        $sessions = DB::table('roaming_sessions')->get(['id', 'voucher_id', 'network_id', 'partner_id', 'router_id'])->keyBy('id');
        $networks = DB::table('networks')->get(['id', 'partner_id'])->keyBy('id');
        $batches = DB::table('voucher_batches')->get(['id', 'funding_type', 'promotional_budget_id'])->keyBy('id');
        $grossByVoucher = [];
        $expectedByVoucher = [];

        // Recalculate catalogue selection from source scope and timestamp,
        // rather than trusting the version pinned by a possibly corrupted entry.
        $tariffsByScope = $tariffs->groupBy(fn (object $r): string => $this->ruleScopeKey($r->network_id, $r->partner_id, $r->package_id));
        $commissionByScope = $commRules->filter(fn (object $r): bool => $r->scope_type === 'PLATFORM_FEE' && $r->agent_id === null
            && ($r->commission_basis === null || $r->commission_basis === 'CONFIRMED_USAGE'))
            ->groupBy(fn (object $r): string => $r->currency_code.':'.$this->ruleScopeKey($r->network_id, $r->partner_id, $r->package_id));

        $postedUsageIds = [];
        $totalStoredGross = '0.0000';
        $totalStoredCommission = '0.0000';
        $totalStoredNet = '0.0000';

        // Track independent cumulative watermarks per (voucher, partner, tariff) and (voucher, partner, tariff, commRule)
        $cumBytesByKey = [];
        $cumSecondsByKey = [];
        $billedGrossByKey = [];
        $billedCommByKey = [];
        $eligibleGrossByCommissionRule = [];

        foreach ($entitlements as $ent) {
            $entId = (int) $ent->id;
            $usageId = (int) $ent->accepted_usage_id;

            if (isset($postedUsageIds[$usageId])) {
                $discrepancies[] = $this->discrepancy(
                    code: 'DUPLICATE_ENTITLEMENT_POSTING',
                    severity: 'CRITICAL',
                    entityType: 'partner_entitlement',
                    entityId: $entId,
                    expected: '1 entitlement per accepted_usage_id',
                    actual: "duplicate for accepted_usage_id={$usageId}",
                    message: "Accepted usage #{$usageId} has multiple partner_entitlements postings.",
                    recommendedAction: 'Reverse duplicate entitlement via authorized compensating journal entry.',
                );
            }
            $postedUsageIds[$usageId] = true;

            $usage = $usageRows->get($usageId);
            if (! $usage) {
                $discrepancies[] = $this->discrepancy(
                    code: 'ORPHANED_ENTITLEMENT_USAGE',
                    severity: 'CRITICAL',
                    entityType: 'partner_entitlement',
                    entityId: $entId,
                    expected: "existing accepted_usage_record #{$usageId}",
                    actual: 'missing',
                    message: "Partner entitlement #{$entId} references missing accepted_usage_record #{$usageId}.",
                    recommendedAction: 'Audit usage ingestion history and reverse invalid entitlement via compensating entry.',
                );

                continue;
            }

            $jeId = $ent->journal_entry_id !== null ? (int) $ent->journal_entry_id : null;
            $zeroRated = $jeId === null
                && bccomp((string) $ent->gross_amount, '0', 4) === 0
                && bccomp((string) $ent->platform_commission_amount, '0', 4) === 0
                && $ent->net_partner_amount !== null
                && bccomp((string) $ent->net_partner_amount, '0', 4) === 0;
            if (! $zeroRated && ($jeId === null || ! $journals->has($jeId))) {
                $discrepancies[] = $this->discrepancy(
                    code: 'MISSING_ENTITLEMENT_JOURNAL',
                    severity: 'CRITICAL',
                    entityType: 'partner_entitlement',
                    entityId: $entId,
                    expected: "existing journal_entry #{$jeId}",
                    actual: 'missing',
                    message: "Partner entitlement #{$entId} references missing journal_entry #{$jeId}.",
                    recommendedAction: 'Audit ledger integrity and post authorized compensating entry.',
                );
            }

            $voucher = $vouchers->get((int) $usage->voucher_id);
            $session = $sessions->get((int) $usage->roaming_session_id);
            $raw = $rawRows->get((int) $usage->raw_observation_id);
            $network = $networks->get((int) $usage->network_id);
            if (! $voucher || ! $session || ! $raw || ! $network
                || (int) $network->partner_id !== (int) $usage->partner_id
                || (int) $session->voucher_id !== (int) $usage->voucher_id
                || (int) $session->partner_id !== (int) $usage->partner_id
                || (int) $session->network_id !== (int) $usage->network_id
                || (int) $session->router_id !== (int) $usage->router_id
                || (int) $raw->roaming_session_id !== (int) $usage->roaming_session_id
                || (int) $raw->router_id !== (int) $usage->router_id
                || bccomp((string) $usage->delta_bytes, bcadd((string) $raw->input_octets_64, (string) $raw->output_octets_64, 0), 0) > 0
                || (int) $usage->delta_seconds > (int) $raw->session_time_seconds
                || (int) $ent->voucher_id !== (int) $usage->voucher_id
                || (int) $ent->partner_id !== (int) $usage->partner_id
                || (int) $ent->network_id !== (int) $usage->network_id
                || (int) $ent->billable_bytes !== (int) $usage->delta_bytes
                || (int) $ent->billable_seconds !== (int) $usage->delta_seconds) {
                $discrepancies[] = $this->discrepancy(
                    code: 'ENTITLEMENT_SOURCE_ATTRIBUTION_MISMATCH',
                    severity: 'CRITICAL',
                    entityType: 'partner_entitlement',
                    entityId: $entId,
                    expected: 'matching raw observation, session, accepted usage and network owner',
                    actual: 'attribution or counter mismatch',
                    message: "Entitlement #{$entId} does not trace to the same usage source.",
                    recommendedAction: 'Place a financial review hold; verify the source records without editing history.',
                );
            }
            if ((string) $ent->status === 'REVERSED') {
                continue;
            }

            $storedGross = $this->normalizeDecimal((string) $ent->gross_amount);
            $storedComm = $this->normalizeDecimal((string) $ent->platform_commission_amount);
            $storedNet = $this->normalizeDecimal((string) $ent->net_partner_amount);

            $totalStoredGross = bcadd($totalStoredGross, $storedGross, 4);
            $totalStoredCommission = bcadd($totalStoredCommission, $storedComm, 4);
            $totalStoredNet = bcadd($totalStoredNet, $storedNet, 4);

            // Check internal arithmetic invariant: gross == commission + net
            if (bccomp($storedGross, bcadd($storedComm, $storedNet, 4), 4) !== 0) {
                $discrepancies[] = $this->discrepancy(
                    code: 'ENTITLEMENT_SPLIT_IMBALANCE',
                    severity: 'CRITICAL',
                    entityType: 'partner_entitlement',
                    entityId: $entId,
                    expected: $storedGross,
                    actual: bcadd($storedComm, $storedNet, 4),
                    message: "Entitlement #{$entId} gross ({$storedGross}) != commission ({$storedComm}) + net ({$storedNet}).",
                    recommendedAction: 'Post authorized compensating adjustment via JournalCorrectionService.',
                );
            }

            // Independently recompute expected gross & commission using the entitlement's pinned tariff & commission rule
            $tariff = $tariffs->get((int) $ent->tariff_version_id);
            if (! $tariff) {
                $discrepancies[] = $this->discrepancy(
                    code: 'MISSING_TARIFF_SNAPSHOT',
                    severity: 'CRITICAL',
                    entityType: 'partner_entitlement',
                    entityId: $entId,
                    expected: "tariff_version #{$ent->tariff_version_id}",
                    actual: 'missing',
                    message: "Entitlement #{$entId} references missing tariff_version #{$ent->tariff_version_id}.",
                    recommendedAction: 'Verify tariff catalog integrity.',
                );

                continue;
            }

            if ($voucher) {
                $scopes = $this->ruleScopeKeys((int) $usage->network_id, (int) $usage->partner_id, (int) $voucher->package_id);
                $at = Carbon::parse((string) $usage->observed_at_utc, 'UTC');
                $effectiveTariff = $this->findEffectiveRule($tariffsByScope, $scopes, $at, true);
                $effectiveCommission = $this->findEffectiveRule($commissionByScope, array_map(fn (string $scope): string => $tariff->currency_code.':'.$scope, $scopes), $at, false);
                if ($effectiveTariff['ambiguous'] || $effectiveTariff['id'] !== (int) $ent->tariff_version_id
                    || (string) $tariff->currency_code !== (string) $ent->currency_code) {
                    $discrepancies[] = $this->discrepancy('ENTITLEMENT_TARIFF_SELECTION_MISMATCH', 'CRITICAL', 'partner_entitlement', $entId,
                        $effectiveTariff['ambiguous'] ? 'unambiguous approved rule' : (string) ($effectiveTariff['id'] ?? 'NONE'),
                        (string) $ent->tariff_version_id, "Entitlement #{$entId} is not pinned to the effective approved tariff.", 'Verify dated tariff catalogue and authorize a separate correction if necessary.');
                }
                $pinnedCommissionId = $ent->commission_rule_version_id !== null ? (int) $ent->commission_rule_version_id : null;
                if ($effectiveCommission['ambiguous'] || $effectiveCommission['id'] !== $pinnedCommissionId) {
                    $discrepancies[] = $this->discrepancy('ENTITLEMENT_COMMISSION_SELECTION_MISMATCH', 'CRITICAL', 'partner_entitlement', $entId,
                        $effectiveCommission['ambiguous'] ? 'unambiguous usage rule' : (string) ($effectiveCommission['id'] ?? 'NONE'),
                        (string) ($pinnedCommissionId ?? 'NONE'), "Entitlement #{$entId} is not pinned to the effective usage commission.", 'Verify the effective rule and compensate only through authorized workflow.');
                }
            }

            $groupKey = "{$ent->voucher_id}:{$ent->partner_id}:{$ent->tariff_version_id}";
            $basis = (string) ($tariff->pricing_basis ?? 'PER_GB');

            if ($basis === 'TIME_ONLY_APPROVED') {
                $cumSec = ($cumSecondsByKey[$groupKey] ?? 0) + (int) $usage->delta_seconds;
                $cumSecondsByKey[$groupKey] = $cumSec;
                $rawCumGross = bcdiv(bcmul((string) $cumSec, (string) $tariff->rate_per_hour, 12), self::SECONDS_PER_HOUR, 12);
            } else {
                $cumBytes = ($cumBytesByKey[$groupKey] ?? 0) + (int) $usage->delta_bytes;
                $cumBytesByKey[$groupKey] = $cumBytes;
                $rawCumGross = bcdiv(bcmul((string) $cumBytes, (string) $tariff->rate_per_gb, 12), self::BYTES_PER_GB, 12);
            }

            $exactCumGross = $this->independentRoundHalfUp($rawCumGross, 4);
            $priorGross = $billedGrossByKey[$groupKey] ?? '0.0000';
            $expectedGross = bcsub($exactCumGross, $priorGross, 4);
            if (bccomp($expectedGross, '0.0000', 4) < 0) {
                $expectedGross = '0.0000';
            }
            $billedGrossByKey[$groupKey] = bcadd($priorGross, $expectedGross, 4);

            $expectedComm = '0.0000';
            if ($ent->commission_rule_version_id !== null) {
                $rule = $commRules->get((int) $ent->commission_rule_version_id);
                if ($rule) {
                    $commKey = "{$groupKey}:{$rule->id}";
                    $priorComm = $billedCommByKey[$commKey] ?? '0.0000';
                    // Derive the eligible amount independently per rule version.
                    $ruleGross = bcadd($eligibleGrossByCommissionRule[$commKey] ?? '0.0000', $expectedGross, 4);
                    $eligibleGrossByCommissionRule[$commKey] = $ruleGross;
                    $pctRaw = bcdiv(bcmul($ruleGross, (string) $rule->rate_percent, 12), '100', 12);
                    $pctRounded = $this->independentRoundHalfUp($pctRaw, 4);
                    $cumTargetComm = bcadd($pctRounded, $this->normalizeDecimal((string) $rule->fixed_amount), 4);
                    $expectedComm = bcsub($cumTargetComm, $priorComm, 4);
                    if (bccomp($expectedComm, '0.0000', 4) < 0) {
                        $expectedComm = '0.0000';
                    }
                    if (bccomp($expectedComm, $expectedGross, 4) > 0) {
                        $expectedComm = $expectedGross;
                    }
                    $billedCommByKey[$commKey] = bcadd($priorComm, $expectedComm, 4);
                }
            }

            $expectedNet = bcsub($expectedGross, $expectedComm, 4);
            $vid = (int) $usage->voucher_id;
            $grossByVoucher[$vid] = bcadd($grossByVoucher[$vid] ?? '0.0000', $storedGross, 4);
            $expectedByVoucher[$vid] = bcadd($expectedByVoucher[$vid] ?? '0.0000', $expectedGross, 4);

            if ($jeId !== null && $journals->has($jeId)) {
                $journal = $journals->get($jeId);
                $currency = (string) $ent->currency_code;
                $batch = $voucher ? $batches->get((int) $voucher->batch_id) : null;
                $sourceAccount = $batch && in_array($batch->funding_type, ['PROMO_PLATFORM', 'PROMO_PARTNER'], true)
                    ? "EXPENSE:PROMO_BUDGET:{$batch->promotional_budget_id}:{$currency}"
                    : "LIABILITY:DEFERRED_VOUCHER_LIABILITY:{$currency}";
                $expectedLines = [
                    $sourceAccount => [$expectedGross, '0.0000'],
                    "LIABILITY:PARTNER_PAYABLE:{$usage->partner_id}:{$currency}" => ['0.0000', $expectedNet],
                    "REVENUE:PLATFORM_FEE:{$currency}" => ['0.0000', $expectedComm],
                ];
                if ($journal->event_type !== 'PARTNER_USAGE_ENTITLEMENT' || $journal->reference_type !== 'accepted_usage_record'
                    || (string) $journal->reference_id !== (string) $usageId
                    || $journal->currency_code !== $currency
                    || (int) $journal->accounting_period_id !== (int) $ent->accounting_period_id
                    || ! $this->linesMatch($linesByJournal->get($jeId, collect()), $expectedLines)) {
                    $discrepancies[] = $this->discrepancy('ENTITLEMENT_JOURNAL_SOURCE_MISMATCH', 'CRITICAL', 'partner_entitlement', $entId,
                        'correct source journal, liability/expense debit and exact partner/fee credits', 'account, reference or amount mismatch',
                        "Entitlement #{$entId} does not match its required ledger posting (even if balanced).", 'Hold settlement and review authorized compensating journal.');
                }
            }

            if (
                bccomp($expectedGross, $storedGross, 4) !== 0
                || bccomp($expectedComm, $storedComm, 4) !== 0
                || bccomp($expectedNet, $storedNet, 4) !== 0
            ) {
                $discrepancies[] = $this->discrepancy(
                    code: 'ENTITLEMENT_CALCULATION_DRIFT',
                    severity: 'CRITICAL',
                    entityType: 'partner_entitlement',
                    entityId: $entId,
                    expected: "gross={$expectedGross}, comm={$expectedComm}, net={$expectedNet}",
                    actual: "gross={$storedGross}, comm={$storedComm}, net={$storedNet}",
                    message: "Independent recomputation for entitlement #{$entId} (usage #{$usageId}) differs from stored amounts.",
                    recommendedAction: 'Audit tariff/commission snapshot and post an authorized compensating journal adjustment.',
                );
            }
        }

        $this->reconcileVoucherExposure($vouchers, $journals, $linesByJournal, $grossByVoucher, $expectedByVoucher, $discrepancies);

        // Detect unposted billable accepted_usage_records
        $unpostedCount = 0;
        foreach ($usageRows as $usage) {
            $uid = (int) $usage->id;
            if ((int) $usage->delta_bytes > 0 && ! isset($postedUsageIds[$uid])) {
                $unpostedCount++;
                $discrepancies[] = $this->discrepancy(
                    code: 'UNPOSTED_CONSUMPTION_RECORD',
                    severity: 'HIGH',
                    entityType: 'accepted_usage_record',
                    entityId: $uid,
                    expected: 'posted partner_entitlement',
                    actual: 'unposted',
                    message: "Accepted usage record #{$uid} ({$usage->delta_bytes} bytes) has not been posted to partner_entitlements.",
                    recommendedAction: 'Run BillingReconciliationService::reconcileUnpostedUsage() or investigate outbox blocker.',
                );
            }
        }

        return [
            'accepted_usage_count' => $usageRows->count(),
            'entitlements_count' => $entitlements->count(),
            'unposted_usage_count' => $unpostedCount,
            'total_gross' => $totalStoredGross,
            'total_platform_commission' => $totalStoredCommission,
            'total_net_partner_entitlement' => $totalStoredNet,
        ];
    }

    private function ruleScopeKey(int|string|null $networkId, int|string|null $partnerId, int|string|null $packageId): string
    {
        return (int) $networkId.':'.(int) $partnerId.':'.(int) $packageId;
    }

    /** @return list<string> */
    private function ruleScopeKeys(int $network, int $partner, int $package): array
    {
        return [
            $this->ruleScopeKey($network, $partner, $package),
            $this->ruleScopeKey($network, $partner, null),
            $this->ruleScopeKey(null, $partner, $package),
            $this->ruleScopeKey(null, $partner, null),
            $this->ruleScopeKey(null, null, $package),
            $this->ruleScopeKey(null, null, null),
        ];
    }

    /**
     * @param Collection<string, Collection<int, object>> $byScope
     * @param list<string> $scopes
     * @return array{id: ?int, ambiguous: bool}
     */
    private function findEffectiveRule(Collection $byScope, array $scopes, Carbon $at, bool $requireApproved): array
    {
        foreach ($scopes as $key) {
            $matching = $byScope->get($key, collect())->filter(function (object $rule) use ($at, $requireApproved): bool {
                return (! $requireApproved || $rule->approval_status === 'APPROVED')
                    && Carbon::parse((string) $rule->effective_from_utc, 'UTC')->lessThanOrEqualTo($at)
                    && ($rule->effective_to_utc === null || Carbon::parse((string) $rule->effective_to_utc, 'UTC')->greaterThan($at));
            });

            if ($matching->count() > 1) {
                return ['id' => null, 'ambiguous' => true];
            }
            if ($matching->isNotEmpty()) {
                return ['id' => (int) $matching->first()->id, 'ambiguous' => false];
            }
        }

        return ['id' => null, 'ambiguous' => false];
    }

    /**
     * Independently compare both debit and credit sides, not net alone: an
     * extra balancing debit/credit pair on the wrong account must be detected.
     *
     * @param iterable<object> $lines
     * @param array<string, array{string, string}> $expected
     */
    private function linesMatch(iterable $lines, array $expected): bool
    {
        $actual = [];
        foreach ($lines as $line) {
            $code = (string) $line->code;
            $old = $actual[$code] ?? ['0.0000', '0.0000'];
            $actual[$code] = [bcadd($old[0], (string) $line->debit_amount, 4), bcadd($old[1], (string) $line->credit_amount, 4)];
        }
        foreach (array_unique(array_merge(array_keys($expected), array_keys($actual))) as $code) {
            $want = $expected[$code] ?? ['0.0000', '0.0000'];
            $have = $actual[$code] ?? ['0.0000', '0.0000'];
            if (bccomp($want[0], $have[0], 4) !== 0 || bccomp($want[1], $have[1], 4) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Independently compare actual and recalculated gross against the immutable
     * commercial source. Legacy or conflicting source records are review cases,
     * never reconstructed as funding.
     *
     * @param \Illuminate\Support\Collection<int, object> $vouchers
     * @param \Illuminate\Support\Collection<int, object> $journals
     * @param \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, object>> $linesByJournal
     * @param array<int, string> $grossByVoucher
     * @param array<int, string> $expectedByVoucher
     * @param list<array<string, mixed>> $discrepancies
     */
    private function reconcileVoucherExposure(Collection $vouchers, Collection $journals, Collection $linesByJournal, array $grossByVoucher, array $expectedByVoucher, array &$discrepancies): void
    {
        $stock = DB::table('voucher_batch_funding_approvals')->get()->keyBy('batch_id');
        $purchases = DB::table('customer_card_purchases')->get()->keyBy('voucher_id');
        $orders = DB::table('customer_purchase_orders')->get()->keyBy('id');
        $sales = DB::table('sales_orders')->get()->keyBy('voucher_id');
        $reversals = $journals->filter(fn (object $entry): bool => $entry->reverses_journal_entry_id !== null)->keyBy('reverses_journal_entry_id');
        $adjustments = $journals->filter(fn (object $entry): bool => str_ends_with((string) $entry->event_type, '.ADJUSTMENT'))
            ->keyBy(fn (object $entry): string => $entry->event_type.':'.$entry->reference_type.':'.$entry->reference_id);
        foreach ($grossByVoucher as $vid => $gross) {
            $voucher = $vouchers->get($vid);
            if (! $voucher || $voucher->funding_type !== 'COMMERCIAL_PREPAID') {
                continue;
            }
            $approval = $stock->get((int) $voucher->batch_id);
            $purchase = $purchases->get($vid);
            $sale = $sales->get($vid);
            $count = (int) ($approval !== null) + (int) ($purchase !== null) + (int) ($sale !== null);
            $proof = $approval ?? $purchase ?? $sale;
            $order = $purchase ? $orders->get((int) $purchase->purchase_order_id) : null;
            if ($count !== 1 || ! $proof || ($purchase && (! $order || $purchase->status !== 'COMPLETED' || $order->status !== 'COMPLETED'
                || (int) $purchase->journal_entry_id !== (int) $order->journal_entry_id
                || bccomp((string) $purchase->price_amount, (string) $order->unit_price_amount, 4) !== 0))) {
                $discrepancies[] = $this->discrepancy('VOUCHER_FUNDING_SOURCE_UNVERIFIED', 'HIGH', 'voucher', $vid, 'one complete funding source', 'missing, conflicting or incomplete source', "Rated voucher #{$vid} requires funding reconciliation.", 'Review original funding evidence without inventing or changing balances.');

                continue;
            }
            $unit = (string) ($approval->per_voucher_amount ?? $purchase->price_amount ?? $sale->gross_amount);
            $total = (string) ($approval->total_amount ?? $order->total_price_amount ?? $sale->gross_amount);
            $currency = (string) $proof->currency_code;
            $journal = $journals->get((int) $proof->journal_entry_id);
            $event = $approval ? 'VOUCHER_STOCK_FUNDING' : ($purchase ? 'CUSTOMER_CARD_PURCHASE' : 'VOUCHER_SALE');
            $refType = $approval ? 'voucher_batch' : ($purchase ? 'customer_purchase_order' : 'voucher');
            $refId = (string) ($approval ? $voucher->batch_id : ($purchase ? $order->order_number : $vid));
            $credit = '0.0000';
            $debit = '0.0000';
            foreach ($linesByJournal->get((int) $proof->journal_entry_id, collect()) as $line) {
                if ($line->code === "LIABILITY:DEFERRED_VOUCHER_LIABILITY:{$currency}") {
                    $credit = bcadd($credit, (string) $line->credit_amount, 4);
                    $debit = bcadd($debit, (string) $line->debit_amount, 4);
                }
            }
            if (! $journal || $journal->event_type !== $event || $journal->reference_type !== $refType
                || (string) $journal->reference_id !== $refId || $journal->currency_code !== $currency
                || $journal->reverses_journal_entry_id !== null || $reversals->has((int) $journal->id)
                || $adjustments->has($event.'.ADJUSTMENT:'.$refType.':'.$refId)
                || bccomp($credit, $total, 4) !== 0 || bccomp($debit, '0', 4) !== 0
                || bccomp($unit, '0', 4) <= 0) {
                $discrepancies[] = $this->discrepancy('VOUCHER_FUNDING_JOURNAL_MISMATCH', 'CRITICAL', 'voucher', $vid,
                    'matching original deferred liability credit', 'missing, different or corrected journal',
                    "Funding source for voucher #{$vid} does not match immutable ledger evidence.", 'Hold further payouts and reconcile evidence with authorized staff.');
            }
            $calculated = $expectedByVoucher[$vid] ?? '0.0000';
            if (bccomp($gross, $unit, 4) > 0 || bccomp($calculated, $unit, 4) > 0) {
                $discrepancies[] = $this->discrepancy('VOUCHER_FUNDING_EXPOSURE_EXCEEDED', 'CRITICAL', 'voucher', $vid,
                    $unit, "posted={$gross}, recalculated={$calculated}", "Rated usage for voucher #{$vid} exceeds its source exposure.", 'Obtain verified additional funding or authorized reconciliation; never debit the customer again.');
            }
        }
    }

    /**
     * Reconcile monthly statements, settlement payments, explicit network allocations,
     * and preserve/report legacy unassigned payments for authorized review.
     *
     * @param  list<array<string, mixed>>  $discrepancies
     * @param  list<array<string, mixed>>  $legacyUnassignedPayments
     * @return array<string, mixed>
     */
    private function reconcileSettlements(array &$discrepancies, array &$legacyUnassignedPayments): array
    {
        $statements = DB::table('monthly_statements')->orderBy('id')->get();
        $payments = DB::table('settlement_payments')->orderBy('id')->get();
        $allocations = DB::table('settlement_payment_allocations')->orderBy('id')->get();
        $journalIds = DB::table('journal_entries')->pluck('id')->map(static fn ($id): int => (int) $id)->flip()->all();

        $paymentsByStatement = $payments->groupBy('monthly_statement_id');
        $allocsByPayment = $allocations->groupBy('settlement_payment_id');
        $statementById = $statements->keyBy('id');
        $networkOwners = DB::table('networks')->pluck('partner_id', 'id');
        $seenPayoutJournals = [];

        $totalNetPayable = '0.0000';
        $totalPaid = '0.0000';

        foreach ($statements as $st) {
            $stId = (int) $st->id;
            $netPayable = $this->normalizeDecimal((string) $st->net_payable_amount);
            $storedPaid = $this->normalizeDecimal((string) $st->paid_amount);
            $totalNetPayable = bcadd($totalNetPayable, $netPayable, 4);
            $totalPaid = bcadd($totalPaid, $storedPaid, 4);

            $derivedPaid = '0.0000';
            foreach ($paymentsByStatement->get($stId, collect()) as $pay) {
                $status = strtoupper((string) ($pay->payment_status ?? 'EXECUTED'));
                if (! in_array($status, ['EXECUTED', 'MATCHED'], true)) {
                    continue;
                }
                $derivedPaid = bcadd($derivedPaid, $this->normalizeDecimal((string) $pay->amount), 4);
            }

            if (bccomp($storedPaid, $derivedPaid, 4) !== 0) {
                $discrepancies[] = $this->discrepancy(
                    code: 'SETTLEMENT_PAID_AMOUNT_MISMATCH',
                    severity: 'CRITICAL',
                    entityType: 'monthly_statement',
                    entityId: $stId,
                    expected: $derivedPaid,
                    actual: $storedPaid,
                    message: "Monthly statement #{$stId} paid_amount ({$storedPaid}) differs from sum of settlement_payments ({$derivedPaid}).",
                    recommendedAction: 'Audit settlement payment records and reconcile via authorized compensating workflow.',
                );
            }

            if (bccomp($derivedPaid, $netPayable, 4) > 0) {
                $discrepancies[] = $this->discrepancy(
                    code: 'SETTLEMENT_OVERPAYMENT',
                    severity: 'CRITICAL',
                    entityType: 'monthly_statement',
                    entityId: $stId,
                    expected: "<= {$netPayable}",
                    actual: $derivedPaid,
                    message: "Monthly statement #{$stId} total payments ({$derivedPaid}) exceed net_payable_amount ({$netPayable}).",
                    recommendedAction: 'Initiate authorized partner overpayment recovery adjustment.',
                );
            }
        }

        foreach ($payments as $pay) {
            $payId = (int) $pay->id;
            $payStatus = strtoupper((string) ($pay->payment_status ?? 'EXECUTED'));
            $payAmount = $this->normalizeDecimal((string) $pay->amount);
            $jeId = $pay->journal_entry_id !== null ? (int) $pay->journal_entry_id : null;

            if (in_array($payStatus, ['EXECUTED', 'MATCHED', 'REVERSED'], true) && ($jeId === null || ! isset($journalIds[$jeId]))) {
                $discrepancies[] = $this->discrepancy(
                    code: 'ORPHANED_SETTLEMENT_PAYMENT',
                    severity: 'CRITICAL',
                    entityType: 'settlement_payment',
                    entityId: $payId,
                    expected: 'valid journal_entry_id',
                    actual: (string) ($jeId ?? 'NULL'),
                    message: "Settlement payment #{$payId} ({$payStatus}) lacks a valid posted journal entry.",
                    recommendedAction: 'Post an authorized compensating settlement payout journal entry.',
                );
            }

            if (in_array($payStatus, ['EXECUTED', 'MATCHED', 'REVERSED'], true)) {
                $statement = $statementById->get((int) $pay->monthly_statement_id);
                if (! $statement || (int) $statement->partner_id !== (int) $pay->partner_id || $statement->currency_code !== $pay->currency_code
                    || ($jeId !== null && isset($seenPayoutJournals[$jeId]))) {
                    $discrepancies[] = $this->discrepancy('SETTLEMENT_SOURCE_MISMATCH', 'CRITICAL', 'settlement_payment', $payId,
                        'unique journal and matching statement owner/currency', 'duplicate or mismatched source', "Settlement payment #{$payId} has an invalid source association.", 'Reconcile original payout and statement, without reallocating legacy values.');
                }
                if ($jeId !== null) {
                    $seenPayoutJournals[$jeId] = true;
                }
            }

            if ($payStatus === 'REVERSED') {
                $revJeId = $pay->reversal_journal_entry_id !== null ? (int) $pay->reversal_journal_entry_id : null;
                if ($revJeId === null || ! isset($journalIds[$revJeId])) {
                    $discrepancies[] = $this->discrepancy(
                        code: 'ORPHANED_SETTLEMENT_REVERSAL',
                        severity: 'CRITICAL',
                        entityType: 'settlement_payment',
                        entityId: $payId,
                        expected: 'valid reversal_journal_entry_id',
                        actual: (string) ($revJeId ?? 'NULL'),
                        message: "Reversed settlement payment #{$payId} lacks a valid posted reversal journal entry.",
                        recommendedAction: 'Post an authorized compensating settlement reversal journal entry.',
                    );
                }
            }

            if (! in_array($payStatus, ['EXECUTED', 'MATCHED'], true)) {
                continue;
            }

            $allocatedSum = '0.0000';
            foreach ($allocsByPayment->get($payId, collect()) as $alloc) {
                $allocatedSum = bcadd($allocatedSum, $this->normalizeDecimal((string) $alloc->amount), 4);
                if ((int) $networkOwners->get((int) $alloc->network_id) !== (int) $pay->partner_id
                    || bccomp((string) $alloc->amount, '0', 4) <= 0) {
                    $discrepancies[] = $this->discrepancy('SETTLEMENT_ALLOCATION_SCOPE_MISMATCH', 'CRITICAL', 'settlement_payment', $payId,
                        'positive allocation to a network owned by the statement partner', 'invalid owner or amount', "Settlement payment #{$payId} contains an invalid network allocation.", 'Review source allocation; never infer assignment.');
                }
            }
            if (bccomp($allocatedSum, $payAmount, 4) > 0) {
                $discrepancies[] = $this->discrepancy('SETTLEMENT_ALLOCATION_OVERPAYMENT', 'CRITICAL', 'settlement_payment', $payId,
                    $payAmount, $allocatedSum, "Settlement payment #{$payId} is overallocated across networks.", 'Hold further payout and reconcile explicit allocations.');
            }

            $unassigned = bcsub($payAmount, $allocatedSum, 4);
            if (bccomp($unassigned, '0.0000', 4) > 0) {
                $legacyItem = [
                    'settlement_payment_id' => $payId,
                    'monthly_statement_id' => (int) $pay->monthly_statement_id,
                    'partner_id' => (int) $pay->partner_id,
                    'payment_reference' => (string) $pay->payment_reference,
                    'payment_amount' => $payAmount,
                    'allocated_amount' => $allocatedSum,
                    'unassigned_legacy_amount' => $unassigned,
                    'preserved_without_mutation' => true,
                ];
                $legacyUnassignedPayments[] = $legacyItem;

                $discrepancies[] = $this->discrepancy(
                    code: 'LEGACY_UNASSIGNED_PAYMENT',
                    severity: 'WARNING',
                    entityType: 'settlement_payment',
                    entityId: $payId,
                    expected: $payAmount,
                    actual: $allocatedSum,
                    message: "Legacy settlement payment #{$payId} has {$unassigned} YER unassigned to explicit networks; preserved unmodified for review.",
                    recommendedAction: 'Review legacy payment and assign explicit network allocation through authorized governance review.',
                );
            }
        }

        return [
            'statements_count' => $statements->count(),
            'payments_count' => $payments->count(),
            'total_net_payable' => $totalNetPayable,
            'total_paid' => $totalPaid,
        ];
    }

    /**
     * Track expired cards with remaining unused value separately (never auto-recognized as consumption revenue).
     *
     * @return array<string, mixed>
     */
    private function summarizeExpiredUnusedLiabilities(): array
    {
        $nowUtc = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
        $expiredVouchers = DB::table('vouchers as v')
            ->join('package_versions as pv', 'pv.id', '=', 'v.package_version_id')
            ->leftJoin('voucher_quotas as vq', 'vq.voucher_id', '=', 'v.id')
            ->where(function ($q) use ($nowUtc): void {
                $q->where('v.status', 'EXPIRED')
                    ->orWhere(function ($q2) use ($nowUtc): void {
                        $q2->whereNotNull('v.expires_at_utc')->where('v.expires_at_utc', '<=', $nowUtc);
                    });
            })
            ->where('v.funding_type', 'COMMERCIAL_PREPAID')
            ->select([
                'v.id',
                'pv.list_price',
                'vq.total_bytes_granted',
                'vq.confirmed_bytes_consumed',
            ])
            ->get();

        $expiredWithUnusedCount = 0;
        foreach ($expiredVouchers as $v) {
            $granted = (int) ($v->total_bytes_granted ?? 0);
            $consumed = (int) ($v->confirmed_bytes_consumed ?? 0);
            if ($granted > $consumed) {
                $expiredWithUnusedCount++;
            }
        }

        return [
            'expired_commercial_cards_count' => $expiredVouchers->count(),
            'expired_with_unused_balance_count' => $expiredWithUnusedCount,
            'auto_recognized_as_consumption_revenue' => false,
        ];
    }

    /**
     * Independent BCMath HALF_UP rounding implementation (zero dependency on production MoneyCalculatorService).
     */
    private function independentRoundHalfUp(string $value, int $scale): string
    {
        $negative = str_starts_with($value, '-');
        $abs = $negative ? substr($value, 1) : $value;
        $factor = '0.'.str_repeat('0', $scale).'5';
        $adjusted = bcadd($abs, $factor, $scale + 4);
        $truncated = bcadd($adjusted, '0', $scale);

        return ($negative && bccomp($truncated, '0', $scale) !== 0) ? '-'.$truncated : $truncated;
    }

    private function normalizeDecimal(string $value): string
    {
        return bcadd($value, '0', 4);
    }

    /**
     * @return array<string, mixed>
     */
    private function discrepancy(
        string $code,
        string $severity,
        string $entityType,
        int $entityId,
        string $expected,
        string $actual,
        string $message,
        string $recommendedAction,
    ): array {
        return [
            'code' => $code,
            'severity' => $severity,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'expected' => $expected,
            'actual' => $actual,
            'message' => $message,
            'recommended_action' => $recommendedAction,
        ];
    }
}
