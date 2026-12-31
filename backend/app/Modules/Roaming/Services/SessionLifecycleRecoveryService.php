<?php

declare(strict_types=1);

namespace App\Modules\Roaming\Services;

use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SessionLifecycleRecoveryService
{
    public function __construct(
        private readonly SessionStateMachine $stateMachine,
        private readonly QuotaRoamingEngine $roaming,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Issue an approved administrative disconnect request for an active or stale session (Phase 13.6).
     *
     * @return array{session_id: int, coa_request_id: int, session_state: string, status: string}
     */
    public function requestAdministrativeDisconnect(int $sessionId, int $actorUserId, string $reasonCode): array
    {
        return DB::transaction(function () use ($sessionId, $actorUserId, $reasonCode): array {
            $meta = DB::table('roaming_sessions')
                ->where('id', $sessionId)
                ->select('id', 'voucher_id', 'reservation_id')
                ->first();
            if (! $meta) {
                throw new DomainException('Roaming session not found.');
            }

            // Acquire locks in canonical deadlock-free order matching QuotaRoamingEngine & UsageAccountingEngine.
            DB::table('vouchers')->where('id', $meta->voucher_id)->lockForUpdate()->first();
            DB::table('voucher_quotas')->where('voucher_id', $meta->voucher_id)->lockForUpdate()->first();
            DB::table('quota_reservations')->where('id', $meta->reservation_id)->lockForUpdate()->first();
            $session = DB::table('roaming_sessions')->where('id', $sessionId)->lockForUpdate()->first();
            if (! $session) {
                throw new DomainException('Roaming session not found.');
            }

            if (! in_array((string) $session->state, [SessionStateMachine::STATE_ACTIVE, SessionStateMachine::STATE_STALE], true)) {
                throw new DomainException("Session in state {$session->state} cannot be administratively disconnected.");
            }

            $coaRequestId = DB::table('coa_requests')->insertGetId([
                'roaming_session_id' => $session->id,
                'router_id' => $session->router_id,
                'request_type' => 'DISCONNECT',
                'status' => 'PENDING',
                'reason_code' => $reasonCode,
                'created_at_utc' => Carbon::now('UTC'),
            ]);

            $this->stateMachine->transition(
                sessionId: (int) $session->id,
                toState: SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                reasonCode: $reasonCode,
                evidence: ['coa_request_id' => $coaRequestId, 'source' => 'ADMIN_DISCONNECT'],
                actorUserId: $actorUserId,
            );

            $this->audit->record(
                action: 'session.admin_disconnect_requested',
                actorUserId: $actorUserId,
                partnerId: (int) $session->partner_id,
                targetType: 'roaming_session',
                targetId: (string) $session->id,
                reasonCode: $reasonCode,
                metadata: ['coa_request_id' => $coaRequestId],
            );

            return [
                'session_id' => (int) $session->id,
                'coa_request_id' => $coaRequestId,
                'session_state' => SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                'status' => 'PENDING',
            ];
        }, 3);
    }

    /**
     * Scheduled sweep for expired and stale sessions (Phase 13.6, A09, A22).
     * Never releases unconfirmed reservations; locks prolonged stale/unconfirmed sessions as UNCERTAIN.
     *
     * @return array{marked_stale: int, locked_uncertain: int}
     */
    public function sweepExpiredAndStaleSessions(
        int $staleThresholdSeconds = 900,
        int $uncertainThresholdSeconds = 1800,
    ): array {
        $nowUtc = Carbon::now('UTC');
        $staleCutoff = $nowUtc->copy()->subSeconds($staleThresholdSeconds)->format('Y-m-d H:i:s.u');
        $uncertainCutoff = $nowUtc->copy()->subSeconds($uncertainThresholdSeconds)->format('Y-m-d H:i:s.u');

        $markedStale = 0;
        $lockedUncertain = 0;

        // 1. Transition ACTIVE sessions past stale threshold or voucher expiry to STALE
        DB::table('roaming_sessions')
            ->join('vouchers', 'roaming_sessions.voucher_id', '=', 'vouchers.id')
            ->where('roaming_sessions.state', SessionStateMachine::STATE_ACTIVE)
            ->where(function ($query) use ($staleCutoff, $nowUtc): void {
                $query
                    ->where(function ($staleQuery) use ($staleCutoff): void {
                        $staleQuery->where('roaming_sessions.last_interim_at_utc', '<=', $staleCutoff)
                            ->orWhere(function ($nullInterim) use ($staleCutoff): void {
                                $nullInterim->whereNull('roaming_sessions.last_interim_at_utc')
                                    ->where('roaming_sessions.started_at_utc', '<=', $staleCutoff);
                            });
                    })
                    ->orWhere(function ($q) use ($nowUtc): void {
                        $q->whereNotNull('vouchers.expires_at_utc')
                            ->where('vouchers.expires_at_utc', '<=', $nowUtc->format('Y-m-d H:i:s.u'));
                    });
            })
            ->select('roaming_sessions.id', 'roaming_sessions.voucher_id')
            ->chunkById(200, function ($candidates) use ($nowUtc, $staleCutoff, &$markedStale): void {
                foreach ($candidates as $candidate) {
                    $changed = DB::transaction(function () use ($candidate, $nowUtc, $staleCutoff): bool {
                        // Recheck eligibility under locks; an Interim or extension may have won the race.
                        $voucher = DB::table('vouchers')->where('id', $candidate->voucher_id)->lockForUpdate()->first();
                        $fresh = DB::table('roaming_sessions')->where('id', $candidate->id)->lockForUpdate()->first();
                        if (! $voucher || ! $fresh || (string) $fresh->state !== SessionStateMachine::STATE_ACTIVE) {
                            return false;
                        }
                        $isExpired = $voucher->expires_at_utc !== null
                            && $nowUtc->greaterThanOrEqualTo(Carbon::parse($voucher->expires_at_utc, 'UTC'));
                        $lastActivity = $fresh->last_interim_at_utc ?? $fresh->started_at_utc;
                        if (! $isExpired && Carbon::parse($lastActivity, 'UTC')->greaterThan(Carbon::parse($staleCutoff, 'UTC'))) {
                            return false;
                        }

                        $this->stateMachine->transition(
                            sessionId: (int) $fresh->id,
                            toState: SessionStateMachine::STATE_STALE,
                            reasonCode: $isExpired ? 'SESSION_EXPIRED_UNCONFIRMED' : 'STALE_INTERIM_TIMEOUT',
                            evidence: ['last_activity_utc' => $lastActivity],
                        );

                        return true;
                    }, 3);
                    if ($changed) {
                        $markedStale++;
                    }
                }
            }, 'roaming_sessions.id', 'id');

        // 2. Escalate prolonged STALE/disconnecting sessions; recheck under canonical locks.
        DB::table('roaming_sessions')
            ->whereIn('state', [SessionStateMachine::STATE_STALE, SessionStateMachine::STATE_DISCONNECT_REQUESTED])
            ->where(function ($query) use ($uncertainCutoff): void {
                $query->where('last_interim_at_utc', '<=', $uncertainCutoff)
                    ->orWhere(function ($nullInterim) use ($uncertainCutoff): void {
                        $nullInterim->whereNull('last_interim_at_utc')
                            ->where('started_at_utc', '<=', $uncertainCutoff);
                    });
            })
            ->select('id')
            ->chunkById(200, function ($sessions) use ($uncertainCutoff, &$lockedUncertain): void {
                foreach ($sessions as $session) {
                    if ($this->roaming->markSessionUncertain((int) $session->id, 'STALE_SESSION_LOCKED_UNCERTAIN', $uncertainCutoff)) {
                        $lockedUncertain++;
                    }
                }
            });

        return [
            'marked_stale' => $markedStale,
            'locked_uncertain' => $lockedUncertain,
        ];
    }

    /**
     * Reconcile a trusted, complete inventory of active sessions captured on the router.
     * Read-back absence is not final usage evidence: retain the unused quota as UNCERTAIN.
     * Callers performing real remote I/O must supply its capture timestamp, not completion time.
     *
     * @param  list<mixed>  $reportedActiveAcctSessionIds
     * @return array{confirmed_active: int, locked_uncertain: int}
     */
    public function reconcileDeviceReturn(
        int $routerId,
        array $reportedActiveAcctSessionIds,
        ?int $actorUserId = null,
        ?Carbon $snapshotAtUtc = null,
    ): array {
        $validatedSessionIds = [];
        foreach ($reportedActiveAcctSessionIds as $id) {
            if (! is_string($id) || $id === '' || trim($id) !== $id || strlen($id) > 96
                || preg_match('/[\x00-\x1f\x7f]/', $id) === 1) {
                throw new DomainException('Invalid session identity in router inventory.');
            }
            $validatedSessionIds[] = $id;
        }
        $snapshotAtUtc = ($snapshotAtUtc ?? Carbon::now('UTC'))->copy()->utc();
        if ($snapshotAtUtc->greaterThan(Carbon::now('UTC'))) {
            throw new DomainException('Router inventory capture time cannot be in the future.');
        }
        $cutoff = $snapshotAtUtc->format('Y-m-d H:i:s.u');
        $reportedLookup = array_flip($validatedSessionIds);
        $states = [
            SessionStateMachine::STATE_ACTIVE,
            SessionStateMachine::STATE_DISCONNECT_REQUESTED,
            SessionStateMachine::STATE_STALE,
        ];
        $confirmedActive = 0;
        $lockedUncertain = 0;

        DB::table('roaming_sessions')
            ->where('router_id', $routerId)
            ->whereIn('state', $states)
            ->where('started_at_utc', '<=', $cutoff)
            ->select('id', 'voucher_id', 'reservation_id')
            ->chunkById(200, function ($sessions) use ($routerId, $states, $snapshotAtUtc, $cutoff, $reportedLookup, $actorUserId, &$confirmedActive, &$lockedUncertain): void {
                foreach ($sessions as $candidate) {
                    $outcome = DB::transaction(function () use ($candidate, $routerId, $states, $snapshotAtUtc, $cutoff, $reportedLookup, $actorUserId): ?string {
                        $voucher = DB::table('vouchers')->where('id', $candidate->voucher_id)->lockForUpdate()->first();
                        DB::table('voucher_quotas')->where('voucher_id', $candidate->voucher_id)->lockForUpdate()->first();
                        $reservation = DB::table('quota_reservations')->where('id', $candidate->reservation_id)->lockForUpdate()->first();
                        $session = DB::table('roaming_sessions')->where('id', $candidate->id)->lockForUpdate()->first();

                        if (! $voucher || ! $reservation || ! $session
                            || (int) $session->router_id !== $routerId
                            || ! in_array((string) $session->state, $states, true)
                            || Carbon::parse($session->started_at_utc, 'UTC')->greaterThan($snapshotAtUtc)
                            || Carbon::parse($session->last_interim_at_utc ?? $session->started_at_utc, 'UTC')->greaterThan($snapshotAtUtc)) {
                            return null;
                        }

                        // A stale inventory cannot supersede a state transition
                        // or accounting observation recorded after its capture.
                        $latest = DB::table('session_state_transitions')->where('roaming_session_id', $session->id)
                            ->orderByDesc('id')->lockForUpdate()->first(['transitioned_at_utc']);
                        if ($latest && Carbon::parse($latest->transitioned_at_utc, 'UTC')->greaterThan($snapshotAtUtc)) {
                            return null;
                        }

                        $evidence = [
                            'router_id' => $routerId,
                            'acct_session_id' => (string) $session->acct_session_id,
                            'snapshot_at_utc' => $cutoff,
                        ];

                        if (array_key_exists((string) $session->acct_session_id, $reportedLookup)) {
                            // Positive read-back does not cancel a pending disconnect,
                            // resurrect an expired voucher, or unlock an uncertain grant.
                            $unexpired = (string) $voucher->status === 'ACTIVE'
                                && ($voucher->expires_at_utc === null
                                    || Carbon::now('UTC')->lessThan(Carbon::parse($voucher->expires_at_utc, 'UTC')));
                            if (! $unexpired || (string) $reservation->state !== 'ACTIVE') {
                                return null;
                            }
                            if ((string) $session->state === SessionStateMachine::STATE_STALE) {
                                $this->stateMachine->transition(
                                    sessionId: (int) $session->id,
                                    toState: SessionStateMachine::STATE_ACTIVE,
                                    reasonCode: 'DEVICE_RETURN_CONFIRMED_ACTIVE',
                                    evidence: $evidence,
                                    actorUserId: $actorUserId,
                                );

                                return 'CONFIRMED_ACTIVE';
                            }

                            return (string) $session->state === SessionStateMachine::STATE_ACTIVE ? 'CONFIRMED_ACTIVE' : null;
                        }

                        return $this->roaming->markSessionUncertain(
                            (int) $session->id,
                            'DEVICE_RETURN_MISSING_SESSION',
                            extraEvidence: $evidence,
                        ) ? 'LOCKED_UNCERTAIN' : null;
                    }, 3);

                    if ($outcome === 'CONFIRMED_ACTIVE') {
                        $confirmedActive++;
                    } elseif ($outcome === 'LOCKED_UNCERTAIN') {
                        $lockedUncertain++;
                    }
                }
            });

        return [
            'confirmed_active' => $confirmedActive,
            'locked_uncertain' => $lockedUncertain,
        ];
    }
}
