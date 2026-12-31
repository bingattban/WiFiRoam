<?php

declare(strict_types=1);

namespace App\Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeadersMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff', false);
        $response->headers->set('X-Frame-Options', 'DENY', false);
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()', false);

        $sensitiveEndpoint = $request->user() !== null || $request->is(
            'api/v1/auth/*',
            'api/internal/*',
            'api/v1/public/voucher*',
            'api/v1/public/customer-registrations*',
            'api/v1/public/router-enrollment*',
        );
        if ($sensitiveEndpoint && ! str_contains(strtolower((string) $response->headers->get('Cache-Control', '')), 'no-store')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
