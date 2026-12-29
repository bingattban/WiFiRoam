<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use Illuminate\Support\Facades\DB;

final class SalesQueryService
{
    public function findAgentByUserId(int $userId): ?object
    {
        return DB::table('agents')->where('user_id', $userId)->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function agentOverview(int $agentId, int $limit = 100): array
    {
        $agent = DB::table('agents')->where('id', $agentId)->first();
        if (! $agent) {
            return [];
        }

        $cappedLimit = max(1, min($limit, 500));

        $invCounts = DB::table('agent_voucher_inventory')
            ->where('agent_id', $agentId)
            ->selectRaw('status, COUNT(*) AS cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $inventoryItems = DB::table('agent_voucher_inventory')
            ->where('agent_id', $agentId)
            ->orderByDesc('id')
            ->limit($cappedLimit)
            ->get(['id', 'voucher_id', 'batch_id', 'allocation_reference', 'status', 'allocated_at_utc', 'sold_at_utc'])
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'voucher_id' => (int) $row->voucher_id,
                'batch_id' => (int) $row->batch_id,
                'allocation_reference' => (string) $row->allocation_reference,
                'status' => (string) $row->status,
                'allocated_at_utc' => (string) $row->allocated_at_utc,
                'sold_at_utc' => $row->sold_at_utc !== null ? (string) $row->sold_at_utc : null,
            ])
            ->all();

        $salesOrders = DB::table('sales_orders')
            ->where('agent_id', $agentId)
            ->orderByDesc('id')
            ->limit($cappedLimit)
            ->get(['id', 'voucher_id', 'sale_reference', 'external_source_reference', 'payment_reference', 'payment_method', 'batch_sale_reference', 'gross_amount', 'commission_amount', 'currency_code', 'journal_entry_id', 'sold_at_utc'])
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'voucher_id' => (int) $row->voucher_id,
                'sale_reference' => $row->sale_reference !== null ? (string) $row->sale_reference : null,
                'external_source_reference' => $row->external_source_reference !== null ? (string) $row->external_source_reference : null,
                'payment_reference' => $row->payment_reference !== null ? (string) $row->payment_reference : null,
                'payment_method' => (string) $row->payment_method,
                'batch_sale_reference' => $row->batch_sale_reference !== null ? (string) $row->batch_sale_reference : null,
                'gross_amount' => (string) $row->gross_amount,
                'commission_amount' => (string) $row->commission_amount,
                'currency_code' => (string) $row->currency_code,
                'journal_entry_id' => (int) $row->journal_entry_id,
                'sold_at_utc' => (string) $row->sold_at_utc,
            ])
            ->all();

        $totalGrossSold = bcadd((string) DB::table('sales_orders')->where('agent_id', $agentId)->sum('gross_amount'), '0', 4);
        $totalOrdersCount = DB::table('sales_orders')->where('agent_id', $agentId)->count();

        $commissionTotals = DB::table('agent_commission_records')
            ->where('agent_id', $agentId)
            ->selectRaw('status, COALESCE(SUM(commission_amount), 0) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(static fn ($v): string => bcadd((string) $v, '0', 4))
            ->all();

        $commissionRecords = DB::table('agent_commission_records')
            ->where('agent_id', $agentId)
            ->orderByDesc('id')
            ->limit($cappedLimit)
            ->get(['id', 'sales_order_id', 'commission_rule_version_id', 'gross_sale_amount', 'commission_amount', 'currency_code', 'status', 'journal_entry_id', 'payout_journal_entry_id', 'reversal_journal_entry_id'])
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'sales_order_id' => (int) $row->sales_order_id,
                'commission_rule_version_id' => $row->commission_rule_version_id !== null ? (int) $row->commission_rule_version_id : null,
                'gross_sale_amount' => (string) $row->gross_sale_amount,
                'commission_amount' => (string) $row->commission_amount,
                'currency_code' => (string) $row->currency_code,
                'status' => (string) $row->status,
                'journal_entry_id' => (int) $row->journal_entry_id,
                'payout_journal_entry_id' => $row->payout_journal_entry_id !== null ? (int) $row->payout_journal_entry_id : null,
                'reversal_journal_entry_id' => $row->reversal_journal_entry_id !== null ? (int) $row->reversal_journal_entry_id : null,
            ])
            ->all();

        return [
            'agent' => [
                'id' => (int) $agent->id,
                'agent_code' => $agent->agent_code !== null ? (string) $agent->agent_code : null,
                'display_name' => (string) $agent->display_name,
                'status' => (string) $agent->status,
                'currency_code' => (string) $agent->currency_code,
            ],
            'inventory_summary' => [
                'allocated_count' => $invCounts['ALLOCATED'] ?? 0,
                'sold_count' => $invCounts['SOLD'] ?? 0,
                'cancelled_count' => $invCounts['CANCELLED'] ?? 0,
            ],
            'sales_summary' => [
                'orders_count' => $totalOrdersCount,
                'gross_sales_total' => $totalGrossSold,
            ],
            'commission_summary' => [
                'earned_unpaid_total' => $commissionTotals['EARNED'] ?? '0.0000',
                'paid_total' => $commissionTotals['PAID'] ?? '0.0000',
                'reversed_total' => $commissionTotals['REVERSED'] ?? '0.0000',
            ],
            'inventory' => $inventoryItems,
            'sales_orders' => $salesOrders,
            'commissions' => $commissionRecords,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function adminSalesAndPromotionsReport(?string $currencyCode = null): array
    {
        $salesQuery = DB::table('sales_orders');
        $commQuery = DB::table('agent_commission_records');
        $budgetQuery = DB::table('promotional_budgets');

        if ($currencyCode !== null && $currencyCode !== '') {
            $cur = strtoupper(trim($currencyCode));
            $salesQuery->where('currency_code', $cur);
            $commQuery->where('currency_code', $cur);
            $budgetQuery->where('currency_code', $cur);
        }

        $salesOrdersCount = (clone $salesQuery)->count();
        $grossSalesTotal = bcadd((string) (clone $salesQuery)->sum('gross_amount'), '0', 4);

        $commByStatus = (clone $commQuery)
            ->selectRaw('status, COALESCE(SUM(commission_amount), 0) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(static fn ($v): string => bcadd((string) $v, '0', 4))
            ->all();

        $approvedRefundsTotal = bcadd((string) DB::table('refund_requests')->where('status', 'APPROVED')->sum('refunded_amount'), '0', 4);
        $approvedRefundsCount = DB::table('refund_requests')->where('status', 'APPROVED')->count();

        $budgets = $budgetQuery->orderBy('id')->get()->map(static function ($b): array {
            $budgetId = (int) $b->id;
            $remaining = bcsub(
                (string) $b->total_budget_amount,
                bcadd((string) $b->reserved_amount, (string) $b->consumed_amount, 4),
                4,
            );
            $issuedRewardsCount = DB::table('reward_issuances')->where('promotional_budget_id', $budgetId)->count();
            $fundedEntitlementTotal = bcadd(
                (string) DB::table('partner_entitlements as pe')
                    ->join('vouchers as v', 'v.id', '=', 'pe.voucher_id')
                    ->join('voucher_batches as vb', 'vb.id', '=', 'v.batch_id')
                    ->where('vb.promotional_budget_id', $budgetId)
                    ->where('pe.status', 'CONFIRMED')
                    ->sum('pe.gross_amount'),
                '0',
                4,
            );

            return [
                'promotional_budget_id' => $budgetId,
                'name' => (string) $b->name,
                'sponsor_type' => (string) $b->sponsor_type,
                'sponsor_partner_id' => $b->sponsor_partner_id !== null ? (int) $b->sponsor_partner_id : null,
                'currency_code' => (string) $b->currency_code,
                'status' => (string) $b->status,
                'total_budget_amount' => (string) $b->total_budget_amount,
                'reserved_amount' => (string) $b->reserved_amount,
                'consumed_amount' => (string) $b->consumed_amount,
                'remaining_uncommitted_amount' => $remaining,
                'issued_rewards_count' => $issuedRewardsCount,
                'attributed_partner_entitlements_gross' => $fundedEntitlementTotal,
            ];
        })->all();

        return [
            'commercial_sales' => [
                'orders_count' => $salesOrdersCount,
                'gross_sales_total' => $grossSalesTotal,
                'approved_refunds_count' => $approvedRefundsCount,
                'approved_refunds_total' => $approvedRefundsTotal,
            ],
            'agent_commissions' => [
                'earned_unpaid_total' => $commByStatus['EARNED'] ?? '0.0000',
                'paid_total' => $commByStatus['PAID'] ?? '0.0000',
                'reversed_total' => $commByStatus['REVERSED'] ?? '0.0000',
            ],
            'promotional_budgets' => $budgets,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAgents(): array
    {
        return DB::table('agents')->orderBy('id')->get()->map(static function ($a): array {
            $agentId = (int) $a->id;

            return [
                'id' => $agentId,
                'agent_code' => $a->agent_code !== null ? (string) $a->agent_code : null,
                'display_name' => (string) $a->display_name,
                'status' => (string) $a->status,
                'currency_code' => (string) $a->currency_code,
                'allocated_stock_count' => DB::table('agent_voucher_inventory')->where('agent_id', $agentId)->where('status', 'ALLOCATED')->count(),
                'sales_count' => DB::table('sales_orders')->where('agent_id', $agentId)->count(),
                'earned_unpaid_commission' => bcadd(
                    (string) DB::table('agent_commission_records')->where('agent_id', $agentId)->where('status', 'EARNED')->sum('commission_amount'),
                    '0',
                    4,
                ),
            ];
        })->all();
    }
}
