<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Operations\Services\PlatformUpdaterService;
use App\Modules\Operations\Services\RollbackRecoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SystemUpdaterController extends Controller
{
    public function __construct(
        private readonly PlatformUpdaterService $updater,
        private readonly RollbackRecoveryService $rollbackRecovery,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasRole('super_admin')) {
            return $this->forbiddenResponse();
        }

        return response()->json([
            'data' => $this->updater->status(),
            'meta' => [
                'timestamp_utc' => now('UTC')->toIso8601String(),
            ],
        ]);
    }

    public function applyUpdate(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasRole('super_admin')) {
            return $this->forbiddenResponse();
        }

        $result = $this->updater->executeUpdate($user, $request->all(), $request);

        return response()->json([
            'data' => $result['data'],
            'meta' => [
                'timestamp_utc' => now('UTC')->toIso8601String(),
            ],
        ], $result['http_status']);
    }

    public function rollbackOrRecover(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasRole('super_admin')) {
            return $this->forbiddenResponse();
        }

        // The corresponding host rollback executor is not qualified in Step 25.4.
        // Keep the separate reconciliation/release-hold endpoint available.
        if (! app()->runningUnitTests()) {
            return response()->json([
                'data' => [
                    'status' => 'PREFLIGHT_FAILED',
                    'failure_code' => 'HOST_ROLLBACK_NOT_QUALIFIED',
                    'failure_summary' => 'No application image or schema rollback was applied.',
                ],
            ], 503);
        }

        $result = $this->rollbackRecovery->executeRollbackOrRecovery($user, $request->all(), $request);

        return response()->json([
            'data' => $result['data'],
            'meta' => [
                'timestamp_utc' => now('UTC')->toIso8601String(),
            ],
        ], $result['http_status']);
    }

    public function reconcileAndReleaseHold(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasRole('super_admin')) {
            return $this->forbiddenResponse();
        }

        $result = $this->rollbackRecovery->completeReconciliationAndReleaseHold($user, $request);

        return response()->json([
            'data' => $result['data'],
            'meta' => [
                'timestamp_utc' => now('UTC')->toIso8601String(),
            ],
        ], $result['http_status']);
    }

    private function forbiddenResponse(): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'FORBIDDEN_UPDATER_ACCESS',
                'message' => 'Only super_admin may view or execute platform updates and rollback/recovery operations.',
            ],
        ], 403);
    }
}
