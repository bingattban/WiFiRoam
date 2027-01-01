<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Services\DoubleEntryLedgerService;
use App\Modules\Finance\Services\JournalCorrectionService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Restricted Internal Customer Wallet & Secure Recharge Request Engine.
 *
 * Security & Accounting Invariants:
 * - Wallet funding is ONLY performed by authorized administrators/finance staff.
 * - Uploading payment evidence NEVER increases a customer's wallet balance.
 * - Wallet funding posts DEBIT ASSET:PLATFORM_CASH -> CREDIT LIABILITY:CUSTOMER_WALLET_LIABILITY (NEVER earned revenue).
 * - Customers can NEVER self-credit, withdraw, transfer peer-to-peer, transfer to partners, or mutate ledger rows.
 * - Every credit uses pessimistic row locks, DB-level unique idempotency keys, and exact DECIMAL(18,4) BCMath.
 * - Explicit recharge state transitions are enforced and recorded in `customer_wallet_recharge_state_history`.
 */
final class CustomerWalletService
{
    /** @var list<string> */
    public const ALLOWED_PAYMENT_METHODS = [
        'CASH',
        'BANK_TRANSFER',
        'REMITTANCE',
        'ELECTRONIC_WALLET',
    ];

    /** @var array<string, string> */
    private const PAYMENT_METHOD_ALIASES = [
        'EXCHANGE_OFFICE' => 'REMITTANCE',
        'MONEY_TRANSFER' => 'REMITTANCE',
        'MOBILE_WALLET_AGENT' => 'ELECTRONIC_WALLET',
        'E_WALLET' => 'ELECTRONIC_WALLET',
    ];

    /** @var list<string> */
    public const VALID_RECHARGE_STATUSES = [
        'PENDING',
        'UNDER_REVIEW',
        'APPROVED',
        'REJECTED',
        'CANCELLED',
    ];

    /** @var array<string, list<string>> */
    private const ALLOWED_TRANSITIONS = [
        'PENDING' => ['UNDER_REVIEW', 'APPROVED', 'REJECTED', 'CANCELLED'],
        'UNDER_REVIEW' => ['APPROVED', 'REJECTED'],
        'APPROVED' => [],
        'REJECTED' => [],
        'CANCELLED' => [],
    ];

    public function __construct(
        private readonly CustomerAccountService $accounts,
        private readonly DoubleEntryLedgerService $ledger,
        private readonly AuditLogger $audit,
        private readonly RechargeEvidenceService $evidences,
        private readonly FundingEvidenceRegistryService $fundingRegistry,
        private readonly JournalCorrectionService $journalCorrections,
    ) {}

    public function normalizePaymentMethod(string $paymentMethod): string
    {
        $raw = strtoupper(trim($paymentMethod));
        $normalized = self::PAYMENT_METHOD_ALIASES[$raw] ?? $raw;
        if (! in_array($normalized, self::ALLOWED_PAYMENT_METHODS, true)) {
            throw new DomainException(
                "UNSUPPORTED_PAYMENT_METHOD: Unsupported recharge payment_method ({$paymentMethod}). Allowed: ".implode(', ', self::ALLOWED_PAYMENT_METHODS).'.'
            );
        }

        return $normalized;
    }

    public function isEvidenceRequiredForMethod(string $canonicalMethod): bool
    {
        /** @var list<string> $requiredMethods */
        $requiredMethods = config(
            'wifi_roam.wallet_recharge_evidence.evidence_required_methods',
            ['BANK_TRANSFER', 'REMITTANCE', 'ELECTRONIC_WALLET']
        );

        return in_array(strtoupper($canonicalMethod), $requiredMethods, true);
    }

    /**
     * Controlled administrative funding of a customer's internal wallet.
     *
     * @return array{wallet: array<string, mixed>, transaction: array<string, mixed>, idempotent_replay: bool}
     */
    public function fundWalletByAdmin(
        int $customerUserId,
        string $amount,
        string $reference,
        string $idempotencyKey,
        int $actorUserId,
        ?string $notes = null,
        ?Request $request = null,
        string $paymentMethod = 'CASH',
        ?string $providerName = null,
        ?string $receivingAccount = null,
    ): array {
        $normalizedAmount = $this->normalizePositiveDecimal($amount, 'Wallet funding amount');
        $trimmedRef = trim($reference);
        $trimmedKey = trim($idempotencyKey);

        if ($trimmedRef === '' || mb_strlen($trimmedRef) > 128) {
            throw new DomainException('A funding reference (max 128 chars) is required.');
        }
        if ($trimmedKey === '' || mb_strlen($trimmedKey) > 128) {
            throw new DomainException('An idempotency_key (max 128 chars) is required.');
        }

        $canonicalMethod = $this->normalizePaymentMethod($paymentMethod);
        $identity = $this->fundingRegistry->buildFundingIdentity(
            paymentMethod: $canonicalMethod,
            providerName: $providerName,
            receivingAccount: $receivingAccount,
            externalReference: $trimmedRef,
        );
        // Preserve existing journal identities for short keys; long keys must fit VARCHAR(128).
        $journalKey = mb_strlen('je:wallet-fund:'.$trimmedKey) <= 128
            ? 'je:wallet-fund:'.$trimmedKey
            : 'je:wallet-fund-v2:'.hash('sha256', $trimmedKey);

        try {
            return DB::transaction(function () use (
                $customerUserId,
                $normalizedAmount,
                $trimmedRef,
                $trimmedKey,
                $actorUserId,
                $notes,
                $request,
                $canonicalMethod,
                $identity,
                $journalKey
            ): array {
                /** @var User|null $customer */
                $customer = User::query()->where('id', $customerUserId)->sharedLock()->first();
                if (! $customer || ! $customer->hasAnyRole(User::CUSTOMER_ROLES)) {
                    throw new DomainException('Customer account not found.');
                }

                if (! $customer->isActiveAccount()) {
                    throw new DomainException('WALLET_NOT_ACTIVE: Customer account is not active.');
                }

                $this->accounts->ensureWalletForUser($customerUserId);

                // Canonical lock order: customer_wallets -> customer_wallet_transactions
                $wallet = DB::table('customer_wallets')
                    ->where('user_id', $customerUserId)
                    ->lockForUpdate()
                    ->first();

                if (! $wallet) {
                    throw new DomainException('Customer wallet not found.');
                }
                if ((string) $wallet->status !== 'ACTIVE') {
                    throw new DomainException('WALLET_NOT_ACTIVE: Customer wallet is frozen or inactive.');
                }

                $existingTx = DB::table('customer_wallet_transactions')
                    ->where('idempotency_key', $trimmedKey)
                    ->sharedLock()
                    ->first();
                if ($existingTx) {
                    $this->assertDirectFundingReplayMatches(
                        $existingTx,
                        $wallet,
                        $customerUserId,
                        $trimmedKey,
                        $normalizedAmount,
                        $identity['funding_identity_hash'],
                    );

                    return [
                        'wallet' => $this->accounts->formatWallet($wallet),
                        'transaction' => (array) $existingTx,
                        'idempotent_replay' => true,
                    ];
                }

                $currency = (string) $wallet->currency_code;
                $internalCashReceipt = $canonicalMethod === 'CASH'
                    ? $this->fundingRegistry->generateInternalCashReceiptId()
                    : null;
                $nowUtc = Carbon::now('UTC');

                $registryId = $this->fundingRegistry->reserveFundingIdentity(
                    identity: $identity,
                    amount: $normalizedAmount,
                    currencyCode: $currency,
                    sourceType: 'ADMIN_DIRECT_FUNDING',
                    customerUserId: $customerUserId,
                    walletId: (int) $wallet->id,
                    verifiedByUserId: $actorUserId,
                    rechargeRequestId: null,
                    internalReceiptId: $internalCashReceipt,
                    paymentDate: $nowUtc->format('Y-m-d'),
                    metadata: ['idempotency_key' => $trimmedKey],
                    nowUtc: $nowUtc,
                );

                $cashAccountId = $this->ledger->ensureAccount(
                    code: "ASSET:PLATFORM_CASH:{$currency}",
                    name: "Platform Cash ({$currency})",
                    accountType: 'ASSET',
                    ownerType: 'PLATFORM',
                    ownerId: null,
                    currencyCode: $currency,
                );
                $walletLiabilityId = $this->ledger->ensureAccount(
                    code: "LIABILITY:CUSTOMER_WALLET_LIABILITY:{$currency}",
                    name: "Customer Internal Wallet Liability ({$currency})",
                    accountType: 'LIABILITY',
                    ownerType: 'PLATFORM',
                    ownerId: null,
                    currencyCode: $currency,
                );

                $journalEntryId = $this->ledger->postEntry(
                    idempotencyKey: $journalKey,
                    eventType: 'CUSTOMER_WALLET_FUNDING',
                    referenceType: 'customer_wallet',
                    referenceId: (string) $wallet->id,
                    description: "Controlled admin funding for customer #{$customerUserId} wallet",
                    lines: [
                        ['account_id' => $cashAccountId, 'debit' => $normalizedAmount],
                        ['account_id' => $walletLiabilityId, 'credit' => $normalizedAmount],
                    ],
                    currencyCode: $currency,
                    createdByUserId: $actorUserId,
                    auditMetadata: [
                        'category' => 'CUSTOMER_WALLET_FUNDING',
                        'customer_user_id' => $customerUserId,
                        'revenue_recognized' => false,
                    ],
                );

                $balanceBefore = bcadd((string) $wallet->balance, '0', 4);
                $balanceAfter = bcadd($balanceBefore, $normalizedAmount, 4);

                DB::table('customer_wallets')->where('id', $wallet->id)->update([
                    'balance' => $balanceAfter,
                    'ledger_account_id' => $walletLiabilityId,
                    'updated_at' => $nowUtc,
                ]);

                $txId = DB::table('customer_wallet_transactions')->insertGetId([
                    'wallet_id' => (int) $wallet->id,
                    'user_id' => $customerUserId,
                    'idempotency_key' => $trimmedKey,
                    'transaction_type' => 'ADMIN_FUNDING',
                    'direction' => 'CREDIT',
                    'amount' => $normalizedAmount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'currency_code' => $currency,
                    'reference_type' => 'admin_funding',
                    'reference_id' => $trimmedRef,
                    'journal_entry_id' => $journalEntryId,
                    'actor_user_id' => $actorUserId,
                    'notes' => $notes !== null ? trim($notes) : null,
                    'created_at' => $nowUtc->format('Y-m-d H:i:s.u'),
                ]);

                $this->fundingRegistry->markConsumed($registryId, $txId, $journalEntryId, $nowUtc);

                $this->audit->record(
                    action: 'customer.wallet_funded_by_admin',
                    actorUserId: $actorUserId,
                    targetType: 'customer_wallet',
                    targetId: (string) $wallet->id,
                    metadata: [
                        'customer_user_id' => $customerUserId,
                        'amount' => $normalizedAmount,
                        'currency_code' => $currency,
                        'balance_before' => $balanceBefore,
                        'balance_after' => $balanceAfter,
                        'journal_entry_id' => $journalEntryId,
                        'wallet_transaction_id' => $txId,
                    ],
                    request: $request,
                );

                $updatedWallet = DB::table('customer_wallets')->where('id', $wallet->id)->firstOrFail();
                $tx = DB::table('customer_wallet_transactions')->where('id', $txId)->firstOrFail();

                return [
                    'wallet' => $this->accounts->formatWallet($updatedWallet),
                    'transaction' => (array) $tx,
                    'funding_registry_id' => $registryId,
                    'internal_receipt_id' => $internalCashReceipt,
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (UniqueConstraintViolationException|QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                // Start a fresh transaction after rollback and resolve the requested wallet independently
                // of the row that won the race. A global key must never disclose another customer's wallet.
                return DB::transaction(function () use ($customerUserId, $trimmedKey, $normalizedAmount, $identity, $e): array {
                    $wallet = DB::table('customer_wallets')
                        ->where('user_id', $customerUserId)
                        ->lockForUpdate()
                        ->first();
                    $winner = DB::table('customer_wallet_transactions')
                        ->where('idempotency_key', $trimmedKey)
                        ->sharedLock()
                        ->first();
                    if (! $winner) {
                        throw $e;
                    }
                    if (! $wallet) {
                        throw new DomainException('IDEMPOTENCY_CONFLICT: Idempotency key already used for a different wallet operation.');
                    }
                    $this->assertDirectFundingReplayMatches(
                        $winner,
                        $wallet,
                        $customerUserId,
                        $trimmedKey,
                        $normalizedAmount,
                        $identity['funding_identity_hash'],
                    );
                    if ((string) $wallet->status !== 'ACTIVE') {
                        throw new DomainException('WALLET_NOT_ACTIVE: Customer wallet is frozen or inactive.');
                    }

                    return [
                        'wallet' => $this->accounts->formatWallet($wallet),
                        'transaction' => (array) $winner,
                        'idempotent_replay' => true,
                    ];
                }, 3);
            }

            throw $e;
        }
    }

    /**
     * Customer submits a wallet recharge request with optional initial payment evidence attachments.
     * NEVER increases the wallet balance automatically.
     *
     * @param  list<UploadedFile>  $attachments
     * @return array<string, mixed>
     */
    public function submitRechargeRequest(
        int $customerUserId,
        string $requestedAmount,
        string $paymentMethod,
        string $paymentReference,
        ?string $customerNotes = null,
        ?Request $request = null,
        ?string $paymentDate = null,
        ?string $providerName = null,
        ?string $providerAccountMasked = null,
        array $attachments = [],
    ): array {
        $amount = $this->normalizePositiveDecimal($requestedAmount, 'Requested recharge amount');
        $method = $this->normalizePaymentMethod($paymentMethod);
        $ref = trim($paymentReference);
        if ($ref === '' || mb_strlen($ref) > 128) {
            throw new DomainException('A payment reference is required for recharge requests.');
        }

        $normalizedDate = null;
        if ($paymentDate !== null && trim($paymentDate) !== '') {
            try {
                $parsed = Carbon::createFromFormat('Y-m-d', trim($paymentDate), 'UTC');
                if (! $parsed instanceof Carbon || $parsed->format('Y-m-d') !== trim($paymentDate)) {
                    throw new DomainException('INVALID_PAYMENT_DATE: payment_date must be a valid YYYY-MM-DD date.');
                }
                if ($parsed->isAfter(Carbon::now('UTC')->endOfDay())) {
                    throw new DomainException('INVALID_PAYMENT_DATE: payment_date cannot be in the future.');
                }
                $normalizedDate = $parsed->format('Y-m-d');
            } catch (DomainException $e) {
                throw $e;
            } catch (\Throwable) {
                throw new DomainException('INVALID_PAYMENT_DATE: payment_date must be a valid YYYY-MM-DD date.');
            }
        }

        $cleanProvider = $providerName !== null && trim($providerName) !== '' ? mb_substr(trim($providerName), 0, 128) : null;
        $cleanMaskedAcct = $providerAccountMasked !== null && trim($providerAccountMasked) !== ''
            ? mb_substr(trim($providerAccountMasked), 0, 64)
            : null;
        $evidenceRequired = $this->isEvidenceRequiredForMethod($method);
        $identity = $this->fundingRegistry->buildFundingIdentity(
            paymentMethod: $method,
            providerName: $cleanProvider,
            receivingAccount: $cleanMaskedAcct,
            externalReference: $ref,
        );
        $internalCashReceipt = $method === 'CASH'
            ? $this->fundingRegistry->generateInternalCashReceiptId()
            : null;

        $wallet = $this->accounts->ensureWalletForUser($customerUserId);
        if ((string) $wallet->status !== 'ACTIVE') {
            throw new DomainException('WALLET_NOT_ACTIVE: Wallet is not active.');
        }

        // Reject immediately if this external payment identity was already registered/funded
        $existingRegistry = $this->fundingRegistry->findByIdentityHash($identity['funding_identity_hash']);
        if ($existingRegistry !== null) {
            $isCrossCustomer = (int) $existingRegistry->customer_user_id !== $customerUserId;
            $this->fundingRegistry->recordDuplicateFlag(
                flagType: $isCrossCustomer ? 'CROSS_CUSTOMER_EVIDENCE_REUSE' : 'DUPLICATE_FUNDING_IDENTITY',
                severity: 'CRITICAL',
                rechargeRequestId: null,
                customerUserId: $customerUserId,
                conflictingRechargeRequestId: $existingRegistry->recharge_request_id !== null ? (int) $existingRegistry->recharge_request_id : null,
                conflictingRegistryId: (int) $existingRegistry->id,
                conflictingCustomerUserId: (int) $existingRegistry->customer_user_id,
                fundingIdentityHash: $identity['funding_identity_hash'],
                details: [
                    'stage' => 'submission_blocked_already_funded',
                    'payment_method' => $method,
                    'provider_namespace' => $identity['provider_namespace'],
                    'registry_status' => (string) $existingRegistry->status,
                ],
                request: $request,
            );

            throw new DomainException(
                'DUPLICATE_FUNDING_REFERENCE: This payment reference has already been used for a verified wallet funding event.'
            );
        }

        // Reject if the same customer already has an open PENDING/UNDER_REVIEW request with the exact same funding identity
        $sameCustomerOpen = DB::table('customer_wallet_recharge_requests')
            ->where('user_id', $customerUserId)
            ->where('funding_identity_hash', $identity['funding_identity_hash'])
            ->whereIn('status', ['PENDING', 'UNDER_REVIEW'])
            ->first();
        if ($sameCustomerOpen !== null) {
            $this->fundingRegistry->recordDuplicateFlag(
                flagType: 'DUPLICATE_FUNDING_IDENTITY',
                severity: 'HIGH',
                rechargeRequestId: (int) $sameCustomerOpen->id,
                customerUserId: $customerUserId,
                conflictingRechargeRequestId: (int) $sameCustomerOpen->id,
                conflictingCustomerUserId: $customerUserId,
                fundingIdentityHash: $identity['funding_identity_hash'],
                details: ['stage' => 'duplicate_pending_submission_same_customer'],
                request: $request,
            );

            throw new DomainException(
                'DUPLICATE_FUNDING_REFERENCE: You already have an active recharge request with this payment reference.'
            );
        }

        $attachmentBatch = $attachments === [] ? null : $this->evidences->prepareAttachmentBatch($attachments);

        try {
            return DB::transaction(function () use (
                $customerUserId,
                $wallet,
                $amount,
                $method,
                $ref,
                $normalizedDate,
                $cleanProvider,
                $cleanMaskedAcct,
                $identity,
                $internalCashReceipt,
                $evidenceRequired,
                $customerNotes,
                $attachmentBatch,
                $request
            ): array {
                $customer = User::query()->where('id', $customerUserId)->sharedLock()->first();
                if (! $customer || ! $customer->isActiveAccount() || ! $customer->hasAnyRole(User::CUSTOMER_ROLES)) {
                    throw new DomainException('CUSTOMER_NOT_ELIGIBLE: Active customer account required.');
                }
                $wallet = DB::table('customer_wallets')->where('id', $wallet->id)->sharedLock()->firstOrFail();
                if ((string) $wallet->status !== 'ACTIVE') {
                    throw new DomainException('WALLET_NOT_ACTIVE: Wallet is not active.');
                }

                $nowUtc = Carbon::now('UTC');
                $id = DB::table('customer_wallet_recharge_requests')->insertGetId([
                    'user_id' => $customerUserId,
                    'wallet_id' => (int) $wallet->id,
                    'requested_amount' => $amount,
                    'approved_amount' => null,
                    'currency_code' => (string) $wallet->currency_code,
                    'payment_method' => $method,
                    'payment_reference' => $ref,
                    'payment_date' => $normalizedDate,
                    'provider_name' => $cleanProvider,
                    'provider_account_masked' => $cleanMaskedAcct,
                    'normalized_provider_namespace' => $identity['provider_namespace'],
                    'normalized_payment_reference' => $identity['external_reference_normalized'],
                    'funding_identity_hash' => $identity['funding_identity_hash'],
                    'internal_receipt_id' => $internalCashReceipt,
                    'evidence_required' => $evidenceRequired,
                    'evidence_count' => 0,
                    'duplicate_flag_count' => 0,
                    'has_suspicious_evidence' => false,
                    'customer_notes' => $customerNotes !== null ? trim($customerNotes) : null,
                    'status' => 'PENDING',
                    'decision' => null,
                    'created_at' => $nowUtc,
                    'updated_at' => $nowUtc,
                ]);

                // Flag cross-customer open pending requests sharing the same funding identity for admin investigation
                $crossCustomerPending = DB::table('customer_wallet_recharge_requests')
                    ->where('id', '!=', $id)
                    ->where('user_id', '!=', $customerUserId)
                    ->where('funding_identity_hash', $identity['funding_identity_hash'])
                    ->whereIn('status', ['PENDING', 'UNDER_REVIEW'])
                    ->get();

                foreach ($crossCustomerPending as $conflict) {
                    $this->fundingRegistry->recordDuplicateFlag(
                        flagType: 'CROSS_CUSTOMER_EVIDENCE_REUSE',
                        severity: 'CRITICAL',
                        rechargeRequestId: $id,
                        customerUserId: $customerUserId,
                        conflictingRechargeRequestId: (int) $conflict->id,
                        conflictingCustomerUserId: (int) $conflict->user_id,
                        fundingIdentityHash: $identity['funding_identity_hash'],
                        details: [
                            'stage' => 'cross_customer_pending_collision',
                            'payment_method' => $method,
                            'provider_namespace' => $identity['provider_namespace'],
                        ],
                        request: $request,
                    );
                    $this->fundingRegistry->recordDuplicateFlag(
                        flagType: 'CROSS_CUSTOMER_EVIDENCE_REUSE',
                        severity: 'CRITICAL',
                        rechargeRequestId: (int) $conflict->id,
                        customerUserId: (int) $conflict->user_id,
                        conflictingRechargeRequestId: $id,
                        conflictingCustomerUserId: $customerUserId,
                        fundingIdentityHash: $identity['funding_identity_hash'],
                        details: [
                            'stage' => 'cross_customer_pending_collision_peer',
                            'payment_method' => $method,
                            'provider_namespace' => $identity['provider_namespace'],
                        ],
                        request: $request,
                    );
                }

                $this->recordStateTransition(
                    rechargeRequestId: $id,
                    fromStatus: null,
                    toStatus: 'PENDING',
                    actorUserId: $customerUserId,
                    actorRole: 'customer_account',
                    reason: 'Customer submitted manual wallet recharge request.',
                    metadata: [
                        'payment_method' => $method,
                        'evidence_required' => $evidenceRequired,
                    ],
                    nowUtc: $nowUtc,
                );

                $storedEvidences = [];
                if ($attachmentBatch !== null) {
                    $storedEvidences = ($attachmentBatch['persist'])($id, $customerUserId, $request);
                }

                $this->audit->record(
                    action: 'customer.recharge_request_submitted',
                    actorUserId: $customerUserId,
                    actorRole: 'customer_account',
                    targetType: 'customer_wallet_recharge_request',
                    targetId: (string) $id,
                    metadata: [
                        'requested_amount' => $amount,
                        'currency_code' => (string) $wallet->currency_code,
                        'payment_method' => $method,
                        'payment_date' => $normalizedDate,
                        'provider_name' => $cleanProvider,
                        'evidence_required' => $evidenceRequired,
                        'evidence_count' => count($storedEvidences),
                    ],
                    request: $request,
                );

                $row = (array) DB::table('customer_wallet_recharge_requests')->where('id', $id)->firstOrFail();
                $row['evidences'] = $storedEvidences;

                return $row;
            });
        } catch (\Throwable $e) {
            if ($attachmentBatch !== null) {
                ($attachmentBatch['cleanup'])();
            }
            throw $e;
        }
    }

    /**
     * Explicit state transition: PENDING -> UNDER_REVIEW by an authorized administrator.
     *
     * @return array<string, mixed>
     */
    public function startRechargeReview(
        int $rechargeRequestId,
        int $actorUserId,
        ?string $reviewNotes = null,
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($rechargeRequestId, $actorUserId, $reviewNotes, $request): array {
            $req = DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->lockForUpdate()
                ->first();

            if (! $req) {
                throw new DomainException('RECHARGE_REQUEST_NOT_FOUND: Wallet recharge request not found.');
            }

            $currentStatus = (string) $req->status;
            $this->assertValidTransition($currentStatus, 'UNDER_REVIEW', $rechargeRequestId);

            $nowUtc = Carbon::now('UTC');
            DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->update([
                    'status' => 'UNDER_REVIEW',
                    'under_review_by_user_id' => $actorUserId,
                    'under_review_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'review_notes' => $reviewNotes !== null && trim($reviewNotes) !== '' ? trim($reviewNotes) : $req->review_notes,
                    'updated_at' => $nowUtc,
                ]);

            $this->recordStateTransition(
                rechargeRequestId: $rechargeRequestId,
                fromStatus: $currentStatus,
                toStatus: 'UNDER_REVIEW',
                actorUserId: $actorUserId,
                actorRole: null,
                reason: $reviewNotes !== null ? trim($reviewNotes) : 'Administrator started payment receipt verification.',
                metadata: ['evidence_count' => (int) $req->evidence_count],
                nowUtc: $nowUtc,
            );

            $this->audit->record(
                action: 'customer.recharge_request_under_review',
                actorUserId: $actorUserId,
                targetType: 'customer_wallet_recharge_request',
                targetId: (string) $rechargeRequestId,
                metadata: [
                    'customer_user_id' => (int) $req->user_id,
                    'from_status' => $currentStatus,
                    'to_status' => 'UNDER_REVIEW',
                ],
                request: $request,
            );

            $updated = (array) DB::table('customer_wallet_recharge_requests')->where('id', $rechargeRequestId)->firstOrFail();
            $updated['evidences'] = $this->evidences->listEvidencesForRequest($rechargeRequestId);

            return $updated;
        });
    }

    /**
     * Explicit state transition: PENDING -> CANCELLED by the owning customer.
     *
     * @return array<string, mixed>
     */
    public function cancelRechargeRequest(
        int $rechargeRequestId,
        int $customerUserId,
        ?string $reason = null,
        ?Request $request = null,
    ): array {
        return DB::transaction(function () use ($rechargeRequestId, $customerUserId, $reason, $request): array {
            $req = DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->lockForUpdate()
                ->first();

            if (! $req || (int) $req->user_id !== $customerUserId) {
                throw new DomainException('RECHARGE_REQUEST_NOT_FOUND: Wallet recharge request not found.');
            }

            $currentStatus = (string) $req->status;
            $this->assertValidTransition($currentStatus, 'CANCELLED', $rechargeRequestId);

            $nowUtc = Carbon::now('UTC');
            DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->update([
                    'status' => 'CANCELLED',
                    'decision' => 'CANCELLED',
                    'cancelled_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'updated_at' => $nowUtc,
                ]);

            $this->recordStateTransition(
                rechargeRequestId: $rechargeRequestId,
                fromStatus: $currentStatus,
                toStatus: 'CANCELLED',
                actorUserId: $customerUserId,
                actorRole: 'customer_account',
                reason: $reason !== null && trim($reason) !== '' ? trim($reason) : 'Cancelled by customer before review.',
                metadata: [],
                nowUtc: $nowUtc,
            );

            $this->audit->record(
                action: 'customer.recharge_request_cancelled',
                actorUserId: $customerUserId,
                actorRole: 'customer_account',
                targetType: 'customer_wallet_recharge_request',
                targetId: (string) $rechargeRequestId,
                metadata: [
                    'from_status' => $currentStatus,
                    'to_status' => 'CANCELLED',
                ],
                request: $request,
            );

            $updated = (array) DB::table('customer_wallet_recharge_requests')->where('id', $rechargeRequestId)->firstOrFail();
            $updated['evidences'] = $this->evidences->listEvidencesForRequest($rechargeRequestId);

            return $updated;
        });
    }

    /**
     * Authorize and approve a pending or under-review recharge request after verifying actual funds receipt
     * and required payment evidence, crediting the wallet atomically and locking all evidence permanently.
     *
     * @return array{recharge_request: array<string, mixed>, wallet: array<string, mixed>, transaction: array<string, mixed>, idempotent_replay: bool}
     */
    public function approveRechargeRequest(
        int $rechargeRequestId,
        int $actorUserId,
        string $idempotencyKey,
        ?string $approvedAmount = null,
        ?string $reviewNotes = null,
        ?Request $request = null,
        ?string $financialTransactionReference = null,
        bool $receiptVerified = false,
        bool $acknowledgeSuspiciousFlags = false,
    ): array {
        $trimmedKey = trim($idempotencyKey);
        if ($trimmedKey === '' || mb_strlen($trimmedKey) > 128) {
            throw new DomainException('An approval idempotency_key is required.');
        }

        if (! $receiptVerified) {
            throw new DomainException(
                'RECEIPT_VERIFICATION_REQUIRED: Administrator must verify actual receipt of funds before crediting the wallet.'
            );
        }

        $customerUserId = DB::table('customer_wallet_recharge_requests')->where('id', $rechargeRequestId)->value('user_id');
        if ($customerUserId === null) {
            throw new DomainException('Wallet recharge request not found.');
        }

        $collisionContext = null;

        try {
            return DB::transaction(function () use (
                $rechargeRequestId,
                $customerUserId,
                $actorUserId,
                $trimmedKey,
                $approvedAmount,
                $reviewNotes,
                $financialTransactionReference,
                $acknowledgeSuspiciousFlags,
                $request,
                &$collisionContext
            ): array {
                // Match account closure: user -> recharge request -> wallet.
                $customer = User::query()->whereKey((int) $customerUserId)->sharedLock()->first();
                if (! $customer) {
                    throw new DomainException('Customer account not found.');
                }

                $req = DB::table('customer_wallet_recharge_requests')
                    ->where('id', $rechargeRequestId)
                    ->lockForUpdate()
                    ->first();

                if (! $req || (int) $req->user_id !== (int) $customerUserId) {
                    throw new DomainException('Wallet recharge request not found.');
                }

                $finalAmount = $approvedAmount !== null && trim($approvedAmount) !== ''
                    ? $this->normalizePositiveDecimal($approvedAmount, 'Approved recharge amount')
                    : bcadd((string) $req->requested_amount, '0', 4);

                $wallet = DB::table('customer_wallets')
                    ->where('id', (int) $req->wallet_id)
                    ->lockForUpdate()
                    ->first();

                if (! $wallet) {
                    throw new DomainException('WALLET_NOT_ACTIVE: Customer wallet is not active.');
                }

                if (! $customer->hasAnyRole(User::CUSTOMER_ROLES)) {
                    throw new DomainException('Customer account not found.');
                }

                $currency = (string) $wallet->currency_code;
                $nowUtc = Carbon::now('UTC');

                $verifiedFinRef = $financialTransactionReference !== null && trim($financialTransactionReference) !== ''
                    ? mb_substr(trim($financialTransactionReference), 0, 128)
                    : (string) $req->payment_reference;

                $identity = $this->fundingRegistry->buildFundingIdentity(
                    paymentMethod: (string) $req->payment_method,
                    providerName: $req->provider_name !== null ? (string) $req->provider_name : null,
                    receivingAccount: $req->provider_account_masked !== null ? (string) $req->provider_account_masked : null,
                    externalReference: $verifiedFinRef,
                );

                $evidence = DB::table('customer_wallet_recharge_evidences')
                    ->where('recharge_request_id', $rechargeRequestId)
                    ->whereNull('deleted_at_utc')
                    ->orderBy('id')
                    ->sharedLock()
                    ->get(['id', 'sha256_checksum', 'malware_scan_status']);
                $approvalFingerprint = hash('sha256', json_encode([
                    'version' => 1,
                    'request_id' => $rechargeRequestId,
                    'amount' => $finalAmount,
                    'currency' => $currency,
                    'reference' => $verifiedFinRef,
                    'funding_identity' => $identity['funding_identity_hash'],
                    'evidence' => $evidence->map(fn (object $row): array => [(int) $row->id, (string) $row->sha256_checksum])->all(),
                    'actor' => $actorUserId,
                    'notes' => $reviewNotes !== null ? trim($reviewNotes) : null,
                    'acknowledge_suspicious_flags' => $acknowledgeSuspiciousFlags,
                ], JSON_THROW_ON_ERROR));

                $currentStatus = (string) $req->status;

                if ($currentStatus === 'APPROVED') {
                    if ((string) $req->approval_idempotency_key === $trimmedKey
                        && $req->approval_payload_hash !== null
                        && hash_equals((string) $req->approval_payload_hash, $approvalFingerprint)
                        && $req->wallet_transaction_id !== null
                        && $req->funding_registry_id !== null) {
                        $tx = DB::table('customer_wallet_transactions')->where('id', (int) $req->wallet_transaction_id)->sharedLock()->firstOrFail();
                        $reqArr = (array) $req;
                        $reqArr['evidences'] = $this->evidences->listEvidencesForRequest($rechargeRequestId);

                        return [
                            'recharge_request' => $reqArr,
                            'wallet' => $this->accounts->formatWallet($wallet),
                            'transaction' => (array) $tx,
                            'funding_registry_id' => (int) $req->funding_registry_id,
                            'internal_receipt_id' => $req->internal_receipt_id,
                            'idempotent_replay' => true,
                        ];
                    }

                    throw new DomainException("RECHARGE_REQUEST_ALREADY_APPROVED: Recharge request #{$rechargeRequestId} has already been approved and credited.");
                }

                $this->assertValidTransition($currentStatus, 'APPROVED', $rechargeRequestId);
                if (! $customer->isActiveAccount() || (string) $wallet->status !== 'ACTIVE') {
                    throw new DomainException('WALLET_NOT_ACTIVE: Customer account or wallet is not active.');
                }

                // Enforce method-specific required payment evidence before crediting wallet
                $evidenceRequired = (bool) ($req->evidence_required ?? $this->isEvidenceRequiredForMethod((string) $req->payment_method));
                $activeEvidenceCount = $evidence->count();
                if ($evidenceRequired && $activeEvidenceCount < 1) {
                    throw new DomainException(
                        "EVIDENCE_REQUIRED_FOR_APPROVAL: Payment method {$req->payment_method} requires at least one verified payment evidence attachment before approval."
                    );
                }

                if (app()->isProduction() && $evidence->contains(fn (object $item): bool => ! $this->evidences->hasPassedMalwareScan($item))) {
                    throw new DomainException('EVIDENCE_SCAN_REQUIRED: All attached evidence must pass malware scanning before approval.');
                }

                // Require explicit admin acknowledgment or prior resolution if suspicious evidence flags are OPEN
                $openFlagCount = $this->fundingRegistry->countOpenFlagsForRequest($rechargeRequestId);
                if ($openFlagCount > 0 && ! $acknowledgeSuspiciousFlags) {
                    throw new DomainException(
                        "SUSPICIOUS_EVIDENCE_REVIEW_REQUIRED: Recharge request #{$rechargeRequestId} has {$openFlagCount} open duplicate/suspicious evidence flag(s) that must be reviewed before approval."
                    );
                }

                $internalCashReceipt = $req->internal_receipt_id !== null
                    ? (string) $req->internal_receipt_id
                    : ((string) $req->payment_method === 'CASH'
                        ? $this->fundingRegistry->generateInternalCashReceiptId()
                        : null);

                $collisionContext = [
                    'recharge_request_id' => $rechargeRequestId,
                    'customer_user_id' => (int) $req->user_id,
                    'funding_identity_hash' => $identity['funding_identity_hash'],
                    'payment_method' => $identity['payment_method'],
                    'provider_namespace' => $identity['provider_namespace'],
                ];

                // Atomically reserve funding identity in centralized registry (DB UNIQUE constraint blocks concurrent duplicates)
                $registryId = $this->fundingRegistry->reserveFundingIdentity(
                    identity: $identity,
                    amount: $finalAmount,
                    currencyCode: $currency,
                    sourceType: 'RECHARGE_REQUEST',
                    customerUserId: (int) $req->user_id,
                    walletId: (int) $wallet->id,
                    verifiedByUserId: $actorUserId,
                    rechargeRequestId: $rechargeRequestId,
                    internalReceiptId: $internalCashReceipt,
                    paymentDate: $req->payment_date !== null ? (string) $req->payment_date : null,
                    metadata: [
                        'approval_idempotency_key' => $trimmedKey,
                        'evidence_count' => $activeEvidenceCount,
                        'acknowledged_suspicious_flags' => $acknowledgeSuspiciousFlags,
                    ],
                    nowUtc: $nowUtc,
                );
                $cashAccountId = $this->ledger->ensureAccount(
                    code: "ASSET:PLATFORM_CASH:{$currency}",
                    name: "Platform Cash ({$currency})",
                    accountType: 'ASSET',
                    ownerType: 'PLATFORM',
                    ownerId: null,
                    currencyCode: $currency,
                );
                $walletLiabilityId = $this->ledger->ensureAccount(
                    code: "LIABILITY:CUSTOMER_WALLET_LIABILITY:{$currency}",
                    name: "Customer Internal Wallet Liability ({$currency})",
                    accountType: 'LIABILITY',
                    ownerType: 'PLATFORM',
                    ownerId: null,
                    currencyCode: $currency,
                );

                $txKey = 'recharge-req:'.$rechargeRequestId;
                $journalEntryId = $this->ledger->postEntry(
                    idempotencyKey: 'je:'.$txKey,
                    eventType: 'CUSTOMER_WALLET_RECHARGE_APPROVAL',
                    referenceType: 'customer_wallet_recharge_request',
                    referenceId: (string) $rechargeRequestId,
                    description: "Approved wallet recharge request #{$rechargeRequestId} ({$req->payment_method})",
                    lines: [
                        ['account_id' => $cashAccountId, 'debit' => $finalAmount],
                        ['account_id' => $walletLiabilityId, 'credit' => $finalAmount],
                    ],
                    currencyCode: $currency,
                    createdByUserId: $actorUserId,
                    auditMetadata: [
                        'category' => 'CUSTOMER_WALLET_RECHARGE_APPROVAL',
                        'recharge_request_id' => $rechargeRequestId,
                        'customer_user_id' => (int) $req->user_id,
                        'payment_method' => (string) $req->payment_method,
                        'evidence_count' => $activeEvidenceCount,
                        'revenue_recognized' => false,
                    ],
                );

                $balanceBefore = bcadd((string) $wallet->balance, '0', 4);
                $balanceAfter = bcadd($balanceBefore, $finalAmount, 4);

                DB::table('customer_wallets')->where('id', $wallet->id)->update([
                    'balance' => $balanceAfter,
                    'ledger_account_id' => $walletLiabilityId,
                    'updated_at' => $nowUtc,
                ]);

                $txId = DB::table('customer_wallet_transactions')->insertGetId([
                    'wallet_id' => (int) $wallet->id,
                    'user_id' => (int) $req->user_id,
                    'idempotency_key' => $txKey,
                    'transaction_type' => 'RECHARGE_APPROVAL',
                    'direction' => 'CREDIT',
                    'amount' => $finalAmount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'currency_code' => $currency,
                    'reference_type' => 'customer_wallet_recharge_request',
                    'reference_id' => (string) $rechargeRequestId,
                    'journal_entry_id' => $journalEntryId,
                    'actor_user_id' => $actorUserId,
                    'notes' => $reviewNotes !== null ? trim($reviewNotes) : null,
                    'created_at' => $nowUtc->format('Y-m-d H:i:s.u'),
                ]);

                DB::table('customer_wallet_recharge_requests')
                    ->where('id', $rechargeRequestId)
                    ->update([
                        'approved_amount' => $finalAmount,
                        'status' => 'APPROVED',
                        'decision' => 'APPROVED',
                        'reviewed_by_user_id' => $actorUserId,
                        'reviewed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                        'review_notes' => $reviewNotes !== null ? trim($reviewNotes) : null,
                        'financial_transaction_reference' => $verifiedFinRef,
                        'receipt_verified_by_admin' => true,
                        'evidence_count' => $activeEvidenceCount,
                        'normalized_provider_namespace' => $identity['provider_namespace'],
                        'normalized_payment_reference' => $identity['external_reference_normalized'],
                        'funding_identity_hash' => $identity['funding_identity_hash'],
                        'internal_receipt_id' => $internalCashReceipt,
                        'wallet_transaction_id' => $txId,
                        'journal_entry_id' => $journalEntryId,
                        'funding_registry_id' => $registryId,
                        'approval_idempotency_key' => $trimmedKey,
                        'approval_payload_hash' => $approvalFingerprint,
                        'updated_at' => $nowUtc,
                    ]);

                // Mark funding identity permanently CONSUMED in centralized registry
                $this->fundingRegistry->markConsumed($registryId, $txId, $journalEntryId, $nowUtc);

                // Permanently lock all active financial evidence attachments upon approval
                $lockedCount = $this->evidences->lockEvidenceForRequest($rechargeRequestId, $nowUtc);

                $this->recordStateTransition(
                    rechargeRequestId: $rechargeRequestId,
                    fromStatus: $currentStatus,
                    toStatus: 'APPROVED',
                    actorUserId: $actorUserId,
                    actorRole: null,
                    reason: $reviewNotes !== null ? trim($reviewNotes) : 'Approved after receipt verification.',
                    metadata: [
                        'approved_amount' => $finalAmount,
                        'evidence_locked_count' => $lockedCount,
                        'wallet_transaction_id' => $txId,
                        'journal_entry_id' => $journalEntryId,
                    ],
                    nowUtc: $nowUtc,
                );

                $this->audit->record(
                    action: 'customer.recharge_request_approved',
                    actorUserId: $actorUserId,
                    targetType: 'customer_wallet_recharge_request',
                    targetId: (string) $rechargeRequestId,
                    metadata: [
                        'customer_user_id' => (int) $req->user_id,
                        'requested_amount' => bcadd((string) $req->requested_amount, '0', 4),
                        'approved_amount' => $finalAmount,
                        'balance_before' => $balanceBefore,
                        'balance_after' => $balanceAfter,
                        'evidence_locked_count' => $lockedCount,
                        'wallet_transaction_id' => $txId,
                        'journal_entry_id' => $journalEntryId,
                    ],
                    request: $request,
                );

                $updatedReq = (array) DB::table('customer_wallet_recharge_requests')->where('id', $rechargeRequestId)->firstOrFail();
                $updatedReq['evidences'] = $this->evidences->listEvidencesForRequest($rechargeRequestId);

                return [
                    'recharge_request' => $updatedReq,
                    'wallet' => $this->accounts->formatWallet(DB::table('customer_wallets')->where('id', $wallet->id)->firstOrFail()),
                    'transaction' => (array) DB::table('customer_wallet_transactions')->where('id', $txId)->firstOrFail(),
                    'funding_registry_id' => $registryId,
                    'internal_receipt_id' => $internalCashReceipt,
                    'idempotent_replay' => false,
                ];
            }, 3);
        } catch (DomainException $e) {
            if (str_contains($e->getMessage(), 'DUPLICATE_FUNDING_EVENT') && $collisionContext !== null) {
                $existingReg = $this->fundingRegistry->findByIdentityHash($collisionContext['funding_identity_hash']);
                $this->fundingRegistry->recordDuplicateFlag(
                    flagType: 'CONCURRENT_APPROVAL_COLLISION',
                    severity: 'CRITICAL',
                    rechargeRequestId: $collisionContext['recharge_request_id'],
                    customerUserId: $collisionContext['customer_user_id'],
                    conflictingRechargeRequestId: $existingReg?->recharge_request_id !== null ? (int) $existingReg->recharge_request_id : null,
                    conflictingRegistryId: $existingReg !== null ? (int) $existingReg->id : null,
                    conflictingCustomerUserId: $existingReg !== null ? (int) $existingReg->customer_user_id : null,
                    fundingIdentityHash: $collisionContext['funding_identity_hash'],
                    details: [
                        'stage' => 'approval_blocked_by_registry_unique_constraint',
                        'payment_method' => $collisionContext['payment_method'],
                        'provider_namespace' => $collisionContext['provider_namespace'],
                    ],
                    request: $request,
                );
            }

            throw $e;
        }
    }

    /**
     * Reject a PENDING or UNDER_REVIEW wallet recharge request without touching the wallet balance.
     * Preserves uploaded payment evidence for auditability.
     *
     * @return array<string, mixed>
     */
    public function rejectRechargeRequest(
        int $rechargeRequestId,
        int $actorUserId,
        string $reviewNotes,
        ?Request $request = null,
    ): array {
        $trimmedNotes = trim($reviewNotes);
        if ($trimmedNotes === '') {
            throw new DomainException('A rejection reason / review_notes is required when rejecting a recharge request.');
        }

        return DB::transaction(function () use ($rechargeRequestId, $actorUserId, $trimmedNotes, $request): array {
            $req = DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->lockForUpdate()
                ->first();

            if (! $req) {
                throw new DomainException('Wallet recharge request not found.');
            }

            $currentStatus = (string) $req->status;
            $this->assertValidTransition($currentStatus, 'REJECTED', $rechargeRequestId);

            $nowUtc = Carbon::now('UTC');
            DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->update([
                    'status' => 'REJECTED',
                    'decision' => 'REJECTED',
                    'reviewed_by_user_id' => $actorUserId,
                    'reviewed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'review_notes' => $trimmedNotes,
                    'rejection_reason' => $trimmedNotes,
                    'updated_at' => $nowUtc,
                ]);

            $this->recordStateTransition(
                rechargeRequestId: $rechargeRequestId,
                fromStatus: $currentStatus,
                toStatus: 'REJECTED',
                actorUserId: $actorUserId,
                actorRole: null,
                reason: $trimmedNotes,
                metadata: ['evidence_preserved_count' => (int) $req->evidence_count],
                nowUtc: $nowUtc,
            );

            $this->audit->record(
                action: 'customer.recharge_request_rejected',
                actorUserId: $actorUserId,
                targetType: 'customer_wallet_recharge_request',
                targetId: (string) $rechargeRequestId,
                metadata: [
                    'customer_user_id' => (int) $req->user_id,
                    'requested_amount' => bcadd((string) $req->requested_amount, '0', 4),
                    'rejection_reason' => $trimmedNotes,
                ],
                request: $request,
            );

            $updated = (array) DB::table('customer_wallet_recharge_requests')->where('id', $rechargeRequestId)->firstOrFail();
            $updated['evidences'] = $this->evidences->listEvidencesForRequest($rechargeRequestId);

            return $updated;
        });
    }

    /**
     * Fetch a single recharge request with its evidence attachments and explicit state history.
     *
     * @return array<string, mixed>|null
     */
    public function getRechargeRequestDetail(int $rechargeRequestId, ?int $scopedCustomerUserId = null): ?array
    {
        $query = DB::table('customer_wallet_recharge_requests')->where('id', $rechargeRequestId);
        if ($scopedCustomerUserId !== null) {
            $query->where('user_id', $scopedCustomerUserId);
        }

        $req = $query->first();
        if (! $req) {
            return null;
        }

        $history = DB::table('customer_wallet_recharge_state_history')
            ->where('recharge_request_id', $rechargeRequestId)
            ->orderBy('id')
            ->get()
            ->map(static fn (object $h): array => [
                'id' => (int) $h->id,
                'from_status' => $h->from_status !== null ? (string) $h->from_status : null,
                'to_status' => (string) $h->to_status,
                'actor_user_id' => (int) $h->actor_user_id,
                'actor_role' => $h->actor_role !== null ? (string) $h->actor_role : null,
                'reason' => $h->reason !== null ? (string) $h->reason : null,
                'transitioned_at_utc' => (string) $h->transitioned_at_utc,
            ])
            ->all();

        $row = (array) $req;
        $row['evidences'] = $this->evidences->listEvidencesForRequest($rechargeRequestId);
        $row['state_history'] = $history;
        if ($scopedCustomerUserId === null) {
            $row['duplicate_flags'] = $this->fundingRegistry->listFlagsForRequest($rechargeRequestId);
            $row['funding_registry'] = $req->funding_registry_id !== null
                ? (array) DB::table('wallet_funding_evidence_registry')->where('id', (int) $req->funding_registry_id)->first()
                : null;
        }

        return $row;
    }

    /**
     * Authorized immutable compensating reversal for a previously consumed wallet funding event.
     * Preserves all historical wallet transactions, journal entries, and registry records without deletion.
     *
     * @return array<string, mixed>
     */
    public function reverseWalletFunding(
        int $fundingRegistryId,
        string $reason,
        string $idempotencyKey,
        int $actorUserId,
        ?Request $request = null,
    ): array {
        $trimmedReason = trim($reason);
        $trimmedKey = trim($idempotencyKey);

        if ($trimmedReason === '' || mb_strlen($trimmedReason) < 5) {
            throw new DomainException('A detailed reversal reason (min 5 characters) is strictly required.');
        }
        if ($trimmedKey === '' || mb_strlen($trimmedKey) > 128) {
            throw new DomainException('A reversal idempotency_key (max 128 chars) is required.');
        }

        // Keep existing short-key identities; hash longer keys into a disjoint namespace to fit both 128-character columns.
        $walletReversalKey = mb_strlen('je:funding-rev:'.$trimmedKey) <= 128
            ? 'funding-rev:'.$trimmedKey
            : 'wallet-funding-reversal-v2:'.hash('sha256', $trimmedKey);

        return DB::transaction(function () use ($fundingRegistryId, $trimmedReason, $trimmedKey, $walletReversalKey, $actorUserId, $request): array {
            $registry = DB::table('wallet_funding_evidence_registry')
                ->where('id', $fundingRegistryId)
                ->lockForUpdate()
                ->first();

            if (! $registry) {
                throw new DomainException('FUNDING_REGISTRY_NOT_FOUND: Wallet funding registry entry not found.');
            }

            if ((string) $registry->status === 'REVERSED') {
                if ((string) $registry->reversal_idempotency_key === $trimmedKey
                    && (string) $registry->reversal_reason === $trimmedReason) {
                    $wallet = DB::table('customer_wallets')
                        ->where('id', (int) $registry->wallet_id)
                        ->sharedLock()
                        ->first();
                    $revTx = DB::table('customer_wallet_transactions')
                        ->where('id', $registry->reversal_wallet_transaction_id)
                        ->sharedLock()
                        ->first();
                    $revJournal = DB::table('journal_entries')
                        ->where('id', $registry->reversal_journal_entry_id)
                        ->sharedLock()
                        ->first();

                    if (! $wallet || ! $revTx || ! $revJournal
                        || (int) $wallet->user_id !== (int) $registry->customer_user_id
                        || (int) $revTx->user_id !== (int) $registry->customer_user_id
                        || (int) $revTx->wallet_id !== (int) $wallet->id
                        || (string) $revTx->idempotency_key !== $walletReversalKey
                        || (string) $revTx->transaction_type !== 'REVERSAL'
                        || (string) $revTx->direction !== 'DEBIT'
                        || bccomp((string) $revTx->amount, (string) $registry->amount, 4) !== 0
                        || (string) $revTx->currency_code !== (string) $registry->currency_code
                        || (string) $wallet->currency_code !== (string) $registry->currency_code
                        || (string) $revTx->reference_type !== 'wallet_funding_reversal'
                        || (string) $revTx->reference_id !== (string) $fundingRegistryId
                        || (string) $revTx->notes !== $trimmedReason
                        || (int) $revTx->journal_entry_id !== (int) $revJournal->id
                        || (string) $revJournal->idempotency_key !== 'je:'.$walletReversalKey
                        || (string) $revJournal->currency_code !== (string) $registry->currency_code
                        || $registry->journal_entry_id === null
                        || (int) $revJournal->reverses_journal_entry_id !== (int) $registry->journal_entry_id) {
                        throw new DomainException("FUNDING_ALREADY_REVERSED: Funding registry #{$fundingRegistryId} has inconsistent reversal linkage.");
                    }

                    return [
                        'funding_registry' => (array) $registry,
                        'wallet' => $this->accounts->formatWallet($wallet),
                        'reversal_transaction' => (array) $revTx,
                        'reversal_journal_entry_id' => (int) $registry->reversal_journal_entry_id,
                        'idempotent_replay' => true,
                    ];
                }

                throw new DomainException("FUNDING_ALREADY_REVERSED: Funding registry #{$fundingRegistryId} has already been reversed.");
            }

            if ((string) $registry->status !== 'CONSUMED' || $registry->journal_entry_id === null) {
                throw new DomainException("FUNDING_NOT_REVERSIBLE: Funding registry #{$fundingRegistryId} is in status {$registry->status}.");
            }

            $wallet = DB::table('customer_wallets')
                ->where('id', (int) $registry->wallet_id)
                ->lockForUpdate()
                ->first();

            if (! $wallet) {
                throw new DomainException('Customer wallet not found.');
            }

            $reversalAmount = bcadd((string) $registry->amount, '0', 4);
            $balanceBefore = bcadd((string) $wallet->balance, '0', 4);

            if (bccomp($balanceBefore, $reversalAmount, 4) < 0) {
                throw new DomainException(
                    "INSUFFICIENT_BALANCE_FOR_REVERSAL: Customer wallet balance ({$balanceBefore} {$wallet->currency_code}) is less than the reversal amount ({$reversalAmount} {$wallet->currency_code})."
                );
            }

            // Post immutable compensating journal reversal (links reverses_journal_entry_id without mutating original entry)
            $reversalJournalId = $this->journalCorrections->reverse(
                originalEntryId: (int) $registry->journal_entry_id,
                idempotencyKey: 'je:'.$walletReversalKey,
                reason: $trimmedReason,
                actorUserId: $actorUserId,
            );

            $balanceAfter = bcsub($balanceBefore, $reversalAmount, 4);
            $nowUtc = Carbon::now('UTC');

            DB::table('customer_wallets')
                ->where('id', $wallet->id)
                ->update([
                    'balance' => $balanceAfter,
                    'updated_at' => $nowUtc,
                ]);

            $reversalTxId = (int) DB::table('customer_wallet_transactions')->insertGetId([
                'wallet_id' => (int) $wallet->id,
                'user_id' => (int) $registry->customer_user_id,
                'idempotency_key' => $walletReversalKey,
                'transaction_type' => 'REVERSAL',
                'direction' => 'DEBIT',
                'amount' => $reversalAmount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'currency_code' => (string) $wallet->currency_code,
                'reference_type' => 'wallet_funding_reversal',
                'reference_id' => (string) $fundingRegistryId,
                'journal_entry_id' => $reversalJournalId,
                'actor_user_id' => $actorUserId,
                'notes' => $trimmedReason,
                'created_at' => $nowUtc->format('Y-m-d H:i:s.u'),
            ]);

            DB::table('wallet_funding_evidence_registry')
                ->where('id', $fundingRegistryId)
                ->update([
                    'status' => 'REVERSED',
                    'reversed_by_user_id' => $actorUserId,
                    'reversed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'reversal_reason' => $trimmedReason,
                    'reversal_idempotency_key' => $trimmedKey,
                    'reversal_wallet_transaction_id' => $reversalTxId,
                    'reversal_journal_entry_id' => $reversalJournalId,
                    'updated_at' => $nowUtc,
                ]);

            $this->audit->record(
                action: 'customer.wallet_funding_reversed',
                actorUserId: $actorUserId,
                targetType: 'wallet_funding_evidence_registry',
                targetId: (string) $fundingRegistryId,
                metadata: [
                    'customer_user_id' => (int) $registry->customer_user_id,
                    'original_wallet_transaction_id' => (int) $registry->wallet_transaction_id,
                    'original_journal_entry_id' => (int) $registry->journal_entry_id,
                    'reversal_wallet_transaction_id' => $reversalTxId,
                    'reversal_journal_entry_id' => $reversalJournalId,
                    'reversal_amount' => $reversalAmount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'reason' => $trimmedReason,
                ],
                request: $request,
            );

            $updatedRegistry = (array) DB::table('wallet_funding_evidence_registry')->where('id', $fundingRegistryId)->firstOrFail();
            $updatedWallet = DB::table('customer_wallets')->where('id', $wallet->id)->firstOrFail();
            $revTx = (array) DB::table('customer_wallet_transactions')->where('id', $reversalTxId)->firstOrFail();

            return [
                'funding_registry' => $updatedRegistry,
                'wallet' => $this->accounts->formatWallet($updatedWallet),
                'reversal_transaction' => $revTx,
                'reversal_journal_entry_id' => $reversalJournalId,
                'idempotent_replay' => false,
            ];
        }, 3);
    }

    private function assertValidTransition(string $fromStatus, string $toStatus, int $rechargeRequestId): void
    {
        $allowed = self::ALLOWED_TRANSITIONS[$fromStatus] ?? [];
        if (! in_array($toStatus, $allowed, true)) {
            throw new DomainException(
                "INVALID_RECHARGE_STATE_TRANSITION: Recharge request #{$rechargeRequestId} cannot transition from {$fromStatus} to {$toStatus}."
            );
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordStateTransition(
        int $rechargeRequestId,
        ?string $fromStatus,
        string $toStatus,
        int $actorUserId,
        ?string $actorRole,
        ?string $reason,
        array $metadata,
        Carbon $nowUtc,
    ): void {
        DB::table('customer_wallet_recharge_state_history')->insert([
            'recharge_request_id' => $rechargeRequestId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_user_id' => $actorUserId,
            'actor_role' => $actorRole,
            'reason' => $reason,
            'metadata_json' => $metadata !== [] ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'transitioned_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function normalizePositiveDecimal(string $value, string $label): string
    {
        $trimmed = trim($value);
        if (! preg_match('/^\d{1,14}(\.\d{1,4})?$/D', $trimmed) || bccomp($trimmed, '0.0000', 4) <= 0) {
            throw new DomainException("{$label} must be a strictly positive exact decimal (up to 4 decimal places).");
        }

        return bcadd($trimmed, '0', 4);
    }

    private function assertDirectFundingReplayMatches(
        object $tx,
        object $wallet,
        int $customerUserId,
        string $key,
        string $amount,
        string $fundingIdentityHash,
    ): void {
        if ((int) $wallet->user_id !== $customerUserId
            || (int) $tx->wallet_id !== (int) $wallet->id
            || (int) $tx->user_id !== $customerUserId
            || (string) $tx->idempotency_key !== $key
            || (string) $tx->transaction_type !== 'ADMIN_FUNDING'
            || (string) $tx->direction !== 'CREDIT'
            || (string) $tx->reference_type !== 'admin_funding'
            || (string) $tx->currency_code !== (string) $wallet->currency_code
            || bccomp((string) $tx->amount, $amount, 4) !== 0) {
            throw new DomainException('IDEMPOTENCY_CONFLICT: Idempotency key already used for a different wallet operation.');
        }

        // The canonical registry identity binds the original payment method, provider, account and reference.
        // Missing historical evidence cannot establish a safe replay; do not reserve a new funding event.
        $registry = DB::table('wallet_funding_evidence_registry')
            ->where('wallet_transaction_id', (int) $tx->id)
            ->sharedLock()
            ->first();
        if (! $registry
            || (string) $registry->source_type !== 'ADMIN_DIRECT_FUNDING'
            || ! in_array((string) $registry->status, ['CONSUMED', 'REVERSED'], true)
            || (int) $registry->customer_user_id !== $customerUserId
            || (int) $registry->wallet_id !== (int) $wallet->id
            || (int) $registry->journal_entry_id !== (int) $tx->journal_entry_id
            || (string) $registry->currency_code !== (string) $wallet->currency_code
            || bccomp((string) $registry->amount, $amount, 4) !== 0
            || (string) $registry->external_reference_raw !== (string) $tx->reference_id
            || (string) $registry->funding_identity_hash !== $fundingIdentityHash) {
            throw new DomainException('IDEMPOTENCY_CONFLICT: Idempotency key does not match the recorded funding identity.');
        }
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
