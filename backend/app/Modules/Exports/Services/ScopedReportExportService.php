<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Services\AuthoritativeReportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Phase 22.5 + 22.7: Scoped PDF & Excel (.xlsx) report exports.
 * Reuses AuthoritativeReportService so exports inherit the exact same server-side tenant
 * and role boundaries as the application views, persisting tenant scope inside export_jobs
 * and enforcing expiring signed download tokens + tenant verification on download.
 */
final class ScopedReportExportService
{
    public const DEFAULT_LINK_TTL_MINUTES = 15;

    public function __construct(
        private readonly AuthoritativeReportService $reports,
        private readonly OoxmlSpreadsheetWriter $xlsxWriter,
        private readonly ArabicRtlPdfRenderer $pdfRenderer,
        private readonly AuditLogger $audit,
        private readonly ExportScopeGuard $scopeGuard,
        private readonly ReportExportTabularMapper $tabularMapper,
    ) {}

    /**
     * Create a scoped PDF or XLSX export job from authoritative report data.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     job_id: int,
     *     job_uuid: string,
     *     report_type: string,
     *     format: string,
     *     currency_code: string|null,
     *     row_count: int,
     *     content_sha256: string,
     *     file_name: string,
     *     mime_type: string,
     *     expires_at_utc: string,
     *     download_token: string,
     *     download_path: string,
     *     totals: array<string, mixed>
     * }
     *
     * @throws AuthorizationException
     */
    public function createReportExport(
        User $user,
        string $reportType,
        string $format,
        array $filters = [],
        int $ttlMinutes = self::DEFAULT_LINK_TTL_MINUTES,
    ): array {
        $normalizedFormat = strtoupper(trim($format));
        if (! in_array($normalizedFormat, ['PDF', 'CSV', 'XLSX'], true)) {
            throw new InvalidArgumentException("Unsupported export format: {$format}. Use PDF, CSV, or XLSX.");
        }

        if (! in_array(strtolower(trim($reportType)), AuthoritativeReportService::REPORT_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported report type: {$reportType}");
        }

        $scope = $this->scopeGuard->snapshot($user, $reportType);

        $report = $this->reports->generateCompleteExport($user, $reportType, $filters, $scope);
        $this->scopeGuard->assertUnchanged($user, $reportType, $scope);

        [$titleAr, $titleEn, $headers, $tableRows, $summaryTotals] = $this->tabularMapper->map($report);

        $nowUtc = Carbon::now('UTC');
        $expiresAtUtc = $nowUtc->copy()->addMinutes(max(1, $ttlMinutes));
        $jobUuid = Str::uuid()->toString();

        if ($normalizedFormat === 'XLSX') {
            $binary = $this->xlsxWriter->buildXlsx(
                sheetTitle: $titleAr,
                headers: $headers,
                rows: $tableRows,
                summaryTotals: $summaryTotals,
                rtl: true,
            );
            $ext = 'xlsx';
            $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            $exportType = 'REPORT_XLSX';
        } elseif ($normalizedFormat === 'CSV') {
            $binary = $this->buildCsv(
                headers: $headers,
                rows: $tableRows,
                summaryTotals: $summaryTotals,
            );
            $ext = 'csv';
            $mimeType = 'text/csv; charset=UTF-8';
            $exportType = 'REPORT_CSV';
        } else {
            $html = $this->pdfRenderer->renderReportHtml(
                titleAr: $titleAr,
                titleEn: $titleEn,
                headers: $headers,
                rows: $tableRows,
                summaryTotals: $summaryTotals,
                meta: [
                    'التقرير / Report' => (string) $report['report_type'],
                    'المصدر المعتمد / Source' => (string) ($report['authoritative_source'] ?? 'ledger'),
                    'تاريخ الإصدار / Issued UTC' => $nowUtc->format('Y-m-d H:i:s').' UTC',
                    'عدد الصفوف / Rows' => (string) count($tableRows),
                ],
            );
            $binary = $this->pdfRenderer->htmlToPdf($html, "{$titleEn} — Wi-Fi Roam");
            $ext = 'pdf';
            $mimeType = 'application/pdf';
            $exportType = 'REPORT_PDF';
        }

        $sha256 = hash('sha256', $binary);
        $fileName = "wifi-roam-{$reportType}-{$nowUtc->format('Ymd-His')}.{$ext}";
        $storagePath = "exports/{$jobUuid}.{$ext}";
        $this->scopeGuard->assertUnchanged($user, $reportType, $scope);
        if (! Storage::disk('local')->put($storagePath, $binary)) {
            throw new \RuntimeException('EXPORT_STORAGE_WRITE_FAILED');
        }
        $storedDigest = Storage::disk('local')->checksum($storagePath, ['checksum_algo' => 'sha256']);
        if (! is_string($storedDigest) || ! hash_equals($sha256, $storedDigest)) {
            throw new \RuntimeException('EXPORT_INTEGRITY_MISMATCH');
        }

        $rawToken = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawToken);

        $allowedPartnerIds = $scope['partner_ids'];
        $agentId = $scope['agent_id'];
        $primaryPartnerId = ($allowedPartnerIds !== null && $allowedPartnerIds !== [])
            ? $allowedPartnerIds[0]
            : (isset($filters['partner_id']) && $filters['partner_id'] !== '' ? (int) $filters['partner_id'] : null);

        $jobId = (int) DB::table('export_jobs')->insertGetId([
            'job_uuid' => $jobUuid,
            'requested_by_user_id' => $user->id,
            'partner_id' => $primaryPartnerId,
            'allowed_partner_ids_json' => $allowedPartnerIds === null ? null : json_encode($allowedPartnerIds, JSON_THROW_ON_ERROR),
            'allowed_agent_id' => $agentId,
            'export_type' => $exportType,
            'report_type' => (string) $report['report_type'],
            'format' => $normalizedFormat,
            'filters_json' => json_encode($filters, JSON_THROW_ON_ERROR),
            'status' => 'COMPLETED',
            'row_count' => count($tableRows),
            'content_sha256' => $sha256,
            'storage_path' => $storagePath,
            'mime_type' => $mimeType,
            'file_name' => $fileName,
            'download_token_hash' => $tokenHash,
            'completed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
            'expires_at_utc' => $expiresAtUtc->format('Y-m-d H:i:s.u'),
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        $this->audit->record(
            action: 'export.report_generated',
            actorUserId: (int) $user->id,
            partnerId: $primaryPartnerId,
            targetType: 'export_job',
            targetId: (string) $jobId,
            metadata: [
                'report_type' => (string) $report['report_type'],
                'format' => $normalizedFormat,
                'row_count' => count($tableRows),
                'content_sha256' => $sha256,
            ],
        );

        return [
            'job_id' => $jobId,
            'job_uuid' => $jobUuid,
            'report_type' => (string) $report['report_type'],
            'format' => $normalizedFormat,
            'currency_code' => isset($report['currency_code']) ? (string) $report['currency_code'] : null,
            'row_count' => count($tableRows),
            'content_sha256' => $sha256,
            'file_name' => $fileName,
            'mime_type' => $mimeType,
            'expires_at_utc' => $expiresAtUtc->toIso8601String(),
            'download_token' => $rawToken,
            'download_path' => "/api/v1/exports/jobs/{$jobUuid}/download?token={$rawToken}",
            'totals' => is_array($report['totals'] ?? null) ? $report['totals'] : [],
        ];
    }

    /**
     * Verify expiring token AND server-side tenant scope before returning stored export bytes.
     *
     * @return array{binary: string, mime_type: string, file_name: string, content_sha256: string}
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     * @throws \RuntimeException
     */
    public function retrieveForDownload(User $user, string $jobUuid, string $token, ?Carbon $nowUtc = null): array
    {
        $job = DB::table('export_jobs')->where('job_uuid', $jobUuid)->first();
        if ($job === null) {
            throw new InvalidArgumentException('Export job not found.');
        }

        // Recheck current report permissions and complete stored scope before serving bytes.
        $this->scopeGuard->assertCanRead($user, $job);

        if ((string) $job->status !== 'COMPLETED') {
            throw new InvalidArgumentException('Export file is not available.');
        }

        // 2. Verify signed token
        $providedHash = hash('sha256', $token);
        if ($job->download_token_hash === null || ! hash_equals((string) $job->download_token_hash, $providedHash)) {
            throw new AuthorizationException('Invalid download token.');
        }

        // 3. Verify link expiry
        $checkTime = $nowUtc?->copy()->utc() ?? Carbon::now('UTC');
        if ($job->expires_at_utc === null || $checkTime->greaterThanOrEqualTo(Carbon::parse((string) $job->expires_at_utc, 'UTC'))
            || ($job->retention_until_utc !== null && $checkTime->greaterThanOrEqualTo(Carbon::parse((string) $job->retention_until_utc, 'UTC')))) {
            throw new \RuntimeException('EXPORT_LINK_EXPIRED');
        }

        $path = (string) ($job->storage_path ?? '');
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            throw new InvalidArgumentException('Export file artifact is no longer available.');
        }

        $binary = Storage::disk('local')->get($path);
        if (! is_string($binary)) {
            throw new InvalidArgumentException('Failed to read export file artifact.');
        }

        $actualDigest = hash('sha256', $binary);
        if (! is_string($job->content_sha256) || ! hash_equals($job->content_sha256, $actualDigest)) {
            throw new \RuntimeException('EXPORT_INTEGRITY_MISMATCH');
        }

        return [
            'binary' => $binary,
            'mime_type' => (string) ($job->mime_type ?? 'application/octet-stream'),
            'file_name' => (string) ($job->file_name ?? "{$jobUuid}.bin"),
            'content_sha256' => $actualDigest,
        ];
    }

    /**
     * Build UTF-8 CSV (with BOM for Arabic spreadsheet compatibility) with formula-injection protection.
     *
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<string, string|int|float>  $summaryTotals
     */
    private function buildCsv(array $headers, array $rows, array $summaryTotals): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Failed to open temporary CSV stream.');
        }

        // UTF-8 BOM for Arabic compatibility
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, array_map(fn (string $cell): string => $this->sanitizeCsvCell($cell), $headers));

        foreach ($rows as $row) {
            $escaped = array_map(
                fn (string|int|float|null $cell): string => $this->sanitizeCsvCell($cell === null ? '' : (string) $cell),
                $row
            );
            fputcsv($handle, $escaped);
        }

        if ($summaryTotals !== []) {
            fputcsv($handle, []);
            fputcsv($handle, ['SUMMARY_METRIC', 'VALUE']);
            foreach ($summaryTotals as $metric => $val) {
                fputcsv($handle, [
                    $this->sanitizeCsvCell((string) $metric),
                    $this->sanitizeCsvCell((string) $val),
                ]);
            }
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return is_string($csv) ? $csv : '';
    }

    private function sanitizeCsvCell(string $value): string
    {
        if ($value !== ''
            && ! is_numeric(trim($value))
            && (in_array($value[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true)
                || preg_match('/\A[\s\t\r\n]*[=+\-@]/u', $value) === 1)) {
            return "'".$value;
        }

        return $value;
    }
}
