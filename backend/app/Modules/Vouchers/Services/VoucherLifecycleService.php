<?php

declare(strict_types=1);

namespace App\Modules\Vouchers\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Roaming\Services\SessionStateMachine;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class VoucherLifecycleService
{
    /** @var list<string> */
    public const TERMINAL_STATES = ['CANCELLED', 'EXHAUSTED', 'EXPIRED', 'REFUNDED'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ?SessionStateMachine $stateMachine = null,
    ) {}

    /**
     * Transition voucher operational status (SUSPENDED, CANCELLED/REVOKED, EXPIRED, ACTIVE/SOLD reactivation)
     * without ever resetting immutable first-use activated_at_utc / expires_at_utc (Phase 11.4, A16, A18).
     * Keeps active FreeRADIUS/roaming sessions consistent by queueing CoA disconnect on suspension/revocation/expiration.
     *
     * @return array{
     *     id: int,
     *     uuid: string,
     *     previous_status: string,
     *     status: string,
     *     activated_at_utc: ?string,
     *     expires_at_utc: ?string,
     *     coa_disconnect_request_id: ?int
     * }
     */
    public function transitionStatus(
        int $voucherId,
        string $targetStatus,
        int $actorUserId,
        string $reasonCode,
        ?string $actorRole = null,
        ?Request $request = null,
    ): array {
        $normalizedTarget = strtoupper(trim($targetStatus));
        // Map approved REVOKED alias to canonical CANCELLED state without introducing conflicting states
        if ($normalizedTarget === 'REVOKED') {
            $normalizedTarget = 'CANCELLED';
        }

        return DB::transaction(function () use ($voucherId, $normalizedTarget, $actorUserId, $reasonCode, $actorRole, $request): array {
            // Canonical lock order: vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions
            $voucher = DB::table('vouchers')->where('id', $voucherId)->lockForUpdate()->first();
            if (! $voucher) {
                throw new DomainException('Voucher not found.');
            }

            $current = (string) $voucher->status;
            if (in_array($current, self::TERMINAL_STATES, true)) {
                throw new DomainException("Voucher in terminal state {$current} cannot be transitioned.");
            }

            $allowed = match ($normalizedTarget) {
                'SUSPENDED' => in_array($current, ['GENERATED', 'SOLD', 'ACTIVE'], true),
                'CANCELLED' => in_array($current, ['GENERATED', 'SOLD', 'ACTIVE', 'SUSPENDED'], true),
                'EXPIRED' => in_array($current, ['SOLD', 'ACTIVE', 'SUSPENDED'], true),
                'REACTIVATE' => $current === 'SUSPENDED',
                default => false,
            };

            if (! $allowed) {
                throw new DomainException("Invalid voucher status transition from {$current} to {$normalizedTarget}.");
            }

            $nowUtc = Carbon::now('UTC');
            $resolvedStatus = $normalizedTarget;
            if ($normalizedTarget === 'REACTIVATE') {
                // Continuous validity check: if calendar expiry already elapsed while suspended, expire instead of reactivating
                if ($voucher->expires_at_utc !== null && $nowUtc->greaterThanOrEqualTo(Carbon::parse($voucher->expires_at_utc, 'UTC'))) {
                    $resolvedStatus = 'EXPIRED';
                } elseif ($voucher->activated_at_utc !== null) {
                    // Restore to ACTIVE if previously activated, SOLD if sold/allocated, else GENERATED — never activate on reactivation
                    $resolvedStatus = 'ACTIVE';
                } elseif ($voucher->sold_at_utc !== null
                    || ($voucher->customer_allocated_at_utc ?? null) !== null
                    || DB::table('customer_card_purchases')->where('voucher_id', $voucherId)->exists()) {
                    $resolvedStatus = 'SOLD';
                } else {
                    $resolvedStatus = 'GENERATED';
                }
            }

            DB::table('vouchers')->where('id', $voucherId)->update([
                'status' => $resolvedStatus,
                'updated_at' => $nowUtc,
            ]);

            $coaDisconnectRequestId = null;
            if (in_array($resolvedStatus, ['SUSPENDED', 'CANCELLED', 'EXPIRED'], true)) {
                $coaDisconnectRequestId = $this->queueCoaDisconnectIfActive(
                    voucherId: $voucherId,
                    resolvedStatus: $resolvedStatus,
                    reasonCode: $reasonCode,
                    actorUserId: $actorUserId,
                    nowUtc: $nowUtc,
                );
            }

            $this->audit->record(
                action: 'voucher.status_changed',
                actorUserId: $actorUserId,
                actorRole: $actorRole,
                partnerId: null,
                targetType: 'voucher',
                targetId: (string) $voucherId,
                reasonCode: $reasonCode,
                metadata: [
                    'previous_status' => $current,
                    'new_status' => $resolvedStatus,
                    'coa_disconnect_request_id' => $coaDisconnectRequestId,
                ],
                request: $request,
            );

            return [
                'id' => (int) $voucher->id,
                'uuid' => (string) $voucher->uuid,
                'previous_status' => $current,
                'status' => $resolvedStatus,
                'activated_at_utc' => $voucher->activated_at_utc ? (string) $voucher->activated_at_utc : null,
                'expires_at_utc' => $voucher->expires_at_utc ? (string) $voucher->expires_at_utc : null,
                'coa_disconnect_request_id' => $coaDisconnectRequestId,
            ];
        });
    }

    /**
     * Keep active FreeRADIUS sessions consistent when a voucher is suspended, revoked/cancelled, or expired
     * by queueing a CoA Disconnect-Request and transitioning the active session to DISCONNECT_REQUESTED.
     */
    private function queueCoaDisconnectIfActive(
        int $voucherId,
        string $resolvedStatus,
        string $reasonCode,
        int $actorUserId,
        Carbon $nowUtc,
    ): ?int {
        DB::table('voucher_quotas')->where('voucher_id', $voucherId)->lockForUpdate()->first();

        $activeReservation = DB::table('quota_reservations')
            ->where('voucher_id', $voucherId)
            ->where('state', 'ACTIVE')
            ->lockForUpdate()
            ->first();

        if (! $activeReservation) {
            return null;
        }

        $activeSession = DB::table('roaming_sessions')
            ->where('reservation_id', $activeReservation->id)
            ->lockForUpdate()
            ->first();

        if (! $activeSession || ! in_array((string) $activeSession->state, [
            SessionStateMachine::STATE_ACTIVE,
            SessionStateMachine::STATE_STALE,
        ], true)) {
            return null;
        }

        $disconnectReason = substr('VOUCHER_'.$resolvedStatus.'_'.$reasonCode, 0, 64);

        $coaRequestId = DB::table('coa_requests')->insertGetId([
            'roaming_session_id' => $activeSession->id,
            'router_id' => $activeSession->router_id,
            'request_type' => 'DISCONNECT',
            'status' => 'PENDING',
            'reason_code' => $disconnectReason,
            'created_at_utc' => $nowUtc,
        ]);

        $stateMachine = $this->stateMachine ?? app(SessionStateMachine::class);
        $stateMachine->transition(
            sessionId: (int) $activeSession->id,
            toState: SessionStateMachine::STATE_DISCONNECT_REQUESTED,
            reasonCode: $disconnectReason,
            evidence: [
                'coa_request_id' => $coaRequestId,
                'voucher_status' => $resolvedStatus,
            ],
            actorUserId: $actorUserId,
        );

        return $coaRequestId;
    }
}
