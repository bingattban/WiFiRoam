<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Billing\Services\BillingAnomalyHoldService;
use App\Modules\Billing\Services\BillingQueryService;
use App\Modules\Billing\Services\BillingReconciliationService;
use App\Modules\Billing\Services\TariffManagerService;
use App\Modules\Core\Http\ApiResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Authorized Administrative Tariff Management, Reconciliation & Partner-Scoped Billing Views (Phase 17.6-17.7).
 */
final class BillingController extends Controller
{
    public function __construct(
        private readonly TariffManagerService $tariffs,
        private readonly BillingQueryService $queries,
        private readonly BillingReconciliationService $reconciliation,
        private readonly BillingAnomalyHoldService $anomalyHolds,
    ) {}

    public function adminTariffs(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $tariffs = $this->queries->listTariffVersions(
            partnerId: $request->query('partner_id') !== null ? (int) $request->query('partner_id') : null,
            packageId: $request->query('package_id') !== null ? (int) $request->query('package_id') : null,
        );

        return ApiResponse::ok(['tariffs' => $tariffs], 200, $request);
    }

    public function publishTariff(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'partner_id' => ['nullable', 'integer', 'min:1'],
            'package_id' => ['nullable', 'integer', 'min:1'],
            'pricing_basis' => ['nullable', 'string', 'max:32'],
            'rate_per_gb' => ['required', 'numeric'],
            'rate_per_hour' => ['nullable', 'numeric'],
            'currency_code' => ['required', 'string', 'size:3'],
            'effective_from_utc' => ['required', 'date'],
            'approval_status' => ['nullable', 'in:DRAFT,APPROVED'],
        ]);

        try {
            $tariffId = $this->tariffs->publishTariffVersion(
                partnerId: isset($validated['partner_id']) ? (int) $validated['partner_id'] : null,
                packageId: isset($validated['package_id']) ? (int) $validated['package_id'] : null,
                ratePerGb: (string) $validated['rate_per_gb'],
                currencyCode: (string) $validated['currency_code'],
                effectiveFromUtc: Carbon::parse((string) $validated['effective_from_utc'], 'UTC'),
                approvedByUserId: (int) $user->id,
                pricingBasis: (string) ($validated['pricing_basis'] ?? TariffManagerService::BASIS_PER_GB),
                ratePerHour: isset($validated['rate_per_hour']) ? (string) $validated['rate_per_hour'] : null,
                approvalStatus: (string) ($validated['approval_status'] ?? 'APPROVED'),
            );
        } catch (DomainException $e) {
            return ApiResponse::error('TARIFF_PUBLISH_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['tariff_version_id' => $tariffId], 201, $request);
    }

    public function adminReconciliation(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        return ApiResponse::ok(['reconciliation' => $this->reconciliation->reconciliationReport()], 200, $request);
    }

    public function adminEntitlements(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $partnerFilter = $request->query('partner_id') !== null ? [(int) $request->query('partner_id')] : null;
        $data = $this->queries->queryEntitlements(
            allowedPartnerIds: $partnerFilter,
            periodCode: $request->query('period_code') ? (string) $request->query('period_code') : null,
            networkId: $request->query('network_id') !== null ? (int) $request->query('network_id') : null,
            limit: (int) $request->query('limit', 100),
        );

        return ApiResponse::ok($data, 200, $request);
    }

    public function partnerEntitlements(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $partnerIds = $user->authorizedPartnerIds();

        if (! $user->canReadPartnerFinancials() || $partnerIds === []) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'No partner scope assigned.', 403, [], $request);
        }

        $validated = $request->validate([
            'partner_id' => ['sometimes', 'integer', 'min:1'],
            'network_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        if (isset($validated['partner_id'])) {
            $partnerId = (int) $validated['partner_id'];
            if (! in_array($partnerId, $partnerIds, true)) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-partner billing access denied.', 403, [], $request);
            }
            $partnerIds = [$partnerId];
        }

        $networkId = isset($validated['network_id']) ? (int) $validated['network_id'] : null;
        if ($networkId !== null) {
            $networkPartnerId = DB::table('networks')->where('id', $networkId)->value('partner_id');
            if ($networkPartnerId === null || ! in_array((int) $networkPartnerId, $partnerIds, true)) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-network billing access denied.', 403, [], $request);
            }
        }

        $data = $this->queries->queryEntitlements(
            allowedPartnerIds: $partnerIds,
            periodCode: $request->query('period_code') ? (string) $request->query('period_code') : null,
            networkId: $networkId,
            limit: (int) $request->query('limit', 100),
        );

        return ApiResponse::ok($data, 200, $request);
    }

    public function adminHolds(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $holds = $this->anomalyHolds->listHolds(
            partnerId: $request->query('partner_id') !== null ? (int) $request->query('partner_id') : null,
            status: $request->query('status') !== null ? (string) $request->query('status') : null,
            limit: (int) $request->query('limit', 100),
        );

        return ApiResponse::ok(['holds' => $holds], 200, $request);
    }

    public function placeAnomalyHold(Request $request, int $entitlementId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'classification' => ['required', 'string', 'max:48'],
            'reason_code' => ['required', 'string', 'max:64'],
            'neutral_summary' => ['required', 'string', 'max:500'],
            'evidence' => ['nullable', 'array'],
        ]);

        try {
            $holdId = $this->anomalyHolds->placeHoldOnEntitlement(
                entitlementId: $entitlementId,
                classification: (string) $validated['classification'],
                reasonCode: (string) $validated['reason_code'],
                neutralSummary: (string) $validated['neutral_summary'],
                evidenceSnapshot: is_array($validated['evidence'] ?? null) ? $validated['evidence'] : [],
                actorUserId: (int) $user->id,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('ANOMALY_HOLD_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['hold_id' => $holdId], 201, $request);
    }

    public function releaseAnomalyHold(Request $request, int $holdId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'review_notes' => ['required', 'string', 'max:500'],
        ]);

        try {
            $result = $this->anomalyHolds->releaseHold($holdId, (int) $user->id, (string) $validated['review_notes']);
        } catch (DomainException $e) {
            return ApiResponse::error('ANOMALY_HOLD_RELEASE_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function correctAnomalyHold(Request $request, int $holdId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'review_notes' => ['required', 'string', 'max:500'],
            'target_open_period_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $reversalEntryId = $this->anomalyHolds->resolveHoldWithCorrection(
                holdId: $holdId,
                actorUserId: (int) $user->id,
                reviewNotes: (string) $validated['review_notes'],
                targetOpenPeriodId: isset($validated['target_open_period_id']) ? (int) $validated['target_open_period_id'] : null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('ANOMALY_HOLD_CORRECTION_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok([
            'hold_id' => $holdId,
            'status' => 'CORRECTED',
            'correction_journal_entry_id' => $reversalEntryId,
        ], 200, $request);
    }

    private function denyUnlessFinanceAuthorized(Request $request): ?JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        return null;
    }
}
