<?php

declare(strict_types=1);

namespace App\Modules\Roaming\Services;

use Illuminate\Support\Facades\DB;

final class SessionQueryService
{
    private const UNIFIED_FUNDING_TYPES = [
        'COMMERCIAL_PREPAID',
        'PROMO_PLATFORM',
        'PROMO_PARTNER',
    ];

    /**
     * Query active or historical unified roaming sessions with strict tenant scoping (Phase 13.7).
     * Local-only vouchers are excluded by design; sensitive verifiers/tokens are never returned.
     *
     * @return list<array<string, mixed>>
     */
    public function listSessions(
        ?int $partnerId = null,
        ?string $scope = null,
        ?int $networkId = null,
        int $limit = 100,
    ): array {
        $query = DB::table('roaming_sessions')
            ->join('vouchers', 'roaming_sessions.voucher_id', '=', 'vouchers.id')
            ->join('networks', 'roaming_sessions.network_id', '=', 'networks.id')
            ->join('routers', 'roaming_sessions.router_id', '=', 'routers.id')
            ->leftJoin('voucher_customer_links', 'vouchers.id', '=', 'voucher_customer_links.voucher_id')
            ->whereIn('vouchers.funding_type', self::UNIFIED_FUNDING_TYPES);

        if ($partnerId !== null) {
            $query->where('roaming_sessions.partner_id', $partnerId);
        }

        if ($networkId !== null) {
            $query->where('roaming_sessions.network_id', $networkId);
        }

        if ($scope === 'active') {
            $query->whereIn('roaming_sessions.state', [
                SessionStateMachine::STATE_PENDING_AUTH,
                SessionStateMachine::STATE_ACTIVE,
                SessionStateMachine::STATE_DISCONNECT_REQUESTED,
                SessionStateMachine::STATE_STALE,
                SessionStateMachine::STATE_UNCERTAIN,
            ]);
        } elseif ($scope === 'historical') {
            $query->whereIn('roaming_sessions.state', [
                SessionStateMachine::STATE_CLOSED_VERIFIED,
                SessionStateMachine::STATE_CLOSED_RECONCILED,
            ]);
        }

        $rows = $query
            ->select(
                'roaming_sessions.id',
                'roaming_sessions.session_uuid',
                'roaming_sessions.partner_id',
                'roaming_sessions.network_id',
                'networks.code as network_code',
                'networks.name as network_name',
                'roaming_sessions.router_id',
                'routers.nas_identifier',
                'vouchers.uuid as voucher_uuid',
                'voucher_customer_links.customer_user_id',
                'roaming_sessions.state',
                'roaming_sessions.last_accepted_octets',
                'roaming_sessions.last_accepted_seconds',
                'roaming_sessions.started_at_utc',
                'roaming_sessions.last_interim_at_utc',
                'roaming_sessions.stopped_at_utc',
                'roaming_sessions.terminate_cause',
            )
            ->orderByDesc('roaming_sessions.id')
            ->limit(max(1, min($limit, 500)))
            ->get();

        $results = [];
        foreach ($rows as $row) {
            $results[] = [
                'id' => (int) $row->id,
                'session_uuid' => (string) $row->session_uuid,
                'partner_id' => (int) $row->partner_id,
                'network_id' => (int) $row->network_id,
                'network_code' => (string) $row->network_code,
                'network_name' => (string) $row->network_name,
                'router_id' => (int) $row->router_id,
                'nas_identifier' => (string) $row->nas_identifier,
                'voucher_uuid' => (string) $row->voucher_uuid,
                'holder_type' => $row->customer_user_id !== null ? 'VERIFIED_CUSTOMER_ACCOUNT' : 'GUEST_UNKNOWN_PERSON',
                'state' => (string) $row->state,
                'last_accepted_octets' => (int) $row->last_accepted_octets,
                'last_accepted_seconds' => (int) $row->last_accepted_seconds,
                'started_at_utc' => (string) $row->started_at_utc,
                'last_interim_at_utc' => $row->last_interim_at_utc ? (string) $row->last_interim_at_utc : null,
                'stopped_at_utc' => $row->stopped_at_utc ? (string) $row->stopped_at_utc : null,
                'terminate_cause' => $row->terminate_cause ? (string) $row->terminate_cause : null,
            ];
        }

        return $results;
    }

    /**
     * Compute tenant-scoped unified roaming statistics (Phase 13.7).
     * Explicitly separates verified optional-account customers from unbound guest vouchers
     * representing unknown people, and excludes local-only vouchers.
     *
     * @return array<string, mixed>
     */
    public function statistics(?int $partnerId = null, ?int $networkId = null): array
    {
        $query = DB::table('roaming_sessions')
            ->join('vouchers', 'roaming_sessions.voucher_id', '=', 'vouchers.id')
            ->leftJoin('voucher_customer_links', 'vouchers.id', '=', 'voucher_customer_links.voucher_id')
            ->whereIn('vouchers.funding_type', self::UNIFIED_FUNDING_TYPES);

        if ($partnerId !== null) {
            $query->where('roaming_sessions.partner_id', $partnerId);
        }

        if ($networkId !== null) {
            $query->where('roaming_sessions.network_id', $networkId);
        }

        $stats = $query
            ->selectRaw("
                COUNT(roaming_sessions.id) AS total_sessions_count,
                SUM(CASE WHEN roaming_sessions.state IN ('PENDING_AUTH', 'ACTIVE', 'DISCONNECT_REQUESTED', 'STALE') THEN 1 ELSE 0 END) AS active_sessions_count,
                SUM(CASE WHEN roaming_sessions.state = 'UNCERTAIN' THEN 1 ELSE 0 END) AS uncertain_sessions_count,
                SUM(CASE WHEN roaming_sessions.state IN ('CLOSED_VERIFIED', 'CLOSED_RECONCILED') THEN 1 ELSE 0 END) AS historical_sessions_count,
                COUNT(DISTINCT roaming_sessions.voucher_id) AS distinct_unified_vouchers_count,
                COUNT(DISTINCT voucher_customer_links.customer_user_id) AS verified_optional_account_customers_count,
                COUNT(DISTINCT CASE WHEN voucher_customer_links.customer_user_id IS NULL THEN roaming_sessions.voucher_id END) AS guest_vouchers_unknown_holders_count
            ")
            ->first();

        return [
            'scope' => 'UNIFIED_ROAMING_ONLY',
            'local_only_vouchers_excluded' => true,
            'partner_id' => $partnerId,
            'network_id' => $networkId,
            'total_sessions_count' => (int) ($stats->total_sessions_count ?? 0),
            'active_sessions_count' => (int) ($stats->active_sessions_count ?? 0),
            'uncertain_sessions_count' => (int) ($stats->uncertain_sessions_count ?? 0),
            'historical_sessions_count' => (int) ($stats->historical_sessions_count ?? 0),
            'distinct_unified_vouchers_count' => (int) ($stats->distinct_unified_vouchers_count ?? 0),
            'verified_optional_account_customers_count' => (int) ($stats->verified_optional_account_customers_count ?? 0),
            'guest_vouchers_unknown_holders_count' => (int) ($stats->guest_vouchers_unknown_holders_count ?? 0),
            'guest_identity_note' => 'Guest vouchers are counted as distinct vouchers representing unknown holders, never inferred unique individuals.',
        ];
    }
}
