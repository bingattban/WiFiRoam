<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Operations\Services\ScreenDesignUploadService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ScreenDesignUploadController
{
    public function __construct(
        private readonly ScreenDesignUploadService $service,
    ) {}

    public function activePublic(Request $request, string $screenKey): JsonResponse
    {
        return ApiResponse::success([
            'screen_key' => $screenKey,
            'active_design' => $this->service->getActiveDesign($screenKey),
        ], 200, $request);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            return ApiResponse::error('FORBIDDEN', 'Only super_admin or network_ops can manage screen designs.', 403, [], $request);
        }

        $screenKey = $request->query('screen_key');

        return ApiResponse::success(
            $this->service->listDesigns(is_string($screenKey) ? $screenKey : null),
            200,
            $request
        );
    }

    public function adminUpload(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $screenKey = trim((string) $request->input('screen_key', ''));

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $fileName = (string) $file->getClientOriginalName();
            $content = (string) file_get_contents($file->getRealPath());
        } else {
            $fileName = trim((string) $request->input('file_name', ''));
            $content = (string) $request->input('content', '');
        }

        try {
            $result = $this->service->uploadDesign($actor, $screenKey, $fileName, $content, $request);
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('SCREEN_DESIGN_UPLOAD_REJECTED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::success($result, 201, $request);
    }

    public function adminActivate(Request $request, int $uploadId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = $this->service->activateDesign($actor, $uploadId, $request);
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('SCREEN_DESIGN_ACTIVATE_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::success($result, 200, $request);
    }

    public function adminPromoteHotspotRelease(Request $request, int $uploadId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = $this->service->promoteHotspotUploadToLoginRelease($actor, $uploadId, $request);
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('SCREEN_DESIGN_PROMOTE_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::success($result, 201, $request);
    }

    public function adminResetDefault(Request $request, string $screenKey): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = $this->service->resetToDefault($actor, $screenKey, $request);
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('SCREEN_DESIGN_RESET_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::success($result, 200, $request);
    }
}
