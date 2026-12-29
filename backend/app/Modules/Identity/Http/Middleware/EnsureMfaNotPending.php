<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step 09.3: Enforce MFA enrollment gate for privileged accounts issued a restricted ['mfa:enroll'] token.
 */
final class EnsureMfaNotPending
{
    /**
     * Routes permitted while an account holds an MFA-enrollment-only Sanctum token.
     *
     * @var list<string>
     */
    private const ALLOWED_ROUTE_NAMES = [
        'api.v1.auth.me',
        'api.v1.auth.logout',
        'api.v1.auth.mfa.enroll',
        'api.v1.auth.mfa.confirm',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $token = $user->currentAccessToken();
        $abilities = $token->abilities ?? [];
        if ($abilities === ['mfa:enroll']) {
            $routeName = $request->route()?->getName();
            if (! is_string($routeName) || ! in_array($routeName, self::ALLOWED_ROUTE_NAMES, true)) {
                return ApiResponse::error(
                    'MFA_ENROLLMENT_REQUIRED',
                    'Privileged account must complete MFA enrollment before accessing protected API endpoints.',
                    403,
                    ['allowed_endpoints' => ['/api/v1/auth/me', '/api/v1/auth/mfa/enroll', '/api/v1/auth/mfa/confirm', '/api/v1/auth/logout']],
                    $request,
                );
            }
        }

        return $next($request);
    }
}
