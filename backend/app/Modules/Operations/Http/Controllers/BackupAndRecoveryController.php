<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Operations\Services\BackupAndRecoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

final class BackupAndRecoveryController extends Controller
{
    public function __construct(private readonly BackupAndRecoveryService $service) {}

    public function status(Request $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        return ApiResponse::ok($this->service->getStatus(), 200, $request);
    }

    public function updatePolicy(Request $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validated = $request->validate([
            'auto_enabled' => ['sometimes', 'boolean'],
            'interval_hours' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'max_retained_snapshots' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'binlog_shipping_interval_minutes' => ['sometimes', 'integer', 'min:1', 'max:15'],
            'naming_timezone' => ['sometimes', 'string', 'max:64'],
        ]);

        try {
            $policy = $this->service->updatePolicy($validated, $actor);

            return ApiResponse::ok($policy, 200, $request);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return ApiResponse::error('BACKUP_POLICY_INVALID', $e->getMessage(), 422, [], $request);
        }
    }

    public function initiateGoogleDriveOAuth(Request $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        try {
            return ApiResponse::ok($this->service->initiateGoogleDriveOAuth($actor), 200, $request);
        } catch (RuntimeException $e) {
            return ApiResponse::error('GDRIVE_OAUTH_INIT_FAILED', $e->getMessage(), 422, [], $request);
        }
    }

    public function completeGoogleDriveOAuth(Request $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:2048'],
            'state' => ['required', 'string', 'max:256'],
            'folder_id' => ['nullable', 'string', 'max:191'],
        ]);

        try {
            $result = $this->service->completeGoogleDriveOAuth(
                (string) $validated['code'],
                (string) $validated['state'],
                $actor,
                isset($validated['folder_id']) ? (string) $validated['folder_id'] : null
            );

            return ApiResponse::ok($result, 200, $request);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return ApiResponse::error('GDRIVE_OAUTH_COMPLETE_FAILED', $e->getMessage(), 422, [], $request);
        }
    }

    public function disconnectGoogleDrive(Request $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        try {
            return ApiResponse::ok($this->service->disconnectGoogleDrive($actor), 200, $request);
        } catch (RuntimeException $e) {
            return ApiResponse::error('GDRIVE_DISCONNECT_FAILED', $e->getMessage(), 422, [], $request);
        }
    }

    public function refreshGoogleDriveQuota(Request $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        try {
            return ApiResponse::ok($this->service->refreshGoogleDriveQuota($actor), 200, $request);
        } catch (RuntimeException $e) {
            return ApiResponse::error('GDRIVE_QUOTA_FAILED', $e->getMessage(), 422, [], $request);
        }
    }

    public function triggerBackup(Request $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        try {
            $snapshot = $this->service->createBackupSnapshot($actor, 'MANUAL');

            return ApiResponse::ok($snapshot, 201, $request);
        } catch (RuntimeException $e) {
            return ApiResponse::error('BACKUP_EXECUTION_FAILED', $e->getMessage(), 422, [], $request);
        }
    }

    public function shipBinlog(Request $request): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        try {
            $checkpoint = $this->service->shipBinlogCheckpoint($actor);

            return ApiResponse::ok($checkpoint, 201, $request);
        } catch (RuntimeException $e) {
            return ApiResponse::error('BINLOG_SHIP_FAILED', $e->getMessage(), 422, [], $request);
        }
    }

    public function verifySnapshot(Request $request, int $snapshotId): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        try {
            return ApiResponse::ok($this->service->verifySnapshotIntegrity($snapshotId, $actor), 200, $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('SNAPSHOT_NOT_FOUND', $e->getMessage(), 404, [], $request);
        } catch (RuntimeException $e) {
            return ApiResponse::error('SNAPSHOT_VERIFY_FAILED', $e->getMessage(), 422, [], $request);
        }
    }

    public function runRecoveryDrill(Request $request, int $snapshotId): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        try {
            return ApiResponse::ok($this->service->runIsolatedRecoveryDrill($snapshotId, $actor), 201, $request);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('SNAPSHOT_NOT_FOUND', $e->getMessage(), 404, [], $request);
        } catch (RuntimeException $e) {
            return ApiResponse::error('RECOVERY_DRILL_FAILED', $e->getMessage(), 422, [], $request);
        }
    }

    private function requireAdmin(Request $request): User|JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            return ApiResponse::error('FORBIDDEN_ADMIN_REQUIRED', 'Super Admin or Network Operations role required for Backup & Recovery.', 403, [], $request);
        }

        return $actor;
    }
}
