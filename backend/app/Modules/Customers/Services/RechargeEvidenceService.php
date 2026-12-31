<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;

/**
 * Secure Payment Evidence Storage, Validation, Integrity & Authorized Retrieval Service.
 *
 * Security Invariants:
 * - Evidence files are stored strictly in private storage outside public web roots (`recharge_evidence` disk).
 * - Internal storage identifiers and paths are cryptographically unpredictable (UUIDv4 + 160-bit random hex).
 * - Server-side validation inspects binary magic bytes, finfo MIME type, image/PDF structure, extension allowlist,
 *   executable signature blocking, file size cap, and per-request attachment count cap.
 * - Approved financial evidence is permanently locked (`is_locked = true`) and immutable.
 * - Uploading evidence NEVER increases a customer's wallet balance.
 *
 * @phpstan-type PreparedEvidence array{bytes: string, mime: string, canonical_ext: string, sanitized_name: string, size: int, sha256: string, scan_status: string, scan_engine: ?string, scanned_at_utc: ?string}
 */
final class RechargeEvidenceService
{
    /** @var array<string, list<string>> */
    private const MIME_TO_EXTENSIONS = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'application/pdf' => ['pdf'],
    ];

    /** @var array<string, string> */
    private const MIME_TO_CANONICAL_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    /** @var list<string> */
    private const FORBIDDEN_EXTENSION_TOKENS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8',
        'exe', 'dll', 'bat', 'cmd', 'com', 'msi', 'scr', 'vbs', 'ps1',
        'sh', 'bash', 'zsh', 'ksh', 'csh', 'py', 'pl', 'rb', 'cgi',
        'js', 'mjs', 'cjs', 'html', 'htm', 'xhtml', 'svg', 'xml', 'jsp', 'asp', 'aspx', 'jar',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FundingEvidenceRegistryService $fundingRegistry,
    ) {}

    /**
     * Validate and store one or more payment evidence attachments for a PENDING recharge request.
     * Guarantees atomicity between private storage writes and database metadata: on any storage
     * or DB failure, rolls back the DB transaction and cleans up any written files.
     *
     * @param  list<UploadedFile>  $uploadedFiles
     * @return list<array<string, mixed>>
     */
    public function storeAttachments(
        int $rechargeRequestId,
        int $customerUserId,
        array $uploadedFiles,
        ?Request $request = null,
    ): array {
        // Reject cross-customer/immutable targets before expensive file scans.
        $target = DB::table('customer_wallet_recharge_requests')->where('id', $rechargeRequestId)
            ->where('user_id', $customerUserId)->first();
        if (! $target) {
            throw new DomainException('RECHARGE_REQUEST_NOT_FOUND: Wallet recharge request not found.');
        }
        if ((string) $target->status !== 'PENDING') {
            throw new DomainException('EVIDENCE_IMMUTABLE: Cannot attach evidence to a non-pending request.');
        }

        $batch = $this->prepareAttachmentBatch($uploadedFiles);
        try {
            return ($batch['persist'])($rechargeRequestId, $customerUserId, $request);
        } catch (\Throwable $e) {
            ($batch['cleanup'])();
            throw $e;
        }
    }

    /**
     * Inspect and scan before database transactions. The returned single-use
     * persistence callback closes over private verified bytes, not request data.
     * A caller with an outer transaction invokes cleanup after rollback.
     *
     * @param  list<UploadedFile>  $uploadedFiles
     * @return array{persist: \Closure(int, int, ?Request): list<array<string, mixed>>, cleanup: \Closure(): void}
     */
    public function prepareAttachmentBatch(array $uploadedFiles): array
    {
        $preparedFiles = $this->prepareAttachments($uploadedFiles);
        $paths = [];
        $used = false;
        $disk = $this->evidenceDisk();

        return [
            'persist' => function (int $requestId, int $userId, ?Request $request) use ($preparedFiles, $disk, &$paths, &$used): array {
                if ($used) {
                    throw new DomainException('EVIDENCE_PREPARATION_ALREADY_USED: Prepare a new evidence batch.');
                }
                $used = true;

                return $this->storePreparedAttachments($requestId, $userId, $preparedFiles, $disk, $paths, $request);
            },
            'cleanup' => function () use ($disk, &$paths): void {
                $this->cleanupUncommittedEvidence($disk, $paths);
            },
        ];
    }

    /**
     * @param  list<UploadedFile>  $uploadedFiles
     * @return list<PreparedEvidence>
     */
    private function prepareAttachments(array $uploadedFiles): array
    {
        if ($uploadedFiles === []) {
            return [];
        }

        $maxCount = $this->maxAttachmentsPerRequest();
        if (count($uploadedFiles) > $maxCount) {
            throw new DomainException("EVIDENCE_LIMIT_EXCEEDED: A maximum of {$maxCount} evidence attachment(s) is allowed per recharge request.");
        }

        $preparedFiles = [];
        foreach ($uploadedFiles as $file) {
            $preparedFiles[] = $this->validateAndInspectFile($file);
        }

        return $preparedFiles;
    }

    /**
     * Internal persistence boundary for values returned by prepareAttachments, never request input.
     *
     * @param  list<PreparedEvidence>  $preparedFiles
     * @param  list<string>  $writtenPaths
     * @return list<array<string, mixed>>
     */
    private function storePreparedAttachments(
        int $rechargeRequestId,
        int $customerUserId,
        array $preparedFiles,
        string $diskName,
        array &$writtenPaths,
        ?Request $request = null,
    ): array {
        if ($preparedFiles === []) {
            throw new DomainException('EVIDENCE_REQUIRED: At least one payment evidence file is required.');
        }

        $maxCount = $this->maxAttachmentsPerRequest();
        if (count($preparedFiles) > $maxCount) {
            throw new DomainException("EVIDENCE_LIMIT_EXCEEDED: A maximum of {$maxCount} evidence attachment(s) is allowed per recharge request.");
        }
        // Recheck content identity before persistence; scanning and storage must refer to identical bytes.
        foreach ($preparedFiles as $item) {
            if (! hash_equals($item['sha256'], hash('sha256', $item['bytes']))
                || strlen($item['bytes']) !== $item['size']
                || (app()->isProduction() && $item['scan_status'] !== 'CLEAN')) {
                throw new DomainException('EVIDENCE_INTEGRITY_MISMATCH: Invalid prepared evidence.');
            }
        }

        try {
            return DB::transaction(function () use (
                $rechargeRequestId,
                $customerUserId,
                $preparedFiles,
                $maxCount,
                $diskName,
                &$writtenPaths,
                $request
            ): array {
                $req = DB::table('customer_wallet_recharge_requests')
                    ->where('id', $rechargeRequestId)
                    ->lockForUpdate()
                    ->first();

                if (! $req || (int) $req->user_id !== $customerUserId) {
                    throw new DomainException('RECHARGE_REQUEST_NOT_FOUND: Wallet recharge request not found.');
                }

                if ((string) $req->status !== 'PENDING') {
                    throw new DomainException(
                        "EVIDENCE_IMMUTABLE: Cannot attach evidence to recharge request #{$rechargeRequestId} in status {$req->status}."
                    );
                }

                $existingActiveCount = DB::table('customer_wallet_recharge_evidences')
                    ->where('recharge_request_id', $rechargeRequestId)
                    ->whereNull('deleted_at_utc')
                    ->count();

                if (($existingActiveCount + count($preparedFiles)) > $maxCount) {
                    throw new DomainException(
                        "EVIDENCE_LIMIT_EXCEEDED: Recharge request #{$rechargeRequestId} cannot exceed {$maxCount} evidence attachment(s)."
                    );
                }

                $nowUtc = Carbon::now('UTC');
                $nowMicros = $nowUtc->format('Y-m-d H:i:s.u');
                $disk = Storage::disk($diskName);
                $createdIds = [];

                foreach ($preparedFiles as $item) {
                    $storageUuid = (string) Str::uuid();
                    $storagePath = sprintf(
                        '%s/%s/%s.%s',
                        $nowUtc->format('Y'),
                        $nowUtc->format('m'),
                        bin2hex(random_bytes(20)),
                        $item['canonical_ext']
                    );

                    // Register the attempted path before writing: an adapter can fail after creating partial bytes.
                    $writtenPaths[] = $storagePath;
                    $stored = $disk->put($storagePath, $item['bytes'], ['visibility' => 'private']);
                    if ($stored !== true) {
                        throw new RuntimeException('EVIDENCE_STORAGE_FAILURE: Failed to write payment evidence to private storage.');
                    }

                    $evidenceId = DB::table('customer_wallet_recharge_evidences')->insertGetId([
                        'recharge_request_id' => $rechargeRequestId,
                        'user_id' => $customerUserId,
                        'storage_uuid' => $storageUuid,
                        'storage_disk' => $diskName,
                        'storage_path' => $storagePath,
                        'original_filename_sanitized' => $item['sanitized_name'],
                        'detected_mime_type' => $item['mime'],
                        'file_extension' => $item['canonical_ext'],
                        'file_size_bytes' => $item['size'],
                        'sha256_checksum' => $item['sha256'],
                        'malware_scan_status' => $item['scan_status'],
                        'malware_scan_engine' => $item['scan_engine'],
                        'malware_scanned_at_utc' => $item['scanned_at_utc'],
                        'is_locked' => false,
                        'locked_at_utc' => null,
                        'uploaded_by_user_id' => $customerUserId,
                        'deleted_at_utc' => null,
                        'deleted_by_user_id' => null,
                        'created_at' => $nowUtc,
                        'updated_at' => $nowUtc,
                    ]);

                    $createdIds[] = $evidenceId;

                    $this->fundingRegistry->detectAndFlagAttachmentHashReuse(
                        rechargeRequestId: $rechargeRequestId,
                        customerUserId: $customerUserId,
                        evidenceUuid: $storageUuid,
                        sha256Checksum: $item['sha256'],
                        request: $request,
                    );

                    $this->audit->record(
                        action: 'customer.recharge_evidence_uploaded',
                        actorUserId: $customerUserId,
                        actorRole: 'customer_account',
                        targetType: 'customer_wallet_recharge_request',
                        targetId: (string) $rechargeRequestId,
                        metadata: [
                            'evidence_uuid' => $storageUuid,
                            'detected_mime_type' => $item['mime'],
                            'file_size_bytes' => $item['size'],
                            'sha256_checksum' => $item['sha256'],
                            'malware_scan_status' => $item['scan_status'],
                        ],
                        request: $request,
                    );
                }

                $newActiveCount = $existingActiveCount + count($createdIds);
                DB::table('customer_wallet_recharge_requests')
                    ->where('id', $rechargeRequestId)
                    ->update([
                        'evidence_count' => $newActiveCount,
                        'updated_at' => $nowUtc,
                    ]);

                $rows = DB::table('customer_wallet_recharge_evidences')
                    ->whereIn('id', $createdIds)
                    ->orderBy('id')
                    ->get();

                return $rows->map(fn (object $r): array => $this->formatEvidenceRow($r))->all();
            });
        } catch (\Throwable $e) {
            $this->cleanupUncommittedEvidence($diskName, $writtenPaths);
            throw $e;
        }
    }

    /**
     * Never remove a file if its metadata committed or the database outcome
     * cannot be established. Ambiguous failures retain evidence for recovery.
     *
     * @param  list<string>  $paths
     */
    private function cleanupUncommittedEvidence(string $diskName, array $paths): void
    {
        if ($paths === []) {
            return;
        }
        try {
            $committed = DB::table('customer_wallet_recharge_evidences')
                ->where('storage_disk', $diskName)->whereIn('storage_path', $paths)->pluck('storage_path')->all();
            $disk = Storage::disk($diskName);
            foreach (array_diff($paths, $committed) as $path) {
                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            }
        } catch (\Throwable) {
            // Leave private bytes for the recovery inventory if verification is unavailable.
            Log::warning('Recharge evidence rollback cleanup could not verify storage/database state.');
        }
    }

    /**
     * Soft-delete an evidence attachment ONLY while the recharge request is PENDING and unlocked.
     */
    public function deleteEvidence(
        int $rechargeRequestId,
        string $evidenceUuid,
        int $customerUserId,
        ?Request $request = null,
    ): void {
        DB::transaction(function () use ($rechargeRequestId, $evidenceUuid, $customerUserId, $request): void {
            $req = DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->lockForUpdate()
                ->first();

            if (! $req || (int) $req->user_id !== $customerUserId) {
                throw new DomainException('RECHARGE_REQUEST_NOT_FOUND: Wallet recharge request not found.');
            }

            if ((string) $req->status !== 'PENDING') {
                throw new DomainException(
                    "EVIDENCE_IMMUTABLE: Cannot remove evidence from recharge request #{$rechargeRequestId} in status {$req->status}."
                );
            }

            $evidence = DB::table('customer_wallet_recharge_evidences')
                ->where('recharge_request_id', $rechargeRequestId)
                ->where('storage_uuid', trim($evidenceUuid))
                ->whereNull('deleted_at_utc')
                ->lockForUpdate()
                ->first();

            if (! $evidence) {
                throw new DomainException('EVIDENCE_NOT_FOUND: Payment evidence attachment not found.');
            }

            if ((bool) $evidence->is_locked) {
                throw new DomainException('EVIDENCE_IMMUTABLE: Approved financial evidence is permanently locked.');
            }

            $nowUtc = Carbon::now('UTC');
            DB::table('customer_wallet_recharge_evidences')
                ->where('id', (int) $evidence->id)
                ->update([
                    'deleted_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                    'deleted_by_user_id' => $customerUserId,
                    'updated_at' => $nowUtc,
                ]);

            $remaining = DB::table('customer_wallet_recharge_evidences')
                ->where('recharge_request_id', $rechargeRequestId)
                ->whereNull('deleted_at_utc')
                ->count();

            DB::table('customer_wallet_recharge_requests')
                ->where('id', $rechargeRequestId)
                ->update([
                    'evidence_count' => $remaining,
                    'updated_at' => $nowUtc,
                ]);

            $this->audit->record(
                action: 'customer.recharge_evidence_removed',
                actorUserId: $customerUserId,
                actorRole: 'customer_account',
                targetType: 'customer_wallet_recharge_request',
                targetId: (string) $rechargeRequestId,
                metadata: [
                    'evidence_uuid' => (string) $evidence->storage_uuid,
                    'sha256_checksum' => (string) $evidence->sha256_checksum,
                ],
                request: $request,
            );
        });
    }

    /**
     * Permanently lock all active evidence rows belonging to an approved recharge request.
     * Must be called inside the approval transaction.
     */
    public function lockEvidenceForRequest(int $rechargeRequestId, Carbon $nowUtc): int
    {
        return DB::table('customer_wallet_recharge_evidences')
            ->where('recharge_request_id', $rechargeRequestId)
            ->whereNull('deleted_at_utc')
            ->update([
                'is_locked' => true,
                'locked_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                'updated_at' => $nowUtc,
            ]);
    }

    public function countActiveEvidenceForRequest(int $rechargeRequestId): int
    {
        return DB::table('customer_wallet_recharge_evidences')
            ->where('recharge_request_id', $rechargeRequestId)
            ->whereNull('deleted_at_utc')
            ->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listEvidencesForRequest(int $rechargeRequestId): array
    {
        return $this->evidenceListingQuery()
            ->where('e.recharge_request_id', $rechargeRequestId)
            ->whereNull('e.deleted_at_utc')
            ->orderBy('e.id')
            ->get()
            ->map(fn (object $r): array => $this->formatEvidenceRow($r))
            ->all();
    }

    /**
     * Batch-load active evidence metadata for multiple recharge request IDs (prevents N+1 queries).
     *
     * @param  list<int>  $requestIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function listEvidencesForRequests(array $requestIds): array
    {
        if ($requestIds === []) {
            return [];
        }

        $grouped = [];
        $rows = $this->evidenceListingQuery()
            ->whereIn('e.recharge_request_id', $requestIds)
            ->whereNull('e.deleted_at_utc')
            ->orderBy('e.id')
            ->get();

        foreach ($rows as $row) {
            $reqId = (int) $row->recharge_request_id;
            $grouped[$reqId][] = $this->formatEvidenceRow($row);
        }

        return $grouped;
    }

    private function evidenceListingQuery(): Builder
    {
        return DB::table('customer_wallet_recharge_evidences as e')
            ->leftJoin('customer_wallet_recharge_evidence_rescans as rs', function ($join): void {
                $join->on('rs.evidence_id', '=', 'e.id')->on('rs.sha256_checksum', '=', 'e.sha256_checksum');
            })
            ->select('e.*', 'rs.scanned_at_utc as rescan_clean_at_utc', 'rs.scanner_engine as rescan_engine');
    }

    /**
     * Check scan proof without changing the original immutable evidence row.
     */
    public function hasPassedMalwareScan(object $evidence): bool
    {
        if ((string) $evidence->malware_scan_status === 'CLEAN') {
            return true;
        }

        if (! in_array((string) $evidence->malware_scan_status, ['SKIPPED_UNAVAILABLE', 'SCAN_ERROR'], true)) {
            return false;
        }

        return DB::table('customer_wallet_recharge_evidence_rescans')
            ->where('evidence_id', (int) $evidence->id)
            ->where('sha256_checksum', (string) $evidence->sha256_checksum)
            ->exists();
    }

    /**
     * Operations-only recovery: scan the exact legacy bytes and append a clean receipt.
     * No balance, approval, attachment metadata or previous audit row is modified.
     */
    public function rescanLegacyEvidence(string $evidenceUuid, string $changeReference): bool
    {
        if (! Str::isUuid($evidenceUuid) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{2,99}$/D', $changeReference) !== 1) {
            throw new DomainException('EVIDENCE_RESCAN_INVALID: Provide a valid evidence UUID and operations change reference.');
        }

        $evidence = DB::table('customer_wallet_recharge_evidences')
            ->where('storage_uuid', $evidenceUuid)->whereNull('deleted_at_utc')->first();
        if (! $evidence) {
            throw new DomainException('EVIDENCE_NOT_FOUND: Evidence not found.');
        }
        if ($this->hasPassedMalwareScan($evidence)) {
            return false;
        }
        if (! in_array((string) $evidence->malware_scan_status, ['SKIPPED_UNAVAILABLE', 'SCAN_ERROR'], true)) {
            throw new DomainException('EVIDENCE_RESCAN_INVALID: Evidence is not eligible for legacy rescan.');
        }

        $tmp = null;
        try {
            $disk = Storage::disk((string) $evidence->storage_disk);
            // Size is checked before loading any content, including legacy oversized files.
            $maxBytes = max(65_536, min(5_242_880, (int) config('wifi_roam.wallet_recharge_evidence.max_file_size_bytes', 5_242_880)));
            $path = (string) $evidence->storage_path;
            if (! $disk->exists($path) || $disk->size($path) > $maxBytes) {
                throw new DomainException('EVIDENCE_RESCAN_INVALID: Stored evidence is missing or exceeds the current limit.');
            }
            $bytes = $disk->get($path);
            if (! is_string($bytes) || strlen($bytes) !== (int) $evidence->file_size_bytes
                || ! hash_equals((string) $evidence->sha256_checksum, hash('sha256', $bytes))) {
                throw new DomainException('EVIDENCE_INTEGRITY_MISMATCH: Stored evidence failed integrity verification.');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'wr-rescan-');
            if ($tmp === false || ! chmod($tmp, 0600) || file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes)) {
                throw new DomainException('EVIDENCE_RESCAN_INVALID: Unable to prepare private temporary evidence.');
            }
            $upload = new UploadedFile($tmp, (string) $evidence->original_filename_sanitized, (string) $evidence->detected_mime_type, UPLOAD_ERR_OK, true);
            $prepared = $this->validateAndInspectFile($upload);
            if ($prepared['scan_status'] !== 'CLEAN' || $prepared['scan_engine'] === null || $prepared['scanned_at_utc'] === null
                || ! hash_equals((string) $evidence->sha256_checksum, $prepared['sha256'])) {
                throw new DomainException('EVIDENCE_SCAN_REQUIRED: Scanner did not produce clean evidence proof.');
            }

            return DB::transaction(function () use ($evidence, $prepared, $changeReference): bool {
                // Same lock order as approval/delete: request first, then its active attachment.
                DB::table('customer_wallet_recharge_requests')->where('id', $evidence->recharge_request_id)->lockForUpdate()->firstOrFail();
                $current = DB::table('customer_wallet_recharge_evidences')->where('id', $evidence->id)
                    ->whereNull('deleted_at_utc')->lockForUpdate()->first();
                if (! $current || ! hash_equals((string) $current->sha256_checksum, $prepared['sha256'])) {
                    throw new DomainException('EVIDENCE_INTEGRITY_MISMATCH: Evidence changed while being scanned.');
                }
                if ($this->hasPassedMalwareScan($current)) {
                    return false;
                }

                DB::table('customer_wallet_recharge_evidence_rescans')->insert([
                    'evidence_id' => $current->id,
                    'sha256_checksum' => $prepared['sha256'],
                    'scanner_engine' => $prepared['scan_engine'],
                    'scanned_at_utc' => $prepared['scanned_at_utc'],
                    'change_reference' => $changeReference,
                ]);
                $this->audit->record(
                    action: 'operations.recharge_evidence_rescanned',
                    actorRole: 'system_operator',
                    targetType: 'customer_wallet_recharge_evidence',
                    targetId: (string) $current->id,
                    metadata: ['sha256_checksum' => $prepared['sha256'], 'change_reference' => $changeReference, 'status' => 'CLEAN'],
                );

                return true;
            });
        } catch (DomainException $e) {
            $this->audit->record(
                action: 'operations.recharge_evidence_rescan_rejected',
                actorRole: 'system_operator',
                targetType: 'customer_wallet_recharge_evidence',
                targetId: (string) $evidence->id,
                reasonCode: 'SCAN_OR_INTEGRITY_FAILED',
                metadata: ['change_reference' => $changeReference],
            );
            throw $e;
        } finally {
            if (is_string($tmp) && is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    /**
     * Authorize and retrieve evidence bytes for controlled download with SHA-256 integrity verification.
     *
     * @return array{bytes: string, mime: string, filename: string, sha256: string, size: int, uuid: string}
     */
    public function resolveAuthorizedDownload(
        int $rechargeRequestId,
        string $evidenceUuid,
        User $actor,
        bool $isAdminRoute,
        ?Request $request = null,
    ): array {
        if ($isAdminRoute) {
            if (! $actor->canReadCustomerFinance()) {
                throw new DomainException('FORBIDDEN: Authorized customer/finance administrator role required.');
            }
        } else {
            if (! $actor->isActiveAccount() || ! $actor->isCustomerAccount()) {
                throw new DomainException('FORBIDDEN: Active customer account required.');
            }
        }

        $evidence = DB::table('customer_wallet_recharge_evidences')
            ->where('recharge_request_id', $rechargeRequestId)
            ->where('storage_uuid', trim($evidenceUuid))
            ->whereNull('deleted_at_utc')
            ->first();

        if (! $evidence) {
            throw new DomainException('EVIDENCE_NOT_FOUND: Payment evidence attachment not found.');
        }

        if (! $isAdminRoute && (int) $evidence->user_id !== (int) $actor->id) {
            throw new DomainException('FORBIDDEN: You do not have permission to access this payment evidence.');
        }

        if (app()->isProduction() && ! $this->hasPassedMalwareScan($evidence)) {
            throw new DomainException('EVIDENCE_SCAN_REQUIRED: Evidence has not passed malware scanning.');
        }

        $disk = Storage::disk((string) $evidence->storage_disk);
        $path = (string) $evidence->storage_path;
        if (! $disk->exists($path)) {
            throw new RuntimeException('EVIDENCE_FILE_MISSING: Stored payment evidence file could not be located in private storage.');
        }

        $bytes = $disk->get($path);
        if (! is_string($bytes) || $bytes === '') {
            throw new RuntimeException('EVIDENCE_FILE_UNREADABLE: Stored payment evidence file could not be read.');
        }

        $actualSha256 = hash('sha256', $bytes);
        if (! hash_equals((string) $evidence->sha256_checksum, $actualSha256)) {
            throw new RuntimeException('EVIDENCE_INTEGRITY_MISMATCH: Stored payment evidence failed SHA-256 integrity verification.');
        }

        $this->audit->record(
            action: $isAdminRoute ? 'admin.recharge_evidence_downloaded' : 'customer.recharge_evidence_downloaded',
            actorUserId: (int) $actor->id,
            actorRole: $isAdminRoute ? null : 'customer_account',
            targetType: 'customer_wallet_recharge_request',
            targetId: (string) $rechargeRequestId,
            metadata: [
                'evidence_uuid' => (string) $evidence->storage_uuid,
                'sha256_checksum' => $actualSha256,
                'is_locked' => (bool) $evidence->is_locked,
            ],
            request: $request,
        );

        return [
            'bytes' => $bytes,
            'mime' => (string) $evidence->detected_mime_type,
            'filename' => (string) $evidence->original_filename_sanitized,
            'sha256' => $actualSha256,
            'size' => strlen($bytes),
            'uuid' => (string) $evidence->storage_uuid,
        ];
    }

    /**
     * Collect backup & recovery inventory metadata for private wallet recharge evidence storage.
     *
     * @return array<string, mixed>
     */
    public function collectBackupInventoryMetadata(): array
    {
        $diskName = $this->evidenceDisk();
        $privateDir = (string) config(
            'wifi_roam.backup_policy.private_evidence_dir',
            storage_path('app/private/wallet_recharge_evidence')
        );

        $activeCount = DB::table('customer_wallet_recharge_evidences')
            ->whereNull('deleted_at_utc')
            ->count();
        $lockedCount = DB::table('customer_wallet_recharge_evidences')
            ->whereNull('deleted_at_utc')
            ->where('is_locked', true)
            ->count();
        $totalBytes = (int) DB::table('customer_wallet_recharge_evidences')
            ->whereNull('deleted_at_utc')
            ->sum('file_size_bytes');

        return [
            'included_in_backup_policy' => (bool) config('wifi_roam.backup_policy.include_wallet_recharge_evidence', true),
            'storage_disk' => $diskName,
            'private_storage_dir' => $privateDir,
            'active_evidence_files' => $activeCount,
            'locked_approved_files' => $lockedCount,
            'total_size_bytes' => $totalBytes,
        ];
    }

    /**
     * @return array{
     *     bytes: string,
     *     mime: string,
     *     canonical_ext: string,
     *     sanitized_name: string,
     *     size: int,
     *     sha256: string,
     *     scan_status: string,
     *     scan_engine: ?string,
     *     scanned_at_utc: ?string
     * }
     */
    private function validateAndInspectFile(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw new DomainException('EVIDENCE_UPLOAD_INVALID: Uploaded payment evidence file is corrupted or incomplete.');
        }

        $maxBytes = max(65_536, min(5_242_880, (int) config('wifi_roam.wallet_recharge_evidence.max_file_size_bytes', 5_242_880)));
        $reportedSize = (int) $file->getSize();
        if ($reportedSize <= 0) {
            throw new DomainException('EVIDENCE_EMPTY_FILE: Payment evidence file cannot be empty.');
        }
        if ($reportedSize > $maxBytes) {
            throw new DomainException(
                "EVIDENCE_FILE_TOO_LARGE: Payment evidence exceeds the maximum allowed size of {$maxBytes} bytes."
            );
        }

        $originalName = (string) $file->getClientOriginalName();
        $sanitizedName = $this->sanitizeFilename($originalName);
        $ext = strtolower((string) pathinfo($sanitizedName, PATHINFO_EXTENSION));

        // Reject double/executable extensions anywhere in the filename (e.g., receipt.php.jpg)
        $tokens = array_filter(explode('.', strtolower($sanitizedName)), static fn (string $t): bool => $t !== '');
        if (count($tokens) >= 2) {
            foreach (array_slice($tokens, 1) as $token) {
                if (in_array($token, self::FORBIDDEN_EXTENSION_TOKENS, true)) {
                    throw new DomainException('EVIDENCE_FORBIDDEN_FILE_TYPE: Executable or script file types are prohibited.');
                }
            }
        }

        /** @var list<string> $allowedExts */
        $allowedExts = config('wifi_roam.wallet_recharge_evidence.allowed_extensions', ['jpg', 'jpeg', 'png', 'webp', 'pdf']);
        if ($ext === '' || ! in_array($ext, $allowedExts, true)) {
            throw new DomainException(
                'EVIDENCE_INVALID_EXTENSION: Unsupported payment evidence extension. Allowed: '.implode(', ', $allowedExts).'.'
            );
        }

        $realPath = $file->getRealPath();
        if ($realPath === false || ! is_readable($realPath)) {
            throw new DomainException('EVIDENCE_UPLOAD_INVALID: Uploaded payment evidence cannot be read.');
        }

        $bytes = file_get_contents($realPath);
        if (! is_string($bytes) || $bytes === '') {
            throw new DomainException('EVIDENCE_EMPTY_FILE: Payment evidence file cannot be empty.');
        }

        $actualSize = strlen($bytes);
        if ($actualSize > $maxBytes) {
            throw new DomainException(
                "EVIDENCE_FILE_TOO_LARGE: Payment evidence exceeds the maximum allowed size of {$maxBytes} bytes."
            );
        }

        // Reject executable headers and embedded script payloads
        $this->rejectExecutableSignatures($bytes);

        // Detect authoritative MIME type from actual binary content (never trust client Content-Type header)
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string) $finfo->buffer($bytes)));

        /** @var list<string> $allowedMimes */
        $allowedMimes = config('wifi_roam.wallet_recharge_evidence.allowed_mime_types', array_keys(self::MIME_TO_EXTENSIONS));
        if (! in_array($detectedMime, $allowedMimes, true) || ! isset(self::MIME_TO_EXTENSIONS[$detectedMime])) {
            throw new DomainException(
                "EVIDENCE_INVALID_MIME_TYPE: Detected file content type ({$detectedMime}) is not permitted."
            );
        }

        if (! in_array($ext, self::MIME_TO_EXTENSIONS[$detectedMime], true)) {
            throw new DomainException(
                "EVIDENCE_EXTENSION_MISMATCH: File extension (.{$ext}) does not match actual content type ({$detectedMime})."
            );
        }

        // Deep binary structure validation per MIME type
        $this->validateBinaryStructure($detectedMime, $bytes);

        // Optional malware scan if a verified scanning service/binary is configured
        $scan = $this->runMalwareScan($realPath);
        $postScanHash = hash_file('sha256', $realPath);
        if (! is_string($postScanHash) || ! hash_equals(hash('sha256', $bytes), $postScanHash)) {
            throw new DomainException('EVIDENCE_INTEGRITY_MISMATCH: File content changed during inspection.');
        }

        return [
            'bytes' => $bytes,
            'mime' => $detectedMime,
            'canonical_ext' => self::MIME_TO_CANONICAL_EXT[$detectedMime],
            'sanitized_name' => $sanitizedName,
            'size' => $actualSize,
            'sha256' => hash('sha256', $bytes),
            'scan_status' => $scan['status'],
            'scan_engine' => $scan['engine'],
            'scanned_at_utc' => $scan['scanned_at_utc'],
        ];
    }

    private function rejectExecutableSignatures(string $bytes): void
    {
        $head = substr($bytes, 0, 16);
        if (str_starts_with($head, "\x7FELF")
            || str_starts_with($head, "MZ\x90")
            || str_starts_with($head, '#!/')) {
            throw new DomainException('EVIDENCE_EXECUTABLE_REJECTED: Executable binary files are prohibited.');
        }

        $lowerSample = strtolower($bytes);
        foreach (['<?php', '<?=', '<script', '<svg'] as $needle) {
            if (str_contains($lowerSample, $needle)) {
                throw new DomainException('EVIDENCE_EXECUTABLE_REJECTED: Embedded script or executable markup is prohibited.');
            }
        }
    }

    private function validateBinaryStructure(string $mime, string $bytes): void
    {
        if ($mime === 'application/pdf') {
            if (! str_starts_with($bytes, '%PDF-')) {
                throw new DomainException('EVIDENCE_MALFORMED_FILE: Invalid PDF file header.');
            }
            if (preg_match('/\/(JavaScript|JS|Launch|OpenAction|AA|EmbeddedFile|RichMedia|XFA)\b/i', $bytes) === 1) {
                throw new DomainException('EVIDENCE_EXECUTABLE_REJECTED: Active script actions inside PDF files are prohibited.');
            }

            return;
        }

        if ($mime === 'image/jpeg' && ! str_starts_with($bytes, "\xFF\xD8\xFF")) {
            throw new DomainException('EVIDENCE_MALFORMED_FILE: Invalid JPEG header.');
        }
        if ($mime === 'image/png' && ! str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            throw new DomainException('EVIDENCE_MALFORMED_FILE: Invalid PNG header.');
        }
        if ($mime === 'image/webp' && (substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP')) {
            throw new DomainException('EVIDENCE_MALFORMED_FILE: Invalid WebP header.');
        }

        $imageInfo = @getimagesizefromstring($bytes);
        if (! is_array($imageInfo) || $imageInfo[0] < 1 || $imageInfo[1] < 1) {
            throw new DomainException('EVIDENCE_MALFORMED_FILE: Image evidence file is malformed or unreadable.');
        }

        $expectedType = match ($mime) {
            'image/jpeg' => IMAGETYPE_JPEG,
            'image/png' => IMAGETYPE_PNG,
            'image/webp' => IMAGETYPE_WEBP,
            default => 0,
        };

        if ($imageInfo[2] !== $expectedType) {
            throw new DomainException('EVIDENCE_MALFORMED_FILE: Image structure does not match detected MIME type.');
        }
    }

    /**
     * @return array{status: string, engine: ?string, scanned_at_utc: ?string}
     */
    private function runMalwareScan(string $realPath): array
    {
        $enabled = (bool) config('wifi_roam.wallet_recharge_evidence.malware_scanner_enabled', false);
        if (! $enabled) {
            if (app()->isProduction()) {
                throw new DomainException('EVIDENCE_SCANNER_UNAVAILABLE: Malware scanning is required in production.');
            }

            return [
                'status' => 'SKIPPED_UNAVAILABLE',
                'engine' => null,
                'scanned_at_utc' => null,
            ];
        }

        $binary = trim((string) config('wifi_roam.wallet_recharge_evidence.malware_scanner_binary', 'clamscan'));
        $failClosed = app()->isProduction() || (bool) config('wifi_roam.wallet_recharge_evidence.malware_scanner_fail_closed', true);

        if ($binary === '' || (! is_executable($binary) && ! $this->binaryExistsInPath($binary))) {
            if ($failClosed) {
                throw new DomainException('EVIDENCE_SCANNER_UNAVAILABLE: Configured malware scanner is unavailable.');
            }

            return [
                'status' => 'SKIPPED_UNAVAILABLE',
                'engine' => null,
                'scanned_at_utc' => null,
            ];
        }

        if (app()->isProduction() && ! in_array((string) config('cache.default'), ['database', 'redis', 'memcached'], true)) {
            throw new DomainException('EVIDENCE_SCANNER_UNAVAILABLE: A shared cache lock is required for bounded production scanning.');
        }
        $lock = Cache::lock('wifi-roam:payment-evidence-scanning', 60);
        if (! $lock->get()) {
            throw new DomainException('EVIDENCE_SCANNER_BUSY: Scanner is busy. Retry later.');
        }

        try {
            $this->assertFreshScannerDatabase($binary);
            $process = new Process([
                $binary, '--no-summary', '--alert-exceeds-max=yes', '--alert-encrypted=yes',
                '--alert-broken=yes', '--max-filesize=5M', '--max-scansize=20M',
                '--max-scantime=10000', $realPath,
            ]);
            $process->disableOutput();
            $process->setTimeout(15);
            try {
                $process->run();
            } catch (ProcessRuntimeException) {
                if ($failClosed) {
                    throw new DomainException('EVIDENCE_SCAN_FAILED: Malware scanner could not complete the scan.');
                }
            }
            $exitCode = $process->getExitCode();
        } finally {
            $lock->release();
        }

        $scannedAt = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
        if ($exitCode === 0) {
            return [
                'status' => 'CLEAN',
                'engine' => basename($binary),
                'scanned_at_utc' => $scannedAt,
            ];
        }

        if ($exitCode === 1) {
            throw new DomainException('EVIDENCE_MALWARE_DETECTED: Payment evidence failed malware scanning and was rejected.');
        }

        if ($failClosed) {
            throw new DomainException('EVIDENCE_SCAN_FAILED: Malware scanner returned an unexpected error.');
        }

        return [
            'status' => 'SCAN_ERROR',
            'engine' => basename($binary),
            'scanned_at_utc' => $scannedAt,
        ];
    }

    private function assertFreshScannerDatabase(string $binary): void
    {
        // Use the same scanner and signature directory as the actual scan. No DB
        // version/date or unknown output format means the scan cannot be trusted.
        $process = new Process([$binary, '--version'], null, ['LC_ALL' => 'C', 'TZ' => 'UTC']);
        $process->setTimeout(5);
        try {
            $process->run();
        } catch (ProcessRuntimeException) {
            throw new DomainException('EVIDENCE_SCANNER_UNAVAILABLE: Signature version could not be verified.');
        }
        $output = trim($process->getOutput());
        if (! $process->isSuccessful() || preg_match('/^ClamAV [^\/\r\n]+\/[1-9][0-9]*\/([^\r\n]+)$/D', $output, $matches) !== 1) {
            throw new DomainException('EVIDENCE_SCANNER_UNAVAILABLE: No verifiable malware signature version.');
        }
        $stamp = preg_replace('/ +/', ' ', $matches[1]);
        $date = is_string($stamp) ? \DateTimeImmutable::createFromFormat('!D M j H:i:s Y', $stamp, new \DateTimeZone('UTC')) : false;
        if ($date === false || $date->format('D M j H:i:s Y') !== $stamp
            || $date->getTimestamp() > now('UTC')->getTimestamp() + 300
            || $date->getTimestamp() < now('UTC')->getTimestamp() - 7 * 86400) {
            throw new DomainException('EVIDENCE_SCANNER_STALE: Malware signatures are expired or have an invalid date.');
        }
    }

    private function binaryExistsInPath(string $binary): bool
    {
        $pathEnv = (string) getenv('PATH');
        foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
            if ($dir !== '' && is_executable(rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$binary)) {
                return true;
            }
        }

        return false;
    }

    private function sanitizeFilename(string $originalName): string
    {
        $base = basename(str_replace('\\', '/', $originalName));
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', $base) ?? 'receipt';
        $clean = ltrim($clean, '.');
        if ($clean === '') {
            $clean = 'receipt';
        }

        return mb_substr($clean, 0, 160);
    }

    private function evidenceDisk(): string
    {
        return (string) config('wifi_roam.wallet_recharge_evidence.disk', 'recharge_evidence');
    }

    private function maxAttachmentsPerRequest(): int
    {
        return max(1, min(10, (int) config('wifi_roam.wallet_recharge_evidence.max_attachments_per_request', 5)));
    }

    /**
     * Format public-safe evidence metadata (NEVER exposes internal private `storage_path`).
     *
     * @return array<string, mixed>
     */
    private function formatEvidenceRow(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'uuid' => (string) $row->storage_uuid,
            'recharge_request_id' => (int) $row->recharge_request_id,
            'original_filename' => (string) $row->original_filename_sanitized,
            'mime_type' => (string) $row->detected_mime_type,
            'extension' => (string) $row->file_extension,
            'file_size_bytes' => (int) $row->file_size_bytes,
            'sha256_checksum' => (string) $row->sha256_checksum,
            'malware_scan_status' => isset($row->rescan_clean_at_utc) && in_array((string) $row->malware_scan_status, ['SKIPPED_UNAVAILABLE', 'SCAN_ERROR'], true) ? 'CLEAN' : (string) $row->malware_scan_status,
            'original_malware_scan_status' => (string) $row->malware_scan_status,
            'rescan_clean_at_utc' => isset($row->rescan_clean_at_utc) ? (string) $row->rescan_clean_at_utc : null,
            'malware_scan_engine' => isset($row->rescan_engine) ? (string) $row->rescan_engine : ($row->malware_scan_engine !== null ? (string) $row->malware_scan_engine : null),
            'is_locked' => (bool) $row->is_locked,
            'locked_at_utc' => $row->locked_at_utc !== null ? (string) $row->locked_at_utc : null,
            'created_at' => (string) $row->created_at,
        ];
    }
}
