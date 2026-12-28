<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Models\User;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Identity\Services\IdentityReadiness;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureIdentityReady
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! IdentityReadiness::enforced() || ! $user instanceof User) {
            return $next($request);
        }
        if (in_array($request->route()?->getName(), [
            'api.v1.auth.me',
            'api.v1.auth.logout',
            'api.v1.auth.password',
            'api.v1.auth.email.verification.request',
            'api.v1.auth.email.verification.confirm',
            'api.v1.auth.legal.accept',
            'api.v1.auth.mfa.enroll',
            'api.v1.auth.mfa.confirm',
        ], true)) {
            return $next($request);
        }
        $state = IdentityReadiness::state($user);
        if ($state['email_required'] || $state['terms_required']) {
            return ApiResponse::error('IDENTITY_READINESS_REQUIRED', 'Complete the server-required identity checks.', 403, $state, $request);
        }

        return $next($request);
    }
}
