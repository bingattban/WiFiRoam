<?php

declare(strict_types=1);

namespace App\Modules\UsageAccounting\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\UsageAccounting\Services\AccountingDiagnosticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AccountingMetricsController
{
    public function __construct(
        private readonly AccountingDiagnosticsService $diagnostics,
        private readonly AuditLogger $audit,
    ) {}

    public function partnerMetrics(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $partnerIds = $user->authorizedPartnerIds();
        if ($partnerIds === []) {
            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $partnerId = $partnerIds[0];
        $networkId = $request->query('network_id') !== null ? (int) $request->query('network_id') : null;

        if ($networkId !== null && ! DB::table('networks')->where('id', $networkId)->whereIn('partner_id', $partnerIds)->exists()) {
            $this->audit->record(
                action: 'tenant_isolation.denied',
                actorUserId: (int) $user->id,
                partnerId: $partnerId,
                targetType: 'network',
                targetId: (string) $networkId,
                reasonCode: 'CROSS_PARTNER_ACCOUNTING_METRICS_DENIED',
            );

            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $fromUtc = $request->query('from_utc') !== null ? (string) $request->query('from_utc') : null;
        $toUtc = $request->query('to_utc') !== null ? (string) $request->query('to_utc') : null;

        return response()->json([
            'data' => [
                'metrics' => $this->diagnostics->networkUsageMetrics($partnerId, $networkId, $fromUtc, $toUtc),
                'diagnostics' => $this->diagnostics->diagnostics($partnerId, $networkId),
            ],
        ], 200);
    }

    public function adminDiagnostics(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasAnyRole(['super_admin', 'network_ops', 'finance_admin', 'support_agent'])) {
            return response()->json(['error' => ['code' => 'FORBIDDEN']], 403);
        }

        $partnerId = $request->query('partner_id') !== null ? (int) $request->query('partner_id') : null;
        $networkId = $request->query('network_id') !== null ? (int) $request->query('network_id') : null;
        $fromUtc = $request->query('from_utc') !== null ? (string) $request->query('from_utc') : null;
        $toUtc = $request->query('to_utc') !== null ? (string) $request->query('to_utc') : null;

        return response()->json([
            'data' => [
                'metrics' => $this->diagnostics->networkUsageMetrics($partnerId, $networkId, $fromUtc, $toUtc),
                'diagnostics' => $this->diagnostics->diagnostics($partnerId, $networkId),
            ],
        ], 200);
    }
}
