<?php

declare(strict_types=1);

namespace App\Modules\Roaming\Services;

use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SessionStateMachine
{
    public const STATE_PENDING_AUTH = 'PENDING_AUTH';

    public const STATE_ACTIVE = 'ACTIVE';

    public const STATE_DISCONNECT_REQUESTED = 'DISCONNECT_REQUESTED';

    public const STATE_STALE = 'STALE';

    public const STATE_UNCERTAIN = 'UNCERTAIN';

    public const STATE_CLOSED_VERIFIED = 'CLOSED_VERIFIED';

    public const STATE_CLOSED_RECONCILED = 'CLOSED_RECONCILED';

    /** @var array<string, list<string>> */
    private const ALLOWED_TRANSITIONS = [
        self::STATE_PENDING_AUTH => [
            self::STATE_ACTIVE,
            self::STATE_CLOSED_VERIFIED,
            self::STATE_UNCERTAIN,
        ],
        self::STATE_ACTIVE => [
            self::STATE_DISCONNECT_REQUESTED,
            self::STATE_STALE,
            self::STATE_UNCERTAIN,
            self::STATE_CLOSED_VERIFIED,
        ],
        self::STATE_DISCONNECT_REQUESTED => [
            self::STATE_CLOSED_VERIFIED,
            self::STATE_UNCERTAIN,
            self::STATE_STALE,
        ],
        self::STATE_STALE => [
            self::STATE_ACTIVE,
            self::STATE_DISCONNECT_REQUESTED,
            self::STATE_UNCERTAIN,
            self::STATE_CLOSED_VERIFIED,
        ],
        self::STATE_UNCERTAIN => [
            self::STATE_CLOSED_VERIFIED,
            self::STATE_CLOSED_RECONCILED,
        ],
        self::STATE_CLOSED_VERIFIED => [],
        self::STATE_CLOSED_RECONCILED => [],
    ];

    public function canTransition(?string $fromState, string $toState): bool
    {
        if ($fromState === null) {
            return in_array($toState, [self::STATE_PENDING_AUTH, self::STATE_ACTIVE], true);
        }

        return in_array($toState, self::ALLOWED_TRANSITIONS[$fromState] ?? [], true);
    }

    public function isTerminal(string $state): bool
    {
        return in_array($state, [self::STATE_CLOSED_VERIFIED, self::STATE_CLOSED_RECONCILED], true);
    }

    /**
     * Record initial persisted state for a newly created roaming session.
     *
     * @param  array<string, mixed>  $evidence
     */
    public function recordInitial(
        int $sessionId,
        string $initialState,
        string $reservationState,
        string $reasonCode,
        array $evidence = [],
        ?int $actorUserId = null,
    ): void {
        if (! $this->canTransition(null, $initialState)) {
            throw new DomainException("Invalid initial session state: {$initialState}");
        }

        DB::table('session_state_transitions')->insert([
            'roaming_session_id' => $sessionId,
            'from_state' => null,
            'to_state' => $initialState,
            'reservation_state' => $reservationState,
            'reason_code' => $reasonCode,
            'evidence_json' => $evidence === [] ? null : json_encode($evidence),
            'actor_user_id' => $actorUserId,
            'transitioned_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    /**
     * Validate and persist a state transition on an existing roaming session.
     *
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>  $extraSessionColumns
     */
    public function transition(
        int $sessionId,
        string $toState,
        string $reasonCode,
        array $evidence = [],
        ?int $actorUserId = null,
        array $extraSessionColumns = [],
        ?string $overrideReservationState = null,
    ): void {
        $session = DB::table('roaming_sessions')->where('id', $sessionId)->lockForUpdate()->first();
        if (! $session) {
            throw new DomainException('Roaming session not found.');
        }

        $fromState = (string) $session->state;
        if (! $this->canTransition($fromState, $toState)) {
            throw new DomainException("Illegal session state transition from {$fromState} to {$toState}.");
        }

        $reservationState = $overrideReservationState;
        if ($reservationState === null) {
            $reservation = DB::table('quota_reservations')->where('id', $session->reservation_id)->first();
            $reservationState = $reservation ? (string) $reservation->state : 'UNKNOWN';
        }

        DB::table('roaming_sessions')->where('id', $sessionId)->update(array_merge(
            $extraSessionColumns,
            ['state' => $toState],
        ));

        DB::table('session_state_transitions')->insert([
            'roaming_session_id' => $sessionId,
            'from_state' => $fromState,
            'to_state' => $toState,
            'reservation_state' => $reservationState,
            'reason_code' => $reasonCode,
            'evidence_json' => $evidence === [] ? null : json_encode($evidence),
            'actor_user_id' => $actorUserId,
            'transitioned_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }
}
