<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Customers\Services\CustomerAccountService;
use App\Modules\Identity\Services\IdentityReadiness;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

final class CustomerAuthController extends Controller
{
    public function __construct(
        private readonly CustomerAccountService $accounts,
    ) {}

    /**
     * Public self-registration for ordinary customer accounts.
     * Phone verification is not required; supplied email is gated during staged identity rollout.
     */
    public function register(Request $request): JsonResponse
    {
        if (config('wifi_roam.release_access.customer_accounts_enabled', true) !== true) {
            return ApiResponse::error('FEATURE_DEFERRED', 'Customer registration is disabled.', 403, [], $request);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'username' => [config('wifi_roam.require_username_transition', false) ? 'required' : 'required_without:email', 'nullable', 'string', 'regex:'.User::USERNAME_PATTERN],
            'email' => ['nullable', 'email', 'max:191'],
            'password' => ['required', 'string', 'max:128', Password::min(8)->numbers()->symbols(), 'regex:/[\p{P}\p{S}]/u', 'confirmed'],
            'phone' => ['required', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:255'],
            'terms_version_id' => [IdentityReadiness::enforced() ? 'required' : 'nullable', 'integer', 'min:1'],
            'accepted_terms' => [IdentityReadiness::enforced() || $request->filled('terms_version_id') ? 'required' : 'sometimes', 'accepted'],
        ]);

        try {
            $result = $this->accounts->registerCustomer(
                name: (string) $validated['name'],
                email: isset($validated['email']) ? (string) $validated['email'] : null,
                password: (string) $validated['password'],
                phone: isset($validated['phone']) ? (string) $validated['phone'] : null,
                address: isset($validated['address']) ? (string) $validated['address'] : null,
                request: $request,
                username: isset($validated['username']) ? (string) $validated['username'] : null,
                termsVersionId: isset($validated['terms_version_id']) ? (int) $validated['terms_version_id'] : null,
            );
        } catch (DomainException $e) {
            $status = str_contains($e->getMessage(), 'EMAIL_ALREADY_REGISTERED') || str_contains($e->getMessage(), 'USERNAME_ALREADY_IN_USE') || str_contains($e->getMessage(), 'PHONE_UNAVAILABLE') ? 409 : 422;

            return ApiResponse::error('REGISTRATION_FAILED', $e->getMessage(), $status, [], $request);
        } catch (UniqueConstraintViolationException $e) {
            if (isset($validated['username']) && User::query()->where('username', strtolower((string) $validated['username']))->exists()) {
                return ApiResponse::error('REGISTRATION_FAILED', 'USERNAME_ALREADY_IN_USE: Choose another username.', 409, [], $request);
            }
            if (isset($validated['email']) && User::query()->where('email', strtolower(trim((string) $validated['email'])))->exists()) {
                return ApiResponse::error('REGISTRATION_FAILED', 'EMAIL_ALREADY_REGISTERED: An account with this email already exists.', 409, [], $request);
            }

            throw $e;
        }

        $user = $result['user'];

        return ApiResponse::ok([
            'token' => $result['token'],
            'expires_at_utc' => $result['expires_at_utc'],
            'mfa_enrollment_required' => false,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'username' => $user->username,
                'roles' => $user->roleSlugs(),
                'portal_layer' => $user->portalLayer(),
                'partner_ids' => [],
                'mfa_enabled' => false,
                'requires_mfa' => false,
                'identity_readiness' => IdentityReadiness::state($user),
            ],
            'wallet' => $result['wallet'],
        ], 201, $request);
    }
}
