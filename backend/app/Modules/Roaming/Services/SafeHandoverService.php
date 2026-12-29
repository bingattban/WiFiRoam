<?php

declare(strict_types=1);

namespace App\Modules\Roaming\Services;

use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SafeHandoverService
{
    public function __construct(
        private readonly SessionStateMachine $stateMachine,
        private readonly QuotaRoamingEngine $roaming,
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

    /**
     * Correlate CoA Disconnect response (ACK / NAK / TIMEOUT) with session state atomically.
     * Disconnect ACK alone NEVER releases quota or closes the session — verified Accounting Stop is required (A21, 13.5).
     * Canonical lock order: vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions -> coa_requests.
     *
     * @return array{coa_status: string, session_state: string, quota_released: bool, reason_code: string}
     */
    public function recordDisconnectResult(int $coaRequestId, string $outcome, ?string $reasonCode = null, ?string $attemptUuid = null): array
    {
        $normalized = strtoupper($outcome);
        if (! in_array($normalized, ['ACK', 'NAK', 'TIMEOUT'], true)) {
            throw new DomainException("Unsupported CoA disconnect outcome: {$outcome}");
        }

        return DB::transaction(function () use ($coaRequestId, $normalized, $reasonCode, $attemptUuid): array {
            $coaMeta = DB::table('coa_requests')
                ->where('id', $coaRequestId)
                ->select('id', 'roaming_session_id')
                ->first();
            if (! $coaMeta) {
                throw new DomainException('CoA disconnect request not found.');
            }

            $sessionMeta = DB::table('roaming_sessions')
                ->where('id', $coaMeta->roaming_session_id)
                ->select('id', 'voucher_id', 'reservation_id')
                ->first();
            if (! $sessionMeta) {
                throw new DomainException('Linked roaming session not found.');
            }

            // Acquire locks in canonical deadlock-free order matching QuotaRoamingEngine
            DB::table('vouchers')->where('id', $sessionMeta->voucher_id)->lockForUpdate()->first();
            DB::table('voucher_quotas')->where('voucher_id', $sessionMeta->voucher_id)->lockForUpdate()->first();
            DB::table('quota_reservations')->where('id', $sessionMeta->reservation_id)->lockForUpdate()->first();
            $session = DB::table('roaming_sessions')->where('id', $sessionMeta->id)->lockForUpdate()->first();
            $coa = DB::table('coa_requests')->where('id', $coaRequestId)->lockForUpdate()->first();

            if (! $coa) {
                throw new DomainException('CoA disconnect request not found.');
            }
            if (! $session) {
                throw new DomainException('Linked roaming session not found.');
            }

            // Fence a delayed result from an expired/reclaimed attempt and make
            // terminal responses immutable. Legacy internal callbacks can only
            // resolve a still-unclaimed request.
            if ($coa->status !== 'PENDING' || $coa->dispatch_attempt_uuid !== $attemptUuid) {
                return [
                    'coa_status' => (string) $coa->status,
                    'session_state' => (string) $session->state,
                    'quota_released' => false,
                    'reason_code' => 'DISCONNECT_RESULT_NOT_CURRENT',
                ];
            }

            $nowUtc = Carbon::now('UTC');
            DB::table('coa_requests')->where('id', $coaRequestId)->update([
                'status' => $normalized,
                'reason_code' => $reasonCode ?? $coa->reason_code,
                'responded_at_utc' => $nowUtc,
                'dispatch_lease_until_utc' => null,
            ]);

            if ($this->stateMachine->isTerminal((string) $session->state)) {
                return [
                    'coa_status' => $normalized,
                    'session_state' => (string) $session->state,
                    'quota_released' => false,
                    'reason_code' => 'SESSION_ALREADY_CLOSED',
                ];
            }

            if ($normalized === 'ACK') {
                // ACK alone is NOT reliable final counter evidence: keep waiting for Accounting Stop
                return [
                    'coa_status' => 'ACK',
                    'session_state' => (string) $session->state,
                    'quota_released' => false,
                    'reason_code' => 'AWAITING_ACCOUNTING_STOP',
                ];
            }

            // NAK or TIMEOUT: disconnect failed — conservatively lock reservation as UNCERTAIN (A22)
            if ((string) $session->state !== SessionStateMachine::STATE_UNCERTAIN) {
                $this->roaming->markSessionUncertain(
                    (int) $session->id,
                    $reasonCode ?? ('COA_DISCONNECT_'.$normalized),
                );
            }

            return [
                'coa_status' => $normalized,
                'session_state' => SessionStateMachine::STATE_UNCERTAIN,
                'quota_released' => false,
                'reason_code' => 'DISCONNECT_FAILED_LOCKED_UNCERTAIN',
            ];
        }, 3);
    }
}
