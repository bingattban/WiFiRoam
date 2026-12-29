<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\ChartOfAccountsService;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class AgentCommissionService
{
    public function __construct(
        private readonly DoubleEntryLedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    public function recordEarnedCommission(
        int $salesOrderId,
        int $agentId,
        ?int $commissionRuleVersionId,
        string $grossSaleAmount,
        string $commissionAmount,
        string $currencyCode,
        int $journalEntryId,
    ): ?int {
        if (bccomp($commissionAmount, '0.0000', 4) <= 0) {
            return null;
        }

        $existing = DB::table('agent_commission_records')->where('sales_order_id', $salesOrderId)->first();
        if ($existing) {
            return (int) $existing->id;
        }

        $now = now('UTC');

        return DB::table('agent_commission_records')->insertGetId([
            'sales_order_id' => $salesOrderId,
            'agent_id' => $agentId,
            'commission_rule_version_id' => $commissionRuleVersionId,
            'gross_sale_amount' => bcadd($grossSaleAmount, '0', 4),
            'commission_amount' => bcadd($commissionAmount, '0', 4),
            'currency_code' => strtoupper($currencyCode),
            'status' => 'EARNED',
            'journal_entry_id' => $journalEntryId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function markReversedForSaleOrder(int $salesOrderId, int $reversalJournalEntryId): void
    {
        DB::table('agent_commission_records')
            ->where('sales_order_id', $salesOrderId)
            ->where('status', 'EARNED')
            ->update([
                'status' => 'REVERSED',
                'reversal_journal_entry_id' => $reversalJournalEntryId,
                'updated_at' => now('UTC'),
            ]);
    }

    /**
     * @return array{payout_journal_entry_id: int, paid_amount: string, settled_record_count: int}
     */
    public function settleEarnedCommissions(
        int $agentId,
        string $currencyCode,
        string $idempotencyKey,
        int $actorUserId,
    ): array {
        $currency = strtoupper(trim($currencyCode));
        if (! in_array($currency, ChartOfAccountsService::APPROVED_CURRENCIES, true)) {
            throw new DomainException("Unsupported currency for commission payout: {$currency}.");
        }

        return DB::transaction(function () use ($agentId, $currency, $idempotencyKey, $actorUserId): array {
            $jeKey = 'je:agent_commission_payout:'.$idempotencyKey;
            $existingEntry = DB::table('journal_entries')->where('idempotency_key', $jeKey)->first();
            if ($existingEntry) {
                $records = DB::table('agent_commission_records')
                    ->where('payout_journal_entry_id', (int) $existingEntry->id)
                    ->get(['commission_amount']);
                $paid = '0.0000';
                foreach ($records as $r) {
                    $paid = bcadd($paid, (string) $r->commission_amount, 4);
                }

                return [
                    'payout_journal_entry_id' => (int) $existingEntry->id,
                    'paid_amount' => $paid,
                    'settled_record_count' => $records->count(),
                ];
            }

            $agent = DB::table('agents')->where('id', $agentId)->lockForUpdate()->first();
            if (! $agent) {
                throw new DomainException("Agent #{$agentId} not found.");
            }

            $earned = DB::table('agent_commission_records')
                ->where('agent_id', $agentId)
                ->where('currency_code', $currency)
                ->where('status', 'EARNED')
                ->lockForUpdate()
                ->get();

            if ($earned->isEmpty()) {
                throw new DomainException("NO_EARNED_COMMISSION: Agent #{$agentId} has no unpaid earned commissions in {$currency}.");
            }

            $totalPayable = '0.0000';
            $ids = [];
            foreach ($earned as $rec) {
                $totalPayable = bcadd($totalPayable, (string) $rec->commission_amount, 4);
                $ids[] = (int) $rec->id;
            }

            $commPayableId = $this->ledger->ensureAccount(
                code: "LIABILITY:AGENT_COMMISSION_PAYABLE:{$agentId}:{$currency}",
                name: "Agent #{$agentId} Commission Payable ({$currency})",
                accountType: 'LIABILITY',
                ownerType: 'AGENT',
                ownerId: $agentId,
                currencyCode: $currency,
            );
            $platformCashId = $this->ledger->ensureAccount(
                code: "ASSET:PLATFORM_CASH:{$currency}",
                name: "Platform Cash ({$currency})",
                accountType: 'ASSET',
                ownerType: 'PLATFORM',
                ownerId: null,
                currencyCode: $currency,
            );

            $now = Carbon::now('UTC');
            $payoutEntryId = $this->ledger->postEntry(
                idempotencyKey: $jeKey,
                eventType: 'AGENT_COMMISSION_PAYOUT',
                referenceType: 'agent',
                referenceId: (string) $agentId,
                description: "Commission payout to agent #{$agentId} ({$totalPayable} {$currency})",
                lines: [
                    ['account_id' => $commPayableId, 'debit' => $totalPayable],
                    ['account_id' => $platformCashId, 'credit' => $totalPayable],
                ],
                currencyCode: $currency,
                createdByUserId: $actorUserId,
                postedAtUtc: $now,
                auditMetadata: ['settled_commission_record_ids' => $ids],
            );

            DB::table('agent_commission_records')
                ->whereIn('id', $ids)
                ->update([
                    'status' => 'PAID',
                    'payout_journal_entry_id' => $payoutEntryId,
                    'updated_at' => $now,
                ]);

            $this->audit->record(
                action: 'agent.commission.paid',
                actorUserId: $actorUserId,
                partnerId: $agent->partner_id !== null ? (int) $agent->partner_id : null,
                targetType: 'agent',
                targetId: (string) $agentId,
                metadata: [
                    'payout_journal_entry_id' => $payoutEntryId,
                    'paid_amount' => $totalPayable,
                    'currency_code' => $currency,
                    'record_count' => count($ids),
                ],
            );

            return [
                'payout_journal_entry_id' => $payoutEntryId,
                'paid_amount' => $totalPayable,
                'settled_record_count' => count($ids),
            ];
        });
    }
}
