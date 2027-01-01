<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Customers\Http\Resources\CustomerPortalProjection;
use App\Modules\Customers\Services\CustomerAccountService;
use App\Modules\Customers\Services\CustomerCardPurchaseService;
use App\Modules\Customers\Services\CustomerWalletService;
use App\Modules\Customers\Services\RechargeEvidenceService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CustomerPortalController extends Controller
{
    public function __construct(
        private readonly CustomerAccountService $accounts,
        private readonly CustomerWalletService $wallets,
        private readonly CustomerCardPurchaseService $purchases,
        private readonly RechargeEvidenceService $evidences,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $profile = $this->accounts->getCustomerProfile((int) $user->id);
        $recentPurchases = $this->purchases->listCustomerPurchases((int) $user->id, 10, includeCredentials: true);
        $recentTransactions = DB::table('customer_wallet_transactions')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(static fn (object $row): array => CustomerPortalProjection::walletTransaction((array) $row))
            ->all();

        $pendingRecharges = DB::table('customer_wallet_recharge_requests')
            ->where('user_id', $user->id)
            ->where('status', 'PENDING')
            ->count();
        $pendingModifications = DB::table('customer_account_modification_requests')
            ->where('user_id', $user->id)
            ->where('status', 'PENDING')
            ->count();

        return ApiResponse::ok([
            'profile' => $profile,
            'wallet' => $profile['wallet'],
            'counts' => [
                'purchased_cards' => DB::table('customer_card_purchases')->where('user_id', $user->id)->count(),
                'pending_recharge_requests' => $pendingRecharges,
                'pending_modification_requests' => $pendingModifications,
            ],
            'recent_purchases' => $recentPurchases,
            'recent_transactions' => $recentTransactions,
        ], 200, $request);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        return ApiResponse::ok([
            'profile' => $this->accounts->getCustomerProfile((int) $user->id),
        ], 200, $request);
    }

    public function wallet(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $wallet = $this->accounts->ensureWalletForUser((int) $user->id);

        return ApiResponse::ok([
            'wallet' => $this->accounts->formatWallet($wallet),
        ], 200, $request);
    }

    public function walletTransactions(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $limit = max(1, min((int) $request->query('limit', 100), 200));
        $direction = strtoupper(trim((string) $request->query('direction', '')));

        $query = DB::table('customer_wallet_transactions')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit($limit);

        if (in_array($direction, ['CREDIT', 'DEBIT'], true)) {
            $query->where('direction', $direction);
        }

        return ApiResponse::ok([
            'transactions' => $query->get()->map(static fn (object $r): array => CustomerPortalProjection::walletTransaction((array) $r))->all(),
        ], 200, $request);
    }

    public function listRechargeRequests(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $rawRows = DB::table('customer_wallet_recharge_requests')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $reqIds = $rawRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $evidencesByReq = $this->evidences->listEvidencesForRequests($reqIds);

        $rows = $rawRows->map(static function (object $r) use ($evidencesByReq): array {
            $arr = (array) $r;
            $arr['evidences'] = $evidencesByReq[(int) $r->id] ?? [];

            return CustomerPortalProjection::rechargeRequest($arr);
        })->all();

        return ApiResponse::ok(['recharge_requests' => $rows], 200, $request);
    }

    public function showRechargeRequest(Request $request, int $requestId): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $detail = $this->wallets->getRechargeRequestDetail($requestId, (int) $user->id);
        if ($detail === null) {
            return ApiResponse::error('RECHARGE_REQUEST_NOT_FOUND', 'Wallet recharge request not found.', 404, [], $request);
        }

        return ApiResponse::ok(['recharge_request' => CustomerPortalProjection::rechargeRequest($detail)], 200, $request);
    }

    public function submitRechargeRequest(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $validated = $request->validate([
            'requested_amount' => ['required', 'regex:/^\d{1,14}(\.\d{1,4})?$/', 'gt:0'],
            'payment_method' => ['required', 'string', 'max:64'],
            'payment_reference' => ['required', 'string', 'max:128'],
            'payment_date' => ['nullable', 'date_format:Y-m-d'],
            'provider_name' => ['nullable', 'string', 'max:128'],
            'provider_account_masked' => ['nullable', 'string', 'max:64'],
            'customer_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $attachments = $this->extractUploadedAttachments($request);

        try {
            $created = $this->wallets->submitRechargeRequest(
                customerUserId: (int) $user->id,
                requestedAmount: (string) $validated['requested_amount'],
                paymentMethod: (string) $validated['payment_method'],
                paymentReference: (string) $validated['payment_reference'],
                customerNotes: isset($validated['customer_notes']) ? (string) $validated['customer_notes'] : null,
                request: $request,
                paymentDate: isset($validated['payment_date']) ? (string) $validated['payment_date'] : null,
                providerName: isset($validated['provider_name']) ? (string) $validated['provider_name'] : null,
                providerAccountMasked: isset($validated['provider_account_masked']) ? (string) $validated['provider_account_masked'] : null,
                attachments: $attachments,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'DUPLICATE_FUNDING_REFERENCE') ? 409 : 422;

            return ApiResponse::error('RECHARGE_REQUEST_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok(['recharge_request' => CustomerPortalProjection::rechargeRequest($created)], 201, $request);
    }

    public function uploadRechargeEvidence(Request $request, int $requestId): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $attachments = $this->extractUploadedAttachments($request);
        if ($attachments === []) {
            return ApiResponse::error('EVIDENCE_REQUIRED', 'At least one payment evidence file is required.', 422, [], $request);
        }

        try {
            $stored = $this->evidences->storeAttachments($requestId, (int) $user->id, $attachments, $request);
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'NOT_FOUND') ? 404 : (str_contains($msg, 'IMMUTABLE') ? 409 : 422);

            return ApiResponse::error('EVIDENCE_UPLOAD_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok(['evidences' => array_map(CustomerPortalProjection::evidence(...), $stored)], 201, $request);
    }

    public function downloadRechargeEvidence(Request $request, int $requestId, string $evidenceUuid): Response|JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        try {
            $file = $this->evidences->resolveAuthorizedDownload($requestId, $evidenceUuid, $user, false, $request);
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

    public function deleteRechargeEvidence(Request $request, int $requestId, string $evidenceUuid): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        try {
            $this->evidences->deleteEvidence($requestId, $evidenceUuid, (int) $user->id, $request);
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'NOT_FOUND') ? 404 : (str_contains($msg, 'IMMUTABLE') ? 409 : 422);

            return ApiResponse::error('EVIDENCE_DELETE_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok(['deleted' => true, 'uuid' => $evidenceUuid], 200, $request);
    }

    public function cancelRechargeRequest(Request $request, int $requestId): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $cancelled = $this->wallets->cancelRechargeRequest(
                rechargeRequestId: $requestId,
                customerUserId: (int) $user->id,
                reason: isset($validated['reason']) ? (string) $validated['reason'] : null,
                request: $request,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'NOT_FOUND') ? 404 : 409;

            return ApiResponse::error('RECHARGE_CANCEL_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok(['recharge_request' => CustomerPortalProjection::rechargeRequest($cancelled)], 200, $request);
    }

    /**
     * @return list<UploadedFile>
     */
    private function extractUploadedAttachments(Request $request): array
    {
        $files = [];
        $multi = $request->file('attachments');
        if (is_array($multi)) {
            foreach ($multi as $f) {
                $files[] = $this->requireSingleAttachment($f);
            }
        } elseif ($multi instanceof UploadedFile) {
            $files[] = $multi;
        }

        $single = $request->file('attachment');
        if (is_array($single)) {
            throw ValidationException::withMessages(['attachment' => 'Attachment must be a single uploaded file.']);
        }
        if ($single instanceof UploadedFile) {
            $files[] = $single;
        }

        return $files;
    }

    // The HTTP file bag can contain nested arrays despite its flat PHPDoc.
    private function requireSingleAttachment(mixed $file): UploadedFile
    {
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['attachments' => 'Each attachment must be a single uploaded file.']);
        }

        return $file;
    }

    public function listCardsCatalog(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        return ApiResponse::ok([
            'cards' => $this->purchases->listAvailableCards(),
        ], 200, $request);
    }

    public function showCardCatalogDetail(Request $request, int $packageId): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        try {
            $card = $this->purchases->getAvailableCardDetail($packageId);
        } catch (DomainException $e) {
            return ApiResponse::error('CARD_NOT_FOUND', $e->getMessage(), 404, [], $request);
        }

        return ApiResponse::ok(['card' => $card], 200, $request);
    }

    public function purchaseCard(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $validated = $request->validate([
            'package_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'min:4', 'max:128'],
        ]);

        $limits = $this->purchases->getPurchaseQuantityLimits();
        $quantity = 1;
        if ($request->exists('quantity')) {
            $rawQuantity = $request->input('quantity');
            if (is_int($rawQuantity)) {
                $quantity = $rawQuantity;
            } elseif (is_string($rawQuantity) && preg_match('/^[1-9]\d*$/', $rawQuantity) === 1) {
                $quantity = (int) $rawQuantity;
            } else {
                return ApiResponse::error(
                    'INVALID_PURCHASE_QUANTITY',
                    "Purchase quantity must be a positive integer between {$limits['min_quantity']} and {$limits['max_quantity']}.",
                    422,
                    ['quantity' => ['The quantity field must be a positive integer.']],
                    $request
                );
            }

            if ($quantity < $limits['min_quantity'] || $quantity > $limits['max_quantity']) {
                return ApiResponse::error(
                    'INVALID_PURCHASE_QUANTITY',
                    "Purchase quantity must be between {$limits['min_quantity']} and {$limits['max_quantity']}.",
                    422,
                    ['quantity' => ["The quantity field must be between {$limits['min_quantity']} and {$limits['max_quantity']}."]],
                    $request
                );
            }
        }

        try {
            $result = $this->purchases->purchaseCard(
                customerUserId: (int) $user->id,
                packageId: (int) $validated['package_id'],
                idempotencyKey: (string) $validated['idempotency_key'],
                quantity: $quantity,
                request: $request,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'IDEMPOTENCY_CONFLICT') ? 409 : 422;

            return ApiResponse::error('CARD_PURCHASE_FAILED', $msg, $code, [], $request);
        }

        return ApiResponse::ok($result, $result['idempotent_replay'] ? 200 : 201, $request);
    }

    public function listOrders(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        return ApiResponse::ok([
            'orders' => $this->purchases->listCustomerOrders((int) $user->id),
        ], 200, $request);
    }

    public function showOrder(Request $request, int $orderId): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $detail = $this->purchases->getCustomerOrderDetail((int) $user->id, $orderId);
        if ($detail === null) {
            return ApiResponse::error('ORDER_NOT_FOUND', 'Purchase order not found.', 404, [], $request);
        }

        return ApiResponse::ok(['order' => $detail], 200, $request);
    }

    public function listPurchases(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        return ApiResponse::ok([
            'purchases' => $this->purchases->listCustomerPurchases((int) $user->id, includeCredentials: true),
        ], 200, $request);
    }

    public function showPurchase(Request $request, int $purchaseId): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $detail = $this->purchases->getCustomerPurchaseDetail((int) $user->id, $purchaseId);
        if ($detail === null) {
            return ApiResponse::error('PURCHASE_NOT_FOUND', 'Purchased card not found.', 404, [], $request);
        }

        return ApiResponse::ok(['purchase' => $detail], 200, $request);
    }

    public function giftPurchase(Request $request, int $purchaseId): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        // Explicitly block any commercial resale or marketplace pricing parameters
        $prohibitedCommercialFields = ['price', 'sale_price', 'resale_price', 'amount', 'currency_code', 'listing_price', 'fee', 'payment_method'];
        foreach ($prohibitedCommercialFields as $field) {
            if ($request->exists($field)) {
                return ApiResponse::error(
                    'COMMERCIAL_RESALE_PROHIBITED',
                    'Purchased cards cannot be commercially resold or listed for payment. Only non-commercial personal gifting is permitted.',
                    422,
                    [$field => ['Commercial resale parameters are prohibited.']],
                    $request
                );
            }
        }

        $validated = $request->validate([
            'recipient_email' => ['required_without:recipient_username', 'prohibits:recipient_username', 'nullable', 'email', 'max:191'],
            'recipient_username' => ['required_without:recipient_email', 'prohibits:recipient_email', 'nullable', 'string', 'regex:'.User::USERNAME_PATTERN],
            'gift_note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $this->purchases->giftPurchasedCard(
                senderUserId: (int) $user->id,
                purchaseId: $purchaseId,
                recipientIdentifier: (string) ($validated['recipient_username'] ?? $validated['recipient_email']),
                giftNote: isset($validated['gift_note']) ? (string) $validated['gift_note'] : null,
                request: $request,
            );
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $status = str_contains($msg, 'PURCHASE_NOT_FOUND') ? 404 : 422;

            return ApiResponse::error('CARD_GIFT_FAILED', $msg, $status, [], $request);
        }

        return ApiResponse::ok(['gift' => $result], 200, $request);
    }

    public function listModificationRequests(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $rows = DB::table('customer_account_modification_requests')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(static fn (object $r): array => CustomerPortalProjection::modificationRequest((array) $r))
            ->all();

        return ApiResponse::ok(['modification_requests' => $rows], 200, $request);
    }

    public function submitModificationRequest(Request $request): JsonResponse
    {
        $user = $this->requireCustomer($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $validated = $request->validate([
            'requested_name' => ['nullable', 'string', 'min:2', 'max:120'],
            'requested_email' => ['nullable', 'email', 'max:191'],
            'requested_phone' => ['nullable', 'string', 'max:32'],
            'requested_address' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $created = $this->accounts->submitModificationRequest(
                customerUserId: (int) $user->id,
                requestedName: isset($validated['requested_name']) ? (string) $validated['requested_name'] : null,
                requestedEmail: isset($validated['requested_email']) ? (string) $validated['requested_email'] : null,
                requestedPhone: isset($validated['requested_phone']) ? (string) $validated['requested_phone'] : null,
                requestedAddress: isset($validated['requested_address']) ? (string) $validated['requested_address'] : null,
                reason: (string) $validated['reason'],
                request: $request,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('MODIFICATION_REQUEST_FAILED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok(['modification_request' => CustomerPortalProjection::modificationRequest($created)], 201, $request);
    }

    private function requireCustomer(Request $request): User|JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user || ! $user->isActiveAccount() || ! $user->isCustomerAccount()) {
            return ApiResponse::error('FORBIDDEN', 'Active customer account required.', 403, [], $request);
        }

        return $user;
    }
}
