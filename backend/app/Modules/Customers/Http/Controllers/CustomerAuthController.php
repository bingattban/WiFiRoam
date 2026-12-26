<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Customers\Services\CustomerAccountService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CustomerAuthController extends Controller
{
    public function __construct(
        private readonly CustomerAccountService $accounts,
    ) {}

    /**
     * Public self-registration for ordinary customer accounts.
     * Mandatory email verification and mandatory phone verification are NOT required.
     */
    public function register(Request $request): JsonResponse
    {
        if (config('wifi_roam.release_access.customer_accounts_enabled', true) !== true) {
            return ApiResponse::error('FEATURE_DEFERRED', 'Customer registration is disabled.', 403, [], $request);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:191'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $this->accounts->registerCustomer(
                name: (string) $validated['name'],
                email: (string) $validated['email'],
                password: (string) $validated['password'],
                phone: isset($validated['phone']) ? (string) $validated['phone'] : null,
                address: isset($validated['address']) ? (string) $validated['address'] : null,
                request: $request,
            );
        } catch (DomainException $e) {
            $status = str_contains($e->getMessage(), 'EMAIL_ALREADY_REGISTERED') ? 409 : 422;

            return ApiResponse::error('REGISTRATION_FAILED', $e->getMessage(), $status, [], $request);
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
                'roles' => $user->roleSlugs(),
                'portal_layer' => $user->portalLayer(),
                'partner_ids' => [],
                'mfa_enabled' => false,
                'requires_mfa' => false,
            ],
            'wallet' => $result['wallet'],
        ], 201, $request);
    }
}
