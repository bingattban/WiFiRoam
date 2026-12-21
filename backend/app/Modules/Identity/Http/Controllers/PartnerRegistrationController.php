<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\PartnerRegistrationService;
use App\Modules\Operations\Services\PortalContentSettingsService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PartnerRegistrationController
{
    public function __construct(
        private readonly PartnerRegistrationService $service,
        private readonly PortalContentSettingsService $portalSettings,
    ) {}

    public function landingTheme(Request $request): JsonResponse
    {
        return ApiResponse::ok([
            'theme' => $this->portalSettings->getLandingTheme(),
        ], 200, $request);
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'owner_name' => ['required', 'string', 'max:160'],
            'network_name' => ['required', 'string', 'max:160'],
            'coverage_areas' => ['required', 'string', 'max:1000'],
            'username' => ['required', 'string', 'min:3', 'max:64'],
            'password' => ['required', 'string', 'min:6', 'max:128'],
            'password_confirmation' => ['required', 'string', 'min:6', 'max:128'],
            'email' => ['required', 'email:rfc', 'max:160'],
            'alomqi_account_number' => ['required', 'string', 'min:4', 'max:64'],
            'accepted_terms' => ['required', 'boolean'],
            'locale' => ['nullable', 'string', 'in:ar,en'],
        ]);

        try {
            $result = $this->service->submitRegistration($validated, $request);
        } catch (DomainException $e) {
            return ApiResponse::error('PARTNER_REGISTRATION_REJECTED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 201, $request);
    }

    public function verifyEmail(Request $request, string $registrationUuid): JsonResponse
    {
        $validated = $request->validate([
            'otp_code' => ['required', 'string', 'size:6'],
        ]);

        try {
            $result = $this->service->verifyEmailOtp($registrationUuid, (string) $validated['otp_code'], $request);
        } catch (DomainException $e) {
            $code = explode(':', $e->getMessage(), 2)[0];
            if (! in_array($code, ['INVALID_OTP_FORMAT', 'INVALID_OTP_CODE', 'OTP_EXPIRED', 'OTP_MAX_ATTEMPTS_EXCEEDED', 'REGISTRATION_NOT_FOUND', 'REGISTRATION_NOT_VERIFYABLE'], true)) {
                $code = 'EMAIL_OTP_VERIFICATION_FAILED';
            }

            return ApiResponse::error($code, $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function resendOtp(Request $request, string $registrationUuid): JsonResponse
    {
        $locale = $request->input('locale') === 'en' ? 'en' : 'ar';

        try {
            $result = $this->service->resendOtp($registrationUuid, $locale, $request);
        } catch (DomainException $e) {
            return ApiResponse::error('EMAIL_OTP_RESEND_FAILED', $e->getMessage(), 422, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->hasRole('super_admin')) {
            return ApiResponse::error('FORBIDDEN', 'Only super_admin can review partner registrations.', 403, [], $request);
        }

        $status = $request->query('status');

        return ApiResponse::ok([
            'registrations' => $this->service->listRegistrations(is_string($status) ? $status : null),
        ], 200, $request);
    }

    public function adminApprove(Request $request, int $registrationId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            $internalNotes = $request->input('internal_review_notes');
            $result = $this->service->approveRegistration($registrationId, $actor, $request, is_string($internalNotes) ? $internalNotes : null);
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('PARTNER_APPROVAL_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function adminReject(Request $request, int $registrationId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $reason = (string) $request->input('reason', 'Rejected by administration');

        try {
            $internalNotes = $request->input('internal_review_notes');
            $result = $this->service->rejectRegistration($registrationId, $actor, $reason, $request, is_string($internalNotes) ? $internalNotes : null);
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('PARTNER_REJECTION_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }

    public function adminResendNotification(Request $request, int $registrationId): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = $this->service->resendStatusNotification($registrationId, $actor, $request);
        } catch (DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'FORBIDDEN') ? 403 : 422;

            return ApiResponse::error('PARTNER_NOTIFICATION_RESEND_FAILED', $e->getMessage(), $status, [], $request);
        }

        return ApiResponse::ok($result, 200, $request);
    }
}
