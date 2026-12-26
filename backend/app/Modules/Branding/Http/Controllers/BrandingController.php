<?php

declare(strict_types=1);

namespace App\Modules\Branding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Branding\Services\BrandingAssetRegistry;
use App\Modules\Branding\Services\BrandingManagerService;
use App\Modules\Core\Http\ApiResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BrandingController extends Controller
{
    public function __construct(
        private readonly BrandingManagerService $branding,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Publicly readable active branding manifest with ETag revalidation.
     */
    public function publicManifest(Request $request): JsonResponse|Response
    {
        $manifest = $this->branding->getPublicManifest();
        $etag = '"'.$manifest['etag'].'"';

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304)
                ->header('ETag', $etag)
                ->header('Cache-Control', 'public, max-age=60, must-revalidate');
        }

        return ApiResponse::ok($manifest, 200, $request)
            ->header('ETag', $etag)
            ->header('Cache-Control', 'public, max-age=60, must-revalidate');
    }

    /**
     * Public delivery of active published override asset binary with strict security & caching headers.
     */
    public function publicAsset(Request $request, string $assetKey): Response|JsonResponse
    {
        if (BrandingAssetRegistry::getSlot($assetKey) === null) {
            return ApiResponse::error('NOT_FOUND', 'Unknown branding asset slot.', 404, [], $request);
        }

        $resolved = $this->branding->resolveOverrideBinary($assetKey, false);
        if ($resolved === null) {
            return ApiResponse::error('NOT_FOUND', 'No active published override for this slot.', 404, [], $request);
        }

        return $this->binaryAssetResponse($request, $resolved, false);
    }

    /**
     * General Manager branding management overview (active, draft, defaults, slots, history).
     */
    public function adminShow(Request $request): JsonResponse
    {
        if ($denied = $this->requireGeneralManager($request, 'branding.admin_view_denied')) {
            return $denied;
        }

        return ApiResponse::ok($this->branding->getAdminOverview(), 200, $request);
    }

    /**
     * General Manager upload of a replacement asset into the isolated draft revision.
     */
    public function uploadDraftAsset(Request $request): JsonResponse
    {
        if ($denied = $this->requireGeneralManager($request, 'branding.upload_denied')) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'asset_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            'file' => ['required', 'file', 'max:2048'],
        ]);

        try {
            $result = $this->branding->uploadDraftAsset(
                assetKey: (string) $validated['asset_key'],
                file: $request->file('file'),
                actorUserId: (int) $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('BRANDING_UPLOAD_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    /**
     * General Manager-only preview of an unpublished draft asset (strictly isolated from public/non-GM users).
     */
    public function previewDraftAsset(Request $request, string $assetKey): Response|JsonResponse
    {
        if ($denied = $this->requireGeneralManager($request, 'branding.draft_preview_denied')) {
            return $denied;
        }

        if (BrandingAssetRegistry::getSlot($assetKey) === null) {
            return ApiResponse::error('NOT_FOUND', 'Unknown branding asset slot.', 404, [], $request);
        }

        $resolved = $this->branding->resolveOverrideBinary($assetKey, true);
        if ($resolved === null) {
            return ApiResponse::error('NOT_FOUND', 'No unpublished draft asset found for this slot.', 404, [], $request);
        }

        return $this->binaryAssetResponse($request, $resolved, true);
    }

    /**
     * Mark a single slot in the draft to restore back to its packaged default.
     */
    public function restoreDraftAsset(Request $request, string $assetKey): JsonResponse
    {
        if ($denied = $this->requireGeneralManager($request, 'branding.restore_slot_denied')) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = $this->branding->restoreDraftAssetToDefault(
                assetKey: $assetKey,
                actorUserId: (int) $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('BRANDING_SLOT_INVALID', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    /**
     * Atomically publish the validated branding draft with concurrency protection.
     */
    public function publish(Request $request): JsonResponse
    {
        if ($denied = $this->requireGeneralManager($request, 'branding.publish_denied')) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'expected_revision_number' => ['required', 'integer', 'min:0'],
            'reason_code' => ['required', 'string', 'max:64', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->branding->publishDraft(
                expectedRevisionNumber: (int) $validated['expected_revision_number'],
                reasonCode: (string) $validated['reason_code'],
                notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
                actorUserId: (int) $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            $isConflict = str_starts_with($e->getMessage(), 'BRANDING_CONFLICT:');

            return ApiResponse::error(
                $isConflict ? 'BRANDING_REVISION_CONFLICT' : 'BRANDING_PUBLISH_FAILED',
                $e->getMessage(),
                $isConflict ? 409 : 422,
                [],
                $request,
            );
        }

        return ApiResponse::ok($result, 200, $request);
    }

    /**
     * Atomically roll back to a previous branding revision.
     */
    public function rollback(Request $request): JsonResponse
    {
        if ($denied = $this->requireGeneralManager($request, 'branding.rollback_denied')) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'target_revision_number' => ['required', 'integer', 'min:1'],
            'expected_revision_number' => ['required', 'integer', 'min:0'],
            'reason_code' => ['required', 'string', 'max:64', 'regex:/^[A-Z][A-Z0-9_]*$/'],
        ]);

        try {
            $result = $this->branding->rollbackToRevision(
                targetRevisionNumber: (int) $validated['target_revision_number'],
                expectedRevisionNumber: (int) $validated['expected_revision_number'],
                reasonCode: (string) $validated['reason_code'],
                actorUserId: (int) $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            $isConflict = str_starts_with($e->getMessage(), 'BRANDING_CONFLICT:');
            $isMissing = str_contains($e->getMessage(), 'not found');

            return ApiResponse::error(
                $isConflict ? 'BRANDING_REVISION_CONFLICT' : ($isMissing ? 'NOT_FOUND' : 'BRANDING_ROLLBACK_FAILED'),
                $e->getMessage(),
                $isConflict ? 409 : ($isMissing ? 404 : 422),
                [],
                $request,
            );
        }

        return ApiResponse::ok($result, 200, $request);
    }

    /**
     * Restore the complete packaged default visual identity atomically.
     */
    public function restoreDefaults(Request $request): JsonResponse
    {
        if ($denied = $this->requireGeneralManager($request, 'branding.restore_defaults_denied')) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'expected_revision_number' => ['required', 'integer', 'min:0'],
            'reason_code' => ['required', 'string', 'max:64', 'regex:/^[A-Z][A-Z0-9_]*$/'],
        ]);

        try {
            $result = $this->branding->restoreAllDefaults(
                expectedRevisionNumber: (int) $validated['expected_revision_number'],
                reasonCode: (string) $validated['reason_code'],
                actorUserId: (int) $actor->id,
                actorRole: $actor->roleSlugs()[0] ?? null,
                request: $request,
            );
        } catch (DomainException $e) {
            $isConflict = str_starts_with($e->getMessage(), 'BRANDING_CONFLICT:');

            return ApiResponse::error(
                $isConflict ? 'BRANDING_REVISION_CONFLICT' : 'BRANDING_RESTORE_FAILED',
                $e->getMessage(),
                $isConflict ? 409 : 422,
                [],
                $request,
            );
        }

        return ApiResponse::ok($result, 200, $request);
    }

    /**
     * Bump manual same-filename asset cache epoch without touching source code.
     */
    public function revalidateCache(Request $request): JsonResponse
    {
        if ($denied = $this->requireGeneralManager($request, 'branding.cache_revalidate_denied')) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'reason_code' => ['required', 'string', 'max:64', 'regex:/^[A-Z][A-Z0-9_]*$/'],
        ]);

        $result = $this->branding->revalidateManualAssetCache(
            reasonCode: (string) $validated['reason_code'],
            actorUserId: (int) $actor->id,
            actorRole: $actor->roleSlugs()[0] ?? null,
            request: $request,
        );

        return ApiResponse::ok($result, 200, $request);
    }

    private function requireGeneralManager(Request $request, string $deniedAction): ?JsonResponse
    {
        /** @var User|null $actor */
        $actor = $request->user();
        if ($actor === null || ! $actor->canManageBranding()) {
            $this->audit->record(
                action: $deniedAction,
                actorUserId: $actor !== null ? (int) $actor->id : null,
                actorRole: $actor !== null ? ($actor->roleSlugs()[0] ?? null) : null,
                targetType: 'branding',
                targetId: 'global',
                reasonCode: 'FORBIDDEN_GENERAL_MANAGER_REQUIRED',
                metadata: ['path' => $request->path(), 'result' => 'denied'],
                request: $request,
            );

            return ApiResponse::error(
                'FORBIDDEN',
                'General Manager authorization is required to manage global branding.',
                403,
                [],
                $request,
            );
        }

        return null;
    }

    /**
     * @param  array{binary: string, mime_type: string, sha256: string, extension: string, is_draft: bool}  $resolved
     */
    private function binaryAssetResponse(Request $request, array $resolved, bool $isDraft): Response
    {
        $etag = '"'.substr($resolved['sha256'], 0, 16).'"';
        if (! $isDraft && $request->headers->get('If-None-Match') === $etag) {
            return response('', 304)
                ->header('ETag', $etag)
                ->header('Cache-Control', 'public, max-age=300, must-revalidate');
        }

        $cacheControl = $isDraft
            ? 'no-store, no-cache, must-revalidate, private'
            : ($request->query('v') ? 'public, max-age=31536000, immutable' : 'public, max-age=300, must-revalidate');

        $response = response($resolved['binary'], 200)
            ->header('Content-Type', $resolved['mime_type'])
            ->header('ETag', $etag)
            ->header('Cache-Control', $cacheControl)
            ->header('X-Content-Type-Options', 'nosniff');

        if ($resolved['mime_type'] === 'image/svg+xml') {
            $response->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }

        return $response;
    }
}
