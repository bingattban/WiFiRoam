<?php

declare(strict_types=1);

namespace App\Modules\Roaming\Services;

use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Request-side handover coordination, independent of quota and disconnect-result processing. */
final class HandoverRequestService
{
    public function __construct(
        private readonly SessionStateMachine $stateMachine,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Request safe handover from a prior active session to a target router (Phase 13.5, A21).
     * Never grants target access until prior session closure and quota settlement are verified.
     * Canonical lock order: vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions.
     *
     * @return array{
     *   status: string,
     *   can_authorize_target: bool,
     *   reason_code: string,
     *   prior_session_id?: int,
     *   coa_request_id?: int
     * }
     */
    public function initiateHandover(int $voucherId, int $targetRouterId, ?int $actorUserId = null): array
    {
        return DB::transaction(function () use ($voucherId, $targetRouterId, $actorUserId): array {
            // Canonical lock order matching QuotaRoamingEngine::authorize()
            DB::table('vouchers')->where('id', $voucherId)->lockForUpdate()->first();
            DB::table('voucher_quotas')->where('voucher_id', $voucherId)->lockForUpdate()->first();

            $existingReservation = DB::table('quota_reservations')
                ->where('voucher_id', $voucherId)
                ->whereIn('state', ['ACTIVE', 'UNCERTAIN'])
                ->lockForUpdate()
                ->first();

            if (! $existingReservation) {
                return [
                    'status' => 'READY_FOR_AUTHORIZE',
                    'can_authorize_target' => true,
                    'reason_code' => 'NO_PRIOR_ACTIVE_SESSION',
                ];
            }

            $priorSession = DB::table('roaming_sessions')
                ->where('reservation_id', $existingReservation->id)
                ->lockForUpdate()
                ->first();

            if (! $priorSession) {
                return [
                    'status' => 'REJECTED_UNCERTAIN',
                    'can_authorize_target' => false,
                    'reason_code' => 'UNCERTAIN_RESERVATION_LOCKED',
                ];
            }

            if ((string) $existingReservation->state === 'UNCERTAIN' || (string) $priorSession->state === SessionStateMachine::STATE_UNCERTAIN) {
                return [
                    'status' => 'REJECTED_UNCERTAIN',
                    'can_authorize_target' => false,
                    'reason_code' => 'UNCERTAIN_RESERVATION_LOCKED',
                    'prior_session_id' => (int) $priorSession->id,
                ];
            }

            if ((string) $priorSession->state === SessionStateMachine::STATE_DISCONNECT_REQUESTED) {
                return [
                    'status' => 'DISCONNECT_REQUESTED',
                    'can_authorize_target' => false,
                    'reason_code' => 'AWAITING_VERIFIED_CLOSURE',
                    'prior_session_id' => (int) $priorSession->id,
                ];
            }

            $sourceRouter = DB::table('routers')->where('id', $priorSession->router_id)->first();
            $supportsCoa = $sourceRouter !== null && (int) $sourceRouter->coa_port > 0;

            if (! $supportsCoa) {
                return [
                    'status' => 'REJECTED_ACTIVE_SESSION',
                    'can_authorize_target' => false,
                    'reason_code' => 'GLOBAL_SINGLE_SESSION_CONFLICT',
                    'prior_session_id' => (int) $priorSession->id,
                ];
            }

            $reason = 'HANDOVER_TO_ROUTER_'.$targetRouterId;
            $coaRequestId = DB::table('coa_requests')->insertGetId([
                'roaming_session_id' => $priorSession->id,
                'router_id' => $priorSession->router_id,
                'request_type' => 'DISCONNECT',
                'status' => 'PENDING',
                'reason_code' => $reason,
                'created_at_utc' => Carbon::now('UTC'),
            ]);

            $this->stateMachine->transition(
                sessionId: (int) $priorSession->id,
                toState: SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                reasonCode: $reason,
                evidence: [
                    'coa_request_id' => $coaRequestId,
                    'target_router_id' => $targetRouterId,
                ],
                actorUserId: $actorUserId,
            );

            $this->audit->record(
                action: 'session.handover_disconnect_requested',
                actorUserId: $actorUserId,
                partnerId: (int) $priorSession->partner_id,
                targetType: 'roaming_session',
                targetId: (string) $priorSession->id,
                reasonCode: $reason,
                metadata: [
                    'coa_request_id' => $coaRequestId,
                    'target_router_id' => $targetRouterId,
                ],
            );

            return [
                'status' => 'DISCONNECT_REQUESTED',
                'can_authorize_target' => false,
                'reason_code' => 'AWAITING_VERIFIED_CLOSURE',
                'prior_session_id' => (int) $priorSession->id,
                'coa_request_id' => $coaRequestId,
            ];
        }, 3);
    }
}
