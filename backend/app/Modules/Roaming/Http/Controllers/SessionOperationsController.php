<?php

declare(strict_types=1);

namespace App\Modules\Roaming\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Roaming\Services\QuotaRoamingEngine;
use App\Modules\Roaming\Services\SessionLifecycleRecoveryService;
use App\Modules\Roaming\Services\SessionQueryService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SessionOperationsController
{
    public function __construct(
        private readonly SessionLifecycleRecoveryService $recovery,
        private readonly QuotaRoamingEngine $roaming,
        private readonly SessionQueryService $queries,
        private readonly AuditLogger $audit,
    ) {}

    public function adminSessions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasAnyRole(['super_admin', 'network_ops', 'support_agent', 'finance_admin'])) {
            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $partnerId = $request->query('partner_id') !== null ? (int) $request->query('partner_id') : null;
        $networkId = $request->query('network_id') !== null ? (int) $request->query('network_id') : null;
        $scope = $request->query('scope') !== null ? (string) $request->query('scope') : null;
        $limit = $request->query('limit') !== null ? (int) $request->query('limit') : 100;

        return response()->json([
            'data' => [
                'sessions' => $this->queries->listSessions($partnerId, $scope, $networkId, $limit),
            ],
        ], 200);
    }

    public function adminSessionStats(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasAnyRole(['super_admin', 'network_ops', 'support_agent', 'finance_admin'])) {
            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $partnerId = $request->query('partner_id') !== null ? (int) $request->query('partner_id') : null;
        $networkId = $request->query('network_id') !== null ? (int) $request->query('network_id') : null;

        return response()->json([
            'data' => $this->queries->statistics($partnerId, $networkId),
        ], 200);
    }

    public function partnerSessions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $partnerIds = $user->authorizedPartnerIds();
        if ($partnerIds === []) {
            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $partnerId = $partnerIds[0];
        $networkId = $request->query('network_id') !== null ? (int) $request->query('network_id') : null;

        if ($networkId !== null && ! $this->networkBelongsToPartners($networkId, $partnerIds)) {
            $this->audit->record(
                action: 'tenant_isolation.denied',
                actorUserId: (int) $user->id,
                partnerId: $partnerId,
                targetType: 'network',
                targetId: (string) $networkId,
                reasonCode: 'CROSS_PARTNER_SESSION_QUERY_DENIED',
            );

            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $scope = $request->query('scope') !== null ? (string) $request->query('scope') : null;
        $limit = $request->query('limit') !== null ? (int) $request->query('limit') : 100;

        return response()->json([
            'data' => [
                'sessions' => $this->queries->listSessions($partnerId, $scope, $networkId, $limit),
            ],
        ], 200);
    }

    public function partnerSessionStats(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $partnerIds = $user->authorizedPartnerIds();
        if ($partnerIds === []) {
            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $partnerId = $partnerIds[0];
        $networkId = $request->query('network_id') !== null ? (int) $request->query('network_id') : null;

        if ($networkId !== null && ! $this->networkBelongsToPartners($networkId, $partnerIds)) {
            $this->audit->record(
                action: 'tenant_isolation.denied',
                actorUserId: (int) $user->id,
                partnerId: $partnerId,
                targetType: 'network',
                targetId: (string) $networkId,
                reasonCode: 'CROSS_PARTNER_SESSION_STATS_DENIED',
            );

            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        return response()->json([
            'data' => $this->queries->statistics($partnerId, $networkId),
        ], 200);
    }

    public function adminDisconnect(Request $request, int $sessionId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasAnyRole(['super_admin', 'network_ops', 'support_agent'])) {
            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $validated = $request->validate([
            'reason_code' => ['required', 'string', 'max:64'],
        ]);

        try {
            $result = $this->recovery->requestAdministrativeDisconnect(
                sessionId: $sessionId,
                actorUserId: (int) $user->id,
                reasonCode: (string) $validated['reason_code'],
            );
        } catch (DomainException $e) {
            return response()->json([
                'error' => [
                    'code' => 'SESSION_DISCONNECT_CONFLICT',
                    'message' => $e->getMessage(),
                ],
            ], 409);
        }

        return response()->json(['data' => $result], 202);
    }

    public function adminReconcile(Request $request, int $sessionId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasAnyRole(['super_admin', 'network_ops', 'finance_admin'])) {
            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $validated = $request->validate([
            'confirmed_additional_bytes' => ['required', 'integer', 'min:0'],
            'confirmed_additional_seconds' => ['nullable', 'integer', 'min:0'],
            'reason_code' => ['required', 'string', 'max:64'],
            'evidence_type' => ['sometimes', 'nullable', 'in:COA_DISCONNECT_ACK,VERIFIED_STOP_OBSERVATION,DEVICE_RETURN_ABSENCE,CONSERVATIVE_FULL_FORFEIT'],
            'evidence_reference' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);

        try {
            $result = $this->roaming->reconcileUncertainSession(
                sessionId: $sessionId,
                confirmedAdditionalBytes: (int) $validated['confirmed_additional_bytes'],
                actorUserId: (int) $user->id,
                reasonCode: (string) $validated['reason_code'],
                confirmedAdditionalSeconds: (int) ($validated['confirmed_additional_seconds'] ?? 0),
                evidenceType: $validated['evidence_type'] ?? null,
                evidenceReference: $validated['evidence_reference'] ?? null,
            );
        } catch (DomainException $e) {
            $code = str_contains($e->getMessage(), 'UNVERIFIED_TERMINATION_EVIDENCE')
                ? 'UNVERIFIED_TERMINATION_EVIDENCE'
                : 'SESSION_RECONCILE_CONFLICT';

            return response()->json([
                'error' => [
                    'code' => $code,
                    'message' => $e->getMessage(),
                ],
            ], 409);
        }

        return response()->json(['data' => $result], 200);
    }

    /**
     * @param  list<int>  $partnerIds
     */
    private function networkBelongsToPartners(int $networkId, array $partnerIds): bool
    {
        return DB::table('networks')
            ->where('id', $networkId)
            ->whereIn('partner_id', $partnerIds)
            ->exists();
    }
}
