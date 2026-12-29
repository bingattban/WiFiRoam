<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use Illuminate\Support\Facades\DB;

/**
 * Ledger Queries, Derived Account Balances & Trial Balance Reconciliation (Phase 16.7).
 * Derives every balance strictly from immutable journal_lines.
 */
final class LedgerQueryService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function listAccounts(?string $ownerType = null, ?int $ownerId = null, ?string $currencyCode = null): array
    {
        $query = DB::table('ledger_accounts as a')
            ->leftJoin('journal_lines as l', 'l.ledger_account_id', '=', 'a.id')
            ->select([
                'a.id',
                'a.code',
                'a.name',
                'a.account_type',
                'a.owner_type',
                'a.owner_id',
                'a.currency_code',
                'a.status',
                DB::raw('COALESCE(SUM(l.debit_amount), 0) AS total_debit'),
                DB::raw('COALESCE(SUM(l.credit_amount), 0) AS total_credit'),
            ])
            ->groupBy('a.id', 'a.code', 'a.name', 'a.account_type', 'a.owner_type', 'a.owner_id', 'a.currency_code', 'a.status')
            ->orderBy('a.code');

        if ($ownerType !== null && $ownerType !== '') {
            $query->where('a.owner_type', strtoupper($ownerType));
        }
        if ($ownerId !== null) {
            $query->where('a.owner_id', $ownerId);
        }
        if ($currencyCode !== null && $currencyCode !== '') {
            $query->where('a.currency_code', strtoupper($currencyCode));
        }

        $rows = [];
        foreach ($query->get() as $row) {
            $debit = bcadd((string) $row->total_debit, '0', 4);
            $credit = bcadd((string) $row->total_credit, '0', 4);
            $net = in_array($row->account_type, ['ASSET', 'EXPENSE'], true)
                ? bcsub($debit, $credit, 4)
                : bcsub($credit, $debit, 4);

            $rows[] = [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'account_type' => (string) $row->account_type,
                'owner_type' => (string) $row->owner_type,
                'owner_id' => $row->owner_id !== null ? (int) $row->owner_id : null,
                'currency_code' => (string) $row->currency_code,
                'status' => (string) $row->status,
                'total_debit' => $debit,
                'total_credit' => $credit,
                'net_balance' => $net,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function trialBalance(?string $periodCode = null, string $currencyCode = 'YER'): array
    {
        $currency = strtoupper(trim($currencyCode));
        $query = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->join('accounting_periods as p', 'p.id', '=', 'e.accounting_period_id')
            ->where('e.currency_code', $currency)
            ->select([
                'a.id as account_id',
                'a.code',
                'a.name',
                'a.account_type',
                DB::raw('COALESCE(SUM(l.debit_amount), 0) AS total_debit'),
                DB::raw('COALESCE(SUM(l.credit_amount), 0) AS total_credit'),
            ])
            ->groupBy('a.id', 'a.code', 'a.name', 'a.account_type')
            ->orderBy('a.code');

        if ($periodCode !== null && $periodCode !== '') {
            $query->where('p.period_code', $periodCode);
        }

        $totalDebits = '0.0000';
        $totalCredits = '0.0000';
        $accounts = [];

        foreach ($query->get() as $row) {
            $debit = bcadd((string) $row->total_debit, '0', 4);
            $credit = bcadd((string) $row->total_credit, '0', 4);
            $totalDebits = bcadd($totalDebits, $debit, 4);
            $totalCredits = bcadd($totalCredits, $credit, 4);

            $accounts[] = [
                'account_id' => (int) $row->account_id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'account_type' => (string) $row->account_type,
                'total_debit' => $debit,
                'total_credit' => $credit,
                'net_balance' => in_array($row->account_type, ['ASSET', 'EXPENSE'], true)
                    ? bcsub($debit, $credit, 4)
                    : bcsub($credit, $debit, 4),
            ];
        }

        return [
            'currency_code' => $currency,
            'period_code' => $periodCode,
            'total_debits' => $totalDebits,
            'total_credits' => $totalCredits,
            'is_balanced' => bccomp($totalDebits, $totalCredits, 4) === 0,
            'accounts' => $accounts,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function listEntries(array $filters = [], int $limit = 50): array
    {
        $boundedLimit = max(1, min($limit, 200));

        $query = DB::table('journal_entries as e')
            ->join('accounting_periods as p', 'p.id', '=', 'e.accounting_period_id')
            ->select([
                'e.id',
                'e.entry_uuid',
                'e.idempotency_key',
                'e.event_type',
                'e.reference_type',
                'e.reference_id',
                'p.period_code',
                'e.effective_date',
                'e.currency_code',
                'e.description',
                'e.reverses_journal_entry_id',
                'e.posted_at_utc',
                'e.created_by_user_id',
            ])
            ->orderByDesc('e.id')
            ->limit($boundedLimit);

        if (! empty($filters['period_code'])) {
            $query->where('p.period_code', (string) $filters['period_code']);
        }
        if (! empty($filters['event_type'])) {
            $query->where('e.event_type', (string) $filters['event_type']);
        }
        if (! empty($filters['reference_type'])) {
            $query->where('e.reference_type', (string) $filters['reference_type']);
        }
        if (! empty($filters['reference_id'])) {
            $query->where('e.reference_id', (string) $filters['reference_id']);
        }

        $entries = $query->get();
        if ($entries->isEmpty()) {
            return [];
        }

        $ids = $entries->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        $lineTotals = DB::table('journal_lines')
            ->whereIn('journal_entry_id', $ids)
            ->select([
                'journal_entry_id',
                DB::raw('SUM(debit_amount) AS total_debit'),
                DB::raw('SUM(credit_amount) AS total_credit'),
                DB::raw('COUNT(*) AS line_count'),
            ])
            ->groupBy('journal_entry_id')
            ->get()
            ->keyBy('journal_entry_id');

        $out = [];
        foreach ($entries as $e) {
            $lt = $lineTotals->get($e->id);
            $out[] = [
                'id' => (int) $e->id,
                'entry_uuid' => (string) $e->entry_uuid,
                'idempotency_key' => (string) $e->idempotency_key,
                'event_type' => (string) $e->event_type,
                'reference_type' => (string) $e->reference_type,
                'reference_id' => (string) $e->reference_id,
                'period_code' => (string) $e->period_code,
                'effective_date' => $e->effective_date,
                'currency_code' => (string) $e->currency_code,
                'description' => (string) $e->description,
                'reverses_journal_entry_id' => $e->reverses_journal_entry_id !== null ? (int) $e->reverses_journal_entry_id : null,
                'posted_at_utc' => (string) $e->posted_at_utc,
                'created_by_user_id' => $e->created_by_user_id !== null ? (int) $e->created_by_user_id : null,
                'total_debit' => bcadd((string) ($lt->total_debit ?? '0'), '0', 4),
                'total_credit' => bcadd((string) ($lt->total_credit ?? '0'), '0', 4),
                'line_count' => (int) ($lt->line_count ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function showEntry(int $entryId): ?array
    {
        $entry = DB::table('journal_entries as e')
            ->join('accounting_periods as p', 'p.id', '=', 'e.accounting_period_id')
            ->where('e.id', $entryId)
            ->select(['e.*', 'p.period_code', 'p.status as period_status'])
            ->first();

        if (! $entry) {
            return null;
        }

        $lines = DB::table('journal_lines as l')
            ->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('l.journal_entry_id', $entryId)
            ->select([
                'l.id',
                'l.ledger_account_id',
                'a.code as account_code',
                'a.name as account_name',
                'a.account_type',
                'l.debit_amount',
                'l.credit_amount',
            ])
            ->orderBy('l.id')
            ->get()
            ->map(static fn ($l): array => [
                'id' => (int) $l->id,
                'ledger_account_id' => (int) $l->ledger_account_id,
                'account_code' => (string) $l->account_code,
                'account_name' => (string) $l->account_name,
                'account_type' => (string) $l->account_type,
                'debit_amount' => bcadd((string) $l->debit_amount, '0', 4),
                'credit_amount' => bcadd((string) $l->credit_amount, '0', 4),
            ])
            ->all();

        $reversals = DB::table('journal_entries')
            ->where('reverses_journal_entry_id', $entryId)
            ->pluck('id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        return [
            'id' => (int) $entry->id,
            'entry_uuid' => (string) $entry->entry_uuid,
            'idempotency_key' => (string) $entry->idempotency_key,
            'event_type' => (string) $entry->event_type,
            'reference_type' => (string) $entry->reference_type,
            'reference_id' => (string) $entry->reference_id,
            'period_code' => (string) $entry->period_code,
            'period_status' => (string) $entry->period_status,
            'effective_date' => $entry->effective_date,
            'currency_code' => (string) $entry->currency_code,
            'description' => (string) $entry->description,
            'audit_metadata' => $entry->audit_metadata_json !== null ? json_decode((string) $entry->audit_metadata_json, true) : null,
            'reverses_journal_entry_id' => $entry->reverses_journal_entry_id !== null ? (int) $entry->reverses_journal_entry_id : null,
            'reversed_by_entry_ids' => $reversals,
            'posted_at_utc' => (string) $entry->posted_at_utc,
            'created_by_user_id' => $entry->created_by_user_id !== null ? (int) $entry->created_by_user_id : null,
            'lines' => $lines,
        ];
    }
}
