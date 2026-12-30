<?php

declare(strict_types=1);

namespace App\Modules\UsageAccounting\Services;

use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Roaming\Services\SessionStateMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class UsageAccountingEngine
{
    private const SESSION_STATUS_TYPES = ['Start', 'Interim-Update', 'Stop'];

    private const NAS_LIFECYCLE_STATUS_TYPES = ['Accounting-On', 'Accounting-Off'];

    public function __construct(
        private readonly SessionStateMachine $stateMachine,
        private readonly CounterNormalizer $normalizer,
        private readonly QuotaRoamingEngine $roaming,
    ) {}

    /**
     * Ingest RADIUS Start / Interim-Update / Stop and NAS lifecycle events idempotently with 64-bit delta math (A19, A23, Phase 14.1-14.9, File 006).
     * Canonical ingestion lock order: router -> vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions.
     *
     * @return array{
     *   accepted: bool,
     *   deduplicated: bool,
     *   delta_bytes: int,
     *   anomaly_flag: ?string,
     *   receipt_uuid?: ?string,
     *   processing_status?: string
     * }
     */
    public function ingest(
        string $nasIdentifier,
        string $acctSessionId,
        string $statusType,
        int $inputOctets,
        int $inputGigawords,
        int $outputOctets,
        int $outputGigawords,
        int $sessionTimeSeconds = 0,
        ?string $classToken = null,
        ?string $terminateCause = null,
        ?string $eventTimestampUtc = null,
        ?string $nasSourceIp = null,
        ?int $acctDelayTimeSeconds = null,
    ): array {
        $isSessionEvent = in_array($statusType, self::SESSION_STATUS_TYPES, true);
        $isNasLifecycle = in_array($statusType, self::NAS_LIFECYCLE_STATUS_TYPES, true);

        if ((! $isSessionEvent && ! $isNasLifecycle) || $sessionTimeSeconds < 0 || $sessionTimeSeconds >= CounterNormalizer::UINT32_MODULO
            || ! $this->validIdentity($nasIdentifier, 64)
            || (! $this->validIdentity($acctSessionId, 96) && ($isSessionEvent || $acctSessionId !== ''))
            || ($classToken !== null && $classToken !== '' && (! $this->validIdentity($classToken, 128) || str_contains($classToken, '|')))
            || ($terminateCause !== null && (strlen($terminateCause) > 64 || preg_match('/[\x00-\x1f\x7f]/', $terminateCause) === 1))
            || ($acctDelayTimeSeconds !== null && ($acctDelayTimeSeconds < 0 || $acctDelayTimeSeconds >= CounterNormalizer::UINT32_MODULO))) {
            return [
                'accepted' => false,
                'deduplicated' => false,
                'delta_bytes' => 0,
                'anomaly_flag' => 'MALFORMED_PACKET',
                'receipt_uuid' => null,
                'processing_status' => 'REJECTED_MALFORMED',
            ];
        }

        try {
            $normalized = $this->normalizer->normalize(
                $inputOctets,
                $inputGigawords,
                $outputOctets,
                $outputGigawords,
            );
        } catch (InvalidArgumentException) {
            return [
                'accepted' => false,
                'deduplicated' => false,
                'delta_bytes' => 0,
                'anomaly_flag' => 'MALFORMED_PACKET',
                'receipt_uuid' => null,
                'processing_status' => 'REJECTED_MALFORMED',
            ];
        }

        $router = DB::table('routers')->where('nas_identifier', $nasIdentifier)->first();
        if (! $router || (string) $router->nas_identifier !== $nasIdentifier) {
            return [
                'accepted' => false,
                'deduplicated' => false,
                'delta_bytes' => 0,
                'anomaly_flag' => 'UNKNOWN_NAS',
                'receipt_uuid' => null,
                'processing_status' => 'REJECTED_UNKNOWN_NAS',
            ];
        }

        if ($nasSourceIp !== null && $nasSourceIp !== '' && (string) $router->nas_vpn_ip !== $nasSourceIp) {
            return [
                'accepted' => false,
                'deduplicated' => false,
                'delta_bytes' => 0,
                'anomaly_flag' => 'NAS_IDENTITY_MISMATCH',
                'receipt_uuid' => null,
                'processing_status' => 'REJECTED_NAS_IDENTITY_MISMATCH',
            ];
        }

        $in64 = $normalized['input_octets_64'];
        $out64 = $normalized['output_octets_64'];
        $reportedTotal = $normalized['total_octets_64'];
        try {
            $parsedEventTime = $eventTimestampUtc !== null
                ? Carbon::parse($eventTimestampUtc, 'UTC')->utc()->format('Y-m-d H:i:s.u')
                : null;
        } catch (InvalidArgumentException) {
            return [
                'accepted' => false,
                'deduplicated' => false,
                'delta_bytes' => 0,
                'anomaly_flag' => 'MALFORMED_PACKET',
                'receipt_uuid' => null,
                'processing_status' => 'REJECTED_MALFORMED',
            ];
        }

        $dedupHash = hash('sha256', implode('|', [
            $router->id,
            $classToken ?? '',
            $acctSessionId,
            $statusType,
            $in64,
            $out64,
            $sessionTimeSeconds,
        ]));

        // A later reboot carries the same zero counters/status. Include trusted
        // event time where supplied so distinct boots are not mistaken for replays.
        if ($isNasLifecycle) {
            // Delay describes transmission, not a stable boot identity. Without
            // a NAS event timestamp, preserve each observation and hold safely.
            $dedupHash = hash('sha256', $dedupHash.'|'.($parsedEventTime ?? Str::uuid()->toString()));
        }

        // Handle NAS lifecycle events (Accounting-On / Accounting-Off) without deducting quota (Phase 14.1, 14.2)
        if ($isNasLifecycle) {
            return DB::transaction(function () use ($router, $dedupHash, $acctSessionId, $statusType, $parsedEventTime, $acctDelayTimeSeconds): array {
                // Serialize lifecycle receipts from the same NAS; receipt and
                // uncertainty transitions must commit together.
                if (! $this->lockRouterIdentity($router)) {
                    return $this->identityMismatchResult();
                }
                $existing = DB::table('raw_accounting_observations')->where('dedup_hash', $dedupHash)->lockForUpdate()->first();
                if ($existing) {
                    return $this->duplicateResult($existing);
                }

                $receiptUuid = Str::uuid()->toString();
                $latestEventTime = DB::table('raw_accounting_observations')
                    ->where('router_id', $router->id)
                    ->whereIn('status_type', self::NAS_LIFECYCLE_STATUS_TYPES)
                    ->where('processing_status', 'NAS_LIFECYCLE')
                    ->max('event_timestamp_utc');
                $unknownTime = $parsedEventTime === null || $parsedEventTime > now('UTC')->addMinutes(5)->format('Y-m-d H:i:s.u');
                $lateEvent = ! $unknownTime && is_string($latestEventTime) && $parsedEventTime < $latestEventTime;
                $anomaly = $unknownTime ? 'NAS_EVENT_TIME_UNVERIFIED' : ($lateEvent ? 'LATE_NAS_LIFECYCLE' : null);
                $processingStatus = $anomaly === null ? 'NAS_LIFECYCLE' : 'QUARANTINED_CONFLICT';

                DB::table('raw_accounting_observations')->insert([
                    'receipt_uuid' => $receiptUuid,
                    'dedup_hash' => $dedupHash,
                    'router_id' => $router->id,
                    'roaming_session_id' => null,
                    'acct_session_id' => $acctSessionId !== '' ? $acctSessionId : null,
                    'status_type' => $statusType,
                    'input_octets_64' => 0,
                    'output_octets_64' => 0,
                    'session_time_seconds' => 0,
                    'anomaly_flag' => $anomaly,
                    'event_timestamp_utc' => $parsedEventTime,
                    'acct_delay_time_seconds' => $acctDelayTimeSeconds,
                    'processing_status' => $processingStatus,
                    'received_at_utc' => now('UTC'),
                ]);

                // Conservatively lock any open sessions on this router as UNCERTAIN (A22: never assume zero usage on reboot)
                $openSessions = DB::table('roaming_sessions')
                    ->where('router_id', $router->id)
                    ->whereIn('state', [
                        SessionStateMachine::STATE_ACTIVE,
                        SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                        SessionStateMachine::STATE_STALE,
                    ])
                    ->orderBy('voucher_id');

                // A late, dated lifecycle packet cannot invalidate a newer boot's sessions.
                // Unknown/skewed time provides no safe cutoff; hold rather than release.
                if (! $unknownTime) {
                    // RADIUS Event-Timestamp is second-resolution. Hold sessions
                    // in that same second when their order cannot be established.
                    $cutoff = Carbon::parse($parsedEventTime, 'UTC')->endOfSecond()->format('Y-m-d H:i:s.u');
                    $openSessions->where('started_at_utc', '<=', $cutoff);
                }

                foreach ($openSessions->pluck('id') as $openId) {
                    $this->roaming->markSessionUncertain((int) $openId, 'NAS_LIFECYCLE_'.strtoupper(str_replace('-', '_', $statusType)));
                }

                return [
                    'accepted' => true,
                    'deduplicated' => false,
                    'delta_bytes' => 0,
                    'anomaly_flag' => $anomaly,
                    'receipt_uuid' => $receiptUuid,
                    'processing_status' => $processingStatus,
                ];
            }, 3);
        }

        return DB::transaction(function () use (
            $router,
            $acctSessionId,
            $statusType,
            $in64,
            $out64,
            $reportedTotal,
            $sessionTimeSeconds,
            $classToken,
            $terminateCause,
            $parsedEventTime,
            $acctDelayTimeSeconds,
            $dedupHash,
        ): array {
            // Match the NAS-first order in authorization and lifecycle handling.
            // This prevents another grant reusing the session ID between lookup and Stop.
            if (! $this->lockRouterIdentity($router)) {
                return $this->identityMismatchResult();
            }
            $existingRaw = DB::table('raw_accounting_observations')->where('dedup_hash', $dedupHash)->first();
            if ($existingRaw) {
                return $this->duplicateResult($existingRaw);
            }

            $receiptUuid = Str::uuid()->toString();
            $candidateQuery = DB::table('roaming_sessions')->where('router_id', $router->id);
            if ($classToken !== null && $classToken !== '') {
                $candidateQuery->where('class_token', $classToken)->whereRaw('BINARY class_token = ?', [$classToken]);
            } else {
                // Include terminal sessions: a delayed Stop may belong to an earlier
                // grant with the same NAS session ID. Never prefer the newest row.
                $candidateQuery->where('acct_session_id', $acctSessionId)->whereRaw('BINARY acct_session_id = ?', [$acctSessionId]);
                if ($acctSessionId === '') {
                    $candidateQuery->whereRaw('1 = 0');
                }
            }
            $candidates = $candidateQuery->select('id', 'voucher_id', 'reservation_id', 'acct_session_id')->limit(2)->get();
            $candidateMeta = $candidates->count() === 1 ? $candidates->first() : null;

            // Class is an exact grant identifier, not permission to replace
            // the NAS session ID supplied in Access-Request (RFC 2866 §5.5).
            $classMismatch = $candidateMeta !== null && (string) $candidateMeta->acct_session_id !== $acctSessionId;
            if (! $candidateMeta || $classMismatch) {
                $ambiguous = $candidates->count() > 1;
                $anomaly = $classMismatch ? 'CLASS_SESSION_ID_MISMATCH' : ($ambiguous ? 'AMBIGUOUS_SESSION_ID' : 'ORPHAN_SESSION');
                $processingStatus = $ambiguous || $classMismatch ? 'QUARANTINED_CONFLICT' : 'ORPHAN';
                DB::table('raw_accounting_observations')->insert([
                    'receipt_uuid' => $receiptUuid,
                    'dedup_hash' => $dedupHash,
                    'router_id' => $router->id,
                    'roaming_session_id' => null,
                    'acct_session_id' => $acctSessionId,
                    'status_type' => $statusType,
                    'input_octets_64' => $in64,
                    'output_octets_64' => $out64,
                    'session_time_seconds' => $sessionTimeSeconds,
                    'anomaly_flag' => $anomaly,
                    'event_timestamp_utc' => $parsedEventTime,
                    'acct_delay_time_seconds' => $acctDelayTimeSeconds,
                    'processing_status' => $processingStatus,
                    'received_at_utc' => now('UTC'),
                ]);

                return [
                    'accepted' => false,
                    'deduplicated' => false,
                    'delta_bytes' => 0,
                    'anomaly_flag' => $anomaly,
                    'receipt_uuid' => $receiptUuid,
                    'processing_status' => $processingStatus,
                ];
            }

            // Canonical InnoDB lock order matching QuotaRoamingEngine:
            // vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions
            $voucher = DB::table('vouchers')->where('id', $candidateMeta->voucher_id)->lockForUpdate()->first();
            $quota = DB::table('voucher_quotas')->where('voucher_id', $candidateMeta->voucher_id)->lockForUpdate()->first();
            $reservation = DB::table('quota_reservations')->where('id', $candidateMeta->reservation_id)->lockForUpdate()->first();
            $session = DB::table('roaming_sessions')->where('id', $candidateMeta->id)->lockForUpdate()->first();

            // The first lookup may reflect a pre-lock transaction snapshot.
            // Re-read using a locking current read after serializing this voucher.
            $existingRaw = DB::table('raw_accounting_observations')->where('dedup_hash', $dedupHash)->lockForUpdate()->first();
            if ($existingRaw) {
                return $this->duplicateResult($existingRaw);
            }

            $nowUtc = Carbon::now('UTC');
            $deltaCalc = $this->normalizer->computeDelta($reportedTotal, (int) $session->last_accepted_octets);
            $deltaBytes = $deltaCalc['delta_bytes'];
            $anomaly = $deltaCalc['anomaly_flag'];
            $deltaSeconds = max(0, $sessionTimeSeconds - (int) $session->last_accepted_seconds);
            // Aggregate bytes alone cannot detect a reset in just one direction.
            // Only accepted observations may be used as a monotonic baseline.
            $previousCounters = DB::table('raw_accounting_observations')
                ->where('roaming_session_id', $session->id)
                ->whereIn('processing_status', ['ACCEPTED', 'LATE_CORRECTION_ACCEPTED'])
                ->orderByDesc('id')->lockForUpdate()->first(['input_octets_64', 'output_octets_64']);
            if ($sessionTimeSeconds < (int) $session->last_accepted_seconds
                || ($previousCounters && ($in64 < (int) $previousCounters->input_octets_64
                    || $out64 < (int) $previousCounters->output_octets_64))) {
                $anomaly = 'ANOMALY_COUNTER_REGRESSION';
            }

            // Guard against reopening or double-releasing an already-closed session/reservation (Phase 12.4, 13.4)
            $alreadyClosed = $this->stateMachine->isTerminal((string) $session->state)
                || in_array((string) $reservation->state, ['RELEASED_VERIFIED', 'RECONCILED_CONSERVATIVE'], true);

            // File 006: Distinguish duplicate/zero-byte late packets from valid monotonic late additional usage
            if ($alreadyClosed) {
                $isValidLateAdditionalUsage = ($deltaBytes > 0 || $deltaSeconds > 0) && $anomaly === null;

                if (! $isValidLateAdditionalUsage) {
                    DB::table('raw_accounting_observations')->insert([
                        'receipt_uuid' => $receiptUuid,
                        'dedup_hash' => $dedupHash,
                        'router_id' => $router->id,
                        'roaming_session_id' => $session->id,
                        'acct_session_id' => $acctSessionId,
                        'status_type' => $statusType,
                        'input_octets_64' => $in64,
                        'output_octets_64' => $out64,
                        'session_time_seconds' => $sessionTimeSeconds,
                        'anomaly_flag' => 'LATE_AFTER_CLOSE',
                        'event_timestamp_utc' => $parsedEventTime,
                        'acct_delay_time_seconds' => $acctDelayTimeSeconds,
                        'processing_status' => 'LATE_AFTER_CLOSE',
                        'received_at_utc' => $nowUtc,
                    ]);

                    return [
                        'accepted' => true,
                        'deduplicated' => true,
                        'delta_bytes' => 0,
                        'anomaly_flag' => 'LATE_AFTER_CLOSE',
                        'receipt_uuid' => $receiptUuid,
                        'processing_status' => 'LATE_AFTER_CLOSE',
                    ];
                }

                // Valid monotonic late-after-close usage: process confirmed delta via accepted_usage_records + outbox
                // WITHOUT reopening the closed session or double-releasing the reservation
                // A newer NAS may already hold the released allowance. Its
                // outstanding grant is immutable until verified closure: never
                // spend those bytes/seconds again to settle an older observation.
                $maxAllowedLateBytes = max(0, (int) $quota->total_bytes_granted - (int) $quota->confirmed_bytes_consumed
                    - (int) $quota->active_bytes_reserved - (int) $quota->uncertain_bytes_locked);
                $maxAllowedLateSeconds = max(0, (int) $quota->total_seconds_granted - (int) $quota->confirmed_seconds_consumed
                    - (int) $quota->active_seconds_reserved - (int) $quota->uncertain_seconds_locked);

                if ($deltaBytes > $maxAllowedLateBytes || $deltaSeconds > $maxAllowedLateSeconds) {
                    DB::table('raw_accounting_observations')->insert([
                        'receipt_uuid' => $receiptUuid,
                        'dedup_hash' => $dedupHash,
                        'router_id' => $router->id,
                        'roaming_session_id' => $session->id,
                        'acct_session_id' => $acctSessionId,
                        'status_type' => $statusType,
                        'input_octets_64' => $in64,
                        'output_octets_64' => $out64,
                        'session_time_seconds' => $sessionTimeSeconds,
                        'anomaly_flag' => 'LATE_AFTER_CLOSE_OVERAGE',
                        'event_timestamp_utc' => $parsedEventTime,
                        'acct_delay_time_seconds' => $acctDelayTimeSeconds,
                        'processing_status' => 'LATE_OVERAGE_QUARANTINED',
                        'received_at_utc' => $nowUtc,
                    ]);

                    return [
                        'accepted' => true,
                        'deduplicated' => false,
                        'delta_bytes' => 0,
                        'anomaly_flag' => 'LATE_AFTER_CLOSE_OVERAGE',
                        'receipt_uuid' => $receiptUuid,
                        'processing_status' => 'LATE_OVERAGE_QUARANTINED',
                    ];
                }

                // Only persist a correction when its full delta fits; otherwise
                // the raw receipt remains visible for explicit reconciliation.
                $effectiveLateBytes = $deltaBytes;
                $effectiveLateSeconds = $deltaSeconds;
                $rawId = DB::table('raw_accounting_observations')->insertGetId([
                    'receipt_uuid' => $receiptUuid,
                    'dedup_hash' => $dedupHash,
                    'router_id' => $router->id,
                    'roaming_session_id' => $session->id,
                    'acct_session_id' => $acctSessionId,
                    'status_type' => $statusType,
                    'input_octets_64' => $in64,
                    'output_octets_64' => $out64,
                    'session_time_seconds' => $sessionTimeSeconds,
                    'anomaly_flag' => 'LATE_AFTER_CLOSE_CORRECTION',
                    'event_timestamp_utc' => $parsedEventTime,
                    'acct_delay_time_seconds' => $acctDelayTimeSeconds,
                    'processing_status' => 'LATE_CORRECTION_ACCEPTED',
                    'received_at_utc' => $nowUtc,
                ]);

                $usageId = DB::table('accepted_usage_records')->insertGetId([
                    'idempotency_key' => 'obs:'.$rawId,
                    'raw_observation_id' => $rawId,
                    'roaming_session_id' => $session->id,
                    'voucher_id' => $session->voucher_id,
                    'partner_id' => $session->partner_id,
                    'network_id' => $session->network_id,
                    'router_id' => $session->router_id,
                    'delta_bytes' => $effectiveLateBytes,
                    'delta_seconds' => $effectiveLateSeconds,
                    'observed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                ]);

                DB::table('quota_ledger_entries')->insert([
                    'voucher_id' => $session->voucher_id,
                    'reservation_id' => $reservation->id,
                    'entry_type' => 'CONSUME_DELTA',
                    'bytes_delta' => -$effectiveLateBytes,
                    'seconds_delta' => -$effectiveLateSeconds,
                    'reason' => 'LATE_CORRECTION_OBS_'.$rawId.'_'.$statusType,
                    'created_at_utc' => $nowUtc,
                ]);

                DB::table('outbox_events')->insert([
                    'event_uuid' => Str::uuid()->toString(),
                    'event_type' => 'usage.accepted.v1',
                    'billing_voucher_id' => (int) $session->voucher_id,
                    'idempotency_key' => 'usage:'.$usageId,
                    'payload_json' => json_encode([
                        'accepted_usage_id' => $usageId,
                        'voucher_id' => $session->voucher_id,
                        'partner_id' => $session->partner_id,
                        'delta_bytes' => $effectiveLateBytes,
                        'delta_seconds' => $effectiveLateSeconds,
                        'observed_at_utc' => $nowUtc->toIso8601String(),
                        'late_correction' => true,
                    ]),
                    'status' => 'PENDING',
                    'created_at_utc' => $nowUtc,
                ]);

                // Update monotonic counters on closed session without changing its terminal state
                DB::table('roaming_sessions')->where('id', $session->id)->update([
                    'last_accepted_octets' => max((int) $session->last_accepted_octets, $reportedTotal),
                    'last_accepted_seconds' => max((int) $session->last_accepted_seconds, $sessionTimeSeconds),
                ]);

                $newConfirmedBytes = (int) $quota->confirmed_bytes_consumed + $effectiveLateBytes;
                $newConfirmedSeconds = (int) $quota->confirmed_seconds_consumed + $effectiveLateSeconds;

                DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->update([
                    'confirmed_bytes_consumed' => $newConfirmedBytes,
                    'confirmed_seconds_consumed' => $newConfirmedSeconds,
                    'version' => (int) $quota->version + 1,
                    'updated_at' => $nowUtc,
                ]);

                if ($newConfirmedBytes >= (int) $quota->total_bytes_granted || $newConfirmedSeconds >= (int) $quota->total_seconds_granted) {
                    DB::table('vouchers')->where('id', $session->voucher_id)->update([
                        'status' => 'EXHAUSTED',
                        'updated_at' => $nowUtc,
                    ]);
                }

                return [
                    'accepted' => true,
                    'deduplicated' => false,
                    'delta_bytes' => $effectiveLateBytes,
                    'anomaly_flag' => 'LATE_AFTER_CLOSE_CORRECTION',
                    'receipt_uuid' => $receiptUuid,
                    'processing_status' => 'LATE_CORRECTION_ACCEPTED',
                ];
            }

            $isQuarantinedConflict = $anomaly === 'ANOMALY_COUNTER_REGRESSION';
            $processingStatus = $isQuarantinedConflict ? 'QUARANTINED_CONFLICT' : 'ACCEPTED';

            $rawId = DB::table('raw_accounting_observations')->insertGetId([
                'receipt_uuid' => $receiptUuid,
                'dedup_hash' => $dedupHash,
                'router_id' => $router->id,
                'roaming_session_id' => $session->id,
                'acct_session_id' => $acctSessionId,
                'status_type' => $statusType,
                'input_octets_64' => $in64,
                'output_octets_64' => $out64,
                'session_time_seconds' => $sessionTimeSeconds,
                'anomaly_flag' => $anomaly,
                'event_timestamp_utc' => $parsedEventTime,
                'acct_delay_time_seconds' => $acctDelayTimeSeconds,
                'processing_status' => $processingStatus,
                'received_at_utc' => $nowUtc,
            ]);

            // Quarantine delayed/out-of-order/regressing observations without altering confirmed usage (Step 14.4)
            if ($isQuarantinedConflict) {
                if ($statusType === 'Stop' && $reservation->state !== 'UNCERTAIN') {
                    $this->roaming->markSessionUncertain(
                        (int) $session->id,
                        'ACCOUNTING_STOP_COUNTER_REGRESSION',
                        extraEvidence: [
                            'raw_observation_id' => $rawId,
                            'reported_octets' => $reportedTotal,
                            'last_accepted_octets' => (int) $session->last_accepted_octets,
                            'reported_seconds' => $sessionTimeSeconds,
                            'last_accepted_seconds' => (int) $session->last_accepted_seconds,
                        ],
                    );
                }

                return [
                    'accepted' => true,
                    'deduplicated' => false,
                    'delta_bytes' => 0,
                    'anomaly_flag' => 'ANOMALY_COUNTER_REGRESSION',
                    'receipt_uuid' => $receiptUuid,
                    'processing_status' => 'QUARANTINED_CONFLICT',
                ];
            }

            // Clamp delta to remaining granted bytes/seconds so quota check constraint is never violated
            $maxAllowedDelta = max(0, (int) $quota->total_bytes_granted - (int) $quota->confirmed_bytes_consumed);
            $effectiveDelta = min($deltaBytes, $maxAllowedDelta);
            $maxAllowedSeconds = max(0, (int) $quota->total_seconds_granted - (int) $quota->confirmed_seconds_consumed);
            $effectiveDeltaSeconds = min($deltaSeconds, $maxAllowedSeconds);

            if ($effectiveDelta > 0 || $effectiveDeltaSeconds > 0) {
                $usageId = DB::table('accepted_usage_records')->insertGetId([
                    'idempotency_key' => 'obs:'.$rawId,
                    'raw_observation_id' => $rawId,
                    'roaming_session_id' => $session->id,
                    'voucher_id' => $session->voucher_id,
                    'partner_id' => $session->partner_id,
                    'network_id' => $session->network_id,
                    'router_id' => $session->router_id,
                    'delta_bytes' => $effectiveDelta,
                    'delta_seconds' => $effectiveDeltaSeconds,
                    'observed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                ]);

                // Record authoritative quota consumption movement in quota_ledger_entries (Phase 12.3, 12.8)
                DB::table('quota_ledger_entries')->insert([
                    'voucher_id' => $session->voucher_id,
                    'reservation_id' => $reservation->id,
                    'entry_type' => 'CONSUME_DELTA',
                    'bytes_delta' => -$effectiveDelta,
                    'seconds_delta' => -$effectiveDeltaSeconds,
                    'reason' => 'OBS_'.$rawId.'_'.$statusType,
                    'created_at_utc' => $nowUtc,
                ]);

                // Transactional Outbox event for Phase 16+ Billing (ADR-006)
                DB::table('outbox_events')->insert([
                    'event_uuid' => Str::uuid()->toString(),
                    'event_type' => 'usage.accepted.v1',
                    'billing_voucher_id' => (int) $session->voucher_id,
                    'idempotency_key' => 'usage:'.$usageId,
                    'payload_json' => json_encode([
                        'accepted_usage_id' => $usageId,
                        'voucher_id' => $session->voucher_id,
                        'partner_id' => $session->partner_id,
                        'delta_bytes' => $effectiveDelta,
                        'delta_seconds' => $effectiveDeltaSeconds,
                        'observed_at_utc' => $nowUtc->toIso8601String(),
                    ]),
                    'status' => 'PENDING',
                    'created_at_utc' => $nowUtc,
                ]);
            }

            $newConfirmedBytes = (int) $quota->confirmed_bytes_consumed + $effectiveDelta;
            $newConfirmedSeconds = (int) $quota->confirmed_seconds_consumed + $effectiveDeltaSeconds;
            $wasUncertain = $reservation->state === 'UNCERTAIN';

            if ($statusType === 'Stop') {
                $unusedBytesReleased = max(0, (int) $reservation->reserved_bytes - $effectiveDelta);
                $unusedSecondsReleased = max(0, (int) $reservation->reserved_seconds - $effectiveDeltaSeconds);

                DB::table('quota_reservations')->where('id', $reservation->id)->update([
                    'reserved_bytes' => 0,
                    'reserved_seconds' => 0,
                    'state' => 'RELEASED_VERIFIED',
                    'closed_at_utc' => $nowUtc,
                ]);

                $this->stateMachine->transition(
                    sessionId: (int) $session->id,
                    toState: SessionStateMachine::STATE_CLOSED_VERIFIED,
                    reasonCode: 'ACCOUNTING_STOP_VERIFIED',
                    evidence: [
                        'raw_observation_id' => $rawId,
                        'reported_octets' => $reportedTotal,
                        'terminate_cause' => $terminateCause,
                    ],
                    extraSessionColumns: [
                        'last_accepted_octets' => max((int) $session->last_accepted_octets, $reportedTotal),
                        'last_accepted_seconds' => max((int) $session->last_accepted_seconds, $sessionTimeSeconds),
                        'stopped_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                        'terminate_cause' => $terminateCause,
                    ],
                    overrideReservationState: 'RELEASED_VERIFIED',
                );

                DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->update([
                    'confirmed_bytes_consumed' => $newConfirmedBytes,
                    'active_bytes_reserved' => $wasUncertain ? (int) $quota->active_bytes_reserved : max(0, (int) $quota->active_bytes_reserved - (int) $reservation->reserved_bytes),
                    'uncertain_bytes_locked' => $wasUncertain ? max(0, (int) $quota->uncertain_bytes_locked - (int) $reservation->reserved_bytes) : (int) $quota->uncertain_bytes_locked,
                    'confirmed_seconds_consumed' => $newConfirmedSeconds,
                    'active_seconds_reserved' => $wasUncertain ? (int) $quota->active_seconds_reserved : max(0, (int) $quota->active_seconds_reserved - (int) $reservation->reserved_seconds),
                    'uncertain_seconds_locked' => $wasUncertain ? max(0, (int) $quota->uncertain_seconds_locked - (int) $reservation->reserved_seconds) : (int) $quota->uncertain_seconds_locked,
                    'version' => (int) $quota->version + 1,
                    'updated_at' => $nowUtc,
                ]);

                // Record verified release of unused reservation in quota_ledger_entries (Phase 12.4, 12.8)
                DB::table('quota_ledger_entries')->insert([
                    'voucher_id' => $session->voucher_id,
                    'reservation_id' => $reservation->id,
                    'entry_type' => 'RELEASE',
                    'bytes_delta' => $unusedBytesReleased,
                    'seconds_delta' => $unusedSecondsReleased,
                    'reason' => 'STOP_VERIFIED_OBS_'.$rawId,
                    'created_at_utc' => $nowUtc,
                ]);

                if ($newConfirmedBytes >= (int) $quota->total_bytes_granted || $newConfirmedSeconds >= (int) $quota->total_seconds_granted) {
                    DB::table('vouchers')->where('id', $session->voucher_id)->update([
                        'status' => 'EXHAUSTED',
                        'updated_at' => $nowUtc,
                    ]);
                }
            } else {
                // Start / Interim-Update: shrink active or uncertain lock symmetrically without reversing UNCERTAIN state
                $newResBytes = max(0, (int) $reservation->reserved_bytes - $effectiveDelta);
                $newResSeconds = max(0, (int) $reservation->reserved_seconds - $effectiveDeltaSeconds);

                DB::table('quota_reservations')->where('id', $reservation->id)->update([
                    'reserved_bytes' => $newResBytes,
                    'reserved_seconds' => $newResSeconds,
                ]);

                $sessionColumns = [
                    'last_accepted_octets' => max((int) $session->last_accepted_octets, $reportedTotal),
                    'last_accepted_seconds' => max((int) $session->last_accepted_seconds, $sessionTimeSeconds),
                    'last_interim_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                ];

                // If a STALE session receives fresh monotonic accounting while reservation is ACTIVE, recover to ACTIVE
                if (
                    (string) $session->state === SessionStateMachine::STATE_STALE
                    && ! $wasUncertain
                    && $anomaly === null
                    && $statusType === 'Interim-Update'
                    && ($deltaBytes > 0 || $deltaSeconds > 0)
                    && (string) $voucher->status === 'ACTIVE'
                    && ($voucher->expires_at_utc === null || $nowUtc->lessThan(Carbon::parse($voucher->expires_at_utc, 'UTC')))
                ) {
                    $this->stateMachine->transition(
                        sessionId: (int) $session->id,
                        toState: SessionStateMachine::STATE_ACTIVE,
                        reasonCode: 'FRESH_ACCOUNTING_RECOVERED_ACTIVE',
                        evidence: ['raw_observation_id' => $rawId, 'status_type' => $statusType],
                        extraSessionColumns: $sessionColumns,
                    );
                } else {
                    DB::table('roaming_sessions')->where('id', $session->id)->update($sessionColumns);
                }

                DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->update([
                    'confirmed_bytes_consumed' => $newConfirmedBytes,
                    'active_bytes_reserved' => $wasUncertain
                        ? (int) $quota->active_bytes_reserved
                        : max(0, (int) $quota->active_bytes_reserved - $effectiveDelta),
                    'uncertain_bytes_locked' => $wasUncertain
                        ? max(0, (int) $quota->uncertain_bytes_locked - $effectiveDelta)
                        : (int) $quota->uncertain_bytes_locked,
                    'confirmed_seconds_consumed' => $newConfirmedSeconds,
                    'active_seconds_reserved' => $wasUncertain
                        ? (int) $quota->active_seconds_reserved
                        : max(0, (int) $quota->active_seconds_reserved - $effectiveDeltaSeconds),
                    'uncertain_seconds_locked' => $wasUncertain
                        ? max(0, (int) $quota->uncertain_seconds_locked - $effectiveDeltaSeconds)
                        : (int) $quota->uncertain_seconds_locked,
                    'version' => (int) $quota->version + 1,
                    'updated_at' => $nowUtc,
                ]);
            }

            return [
                'accepted' => true,
                'deduplicated' => false,
                'delta_bytes' => $effectiveDelta,
                'anomaly_flag' => $anomaly,
                'receipt_uuid' => $receiptUuid,
                'processing_status' => 'ACCEPTED',
            ];
        }, 3);
    }

    private function validIdentity(string $value, int $maxBytes): bool
    {
        return $value !== '' && trim($value) === $value && strlen($value) <= $maxBytes
            && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1;
    }

    private function lockRouterIdentity(object $router): bool
    {
        $current = DB::table('routers')->where('id', $router->id)->lockForUpdate()->first();

        return $current !== null
            && $current->nas_identifier === $router->nas_identifier
            && $current->nas_vpn_ip === $router->nas_vpn_ip
            && (int) $current->network_id === (int) $router->network_id
            && (int) $current->partner_id === (int) $router->partner_id;
    }

    private function identityMismatchResult(): array
    {
        return [
            'accepted' => false,
            'deduplicated' => false,
            'delta_bytes' => 0,
            'anomaly_flag' => 'NAS_IDENTITY_MISMATCH',
            'receipt_uuid' => null,
            'processing_status' => 'REJECTED_NAS_IDENTITY_MISMATCH',
        ];
    }

    private function duplicateResult(object $existing): array
    {
        // An unassociated, rejected packet must stay rejected on replay.
        $rejected = $existing->processing_status === 'ORPHAN'
            || in_array($existing->anomaly_flag, ['AMBIGUOUS_SESSION_ID', 'CLASS_SESSION_ID_MISMATCH'], true);

        return [
            'accepted' => ! $rejected,
            'deduplicated' => true,
            'delta_bytes' => 0,
            'anomaly_flag' => $rejected ? $existing->anomaly_flag : null,
            'receipt_uuid' => $existing->receipt_uuid ? (string) $existing->receipt_uuid : null,
            'processing_status' => $rejected ? $existing->processing_status : 'DEDUPLICATED',
        ];
    }
}
