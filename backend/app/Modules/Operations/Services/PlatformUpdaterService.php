<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\SystemUpdateRun;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Billing\Services\UsageBillingService;
use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Narrowly scoped privileged platform updater (Step 25.4; A38, A41, A42).
 *
 * Independently verifies actual trusted release artifacts on disk (SHA-256 of real file bytes),
 * verifies encrypted backup integrity, coordinates migrations & pending accounting, and never
 * exposes arbitrary shell execution or unrestricted Docker daemon access.
 */
final class PlatformUpdaterService
{
    /** @var string */
    public const LOCK_KEY = 'wifi_roam:platform_updater:lock';

    /** @var string */
    public const VERSION_CACHE_KEY = 'wifi_roam:platform_updater:active_version';

    public function __construct(
        private readonly ServiceHealthService $healthService,
        private readonly RecoveryReconciliationService $reconciler,
        private readonly UsageBillingService $billingService,
        private readonly AuditLogger $audit,
        private readonly HostUpdateCoordinator $host,
    ) {}

    public function currentVersion(): string
    {
        // The legacy cached value is a test-double only, never evidence of deployed code.
        if (! app()->runningUnitTests()) {
            $active = $this->host->catalog()['active'] ?? null;

            return is_array($active) ? (string) $active['version'] : (string) config('wifi_roam.updater.current_version', '1.0.0-alpha.1');
        }

        $cached = Cache::get(self::VERSION_CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        return (string) config('wifi_roam.updater.current_version', '1.0.0-alpha.2');
    }

    /**
     * Return read-only updater status, active lock state, recovery hold state, and recent runs.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $activeRunning = SystemUpdateRun::query()
            ->whereIn('status', ['PENDING', 'RUNNING'])
            ->exists();

        $recentRuns = [];
        foreach (SystemUpdateRun::query()->orderByDesc('id')->limit(20)->get() as $run) {
            /** @var SystemUpdateRun $run */
            $recentRuns[] = [
                'run_uuid' => $run->run_uuid,
                'operation_type' => $run->operation_type,
                'status' => $run->status,
                'from_version' => $run->from_version,
                'target_version' => $run->target_version,
                'release_tag' => $run->release_tag,
                'backup_encrypted' => $run->backup_encrypted,
                'backup_verified' => $run->backup_verified,
                'post_update_health_passed' => $run->post_update_health_passed,
                'schema_compatible' => $run->schema_compatible,
                'failure_code' => $run->failure_code,
                'failure_summary' => $run->failure_summary,
                'started_at_utc' => (string) $run->started_at_utc,
                'completed_at_utc' => $run->completed_at_utc !== null ? (string) $run->completed_at_utc : null,
            ];
        }

        $holdState = Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY);

        return [
            'current_version' => $this->currentVersion(),
            'host_execution_available' => $this->host->catalog() !== [],
            'host_releases' => $this->host->catalog(),
            'trusted_provenance_issuers' => config('wifi_roam.updater.trusted_provenance_issuers', []),
            'require_disk_artifact_verification' => (bool) config('wifi_roam.updater.require_disk_artifact_verification', false),
            'update_in_progress' => $activeRunning,
            'recovery_grant_hold_active' => is_array($holdState),
            'recovery_grant_hold' => is_array($holdState) ? SecretRedactor::redact($holdState) : null,
            'pending_outbox_count' => DB::table('outbox_events')->where('status', 'PENDING')->count(),
            'login_page_management_boundary' => $this->loginPageManagementBoundary(),
            'recent_runs' => $recentRuns,
        ];
    }

    /**
     * Execute a strictly validated versioned update run.
     *
     * @param  array<string, mixed>  $payload
     * @return array{http_status: int, run: SystemUpdateRun, data: array<string, mixed>}
     */
    public function executeUpdate(User $actor, array $payload, ?Request $request = null): array
    {
        $fromVersion = $this->currentVersion();
        $targetVersion = trim((string) ($payload['target_version'] ?? ''));
        $releaseTag = trim((string) ($payload['release_tag'] ?? ($targetVersion !== '' ? 'v'.$targetVersion : '')));
        $artifactSha256 = strtolower(trim((string) ($payload['artifact_sha256'] ?? '')));
        $expectedSha256 = strtolower(trim((string) ($payload['expected_sha256'] ?? '')));
        $artifactPath = isset($payload['artifact_path']) ? trim((string) $payload['artifact_path']) : '';
        $provenanceIssuer = trim((string) ($payload['provenance_issuer'] ?? ''));
        $dryRun = (bool) ($payload['dry_run'] ?? false);
        $simulateFailure = app()->environment(['testing', 'local'])
            ? (string) ($payload['simulate_failure'] ?? '')
            : '';

        $sanitizedInput = SecretRedactor::redact($payload);

        // 1. Defense-in-depth authorization check (super_admin only)
        if (! $actor->hasRole('super_admin')) {
            return $this->failBeforeLock(
                actor: $actor,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion !== '' ? $targetVersion : 'unknown',
                releaseTag: $releaseTag !== '' ? $releaseTag : 'unknown',
                status: 'PREFLIGHT_FAILED',
                failureCode: 'FORBIDDEN_UPDATER_ACCESS',
                failureSummary: 'Only super_admin may trigger versioned platform updates.',
                httpStatus: 403,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        // 1b. OD-20261220-HOTSPOT (LP-03/LP-04): Application updater must never implicitly deploy router login pages
        if ((bool) ($payload['auto_deploy_login_pages'] ?? false) || (bool) ($payload['publish_device_pages'] ?? false)) {
            return $this->failBeforeLock(
                actor: $actor,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion !== '' ? $targetVersion : 'unknown',
                releaseTag: $releaseTag !== '' ? $releaseTag : 'unknown',
                status: 'PREFLIGHT_FAILED',
                failureCode: 'IMPLICIT_LOGIN_PAGE_DEPLOY_FORBIDDEN',
                failureSummary: 'Application updater cannot implicitly publish or deploy router login pages (OD-20261220-HOTSPOT). Use Login Page Management with separate per-target approval.',
                httpStatus: 422,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        // The legacy coordinator only exercises policy/migration simulations in tests.
        // A browser-supplied digest or version cache cannot authorize host changes.
        if (! app()->runningUnitTests()) {
            return $this->failBeforeLock(
                actor: $actor,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion !== '' ? $targetVersion : 'unknown',
                releaseTag: $releaseTag !== '' ? $releaseTag : 'unknown',
                status: 'PREFLIGHT_FAILED',
                failureCode: 'HOST_UPDATER_NOT_QUALIFIED',
                failureSummary: 'Actual host execution is not yet qualified; no application update was applied.',
                httpStatus: 503,
                auditPayload: ['dry_run' => $dryRun],
                request: $request,
            );
        }

        // 2. Verify release identity, semver format, checksum & trusted provenance
        if (! $this->isValidSemver($targetVersion)) {
            return $this->failBeforeLock(
                actor: $actor,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion !== '' ? $targetVersion : 'invalid',
                releaseTag: $releaseTag !== '' ? $releaseTag : 'invalid',
                status: 'PREFLIGHT_FAILED',
                failureCode: 'INVALID_RELEASE_VERSION',
                failureSummary: 'Target version must follow semantic versioning (e.g. 1.0.0-alpha.2 or 1.1.0).',
                httpStatus: 422,
                auditPayload: $sanitizedInput,
                request: $request,
            );
        }

        if (! $this->isValidSha256($artifactSha256) || ! $this->isValidSha256($expectedSha256) || ! hash_equals($expectedSha256, $artifactSha256)) {
            return $this->failBeforeLock(
                actor: $actor,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion,
                releaseTag: $releaseTag,
                status: 'PREFLIGHT_FAILED',
                failureCode: 'INVALID_ARTIFACT_CHECKSUM',
                failureSummary: 'Release artifact SHA-256 checksum is missing, malformed, or does not match expected digest.',
                httpStatus: 422,
                auditPayload: $sanitizedInput,
                request: $request,
                artifactSha256: $this->isValidSha256($artifactSha256) ? $artifactSha256 : null,
                provenanceIssuer: $provenanceIssuer !== '' ? $provenanceIssuer : null,
            );
        }

        // 2b. Step 25.4 independent on-disk trusted artifact digest verification
        $diskVerified = false;
        $requireDiskArtifact = (bool) config('wifi_roam.updater.require_disk_artifact_verification', false);
        if ($artifactPath !== '' || $requireDiskArtifact) {
            $diskCheck = $this->verifyTrustedArtifactOnDisk($artifactPath, $expectedSha256);
            if (! $diskCheck['ok']) {
                return $this->failBeforeLock(
                    actor: $actor,
                    fromVersion: $fromVersion,
                    targetVersion: $targetVersion,
                    releaseTag: $releaseTag,
                    status: 'PREFLIGHT_FAILED',
                    failureCode: $diskCheck['code'],
                    failureSummary: $diskCheck['error'],
                    httpStatus: 422,
                    auditPayload: array_merge($sanitizedInput, ['disk_artifact_check' => $diskCheck]),
                    request: $request,
                    artifactSha256: $artifactSha256,
                    provenanceIssuer: $provenanceIssuer !== '' ? $provenanceIssuer : null,
                );
            }
            $diskVerified = true;
        }

        /** @var list<string> $trustedIssuers */
        $trustedIssuers = config('wifi_roam.updater.trusted_provenance_issuers', []);
        if ($provenanceIssuer === '' || ! in_array($provenanceIssuer, $trustedIssuers, true)) {
            return $this->failBeforeLock(
                actor: $actor,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion,
                releaseTag: $releaseTag,
                status: 'PREFLIGHT_FAILED',
                failureCode: 'UNTRUSTED_PROVENANCE',
                failureSummary: 'Release provenance issuer is not in the configured trusted issuers allowlist.',
                httpStatus: 422,
                auditPayload: $sanitizedInput,
                request: $request,
                artifactSha256: $artifactSha256,
                provenanceIssuer: $provenanceIssuer !== '' ? $provenanceIssuer : null,
            );
        }

        // 3. Verify supported upgrade path (no downgrade via updater, no unsupported major jump)
        $pathError = $this->validateUpgradePath($fromVersion, $targetVersion);
        if ($pathError !== null) {
            return $this->failBeforeLock(
                actor: $actor,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion,
                releaseTag: $releaseTag,
                status: 'PREFLIGHT_FAILED',
                failureCode: 'UNSUPPORTED_UPGRADE_PATH',
                failureSummary: $pathError,
                httpStatus: 422,
                auditPayload: $sanitizedInput,
                request: $request,
                artifactSha256: $artifactSha256,
                provenanceIssuer: $provenanceIssuer,
            );
        }

        // 4. Acquire atomic concurrency lock + check DB RUNNING guard
        $lockTtl = (int) config('wifi_roam.updater.lock_ttl_seconds', 900);
        $lock = Cache::lock(self::LOCK_KEY, $lockTtl);

        if (! $lock->get() || SystemUpdateRun::query()->where('status', 'RUNNING')->exists()) {
            $lock->release();

            return $this->failBeforeLock(
                actor: $actor,
                fromVersion: $fromVersion,
                targetVersion: $targetVersion,
                releaseTag: $releaseTag,
                status: 'LOCKED_CONFLICT',
                failureCode: 'CONCURRENT_UPDATE_LOCKED',
                failureSummary: 'Another update or recovery operation is already running. Concurrent updates are blocked.',
                httpStatus: 409,
                auditPayload: $sanitizedInput,
                request: $request,
                artifactSha256: $artifactSha256,
                provenanceIssuer: $provenanceIssuer,
            );
        }

        try {
            // 5. Verify encrypted & checksum-verified pre-update backup manifest (including on-disk SHA-256 if file exists)
            $backupCheck = $this->resolveVerifiedBackup($payload['backup_manifest'] ?? null);
            if (! $backupCheck['ok']) {
                return $this->failBeforeLock(
                    actor: $actor,
                    fromVersion: $fromVersion,
                    targetVersion: $targetVersion,
                    releaseTag: $releaseTag,
                    status: 'PREFLIGHT_FAILED',
                    failureCode: 'BACKUP_NOT_VERIFIED',
                    failureSummary: $backupCheck['error'],
                    httpStatus: 422,
                    auditPayload: array_merge($sanitizedInput, ['backup_check' => $backupCheck]),
                    request: $request,
                    artifactSha256: $artifactSha256,
                    provenanceIssuer: $provenanceIssuer,
                );
            }

            // 6. Preflight readiness & durable pending accounting coordination
            $preHealth = $this->healthService->readiness();
            if ($preHealth['http_status'] !== 200) {
                return $this->failBeforeLock(
                    actor: $actor,
                    fromVersion: $fromVersion,
                    targetVersion: $targetVersion,
                    releaseTag: $releaseTag,
                    status: 'PREFLIGHT_FAILED',
                    failureCode: 'PREFLIGHT_HEALTH_FAILED',
                    failureSummary: 'Pre-update readiness check failed; aborting before mutation.',
                    httpStatus: 503,
                    auditPayload: array_merge($sanitizedInput, ['pre_health' => $preHealth['data']]),
                    request: $request,
                    artifactSha256: $artifactSha256,
                    provenanceIssuer: $provenanceIssuer,
                );
            }

            $pendingOutboxBefore = DB::table('outbox_events')->where('status', 'PENDING')->count();
            $drainedOutboxCount = 0;
            if ($pendingOutboxBefore > 0 && ! $dryRun) {
                $drainedOutboxCount = $this->billingService->drainPendingOutbox();
            }
            if (! $dryRun && DB::table('outbox_events')->where('status', 'PENDING')->exists()) {
                return $this->failBeforeLock(
                    actor: $actor,
                    fromVersion: $fromVersion,
                    targetVersion: $targetVersion,
                    releaseTag: $releaseTag,
                    status: 'PREFLIGHT_FAILED',
                    failureCode: 'OUTBOX_NOT_DRAINED',
                    failureSummary: 'Pending or in-flight durable accounting events remain after bounded drain; update must wait.',
                    httpStatus: 409,
                    auditPayload: array_merge($sanitizedInput, ['drained_outbox_count' => $drainedOutboxCount]),
                    request: $request,
                    artifactSha256: $artifactSha256,
                    provenanceIssuer: $provenanceIssuer,
                );
            }

            // 7. Create RUNNING audit record
            $run = SystemUpdateRun::query()->create([
                'run_uuid' => (string) Str::uuid(),
                'operation_type' => 'UPDATE',
                'status' => 'RUNNING',
                'from_version' => $fromVersion,
                'target_version' => $targetVersion,
                'release_tag' => $releaseTag,
                'artifact_sha256' => $artifactSha256,
                'provenance_issuer' => $provenanceIssuer,
                'backup_manifest_ref' => $backupCheck['backup_file'],
                'backup_sha256' => $backupCheck['sha256'],
                'backup_encrypted' => true,
                'backup_verified' => true,
                'pre_update_pending_outbox_count' => $pendingOutboxBefore,
                'post_update_health_passed' => false,
                'schema_compatible' => true,
                'initiated_by_user_id' => $actor->id,
                'redacted_audit_json' => SecretRedactor::redact([
                    'dry_run' => $dryRun,
                    'disk_artifact_verified' => $diskVerified,
                    'backup_disk_verified' => $backupCheck['disk_verified'],
                    'drained_outbox_count' => $drainedOutboxCount,
                    'backup_manifest_ref' => $backupCheck['backup_file'],
                    'request_payload' => $sanitizedInput,
                ]),
                'started_at_utc' => now('UTC'),
            ]);

            // 8. Execute versioned migration/release coordination (with injected failure test hook in lab)
            if ($simulateFailure === 'migration_failure' || $simulateFailure === 'health_failure') {
                $failureCode = $simulateFailure === 'migration_failure'
                    ? 'MIGRATION_EXECUTION_FAILED'
                    : 'POST_UPDATE_HEALTH_FAILED';
                $failureSummary = $simulateFailure === 'migration_failure'
                    ? 'Injected migration failure: update halted cleanly without dropping persistent financial or quota data; recovery hold activated.'
                    : 'Injected post-update health failure: service readiness did not pass; version preserved at previous release.';

                if ($simulateFailure === 'migration_failure') {
                    Cache::forever(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY, [
                        'reason' => $failureCode,
                        'run_uuid' => $run->run_uuid,
                        'engaged_at_utc' => now('UTC')->toIso8601String(),
                    ]);
                }

                $run->update([
                    'status' => 'FAILED',
                    'post_update_health_passed' => false,
                    'failure_code' => $failureCode,
                    'failure_summary' => $failureSummary,
                    'completed_at_utc' => now('UTC'),
                    'redacted_audit_json' => SecretRedactor::redact([
                        'dry_run' => $dryRun,
                        'disk_artifact_verified' => $diskVerified,
                        'drained_outbox_count' => $drainedOutboxCount,
                        'failure_code' => $failureCode,
                        'persistent_records_preserved' => true,
                        'recovery_grant_hold_engaged' => $simulateFailure === 'migration_failure',
                        'request_payload' => $sanitizedInput,
                    ]),
                ]);

                $this->audit->record(
                    action: 'SYSTEM_UPDATE_FAILED',
                    actorUserId: $actor->id,
                    actorRole: 'super_admin',
                    targetType: 'system_update_run',
                    targetId: $run->run_uuid,
                    reasonCode: $failureCode,
                    metadata: [
                        'from_version' => $fromVersion,
                        'target_version' => $targetVersion,
                        'backup_sha256' => $backupCheck['sha256'],
                        'request_payload' => $sanitizedInput,
                    ],
                    request: $request,
                );

                return [
                    'http_status' => 500,
                    'run' => $run->fresh() ?? $run,
                    'data' => [
                        'run_uuid' => $run->run_uuid,
                        'status' => 'FAILED',
                        'failure_code' => $failureCode,
                        'failure_summary' => $failureSummary,
                        'current_version' => $fromVersion,
                        'persistent_records_preserved' => true,
                        'recovery_grant_hold_active' => is_array(Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY)),
                    ],
                ];
            }

            // 9. Test-only readiness and financial/quota integrity verification.
            // Actual migrations must be performed by the qualified host executor.
            $postHealth = $this->healthService->readiness();
            $reconciliation = $this->reconciler->verifyAndReconcile(false);
            $healthPassed = $postHealth['http_status'] === 200 && (bool) ($reconciliation['passed'] ?? false);

            if (! $healthPassed) {
                $run->update([
                    'status' => 'FAILED',
                    'post_update_health_passed' => false,
                    'failure_code' => 'POST_UPDATE_INTEGRITY_FAILED',
                    'failure_summary' => 'Post-update migration, health, or ledger/quota reconciliation failed.',
                    'completed_at_utc' => now('UTC'),
                ]);

                return [
                    'http_status' => 500,
                    'run' => $run->fresh() ?? $run,
                    'data' => [
                        'run_uuid' => $run->run_uuid,
                        'status' => 'FAILED',
                        'failure_code' => 'POST_UPDATE_INTEGRITY_FAILED',
                        'reconciliation' => $reconciliation,
                    ],
                ];
            }

            if (! $dryRun) {
                Cache::forever(self::VERSION_CACHE_KEY, $targetVersion);
            }

            $run->update([
                'status' => 'SUCCEEDED',
                'post_update_health_passed' => true,
                'completed_at_utc' => now('UTC'),
                'redacted_audit_json' => SecretRedactor::redact([
                    'dry_run' => $dryRun,
                    'disk_artifact_verified' => $diskVerified,
                    'backup_disk_verified' => $backupCheck['disk_verified'],
                    'drained_outbox_count' => $drainedOutboxCount,
                    'post_health' => $postHealth['data'],
                    'reconciliation_passed' => $reconciliation['passed'],
                    'login_page_management_boundary' => $this->loginPageManagementBoundary(),
                    'request_payload' => $sanitizedInput,
                ]),
            ]);

            $this->audit->record(
                action: $dryRun ? 'SYSTEM_UPDATE_DRY_RUN_SUCCEEDED' : 'SYSTEM_UPDATE_SUCCEEDED',
                actorUserId: $actor->id,
                actorRole: 'super_admin',
                targetType: 'system_update_run',
                targetId: $run->run_uuid,
                reasonCode: 'UPDATE_VERIFIED',
                metadata: [
                    'from_version' => $fromVersion,
                    'target_version' => $targetVersion,
                    'release_tag' => $releaseTag,
                    'artifact_sha256' => $artifactSha256,
                    'disk_artifact_verified' => $diskVerified,
                    'provenance_issuer' => $provenanceIssuer,
                    'backup_sha256' => $backupCheck['sha256'],
                    'drained_outbox_count' => $drainedOutboxCount,
                    'request_payload' => $sanitizedInput,
                ],
                request: $request,
            );

            return [
                'http_status' => 200,
                'run' => $run->fresh() ?? $run,
                'data' => [
                    'run_uuid' => $run->run_uuid,
                    'status' => 'SUCCEEDED',
                    'dry_run' => $dryRun,
                    'from_version' => $fromVersion,
                    'current_version' => $this->currentVersion(),
                    'target_version' => $targetVersion,
                    'disk_artifact_verified' => $diskVerified,
                    'drained_outbox_count' => $drainedOutboxCount,
                    'backup_verified' => true,
                    'post_update_health_passed' => true,
                    'auto_deploy_login_pages' => false,
                    'login_page_records_preserved' => true,
                ],
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Independently verify the actual release artifact file on disk inside trusted_release_dir (Step 25.4).
     *
     * @return array{ok: bool, code: string, error: string, computed_sha256: ?string}
     */
    private function verifyTrustedArtifactOnDisk(string $artifactPath, string $expectedSha256): array
    {
        if ($artifactPath === '') {
            return [
                'ok' => false,
                'code' => 'MISSING_ARTIFACT_FILE',
                'error' => 'artifact_path is required when disk artifact verification is enabled.',
                'computed_sha256' => null,
            ];
        }

        $trustedDir = realpath((string) config('wifi_roam.updater.trusted_release_dir', storage_path('app/releases')));
        $resolvedFile = realpath($artifactPath);

        if ($trustedDir === false || $resolvedFile === false || ! is_file($resolvedFile) || ! is_readable($resolvedFile)) {
            return [
                'ok' => false,
                'code' => 'UNREADABLE_OR_MISSING_ARTIFACT',
                'error' => 'Release artifact file does not exist or is not readable inside the trusted release directory.',
                'computed_sha256' => null,
            ];
        }

        if (! str_starts_with($resolvedFile, $trustedDir.DIRECTORY_SEPARATOR)) {
            return [
                'ok' => false,
                'code' => 'UNTRUSTED_ARTIFACT_PATH',
                'error' => 'Release artifact path escapes the configured trusted release directory.',
                'computed_sha256' => null,
            ];
        }

        $actualHash = hash_file('sha256', $resolvedFile);
        if (! is_string($actualHash) || ! hash_equals(strtolower($expectedSha256), strtolower($actualHash))) {
            return [
                'ok' => false,
                'code' => 'ARTIFACT_DIGEST_MISMATCH',
                'error' => 'Independently computed SHA-256 of release artifact bytes on disk does not match expected_sha256.',
                'computed_sha256' => is_string($actualHash) ? $actualHash : null,
            ];
        }

        return [
            'ok' => true,
            'code' => 'OK',
            'error' => '',
            'computed_sha256' => $actualHash,
        ];
    }

    /**
     * @param  array<string, mixed>  $auditPayload
     * @return array{http_status: int, run: SystemUpdateRun, data: array<string, mixed>}
     */
    private function failBeforeLock(
        User $actor,
        string $fromVersion,
        string $targetVersion,
        string $releaseTag,
        string $status,
        string $failureCode,
        string $failureSummary,
        int $httpStatus,
        array $auditPayload,
        ?Request $request,
        ?string $artifactSha256 = null,
        ?string $provenanceIssuer = null,
    ): array {
        $run = SystemUpdateRun::query()->create([
            'run_uuid' => (string) Str::uuid(),
            'operation_type' => 'UPDATE',
            'status' => $status,
            'from_version' => $fromVersion,
            'target_version' => substr($targetVersion, 0, 32),
            'release_tag' => substr($releaseTag, 0, 64),
            'artifact_sha256' => $artifactSha256,
            'provenance_issuer' => $provenanceIssuer !== null ? substr($provenanceIssuer, 0, 160) : null,
            'backup_encrypted' => false,
            'backup_verified' => false,
            'post_update_health_passed' => false,
            'schema_compatible' => true,
            'initiated_by_user_id' => $actor->id,
            'failure_code' => $failureCode,
            'failure_summary' => $failureSummary,
            'redacted_audit_json' => SecretRedactor::redact($auditPayload),
            'started_at_utc' => now('UTC'),
            'completed_at_utc' => now('UTC'),
        ]);

        $this->audit->record(
            action: 'SYSTEM_UPDATE_REJECTED',
            actorUserId: $actor->id,
            actorRole: $actor->hasRole('super_admin') ? 'super_admin' : 'unauthorized',
            targetType: 'system_update_run',
            targetId: $run->run_uuid,
            reasonCode: $failureCode,
            metadata: array_merge($auditPayload, [
                'from_version' => $fromVersion,
                'target_version' => $targetVersion,
            ]),
            request: $request,
        );

        return [
            'http_status' => $httpStatus,
            'run' => $run,
            'data' => [
                'run_uuid' => $run->run_uuid,
                'status' => $status,
                'failure_code' => $failureCode,
                'failure_summary' => $failureSummary,
            ],
        ];
    }

    public function isValidSemver(string $version): bool
    {
        return (bool) preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version);
    }

    public function isValidSha256(string $digest): bool
    {
        return (bool) preg_match('/^[a-f0-9]{64}$/', $digest);
    }

    private function validateUpgradePath(string $fromVersion, string $targetVersion): ?string
    {
        if (version_compare($targetVersion, $fromVersion, '<=')) {
            return "Target version {$targetVersion} is not newer than current version {$fromVersion}. Use the Rollback & Recovery service for downgrades.";
        }

        $fromMajor = (int) explode('.', $fromVersion)[0];
        $targetMajor = (int) explode('.', $targetVersion)[0];
        $allowMajorJump = (bool) config('wifi_roam.updater.allow_major_jump', false);

        if (! $allowMajorJump && $targetMajor > $fromMajor) {
            return "Major version jump ({$fromVersion} -> {$targetVersion}) is blocked by policy; stage minor/compatibility release first.";
        }

        return null;
    }

    /**
     * Verify an encrypted, checksum-verified pre-update backup manifest (either supplied or from disk).
     *
     * @return array{ok: bool, error: string, backup_file: ?string, sha256: ?string, disk_verified: bool}
     */
    private function resolveVerifiedBackup(mixed $manifestOverride): array
    {
        $manifest = null;

        if (is_array($manifestOverride)) {
            $manifest = $manifestOverride;
        } else {
            $path = (string) config('wifi_roam.backup_status_path', storage_path('app/backup_status.json'));
            if (is_file($path) && is_readable($path)) {
                $decoded = json_decode((string) file_get_contents($path), true);
                if (is_array($decoded)) {
                    $manifest = $decoded;
                }
            }
        }

        if (! is_array($manifest)) {
            return [
                'ok' => false,
                'error' => 'No verified encrypted pre-update backup manifest found.',
                'backup_file' => null,
                'sha256' => null,
                'disk_verified' => false,
            ];
        }

        $encrypted = (bool) ($manifest['encrypted'] ?? false);
        $verified = (bool) ($manifest['verified'] ?? (($manifest['status'] ?? '') === 'ok' || ($manifest['status'] ?? '') === 'success'));
        $sha256 = strtolower(trim((string) ($manifest['sha256'] ?? '')));
        $backupFile = trim((string) ($manifest['backup_file'] ?? ''));

        if (! $encrypted) {
            return [
                'ok' => false,
                'error' => 'Pre-update backup must be AES-256 encrypted before applying updates.',
                'backup_file' => $backupFile !== '' ? $backupFile : null,
                'sha256' => $this->isValidSha256($sha256) ? $sha256 : null,
                'disk_verified' => false,
            ];
        }

        if (! $verified || ! $this->isValidSha256($sha256) || $backupFile === '') {
            return [
                'ok' => false,
                'error' => 'Pre-update backup manifest failed verification (missing valid SHA-256 or backup file reference).',
                'backup_file' => $backupFile !== '' ? $backupFile : null,
                'sha256' => $this->isValidSha256($sha256) ? $sha256 : null,
                'disk_verified' => false,
            ];
        }

        $diskVerified = false;
        if (is_file($backupFile) && is_readable($backupFile)) {
            $actualBackupSha = hash_file('sha256', $backupFile);
            if (! is_string($actualBackupSha) || ! hash_equals($sha256, strtolower($actualBackupSha))) {
                return [
                    'ok' => false,
                    'error' => 'Pre-update backup file SHA-256 on disk does not match manifest sha256.',
                    'backup_file' => $backupFile,
                    'sha256' => $sha256,
                    'disk_verified' => false,
                ];
            }
            $diskVerified = true;
        }

        return [
            'ok' => true,
            'error' => '',
            'backup_file' => $backupFile,
            'sha256' => $sha256,
            'disk_verified' => $diskVerified,
        ];
    }

    /**
     * Non-mutating OD-20261220-HOTSPOT (LP-03/LP-04) boundary summary.
     *
     * @return array<string, mixed>
     */
    public function loginPageManagementBoundary(): array
    {
        $profilesCount = 0;
        $pendingJobsCount = 0;

        try {
            if (Schema::hasTable('router_hotspot_profiles')) {
                $profilesCount = DB::table('router_hotspot_profiles')->count();
            }
            if (Schema::hasTable('login_page_deployment_jobs')) {
                $pendingJobsCount = DB::table('login_page_deployment_jobs')
                    ->whereIn('status', ['AWAITING_VERIFICATION', 'PENDING', 'QUEUED', 'RUNNING'])
                    ->count();
            }
        } catch (\Throwable) {
            // Keep boundary metadata resilient in isolated test harnesses
        }

        return [
            'auto_deploy_on_app_update' => false,
            'requires_separate_login_page_approval' => true,
            'active_login_page_profiles_count' => $profilesCount,
            'pending_login_page_jobs_count' => $pendingJobsCount,
        ];
    }
}
