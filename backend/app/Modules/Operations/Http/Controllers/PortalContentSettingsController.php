<?php

declare(strict_types=1);

namespace App\Modules\Operations\Http\Controllers;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Operations\Services\PortalContentSettingsService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PortalContentSettingsController
{
    public function __construct(
        private readonly PortalContentSettingsService $service,
    ) {}

    public function publicPartnerTerms(Request $request): JsonResponse
    {
        return ApiResponse::success([
            'terms' => $this->service->getPartnerTerms(),
        ], 200, $request);
    }

    public function adminUpdatePartnerTerms(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'content_ar' => ['required', 'string', 'max:30000'],
            'content_en' => ['nullable', 'string', 'max:30000'],
        ]);

        try {
            $terms = $this->service->updatePartnerTerms(
                $actor,
                (string) $validated['content_ar'],
                isset($validated['content_en']) ? (string) $validated['content_en'] : null,
                $request,
            );
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('PARTNER_TERMS_UPDATE_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::success(['terms' => $terms], 200, $request);
    }

    public function adminUpdateLandingTheme(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validate([
            'theme_id' => ['nullable', 'string', 'max:64'],
            'accent_color' => ['nullable', 'string', 'max:16'],
            'hero_from' => ['nullable', 'string', 'max:16'],
            'hero_to' => ['nullable', 'string', 'max:16'],
            'hero_title_ar' => ['nullable', 'string', 'max:240'],
            'hero_title_en' => ['nullable', 'string', 'max:240'],
            'hero_subtitle_ar' => ['nullable', 'string', 'max:600'],
            'hero_subtitle_en' => ['nullable', 'string', 'max:600'],
        ]);

        try {
            $theme = $this->service->updateLandingTheme($actor, $validated, $request);
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('LANDING_THEME_UPDATE_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::success(['theme' => $theme], 200, $request);
    }
}
