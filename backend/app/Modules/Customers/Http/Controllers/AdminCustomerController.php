<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Customers\Services\CustomerAccountService;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Customers\Services\FundingEvidenceRegistryService;
use App\Modules\Customers\Services\FundingReconciliationService;
use App\Modules\Customers\Services\RechargeEvidenceService;
use App\Modules\Finance\Services\FinancialAccountingDashboardService;
use App\Modules\Identity\Services\AccountPhoneIdentity;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class AdminCustomerController extends Controller
{
    public function __construct(
        private readonly CustomerAccountService $accounts,
        private readonly CustomerWalletService $wallets,
        private readonly CustomerCardPurchaseService $purchases,
        private readonly FinancialAccountingDashboardService $accountingDashboard,
        private readonly RechargeEvidenceService $evidences,
        private readonly FundingEvidenceRegistryService $fundingRegistry,
        private readonly FundingReconciliationService $reconciliation,
    ) {}

    public function indexCustomers(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canManageCustomers()) {
            return ApiResponse::error('FORBIDDEN', 'Customer management permission required.', 403, [], $request);
        }

        $viewIdentity = $actor->canReadCustomerIdentity();
        $viewFinance = $actor->canReadCustomerFinance();
        $search = trim((string) $request->query('search', ''));
        $status = strtoupper(trim((string) $request->query('status', '')));

        $query = DB::table('users AS u')
            ->join('role_user AS ru', 'ru.user_id', '=', 'u.id')
            ->join('roles AS r', 'r.id', '=', 'ru.role_id')
            ->leftJoin('customer_profiles AS cp', 'cp.user_id', '=', 'u.id')
            ->leftJoin('account_phone_claims AS pc', 'pc.phone', '=', 'u.phone_normalized')
            ->leftJoin('customer_wallets AS cw', 'cw.user_id', '=', 'u.id')
            ->whereIn('r.slug', User::CUSTOMER_ROLES)
            ->select([
                'u.id',
                'u.name',
                'u.email',
                'u.username',
                'u.status',
                'u.created_at',
                'cp.phone',
                'u.phone_normalized',
                'pc.user_id AS phone_owner',
                'cp.address',
                'cw.id AS wallet_id',
                'cw.balance AS wallet_balance',
                'cw.currency_code AS wallet_currency',
                'cw.status AS wallet_status',
            ])
            ->distinct()
            ->orderByDesc('u.id')
            ->limit(200);

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function ($q) use ($like, $viewIdentity): void {
                $q->where('u.name', 'like', $like)
                    ->orWhere('u.username', 'like', $like);
                if ($viewIdentity) {
                    $q->orWhere('u.email', 'like', $like)
                        ->orWhere('cp.phone', 'like', $like)
                        ->orWhere('u.phone_normalized', 'like', $like);
                }
            });
        }

        if (in_array($status, ['ACTIVE', 'SUSPENDED', 'SECURITY_SUSPENDED', 'CLOSED'], true)) {
            $query->where('u.status', $status);
        }

        $rows = $query->get();
        $userIds = $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $purchaseCounts = ! $viewFinance || $userIds === []
            ? []
            : DB::table('customer_card_purchases')
                ->whereIn('user_id', $userIds)
                ->selectRaw('user_id, COUNT(*) AS cnt')
                ->groupBy('user_id')
                ->pluck('cnt', 'user_id')
                ->all();

        $pendingRechargeCounts = ! $viewFinance || $userIds === []
            ? []
            : DB::table('customer_wallet_recharge_requests')
                ->whereIn('user_id', $userIds)
                ->where('status', 'PENDING')
                ->selectRaw('user_id, COUNT(*) AS cnt')
                ->groupBy('user_id')
                ->pluck('cnt', 'user_id')
                ->all();

        $customers = $rows->map(static function (object $row) use ($purchaseCounts, $pendingRechargeCounts, $viewIdentity, $viewFinance): array {
            $uid = (int) $row->id;
            $currency = (string) ($row->wallet_currency ?? config('wifi_roam.default_currency', 'YER'));

            return [
                'id' => $uid,
                'name' => (string) $row->name,
                'email' => $viewIdentity ? $row->email : null,
                'username' => $row->username,
                'status' => (string) $row->status,
                'phone' => $viewIdentity ? ($row->phone_normalized ?? $row->phone) : null,
                'phone_status' => $viewIdentity ? AccountPhoneIdentity::status($row->phone, $row->phone_normalized, isset($row->phone_owner) ? (int) $row->phone_owner : null, $uid) : null,
                'address' => $viewIdentity ? $row->address : null,
                'wallet_id' => $viewFinance && $row->wallet_id !== null ? (int) $row->wallet_id : null,
                'wallet_balance' => $viewFinance ? bcadd((string) ($row->wallet_balance ?? '0'), '0', 4) : null,
                'wallet_currency' => $viewFinance ? $currency : null,
                'currency_code' => $viewFinance ? $currency : null,
                'wallet_status' => $viewFinance ? (string) ($row->wallet_status ?? 'ACTIVE') : null,
                'purchases_count' => $viewFinance ? (int) ($purchaseCounts[$uid] ?? 0) : null,
                'pending_recharge_requests_count' => $viewFinance ? (int) ($pendingRechargeCounts[$uid] ?? 0) : null,
                'created_at' => (string) $row->created_at,
            ];
        })->all();

        return ApiResponse::ok([
            'customers' => $customers,
            'capabilities' => [
                'change_status' => $actor->canChangeCustomerStatus(),
                'close_account' => $actor->canCloseCustomerAccount(),
                'review_modifications' => $actor->canReviewCustomerModifications(),
                'fund_wallets' => $actor->canFundCustomerWallets(),
                'view_identity' => $viewIdentity,
                'view_financial' => $viewFinance,
                'view_audit' => $actor->canReadCustomerAudit(),
            ],
        ], 200, $request);
    }

    public function showCustomer(Request $request, int $customerId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canManageCustomers()) {
            return ApiResponse::error('FORBIDDEN', 'Customer management permission required.', 403, [], $request);
        }

        /** @var User|null $customer */
        $customer = User::query()->where('id', $customerId)->first();
        if (! $customer || ! $customer->hasAnyRole(User::CUSTOMER_ROLES)) {
            return ApiResponse::error('CUSTOMER_NOT_FOUND', 'Customer account not found.', 404, [], $request);
        }

        $viewIdentity = $actor->canReadCustomerIdentity();
        $viewFinance = $actor->canReadCustomerFinance();
        $profile = $this->accounts->getCustomerProfile($customerId, includeWallet: $viewFinance);
        if (! $viewIdentity) {
            foreach (['email', 'email_verification_status', 'phone', 'phone_status', 'address'] as $field) {
                $profile[$field] = null;
            }
        }
        $transactions = $viewFinance
            ? DB::table('customer_wallet_transactions')
                ->where('user_id', $customerId)
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(static fn (object $r): array => (array) $r)
                ->all()
            : [];

        // Administrative detail needs card metadata, never authentication credentials.
        $purchases = $viewFinance ? $this->purchases->listCustomerPurchases($customerId, 100, includeCredentials: false, customerFacing: false) : [];

        $rechargeRequests = $viewFinance
            ? DB::table('customer_wallet_recharge_requests')
                ->where('user_id', $customerId)
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(static fn (object $r): array => (array) $r)
                ->all()
            : [];

        $modificationRequests = $viewIdentity
            ? DB::table('customer_account_modification_requests')
                ->where('user_id', $customerId)
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(static fn (object $r): array => (array) $r)
                ->all()
            : [];

        $walletId = (string) ($profile['wallet']['id'] ?? '');
        $rechargeIds = array_map(static fn (array $r): string => (string) $r['id'], $rechargeRequests);
        $modIds = array_map(static fn (array $r): string => (string) $r['id'], $modificationRequests);

        $auditEvents = $actor->canReadCustomerAudit()
            ? DB::table('audit_logs')
                ->where(function ($q) use ($customerId, $walletId, $rechargeIds, $modIds): void {
                    $q->where('actor_user_id', $customerId)
                        ->orWhere(function ($q2) use ($customerId): void {
                            $q2->where('target_type', 'user')->where('target_id', (string) $customerId);
                        });
                    if ($walletId !== '') {
                        $q->orWhere(function ($q3) use ($walletId): void {
                            $q3->where('target_type', 'customer_wallet')->where('target_id', $walletId);
                        });
                    }
                    if ($rechargeIds !== []) {
                        $q->orWhere(function ($q4) use ($rechargeIds): void {
                            $q4->where('target_type', 'customer_wallet_recharge_request')->whereIn('target_id', $rechargeIds);
                        });
                    }
                    if ($modIds !== []) {
                        $q->orWhere(function ($q5) use ($modIds): void {
                            $q5->where('target_type', 'customer_account_modification_request')->whereIn('target_id', $modIds);
                        });
                    }
                })
                ->orderByDesc('id')
                ->limit(50)
                ->get(['id', 'action', 'actor_user_id', 'target_type', 'target_id', 'created_at_utc AS created_at'])
                ->map(static fn (object $r): array => (array) $r)
                ->all()
            : [];

        return ApiResponse::ok([
            'customer' => $profile,
            'wallet' => $profile['wallet'],
            'wallet_transactions' => $transactions,
            'transactions' => $transactions,
            'purchases' => $purchases,
            'recharge_requests' => $rechargeRequests,
            'modification_requests' => $modificationRequests,
            'audit_events' => $auditEvents,
        ], 200, $request);
    }

    public function updateCustomerStatus(Request $request, int $customerId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canChangeCustomerStatus()) {
            return ApiResponse::error('FORBIDDEN', 'Customer status management permission required.', 403, [], $request);
        }

        $validated = $request->validate([
            'status' => ['required', 'in:ACTIVE,SUSPENDED,SECURITY_SUSPENDED,CLOSED'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'review_at_utc' => ['nullable', 'date_format:Y-m-d\TH:i:s\Z', 'after:now', 'prohibited_if:status,ACTIVE,CLOSED'],
            'ownership_evidence_reference' => ['nullable', 'string', 'max:100', 'regex:'.CustomerAccountService::EVIDENCE_REFERENCE_PATTERN],
            'ownership_review_confirmed' => ['sometimes', 'boolean'],
        ]);

        if ($validated['status'] === 'CLOSED' && ! $actor->canCloseCustomerAccount()) {
            return ApiResponse::error('FORBIDDEN', 'Customer account closure permission required.', 403, [], $request);
        }

        try {
            $result = $this->accounts->updateCustomerStatus(
                customerUserId: $customerId,
                status: (string) $validated['status'],
                reason: (string) $validated['reason'],
                actorUserId: (int) $actor->id,
                request: $request,
                reviewAtUtc: $validated['review_at_utc'] ?? null,
                ownershipEvidenceReference: $validated['ownership_evidence_reference'] ?? null,
                ownershipReviewConfirmed: (bool) ($validated['ownership_review_confirmed'] ?? false),
            );
        } catch (DomainException $e) {
            return ApiResponse::error('STATUS_UPDATE_FAILED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['customer' => $result], 200, $request);
    }

    public function fundCustomerWallet(Request $request, int $customerId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canFundCustomerWallets()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator or Super Admin role required to fund customer wallets.', 403, [], $request);
        }

        $validated = $request->validate([
            'amount' => ['required', 'regex:/^\d{1,14}(\.\d{1,4})?$/', 'gt:0'],
            'reference' => ['required', 'string', 'max:128'],
            'idempotency_key' => ['required', 'string', 'min:4', 'max:128'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'payment_method' => ['nullable', 'string', 'max:64'],
            'provider_name' => ['nullable', 'string', 'max:128'],
            'receiving_account' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $this->wallets->fundWalletByAdmin(
                customerUserId: $customerId,
                amount: (string) $validated['amount'],
                reference: (string) $validated['reference'],
                idempotencyKey: (string) $validated['idempotency_key'],
                actorUserId: (int) $actor->id,
                notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
                request: $request,
                paymentMethod: isset($validated['payment_method']) ? (string) $validated['payment_method'] : 'CASH',
                providerName: isset($validated['provider_name']) ? (string) $validated['provider_name'] : null,
                receivingAccount: isset($validated['receiving_account']) ? (string) $validated['receiving_account'] : null,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = (str_contains($msg, 'IDEMPOTENCY_CONFLICT') || str_contains($msg, 'DUPLICATE_FUNDING_EVENT')) ? 409 : 422;

            return ApiResponse::error('WALLET_FUNDING_FAILED', $e->getMessage(), $code, [], $request);
        }

        return ApiResponse::ok($result, $result['idempotent_replay'] ? 200 : 201, $request);
    }

    public function indexRechargeRequests(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canReadCustomerFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Customer management permission required.', 403, [], $request);
        }

        $status = strtoupper(trim((string) $request->query('status', '')));

        $query = DB::table('customer_wallet_recharge_requests AS rr')
            ->join('users AS u', 'u.id', '=', 'rr.user_id')
            ->select(['rr.*', 'u.name AS customer_name', 'u.email AS customer_email'])
            ->orderByDesc('rr.id')
            ->limit(200);

        if (in_array($status, CustomerWalletService::VALID_RECHARGE_STATUSES, true)) {
            $query->where('rr.status', $status);
        }

        $rawRows = $query->get();
        $reqIds = $rawRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $evidencesByReq = $this->evidences->listEvidencesForRequests($reqIds);

        $viewIdentity = $actor->canReadCustomerIdentity();
        $rows = $rawRows->map(static function (object $r) use ($evidencesByReq, $viewIdentity): array {
            $arr = (array) $r;
            $arr['customer_email'] = $viewIdentity ? $r->customer_email : null;
            $arr['evidences'] = $evidencesByReq[(int) $r->id] ?? [];

            return $arr;
        })->all();

        return ApiResponse::ok([
            'recharge_requests' => $rows,
        ], 200, $request);
    }

    public function showRechargeRequest(Request $request, int $requestId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canReadCustomerFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Customer management permission required.', 403, [], $request);
        }

        $detail = $this->wallets->getRechargeRequestDetail($requestId);
        if ($detail === null) {
            return ApiResponse::error('RECHARGE_REQUEST_NOT_FOUND', 'Wallet recharge request not found.', 404, [], $request);
        }

        return ApiResponse::ok(['recharge_request' => $detail], 200, $request);
    }

    public function startRechargeReview(Request $request, int $requestId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canFundCustomerWallets()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator or Super Admin role required to review wallet recharges.', 403, [], $request);
        }

        $validated = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->wallets->startRechargeReview(
                rechargeRequestId: $requestId,
                actorUserId: (int) $actor->id,
                reviewNotes: isset($validated['review_notes']) ? (string) $validated['review_notes'] : null,
                request: $request,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'NOT_FOUND') ? 404 : 409;

            return ApiResponse::error('RECHARGE_REVIEW_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok(['recharge_request' => $updated], 200, $request);
    }

    public function downloadRechargeEvidence(Request $request, int $requestId, string $evidenceUuid): Response|JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canReadCustomerFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Authorized administrator role required to download payment evidence.', 403, [], $request);
        }

        try {
            $file = $this->evidences->resolveAuthorizedDownload($requestId, $evidenceUuid, $actor, true, $request);
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'FORBIDDEN') ? 403 : 404;

            return ApiResponse::error('EVIDENCE_ACCESS_DENIED', $msg, $code, [], $request);
        }

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            'Content-Length' => (string) $file['size'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'X-Evidence-SHA256' => $file['sha256'],
        ]);
    }

    public function approveRechargeRequest(Request $request, int $requestId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canFundCustomerWallets()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator or Super Admin role required to approve wallet recharges.', 403, [], $request);
        }

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:4', 'max:128'],
            'approved_amount' => ['nullable', 'regex:/^\d{1,14}(\.\d{1,4})?$/', 'gt:0'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
            'financial_transaction_reference' => ['nullable', 'string', 'max:128'],
            'receipt_verified' => ['required', 'accepted'],
            'acknowledge_suspicious_flags' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->wallets->approveRechargeRequest(
                rechargeRequestId: $requestId,
                actorUserId: (int) $actor->id,
                idempotencyKey: (string) $validated['idempotency_key'],
                approvedAmount: isset($validated['approved_amount']) ? (string) $validated['approved_amount'] : null,
                reviewNotes: isset($validated['review_notes']) ? (string) $validated['review_notes'] : null,
                request: $request,
                financialTransactionReference: isset($validated['financial_transaction_reference']) ? (string) $validated['financial_transaction_reference'] : null,
                receiptVerified: $request->boolean('receipt_verified'),
                acknowledgeSuspiciousFlags: (bool) ($validated['acknowledge_suspicious_flags'] ?? false),
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = (
                str_contains($msg, 'ALREADY_APPROVED')
                || str_contains($msg, 'INVALID_RECHARGE_STATE_TRANSITION')
                || str_contains($msg, 'DUPLICATE_FUNDING_EVENT')
                || str_contains($msg, 'SUSPICIOUS_EVIDENCE_REVIEW_REQUIRED')
            ) ? 409 : 422;

            return ApiResponse::error('RECHARGE_APPROVAL_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function rejectRechargeRequest(Request $request, int $requestId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canFundCustomerWallets()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator or Super Admin role required to reject wallet recharges.', 403, [], $request);
        }

        $validated = $request->validate([
            'review_notes' => ['required_without:rejection_reason', 'nullable', 'string', 'min:3', 'max:1000'],
            'rejection_reason' => ['required_without:review_notes', 'nullable', 'string', 'min:3', 'max:1000'],
        ]);

        $reason = (string) ($validated['rejection_reason'] ?? $validated['review_notes'] ?? '');

        try {
            $result = $this->wallets->rejectRechargeRequest(
                rechargeRequestId: $requestId,
                actorUserId: (int) $actor->id,
                reviewNotes: $reason,
                request: $request,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'INVALID_RECHARGE_STATE_TRANSITION') ? 409 : 422;

            return ApiResponse::error('RECHARGE_REJECTION_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok(['recharge_request' => $result], 200, $request);
    }

    public function indexFundingRegistry(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canFundCustomerWallets()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator or Super Admin role required.', 403, [], $request);
        }

        $status = strtoupper(trim((string) $request->query('status', '')));
        $query = DB::table('wallet_funding_evidence_registry')
            ->orderByDesc('id')
            ->limit(200);

        if (in_array($status, ['RESERVED', 'CONSUMED', 'REVERSED'], true)) {
            $query->where('status', $status);
        }

        $rows = $query->get()->map(static fn (object $r): array => (array) $r)->all();

        return ApiResponse::ok(['funding_registry' => $rows], 200, $request);
    }

    public function reverseWalletFunding(Request $request, int $registryId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canFundCustomerWallets()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator or Super Admin role required to reverse wallet funding.', 403, [], $request);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'min:4', 'max:128'],
        ]);

        try {
            $result = $this->wallets->reverseWalletFunding(
                fundingRegistryId: $registryId,
                reason: (string) $validated['reason'],
                idempotencyKey: (string) $validated['idempotency_key'],
                actorUserId: (int) $actor->id,
                request: $request,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'NOT_FOUND') ? 404
                : (str_contains($msg, 'ALREADY_REVERSED') ? 409 : 422);

            return ApiResponse::error('WALLET_FUNDING_REVERSAL_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function indexDuplicateFlags(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canReadCustomerFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Authorized administrator role required.', 403, [], $request);
        }

        $status = strtoupper(trim((string) $request->query('status', '')));
        $query = DB::table('wallet_funding_duplicate_flags')
            ->orderByDesc('id')
            ->limit(200);

        if (in_array($status, ['OPEN', 'REVIEWED_DISMISSED', 'CONFIRMED_DUPLICATE'], true)) {
            $query->where('status', $status);
        }

        $rows = $query->get()->map(static fn (object $r): array => (array) $r)->all();

        return ApiResponse::ok(['duplicate_flags' => $rows], 200, $request);
    }

    public function resolveDuplicateFlag(Request $request, int $flagId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canFundCustomerWallets()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator or Super Admin role required to resolve duplicate flags.', 403, [], $request);
        }

        $validated = $request->validate([
            'status' => ['required', 'in:REVIEWED_DISMISSED,CONFIRMED_DUPLICATE'],
            'review_notes' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $resolved = $this->fundingRegistry->resolveFlag(
                flagId: $flagId,
                resolutionStatus: (string) $validated['status'],
                reviewNotes: (string) $validated['review_notes'],
                actorUserId: (int) $actor->id,
                request: $request,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'NOT_FOUND') ? 404
                : (str_contains($msg, 'ALREADY_RESOLVED') ? 409 : 422);

            return ApiResponse::error('DUPLICATE_FLAG_RESOLUTION_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok(['duplicate_flag' => $resolved], 200, $request);
    }

    public function walletFundingReconciliationReport(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canFundCustomerWallets()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator or Super Admin role required to access reconciliation reports.', 403, [], $request);
        }

        return ApiResponse::ok([
            'reconciliation_report' => $this->reconciliation->generateReconciliationReport(),
        ], 200, $request);
    }

    public function indexModificationRequests(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canReadCustomerIdentity()) {
            return ApiResponse::error('FORBIDDEN', 'Customer management permission required.', 403, [], $request);
        }

        $status = strtoupper(trim((string) $request->query('status', '')));
        $query = DB::table('customer_account_modification_requests AS mr')
            ->join('users AS u', 'u.id', '=', 'mr.user_id')
            ->select(['mr.*', 'u.name AS current_name', 'u.email AS current_email'])
            ->orderByDesc('mr.id')
            ->limit(200);

        if (in_array($status, ['PENDING', 'APPROVED', 'REJECTED'], true)) {
            $query->where('mr.status', $status);
        }

        return ApiResponse::ok([
            'modification_requests' => $query->get()->map(static fn (object $r): array => (array) $r)->all(),
        ], 200, $request);
    }

    public function reviewModificationRequest(Request $request, int $requestId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canReviewCustomerModifications()) {
            return ApiResponse::error('FORBIDDEN', 'Customer identity review permission required.', 403, [], $request);
        }

        $validated = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
            'evidence_reference' => ['nullable', 'string', 'max:100', 'regex:'.CustomerAccountService::EVIDENCE_REFERENCE_PATTERN],
            'current_password' => ['nullable', 'string', 'max:128'],
            'totp_code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
        ]);

        try {
            $result = $this->accounts->reviewModificationRequest(
                requestId: $requestId,
                decision: (string) $validated['decision'],
                actorUserId: (int) $actor->id,
                reviewNotes: isset($validated['review_notes']) ? (string) $validated['review_notes'] : null,
                request: $request,
                evidenceReference: isset($validated['evidence_reference']) ? (string) $validated['evidence_reference'] : null,
                currentPassword: isset($validated['current_password']) ? (string) $validated['current_password'] : null,
                totpCode: isset($validated['totp_code']) ? (string) $validated['totp_code'] : null,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('MODIFICATION_REVIEW_FAILED', $e->getMessage(), 422, [], $request);
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('MODIFICATION_REVIEW_FAILED', 'Requested identity conflicts with an existing record.', 422, [], $request);
        }

        return ApiResponse::ok(['modification_request' => $result], 200, $request);
    }

    public function indexCustomerPurchases(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canReadCustomerFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Customer management permission required.', 403, [], $request);
        }

        $viewIdentity = $actor->canReadCustomerIdentity();
        $rows = DB::table('customer_card_purchases AS p')
            ->join('users AS u', 'u.id', '=', 'p.user_id')
            ->join('packages AS pkg', 'pkg.id', '=', 'p.package_id')
            ->join('vouchers AS v', 'v.id', '=', 'p.voucher_id')
            ->select([
                'p.id',
                'p.user_id',
                'u.name AS customer_name',
                'u.email AS customer_email',
                'p.package_id',
                'pkg.code AS package_code',
                'pkg.name_ar AS package_name_ar',
                'pkg.name_en AS package_name_en',
                'p.voucher_id',
                // username_display is a live credential for CODE_ONLY / EQUAL_CREDENTIALS vouchers.
                'v.uuid AS voucher_uuid',
                'v.status AS voucher_status',
                'p.price_amount',
                'p.currency_code',
                'p.status',
                'p.journal_entry_id',
                'p.purchased_at_utc',
            ])
            ->orderByDesc('p.id')
            ->limit(200)
            ->get()
            ->map(static fn (object $r): array => [...(array) $r, 'customer_email' => $viewIdentity ? $r->customer_email : null])
            ->all();

        return ApiResponse::ok(['purchases' => $rows], 200, $request);
    }

    public function adminAccountingDashboard(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canManageFinance()) {
            return ApiResponse::error('FORBIDDEN', 'Finance administrator role required.', 403, [], $request);
        }

        $periodCode = $request->query('period_code');
        $partnerId = $request->query('partner_id');
        $currency = (string) $request->query('currency_code', config('wifi_roam.default_currency', 'YER'));

        return ApiResponse::ok(
            $this->accountingDashboard->getAdminAccountingDashboard(
                periodCode: is_string($periodCode) && $periodCode !== '' ? $periodCode : null,
                partnerId: is_numeric($partnerId) ? (int) $partnerId : null,
                currencyCode: $currency,
            ),
            200,
            $request,
        );
    }

    public function partnerFinancialDashboard(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->canReadPartnerFinancials()) {
            return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Finance or authorized partner scope required.', 403, [], $request);
        }

        $periodCode = $request->query('period_code');
        $currency = (string) $request->query('currency_code', config('wifi_roam.default_currency', 'YER'));

        if ($actor->hasGlobalTenantAccess()) {
            $requestedPartnerId = $request->query('partner_id');
            $partnerIds = is_numeric($requestedPartnerId)
                ? [(int) $requestedPartnerId]
                : DB::table('partners')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        } else {
            $partnerIds = $actor->authorizedPartnerIds();
            if ($partnerIds === []) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'No authorized partner scope.', 403, [], $request);
            }
            $requestedPartnerId = $request->query('partner_id');
            if (is_numeric($requestedPartnerId) && ! in_array((int) $requestedPartnerId, $partnerIds, true)) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-partner financial access denied.', 403, [], $request);
            }
            if (is_numeric($requestedPartnerId)) {
                $partnerIds = [(int) $requestedPartnerId];
            }
        }

        $requestedNetworkId = $request->query('network_id');
        $networkId = null;
        if (is_numeric($requestedNetworkId)) {
            $networkId = (int) $requestedNetworkId;
            $networkOwnerPartnerId = DB::table('networks')->where('id', $networkId)->value('partner_id');
            if ($networkOwnerPartnerId === null || ! in_array((int) $networkOwnerPartnerId, $partnerIds, true)) {
                return ApiResponse::error('FORBIDDEN_TENANT_SCOPE', 'Cross-network financial access denied.', 403, [], $request);
            }
        }

        return ApiResponse::ok(
            $this->accountingDashboard->getPartnerFinancialDashboard(
                partnerIds: $partnerIds,
                periodCode: is_string($periodCode) && $periodCode !== '' ? $periodCode : null,
                currencyCode: $currency,
                networkId: $networkId,
            ),
            200,
            $request,
        );
    }
}
