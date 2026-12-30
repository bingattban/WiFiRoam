<?php

use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\Middleware\CorrelationIdMiddleware;
use App\Modules\Core\Http\Middleware\SecurityHeadersMiddleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            CorrelationIdMiddleware::class,
            SecurityHeadersMiddleware::class,
        ]);

        // HotSpot discovery carries byte-exact original files and digests.
        // Normalizing whitespace would break the SHA-256 verification and
        // empty files are legitimate manifest entries, not missing data.
        $middleware->trimStrings(except: [
            'observed_discovery.files.*.content',
            'observed_live_html',
            'original_login_html',
            // RADIUS session attributes are opaque wire identifiers.
            // Do not normalize a malformed identity into a different valid grant.
            'nas_id',
            'acct_session_id',
            'calling_station_id',
            'class_token',
        ]);
        $middleware->convertEmptyStringsToNull(except: [
            static fn (Request $request): bool => $request->is('api/v1/admin/login-pages/profiles/qualify'),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('UNAUTHENTICATED', 'Authentication is required.', 401, [], $request);
            }

            return null;
        });

        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('FORBIDDEN', 'This action is unauthorized.', 403, [], $request);
            }

            return null;
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('NOT_FOUND', 'The requested resource was not found.', 404, [], $request);
            }

            return null;
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('VALIDATION_ERROR', 'The given data was invalid.', 422, ['fields' => $e->errors()], $request);
            }

            return null;
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('RATE_LIMITED', 'Too many requests. Please retry later.', 429, [], $request);
            }

            return null;
        });

        $exceptions->render(function (DomainException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('DOMAIN_RULE_VIOLATION', $e->getMessage(), 422, [], $request);
            }

            return null;
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*')) {
                $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
                $code = $status >= 500 ? 'INTERNAL_ERROR' : 'HTTP_ERROR';
                $message = $status >= 500 ? 'An unexpected error occurred.' : ($e->getMessage() ?: 'Request could not be processed.');

                return ApiResponse::error($code, $message, $status, [], $request);
            }

            return null;
        });
    })->create();
