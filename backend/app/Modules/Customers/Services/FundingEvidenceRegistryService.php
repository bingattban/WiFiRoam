<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Centralized Wallet Funding Evidence Registry & Duplicate Prevention Service.
 *
 * Enforces:
 * - Canonical provider-aware normalization of external funding identities without merging unrelated providers.
 * - Database-level UNIQUE(funding_identity_hash) enforcement so one external payment event can NEVER credit
 *   one or multiple customer wallets more than once, even under concurrent approvals.
 * - Controlled internal receipt IDs for CASH payments.
 * - Supplementary SHA-256 attachment reuse detection & suspicious flag workflow for authorized admin review.
 */
final class FundingEvidenceRegistryService
{
    /** @var array<string, string> */
    private const DEFAULT_PROVIDER_ALIASES = [
        'AL KURAIMI' => 'KURAIMI',
        'ALKURAIMI' => 'KURAIMI',
        'AL KURAIMI BANK' => 'KURAIMI',
        'KURAIMI BANK' => 'KURAIMI',
        'KURAIMI ISLAMIC BANK' => 'KURAIMI',
        'AL KURAIMI ISLAMIC BANK' => 'KURAIMI',
        'CAC' => 'CAC_BANK',
        'CAC BANK' => 'CAC_BANK',
        'COOPERATIVE AND AGRICULTURAL CREDIT BANK' => 'CAC_BANK',
        'YKB' => 'YEMEN_KUWAIT_BANK',
        'YEMEN KUWAIT BANK' => 'YEMEN_KUWAIT_BANK',
        'TADHAMON' => 'TADHAMON_BANK',
        'TADHAMON BANK' => 'TADHAMON_BANK',
        'TADHAMON INTERNATIONAL ISLAMIC BANK' => 'TADHAMON_BANK',
        'JAWALI' => 'JAWALI',
        'ONE CASH' => 'ONECASH',
        'ONECASH' => 'ONECASH',
        'FLOUSAK' => 'FLOOSAK',
        'FLOOSAK' => 'FLOOSAK',
        'JEIB' => 'JEIB',
        'JAIB' => 'JEIB',
        'AL AMQI' => 'AL_AMQI_EXCHANGE',
        'ALAMQI' => 'AL_AMQI_EXCHANGE',
        'BIN YALA' => 'BIN_YALA_EXCHANGE',
        'AL NAJM' => 'AL_NAJM_EXCHANGE',
        'ALNAJM' => 'AL_NAJM_EXCHANGE',
    ];

    /** @var array<string, string> */
    private const ARABIC_INDIC_MAP = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Build the canonical funding identity tuple and deterministic SHA-256 hash.
     *
     * @return array{
     *     payment_method: string,
     *     provider_namespace: string,
     *     receiving_account_normalized: string,
     *     external_reference_raw: string,
     *     external_reference_normalized: string,
     *     funding_identity_hash: string
     * }
     */
    public function buildFundingIdentity(
        string $paymentMethod,
        ?string $providerName,
        ?string $receivingAccount,
        string $externalReference,
    ): array {
        $method = strtoupper(trim($paymentMethod));
        $providerNs = $this->normalizeProviderNamespace($method, $providerName);
        $accountNorm = $this->normalizeReceivingAccount($receivingAccount);
        $refRaw = mb_substr(trim($externalReference), 0, 128);
        $refNorm = $this->normalizeExternalReference($refRaw, $providerNs);

        if ($refNorm === '') {
            throw new DomainException('INVALID_PAYMENT_REFERENCE: External payment reference cannot be empty after normalization.');
        }

        $canonicalTuple = implode('|', [
            'v1',
            $method,
            $providerNs,
            $accountNorm,
            $refNorm,
        ]);

        return [
            'payment_method' => $method,
            'provider_namespace' => $providerNs,
            'receiving_account_normalized' => $accountNorm,
            'external_reference_raw' => $refRaw,
            'external_reference_normalized' => $refNorm,
            'funding_identity_hash' => hash('sha256', $canonicalTuple),
        ];
    }

    public function normalizeProviderNamespace(string $paymentMethod, ?string $providerName): string
    {
        if (strtoupper(trim($paymentMethod)) === 'CASH') {
            $trimmed = $providerName !== null ? trim($providerName) : '';
            if ($trimmed === '') {
                return 'INTERNAL_CASH_DESK';
            }
        }

        $raw = $providerName !== null ? trim($providerName) : '';
        if ($raw === '') {
            return 'UNSPECIFIED_PROVIDER';
        }

        $ascii = strtr($raw, self::ARABIC_INDIC_MAP);
        $clean = strtoupper($ascii);
        $clean = (string) preg_replace('/[^A-Z0-9\p{Arabic}]+/u', ' ', $clean);
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        if ($clean === '') {
            return 'UNSPECIFIED_PROVIDER';
        }

        /** @var array<string, string> $configuredAliases */
        $configuredAliases = config('wifi_roam.wallet_funding_deduplication.provider_aliases', []);
        $aliases = array_merge(self::DEFAULT_PROVIDER_ALIASES, $configuredAliases);

        if (isset($aliases[$clean])) {
            return $aliases[$clean];
        }

        $slug = (string) preg_replace('/\s+/', '_', $clean);

        return mb_substr($slug, 0, 128);
    }

    public function normalizeReceivingAccount(?string $receivingAccount): string
    {
        $raw = $receivingAccount !== null ? trim($receivingAccount) : '';
        if ($raw === '') {
            return 'DEFAULT_ACCOUNT';
        }

        $ascii = strtr($raw, self::ARABIC_INDIC_MAP);
        $clean = strtoupper((string) preg_replace('/[\s\-_]+/', '', $ascii));

        return $clean !== '' ? mb_substr($clean, 0, 64) : 'DEFAULT_ACCOUNT';
    }

    public function normalizeExternalReference(string $reference, string $providerNamespace = ''): string
    {
        $ascii = strtr(trim($reference), self::ARABIC_INDIC_MAP);
        $upper = strtoupper($ascii);
        // Strip leading '#' and separators (spaces, dashes, underscores, slashes) without collapsing distinct tokens
        $stripped = (string) preg_replace('/^#+/', '', $upper);
        $normalized = (string) preg_replace('/[\s\-_\/]+/', '', $stripped);

        /** @var list<string> $stripZeroProviders */
        $stripZeroProviders = config('wifi_roam.wallet_funding_deduplication.strip_leading_zeros_providers', []);
        if ($providerNamespace !== ''
            && in_array($providerNamespace, $stripZeroProviders, true)
            && preg_match('/^\d+$/', $normalized) === 1) {
            $trimmedZeros = ltrim($normalized, '0');
            $normalized = $trimmedZeros !== '' ? $trimmedZeros : '0';
        }

        return mb_substr($normalized, 0, 128);
    }

    /**
     * Generate a controlled, unpredictable internal receipt identifier for CASH payments.
     */
    public function generateInternalCashReceiptId(): string
    {
        $prefix = strtoupper((string) config('wifi_roam.wallet_funding_deduplication.cash_receipt_prefix', 'CASH'));
        $datePart = Carbon::now('UTC')->format('Ymd');
        $randPart = strtoupper(bin2hex(random_bytes(5)));

        return "{$prefix}-{$datePart}-{$randPart}";
    }

    public function findByIdentityHash(string $fundingIdentityHash): ?object
    {
        return DB::table('wallet_funding_evidence_registry')
            ->where('funding_identity_hash', $fundingIdentityHash)
            ->first();
    }

    /**
     * Reserve a verified funding identity inside an active DB transaction.
     * Enforces DB-level UNIQUE(funding_identity_hash) atomically; throws DomainException on duplicate collision.
     *
     * @param  array{
     *     payment_method: string,
     *     provider_namespace: string,
     *     receiving_account_normalized: string,
     *     external_reference_raw: string,
     *     external_reference_normalized: string,
     *     funding_identity_hash: string
     * }  $identity
     * @param  array<string, mixed>  $metadata
     */
    public function reserveFundingIdentity(
        array $identity,
        string $amount,
        string $currencyCode,
        string $sourceType,
        int $customerUserId,
        int $walletId,
        int $verifiedByUserId,
        ?int $rechargeRequestId = null,
        ?string $internalReceiptId = null,
        ?string $paymentDate = null,
        array $metadata = [],
        ?Carbon $nowUtc = null,
    ): int {
        $now = $nowUtc ?? Carbon::now('UTC');

        try {
            return (int) DB::table('wallet_funding_evidence_registry')->insertGetId([
                'funding_identity_hash' => $identity['funding_identity_hash'],
                'payment_method' => $identity['payment_method'],
                'provider_namespace' => $identity['provider_namespace'],
                'receiving_account_normalized' => $identity['receiving_account_normalized'],
                'external_reference_raw' => $identity['external_reference_raw'],
                'external_reference_normalized' => $identity['external_reference_normalized'],
                'internal_receipt_id' => $internalReceiptId,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'currency_code' => $currencyCode,
                'status' => 'RESERVED',
                'source_type' => $sourceType,
                'recharge_request_id' => $rechargeRequestId,
                'customer_user_id' => $customerUserId,
                'wallet_id' => $walletId,
                'wallet_transaction_id' => null,
                'journal_entry_id' => null,
                'verified_by_user_id' => $verifiedByUserId,
                'verified_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'metadata_json' => $metadata !== [] ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException|QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw new DomainException(
                    'DUPLICATE_FUNDING_EVENT: This external payment, transfer, or receipt has already been registered and cannot credit any wallet again.',
                    0,
                    $e,
                );
            }

            throw $e;
        }
    }

    public function markConsumed(
        int $registryId,
        int $walletTransactionId,
        int $journalEntryId,
        ?Carbon $nowUtc = null,
    ): void {
        $now = $nowUtc ?? Carbon::now('UTC');

        DB::table('wallet_funding_evidence_registry')
            ->where('id', $registryId)
            ->update([
                'status' => 'CONSUMED',
                'wallet_transaction_id' => $walletTransactionId,
                'journal_entry_id' => $journalEntryId,
                'updated_at' => $now,
            ]);
    }

    /**
     * Detect and flag supplementary attachment SHA-256 reuse across distinct recharge requests,
     * even when filenames have been modified or submitted by a different customer.
     *
     * @return list<int> Created flag IDs
     */
    public function detectAndFlagAttachmentHashReuse(
        int $rechargeRequestId,
        int $customerUserId,
        string $evidenceUuid,
        string $sha256Checksum,
        ?Request $request = null,
    ): array {
        $matches = DB::table('customer_wallet_recharge_evidences AS e')
            ->join('customer_wallet_recharge_requests AS rr', 'rr.id', '=', 'e.recharge_request_id')
            ->where('e.sha256_checksum', $sha256Checksum)
            ->where('e.recharge_request_id', '!=', $rechargeRequestId)
            ->select([
                'e.recharge_request_id',
                'e.user_id',
                'e.storage_uuid',
                'rr.status',
                'rr.funding_registry_id',
            ])
            ->orderBy('e.id')
            ->limit(10)
            ->get();

        if ($matches->isEmpty()) {
            return [];
        }

        $flagIds = [];
        foreach ($matches as $match) {
            $conflictReqId = (int) $match->recharge_request_id;
            $conflictUserId = (int) $match->user_id;
            $isCrossCustomer = $conflictUserId !== $customerUserId;

            $flagType = $isCrossCustomer ? 'CROSS_CUSTOMER_EVIDENCE_REUSE' : 'DUPLICATE_ATTACHMENT_HASH';
            $severity = $isCrossCustomer || (string) $match->status === 'APPROVED' ? 'CRITICAL' : 'HIGH';

            $flagId = $this->recordDuplicateFlag(
                flagType: $flagType,
                severity: $severity,
                rechargeRequestId: $rechargeRequestId,
                customerUserId: $customerUserId,
                conflictingRechargeRequestId: $conflictReqId,
                conflictingRegistryId: $match->funding_registry_id !== null ? (int) $match->funding_registry_id : null,
                conflictingCustomerUserId: $conflictUserId,
                evidenceUuid: $evidenceUuid,
                sha256Checksum: $sha256Checksum,
                fundingIdentityHash: null,
                details: [
                    'signal' => 'attachment_sha256_match',
                    'cross_customer' => $isCrossCustomer,
                    'conflicting_request_status' => (string) $match->status,
                    'conflicting_evidence_uuid' => (string) $match->storage_uuid,
                ],
                request: $request,
            );

            $flagIds[] = $flagId;
        }

        return $flagIds;
    }

    /**
     * Record a suspicious duplicate flag for authorized administrative review.
     *
     * @param  array<string, mixed>  $details
     */
    public function recordDuplicateFlag(
        string $flagType,
        string $severity,
        ?int $rechargeRequestId,
        int $customerUserId,
        ?int $conflictingRechargeRequestId = null,
        ?int $conflictingRegistryId = null,
        ?int $conflictingCustomerUserId = null,
        ?string $evidenceUuid = null,
        ?string $sha256Checksum = null,
        ?string $fundingIdentityHash = null,
        array $details = [],
        ?Request $request = null,
    ): int {
        $nowUtc = Carbon::now('UTC');

        $flagId = (int) DB::table('wallet_funding_duplicate_flags')->insertGetId([
            'flag_type' => $flagType,
            'severity' => strtoupper($severity),
            'status' => 'OPEN',
            'recharge_request_id' => $rechargeRequestId,
            'conflicting_recharge_request_id' => $conflictingRechargeRequestId,
            'conflicting_registry_id' => $conflictingRegistryId,
            'customer_user_id' => $customerUserId,
            'conflicting_customer_user_id' => $conflictingCustomerUserId,
            'evidence_uuid' => $evidenceUuid,
            'sha256_checksum' => $sha256Checksum,
            'funding_identity_hash' => $fundingIdentityHash,
            'details_json' => $details !== [] ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        if ($rechargeRequestId !== null) {
            $openCount = $this->countOpenFlagsForRequest($rechargeRequestId);
            DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->update([
                    'duplicate_flag_count' => $openCount,
                    'has_suspicious_evidence' => $openCount > 0,
                    'updated_at' => $nowUtc,
                ]);
        }

        $this->audit->record(
            action: 'finance.wallet_funding_duplicate_flagged',
            actorUserId: $customerUserId,
            targetType: $rechargeRequestId !== null ? 'customer_wallet_recharge_request' : 'wallet_funding_duplicate_flag',
            targetId: (string) ($rechargeRequestId ?? $flagId),
            metadata: [
                'flag_id' => $flagId,
                'flag_type' => $flagType,
                'severity' => strtoupper($severity),
                'conflicting_recharge_request_id' => $conflictingRechargeRequestId,
                'conflicting_registry_id' => $conflictingRegistryId,
                'cross_customer' => $conflictingCustomerUserId !== null && $conflictingCustomerUserId !== $customerUserId,
            ],
            request: $request,
        );

        return $flagId;
    }

    public function countOpenFlagsForRequest(int $rechargeRequestId): int
    {
        return DB::table('wallet_funding_duplicate_flags')
            ->where('recharge_request_id', $rechargeRequestId)
            ->where('status', 'OPEN')
            ->count();
    }

    /**
     * Resolve an open suspicious evidence flag by an authorized administrator.
     *
     * @return array<string, mixed>
     */
    public function resolveFlag(
        int $flagId,
        string $resolutionStatus,
        string $reviewNotes,
        int $actorUserId,
        ?Request $request = null,
    ): array {
        $status = strtoupper(trim($resolutionStatus));
        if (! in_array($status, ['REVIEWED_DISMISSED', 'CONFIRMED_DUPLICATE'], true)) {
            throw new DomainException('INVALID_FLAG_RESOLUTION: Allowed statuses are REVIEWED_DISMISSED or CONFIRMED_DUPLICATE.');
        }

        $notes = trim($reviewNotes);
        if ($notes === '') {
            throw new DomainException('Review notes are required to resolve a duplicate funding flag.');
        }

        return DB::transaction(function () use ($flagId, $status, $notes, $actorUserId, $request): array {
            $flag = DB::table('wallet_funding_duplicate_flags')
                ->where('id', $flagId)
                ->lockForUpdate()
                ->first();

            if (! $flag) {
                throw new DomainException('FLAG_NOT_FOUND: Duplicate funding flag not found.');
            }

            if ((string) $flag->status !== 'OPEN') {
                throw new DomainException("FLAG_ALREADY_RESOLVED: Flag #{$flagId} is already in status {$flag->status}.");
            }

            $nowUtc = Carbon::now('UTC');
            DB::table('wallet_funding_duplicate_flags')
                ->where('id', $flagId)
                ->update([
                    'status' => $status,
                    'reviewed_by_user_id' => $actorUserId,
                    'reviewed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'review_notes' => $notes,
                    'updated_at' => $nowUtc,
                ]);

            if ($flag->recharge_request_id !== null) {
                $reqId = (int) $flag->recharge_request_id;
                $remainingOpen = $this->countOpenFlagsForRequest($reqId);
                DB::table('customer_wallet_recharge_requests')
                    ->where('id', $reqId)
                    ->update([
                        'duplicate_flag_count' => $remainingOpen,
                        'has_suspicious_evidence' => $remainingOpen > 0,
                        'updated_at' => $nowUtc,
                    ]);
            }

            $this->audit->record(
                action: 'finance.wallet_funding_duplicate_flag_resolved',
                actorUserId: $actorUserId,
                targetType: 'wallet_funding_duplicate_flag',
                targetId: (string) $flagId,
                metadata: [
                    'resolution_status' => $status,
                    'recharge_request_id' => $flag->recharge_request_id !== null ? (int) $flag->recharge_request_id : null,
                ],
                request: $request,
            );

            return (array) DB::table('wallet_funding_duplicate_flags')->where('id', $flagId)->firstOrFail();
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFlagsForRequest(int $rechargeRequestId): array
    {
        return DB::table('wallet_funding_duplicate_flags')
            ->where('recharge_request_id', $rechargeRequestId)
            ->orderByDesc('id')
            ->get()
            ->map(static fn (object $r): array => (array) $r)
            ->all();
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
