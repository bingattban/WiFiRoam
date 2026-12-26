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

        // Reuse exact same authorization & scoped query engine across ALL pages (Step 22.7 / File 012)
        $perPage = 100;
        $maxPages = 100; // up to 10,000 rows per synchronous export
        $page = 1;
        $allRows = [];
        $report = null;

        while ($page <= $maxPages) {
            $pageResult = $this->reports->generate($user, $reportType, array_merge($filters, [
                'page' => $page,
                'per_page' => $perPage,
            ]));
            if ($report === null) {
                $report = $pageResult;
            }
            $pageRows = is_array($pageResult['rows'] ?? null) ? $pageResult['rows'] : [];
            foreach ($pageRows as $r) {
                $allRows[] = $r;
            }
            if (count($pageRows) < $perPage) {
                break;
            }
            $page++;
        }
        $report['rows'] = $allRows;

        [$titleAr, $titleEn, $headers, $tableRows, $summaryTotals] = $this->mapReportToTabular($report);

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
        Storage::disk('local')->put($storagePath, $binary);

        $rawToken = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawToken);

        $allowedPartnerIds = $user->hasGlobalTenantAccess() ? null : $user->authorizedPartnerIds();
        $agentId = DB::table('agents')->where('user_id', $user->id)->value('id');
        $primaryPartnerId = ($allowedPartnerIds !== null && $allowedPartnerIds !== [])
            ? $allowedPartnerIds[0]
            : (isset($filters['partner_id']) && $filters['partner_id'] !== '' ? (int) $filters['partner_id'] : null);

        $jobId = (int) DB::table('export_jobs')->insertGetId([
            'job_uuid' => $jobUuid,
            'requested_by_user_id' => $user->id,
            'partner_id' => $primaryPartnerId,
            'allowed_partner_ids_json' => $allowedPartnerIds === null ? null : json_encode($allowedPartnerIds, JSON_THROW_ON_ERROR),
            'allowed_agent_id' => $user->hasGlobalTenantAccess() ? null : ($agentId !== null ? (int) $agentId : null),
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

        // 1. Re-verify tenant / ownership scope BEFORE serving any bytes (Step 22.7)
        if (! $user->hasGlobalTenantAccess()) {
            $userPartnerIds = $user->authorizedPartnerIds();
            $userAgentId = DB::table('agents')->where('user_id', $user->id)->value('id');

            $isOwner = (int) $job->requested_by_user_id === (int) $user->id;
            $jobPartnerIds = $job->allowed_partner_ids_json !== null
                ? json_decode((string) $job->allowed_partner_ids_json, true)
                : null;

            if (is_array($jobPartnerIds) && $jobPartnerIds !== []) {
                $overlap = array_intersect($userPartnerIds, array_map('intval', $jobPartnerIds));
                if ($overlap === []) {
                    throw new AuthorizationException('Cannot download another partner export job.');
                }
            } elseif ($job->allowed_agent_id !== null) {
                if ($userAgentId === null || (int) $userAgentId !== (int) $job->allowed_agent_id) {
                    throw new AuthorizationException('Cannot download another agent export job.');
                }
            } elseif (! $isOwner) {
                throw new AuthorizationException('Not authorized to download this export job.');
            }
        }

        // 2. Verify signed token
        $providedHash = hash('sha256', $token);
        if ($job->download_token_hash === null || ! hash_equals((string) $job->download_token_hash, $providedHash)) {
            throw new AuthorizationException('Invalid download token.');
        }

        // 3. Verify link expiry
        $checkTime = $nowUtc?->copy()->utc() ?? Carbon::now('UTC');
        if ($job->expires_at_utc !== null && $checkTime->greaterThan(Carbon::parse((string) $job->expires_at_utc, 'UTC'))) {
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

        return [
            'binary' => $binary,
            'mime_type' => (string) ($job->mime_type ?? 'application/octet-stream'),
            'file_name' => (string) ($job->file_name ?? "{$jobUuid}.bin"),
            'content_sha256' => (string) ($job->content_sha256 ?? hash('sha256', $binary)),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{0: string, 1: string, 2: list<string>, 3: list<list<string|int|float|null>>, 4: array<string, string|int|float>}
     */
    private function mapReportToTabular(array $report): array
    {
        $type = (string) $report['report_type'];
        /** @var list<object> $rows */
        $rows = is_array($report['rows'] ?? null) ? $report['rows'] : [];
        /** @var array<string, string|int|float> $totals */
        $totals = is_array($report['totals'] ?? null) ? $report['totals'] : [];

        return match ($type) {
            'consumption' => [
                'تقرير استهلاك الشبكات المعتمد',
                'Authoritative Network Consumption Report',
                ['المعرف / ID', 'الشريك / Partner', 'الشبكة / Network', 'القسيمة / Voucher', 'البيانات المعتمدة (Bytes)', 'المدة (Seconds)', 'وقت التسجيل UTC'],
                array_map(static fn (object $r): array => [
                    (int) $r->id,
                    (string) $r->partner_name,
                    (string) $r->network_name,
                    (int) $r->voucher_id,
                    (int) $r->delta_bytes,
                    (int) $r->delta_seconds,
                    (string) $r->observed_at_utc,
                ], $rows),
                $totals,
            ],
            'statements' => [
                'كشوف الحساب الشهرية المعتمدة',
                'Authoritative Monthly Statements Report',
                ['رقم الكشف / UUID', 'الشريك / Partner', 'الفترة / Period', 'الحالة / Lifecycle', 'الدفع / Payment', 'البيانات (Bytes)', 'الإجمالي / Gross', 'الحجز / Holds', 'الصافي المستحق / Net Payable', 'المدفوع / Paid', 'العملة'],
                array_map(static fn (object $r): array => [
                    (string) $r->statement_uuid,
                    (string) $r->partner_name,
                    (string) $r->period_code,
                    (string) $r->lifecycle_status,
                    (string) $r->payment_status,
                    (int) $r->total_confirmed_bytes,
                    (string) $r->gross_entitlement_amount,
                    (string) $r->holds_amount,
                    (string) $r->net_payable_amount,
                    (string) $r->paid_amount,
                    (string) $r->currency_code,
                ], $rows),
                $totals,
            ],
            'entitlements' => [
                'تقرير استحقاقات الشركاء',
                'Partner Entitlements Report',
                ['المعرف / ID', 'الشريك / Partner', 'الفترة / Period', 'البيانات القابلة للفوترة (Bytes)', 'المبلغ / Gross Amount', 'العملة', 'الحالة / Status', 'رقم القيد / Journal'],
                array_map(static fn (object $r): array => [
                    (int) $r->id,
                    (string) $r->partner_name,
                    (string) $r->period_code,
                    (int) $r->billable_bytes,
                    (string) $r->gross_amount,
                    (string) $r->currency_code,
                    (string) $r->status,
                    (int) $r->journal_entry_id,
                ], $rows),
                $totals,
            ],
            'sales' => [
                'تقرير مبيعات القسائم',
                'Voucher Sales Report',
                ['المرجع / Reference', 'الوكيل / Agent', 'القسيمة / Voucher', 'المبلغ الإجمالي / Gross', 'العمولة / Commission', 'العملة', 'طريقة الدفع', 'تاريخ البيع UTC'],
                array_map(static fn (object $r): array => [
                    (string) ($r->sale_reference ?? $r->id),
                    (string) ($r->agent_name ?? 'Direct'),
                    (int) $r->voucher_id,
                    (string) $r->gross_amount,
                    (string) $r->commission_amount,
                    (string) $r->currency_code,
                    (string) $r->payment_method,
                    (string) $r->sold_at_utc,
                ], $rows),
                $totals,
            ],
            'commissions' => [
                'تقرير عمولات الوكلاء',
                'Agent Commissions Report',
                ['المعرف / ID', 'الوكيل / Agent', 'مبلغ البيع / Gross Sale', 'العمولة / Commission', 'العملة', 'الحالة / Status', 'رقم القيد'],
                array_map(static fn (object $r): array => [
                    (int) $r->id,
                    (string) $r->agent_name,
                    (string) $r->gross_sale_amount,
                    (string) $r->commission_amount,
                    (string) $r->currency_code,
                    (string) $r->status,
                    (int) $r->journal_entry_id,
                ], $rows),
                $totals,
            ],
            'sessions' => [
                'تقرير جلسات التجوال',
                'Roaming Sessions Report',
                ['المعرف / ID', 'الشبكة / Network', 'القسيمة / Voucher', 'الحالة / State', 'البيانات المعتمدة (Bytes)', 'المدة (Seconds)', 'البداية UTC', 'النهاية UTC'],
                array_map(static fn (object $r): array => [
                    (int) $r->id,
                    (string) $r->network_name,
                    (int) $r->voucher_id,
                    (string) $r->state,
                    (int) $r->last_accepted_octets,
                    (int) $r->last_accepted_seconds,
                    (string) $r->started_at_utc,
                    $r->stopped_at_utc !== null ? (string) $r->stopped_at_utc : null,
                ], $rows),
                $totals,
            ],
            default => [
                'تقرير نشاط القسائم والمستخدمين',
                'Voucher & User Activity Report',
                ['القسيمة / UUID', 'الحالة / Status', 'الممنوح (Bytes)', 'المستهلك المؤكد (Bytes)', 'المحجوز المعلق (Bytes)', 'غير المؤكد (Bytes)'],
                array_map(static fn (object $r): array => [
                    (string) $r->voucher_uuid,
                    (string) $r->status,
                    (int) $r->total_bytes_granted,
                    (int) $r->confirmed_bytes_consumed,
                    (int) $r->active_bytes_reserved,
                    (int) $r->uncertain_bytes_locked,
                ], $rows),
                $totals,
            ],
        };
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
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }
}
