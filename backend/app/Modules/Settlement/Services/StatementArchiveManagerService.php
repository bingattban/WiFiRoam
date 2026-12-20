<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Services;

use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Wi-Fi Roam Archive Manager (Phase 19.6 / A28, A34, A38).
 *
 * Creates immutable statement snapshots with tariff/version provenance, review dates,
 * audit references, SHA-256 integrity hashes, retention windows, integrity verification,
 * recovery validation, and strictly read-only retrieval.
 */
final class StatementArchiveManagerService
{
    public const SNAPSHOT_SCHEMA_VERSION = '1.0.0';

    public const DEFAULT_RETENTION_YEARS = 7;

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Create an immutable archive row for a statement transitioning to ARCHIVED.
     *
     * @param  array<string, mixed>  $projection
     */
    public function createImmutableArchive(
        object $statement,
        array $projection,
        int $actorUserId,
        ?Carbon $archivedAtUtc = null,
    ): object {
        $existing = DB::table('statement_archives')
            ->where('monthly_statement_id', $statement->id)
            ->first();
        if ($existing) {
            throw new DomainException('IMMUTABLE_ARCHIVE: Statement already has an immutable archive snapshot.');
        }

        $period = DB::table('accounting_periods')
            ->where('id', $statement->accounting_period_id)
            ->first();
        if (! $period) {
            throw new DomainException('Accounting period not found for archive creation.');
        }

        $tariffVersions = DB::table('partner_entitlements AS pe')
            ->join('tariff_versions AS tv', 'tv.id', '=', 'pe.tariff_version_id')
            ->where('pe.partner_id', $statement->partner_id)
            ->where('pe.accounting_period_id', $statement->accounting_period_id)
            ->where('pe.currency_code', $statement->currency_code)
            ->where('pe.status', 'CONFIRMED')
            ->select([
                'tv.id AS tariff_version_id',
                'tv.partner_id',
                'tv.package_id',
                'tv.pricing_basis',
                'tv.rate_per_gb',
                'tv.rate_per_hour',
                'tv.currency_code',
                'tv.effective_from_utc',
                'tv.effective_to_utc',
            ])
            ->distinct()
            ->orderBy('tv.id')
            ->get()
            ->map(static fn (object $row): array => [
                'tariff_version_id' => (int) $row->tariff_version_id,
                'partner_id' => $row->partner_id !== null ? (int) $row->partner_id : null,
                'package_id' => $row->package_id !== null ? (int) $row->package_id : null,
                'pricing_basis' => (string) $row->pricing_basis,
                'rate_per_gb' => (string) $row->rate_per_gb,
                'rate_per_hour' => $row->rate_per_hour !== null ? (string) $row->rate_per_hour : null,
                'currency_code' => (string) $row->currency_code,
                'effective_from_utc' => (string) $row->effective_from_utc,
                'effective_to_utc' => $row->effective_to_utc !== null ? (string) $row->effective_to_utc : null,
            ])
            ->all();

        $archivedAt = ($archivedAtUtc ? $archivedAtUtc->copy() : Carbon::now('UTC'))->setTimezone('UTC');
        $retentionUntil = $archivedAt->copy()->addYears(self::DEFAULT_RETENTION_YEARS);
        $archiveUuid = Str::uuid()->toString();
        $auditReference = sprintf(
            'ARC-%s-P%d-S%d-%s',
            (string) $period->period_code,
            (int) $statement->partner_id,
            (int) $statement->id,
            strtoupper(substr(str_replace('-', '', $archiveUuid), 0, 8))
        );

        $snapshot = [
            'schema_version' => self::SNAPSHOT_SCHEMA_VERSION,
            'archive_uuid' => $archiveUuid,
            'audit_reference' => $auditReference,
            'statement_id' => (int) $statement->id,
            'statement_uuid' => (string) $statement->statement_uuid,
            'partner_id' => (int) $statement->partner_id,
            'accounting_period_id' => (int) $statement->accounting_period_id,
            'period_code' => (string) $period->period_code,
            'period_timezone' => (string) $period->timezone,
            'period_start_utc' => (string) $period->period_start_utc,
            'period_end_utc' => (string) $period->period_end_utc,
            'currency_code' => (string) $statement->currency_code,
            'total_confirmed_bytes' => (int) $statement->total_confirmed_bytes,
            'distinct_vouchers_count' => (int) $statement->distinct_vouchers_count,
            'known_registered_customers_count' => (int) $statement->known_registered_customers_count,
            'guest_vouchers_count' => (int) $statement->guest_vouchers_count,
            'gross_entitlement_amount' => (string) $statement->gross_entitlement_amount,
            'provisional_amount' => (string) $statement->provisional_amount,
            'adjustments_amount' => (string) $statement->adjustments_amount,
            'holds_amount' => (string) $statement->holds_amount,
            'net_payable_amount' => (string) $statement->net_payable_amount,
            'reconciled_by_user_id' => $statement->reconciled_by_user_id !== null ? (int) $statement->reconciled_by_user_id : null,
            'reconciled_at_utc' => $statement->reconciled_at_utc !== null ? (string) $statement->reconciled_at_utc : null,
            'reconciled_snapshot_hash' => (string) $statement->reconciled_snapshot_hash,
            'tariff_versions' => $tariffVersions,
            'networks' => $projection['networks'] ?? [],
            'archived_by_user_id' => $actorUserId,
            'archived_at_utc' => $archivedAt->format('Y-m-d H:i:s.u'),
            'retention_until_utc' => $retentionUntil->format('Y-m-d H:i:s.u'),
        ];

        $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $sha256 = hash('sha256', $json);

        $archiveId = DB::table('statement_archives')->insertGetId([
            'archive_uuid' => $archiveUuid,
            'monthly_statement_id' => (int) $statement->id,
            'partner_id' => (int) $statement->partner_id,
            'accounting_period_id' => (int) $statement->accounting_period_id,
            'period_code' => (string) $period->period_code,
            'snapshot_json' => $json,
            'snapshot_sha256' => $sha256,
            'audit_reference' => $auditReference,
            'reconciled_at_utc' => $statement->reconciled_at_utc,
            'archived_by_user_id' => $actorUserId,
            'archived_at_utc' => $archivedAt->format('Y-m-d H:i:s.u'),
            'retention_until_utc' => $retentionUntil->format('Y-m-d H:i:s.u'),
        ]);

        $this->audit->record(
            action: 'settlement.archive_created',
            actorUserId: $actorUserId,
            partnerId: (int) $statement->partner_id,
            targetType: 'statement_archive',
            targetId: (string) $archiveId,
            metadata: [
                'archive_uuid' => $archiveUuid,
                'audit_reference' => $auditReference,
                'monthly_statement_id' => (int) $statement->id,
                'period_code' => (string) $period->period_code,
                'snapshot_sha256' => $sha256,
                'tariff_versions_count' => count($tariffVersions),
                'retention_until_utc' => $retentionUntil->format('Y-m-d H:i:s.u'),
            ],
        );

        /** @var object $archive */
        $archive = DB::table('statement_archives')->where('id', $archiveId)->first();

        return $archive;
    }

    /**
     * List read-only archived statement summaries filtered optionally by partner(s) and period code.
     *
     * @param  list<int>|null  $partnerIds
     * @return list<array<string, mixed>>
     */
    public function listArchives(?array $partnerIds = null, ?string $periodCode = null): array
    {
        $query = DB::table('statement_archives AS a')
            ->join('monthly_statements AS s', 's.id', '=', 'a.monthly_statement_id')
            ->select([
                'a.id',
                'a.archive_uuid',
                'a.monthly_statement_id',
                's.statement_uuid',
                's.partner_id',
                's.accounting_period_id',
                'a.period_code',
                'a.snapshot_sha256',
                'a.audit_reference',
                'a.reconciled_at_utc',
                'a.archived_by_user_id',
                'a.archived_at_utc',
                'a.retention_until_utc',
                's.payment_status',
                's.net_payable_amount',
                's.paid_amount',
                's.currency_code',
            ])
            ->orderByDesc('a.id');

        if ($partnerIds !== null) {
            if ($partnerIds === []) {
                return [];
            }
            $query->whereIn('s.partner_id', $partnerIds);
        }

        if ($periodCode !== null && $periodCode !== '') {
            $query->where('a.period_code', $periodCode);
        }

        return $query->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    /**
     * Retrieve a single immutable archive with decoded snapshot and live integrity verification.
     *
     * @return array<string, mixed>
     */
    public function getArchive(int $archiveId): array
    {
        $row = DB::table('statement_archives AS a')
            ->join('monthly_statements AS s', 's.id', '=', 'a.monthly_statement_id')
            ->where('a.id', $archiveId)
            ->select([
                'a.*',
                's.partner_id AS statement_partner_id',
                's.payment_status',
                's.paid_amount',
            ])
            ->first();

        if (! $row) {
            throw new DomainException('Statement archive not found.');
        }

        $computedSha256 = hash('sha256', (string) $row->snapshot_json);
        $verified = hash_equals((string) $row->snapshot_sha256, $computedSha256);

        /** @var array<string, mixed> $snapshot */
        $snapshot = json_decode((string) $row->snapshot_json, true, 512, JSON_THROW_ON_ERROR);

        return [
            'archive' => [
                'id' => (int) $row->id,
                'archive_uuid' => (string) $row->archive_uuid,
                'monthly_statement_id' => (int) $row->monthly_statement_id,
                'partner_id' => (int) $row->statement_partner_id,
                'accounting_period_id' => $row->accounting_period_id !== null ? (int) $row->accounting_period_id : null,
                'period_code' => (string) $row->period_code,
                'audit_reference' => (string) $row->audit_reference,
                'snapshot_sha256' => (string) $row->snapshot_sha256,
                'reconciled_at_utc' => $row->reconciled_at_utc !== null ? (string) $row->reconciled_at_utc : null,
                'archived_by_user_id' => (int) $row->archived_by_user_id,
                'archived_at_utc' => (string) $row->archived_at_utc,
                'retention_until_utc' => $row->retention_until_utc !== null ? (string) $row->retention_until_utc : null,
                'integrity_verified' => $verified,
                'current_payment_status' => (string) $row->payment_status,
                'current_paid_amount' => (string) $row->paid_amount,
            ],
            'snapshot' => $snapshot,
        ];
    }

    /**
     * Verify archive cryptographic integrity and return recovery-ready verification report (19.6 / A38).
     *
     * @return array<string, mixed>
     */
    public function verifyArchiveIntegrity(int $archiveId): array
    {
        $row = DB::table('statement_archives')->where('id', $archiveId)->first();
        if (! $row) {
            throw new DomainException('Statement archive not found.');
        }

        $computedSha256 = hash('sha256', (string) $row->snapshot_json);
        $verified = hash_equals((string) $row->snapshot_sha256, $computedSha256);

        return [
            'archive_id' => (int) $row->id,
            'archive_uuid' => (string) $row->archive_uuid,
            'monthly_statement_id' => (int) $row->monthly_statement_id,
            'audit_reference' => (string) $row->audit_reference,
            'verified' => $verified,
            'stored_sha256' => (string) $row->snapshot_sha256,
            'computed_sha256' => $computedSha256,
            'archived_at_utc' => (string) $row->archived_at_utc,
            'retention_until_utc' => $row->retention_until_utc !== null ? (string) $row->retention_until_utc : null,
        ];
    }

    /**
     * Restore and return the verified original snapshot payload for audit/recovery inspection (19.6).
     *
     * @return array<string, mixed>
     */
    public function restoreSnapshotPayload(int $archiveId): array
    {
        $row = DB::table('statement_archives')->where('id', $archiveId)->first();
        if (! $row) {
            throw new DomainException('Statement archive not found.');
        }

        $computedSha256 = hash('sha256', (string) $row->snapshot_json);
        if (! hash_equals((string) $row->snapshot_sha256, $computedSha256)) {
            throw new DomainException('ARCHIVE_INTEGRITY_MISMATCH: Stored archive payload does not match its SHA-256 digest.');
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $row->snapshot_json, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
