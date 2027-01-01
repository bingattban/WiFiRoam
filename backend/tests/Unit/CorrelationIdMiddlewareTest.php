<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Core\Http\Middleware\CorrelationIdMiddleware;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class CorrelationIdMiddlewareTest extends TestCase
{
    public function test_valid_correlation_id_header_is_preserved(): void
    {
        $middleware = new CorrelationIdMiddleware;
        $request = Request::create('/api/v1/health', 'GET');
        $request->headers->set('X-Correlation-Id', 'req_2027-01-01.abc-123');

        $response = $middleware->handle($request, static fn (Request $req): Response => new Response('ok', 200));

        $this->assertSame('req_2027-01-01.abc-123', $request->attributes->get('correlation_id'));
        $this->assertSame('req_2027-01-01.abc-123', $response->headers->get('X-Correlation-Id'));
    }

    public function test_malformed_or_oversized_correlation_id_is_replaced_with_uuid(): void
    {
        $middleware = new CorrelationIdMiddleware;

        foreach (["bad\r\nInjected: 1", 'has spaces', '<script>alert(1)</script>', str_repeat('a', 65), ''] as $invalid) {
            $request = Request::create('/api/v1/health', 'GET');
            if ($invalid !== '') {
                $request->headers->set('X-Correlation-Id', $invalid);
            }

            $response = $middleware->handle($request, static fn (Request $req): Response => new Response('ok', 200));
            $resolved = (string) $response->headers->get('X-Correlation-Id');

            $this->assertNotSame($invalid, $resolved);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $resolved);
            $this->assertSame($resolved, $request->attributes->get('correlation_id'));
        }
    }
}
