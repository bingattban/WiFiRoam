<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Exports\Jobs\GenerateScopedReportJob;
use App\Modules\Operations\Services\AuthoritativeReportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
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

        // Pre-verify authorization & filter validity immediately before queueing
        $this->reports->generate($user, $reportType, array_merge($filters, ['page' => 1, 'per_page' => 1]));

        $scopedKey = "u{$user->id}:{$reportType}:{$normalizedFormat}:".trim($idempotencyKey);
        $existing = DB::table('export_jobs')->where('idempotency_key', $scopedKey)->first();
        if ($existing !== null) {
            return [
                'job_id' => (int) $existing->id,
                'job_uuid' => (string) $existing->job_uuid,
                'status' => (string) $existing->status,
                'queue_name' => (string) $existing->queue_name,
                'attempt_count' => (int) $existing->attempt_count,
                'deduplicated' => true,
            ];
        }

        $nowUtc = Carbon::now('UTC');
        $jobUuid = Str::uuid()->toString();
        $allowedPartnerIds = $user->hasGlobalTenantAccess() ? null : $user->authorizedPartnerIds();
        $agentId = DB::table('agents')->where('user_id', $user->id)->value('id');
        $primaryPartnerId = ($allowedPartnerIds !== null && $allowedPartnerIds !== [])
            ? $allowedPartnerIds[0]
            : (isset($filters['partner_id']) && $filters['partner_id'] !== '' ? (int) $filters['partner_id'] : null);

        $jobId = (int) DB::table('export_jobs')->insertGetId([
            'job_uuid' => $jobUuid,
            'idempotency_key' => $scopedKey,
            'requested_by_user_id' => $user->id,
            'partner_id' => $primaryPartnerId,
            'allowed_partner_ids_json' => $allowedPartnerIds === null ? null : json_encode($allowedPartnerIds, JSON_THROW_ON_ERROR),
            'allowed_agent_id' => $user->hasGlobalTenantAccess() ? null : ($agentId !== null ? (int) $agentId : null),
            'export_type' => $normalizedFormat === 'XLSX' ? 'REPORT_XLSX' : 'REPORT_PDF',
            'report_type' => strtolower(trim($reportType)),
            'format' => $normalizedFormat,
            'queue_name' => self::QUEUE_NAME,
            'filters_json' => json_encode($filters, JSON_THROW_ON_ERROR),
            'status' => 'QUEUED',
            'attempt_count' => 0,
            'row_count' => 0,
            'retention_until_utc' => $nowUtc->copy()->addDays(max(1, min(90, $retentionDays)))->format('Y-m-d H:i:s.u'),
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        GenerateScopedReportJob::dispatch($jobId)->onQueue(self::QUEUE_NAME);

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
     * Execute a queued report job idempotently (safe across worker crashes and retries).
     *
     * @return array{job_id: int, status: string, attempt_count: int, content_sha256: string|null, skipped_already_completed: bool}
     */
    public function executeQueuedJob(int $jobId): array
    {
        $job = DB::table('export_jobs')->where('id', $jobId)->first();
        if ($job === null) {
            throw new InvalidArgumentException("Export job #{$jobId} not found.");
        }

        // Idempotency guard: if worker already completed this job before a crash/redelivery, never regenerate!
        if ((string) $job->status === 'COMPLETED' && $job->content_sha256 !== null) {
            return [
                'job_id' => $jobId,
                'status' => 'COMPLETED',
                'attempt_count' => (int) $job->attempt_count,
                'content_sha256' => (string) $job->content_sha256,
                'skipped_already_completed' => true,
            ];
        }

        $nowUtc = Carbon::now('UTC');
        $nextAttempt = (int) $job->attempt_count + 1;

        DB::table('export_jobs')->where('id', $jobId)->update([
            'status' => 'RUNNING',
            'attempt_count' => $nextAttempt,
            'started_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
            'last_error' => null,
            'updated_at' => $nowUtc,
        ]);

        try {
            /** @var User|null $requester */
            $requester = User::query()->find((int) $job->requested_by_user_id);
            if ($requester === null || ! $requester->isActiveAccount() || $requester->portalLayer() === null) {
                throw new AuthorizationException('Requesting user is no longer active or authorized for portal access.');
            }

            if (! $requester->hasGlobalTenantAccess() && $job->allowed_partner_ids_json !== null) {
                $queuedPartnerIds = array_map('intval', (array) json_decode((string) $job->allowed_partner_ids_json, true));
                $currentPartnerIds = $requester->authorizedPartnerIds();
                if ($queuedPartnerIds !== [] && array_diff($queuedPartnerIds, $currentPartnerIds) !== []) {
                    throw new AuthorizationException('Requesting user tenant scope changed before background job execution.');
                }
            }

            /** @var array<string, mixed> $filters */
            $filters = $job->filters_json !== null ? (array) json_decode((string) $job->filters_json, true) : [];
            $reportType = (string) ($job->report_type ?? 'statements');
            $format = strtoupper((string) ($job->format ?? 'XLSX'));

            $perPage = 100;
            $maxPages = 100;
            $page = 1;
            $rows = [];
            $report = null;
            while ($page <= $maxPages) {
                $pageResult = $this->reports->generate($requester, $reportType, array_merge($filters, [
                    'page' => $page,
                    'per_page' => $perPage,
                ]));
                if ($report === null) {
                    $report = $pageResult;
                }
                $pageRows = is_array($pageResult['rows'] ?? null) ? $pageResult['rows'] : [];
                foreach ($pageRows as $r) {
                    $rows[] = $r;
                }
                if (count($pageRows) < $perPage) {
                    break;
                }
                $page++;
            }
            /** @var array<string, string|int|float> $totals */
            $totals = is_array($report['totals'] ?? null) ? $report['totals'] : [];

            $headers = $rows !== [] ? array_keys((array) $rows[0]) : ['summary'];
            $tableRows = array_map(static function (object $r): array {
                return array_values(array_map(
                    static fn (mixed $v): string|int|float|null => is_scalar($v) ? $v : ($v === null ? null : (string) json_encode($v)),
                    (array) $r,
                ));
            }, $rows);

            if ($format === 'XLSX') {
                $binary = $this->xlsxWriter->buildXlsx("Report {$reportType}", $headers, $tableRows, $totals, rtl: true);
                $ext = 'xlsx';
                $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            } else {
                $html = $this->pdfRenderer->renderReportHtml(
                    titleAr: "تقرير مجدول — {$reportType}",
                    titleEn: "Scheduled Report — {$reportType}",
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
            $storagePath = "exports/{$job->job_uuid}.{$ext}";
            $fileName = "wifi-roam-scheduled-{$reportType}-{$nowUtc->format('Ymd-His')}.{$ext}";
            Storage::disk('local')->put($storagePath, $binary);

            $rawToken = bin2hex(random_bytes(24));
            $tokenHash = hash('sha256', $rawToken);
            $completedUtc = Carbon::now('UTC');

            DB::table('export_jobs')->where('id', $jobId)->update([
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

            return [
                'job_id' => $jobId,
                'status' => 'COMPLETED',
                'attempt_count' => $nextAttempt,
                'content_sha256' => $sha256,
                'skipped_already_completed' => false,
            ];
        } catch (Throwable $e) {
            DB::table('export_jobs')->where('id', $jobId)->update([
                'status' => 'FAILED',
                'last_error' => mb_substr($e->getMessage(), 0, 500),
                'updated_at' => Carbon::now('UTC'),
            ]);

            throw $e;
        }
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

        if (! $user->hasGlobalTenantAccess()) {
            $userPartnerIds = $user->authorizedPartnerIds();
            $userAgentId = DB::table('agents')->where('user_id', $user->id)->value('id');
            $jobPartnerIds = $job->allowed_partner_ids_json !== null
                ? json_decode((string) $job->allowed_partner_ids_json, true)
                : null;

            if (is_array($jobPartnerIds) && $jobPartnerIds !== []) {
                if (array_intersect($userPartnerIds, array_map('intval', $jobPartnerIds)) === []) {
                    throw new AuthorizationException('Cannot inspect another partner export job.');
                }
            } elseif ($job->allowed_agent_id !== null) {
                if ($userAgentId === null || (int) $userAgentId !== (int) $job->allowed_agent_id) {
                    throw new AuthorizationException('Cannot inspect another agent export job.');
                }
            } elseif ((int) $job->requested_by_user_id !== (int) $user->id) {
                throw new AuthorizationException('Not authorized to inspect this export job.');
            }
        }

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
     * Purge expired export files past retention_until_utc safely.
     */
    public function purgeExpiredArtifacts(?Carbon $nowUtc = null): int
    {
        $cutoff = ($nowUtc?->copy()->utc() ?? Carbon::now('UTC'))->format('Y-m-d H:i:s.u');
        $expired = DB::table('export_jobs')
            ->where('status', 'COMPLETED')
            ->whereNotNull('retention_until_utc')
            ->where('retention_until_utc', '<=', $cutoff)
            ->get(['id', 'storage_path']);

        $purged = 0;
        foreach ($expired as $job) {
            if ($job->storage_path !== null && Storage::disk('local')->exists((string) $job->storage_path)) {
                Storage::disk('local')->delete((string) $job->storage_path);
            }
            DB::table('export_jobs')->where('id', $job->id)->update([
                'status' => 'EXPIRED',
                'storage_path' => null,
                'updated_at' => Carbon::now('UTC'),
            ]);
            $purged++;
        }

        return $purged;
    }
}
