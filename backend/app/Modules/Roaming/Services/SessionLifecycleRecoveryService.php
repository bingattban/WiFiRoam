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
        $activeCandidates = DB::table('roaming_sessions')
            ->join('vouchers', 'roaming_sessions.voucher_id', '=', 'vouchers.id')
            ->where('roaming_sessions.state', SessionStateMachine::STATE_ACTIVE)
            ->where(function ($query) use ($staleCutoff, $nowUtc): void {
                $query
                    ->whereRaw('COALESCE(roaming_sessions.last_interim_at_utc, roaming_sessions.started_at_utc) <= ?', [$staleCutoff])
                    ->orWhere(function ($q) use ($nowUtc): void {
                        $q->whereNotNull('vouchers.expires_at_utc')
                            ->where('vouchers.expires_at_utc', '<=', $nowUtc->format('Y-m-d H:i:s.u'));
                    });
            })
            ->select(
                'roaming_sessions.id',
                'roaming_sessions.last_interim_at_utc',
                'roaming_sessions.started_at_utc',
                'vouchers.expires_at_utc',
            )
            ->get();

        foreach ($activeCandidates as $candidate) {
            $isExpired = $candidate->expires_at_utc !== null
                && $nowUtc->greaterThanOrEqualTo(Carbon::parse($candidate->expires_at_utc, 'UTC'));
            $reason = $isExpired ? 'SESSION_EXPIRED_UNCONFIRMED' : 'STALE_INTERIM_TIMEOUT';

            DB::transaction(function () use ($candidate, $reason): void {
                $fresh = DB::table('roaming_sessions')->where('id', $candidate->id)->lockForUpdate()->first();
                if ($fresh && (string) $fresh->state === SessionStateMachine::STATE_ACTIVE) {
                    $this->stateMachine->transition(
                        sessionId: (int) $candidate->id,
                        toState: SessionStateMachine::STATE_STALE,
                        reasonCode: $reason,
                        evidence: ['last_activity_utc' => $candidate->last_interim_at_utc ?? $candidate->started_at_utc],
                    );
                }
            }, 3);
            $markedStale++;
        }

        // 2. Escalate STALE or DISCONNECT_REQUESTED sessions past uncertain cutoff to UNCERTAIN (locks quota conservatively)
        $uncertainCandidates = DB::table('roaming_sessions')
            ->whereIn('state', [SessionStateMachine::STATE_STALE, SessionStateMachine::STATE_DISCONNECT_REQUESTED])
            ->whereRaw('COALESCE(last_interim_at_utc, started_at_utc) <= ?', [$uncertainCutoff])
            ->pluck('id');

        foreach ($uncertainCandidates as $sessionId) {
            $this->roaming->markSessionUncertain((int) $sessionId, 'STALE_SESSION_LOCKED_UNCERTAIN');
            $lockedUncertain++;
        }

        return [
            'marked_stale' => $markedStale,
            'locked_uncertain' => $lockedUncertain,
        ];
    }

    /**
     * Reconcile router state upon device return after connectivity loss or reboot (Phase 13.6, A22).
     * Compares actual active sessions on the router instead of assuming old grants ended cleanly.
     *
     * @param  list<string>  $reportedActiveAcctSessionIds
     * @return array{confirmed_active: int, locked_uncertain: int}
     */
    public function reconcileDeviceReturn(
        int $routerId,
        array $reportedActiveAcctSessionIds,
        ?int $actorUserId = null,
    ): array {
        $reportedLookup = array_flip($reportedActiveAcctSessionIds);
        $openSessions = DB::table('roaming_sessions')
            ->where('router_id', $routerId)
            ->whereIn('state', [
                SessionStateMachine::STATE_ACTIVE,
                SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                SessionStateMachine::STATE_STALE,
            ])
            ->get();

        $confirmedActive = 0;
        $lockedUncertain = 0;

        foreach ($openSessions as $session) {
            $acctId = (string) $session->acct_session_id;

            if (array_key_exists($acctId, $reportedLookup)) {
                if ((string) $session->state === SessionStateMachine::STATE_STALE) {
                    DB::transaction(function () use ($session, $actorUserId): void {
                        $this->stateMachine->transition(
                            sessionId: (int) $session->id,
                            toState: SessionStateMachine::STATE_ACTIVE,
                            reasonCode: 'DEVICE_RETURN_CONFIRMED_ACTIVE',
                            evidence: ['router_id' => (int) $session->router_id, 'acct_session_id' => (string) $session->acct_session_id],
                            actorUserId: $actorUserId,
                        );
                    }, 3);
                }
                $confirmedActive++;
            } else {
                // Session is missing on returned device: retain uncertain reservation instead of releasing quota
                $this->roaming->markSessionUncertain((int) $session->id, 'DEVICE_RETURN_MISSING_SESSION');
                $lockedUncertain++;
            }
        }

        return [
            'confirmed_active' => $confirmedActive,
            'locked_uncertain' => $lockedUncertain,
        ];
    }
}
