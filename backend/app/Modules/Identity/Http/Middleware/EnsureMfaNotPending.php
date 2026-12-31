<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\CurrentIdentityAccessGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate current account MFA/username state, including full tokens issued before policy enforcement.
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

    public function __construct(private readonly CurrentIdentityAccessGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        if (in_array($routeName, ['api.v1.auth.me', 'api.v1.auth.logout'], true)) {
            return $next($request);
        }

        $enrollmentOnly = $this->gate->isEnrollmentOnly($user);
        if ($enrollmentOnly && in_array($routeName, self::ALLOWED_ROUTE_NAMES, true)) {
            return $next($request);
        }

        $violation = $this->gate->violation($user);
        if ($violation !== null) {
            $details = $enrollmentOnly
                ? ['allowed_endpoints' => ['/api/v1/auth/me', '/api/v1/auth/mfa/enroll', '/api/v1/auth/mfa/confirm', '/api/v1/auth/logout']]
                : [];

            return ApiResponse::error($violation['code'], $violation['message'], 403, $details, $request);
        }

        return $next($request);
    }
}
