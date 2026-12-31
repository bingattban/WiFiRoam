<?php

declare(strict_types=1);

namespace App\Modules\Roaming\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Services\RollbackRecoveryService;
use App\Modules\RadiusGateway\Services\MikrotikAttributeMapper;
use App\Modules\Routers\Services\DeviceAvailabilityService;
use App\Modules\Routers\Services\NasVpnAddressPolicy;
use App\Modules\Routers\Services\RouterOsConnectorService;
use App\Modules\Vouchers\Services\FundingEligibilityService;
use App\Modules\Vouchers\Services\VoucherGeneratorService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class QuotaRoamingEngine
{
    public const EVIDENCE_COA_DISCONNECT_ACK = 'COA_DISCONNECT_ACK';

    public const EVIDENCE_VERIFIED_STOP_OBSERVATION = 'VERIFIED_STOP_OBSERVATION';

    public const EVIDENCE_DEVICE_RETURN_ABSENCE = 'DEVICE_RETURN_ABSENCE';

    public const EVIDENCE_CONSERVATIVE_FULL_FORFEIT = 'CONSERVATIVE_FULL_FORFEIT';

    /** @var list<string> */
    public const ALLOWED_TERMINATION_EVIDENCE_TYPES = [
        self::EVIDENCE_COA_DISCONNECT_ACK,
        self::EVIDENCE_VERIFIED_STOP_OBSERVATION,
        self::EVIDENCE_DEVICE_RETURN_ABSENCE,
        self::EVIDENCE_CONSERVATIVE_FULL_FORFEIT,
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FundingEligibilityService $eligibility,
        private readonly SessionStateMachine $stateMachine,
        private readonly MikrotikAttributeMapper $attributeMapper,
        private readonly HandoverRequestService $handoverRequests,
        private readonly RouterOsConnectorService $connector,
    ) {}

    /**
     * Authorize a unified roaming voucher synchronously with MariaDB row locking (A13, A18-A22, 12.1-12.9).
     * Canonical authorization lock order: router -> parent status -> tunnel -> vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions.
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
        // The subsequent accounting and Disconnect-Request must identify the
        // actual NAS session; never invent an identifier for a missing wire value.
        if ($nasIdentifier === '' || trim($nasIdentifier) !== $nasIdentifier || strlen($nasIdentifier) > 64
            || preg_match('/[\x00-\x1f\x7f]/', $nasIdentifier) === 1
            || $acctSessionId === '' || trim($acctSessionId) !== $acctSessionId || strlen($acctSessionId) > 96
            || preg_match('/[\x00-\x1f\x7f]/', $acctSessionId) === 1
            || ($callingStationId !== null && (trim($callingStationId) !== $callingStationId
                || strlen($callingStationId) > 64 || preg_match('/[\x00-\x1f\x7f]/', $callingStationId) === 1))) {
            return ['decision' => 'REJECT', 'reason_code' => 'INVALID_SESSION_IDENTITY'];
        }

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

        if (! $router || (string) $router->nas_identifier !== $nasIdentifier || (string) $router->status !== 'ACTIVE') {
            return ['decision' => 'REJECT', 'reason_code' => 'UNKNOWN_OR_INACTIVE_NAS'];
        }

        if ($nasSourceIp !== null && $nasSourceIp !== '' && (string) $router->nas_vpn_ip !== $nasSourceIp) {
            return ['decision' => 'REJECT', 'reason_code' => 'NAS_IDENTITY_MISMATCH'];
        }

        if ((string) $router->network_status !== 'ACTIVE' || (string) $router->partner_status !== 'ACTIVE') {
            return ['decision' => 'REJECT', 'reason_code' => 'NETWORK_OR_PARTNER_SUSPENDED'];
        }

        $lookupHash = VoucherGeneratorService::lookupHash($username);

        return DB::transaction(function () use ($router, $lookupHash, $password, $acctSessionId, $callingStationId, $nasSourceIp): array {
            $currentRouter = DB::table('routers')->where('id', $router->id)->lockForUpdate()->first();
            if (! $currentRouter || (string) $currentRouter->status !== 'ACTIVE'
                || $currentRouter->nas_vpn_ip !== $router->nas_vpn_ip
                || $currentRouter->nas_identifier !== $router->nas_identifier
                || (int) $currentRouter->network_id !== (int) $router->network_id
                || (int) $currentRouter->partner_id !== (int) $router->partner_id) {
                return ['decision' => 'REJECT', 'reason_code' => 'UNKNOWN_OR_INACTIVE_NAS'];
            }

            // A parent can be suspended between the initial lookup and the grant.
            // Shared row locks fence status updates through reservation commit without
            // serializing independent routers belonging to the same active partner.
            $partner = DB::table('partners')->where('id', $currentRouter->partner_id)->sharedLock()->first();
            $network = DB::table('networks')->where('id', $currentRouter->network_id)->sharedLock()->first();
            if (! $partner || ! $network || (string) $partner->status !== 'ACTIVE'
                || (string) $network->status !== 'ACTIVE'
                || (int) $network->partner_id !== (int) $currentRouter->partner_id) {
                return ['decision' => 'REJECT', 'reason_code' => 'NETWORK_OR_PARTNER_SUSPENDED'];
            }

            // Grant admission is separate from accounting: a revoked or invalid
            // tunnel cannot obtain/replay a reservation, but late authenticated
            // accounting for an existing Class remains eligible for processing.
            $tunnel = DB::table('vpn_tunnels')->where('router_id', $currentRouter->id)->lockForUpdate()->first();
            $requireTunnel = app()->isProduction() || (bool) config('wifi_roam.radius.require_admitted_tunnel', false);
            if (($requireTunnel && ($tunnel === null || $nasSourceIp !== (string) $currentRouter->nas_vpn_ip))
                || ($tunnel !== null && (
                    ! NasVpnAddressPolicy::isAssignable((string) $currentRouter->nas_vpn_ip)
                    || (string) $tunnel->tunnel_subnet_ip !== (string) $currentRouter->nas_vpn_ip
                    || ! in_array((string) $tunnel->status, DeviceAvailabilityService::ADMITTED_TUNNEL_STATES, true)
                    || ! $this->connector->supportsTransport((string) $currentRouter->routeros_generation, (string) $currentRouter->vpn_transport_type)
                ))) {
                return ['decision' => 'REJECT', 'reason_code' => 'NAS_TUNNEL_NOT_ADMITTED'];
            }

            if ($tunnel !== null && (bool) $tunnel->credential_reconciliation_pending) {
                return ['decision' => 'REJECT', 'reason_code' => 'CREDENTIAL_RECONCILIATION_PENDING'];
            }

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
                $prevStatus = (string) $voucher->status;
                if ($prevStatus !== 'EXPIRED') {
                    DB::table('vouchers')->where('id', $voucher->id)->update(['status' => 'EXPIRED', 'updated_at' => $nowUtc]);
                    $this->audit->record(
                        action: 'voucher.expired',
                        actorUserId: null,
                        actorRole: 'system_radius',
                        partnerId: (int) $router->partner_id,
                        targetType: 'voucher',
                        targetId: (string) $voucher->id,
                        reasonCode: 'VOUCHER_VALIDITY_EXPIRED',
                        metadata: [
                            'previous_status' => $prevStatus,
                            'expires_at_utc' => (string) $voucher->expires_at_utc,
                            'nas_identifier' => (string) $router->nas_identifier,
                        ],
                    );
                }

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
                ->lockForUpdate()
                ->first();

            if ($existingReservation) {
                if ($existingReservation->state === 'UNCERTAIN') {
                    return ['decision' => 'REJECT', 'reason_code' => 'UNCERTAIN_RESERVATION_LOCKED'];
                }

                $existingSession = DB::table('roaming_sessions')
                    ->where('reservation_id', $existingReservation->id)
                    ->lockForUpdate()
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
                    && (string) ($existingSession->calling_station_id ?? '') === (string) ($callingStationId ?? '')
                    && (string) $existingSession->state === SessionStateMachine::STATE_ACTIVE
                    && (int) $existingSession->last_accepted_octets === 0
                    && (int) $existingSession->last_accepted_seconds === 0
                ) {
                    $version = DB::table('package_versions')->where('id', $voucher->package_version_id)->first();
                    $expiresAt = $voucher->expires_at_utc
                        ? Carbon::parse($voucher->expires_at_utc, 'UTC')
                        : $nowUtc->copy()->addSeconds((int) $version->validity_duration_seconds);
                    $remainingCalendarSeconds = max(0, (int) $nowUtc->diffInSeconds($expiresAt, false));
                    $originalDeadline = Carbon::parse($existingSession->started_at_utc, 'UTC')
                        ->addSeconds((int) $existingReservation->reserved_seconds);
                    $remainingGrantSeconds = max(0, (int) $nowUtc->diffInSeconds($originalDeadline, false));
                    $sessionTimeout = min((int) $existingReservation->reserved_seconds, $remainingCalendarSeconds, $remainingGrantSeconds);
                    if ($sessionTimeout === 0) {
                        return ['decision' => 'REJECT', 'reason_code' => 'ORIGINAL_GRANT_TIMEOUT_REACHED'];
                    }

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

                // A re-login from another admitted NAS may only request release
                // of the *same station's* grant, after voucher authentication,
                // eligibility and target status checks above. A different/unknown
                // station never gets authority to disconnect the current user.
                if ($existingSession && (int) $existingSession->router_id !== (int) $router->id
                    && $nasSourceIp !== null && $nasSourceIp !== ''
                    && $callingStationId !== null && $callingStationId !== ''
                    && (string) $existingSession->calling_station_id === $callingStationId
                    && (string) $existingSession->state === SessionStateMachine::STATE_ACTIVE) {
                    $handover = $this->handoverRequests->initiateHandover((int) $voucher->id, (int) $router->id);
                    if ($handover['status'] === 'DISCONNECT_REQUESTED') {
                        return ['decision' => 'REJECT', 'reason_code' => 'HANDOVER_CLOSURE_PENDING'];
                    }
                }

                return ['decision' => 'REJECT', 'reason_code' => 'GLOBAL_SINGLE_SESSION_CONFLICT'];
            }

            // The NAS row lock serializes grants on this device. Acct-Session-Id
            // identifies the wire session and cannot safely target two open grants.
            // A pending disconnect for a previously closed grant must also finish
            // before its identifier can ever be reused on this router.
            $openNasSession = DB::table('roaming_sessions')
                ->where('router_id', $router->id)
                ->where('acct_session_id', $acctSessionId)
                ->whereIn('state', [
                    SessionStateMachine::STATE_PENDING_AUTH,
                    SessionStateMachine::STATE_ACTIVE,
                    SessionStateMachine::STATE_STALE,
                    SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                    SessionStateMachine::STATE_UNCERTAIN,
                ])->lockForUpdate()->first(['id']);
            $pendingDisconnect = DB::table('coa_requests as c')
                ->join('roaming_sessions as s', 's.id', '=', 'c.roaming_session_id')
                ->where('s.router_id', $router->id)
                ->where('s.acct_session_id', $acctSessionId)
                ->where('c.request_type', 'DISCONNECT')
                ->where('c.status', 'PENDING')
                ->lockForUpdate()->first(['c.id']);

            if ($openNasSession || $pendingDisconnect) {
                return ['decision' => 'REJECT', 'reason_code' => 'NAS_SESSION_ID_CONFLICT'];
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
                if ((int) $quota->uncertain_bytes_locked > 0 || (int) $quota->uncertain_seconds_locked > 0) {
                    return ['decision' => 'REJECT', 'reason_code' => 'UNCERTAIN_RESERVATION_LOCKED'];
                }
                $prevStatus = (string) $voucher->status;
                if ($prevStatus !== 'EXHAUSTED') {
                    DB::table('vouchers')->where('id', $voucher->id)->update(['status' => 'EXHAUSTED', 'updated_at' => $nowUtc]);
                    $this->audit->record(
                        action: 'voucher.exhausted',
                        actorUserId: null,
                        actorRole: 'system_radius',
                        partnerId: (int) $router->partner_id,
                        targetType: 'voucher',
                        targetId: (string) $voucher->id,
                        reasonCode: 'QUOTA_EXHAUSTED',
                        metadata: [
                            'previous_status' => $prevStatus,
                            'confirmed_bytes_consumed' => (int) $quota->confirmed_bytes_consumed,
                            'total_bytes_granted' => (int) $quota->total_bytes_granted,
                            'nas_identifier' => (string) $router->nas_identifier,
                        ],
                    );
                }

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

            // Immutable first-use validity activation (A18): set activated_at_utc & expires_at_utc exactly once
            $isFirstActivation = $voucher->activated_at_utc === null;
            if ($isFirstActivation) {
                $activatedAt = $nowUtc;
                $expiresAt = $activatedAt->copy()->addSeconds((int) $version->validity_duration_seconds);

                DB::table('vouchers')
                    ->where('id', $voucher->id)
                    ->whereNull('activated_at_utc')
                    ->update([
                        'status' => 'ACTIVE',
                        'activated_at_utc' => $activatedAt->format('Y-m-d H:i:s.u'),
                        'expires_at_utc' => $expiresAt->format('Y-m-d H:i:s.u'),
                        'updated_at' => $nowUtc,
                    ]);

                $this->audit->record(
                    action: 'voucher.activated',
                    actorUserId: null,
                    actorRole: 'system_radius',
                    partnerId: (int) $router->partner_id,
                    targetType: 'voucher',
                    targetId: (string) $voucher->id,
                    reasonCode: 'FIRST_VERIFIED_AUTH_ACCEPT',
                    metadata: [
                        'previous_status' => (string) $voucher->status,
                        'activated_at_utc' => $activatedAt->format('Y-m-d H:i:s.u'),
                        'expires_at_utc' => $expiresAt->format('Y-m-d H:i:s.u'),
                        'validity_duration_seconds' => (int) $version->validity_duration_seconds,
                        'router_id' => (int) $router->id,
                        'nas_identifier' => (string) $router->nas_identifier,
                        'acct_session_id' => $acctSessionId,
                    ],
                );
            } else {
                $activatedAt = Carbon::parse($voucher->activated_at_utc, 'UTC');
                $expiresAt = $voucher->expires_at_utc
                    ? Carbon::parse($voucher->expires_at_utc, 'UTC')
                    : $activatedAt->copy()->addSeconds((int) $version->validity_duration_seconds);

                if ((string) $voucher->status !== 'ACTIVE') {
                    DB::table('vouchers')->where('id', $voucher->id)->update([
                        'status' => 'ACTIVE',
                        'updated_at' => $nowUtc,
                    ]);
                }
            }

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
     * Canonical lock order: vouchers -> voucher_quotas -> quota_reservations -> roaming_sessions.
     */
    public function markSessionUncertain(
        int $sessionId,
        string $reason = 'NAS_UNREACHABLE',
        ?string $staleCutoff = null,
        array $extraEvidence = [],
    ): bool {
        return DB::transaction(function () use ($sessionId, $reason, $staleCutoff, $extraEvidence): bool {
            $meta = DB::table('roaming_sessions')
                ->where('id', $sessionId)
                ->select('voucher_id', 'reservation_id')
                ->first();

            if (! $meta) {
                throw new DomainException('Active, stale, or disconnecting session not found.');
            }

            // Acquire locks in canonical deadlock-free order matching authorize()
            DB::table('vouchers')->where('id', $meta->voucher_id)->lockForUpdate()->first();
            $quota = DB::table('voucher_quotas')->where('voucher_id', $meta->voucher_id)->lockForUpdate()->first();
            $reservation = DB::table('quota_reservations')->where('id', $meta->reservation_id)->lockForUpdate()->first();
            $session = DB::table('roaming_sessions')->where('id', $sessionId)->lockForUpdate()->first();

            $allowedSourceStates = [
                SessionStateMachine::STATE_ACTIVE,
                SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                SessionStateMachine::STATE_STALE,
            ];
            if (! $session || ! $reservation || ! $quota) {
                throw new DomainException('Active, stale, or disconnecting session not found.');
            }
            // A second recovery/lifecycle event must not re-lock a completed
            // session or roll back other successfully persisted observations.
            if ($this->stateMachine->isTerminal((string) $session->state) || (string) $session->state === SessionStateMachine::STATE_UNCERTAIN) {
                return false;
            }
            if (! in_array((string) $session->state, $allowedSourceStates, true)) {
                throw new DomainException('Active, stale, or disconnecting session not found.');
            }

            if ($staleCutoff !== null && (! in_array((string) $session->state, [SessionStateMachine::STATE_STALE, SessionStateMachine::STATE_DISCONNECT_REQUESTED], true)
                || Carbon::parse($session->last_interim_at_utc ?? $session->started_at_utc, 'UTC')->greaterThan(Carbon::parse($staleCutoff, 'UTC')))) {
                return false;
            }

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
                ] + $extraEvidence,
                extraSessionColumns: ['terminate_cause' => $reason],
                overrideReservationState: 'UNCERTAIN',
            );

            DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->update([
                'active_bytes_reserved' => max(0, (int) $quota->active_bytes_reserved - (int) $reservation->reserved_bytes),
                'uncertain_bytes_locked' => (int) $quota->uncertain_bytes_locked + (int) $reservation->reserved_bytes,
                'active_seconds_reserved' => max(0, (int) $quota->active_seconds_reserved - (int) $reservation->reserved_seconds),
                'uncertain_seconds_locked' => (int) $quota->uncertain_seconds_locked + (int) $reservation->reserved_seconds,
                'version' => (int) $quota->version + 1,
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

            return true;
        }, 3);
    }

    /**
     * Explicit audited reconciliation of an UNCERTAIN session releasing unused balance ONLY when
     * authenticated termination evidence tied to (session, router, reservation) is verified in MariaDB,
     * OR when full conservative forfeit releases zero unused quota (A22, File 005).
     *
     * @return array{
     *   session_id: int,
     *   status: string,
     *   evidence_type: string,
     *   evidence_reference: string,
     *   confirmed_additional_bytes: int,
     *   confirmed_additional_seconds: int,
     *   released_bytes: int,
     *   released_seconds: int
     * }
     */
    public function reconcileUncertainSession(
        int $sessionId,
        int $confirmedAdditionalBytes,
        int $actorUserId,
        string $reasonCode,
        int $confirmedAdditionalSeconds = 0,
        ?string $evidenceType = null,
        ?string $evidenceReference = null,
    ): array {
        if ($confirmedAdditionalBytes < 0 || $confirmedAdditionalSeconds < 0) {
            throw new DomainException('INVALID_RECONCILE_COUNTER: Confirmed additional bytes and seconds must be non-negative integers.');
        }

        if ($evidenceType !== null && ! in_array($evidenceType, self::ALLOWED_TERMINATION_EVIDENCE_TYPES, true)) {
            throw new DomainException("INVALID_EVIDENCE_TYPE: Unsupported termination evidence type {$evidenceType}.");
        }

        return DB::transaction(function () use (
            $sessionId,
            $confirmedAdditionalBytes,
            $confirmedAdditionalSeconds,
            $actorUserId,
            $reasonCode,
            $evidenceType,
            $evidenceReference,
        ): array {
            $meta = DB::table('roaming_sessions')
                ->where('id', $sessionId)
                ->select('voucher_id', 'reservation_id')
                ->first();

            if (! $meta) {
                throw new DomainException('Uncertain session not found.');
            }

            // Acquire locks in canonical deadlock-free order matching authorize()
            DB::table('vouchers')->where('id', $meta->voucher_id)->lockForUpdate()->first();
            $quota = DB::table('voucher_quotas')->where('voucher_id', $meta->voucher_id)->lockForUpdate()->first();
            $reservation = DB::table('quota_reservations')->where('id', $meta->reservation_id)->lockForUpdate()->first();
            $session = DB::table('roaming_sessions')->where('id', $sessionId)->lockForUpdate()->first();

            if (! $session || ! $reservation || ! $quota || (string) $session->state !== SessionStateMachine::STATE_UNCERTAIN) {
                throw new DomainException('Uncertain session not found.');
            }

            $appliedBytes = min($confirmedAdditionalBytes, (int) $reservation->reserved_bytes);
            $appliedSeconds = min($confirmedAdditionalSeconds, (int) $reservation->reserved_seconds);
            $releasedBytes = max(0, (int) $reservation->reserved_bytes - $appliedBytes);
            $releasedSeconds = max(0, (int) $reservation->reserved_seconds - $appliedSeconds);

            // File 005: Never release uncertain quota from a manually typed number without verified DB termination evidence
            $verifiedEvidence = $this->resolveVerifiedTerminationEvidence(
                session: $session,
                releasedBytes: $releasedBytes,
                releasedSeconds: $releasedSeconds,
                requestedEvidenceType: $evidenceType,
                requestedEvidenceReference: $evidenceReference,
            );

            $nowUtc = now('UTC');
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
                    'evidence_type' => $verifiedEvidence['type'],
                    'evidence_reference' => $verifiedEvidence['reference'],
                    'confirmed_additional_bytes' => $appliedBytes,
                    'confirmed_additional_seconds' => $appliedSeconds,
                    'released_bytes' => $releasedBytes,
                    'released_seconds' => $releasedSeconds,
                ],
                actorUserId: $actorUserId,
                extraSessionColumns: [
                    'stopped_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'last_accepted_octets' => (int) $session->last_accepted_octets + $appliedBytes,
                    'last_accepted_seconds' => (int) $session->last_accepted_seconds + $appliedSeconds,
                ],
                overrideReservationState: 'RECONCILED_CONSERVATIVE',
            );

            DB::table('voucher_quotas')->where('voucher_id', $session->voucher_id)->update([
                'confirmed_bytes_consumed' => $newConfirmedBytes,
                'confirmed_seconds_consumed' => $newConfirmedSeconds,
                'uncertain_bytes_locked' => max(0, (int) $quota->uncertain_bytes_locked - (int) $reservation->reserved_bytes),
                'uncertain_seconds_locked' => max(0, (int) $quota->uncertain_seconds_locked - (int) $reservation->reserved_seconds),
                'version' => (int) $quota->version + 1,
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
                'bytes_delta' => $releasedBytes,
                'seconds_delta' => $releasedSeconds,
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
                    'evidence_type' => $verifiedEvidence['type'],
                    'evidence_reference' => $verifiedEvidence['reference'],
                    'confirmed_additional_bytes' => $appliedBytes,
                    'confirmed_additional_seconds' => $appliedSeconds,
                    'released_bytes' => $releasedBytes,
                    'released_seconds' => $releasedSeconds,
                ],
            );

            return [
                'session_id' => $sessionId,
                'status' => SessionStateMachine::STATE_CLOSED_RECONCILED,
                'evidence_type' => $verifiedEvidence['type'],
                'evidence_reference' => $verifiedEvidence['reference'],
                'confirmed_additional_bytes' => $appliedBytes,
                'confirmed_additional_seconds' => $appliedSeconds,
                'released_bytes' => $releasedBytes,
                'released_seconds' => $releasedSeconds,
            ];
        }, 3);
    }

    /**
     * Verify DB-backed termination evidence tied to (session, router, acct_session_id) before releasing
     * any uncertain reservation balance. Rejects unverified manual release attempts fail-closed.
     *
     * @return array{type: string, reference: string}
     */
    private function resolveVerifiedTerminationEvidence(
        object $session,
        int $releasedBytes,
        int $releasedSeconds,
        ?string $requestedEvidenceType,
        ?string $requestedEvidenceReference,
    ): array {
        $checkOrder = $requestedEvidenceType !== null
            ? [$requestedEvidenceType]
            : [
                self::EVIDENCE_COA_DISCONNECT_ACK,
                self::EVIDENCE_VERIFIED_STOP_OBSERVATION,
                self::EVIDENCE_DEVICE_RETURN_ABSENCE,
                self::EVIDENCE_CONSERVATIVE_FULL_FORFEIT,
            ];

        foreach ($checkOrder as $candidateType) {
            if ($candidateType === self::EVIDENCE_COA_DISCONNECT_ACK) {
                $ack = DB::table('coa_requests')
                    ->where('roaming_session_id', $session->id)
                    ->where('router_id', $session->router_id)
                    ->where('request_type', 'DISCONNECT')
                    ->where('status', 'ACK')
                    ->orderByDesc('id')
                    ->first();

                if ($ack !== null && ($requestedEvidenceReference === null || $requestedEvidenceReference === 'coa_request:'.$ack->id)) {
                    return [
                        'type' => self::EVIDENCE_COA_DISCONNECT_ACK,
                        'reference' => 'coa_request:'.$ack->id,
                    ];
                }
            }

            if ($candidateType === self::EVIDENCE_VERIFIED_STOP_OBSERVATION && Schema::hasTable('raw_accounting_observations')) {
                $stop = DB::table('raw_accounting_observations')
                    ->where('router_id', $session->router_id)
                    ->where('roaming_session_id', $session->id)
                    ->where('acct_session_id', $session->acct_session_id)
                    ->where('status_type', 'Stop')
                    ->where('processing_status', 'ACCEPTED')
                    ->whereNull('anomaly_flag')
                    ->orderByDesc('id')
                    ->first();

                if ($stop !== null && ($requestedEvidenceReference === null || $requestedEvidenceReference === 'raw_acct_obs:'.$stop->id)) {
                    return [
                        'type' => self::EVIDENCE_VERIFIED_STOP_OBSERVATION,
                        'reference' => 'raw_acct_obs:'.$stop->id,
                    ];
                }
            }

            if ($candidateType === self::EVIDENCE_DEVICE_RETURN_ABSENCE && Schema::hasTable('session_state_transitions')) {
                $absence = DB::table('session_state_transitions')
                    ->where('roaming_session_id', $session->id)
                    ->where('reason_code', 'DEVICE_RETURN_MISSING_SESSION')
                    ->orderByDesc('id')
                    ->first();

                if ($absence !== null && ($requestedEvidenceReference === null || $requestedEvidenceReference === 'session_transition:'.$absence->id)) {
                    return [
                        'type' => self::EVIDENCE_DEVICE_RETURN_ABSENCE,
                        'reference' => 'session_transition:'.$absence->id,
                    ];
                }
            }

            if ($candidateType === self::EVIDENCE_CONSERVATIVE_FULL_FORFEIT) {
                if ($releasedBytes === 0 && $releasedSeconds === 0
                    && ($requestedEvidenceReference === null || $requestedEvidenceReference === 'conservative_zero_release:session:'.$session->id)) {
                    return [
                        'type' => self::EVIDENCE_CONSERVATIVE_FULL_FORFEIT,
                        'reference' => 'conservative_zero_release:session:'.$session->id,
                    ];
                }
            }
        }

        throw new DomainException(
            'UNVERIFIED_TERMINATION_EVIDENCE: Cannot release uncertain quota without verified router termination evidence '
            .'(COA_DISCONNECT_ACK, VERIFIED_STOP_OBSERVATION, or DEVICE_RETURN_ABSENCE) or full conservative forfeit (zero release).'
        );
    }
}
