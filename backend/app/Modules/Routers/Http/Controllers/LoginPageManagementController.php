<?php

declare(strict_types=1);

namespace App\Modules\Routers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Routers\Services\LoginPageManagementService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LoginPageManagementController extends Controller
{
    public function __construct(
        private readonly LoginPageManagementService $service,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $catalog = $this->service->listDesignsAndReleases();

        return ApiResponse::ok([
            'designs' => $catalog['designs'],
            'releases' => $catalog['releases'],
            'profiles' => $this->service->listProfiles(),
            'recent_jobs' => $this->service->listOperationHistory(null, 30),
        ], 200, $request);
    }

    public function saveDesignDraft(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $payload = $request->all();
            $strings = is_array($payload['strings'] ?? null) ? $payload['strings'] : [];
            $tokens = is_array($payload['tokens'] ?? null) ? $payload['tokens'] : [];
            if (isset($payload['button_label_ar'])) {
                $strings['button_ar'] = $payload['button_label_ar'];
            }
            if (isset($payload['button_label_en'])) {
                $strings['button_en'] = $payload['button_label_en'];
            }
            if (isset($payload['accent_color'])) {
                $tokens['primary_color'] = $payload['accent_color'];
            }
            $payload['strings'] = $strings;
            $payload['tokens'] = $tokens;
            $result = $this->service->saveDesignDraft($actor, $payload, $request);
        } catch (DomainException $e) {
            return ApiResponse::error('DESIGN_DRAFT_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    public function approveRelease(Request $request, int $designId): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = $this->service->approveRelease($actor, $designId, $request);
        } catch (DomainException $e) {
            return ApiResponse::error('RELEASE_APPROVAL_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    public function qualifyProfile(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = $this->service->registerOrQualifyProfile($actor, $request->all(), $request);
        } catch (DomainException $e) {
            $message = $e->getMessage();
            $status = match (true) {
                str_starts_with($message, 'UNAUTHORIZED_ROUTER_SCOPE:') => 403,
                str_starts_with($message, 'DUPLICATE_ORIGINAL_BASELINE_CONFLICT:'),
                str_starts_with($message, 'UNTRUSTWORTHY_EXISTING_BASELINE_QUARANTINE_REQUIRED:') => 409,
                default => 422,
            };
            $code = str_contains($message, ':') ? trim(substr($message, 0, (int) strpos($message, ':'))) : 'PROFILE_QUALIFICATION_REJECTED';

            return ApiResponse::error($code, $message, $status, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    public function previewProfile(Request $request, int $profileId): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        try {
            $rawReleaseId = $request->input('release_id') ?? $request->query('release_id');
            $rawAnchor = $request->input('placement_anchor') ?? $request->query('placement_anchor');
            $rawVisible = $request->input('visible') ?? $request->query('visible', '1');
            $visible = is_bool($rawVisible) ? $rawVisible : ((string) $rawVisible !== '0' && strtolower((string) $rawVisible) !== 'false');

            $result = $this->service->previewForProfile(
                profileId: $profileId,
                releaseId: $rawReleaseId !== null && $rawReleaseId !== '' ? (int) $rawReleaseId : null,
                placementAnchor: $rawAnchor !== null && $rawAnchor !== '' ? (string) $rawAnchor : null,
                visible: $visible,
            );
        } catch (DomainException $e) {
            return ApiResponse::error('PREVIEW_FAILED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function executeOperation(Request $request, int $profileId): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        // Explicitly reject spoofed verification or simulation booleans from API callers (LP-04 / File 011)
        if ($request->has('verified_on_device') || $request->has('simulate_verification_failure')) {
            return ApiResponse::error(
                'SPOOFED_VERIFICATION_REJECTED',
                'Caller-supplied verified_on_device and simulate_verification_failure flags are forbidden; observed state is established solely by independent router read-back verification.',
                422,
                [],
                $request
            );
        }

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'operation_type' => ['required', 'string', 'max:32'],
            'release_id' => ['nullable', 'integer', 'min:1'],
            'placement_anchor' => ['nullable', 'string', 'max:64'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
            'observed_live_html' => ['nullable', 'string'],
            'approve_drift_override' => ['sometimes', 'boolean'],
            'expected_observed_content_hash' => ['nullable', 'string', 'size:64'],
            'expected_observed_release_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->service->executeOperation(
                actor: $actor,
                profileId: $profileId,
                operationType: (string) $validated['operation_type'],
                payload: $validated,
                request: $request,
            );
        } catch (DomainException $e) {
            $message = $e->getMessage();
            $status = match (true) {
                str_starts_with($message, 'UNAUTHORIZED_ROUTER_SCOPE:') => 403,
                str_starts_with($message, 'STALE_JOB_CONFLICT:') => 409,
                default => 422,
            };
            $code = str_contains($message, ':') ? trim(substr($message, 0, (int) strpos($message, ':'))) : 'LOGIN_PAGE_OPERATION_BLOCKED';

            return ApiResponse::error($code, $message, $status, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function publishBatch(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        if ($request->has('verified_on_device') || $request->has('simulate_verification_failure')) {
            return ApiResponse::error(
                'SPOOFED_VERIFICATION_REJECTED',
                'Caller-supplied verified_on_device and simulate_verification_failure flags are forbidden; observed state is established solely by independent router read-back verification.',
                422,
                [],
                $request
            );
        }

        /** @var User $actor */
        $actor = $request->user();
        $maxBatch = max(1, min(100, (int) config('wifi_roam.hotspot_management.max_batch_profiles', 25)));
        $validated = $request->validate([
            'release_id' => ['required', 'integer', 'min:1'],
            'profile_ids' => ['required', 'array', 'min:1', 'max:'.$maxBatch],
            'profile_ids.*' => ['integer', 'min:1', 'distinct'],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ]);

        $profileIds = array_values(array_map('intval', $validated['profile_ids']));
        $result = $this->service->publishBatch(
            actor: $actor,
            releaseId: (int) $validated['release_id'],
            profileIds: $profileIds,
            idempotencyKey: (string) $validated['idempotency_key'],
            request: $request,
        );

        return ApiResponse::ok($result, 200, $request);
    }

    public function routerDetailProfiles(Request $request, int $routerId): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $profiles = $this->service->listProfiles(null, $routerId);
        $history = [];
        foreach ($profiles as $profile) {
            $history = array_merge($history, $this->service->listOperationHistory((int) $profile->id, 20));
        }

        return ApiResponse::ok([
            'router_id' => $routerId,
            'profiles' => $profiles,
            'history' => $history,
        ], 200, $request);
    }

    /**
     * Partner read-only scoped status view (LP-01: non-sensitive status for own networks only).
     */
    public function partnerStatus(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $partnerIds = $actor->authorizedPartnerIds();
        if ($partnerIds === []) {
            return ApiResponse::error('FORBIDDEN_PARTNER_SCOPE', 'Partner scope required.', 403, [], $request);
        }

        $profiles = $this->service->listProfiles(null, null, array_map('intval', $partnerIds));
        $safe = array_map(static fn (object $p): array => [
            'profile_id' => (int) $p->id,
            'network_id' => (int) $p->network_id,
            'network_name' => (string) $p->network_name,
            'router_id' => (int) $p->router_id,
            'router_name' => (string) $p->router_name,
            'profile_name' => (string) $p->profile_name,
            'deployment_status' => (string) $p->deployment_status,
            'observed_release_tag' => $p->observed_release_tag,
            'button_visible' => (bool) $p->button_visible,
            'last_verified_at_utc' => $p->last_verified_at_utc,
        ], $profiles);

        return ApiResponse::ok(['profiles' => $safe], 200, $request);
    }

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasAnyRole(['super_admin', 'network_ops'])) {
            return ApiResponse::error('FORBIDDEN', 'Central network administration role required for Login Page Management.', 403, [], $request);
        }

        return null;
    }
}
