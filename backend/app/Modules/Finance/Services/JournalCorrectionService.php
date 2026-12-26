<?php

declare(strict_types=1);

namespace App\Modules\Finance\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Immutable Journal Reversal & Adjustment Service (Phase 16.6 / A27, A28, A34).
 * Never mutates posted journal entries; locks original entry inside a transaction before reversing
 * to prevent concurrent double-reversals, links reversals/adjustments, and records an immutable audit trail.
 */
final class JournalCorrectionService
{
    public function __construct(
        private readonly DoubleEntryLedgerService $ledger,
    ) {}

    public function reverse(
        int $originalEntryId,
        string $idempotencyKey,
        string $reason,
        int $actorUserId,
        ?int $targetOpenPeriodId = null,
    ): int {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new DomainException('A reversal reason is strictly required.');
        }

        return DB::transaction(function () use ($originalEntryId, $idempotencyKey, $trimmedReason, $actorUserId, $targetOpenPeriodId): int {
            // Lock original entry before checking reversal existence to eliminate concurrent double-reversal races
            $original = DB::table('journal_entries')
                ->where('id', $originalEntryId)
                ->lockForUpdate()
                ->first();
            if (! $original) {
                throw new DomainException('Original journal entry not found.');
            }

            $existingByKey = DB::table('journal_entries')
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existingByKey) {
                if ($existingByKey->reverses_journal_entry_id === null
                    || (int) $existingByKey->reverses_journal_entry_id !== $originalEntryId) {
                    throw new DomainException('IDEMPOTENCY_PAYLOAD_CONFLICT: Reversal key is already bound to another correction.');
                }

                return $this->ledger->reverseEntry($originalEntryId, $idempotencyKey, $trimmedReason, $actorUserId, $targetOpenPeriodId);
            }

            $alreadyReversed = DB::table('journal_entries')
                ->where('reverses_journal_entry_id', $originalEntryId)
                ->exists();
            if ($alreadyReversed) {
                throw new DomainException("Journal entry #{$originalEntryId} has already been reversed.");
            }

            $reversalId = $this->ledger->reverseEntry(
                originalEntryId: $originalEntryId,
                idempotencyKey: $idempotencyKey,
                reason: $trimmedReason,
                actorUserId: $actorUserId,
                targetOpenPeriodId: $targetOpenPeriodId,
            );

            $this->recordAudit('finance.journal.reversed', $actorUserId, $reversalId, [
                'original_entry_id' => $originalEntryId,
                'reversal_entry_id' => $reversalId,
                'reason' => $trimmedReason,
            ]);

            return $reversalId;
        }, 3);
    }

    /**
     * Post a linked balanced adjustment entry referencing an existing posted entry without mutating it.
     *
     * @param  array<int, array{account_id: int, debit?: string, credit?: string}>  $adjustmentLines
     */
    public function adjust(
        int $originalEntryId,
        string $idempotencyKey,
        string $reason,
        array $adjustmentLines,
        int $actorUserId,
        ?int $targetOpenPeriodId = null,
    ): int {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new DomainException('An adjustment reason is strictly required.');
        }

        $original = DB::table('journal_entries')->where('id', $originalEntryId)->first();
        if (! $original) {
            throw new DomainException('Original journal entry not found.');
        }

        $origPeriod = DB::table('accounting_periods')->where('id', $original->accounting_period_id)->first();

        $adjustmentId = $this->ledger->postEntry(
            idempotencyKey: $idempotencyKey,
            eventType: $original->event_type.'.ADJUSTMENT',
            referenceType: (string) $original->reference_type,
            referenceId: (string) $original->reference_id,
            description: 'Adjustment: '.$trimmedReason,
            lines: $adjustmentLines,
            accountingPeriodId: $targetOpenPeriodId,
            currencyCode: (string) $original->currency_code,
            createdByUserId: $actorUserId,
            auditMetadata: [
                'adjusts_journal_entry_id' => $originalEntryId,
                'original_period_code' => $origPeriod?->period_code,
                'original_posted_at_utc' => $original->posted_at_utc,
                'reason' => $trimmedReason,
            ],
        );

        $this->recordAudit('finance.journal.adjusted', $actorUserId, $adjustmentId, [
            'original_entry_id' => $originalEntryId,
            'adjustment_entry_id' => $adjustmentId,
            'reason' => $trimmedReason,
        ]);

        return $adjustmentId;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordAudit(string $action, int $actorUserId, int $entityId, array $context): void
    {
        if (! DB::getSchemaBuilder()->hasTable('audit_logs')) {
            return;
        }

        DB::table('audit_logs')->insert([
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'target_type' => 'journal_entry',
            'target_id' => (string) $entityId,
            'metadata_redacted_json' => json_encode($context, JSON_THROW_ON_ERROR),
            'created_at_utc' => now('UTC'),
        ]);
    }
}
