<?php

declare(strict_types=1);

namespace App\Modules\Roaming\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Services\RollbackRecoveryService;
use App\Modules\RadiusGateway\Services\MikrotikAttributeMapper;
use App\Modules\Vouchers\Services\FundingEligibilityService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class QuotaRoamingEngine
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FundingEligibilityService $eligibility,
        private readonly SessionStateMachine $stateMachine,
        private readonly MikrotikAttributeMapper $attributeMapper,
    ) {}

    /**
     * Authorize a unified roaming voucher synchronously with MariaDB row locking (A13, A18-A22).
     *
     * @return array{
     *   decision: 'ACCEPT'|'REJECT',
     *   reason_code: string,
     *   reply_attributes?: array{
     *     Session-Timeout: int,
     *     Acct-Interim-Interval: int,
     *     Mikrotik-Total-Limit: int,
     *     Mikrotik-Total-Limit-Gigawords: int,
     *     Mikrotik-Rate-Limit?: string,
     *     Class: string
     *   },
     *   session_id?: int
     * }
     */
    public function authorize(
        string $nasIdentifier,
        string $username,
        string $password,
        string $acctSessionId,
        ?string $callingStationId = null,
        ?string $nasSourceIp = null,
    ): array {
        if (Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY) !== null) {
            $this->audit->record(
                action: 'ROAMING_AUTHORIZE_BLOCKED_RECOVERY_HOLD',
                reasonCode: 'RECOVERY_RECONCILIATION_REQUIRED',
                metadata: [
                    'nas_identifier' => $nasIdentifier,
                    'acct_session_id' => $acctSessionId,
                ],
            );

            return ['decision' => 'REJECT', 'reason_code' => 'RECOVERY_RECONCILIATION_REQUIRED'];
        }

        $router = DB::table('routers')
            ->join('networks', 'routers.network_id', '=', 'networks.id')
            ->join('partners', 'routers.partner_id', '=', 'partners.id')
            ->where('routers.nas_identifier', $nasIdentifier)
            ->select(
                'routers.*',
                'networks.status as network_status',
                'partners.status as partner_status',
            )
            ->first();

        if (! $router || (string) $router->status !== 'ACTIVE') {
            return ['decision' => 'REJECT', 'reason_code' => 'UNKNOWN_OR_INACTIVE_NAS'];
        }

        if ($nasSourceIp !== null && $nasSourceIp !== '' && (string) $router->nas_vpn_ip !== $nasSourceIp) {
            return ['decision' => 'REJECT', 'reason_code' => 'NAS_IDENTITY_MISMATCH'];
        }

        if ((string) $router->network_status !== 'ACTIVE' || (string) $router->partner_status !== 'ACTIVE') {
            return ['decision' => 'REJECT', 'reason_code' => 'NETWORK_OR_PARTNER_SUSPENDED'];
        }

        $lookupHash = VoucherGeneratorService::lookupHash($username);

        return DB::transaction(function () use ($router, $lookupHash, $password, $acctSessionId, $callingStationId): array {
            $voucher = DB::table('vouchers')
                ->where('code_lookup_hash', $lookupHash)
                ->lockForUpdate()
                ->first();

            if (! $voucher) {
                return ['decision' => 'REJECT', 'reason_code' => 'VOUCHER_NOT_FOUND'];
            }

            $eligibilityCheck = $this->eligibility->verifyVoucherEligibility($voucher);
            if (! $eligibilityCheck['eligible']) {
                return ['decision' => 'REJECT', 'reason_code' => $eligibilityCheck['reason_code']];
            }

            // Strict credential mode validation (A13 — no empty-password bypass)
            $storedSecret = Crypt::decryptString((string) $voucher->secret_verifier);
            $mode = (string) $voucher->credential_mode;
            $validCredential = match ($mode) {
                'CODE_ONLY' => ($password === '' || hash_equals($storedSecret, $password)),
                'EQUAL_CREDENTIALS', 'DISTINCT_CREDENTIALS' => ($password !== '' && hash_equals($storedSecret, $password)),
                default => false,
            };

            if (! $validCredential) {
                return ['decision' => 'REJECT', 'reason_code' => 'INVALID_CREDENTIALS'];
            }

            $nowUtc = Carbon::now('UTC');
            if ($voucher->expires_at_utc !== null && $nowUtc->greaterThanOrEqualTo(Carbon::parse($voucher->expires_at_utc, 'UTC'))) {
                DB::table('vouchers')->where('id', $voucher->id)->update(['status' => 'EXPIRED', 'updated_at' => $nowUtc]);

                return ['decision' => 'REJECT', 'reason_code' => 'VOUCHER_EXPIRED'];
            }

            $quota = DB::table('voucher_quotas')->where('voucher_id', $voucher->id)->lockForUpdate()->first();
            if (! $quota) {
                return ['decision' => 'REJECT', 'reason_code' => 'QUOTA_ROW_MISSING'];
            }

            // Check existing active/uncertain reservation BEFORE quota exhaustion check (A21, A22)
            $existingReservation = DB::table('quota_reservations')
                ->where('voucher_id', $voucher->id)
                ->whereIn('state', ['ACTIVE', 'UNCERTAIN'])
                ->first();

            if ($existingReservation) {
                if ($existingReservation->state === 'UNCERTAIN') {
                    return ['decision' => 'REJECT', 'reason_code' => 'UNCERTAIN_RESERVATION_LOCKED'];
                }

                $existingSession = DB::table('roaming_sessions')
                    ->where('reservation_id', $existingReservation->id)
                    ->first();

                if ($existingSession && (string) $existingSession->state === SessionStateMachine::STATE_DISCONNECT_REQUESTED) {
                    return ['decision' => 'REJECT', 'reason_code' => 'HANDOVER_CLOSURE_PENDING'];
                }

                if ($existingSession && (string) $existingSession->state === SessionStateMachine::STATE_STALE) {
                    return ['decision' => 'REJECT', 'reason_code' => 'STALE_SESSION_UNRESOLVED'];
                }

                if (
                    $existingSession
                    && (int) $existingSession->router_id === (int) $router->id
                    && (string) $existingSession->acct_session_id === $acctSessionId
                    && (string) $existingSession->state === SessionStateMachine::STATE_ACTIVE
                    && (int) $existingSession->last_accepted_octets === 0
                ) {
                    $version = DB::table('package_versions')->where('id', $voucher->package_version_id)->first();
                    $expiresAt = $voucher->expires_at_utc
                        ? Carbon::parse($voucher->expires_at_utc, 'UTC')
                        : $nowUtc->copy()->addSeconds((int) $version->validity_duration_seconds);
                    $remainingCalendarSeconds = max(1, (int) $nowUtc->diffInSeconds($expiresAt, false));
                    $sessionTimeout = min((int) $existingReservation->reserved_seconds, $remainingCalendarSeconds);

                    return [
                        'decision' => 'ACCEPT',
                        'reason_code' => 'AUTHORIZED_IDEMPOTENT_RETRY',
                        'session_id' => (int) $existingSession->id,
                        'reply_attributes' => $this->attributeMapper->mapGrant(
                            routerOsGeneration: (string) $router->routeros_generation,
                            allocatedBytes: (int) $existingReservation->reserved_bytes,
                            sessionTimeoutSeconds: $sessionTimeout,
                            rateLimitUpKbps: (int) $version->rate_limit_up_kbps,
                            rateLimitDownKbps: (int) $version->rate_limit_down_kbps,
                            classToken: (string) $existingSession->class_token,
                            unlimitedSpeed: (bool) ($version->unlimited_speed ?? false),
                        ),
                    ];
                }

                return ['decision' => 'REJECT', 'reason_code' => 'GLOBAL_SINGLE_SESSION_CONFLICT'];
            }

            $safelyAvailableBytes = (int) $quota->total_bytes_granted
                - (int) $quota->confirmed_bytes_consumed
                - (int) $quota->active_bytes_reserved
                - (int) $quota->uncertain_bytes_locked;

            $safelyAvailableSeconds = (int) $quota->total_seconds_granted
                - (int) $quota->confirmed_seconds_consumed
                - (int) $quota->active_seconds_reserved
                - (int) $quota->uncertain_seconds_locked;

            if ($safelyAvailableBytes <= 0 || $safelyAvailableSeconds <= 0) {
                if ((int) $quota->uncertain_bytes_locked > 0) {
                    return ['decision' => 'REJECT', 'reason_code' => 'UNCERTAIN_RESERVATION_LOCKED'];
                }
                DB::table('vouchers')->where('id', $voucher->id)->update(['status' => 'EXHAUSTED', 'updated_at' => $nowUtc]);

                return ['decision' => 'REJECT', 'reason_code' => 'QUOTA_EXHAUSTED'];
            }

            $version = DB::table('package_versions')->where('id', $voucher->package_version_id)->first();
            $reservationUuid = Str::uuid()->toString();

            // Defense-in-depth: MariaDB UNIQUE(active_guard_voucher_id) enforces A21/A22 atomically
            try {
                $reservationId = DB::table('quota_reservations')->insertGetId([
                    'reservation_uuid' => $reservationUuid,
                    'voucher_id' => $voucher->id,
                    'partner_id' => $router->partner_id,
                    'router_id' => $router->id,
                    'reserved_bytes' => $safelyAvailableBytes,
                    'reserved_seconds' => $safelyAvailableSeconds,
                    'state' => 'ACTIVE',
                    'created_at_utc' => $nowUtc,
                ]);
            } catch (QueryException) {
                return ['decision' => 'REJECT', 'reason_code' => 'GLOBAL_SINGLE_SESSION_CONFLICT'];
            }

            // Immutable first-use validity activation (A18)
            $activatedAt = $voucher->activated_at_utc
                ? Carbon::parse($voucher->activated_at_utc, 'UTC')
                : $nowUtc;
            $expiresAt = $voucher->expires_at_utc
                ? Carbon::parse($voucher->expires_at_utc, 'UTC')
                : $activatedAt->copy()->addSeconds((int) $version->validity_duration_seconds);

            DB::table('vouchers')->where('id', $voucher->id)->update([
                'status' => 'ACTIVE',
                'activated_at_utc' => $activatedAt->format('Y-m-d H:i:s.u'),
                'expires_at_utc' => $expiresAt->format('Y-m-d H:i:s.u'),
                'updated_at' => $nowUtc,
            ]);

            DB::table('voucher_quotas')->where('voucher_id', $voucher->id)->update([
                'active_bytes_reserved' => (int) $quota->active_bytes_reserved + $safelyAvailableBytes,
                'active_seconds_reserved' => (int) $quota->active_seconds_reserved + $safelyAvailableSeconds,
                'version' => (int) $quota->version + 1,
                'updated_at' => $nowUtc,
            ]);

            $classToken = 'wfr:'.$reservationUuid.':'.substr(hash_hmac('sha256', $reservationUuid, (string) config('app.key')), 0, 12);

            $sessionId = DB::table('roaming_sessions')->insertGetId([
                'session_uuid' => Str::uuid()->toString(),
                'voucher_id' => $voucher->id,
                'reservation_id' => $reservationId,
                'partner_id' => $router->partner_id,
                'network_id' => $router->network_id,
                'router_id' => $router->id,
                'nas_identifier' => $router->nas_identifier,
                'acct_session_id' => $acctSessionId,
                'class_token' => $classToken,
                'calling_station_id' => $callingStationId,
                'state' => SessionStateMachine::STATE_ACTIVE,
                'started_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
            ]);

            $this->stateMachine->recordInitial(
                sessionId: $sessionId,
                initialState: SessionStateMachine::STATE_ACTIVE,
                reservationState: 'ACTIVE',
                reasonCode: 'AUTH_ACCEPT_'.$router->nas_identifier,
                evidence: [
                    'router_id' => (int) $router->id,
                    'acct_session_id' => $acctSessionId,
                    'reserved_bytes' => $safelyAvailableBytes,
                    'reserved_seconds' => $safelyAvailableSeconds,
                ],
            );

            DB::table('quota_ledger_entries')->insert([
                'voucher_id' => $voucher->id,
                'reservation_id' => $reservationId,
                'entry_type' => 'RESERVE',
                'bytes_delta' => $safelyAvailableBytes,
                'seconds_delta' => $safelyAvailableSeconds,
                'reason' => 'AUTH_ACCEPT_'.$router->nas_identifier,
                'created_at_utc' => $nowUtc,
            ]);

            $remainingCalendarSeconds = max(1, (int) $nowUtc->diffInSeconds($expiresAt, false));
            $sessionTimeout = min($safelyAvailableSeconds, $remainingCalendarSeconds);

            return [
                'decision' => 'ACCEPT',
                'reason_code' => 'AUTHORIZED',
                'session_id' => $sessionId,
                'reply_attributes' => $this->attributeMapper->mapGrant(
                    routerOsGeneration: (string) $router->routeros_generation,
                    allocatedBytes: $safelyAvailableBytes,
                    sessionTimeoutSeconds: $sessionTimeout,
                    rateLimitUpKbps: (int) $version->rate_limit_up_kbps,
                    rateLimitDownKbps: (int) $version->rate_limit_down_kbps,
                    classToken: $classToken,
                    unlimitedSpeed: (bool) ($version->unlimited_speed ?? false),
                ),
            ];
        }, 3);
    }

    /**
     * Conservatively lock an unconfirmed session as UNCERTAIN without releasing quota (A22).
     */
    public function markSessionUncertain(int $sessionId, string $reason = 'NAS_UNREACHABLE'): void
    {
        DB::transaction(function () use ($sessionId, $reason): void {
            $session = DB::table('roaming_sessions')->where('id', $sessionId)->lockForUpdate()->first();
            $allowedSourceStates = [
                SessionStateMachine::STATE_ACTIVE,
                SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                SessionStateMachine::STATE_STALE,
            ];
            if (! $session || ! in_array((string) $session->state, $allowedSourceStates, true)) {
                throw new DomainException('Active, stale, or disconnecting session not found.');
            }

            $reservation = DB::table('quota_reservations')->where('id', $session->reservation_id)->lockForUpdate()->first();
            $quota = DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->lockForUpdate()->first();
            $nowUtc = now('UTC');

            DB::table('quota_reservations')->where('id', $reservation->id)->update([
                'state' => 'UNCERTAIN',
            ]);

            $this->stateMachine->transition(
                sessionId: $sessionId,
                toState: SessionStateMachine::STATE_UNCERTAIN,
                reasonCode: $reason,
                evidence: [
                    'previous_state' => (string) $session->state,
                    'locked_bytes' => (int) $reservation->reserved_bytes,
                    'locked_seconds' => (int) $reservation->reserved_seconds,
                ],
                extraSessionColumns: ['terminate_cause' => $reason],
                overrideReservationState: 'UNCERTAIN',
            );

            DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->update([
                'active_bytes_reserved' => max(0, (int) $quota->active_bytes_reserved - (int) $reservation->reserved_bytes),
                'uncertain_bytes_locked' => (int) $quota->uncertain_bytes_locked + (int) $reservation->reserved_bytes,
                'active_seconds_reserved' => max(0, (int) $quota->active_seconds_reserved - (int) $reservation->reserved_seconds),
                'uncertain_seconds_locked' => (int) $quota->uncertain_seconds_locked + (int) $reservation->reserved_seconds,
                'updated_at' => $nowUtc,
            ]);

            DB::table('quota_ledger_entries')->insert([
                'voucher_id' => $session->voucher_id,
                'reservation_id' => $reservation->id,
                'entry_type' => 'LOCK_UNCERTAIN',
                'bytes_delta' => (int) $reservation->reserved_bytes,
                'seconds_delta' => (int) $reservation->reserved_seconds,
                'reason' => $reason,
                'created_at_utc' => $nowUtc,
            ]);
        }, 3);
    }

    /**
     * Explicit audited reconciliation of an UNCERTAIN session releasing only verified unused balance (A22).
     */
    public function reconcileUncertainSession(
        int $sessionId,
        int $confirmedAdditionalBytes,
        int $actorUserId,
        string $reasonCode,
        int $confirmedAdditionalSeconds = 0,
    ): void {
        DB::transaction(function () use ($sessionId, $confirmedAdditionalBytes, $confirmedAdditionalSeconds, $actorUserId, $reasonCode): void {
            $session = DB::table('roaming_sessions')->where('id', $sessionId)->lockForUpdate()->first();
            if (! $session || (string) $session->state !== SessionStateMachine::STATE_UNCERTAIN) {
                throw new DomainException('Uncertain session not found.');
            }

            $reservation = DB::table('quota_reservations')->where('id', $session->reservation_id)->lockForUpdate()->first();
            $quota = DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->lockForUpdate()->first();
            $nowUtc = now('UTC');

            $appliedBytes = min(max(0, $confirmedAdditionalBytes), (int) $reservation->reserved_bytes);
            $appliedSeconds = min(max(0, $confirmedAdditionalSeconds), (int) $reservation->reserved_seconds);
            $newConfirmedBytes = (int) $quota->confirmed_bytes_consumed + $appliedBytes;
            $newConfirmedSeconds = (int) $quota->confirmed_seconds_consumed + $appliedSeconds;

            DB::table('quota_reservations')->where('id', $reservation->id)->update([
                'state' => 'RECONCILED_CONSERVATIVE',
                'closed_at_utc' => $nowUtc,
            ]);

            $this->stateMachine->transition(
                sessionId: $sessionId,
                toState: SessionStateMachine::STATE_CLOSED_RECONCILED,
                reasonCode: $reasonCode,
                evidence: [
                    'confirmed_additional_bytes' => $appliedBytes,
                    'confirmed_additional_seconds' => $appliedSeconds,
                ],
                actorUserId: $actorUserId,
                extraSessionColumns: [
                    'stopped_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'last_accepted_seconds' => (int) $session->last_accepted_seconds + $appliedSeconds,
                ],
                overrideReservationState: 'RECONCILED_CONSERVATIVE',
            );

            DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->update([
                'confirmed_bytes_consumed' => $newConfirmedBytes,
                'confirmed_seconds_consumed' => $newConfirmedSeconds,
                'uncertain_bytes_locked' => max(0, (int) $quota->uncertain_bytes_locked - (int) $reservation->reserved_bytes),
                'uncertain_seconds_locked' => max(0, (int) $quota->uncertain_seconds_locked - (int) $reservation->reserved_seconds),
                'updated_at' => $nowUtc,
            ]);

            if ($newConfirmedBytes >= (int) $quota->total_bytes_granted || $newConfirmedSeconds >= (int) $quota->total_seconds_granted) {
                DB::table('vouchers')->where('id', $session->voucher_id)->update([
                    'status' => 'EXHAUSTED',
                    'updated_at' => $nowUtc,
                ]);
            }

            DB::table('quota_ledger_entries')->insert([
                'voucher_id' => $session->voucher_id,
                'reservation_id' => $reservation->id,
                'entry_type' => 'RECONCILE',
                'bytes_delta' => max(0, (int) $reservation->reserved_bytes - $appliedBytes),
                'seconds_delta' => max(0, (int) $reservation->reserved_seconds - $appliedSeconds),
                'reason' => $reasonCode,
                'created_at_utc' => $nowUtc,
            ]);

            $this->audit->record(
                action: 'session.uncertain_reconciled',
                actorUserId: $actorUserId,
                partnerId: (int) $session->partner_id,
                targetType: 'roaming_session',
                targetId: (string) $sessionId,
                reasonCode: $reasonCode,
                metadata: [
                    'confirmed_additional_bytes' => $appliedBytes,
                    'confirmed_additional_seconds' => $appliedSeconds,
                ],
            );
        }, 3);
    }
}
