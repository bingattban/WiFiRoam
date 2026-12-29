<?php

declare(strict_types=1);

namespace App\Modules\Operations\Services;

use App\Models\SystemUpdateRun;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Billing\Services\UsageBillingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Durable narrow handoff to the independently provisioned host executor.
 * HTTP never supplies filesystem paths, commands, signing keys or Docker arguments.
 */
final class HostUpdateCoordinator
{
    public const CATALOG = 'wifi_roam:host_updater:catalog';

    public const HOLD_REASON = 'HOST_UPDATE';

    private const LOCK = 'wifi_roam:host_updater:queue';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly BackupAndRecoveryService $backups,
        private readonly UsageBillingService $billing,
        private readonly RecoveryReconciliationService $reconciler,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function catalog(): array
    {
        if (config('cache.default') !== 'database') {
            return [];
        }

        $value = Cache::get(self::CATALOG);

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $catalog
     */
    public function publish(array $catalog): void
    {
        if (config('cache.default') !== 'database') {
            throw new RuntimeException('DURABLE_DATABASE_CACHE_REQUIRED');
        }
        foreach (['active', 'candidate', 'previous'] as $field) {
            $release = $catalog[$field] ?? null;
            if ($release === null && $field !== 'active') {
                continue;
            }
            if (is_array($release) === false || is_string($release['version'] ?? null) === false
                || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[A-Za-z0-9.-]+)?$/D', $release['version']) !== 1
                || strlen($release['version']) > 32
                || is_string($release['source_sha'] ?? null) === false
                || preg_match('/^[a-f0-9]{40}$/D', $release['source_sha']) !== 1
                || is_string($release['artifact_sha256'] ?? null) === false
                || preg_match('/^[a-f0-9]{64}$/D', $release['artifact_sha256']) !== 1) {
                throw new RuntimeException('INVALID_HOST_CATALOG');
            }
        }
        Cache::put(self::CATALOG, $catalog, 180);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{http_status: int, data: array<string, mixed>}
     */
    public function request(User $actor, array $payload, bool $rollback, Request $request): array
    {
        $reject = static fn (string $code, int $status): array => [
            'http_status' => $status, 'data' => ['status' => 'PREFLIGHT_FAILED', 'failure_code' => $code],
        ];
        if ($actor->hasRole('super_admin') === false) {
            return $reject('FORBIDDEN_UPDATER_ACCESS', 403);
        }
        if (($payload['auto_deploy_login_pages'] ?? false) || ($payload['publish_device_pages'] ?? false)
            || ($payload['rollback_router_login_pages'] ?? false) || ($payload['overwrite_device_login_pages'] ?? false)) {
            return $reject('DEVICE_PAGE_MUTATION_FORBIDDEN', 422);
        }
        if ($rollback && ($payload['mode'] ?? '') !== 'IMAGE_ROLLBACK') {
            return $reject('SCHEMA_RECOVERY_REQUIRES_SEPARATE_PROCEDURE', 422);
        }

        $queued = Cache::lock(self::LOCK, 30)->get(function () use ($actor, $payload, $rollback, $request, $reject): array {
            if (SystemUpdateRun::query()->whereIn('status', ['PENDING', 'RUNNING'])->exists()) {
                return $reject('CONCURRENT_UPDATE_LOCKED', 409);
            }
            if (Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY) !== null) {
                return $reject('RECOVERY_GRANT_HOLD_ACTIVE', 409);
            }
            $catalog = $this->catalog();
            $target = $catalog[$rollback ? 'previous' : 'candidate'] ?? null;
            $active = $catalog['active'] ?? null;
            if (is_array($target) === false || is_array($active) === false) {
                return $reject('HOST_EXECUTOR_OR_RELEASE_UNAVAILABLE', 503);
            }
            if (($payload['target_version'] ?? null) !== $target['version']
                || ($payload['source_sha'] ?? null) !== $target['source_sha']
                || ($payload['artifact_sha256'] ?? null) !== $target['artifact_sha256']
                || ($payload['dry_run'] ?? false)) {
                return $reject('HOST_RELEASE_SELECTION_MISMATCH', 422);
            }
            $run = SystemUpdateRun::query()->create([
                'run_uuid' => (string) Str::uuid(), 'operation_type' => $rollback ? 'IMAGE_ROLLBACK' : 'UPDATE',
                'status' => 'PENDING', 'from_version' => $active['version'], 'target_version' => $target['version'],
                'release_tag' => 'v'.$target['version'], 'artifact_sha256' => $target['artifact_sha256'],
                'provenance_issuer' => 'https://github.com/bingattban/WiFiRoam',
                'initiated_by_user_id' => $actor->id, 'started_at_utc' => now('UTC'),
                'redacted_audit_json' => ['source_sha' => $target['source_sha'], 'host_handoff' => true],
            ]);
            $this->audit->record(action: 'HOST_UPDATE_REQUESTED', actorUserId: $actor->id, actorRole: 'super_admin',
                targetType: 'system_update_run', targetId: $run->run_uuid, metadata: ['operation' => $run->operation_type], request: $request);

            return ['http_status' => 202, 'data' => ['run_uuid' => $run->run_uuid, 'status' => 'PENDING', 'target_version' => $run->target_version]];
        });

        return is_array($queued) ? $queued : $reject('CONCURRENT_UPDATE_LOCKED', 409);
    }

    /**
     * @return array<string, mixed>
     */
    public function claim(): array
    {
        return DB::transaction(function (): array {
            if (SystemUpdateRun::query()->where('status', 'RUNNING')->exists()) {
                throw new RuntimeException('INTERRUPTED_HOST_RUN_REQUIRES_REVIEW');
            }
            $run = SystemUpdateRun::query()->where('status', 'PENDING')->orderBy('id')->lockForUpdate()->first();
            if ($run === null) {
                return [];
            }
            $actor = User::query()->find($run->initiated_by_user_id);
            if ($actor === null || $actor->status !== 'ACTIVE' || $actor->hasRole('super_admin') === false) {
                $run->update(['status' => 'PREFLIGHT_FAILED', 'failure_code' => 'HOST_ACTOR_NOT_AUTHORIZED', 'completed_at_utc' => now('UTC')]);

                return [];
            }
            $audit = (array) $run->getAttribute('redacted_audit_json');
            $run->update(['status' => 'RUNNING']);
            Cache::forget(self::CATALOG);

            return [
                'run_uuid' => $run->run_uuid, 'operation' => $run->operation_type,
                'version' => $run->target_version, 'artifact_sha256' => $run->artifact_sha256,
                'source_sha' => $audit['source_sha'] ?? null,
            ];
        });
    }

    public function engage(string $uuid): void
    {
        $this->running($uuid);
        if (Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY) !== null) {
            throw new RuntimeException('RECOVERY_GRANT_HOLD_ACTIVE');
        }
        Cache::forever(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY, [
            'reason' => self::HOLD_REASON, 'run_uuid' => $uuid, 'engaged_at_utc' => now('UTC')->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function backup(string $uuid, string $key): array
    {
        $run = $this->running($uuid);
        $actor = User::query()->findOrFail($run->initiated_by_user_id);
        if ($this->ownsHold($uuid) === false || strlen($key) < 32) {
            throw new RuntimeException('HOST_BACKUP_PREFLIGHT_FAILED');
        }
        // Do not interrupt unresolved RADIUS sessions or lose late accounting at the edge.
        if (DB::table('roaming_sessions')->whereIn('state', ['ACTIVE', 'UNCERTAIN'])->exists()) {
            throw new RuntimeException('UNRESOLVED_SESSIONS_REQUIRE_DRAIN');
        }
        $this->billing->processPendingOutbox();
        if (DB::table('outbox_events')->where('status', 'PENDING')->exists()) {
            throw new RuntimeException('OUTBOX_NOT_DRAINED');
        }
        $snapshot = $this->backups->createBackupSnapshot($actor, 'MANUAL', $key);
        $proof = $this->backups->verifySnapshotIntegrity((int) $snapshot['id'], $actor, $key);
        if (($snapshot['local_status'] ?? null) !== 'VERIFIED' || ($proof['sha256_verified'] ?? false) !== true
            || ($proof['decrypt_and_gzip_verified'] ?? false) !== true) {
            throw new RuntimeException('HOST_BACKUP_VERIFICATION_FAILED');
        }
        $run->update([
            'backup_manifest_ref' => (string) $snapshot['snapshot_uuid'], 'backup_sha256' => $proof['local_sha256'],
            'backup_encrypted' => true, 'backup_verified' => true,
        ]);

        return [
            'snapshot_uuid' => $snapshot['snapshot_uuid'],
            'sha256' => $proof['local_sha256'],
            'checkpoint' => $proof['snapshot_binlog_checkpoint'],
        ];
    }

    /** Record a failed migration without releasing the run or grant hold. */
    public function recordSchemaFailure(string $uuid): void
    {
        $run = $this->running($uuid);
        if ($this->ownsHold($uuid) === false || $run->backup_verified !== true) {
            throw new RuntimeException('HOST_SCHEMA_FAILURE_EVIDENCE_MISSING');
        }

        $run->update([
            'schema_compatible' => false,
            'post_update_health_passed' => false,
            'failure_code' => 'HOST_SCHEMA_RECOVERY_REQUIRED',
            'failure_summary' => 'Schema may have changed. Retain the verified backup, intervening events and grant hold pending reviewed recovery.',
        ]);
        $this->audit->record(action: 'HOST_SCHEMA_RECOVERY_REQUIRED', actorUserId: (int) $run->initiated_by_user_id,
            actorRole: 'super_admin', targetType: 'system_update_run', targetId: $uuid);
    }

    /**
     * @param  array<string, mixed>  $proof
     */
    public function finish(string $uuid, array $proof): void
    {
        $run = $this->running($uuid);
        if ($run->failure_code === 'HOST_SCHEMA_RECOVERY_REQUIRED') {
            throw new RuntimeException('HOST_SCHEMA_RECOVERY_REQUIRES_SEPARATE_PROCEDURE');
        }
        $result = $proof['result'] ?? null;
        if (in_array($result, ['SUCCEEDED', 'ROLLED_BACK', 'FAILED'], true) === false) {
            throw new RuntimeException('INVALID_HOST_RESULT');
        }
        $healthy = ($proof['healthy'] ?? false) === true;
        $safe = ($proof['safe_to_release'] ?? false) === true;
        if ($result !== 'FAILED' && ($run->backup_verified !== true || $healthy === false || $safe === false || $this->ownsHold($uuid) === false)) {
            throw new RuntimeException('HOST_COMPLETION_EVIDENCE_MISSING');
        }
        if ($safe && $healthy && $this->ownsHold($uuid)) {
            if (($this->reconciler->verifyAndReconcile(false)['passed'] ?? false) !== true) {
                throw new RuntimeException('HOST_RECONCILIATION_FAILED');
            }
        }
        $run->update([
            'status' => $result, 'post_update_health_passed' => $healthy, 'completed_at_utc' => now('UTC'),
            'failure_code' => $result === 'FAILED' ? 'HOST_UPDATE_FAILED' : null,
            'failure_summary' => $result === 'FAILED' ? 'Host execution stopped; inspect protected host evidence.' : null,
            'redacted_audit_json' => array_merge((array) $run->redacted_audit_json, ['host_receipt' => $proof]),
        ]);
        $this->audit->record(action: 'HOST_UPDATE_RESULT', actorUserId: (int) $run->initiated_by_user_id,
            actorRole: 'super_admin', targetType: 'system_update_run', targetId: $uuid, reasonCode: (string) $result);
        if ($safe && $healthy && $this->ownsHold($uuid)) {
            Cache::forget(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY);
        }
    }

    private function running(string $uuid): SystemUpdateRun
    {
        return SystemUpdateRun::query()->where('run_uuid', $uuid)->where('status', 'RUNNING')->firstOrFail();
    }

    private function ownsHold(string $uuid): bool
    {
        $hold = Cache::get(RollbackRecoveryService::RECOVERY_GRANT_HOLD_CACHE_KEY);

        return is_array($hold) && ($hold['reason'] ?? null) === self::HOLD_REASON && ($hold['run_uuid'] ?? null) === $uuid;
    }
}
