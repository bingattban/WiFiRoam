<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Services\MoneyCalculatorService;
use App\Modules\Core\ValueObjects\MoneyAmount;
use App\Modules\Sales\Services\AgentInventoryService;
use App\Modules\Sales\Services\AgentManagerService;
use App\Modules\Sales\Services\RewardsManagerService;
use App\Modules\Sales\Services\SalesQueryService;
use App\Modules\Sales\Services\SalesRefundAndCancellationService;
use App\Modules\Sales\Services\VoucherSalesService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Authorized External Inventory, Agent Administration & Externally Evidenced Sale-Event Recording (Phase 18, ADR-010, ADR-011).
 *
 * Per OD-20261220:
 * - No direct customer purchase/checkout/payment capture/recharge on the Wi-Fi Roam server.
 * - No ordinary customer refund processing endpoint or refund-approval role.
 */
final class SalesController extends Controller
{
    public function __construct(
        private readonly SalesQueryService $queries,
        private readonly AgentManagerService $agents,
        private readonly AgentInventoryService $inventory,
        private readonly VoucherSalesService $sales,
        private readonly SalesRefundAndCancellationService $cancellations,
        private readonly RewardsManagerService $rewards,
        private readonly MoneyCalculatorService $money,
    ) {}

    public function agentOverview(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $agent = $this->queries->findAgentByUserId((int) $user->id);

        if (! $agent) {
            return ApiResponse::error('FORBIDDEN_AGENT_SCOPE', 'No sales agent profile linked to this account.', 403, [], $request);
        }

        $data = $this->queries->agentOverview(
            agentId: (int) $agent->id,
            limit: (int) $request->query('limit', 100),
        );

        return ApiResponse::ok($data, 200, $request);
    }

    /**
     * Step 18.3: Record an authorized externally evidenced voucher sale event from allocated inventory.
     * Distinct from direct customer checkout (which is prohibited under ADR-010).
     */
    public function recordAgentSale(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $agent = $this->queries->findAgentByUserId((int) $user->id);

        if (! $agent) {
            return ApiResponse::error('FORBIDDEN_AGENT_SCOPE', 'No sales agent profile linked to this account.', 403, [], $request);
        }

        $validated = $request->validate([
            'voucher_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'sale_reference' => ['nullable', 'string', 'max:64'],
            'payment_reference' => ['required_unless:payment_method,CASH', 'nullable', 'string', 'max:64'],
            'external_source_reference' => ['required', 'string', 'max:128'],
            'external_sale_confirmed' => ['required', 'accepted'],
            'payment_method' => ['required', 'in:CASH,BANK_TRANSFER,MOBILE_MONEY,WALLET'],
        ]);

        try {
            $salesOrderId = $this->sales->sellVoucher(
                voucherId: (int) $validated['voucher_id'],
                agentId: (int) $agent->id,
                idempotencyKey: (string) $validated['idempotency_key'],
                actorUserId: (int) $user->id,
                saleReference: isset($validated['sale_reference']) ? (string) $validated['sale_reference'] : null,
                paymentReference: isset($validated['payment_reference']) ? (string) $validated['payment_reference'] : null,
                paymentMethod: (string) $validated['payment_method'],
                requireAllocatedInventory: true,
                externalSourceReference: (string) $validated['external_source_reference'],
            );
        } catch (DomainException $e) {
            return ApiResponse::error('SALE_REJECTED', $e->getMessage(), 422, [], $request);
        }

        $order = DB::table('sales_orders')->where('id', $salesOrderId)->first();

        return ApiResponse::ok([
            'sales_order_id' => $salesOrderId,
            'order' => $order,
        ], 201, $request);
    }

    /**
     * Step 18.5 / ADR-011: Authorized voucher access-state cancellation (never creates cash repayment or bills unused quota).
     */
    public function cancelVoucher(Request $request, int $voucherId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'reason_code' => ['required', 'string', 'max:64'],
        ]);

        try {
            $this->cancellations->cancelVoucherSafely(
                voucherId: $voucherId,
                reasonCode: (string) $validated['reason_code'],
                actorUserId: (int) $user->id,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('CANCELLATION_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok([
            'voucher_id' => $voucherId,
            'status' => 'CANCELLED',
            'cash_repayment_created' => false,
            'unused_quota_billed' => false,
        ], 200, $request);
    }

    public function adminReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        $currency = $request->query('currency_code') !== null ? (string) $request->query('currency_code') : null;

        return ApiResponse::ok([
            'report' => $this->queries->adminSalesAndPromotionsReport($currency),
        ], 200, $request);
    }

    public function adminAgents(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        return ApiResponse::ok([
            'agents' => $this->queries->listAgents(),
        ], 200, $request);
    }

    /**
     * Step 18.1: Register a new sales agent profile with scoped commercial configuration.
     */
    public function registerAgent(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'display_name' => ['required', 'string', 'max:150'],
            'partner_id' => ['nullable', 'integer', 'min:1'],
            'credit_limit' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'allowed_package_ids' => ['nullable', 'array'],
            'allowed_package_ids.*' => ['integer', 'min:1'],
            'commercial_config' => ['sometimes', 'array'],
        ]);

        try {
            $creditLimit = isset($validated['credit_limit'])
                ? $this->money->roundDecimal((string) $validated['credit_limit'], MoneyAmount::SCALE)
                : null;

            $allowedPackages = isset($validated['allowed_package_ids'])
                ? array_values(array_map('intval', $validated['allowed_package_ids']))
                : null;

            $agentId = $this->agents->registerAgent(
                userId: (int) $validated['user_id'],
                displayName: (string) $validated['display_name'],
                partnerId: isset($validated['partner_id']) ? (int) $validated['partner_id'] : null,
                creditLimit: $creditLimit,
                currencyCode: strtoupper((string) ($validated['currency_code'] ?? config('wifi_roam.default_currency', 'YER'))),
                allowedPackageIds: $allowedPackages,
                commercialConfig: is_array($validated['commercial_config'] ?? null) ? $validated['commercial_config'] : [],
                actorUserId: (int) $user->id,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('AGENT_REGISTRATION_REJECTED', $e->getMessage(), 422, [], $request);
        }

        $agent = DB::table('agents')->where('id', $agentId)->first();

        return ApiResponse::ok([
            'agent_id' => $agentId,
            'agent' => $agent,
        ], 201, $request);
    }

    /**
     * Step 18.1: Transition a sales agent status (ACTIVE / SUSPENDED).
     */
    public function updateAgentStatus(Request $request, int $agentId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'status' => ['required', 'in:ACTIVE,SUSPENDED'],
            'reason' => ['required_if:status,SUSPENDED', 'nullable', 'string', 'max:255'],
        ]);

        try {
            $this->agents->updateAgentStatus(
                agentId: $agentId,
                status: (string) $validated['status'],
                reason: isset($validated['reason']) ? (string) $validated['reason'] : null,
                actorUserId: (int) $user->id,
            );
        } catch (DomainException $e) {
            $status = str_contains(strtolower($e->getMessage()), 'not found') ? 404 : 422;

            return ApiResponse::error('AGENT_STATUS_REJECTED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok([
            'agent_id' => $agentId,
            'status' => (string) $validated['status'],
        ], 200, $request);
    }

    /**
     * Step 18.4: Publish a versioned, configurable commission rule for a sales agent.
     */
    public function publishCommissionRule(Request $request, int $agentId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'rate_percent' => ['required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'fixed_amount' => ['sometimes', 'regex:/^\d+(\.\d{1,4})?$/'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'effective_from_utc' => ['nullable', 'date'],
            'package_id' => ['nullable', 'integer', 'min:1'],
            'commission_basis' => ['sometimes', 'in:EXTERNAL_SALE,CONFIRMED_USAGE'],
            'liable_party' => ['sometimes', 'in:PLATFORM,PARTNER,SHARED'],
        ]);

        try {
            $ruleId = $this->agents->publishAgentCommissionRule(
                agentId: $agentId,
                ratePercent: $this->money->roundDecimal((string) $validated['rate_percent'], MoneyAmount::SCALE),
                fixedAmount: $this->money->roundDecimal((string) ($validated['fixed_amount'] ?? '0'), MoneyAmount::SCALE),
                currencyCode: strtoupper((string) ($validated['currency_code'] ?? config('wifi_roam.default_currency', 'YER'))),
                effectiveFromUtc: ! empty($validated['effective_from_utc'])
                    ? Carbon::parse((string) $validated['effective_from_utc'], 'UTC')
                    : now('UTC'),
                actorUserId: (int) $user->id,
                packageId: isset($validated['package_id']) ? (int) $validated['package_id'] : null,
                commissionBasis: (string) ($validated['commission_basis'] ?? 'EXTERNAL_SALE'),
                liableParty: (string) ($validated['liable_party'] ?? 'PLATFORM'),
            );
        } catch (DomainException $e) {
            $status = str_contains(strtolower($e->getMessage()), 'not found') ? 404 : 422;

            return ApiResponse::error('COMMISSION_RULE_REJECTED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok([
            'commission_rule_id' => $ruleId,
            'agent_id' => $agentId,
        ], 201, $request);
    }

    /**
     * Step 18.2: Atomically allocate GENERATED commercial vouchers from a batch to an authorized sales agent.
     */
    public function allocateBatch(Request $request, int $agentId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'batch_id' => ['required', 'integer', 'min:1'],
            'allocation_reference' => ['required', 'string', 'max:64'],
            'quantity_limit' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->inventory->allocateBatchToAgent(
                batchId: (int) $validated['batch_id'],
                agentId: $agentId,
                allocationReference: (string) $validated['allocation_reference'],
                actorUserId: (int) $user->id,
                quantityLimit: isset($validated['quantity_limit']) ? (int) $validated['quantity_limit'] : null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('ALLOCATION_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    /**
     * Step 18.6: Create a funded promotional/reward campaign backed by an approved promotional budget.
     */
    public function createRewardCampaign(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:160'],
            'campaign_type' => ['required', 'string', 'max:64'],
            'promotional_budget_id' => ['required', 'integer', 'min:1'],
            'package_version_id' => ['required', 'integer', 'min:1'],
            'max_issuances' => ['required', 'integer', 'min:1'],
            'starts_at_utc' => ['required', 'date'],
            'ends_at_utc' => ['required', 'date', 'after:starts_at_utc'],
            'eligibility_rules' => ['sometimes', 'array'],
        ]);

        try {
            $campaignId = $this->rewards->createCampaign(
                code: (string) $validated['code'],
                name: (string) $validated['name'],
                campaignType: (string) $validated['campaign_type'],
                promotionalBudgetId: (int) $validated['promotional_budget_id'],
                packageVersionId: (int) $validated['package_version_id'],
                maxIssuances: (int) $validated['max_issuances'],
                startsAtUtc: Carbon::parse((string) $validated['starts_at_utc'], 'UTC'),
                endsAtUtc: Carbon::parse((string) $validated['ends_at_utc'], 'UTC'),
                actorUserId: (int) $user->id,
                eligibilityRules: is_array($validated['eligibility_rules'] ?? null) ? $validated['eligibility_rules'] : [],
            );
        } catch (DomainException $e) {
            return ApiResponse::error('CAMPAIGN_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok([
            'campaign_id' => $campaignId,
        ], 201, $request);
    }

    /**
     * Step 18.6: Issue a sponsored reward voucher from an active campaign with idempotent funded ledger posting.
     */
    public function issueCampaignReward(Request $request, int $campaignId): JsonResponse
    {
        if ($denied = $this->denyUnlessFinanceAuthorized($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:128'],
            'recipient_ref' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $result = $this->rewards->issueCampaignReward(
                campaignId: $campaignId,
                idempotencyKey: (string) $validated['idempotency_key'],
                actorUserId: (int) $user->id,
                recipientRef: isset($validated['recipient_ref']) ? (string) $validated['recipient_ref'] : null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('REWARD_ISSUANCE_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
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
