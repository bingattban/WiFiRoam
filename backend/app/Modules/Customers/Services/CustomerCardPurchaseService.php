<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Packages\Services\PackageManagerService;
use App\Modules\Vouchers\Services\FundingEligibilityService;
use App\Modules\Vouchers\Services\VoucherBatchFundingService;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Atomic Single-Card and Multi-Card Internet Card Purchasing using Customer Internal Wallet
 * with Deterministic FIFO Inventory Allocation.
 *
 * Inventory & Allocation Invariants:
 * - Customer purchasing NEVER generates new vouchers on checkout.
 * - Allocates strictly from existing, approved, unallocated GENERATED COMMERCIAL_PREPAID inventory
 *   belonging to the requested active package and eligible package version.
 * - Strict FIFO ordering: primary key `customer_inventory_available_at_utc ASC`,
 *   secondary deterministic unique key `id ASC`, guarded by InnoDB `FOR UPDATE` row locking
 *   and database unique constraints (`customer_card_purchases.voucher_id`, `voucher_customer_links.voucher_id`).
 * - All-or-nothing fulfillment: partial fulfillment is prohibited unless explicitly approved.
 * - Consistent lock acquisition order (users -> customer_wallets -> vouchers ordered by FIFO) minimizes deadlocks,
 *   paired with bounded retries on retryable InnoDB deadlock / lock-wait failures.
 * - Original voucher credentials, package configuration, quota, and lifecycle history are preserved.
 * - Cards are NEVER activated during purchase (`activated_at_utc` and `expires_at_utc` remain NULL
 *   until first successful authorized network authentication).
 *
 * Financial Accounting Invariant:
 * - YER exclusively; authoritative server-side DECIMAL(18,4) / BCMath pricing with zero currency conversion.
 * - Purchasing cards moves liability from Customer Wallet Liability to Deferred Prepaid Voucher Liability:
 *     DEBIT  LIABILITY:CUSTOMER_WALLET_LIABILITY:YER
 *     CREDIT LIABILITY:DEFERRED_VOUCHER_LIABILITY:YER
 * - ZERO earned service revenue is recognized at purchase time. Earned revenue is recognized ONLY upon
 *   actual validated internet consumption via UsageBillingService.
 */
final class CustomerCardPurchaseService
{
    public const OPERATION_SCOPE = 'CUSTOMER_CARD_PURCHASE';

    public const EXCLUSIVE_CURRENCY = 'YER';

    public function __construct(
        private readonly CustomerAccountService $accounts,
        private readonly FundingEligibilityService $eligibility,
        private readonly DoubleEntryLedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{min_quantity: int, max_quantity: int}
     */
    public function getPurchaseQuantityLimits(): array
    {
        $minQty = max(1, (int) config('wifi_roam.commercial_policy.customer_purchase_min_quantity', 1));
        $maxQty = max($minQty, (int) config('wifi_roam.commercial_policy.customer_purchase_max_quantity', 20));

        return [
            'min_quantity' => $minQty,
            'max_quantity' => $maxQty,
        ];
    }

    /**
     * List active commercial bounded internet packages that currently have approved available inventory.
     *
     * @return list<array<string, mixed>>
     */
    public function listAvailableCards(): array
    {
        $nowUtc = Carbon::now('UTC');
        $packages = DB::table('packages')
            ->where('status', 'ACTIVE')
            ->orderBy('id')
            ->get();

        $catalog = [];
        foreach ($packages as $pkg) {
            $version = $this->resolvePurchasableVersion((int) $pkg->id, $nowUtc);
            if (! $version) {
                continue;
            }

            if (strtoupper((string) $version->currency_code) !== self::EXCLUSIVE_CURRENCY) {
                continue;
            }

            try {
                VoucherBatchFundingService::assertCustomerPurchaseExposure($version, (string) $version->list_price, $nowUtc);
            } catch (DomainException) {
                continue;
            }

            $availableCount = $this->eligibleInventoryQuery((int) $version->id, $nowUtc)->count();
            if ($availableCount < 1) {
                continue;
            }

            $catalog[] = $this->formatCatalogItem($pkg, $version, $availableCount);
        }

        return $catalog;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAvailableCardDetail(int $packageId): array
    {
        $nowUtc = Carbon::now('UTC');
        $pkg = DB::table('packages')->where('id', $packageId)->where('status', 'ACTIVE')->first();
        if (! $pkg) {
            throw new DomainException('CARD_PACKAGE_NOT_FOUND: Available internet card package not found.');
        }

        $version = $this->resolvePurchasableVersion($packageId, $nowUtc);
        if (! $version) {
            throw new DomainException('CARD_PACKAGE_UNAVAILABLE: No active purchasable version available for this package.');
        }

        if (strtoupper((string) $version->currency_code) !== self::EXCLUSIVE_CURRENCY) {
            throw new DomainException('UNSUPPORTED_CURRENCY: Customer card purchasing supports YER exclusively.');
        }

        VoucherBatchFundingService::assertCustomerPurchaseExposure($version, (string) $version->list_price, $nowUtc);
        $availableCount = $this->eligibleInventoryQuery((int) $version->id, $nowUtc)->count();
        if ($availableCount < 1) {
            throw new DomainException('CARD_INVENTORY_UNAVAILABLE: No approved inventory is currently available for this package.');
        }

        return $this->formatCatalogItem($pkg, $version, $availableCount);
    }

    /**
     * Execute an atomic single-card or multi-card internet card purchase order using the authenticated
     * customer's internal wallet, allocating existing approved cards in strict FIFO order without
     * generating new vouchers.
     *
     * Never trusts frontend-supplied prices, totals, currencies, balances, discounts, or customer IDs.
     *
     * @return array{
     *     order: array<string, mixed>,
     *     purchase: array<string, mixed>,
     *     purchases: list<array<string, mixed>>,
     *     card: array<string, mixed>,
     *     cards: list<array<string, mixed>>,
     *     wallet: array<string, mixed>,
     *     idempotent_replay: bool
     * }
     */
    public function purchaseCard(
        int $customerUserId,
        int $packageId,
        string $idempotencyKey,
        int $quantity = 1,
        ?Request $request = null,
    ): array {
        if (! (bool) config('wifi_roam.commercial_policy.allow_customer_wallet_purchase', true)) {
            throw new DomainException('WALLET_PURCHASE_DISABLED: Internal wallet card purchasing is disabled.');
        }

        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '' || mb_strlen($trimmedKey) > 128) {
            throw new DomainException('INVALID_IDEMPOTENCY_KEY: A unique idempotency_key (max 128 chars) is required for card purchases.');
        }

        $limits = $this->getPurchaseQuantityLimits();
        if ($quantity < $limits['min_quantity'] || $quantity > $limits['max_quantity']) {
            throw new DomainException(
                "INVALID_PURCHASE_QUANTITY: Purchase quantity must be an integer between {$limits['min_quantity']} and {$limits['max_quantity']}."
            );
        }

        $fingerprint = $this->buildRequestFingerprint($customerUserId, $packageId, $quantity);
        $maxAttempts = max(1, min(5, (int) config('wifi_roam.commercial_policy.customer_purchase_tx_max_attempts', 3)));

        return $this->executeWithBoundedRetry($maxAttempts, function () use (
            $customerUserId,
            $packageId,
            $trimmedKey,
            $quantity,
            $fingerprint,
            $request
        ): array {
            try {
                return DB::transaction(function () use (
                    $customerUserId,
                    $packageId,
                    $trimmedKey,
                    $quantity,
                    $fingerprint,
                    $request
                ): array {
                    $nowUtc = Carbon::now('UTC');
                    $nowMicros = $nowUtc->format('Y-m-d H:i:s.u');

                    // 1. Hold a current-read customer row lock against concurrent account suspension.
                    $this->lockEligibleCustomer($customerUserId);

                    // 2. Ensure wallet exists and acquire Lock #2 (customer_wallets row) to prevent concurrent overspending
                    $this->accounts->ensureWalletForUser($customerUserId);
                    $wallet = DB::table('customer_wallets')
                        ->where('user_id', $customerUserId)
                        ->lockForUpdate()
                        ->first();

                    if (! $wallet || (string) $wallet->status !== 'ACTIVE') {
                        throw new DomainException('WALLET_NOT_ACTIVE: Customer wallet is frozen or inactive.');
                    }

                    // 3. Authoritative customer-scoped idempotency check under wallet lock
                    $existingOrder = DB::table('customer_purchase_orders')
                        ->where('user_id', $customerUserId)
                        ->where('operation_scope', self::OPERATION_SCOPE)
                        ->where('idempotency_key', $trimmedKey)
                        ->sharedLock()
                        ->first();

                    if ($existingOrder) {
                        if ((string) $existingOrder->request_fingerprint !== $fingerprint) {
                            throw new DomainException(
                                'IDEMPOTENCY_CONFLICT: Purchase idempotency key was already used with different request parameters.'
                            );
                        }

                        return $this->formatOrderResult($existingOrder, $wallet, true);
                    }

                    // 4. Validate package & determine authoritative server-side YER pricing (DECIMAL(18,4) via BCMath)
                    $pkg = DB::table('packages')->where('id', $packageId)->where('status', 'ACTIVE')->sharedLock()->first();
                    if (! $pkg) {
                        throw new DomainException('CARD_PACKAGE_NOT_AVAILABLE: Requested internet card package is not active.');
                    }

                    $version = $this->resolvePurchasableVersion($packageId, $nowUtc);
                    if (! $version) {
                        throw new DomainException('CARD_VERSION_NOT_AVAILABLE: No eligible active package version found.');
                    }

                    $packageCurrency = strtoupper((string) $version->currency_code);
                    $walletCurrency = strtoupper((string) $wallet->currency_code);
                    if ($packageCurrency !== self::EXCLUSIVE_CURRENCY || $walletCurrency !== self::EXCLUSIVE_CURRENCY) {
                        throw new DomainException(
                            'UNSUPPORTED_CURRENCY: Customer card purchasing supports YER exclusively without currency conversion.'
                        );
                    }

                    $unitPrice = bcadd((string) $version->list_price, '0', 4);
                    if (bccomp($unitPrice, '0.0000', 4) <= 0) {
                        throw new DomainException('INVALID_PACKAGE_PRICE: Package version does not have a valid positive price.');
                    }

                    VoucherBatchFundingService::assertCustomerPurchaseExposure($version, $unitPrice, $nowUtc);

                    $totalPrice = bcmul($unitPrice, (string) $quantity, 4);
                    if (bccomp($totalPrice, '0.0000', 4) <= 0) {
                        throw new DomainException('INVALID_PACKAGE_PRICE: Computed order total is not positive.');
                    }

                    // 5. Verify sufficient wallet balance (no negative balances ever)
                    $balanceBefore = bcadd((string) $wallet->balance, '0', 4);
                    if (bccomp($balanceBefore, $totalPrice, 4) < 0) {
                        throw new DomainException(
                            "INSUFFICIENT_WALLET_BALANCE: Available balance ({$balanceBefore} YER) is lower than total order price ({$totalPrice} YER for {$quantity} card(s))."
                        );
                    }

                    // 6. Acquire Lock #3 (vouchers in strict deterministic FIFO order: available_at_utc ASC, id ASC)
                    $lockedVouchers = $this->eligibleInventoryQuery((int) $version->id, $nowUtc)
                        ->orderBy('v.customer_inventory_available_at_utc', 'asc')
                        ->orderBy('v.id', 'asc')
                        ->limit($quantity)
                        ->select('v.*')
                        ->lockForUpdate()
                        ->get();

                    $availableLockedCount = $lockedVouchers->count();
                    if ($availableLockedCount < $quantity) {
                        throw new DomainException(
                            "CARD_INVENTORY_UNAVAILABLE: Requested quantity ({$quantity}) exceeds available approved inventory ({$availableLockedCount}). Partial fulfillment is not permitted."
                        );
                    }

                    $voucherIds = [];
                    $batchIds = [];
                    foreach ($lockedVouchers as $voucher) {
                        $this->assertIntactVoucherCredentials($voucher);
                        $voucherIds[] = (int) $voucher->id;
                        $batchIds[] = (int) $voucher->batch_id;
                    }
                    $uniqueBatchIds = array_values(array_unique($batchIds));

                    // 7. Atomic conditional transition GENERATED -> SOLD for ALL requested cards;
                    // preserves original credentials, package config, and NULL activation state.
                    $updatedRows = DB::table('vouchers')
                        ->whereIn('id', $voucherIds)
                        ->where('package_version_id', (int) $version->id)
                        ->where('status', 'GENERATED')
                        ->where('funding_type', 'COMMERCIAL_PREPAID')
                        ->where('customer_purchase_approved', true)
                        ->whereNull('customer_allocated_at_utc')
                        ->whereNull('sold_at_utc')
                        ->whereNull('activated_at_utc')
                        ->update([
                            'status' => 'SOLD',
                            'sold_at_utc' => $nowMicros,
                            'customer_allocated_at_utc' => $nowMicros,
                            'updated_at' => $nowUtc,
                        ]);

                    if ($updatedRows !== $quantity) {
                        throw new DomainException(
                            'CARD_ALLOCATION_CONFLICT: One or more selected cards are no longer available for allocation.'
                        );
                    }

                    // 8. Assign ownership of every allocated card to the customer (DB UNIQUE on voucher_id)
                    $linkRows = [];
                    foreach ($voucherIds as $vid) {
                        $linkRows[] = [
                            'voucher_id' => $vid,
                            'customer_user_id' => $customerUserId,
                            'linked_at_utc' => $nowUtc,
                        ];
                    }
                    DB::table('voucher_customer_links')->insert($linkRows);

                    $orderNumber = $this->generateOrderNumber($nowUtc);

                    // 9. Deduct exact total price from wallet balance (non-negative enforced in app + DB CHECK)
                    $balanceAfter = bcsub($balanceBefore, $totalPrice, 4);
                    if (bccomp($balanceAfter, '0.0000', 4) < 0) {
                        throw new DomainException('INSUFFICIENT_WALLET_BALANCE: Wallet balance cannot become negative.');
                    }

                    DB::table('customer_wallets')->where('id', $wallet->id)->update([
                        'balance' => $balanceAfter,
                        'updated_at' => $nowUtc,
                    ]);

                    // 10. Post ONE balanced non-revenue double-entry journal for the full order total
                    $walletLiabilityId = $this->ledger->ensureAccount(
                        code: 'LIABILITY:CUSTOMER_WALLET_LIABILITY:YER',
                        name: 'Customer Internal Wallet Liability (YER)',
                        accountType: 'LIABILITY',
                        ownerType: 'PLATFORM',
                        ownerId: null,
                        currencyCode: self::EXCLUSIVE_CURRENCY,
                    );
                    $deferredVoucherLiabilityId = $this->ledger->ensureAccount(
                        code: 'LIABILITY:DEFERRED_VOUCHER_LIABILITY:YER',
                        name: 'Deferred Prepaid Voucher Liability (YER)',
                        accountType: 'LIABILITY',
                        ownerType: 'PLATFORM',
                        ownerId: null,
                        currencyCode: self::EXCLUSIVE_CURRENCY,
                    );

                    $scopedJournalKey = $this->scopedKey('je:card-purchase', $customerUserId, $trimmedKey);
                    $journalEntryId = $this->ledger->postEntry(
                        idempotencyKey: $scopedJournalKey,
                        eventType: 'CUSTOMER_CARD_PURCHASE',
                        referenceType: 'customer_purchase_order',
                        referenceId: $orderNumber,
                        description: "Customer #{$customerUserId} purchased {$quantity} card(s) ({$pkg->code}) under order {$orderNumber} from internal wallet; deferred liability only",
                        lines: [
                            ['account_id' => $walletLiabilityId, 'debit' => $totalPrice],
                            ['account_id' => $deferredVoucherLiabilityId, 'credit' => $totalPrice],
                        ],
                        currencyCode: self::EXCLUSIVE_CURRENCY,
                        createdByUserId: $customerUserId,
                        auditMetadata: [
                            'category' => 'CUSTOMER_CARD_PURCHASE',
                            'allocation_mode' => 'FIFO_APPROVED_INVENTORY',
                            'order_number' => $orderNumber,
                            'customer_user_id' => $customerUserId,
                            'package_id' => $packageId,
                            'package_version_id' => (int) $version->id,
                            'quantity' => $quantity,
                            'unit_price_amount' => $unitPrice,
                            'total_price_amount' => $totalPrice,
                            'batch_ids' => $uniqueBatchIds,
                            'voucher_ids' => $voucherIds,
                            'revenue_recognized' => false,
                        ],
                    );

                    // 11. Record immutable wallet DEBIT transaction for the full order total
                    $scopedWalletTxKey = $this->scopedKey('card-purchase', $customerUserId, $trimmedKey);
                    $walletTxId = DB::table('customer_wallet_transactions')->insertGetId([
                        'wallet_id' => (int) $wallet->id,
                        'user_id' => $customerUserId,
                        'idempotency_key' => $scopedWalletTxKey,
                        'transaction_type' => 'CARD_PURCHASE',
                        'direction' => 'DEBIT',
                        'amount' => $totalPrice,
                        'balance_before' => $balanceBefore,
                        'balance_after' => $balanceAfter,
                        'currency_code' => self::EXCLUSIVE_CURRENCY,
                        'reference_type' => 'customer_purchase_order',
                        'reference_id' => $orderNumber,
                        'journal_entry_id' => $journalEntryId,
                        'actor_user_id' => $customerUserId,
                        'notes' => "Card purchase order {$orderNumber}: {$quantity}x {$pkg->name_en} ({$pkg->code})",
                        'created_at' => $nowMicros,
                    ]);

                    // 12. Record authoritative customer purchase order header
                    $orderId = DB::table('customer_purchase_orders')->insertGetId([
                        'order_number' => $orderNumber,
                        'user_id' => $customerUserId,
                        'wallet_id' => (int) $wallet->id,
                        'package_id' => $packageId,
                        'package_version_id' => (int) $version->id,
                        'quantity' => $quantity,
                        'unit_price_amount' => $unitPrice,
                        'total_price_amount' => $totalPrice,
                        'currency_code' => self::EXCLUSIVE_CURRENCY,
                        'operation_scope' => self::OPERATION_SCOPE,
                        'idempotency_key' => $trimmedKey,
                        'request_fingerprint' => $fingerprint,
                        'status' => 'COMPLETED',
                        'wallet_balance_before' => $balanceBefore,
                        'wallet_balance_after' => $balanceAfter,
                        'wallet_transaction_id' => $walletTxId,
                        'journal_entry_id' => $journalEntryId,
                        'purchased_at_utc' => $nowMicros,
                        'created_at' => $nowUtc,
                        'updated_at' => $nowUtc,
                    ]);

                    // 13. Record immutable per-card order items in exact FIFO line order (DB UNIQUE on voucher_id)
                    $itemRows = [];
                    foreach ($voucherIds as $index => $vid) {
                        $itemRows[] = [
                            'purchase_order_id' => $orderId,
                            'line_number' => $index + 1,
                            'user_id' => $customerUserId,
                            'wallet_id' => (int) $wallet->id,
                            'package_id' => $packageId,
                            'package_version_id' => (int) $version->id,
                            'voucher_id' => $vid,
                            'idempotency_key' => $trimmedKey,
                            'price_amount' => $unitPrice,
                            'currency_code' => self::EXCLUSIVE_CURRENCY,
                            'status' => 'COMPLETED',
                            'wallet_transaction_id' => $walletTxId,
                            'journal_entry_id' => $journalEntryId,
                            'purchased_at_utc' => $nowMicros,
                            'created_at' => $nowUtc,
                            'updated_at' => $nowUtc,
                        ];
                    }
                    DB::table('customer_card_purchases')->insert($itemRows);

                    // 14. Fail-closed verification that EVERY allocated card satisfies approved roaming eligibility rules
                    $allocatedVouchers = DB::table('vouchers')
                        ->whereIn('id', $voucherIds)
                        ->get();

                    if ($allocatedVouchers->count() !== $quantity) {
                        throw new DomainException('CARD_ALLOCATION_CONFLICT: Allocated card verification count mismatch.');
                    }

                    foreach ($allocatedVouchers as $allocatedVoucher) {
                        $roamingEligibility = $this->eligibility->verifyVoucherEligibility($allocatedVoucher, true);
                        if (! $roamingEligibility['eligible']) {
                            throw new DomainException(
                                'CARD_ROAMING_INELIGIBLE: Allocated card #'.$allocatedVoucher->id.' failed roaming eligibility verification ('.$roamingEligibility['reason_code'].').'
                            );
                        }
                    }

                    // 15. Record immutable audit trail
                    $this->audit->record(
                        action: 'customer.card_purchased',
                        actorUserId: $customerUserId,
                        actorRole: 'customer_account',
                        targetType: 'customer_purchase_order',
                        targetId: (string) $orderId,
                        metadata: [
                            'allocation_mode' => 'FIFO_APPROVED_INVENTORY',
                            'order_id' => $orderId,
                            'order_number' => $orderNumber,
                            'package_id' => $packageId,
                            'package_version_id' => (int) $version->id,
                            'quantity' => $quantity,
                            'unit_price_amount' => $unitPrice,
                            'total_price_amount' => $totalPrice,
                            'currency_code' => self::EXCLUSIVE_CURRENCY,
                            'batch_ids' => $uniqueBatchIds,
                            'voucher_ids' => $voucherIds,
                            'balance_before' => $balanceBefore,
                            'balance_after' => $balanceAfter,
                            'wallet_transaction_id' => $walletTxId,
                            'journal_entry_id' => $journalEntryId,
                            'revenue_recognized' => false,
                        ],
                        request: $request,
                    );

                    $orderRow = DB::table('customer_purchase_orders')->where('id', $orderId)->firstOrFail();
                    $updatedWallet = DB::table('customer_wallets')->where('id', $wallet->id)->firstOrFail();

                    return $this->formatOrderResult($orderRow, $updatedWallet, false);
                });
            } catch (UniqueConstraintViolationException|QueryException $e) {
                if ($this->isUniqueViolation($e)) {
                    return DB::transaction(function () use ($customerUserId, $trimmedKey, $fingerprint, $e): array {
                        // A rolled-back attempt no longer holds its customer lock.
                        // Re-acquire it before returning any previously committed card credentials.
                        $this->lockEligibleCustomer($customerUserId);
                        $wallet = DB::table('customer_wallets')
                            ->where('user_id', $customerUserId)
                            ->lockForUpdate()
                            ->first();
                        $winner = DB::table('customer_purchase_orders')
                            ->where('user_id', $customerUserId)
                            ->where('operation_scope', self::OPERATION_SCOPE)
                            ->where('idempotency_key', $trimmedKey)
                            ->sharedLock()
                            ->first();

                        if (! $winner) {
                            throw $e;
                        }
                        if ((string) $winner->request_fingerprint !== $fingerprint) {
                            throw new DomainException(
                                'IDEMPOTENCY_CONFLICT: Purchase idempotency key was already used with different request parameters.'
                            );
                        }

                        if (! $wallet || (int) $wallet->id !== (int) $winner->wallet_id || (string) $wallet->status !== 'ACTIVE') {
                            throw new DomainException('WALLET_NOT_ACTIVE: Customer wallet is frozen or inactive.');
                        }

                        return $this->formatOrderResult($winner, $wallet, true);
                    });
                }

                throw $e;
            }
        });
    }

    private function lockEligibleCustomer(int $customerUserId): void
    {
        // A shared row lock is sufficient: purchase does not update the user, and the
        // administrative status writer requires an exclusive lock on the same row.
        // It remains compatible with foreign-key reads from other wallet operations.
        /** @var User|null $customer */
        $customer = User::query()->where('id', $customerUserId)->sharedLock()->first();
        if (! $customer || ! $customer->isActiveAccount() || ! $customer->hasAnyRole(User::CUSTOMER_ROLES)) {
            throw new DomainException('CUSTOMER_NOT_ELIGIBLE: Active customer account required.');
        }
    }

    /**
     * List purchase orders belonging strictly to the given customer.
     *
     * @return list<array<string, mixed>>
     */
    public function listCustomerOrders(int $customerUserId, int $limit = 100): array
    {
        $orders = DB::table('customer_purchase_orders AS o')
            ->join('packages AS pkg', 'pkg.id', '=', 'o.package_id')
            ->where('o.user_id', $customerUserId)
            ->orderByDesc('o.id')
            ->limit(max(1, min($limit, 200)))
            ->select([
                'o.*',
                'pkg.code AS package_code',
                'pkg.name_ar AS package_name_ar',
                'pkg.name_en AS package_name_en',
                'pkg.visual_tier AS package_visual_tier',
            ])
            ->get();

        return $orders->map(fn (object $order): array => $this->formatOrderSummary($order))->all();
    }

    /**
     * Fetch a single purchase order with all allocated cards strictly owned by the given customer.
     *
     * @return array<string, mixed>|null
     */
    public function getCustomerOrderDetail(int $customerUserId, int $orderId): ?array
    {
        $order = DB::table('customer_purchase_orders AS o')
            ->join('packages AS pkg', 'pkg.id', '=', 'o.package_id')
            ->where('o.id', $orderId)
            ->where('o.user_id', $customerUserId)
            ->select([
                'o.*',
                'pkg.code AS package_code',
                'pkg.name_ar AS package_name_ar',
                'pkg.name_en AS package_name_en',
                'pkg.visual_tier AS package_visual_tier',
            ])
            ->first();

        if (! $order) {
            return null;
        }

        $items = $this->getOrderPurchaseItems($customerUserId, $orderId);
        $cards = array_map(static fn (array $item): array => $item['card'], $items);

        return [
            ...$this->formatOrderSummary($order),
            'purchases' => $items,
            'cards' => $cards,
        ];
    }

    /**
     * List purchased cards belonging strictly to the given customer. Credentials require explicit opt-in.
     *
     * @return list<array<string, mixed>>
     */
    public function listCustomerPurchases(int $customerUserId, int $limit = 100, bool $includeCredentials = false, bool $customerFacing = true): array
    {
        $query = DB::table('customer_card_purchases AS p')
            ->leftJoin('customer_wallet_transactions AS payer_tx', 'payer_tx.id', '=', 'p.wallet_transaction_id')
            ->join('vouchers AS v', 'v.id', '=', 'p.voucher_id')
            ->join('packages AS pkg', 'pkg.id', '=', 'p.package_id')
            ->join('package_versions AS pv', 'pv.id', '=', 'p.package_version_id')
            ->leftJoin('voucher_quotas AS vq', 'vq.voucher_id', '=', 'v.id')
            ->where('p.user_id', $customerUserId)
            ->orderByDesc('p.id')
            ->limit(max(1, min($limit, 200)))
            ->select([
                'p.*',
                'payer_tx.user_id AS financial_owner_user_id',
                'v.credential_mode',
                'v.status AS voucher_status',
                'v.activated_at_utc',
                'v.expires_at_utc',
                'pkg.code AS package_code',
                'pkg.name_ar AS package_name_ar',
                'pkg.name_en AS package_name_en',
                'pkg.visual_tier AS package_visual_tier',
                'pv.data_limit_bytes',
                'pv.time_limit_seconds',
                'pv.validity_duration_seconds',
                'vq.total_bytes_granted',
                'vq.confirmed_bytes_consumed',
                'vq.active_bytes_reserved',
                'vq.uncertain_bytes_locked',
            ]);

        if ($includeCredentials) {
            $query->addSelect('v.username_display', 'v.secret_verifier');
        }
        $rows = $query->get();

        return $rows->map(fn (object $row): array => $this->formatPurchaseRow($row, $includeCredentials, $customerFacing))->all();
    }

    /**
     * Fetch a single purchased card strictly owned by the given customer.
     *
     * @return array<string, mixed>|null
     */
    /**
     * Approved non-commercial personal gifting of an owned card to another active customer account.
     *
     * Strict Anti-Resale & Immutability Invariants:
     * - Zero commercial payment, wallet movement, price, or marketplace listing.
     * - Bounded to a single personal gift transfer per card (UNIQUE voucher_id in voucher_gift_transfers)
     *   to prevent commercial resale chains.
     * - NEVER resets voucher status, activated_at_utc, expires_at_utc, or quota consumption.
     * - Transfers ownership and credential access strictly to the recipient and revokes sender credential access.
     * - Preserves complete immutable ownership & gifting audit history.
     *
     * @return array{
     *     gift_transfer_id: int,
     *     purchase_id: int,
     *     voucher_id: int,
     *     from_user_id: int,
     *     to_user_id: int,
     *     recipient_email: string|null,
     *     recipient_username: string|null,
     *     voucher_status: string,
     *     activated_at_utc: ?string,
     *     expires_at_utc: ?string,
     *     confirmed_bytes_consumed: int,
     *     gifted_at_utc: string
     * }
     */
    public function giftPurchasedCard(
        int $senderUserId,
        int $purchaseId,
        string $recipientIdentifier,
        ?string $giftNote = null,
        ?Request $request = null,
    ): array {
        $normalizedRecipient = strtolower(trim($recipientIdentifier));
        if ($normalizedRecipient === '') {
            throw new DomainException('GIFT_RECIPIENT_REQUIRED: A valid recipient account identifier is required.');
        }

        $trimmedNote = $giftNote !== null ? trim($giftNote) : null;
        if ($trimmedNote === '') {
            $trimmedNote = null;
        }
        if ($trimmedNote !== null && mb_strlen($trimmedNote) > 255) {
            throw new DomainException('GIFT_NOTE_TOO_LONG: Gift note must not exceed 255 characters.');
        }

        return DB::transaction(function () use ($senderUserId, $purchaseId, $normalizedRecipient, $trimmedNote, $request): array {
            /** @var User|null $sender */
            $sender = User::query()->where('id', $senderUserId)->first();
            if (! $sender || ! $sender->isActiveAccount() || ! $sender->hasAnyRole(User::CUSTOMER_ROLES)) {
                throw new DomainException('CUSTOMER_NOT_ELIGIBLE: Active customer account required.');
            }

            // Reject non-owned cards before resolving a recipient account. The
            // ownership check is repeated under the existing transaction locks.
            if (! DB::table('customer_card_purchases')->where('id', $purchaseId)->where('user_id', $senderUserId)->exists()) {
                throw new DomainException('PURCHASE_NOT_FOUND: Purchased card not found for your account.');
            }

            $recipientByUsername = ! str_contains($normalizedRecipient, '@');
            /** @var User|null $recipient */
            $recipient = User::query()
                ->whereRaw($recipientByUsername ? 'username = ?' : 'LOWER(email) = ?', [$normalizedRecipient])
                ->first();
            if (! $recipient || ! $recipient->isActiveAccount() || ! $recipient->hasAnyRole(User::CUSTOMER_ROLES)) {
                throw new DomainException('GIFT_RECIPIENT_NOT_FOUND: Recipient customer account was not found or is inactive.');
            }

            if ((int) $recipient->id === $senderUserId) {
                throw new DomainException('GIFT_SELF_NOT_ALLOWED: You cannot gift a card to your own account.');
            }

            // Serialize both parties with lifecycle changes in deterministic user-id order.
            $parties = User::query()->whereIn('id', [$senderUserId, $recipient->id])
                ->orderBy('id')->sharedLock()->get()->keyBy('id');
            $sender = $parties->get($senderUserId);
            $recipient = $parties->get($recipient->id);
            if (! $sender || ! $sender->isActiveAccount() || ! $sender->hasAnyRole(User::CUSTOMER_ROLES)
                || ! $recipient || ! $recipient->isActiveAccount() || ! $recipient->hasAnyRole(User::CUSTOMER_ROLES)
                || ($recipientByUsername ? $recipient->username : strtolower((string) $recipient->email)) !== $normalizedRecipient) {
                throw new DomainException('CUSTOMER_NOT_ELIGIBLE: Both gift parties must be active customer accounts.');
            }

            $purchase = DB::table('customer_card_purchases')
                ->where('id', $purchaseId)
                ->where('user_id', $senderUserId)
                ->lockForUpdate()
                ->first();

            if (! $purchase) {
                throw new DomainException('PURCHASE_NOT_FOUND: Purchased card not found for your account.');
            }

            // Canonical lock order: vouchers -> voucher_quotas -> quota_reservations
            $voucher = DB::table('vouchers')
                ->where('id', $purchase->voucher_id)
                ->lockForUpdate()
                ->first();

            if (! $voucher) {
                throw new DomainException('GIFT_CARD_NOT_FOUND: Underlying card record was not found.');
            }

            $quota = DB::table('voucher_quotas')
                ->where('voucher_id', $voucher->id)
                ->lockForUpdate()
                ->first();

            if (! in_array((string) $voucher->status, ['SOLD', 'ACTIVE'], true)) {
                throw new DomainException("GIFT_CARD_NOT_ELIGIBLE: Card in status {$voucher->status} cannot be gifted.");
            }

            $nowUtc = Carbon::now('UTC');
            $nowMicros = $nowUtc->format('Y-m-d H:i:s.u');

            if ($voucher->expires_at_utc !== null && $nowUtc->greaterThanOrEqualTo(Carbon::parse($voucher->expires_at_utc, 'UTC'))) {
                throw new DomainException('GIFT_CARD_EXPIRED: Expired cards cannot be gifted.');
            }

            $confirmedBytes = (int) ($quota->confirmed_bytes_consumed ?? 0);
            $confirmedSeconds = (int) ($quota->confirmed_seconds_consumed ?? 0);
            if ($quota && (
                $confirmedBytes >= (int) $quota->total_bytes_granted
                || $confirmedSeconds >= (int) $quota->total_seconds_granted
            )) {
                throw new DomainException('GIFT_CARD_EXHAUSTED: Exhausted cards cannot be gifted.');
            }

            $hasLiveSession = DB::table('quota_reservations')
                ->where('voucher_id', $voucher->id)
                ->whereIn('state', ['ACTIVE', 'UNCERTAIN'])
                ->lockForUpdate()
                ->exists();
            if ($hasLiveSession) {
                throw new DomainException('GIFT_CARD_SESSION_ACTIVE: Disconnect the active network session before gifting this card.');
            }

            // Anti-resale chain guard: a purchased card may only be personally gifted once
            if (DB::table('voucher_gift_transfers')->where('voucher_id', $voucher->id)->lockForUpdate()->exists()) {
                throw new DomainException('GIFT_RESALE_CHAIN_BLOCKED: This card has already been gifted once and cannot be transferred or resold again.');
            }

            // Transfer ownership strictly without mutating voucher status, activated_at_utc, expires_at_utc, or quota
            DB::table('customer_card_purchases')
                ->where('id', $purchase->id)
                ->update([
                    'user_id' => (int) $recipient->id,
                    'updated_at' => $nowUtc,
                ]);

            $existingLink = DB::table('voucher_customer_links')
                ->where('voucher_id', $voucher->id)
                ->lockForUpdate()
                ->first();
            if ($existingLink) {
                DB::table('voucher_customer_links')
                    ->where('id', $existingLink->id)
                    ->update([
                        'customer_user_id' => (int) $recipient->id,
                        'linked_at_utc' => $nowUtc,
                    ]);
            } else {
                DB::table('voucher_customer_links')->insert([
                    'voucher_id' => (int) $voucher->id,
                    'customer_user_id' => (int) $recipient->id,
                    'linked_at_utc' => $nowUtc,
                ]);
            }

            try {
                $giftTransferId = DB::table('voucher_gift_transfers')->insertGetId([
                    'voucher_id' => (int) $voucher->id,
                    'purchase_id' => (int) $purchase->id,
                    'from_user_id' => $senderUserId,
                    'to_user_id' => (int) $recipient->id,
                    'voucher_status_at_gift' => (string) $voucher->status,
                    'activated_at_utc_at_gift' => $voucher->activated_at_utc,
                    'expires_at_utc_at_gift' => $voucher->expires_at_utc,
                    'confirmed_bytes_consumed_at_gift' => $confirmedBytes,
                    'confirmed_seconds_consumed_at_gift' => $confirmedSeconds,
                    'gift_note' => $trimmedNote,
                    'gifted_at_utc' => $nowMicros,
                    'created_at' => $nowUtc,
                ]);
            } catch (UniqueConstraintViolationException|QueryException $e) {
                if ($this->isUniqueViolation($e)) {
                    throw new DomainException('GIFT_RESALE_CHAIN_BLOCKED: This card has already been gifted once and cannot be transferred or resold again.');
                }

                throw $e;
            }

            $this->audit->record(
                action: 'voucher.gifted',
                actorUserId: $senderUserId,
                actorRole: $sender->roleSlugs()[0] ?? 'customer',
                partnerId: null,
                targetType: 'voucher',
                targetId: (string) $voucher->id,
                reasonCode: 'APPROVED_PERSONAL_GIFT',
                metadata: [
                    'gift_transfer_id' => $giftTransferId,
                    'purchase_id' => (int) $purchase->id,
                    'from_user_id' => $senderUserId,
                    'to_user_id' => (int) $recipient->id,
                    'voucher_status' => (string) $voucher->status,
                    'activated_at_utc' => $voucher->activated_at_utc !== null ? (string) $voucher->activated_at_utc : null,
                    'expires_at_utc' => $voucher->expires_at_utc !== null ? (string) $voucher->expires_at_utc : null,
                    'confirmed_bytes_consumed' => $confirmedBytes,
                ],
                request: $request,
            );

            return [
                'gift_transfer_id' => $giftTransferId,
                'purchase_id' => (int) $purchase->id,
                'voucher_id' => (int) $voucher->id,
                'from_user_id' => $senderUserId,
                'to_user_id' => (int) $recipient->id,
                'recipient_email' => $recipientByUsername ? null : $recipient->email,
                'recipient_username' => $recipientByUsername ? $recipient->username : null,
                'voucher_status' => (string) $voucher->status,
                'activated_at_utc' => $voucher->activated_at_utc !== null ? (string) $voucher->activated_at_utc : null,
                'expires_at_utc' => $voucher->expires_at_utc !== null ? (string) $voucher->expires_at_utc : null,
                'confirmed_bytes_consumed' => $confirmedBytes,
                'gifted_at_utc' => $nowMicros,
            ];
        }, 3);
    }

    public function getCustomerPurchaseDetail(int $customerUserId, int $purchaseId): ?array
    {
        $row = DB::table('customer_card_purchases AS p')
            ->leftJoin('customer_wallet_transactions AS payer_tx', 'payer_tx.id', '=', 'p.wallet_transaction_id')
            ->join('vouchers AS v', 'v.id', '=', 'p.voucher_id')
            ->join('packages AS pkg', 'pkg.id', '=', 'p.package_id')
            ->join('package_versions AS pv', 'pv.id', '=', 'p.package_version_id')
            ->leftJoin('voucher_quotas AS vq', 'vq.voucher_id', '=', 'v.id')
            ->where('p.id', $purchaseId)
            ->where('p.user_id', $customerUserId)
            ->select([
                'p.*',
                'payer_tx.user_id AS financial_owner_user_id',
                'v.username_display',
                'v.secret_verifier',
                'v.credential_mode',
                'v.status AS voucher_status',
                'v.activated_at_utc',
                'v.expires_at_utc',
                'pkg.code AS package_code',
                'pkg.name_ar AS package_name_ar',
                'pkg.name_en AS package_name_en',
                'pkg.visual_tier AS package_visual_tier',
                'pv.data_limit_bytes',
                'pv.time_limit_seconds',
                'pv.validity_duration_seconds',
                'vq.total_bytes_granted',
                'vq.confirmed_bytes_consumed',
                'vq.active_bytes_reserved',
                'vq.uncertain_bytes_locked',
            ])
            ->first();

        return $row ? $this->formatPurchaseRow($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getOrderPurchaseItems(int $customerUserId, int $orderId): array
    {
        $rows = DB::table('customer_card_purchases AS p')
            ->leftJoin('customer_wallet_transactions AS payer_tx', 'payer_tx.id', '=', 'p.wallet_transaction_id')
            ->join('vouchers AS v', 'v.id', '=', 'p.voucher_id')
            ->join('packages AS pkg', 'pkg.id', '=', 'p.package_id')
            ->join('package_versions AS pv', 'pv.id', '=', 'p.package_version_id')
            ->leftJoin('voucher_quotas AS vq', 'vq.voucher_id', '=', 'v.id')
            ->where('p.purchase_order_id', $orderId)
            ->where('p.user_id', $customerUserId)
            ->orderBy('p.line_number', 'asc')
            ->orderBy('p.id', 'asc')
            ->select([
                'p.*',
                'payer_tx.user_id AS financial_owner_user_id',
                'v.username_display',
                'v.secret_verifier',
                'v.credential_mode',
                'v.status AS voucher_status',
                'v.activated_at_utc',
                'v.expires_at_utc',
                'pkg.code AS package_code',
                'pkg.name_ar AS package_name_ar',
                'pkg.name_en AS package_name_en',
                'pkg.visual_tier AS package_visual_tier',
                'pv.data_limit_bytes',
                'pv.time_limit_seconds',
                'pv.validity_duration_seconds',
                'vq.total_bytes_granted',
                'vq.confirmed_bytes_consumed',
                'vq.active_bytes_reserved',
                'vq.uncertain_bytes_locked',
            ])
            ->sharedLock()
            ->get();

        return $rows->map(fn (object $row): array => $this->formatPurchaseRow($row))->all();
    }

    /**
     * Authoritative query for approved, unallocated, roaming-eligible commercial cards
     * available for customer purchasing under a specific package version.
     */
    private function eligibleInventoryQuery(int $packageVersionId, Carbon $nowUtc): Builder
    {
        $nowFormatted = $nowUtc->format('Y-m-d H:i:s.u');

        return DB::table('vouchers as v')
            ->join('voucher_quotas as vq', 'vq.voucher_id', '=', 'v.id')
            ->where('v.package_version_id', $packageVersionId)
            ->where('v.status', 'GENERATED')
            ->where('v.funding_type', 'COMMERCIAL_PREPAID')
            ->where('v.customer_purchase_approved', true)
            ->whereNotNull('v.customer_inventory_available_at_utc')
            ->where('v.customer_inventory_available_at_utc', '<=', $nowFormatted)
            ->whereNull('v.customer_allocated_at_utc')
            ->whereNull('v.sold_at_utc')
            ->whereNull('v.activated_at_utc')
            ->where(function (Builder $q) use ($nowFormatted): void {
                $q->whereNull('v.expires_at_utc')->orWhere('v.expires_at_utc', '>', $nowFormatted);
            })
            ->whereIn('v.credential_mode', ['CODE_ONLY', 'EQUAL_CREDENTIALS', 'DISTINCT_CREDENTIALS'])
            ->where('vq.total_bytes_granted', '>', 0)
            ->where('vq.total_seconds_granted', '>', 0)
            ->where('vq.confirmed_bytes_consumed', 0)
            ->where('vq.active_bytes_reserved', 0)
            ->where('vq.uncertain_bytes_locked', 0)
            ->where('vq.confirmed_seconds_consumed', 0)
            ->where('vq.active_seconds_reserved', 0)
            ->where('vq.uncertain_seconds_locked', 0)
            ->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')
                    ->from('customer_card_purchases as ccp')
                    ->whereColumn('ccp.voucher_id', 'v.id');
            })
            ->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')
                    ->from('voucher_customer_links as vcl')
                    ->whereColumn('vcl.voucher_id', 'v.id');
            })
            ->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')
                    ->from('sales_orders as so')
                    ->whereColumn('so.voucher_id', 'v.id');
            })
            ->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')
                    ->from('agent_voucher_inventory as avi')
                    ->whereColumn('avi.voucher_id', 'v.id')
                    ->whereIn('avi.status', ['ALLOCATED', 'SOLD']);
            })
            ->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')
                    ->from('voucher_batch_funding_approvals as vbfa')
                    ->whereColumn('vbfa.batch_id', 'v.batch_id');
            })
            ->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')
                    ->from('quota_reservations as qr')
                    ->whereColumn('qr.voucher_id', 'v.id');
            });
    }

    private function assertIntactVoucherCredentials(object $voucher): void
    {
        if (! is_string($voucher->username_display) || trim($voucher->username_display) === '') {
            throw new DomainException('CARD_CREDENTIALS_INVALID: Selected inventory card has invalid username.');
        }

        if (! is_string($voucher->secret_verifier) || $voucher->secret_verifier === '') {
            throw new DomainException('CARD_CREDENTIALS_INVALID: Selected inventory card is missing credential verifier.');
        }

        try {
            $decrypted = Crypt::decryptString($voucher->secret_verifier);
        } catch (\Throwable) {
            throw new DomainException('CARD_CREDENTIALS_INVALID: Selected inventory card credentials cannot be verified.');
        }

        if ($decrypted === '') {
            throw new DomainException('CARD_CREDENTIALS_INVALID: Selected inventory card has an empty credential secret.');
        }
    }

    private function resolvePurchasableVersion(int $packageId, ?Carbon $nowUtc = null): ?object
    {
        $nowStr = ($nowUtc ?? Carbon::now('UTC'))->format('Y-m-d H:i:s');

        $versions = DB::table('package_versions')
            ->where('package_id', $packageId)
            ->where('list_price', '>', 0)
            ->where('is_open_plan', false)
            ->whereNotNull('data_limit_bytes')
            ->where('data_limit_bytes', '>', 0)
            ->where('effective_from_utc', '<=', $nowStr)
            ->where(function ($q) use ($nowStr): void {
                $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $nowStr);
            })
            ->orderByDesc('version_number')
            ->get();

        foreach ($versions as $version) {
            $model = strtoupper((string) ($version->package_model ?? 'DATA_ONLY'));
            if (! in_array($model, PackageManagerService::DEFERRED_COMMERCIAL_MODELS, true)) {
                return $version;
            }
        }

        return null;
    }

    /**
     * Build deterministic SHA-256 canonical request fingerprint for idempotency conflict detection.
     */
    private function buildRequestFingerprint(int $customerUserId, int $packageId, int $quantity): string
    {
        $canonical = [
            'currency_code' => self::EXCLUSIVE_CURRENCY,
            'customer_user_id' => $customerUserId,
            'operation_scope' => self::OPERATION_SCOPE,
            'package_id' => $packageId,
            'quantity' => $quantity,
        ];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /**
     * Build a customer-scoped idempotency key that always fits within VARCHAR(128).
     */
    private function scopedKey(string $prefix, int $customerUserId, string $idempotencyKey): string
    {
        $candidate = "{$prefix}:{$customerUserId}:{$idempotencyKey}";
        if (strlen($candidate) <= 128) {
            return $candidate;
        }

        return "{$prefix}:{$customerUserId}:sha256:".hash('sha256', $idempotencyKey);
    }

    private function generateOrderNumber(Carbon $nowUtc): string
    {
        return 'CPO-'.$nowUtc->format('YmdHis').'-'.strtoupper(bin2hex(random_bytes(4)));
    }

    /**
     * Execute a database transaction callback with bounded retries ONLY for retryable
     * InnoDB deadlock (1213 / 40001) and lock-wait timeout (1205) errors.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function executeWithBoundedRetry(int $maxAttempts, callable $callback): mixed
    {
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                return $callback();
            } catch (QueryException $e) {
                if ($attempt < $maxAttempts && $this->isRetryableTransactionError($e)) {
                    usleep(random_int(15_000, 45_000) * $attempt);

                    continue;
                }

                throw $e;
            }
        }
    }

    private function isRetryableTransactionError(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '40001' || in_array($driverCode, [1205, 1213], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCatalogItem(object $pkg, object $version, int $availableInventoryCount): array
    {
        $limits = $this->getPurchaseQuantityLimits();

        return [
            'package_id' => (int) $pkg->id,
            'package_version_id' => (int) $version->id,
            'code' => (string) $pkg->code,
            'name_ar' => (string) $pkg->name_ar,
            'name_en' => (string) $pkg->name_en,
            'visual_tier' => (string) ($pkg->visual_tier ?? 'generic'),
            'version_number' => (int) $version->version_number,
            'package_model' => (string) ($version->package_model ?? 'DATA_ONLY'),
            'data_limit_bytes' => (int) $version->data_limit_bytes,
            'time_limit_seconds' => $version->time_limit_seconds !== null ? (int) $version->time_limit_seconds : null,
            'validity_duration_seconds' => (int) $version->validity_duration_seconds,
            'rate_limit_up_kbps' => (int) $version->rate_limit_up_kbps,
            'rate_limit_down_kbps' => (int) $version->rate_limit_down_kbps,
            'credential_mode' => (string) $version->credential_mode,
            'price_amount' => bcadd((string) $version->list_price, '0', 4),
            'currency_code' => (string) $version->currency_code,
            'available_inventory_count' => $availableInventoryCount,
            'is_available' => $availableInventoryCount > 0,
            'min_purchase_quantity' => $limits['min_quantity'],
            'max_purchase_quantity' => min($limits['max_quantity'], $availableInventoryCount),
        ];
    }

    /**
     * @return array{
     *     order: array<string, mixed>,
     *     purchase: array<string, mixed>,
     *     purchases: list<array<string, mixed>>,
     *     card: array<string, mixed>,
     *     cards: list<array<string, mixed>>,
     *     wallet: array<string, mixed>,
     *     idempotent_replay: bool
     * }
     */
    private function formatOrderResult(object $orderRow, object $wallet, bool $idempotentReplay): array
    {
        $orderDetail = DB::table('customer_purchase_orders AS o')
            ->join('packages AS pkg', 'pkg.id', '=', 'o.package_id')
            ->where('o.id', (int) $orderRow->id)
            ->select([
                'o.*',
                'pkg.code AS package_code',
                'pkg.name_ar AS package_name_ar',
                'pkg.name_en AS package_name_en',
                'pkg.visual_tier AS package_visual_tier',
            ])
            ->sharedLock()
            ->firstOrFail();

        $items = $this->getOrderPurchaseItems((int) $orderRow->user_id, (int) $orderRow->id);
        if ($items === []) {
            throw new DomainException('Purchased order items could not be loaded.');
        }

        $cards = array_map(static fn (array $item): array => $item['card'], $items);
        $formattedWallet = $this->accounts->formatWallet($wallet);
        $formattedWallet['balance_before'] = bcadd((string) $orderRow->wallet_balance_before, '0', 4);
        $formattedWallet['balance_after'] = bcadd((string) $orderRow->wallet_balance_after, '0', 4);

        return [
            'order' => $this->formatOrderSummary($orderDetail),
            'purchase' => $items[0],
            'purchases' => $items,
            'card' => $cards[0],
            'cards' => $cards,
            'wallet' => $formattedWallet,
            'idempotent_replay' => $idempotentReplay,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrderSummary(object $order): array
    {
        return [
            'id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'user_id' => (int) $order->user_id,
            'package_id' => (int) $order->package_id,
            'package_version_id' => (int) $order->package_version_id,
            'package_code' => (string) $order->package_code,
            'package_name_ar' => (string) $order->package_name_ar,
            'package_name_en' => (string) $order->package_name_en,
            'quantity' => (int) $order->quantity,
            'unit_price_amount' => bcadd((string) $order->unit_price_amount, '0', 4),
            'total_price_amount' => bcadd((string) $order->total_price_amount, '0', 4),
            'currency_code' => (string) $order->currency_code,
            'status' => (string) $order->status,
            'operation_scope' => (string) $order->operation_scope,
            'idempotency_key' => (string) $order->idempotency_key,
            'wallet_balance_before' => bcadd((string) $order->wallet_balance_before, '0', 4),
            'wallet_balance_after' => bcadd((string) $order->wallet_balance_after, '0', 4),
            'wallet_transaction_id' => (int) $order->wallet_transaction_id,
            'journal_entry_id' => (int) $order->journal_entry_id,
            'purchased_at_utc' => (string) $order->purchased_at_utc,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPurchaseRow(object $row, bool $includeCredentials = true, bool $customerFacing = true): array
    {
        $secretPlain = null;
        if ($includeCredentials && is_string($row->secret_verifier) && $row->secret_verifier !== '') {
            try {
                $secretPlain = Crypt::decryptString($row->secret_verifier);
            } catch (\Throwable) {
                $secretPlain = null;
            }
        }

        $credentialMode = (string) $row->credential_mode;
        $passwordDisplay = $credentialMode === 'CODE_ONLY' ? null : $secretPlain;
        $totalBytes = (int) ($row->total_bytes_granted ?? $row->data_limit_bytes ?? 0);
        $consumedBytes = (int) ($row->confirmed_bytes_consumed ?? 0);
        $reservedBytes = (int) ($row->active_bytes_reserved ?? 0);
        $uncertainBytes = (int) ($row->uncertain_bytes_locked ?? 0);
        $remainingBytes = max(0, $totalBytes - $consumedBytes - $reservedBytes - $uncertainBytes);

        // Ownership can change through gifting; the original payment never changes owner.
        $receivedAsGift = (int) ($row->financial_owner_user_id ?? 0) !== (int) $row->user_id;
        $redactPayment = $customerFacing && $receivedAsGift;

        return [
            'received_as_gift' => $receivedAsGift,
            'id' => (int) $row->id,
            'purchase_order_id' => ! $redactPayment && $row->purchase_order_id !== null ? (int) $row->purchase_order_id : null,
            'line_number' => $redactPayment ? null : (int) ($row->line_number ?? 1),
            'user_id' => (int) $row->user_id,
            'package_id' => (int) $row->package_id,
            'package_version_id' => (int) $row->package_version_id,
            'package_code' => (string) $row->package_code,
            'package_name_ar' => (string) $row->package_name_ar,
            'package_name_en' => (string) $row->package_name_en,
            'price_amount' => $redactPayment ? null : bcadd((string) $row->price_amount, '0', 4),
            'currency_code' => (string) $row->currency_code,
            'status' => (string) $row->status,
            'idempotency_key' => $redactPayment ? null : (string) $row->idempotency_key,
            'wallet_transaction_id' => $redactPayment ? null : (int) $row->wallet_transaction_id,
            'journal_entry_id' => $redactPayment ? null : (int) $row->journal_entry_id,
            'purchased_at_utc' => $redactPayment ? null : (string) $row->purchased_at_utc,
            'card' => [
                'voucher_id' => (int) $row->voucher_id,
                'username' => $includeCredentials ? (string) $row->username_display : null,
                'password' => $passwordDisplay,
                'credential_mode' => $credentialMode,
                'status' => (string) $row->voucher_status,
                'data_limit_bytes' => $totalBytes,
                'consumed_bytes' => $consumedBytes,
                'remaining_bytes' => $remainingBytes,
                'validity_duration_seconds' => (int) $row->validity_duration_seconds,
                'activated_at_utc' => $row->activated_at_utc !== null ? (string) $row->activated_at_utc : null,
                'expires_at_utc' => $row->expires_at_utc !== null ? (string) $row->expires_at_utc : null,
            ],
        ];
    }

    private function isUniqueViolation(UniqueConstraintViolationException|QueryException $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return true;
        }
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' && $driverCode === 1062;
    }
}
