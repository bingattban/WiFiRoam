<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Finance\Services\JournalCorrectionService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Targeted Anomaly-Review Hold & Authorized Resolution Service (Phase 17.9 / A29, A37).
 * Holds ONLY affected unverified partner entitlements from settlement, preserves neutral factual evidence
 * without arbitrary deductions or automatic accusation, and permits only authorized reviewed release or
 * immutable ledger correction with idempotent replay safety.
 */
final class BillingAnomalyHoldService
{
    public const CLASS_COUNTER_INCONSISTENCY = 'COUNTER_INCONSISTENCY';

    public const CLASS_SESSION_ANOMALY = 'SESSION_ANOMALY';

    public const CLASS_BUDGET_EXPOSURE = 'BUDGET_EXPOSURE';

    public const CLASS_DISCREPANCY_REVIEW = 'DISCREPANCY_REVIEW';

    private const ALLOWED_CLASSIFICATIONS = [
        self::CLASS_COUNTER_INCONSISTENCY,
        self::CLASS_SESSION_ANOMALY,
        self::CLASS_BUDGET_EXPOSURE,
        self::CLASS_DISCREPANCY_REVIEW,
    ];

    public function __construct(
        private readonly JournalCorrectionService $corrections,
    ) {}

    /**
     * Place an idempotent targeted review hold on a specific partner_entitlement,
     * excluding ONLY that unverified payable from settlement until authorized review.
     *
     * @param  array<string, mixed>  $evidenceSnapshot
     */
    public function placeHoldOnEntitlement(
        int $entitlementId,
        string $classification,
        string $reasonCode,
        string $neutralSummary,
        array $evidenceSnapshot = [],
        ?int $actorUserId = null,
        ?string $idempotencyKey = null,
    ): int {
        if (! in_array($classification, self::ALLOWED_CLASSIFICATIONS, true)) {
            throw new DomainException("Unsupported anomaly hold classification: {$classification}.");
        }
        if (trim($reasonCode) === '' || trim($neutralSummary) === '') {
            throw new DomainException('Anomaly hold requires both a reason_code and a neutral factual summary (A37).');
        }

        $key = $idempotencyKey ?? "anomaly-hold:entitlement:{$entitlementId}:{$reasonCode}";

        return DB::transaction(function () use ($entitlementId, $classification, $reasonCode, $neutralSummary, $evidenceSnapshot, $actorUserId, $key): int {
            $existing = DB::table('billing_anomaly_holds')->where('idempotency_key', $key)->first();
            if ($existing) {
                return (int) $existing->id;
            }

            $entitlement = DB::table('partner_entitlements')->where('id', $entitlementId)->lockForUpdate()->first();
            if (! $entitlement) {
                throw new DomainException("Partner entitlement #{$entitlementId} not found.");
            }
            if ((string) $entitlement->status === 'REVERSED') {
                throw new DomainException("Partner entitlement #{$entitlementId} is already reversed and cannot be held.");
            }

            $now = now('UTC');
            DB::table('partner_entitlements')->where('id', $entitlementId)->update([
                'status' => 'HELD_FOR_REVIEW',
                'updated_at' => $now,
            ]);

            $holdId = DB::table('billing_anomaly_holds')->insertGetId([
                'idempotency_key' => $key,
                'partner_entitlement_id' => $entitlementId,
                'accepted_usage_id' => (int) $entitlement->accepted_usage_id,
                'partner_id' => (int) $entitlement->partner_id,
                'classification' => $classification,
                'status' => 'ACTIVE_HOLD',
                'held_gross_amount' => (string) $entitlement->gross_amount,
                'held_net_partner_amount' => (string) $entitlement->net_partner_amount,
                'currency_code' => (string) $entitlement->currency_code,
                'reason_code' => trim($reasonCode),
                'neutral_summary' => trim($neutralSummary),
                'evidence_snapshot_json' => json_encode($evidenceSnapshot, JSON_THROW_ON_ERROR),
                'created_by_user_id' => $actorUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->recordAudit('billing.anomaly_hold.placed', $actorUserId, $holdId, [
                'partner_entitlement_id' => $entitlementId,
                'accepted_usage_id' => (int) $entitlement->accepted_usage_id,
                'partner_id' => (int) $entitlement->partner_id,
                'classification' => $classification,
                'reason_code' => trim($reasonCode),
                'held_net_partner_amount' => (string) $entitlement->net_partner_amount,
            ]);

            return $holdId;
        });
    }

    /**
     * Authorized release of a reviewed hold: restores entitlement to CONFIRMED for settlement.
     * Idempotent on replay if already RELEASED.
     */
    public function releaseHold(int $holdId, int $actorUserId, string $reviewNotes): void
    {
        if (trim($reviewNotes) === '') {
            throw new DomainException('Authorized hold release requires explicit review notes.');
        }

        DB::transaction(function () use ($holdId, $actorUserId, $reviewNotes): void {
            $hold = DB::table('billing_anomaly_holds')->where('id', $holdId)->lockForUpdate()->first();
            if (! $hold) {
                throw new DomainException("Billing anomaly hold #{$holdId} not found.");
            }
            if ((string) $hold->status === 'RELEASED') {
                return;
            }
            if ((string) $hold->status !== 'ACTIVE_HOLD') {
                throw new DomainException("Billing anomaly hold #{$holdId} is in status {$hold->status} and cannot be released.");
            }

            $now = now('UTC');
            DB::table('billing_anomaly_holds')->where('id', $holdId)->update([
                'status' => 'RELEASED',
                'reviewed_by_user_id' => $actorUserId,
                'review_notes' => trim($reviewNotes),
                'reviewed_at_utc' => $now,
                'updated_at' => $now,
            ]);

            DB::table('partner_entitlements')->where('id', (int) $hold->partner_entitlement_id)->update([
                'status' => 'CONFIRMED',
                'updated_at' => $now,
            ]);

            $this->recordAudit('billing.anomaly_hold.released', $actorUserId, $holdId, [
                'partner_entitlement_id' => (int) $hold->partner_entitlement_id,
                'review_notes' => trim($reviewNotes),
            ]);
        });
    }

    /**
     * Authorized correction of a reviewed hold: posts an immutable linked ledger reversal via
     * JournalCorrectionService (never mutating historical journal lines or silently deducting),
     * marks the entitlement REVERSED, and is idempotent across retries/replays.
     */
    public function resolveHoldWithCorrection(
        int $holdId,
        int $actorUserId,
        string $reviewNotes,
        ?int $targetOpenPeriodId = null,
    ): int {
        if (trim($reviewNotes) === '') {
            throw new DomainException('Authorized hold correction requires explicit review notes.');
        }

        return DB::transaction(function () use ($holdId, $actorUserId, $reviewNotes, $targetOpenPeriodId): int {
            $hold = DB::table('billing_anomaly_holds')->where('id', $holdId)->lockForUpdate()->first();
            if (! $hold) {
                throw new DomainException("Billing anomaly hold #{$holdId} not found.");
            }
            if ((string) $hold->status === 'CORRECTED' && $hold->correction_journal_entry_id !== null) {
                return (int) $hold->correction_journal_entry_id;
            }
            if ((string) $hold->status !== 'ACTIVE_HOLD') {
                throw new DomainException("Billing anomaly hold #{$holdId} is in status {$hold->status} and cannot be corrected.");
            }

            $entitlement = DB::table('partner_entitlements')->where('id', (int) $hold->partner_entitlement_id)->lockForUpdate()->first();
            if (! $entitlement || ! $entitlement->journal_entry_id) {
                throw new DomainException('Linked partner entitlement or journal entry missing for hold correction.');
            }

            $reversalEntryId = $this->corrections->reverse(
                originalEntryId: (int) $entitlement->journal_entry_id,
                idempotencyKey: 'je:anomaly-hold-correction:'.$holdId,
                reason: 'Reviewed anomaly hold correction: '.trim($reviewNotes),
                actorUserId: $actorUserId,
                targetOpenPeriodId: $targetOpenPeriodId,
            );

            $now = now('UTC');
            DB::table('billing_anomaly_holds')->where('id', $holdId)->update([
                'status' => 'CORRECTED',
                'reviewed_by_user_id' => $actorUserId,
                'review_notes' => trim($reviewNotes),
                'correction_journal_entry_id' => $reversalEntryId,
                'reviewed_at_utc' => $now,
                'updated_at' => $now,
            ]);

            DB::table('partner_entitlements')->where('id', (int) $hold->partner_entitlement_id)->update([
                'status' => 'REVERSED',
                'updated_at' => $now,
            ]);

            $this->recordAudit('billing.anomaly_hold.corrected', $actorUserId, $holdId, [
                'partner_entitlement_id' => (int) $hold->partner_entitlement_id,
                'correction_journal_entry_id' => $reversalEntryId,
                'review_notes' => trim($reviewNotes),
            ]);

            return $reversalEntryId;
        });
    }

    /**
     * List anomaly holds for finance/admin inspection.
     *
     * @return list<array<string, mixed>>
     */
    public function listHolds(?int $partnerId = null, ?string $status = null, int $limit = 100): array
    {
        $query = DB::table('billing_anomaly_holds')->orderByDesc('id')->limit(max(1, min($limit, 500)));

        if ($partnerId !== null) {
            $query->where('partner_id', $partnerId);
        }
        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        return $query->get()->map(static fn ($row): array => [
            'id' => (int) $row->id,
            'partner_entitlement_id' => (int) $row->partner_entitlement_id,
            'accepted_usage_id' => (int) $row->accepted_usage_id,
            'partner_id' => (int) $row->partner_id,
            'classification' => (string) $row->classification,
            'status' => (string) $row->status,
            'held_gross_amount' => (string) $row->held_gross_amount,
            'held_net_partner_amount' => (string) $row->held_net_partner_amount,
            'currency_code' => (string) $row->currency_code,
            'reason_code' => (string) $row->reason_code,
            'neutral_summary' => (string) $row->neutral_summary,
            'evidence' => json_decode((string) $row->evidence_snapshot_json, true) ?? [],
            'reviewed_by_user_id' => $row->reviewed_by_user_id !== null ? (int) $row->reviewed_by_user_id : null,
            'review_notes' => $row->review_notes !== null ? (string) $row->review_notes : null,
            'correction_journal_entry_id' => $row->correction_journal_entry_id !== null ? (int) $row->correction_journal_entry_id : null,
            'reviewed_at_utc' => $row->reviewed_at_utc !== null ? (string) $row->reviewed_at_utc : null,
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordAudit(string $action, ?int $actorUserId, int $holdId, array $metadata): void
    {
        DB::table('audit_logs')->insert([
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'target_type' => 'billing_anomaly_hold',
            'target_id' => (string) $holdId,
            'metadata_redacted_json' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at_utc' => now('UTC'),
        ]);
    }
}
