<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StatementExportService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Build a tenant-scoped CSV export of monthly statements with SHA-256 digest and audit trail.
     *
     * @param  array<int, int>|null  $allowedPartnerIds  null means global admin scope
     * @return array{job_id: int, job_uuid: string, row_count: int, content_sha256: string, csv: string}
     */
    public function exportMonthlyStatementsCsv(int $actorUserId, ?array $allowedPartnerIds, ?int $filterPartnerId = null): array
    {
        $query = DB::table('monthly_statements')->orderBy('id');

        if ($allowedPartnerIds !== null) {
            $query->whereIn('partner_id', $allowedPartnerIds);
        }
        if ($filterPartnerId !== null) {
            $query->where('partner_id', $filterPartnerId);
        }

        $rows = $query->get();
        $lines = ['statement_uuid,partner_id,accounting_period_id,lifecycle_status,payment_status,total_confirmed_bytes,gross_entitlement_amount,adjustments_amount,holds_amount,net_payable_amount,paid_amount,currency_code'];

        foreach ($rows as $r) {
            $lines[] = implode(',', [
                $r->statement_uuid,
                (string) $r->partner_id,
                (string) $r->accounting_period_id,
                $r->lifecycle_status,
                $r->payment_status,
                (string) $r->total_confirmed_bytes,
                (string) $r->gross_entitlement_amount,
                (string) $r->adjustments_amount,
                (string) $r->holds_amount,
                (string) $r->net_payable_amount,
                (string) $r->paid_amount,
                $r->currency_code,
            ]);
        }

        $csv = implode("\n", $lines)."\n";
        $sha256 = hash('sha256', $csv);
        $jobUuid = Str::uuid()->toString();
        $nowUtc = Carbon::now('UTC');

        $jobId = DB::table('export_jobs')->insertGetId([
            'job_uuid' => $jobUuid,
            'requested_by_user_id' => $actorUserId,
            'partner_id' => $filterPartnerId,
            'export_type' => 'MONTHLY_STATEMENT_CSV',
            'filters_json' => json_encode(['partner_id' => $filterPartnerId], JSON_THROW_ON_ERROR),
            'status' => 'COMPLETED',
            'row_count' => $rows->count(),
            'content_sha256' => $sha256,
            'completed_at_utc' => $nowUtc->format('Y-m-d H:i:s.u'),
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        $this->audit->record(
            action: 'export.monthly_statements_csv',
            actorUserId: $actorUserId,
            partnerId: $filterPartnerId,
            targetType: 'export_job',
            targetId: (string) $jobId,
            metadata: ['row_count' => $rows->count(), 'content_sha256' => $sha256],
        );

        return [
            'job_id' => $jobId,
            'job_uuid' => $jobUuid,
            'row_count' => $rows->count(),
            'content_sha256' => $sha256,
            'csv' => $csv,
        ];
    }
}
