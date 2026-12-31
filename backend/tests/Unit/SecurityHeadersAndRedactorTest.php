<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Core\Http\Middleware\SecurityHeadersMiddleware;
use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersAndRedactorTest extends TestCase
{
    public function test_secret_redactor_masks_structured_keys_including_recovery_codes(): void
    {
        $redacted = SecretRedactor::redact([
            'username' => 'operator.one',
            'password' => 'S3cret!Pass',
            'totp_code' => '123456',
            'recovery_code' => 'REC-9988-7766',
            'recovery_codes' => ['AAA-111', 'BBB-222'],
            'nested' => [
                'radius_secret' => 'rad-shared-01',
                'voucher_code' => 'WR-1234-5678',
                'safe_note' => 'visible',
            ],
        ]);

        self::assertSame('operator.one', $redacted['username']);
        self::assertSame('[REDACTED]', $redacted['password']);
        self::assertSame('[REDACTED]', $redacted['totp_code']);
        self::assertSame('[REDACTED]', $redacted['recovery_code']);
        self::assertSame('[REDACTED]', $redacted['recovery_codes']);
        self::assertSame('[REDACTED]', $redacted['nested']['radius_secret']);
        self::assertSame('[REDACTED]', $redacted['nested']['voucher_code']);
        self::assertSame('visible', $redacted['nested']['safe_note']);
    }

    public function test_secret_redactor_masks_inline_tokens_and_recovery_codes_in_text(): void
    {
        $line = 'Auth failed Bearer eyJhbGciOiJIUzI1NiJ9.abc.def totp_code=654321 recovery_code=REC-1234 radius_secret:topsecret';
        $sanitized = SecretRedactor::redactText($line);

        self::assertIsString($sanitized);
        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $sanitized);
        self::assertStringNotContainsString('654321', $sanitized);
        self::assertStringNotContainsString('REC-1234', $sanitized);
        self::assertStringNotContainsString('topsecret', $sanitized);
        self::assertStringContainsString('Bearer [REDACTED]', $sanitized);
    }

    public function test_security_headers_enforces_no_store_on_unauthenticated_auth_and_preserves_public_branding(): void
    {
        $middleware = new SecurityHeadersMiddleware;

        $loginReq = Request::create('/api/v1/auth/login', 'POST');
        $loginRes = $middleware->handle($loginReq, static fn (): Response => new Response('{"ok":true}', 200));
        self::assertSame('nosniff', $loginRes->headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $loginRes->headers->get('X-Frame-Options'));
        self::assertSame('no-store, private', $loginRes->headers->get('Cache-Control'));

        $internalReq = Request::create('/api/internal/radius/authorize', 'POST');
        $internalRes = $middleware->handle($internalReq, static fn (): Response => new Response('{}', 200));
        self::assertSame('no-store, private', $internalRes->headers->get('Cache-Control'));

        $brandingReq = Request::create('/api/v1/public/branding', 'GET');
        $brandingRes = $middleware->handle($brandingReq, static fn (): Response => (new Response('{}', 200))->header('Cache-Control', 'public, max-age=60, must-revalidate'));
        self::assertTrue($brandingRes->headers->hasCacheControlDirective('public'));
        self::assertSame('60', $brandingRes->headers->getCacheControlDirective('max-age'));
        self::assertTrue($brandingRes->headers->hasCacheControlDirective('must-revalidate'));
        self::assertFalse($brandingRes->headers->hasCacheControlDirective('no-store'));
    }
}
