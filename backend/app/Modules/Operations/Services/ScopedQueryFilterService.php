<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Phase 22.4: Unified shared search, filtering, sorting, pagination, and date-range service
 * enforcing the server-side authorization model so client parameters can never bypass tenant scope.
 */
final class ScopedQueryFilterService
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    public const MAX_EXPORT_ROWS = 10000;

    public const MAX_DATE_RANGE_DAYS = 366;

    /**
     * Resolve and validate shared query parameters + server-side tenant scope.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $allowedSortMap  Maps public sort key => SQL column
     * @param  array{partner_ids: list<int>|null, agent_id: int|null}|null  $expectedScope
     * @return array{
     *     scope_mode: 'GLOBAL'|'PARTNER'|'AGENT',
     *     allowed_partner_ids: list<int>|null,
     *     filter_partner_id: int|null,
     *     filter_network_id: int|null,
     *     allowed_agent_id: int|null,
     *     filter_agent_id: int|null,
     *     status: string|null,
     *     search: string|null,
     *     date_from_utc: Carbon|null,
     *     date_to_utc: Carbon|null,
     *     sort_by: string,
     *     sort_column: string,
     *     sort_dir: 'asc'|'desc',
     *     page: int,
     *     per_page: int
     * }
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function resolve(
        User $user,
        array $input,
        array $allowedSortMap,
        string $defaultSortKey,
        string $defaultSortDir = 'desc',
        int $maxRangeDays = self::MAX_DATE_RANGE_DAYS,
        ?array $expectedScope = null,
    ): array {
        $requestedPartnerId = isset($input['partner_id']) && $input['partner_id'] !== ''
            ? (int) $input['partner_id']
            : null;
        $requestedNetworkId = isset($input['network_id']) && $input['network_id'] !== ''
            ? (int) $input['network_id']
            : null;
        $requestedAgentId = isset($input['agent_id']) && $input['agent_id'] !== ''
            ? (int) $input['agent_id']
            : null;

        $scopeMode = 'GLOBAL';
        $allowedPartnerIds = null;
        $allowedAgentId = null;

        if (! $user->hasGlobalTenantAccess()) {
            $partnerIds = $user->authorizedPartnerIds();
            $agentRecord = DB::table('agents')->where('user_id', $user->id)->first();
            $agentId = $agentRecord ? (int) $agentRecord->id : null;

            if ($partnerIds !== []) {
                $scopeMode = 'PARTNER';
                $allowedPartnerIds = $partnerIds;

                if ($requestedPartnerId !== null && ! in_array($requestedPartnerId, $partnerIds, true)) {
                    throw new AuthorizationException('Client partner_id parameter cannot bypass authorized tenant scope.');
                }

                if ($requestedNetworkId !== null) {
                    $networkOwner = DB::table('networks')->where('id', $requestedNetworkId)->value('partner_id');
                    if ($networkOwner === null || ! in_array((int) $networkOwner, $partnerIds, true)) {
                        throw new AuthorizationException('Client network_id parameter cannot bypass authorized tenant scope.');
                    }
                }

                if ($requestedAgentId !== null && ($agentId === null || $requestedAgentId !== $agentId)) {
                    throw new AuthorizationException('Client agent_id parameter cannot bypass authorized scope.');
                }
                $allowedAgentId = $agentId;
            } elseif ($agentId !== null) {
                $scopeMode = 'AGENT';
                $allowedAgentId = $agentId;

                if ($requestedAgentId !== null && $requestedAgentId !== $agentId) {
                    throw new AuthorizationException('Client agent_id parameter cannot bypass authorized agent scope.');
                }
                if ($requestedPartnerId !== null || $requestedNetworkId !== null) {
                    throw new AuthorizationException('Agent scope cannot query partner or network tenant filters.');
                }
            } else {
                throw new AuthorizationException('No authorized partner, agent, or administrative scope assigned.');
            }
        }

        if ($expectedScope !== null) {
            $actualPartnerIds = $scopeMode === 'AGENT' ? [] : $allowedPartnerIds;
            if ($actualPartnerIds !== null) {
                sort($actualPartnerIds);
            }
            if ($actualPartnerIds !== $expectedScope['partner_ids'] || $allowedAgentId !== $expectedScope['agent_id']) {
                throw new AuthorizationException('Report query scope changed; submit a new export request.');
            }
        }

        // Validate date range
        $dateFromUtc = $this->parseDateParam($input['date_from'] ?? null, 'date_from', startOfDay: true);
        $dateToUtc = $this->parseDateParam($input['date_to'] ?? null, 'date_to', startOfDay: false);

        if ($dateFromUtc !== null && $dateToUtc !== null) {
            if ($dateFromUtc->greaterThan($dateToUtc)) {
                throw ValidationException::withMessages([
                    'date_from' => ['date_from must be before or equal to date_to.'],
                ]);
            }
            if ($dateFromUtc->diffInDays($dateToUtc) > $maxRangeDays) {
                throw ValidationException::withMessages([
                    'date_to' => ["Date range cannot exceed {$maxRangeDays} days."],
                ]);
            }
        }

        // Validate pagination
        $page = isset($input['page']) && $input['page'] !== '' ? (int) $input['page'] : 1;
        $perPage = isset($input['per_page']) && $input['per_page'] !== ''
            ? (int) $input['per_page']
            : self::DEFAULT_PER_PAGE;

        if ($page < 1) {
            throw ValidationException::withMessages(['page' => ['page must be at least 1.']]);
        }
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw ValidationException::withMessages([
                'per_page' => ['per_page must be between 1 and '.self::MAX_PER_PAGE.'.'],
            ]);
        }

        // Validate sort allowlist
        $sortBy = isset($input['sort_by']) && is_string($input['sort_by']) && $input['sort_by'] !== ''
            ? $input['sort_by']
            : $defaultSortKey;

        if (! array_key_exists($sortBy, $allowedSortMap)) {
            throw ValidationException::withMessages([
                'sort_by' => ['Unsupported sort_by column. Allowed: '.implode(', ', array_keys($allowedSortMap)).'.'],
            ]);
        }

        $rawSortDir = isset($input['sort_dir']) && is_string($input['sort_dir']) && $input['sort_dir'] !== ''
            ? strtolower($input['sort_dir'])
            : strtolower($defaultSortDir);

        if (! in_array($rawSortDir, ['asc', 'desc'], true)) {
            throw ValidationException::withMessages([
                'sort_dir' => ['sort_dir must be asc or desc.'],
            ]);
        }

        $status = isset($input['status']) && is_string($input['status']) && trim($input['status']) !== ''
            ? strtoupper(trim($input['status']))
            : null;

        $search = isset($input['search']) && is_string($input['search']) && trim($input['search']) !== ''
            ? mb_substr(trim($input['search']), 0, 120)
            : null;

        return [
            'scope_mode' => $scopeMode,
            'allowed_partner_ids' => $allowedPartnerIds,
            'filter_partner_id' => $requestedPartnerId,
            'filter_network_id' => $requestedNetworkId,
            'allowed_agent_id' => $allowedAgentId,
            'filter_agent_id' => $scopeMode === 'AGENT' ? $allowedAgentId : $requestedAgentId,
            'status' => $status,
            'search' => $search,
            'date_from_utc' => $dateFromUtc,
            'date_to_utc' => $dateToUtc,
            'sort_by' => $sortBy,
            'sort_column' => $allowedSortMap[$sortBy],
            'sort_dir' => $rawSortDir,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * Resolve user-personal query parameters (e.g. own notifications list) without requiring partner/agent scope.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $allowedSortMap
     * @return array{
     *     search: string|null,
     *     date_from_utc: Carbon|null,
     *     date_to_utc: Carbon|null,
     *     sort_by: string,
     *     sort_column: string,
     *     sort_dir: 'asc'|'desc',
     *     page: int,
     *     per_page: int
     * }
     *
     * @throws ValidationException
     */
    public function resolveUserFilters(
        array $input,
        array $allowedSortMap,
        string $defaultSortKey,
        string $defaultSortDir = 'desc',
    ): array {
        $dateFromUtc = $this->parseDateParam($input['date_from'] ?? null, 'date_from', startOfDay: true);
        $dateToUtc = $this->parseDateParam($input['date_to'] ?? null, 'date_to', startOfDay: false);

        if ($dateFromUtc !== null && $dateToUtc !== null && $dateFromUtc->greaterThan($dateToUtc)) {
            throw ValidationException::withMessages([
                'date_from' => ['date_from must be before or equal to date_to.'],
            ]);
        }

        $page = isset($input['page']) && $input['page'] !== '' ? (int) $input['page'] : 1;
        $perPage = isset($input['per_page']) && $input['per_page'] !== ''
            ? (int) $input['per_page']
            : self::DEFAULT_PER_PAGE;

        if ($page < 1) {
            throw ValidationException::withMessages(['page' => ['page must be at least 1.']]);
        }
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw ValidationException::withMessages([
                'per_page' => ['per_page must be between 1 and '.self::MAX_PER_PAGE.'.'],
            ]);
        }

        $sortBy = isset($input['sort_by']) && is_string($input['sort_by']) && $input['sort_by'] !== ''
            ? $input['sort_by']
            : $defaultSortKey;

        if (! array_key_exists($sortBy, $allowedSortMap)) {
            throw ValidationException::withMessages([
                'sort_by' => ['Unsupported sort_by column.'],
            ]);
        }

        $rawSortDir = isset($input['sort_dir']) && is_string($input['sort_dir']) && $input['sort_dir'] !== ''
            ? strtolower($input['sort_dir'])
            : strtolower($defaultSortDir);

        if (! in_array($rawSortDir, ['asc', 'desc'], true)) {
            throw ValidationException::withMessages([
                'sort_dir' => ['sort_dir must be asc or desc.'],
            ]);
        }

        $search = isset($input['search']) && is_string($input['search']) && trim($input['search']) !== ''
            ? mb_substr(trim($input['search']), 0, 120)
            : null;

        return [
            'search' => $search,
            'date_from_utc' => $dateFromUtc,
            'date_to_utc' => $dateToUtc,
            'sort_by' => $sortBy,
            'sort_column' => $allowedSortMap[$sortBy],
            'sort_dir' => $rawSortDir,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param  list<int>|null  $allowedPartnerIds
     */
    public function applyPartnerScope(
        Builder $query,
        string $partnerColumn,
        ?array $allowedPartnerIds,
        ?int $filterPartnerId,
    ): void {
        if ($allowedPartnerIds !== null) {
            $query->whereIn($partnerColumn, $allowedPartnerIds);
        }
        if ($filterPartnerId !== null) {
            $query->where($partnerColumn, $filterPartnerId);
        }
    }

    public function applyDateRange(
        Builder $query,
        string $column,
        ?Carbon $fromUtc,
        ?Carbon $toUtc,
    ): void {
        if ($fromUtc !== null) {
            $query->where($column, '>=', $fromUtc->format('Y-m-d H:i:s.u'));
        }
        if ($toUtc !== null) {
            $query->where($column, '<=', $toUtc->format('Y-m-d H:i:s.u'));
        }
    }

    /**
     * @param  list<string>  $columns
     */
    public function applySearch(Builder $query, ?string $search, array $columns): void
    {
        if ($search === null || $columns === []) {
            return;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
        $like = '%'.$escaped.'%';

        $query->where(function (Builder $sub) use ($columns, $like): void {
            foreach ($columns as $index => $col) {
                if ($index === 0) {
                    $sub->where($col, 'like', $like);
                } else {
                    $sub->orWhere($col, 'like', $like);
                }
            }
        });
    }

    /**
     * @return array{
     *     items: list<object>,
     *     pagination: array{page: int, per_page: int, total: int, total_pages: int}
     * }
     */
    public function paginate(
        Builder $query,
        string $sortColumn,
        string $sortDir,
        int $page,
        int $perPage,
        ?string $tieBreakerColumn = null,
        bool $completeExport = false,
    ): array {
        $ordered = (clone $query)->orderBy($sortColumn, $sortDir);
        if ($tieBreakerColumn !== null && $tieBreakerColumn !== $sortColumn) {
            $ordered->orderBy($tieBreakerColumn, $sortDir);
        }

        if ($completeExport) {
            $items = $ordered->limit(self::MAX_EXPORT_ROWS + 1)->get()->all();
            if (count($items) > self::MAX_EXPORT_ROWS) {
                throw new \InvalidArgumentException('EXPORT_ROW_LIMIT_EXCEEDED: Narrow the report filters to at most '.self::MAX_EXPORT_ROWS.' rows.');
            }

            return [
                'items' => $items,
                'pagination' => [
                    'page' => 1,
                    'per_page' => self::MAX_EXPORT_ROWS,
                    'total' => count($items),
                    'total_pages' => 1,
                ],
            ];
        }

        $total = (int) (clone $query)->count();
        $totalPages = $total === 0 ? 1 : (int) ceil($total / $perPage);
        $offset = ($page - 1) * $perPage;

        $items = $ordered
            ->limit($perPage)
            ->offset($offset)
            ->get()
            ->all();

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * @throws ValidationException
     */
    private function parseDateParam(mixed $value, string $field, bool $startOfDay): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([$field => ["{$field} must be a valid date string."]]);
        }

        $trimmed = trim($value);
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
                $dt = Carbon::createFromFormat('Y-m-d', $trimmed, 'UTC');
                if ($dt === null) {
                    throw new \RuntimeException('Invalid date');
                }

                return $startOfDay ? $dt->startOfDay() : $dt->endOfDay();
            }

            return Carbon::parse($trimmed, 'UTC')->utc();
        } catch (Throwable) {
            throw ValidationException::withMessages([
                $field => ["{$field} must be a valid ISO-8601 date or timestamp."],
            ]);
        }
    }
}
