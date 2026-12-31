<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Finance\Services\ChartOfAccountsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Phase 22.3: Wi-Fi Roam Reports from authoritative accepted data and financial ledger.
 * Queries consumption, user/voucher activity, sessions, voucher sales, commissions,
 * entitlements, and monthly statements — distinguishing confirmed, pending, paid, and estimates.
 * NEVER presents raw-packet sums as usage; enforces strict partner and agent isolation.
 */
final class AuthoritativeReportService
{
    /** @var list<string> */
    public const REPORT_TYPES = [
        'consumption',
        'user_activity',
        'sessions',
        'sales',
        'commissions',
        'entitlements',
        'statements',
    ];

    /** @var list<string> */
    private const FINANCIAL_REPORTS = [
        'sales',
        'commissions',
        'entitlements',
        'statements',
    ];

    public function __construct(
        private readonly ScopedQueryFilterService $filterService,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     */
    public function generate(User $user, string $reportType, array $input, ?array $expectedScope = null): array
    {
        return $this->generateReport($user, $reportType, $input, $expectedScope, false);
    }

    /**
     * Fetch one complete, bounded export from a single consistent database snapshot.
     *
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}  $expectedScope
     * @return array<string, mixed>
     */
    public function generateCompleteExport(User $user, string $reportType, array $input, array $expectedScope): array
    {
        $input = array_merge($input, ['page' => 1, 'per_page' => ScopedQueryFilterService::MAX_PER_PAGE]);
        $connection = DB::connection();

        // A caller-owned transaction (including MariaDB integration tests) must
        // already have repeatable-read isolation; never silently downgrade it.
        if ($connection->transactionLevel() > 0) {
            $isolation = $connection->selectOne('SELECT @@tx_isolation AS isolation_level');
            if (($isolation->isolation_level ?? null) !== 'REPEATABLE-READ') {
                throw new \RuntimeException('EXPORT_REQUIRES_REPEATABLE_READ');
            }

            return $this->generateReport($user, $reportType, $input, $expectedScope, true);
        }

        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction(fn (): array => $this->generateReport($user, $reportType, $input, $expectedScope, true));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     */
    private function generateReport(User $user, string $reportType, array $input, ?array $expectedScope, bool $completeExport): array
    {
        $type = strtolower(trim($reportType));
        if (! in_array($type, self::REPORT_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported report type: {$reportType}");
        }

        $this->authorizeReportType($user, $type);

        return match ($type) {
            'consumption' => $this->consumptionReport($user, $input, $expectedScope, $completeExport),
            'user_activity' => $this->userActivityReport($user, $input, $expectedScope, $completeExport),
            'sessions' => $this->sessionsReport($user, $input, $expectedScope, $completeExport),
            'sales' => $this->salesReport($user, $input, $expectedScope, $completeExport),
            'commissions' => $this->commissionsReport($user, $input, $expectedScope, $completeExport),
            'entitlements' => $this->entitlementsReport($user, $input, $expectedScope, $completeExport),
            'statements' => $this->statementsReport($user, $input, $expectedScope, $completeExport),
        };
    }

    /**
     * @throws AuthorizationException
     */
    public function authorizeReportType(User $user, string $type): void
    {
        if (! in_array($type, self::REPORT_TYPES, true) || ! $user->isActiveAccount()
            || ! in_array($user->portalLayer(), ['ADMINISTRATION', 'PARTNER_READ_ONLY', 'DEFERRED_AGENT'], true)) {
            throw new AuthorizationException('Report access is not authorized.');
        }

        if ($user->hasGlobalTenantAccess()) {
            // Support agents & network ops cannot access central financial reports
            if (in_array($type, self::FINANCIAL_REPORTS, true) && ! $user->canManageFinance()) {
                throw new AuthorizationException('Finance or Super Admin role required for financial reports.');
            }

            return;
        }

        $hasPartnerScope = $user->authorizedPartnerIds() !== [];
        $hasAgentScope = $user->portalLayer() === 'DEFERRED_AGENT' && DB::table('agents')->where('user_id', $user->id)->exists();

        if (in_array($type, ['sales', 'commissions'], true)) {
            if (! $hasAgentScope) {
                throw new AuthorizationException('Agent or Finance Admin scope required for sales and commission reports.');
            }

            return;
        }

        // consumption, user_activity, sessions, entitlements, statements require partner scope for non-admins
        if (! $hasPartnerScope) {
            throw new AuthorizationException('Authorized partner scope required for this report.');
        }
    }

    /**
     * 1. Network consumption strictly from `accepted_usage_records` (NEVER raw_accounting_observations).
     *
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     */
    private function consumptionReport(User $user, array $input, ?array $expectedScope, bool $completeExport): array
    {
        $f = $this->filterService->resolve(
            user: $user,
            input: $input,
            allowedSortMap: [
                'id' => 'accepted_usage_records.id',
                'observed_at_utc' => 'accepted_usage_records.observed_at_utc',
                'delta_bytes' => 'accepted_usage_records.delta_bytes',
                'delta_seconds' => 'accepted_usage_records.delta_seconds',
            ],
            defaultSortKey: 'observed_at_utc',
            expectedScope: $expectedScope,
        );

        $query = DB::table('accepted_usage_records')
            ->join('partners', 'accepted_usage_records.partner_id', '=', 'partners.id')
            ->join('networks', 'accepted_usage_records.network_id', '=', 'networks.id')
            ->select(
                'accepted_usage_records.id',
                'accepted_usage_records.partner_id',
                'partners.display_name_en as partner_name',
                'accepted_usage_records.network_id',
                'networks.name as network_name',
                'accepted_usage_records.voucher_id',
                'accepted_usage_records.roaming_session_id',
                'accepted_usage_records.delta_bytes',
                'accepted_usage_records.delta_seconds',
                'accepted_usage_records.observed_at_utc',
            );

        $this->filterService->applyPartnerScope($query, 'accepted_usage_records.partner_id', $f['allowed_partner_ids'], $f['filter_partner_id']);
        if ($f['filter_network_id'] !== null) {
            $query->where('accepted_usage_records.network_id', $f['filter_network_id']);
        }
        $this->filterService->applyDateRange($query, 'accepted_usage_records.observed_at_utc', $f['date_from_utc'], $f['date_to_utc']);
        $this->filterService->applySearch($query, $f['search'], ['partners.display_name_en', 'networks.name', 'accepted_usage_records.idempotency_key']);

        $paged = $this->filterService->paginate($query, $f['sort_column'], $f['sort_dir'], $f['page'], $f['per_page'], 'accepted_usage_records.id', $completeExport);

        $totalsRow = $query->cloneWithout(['columns', 'orders'])
            ->selectRaw('COALESCE(SUM(accepted_usage_records.delta_bytes), 0) as confirmed_bytes, COALESCE(SUM(accepted_usage_records.delta_seconds), 0) as confirmed_seconds, COUNT(*) as record_count')
            ->first();

        return [
            'report_type' => 'consumption',
            'authoritative_source' => 'accepted_usage_records',
            'raw_packet_sums_excluded' => true,
            'totals' => [
                'confirmed_bytes' => (int) ($totalsRow->confirmed_bytes ?? 0),
                'confirmed_seconds' => (int) ($totalsRow->confirmed_seconds ?? 0),
                'accepted_records_count' => (int) ($totalsRow->record_count ?? 0),
            ],
            'rows' => $paged['items'],
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * 2. User / voucher activity distinguishing confirmed vs reserved (pending) vs uncertain (estimated).
     *
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     */
    private function userActivityReport(User $user, array $input, ?array $expectedScope, bool $completeExport): array
    {
        $f = $this->filterService->resolve(
            user: $user,
            input: $input,
            allowedSortMap: [
                'voucher_id' => 'vouchers.id',
                'status' => 'vouchers.status',
                'confirmed_bytes_consumed' => 'voucher_quotas.confirmed_bytes_consumed',
                'activated_at_utc' => 'vouchers.activated_at_utc',
                'first_activity_at_utc' => 'vouchers.activated_at_utc',
            ],
            defaultSortKey: 'voucher_id',
            expectedScope: $expectedScope,
        );

        if ($f['allowed_partner_ids'] !== null || $f['filter_partner_id'] !== null || $f['filter_network_id'] !== null) {
            return $this->scopedUserActivityReport($f, $completeExport);
        }

        $query = DB::table('vouchers')
            ->join('voucher_quotas', 'vouchers.id', '=', 'voucher_quotas.voucher_id')
            ->select(
                'vouchers.id as voucher_id',
                'vouchers.uuid as voucher_uuid',
                'vouchers.status',
                'vouchers.activated_at_utc',
                'vouchers.expires_at_utc',
                'voucher_quotas.total_bytes_granted',
                'voucher_quotas.confirmed_bytes_consumed',
                'voucher_quotas.active_bytes_reserved',
                'voucher_quotas.uncertain_bytes_locked',
                'voucher_quotas.total_seconds_granted',
                'voucher_quotas.confirmed_seconds_consumed',
            );

        if ($f['status'] !== null) {
            $query->where('vouchers.status', $f['status']);
        }
        $this->filterService->applyDateRange($query, 'vouchers.created_at', $f['date_from_utc'], $f['date_to_utc']);
        $this->filterService->applySearch($query, $f['search'], ['vouchers.uuid']);

        $paged = $this->filterService->paginate($query, $f['sort_column'], $f['sort_dir'], $f['page'], $f['per_page'], 'vouchers.id', $completeExport);

        $totalsRow = $query->cloneWithout(['columns', 'orders'])
            ->selectRaw('
                COALESCE(SUM(voucher_quotas.confirmed_bytes_consumed), 0) as confirmed_bytes,
                COALESCE(SUM(voucher_quotas.active_bytes_reserved), 0) as pending_reserved_bytes,
                COALESCE(SUM(voucher_quotas.uncertain_bytes_locked), 0) as estimated_uncertain_bytes,
                COUNT(*) as voucher_count
            ')
            ->first();

        return [
            'report_type' => 'user_activity',
            'authoritative_source' => 'voucher_quotas',
            'totals' => [
                'voucher_count' => (int) ($totalsRow->voucher_count ?? 0),
                'confirmed_bytes' => (int) ($totalsRow->confirmed_bytes ?? 0),
                'pending_reserved_bytes' => (int) ($totalsRow->pending_reserved_bytes ?? 0),
                'estimated_uncertain_bytes' => (int) ($totalsRow->estimated_uncertain_bytes ?? 0),
            ],
            'rows' => $paged['items'],
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * Network-scoped activity is not the voucher's global quota or lifecycle.
     * Aggregate accepted deltas separately from sessions to avoid multiplying usage.
     * Reservation byte amounts also depend on global remaining quota and are not exposed.
     *
     * @param  array{
     *     allowed_partner_ids: list<int>|null,
     *     filter_partner_id: int|null,
     *     filter_network_id: int|null,
     *     date_from_utc: Carbon|null,
     *     date_to_utc: Carbon|null,
     *     status: string|null,
     *     search: string|null,
     *     sort_by: string,
     *     sort_dir: 'asc'|'desc',
     *     page: int,
     *     per_page: int
     * }  $f
     * @return array<string, mixed>
     */
    private function scopedUserActivityReport(array $f, bool $completeExport): array
    {
        $usage = DB::table('accepted_usage_records')
            ->select('voucher_id', 'observed_at_utc as activity_at_utc')
            ->selectRaw('delta_bytes as confirmed_bytes, delta_seconds as confirmed_seconds, 0 as active_count, 0 as uncertain_count');
        $this->filterService->applyPartnerScope($usage, 'partner_id', $f['allowed_partner_ids'], $f['filter_partner_id']);
        $this->filterService->applyDateRange($usage, 'observed_at_utc', $f['date_from_utc'], $f['date_to_utc']);

        // Historical network attribution comes from the session, not a router's current ownership.
        $sessions = DB::table('roaming_sessions')
            ->join('quota_reservations', 'roaming_sessions.reservation_id', '=', 'quota_reservations.id')
            ->select('roaming_sessions.voucher_id', 'roaming_sessions.started_at_utc as activity_at_utc')
            ->selectRaw("
                0 as confirmed_bytes, 0 as confirmed_seconds,
                CASE WHEN quota_reservations.state = 'ACTIVE' THEN 1 ELSE 0 END as active_count,
                CASE WHEN quota_reservations.state = 'UNCERTAIN' THEN 1 ELSE 0 END as uncertain_count
            ");
        $this->filterService->applyPartnerScope($sessions, 'roaming_sessions.partner_id', $f['allowed_partner_ids'], $f['filter_partner_id']);
        $this->filterService->applyDateRange($sessions, 'roaming_sessions.started_at_utc', $f['date_from_utc'], $f['date_to_utc']);
        if ($f['filter_network_id'] !== null) {
            $usage->where('network_id', $f['filter_network_id']);
            $sessions->where('roaming_sessions.network_id', $f['filter_network_id']);
        }

        $activity = DB::query()
            ->fromSub($usage->unionAll($sessions), 'events')
            ->groupBy('events.voucher_id')
            ->select('events.voucher_id')
            ->selectRaw("
                MIN(events.activity_at_utc) as first_activity_at_utc,
                SUM(events.confirmed_bytes) as confirmed_bytes_consumed,
                SUM(events.confirmed_seconds) as confirmed_seconds_consumed,
                SUM(events.active_count) as active_session_count,
                SUM(events.uncertain_count) as uncertain_session_count,
                CASE
                    WHEN SUM(events.active_count) > 0 THEN 'ACTIVE'
                    WHEN SUM(events.uncertain_count) > 0 THEN 'UNCERTAIN'
                    ELSE 'HISTORICAL'
                END as status
            ");

        $query = DB::query()
            ->fromSub($activity, 'activity')
            ->join('vouchers', 'activity.voucher_id', '=', 'vouchers.id')
            ->select(
                'activity.voucher_id',
                'vouchers.uuid as voucher_uuid',
                'activity.status',
                'activity.first_activity_at_utc',
                'activity.confirmed_bytes_consumed',
                'activity.confirmed_seconds_consumed',
                'activity.active_session_count',
                'activity.uncertain_session_count',
            )
            ->selectRaw('NULL as activated_at_utc, NULL as expires_at_utc, NULL as total_bytes_granted, NULL as active_bytes_reserved, NULL as uncertain_bytes_locked, NULL as total_seconds_granted');

        if ($f['status'] !== null) {
            $query->where('activity.status', $f['status']);
        }
        $this->filterService->applySearch($query, $f['search'], ['vouchers.uuid']);

        $sortColumn = match ($f['sort_by']) {
            'confirmed_bytes_consumed' => 'activity.confirmed_bytes_consumed',
            'status' => 'activity.status',
            'activated_at_utc', 'first_activity_at_utc' => 'activity.first_activity_at_utc',
            default => 'activity.voucher_id',
        };
        $paged = $this->filterService->paginate($query, $sortColumn, $f['sort_dir'], $f['page'], $f['per_page'], 'activity.voucher_id', $completeExport);

        $totalsRow = $query->cloneWithout(['columns', 'orders'])
            ->selectRaw('
                COUNT(*) as voucher_count,
                COALESCE(SUM(activity.confirmed_bytes_consumed), 0) as confirmed_bytes,
                COALESCE(SUM(activity.confirmed_seconds_consumed), 0) as confirmed_seconds,
                COALESCE(SUM(activity.active_session_count), 0) as active_session_count,
                COALESCE(SUM(activity.uncertain_session_count), 0) as uncertain_session_count
            ')
            ->first();

        // SUM() returns DECIMAL in MariaDB; preserve numeric row values in the API as before.
        $rows = array_map(static function (object $row): array {
            $item = (array) $row;
            foreach (['confirmed_bytes_consumed', 'confirmed_seconds_consumed', 'active_session_count', 'uncertain_session_count'] as $key) {
                $item[$key] = (int) $item[$key];
            }

            return $item;
        }, $paged['items']);

        return [
            'report_type' => 'user_activity',
            'authoritative_source' => 'accepted_usage_records+roaming_sessions+quota_reservations',
            'totals' => [
                'voucher_count' => (int) ($totalsRow->voucher_count ?? 0),
                'confirmed_bytes' => (int) ($totalsRow->confirmed_bytes ?? 0),
                'confirmed_seconds' => (int) ($totalsRow->confirmed_seconds ?? 0),
                'pending_reserved_bytes' => null,
                'estimated_uncertain_bytes' => null,
                'active_session_count' => (int) ($totalsRow->active_session_count ?? 0),
                'uncertain_session_count' => (int) ($totalsRow->uncertain_session_count ?? 0),
            ],
            'rows' => $rows,
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * 3. Roaming sessions distinguishing closed/confirmed vs active/pending vs uncertain.
     *
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     */
    private function sessionsReport(User $user, array $input, ?array $expectedScope, bool $completeExport): array
    {
        $f = $this->filterService->resolve(
            user: $user,
            input: $input,
            allowedSortMap: [
                'id' => 'roaming_sessions.id',
                'started_at_utc' => 'roaming_sessions.started_at_utc',
                'last_accepted_octets' => 'roaming_sessions.last_accepted_octets',
                'state' => 'roaming_sessions.state',
            ],
            defaultSortKey: 'started_at_utc',
            expectedScope: $expectedScope,
        );

        $query = DB::table('roaming_sessions')
            ->join('networks', 'roaming_sessions.network_id', '=', 'networks.id')
            ->select(
                'roaming_sessions.id',
                'roaming_sessions.session_uuid',
                'roaming_sessions.voucher_id',
                'roaming_sessions.partner_id',
                'roaming_sessions.network_id',
                'networks.name as network_name',
                'roaming_sessions.state',
                'roaming_sessions.last_accepted_octets',
                'roaming_sessions.last_accepted_seconds',
                'roaming_sessions.started_at_utc',
                'roaming_sessions.stopped_at_utc',
            );

        $this->filterService->applyPartnerScope($query, 'roaming_sessions.partner_id', $f['allowed_partner_ids'], $f['filter_partner_id']);
        if ($f['filter_network_id'] !== null) {
            $query->where('roaming_sessions.network_id', $f['filter_network_id']);
        }
        if ($f['status'] !== null) {
            $query->where('roaming_sessions.state', $f['status']);
        }
        $this->filterService->applyDateRange($query, 'roaming_sessions.started_at_utc', $f['date_from_utc'], $f['date_to_utc']);
        $this->filterService->applySearch($query, $f['search'], ['roaming_sessions.acct_session_id', 'roaming_sessions.nas_identifier', 'networks.name']);

        $paged = $this->filterService->paginate($query, $f['sort_column'], $f['sort_dir'], $f['page'], $f['per_page'], 'roaming_sessions.id', $completeExport);

        $totalsRow = $query->cloneWithout(['columns', 'orders'])
            ->selectRaw("
                COUNT(*) as total_sessions,
                SUM(CASE WHEN roaming_sessions.state IN ('CLOSED_VERIFIED', 'CLOSED_RECONCILED') THEN 1 ELSE 0 END) as confirmed_closed_count,
                SUM(CASE WHEN roaming_sessions.state = 'ACTIVE' THEN 1 ELSE 0 END) as pending_active_count,
                SUM(CASE WHEN roaming_sessions.state = 'UNCERTAIN' THEN 1 ELSE 0 END) as estimated_uncertain_count,
                COALESCE(SUM(roaming_sessions.last_accepted_octets), 0) as accepted_octets_total
            ")
            ->first();

        return [
            'report_type' => 'sessions',
            'authoritative_source' => 'roaming_sessions',
            'totals' => [
                'total_sessions' => (int) ($totalsRow->total_sessions ?? 0),
                'confirmed_closed_count' => (int) ($totalsRow->confirmed_closed_count ?? 0),
                'pending_active_count' => (int) ($totalsRow->pending_active_count ?? 0),
                'estimated_uncertain_count' => (int) ($totalsRow->estimated_uncertain_count ?? 0),
                'accepted_octets_total' => (int) ($totalsRow->accepted_octets_total ?? 0),
            ],
            'rows' => $paged['items'],
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * 4. Voucher sales strictly from `sales_orders` + `refund_requests` (agent-isolated).
     *
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     */
    private function salesReport(User $user, array $input, ?array $expectedScope, bool $completeExport): array
    {
        $f = $this->filterService->resolve(
            user: $user,
            input: $input,
            allowedSortMap: [
                'id' => 'sales_orders.id',
                'sold_at_utc' => 'sales_orders.sold_at_utc',
                'gross_amount' => 'sales_orders.gross_amount',
                'commission_amount' => 'sales_orders.commission_amount',
            ],
            defaultSortKey: 'sold_at_utc',
            expectedScope: $expectedScope,
        );

        $query = DB::table('sales_orders')
            ->leftJoin('agents', 'sales_orders.agent_id', '=', 'agents.id')
            ->select(
                'sales_orders.id',
                'sales_orders.sale_reference',
                'sales_orders.agent_id',
                'agents.display_name as agent_name',
                'sales_orders.voucher_id',
                'sales_orders.gross_amount',
                'sales_orders.commission_amount',
                'sales_orders.currency_code',
                'sales_orders.payment_method',
                'sales_orders.journal_entry_id',
                'sales_orders.sold_at_utc',
            );

        if ($f['filter_agent_id'] !== null) {
            $query->where('sales_orders.agent_id', $f['filter_agent_id']);
        }
        $this->filterService->applyDateRange($query, 'sales_orders.sold_at_utc', $f['date_from_utc'], $f['date_to_utc']);
        $this->filterService->applySearch($query, $f['search'], ['sales_orders.sale_reference', 'sales_orders.payment_reference', 'agents.display_name']);

        $currency = $this->resolveCurrency($query, 'sales_orders.currency_code', $input);
        $paged = $this->filterService->paginate($query, $f['sort_column'], $f['sort_dir'], $f['page'], $f['per_page'], 'sales_orders.id', $completeExport);

        $totalsRow = $query->cloneWithout(['columns', 'orders'])->selectRaw('
            COUNT(*) as sales_count,
            COALESCE(SUM(sales_orders.gross_amount), 0) as gross_amount,
            COALESCE(SUM(sales_orders.commission_amount), 0) as commission_amount
        ')->first();
        $refunds = DB::table('refund_requests')
            ->whereIn('sales_order_id', (clone $query)->reorder()->select('sales_orders.id'))
            ->selectRaw("
                COALESCE(SUM(CASE WHEN status = 'PENDING' THEN refunded_amount ELSE 0 END), 0) as pending_amount,
                COALESCE(SUM(CASE WHEN status = 'APPROVED' THEN refunded_amount ELSE 0 END), 0) as approved_amount
            ")->first();

        return [
            'report_type' => 'sales',
            'authoritative_source' => 'sales_orders',
            'currency_code' => $currency,
            'totals' => [
                'sales_count' => (int) ($totalsRow->sales_count ?? 0),
                'confirmed_gross_amount' => $this->decimalTotal($totalsRow->gross_amount ?? 0),
                'confirmed_commission_amount' => $this->decimalTotal($totalsRow->commission_amount ?? 0),
                'pending_refund_amount' => $this->decimalTotal($refunds->pending_amount ?? 0),
                'approved_refund_amount' => $this->decimalTotal($refunds->approved_amount ?? 0),
            ],
            'rows' => $paged['items'],
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * 5. Agent commissions distinguishing EARNED (pending payout) vs PAID vs REVERSED.
     *
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     */
    private function commissionsReport(User $user, array $input, ?array $expectedScope, bool $completeExport): array
    {
        $f = $this->filterService->resolve(
            user: $user,
            input: $input,
            allowedSortMap: [
                'id' => 'agent_commission_records.id',
                'created_at' => 'agent_commission_records.created_at',
                'commission_amount' => 'agent_commission_records.commission_amount',
                'status' => 'agent_commission_records.status',
            ],
            defaultSortKey: 'id',
            expectedScope: $expectedScope,
        );

        $query = DB::table('agent_commission_records')
            ->join('agents', 'agent_commission_records.agent_id', '=', 'agents.id')
            ->select(
                'agent_commission_records.id',
                'agent_commission_records.sales_order_id',
                'agent_commission_records.agent_id',
                'agents.display_name as agent_name',
                'agent_commission_records.gross_sale_amount',
                'agent_commission_records.commission_amount',
                'agent_commission_records.currency_code',
                'agent_commission_records.status',
                'agent_commission_records.journal_entry_id',
                'agent_commission_records.created_at',
            );

        if ($f['filter_agent_id'] !== null) {
            $query->where('agent_commission_records.agent_id', $f['filter_agent_id']);
        }
        if ($f['status'] !== null) {
            $query->where('agent_commission_records.status', $f['status']);
        }
        $this->filterService->applyDateRange($query, 'agent_commission_records.created_at', $f['date_from_utc'], $f['date_to_utc']);
        $this->filterService->applySearch($query, $f['search'], ['agents.display_name', 'agents.agent_code']);

        $currency = $this->resolveCurrency($query, 'agent_commission_records.currency_code', $input);
        $paged = $this->filterService->paginate($query, $f['sort_column'], $f['sort_dir'], $f['page'], $f['per_page'], 'agent_commission_records.id', $completeExport);

        $totalsRow = $query->cloneWithout(['columns', 'orders'])->selectRaw("
            COUNT(*) as records_count,
            COALESCE(SUM(CASE WHEN agent_commission_records.status = 'EARNED' THEN commission_amount ELSE 0 END), 0) as earned_amount,
            COALESCE(SUM(CASE WHEN agent_commission_records.status = 'PAID' THEN commission_amount ELSE 0 END), 0) as paid_amount,
            COALESCE(SUM(CASE WHEN agent_commission_records.status = 'REVERSED' THEN commission_amount ELSE 0 END), 0) as reversed_amount
        ")->first();

        return [
            'report_type' => 'commissions',
            'authoritative_source' => 'agent_commission_records',
            'currency_code' => $currency,
            'totals' => [
                'records_count' => (int) ($totalsRow->records_count ?? 0),
                'earned_pending_payout_amount' => $this->decimalTotal($totalsRow->earned_amount ?? 0),
                'paid_amount' => $this->decimalTotal($totalsRow->paid_amount ?? 0),
                'reversed_amount' => $this->decimalTotal($totalsRow->reversed_amount ?? 0),
            ],
            'rows' => $paged['items'],
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * 6. Partner entitlements from `partner_entitlements` (ledger-backed, partner-isolated).
     *
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     */
    private function entitlementsReport(User $user, array $input, ?array $expectedScope, bool $completeExport): array
    {
        $f = $this->filterService->resolve(
            user: $user,
            input: $input,
            allowedSortMap: [
                'id' => 'partner_entitlements.id',
                'created_at' => 'partner_entitlements.created_at',
                'gross_amount' => 'partner_entitlements.gross_amount',
                'billable_bytes' => 'partner_entitlements.billable_bytes',
            ],
            defaultSortKey: 'id',
            expectedScope: $expectedScope,
        );

        $query = DB::table('partner_entitlements')
            ->join('partners', 'partner_entitlements.partner_id', '=', 'partners.id')
            ->join('accounting_periods', 'partner_entitlements.accounting_period_id', '=', 'accounting_periods.id')
            ->select(
                'partner_entitlements.id',
                'partner_entitlements.partner_id',
                'partners.display_name_en as partner_name',
                'accounting_periods.period_code',
                'partner_entitlements.accepted_usage_id',
                'partner_entitlements.billable_bytes',
                'partner_entitlements.gross_amount',
                'partner_entitlements.currency_code',
                'partner_entitlements.status',
                'partner_entitlements.journal_entry_id',
                'partner_entitlements.created_at',
            );

        $this->filterService->applyPartnerScope($query, 'partner_entitlements.partner_id', $f['allowed_partner_ids'], $f['filter_partner_id']);
        if ($f['status'] !== null) {
            $query->where('partner_entitlements.status', $f['status']);
        }
        $this->filterService->applyDateRange($query, 'partner_entitlements.created_at', $f['date_from_utc'], $f['date_to_utc']);
        $this->filterService->applySearch($query, $f['search'], ['partners.display_name_en', 'accounting_periods.period_code', 'partner_entitlements.idempotency_key']);

        $currency = $this->resolveCurrency($query, 'partner_entitlements.currency_code', $input);
        $paged = $this->filterService->paginate($query, $f['sort_column'], $f['sort_dir'], $f['page'], $f['per_page'], 'partner_entitlements.id', $completeExport);

        $totalsRow = $query->cloneWithout(['columns', 'orders'])->selectRaw("
            COUNT(*) as records_count,
            COALESCE(SUM(partner_entitlements.billable_bytes), 0) as billable_bytes,
            COALESCE(SUM(CASE WHEN partner_entitlements.status = 'CONFIRMED' THEN gross_amount ELSE 0 END), 0) as confirmed_amount,
            COALESCE(SUM(CASE WHEN partner_entitlements.status <> 'CONFIRMED' THEN gross_amount ELSE 0 END), 0) as adjusted_amount
        ")->first();

        return [
            'report_type' => 'entitlements',
            'authoritative_source' => 'partner_entitlements',
            'currency_code' => $currency,
            'totals' => [
                'records_count' => (int) ($totalsRow->records_count ?? 0),
                'billable_bytes' => (int) ($totalsRow->billable_bytes ?? 0),
                'confirmed_amount' => $this->decimalTotal($totalsRow->confirmed_amount ?? 0),
                'adjusted_amount' => $this->decimalTotal($totalsRow->adjusted_amount ?? 0),
            ],
            'rows' => $paged['items'],
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * 7. Monthly statements distinguishing confirmed (RECONCILED/ARCHIVED) vs pending (OPEN/UNDER_REVIEW) vs paid.
     *
     * @param  array<string, mixed>  $input
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array<string, mixed>
     */
    private function statementsReport(User $user, array $input, ?array $expectedScope, bool $completeExport): array
    {
        $f = $this->filterService->resolve(
            user: $user,
            input: $input,
            allowedSortMap: [
                'id' => 'monthly_statements.id',
                'period_code' => 'accounting_periods.period_code',
                'net_payable_amount' => 'monthly_statements.net_payable_amount',
                'paid_amount' => 'monthly_statements.paid_amount',
                'lifecycle_status' => 'monthly_statements.lifecycle_status',
            ],
            defaultSortKey: 'id',
            expectedScope: $expectedScope,
        );

        $query = DB::table('monthly_statements')
            ->join('partners', 'monthly_statements.partner_id', '=', 'partners.id')
            ->join('accounting_periods', 'monthly_statements.accounting_period_id', '=', 'accounting_periods.id')
            ->select(
                'monthly_statements.id',
                'monthly_statements.statement_uuid',
                'monthly_statements.partner_id',
                'partners.display_name_en as partner_name',
                'accounting_periods.period_code',
                'monthly_statements.lifecycle_status',
                'monthly_statements.payment_status',
                'monthly_statements.total_confirmed_bytes',
                'monthly_statements.gross_entitlement_amount',
                'monthly_statements.adjustments_amount',
                'monthly_statements.holds_amount',
                'monthly_statements.net_payable_amount',
                'monthly_statements.paid_amount',
                'monthly_statements.currency_code',
                'monthly_statements.created_at',
            );

        $this->filterService->applyPartnerScope($query, 'monthly_statements.partner_id', $f['allowed_partner_ids'], $f['filter_partner_id']);
        if ($f['status'] !== null) {
            $query->where('monthly_statements.lifecycle_status', $f['status']);
        }
        $this->filterService->applyDateRange($query, 'monthly_statements.created_at', $f['date_from_utc'], $f['date_to_utc']);
        $this->filterService->applySearch($query, $f['search'], ['partners.display_name_en', 'accounting_periods.period_code', 'monthly_statements.statement_uuid']);

        $currency = $this->resolveCurrency($query, 'monthly_statements.currency_code', $input);
        $paged = $this->filterService->paginate($query, $f['sort_column'], $f['sort_dir'], $f['page'], $f['per_page'], 'monthly_statements.id', $completeExport);

        $totalsRow = $query->cloneWithout(['columns', 'orders'])->selectRaw("
            COUNT(*) as statements_count,
            COALESCE(SUM(CASE WHEN lifecycle_status IN ('RECONCILED', 'ARCHIVED') THEN net_payable_amount ELSE 0 END), 0) as confirmed_payable,
            COALESCE(SUM(CASE WHEN lifecycle_status NOT IN ('RECONCILED', 'ARCHIVED') THEN net_payable_amount ELSE 0 END), 0) as pending_payable,
            COALESCE(SUM(paid_amount), 0) as paid_amount,
            COALESCE(SUM(holds_amount), 0) as holds_amount,
            COALESCE(SUM(net_payable_amount - paid_amount), 0) as unpaid_balance
        ")->first();

        return [
            'report_type' => 'statements',
            'authoritative_source' => 'monthly_statements',
            'currency_code' => $currency,
            'totals' => [
                'statements_count' => (int) ($totalsRow->statements_count ?? 0),
                'confirmed_net_payable_amount' => $this->decimalTotal($totalsRow->confirmed_payable ?? 0),
                'pending_review_payable_amount' => $this->decimalTotal($totalsRow->pending_payable ?? 0),
                'paid_amount' => $this->decimalTotal($totalsRow->paid_amount ?? 0),
                'unpaid_balance_amount' => $this->decimalTotal($totalsRow->unpaid_balance ?? 0),
                'holds_amount' => $this->decimalTotal($totalsRow->holds_amount ?? 0),
            ],
            'rows' => $paged['items'],
            'pagination' => $paged['pagination'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolveCurrency(Builder $query, string $column, array $input): string
    {
        $requested = $input['currency_code'] ?? null;
        if ($requested !== null && $requested !== '') {
            if (! is_string($requested) || ! in_array(strtoupper(trim($requested)), ChartOfAccountsService::APPROVED_CURRENCIES, true)) {
                throw ValidationException::withMessages(['currency_code' => ['Unsupported report currency.']]);
            }
            $currency = strtoupper(trim($requested));
        } else {
            $currencies = (clone $query)->reorder()->select($column)->distinct()->limit(2)->pluck($column);
            if ($currencies->count() > 1) {
                throw ValidationException::withMessages(['currency_code' => ['Select one currency; monetary totals cannot combine different currencies.']]);
            }

            $currency = (string) ($currencies->first() ?? config('wifi_roam.default_currency', 'YER'));
        }

        $query->where($column, $currency);

        return $currency;
    }

    private function decimalTotal(mixed $amount): string
    {
        return bcadd('0.0000', (string) $amount, 4);
    }
}
