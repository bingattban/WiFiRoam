<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Services;

use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Finance\Services\AccountingPeriodService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cross-Month Usage Attribution & Post-Archival Late-Report Reconciliation Service (Phase 19.7 & 19.8 / A34, A35).
 *
 * - Attributes accepted usage records across month boundaries strictly by verified observation evidence.
 * - Preserves the distinction between measured usage, unconfirmed estimates (never converted into synthetic
 *   confirmed postings), and confirmed financial postings.
 * - Routes late usage evidence arriving after an origin period's statement is ARCHIVED through an idempotent
 *   linked adjustment into an OPEN period without ever mutating the archived snapshot.
 */
final class CrossMonthAttributionService
{
    public const CLASSIFICATION_SINGLE_PERIOD = 'SINGLE_PERIOD';

    public const CLASSIFICATION_CROSS_MONTH_MEASURED_SPLIT = 'CROSS_MONTH_MEASURED_SPLIT';

    public const CLASSIFICATION_CROSS_MONTH_STOP_OBSERVED_UNSPLIT = 'CROSS_MONTH_STOP_OBSERVED_UNSPLIT';

    public function __construct(
        private readonly AccountingPeriodService $periods,
        private readonly UsageBillingService $billing,
    ) {}

    /**
     * Analyze a roaming session's cross-month usage attribution and confirm zero usage loss
     * or double-charging across accounting period boundaries (19.8 / A35).
     *
     * @return array<string, mixed>
     */
    public function analyzeSessionCrossMonthAttribution(int $roamingSessionId): array
    {
        $session = DB::table('roaming_sessions')->where('id', $roamingSessionId)->first();
        if (! $session) {
            throw new DomainException('Roaming session not found.');
        }

        $startedAt = Carbon::parse((string) $session->started_at_utc, 'UTC');
        $stoppedAt = $session->stopped_at_utc !== null
            ? Carbon::parse((string) $session->stopped_at_utc, 'UTC')
            : null;

        $startPeriod = $this->periods->resolveOrCreateForUtc($startedAt);
        $stopPeriod = $stoppedAt !== null ? $this->periods->resolveOrCreateForUtc($stoppedAt) : $startPeriod;
        $spansMonthBoundary = (string) $startPeriod->period_code !== (string) $stopPeriod->period_code;

        $usageRows = DB::table('accepted_usage_records AS aur')
            ->leftJoin('partner_entitlements AS pe', 'pe.accepted_usage_id', '=', 'aur.id')
            ->leftJoin('accounting_periods AS ap', 'ap.id', '=', 'pe.accounting_period_id')
            ->where('aur.roaming_session_id', $roamingSessionId)
            ->orderBy('aur.observed_at_utc')
            ->orderBy('aur.id')
            ->select([
                'aur.id AS accepted_usage_id',
                'aur.delta_bytes',
                'aur.delta_seconds',
                'aur.observed_at_utc',
                'pe.id AS entitlement_id',
                'pe.status AS entitlement_status',
                'pe.net_partner_amount',
                'pe.currency_code',
                'ap.period_code AS posted_period_code',
            ])
            ->get();

        $byPeriod = [];
        $measuredPeriods = [];
        $totalAcceptedBytes = 0;
        $totalConfirmedPostedBytes = 0;
        $emptyPeriod = static fn (string $code): array => [
            'period_code' => $code,
            'measured_accepted_bytes' => 0,
            'confirmed_posted_bytes' => 0,
            'confirmed_amount' => '0.0000',
            'records_count' => 0,
        ];

        foreach ($usageRows as $row) {
            $bytes = (int) $row->delta_bytes;
            $totalAcceptedBytes += $bytes;
            $obsPeriod = (string) $this->periods->resolveOrCreateForUtc(Carbon::parse((string) $row->observed_at_utc, 'UTC'))->period_code;
            $measuredPeriods[$obsPeriod] = true;
            $byPeriod[$obsPeriod] ??= $emptyPeriod($obsPeriod);
            $byPeriod[$obsPeriod]['measured_accepted_bytes'] += $bytes;
            $byPeriod[$obsPeriod]['records_count']++;

            if ($row->entitlement_id !== null && (string) $row->entitlement_status === 'CONFIRMED') {
                $postedPeriod = (string) $row->posted_period_code;
                $byPeriod[$postedPeriod] ??= $emptyPeriod($postedPeriod);
                $byPeriod[$postedPeriod]['confirmed_posted_bytes'] += $bytes;
                $byPeriod[$postedPeriod]['confirmed_amount'] = bcadd(
                    $byPeriod[$postedPeriod]['confirmed_amount'],
                    (string) $row->net_partner_amount,
                    4
                );
                $totalConfirmedPostedBytes += $bytes;
            }
        }

        ksort($byPeriod);

        if (! $spansMonthBoundary) {
            $classification = self::CLASSIFICATION_SINGLE_PERIOD;
            $measurementBasis = 'SINGLE_PERIOD_MEASURED';
        } elseif (count($measuredPeriods) >= 2) {
            $classification = self::CLASSIFICATION_CROSS_MONTH_MEASURED_SPLIT;
            $measurementBasis = 'INTERIM_AND_STOP_MEASURED_SPLIT';
        } else {
            // Session spanned month-end without an interim measurement before boundary:
            // never fabricate synthetic pre-boundary confirmed postings.
            $classification = self::CLASSIFICATION_CROSS_MONTH_STOP_OBSERVED_UNSPLIT;
            $measurementBasis = 'OBSERVATION_TIMESTAMP_NO_SYNTHETIC_SPLIT';
        }

        return [
            'roaming_session_id' => (int) $session->id,
            'partner_id' => (int) $session->partner_id,
            'network_id' => (int) $session->network_id,
            'started_at_utc' => (string) $session->started_at_utc,
            'stopped_at_utc' => $session->stopped_at_utc !== null ? (string) $session->stopped_at_utc : null,
            'start_period_code' => (string) $startPeriod->period_code,
            'stop_period_code' => (string) $stopPeriod->period_code,
            'spans_month_boundary' => $spansMonthBoundary,
            'classification' => $classification,
            'measurement_basis' => $measurementBasis,
            'estimated_unconfirmed_pre_boundary_bytes' => null,
            'total_accepted_bytes' => $totalAcceptedBytes,
            'total_confirmed_posted_bytes' => $totalConfirmedPostedBytes,
            'reconciled_without_loss_or_duplication' => $totalAcceptedBytes === $totalConfirmedPostedBytes,
            'period_allocations' => array_values($byPeriod),
        ];
    }

    /**
     * Handle late accepted usage whose observation period already has an ARCHIVED partner statement.
     * Creates a single idempotent linked adjustment in the target OPEN period without mutating the archive (19.7, 19.8).
     *
     * @return array{adjustment_id: int, origin_statement_id: int, target_open_period_id: int, delta_amount: string, currency_code: string, duplicate_prevented: bool}
     */
    public function reconcileLateAcceptedUsageAfterArchival(
        int $acceptedUsageId,
        int $targetOpenPeriodId,
        int $actorUserId,
        ?string $explanationText = null,
    ): array {
        return DB::transaction(function () use ($acceptedUsageId, $targetOpenPeriodId, $actorUserId, $explanationText): array {
            $usage = DB::table('accepted_usage_records')->where('id', $acceptedUsageId)->lockForUpdate()->first();
            if (! $usage) {
                throw new DomainException('Accepted usage record not found.');
            }

            $existing = DB::table('statement_adjustments')->where('idempotency_key', 'late-usage:'.$acceptedUsageId)->sharedLock()->first();
            $entitlementId = $this->billing->processAcceptedUsage($acceptedUsageId, $targetOpenPeriodId, $actorUserId, $explanationText);
            $adjustment = DB::table('statement_adjustments')->where('idempotency_key', 'late-usage:'.$acceptedUsageId)->sharedLock()->first();
            if ($entitlementId === null || ! $adjustment || (int) $adjustment->linked_entitlement_id !== $entitlementId) {
                throw new DomainException('No confirmed monetary posting to link for this accepted usage.');
            }

            return [
                'adjustment_id' => (int) $adjustment->id,
                'origin_statement_id' => (int) $adjustment->origin_statement_id,
                'target_open_period_id' => (int) $adjustment->target_open_period_id,
                'delta_amount' => (string) $adjustment->delta_amount,
                'currency_code' => (string) $adjustment->currency_code,
                'duplicate_prevented' => $existing !== null,
            ];
        }, 3);
    }
}
