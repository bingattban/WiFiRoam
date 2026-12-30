<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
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
        private readonly AuditLogger $audit,
    ) {}

    public function adminTariffs(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $tariffs = $this->queries->listTariffVersions(
            partnerId: $request->query('partner_id') !== null ? (int) $request->query('partner_id') : null,
            packageId: $request->query('package_id') !== null ? (int) $request->query('package_id') : null,
            networkId: $request->query('network_id') !== null ? (int) $request->query('network_id') : null,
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
            'partner_id' => ['nullable', 'integer', 'min:1', 'exists:partners,id'],
            'package_id' => ['nullable', 'integer', 'min:1', 'exists:packages,id'],
            'network_id' => ['nullable', 'integer', 'min:1', 'exists:networks,id'],
            'pricing_basis' => ['nullable', 'string', 'in:PER_GB,TIME_ONLY_APPROVED'],
            'rate_per_gb' => ['required', 'regex:/^\d{1,14}(\.\d{1,4})?$/D'],
            'rate_per_hour' => ['nullable', 'regex:/^\d{1,14}(\.\d{1,4})?$/D'],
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
                effectiveFromUtc: Carbon::parse((string) $validated['effective_from_utc'], 'UTC')->setTimezone('UTC'),
                approvedByUserId: (int) $user->id,
                pricingBasis: (string) ($validated['pricing_basis'] ?? TariffManagerService::BASIS_PER_GB),
                ratePerHour: isset($validated['rate_per_hour']) ? (string) $validated['rate_per_hour'] : null,
                approvalStatus: (string) ($validated['approval_status'] ?? 'APPROVED'),
                networkId: isset($validated['network_id']) ? (int) $validated['network_id'] : null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('TARIFF_PUBLISH_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['tariff_version_id' => $tariffId], 201, $request);
    }

    public function adminCommissionRules(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }
        $rules = DB::table('commission_rule_versions')->where('scope_type', 'PLATFORM_FEE')
            ->whereNull('agent_id')->orderByDesc('effective_from_utc')->orderByDesc('id')
            ->paginate(50, ['*']);

        return ApiResponse::ok(['rules' => $rules], 200, $request);
    }

    public function publishCommissionRule(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }
        $input = $request->validate([
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'network_id' => ['nullable', 'integer', 'exists:networks,id'],
            'package_id' => ['nullable', 'integer', 'exists:packages,id'],
            'rate_percent' => ['required', 'regex:/^\d{1,3}(\.\d{1,4})?$/D', 'numeric', 'between:0,100'],
            'fixed_amount' => ['required', 'regex:/^\d{1,14}(\.\d{1,4})?$/D'],
            'currency_code' => ['required', 'string', 'size:3'],
            'effective_from_utc' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $effective = Carbon::parse((string) $input['effective_from_utc'], 'UTC')->setTimezone('UTC');
        if ($effective->lessThan(now('UTC'))) {
            return ApiResponse::error('COMMISSION_PUBLISH_REJECTED', 'Publication cannot rewrite historical effective rules.', 422, [], $request);
        }

        try {
            $id = DB::transaction(function () use ($input, $effective, $user, $request): int {
                $id = $this->tariffs->publishPlatformCommissionRule(
                    ratePercent: (string) $input['rate_percent'],
                    fixedAmount: (string) $input['fixed_amount'],
                    currencyCode: (string) $input['currency_code'],
                    effectiveFromUtc: $effective,
                    partnerId: isset($input['partner_id']) ? (int) $input['partner_id'] : null,
                    packageId: isset($input['package_id']) ? (int) $input['package_id'] : null,
                    networkId: isset($input['network_id']) ? (int) $input['network_id'] : null,
                );
                $this->audit->record(
                    action: 'billing.platform_commission_published',
                    actorUserId: (int) $user->id,
                    partnerId: isset($input['partner_id']) ? (int) $input['partner_id'] : null,
                    targetType: 'commission_rule_version',
                    targetId: (string) $id,
                    metadata: ['reason' => $input['reason'], 'approved_rule' => $input],
                    request: $request,
                );

                return $id;
            }, 3);
        } catch (DomainException $e) {
            return ApiResponse::error('COMMISSION_PUBLISH_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['commission_rule_version_id' => $id], 201, $request);
    }

    public function previewEffectiveBillingRules(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }
        $input = $request->validate([
            'partner_id' => ['required', 'integer', 'exists:partners,id'],
            'network_id' => ['required', 'integer', 'exists:networks,id'],
            'package_id' => ['required', 'integer', 'exists:packages,id'],
            'observed_at_utc' => ['required', 'date'],
        ]);
        $at = Carbon::parse((string) $input['observed_at_utc'], 'UTC')->setTimezone('UTC');
        try {
            $tariff = $this->tariffs->resolveApprovedTariffAt($at, (int) $input['partner_id'], (int) $input['package_id'], (int) $input['network_id']);
            $commission = $tariff === null ? null : $this->tariffs->resolvePlatformCommissionAt($at, (string) $tariff->currency_code, (int) $input['partner_id'], (int) $input['package_id'], (int) $input['network_id']);
        } catch (DomainException $e) {
            return ApiResponse::error('BILLING_RULE_PREVIEW_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['tariff' => $tariff, 'commission_rule' => $commission], 200, $request);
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
