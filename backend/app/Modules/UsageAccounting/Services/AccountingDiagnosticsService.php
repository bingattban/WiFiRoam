<?php

declare(strict_types=1);

namespace App\Modules\UsageAccounting\Services;

use App\Modules\Roaming\Services\SessionStateMachine;
use Illuminate\Support\Facades\DB;

final class AccountingDiagnosticsService
{
    /**
     * Aggregate accepted usage by network within optional partner/network/time bounds (Phase 14.8).
     *
     * @return array{
     *   scope: string,
     *   total_accepted_bytes: int,
     *   total_accepted_seconds: int,
     *   accepted_records_count: int,
     *   by_network: list<array<string, mixed>>
     * }
     */
    public function networkUsageMetrics(
        ?int $partnerId = null,
        ?int $networkId = null,
        ?string $fromUtc = null,
        ?string $toUtc = null,
    ): array {
        $query = DB::table('accepted_usage_records')
            ->join('networks', 'accepted_usage_records.network_id', '=', 'networks.id');

        if ($partnerId !== null) {
            $query->where('accepted_usage_records.partner_id', $partnerId);
        }

        if ($networkId !== null) {
            $query->where('accepted_usage_records.network_id', $networkId);
        }

        if ($fromUtc !== null) {
            $query->where('accepted_usage_records.observed_at_utc', '>=', $fromUtc);
        }

        if ($toUtc !== null) {
            $query->where('accepted_usage_records.observed_at_utc', '<=', $toUtc);
        }

        $rows = $query
            ->groupBy('accepted_usage_records.network_id', 'accepted_usage_records.partner_id', 'networks.code', 'networks.name')
            ->selectRaw('
                accepted_usage_records.network_id,
                accepted_usage_records.partner_id,
                networks.code AS network_code,
                networks.name AS network_name,
                COUNT(accepted_usage_records.id) AS accepted_records_count,
                COALESCE(SUM(accepted_usage_records.delta_bytes), 0) AS total_accepted_bytes,
                COALESCE(SUM(accepted_usage_records.delta_seconds), 0) AS total_accepted_seconds
            ')
            ->orderBy('accepted_usage_records.network_id')
            ->get();

        $byNetwork = [];
        $totalBytes = 0;
        $totalSeconds = 0;
        $totalRecords = 0;

        foreach ($rows as $row) {
            $bytes = (int) $row->total_accepted_bytes;
            $seconds = (int) $row->total_accepted_seconds;
            $count = (int) $row->accepted_records_count;

            $totalBytes += $bytes;
            $totalSeconds += $seconds;
            $totalRecords += $count;

            $byNetwork[] = [
                'network_id' => (int) $row->network_id,
                'partner_id' => (int) $row->partner_id,
                'network_code' => (string) $row->network_code,
                'network_name' => (string) $row->network_name,
                'accepted_records_count' => $count,
                'total_accepted_bytes' => $bytes,
                'total_accepted_seconds' => $seconds,
            ];
        }

        return [
            'scope' => 'ACCEPTED_USAGE_ONLY',
            'total_accepted_bytes' => $totalBytes,
            'total_accepted_seconds' => $totalSeconds,
            'accepted_records_count' => $totalRecords,
            'by_network' => $byNetwork,
        ];
    }

    /**
     * Reconcile accepted usage against quota ledger and surface reviewable anomalies/missing reports (Phase 14.8, A14, A37, A39).
     * Exposes reason and review state only — never guilt or automatic financial approval.
     *
     * @return array<string, mixed>
     */
    public function diagnostics(?int $partnerId = null, ?int $networkId = null): array
    {
        $acceptedQuery = DB::table('accepted_usage_records');
        if ($partnerId !== null) {
            $acceptedQuery->where('partner_id', $partnerId);
        }
        if ($networkId !== null) {
            $acceptedQuery->where('network_id', $networkId);
        }
        $acceptedBytes = (int) $acceptedQuery->sum('delta_bytes');

        $ledgerQuery = DB::table('quota_ledger_entries')
            ->join('roaming_sessions', 'quota_ledger_entries.reservation_id', '=', 'roaming_sessions.reservation_id')
            ->where('quota_ledger_entries.entry_type', 'CONSUME_DELTA');

        if ($partnerId !== null) {
            $ledgerQuery->where('roaming_sessions.partner_id', $partnerId);
        }
        if ($networkId !== null) {
            $ledgerQuery->where('roaming_sessions.network_id', $networkId);
        }

        $ledgerConsumedBytes = (int) $ledgerQuery
            ->selectRaw('COALESCE(SUM(ABS(quota_ledger_entries.bytes_delta)), 0) AS consumed')
            ->value('consumed');

        $discrepancyBytes = $acceptedBytes - $ledgerConsumedBytes;

        $anomalyQuery = DB::table('raw_accounting_observations')
            ->join('routers', 'raw_accounting_observations.router_id', '=', 'routers.id')
            ->where(function ($q): void {
                $q->whereNotNull('raw_accounting_observations.anomaly_flag')
                    ->orWhereIn('raw_accounting_observations.processing_status', [
                        'QUARANTINED_CONFLICT',
                        'ORPHAN',
                        'LATE_AFTER_CLOSE',
                        'LATE_CORRECTION_ACCEPTED',
                        'LATE_OVERAGE_QUARANTINED',
                    ]);
            });

        if ($partnerId !== null) {
            $anomalyQuery->where('routers.partner_id', $partnerId);
        }
        if ($networkId !== null) {
            $anomalyQuery->where('routers.network_id', $networkId);
        }

        $anomalies = [];
        foreach ($anomalyQuery->select(
            'raw_accounting_observations.receipt_uuid',
            'raw_accounting_observations.router_id',
            'routers.nas_identifier',
            'raw_accounting_observations.roaming_session_id',
            'raw_accounting_observations.status_type',
            'raw_accounting_observations.anomaly_flag',
            'raw_accounting_observations.processing_status',
            'raw_accounting_observations.received_at_utc',
        )->orderByDesc('raw_accounting_observations.id')->limit(100)->get() as $row) {
            $anomalies[] = [
                'receipt_uuid' => $row->receipt_uuid ? (string) $row->receipt_uuid : null,
                'router_id' => (int) $row->router_id,
                'nas_identifier' => (string) $row->nas_identifier,
                'roaming_session_id' => $row->roaming_session_id !== null ? (int) $row->roaming_session_id : null,
                'status_type' => (string) $row->status_type,
                'reason_code' => $row->anomaly_flag ? (string) $row->anomaly_flag : (string) $row->processing_status,
                'processing_status' => (string) $row->processing_status,
                'review_state' => 'NEEDS_REVIEW',
                'automatic_financial_approval' => false,
                'received_at_utc' => (string) $row->received_at_utc,
            ];
        }

        $missingReportsQuery = DB::table('roaming_sessions')
            ->whereIn('state', [SessionStateMachine::STATE_STALE, SessionStateMachine::STATE_UNCERTAIN]);

        if ($partnerId !== null) {
            $missingReportsQuery->where('partner_id', $partnerId);
        }
        if ($networkId !== null) {
            $missingReportsQuery->where('network_id', $networkId);
        }

        $unresolvedSessions = [];
        foreach ($missingReportsQuery->select(
            'id',
            'session_uuid',
            'partner_id',
            'network_id',
            'router_id',
            'state',
            'terminate_cause',
            'started_at_utc',
            'last_interim_at_utc',
        )->orderByDesc('id')->limit(100)->get() as $s) {
            $unresolvedSessions[] = [
                'session_id' => (int) $s->id,
                'session_uuid' => (string) $s->session_uuid,
                'partner_id' => (int) $s->partner_id,
                'network_id' => (int) $s->network_id,
                'router_id' => (int) $s->router_id,
                'state' => (string) $s->state,
                'reason_code' => $s->terminate_cause ? (string) $s->terminate_cause : 'MISSING_STOP_OR_STALE',
                'review_state' => 'NEEDS_REVIEW',
                'automatic_financial_approval' => false,
                'started_at_utc' => (string) $s->started_at_utc,
                'last_interim_at_utc' => $s->last_interim_at_utc ? (string) $s->last_interim_at_utc : null,
            ];
        }

        $outboxPending = DB::table('outbox_events')
            ->where('event_type', 'usage.accepted.v1')
            ->where('status', 'PENDING')
            ->count();

        $outboxProcessed = DB::table('outbox_events')
            ->where('event_type', 'usage.accepted.v1')
            ->where('status', 'PROCESSED')
            ->count();

        return [
            'reconciliation' => [
                'accepted_usage_bytes' => $acceptedBytes,
                'quota_ledger_consumed_bytes' => $ledgerConsumedBytes,
                'discrepancy_bytes' => $discrepancyBytes,
                'is_consistent' => $discrepancyBytes === 0,
            ],
            'suspicious_observations' => $anomalies,
            'unresolved_sessions' => $unresolvedSessions,
            'outbox' => [
                'event_type' => 'usage.accepted.v1',
                'pending_count' => $outboxPending,
                'processed_count' => $outboxProcessed,
            ],
            'governance_note' => 'Anomalies and unresolved sessions require human review and do not imply fault or trigger automatic financial approval.',
        ];
    }
}
