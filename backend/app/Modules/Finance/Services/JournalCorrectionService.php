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

    public function reverseManually(
        int $originalEntryId,
        string $idempotencyKey,
        string $reason,
        int $actorUserId,
        ?int $targetOpenPeriodId = null,
    ): int {
        return DB::transaction(function () use ($originalEntryId, $idempotencyKey, $reason, $actorUserId, $targetOpenPeriodId): int {
            $this->assertManualCorrectionAllowed($originalEntryId);

            return $this->reverse($originalEntryId, $idempotencyKey, $reason, $actorUserId, $targetOpenPeriodId);
        }, 3);
    }

    /** @param  array<int, array{account_id: int, debit?: string, credit?: string}>  $adjustmentLines */
    public function adjustManually(
        int $originalEntryId,
        string $idempotencyKey,
        string $reason,
        array $adjustmentLines,
        int $actorUserId,
        ?int $targetOpenPeriodId = null,
    ): int {
        return DB::transaction(function () use ($originalEntryId, $idempotencyKey, $reason, $adjustmentLines, $actorUserId, $targetOpenPeriodId): int {
            $this->assertManualCorrectionAllowed($originalEntryId, $adjustmentLines);

            return $this->adjust($originalEntryId, $idempotencyKey, $reason, $adjustmentLines, $actorUserId, $targetOpenPeriodId);
        }, 3);
    }

    /**
     * Manual ledger corrections must not mutate balances owned by the customer-wallet domain.
     * Wallet funding corrections use its dedicated transactional workflow instead.
     *
     * @param  array<int, array{account_id: int, debit?: string, credit?: string}>  $adjustmentLines
     */
    private function assertManualCorrectionAllowed(int $originalEntryId, array $adjustmentLines = []): void
    {
        $original = DB::table('journal_entries')->where('id', $originalEntryId)->lockForUpdate()->first();
        if (! $original) {
            throw new DomainException('Original journal entry not found.');
        }

        $walletReferenceTypes = ['customer_wallet', 'customer_wallet_recharge_request', 'customer_purchase_order'];
        if (in_array((string) $original->reference_type, $walletReferenceTypes, true)
            || DB::table('customer_wallet_transactions')->where('journal_entry_id', $originalEntryId)->exists()) {
            throw new DomainException('WALLET_DOMAIN_CORRECTION_REQUIRED: Use the dedicated wallet correction workflow.');
        }

        $accountIds = DB::table('journal_lines')->where('journal_entry_id', $originalEntryId)->pluck('ledger_account_id')->all();
        foreach ($adjustmentLines as $line) {
            $accountIds[] = $line['account_id'];
        }

        $accountIds = array_values(array_unique(array_map('intval', $accountIds)));
        $accounts = DB::table('ledger_accounts')->whereIn('id', $accountIds)->orderBy('id')->sharedLock()->get();
        if ($accounts->count() !== count($accountIds)) {
            throw new DomainException('Ledger account not found.');
        }

        foreach ($accounts as $account) {
            if (str_starts_with(strtoupper((string) $account->code), 'LIABILITY:CUSTOMER_WALLET_LIABILITY:')) {
                throw new DomainException('WALLET_DOMAIN_CORRECTION_REQUIRED: Manual journal corrections cannot post to wallet liability accounts.');
            }
        }

        if (DB::table('customer_wallets')->whereIn('ledger_account_id', $accountIds)->exists()) {
            throw new DomainException('WALLET_DOMAIN_CORRECTION_REQUIRED: Manual journal corrections cannot post to wallet liability accounts.');
        }
    }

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

        return DB::transaction(function () use ($originalEntryId, $idempotencyKey, $trimmedReason, $adjustmentLines, $actorUserId, $targetOpenPeriodId): int {
            $original = DB::table('journal_entries')->where('id', $originalEntryId)->lockForUpdate()->first();
            if (! $original) {
                throw new DomainException('Original journal entry not found.');
            }

            // Serialize corrections of the same original, then lock the globally unique replay key.
            $existing = DB::table('journal_entries')->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            $origPeriod = DB::table('accounting_periods')->where('id', $original->accounting_period_id)->sharedLock()->first();

            $adjustmentId = $this->ledger->postEntry(
                idempotencyKey: $idempotencyKey,
                eventType: $original->event_type.'.ADJUSTMENT',
                referenceType: (string) $original->reference_type,
                referenceId: (string) $original->reference_id,
                description: mb_substr('Adjustment: '.$trimmedReason, 0, 255),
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

            if (! $existing) {
                $this->recordAudit('finance.journal.adjusted', $actorUserId, $adjustmentId, [
                    'original_entry_id' => $originalEntryId,
                    'adjustment_entry_id' => $adjustmentId,
                    'reason' => $trimmedReason,
                ]);
            }

            return $adjustmentId;
        }, 3);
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
