<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use Illuminate\Support\Facades\DB;

/**
 * Authoritative Financial Accounting & Network Owner Financial Dashboard Service.
 *
 * Strictly enforces:
 * - Card generation, printing, nominal value, unused balances, wallet funding, and card purchases
 *   are NEVER recognized as earned service revenue.
 * - Actual validated internet consumption (CONFIRMED partner_entitlements) is the sole basis for
 *   recognized consumption value, platform commissions, and network owner entitlements.
 * - Completed settlements are strictly excluded from outstanding financial obligations.
 * - Explicit financial separation per network, even when multiple networks belong to one owner.
 * - Ambiguous unallocated legacy payments are surfaced explicitly without auto-allocation.
 */
final class FinancialAccountingDashboardService
{
    /**
     * Authoritative Platform Administration Financial Accounting Dashboard.
     *
     * @return array<string, mixed>
     */
    public function getAdminAccountingDashboard(?string $periodCode = null, ?int $partnerId = null, string $currencyCode = 'YER'): array
    {
        $currency = strtoupper(trim($currencyCode));

        // 1. Customer Wallet Funding & Available Balances (Liability - NOT Revenue)
        $walletBalanceTotal = bcadd(
            (string) (DB::table('customer_wallets')->where('currency_code', $currency)->sum('balance')),
            '0',
            4
        );
        $walletFundingTotal = bcadd(
            (string) (DB::table('customer_wallet_transactions')
                ->where('currency_code', $currency)
                ->where('direction', 'CREDIT')
                ->whereIn('transaction_type', ['ADMIN_FUNDING', 'RECHARGE_APPROVAL'])
                ->sum('amount')),
            '0',
            4
        );

        // 2. Card Purchases & Unconsumed Prepaid Obligations (Deferred Liability - NOT Earned Service Revenue)
        $cardPurchasesTotal = bcadd(
            (string) (DB::table('customer_card_purchases')
                ->where('currency_code', $currency)
                ->where('status', 'COMPLETED')
                ->sum('price_amount')),
            '0',
            4
        );
        $cardPurchasesCount = DB::table('customer_card_purchases')
            ->where('currency_code', $currency)
            ->where('status', 'COMPLETED')
            ->count();

        $deferredAccountId = DB::table('ledger_accounts')
            ->where('code', "LIABILITY:DEFERRED_VOUCHER_LIABILITY:{$currency}")
            ->value('id');
        $unconsumedPrepaidObligation = '0.0000';
        if ($deferredAccountId !== null) {
            $row = DB::table('journal_lines')
                ->where('ledger_account_id', (int) $deferredAccountId)
                ->selectRaw('COALESCE(SUM(credit_amount), 0) - COALESCE(SUM(debit_amount), 0) AS bal')
                ->first();
            $unconsumedPrepaidObligation = bcadd((string) ($row->bal ?? '0'), '0', 4);
            if (bccomp($unconsumedPrepaidObligation, '0.0000', 4) < 0) {
                $unconsumedPrepaidObligation = '0.0000';
            }
        }

        // Nominal value of generated/unused cards (explicitly tracked as non-revenue)
        $generatedNominalRow = DB::table('vouchers AS v')
            ->join('package_versions AS pv', 'pv.id', '=', 'v.package_version_id')
            ->where('pv.currency_code', $currency)
            ->whereIn('v.status', ['GENERATED', 'SOLD', 'ACTIVE'])
            ->selectRaw('COUNT(*) AS cnt, COALESCE(SUM(pv.list_price), 0) AS nominal_total')
            ->first();

        // 3. Actual Validated Consumption, Recognized Revenue, Platform Commissions & Net Network Entitlements
        $entQuery = DB::table('partner_entitlements AS pe')
            ->join('accounting_periods AS ap', 'ap.id', '=', 'pe.accounting_period_id')
            ->join('networks AS n', 'n.id', '=', 'pe.network_id')
            ->join('partners AS p', 'p.id', '=', 'pe.partner_id')
            ->where('pe.currency_code', $currency)
            ->where('pe.status', 'CONFIRMED');

        if ($periodCode !== null && $periodCode !== '') {
            $entQuery->where('ap.period_code', $periodCode);
        }
        if ($partnerId !== null) {
            $entQuery->where('pe.partner_id', $partnerId);
        }

        $entRows = $entQuery->select([
            'pe.partner_id',
            'p.display_name_en AS partner_name_en',
            'p.display_name_ar AS partner_name_ar',
            'pe.network_id',
            'n.code AS network_code',
            'n.name AS network_name',
            'ap.period_code',
            'pe.billable_bytes',
            'pe.billable_seconds',
            'pe.gross_amount',
            'pe.platform_commission_amount',
            'pe.net_partner_amount',
        ])->get();

        $totalConsumedBytes = 0;
        $totalConsumedSeconds = 0;
        $recognizedConsumptionValue = '0.0000';
        $platformCommissionTotal = '0.0000';
        $networkEntitlementTotal = '0.0000';
        $byNetwork = [];

        foreach ($entRows as $r) {
            $bytes = (int) $r->billable_bytes;
            $seconds = (int) ($r->billable_seconds ?? 0);
            $gross = bcadd((string) $r->gross_amount, '0', 4);
            $commission = bcadd((string) ($r->platform_commission_amount ?? '0'), '0', 4);
            $net = bcadd((string) ($r->net_partner_amount ?? $r->gross_amount), '0', 4);

            $totalConsumedBytes += $bytes;
            $totalConsumedSeconds += $seconds;
            $recognizedConsumptionValue = bcadd($recognizedConsumptionValue, $gross, 4);
            $platformCommissionTotal = bcadd($platformCommissionTotal, $commission, 4);
            $networkEntitlementTotal = bcadd($networkEntitlementTotal, $net, 4);

            $nid = (int) $r->network_id;
            if (! isset($byNetwork[$nid])) {
                $byNetwork[$nid] = [
                    'network_id' => $nid,
                    'network_code' => (string) $r->network_code,
                    'network_name' => (string) $r->network_name,
                    'partner_id' => (int) $r->partner_id,
                    'partner_name_en' => (string) $r->partner_name_en,
                    'partner_name_ar' => (string) $r->partner_name_ar,
                    'consumed_bytes' => 0,
                    'consumed_seconds' => 0,
                    'recognized_consumption_value' => '0.0000',
                    'platform_commission_amount' => '0.0000',
                    'net_network_entitlement' => '0.0000',
                    'settled_amount' => '0.0000',
                    'outstanding_amount' => '0.0000',
                    'currency_code' => $currency,
                ];
            }

            $byNetwork[$nid]['consumed_bytes'] += $bytes;
            $byNetwork[$nid]['consumed_seconds'] += $seconds;
            $byNetwork[$nid]['recognized_consumption_value'] = bcadd($byNetwork[$nid]['recognized_consumption_value'], $gross, 4);
            $byNetwork[$nid]['platform_commission_amount'] = bcadd($byNetwork[$nid]['platform_commission_amount'], $commission, 4);
            $byNetwork[$nid]['net_network_entitlement'] = bcadd($byNetwork[$nid]['net_network_entitlement'], $net, 4);
        }

        // 4. Completed Settlements & Explicit Per-Network Allocation (Never Double-Counted)
        $paymentQuery = DB::table('settlement_payments AS sp')
            ->join('monthly_statements AS ms', 'ms.id', '=', 'sp.monthly_statement_id')
            ->join('accounting_periods AS ap', 'ap.id', '=', 'ms.accounting_period_id')
            ->where('sp.currency_code', $currency);

        if ($periodCode !== null && $periodCode !== '') {
            $paymentQuery->where('ap.period_code', $periodCode);
        }
        if ($partnerId !== null) {
            $paymentQuery->where('sp.partner_id', $partnerId);
        }

        $payments = $paymentQuery->select(['sp.id', 'sp.amount', 'sp.payment_status'])->get();
        $completedSettlementsTotal = '0.0000';
        $paymentIds = [];
        $adminStatusBreakdown = [
            'pending' => ['count' => 0, 'amount' => '0.0000'],
            'executed' => ['count' => 0, 'amount' => '0.0000'],
            'matched' => ['count' => 0, 'amount' => '0.0000'],
            'failed' => ['count' => 0, 'amount' => '0.0000'],
            'cancelled' => ['count' => 0, 'amount' => '0.0000'],
            'reversed' => ['count' => 0, 'amount' => '0.0000'],
        ];
        foreach ($payments as $p) {
            $pStatus = strtoupper((string) ($p->payment_status ?? 'EXECUTED'));
            $amt = bcadd((string) $p->amount, '0', 4);
            $bKey = strtolower($pStatus);
            if (isset($adminStatusBreakdown[$bKey])) {
                $adminStatusBreakdown[$bKey]['count']++;
                $adminStatusBreakdown[$bKey]['amount'] = bcadd($adminStatusBreakdown[$bKey]['amount'], $amt, 4);
            }
            if (in_array($pStatus, ['EXECUTED', 'MATCHED'], true)) {
                $completedSettlementsTotal = bcadd($completedSettlementsTotal, $amt, 4);
                $paymentIds[] = (int) $p->id;
            }
        }

        $allocatedTotal = '0.0000';
        if ($paymentIds !== []) {
            $allocRows = DB::table('settlement_payment_allocations')
                ->whereIn('settlement_payment_id', $paymentIds)
                ->selectRaw('network_id, COALESCE(SUM(amount), 0) AS paid')
                ->groupBy('network_id')
                ->get();

            foreach ($allocRows as $alloc) {
                $nid = (int) $alloc->network_id;
                $paid = bcadd((string) $alloc->paid, '0', 4);
                $allocatedTotal = bcadd($allocatedTotal, $paid, 4);
                if (isset($byNetwork[$nid])) {
                    $byNetwork[$nid]['settled_amount'] = bcadd($byNetwork[$nid]['settled_amount'], $paid, 4);
                }
            }
        }

        $unallocatedLegacyPaid = bcsub($completedSettlementsTotal, $allocatedTotal, 4);
        if (bccomp($unallocatedLegacyPaid, '0.0000', 4) < 0) {
            $unallocatedLegacyPaid = '0.0000';
        }

        foreach ($byNetwork as &$netRow) {
            $rem = bcsub($netRow['net_network_entitlement'], $netRow['settled_amount'], 4);
            $netRow['outstanding_amount'] = bccomp($rem, '0.0000', 4) < 0 ? '0.0000' : $rem;
        }
        unset($netRow);

        $outstandingObligations = bcsub($networkEntitlementTotal, $completedSettlementsTotal, 4);
        if (bccomp($outstandingObligations, '0.0000', 4) < 0) {
            $outstandingObligations = '0.0000';
        }

        return [
            'currency_code' => $currency,
            'period_code' => $periodCode,
            'partner_id' => $partnerId,
            'accounting_basis' => 'CONSUMPTION_ONLY_RECOGNITION',
            'liabilities_and_non_revenue' => [
                'customer_wallet_funding_total' => $walletFundingTotal,
                'customer_wallet_available_balances_total' => $walletBalanceTotal,
                'customer_card_purchases_total' => $cardPurchasesTotal,
                'customer_card_purchases_count' => $cardPurchasesCount,
                'unconsumed_prepaid_obligations_balance' => $unconsumedPrepaidObligation,
                'active_and_generated_cards_count' => (int) ($generatedNominalRow->cnt ?? 0),
                'active_and_generated_cards_nominal_value_non_revenue' => bcadd((string) ($generatedNominalRow->nominal_total ?? '0'), '0', 4),
            ],
            'recognized_consumption_revenue' => [
                'total_consumed_bytes' => $totalConsumedBytes,
                'total_consumed_seconds' => $totalConsumedSeconds,
                'recognized_consumption_value' => $recognizedConsumptionValue,
                'platform_commission_amount' => $platformCommissionTotal,
                'network_owner_entitlements_amount' => $networkEntitlementTotal,
            ],
            'settlements' => [
                'completed_settlements_amount' => $completedSettlementsTotal,
                'outstanding_obligations_amount' => $outstandingObligations,
                'unallocated_legacy_paid_amount' => $unallocatedLegacyPaid,
                'legacy_reconciliation_required' => bccomp($unallocatedLegacyPaid, '0.0000', 4) > 0,
                'payment_status_breakdown' => $adminStatusBreakdown,
            ],
            'networks' => array_values($byNetwork),
        ];
    }

    /**
     * Authoritative Network Owner Financial Dashboard strictly scoped to authorized partner IDs.
     *
     * @param  list<int>  $partnerIds
     * @return array<string, mixed>
     */
    public function getPartnerFinancialDashboard(array $partnerIds, ?string $periodCode = null, string $currencyCode = 'YER', ?int $networkId = null): array
    {
        $currency = strtoupper(trim($currencyCode));
        if ($partnerIds === []) {
            return [
                'currency_code' => $currency,
                'period_code' => $periodCode,
                'summary' => [
                    'total_consumed_bytes' => 0,
                    'total_consumed_seconds' => 0,
                    'recognized_consumption_value' => '0.0000',
                    'platform_commission_amount' => '0.0000',
                    'net_earned_amount' => '0.0000',
                    'settled_amount' => '0.0000',
                    'outstanding_amount' => '0.0000',
                    'effective_commission_rate_percent' => '0.0000',
                ],
                'networks' => [],
                'periods' => [],
                'settlement_history' => [],
            ];
        }

        // Load all authorized networks for explicit per-network separation
        $authorizedNetworks = DB::table('networks')
            ->whereIn('partner_id', $partnerIds)
            ->when($networkId !== null, static fn ($q) => $q->where('id', $networkId))
            ->orderBy('id')
            ->get(['id', 'partner_id', 'code', 'name', 'status']);

        $byNetwork = [];
        foreach ($authorizedNetworks as $net) {
            $nid = (int) $net->id;
            $byNetwork[$nid] = [
                'network_id' => $nid,
                'partner_id' => (int) $net->partner_id,
                'network_code' => (string) $net->code,
                'network_name' => (string) $net->name,
                'network_status' => (string) $net->status,
                'consumed_bytes' => 0,
                'consumed_seconds' => 0,
                'recognized_consumption_value' => '0.0000',
                'platform_commission_amount' => '0.0000',
                'net_earned_amount' => '0.0000',
                'settled_amount' => '0.0000',
                'outstanding_amount' => '0.0000',
                'effective_commission_rate_percent' => '0.0000',
                'currency_code' => $currency,
            ];
        }

        $entQuery = DB::table('partner_entitlements AS pe')
            ->join('accounting_periods AS ap', 'ap.id', '=', 'pe.accounting_period_id')
            ->whereIn('pe.partner_id', $partnerIds)
            ->where('pe.currency_code', $currency)
            ->where('pe.status', 'CONFIRMED');

        if ($periodCode !== null && $periodCode !== '') {
            $entQuery->where('ap.period_code', $periodCode);
        }
        if ($networkId !== null) {
            $entQuery->where('pe.network_id', $networkId);
        }

        $entRows = $entQuery->select([
            'pe.id',
            'pe.partner_id',
            'pe.network_id',
            'ap.id AS period_id',
            'ap.period_code',
            'ap.status AS period_status',
            'pe.billable_bytes',
            'pe.billable_seconds',
            'pe.gross_amount',
            'pe.platform_commission_amount',
            'pe.net_partner_amount',
        ])->get();

        $totalBytes = 0;
        $totalSeconds = 0;
        $totalGross = '0.0000';
        $totalCommission = '0.0000';
        $totalNet = '0.0000';
        $byPeriod = [];

        foreach ($entRows as $r) {
            $bytes = (int) $r->billable_bytes;
            $seconds = (int) ($r->billable_seconds ?? 0);
            $gross = bcadd((string) $r->gross_amount, '0', 4);
            $commission = bcadd((string) ($r->platform_commission_amount ?? '0'), '0', 4);
            $net = bcadd((string) ($r->net_partner_amount ?? $r->gross_amount), '0', 4);

            $totalBytes += $bytes;
            $totalSeconds += $seconds;
            $totalGross = bcadd($totalGross, $gross, 4);
            $totalCommission = bcadd($totalCommission, $commission, 4);
            $totalNet = bcadd($totalNet, $net, 4);

            $nid = (int) $r->network_id;
            if (isset($byNetwork[$nid])) {
                $byNetwork[$nid]['consumed_bytes'] += $bytes;
                $byNetwork[$nid]['consumed_seconds'] += $seconds;
                $byNetwork[$nid]['recognized_consumption_value'] = bcadd($byNetwork[$nid]['recognized_consumption_value'], $gross, 4);
                $byNetwork[$nid]['platform_commission_amount'] = bcadd($byNetwork[$nid]['platform_commission_amount'], $commission, 4);
                $byNetwork[$nid]['net_earned_amount'] = bcadd($byNetwork[$nid]['net_earned_amount'], $net, 4);
            }

            $pCode = (string) $r->period_code;
            if (! isset($byPeriod[$pCode])) {
                $byPeriod[$pCode] = [
                    'period_id' => (int) $r->period_id,
                    'period_code' => $pCode,
                    'period_status' => (string) $r->period_status,
                    'consumed_bytes' => 0,
                    'consumed_seconds' => 0,
                    'recognized_consumption_value' => '0.0000',
                    'platform_commission_amount' => '0.0000',
                    'net_earned_amount' => '0.0000',
                    'settled_amount' => '0.0000',
                    'outstanding_amount' => '0.0000',
                ];
            }
            $byPeriod[$pCode]['consumed_bytes'] += $bytes;
            $byPeriod[$pCode]['consumed_seconds'] += $seconds;
            $byPeriod[$pCode]['recognized_consumption_value'] = bcadd($byPeriod[$pCode]['recognized_consumption_value'], $gross, 4);
            $byPeriod[$pCode]['platform_commission_amount'] = bcadd($byPeriod[$pCode]['platform_commission_amount'], $commission, 4);
            $byPeriod[$pCode]['net_earned_amount'] = bcadd($byPeriod[$pCode]['net_earned_amount'], $net, 4);
        }

        // Completed settlements strictly scoped to authorized partners
        $paymentQuery = DB::table('settlement_payments AS sp')
            ->join('monthly_statements AS ms', 'ms.id', '=', 'sp.monthly_statement_id')
            ->join('accounting_periods AS ap', 'ap.id', '=', 'ms.accounting_period_id')
            ->whereIn('sp.partner_id', $partnerIds)
            ->where('sp.currency_code', $currency)
            ->orderByDesc('sp.paid_at_utc')
            ->orderByDesc('sp.id');

        if ($periodCode !== null && $periodCode !== '') {
            $paymentQuery->where('ap.period_code', $periodCode);
        }

        $payments = $paymentQuery->select([
            'sp.id',
            'sp.monthly_statement_id',
            'sp.payment_source',
            'sp.payment_reference',
            'sp.payment_status',
            'sp.evidence_reference',
            'sp.amount',
            'sp.currency_code',
            'sp.paid_at_utc',
            'ap.period_code',
        ])->get();

        $totalSettled = '0.0000';
        $paymentIds = [];
        $settlementHistory = [];
        $partnerStatusBreakdown = [
            'pending' => ['count' => 0, 'amount' => '0.0000'],
            'executed' => ['count' => 0, 'amount' => '0.0000'],
            'matched' => ['count' => 0, 'amount' => '0.0000'],
            'failed' => ['count' => 0, 'amount' => '0.0000'],
            'cancelled' => ['count' => 0, 'amount' => '0.0000'],
            'reversed' => ['count' => 0, 'amount' => '0.0000'],
        ];

        foreach ($payments as $p) {
            $amt = bcadd((string) $p->amount, '0', 4);
            $pStatus = strtoupper((string) ($p->payment_status ?? 'EXECUTED'));
            $bKey = strtolower($pStatus);
            if (isset($partnerStatusBreakdown[$bKey])) {
                $partnerStatusBreakdown[$bKey]['count']++;
                $partnerStatusBreakdown[$bKey]['amount'] = bcadd($partnerStatusBreakdown[$bKey]['amount'], $amt, 4);
            }
            $pCode = (string) $p->period_code;
            if (in_array($pStatus, ['EXECUTED', 'MATCHED'], true)) {
                $totalSettled = bcadd($totalSettled, $amt, 4);
                $paymentIds[] = (int) $p->id;
                if (isset($byPeriod[$pCode])) {
                    $byPeriod[$pCode]['settled_amount'] = bcadd($byPeriod[$pCode]['settled_amount'], $amt, 4);
                }
            }
            $settlementHistory[] = [
                'id' => (int) $p->id,
                'payment_id' => (int) $p->id,
                'monthly_statement_id' => (int) $p->monthly_statement_id,
                'statement_id' => (int) $p->monthly_statement_id,
                'period_code' => $pCode,
                'payment_source' => (string) $p->payment_source,
                'payment_reference' => (string) $p->payment_reference,
                'payment_status' => $pStatus,
                'evidence_reference' => $p->evidence_reference ?? null,
                'amount' => $amt,
                'currency_code' => (string) $p->currency_code,
                'paid_at_utc' => (string) $p->paid_at_utc,
            ];
        }

        $allocatedTotal = '0.0000';
        if ($paymentIds !== []) {
            $allocs = DB::table('settlement_payment_allocations')
                ->whereIn('settlement_payment_id', $paymentIds)
                ->selectRaw('network_id, COALESCE(SUM(amount), 0) AS paid')
                ->groupBy('network_id')
                ->get();

            foreach ($allocs as $a) {
                $nid = (int) $a->network_id;
                $paid = bcadd((string) $a->paid, '0', 4);
                $allocatedTotal = bcadd($allocatedTotal, $paid, 4);
                if (isset($byNetwork[$nid])) {
                    $byNetwork[$nid]['settled_amount'] = bcadd($byNetwork[$nid]['settled_amount'], $paid, 4);
                }
            }
        }

        if ($networkId !== null && isset($byNetwork[$networkId])) {
            $totalSettled = $byNetwork[$networkId]['settled_amount'];
            $unallocatedLegacy = '0.0000';
        } else {
            $unallocatedLegacy = bcsub($totalSettled, $allocatedTotal, 4);
            if (bccomp($unallocatedLegacy, '0.0000', 4) < 0) {
                $unallocatedLegacy = '0.0000';
            }
        }

        foreach ($byNetwork as &$netRow) {
            $rem = bcsub($netRow['net_earned_amount'], $netRow['settled_amount'], 4);
            $netRow['outstanding_amount'] = bccomp($rem, '0.0000', 4) < 0 ? '0.0000' : $rem;
            if (bccomp($netRow['recognized_consumption_value'], '0.0000', 4) > 0) {
                $netRow['effective_commission_rate_percent'] = bcdiv(
                    bcmul($netRow['platform_commission_amount'], '100', 6),
                    $netRow['recognized_consumption_value'],
                    4
                );
            }
        }
        unset($netRow);

        $periodStatements = DB::table('monthly_statements AS ms')
            ->join('accounting_periods AS ap', 'ap.id', '=', 'ms.accounting_period_id')
            ->whereIn('ms.partner_id', $partnerIds)
            ->where('ms.currency_code', $currency)
            ->orderByDesc('ms.id')
            ->get(['ap.period_code', 'ms.lifecycle_status', 'ms.payment_status'])
            ->keyBy('period_code');

        foreach ($byPeriod as $pCode => &$pRow) {
            $rem = bcsub($pRow['net_earned_amount'], $pRow['settled_amount'], 4);
            $pRow['outstanding_amount'] = bccomp($rem, '0.0000', 4) < 0 ? '0.0000' : $rem;
            $stmt = $periodStatements->get($pCode);
            $pRow['statement_status'] = $stmt ? (string) $stmt->lifecycle_status : null;
            $pRow['payment_status'] = $stmt ? (string) $stmt->payment_status : (bccomp($pRow['outstanding_amount'], '0.0000', 4) === 0 && bccomp($pRow['settled_amount'], '0.0000', 4) > 0 ? 'PAID' : 'UNPAID');
        }
        unset($pRow);
        krsort($byPeriod);

        $totalOutstanding = bcsub($totalNet, $totalSettled, 4);
        if (bccomp($totalOutstanding, '0.0000', 4) < 0) {
            $totalOutstanding = '0.0000';
        }

        $effectiveRate = bccomp($totalGross, '0.0000', 4) > 0
            ? bcdiv(bcmul($totalCommission, '100', 6), $totalGross, 4)
            : '0.0000';

        // Active platform commission rules applicable to these partners
        $activeCommissionRules = DB::table('commission_rule_versions')
            ->where('scope_type', 'PLATFORM_FEE')
            ->where('currency_code', $currency)
            ->where(function ($q) use ($partnerIds): void {
                $q->whereNull('partner_id')->orWhereIn('partner_id', $partnerIds);
            })
            ->where(function ($q): void {
                $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', now('UTC'));
            })
            ->orderByDesc('effective_from_utc')
            ->get(['id', 'partner_id', 'package_id', 'rate_percent', 'fixed_amount', 'currency_code', 'effective_from_utc', 'effective_to_utc'])
            ->map(static fn (object $r): array => (array) $r)
            ->all();

        return [
            'currency_code' => $currency,
            'period_code' => $periodCode,
            'accounting_basis' => 'CONSUMPTION_ONLY_RECOGNITION',
            'summary' => [
                'total_consumed_bytes' => $totalBytes,
                'total_consumed_seconds' => $totalSeconds,
                'recognized_consumption_value' => $totalGross,
                'platform_commission_amount' => $totalCommission,
                'net_earned_amount' => $totalNet,
                'settled_amount' => $totalSettled,
                'outstanding_amount' => $totalOutstanding,
                'effective_commission_rate_percent' => $effectiveRate,
                'unallocated_legacy_paid_amount' => $unallocatedLegacy,
                'payment_status_breakdown' => $partnerStatusBreakdown,
            ],
            'applicable_commission_rules' => $activeCommissionRules,
            'networks' => array_values($byNetwork),
            'periods' => array_values($byPeriod),
            'settlement_history' => $settlementHistory,
        ];
    }
}
