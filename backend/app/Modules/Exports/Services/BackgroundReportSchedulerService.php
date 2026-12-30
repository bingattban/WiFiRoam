<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Exports\Jobs\GenerateScopedReportJob;
use App\Modules\Operations\Services\AuthoritativeReportService;
use App\Modules\Operations\Services\ScopedQueryFilterService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\FileAttributes;
use RuntimeException;
use Throwable;

/**
 * Phase 22.9: Safe scheduled & background report generation using existing Laravel queue/scheduler.
 * Guarantees idempotent execution across worker crashes/retries, preserves server-side tenant scope,
 * isolates execution on the dedicated 'reports' queue, enforces authorization at retrieval,
 * and cleans up expired artifacts per retention policy.
 */
final class BackgroundReportSchedulerService
{
    public const DEFAULT_RETENTION_DAYS = 7;

    public const QUEUE_NAME = 'reports';

    public function __construct(
        private readonly AuthoritativeReportService $reports,
        private readonly OoxmlSpreadsheetWriter $xlsxWriter,
        private readonly ArabicRtlPdfRenderer $pdfRenderer,
        private readonly AuditLogger $audit,
        private readonly ExportScopeGuard $scopeGuard,
        private readonly ReportExportTabularMapper $tabularMapper,
    ) {}

    /**
     * Validate permissions & filters up front, persist an idempotent QUEUED job row,
     * and dispatch GenerateScopedReportJob onto the dedicated 'reports' queue.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     */
    public function enqueue(
        User $user,
        string $reportType,
        string $format,
        array $filters,
        string $idempotencyKey,
        int $retentionDays = self::DEFAULT_RETENTION_DAYS,
    ): array {
        $normalizedFormat = strtoupper(trim($format));
        if (! in_array($normalizedFormat, ['PDF', 'XLSX'], true)) {
            throw new InvalidArgumentException("Unsupported format: {$format}. Use PDF or XLSX.");
        }
        if (trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('idempotency_key is required for safe background report scheduling.');
        }

        if (! $user->isActiveAccount() || $user->portalLayer() === null) {
            throw new AuthorizationException('Account access is disabled in this release.');
        }

        if (! in_array(strtolower(trim($reportType)), AuthoritativeReportService::REPORT_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported report type: {$reportType}");
        }

        $reportType = strtolower(trim($reportType));
        $retentionDays = max(1, min(90, $retentionDays));
        // Pagination does not change the complete export payload.
        unset($filters['page'], $filters['per_page']);
        ksort($filters);
        $scope = $this->scopeGuard->snapshot($user, $reportType);
        $scopedKey = "u{$user->id}:{$reportType}:{$normalizedFormat}:".trim($idempotencyKey);
        $existing = DB::table('export_jobs')->where('idempotency_key', $scopedKey)->first();
        if ($existing !== null) {
            return $this->replay($user, $reportType, $existing, $filters, $retentionDays);
        }

        // Pre-verify authorization & filter validity immediately before queueing.
        $preview = $this->reports->generate($user, $reportType, array_merge($filters, ['page' => 1, 'per_page' => 1]), $scope);
        $this->scopeGuard->assertUnchanged($user, $reportType, $scope);

        if ((int) $preview['pagination']['total'] > ScopedQueryFilterService::MAX_EXPORT_ROWS) {
            throw new InvalidArgumentException('EXPORT_ROW_LIMIT_EXCEEDED: Narrow the report filters to at most '.ScopedQueryFilterService::MAX_EXPORT_ROWS.' rows.');
        }

        $nowUtc = Carbon::now('UTC');
        $jobUuid = Str::uuid()->toString();
        $allowedPartnerIds = $scope['partner_ids'];
        $agentId = $scope['agent_id'];
        $primaryPartnerId = ($allowedPartnerIds !== null && $allowedPartnerIds !== [])
            ? $allowedPartnerIds[0]
            : (isset($filters['partner_id']) && $filters['partner_id'] !== '' ? (int) $filters['partner_id'] : null);

        // Production's dedicated reports worker consumes the database queue.
        // Require that queue to share the same connection so both inserts
        // commit or roll back together; an external queue needs an outbox.
        $queueDatabase = config('queue.connections.database.connection') ?: DB::getDefaultConnection();
        if (config('queue.connections.database.driver') !== 'database' || $queueDatabase !== DB::getDefaultConnection()) {
            throw new RuntimeException('REPORT_QUEUE_REQUIRES_SHARED_DATABASE');
        }

        $attributes = [
            'job_uuid' => $jobUuid,
            'idempotency_key' => $scopedKey,
            'requested_by_user_id' => $user->id,
            'partner_id' => $primaryPartnerId,
            'allowed_partner_ids_json' => $allowedPartnerIds === null ? null : json_encode($allowedPartnerIds, JSON_THROW_ON_ERROR),
            'allowed_agent_id' => $agentId,
            'export_type' => $normalizedFormat === 'XLSX' ? 'REPORT_XLSX' : 'REPORT_PDF',
            'report_type' => strtolower(trim($reportType)),
            'format' => $normalizedFormat,
            'queue_name' => self::QUEUE_NAME,
            'filters_json' => json_encode($filters, JSON_THROW_ON_ERROR),
            'status' => 'QUEUED',
            'attempt_count' => 0,
            'row_count' => 0,
            'retention_until_utc' => $nowUtc->copy()->addDays($retentionDays)->format('Y-m-d H:i:s.u'),
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ];

        try {
            $jobId = DB::transaction(function () use ($attributes): int {
                $id = (int) DB::table('export_jobs')->insertGetId($attributes);
                Bus::dispatch((new GenerateScopedReportJob($id))->onConnection('database')->beforeCommit());

                return $id;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A competing request may insert the same scoped key after our read.
            // Only the winner dispatches; check the winner's payload before replay.
            $existing = DB::table('export_jobs')->where('idempotency_key', $scopedKey)->lockForUpdate()->first();
            if ($existing === null) {
                throw $e;
            }

            return $this->replay($user, $reportType, $existing, $filters, $retentionDays);
        }

        return [
            'job_id' => $jobId,
            'job_uuid' => $jobUuid,
            'status' => 'QUEUED',
            'queue_name' => self::QUEUE_NAME,
            'attempt_count' => 0,
            'deduplicated' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function replay(User $user, string $reportType, object $existing, array $filters, int $retentionDays): array
    {
        $this->scopeGuard->assertUnchanged($user, $reportType, $this->scopeGuard->storedScope($existing));
        $savedFilters = json_decode((string) $existing->filters_json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($savedFilters)) {
            throw new InvalidArgumentException('Invalid original export filters.');
        }
        unset($savedFilters['page'], $savedFilters['per_page']);
        ksort($savedFilters);
        $expectedRetention = Carbon::parse((string) $existing->created_at, 'UTC')->addDays($retentionDays)->format('Y-m-d H:i:s');
        $savedRetention = Carbon::parse((string) $existing->retention_until_utc, 'UTC')->format('Y-m-d H:i:s');
        if ($savedFilters !== $filters || $savedRetention !== $expectedRetention) {
            throw new InvalidArgumentException('EXPORT_IDEMPOTENCY_CONFLICT: Use a new key for different filters or retention.');
        }

        return [
            'job_id' => (int) $existing->id,
            'job_uuid' => (string) $existing->job_uuid,
            'status' => (string) $existing->status,
            'queue_name' => (string) $existing->queue_name,
            'attempt_count' => (int) $existing->attempt_count,
            'deduplicated' => true,
        ];
    }

    /**
     * Execute a queued report job idempotently (safe across worker crashes and retries).
     *
     * @return array{job_id: int, status: string, attempt_count: int, content_sha256: string|null, skipped_already_completed: bool}
     */
    public function executeQueuedJob(int $jobId): array
    {
        // A short database claim fences concurrent deliveries; rendering remains
        // outside the transaction. A redelivery may replace a crashed RUNNING
        // attempt, but only the current attempt may publish or mark failure.
        $claim = DB::transaction(function () use ($jobId): array {
            $job = DB::table('export_jobs')->where('id', $jobId)->lockForUpdate()->first();
            if ($job === null) {
                throw new InvalidArgumentException("Export job #{$jobId} not found.");
            }

            if (in_array((string) $job->status, ['COMPLETED', 'EXPIRED'], true)) {
                return [$job, null];
            }
            if (! in_array((string) $job->status, ['QUEUED', 'RUNNING', 'FAILED'], true)) {
                throw new InvalidArgumentException('Export job status is not executable.');
            }

            $nowUtc = Carbon::now('UTC');
            if ($job->retention_until_utc !== null && Carbon::parse((string) $job->retention_until_utc, 'UTC')->lte($nowUtc)) {
                DB::table('export_jobs')->where('id', $jobId)->update([
                    'status' => 'EXPIRED',
                    'updated_at' => $nowUtc,
                ]);
                $job->status = 'EXPIRED';

                return [$job, null];
            }

            $attempt = (int) $job->attempt_count + 1;
            DB::table('export_jobs')->where('id', $jobId)->update([
                'status' => 'RUNNING',
                'attempt_count' => $attempt,
                'started_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
                'last_error' => null,
                'updated_at' => $nowUtc,
            ]);

            return [$job, $attempt];
        });

        [$job, $nextAttempt] = $claim;
        if ($nextAttempt === null) {
            return $this->executionResult($job, (string) $job->status === 'COMPLETED');
        }

        $nowUtc = Carbon::now('UTC');
        $storagePath = null;

        try {
            /** @var User|null $requester */
            $requester = User::query()->find((int) $job->requested_by_user_id);
            if ($requester === null || ! $requester->isActiveAccount() || $requester->portalLayer() === null) {
                throw new AuthorizationException('Requesting user is no longer active or authorized for portal access.');
            }

            /** @var array<string, mixed> $filters */
            $filters = $job->filters_json !== null ? (array) json_decode((string) $job->filters_json, true) : [];
            $reportType = (string) ($job->report_type ?? 'statements');
            $format = strtoupper((string) ($job->format ?? 'XLSX'));
            $scope = $this->scopeGuard->storedScope($job);
            $this->scopeGuard->assertUnchanged($requester, $reportType, $scope);

            $report = $this->reports->generateCompleteExport($requester, $reportType, $filters, $scope);
            $this->scopeGuard->assertUnchanged($requester, $reportType, $scope);
            [$titleAr, $titleEn, $headers, $tableRows, $totals] = $this->tabularMapper->map($report);

            if ($format === 'XLSX') {
                $binary = $this->xlsxWriter->buildXlsx($titleAr, $headers, $tableRows, $totals, rtl: true);
                $ext = 'xlsx';
                $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            } else {
                $html = $this->pdfRenderer->renderReportHtml(
                    titleAr: $titleAr,
                    titleEn: $titleEn,
                    headers: $headers,
                    rows: $tableRows,
                    summaryTotals: $totals,
                    meta: ['Job UUID' => (string) $job->job_uuid, 'Attempt' => (string) $nextAttempt],
                );
                $binary = $this->pdfRenderer->htmlToPdf($html, "Scheduled {$reportType}");
                $ext = 'pdf';
                $mimeType = 'application/pdf';
            }

            $sha256 = hash('sha256', $binary);
            $storagePath = "exports/{$job->job_uuid}-attempt-{$nextAttempt}.{$ext}";
            $fileName = "wifi-roam-scheduled-{$reportType}-{$nowUtc->format('Ymd-His')}.{$ext}";
            $this->scopeGuard->assertUnchanged($requester, $reportType, $scope);
            if (! Storage::disk('local')->put($storagePath, $binary)) {
                throw new RuntimeException('EXPORT_STORAGE_WRITE_FAILED');
            }
            $storedDigest = Storage::disk('local')->checksum($storagePath, ['checksum_algo' => 'sha256']);
            if (! is_string($storedDigest) || ! hash_equals($sha256, $storedDigest)) {
                throw new RuntimeException('EXPORT_INTEGRITY_MISMATCH');
            }

            $rawToken = bin2hex(random_bytes(24));
            $tokenHash = hash('sha256', $rawToken);
            $published = DB::transaction(function () use ($job, $jobId, $nextAttempt, $requester, $reportType, $format, $scope, $tableRows, $sha256, $storagePath, $mimeType, $fileName, $tokenHash): bool {
                $this->scopeGuard->assertUnchanged($requester, $reportType, $scope);
                $current = DB::table('export_jobs')->where('id', $jobId)
                    ->where('status', 'RUNNING')->where('attempt_count', $nextAttempt);
                $locked = (clone $current)->lockForUpdate()->first();
                if ($locked === null) {
                    return false;
                }
                $completedUtc = Carbon::now('UTC');
                if ($locked->retention_until_utc !== null && Carbon::parse((string) $locked->retention_until_utc, 'UTC')->lte($completedUtc)) {
                    $current->update(['status' => 'EXPIRED', 'updated_at' => $completedUtc]);

                    return false;
                }

                $updated = $current->update([
                    'status' => 'COMPLETED',
                    'row_count' => count($tableRows),
                    'content_sha256' => $sha256,
                    'storage_path' => $storagePath,
                    'mime_type' => $mimeType,
                    'file_name' => $fileName,
                    'download_token_hash' => $tokenHash,
                    'completed_at_utc' => $completedUtc->format('Y-m-d H:i:s.u'),
                    'expires_at_utc' => $completedUtc->copy()->addHours(24)->format('Y-m-d H:i:s.u'),
                    'updated_at' => $completedUtc,
                ]);
                if ($updated !== 1) {
                    return false;
                }

                $this->audit->record(
                    action: 'export.background_completed',
                    actorUserId: (int) $requester->id,
                    partnerId: $job->partner_id !== null ? (int) $job->partner_id : null,
                    targetType: 'export_job',
                    targetId: (string) $jobId,
                    metadata: [
                        'report_type' => $reportType,
                        'format' => $format,
                        'attempt_count' => $nextAttempt,
                        'row_count' => count($tableRows),
                        'content_sha256' => $sha256,
                    ],
                );

                return true;
            });

            if (! $published) {
                Storage::disk('local')->delete($storagePath);

                return $this->currentExecutionResult($jobId);
            }

            return [
                'job_id' => $jobId,
                'status' => 'COMPLETED',
                'attempt_count' => $nextAttempt,
                'content_sha256' => $sha256,
                'skipped_already_completed' => false,
            ];
        } catch (Throwable $e) {
            $updated = DB::table('export_jobs')->where('id', $jobId)
                ->where('status', 'RUNNING')->where('attempt_count', $nextAttempt)
                ->update([
                    'status' => 'FAILED',
                    'last_error' => mb_substr($e->getMessage(), 0, 500),
                    'updated_at' => Carbon::now('UTC'),
                ]);

            // Do not delete a committed artifact even when the outcome of a
            // database commit was uncertain to the worker.
            $current = DB::table('export_jobs')->where('id', $jobId)->first();
            if ($storagePath !== null && $current !== null && $current->storage_path !== $storagePath) {
                Storage::disk('local')->delete($storagePath);
            }

            if ($updated === 0 && $current !== null) {
                return $this->executionResult($current, (string) $current->status === 'COMPLETED');
            }

            throw $e;
        }
    }

    /** @return array{job_id: int, status: string, attempt_count: int, content_sha256: string|null, skipped_already_completed: bool} */
    private function currentExecutionResult(int $jobId): array
    {
        $job = DB::table('export_jobs')->where('id', $jobId)->first();
        if ($job === null) {
            throw new RuntimeException('Export job not found after execution.');
        }

        return $this->executionResult($job, (string) $job->status === 'COMPLETED');
    }

    /** @return array{job_id: int, status: string, attempt_count: int, content_sha256: string|null, skipped_already_completed: bool} */
    private function executionResult(object $job, bool $alreadyCompleted): array
    {
        return [
            'job_id' => (int) $job->id,
            'status' => (string) $job->status,
            'attempt_count' => (int) $job->attempt_count,
            'content_sha256' => $job->content_sha256 !== null ? (string) $job->content_sha256 : null,
            'skipped_already_completed' => $alreadyCompleted,
        ];
    }

    /**
     * Check execution state of a background export job, strictly enforcing tenant/owner authorization at retrieval.
     *
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function getJobStatus(User $user, string $jobUuid): array
    {
        $job = DB::table('export_jobs')->where('job_uuid', $jobUuid)->first();
        if ($job === null) {
            throw new InvalidArgumentException('Export job not found.');
        }

        $this->scopeGuard->assertCanRead($user, $job);

        return [
            'job_id' => (int) $job->id,
            'job_uuid' => (string) $job->job_uuid,
            'report_type' => $job->report_type,
            'format' => $job->format,
            'queue_name' => $job->queue_name,
            'status' => (string) $job->status,
            'attempt_count' => (int) $job->attempt_count,
            'row_count' => (int) $job->row_count,
            'content_sha256' => $job->content_sha256,
            'completed_at_utc' => $job->completed_at_utc,
            'expires_at_utc' => $job->expires_at_utc,
            'retention_until_utc' => $job->retention_until_utc,
        ];
    }

    /**
     * Rotate the inaccessible background worker token for the original requester.
     * This is an explicit authenticated action; status reads never mint tokens.
     * The original expiry and retention cannot be extended by a retry.
     *
     * @return array<string, mixed>
     */
    public function issueDownloadTicket(User $user, string $jobUuid): array
    {
        return DB::transaction(function () use ($user, $jobUuid): array {
            $job = DB::table('export_jobs')->where('job_uuid', $jobUuid)->lockForUpdate()->first();
            if ($job === null) {
                throw new InvalidArgumentException('Export job not found.');
            }
            $this->scopeGuard->assertCanRead($user, $job);
            if ((int) $job->requested_by_user_id !== (int) $user->id) {
                throw new AuthorizationException('Only the original requester may issue a background export ticket.');
            }
            if ((string) $job->queue_name !== self::QUEUE_NAME || (string) $job->status !== 'COMPLETED'
                || ! is_string($job->content_sha256) || ! is_string($job->storage_path)
                || ! is_string($job->file_name) || ! is_string($job->mime_type)) {
                throw new InvalidArgumentException('Background export artifact is not ready.');
            }
            $now = Carbon::now('UTC');
            if ($job->expires_at_utc === null || $job->retention_until_utc === null
                || $now->greaterThanOrEqualTo(Carbon::parse((string) $job->expires_at_utc, 'UTC'))
                || $now->greaterThanOrEqualTo(Carbon::parse((string) $job->retention_until_utc, 'UTC'))) {
                throw new RuntimeException('EXPORT_LINK_EXPIRED');
            }
            if (! Storage::disk('local')->exists($job->storage_path)) {
                throw new InvalidArgumentException('Background export artifact is not available.');
            }
            $token = bin2hex(random_bytes(24));
            DB::table('export_jobs')->where('id', $job->id)->update([
                'download_token_hash' => hash('sha256', $token),
                'updated_at' => $now,
            ]);
            $this->audit->record(
                action: 'export.background_download_ticket_issued',
                actorUserId: (int) $user->id,
                partnerId: $job->partner_id !== null ? (int) $job->partner_id : null,
                targetType: 'export_job',
                targetId: (string) $job->id,
                metadata: ['content_sha256' => $job->content_sha256],
            );

            return [
                'job_uuid' => (string) $job->job_uuid,
                'download_token' => $token,
                'content_sha256' => $job->content_sha256,
                'file_name' => $job->file_name,
                'mime_type' => $job->mime_type,
                'expires_at_utc' => Carbon::parse((string) $job->expires_at_utc, 'UTC')->min(Carbon::parse((string) $job->retention_until_utc, 'UTC'))->toIso8601String(),
            ];
        });
    }

    /**
     * Purge expired export files past retention_until_utc safely.
     */
    public function purgeExpiredArtifacts(?Carbon $nowUtc = null): int
    {
        $asOf = $nowUtc?->copy()->utc() ?? Carbon::now('UTC');
        $cutoff = $asOf->format('Y-m-d H:i:s.u');
        $statuses = ['COMPLETED', 'QUEUED', 'RUNNING', 'FAILED'];
        $expired = DB::table('export_jobs')
            ->whereIn('status', $statuses)
            ->whereNotNull('retention_until_utc')
            ->where('retention_until_utc', '<=', $cutoff)
            ->select('id')->lazyById(200);

        $purged = 0;
        foreach ($expired as $candidate) {
            $removed = DB::transaction(function () use ($candidate, $statuses, $cutoff): bool {
                // Fence an expired RUNNING attempt before orphan cleanup.
                $job = DB::table('export_jobs')->where('id', $candidate->id)
                    ->whereIn('status', $statuses)
                    ->where('retention_until_utc', '<=', $cutoff)
                    ->lockForUpdate()->first();
                if ($job === null) {
                    return false;
                }

                if ($job->storage_path !== null && Storage::disk('local')->exists((string) $job->storage_path)
                    && ! Storage::disk('local')->delete((string) $job->storage_path)) {
                    throw new RuntimeException('EXPORT_STORAGE_DELETE_FAILED');
                }

                DB::table('export_jobs')->where('id', $job->id)->update([
                    'status' => 'EXPIRED',
                    'storage_path' => null,
                    'updated_at' => Carbon::now('UTC'),
                ]);

                return true;
            });

            if ($removed) {
                $purged++;
            }
        }

        $orphanCount = $this->purgeOrphanAttempts($asOf);
        if ($orphanCount > 0) {
            Log::info('Unpublished export attempt artifacts removed.', ['count' => $orphanCount]);
        }

        return $purged;
    }

    /**
     * Scan only generated attempt paths, lazily. The grace window protects
     * recent writes; the durable attempt and canonical path protect live jobs
     * and completed artifacts. Batch database lookups to avoid per-file SQL.
     */
    private function purgeOrphanAttempts(Carbon $asOf): int
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');
        if (! $disk->directoryExists('exports')) {
            return 0;
        }

        $graceCutoff = $asOf->copy()->subHour()->timestamp;
        $batch = [];
        $purged = 0;
        foreach ($disk->getDriver()->listContents('exports', false) as $entry) {
            if (! $entry instanceof FileAttributes || $entry->lastModified() === null || $entry->lastModified() > $graceCutoff) {
                continue;
            }
            $path = $entry->path();
            if (preg_match('/^exports\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})-attempt-([1-9][0-9]{0,4})\.(?:xlsx|pdf)$/D', $path, $matches) !== 1) {
                continue;
            }

            $batch[] = ['path' => $path, 'job_uuid' => $matches[1], 'attempt' => (int) $matches[2]];
            if (count($batch) === 200) {
                $purged += $this->purgeOrphanBatch($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $purged += $this->purgeOrphanBatch($batch);
        }

        return $purged;
    }

    /**
     * @param  list<array{path: string, job_uuid: string, attempt: int}>  $batch
     */
    private function purgeOrphanBatch(array $batch): int
    {
        $jobs = DB::table('export_jobs')->useWritePdo()
            ->whereIn('job_uuid', array_unique(array_column($batch, 'job_uuid')))
            ->get(['job_uuid', 'status', 'attempt_count', 'storage_path'])
            ->keyBy('job_uuid');
        $purged = 0;
        foreach ($batch as $artifact) {
            $job = $jobs->get($artifact['job_uuid']);
            if ($job !== null) {
                // Never remove the referenced artifact or a future attempt.
                if ($job->storage_path === $artifact['path'] || $artifact['attempt'] > (int) $job->attempt_count) {
                    continue;
                }

                // Expiry is fenced by the retention pass, not inferred here.
                if ($artifact['attempt'] === (int) $job->attempt_count
                    && in_array((string) $job->status, ['QUEUED', 'RUNNING'], true)) {
                    continue;
                }
            }

            if (Storage::disk('local')->delete($artifact['path'])) {
                $purged++;
            }
        }

        return $purged;
    }
}
