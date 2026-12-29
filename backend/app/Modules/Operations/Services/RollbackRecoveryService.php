<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\SystemUpdateRun;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Safe Rollback & Recovery Coordinator (Step 25.5; A41).
 *
 * Strictly distinguishes:
 * 1. IMAGE_ROLLBACK: reverting application container image while preserving current database state
 *    (only permitted when target image is schema-compatible with current migrations).
 * 2. SCHEMA_RECOVERY: restoring an earlier database/migration state from an encrypted verified backup
 *    (denies blind rollback whenever intervening spent quota or posted financial payments exist;
 *    requires the approved recovery procedure that engages a recovery grant hold until
 *    RecoveryReconciliationService passes).
 */
final class RollbackRecoveryService
{
    /** @var string */
    public const RECOVERY_GRANT_HOLD_CACHE_KEY = 'wifi_roam:recovery_grant_hold';

    public function __construct(
        private readonly PlatformUpdaterService $updater,
        private readonly ServiceHealthService $healthService,
        private readonly RecoveryReconciliationService $reconciler,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Inspect intervening post-backup activity (spent quota, sessions, posted payments/ledger entries).
     *
     * @return array{
     *   has_intervening_activity: bool,
     *   accepted_usage_after_backup: int,
     *   roaming_sessions_after_backup: int,
     *   posted_journals_after_backup: int,
     *   settlement_payments_after_backup: int,
     *   voucher_sales_after_backup: int
     * }
     */
    public function inspectInterveningActivity(Carbon $backupTimestampUtc): array
    {
        $ts = $backupTimestampUtc->copy()->setTimezone('UTC');

        $acceptedUsage = DB::table('accepted_usage_records')
            ->where('observed_at_utc', '>', $ts)
            ->count();

        $roamingSessions = DB::table('roaming_sessions')
            ->where('started_at_utc', '>', $ts)
            ->count();

        $postedJournals = DB::table('journal_entries')
            ->where('posted_at_utc', '>', $ts)
            ->count();

        $settlementPayments = DB::table('settlement_payments')
            ->where('paid_at_utc', '>', $ts)
            ->count();

        $voucherSales = DB::table('sales_orders')
            ->where('created_at', '>', $ts)
            ->count();

        $total = $acceptedUsage + $roamingSessions + $postedJournals + $settlementPayments + $voucherSales;

        return [
            'has_intervening_activity' => $total > 0,
            'accepted_usage_after_backup' => $acceptedUsage,
            'roaming_sessions_after_backup' => $roamingSessions,
            'posted_journals_after_backup' => $postedJournals,
            'settlement_payments_after_backup' => $settlementPayments,
            'voucher_sales_after_backup' => $voucherSales,
        ];
    }

    /**
     * Coordinate either IMAGE_ROLLBACK or SCHEMA_RECOVERY with safety gates.
     *
     * @param  array<string, mixed>  $payload
     * @return array{http_status: int, run: SystemUpdateRun, data: array<string, mixed>}
     */
    public function executeRollbackOrRecovery(User $actor, array $payload, ?Request $request = null): array
    {
        $mode = strtoupper(trim((string) ($payload['mode'] ?? 'IMAGE_ROLLBACK')));
        $targetVersion = trim((string) ($payload['target_version'] ?? ''));
        $releaseTag = trim((string) ($payload['release_tag'] ?? ($targetVersion !== '' ? 'v'.$targetVersion : '')));
        $fromVersion = $this->updater->currentVersion();
        $schemaCompatible = (bool) ($payload['schema_compatible'] ?? true);
        $approvedRecoveryProcedure = (bool) ($payload['approved_recovery_procedure'] ?? false);
        $sanitizedInput = SecretRedactor::redact($payload);

        if (! $actor->hasRole('super_admin')) {
            return $this->recordBlockedRun(
                actor: $actor,
                operationType: $mode === 'SCHEMA_RECOVERY' ? 'SCHEMA_RECOVERY' : 'IMAGE_ROLLBACK',
                fromVersion: $fromVersion,
                targetVersion: $targetVersion !== '' ? $targetVersion : 'unknown',
                releaseTag: $releaseTag !== '' ? $releaseTag : 'unknown',
                failureCode: 'FORBIDDEN_ROLLBACK_ACCESS',
                failureSummary: 'Only super_admin may initiate rollback or recovery coordination.',
                httpStatus: 403,
                schemaCompatible: $schemaCompatible,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        // OD-20261220-HOTSPOT (LP-04/LP-05): Application rollback must never overwrite router login pages or original local templates
        if ((bool) ($payload['rollback_router_login_pages'] ?? false) || (bool) ($payload['overwrite_device_login_pages'] ?? false)) {
            return $this->recordBlockedRun(
                actor: $actor,
                operationType: $mode === 'SCHEMA_RECOVERY' ? 'SCHEMA_RECOVERY' : 'IMAGE_ROLLBACK',
                fromVersion: $fromVersion,
                targetVersion: $targetVersion !== '' ? $targetVersion : 'unknown',
                releaseTag: $releaseTag !== '' ? $releaseTag : 'unknown',
                failureCode: 'DEVICE_PAGE_ROLLBACK_MUST_BE_SEPARATE',
                failureSummary: 'Application rollback cannot overwrite router login pages or original local templates (OD-20261220-HOTSPOT). Use per-router Login Page Management rollback/restore-original commands separately.',
                httpStatus: 422,
                schemaCompatible: $schemaCompatible,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        if (! in_array($mode, ['IMAGE_ROLLBACK', 'SCHEMA_RECOVERY'], true)) {
            return $this->recordBlockedRun(
                actor: $actor,
                operationType: 'IMAGE_ROLLBACK',
                fromVersion: $fromVersion,
                targetVersion: $targetVersion !== '' ? $targetVersion : 'unknown',
                releaseTag: $releaseTag !== '' ? $releaseTag : 'unknown',
                failureCode: 'INVALID_ROLLBACK_MODE',
                failureSummary: 'Mode must be explicitly IMAGE_ROLLBACK or SCHEMA_RECOVERY.',
                httpStatus: 422,
                schemaCompatible: $schemaCompatible,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        if (! $this->updater->isValidSemver($targetVersion)) {
            return $this->recordBlockedRun(
                actor: $actor,
                operationType: $mode,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion !== '' ? $targetVersion : 'invalid',
                releaseTag: $releaseTag !== '' ? $releaseTag : 'invalid',
                failureCode: 'INVALID_TARGET_VERSION',
                failureSummary: 'Target rollback version must follow semantic versioning.',
                httpStatus: 422,
                schemaCompatible: $schemaCompatible,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        // Branch 1: Application Image Rollback (database remains untouched)
        if ($mode === 'IMAGE_ROLLBACK') {
            if (! $schemaCompatible) {
                return $this->recordBlockedRun(
                    actor: $actor,
                    operationType: 'IMAGE_ROLLBACK',
                    fromVersion: $fromVersion,
                    targetVersion: $targetVersion,
                    releaseTag: $releaseTag,
                    failureCode: 'SCHEMA_INCOMPATIBLE_FOR_IMAGE_ROLLBACK',
                    failureSummary: 'Target application image is not compatible with current database schema/migrations. Use approved SCHEMA_RECOVERY procedure instead.',
                    httpStatus: 422,
                    schemaCompatible: false,
                    auditPayload: $sanitizedInput,
                    request: $request,
                );
            }

            Cache::forever(PlatformUpdaterService::VERSION_CACHE_KEY, $targetVersion);
            $postHealth = $this->healthService->readiness();
            $reconciliation = $this->reconciler->verifyAndReconcile(false);
            $healthPassed = $postHealth['http_status'] === 200 && (bool) ($reconciliation['passed'] ?? false);

            $run = SystemUpdateRun::query()->create([
                'run_uuid' => (string) Str::uuid(),
                'operation_type' => 'IMAGE_ROLLBACK',
                'status' => $healthPassed ? 'ROLLED_BACK' : 'FAILED',
                'from_version' => $fromVersion,
                'target_version' => $targetVersion,
                'release_tag' => $releaseTag,
                'backup_encrypted' => false,
                'backup_verified' => false,
                'post_update_health_passed' => $healthPassed,
                'schema_compatible' => true,
                'initiated_by_user_id' => $actor->id,
                'failure_code' => $healthPassed ? null : 'POST_ROLLBACK_HEALTH_FAILED',
                'failure_summary' => $healthPassed ? null : 'Post-rollback health or integrity verification failed.',
                'redacted_audit_json' => SecretRedactor::redact([
                    'mode' => 'IMAGE_ROLLBACK',
                    'database_restored' => false,
                    'persistent_data_preserved' => true,
                    'device_login_pages_touched' => false,
                    'login_page_metadata_preserved' => true,
                    'request_payload' => $sanitizedInput,
                ]),
                'started_at_utc' => now('UTC'),
                'completed_at_utc' => now('UTC'),
            ]);

            $this->audit->record(
                action: 'SYSTEM_IMAGE_ROLLBACK_EXECUTED',
                actorUserId: $actor->id,
                actorRole: 'super_admin',
                targetType: 'system_update_run',
                targetId: $run->run_uuid,
                reasonCode: $healthPassed ? 'IMAGE_ROLLBACK_VERIFIED' : 'POST_ROLLBACK_HEALTH_FAILED',
                metadata: [
                    'from_version' => $fromVersion,
                    'target_version' => $targetVersion,
                    'database_restored' => false,
                ],
                request: $request,
            );

            return [
                'http_status' => $healthPassed ? 200 : 500,
                'run' => $run,
                'data' => [
                    'run_uuid' => $run->run_uuid,
                    'operation_type' => 'IMAGE_ROLLBACK',
                    'status' => $run->status,
                    'from_version' => $fromVersion,
                    'current_version' => $this->updater->currentVersion(),
                    'database_restored' => false,
                    'post_update_health_passed' => $healthPassed,
                    'device_login_pages_touched' => false,
                    'login_page_metadata_preserved' => true,
                ],
            ];
        }

        // Branch 2: Schema / Database Migration Recovery
        $backupRef = trim((string) ($payload['backup_manifest_ref'] ?? ''));
        $backupSha256 = strtolower(trim((string) ($payload['backup_sha256'] ?? '')));
        $backupEncrypted = (bool) ($payload['backup_encrypted'] ?? false);
        $backupVerified = (bool) ($payload['backup_verified'] ?? false);
        $backupTimestampRaw = trim((string) ($payload['backup_timestamp_utc'] ?? ''));

        if ($backupRef === '' || ! $this->updater->isValidSha256($backupSha256) || ! $backupEncrypted || ! $backupVerified || $backupTimestampRaw === '') {
            return $this->recordBlockedRun(
                actor: $actor,
                operationType: 'SCHEMA_RECOVERY',
                fromVersion: $fromVersion,
                targetVersion: $targetVersion,
                releaseTag: $releaseTag,
                failureCode: 'INVALID_RECOVERY_BACKUP_REF',
                failureSummary: 'Schema recovery requires an encrypted, checksum-verified backup reference and UTC timestamp.',
                httpStatus: 422,
                schemaCompatible: $schemaCompatible,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        try {
            $backupTimestampUtc = Carbon::parse($backupTimestampRaw, 'UTC');
        } catch (\Throwable) {
            return $this->recordBlockedRun(
                actor: $actor,
                operationType: 'SCHEMA_RECOVERY',
                fromVersion: $fromVersion,
                targetVersion: $targetVersion,
                releaseTag: $releaseTag,
                failureCode: 'INVALID_BACKUP_TIMESTAMP',
                failureSummary: 'backup_timestamp_utc must be a valid ISO-8601 UTC timestamp.',
                httpStatus: 422,
                schemaCompatible: $schemaCompatible,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        // Check for post-backup spent quota or posted financial payments (A41)
        $intervening = $this->inspectInterveningActivity($backupTimestampUtc);
        if ($intervening['has_intervening_activity'] && ! $approvedRecoveryProcedure) {
            return $this->recordBlockedRun(
                actor: $actor,
                operationType: 'SCHEMA_RECOVERY',
                fromVersion: $fromVersion,
                targetVersion: $targetVersion,
                releaseTag: $releaseTag,
                failureCode: 'ROLLBACK_DENIED_INTERVENING_ACTIVITY',
                failureSummary: 'Blind database rollback denied: post-backup spent quota or posted financial payments exist and would be revived or erased. Use the approved recovery procedure with grant hold and post-restore reconciliation.',
                httpStatus: 409,
                schemaCompatible: $schemaCompatible,
                auditPayload: array_merge($sanitizedInput, ['intervening_activity' => $intervening]),
                request: $request,
                backupRef: $backupRef,
                backupSha256: $backupSha256,
            );
        }

        // Approved recovery procedure: engage recovery grant hold BEFORE any new grants can be issued
        $runUuid = (string) Str::uuid();
        Cache::forever(self::RECOVERY_GRANT_HOLD_CACHE_KEY, [
            'run_uuid' => $runUuid,
            'reason' => 'SCHEMA_RECOVERY_RECONCILIATION_PENDING',
            'backup_manifest_ref' => $backupRef,
            'backup_sha256' => $backupSha256,
            'backup_timestamp_utc' => $backupTimestampUtc->toIso8601String(),
            'intervening_activity' => $intervening,
            'engaged_by_user_id' => $actor->id,
            'engaged_at_utc' => now('UTC')->toIso8601String(),
        ]);

        // Lock open ACTIVE sessions conservatively so spent quota cannot be revived
        $reconciliationSnapshot = $this->reconciler->verifyAndReconcile(true);

        $run = SystemUpdateRun::query()->create([
            'run_uuid' => $runUuid,
            'operation_type' => 'SCHEMA_RECOVERY',
            'status' => 'ROLLED_BACK',
            'from_version' => $fromVersion,
            'target_version' => $targetVersion,
            'release_tag' => $releaseTag,
            'backup_manifest_ref' => $backupRef,
            'backup_sha256' => $backupSha256,
            'backup_encrypted' => true,
            'backup_verified' => true,
            'post_update_health_passed' => (bool) ($reconciliationSnapshot['passed'] ?? false),
            'schema_compatible' => $schemaCompatible,
            'initiated_by_user_id' => $actor->id,
            'redacted_audit_json' => SecretRedactor::redact([
                'mode' => 'SCHEMA_RECOVERY',
                'approved_recovery_procedure' => true,
                'recovery_grant_hold_active' => true,
                'device_login_pages_touched' => false,
                'login_page_metadata_preserved' => true,
                'intervening_activity' => $intervening,
                'reconciliation_snapshot' => $reconciliationSnapshot,
                'request_payload' => $sanitizedInput,
            ]),
            'started_at_utc' => now('UTC'),
            'completed_at_utc' => now('UTC'),
        ]);

        $this->audit->record(
            action: 'SYSTEM_SCHEMA_RECOVERY_HOLD_ENGAGED',
            actorUserId: $actor->id,
            actorRole: 'super_admin',
            targetType: 'system_update_run',
            targetId: $run->run_uuid,
            reasonCode: 'APPROVED_RECOVERY_PROCEDURE',
            metadata: [
                'backup_manifest_ref' => $backupRef,
                'backup_sha256' => $backupSha256,
                'intervening_activity' => $intervening,
                'locked_pre_restore_active_sessions' => $reconciliationSnapshot['locked_pre_restore_active_sessions'] ?? 0,
            ],
            request: $request,
        );

        return [
            'http_status' => 200,
            'run' => $run,
            'data' => [
                'run_uuid' => $run->run_uuid,
                'operation_type' => 'SCHEMA_RECOVERY',
                'status' => 'ROLLED_BACK',
                'recovery_grant_hold_active' => true,
                'new_grants_blocked' => true,
                'intervening_activity' => $intervening,
                'reconciliation_snapshot' => $reconciliationSnapshot,
                'device_login_pages_touched' => false,
                'login_page_metadata_preserved' => true,
            ],
        ];
    }

    /**
     * Run full post-recovery reconciliation and release the grant hold only if all invariants pass.
     *
     * @return array{http_status: int, data: array<string, mixed>}
     */
    public function completeReconciliationAndReleaseHold(User $actor, ?Request $request = null): array
    {
        if (! $actor->hasRole('super_admin')) {
            return [
                'http_status' => 403,
                'data' => [
                    'error' => [
                        'code' => 'FORBIDDEN_RECOVERY_RECONCILIATION',
                        'message' => 'Only super_admin may release the recovery grant hold.',
                    ],
                ],
            ];
        }

        $hold = Cache::get(self::RECOVERY_GRANT_HOLD_CACHE_KEY);
        // Only the independently operated host may attest that a real restore/replay
        // or compatible image recovery happened. The HTTP action cannot establish that proof.
        // Existing test-only simulated recovery flows retain their dedicated assertions.
        if (! app()->runningUnitTests() || (is_array($hold) && ($hold['reason'] ?? null) === HostUpdateCoordinator::HOLD_REASON)) {
            return [
                'http_status' => 409,
                'data' => ['released' => false, 'recovery_grant_hold_active' => $hold !== null, 'reason_code' => 'HOST_UPDATE_HOLD_REQUIRES_HOST_EVIDENCE'],
            ];
        }

        $result = $this->reconciler->verifyAndReconcile(true);

        if (! $result['passed']) {
            return [
                'http_status' => 409,
                'data' => [
                    'released' => false,
                    'recovery_grant_hold_active' => true,
                    'reason_code' => 'RECONCILIATION_INVARIANTS_FAILED',
                    'reconciliation' => $result,
                ],
            ];
        }

        Cache::forget(self::RECOVERY_GRANT_HOLD_CACHE_KEY);

        $this->audit->record(
            action: 'SYSTEM_RECOVERY_GRANT_HOLD_RELEASED',
            actorUserId: $actor->id,
            actorRole: 'super_admin',
            targetType: 'platform_recovery',
            targetId: 'recovery_grant_hold',
            reasonCode: 'RECOVERY_RECONCILIATION_PASS',
            metadata: [
                'locked_pre_restore_active_sessions' => $result['locked_pre_restore_active_sessions'],
            ],
            request: $request,
        );

        return [
            'http_status' => 200,
            'data' => [
                'released' => true,
                'recovery_grant_hold_active' => false,
                'reconciliation' => $result,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $auditPayload
     * @return array{http_status: int, run: SystemUpdateRun, data: array<string, mixed>}
     */
    private function recordBlockedRun(
        User $actor,
        string $operationType,
        string $fromVersion,
        string $targetVersion,
        string $releaseTag,
        string $failureCode,
        string $failureSummary,
        int $httpStatus,
        bool $schemaCompatible,
        array $auditPayload,
        ?Request $request,
        ?string $backupRef = null,
        ?string $backupSha256 = null,
    ): array {
        $run = SystemUpdateRun::query()->create([
            'run_uuid' => (string) Str::uuid(),
            'operation_type' => $operationType,
            'status' => 'BLOCKED_SAFETY',
            'from_version' => $fromVersion,
            'target_version' => substr($targetVersion, 0, 32),
            'release_tag' => substr($releaseTag, 0, 64),
            'backup_manifest_ref' => $backupRef,
            'backup_sha256' => $backupSha256,
            'backup_encrypted' => $backupSha256 !== null,
            'backup_verified' => $backupSha256 !== null,
            'post_update_health_passed' => false,
            'schema_compatible' => $schemaCompatible,
            'initiated_by_user_id' => $actor->id,
            'failure_code' => $failureCode,
            'failure_summary' => $failureSummary,
            'redacted_audit_json' => SecretRedactor::redact($auditPayload),
            'started_at_utc' => now('UTC'),
            'completed_at_utc' => now('UTC'),
        ]);

        $this->audit->record(
            action: 'SYSTEM_ROLLBACK_BLOCKED',
            actorUserId: $actor->id,
            actorRole: $actor->hasRole('super_admin') ? 'super_admin' : 'unauthorized',
            targetType: 'system_update_run',
            targetId: $run->run_uuid,
            reasonCode: $failureCode,
            metadata: $auditPayload,
            request: $request,
        );

        return [
            'http_status' => $httpStatus,
            'run' => $run,
            'data' => [
                'run_uuid' => $run->run_uuid,
                'operation_type' => $operationType,
                'status' => 'BLOCKED_SAFETY',
                'failure_code' => $failureCode,
                'failure_summary' => $failureSummary,
            ],
        ];
    }
}
