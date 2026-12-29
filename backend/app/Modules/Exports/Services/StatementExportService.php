<?php

declare(strict_types=1);

namespace App\Modules\Exports\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StatementExportService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ExportScopeGuard $scopeGuard,
    ) {}

    /**
     * Build a tenant-scoped CSV export of monthly statements with SHA-256 digest,
     * RFC 4180 quoting, spreadsheet formula-injection protection, and audit trail.
     *
     * @return array{job_id: int, job_uuid: string, row_count: int, content_sha256: string, csv: string}
     */
    public function exportMonthlyStatementsCsv(User $actor, ?int $filterPartnerId = null): array
    {
        $scope = $this->scopeGuard->snapshot($actor, 'statements');
        $allowedPartnerIds = $scope['partner_ids'];
        if ($allowedPartnerIds !== null && ($allowedPartnerIds === [] || ($filterPartnerId !== null && ! in_array($filterPartnerId, $allowedPartnerIds, true)))) {
            throw new AuthorizationException('Cannot export statements outside the authorized partner scope.');
        }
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
                $this->escapeCsvField((string) $r->statement_uuid, false),
                $this->escapeCsvField((string) $r->partner_id, true),
                $this->escapeCsvField((string) $r->accounting_period_id, true),
                $this->escapeCsvField((string) $r->lifecycle_status, false),
                $this->escapeCsvField((string) $r->payment_status, false),
                $this->escapeCsvField((string) $r->total_confirmed_bytes, true),
                $this->escapeCsvField((string) $r->gross_entitlement_amount, true),
                $this->escapeCsvField((string) $r->adjustments_amount, true),
                $this->escapeCsvField((string) $r->holds_amount, true),
                $this->escapeCsvField((string) $r->net_payable_amount, true),
                $this->escapeCsvField((string) $r->paid_amount, true),
                $this->escapeCsvField((string) $r->currency_code, false),
            ]);
        }

        $csv = implode("\n", $lines)."\n";
        $sha256 = hash('sha256', $csv);
        $jobUuid = Str::uuid()->toString();
        $nowUtc = Carbon::now('UTC');

        $this->scopeGuard->assertUnchanged($actor, 'statements', $scope);

        $jobId = DB::table('export_jobs')->insertGetId([
            'job_uuid' => $jobUuid,
            'requested_by_user_id' => $actor->id,
            'partner_id' => $filterPartnerId,
            'export_type' => 'MONTHLY_STATEMENT_CSV',
            'report_type' => 'statements',
            'allowed_partner_ids_json' => $allowedPartnerIds === null ? null : json_encode($allowedPartnerIds, JSON_THROW_ON_ERROR),
            'allowed_agent_id' => $scope['agent_id'],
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
            actorUserId: (int) $actor->id,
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

    public function escapeCsvField(string $value, bool $isNumeric = false): string
    {
        if (! $isNumeric && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'".$value;
        }

        if (strpbrk($value, ",\"\r\n") !== false) {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }
}
