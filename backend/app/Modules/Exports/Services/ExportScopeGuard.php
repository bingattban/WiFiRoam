<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use App\Models\User;
use App\Modules\Operations\Services\AuthoritativeReportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Shared server-side authorization for report creation, generation and stored artifacts. */
final class ExportScopeGuard
{
    public function __construct(private readonly AuthoritativeReportService $reports) {}

    /** @return array{partner_ids: list<int>|null, agent_id: int|null} */
    public function snapshot(User $user, string $reportType): array
    {
        $current = User::query()->find($user->id);
        if ($current === null) {
            throw new AuthorizationException('Report requester is no longer authorized.');
        }
        $this->reports->authorizeReportType($current, strtolower(trim($reportType)));

        if ($current->hasGlobalTenantAccess()) {
            return ['partner_ids' => null, 'agent_id' => null];
        }

        $ids = $current->authorizedPartnerIds();
        sort($ids);
        $agentId = DB::table('agents')->where('user_id', $current->id)->value('id');

        return ['partner_ids' => $ids, 'agent_id' => $agentId !== null ? (int) $agentId : null];
    }

    /** @return array{partner_ids: list<int>|null, agent_id: int|null} */
    public function storedScope(object $job): array
    {
        $ids = null;
        if ($job->allowed_partner_ids_json !== null) {
            $decoded = json_decode((string) $job->allowed_partner_ids_json, true);
            if (! is_array($decoded) || ! array_is_list($decoded)) {
                throw new AuthorizationException('Export scope is invalid.');
            }
            $ids = [];
            foreach ($decoded as $id) {
                if (! is_int($id) || $id < 1) {
                    throw new AuthorizationException('Export scope is invalid.');
                }
                $ids[] = $id;
            }
            sort($ids);
        }

        return ['partner_ids' => $ids, 'agent_id' => $job->allowed_agent_id !== null ? (int) $job->allowed_agent_id : null];
    }

    /** @param array{partner_ids: list<int>|null, agent_id: int|null} $expected */
    public function assertUnchanged(User $user, string $reportType, array $expected): void
    {
        if ($this->snapshot($user, $reportType) !== $expected) {
            throw new AuthorizationException('Report authorization scope changed; submit a new export request.');
        }
    }

    public function assertCanRead(User $user, object $job): void
    {
        $reportType = (string) ($job->report_type ?? ($job->export_type === 'MONTHLY_STATEMENT_CSV' ? 'statements' : ''));
        $current = $this->snapshot($user, $reportType);
        $saved = $this->storedScope($job);

        // Global administrators still need the report-specific capability checked by snapshot().
        if ($current['partner_ids'] === null) {
            return;
        }

        // A report covering several partners requires every partner, not merely one in common.
        // Null is global scope (also conservative for legacy rows without scope metadata).
        if ($saved['partner_ids'] === null
            || array_diff($saved['partner_ids'], $current['partner_ids']) !== []
            || ($saved['agent_id'] !== null && $saved['agent_id'] !== $current['agent_id'])
            || ($saved['partner_ids'] === [] && $saved['agent_id'] === null)) {
            throw new AuthorizationException('Export is outside the current authorized scope.');
        }
    }
}
