<?php

declare(strict_types=1);

namespace App\Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class CorrelationIdMiddleware
{
    private const SAFE_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    public function handle(Request $request, Closure $next): Response
    {
        $rawHeader = trim((string) ($request->header('X-Correlation-Id') ?? ''));
        $correlationId = preg_match(self::SAFE_PATTERN, $rawHeader) === 1
            ? $rawHeader
            : Str::uuid()->toString();

        $request->attributes->set('correlation_id', $correlationId);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $correlationId);

        return $response;
    }
}
