<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DoubleEntryLedgerService
{
    public function __construct(private readonly AccountingPeriodService $periods) {}

    public function ensureAccount(
        string $code,
        string $name,
        string $accountType,
        string $ownerType = 'PLATFORM',
        ?int $ownerId = null,
        string $currencyCode = 'YER',
    ): int {
        $normalizedCurrency = strtoupper(trim($currencyCode));
        $existing = DB::table('ledger_accounts')->where('code', $code)->first();

        if ($existing) {
            $existingOwnerId = $existing->owner_id !== null ? (int) $existing->owner_id : null;
            if (
                $existing->account_type !== $accountType
                || $existing->owner_type !== $ownerType
                || $existingOwnerId !== $ownerId
                || $existing->currency_code !== $normalizedCurrency
            ) {
                throw new DomainException(
                    "Incompatible account definition for {$code}: existing ({$existing->account_type}/{$existing->owner_type}/{$existing->currency_code}) != requested ({$accountType}/{$ownerType}/{$normalizedCurrency})."
                );
            }

            return (int) $existing->id;
        }

        $now = now('UTC');

        // Concurrency-safe creation: insertOrIgnore avoids 1062 race on UNIQUE(code) across concurrent transactions
        DB::table('ledger_accounts')->insertOrIgnore([
            'code' => $code,
            'name' => $name,
            'account_type' => $accountType,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'currency_code' => $normalizedCurrency,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $resolved = DB::table('ledger_accounts')->where('code', $code)->sharedLock()->firstOrFail();
        $resolvedOwnerId = $resolved->owner_id !== null ? (int) $resolved->owner_id : null;
        if (
            $resolved->account_type !== $accountType
            || $resolved->owner_type !== $ownerType
            || $resolvedOwnerId !== $ownerId
            || $resolved->currency_code !== $normalizedCurrency
        ) {
            throw new DomainException(
                "Incompatible account definition for {$code}: existing ({$resolved->account_type}/{$resolved->owner_type}/{$resolved->currency_code}) != requested ({$accountType}/{$ownerType}/{$normalizedCurrency})."
            );
        }

        return (int) $resolved->id;
    }

    /**
     * Post an idempotent, strictly balanced double-entry journal entry (A25, A27, A28, A38).
     * Identical idempotency_key replays return the winning entry ID; conflicting payloads are rejected.
     *
     * @param  array<int, array{account_id: int, debit?: string, credit?: string}>  $lines
     * @param  array<string, mixed>|null  $auditMetadata
     */
    public function postEntry(
        string $idempotencyKey,
        string $eventType,
        string $referenceType,
        string $referenceId,
        string $description,
        array $lines,
        ?int $accountingPeriodId = null,
        string $currencyCode = 'YER',
        ?int $createdByUserId = null,
        ?int $reversesJournalEntryId = null,
        ?Carbon $postedAtUtc = null,
        ?string $effectiveDate = null,
        ?array $auditMetadata = null,
    ): int {
        $currency = strtoupper(trim($currencyCode));
        $canonicalRequestedLines = $this->canonicalizeLinesForComparison($lines);

        try {
            return DB::transaction(function () use (
                $idempotencyKey,
                $eventType,
                $referenceType,
                $referenceId,
                $description,
                $lines,
                $canonicalRequestedLines,
                $accountingPeriodId,
                $currency,
                $createdByUserId,
                $reversesJournalEntryId,
                $postedAtUtc,
                $effectiveDate,
                $auditMetadata
            ): int {
                $existing = DB::table('journal_entries')
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    $this->assertIdempotentPayloadMatches(
                        $existing,
                        $eventType,
                        $referenceType,
                        $referenceId,
                        $currency,
                        $canonicalRequestedLines,
                        $reversesJournalEntryId,
                        $accountingPeriodId,
                        $auditMetadata,
                    );

                    return (int) $existing->id;
                }

                if (count($lines) < 2) {
                    throw new DomainException('A double-entry journal entry requires at least two lines.');
                }

                $sumDebit = '0.0000';
                $sumCredit = '0.0000';
                $normalizedLines = [];

                foreach ($lines as $line) {
                    $debit = $this->normalizeDecimal($line['debit'] ?? '0.0000');
                    $credit = $this->normalizeDecimal($line['credit'] ?? '0.0000');

                    $debitPositive = bccomp($debit, '0.0000', 4) > 0;
                    $creditPositive = bccomp($credit, '0.0000', 4) > 0;

                    if ($debitPositive === $creditPositive) {
                        throw new DomainException('Each journal line must have strictly either a positive debit or a positive credit.');
                    }

                    $account = DB::table('ledger_accounts')->where('id', $line['account_id'])->sharedLock()->first();
                    if (! $account) {
                        throw new DomainException('Ledger account not found: '.$line['account_id']);
                    }
                    if (($account->status ?? 'ACTIVE') !== 'ACTIVE') {
                        throw new DomainException("Ledger account {$account->code} is inactive and cannot be posted to.");
                    }
                    if ($account->currency_code !== $currency) {
                        throw new DomainException("Currency mismatch on account {$account->code}: expected {$currency}, got {$account->currency_code}.");
                    }

                    $sumDebit = bcadd($sumDebit, $debit, 4);
                    $sumCredit = bcadd($sumCredit, $credit, 4);
                    $normalizedLines[] = [
                        'ledger_account_id' => (int) $line['account_id'],
                        'debit_amount' => $debit,
                        'credit_amount' => $credit,
                    ];
                }

                if (bccomp($sumDebit, '0.0000', 4) <= 0 || bccomp($sumDebit, $sumCredit, 4) !== 0) {
                    throw new DomainException("Unbalanced journal entry: debits ({$sumDebit}) != credits ({$sumCredit}).");
                }

                $postedAt = $postedAtUtc ?? Carbon::now('UTC');
                $period = $accountingPeriodId !== null
                    ? DB::table('accounting_periods')->where('id', $accountingPeriodId)->sharedLock()->first()
                    : $this->periods->resolveOrCreateForUtc($postedAt);

                if (! $period) {
                    throw new DomainException('Accounting period not found.');
                }
                if ($period->status !== 'OPEN') {
                    throw new DomainException("Cannot post journal entry into CLOSED accounting period {$period->period_code}.");
                }

                $resolvedEffectiveDate = $effectiveDate
                    ?? $postedAt->copy()->setTimezone((string) ($period->timezone ?? 'Asia/Aden'))->format('Y-m-d');

                $entryId = DB::table('journal_entries')->insertGetId([
                    'entry_uuid' => Str::uuid()->toString(),
                    'idempotency_key' => $idempotencyKey,
                    'event_type' => $eventType,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'accounting_period_id' => (int) $period->id,
                    'effective_date' => $resolvedEffectiveDate,
                    'currency_code' => $currency,
                    'description' => $description,
                    'audit_metadata_json' => $auditMetadata !== null ? json_encode($auditMetadata, JSON_THROW_ON_ERROR) : null,
                    'reverses_journal_entry_id' => $reversesJournalEntryId,
                    'posted_at_utc' => $postedAt->format('Y-m-d H:i:s.u'),
                    'created_by_user_id' => $createdByUserId,
                ]);

                foreach ($normalizedLines as $nl) {
                    DB::table('journal_lines')->insert([
                        'journal_entry_id' => $entryId,
                        'ledger_account_id' => $nl['ledger_account_id'],
                        'debit_amount' => $nl['debit_amount'],
                        'credit_amount' => $nl['credit_amount'],
                    ]);
                }

                return $entryId;
            }, 3);
        } catch (UniqueConstraintViolationException|QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? '');
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($e instanceof UniqueConstraintViolationException || ($sqlState === '23000' && $driverCode === 1062)) {
                $winner = DB::table('journal_entries')->where('idempotency_key', $idempotencyKey)->sharedLock()->first();
                if ($winner) {
                    $this->assertIdempotentPayloadMatches(
                        $winner,
                        $eventType,
                        $referenceType,
                        $referenceId,
                        $currency,
                        $canonicalRequestedLines,
                        $reversesJournalEntryId,
                        $accountingPeriodId,
                        $auditMetadata,
                    );

                    return (int) $winner->id;
                }
            }

            throw $e;
        }
    }

    /**
     * Post a linked reversal journal entry without mutating the original entry (A28).
     */
    public function reverseEntry(
        int $originalEntryId,
        string $idempotencyKey,
        string $reason,
        ?int $actorUserId = null,
        ?int $targetOpenPeriodId = null,
    ): int {
        return DB::transaction(function () use ($originalEntryId, $idempotencyKey, $reason, $actorUserId, $targetOpenPeriodId): int {
            $original = DB::table('journal_entries')->where('id', $originalEntryId)->lockForUpdate()->first();
            if (! $original) {
                throw new DomainException('Original journal entry not found.');
            }

            $existingReversal = DB::table('journal_entries')
                ->where('reverses_journal_entry_id', $originalEntryId)
                ->lockForUpdate()
                ->first();
            if ($existingReversal) {
                if ((string) $existingReversal->idempotency_key === $idempotencyKey) {
                    $metadata = json_decode((string) $existingReversal->audit_metadata_json, true);
                    $sameReason = is_array($metadata) && isset($metadata['reason'])
                        ? $metadata['reason'] === $reason
                        : (string) $existingReversal->description === 'Reversal: '.$reason;
                    if (! $sameReason || ($targetOpenPeriodId !== null && (int) $existingReversal->accounting_period_id !== $targetOpenPeriodId)) {
                        throw new DomainException('IDEMPOTENCY_PAYLOAD_CONFLICT: Reversal key has a different correction payload.');
                    }

                    return (int) $existingReversal->id;
                }

                throw new DomainException("Journal entry #{$originalEntryId} has already been reversed by entry #{$existingReversal->id}.");
            }

            $origPeriod = DB::table('accounting_periods')->where('id', $original->accounting_period_id)->sharedLock()->first();
            $origLines = DB::table('journal_lines')->where('journal_entry_id', $originalEntryId)->get();
            $reversedLines = [];
            foreach ($origLines as $line) {
                $reversedLines[] = [
                    'account_id' => (int) $line->ledger_account_id,
                    'debit' => (string) $line->credit_amount,
                    'credit' => (string) $line->debit_amount,
                ];
            }

            return $this->postEntry(
                idempotencyKey: $idempotencyKey,
                eventType: $original->event_type.'.REVERSAL',
                referenceType: (string) $original->reference_type,
                referenceId: (string) $original->reference_id,
                description: mb_substr('Reversal: '.$reason, 0, 255),
                lines: $reversedLines,
                accountingPeriodId: $targetOpenPeriodId,
                currencyCode: (string) $original->currency_code,
                createdByUserId: $actorUserId,
                reversesJournalEntryId: $originalEntryId,
                auditMetadata: [
                    'reversal_of_entry_id' => $originalEntryId,
                    'original_period_code' => $origPeriod?->period_code,
                    'original_posted_at_utc' => $original->posted_at_utc,
                    'reason' => $reason,
                ],
            );
        }, 3);
    }

    /**
     * Compute exact DECIMAL(18,4) net balance (debits - credits for ASSET/EXPENSE, credits - debits for LIABILITY/EQUITY/REVENUE).
     */
    public function accountBalance(int $ledgerAccountId): string
    {
        $account = DB::table('ledger_accounts')->where('id', $ledgerAccountId)->first();
        if (! $account) {
            throw new DomainException('Ledger account not found.');
        }

        $totals = DB::table('journal_lines')
            ->where('ledger_account_id', $ledgerAccountId)
            ->selectRaw('COALESCE(SUM(debit_amount), 0) AS total_debit, COALESCE(SUM(credit_amount), 0) AS total_credit')
            ->first();

        $debit = $this->normalizeDecimal((string) ($totals->total_debit ?? '0.0000'));
        $credit = $this->normalizeDecimal((string) ($totals->total_credit ?? '0.0000'));

        if (in_array($account->account_type, ['ASSET', 'EXPENSE'], true)) {
            return bcsub($debit, $credit, 4);
        }

        return bcsub($credit, $debit, 4);
    }

    /**
     * @param  array<int, array{account_id?: int, debit?: string, credit?: string}>  $lines
     * @return list<string>
     */
    private function canonicalizeLinesForComparison(array $lines): array
    {
        $canonical = [];
        foreach ($lines as $line) {
            $accountId = (int) ($line['account_id'] ?? 0);
            if ($accountId <= 0) {
                throw new DomainException('Ledger account ID is required on every journal line.');
            }
            $debit = $this->normalizeDecimal((string) ($line['debit'] ?? '0.0000'));
            $credit = $this->normalizeDecimal((string) ($line['credit'] ?? '0.0000'));
            $canonical[] = "{$accountId}|{$debit}|{$credit}";
        }
        sort($canonical);

        return $canonical;
    }

    /**
     * Reject conflicting duplicate reuse of an existing idempotency_key (Phase 16.5 / A27).
     *
     * @param  list<string>  $canonicalRequestedLines
     * @param  array<string, mixed>|null  $auditMetadata
     */
    private function assertIdempotentPayloadMatches(
        object $existing,
        string $eventType,
        string $referenceType,
        string $referenceId,
        string $currency,
        array $canonicalRequestedLines,
        ?int $reversesJournalEntryId,
        ?int $accountingPeriodId,
        ?array $auditMetadata,
    ): void {
        $existingReversalId = $existing->reverses_journal_entry_id !== null ? (int) $existing->reverses_journal_entry_id : null;
        if (
            (string) $existing->event_type !== $eventType
            || (string) $existing->reference_type !== $referenceType
            || (string) $existing->reference_id !== $referenceId
            || strtoupper((string) $existing->currency_code) !== $currency
            || $existingReversalId !== $reversesJournalEntryId
        ) {
            throw new DomainException(
                "IDEMPOTENCY_PAYLOAD_CONFLICT: idempotency_key '{$existing->idempotency_key}' already exists with a different event, reference, currency, or reversal target."
            );
        }

        $existingMetadata = json_decode((string) $existing->audit_metadata_json, true);
        $existingAdjustmentId = $existingMetadata['adjusts_journal_entry_id'] ?? null;
        $requestedAdjustmentId = $auditMetadata['adjusts_journal_entry_id'] ?? null;
        if ($existingAdjustmentId !== null || $requestedAdjustmentId !== null) {
            if ($existingAdjustmentId === null || $requestedAdjustmentId === null
                || (int) $existingAdjustmentId !== (int) $requestedAdjustmentId
                || ($existingMetadata['reason'] ?? null) !== ($auditMetadata['reason'] ?? null)
                || ($accountingPeriodId !== null && (int) $existing->accounting_period_id !== $accountingPeriodId)) {
                throw new DomainException('IDEMPOTENCY_PAYLOAD_CONFLICT: Adjustment key is already bound to another correction.');
            }
        }

        $existingLines = DB::table('journal_lines')
            ->where('journal_entry_id', $existing->id)
            ->sharedLock()
            ->get()
            ->map(fn (object $row): string => sprintf(
                '%d|%s|%s',
                (int) $row->ledger_account_id,
                $this->normalizeDecimal((string) $row->debit_amount),
                $this->normalizeDecimal((string) $row->credit_amount),
            ))
            ->all();
        sort($existingLines);

        if ($existingLines !== $canonicalRequestedLines) {
            throw new DomainException(
                "IDEMPOTENCY_PAYLOAD_CONFLICT: idempotency_key '{$existing->idempotency_key}' already exists with different journal line amounts or accounts."
            );
        }
    }

    private function normalizeDecimal(string $value): string
    {
        if (! is_numeric($value)) {
            throw new DomainException("Invalid decimal value: {$value}");
        }

        return bcadd($value, '0', 4);
    }
}
